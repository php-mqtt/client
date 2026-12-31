<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Protocol\Mqtt5\AuthPacket;
use PhpMqtt\Client\Protocol\Mqtt5\ConnectionHandshake;
use PhpMqtt\Client\Protocol\Mqtt5\ConnectionHandshakeState;
use PhpMqtt\Client\Protocol\Mqtt5\ConnAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\ConnAckProperties;
use PhpMqtt\Client\Protocol\Mqtt5\DisconnectPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PingRespPacket;
use PhpMqtt\Client\ReasonCode;
use PHPUnit\Framework\TestCase;

/**
 * Tests the deterministic MQTT 5 connection handshake state machine.
 *
 * @package Tests\Unit\Mqtt5
 */
class ConnectionHandshakeTest extends TestCase
{
    public function testSuccessfulConnackCompletesHandshake(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());
        $connAck   = new ConnAckPacket(false, ReasonCode::SUCCESS, new ConnAckProperties());

        $handshake->accept($connAck);

        $this->assertSame(ConnectionHandshakeState::COMPLETED, $handshake->getState());
        $this->assertTrue($handshake->getState()->isTerminal());
        $this->assertSame($connAck, $handshake->getConnAck());
        $this->assertSame(0, $handshake->getAuthPacketCount());
    }

    public function testErrorConnackFailsHandshake(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());
        $connAck   = new ConnAckPacket(false, ReasonCode::NOT_AUTHORIZED, new ConnAckProperties());

        $handshake->accept($connAck);

        $this->assertSame(ConnectionHandshakeState::FAILED, $handshake->getState());
        $this->assertSame($connAck, $handshake->getConnAck());
    }

    public function testDisconnectBeforeConnackIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new DisconnectPacket(ReasonCode::SERVER_SHUTTING_DOWN, null, 'maintenance'));
    }

    public function testSessionPresentIsAllowedWhenCleanStartIsNotSetAndLocalStateExists(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions(cleanStart: false), true);

        $handshake->accept(new ConnAckPacket(true, ReasonCode::SUCCESS, new ConnAckProperties()));

        $this->assertSame(ConnectionHandshakeState::COMPLETED, $handshake->getState());
    }

    public function testSessionPresentWithoutLocalStateIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions(cleanStart: false), false);

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new ConnAckPacket(true, ReasonCode::SUCCESS, new ConnAckProperties()));
    }

    public function testCleanStartRejectsSessionPresent(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions(cleanStart: true));

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new ConnAckPacket(true, ReasonCode::SUCCESS, new ConnAckProperties()));
    }

    public function testAssignedClientIdentifierIsAcceptedForEmptyClientIdentifier(): void
    {
        $handshake = new ConnectionHandshake('', new Mqtt5ConnectionOptions());
        $connAck   = new ConnAckPacket(
            false,
            ReasonCode::SUCCESS,
            new ConnAckProperties(assignedClientIdentifier: 'assigned-client')
        );

        $handshake->accept($connAck);

        $this->assertSame(ConnectionHandshakeState::COMPLETED, $handshake->getState());
        $this->assertSame('assigned-client', $handshake->getConnAck()?->properties->assignedClientIdentifier);
    }

    public function testAssignedClientIdentifierIsRejectedForNonEmptyClientIdentifier(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new ConnAckPacket(
            false,
            ReasonCode::SUCCESS,
            new ConnAckProperties(assignedClientIdentifier: 'assigned-client')
        ));
    }

    public function testUnexpectedPacketIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new PingRespPacket());
    }

    public function testPacketAfterTerminalStateIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());
        $handshake->accept(new ConnAckPacket(false, ReasonCode::SUCCESS, new ConnAckProperties()));

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new PingRespPacket());
    }

    public function testAuthRequiresRequestedAuthenticationMethod(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new AuthPacket(
            ReasonCode::CONTINUE_AUTHENTICATION,
            authenticationMethod: 'SCRAM-SHA-1',
            authenticationData: 'challenge'
        ));
    }

    public function testAuthRejectsMethodMismatch(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions(authenticationMethod: 'SCRAM-SHA-1'));

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new AuthPacket(
            ReasonCode::CONTINUE_AUTHENTICATION,
            authenticationMethod: 'PLAIN',
            authenticationData: 'challenge'
        ));
    }

    public function testAuthRejectsUnexpectedReasonCode(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions(authenticationMethod: 'SCRAM-SHA-1'));

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new AuthPacket(ReasonCode::SUCCESS, authenticationMethod: 'SCRAM-SHA-1'));
    }

    public function testAuthContinuationTransitionsToAuthenticatingAndAcceptsConnack(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions(authenticationMethod: 'SCRAM-SHA-1'));

        $handshake->accept(new AuthPacket(
            ReasonCode::CONTINUE_AUTHENTICATION,
            authenticationMethod: 'SCRAM-SHA-1',
            authenticationData: 'challenge'
        ));

        $this->assertSame(ConnectionHandshakeState::AUTHENTICATING, $handshake->getState());
        $this->assertSame(1, $handshake->getAuthPacketCount());

        $handshake->accept(new ConnAckPacket(
            false,
            ReasonCode::SUCCESS,
            new ConnAckProperties(authenticationMethod: 'SCRAM-SHA-1', authenticationData: 'server-final')
        ));

        $this->assertSame(ConnectionHandshakeState::COMPLETED, $handshake->getState());
    }

    public function testConnackAuthenticationMethodMismatchIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions(authenticationMethod: 'SCRAM-SHA-1'));

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new ConnAckPacket(
            false,
            ReasonCode::SUCCESS,
            new ConnAckProperties(authenticationMethod: 'PLAIN')
        ));
    }

    public function testDisconnectWithClientOnlyReasonCodeIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new DisconnectPacket(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE));
    }

    public function testDisconnectSessionExpiryBeyondConnectValueIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions(sessionExpiryInterval: 10));

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new DisconnectPacket(ReasonCode::SERVER_SHUTTING_DOWN, 11));
    }

    public function testRedirectDisconnectWithoutServerReferenceIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new DisconnectPacket(ReasonCode::USE_ANOTHER_SERVER));
    }

    public function testRedirectDisconnectBeforeConnackIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);

        $handshake->accept(new DisconnectPacket(ReasonCode::USE_ANOTHER_SERVER, serverReference: 'other:1883'));
    }

    public function testAuthHandshakeRoundsAreBounded(): void
    {
        $handshake = new ConnectionHandshake(
            'client-id',
            new Mqtt5ConnectionOptions(authenticationMethod: 'SCRAM-SHA-1')
        );

        for ($i = 0; $i < ConnectionHandshake::MAX_AUTH_ROUNDS; $i++) {
            $handshake->accept(new AuthPacket(
                ReasonCode::CONTINUE_AUTHENTICATION,
                authenticationMethod: 'SCRAM-SHA-1',
                authenticationData: 'challenge'
            ));
        }

        $this->assertSame(ConnectionHandshake::MAX_AUTH_ROUNDS, $handshake->getAuthPacketCount());

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('maximum number of 8 AUTH rounds');

        $handshake->accept(new AuthPacket(
            ReasonCode::CONTINUE_AUTHENTICATION,
            authenticationMethod: 'SCRAM-SHA-1',
            authenticationData: 'too many'
        ));
    }

    public function testUnsolicitedResponseInformationIsRejected(): void
    {
        $handshake = new ConnectionHandshake('client-id', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('Response Information although it was not requested');

        $handshake->accept(new ConnAckPacket(
            false,
            ReasonCode::SUCCESS,
            new ConnAckProperties(responseInformation: 'unexpected-response-information')
        ));
    }

    public function testEmptyClientIdentifierRequiresAssignedClientIdentifier(): void
    {
        $handshake = new ConnectionHandshake('', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('did not assign a client identifier');

        $handshake->accept(new ConnAckPacket(false, ReasonCode::SUCCESS, new ConnAckProperties()));
    }

    public function testEmptyAssignedClientIdentifierIsRejected(): void
    {
        $handshake = new ConnectionHandshake('', new Mqtt5ConnectionOptions());

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('assigned an empty client identifier');

        $handshake->accept(new ConnAckPacket(
            false,
            ReasonCode::SUCCESS,
            new ConnAckProperties(assignedClientIdentifier: '')
        ));
    }
}
