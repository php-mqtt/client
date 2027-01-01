<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Repositories;

use DateTimeImmutable;
use JsonException;
use PDO;
use PDOException;
use PDOStatement;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositoryLockedException;
use PhpMqtt\Client\Exceptions\RepositorySchemaMismatchException;
use PhpMqtt\Client\Exceptions\RepositorySessionMismatchException;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingOutgoing;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SessionMetadata;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;

/**
 * SQLite/PDO implementation of the durable wire-state repository contract.
 *
 * A repository instance is bound to exactly one logical session namespace (`$sessionId`). Multiple
 * session namespaces may share one SQLite database file; all rows are scoped by the namespace and a
 * single PDO connection must not be shared between concurrent writers.
 *
 * The implementation uses `BEGIN IMMEDIATE` write transactions, WAL journaling for file databases,
 * a configurable busy timeout and `PRAGMA synchronous = FULL` by default for crash durability.
 * Payloads and correlation data are stored verbatim in BLOB columns, timestamps are stored as UTC
 * microseconds since the Unix epoch and all records are reconstructed from explicit columns (no PHP
 * serialization). Storage, schema and corrupt-row problems surface as {@see RepositoryException}
 * subclasses instead of being silently skipped.
 *
 * Requires the `pdo_sqlite` PHP extension (a suggested, optional extension). Merely autoloading the
 * class never requires the extension; constructing the repository without it fails with a clear
 * {@see RepositoryException}.
 *
 * @package PhpMqtt\Client\Repositories
 */
final class SqliteRepository implements Repository // NOSONAR: cohesive Repository implementation.
{
    private const SQL_DELETE_SUBSCRIPTION          = 'DELETE FROM subscriptions WHERE session_id = :session_id AND topic_filter = :topic_filter';
    private const SQL_SELECT_PENDING_OUTGOING      = 'SELECT * FROM pending_outgoing WHERE session_id = :session_id AND packet_id = :packet_id';
    private const SQL_UPDATE_SESSION_NEXT_SEQUENCE = 'UPDATE sessions SET next_sequence = :next_sequence, updated_at = :updated_at '
        . 'WHERE session_id = :session_id';
    private const SQL_INSERT_VALUES                = ') VALUES (';

    public const SCHEMA_VERSION = 1;

    public const DEFAULT_BUSY_TIMEOUT_MS = 5000;

    public const SYNCHRONOUS_OFF    = 'OFF';
    public const SYNCHRONOUS_NORMAL = 'NORMAL';
    public const SYNCHRONOUS_FULL   = 'FULL';
    public const SYNCHRONOUS_EXTRA  = 'EXTRA';

    private const MAX_PACKET_IDENTIFIER = 65535;

    private const PENDING_OUTGOING_COLUMNS = 'session_id, packet_id, kind, state, sequence, send_attempts, last_sent_at, '
        . 'pubrec_sequence, expires_at, topic_name, payload, quality_of_service, retain, has_publish_options, '
        . 'payload_format_indicator, message_expiry_interval, content_type, response_topic, correlation_data, '
        . 'user_properties_json, topic_alias, unsubscribe_filters_json';

    private const PENDING_OUTGOING_VALUES = ':session_id, :packet_id, :kind, :state, :sequence, :send_attempts, :last_sent_at, '
        . ':pubrec_sequence, :expires_at, :topic_name, :payload, :quality_of_service, :retain, :has_publish_options, '
        . ':payload_format_indicator, :message_expiry_interval, :content_type, :response_topic, :correlation_data, '
        . ':user_properties_json, :topic_alias, :unsubscribe_filters_json';

    private const PENDING_INCOMING_COLUMNS = 'session_id, packet_id, topic, payload, quality_of_service, duplicate, retain, '
        . 'payload_format_indicator, message_expiry_interval, content_type, response_topic, correlation_data, '
        . 'user_properties_json, topic_alias, subscription_identifiers_json, expires_at, received_at, message_packet_id';

    private const PENDING_INCOMING_VALUES = ':session_id, :packet_id, :topic, :payload, :quality_of_service, :duplicate, :retain, '
        . ':payload_format_indicator, :message_expiry_interval, :content_type, :response_topic, :correlation_data, '
        . ':user_properties_json, :topic_alias, :subscription_identifiers_json, :expires_at, :received_at, :message_packet_id';

    private const SUBSCRIPTION_COLUMNS = 'session_id, packet_id, position, topic_filter, quality_of_service, subscription_identifier, '
        . 'no_local, retain_as_published, retain_handling, user_properties_json';

    private const SUBSCRIPTION_VALUES = ':session_id, :packet_id, :position, :topic_filter, :quality_of_service, '
        . ':subscription_identifier, :no_local, :retain_as_published, :retain_handling, :user_properties_json';

    /** @var string[] Columns that must be NULL for pending SUBSCRIBE/UNSUBSCRIBE records. */
    private const NON_PUBLISH_COLUMNS = [
        'expires_at',
        'topic_name',
        'payload',
        'quality_of_service',
        'retain',
        'payload_format_indicator',
        'message_expiry_interval',
        'content_type',
        'response_topic',
        'correlation_data',
        'user_properties_json',
        'topic_alias',
    ];

    /** @var string[] Publish option columns stored on pending_outgoing. */
    private const PUBLISH_OPTION_COLUMNS = [
        'payload_format_indicator',
        'message_expiry_interval',
        'content_type',
        'response_topic',
        'correlation_data',
        'user_properties_json',
        'topic_alias',
    ];

    /**
     * Forward-only schema migrations. Index is the schema version reached after applying the statements.
     *
     * @var array<int, string[]>
     */
    private const MIGRATIONS = [
        1 => [
            <<<'SQL'
                CREATE TABLE sessions (
                    session_id TEXT PRIMARY KEY,
                    protocol_family TEXT NULL,
                    protocol_version TEXT NULL,
                    client_id TEXT NULL,
                    server_identity TEXT NULL,
                    packet_id_cursor INTEGER NOT NULL DEFAULT 0,
                    next_sequence INTEGER NOT NULL DEFAULT 0,
                    session_expiry_interval INTEGER NULL,
                    session_expires_at INTEGER NULL,
                    last_connected_at INTEGER NULL,
                    created_at INTEGER NOT NULL,
                    updated_at INTEGER NOT NULL
                )
                SQL,
            <<<'SQL'
                CREATE TABLE pending_outgoing (
                    session_id TEXT NOT NULL,
                    packet_id INTEGER NOT NULL,
                    kind TEXT NOT NULL,
                    state TEXT NOT NULL,
                    sequence INTEGER NOT NULL,
                    send_attempts INTEGER NOT NULL DEFAULT 0,
                    last_sent_at INTEGER NULL,
                    pubrec_sequence INTEGER NULL,
                    expires_at INTEGER NULL,
                    topic_name TEXT NULL,
                    payload BLOB NULL,
                    quality_of_service INTEGER NULL,
                    retain INTEGER NULL,
                    has_publish_options INTEGER NOT NULL DEFAULT 0,
                    payload_format_indicator INTEGER NULL,
                    message_expiry_interval INTEGER NULL,
                    content_type TEXT NULL,
                    response_topic TEXT NULL,
                    correlation_data BLOB NULL,
                    user_properties_json TEXT NULL,
                    topic_alias INTEGER NULL,
                    unsubscribe_filters_json TEXT NULL,
                    PRIMARY KEY (session_id, packet_id),
                    UNIQUE (session_id, sequence)
                )
                SQL,
            'CREATE INDEX idx_pending_outgoing_last_sent ON pending_outgoing (session_id, last_sent_at)',
            'CREATE INDEX idx_pending_outgoing_state ON pending_outgoing (session_id, state)',
            <<<'SQL'
                CREATE TRIGGER trg_pending_outgoing_counters AFTER INSERT ON pending_outgoing
                BEGIN
                    UPDATE sessions SET packet_id_cursor = NEW.packet_id, next_sequence = NEW.sequence
                    WHERE session_id = NEW.session_id;
                END
                SQL,
            <<<'SQL'
                CREATE TABLE pending_outgoing_subscriptions (
                    session_id TEXT NOT NULL,
                    packet_id INTEGER NOT NULL,
                    position INTEGER NOT NULL,
                    topic_filter TEXT NOT NULL,
                    quality_of_service INTEGER NOT NULL,
                    subscription_identifier INTEGER NULL,
                    no_local INTEGER NOT NULL DEFAULT 0,
                    retain_as_published INTEGER NOT NULL DEFAULT 0,
                    retain_handling INTEGER NOT NULL DEFAULT 0,
                    user_properties_json TEXT NULL,
                    PRIMARY KEY (session_id, packet_id, position),
                    FOREIGN KEY (session_id, packet_id) REFERENCES pending_outgoing (session_id, packet_id) ON DELETE CASCADE
                )
                SQL,
            <<<'SQL'
                CREATE TABLE subscriptions (
                    session_id TEXT NOT NULL,
                    topic_filter TEXT NOT NULL,
                    sequence INTEGER NOT NULL,
                    quality_of_service INTEGER NOT NULL,
                    subscription_identifier INTEGER NULL,
                    no_local INTEGER NOT NULL DEFAULT 0,
                    retain_as_published INTEGER NOT NULL DEFAULT 0,
                    retain_handling INTEGER NOT NULL DEFAULT 0,
                    user_properties_json TEXT NULL,
                    source_sequence INTEGER NULL,
                    provisional INTEGER NOT NULL DEFAULT 0,
                    PRIMARY KEY (session_id, topic_filter),
                    UNIQUE (session_id, sequence)
                )
                SQL,
            <<<'SQL'
                CREATE TABLE pending_incoming (
                    session_id TEXT NOT NULL,
                    packet_id INTEGER NOT NULL,
                    topic TEXT NOT NULL,
                    payload BLOB NOT NULL,
                    quality_of_service INTEGER NOT NULL,
                    duplicate INTEGER NOT NULL DEFAULT 0,
                    retain INTEGER NOT NULL DEFAULT 0,
                    payload_format_indicator INTEGER NULL,
                    message_expiry_interval INTEGER NULL,
                    content_type TEXT NULL,
                    response_topic TEXT NULL,
                    correlation_data BLOB NULL,
                    user_properties_json TEXT NULL,
                    topic_alias INTEGER NULL,
                    subscription_identifiers_json TEXT NULL,
                    expires_at INTEGER NULL,
                    received_at INTEGER NOT NULL,
                    message_packet_id INTEGER NULL,
                    PRIMARY KEY (session_id, packet_id)
                )
                SQL,
            <<<'SQL'
                CREATE TABLE pending_incoming_subscriptions (
                    session_id TEXT NOT NULL,
                    packet_id INTEGER NOT NULL,
                    position INTEGER NOT NULL,
                    topic_filter TEXT NOT NULL,
                    quality_of_service INTEGER NOT NULL,
                    subscription_identifier INTEGER NULL,
                    no_local INTEGER NOT NULL DEFAULT 0,
                    retain_as_published INTEGER NOT NULL DEFAULT 0,
                    retain_handling INTEGER NOT NULL DEFAULT 0,
                    user_properties_json TEXT NULL,
                    PRIMARY KEY (session_id, packet_id, position),
                    FOREIGN KEY (session_id, packet_id) REFERENCES pending_incoming (session_id, packet_id) ON DELETE CASCADE
                )
                SQL,
        ],
    ];

    /**
     * Required tables for the current schema version.
     *
     * @var string[]
     */
    private const REQUIRED_TABLES = [
        'schema_meta',
        'sessions',
        'pending_outgoing',
        'pending_outgoing_subscriptions',
        'subscriptions',
        'pending_incoming',
        'pending_incoming_subscriptions',
    ];

    /**
     * Columns that must exist for the current schema version, keyed by table name.
     *
     * @var array<string, string[]>
     */
    private const REQUIRED_COLUMNS = [
        'sessions' => [
            'session_id',
            'protocol_family',
            'protocol_version',
            'client_id',
            'server_identity',
            'packet_id_cursor',
            'next_sequence',
            'session_expiry_interval',
            'session_expires_at',
            'last_connected_at',
            'created_at',
            'updated_at',
        ],
        'pending_outgoing' => [
            'session_id',
            'packet_id',
            'kind',
            'state',
            'sequence',
            'send_attempts',
            'last_sent_at',
            'pubrec_sequence',
            'expires_at',
            'topic_name',
            'payload',
            'quality_of_service',
            'retain',
            'has_publish_options',
            'payload_format_indicator',
            'message_expiry_interval',
            'content_type',
            'response_topic',
            'correlation_data',
            'user_properties_json',
            'topic_alias',
            'unsubscribe_filters_json',
        ],
        'pending_outgoing_subscriptions' => [
            'session_id',
            'packet_id',
            'position',
            'topic_filter',
            'quality_of_service',
            'subscription_identifier',
            'no_local',
            'retain_as_published',
            'retain_handling',
            'user_properties_json',
        ],
        'subscriptions' => [
            'session_id',
            'topic_filter',
            'sequence',
            'quality_of_service',
            'subscription_identifier',
            'no_local',
            'retain_as_published',
            'retain_handling',
            'user_properties_json',
            'source_sequence',
            'provisional',
        ],
        'pending_incoming' => [
            'session_id',
            'packet_id',
            'topic',
            'payload',
            'quality_of_service',
            'duplicate',
            'retain',
            'payload_format_indicator',
            'message_expiry_interval',
            'content_type',
            'response_topic',
            'correlation_data',
            'user_properties_json',
            'topic_alias',
            'subscription_identifiers_json',
            'expires_at',
            'received_at',
            'message_packet_id',
        ],
        'pending_incoming_subscriptions' => [
            'session_id',
            'packet_id',
            'position',
            'topic_filter',
            'quality_of_service',
            'subscription_identifier',
            'no_local',
            'retain_as_published',
            'retain_handling',
            'user_properties_json',
        ],
    ];

    /** @var string[] Triggers required for the current schema version. */
    private const REQUIRED_TRIGGERS = [
        'trg_pending_outgoing_counters',
    ];

    private PDO $connection;

    private string $sessionId;

    private bool $inTransaction = false;

    private bool $inReadTransaction = false;

    private string $journalMode = 'memory';

    /** @var array<string, PDOStatement> */
    private array $statements = [];

    private ?PDOStatement $beginStatement = null;

    private ?PDOStatement $beginReadStatement = null;

    private ?PDOStatement $commitStatement = null;

    private ?PDOStatement $rollbackStatement = null;

    /**
     * Creates a new SQLite repository bound to one logical session namespace.
     *
     * The given PDO connection must be an open SQLite connection. The repository takes ownership of
     * the connection attributes and pragmas (foreign keys on, WAL for file databases, busy timeout
     * and synchronous mode), so do not share the connection with concurrent writers. The connection
     * must not be inside an open transaction.
     *
     * `synchronous` defaults to `FULL`, which fsyncs every commit and provides crash durability.
     * Lower values (`NORMAL`, `OFF`) trade durability for write throughput and must only be used
     * when the application accepts that a power loss may roll back recently committed transitions.
     *
     * @throws RepositoryException When the `pdo_sqlite` extension or the SQLite PDO driver is unavailable or the schema is incompatible.
     * @throws \InvalidArgumentException When the session namespace or configuration is invalid.
     */
    public function __construct(
        PDO $connection,
        string $sessionId,
        int $busyTimeoutMs = self::DEFAULT_BUSY_TIMEOUT_MS,
        string $synchronous = self::SYNCHRONOUS_FULL,
    )
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new RepositoryException('The SqliteRepository requires the pdo_sqlite PHP extension to be installed and enabled.');
        }

        if (trim($sessionId) === '') {
            throw new \InvalidArgumentException('The SQLite repository session namespace must be a non-empty string.');
        }

        if ($busyTimeoutMs < 0) {
            throw new \InvalidArgumentException('The SQLite repository busy timeout must not be negative.');
        }

        $normalizedSynchronous = strtoupper(trim($synchronous));
        $supportedSynchronous  = [self::SYNCHRONOUS_OFF, self::SYNCHRONOUS_NORMAL, self::SYNCHRONOUS_FULL, self::SYNCHRONOUS_EXTRA];

        if (!in_array($normalizedSynchronous, $supportedSynchronous, true)) {
            throw new \InvalidArgumentException(sprintf(
                'The SQLite repository synchronous mode [%s] is not supported. Use OFF, NORMAL, FULL or EXTRA.',
                $synchronous
            ));
        }

        $this->connection = $connection;
        $this->sessionId  = $sessionId;

        $this->configureConnection($busyTimeoutMs, $normalizedSynchronous);
        $this->migrateSchema();
    }

    /**
     * Named constructor creating a repository for an existing SQLite PDO connection.
     *
     * @throws RepositoryException
     */
    public static function create(
        PDO $connection,
        string $sessionId,
        int $busyTimeoutMs = self::DEFAULT_BUSY_TIMEOUT_MS,
        string $synchronous = self::SYNCHRONOUS_FULL,
    ): self
    {
        return new self($connection, $sessionId, $busyTimeoutMs, $synchronous);
    }

    /**
     * Named constructor opening a SQLite database at the given path (or `:memory:`) and binding a session namespace.
     *
     * The file is created when it does not exist. This is the only entry point that needs the `pdo_sqlite`
     * extension before construction; it fails with a clear {@see RepositoryException} when it is missing.
     *
     * @throws RepositoryException
     */
    public static function createForFile(
        string $databasePath,
        string $sessionId,
        int $busyTimeoutMs = self::DEFAULT_BUSY_TIMEOUT_MS,
        string $synchronous = self::SYNCHRONOUS_FULL,
    ): self
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new RepositoryException('The SqliteRepository requires the pdo_sqlite PHP extension to be installed and enabled.');
        }

        if ($databasePath === '') {
            throw new \InvalidArgumentException('The SQLite repository database path must not be empty.');
        }

        try {
            $connection = new PDO('sqlite:' . $databasePath);
        } catch (PDOException $exception) {
            throw new RepositoryException(
                sprintf('Could not open the SQLite database at [%s]: %s', $databasePath, $exception->getMessage()),
                0,
                $exception
            );
        }

        return new self($connection, $sessionId, $busyTimeoutMs, $synchronous);
    }

    /**
     * Returns the session namespace this repository is scoped to.
     */
    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * Returns the journal mode negotiated for this connection (`wal` for file databases, `memory` for in-memory databases).
     */
    public function getJournalMode(): string
    {
        return $this->journalMode;
    }

    /**
     * {@inheritDoc}
     */
    public function initializeSession(SessionDescriptor $descriptor): SessionMetadata
    {
        return $this->writeTransaction(function () use ($descriptor): SessionMetadata {
            $this->ensureSessionRow();

            $row      = $this->loadSessionRow();
            $existing = $this->decodeSessionMetadata($row);

            if ($existing !== null) {
                if (!$existing->descriptor->equals($descriptor)) {
                    throw new RepositorySessionMismatchException($existing->descriptor, $descriptor);
                }

                return $existing;
            }

            $this->execute(
                'UPDATE sessions SET protocol_family = :protocol_family, protocol_version = :protocol_version, '
                . 'client_id = :client_id, server_identity = :server_identity, updated_at = :updated_at '
                . 'WHERE session_id = :session_id',
                [
                    'protocol_family'  => $descriptor->protocolFamily->value,
                    'protocol_version' => $descriptor->protocolVersion,
                    'client_id'        => $descriptor->clientId,
                    'server_identity'  => $descriptor->serverIdentity,
                    'updated_at'       => $this->nowMicroseconds(),
                    'session_id'       => $this->sessionId,
                ]
            );

            return new SessionMetadata($descriptor);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function getSessionMetadata(): ?SessionMetadata
    {
        return $this->decodeSessionMetadata($this->loadSessionRow());
    }

    /**
     * {@inheritDoc}
     */
    public function saveSessionMetadata(SessionMetadata $metadata): void
    {
        $this->writeTransaction(function () use ($metadata): void {
            $this->ensureSessionRow();

            $existing = $this->decodeSessionMetadata($this->loadSessionRow());

            if ($existing !== null && !$existing->descriptor->equals($metadata->descriptor)) {
                $current     = $existing->descriptor;
                $next        = $metadata->descriptor;
                $sameBinding = $current->protocolFamily === $next->protocolFamily
                    && $current->protocolVersion === $next->protocolVersion
                    && $current->serverIdentity === $next->serverIdentity;

                // MQTT 5 brokers may assign a client identifier during CONNECT. Allow only that
                // narrow descriptor update, and only while no session-scoped state exists; any
                // pending state or subscription would otherwise become bound to a foreign session.
                if (!$sameBinding || !$this->hasEmptySessionState()) {
                    throw new RepositorySessionMismatchException($current, $next);
                }
            }

            $this->execute(
                'UPDATE sessions SET protocol_family = :protocol_family, protocol_version = :protocol_version, '
                . 'client_id = :client_id, server_identity = :server_identity, '
                . 'session_expiry_interval = :session_expiry_interval, session_expires_at = :session_expires_at, '
                . 'last_connected_at = :last_connected_at, updated_at = :updated_at WHERE session_id = :session_id',
                [
                    'protocol_family'         => $metadata->descriptor->protocolFamily->value,
                    'protocol_version'        => $metadata->descriptor->protocolVersion,
                    'client_id'               => $metadata->descriptor->clientId,
                    'server_identity'         => $metadata->descriptor->serverIdentity,
                    'session_expiry_interval' => $metadata->sessionExpiryInterval,
                    'session_expires_at'      => $this->toStorageMicroseconds($metadata->sessionExpiresAt),
                    'last_connected_at'       => $this->toStorageMicroseconds($metadata->lastConnectedAt),
                    'updated_at'              => $this->nowMicroseconds(),
                    'session_id'              => $this->sessionId,
                ]
            );
        });
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->writeTransaction(function (): void {
            $this->deletePendingOutgoingRows();
            $this->deletePendingIncomingRows();
            $this->execute('DELETE FROM subscriptions WHERE session_id = :session_id', ['session_id' => $this->sessionId]);
            $this->execute('DELETE FROM sessions WHERE session_id = :session_id', ['session_id' => $this->sessionId]);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function discardSessionState(bool $keepSubscriptions, array $removeTopicFilters = []): void
    {
        $this->writeTransaction(function () use ($keepSubscriptions, $removeTopicFilters): void {
            $this->ensureSessionRow();
            $this->deletePendingOutgoingRows();
            $this->deletePendingIncomingRows();

            if (!$keepSubscriptions) {
                $this->execute('DELETE FROM subscriptions WHERE session_id = :session_id', ['session_id' => $this->sessionId]);
                $this->execute(
                    'UPDATE sessions SET packet_id_cursor = 0, next_sequence = 0, updated_at = :updated_at WHERE session_id = :session_id',
                    ['updated_at' => $this->nowMicroseconds(), 'session_id' => $this->sessionId]
                );

                return;
            }

            foreach ($removeTopicFilters as $topicFilter) {
                if (!is_string($topicFilter)) {
                    throw new \InvalidArgumentException('The topic filters to remove must be strings.');
                }

                $this->execute(
                    self::SQL_DELETE_SUBSCRIPTION,
                    ['session_id' => $this->sessionId, 'topic_filter' => $topicFilter]
                );
            }

            // Pending outgoing requests were discarded, so retained active subscriptions have no
            // in-flight origin or provisional replacement state any more.
            $this->execute(
                'UPDATE subscriptions SET source_sequence = NULL, provisional = 0 WHERE session_id = :session_id',
                ['session_id' => $this->sessionId]
            );

            $filters = $this->fetchAll(
                'SELECT topic_filter FROM subscriptions WHERE session_id = :session_id ORDER BY sequence ASC, topic_filter ASC',
                ['session_id' => $this->sessionId]
            );

            // Shift all sequences out of the way before renumbering to avoid transient uniqueness collisions.
            $this->execute(
                'UPDATE subscriptions SET sequence = sequence + 1000000 WHERE session_id = :session_id',
                ['session_id' => $this->sessionId]
            );

            $sequence = 0;

            foreach ($filters as $filter) {
                $sequence++;

                $this->execute(
                    'UPDATE subscriptions SET sequence = :sequence WHERE session_id = :session_id AND topic_filter = :topic_filter',
                    [
                        'sequence'     => $sequence,
                        'session_id'   => $this->sessionId,
                        'topic_filter' => $this->requireString($filter, 'topic_filter'),
                    ]
                );
            }

            $this->execute(
                'UPDATE sessions SET packet_id_cursor = 0, next_sequence = :next_sequence, updated_at = :updated_at WHERE session_id = :session_id',
                [
                    'next_sequence' => $sequence,
                    'updated_at'    => $this->nowMicroseconds(),
                    'session_id'    => $this->sessionId,
                ]
            );
        });
    }

    /**
     * {@inheritDoc}
     */
    public function clearPendingIncoming(): void
    {
        $this->writeTransaction(function (): void {
            $this->deletePendingIncomingRows();
        });
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingPublish(
        string $topicName,
        string $payload,
        int $qualityOfService,
        bool $retain,
        ?PublishOptions $publishOptions = null,
        ?DateTimeImmutable $expiresAt = null,
    ): PendingPublish
    {
        $this->validateQualityOfService($qualityOfService, 'A pending PUBLISH');

        $arguments = [$topicName, $payload, $qualityOfService, $retain, $publishOptions, $expiresAt];

        return $this->writeTransaction(fn (): PendingPublish => $this->createPendingPublishInTransaction(...$arguments));
    }

    /**
     * Inserts a pending PUBLISH record inside the active write transaction.
     *
     * @throws RepositoryException
     */
    private function createPendingPublishInTransaction(
        string $topicName,
        string $payload,
        int $qualityOfService,
        bool $retain,
        ?PublishOptions $publishOptions,
        ?DateTimeImmutable $expiresAt,
    ): PendingPublish
    {
        $parameters = [
            'expires_at'               => $this->toStorageMicroseconds($expiresAt),
            'topic_name'               => $topicName,
            'payload'                  => $payload,
            'quality_of_service'       => $qualityOfService,
            'retain'                   => $retain ? 1 : 0,
            'has_publish_options'      => $publishOptions !== null ? 1 : 0,
            'payload_format_indicator' => $publishOptions?->payloadFormatIndicator?->value,
            'message_expiry_interval'  => $publishOptions?->messageExpiryInterval,
            'content_type'             => $publishOptions?->contentType,
            'response_topic'           => $publishOptions?->responseTopic,
            'correlation_data'         => $publishOptions?->correlationData,
            'user_properties_json'     => $this->encodeUserProperties($publishOptions?->userProperties ?? []),
            'topic_alias'              => $publishOptions?->topicAlias,
            'unsubscribe_filters_json' => null,
        ];

        [$messageId, $sequence] = $this->insertAllocatedPendingOutgoing(
            OutgoingKind::PUBLISH,
            $parameters,
            ['payload', 'correlation_data']
        );

        return new PendingPublish(
            messageId: $messageId,
            state: OutgoingState::QUEUED,
            sequence: $sequence,
            sendAttempts: 0,
            lastSentAt: null,
            pubRecSequence: null,
            topicName: $topicName,
            payload: $payload,
            qualityOfService: $qualityOfService,
            retain: $retain,
            publishOptions: $publishOptions,
            expiresAt: $expiresAt
        );
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingSubscribe(array $subscriptions): PendingSubscribe
    {
        return $this->writeTransaction(function () use ($subscriptions): PendingSubscribe {
            $records = [];

            foreach ($subscriptions as $subscription) {
                $records[] = $this->validateSubscriptionRecord($subscription, 'A pending SUBSCRIBE');
            }

            [$messageId, $sequence] = $this->insertAllocatedPendingOutgoing(OutgoingKind::SUBSCRIBE, []);
            $this->insertPendingSubscriptions($messageId, $records);

            return new PendingSubscribe(
                messageId: $messageId,
                state: OutgoingState::QUEUED,
                sequence: $sequence,
                sendAttempts: 0,
                lastSentAt: null,
                subscriptions: $records
            );
        });
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingUnsubscribe(array $topicFilters, array $userProperties = []): PendingUnsubscribe
    {
        return $this->writeTransaction(function () use ($topicFilters, $userProperties): PendingUnsubscribe {
            $filters  = [];
            $property = [];

            foreach ($topicFilters as $topicFilter) {
                if (!is_string($topicFilter)) {
                    throw new \InvalidArgumentException('A pending UNSUBSCRIBE may only contain string topic filters.');
                }

                $filters[] = $topicFilter;
            }

            foreach ($userProperties as $userProperty) {
                if (!$userProperty instanceof UserProperty) {
                    throw new \InvalidArgumentException('A pending UNSUBSCRIBE may only contain UserProperty instances.');
                }

                $property[] = $userProperty;
            }

            [$messageId, $sequence] = $this->insertAllocatedPendingOutgoing(OutgoingKind::UNSUBSCRIBE, [
                'user_properties_json'     => $this->encodeUserProperties($property),
                'unsubscribe_filters_json' => json_encode($filters, JSON_THROW_ON_ERROR),
            ]);

            return new PendingUnsubscribe(
                messageId: $messageId,
                state: OutgoingState::QUEUED,
                sequence: $sequence,
                sendAttempts: 0,
                lastSentAt: null,
                topicFilters: $filters,
                userProperties: $property
            );
        });
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoing(int $messageId): ?PendingOutgoing
    {
        if ($messageId <= 0 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            return null;
        }

        return $this->readTransaction(function () use ($messageId): ?PendingOutgoing {
            $row = $this->fetchOne(
                self::SQL_SELECT_PENDING_OUTGOING,
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            return $row === null ? null : $this->decodePendingOutgoing($row);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingMessages(): array
    {
        return $this->readTransaction(function (): array {
            $rows = $this->fetchAll(
                'SELECT * FROM pending_outgoing WHERE session_id = :session_id ORDER BY sequence ASC, packet_id ASC',
                ['session_id' => $this->sessionId]
            );

            return array_map(fn (array $row): PendingOutgoing => $this->decodePendingOutgoing($row), $rows);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingLastSentBefore(DateTimeImmutable $cutoff): array
    {
        $cutoffMicroseconds = $this->toStorageMicroseconds($cutoff);

        return $this->readTransaction(function () use ($cutoffMicroseconds): array {
            $rows = $this->fetchAll(
                'SELECT * FROM pending_outgoing WHERE session_id = :session_id AND last_sent_at IS NOT NULL '
                . 'AND last_sent_at <= :cutoff ORDER BY sequence ASC, packet_id ASC',
                [
                    'session_id' => $this->sessionId,
                    'cutoff'     => $cutoffMicroseconds,
                ]
            );

            return array_map(fn (array $row): PendingOutgoing => $this->decodePendingOutgoing($row), $rows);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function recordOutgoingTransmission(int $messageId, DateTimeImmutable $at): ?PendingOutgoing
    {
        return $this->writeTransaction(function () use ($messageId, $at): ?PendingOutgoing {
            $row = $this->fetchOne(
                self::SQL_SELECT_PENDING_OUTGOING,
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            if ($row === null) {
                return null;
            }

            $record         = $this->decodePendingOutgoing($row);
            $newState       = $record->state;
            $pubRecSequence = $record->pubRecSequence;

            if ($record->kind === OutgoingKind::PUBLISH) {
                if ($record->state === OutgoingState::QUEUED) {
                    $newState = $record instanceof PendingPublish && $record->qualityOfService === 2
                        ? OutgoingState::AWAITING_PUBREC
                        : OutgoingState::AWAITING_ACK;
                }
            } elseif ($record->state === OutgoingState::QUEUED) {
                $newState = OutgoingState::AWAITING_ACK;
            }

            $updated = $record->transition($newState, $record->sendAttempts + 1, $at, $pubRecSequence);

            $this->execute(
                'UPDATE pending_outgoing SET state = :state, send_attempts = :send_attempts, last_sent_at = :last_sent_at '
                . 'WHERE session_id = :session_id AND packet_id = :packet_id',
                [
                    'state'         => $updated->state->value,
                    'send_attempts' => $updated->sendAttempts,
                    'last_sent_at'  => $this->toStorageMicroseconds($updated->lastSentAt),
                    'session_id'    => $this->sessionId,
                    'packet_id'     => $messageId,
                ]
            );

            return $updated;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function markOutgoingPublishReceived(int $messageId, DateTimeImmutable $at): ?PendingPublish
    {
        return $this->writeTransaction(function () use ($messageId): ?PendingPublish {
            $row = $this->fetchOne(
                self::SQL_SELECT_PENDING_OUTGOING,
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            if ($row === null) {
                return null;
            }

            $record = $this->decodePendingOutgoing($row);

            if (!$record instanceof PendingPublish || $record->qualityOfService !== 2) {
                return null;
            }

            if ($record->state === OutgoingState::AWAITING_PUBCOMP) {
                return $record;
            }

            if ($record->state !== OutgoingState::AWAITING_PUBREC) {
                return null;
            }

            [, $nextSequence] = $this->loadSessionCounters();
            $pubRecSequence   = $nextSequence + 1;
            $updated          = $record->withPublishReceived($pubRecSequence);

            $this->execute(
                'UPDATE pending_outgoing SET state = :state, pubrec_sequence = :pubrec_sequence '
                . 'WHERE session_id = :session_id AND packet_id = :packet_id',
                [
                    'state'           => $updated->state->value,
                    'pubrec_sequence' => $pubRecSequence,
                    'session_id'      => $this->sessionId,
                    'packet_id'       => $messageId,
                ]
            );

            $this->execute(
                self::SQL_UPDATE_SESSION_NEXT_SEQUENCE,
                [
                    'next_sequence' => $pubRecSequence,
                    'updated_at'    => $this->nowMicroseconds(),
                    'session_id'    => $this->sessionId,
                ]
            );

            return $updated;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingOutgoing(
        int $messageId,
        ?OutgoingKind $expectedKind = null,
        ?OutgoingState $expectedState = null,
    ): ?PendingOutgoing
    {
        return $this->writeTransaction(function () use ($messageId, $expectedKind, $expectedState): ?PendingOutgoing {
            $row = $this->fetchOne(
                self::SQL_SELECT_PENDING_OUTGOING,
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            if ($row === null) {
                return null;
            }

            $record = $this->decodePendingOutgoing($row);

            if ($expectedKind !== null && $record->kind !== $expectedKind) {
                return null;
            }

            if ($expectedState !== null && $record->state !== $expectedState) {
                return null;
            }

            $this->deletePendingOutgoingRow($messageId);

            return $record;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function completeSubscribe(int $messageId, array $acceptedSubscriptions): ?PendingSubscribe
    {
        return $this->writeTransaction(function () use ($messageId, $acceptedSubscriptions): ?PendingSubscribe {
            $row = $this->fetchOne(
                self::SQL_SELECT_PENDING_OUTGOING,
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            if ($row === null) {
                return null;
            }

            $record = $this->decodePendingOutgoing($row);

            if (!$record instanceof PendingSubscribe) {
                return null;
            }

            $this->deletePendingOutgoingRow($messageId);

            [, $nextSequence] = $this->loadSessionCounters();

            foreach ($acceptedSubscriptions as $subscription) {
                $subscription = $this->validateSubscriptionRecord($subscription, 'Accepted subscriptions');
                $filter       = $subscription->topicFilter;
                $existing     = $this->fetchOne(
                    'SELECT source_sequence, provisional FROM subscriptions WHERE session_id = :session_id AND topic_filter = :topic_filter',
                    ['session_id' => $this->sessionId, 'topic_filter' => $filter]
                );

                $source = $existing !== null ? ($this->decodeNullableInt($existing, 'source_sequence') ?? 0) : 0;

                // Compare request sequences (not active ordering sequences). A late SUBACK for
                // an older request must not overwrite a record established by a newer request.
                if ($source > $record->sequence) {
                    continue;
                }

                $nextSequence++;
                $provisional = 0;

                if ($existing !== null) {
                    $provisional = $this->requireBool($existing, 'provisional') ? 1 : 0;
                }

                $this->upsertSubscriptionRow($subscription, $nextSequence, $provisional, $record->sequence);
            }

            $this->execute(
                self::SQL_UPDATE_SESSION_NEXT_SEQUENCE,
                [
                    'next_sequence' => $nextSequence,
                    'updated_at'    => $this->nowMicroseconds(),
                    'session_id'    => $this->sessionId,
                ]
            );

            return $record;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function completeUnsubscribe(int $messageId, array $keepTopicFilters = []): ?PendingUnsubscribe
    {
        return $this->writeTransaction(function () use ($messageId, $keepTopicFilters): ?PendingUnsubscribe {
            $row = $this->fetchOne(
                self::SQL_SELECT_PENDING_OUTGOING,
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            if ($row === null) {
                return null;
            }

            $record = $this->decodePendingOutgoing($row);

            if (!$record instanceof PendingUnsubscribe) {
                return null;
            }

            $this->deletePendingOutgoingRow($messageId);

            foreach ($record->topicFilters as $topicFilter) {
                if (in_array($topicFilter, $keepTopicFilters, true)) {
                    continue;
                }

                $this->execute(
                    self::SQL_DELETE_SUBSCRIPTION,
                    ['session_id' => $this->sessionId, 'topic_filter' => $topicFilter]
                );
            }

            return $record;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingOutgoing(): int
    {
        return $this->fetchCount(
            'SELECT COUNT(*) FROM pending_outgoing WHERE session_id = :session_id',
            ['session_id' => $this->sessionId]
        );
    }

    /**
     * {@inheritDoc}
     */
    public function insertPendingIncoming(PendingIncomingPublish $incoming): bool
    {
        $this->validatePendingIncoming($incoming);

        return $this->writeTransaction(function () use ($incoming): bool {
            $existing = $this->fetchOne(
                'SELECT 1 AS present FROM pending_incoming WHERE session_id = :session_id AND packet_id = :packet_id',
                ['session_id' => $this->sessionId, 'packet_id' => $incoming->messageId]
            );

            if ($existing !== null) {
                return false;
            }

            $message    = $incoming->message;
            $properties = $message->properties;

            $this->execute(
                'INSERT INTO pending_incoming (' . self::PENDING_INCOMING_COLUMNS . self::SQL_INSERT_VALUES . self::PENDING_INCOMING_VALUES . ')',
                [
                    'session_id'                   => $this->sessionId,
                    'packet_id'                    => $incoming->messageId,
                    'topic'                        => $message->topic,
                    'payload'                      => $message->payload,
                    'quality_of_service'           => $message->qualityOfService,
                    'duplicate'                    => $message->duplicate ? 1 : 0,
                    'retain'                       => $message->retain ? 1 : 0,
                    'payload_format_indicator'     => $properties->payloadFormatIndicator?->value,
                    'message_expiry_interval'      => $properties->messageExpiryInterval,
                    'content_type'                 => $properties->contentType,
                    'response_topic'               => $properties->responseTopic,
                    'correlation_data'             => $properties->correlationData,
                    'user_properties_json'         => $this->encodeUserProperties($properties->userProperties),
                    'topic_alias'                  => $properties->topicAlias,
                    'subscription_identifiers_json' => $this->encodeSubscriptionIdentifiers($properties->subscriptionIdentifiers),
                    'expires_at'                   => $this->toStorageMicroseconds($incoming->expiresAt),
                    'received_at'                  => $this->toStorageMicroseconds($incoming->receivedAt),
                    'message_packet_id'            => $message->packetId,
                ],
                ['payload', 'correlation_data']
            );

            $this->insertIncomingSubscriptions($incoming->messageId, $incoming->matchingSubscriptions);

            return true;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        if ($messageId <= 0 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            return null;
        }

        return $this->readTransaction(function () use ($messageId): ?PendingIncomingPublish {
            $row = $this->fetchOne(
                'SELECT * FROM pending_incoming WHERE session_id = :session_id AND packet_id = :packet_id',
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            return $row === null ? null : $this->decodePendingIncoming($row);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        return $this->writeTransaction(function () use ($messageId): ?PendingIncomingPublish {
            $row = $this->fetchOne(
                'SELECT * FROM pending_incoming WHERE session_id = :session_id AND packet_id = :packet_id',
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            if ($row === null) {
                return null;
            }

            $record = $this->decodePendingIncoming($row);

            $this->execute(
                'DELETE FROM pending_incoming_subscriptions WHERE session_id = :session_id AND packet_id = :packet_id',
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );
            $this->execute(
                'DELETE FROM pending_incoming WHERE session_id = :session_id AND packet_id = :packet_id',
                ['session_id' => $this->sessionId, 'packet_id' => $messageId]
            );

            return $record;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingIncoming(): int
    {
        return $this->fetchCount(
            'SELECT COUNT(*) FROM pending_incoming WHERE session_id = :session_id',
            ['session_id' => $this->sessionId]
        );
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptions(): array
    {
        $rows = $this->fetchAll(
            'SELECT * FROM subscriptions WHERE session_id = :session_id ORDER BY sequence ASC, topic_filter ASC',
            ['session_id' => $this->sessionId]
        );

        $subscriptions = [];

        foreach ($rows as $row) {
            $this->requireInt($row, 'sequence');
            $subscriptions[] = $this->decodeSubscriptionRow($row, 'active subscription');
        }

        return $subscriptions;
    }

    /**
     * {@inheritDoc}
     */
    public function upsertSubscription(SubscriptionRecord $subscription): void
    {
        $this->validateSubscriptionRecord($subscription, 'An active subscription');

        $this->writeTransaction(function () use ($subscription): void {
            $this->ensureSessionRow();

            $existing = $this->fetchOne(
                'SELECT provisional FROM subscriptions WHERE session_id = :session_id AND topic_filter = :topic_filter',
                ['session_id' => $this->sessionId, 'topic_filter' => $subscription->topicFilter]
            );

            [, $nextSequence] = $this->loadSessionCounters();
            $sequence         = $nextSequence + 1;
            $provisional      = 0;

            if ($existing !== null) {
                $provisional = $this->requireBool($existing, 'provisional') ? 1 : 0;
            }

            $this->upsertSubscriptionRow($subscription, $sequence, $provisional, null);

            $this->execute(
                self::SQL_UPDATE_SESSION_NEXT_SEQUENCE,
                [
                    'next_sequence' => $sequence,
                    'updated_at'    => $this->nowMicroseconds(),
                    'session_id'    => $this->sessionId,
                ]
            );
        });
    }

    /**
     * {@inheritDoc}
     */
    public function removeSubscription(string $topicFilter): bool
    {
        return $this->writeTransaction(function () use ($topicFilter): bool {
            $statement = $this->execute(
                self::SQL_DELETE_SUBSCRIPTION,
                ['session_id' => $this->sessionId, 'topic_filter' => $topicFilter]
            );

            return $statement->rowCount() > 0;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function countSubscriptions(): int
    {
        return $this->fetchCount(
            'SELECT COUNT(*) FROM subscriptions WHERE session_id = :session_id',
            ['session_id' => $this->sessionId]
        );
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptionSourceSequence(string $topicFilter): ?int
    {
        $row = $this->fetchOne(
            'SELECT source_sequence FROM subscriptions WHERE session_id = :session_id AND topic_filter = :topic_filter',
            ['session_id' => $this->sessionId, 'topic_filter' => $topicFilter]
        );

        if ($row === null) {
            return null;
        }

        return $this->decodeNullableInt($row, 'source_sequence');
    }

    /**
     * {@inheritDoc}
     */
    public function setSubscriptionProvisional(string $topicFilter, bool $provisional): void
    {
        $this->writeTransaction(function () use ($topicFilter, $provisional): void {
            $this->execute(
                'UPDATE subscriptions SET provisional = :provisional WHERE session_id = :session_id AND topic_filter = :topic_filter',
                [
                    'provisional'  => $provisional ? 1 : 0,
                    'session_id'   => $this->sessionId,
                    'topic_filter' => $topicFilter,
                ]
            );
        });
    }

    /**
     * {@inheritDoc}
     */
    public function isSubscriptionProvisional(string $topicFilter): bool
    {
        $row = $this->fetchOne(
            'SELECT provisional FROM subscriptions WHERE session_id = :session_id AND topic_filter = :topic_filter',
            ['session_id' => $this->sessionId, 'topic_filter' => $topicFilter]
        );

        if ($row === null) {
            return false;
        }

        return $this->requireBool($row, 'provisional');
    }

    /**
     * Configures the connection attributes and SQLite pragmas used by this repository.
     */
    private function configureConnection(int $busyTimeoutMs, string $synchronous): void
    {
        try {
            $driver = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (PDOException $exception) {
            throw $this->translatePdoException($exception);
        }

        if ($driver !== 'sqlite') {
            throw new RepositoryException(sprintf(
                'The SqliteRepository requires a PDO SQLite connection, but the connection uses the [%s] driver.',
                (string) $driver
            ));
        }

        try {
            $this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $this->connection->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
            $this->connection->exec('PRAGMA foreign_keys = ON');
            $this->connection->exec('PRAGMA busy_timeout = ' . $busyTimeoutMs);
            $this->connection->exec('PRAGMA synchronous = ' . $synchronous);

            $databases = $this->connection->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);

            foreach ($databases as $database) {
                if (($database['name'] ?? null) !== 'main') {
                    continue;
                }

                if (($database['file'] ?? '') !== '') {
                    $mode              = $this->connection->query('PRAGMA journal_mode = WAL')->fetchColumn();
                    $this->journalMode = is_string($mode) ? strtolower($mode) : 'delete';
                }

                break;
            }
        } catch (PDOException $exception) {
            throw $this->translatePdoException($exception);
        }
    }

    /**
     * Ensures the database schema is at the latest supported version, creating or migrating it atomically.
     *
     * @throws RepositoryException
     */
    private function migrateSchema(): void
    {
        $this->writeTransaction(function (): void {
            $schemaMeta = $this->fetchOne(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'schema_meta'"
            );

            $version = 0;

            if ($schemaMeta !== null) {
                $row = $this->fetchOne(
                    'SELECT value FROM schema_meta WHERE key = :key',
                    ['key' => 'schema_version']
                );

                if ($row !== null) {
                    $raw = $row['value'] ?? null;

                    if (!is_string($raw) || preg_match('/^(0|[1-9][0-9]*)$/', $raw) !== 1) {
                        throw new RepositoryException('Corrupt SQLite repository schema metadata: schema_version must be a non-negative integer.');
                    }

                    $version = (int) $raw;
                }
            }

            if ($version > self::SCHEMA_VERSION) {
                throw new RepositorySchemaMismatchException(self::SCHEMA_VERSION, $version);
            }

            if ($version < self::SCHEMA_VERSION) {
                $existingTables = $this->fetchAll(
                    "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' "
                    . "AND name <> 'schema_meta'"
                );

                if ($existingTables !== []) {
                    throw new RepositoryException(sprintf(
                        'Cannot initialize SQLite repository schema version [%d]: the database already contains '
                        . 'tables [%s] without a supported schema version.',
                        self::SCHEMA_VERSION,
                        implode(', ', array_column($existingTables, 'name'))
                    ));
                }

                $this->execute('CREATE TABLE IF NOT EXISTS schema_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');

                for ($target = $version + 1; $target <= self::SCHEMA_VERSION; $target++) {
                    foreach (self::MIGRATIONS[$target] ?? [] as $statement) {
                        $this->execute($statement);
                    }
                }

                $this->execute(
                    'INSERT OR REPLACE INTO schema_meta (key, value) VALUES (:key, :value)',
                    ['key' => 'schema_version', 'value' => (string) self::SCHEMA_VERSION]
                );
                $this->execute(
                    'INSERT OR IGNORE INTO schema_meta (key, value) VALUES (:key, :value)',
                    ['key' => 'created_with', 'value' => 'php-mqtt/client SqliteRepository']
                );
            }

            $this->assertSchemaIsCompatible();
        });
    }

    /**
     * Validates that all required tables, columns and triggers exist for the current schema version.
     *
     * @throws RepositoryException
     */
    private function assertSchemaIsCompatible(): void
    {
        $tables = array_column($this->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name');

        foreach (self::REQUIRED_TABLES as $requiredTable) {
            if (!in_array($requiredTable, $tables, true)) {
                throw new RepositoryException(sprintf(
                    'Corrupt SQLite repository schema: required table [%s] is missing for schema version [%d].',
                    $requiredTable,
                    self::SCHEMA_VERSION
                ));
            }
        }

        foreach (self::REQUIRED_COLUMNS as $table => $requiredColumns) {
            $columns = array_column($this->fetchAll('PRAGMA table_info(' . $table . ')'), 'name');

            foreach ($requiredColumns as $requiredColumn) {
                if (!in_array($requiredColumn, $columns, true)) {
                    throw new RepositoryException(sprintf(
                        'Corrupt SQLite repository schema: required column [%s.%s] is missing for schema version [%d].',
                        $table,
                        $requiredColumn,
                        self::SCHEMA_VERSION
                    ));
                }
            }
        }

        $triggers = array_column($this->fetchAll("SELECT name FROM sqlite_master WHERE type = 'trigger'"), 'name');

        foreach (self::REQUIRED_TRIGGERS as $requiredTrigger) {
            if (!in_array($requiredTrigger, $triggers, true)) {
                throw new RepositoryException(sprintf(
                    'Corrupt SQLite repository schema: required trigger [%s] is missing for schema version [%d].',
                    $requiredTrigger,
                    self::SCHEMA_VERSION
                ));
            }
        }
    }

    /**
     * Executes a callback inside one `BEGIN IMMEDIATE` write transaction and commits before returning.
     *
     * Any exception rolls the transaction back completely.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function writeTransaction(callable $callback): mixed
    {
        if ($this->inTransaction) {
            return $callback();
        }

        try {
            $this->beginStatement    ??= $this->connection->prepare('BEGIN IMMEDIATE');
            $this->commitStatement   ??= $this->connection->prepare('COMMIT');
            $this->rollbackStatement ??= $this->connection->prepare('ROLLBACK');

            $this->beginStatement->execute();
            $this->inTransaction = true;
        } catch (PDOException $exception) {
            throw $this->translatePdoException($exception);
        }

        try {
            $result = $callback();
            $this->commitStatement->execute();
            $this->inTransaction = false;

            return $result;
        } catch (\Throwable $exception) {
            if ($this->inTransaction) {
                try {
                    $this->rollbackStatement->execute();
                } catch (\Throwable) {
                    // The transaction is rolled back by SQLite as well when the connection closes.
                }

                $this->inTransaction = false;
            }

            if ($exception instanceof RepositoryException) {
                throw $exception;
            }

            if ($exception instanceof PDOException) {
                throw $this->translatePdoException($exception);
            }

            throw $exception;
        }
    }

    /**
     * Executes a callback inside a deferred read transaction so multi-row reads see one committed snapshot.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function readTransaction(callable $callback): mixed
    {
        if ($this->inTransaction || $this->inReadTransaction) {
            return $callback();
        }

        try {
            $this->beginReadStatement ??= $this->connection->prepare('BEGIN DEFERRED');
            $this->commitStatement    ??= $this->connection->prepare('COMMIT');
            $this->rollbackStatement  ??= $this->connection->prepare('ROLLBACK');

            $this->beginReadStatement->execute();
            $this->inReadTransaction = true;
        } catch (PDOException $exception) {
            throw $this->translatePdoException($exception);
        }

        try {
            $result = $callback();
            $this->commitStatement->execute();
            $this->inReadTransaction = false;

            return $result;
        } catch (\Throwable $exception) {
            if ($this->inReadTransaction) {
                try {
                    $this->rollbackStatement->execute();
                } catch (\Throwable) {
                    // SQLite also rolls back the read transaction when the connection closes.
                }

                $this->inReadTransaction = false;
            }

            if ($exception instanceof RepositoryException) {
                throw $exception;
            }

            if ($exception instanceof PDOException) {
                throw $this->translatePdoException($exception);
            }

            throw $exception;
        }
    }

    /**
     * Prepares and executes a statement with named parameters, translating PDO errors to repository exceptions.
     *
     * Parameters listed in `$binaryParameters` are bound as BLOBs so binary data is stored verbatim.
     *
     * @param array<string, mixed> $parameters
     * @param string[] $binaryParameters
     */
    private function execute(string $sql, array $parameters = [], array $binaryParameters = []): PDOStatement
    {
        try {
            $statement = $this->statements[$sql] ??= $this->connection->prepare($sql);

            foreach ($parameters as $name => $value) {
                if ($value === null) {
                    $statement->bindValue(':' . $name, null, PDO::PARAM_NULL);
                } elseif (in_array($name, $binaryParameters, true)) {
                    $statement->bindValue(':' . $name, $value, PDO::PARAM_LOB);
                } elseif (is_int($value)) {
                    $statement->bindValue(':' . $name, $value, PDO::PARAM_INT);
                } else {
                    $statement->bindValue(':' . $name, (string) $value, PDO::PARAM_STR);
                }
            }

            $statement->execute();
        } catch (PDOException $exception) {
            throw $this->translatePdoException($exception);
        }

        return $statement;
    }

    /**
     * Executes a query and returns the first row, or null when no row exists.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>|null
     */
    private function fetchOne(string $sql, array $parameters = []): ?array
    {
        $statement = $this->execute($sql, $parameters);
        $row       = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return $row === false ? null : $row;
    }

    /**
     * Executes a query and returns all rows.
     *
     * @param array<string, mixed> $parameters
     * @return array<int, array<string, mixed>>
     */
    private function fetchAll(string $sql, array $parameters = []): array
    {
        $statement = $this->execute($sql, $parameters);
        $rows      = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return $rows;
    }

    /**
     * Executes a COUNT query and returns the integer result.
     *
     * @param array<string, mixed> $parameters
     */
    private function fetchCount(string $sql, array $parameters = []): int
    {
        $statement = $this->execute($sql, $parameters);
        $value     = $statement->fetchColumn();
        $statement->closeCursor();

        if (!is_int($value) && !is_string($value)) {
            throw new RepositoryException('Corrupt SQLite repository state: count query returned no result.');
        }

        return (int) $value;
    }

    /**
     * Translates a PDO exception into a repository exception, distinguishing lock timeouts.
     */
    private function translatePdoException(PDOException $exception): RepositoryException
    {
        $driverCode = $exception->errorInfo[1] ?? null;
        $message    = strtolower($exception->getMessage());

        if ($driverCode === 5 || $driverCode === 6
            || str_contains($message, 'database is locked')
            || str_contains($message, 'database is busy')
            || str_contains($message, 'database table is locked')) {
            return new RepositoryLockedException(
                'The SQLite repository is locked by another writer and the busy timeout expired.',
                0,
                $exception
            );
        }

        return new RepositoryException('SQLite repository storage error: ' . $exception->getMessage(), 0, $exception);
    }

    /**
     * Returns the current UTC time in microseconds since the Unix epoch.
     */
    private function nowMicroseconds(): int
    {
        return UtcTime::fromUnixTimestamp(microtime(true))->toMicroseconds();
    }

    /**
     * Converts an optional UTC timestamp to storage microseconds.
     */
    private function toStorageMicroseconds(?DateTimeImmutable $dateTime): ?int
    {
        return $dateTime === null ? null : UtcTime::fromDateTimeImmutable($dateTime)->toMicroseconds();
    }

    /**
     * Converts optional storage microseconds back into a UTC DateTimeImmutable.
     */
    private function fromStorageMicroseconds(?int $microseconds): ?DateTimeImmutable
    {
        return $microseconds === null ? null : UtcTime::fromMicroseconds($microseconds)->toDateTimeImmutable();
    }

    /**
     * Creates the session row for this namespace when it does not exist yet.
     */
    private function ensureSessionRow(): void
    {
        $now = $this->nowMicroseconds();

        $this->execute(
            'INSERT OR IGNORE INTO sessions (session_id, created_at, updated_at) VALUES (:session_id, :created_at, :updated_at)',
            ['session_id' => $this->sessionId, 'created_at' => $now, 'updated_at' => $now]
        );
    }

    /**
     * Loads the raw session row for this namespace.
     *
     * @return array<string, mixed>|null
     */
    private function loadSessionRow(): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM sessions WHERE session_id = :session_id',
            ['session_id' => $this->sessionId]
        );
    }

    /**
     * Loads the persisted packet identifier cursor and next sequence for this namespace.
     *
     * @return array{0: int, 1: int}
     */
    private function loadSessionCounters(): array
    {
        $row = $this->loadSessionRow();

        if ($row === null) {
            return [0, 0];
        }

        return [$this->requireInt($row, 'packet_id_cursor'), $this->requireInt($row, 'next_sequence')];
    }

    /**
     * Loads the persisted packet identifier cursor and next sequence, creating the session row when absent.
     *
     * @return array{0: int, 1: int}
     */
    private function loadSessionCountersOrCreate(): array
    {
        $row = $this->loadSessionRow();

        if ($row !== null) {
            return [$this->requireInt($row, 'packet_id_cursor'), $this->requireInt($row, 'next_sequence')];
        }

        $now = $this->nowMicroseconds();
        $this->execute(
            'INSERT OR IGNORE INTO sessions (session_id, created_at, updated_at) VALUES (:session_id, :created_at, :updated_at)',
            ['session_id' => $this->sessionId, 'created_at' => $now, 'updated_at' => $now]
        );

        return [0, 0];
    }

    /**
     * Allocates the next free packet identifier and FIFO sequence and inserts the pending outgoing row.
     *
     * The identifier cursor wraps 1..65535; the insert uses `ON CONFLICT DO NOTHING` on the primary key so
     * a collision simply probes the next identifier without a separate query. The AFTER INSERT trigger
     * advances the persisted cursor and sequence atomically with the row insert.
     *
     * @param array<string, mixed> $fields Kind-specific column values; unspecified columns default to NULL/0.
     * @param string[] $binaryParameters Column names bound as BLOBs.
     * @return array{0: int, 1: int} The allocated packet identifier and sequence.
     * @throws RepositoryException When all 65535 packet identifiers are in use.
     */
    private function insertAllocatedPendingOutgoing(OutgoingKind $kind, array $fields, array $binaryParameters = []): array
    {
        [$cursor, $nextSequence] = $this->loadSessionCountersOrCreate();

        $sequence  = $nextSequence + 1;
        $candidate = $cursor;

        $defaults = [
            'session_id'               => $this->sessionId,
            'packet_id'                => 0,
            'kind'                     => $kind->value,
            'state'                    => OutgoingState::QUEUED->value,
            'sequence'                 => $sequence,
            'send_attempts'            => 0,
            'last_sent_at'             => null,
            'pubrec_sequence'          => null,
            'expires_at'               => null,
            'topic_name'               => null,
            'payload'                  => null,
            'quality_of_service'       => null,
            'retain'                   => null,
            'has_publish_options'      => 0,
            'payload_format_indicator' => null,
            'message_expiry_interval'  => null,
            'content_type'             => null,
            'response_topic'           => null,
            'correlation_data'         => null,
            'user_properties_json'     => null,
            'topic_alias'              => null,
            'unsubscribe_filters_json' => null,
        ];

        for ($attempt = 0; $attempt < self::MAX_PACKET_IDENTIFIER; $attempt++) {
            $candidate = $candidate >= self::MAX_PACKET_IDENTIFIER ? 1 : $candidate + 1;

            $parameters              = array_merge($defaults, $fields);
            $parameters['packet_id'] = $candidate;

            $statement = $this->execute(
                'INSERT INTO pending_outgoing (' . self::PENDING_OUTGOING_COLUMNS . self::SQL_INSERT_VALUES . self::PENDING_OUTGOING_VALUES . ') '
                . 'ON CONFLICT (session_id, packet_id) DO NOTHING',
                $parameters,
                $binaryParameters
            );

            if ($statement->rowCount() > 0) {
                return [$candidate, $sequence];
            }
        }

        throw new RepositoryException('No more message identifiers available. The queue is full.');
    }

    /**
     * Determines whether the namespace has no durable wire state at all.
     */
    private function hasEmptySessionState(): bool
    {
        [$cursor, $nextSequence] = $this->loadSessionCounters();

        if ($cursor !== 0 || $nextSequence !== 0) {
            return false;
        }

        foreach (['pending_outgoing', 'pending_incoming', 'subscriptions'] as $table) {
            $row = $this->fetchOne(
                sprintf('SELECT 1 AS present FROM %s WHERE session_id = :session_id LIMIT 1', $table),
                ['session_id' => $this->sessionId]
            );

            if ($row !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Deletes all pending outgoing records (and their child rows) for this namespace.
     */
    private function deletePendingOutgoingRows(): void
    {
        $this->execute(
            'DELETE FROM pending_outgoing_subscriptions WHERE session_id = :session_id',
            ['session_id' => $this->sessionId]
        );
        $this->execute(
            'DELETE FROM pending_outgoing WHERE session_id = :session_id',
            ['session_id' => $this->sessionId]
        );
    }

    /**
     * Deletes one pending outgoing record (and its child rows) for this namespace.
     */
    private function deletePendingOutgoingRow(int $messageId): void
    {
        $this->execute(
            'DELETE FROM pending_outgoing_subscriptions WHERE session_id = :session_id AND packet_id = :packet_id',
            ['session_id' => $this->sessionId, 'packet_id' => $messageId]
        );
        $this->execute(
            'DELETE FROM pending_outgoing WHERE session_id = :session_id AND packet_id = :packet_id',
            ['session_id' => $this->sessionId, 'packet_id' => $messageId]
        );
    }

    /**
     * Deletes all pending incoming records (and their child rows) for this namespace.
     */
    private function deletePendingIncomingRows(): void
    {
        $this->execute(
            'DELETE FROM pending_incoming_subscriptions WHERE session_id = :session_id',
            ['session_id' => $this->sessionId]
        );
        $this->execute(
            'DELETE FROM pending_incoming WHERE session_id = :session_id',
            ['session_id' => $this->sessionId]
        );
    }

    /**
     * Inserts the subscription records of a pending SUBSCRIBE in packet index order.
     *
     * @param SubscriptionRecord[] $subscriptions
     */
    private function insertPendingSubscriptions(int $messageId, array $subscriptions): void
    {
        foreach (array_values($subscriptions) as $position => $subscription) {
            $this->execute(
                'INSERT INTO pending_outgoing_subscriptions ('
                . self::SUBSCRIPTION_COLUMNS . self::SQL_INSERT_VALUES . self::SUBSCRIPTION_VALUES . ')',
                $this->subscriptionParameters($subscription, [
                    'session_id' => $this->sessionId,
                    'packet_id'  => $messageId,
                    'position'   => $position,
                ])
            );
        }
    }

    /**
     * Inserts the subscription snapshot of a pending incoming PUBLISH in packet index order.
     *
     * @param SubscriptionRecord[] $subscriptions
     */
    private function insertIncomingSubscriptions(int $messageId, array $subscriptions): void
    {
        foreach (array_values($subscriptions) as $position => $subscription) {
            $this->execute(
                'INSERT INTO pending_incoming_subscriptions ('
                . self::SUBSCRIPTION_COLUMNS . self::SQL_INSERT_VALUES . self::SUBSCRIPTION_VALUES . ')',
                $this->subscriptionParameters($subscription, [
                    'session_id' => $this->sessionId,
                    'packet_id'  => $messageId,
                    'position'   => $position,
                ])
            );
        }
    }

    /**
     * Builds the named parameter array for a subscription row.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function subscriptionParameters(SubscriptionRecord $subscription, array $extra = []): array
    {
        return array_merge($extra, [
            'topic_filter'            => $subscription->topicFilter,
            'quality_of_service'      => $subscription->qualityOfService,
            'subscription_identifier' => $subscription->subscriptionIdentifier,
            'no_local'                => $subscription->noLocal ? 1 : 0,
            'retain_as_published'     => $subscription->retainAsPublished ? 1 : 0,
            'retain_handling'         => $subscription->retainHandling->value,
            'user_properties_json'    => $this->encodeUserProperties($subscription->userProperties),
        ]);
    }

    /**
     * Inserts or replaces an active subscription row while preserving its provisional flag.
     */
    private function upsertSubscriptionRow(SubscriptionRecord $subscription, int $sequence, int $provisional, ?int $sourceSequence): void
    {
        $existing = $this->fetchOne(
            'SELECT 1 AS present FROM subscriptions WHERE session_id = :session_id AND topic_filter = :topic_filter',
            ['session_id' => $this->sessionId, 'topic_filter' => $subscription->topicFilter]
        );

        if ($existing !== null) {
            $this->execute(
                self::SQL_DELETE_SUBSCRIPTION,
                ['session_id' => $this->sessionId, 'topic_filter' => $subscription->topicFilter]
            );
        }

        $this->execute(
            'INSERT INTO subscriptions (session_id, topic_filter, sequence, quality_of_service, subscription_identifier, '
            . 'no_local, retain_as_published, retain_handling, user_properties_json, source_sequence, provisional' . self::SQL_INSERT_VALUES
            . ':session_id, :topic_filter, :sequence, :quality_of_service, :subscription_identifier, :no_local, '
            . ':retain_as_published, :retain_handling, :user_properties_json, :source_sequence, :provisional)',
            array_merge($this->subscriptionParameters($subscription, ['session_id' => $this->sessionId]), [
                'sequence'        => $sequence,
                'source_sequence' => $sourceSequence,
                'provisional'     => $provisional,
            ])
        );
    }

    /**
     * Validates a quality-of-service value before it is stored.
     *
     * @throws \InvalidArgumentException
     */
    private function validateQualityOfService(int $qualityOfService, string $context): void
    {
        if (!in_array($qualityOfService, [0, 1, 2], true)) {
            throw new \InvalidArgumentException(sprintf(
                '%s quality of service must be 0, 1 or 2; got %d.',
                $context,
                $qualityOfService
            ));
        }
    }

    /**
     * Validates a subscription record before it is stored.
     *
     * @throws \InvalidArgumentException
     */
    private function validateSubscriptionRecord(mixed $subscription, string $context): SubscriptionRecord
    {
        if (!$subscription instanceof SubscriptionRecord) {
            throw new \InvalidArgumentException(sprintf('%s may only contain SubscriptionRecord instances.', $context));
        }

        $this->validateQualityOfService($subscription->qualityOfService, $context . ' subscription');

        if ($subscription->subscriptionIdentifier !== null
            && ($subscription->subscriptionIdentifier < 1 || $subscription->subscriptionIdentifier > 268_435_455)
        ) {
            throw new \InvalidArgumentException(sprintf(
                '%s subscription identifier must be between 1 and 268435455; got %d.',
                $context,
                $subscription->subscriptionIdentifier
            ));
        }

        foreach ($subscription->userProperties as $userProperty) {
            if (!$userProperty instanceof UserProperty) {
                throw new \InvalidArgumentException(sprintf('%s user properties must be UserProperty instances.', $context));
            }
        }

        return $subscription;
    }

    /**
     * Validates a pending incoming publish before its row and subscription snapshot are stored.
     *
     * @throws \InvalidArgumentException
     */
    private function validatePendingIncoming(PendingIncomingPublish $incoming): void
    {
        if ($incoming->messageId < 1 || $incoming->messageId > self::MAX_PACKET_IDENTIFIER) {
            throw new \InvalidArgumentException(sprintf(
                'A pending incoming packet identifier must be between 1 and %d; got %d.',
                self::MAX_PACKET_IDENTIFIER,
                $incoming->messageId
            ));
        }

        $this->validateQualityOfService($incoming->message->qualityOfService, 'A pending incoming PUBLISH');

        $messagePacketId = $incoming->message->packetId;

        if ($messagePacketId !== null && ($messagePacketId < 1 || $messagePacketId > self::MAX_PACKET_IDENTIFIER)) {
            throw new \InvalidArgumentException(sprintf(
                'A pending incoming PUBLISH packet identifier must be between 1 and %d; got %d.',
                self::MAX_PACKET_IDENTIFIER,
                $messagePacketId
            ));
        }

        foreach ($incoming->matchingSubscriptions as $subscription) {
            $this->validateSubscriptionRecord($subscription, 'A pending incoming subscription snapshot');
        }
    }

    /**
     * Reconstructs immutable session metadata from a sessions row.
     *
     * @param array<string, mixed>|null $row
     * @throws RepositoryException
     */
    private function decodeSessionMetadata(?array $row): ?SessionMetadata
    {
        if ($row === null || ($row['protocol_family'] ?? null) === null) {
            return null;
        }

        try {
            $family = ProtocolFamily::from($this->requireString($row, 'protocol_family'));
        } catch (\ValueError) {
            throw new RepositoryException('Corrupt SQLite repository row: sessions.protocol_family is not a valid protocol family.');
        }

        $descriptor = new SessionDescriptor(
            protocolFamily: $family,
            protocolVersion: $this->requireString($row, 'protocol_version'),
            clientId: $this->requireString($row, 'client_id'),
            serverIdentity: $this->requireString($row, 'server_identity')
        );

        return new SessionMetadata(
            descriptor: $descriptor,
            sessionExpiryInterval: $this->decodeNullableInt($row, 'session_expiry_interval'),
            sessionExpiresAt: $this->fromStorageMicroseconds($this->decodeNullableInt($row, 'session_expires_at')),
            lastConnectedAt: $this->fromStorageMicroseconds($this->decodeNullableInt($row, 'last_connected_at'))
        );
    }

    /**
     * Reconstructs an immutable pending outgoing record from a pending_outgoing row and its child rows.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function decodePendingOutgoing(array $row): PendingOutgoing
    {
        $messageId = $this->requireInt($row, 'packet_id');

        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: packet_id [%d] is out of range.', $messageId));
        }

        try {
            $kind = OutgoingKind::from($this->requireString($row, 'kind'));
        } catch (\ValueError) {
            throw new RepositoryException('Corrupt SQLite repository row: pending_outgoing.kind is not a valid outgoing kind.');
        }

        try {
            $state = OutgoingState::from($this->requireString($row, 'state'));
        } catch (\ValueError) {
            throw new RepositoryException('Corrupt SQLite repository row: pending_outgoing.state is not a valid outgoing state.');
        }

        $sequence     = $this->requireInt($row, 'sequence');
        $sendAttempts = $this->requireInt($row, 'send_attempts');

        if ($sequence < 1 || $sendAttempts < 0) {
            throw new RepositoryException('Corrupt SQLite repository row: pending_outgoing sequence or send_attempts is out of range.');
        }

        $lastSentAt     = $this->fromStorageMicroseconds($this->decodeNullableInt($row, 'last_sent_at'));
        $pubRecSequence = $this->decodeNullableInt($row, 'pubrec_sequence');
        $expiresAt      = $this->fromStorageMicroseconds($this->decodeNullableInt($row, 'expires_at'));

        if ($pubRecSequence !== null && $pubRecSequence < 1) {
            throw new RepositoryException('Corrupt SQLite repository row: pubrec_sequence is out of range.');
        }

        try {
            if ($kind === OutgoingKind::PUBLISH) {
                return $this->decodePendingPublish($row, $messageId, $state, [
                    'sequence'        => $sequence,
                    'send_attempts'   => $sendAttempts,
                    'last_sent_at'    => $lastSentAt,
                    'pubrec_sequence' => $pubRecSequence,
                    'expires_at'      => $expiresAt,
                ]);
            }

            if ($kind === OutgoingKind::SUBSCRIBE) {
                $this->assertPendingOutgoingColumnsEmpty($row, array_merge(self::NON_PUBLISH_COLUMNS, ['unsubscribe_filters_json']));

                if (!in_array($state, [OutgoingState::QUEUED, OutgoingState::AWAITING_ACK], true) || $pubRecSequence !== null) {
                    throw new RepositoryException('Corrupt SQLite repository row: pending SUBSCRIBE has an invalid state.');
                }

                return new PendingSubscribe(
                    messageId: $messageId,
                    state: $state,
                    sequence: $sequence,
                    sendAttempts: $sendAttempts,
                    lastSentAt: $lastSentAt,
                    subscriptions: $this->loadPendingSubscriptions('pending_outgoing_subscriptions', $messageId)
                );
            }

            $this->assertPendingOutgoingColumnsEmpty($row, array_values(array_diff(self::NON_PUBLISH_COLUMNS, ['user_properties_json'])));

            if (!in_array($state, [OutgoingState::QUEUED, OutgoingState::AWAITING_ACK], true) || $pubRecSequence !== null) {
                throw new RepositoryException('Corrupt SQLite repository row: pending UNSUBSCRIBE has an invalid state.');
            }

            $filters = $this->decodeTopicFilters($row['unsubscribe_filters_json'] ?? null);

            return new PendingUnsubscribe(
                messageId: $messageId,
                state: $state,
                sequence: $sequence,
                sendAttempts: $sendAttempts,
                lastSentAt: $lastSentAt,
                topicFilters: $filters,
                userProperties: $this->decodeUserProperties($this->decodeNullableString($row, 'user_properties_json'), 'pending unsubscribe')
            );
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException('Corrupt SQLite repository row: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Reconstructs a pending PUBLISH record from its pending_outgoing row.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $context
     * @throws RepositoryException
     */
    private function decodePendingPublish(
        array $row,
        int $messageId,
        OutgoingState $state,
        array $context,
    ): PendingPublish
    {
        $sequence       = $context['sequence'];
        $sendAttempts   = $context['send_attempts'];
        $lastSentAt     = $context['last_sent_at'];
        $pubRecSequence = $context['pubrec_sequence'];
        $expiresAt      = $context['expires_at'];

        if (($row['unsubscribe_filters_json'] ?? null) !== null) {
            throw new RepositoryException('Corrupt SQLite repository row: pending PUBLISH carries unsubscribe filters.');
        }

        $topicName = $this->requireString($row, 'topic_name');
        $payload   = $this->requireString($row, 'payload');
        $qos       = $this->requireInt($row, 'quality_of_service');
        $retain    = $this->requireBool($row, 'retain');

        if ($qos < 0 || $qos > 2) {
            throw new RepositoryException('Corrupt SQLite repository row: pending PUBLISH quality_of_service is out of range.');
        }

        $allowedStates = $qos === 2
            ? [OutgoingState::QUEUED, OutgoingState::AWAITING_PUBREC, OutgoingState::AWAITING_PUBCOMP]
            : [OutgoingState::QUEUED, OutgoingState::AWAITING_ACK];

        if (!in_array($state, $allowedStates, true)) {
            throw new RepositoryException('Corrupt SQLite repository row: pending PUBLISH state does not match its quality of service.');
        }

        if ($state === OutgoingState::AWAITING_PUBCOMP && $pubRecSequence === null) {
            throw new RepositoryException('Corrupt SQLite repository row: pending PUBLISH in AWAITING_PUBCOMP has no pubrec_sequence.');
        }

        if ($state !== OutgoingState::AWAITING_PUBCOMP && $pubRecSequence !== null) {
            throw new RepositoryException('Corrupt SQLite repository row: pending PUBLISH has a pubrec_sequence in an invalid state.');
        }

        $hasOptions = $this->requireBool($row, 'has_publish_options');
        $options    = $hasOptions ? $this->decodePublishOptions($row) : null;

        if (!$hasOptions) {
            foreach (self::PUBLISH_OPTION_COLUMNS as $column) {
                if (($row[$column] ?? null) !== null) {
                    throw new RepositoryException(sprintf(
                        'Corrupt SQLite repository row: pending PUBLISH has option column [%s] set without publish options.',
                        $column
                    ));
                }
            }
        }

        return new PendingPublish(
            messageId: $messageId,
            state: $state,
            sequence: $sequence,
            sendAttempts: $sendAttempts,
            lastSentAt: $lastSentAt,
            pubRecSequence: $pubRecSequence,
            topicName: $topicName,
            payload: $payload,
            qualityOfService: $qos,
            retain: $retain,
            publishOptions: $options,
            expiresAt: $expiresAt
        );
    }

    /**
     * Reconstructs PublishOptions from pending_outgoing option columns.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function decodePublishOptions(array $row): PublishOptions
    {
        $payloadFormatIndicator = null;

        if (($row['payload_format_indicator'] ?? null) !== null) {
            $raw                    = $this->requireInt($row, 'payload_format_indicator');
            $payloadFormatIndicator = PayloadFormatIndicator::tryFrom($raw);

            if ($payloadFormatIndicator === null) {
                throw new RepositoryException('Corrupt SQLite repository row: payload_format_indicator is not a valid value.');
            }
        }

        $messageExpiryInterval = $this->decodeNullableInt($row, 'message_expiry_interval');

        if ($messageExpiryInterval !== null && ($messageExpiryInterval < 0 || $messageExpiryInterval > 4_294_967_295)) {
            throw new RepositoryException('Corrupt SQLite repository row: message_expiry_interval is out of range.');
        }

        return new PublishOptions(
            payloadFormatIndicator: $payloadFormatIndicator,
            messageExpiryInterval: $messageExpiryInterval,
            contentType: $this->decodeNullableString($row, 'content_type'),
            responseTopic: $this->decodeNullableString($row, 'response_topic'),
            correlationData: $this->decodeNullableString($row, 'correlation_data'),
            userProperties: $this->decodeUserProperties($this->decodeNullableString($row, 'user_properties_json'), 'pending publish options'),
            topicAlias: $this->decodeNullableInt($row, 'topic_alias')
        );
    }

    /**
     * Reconstructs an immutable pending incoming record from a pending_incoming row and its child rows.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function decodePendingIncoming(array $row): PendingIncomingPublish
    {
        $messageId = $this->requireInt($row, 'packet_id');

        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: packet_id [%d] is out of range.', $messageId));
        }

        try {
            $properties = $this->decodePublishProperties($row);
            $message    = new ReceivedMessage(
                topic: $this->requireString($row, 'topic'),
                payload: $this->requireString($row, 'payload'),
                qualityOfService: $this->requireInt($row, 'quality_of_service'),
                duplicate: $this->requireBool($row, 'duplicate'),
                retain: $this->requireBool($row, 'retain'),
                packetId: $this->decodeNullableInt($row, 'message_packet_id'),
                properties: $properties
            );

            return new PendingIncomingPublish(
                messageId: $messageId,
                message: $message,
                expiresAt: $this->fromStorageMicroseconds($this->decodeNullableInt($row, 'expires_at')),
                matchingSubscriptions: $this->loadPendingSubscriptions('pending_incoming_subscriptions', $messageId),
                receivedAt: $this->fromStorageMicroseconds($this->requireInt($row, 'received_at'))
            );
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException('Corrupt SQLite repository row: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Reconstructs PublishProperties from pending_incoming option columns.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function decodePublishProperties(array $row): PublishProperties
    {
        $payloadFormatIndicator = null;

        if (($row['payload_format_indicator'] ?? null) !== null) {
            $payloadFormatIndicator = PayloadFormatIndicator::tryFrom($this->requireInt($row, 'payload_format_indicator'));

            if ($payloadFormatIndicator === null) {
                throw new RepositoryException('Corrupt SQLite repository row: payload_format_indicator is not a valid value.');
            }
        }

        $messageExpiryInterval = $this->decodeNullableInt($row, 'message_expiry_interval');

        if ($messageExpiryInterval !== null && ($messageExpiryInterval < 0 || $messageExpiryInterval > 4_294_967_295)) {
            throw new RepositoryException('Corrupt SQLite repository row: message_expiry_interval is out of range.');
        }

        return new PublishProperties(
            payloadFormatIndicator: $payloadFormatIndicator,
            messageExpiryInterval: $messageExpiryInterval,
            contentType: $this->decodeNullableString($row, 'content_type'),
            responseTopic: $this->decodeNullableString($row, 'response_topic'),
            correlationData: $this->decodeNullableString($row, 'correlation_data'),
            userProperties: $this->decodeUserProperties($this->decodeNullableString($row, 'user_properties_json'), 'pending incoming properties'),
            topicAlias: $this->decodeNullableInt($row, 'topic_alias'),
            subscriptionIdentifiers: $this->decodeSubscriptionIdentifiers($row['subscription_identifiers_json'] ?? null)
        );
    }

    /**
     * Loads the ordered subscription snapshot of a pending outgoing or pending incoming record.
     *
     * @param 'pending_outgoing_subscriptions'|'pending_incoming_subscriptions' $table
     * @return SubscriptionRecord[]
     * @throws RepositoryException
     */
    private function loadPendingSubscriptions(string $table, int $messageId): array
    {
        $rows = $this->fetchAll(
            sprintf('SELECT * FROM %s WHERE session_id = :session_id AND packet_id = :packet_id ORDER BY position ASC', $table),
            ['session_id' => $this->sessionId, 'packet_id' => $messageId]
        );

        $subscriptions = [];
        $expected      = 0;

        foreach ($rows as $row) {
            $position = $this->requireInt($row, 'position');

            if ($position !== $expected) {
                throw new RepositoryException('Corrupt SQLite repository row: subscription position gap in pending record.');
            }

            $subscriptions[] = $this->decodeSubscriptionRow($row, 'pending subscription');
            $expected++;
        }

        return $subscriptions;
    }

    /**
     * Reconstructs a SubscriptionRecord from a subscription row.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function decodeSubscriptionRow(array $row, string $context): SubscriptionRecord
    {
        $qualityOfService = $this->requireInt($row, 'quality_of_service');

        if ($qualityOfService < 0 || $qualityOfService > 2) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: %s quality_of_service is out of range.', $context));
        }

        $subscriptionIdentifier = $this->decodeNullableInt($row, 'subscription_identifier');

        if ($subscriptionIdentifier !== null && ($subscriptionIdentifier < 1 || $subscriptionIdentifier > 268_435_455)) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: %s subscription_identifier is out of range.', $context));
        }

        $retainHandling = RetainHandling::tryFrom($this->requireInt($row, 'retain_handling'));

        if ($retainHandling === null) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: %s retain_handling is not a valid value.', $context));
        }

        return new SubscriptionRecord(
            topicFilter: $this->requireString($row, 'topic_filter'),
            qualityOfService: $qualityOfService,
            subscriptionIdentifier: $subscriptionIdentifier,
            userProperties: $this->decodeUserProperties($this->decodeNullableString($row, 'user_properties_json'), $context),
            noLocal: $this->requireBool($row, 'no_local'),
            retainAsPublished: $this->requireBool($row, 'retain_as_published'),
            retainHandling: $retainHandling
        );
    }

    /**
     * Encodes a list of user properties as a JSON array of `[name, value]` pairs.
     *
     * @param UserProperty[] $properties
     * @throws RepositoryException
     */
    private function encodeUserProperties(array $properties): ?string
    {
        if ($properties === []) {
            return null;
        }

        $pairs = [];

        foreach ($properties as $property) {
            if (!$property instanceof UserProperty) {
                throw new \InvalidArgumentException('User properties must be UserProperty instances.');
            }

            $pairs[] = [$property->name, $property->value];
        }

        try {
            return json_encode($pairs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new RepositoryException('Could not encode user properties for storage.', 0, $exception);
        }
    }

    /**
     * Decodes user properties stored as a JSON array of `[name, value]` pairs.
     *
     * @return UserProperty[]
     * @throws RepositoryException
     */
    private function decodeUserProperties(?string $json, string $context): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: %s user properties are not valid JSON.', $context), 0, $exception);
        }

        if (!is_array($data) || !array_is_list($data)) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: %s user properties must be a list.', $context));
        }

        $properties = [];

        foreach ($data as $entry) {
            if (!is_array($entry) || !array_is_list($entry) || count($entry) !== 2 || !is_string($entry[0]) || !is_string($entry[1])) {
                throw new RepositoryException(sprintf('Corrupt SQLite repository row: %s user property entry is malformed.', $context));
            }

            try {
                $properties[] = new UserProperty($entry[0], $entry[1]);
            } catch (\InvalidArgumentException $exception) {
                throw new RepositoryException(sprintf('Corrupt SQLite repository row: %s user property is invalid.', $context), 0, $exception);
            }
        }

        return $properties;
    }

    /**
     * Encodes subscription identifiers as a JSON array of integers.
     *
     * @param int[] $identifiers
     * @throws RepositoryException
     */
    private function encodeSubscriptionIdentifiers(array $identifiers): ?string
    {
        if ($identifiers === []) {
            return null;
        }

        foreach ($identifiers as $identifier) {
            if (!is_int($identifier)) {
                throw new \InvalidArgumentException('Subscription identifiers must be integers.');
            }
        }

        try {
            return json_encode(array_values($identifiers), JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RepositoryException('Could not encode subscription identifiers for storage.', 0, $exception);
        }
    }

    /**
     * Decodes subscription identifiers stored as a JSON array of integers.
     *
     * @return int[]
     * @throws RepositoryException
     */
    private function decodeSubscriptionIdentifiers(mixed $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        if (!is_string($json)) {
            throw new RepositoryException('Corrupt SQLite repository row: subscription identifiers are not a JSON string.');
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RepositoryException('Corrupt SQLite repository row: subscription identifiers are not valid JSON.', 0, $exception);
        }

        if (!is_array($data) || !array_is_list($data)) {
            throw new RepositoryException('Corrupt SQLite repository row: subscription identifiers must be a list.');
        }

        $identifiers = [];

        foreach ($data as $identifier) {
            if (!is_int($identifier) || $identifier < 1 || $identifier > 268_435_455) {
                throw new RepositoryException('Corrupt SQLite repository row: subscription identifier is out of range.');
            }

            $identifiers[] = $identifier;
        }

        return $identifiers;
    }

    /**
     * Decodes the topic filters of a pending UNSUBSCRIBE from their JSON column.
     *
     * @return string[]
     * @throws RepositoryException
     */
    private function decodeTopicFilters(mixed $json): array
    {
        if (!is_string($json)) {
            throw new RepositoryException('Corrupt SQLite repository row: pending UNSUBSCRIBE has no topic filter list.');
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RepositoryException('Corrupt SQLite repository row: pending UNSUBSCRIBE topic filters are not valid JSON.', 0, $exception);
        }

        if (!is_array($data) || !array_is_list($data)) {
            throw new RepositoryException('Corrupt SQLite repository row: pending UNSUBSCRIBE topic filters must be a list.');
        }

        $filters = [];

        foreach ($data as $filter) {
            if (!is_string($filter)) {
                throw new RepositoryException('Corrupt SQLite repository row: pending UNSUBSCRIBE topic filter must be a string.');
            }

            $filters[] = $filter;
        }

        return $filters;
    }

    /**
     * Ensures that the given pending_outgoing columns are all NULL.
     *
     * @param array<string, mixed> $row
     * @param string[] $columns
     * @throws RepositoryException
     */
    private function assertPendingOutgoingColumnsEmpty(array $row, array $columns): void
    {
        foreach ($columns as $column) {
            if (($row[$column] ?? null) !== null) {
                throw new RepositoryException(sprintf(
                    'Corrupt SQLite repository row: pending_outgoing column [%s] must be NULL for this kind.',
                    $column
                ));
            }
        }
    }

    /**
     * Requires an integer value in a fetched row.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function requireInt(array $row, string $column): int
    {
        $value = $row[$column] ?? null;

        if (!is_int($value)) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: column [%s] must be an integer.', $column));
        }

        return $value;
    }

    /**
     * Decodes an optional integer value in a fetched row.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function decodeNullableInt(array $row, string $column): ?int
    {
        $value = $row[$column] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_int($value)) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: column [%s] must be an integer or NULL.', $column));
        }

        return $value;
    }

    /**
     * Requires a boolean value stored as 0/1 in a fetched row.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function requireBool(array $row, string $column): bool
    {
        $value = $row[$column] ?? null;

        if ($value === 0) {
            return false;
        }

        if ($value === 1) {
            return true;
        }

        throw new RepositoryException(sprintf('Corrupt SQLite repository row: column [%s] must be 0 or 1.', $column));
    }

    /**
     * Requires a string value in a fetched row.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function requireString(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        if (!is_string($value)) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: column [%s] must be a string.', $column));
        }

        return $value;
    }

    /**
     * Decodes an optional string value in a fetched row.
     *
     * @param array<string, mixed> $row
     * @throws RepositoryException
     */
    private function decodeNullableString(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new RepositoryException(sprintf('Corrupt SQLite repository row: column [%s] must be a string or NULL.', $column));
        }

        return $value;
    }
}
