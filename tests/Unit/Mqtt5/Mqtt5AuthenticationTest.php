<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\AuthenticationChallenge;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\EnhancedAuthenticationException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\WillOptions;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\RecordingLogger;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests enhanced MQTT 5 authentication, re-authentication and log redaction with a scripted peer.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5AuthenticationTest extends TestCase
{
    public function testHandshakeRunsBoundedMultiRoundAuthWithBinaryDataAndRedactsSecrets(): void
    {
        $logger   = new RecordingLogger();
        $peer     = new ScriptedPeer();
        $peer->autoConnack = false;

        $challenges = ["challenge\xFF\x00one", "challenge\xFEtwo"];
        $responses  = ["\x00proof\xFFone", "\xFEproof\x00two"];

        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer) use ($challenges): bool {
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => $challenges[0],
                'reasonString'         => 'first challenge',
                'userProperty'         => [['round', '1']],
            ]);

            return false;
        });

        $authPackets = [];

        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer) use (&$authPackets, $challenges): bool {
            $authPackets[] = $packet->decoded;

            if (count($authPackets) === 1) {
                $peer->sendAuth(0x18, [
                    'authenticationMethod' => 'SCRAM-SHA-1',
                    'authenticationData'   => $challenges[1],
                ]);
            } else {
                $peer->sendConnack(false, 0, [
                    'authenticationMethod' => 'SCRAM-SHA-1',
                    'authenticationData'   => "server-final\xFF",
                ]);
            }

            return false;
        });

        $contexts = [];

        $client = $this->createClient(
            $peer,
            'auth-handshake-client',
            $logger,
            static function (AuthenticationChallenge $challenge) use (&$contexts, $responses): ?string {
                $contexts[] = $challenge;

                return $responses[$challenge->round - 1];
            }
        );

        $client->connect($this->authSettings("initial\xFFbinary"));

        $this->assertTrue($client->isConnected());
        $this->assertNotNull($client->getConnectionInfo());
        $this->assertSame('SCRAM-SHA-1', $client->getConnectionInfo()->authenticationMethod);
        $this->assertSame("server-final\xFF", $client->getConnectionInfo()->authenticationData);

        $connect = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT)[0]->decoded;
        $this->assertSame("initial\xFFbinary", $connect['properties']['authenticationData']);

        $this->assertCount(2, $authPackets);

        $this->assertSame(ReasonCode::CONTINUE_AUTHENTICATION->value, $authPackets[0]['reasonCode']);
        $this->assertSame('SCRAM-SHA-1', $authPackets[0]['properties']['authenticationMethod']);
        $this->assertSame($responses[0], $authPackets[0]['properties']['authenticationData']);

        $this->assertSame(ReasonCode::CONTINUE_AUTHENTICATION->value, $authPackets[1]['reasonCode']);
        $this->assertSame($responses[1], $authPackets[1]['properties']['authenticationData']);

        $this->assertCount(2, $contexts);
        $this->assertSame('SCRAM-SHA-1', $contexts[0]->authenticationMethod);
        $this->assertSame($challenges[0], $contexts[0]->authenticationData);
        $this->assertSame(ReasonCode::CONTINUE_AUTHENTICATION, $contexts[0]->reasonCode);
        $this->assertFalse($contexts[0]->reauthentication);
        $this->assertSame(1, $contexts[0]->round);
        $this->assertSame('first challenge', $contexts[0]->reasonString);
        $this->assertSame('round', $contexts[0]->userProperties[0]->name);
        $this->assertSame($challenges[1], $contexts[1]->authenticationData);
        $this->assertSame(2, $contexts[1]->round);

        $logText = $logger->allText();

        $this->assertStringNotContainsString('initial', $logText);
        $this->assertStringNotContainsString('challenge', $logText);
        $this->assertStringNotContainsString('proof', $logText);
        $this->assertStringNotContainsString('server-final', $logText);
    }

    public function testEnhancedAuthHandshakeEmitsOnlyAuthPacketsBeforeConnack(): void
    {
        $peer              = new ScriptedPeer();
        $peer->autoConnack = false;
        $observedTypes     = [];

        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'first-challenge',
            ]);

            return false;
        });

        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer) use (&$observedTypes): bool {
            $observedTypes[] = $peer->receivedTypes();

            if (count($peer->receivedPacketsOfType(Mqtt5Wire::AUTH)) < 2) {
                $peer->sendAuth(0x18, [
                    'authenticationMethod' => 'SCRAM-SHA-1',
                    'authenticationData'   => 'second-challenge',
                ]);
            } else {
                $peer->sendConnack(false, 0, ['authenticationMethod' => 'SCRAM-SHA-1']);
            }

            return false;
        });

        $client = $this->createClient(
            $peer,
            'auth-ledger-client',
            null,
            static fn (AuthenticationChallenge $challenge): string => 'proof-' . $challenge->round
        );

        $client->connect($this->authSettings());

        $this->assertTrue($client->isConnected());
        $this->assertSame([
            [Mqtt5Wire::CONNECT, Mqtt5Wire::AUTH],
            [Mqtt5Wire::CONNECT, Mqtt5Wire::AUTH, Mqtt5Wire::AUTH],
        ], $observedTypes);
        $this->assertSame(
            [Mqtt5Wire::CONNECT, Mqtt5Wire::AUTH, Mqtt5Wire::AUTH],
            $peer->receivedTypes()
        );
    }

    public function testHandshakeAuthHandlerMayOmitAuthenticationDataByReturningNull(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, ['authenticationMethod' => 'SCRAM-SHA-1']);

            return false;
        });
        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendConnack(false, 0, ['authenticationMethod' => 'SCRAM-SHA-1']);

            return false;
        });

        $client = $this->createClient(
            $peer,
            'auth-null-data-client',
            null,
            static fn (AuthenticationChallenge $challenge): ?string => null
        );

        $client->connect($this->authSettings());

        $this->assertTrue($client->isConnected());

        $auth = $peer->receivedPacketsOfType(Mqtt5Wire::AUTH)[0]->decoded;

        $this->assertSame('SCRAM-SHA-1', $auth['properties']['authenticationMethod']);
        $this->assertArrayNotHasKey('authenticationData', $auth['properties']);
    }

    public function testHandshakeAuthHandlerExceptionIsWrappedWithoutLeakingData(): void
    {
        $logger = new RecordingLogger();
        $peer   = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'server-secret-challenge',
            ]);

            return false;
        });

        $client = $this->createClient(
            $peer,
            'auth-handler-failure-client',
            $logger,
            static function (AuthenticationChallenge $challenge): ?string {
                throw new \RuntimeException('handler failed with ' . $challenge->authenticationData); // NOSONAR
            }
        );

        try {
            $client->connect($this->authSettings('client-secret'));
            $this->fail('Expected an enhanced authentication exception.');
        } catch (EnhancedAuthenticationException $e) {
            $this->assertStringContainsString('SCRAM-SHA-1', $e->getMessage());
            $this->assertStringNotContainsString('server-secret-challenge', $e->getMessage());
            $this->assertStringNotContainsString('client-secret', $e->getMessage());
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }

        $this->assertFalse($client->isConnected());

        $logText = $logger->allText();
        $this->assertStringNotContainsString('server-secret-challenge', $logText);
        $this->assertStringNotContainsString('client-secret', $logText);
    }

    public function testHandshakeAuthHandlerMustReturnStringOrNull(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'challenge',
            ]);

            return false;
        });

        $client = $this->createClient(
            $peer,
            'auth-invalid-return-client',
            null,
            static function (AuthenticationChallenge $challenge) { // NOSONAR
                return 123;
            }
        );

        $this->expectException(EnhancedAuthenticationException::class);

        try {
            $client->connect($this->authSettings());
        } finally {
            $this->assertFalse($client->isConnected());
        }
    }

    public function testHandshakeAuthRoundsAreBounded(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'endless-challenge',
            ]);

            return false;
        });

        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            // Always challenge again; the client must stop the exchange at its bound.
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'endless-challenge',
            ]);

            return false;
        });

        $calls  = 0;
        $client = $this->createClient(
            $peer,
            'auth-bounded-client',
            null,
            static function (AuthenticationChallenge $challenge) use (&$calls): ?string { // NOSONAR
                $calls++;

                return 'proof';
            }
        );

        try {
            $client->connect($this->authSettings());
            $this->fail('Expected an enhanced authentication exception.');
        } catch (EnhancedAuthenticationException $e) {
            $this->assertStringContainsString('maximum of 8', $e->getMessage());
        }

        $this->assertSame(8, $calls);
        $this->assertCount(8, $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
        $this->assertFalse($client->isConnected());
    }

    public function testReauthenticationRunsMultiRoundExchange(): void
    {
        $peer = new ScriptedPeer();

        $contexts = [];

        $client = $this->createClient(
            $peer,
            'reauth-client',
            null,
            static function (AuthenticationChallenge $challenge) use (&$contexts): ?string {
                $contexts[] = $challenge;

                if ($challenge->reasonCode === ReasonCode::REAUTHENTICATE) {
                    return 'reauth-initial';
                }

                return 'reauth-proof-' . $challenge->round;
            }
        );

        $client->connect($this->authSettings('initial-auth-data'));

        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            $authPackets = $peer->receivedPacketsOfType(Mqtt5Wire::AUTH);

            if (count($authPackets) === 1) {
                $peer->sendAuth(0x18, [
                    'authenticationMethod' => 'SCRAM-SHA-1',
                    'authenticationData'   => 'reauth-challenge',
                ]);
            } else {
                $peer->sendAuth(0x00, [
                    'authenticationMethod' => 'SCRAM-SHA-1',
                    'reasonString' => 'reauthenticated',
                ]);
            }

            return false;
        });

        $client->reauthenticate();

        $this->assertTrue($client->isConnected());

        $authPackets = $peer->receivedPacketsOfType(Mqtt5Wire::AUTH);

        $this->assertCount(2, $authPackets);
        $this->assertSame(ReasonCode::REAUTHENTICATE->value, $authPackets[0]->decoded['reasonCode']);
        $this->assertSame('SCRAM-SHA-1', $authPackets[0]->decoded['properties']['authenticationMethod']);
        $this->assertSame('reauth-initial', $authPackets[0]->decoded['properties']['authenticationData']);
        $this->assertSame(ReasonCode::CONTINUE_AUTHENTICATION->value, $authPackets[1]->decoded['reasonCode']);
        $this->assertSame('reauth-proof-1', $authPackets[1]->decoded['properties']['authenticationData']);

        $this->assertCount(2, $contexts);
        $this->assertSame(ReasonCode::REAUTHENTICATE, $contexts[0]->reasonCode);
        $this->assertTrue($contexts[0]->reauthentication);
        $this->assertSame(0, $contexts[0]->round);
        $this->assertNull($contexts[0]->authenticationData);
        $this->assertSame(ReasonCode::CONTINUE_AUTHENTICATION, $contexts[1]->reasonCode);
        $this->assertTrue($contexts[1]->reauthentication);
        $this->assertSame(1, $contexts[1]->round);
        $this->assertSame('reauth-challenge', $contexts[1]->authenticationData);
    }

    public function testReauthenticationWithoutAuthenticationMethodFailsWithoutClosing(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'reauth-without-method-client');
        $client->connect();

        $peer->clearReceivedPackets();

        try {
            $client->reauthenticate();
            $this->fail('Expected a configuration exception.');
        } catch (ConfigurationInvalidException $e) {
            $this->assertStringContainsString('authentication method', $e->getMessage());
        }

        $this->assertTrue($client->isConnected());
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
        $this->assertSame([], $peer->receivedTypes());
    }

    public function testReauthenticationWithMismatchedMethodIsProtocolViolationAndCloses(): void
    {
        $peer = new ScriptedPeer();
        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'PLAIN',
                'authenticationData'   => 'wrong-method',
            ]);

            return false;
        });

        $client = $this->createClient(
            $peer,
            'reauth-mismatch-client',
            null,
            static fn (AuthenticationChallenge $challenge): ?string => 'proof'
        );
        $client->connect($this->authSettings());

        try {
            $client->reauthenticate();
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('authentication method', $e->getMessage());
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PROTOCOL_ERROR->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    public function testReauthenticationServerDisconnectClosesAndExposesTheDisconnect(): void
    {
        $peer = new ScriptedPeer();
        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendDisconnect(ReasonCode::NOT_AUTHORIZED->value, ['reasonString' => 're-auth denied']);

            return false;
        });

        $client = $this->createClient(
            $peer,
            'reauth-disconnect-client',
            null,
            static fn (AuthenticationChallenge $challenge): ?string => 'proof'
        );
        $client->connect($this->authSettings());

        try {
            $client->reauthenticate();
            $this->fail('Expected an enhanced authentication exception.');
        } catch (EnhancedAuthenticationException $e) {
            $this->assertStringContainsString('NOT_AUTHORIZED', $e->getMessage());
        }

        $disconnect = $client->getLastServerDisconnect();

        $this->assertFalse($client->isConnected());
        $this->assertNotNull($disconnect);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $disconnect->reasonCode);
        $this->assertSame('re-auth denied', $disconnect->reasonString);
    }

    public function testReauthenticationHandlerExceptionIsWrappedAndClosesConnection(): void
    {
        $peer = new ScriptedPeer();
        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'secret-challenge',
            ]);

            return false;
        });

        $calls  = 0;
        $client = $this->createClient(
            $peer,
            'reauth-handler-failure-client',
            null,
            static function (AuthenticationChallenge $challenge) use (&$calls): ?string {
                $calls++;

                if ($calls === 1) {
                    return 'initial';
                }

                throw new \RuntimeException('proof failed with ' . $challenge->authenticationData); // NOSONAR
            }
        );
        $client->connect($this->authSettings());

        try {
            $client->reauthenticate();
            $this->fail('Expected an enhanced authentication exception.');
        } catch (EnhancedAuthenticationException $e) {
            $this->assertStringNotContainsString('secret-challenge', $e->getMessage());
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    public function testReauthenticationInitialHandlerExceptionSendsDisconnectAndCloses(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient(
            $peer,
            'reauth-initial-handler-failure-client',
            null,
            static function (AuthenticationChallenge $challenge): ?string {
                throw new \RuntimeException('initial handler failure for ' . $challenge->authenticationMethod); // NOSONAR
            }
        );
        $client->connect($this->authSettings());

        try {
            $client->reauthenticate();
            $this->fail('Expected an enhanced authentication exception.');
        } catch (EnhancedAuthenticationException $e) {
            $this->assertStringContainsString('SCRAM-SHA-1', $e->getMessage());
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
        $this->assertFalse($client->isConnected());
    }

    public function testReauthenticationOversizedContinuationAuthSendsDisconnectAndCloses(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = [
            'maximumPacketSize'    => 40,
            'authenticationMethod' => 'SCRAM-SHA-1',
        ];
        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            if (count($peer->receivedPacketsOfType(Mqtt5Wire::AUTH)) === 1) {
                $peer->sendAuth(0x18, [
                    'authenticationMethod' => 'SCRAM-SHA-1',
                    'authenticationData'   => 'challenge',
                ]);
            }

            return false;
        });

        $client = $this->createClient(
            $peer,
            'reauth-oversized-continuation-client',
            null,
            static function (AuthenticationChallenge $challenge): ?string {
                if ($challenge->reasonCode === ReasonCode::REAUTHENTICATE) {
                    return 'small';
                }

                return str_repeat('x', 80);
            }
        );
        $client->connect($this->authSettings());

        try {
            $client->reauthenticate();
            $this->fail('Expected an oversized continuation AUTH packet to be rejected.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PROTOCOL_ERROR->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    public function testReauthenticationConnackDuringExchangeSendsDisconnectAndCloses(): void
    {
        $peer = new ScriptedPeer();
        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendConnack(false, 0, ['authenticationMethod' => 'SCRAM-SHA-1']);

            return false;
        });
        $client = $this->createClient(
            $peer,
            'reauth-connack-client',
            null,
            static fn (AuthenticationChallenge $challenge): ?string => 'proof'
        );
        $client->connect($this->authSettings());

        try {
            $client->reauthenticate();
            $this->fail('Expected a protocol violation for CONNACK during reauthentication.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('CONNACK', $e->getMessage());
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PROTOCOL_ERROR->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    public function testReauthenticationRoundsAreBounded(): void
    {
        $peer = new ScriptedPeer();
        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, [
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'endless-challenge',
            ]);

            return false;
        });

        $calls  = 0;
        $client = $this->createClient(
            $peer,
            'reauth-bounded-client',
            null,
            static function (AuthenticationChallenge $challenge) use (&$calls): ?string { // NOSONAR
                $calls++;

                return 'proof';
            }
        );
        $client->connect($this->authSettings());

        try {
            $client->reauthenticate();
            $this->fail('Expected an enhanced authentication exception.');
        } catch (EnhancedAuthenticationException $e) {
            $this->assertStringContainsString('maximum of 8', $e->getMessage());
        }

        // One initial REAUTHENTICATE response plus eight AUTH continuation responses.
        $this->assertSame(9, $calls);

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public function authProblemInformationPropertyProvider(): array
    {
        return [
            'reason string' => [['reasonString' => 'not allowed']],
            'user property' => [['userProperty' => [['trace', 'not-allowed']]]],
        ];
    }

    /**
     * @dataProvider authProblemInformationPropertyProvider
     *
     * @param array<string, mixed> $properties
     */
    public function testHandshakeRequestProblemInformationZeroRejectsProblemPropertiesOnAuth(array $properties): void
    {
        $peer              = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer) use ($properties): bool {
            $peer->sendAuth(0x18, array_merge([
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'handshake-challenge',
            ], $properties));

            return false;
        });

        $client = $this->createClient(
            $peer,
            'handshake-problem-info-client',
            null,
            static fn (AuthenticationChallenge $challenge): ?string => 'proof'
        );

        try {
            $client->connect((new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
                cleanStart: true,
                requestProblemInformation: false,
                authenticationMethod: 'SCRAM-SHA-1',
                authenticationData: 'initial-data'
            )));
            $this->fail('Expected a Request Problem Information violation.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('Request Problem Information', $e->getMessage());
        }

        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
        $this->assertFalse($client->isConnected());
    }

    /**
     * @dataProvider authProblemInformationPropertyProvider
     *
     * @param array<string, mixed> $properties
     */
    public function testReauthenticationRequestProblemInformationZeroRejectsProblemPropertiesOnAuth(array $properties): void
    {
        $peer = new ScriptedPeer();
        $peer->on(Mqtt5Wire::AUTH, static function ($packet, ScriptedPeer $peer) use ($properties): bool {
            $peer->sendAuth(0x18, array_merge([
                'authenticationMethod' => 'SCRAM-SHA-1',
                'authenticationData'   => 'reauth-challenge',
            ], $properties));

            return false;
        });

        $client = $this->createClient(
            $peer,
            'reauth-problem-info-client',
            null,
            static fn (AuthenticationChallenge $challenge): ?string => 'proof'
        );
        $client->connect((new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: true,
            requestProblemInformation: false,
            authenticationMethod: 'SCRAM-SHA-1',
            authenticationData: 'initial-data'
        )));
        $peer->clearReceivedPackets();

        try {
            $client->reauthenticate();
            $this->fail('Expected a Request Problem Information violation.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PROTOCOL_ERROR->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
        $this->assertFalse($client->isConnected());
    }

    public function testUnsolicitedBrokerAuthAfterConnectIsProtocolViolation(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'unsolicited-auth-client');
        $client->connect();

        $peer->sendAuth(0x18, [
            'authenticationMethod' => 'SCRAM-SHA-1',
            'authenticationData'   => 'unsolicited',
        ]);

        try {
            $client->loopOnce(0.0, false);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('enhanced authentication', $e->getMessage());
        }

        $this->assertFalse($client->isConnected());
    }

    public function testConnectionCredentialsAuthenticationAndWillDataAreRedactedFromLogs(): void
    {
        $logger = new RecordingLogger();
        $peer   = new ScriptedPeer();
        $peer->connackProperties['authenticationMethod'] = 'PLAIN';
        $client = $this->createClient($peer, 'log-redaction-client', $logger);

        $settings = (new ConnectionSettings())
            ->setUsername('secret-username')
            ->setPassword('secret-password')
            ->setMqtt5Options(new Mqtt5ConnectionOptions(
                cleanStart: true,
                will: new WillOptions('clients/redaction/offline', 'secret-will-payload'),
                authenticationMethod: 'PLAIN',
                authenticationData: 'secret-auth-data'
            ));

        $client->connect($settings);
        $client->disconnect();

        $logText = $logger->allText();

        $this->assertStringNotContainsString('secret-username', $logText);
        $this->assertStringNotContainsString('secret-password', $logText);
        $this->assertStringNotContainsString('secret-will-payload', $logText);
        $this->assertStringNotContainsString('secret-auth-data', $logText);
        $this->assertNotSame('', $logText);
    }

    private function createClient(
        ScriptedPeer $peer,
        string $clientId,
        ?RecordingLogger $logger = null,
        ?callable $authenticationHandler = null,
    ): Mqtt5Client {
        if ($authenticationHandler !== null && !isset($peer->connackProperties['authenticationMethod'])) {
            $peer->connackProperties['authenticationMethod'] = 'SCRAM-SHA-1';
        }

        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            transport: new FakePeerTransport($peer),
            clock: new FakeClock(),
            logger: $logger,
            authenticationHandler: $authenticationHandler
        );
    }

    private function authSettings(string $data = 'initial-data'): ConnectionSettings
    {
        return (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: true,
            authenticationMethod: 'SCRAM-SHA-1',
            authenticationData: $data
        ));
    }
}
