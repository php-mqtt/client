<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\Protocol\Session;

/**
 * MQTT 5 protocol session and connection state.
 *
 * A fresh session is created for every connection attempt. Negotiated values
 * from the CONNACK packet live in {@see ConnectionInfo} and never mutate the
 * immutable user-provided connection settings. Connection-scoped state such as
 * topic alias mappings and in-flight publish quotas is also kept here and is
 * cleared on every disconnect and reset.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5Session implements Session
{
    private ?ConnectionInfo $connectionInfo = null;

    private bool $connected = false;

    private int $lastPacketIdentifier = 0;

    private int $inboundTopicAliasMaximum = 0;

    /** @var array<int, string> */
    private array $inboundTopicAliases = [];

    /** @var array<int, string> */
    private array $outboundTopicAliases = [];

    /** @var array<string, array<int, true>> */
    private array $outboundTopicAliasesByTopic = [];

    /** @var array<int, true> */
    private array $automaticOutboundTopicAliases = [];

    /** @var array<int, int> */
    private array $outboundTopicAliasLruPrevious = [];

    /** @var array<int, int> */
    private array $outboundTopicAliasLruNext = [];

    private int $outboundTopicAliasLruHead = 0;

    private int $outboundTopicAliasLruTail = 0;

    private int $nextUnusedOutboundTopicAlias = 1;

    private bool $outboundTopicAliasAllocationExhausted = false;

    /** @var array<int, true> */
    private array $inFlightPublishIds = [];

    /** @var array<int, true> */
    private array $inFlightPubRelIds = [];

    private int $inboundReceiveMaximum = 65535;

    /**
     * {@inheritDoc}
     */
    public function getConnectionInfo(): ?ConnectionInfo
    {
        return $this->connectionInfo;
    }

    /**
     * {@inheritDoc}
     */
    public function setConnectionInfo(ConnectionInfo $connectionInfo): void
    {
        $this->connectionInfo = $connectionInfo;
    }

    /**
     * {@inheritDoc}
     */
    public function isConnected(): bool
    {
        return $this->connected;
    }

    /**
     * {@inheritDoc}
     */
    public function markConnected(): void
    {
        $this->connected = true;
    }

    /**
     * {@inheritDoc}
     */
    public function markDisconnected(): void
    {
        $this->connected = false;

        $this->clearConnectionScopedState();
    }

    /**
     * {@inheritDoc}
     */
    public function nextPacketIdentifier(): int
    {
        $this->lastPacketIdentifier = $this->lastPacketIdentifier >= 65535
            ? 1
            : $this->lastPacketIdentifier + 1;

        return $this->lastPacketIdentifier;
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->connectionInfo           = null;
        $this->connected                = false;
        $this->lastPacketIdentifier     = 0;
        $this->inboundTopicAliasMaximum = 0;
        $this->inboundReceiveMaximum    = 65535;

        $this->clearConnectionScopedState();
    }

    /**
     * Sets the maximum topic alias the client accepts from the broker (CONNECT Topic Alias Maximum).
     */
    public function setInboundTopicAliasMaximum(int $maximum): void
    {
        $this->inboundTopicAliasMaximum = $maximum;
    }

    /**
     * Returns the maximum topic alias the client accepts from the broker.
     */
    public function getInboundTopicAliasMaximum(): int
    {
        return $this->inboundTopicAliasMaximum;
    }

    /**
     * Sets the maximum number of unacknowledged inbound QoS 1/2 PUBLISH packets (CONNECT Receive Maximum).
     */
    public function setInboundReceiveMaximum(int $maximum): void
    {
        $this->inboundReceiveMaximum = $maximum;
    }

    /**
     * Returns the maximum number of unacknowledged inbound QoS 1/2 PUBLISH packets.
     */
    public function getInboundReceiveMaximum(): int
    {
        return $this->inboundReceiveMaximum;
    }

    /**
     * Registers or replaces a broker-to-client topic alias mapping.
     */
    public function registerInboundTopicAlias(int $alias, string $topic): void
    {
        $this->inboundTopicAliases[$alias] = $topic;
    }

    /**
     * Resolves a broker-to-client topic alias, if established on this connection.
     */
    public function resolveInboundTopicAlias(int $alias): ?string
    {
        return $this->inboundTopicAliases[$alias] ?? null;
    }

    /**
     * Registers or replaces a client-to-broker topic alias mapping.
     *
     * @param bool $automatic Whether the mapping was assigned by the automatic topic-alias policy.
     */
    public function registerOutboundTopicAlias(int $alias, string $topic, bool $automatic = false): void
    {
        $previousTopic = $this->outboundTopicAliases[$alias] ?? null;

        if ($previousTopic !== null && $previousTopic !== $topic) {
            unset($this->outboundTopicAliasesByTopic[$previousTopic][$alias]);

            if ($this->outboundTopicAliasesByTopic[$previousTopic] === []) {
                unset($this->outboundTopicAliasesByTopic[$previousTopic]);
            }
        }

        $this->outboundTopicAliases[$alias]                = $topic;
        $this->outboundTopicAliasesByTopic[$topic][$alias] = true;

        if ($automatic) {
            if (!isset($this->automaticOutboundTopicAliases[$alias])) {
                $this->automaticOutboundTopicAliases[$alias] = true;
                $this->attachOutboundTopicAliasToLru($alias);
            } else {
                $this->touchOutboundTopicAlias($alias);
            }
        } elseif (isset($this->automaticOutboundTopicAliases[$alias])) {
            $this->detachOutboundTopicAliasFromLru($alias);
            unset($this->automaticOutboundTopicAliases[$alias]);
        }
    }

    /**
     * Resolves a client-to-broker topic alias, if established on this connection.
     */
    public function resolveOutboundTopicAlias(int $alias): ?string
    {
        return $this->outboundTopicAliases[$alias] ?? null;
    }

    /**
     * Returns the alias currently mapped to the given topic on this connection, if any.
     */
    public function findOutboundTopicAliasForTopic(string $topic): ?int
    {
        foreach ($this->outboundTopicAliasesByTopic[$topic] ?? [] as $alias => $_) {
            if (($this->outboundTopicAliases[$alias] ?? null) === $topic) {
                return $alias;
            }
        }

        return null;
    }

    /**
     * Selects an alias for automatic assignment without changing any mapping.
     *
     * Unused aliases within the given maximum are preferred. When every alias is
     * occupied, the least recently used automatically assigned alias is selected
     * for reuse. Manually assigned aliases are never selected for replacement.
     */
    public function selectOutboundTopicAlias(int $maximum): ?int
    {
        if ($maximum < 1) {
            return null;
        }

        if (!$this->outboundTopicAliasAllocationExhausted) {
            $alias = max(1, $this->nextUnusedOutboundTopicAlias);

            while ($alias <= $maximum && isset($this->outboundTopicAliases[$alias])) {
                $alias++;
            }

            if ($alias <= $maximum) {
                $this->nextUnusedOutboundTopicAlias = $alias;

                return $alias;
            }

            $this->outboundTopicAliasAllocationExhausted = true;
        }

        $leastRecentlyUsed = $this->outboundTopicAliasLruHead;

        if ($leastRecentlyUsed !== 0 && $leastRecentlyUsed <= $maximum) {
            return $leastRecentlyUsed;
        }

        return null;
    }

    /**
     * Marks an outbound topic alias as recently used for least-recently-used selection.
     */
    public function touchOutboundTopicAlias(int $alias): void
    {
        if (!isset($this->automaticOutboundTopicAliases[$alias])) {
            return;
        }

        $this->detachOutboundTopicAliasFromLru($alias);
        $this->attachOutboundTopicAliasToLru($alias);
    }

    /**
     * Appends an automatic alias to the tail of the least-recently-used list.
     */
    private function attachOutboundTopicAliasToLru(int $alias): void
    {
        $previous = $this->outboundTopicAliasLruTail;

        $this->outboundTopicAliasLruPrevious[$alias] = $previous;
        $this->outboundTopicAliasLruNext[$alias]     = 0;

        if ($previous !== 0) {
            $this->outboundTopicAliasLruNext[$previous] = $alias;
        } else {
            $this->outboundTopicAliasLruHead = $alias;
        }

        $this->outboundTopicAliasLruTail = $alias;
    }

    /**
     * Removes an alias from the least-recently-used list.
     */
    private function detachOutboundTopicAliasFromLru(int $alias): void
    {
        $previous = $this->outboundTopicAliasLruPrevious[$alias] ?? 0;
        $next     = $this->outboundTopicAliasLruNext[$alias] ?? 0;

        if ($previous !== 0) {
            $this->outboundTopicAliasLruNext[$previous] = $next;
        } elseif ($this->outboundTopicAliasLruHead === $alias) {
            $this->outboundTopicAliasLruHead = $next;
        }

        if ($next !== 0) {
            $this->outboundTopicAliasLruPrevious[$next] = $previous;
        } elseif ($this->outboundTopicAliasLruTail === $alias) {
            $this->outboundTopicAliasLruTail = $previous;
        }

        unset(
            $this->outboundTopicAliasLruPrevious[$alias],
            $this->outboundTopicAliasLruNext[$alias]
        );
    }

    /**
     * Marks an outgoing QoS 1/2 PUBLISH as in flight and occupying a receive maximum credit.
     */
    public function markPublishInFlight(int $packetId): void
    {
        $this->inFlightPublishIds[$packetId] = true;
    }

    /**
     * Releases the receive maximum credit held by the given outgoing publish.
     */
    public function releasePublishCredit(int $packetId): void
    {
        unset($this->inFlightPublishIds[$packetId], $this->inFlightPubRelIds[$packetId]);
    }

    /**
     * Determines whether the given outgoing publish currently holds a receive maximum credit.
     */
    public function isPublishInFlight(int $packetId): bool
    {
        return isset($this->inFlightPublishIds[$packetId]);
    }

    /**
     * Marks an outgoing QoS 2 PUBREL as awaiting PUBCOMP without consuming publish credit.
     */
    public function markPubRelInFlight(int $packetId): void
    {
        $this->inFlightPubRelIds[$packetId] = true;
    }

    /**
     * Determines whether the given outgoing QoS 2 PUBREL was already transmitted on this connection.
     */
    public function isPubRelInFlight(int $packetId): bool
    {
        return isset($this->inFlightPubRelIds[$packetId]);
    }

    /**
     * Returns the number of outgoing QoS 1/2 publishes currently occupying receive maximum credits.
     */
    public function countInFlightPublishes(): int
    {
        return count($this->inFlightPublishIds);
    }

    /**
     * Clears all connection-scoped state that must not survive a disconnect or reconnect.
     */
    public function clearConnectionScopedState(): void
    {
        $this->inboundTopicAliases                   = [];
        $this->outboundTopicAliases                  = [];
        $this->outboundTopicAliasesByTopic           = [];
        $this->automaticOutboundTopicAliases         = [];
        $this->outboundTopicAliasLruPrevious         = [];
        $this->outboundTopicAliasLruNext             = [];
        $this->outboundTopicAliasLruHead             = 0;
        $this->outboundTopicAliasLruTail             = 0;
        $this->nextUnusedOutboundTopicAlias          = 1;
        $this->outboundTopicAliasAllocationExhausted = false;
        $this->inFlightPublishIds                    = [];
        $this->inFlightPubRelIds                     = [];
    }
}
