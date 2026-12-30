<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\Unit;

use CrazyGoat\TheConsoomer\AmqpDelayStamp;
use CrazyGoat\TheConsoomer\AmqpFactory;
use CrazyGoat\TheConsoomer\AmqpPriorityStamp;
use CrazyGoat\TheConsoomer\AmqpStamp;
use CrazyGoat\TheConsoomer\ConnectionInterface;
use CrazyGoat\TheConsoomer\ConnectionRetryInterface;
use CrazyGoat\TheConsoomer\InfrastructureSetupInterface;
use CrazyGoat\TheConsoomer\Sender;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

class SenderTest extends TestCase
{
    private AmqpFactory&MockObject $factory;
    private ConnectionInterface&MockObject $connection;
    private SerializerInterface&MockObject $serializer;
    private \AMQPExchange&MockObject $exchange;
    private InfrastructureSetupInterface&MockObject $setup;

    protected function setUp(): void
    {
        $this->factory = $this->createMock(AmqpFactory::class);
        $this->connection = $this->createMock(ConnectionInterface::class);
        $this->serializer = $this->createMock(SerializerInterface::class);
        $this->exchange = $this->createMock(\AMQPExchange::class);
        $this->setup = $this->createMock(InfrastructureSetupInterface::class);
    }

    public function testSendPublishesToExchange(): void
    {
        $options = ['exchange' => 'test_exchange'];

        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->expects($this->once())
            ->method('encode')
            ->with($envelope)
            ->willReturn([
                'body' => '{"message":"test"}',
                'headers' => ['content-type' => 'application/json'],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                '{"message":"test"}',
                '',
                \AMQP_NOPARAM,
                ['headers' => ['content-type' => 'application/json']],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $result = $sender->send($envelope);

        $this->assertSame($envelope, $result);
    }

    public function testSendUsesRoutingKeyFromStamp(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $routingKey = 'my.routing.key';
        $stamp = new AmqpStamp($routingKey);

        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->serializer
            ->expects($this->once())
            ->method('encode')
            ->with($envelope)
            ->willReturn([
                'body' => '{"message":"test"}',
                'headers' => [],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                '{"message":"test"}',
                $routingKey,
                \AMQP_NOPARAM,
                [],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $result = $sender->send($envelope);

        $this->assertSame($envelope, $result);
    }

    /**
     * @param array{
     *     exchange?: string,
     *     default_publish_routing_key?: string,
     *     routing_key?: string,
     * } $options
     *
     * @dataProvider routingKeyPrecedenceProvider
     */
    public function testSendRoutingKeyPrecedence(
        array $options,
        ?string $stampRoutingKey,
        string $expectedRoutingKey,
    ): void {
        $envelope = $stampRoutingKey !== null
            ? new Envelope(new \stdClass(), [new AmqpStamp($stampRoutingKey)])
            : new Envelope(new \stdClass());

        $this->serializer
            ->expects($this->once())
            ->method('encode')
            ->willReturn([
                'body' => '{"message":"test"}',
                'headers' => [],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                '{"message":"test"}',
                $expectedRoutingKey,
                \AMQP_NOPARAM,
                [],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    /**
     * @return array<string, array{
     *     options: array{exchange?: string, default_publish_routing_key?: string, routing_key?: string},
     *     stampRoutingKey: string|null,
     *     expectedRoutingKey: string,
     * }>
     */
    public static function routingKeyPrecedenceProvider(): array
    {
        return [
            'stamp routing key takes precedence over default_publish_routing_key' => [
                'options' => [
                    'exchange' => 'test_exchange',
                    'default_publish_routing_key' => 'default.routing.key',
                ],
                'stampRoutingKey' => 'stamp.routing.key',
                'expectedRoutingKey' => 'stamp.routing.key',
            ],
            'default_publish_routing_key used when no stamp' => [
                'options' => [
                    'exchange' => 'test_exchange',
                    'default_publish_routing_key' => 'default.routing.key',
                ],
                'stampRoutingKey' => null,
                'expectedRoutingKey' => 'default.routing.key',
            ],
            'empty stamp routing key takes precedence over default_publish_routing_key' => [
                'options' => [
                    'exchange' => 'test_exchange',
                    'default_publish_routing_key' => 'default.routing.key',
                ],
                'stampRoutingKey' => '',
                'expectedRoutingKey' => '',
            ],
            'routing_key is ignored by Sender (used by Receiver only)' => [
                'options' => [
                    'exchange' => 'test_exchange',
                    'routing_key' => 'options.routing.key',
                ],
                'stampRoutingKey' => null,
                'expectedRoutingKey' => '',
            ],
            'routing_key does not affect Sender when both keys are set' => [
                'options' => [
                    'exchange' => 'test_exchange',
                    'routing_key' => 'options.routing.key',
                    'default_publish_routing_key' => 'default.routing.key',
                ],
                'stampRoutingKey' => null,
                'expectedRoutingKey' => 'default.routing.key',
            ],
        ];
    }

    public function testSendUsesEmptyRoutingKeyWhenNotProvided(): void
    {
        $options = ['exchange' => 'test_exchange'];

        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->method('encode')
            ->willReturn([
                'body' => '{"message":"test"}',
                'headers' => [],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                '{"message":"test"}',
                '',
                \AMQP_NOPARAM,
                [],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testConnectIsLazyAndExchangeIsReused(): void
    {
        $options = ['exchange' => 'test_exchange'];

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->exactly(2))
            ->method('publish');

        $this->connection
            ->expects($this->exactly(2))
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);

        $envelope1 = new Envelope(new \stdClass());
        $envelope2 = new Envelope(new \stdClass());

        $sender->send($envelope1);
        $sender->send($envelope2);
    }

    public function testSendUsesFactoryToCreateChannelAndExchange(): void
    {
        $options = ['exchange' => 'test_exchange'];

        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->expects($this->once())
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->expects($this->once())
            ->method('createExchange')
            ->with($channel)
            ->willReturn($this->exchange);

        $this->exchange
            ->expects($this->once())
            ->method('setName')
            ->with('test_exchange');

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = new Sender($this->factory, $this->connection, $this->serializer, $options, $this->setup);
        $sender->send(new Envelope(new \stdClass()));
    }

    public function testSendCallsSetupFirst(): void
    {
        $setup = $this->createMock(InfrastructureSetupInterface::class);
        $setup->expects($this->once())->method('setupExchange');

        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->method('createExchange')
            ->willReturn($this->exchange);

        $options = ['exchange' => 'test_exchange', 'routing_key' => 'test_key'];

        $sender = new Sender($this->factory, $this->connection, $this->serializer, $options, $setup);

        $envelope = new Envelope(new \stdClass());
        $this->serializer->method('encode')->willReturn(['body' => '{}', 'headers' => []]);
        $this->exchange->method('publish');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender->send($envelope);
    }

    public function testSendUsesFlagsFromStamp(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $stamp = new AmqpStamp('key', \AMQP_MANDATORY);

        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                'key',
                \AMQP_MANDATORY,
                [],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendUsesAttributesFromStamp(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $stamp = new AmqpStamp('key', \AMQP_NOPARAM, ['priority' => 10, 'message_id' => 'abc']);

        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                'key',
                \AMQP_NOPARAM,
                ['priority' => 10, 'message_id' => 'abc'],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendMergesAttributesWithHeaders(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $stamp = new AmqpStamp('key', \AMQP_NOPARAM, ['priority' => 10]);

        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->serializer
            ->method('encode')
            ->willReturn([
                'body' => 'test',
                'headers' => ['content-type' => 'application/json', 'x-custom' => 'value'],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                'key',
                \AMQP_NOPARAM,
                ['priority' => 10, 'headers' => ['content-type' => 'application/json', 'x-custom' => 'value']],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendStampAttributesOverrideHeaders(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $stamp = new AmqpStamp('key', \AMQP_NOPARAM, ['content_type' => 'text/plain']);

        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->serializer
            ->method('encode')
            ->willReturn([
                'body' => 'test',
                'headers' => ['content_type' => 'application/json'],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                'key',
                \AMQP_NOPARAM,
                ['content_type' => 'text/plain', 'headers' => ['content_type' => 'application/json']],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendNestsSerializerHeadersUnderAmqpHeadersTable(): void
    {
        $options = ['exchange' => 'test_exchange'];

        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->method('encode')
            ->willReturn([
                'body' => 'test',
                'headers' => [
                    'type' => 'App\\Msg',
                    'X-Message-Stamp-Foo' => '[{}]',
                ],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                '',
                \AMQP_NOPARAM,
                ['headers' => ['type' => 'App\\Msg', 'X-Message-Stamp-Foo' => '[{}]']],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendMapsContentTypeHeaderToBasicProperty(): void
    {
        $options = ['exchange' => 'test_exchange'];

        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->method('encode')
            ->willReturn([
                'body' => 'test',
                'headers' => ['Content-Type' => 'application/json'],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                '',
                \AMQP_NOPARAM,
                ['content_type' => 'application/json'],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendMapsContentTypeHeaderToBasicPropertyUnlessStampSetsIt(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $stamp = new AmqpStamp('key', \AMQP_NOPARAM, ['content_type' => 'text/plain']);

        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->serializer
            ->method('encode')
            ->willReturn([
                'body' => 'test',
                'headers' => ['Content-Type' => 'application/json'],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                'key',
                \AMQP_NOPARAM,
                ['content_type' => 'text/plain'],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendStampHeadersWinOverSerializerHeaders(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $stamp = new AmqpStamp('key', \AMQP_NOPARAM, ['headers' => ['x-custom' => 'stamp-value']]);

        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->serializer
            ->method('encode')
            ->willReturn([
                'body' => 'test',
                'headers' => ['x-custom' => 'serializer-value', 'x-other' => 'other'],
            ]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                'key',
                \AMQP_NOPARAM,
                ['headers' => ['x-custom' => 'stamp-value', 'x-other' => 'other']],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    /**
     * The attribute bag is open (withAttribute() takes any value), so `headers`
     * can hold a non-table. Merging it used to fail as "Unsupported operand
     * types: string + array" from inside the `+`, naming neither the attribute
     * nor the message.
     */
    public function testSendRefusesANonArrayHeadersAttribute(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $stamp = (new AmqpStamp('key'))->withAttribute('headers', 'not-an-array');

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => ['x-other' => 'other']]);

        // Nothing may reach the broker: the attribute bag is refused before
        // any publish attempt.
        $this->exchange->expects($this->never())->method('publish');

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('AMQP attribute "headers" must be an array, got "string".');

        $this->createSender($options)->send(new Envelope(new \stdClass(), [$stamp]));
    }

    public function testSendWithConfirmTimeoutEnablesConfirms(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channel, 5.0, 1);

        $this->connection
            ->expects($this->once())
            ->method('getChannel')
            ->willReturn($channel);

        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->expects($this->once())
            ->method('updateActivity');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    /**
     * #429: the confirm callback records the broker's ack per delivery tag and
     * waitForConfirm() relies on that recorded result instead of the dropped
     * basic.ack frame.
     */
    public function testSendRegistersConfirmCallbackAndUsesRecordedAck(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channel, 5.0, 1);

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->once())->method('updateActivity');
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');

        $this->createSender($options)->send(new Envelope(new \stdClass()));
    }

    /**
     * #457: a mandatory unroutable publish triggers basic.return before the
     * broker's basic.ack. The return callback must return true so
     * waitForConfirm() keeps waiting for the confirm, and the returned message
     * must be reported explicitly instead of producing ext-amqp's unhandled
     * basic.return notice.
     */
    public function testSendRegistersReturnCallbackAndReportsReturnedMessage(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $ack = null;
        $returnCallback = null;
        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $channel->expects($this->once())->method('setConfirmCallback')->willReturnCallback(
            function (?callable $ackCallback) use (&$ack): void {
                $ack = $ackCallback;
            },
        );
        $channel->expects($this->once())->method('setReturnCallback')->willReturnCallback(
            function (?callable $callback) use (&$returnCallback): void {
                $returnCallback = $callback;
            },
        );
        $channel->expects($this->once())->method('waitForConfirm')->with(5.0)->willReturnCallback(
            function () use (&$ack, &$returnCallback): void {
                self::assertIsCallable($returnCallback);
                self::assertTrue($returnCallback(312, 'NO_ROUTE', 'test_exchange', 'no.such.key', null, 'returned body'));

                self::assertIsCallable($ack);
                self::assertFalse($ack(1, false));
            },
        );

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->once())->method('updateActivity');
        $this->serializer->method('encode')->willReturn(['body' => 'returned body', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = ['errno' => $errno, 'message' => $errstr];

            return true;
        });

        try {
            $envelope = new Envelope(new \stdClass(), [new AmqpStamp('no.such.key', \AMQP_MANDATORY)]);
            $this->assertSame($envelope, $this->createSender($options)->send($envelope));
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $warnings);
        $this->assertSame(E_USER_WARNING, $warnings[0]['errno']);
        $this->assertStringContainsString('312 NO_ROUTE', $warnings[0]['message']);
        $this->assertStringContainsString('test_exchange', $warnings[0]['message']);
        $this->assertStringContainsString('no.such.key', $warnings[0]['message']);
    }

    /**
     * When a PSR-3 logger is wired, the returned message is logged as a warning
     * and no E_USER_WARNING is emitted (#457).
     */
    public function testSendLogsReturnedMessageWhenLoggerIsConfigured(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $ack = null;
        $returnCallback = null;
        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $channel->expects($this->once())->method('setConfirmCallback')->willReturnCallback(
            function (?callable $ackCallback) use (&$ack): void {
                $ack = $ackCallback;
            },
        );
        $channel->expects($this->once())->method('setReturnCallback')->willReturnCallback(
            function (?callable $callback) use (&$returnCallback): void {
                $returnCallback = $callback;
            },
        );
        $channel->expects($this->once())->method('waitForConfirm')->with(5.0)->willReturnCallback(
            function () use (&$ack, &$returnCallback): void {
                self::assertIsCallable($returnCallback);
                self::assertTrue($returnCallback(312, 'NO_ROUTE', 'test_exchange', 'no.such.key', null, 'returned body'));

                self::assertIsCallable($ack);
                self::assertFalse($ack(1, false));
            },
        );

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->once())->method('updateActivity');
        $this->serializer->method('encode')->willReturn(['body' => 'returned body', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            self::callback(static fn(string $message): bool =>
                str_contains($message, '312 NO_ROUTE')
                && str_contains($message, 'test_exchange')
                && str_contains($message, 'no.such.key')),
            self::callback(static fn(array $context): bool =>
                ($context['reply_code'] ?? null) === 312
                && ($context['reply_text'] ?? null) === 'NO_ROUTE'
                && ($context['routing_key'] ?? null) === 'no.such.key'
                && ($context['body_size'] ?? null) === 13),
        );

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = ['errno' => $errno, 'message' => $errstr];

            return true;
        });

        try {
            $this->createSender($options, $logger)->send(
                new Envelope(new \stdClass(), [new AmqpStamp('no.such.key', \AMQP_MANDATORY)]),
            );
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
    }

    /**
     * A return frame is reported even when the confirm wait fails (#457).
     */
    public function testSendReportsReturnedMessageEvenWhenConfirmTimesOut(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $returnCallback = null;
        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $channel->expects($this->once())->method('setConfirmCallback');
        $channel->expects($this->once())->method('setReturnCallback')->willReturnCallback(
            function (?callable $callback) use (&$returnCallback): void {
                $returnCallback = $callback;
            },
        );
        $channel->expects($this->once())->method('waitForConfirm')->with(5.0)->willReturnCallback(
            function () use (&$returnCallback): never {
                self::assertIsCallable($returnCallback);
                self::assertTrue($returnCallback(312, 'NO_ROUTE', 'test_exchange', 'no.such.key', null, 'returned body'));

                throw new \AMQPQueueException('Wait timeout exceed');
            },
        );

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->serializer->method('encode')->willReturn(['body' => 'returned body', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = ['errno' => $errno, 'message' => $errstr];

            return true;
        });

        try {
            $this->createSender($options)->send(
                new Envelope(new \stdClass(), [new AmqpStamp('no.such.key', \AMQP_MANDATORY)]),
            );
            $this->fail('Expected the waitForConfirm timeout exception.');
        } catch (\AMQPQueueException $exception) {
            $this->assertSame('Wait timeout exceed', $exception->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('312 NO_ROUTE', $warnings[0]['message']);
    }

    public function testSendFailsWhenRecordedConfirmIsNack(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channel, 5.0, 1, nack: true);

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->never())->method('updateActivity');
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');

        $this->expectException(\AMQPException::class);
        $this->expectExceptionMessage('Broker nacked published message (delivery tag 1)');

        $this->createSender($options)->send(new Envelope(new \stdClass()));
    }

    public function testSendFailsWhenWaitForConfirmReturnsWithoutRecordedResult(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channel, 5.0, 1, fireFrame: false);

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');

        $this->expectException(\AMQPQueueException::class);
        $this->expectExceptionMessage('Publisher confirm was not received from the broker.');

        $this->createSender($options)->send(new Envelope(new \stdClass()));
    }

    public function testSendClearsRecordedConfirmsAfterWaitTimeout(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $ack = null;
        $waits = 0;
        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $channel->expects($this->once())->method('setConfirmCallback')->willReturnCallback(
            function (?callable $ackCallback) use (&$ack): void {
                $ack = $ackCallback;
            },
        );
        $channel->expects($this->exactly(2))->method('waitForConfirm')->with(5.0)->willReturnCallback(
            static function () use (&$ack, &$waits): void {
                ++$waits;
                if ($waits === 1) {
                    throw new \AMQPQueueException('Wait timeout exceed');
                }

                // The first publish timed out but its ack still arrived; the
                // second publish must be matched against its own tag (2).
                self::assertIsCallable($ack);
                self::assertFalse($ack(2, false));
            },
        );

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->exactly(2))->method('publish');

        $sender = $this->createSender($options);
        try {
            $sender->send(new Envelope(new \stdClass()));
            $this->fail('Expected the timeout exception from the first publish.');
        } catch (\AMQPQueueException $exception) {
            $this->assertSame('Wait timeout exceed', $exception->getMessage());
        }

        $sender->send(new Envelope(new \stdClass()));
    }

    /**
     * A multiple=true ack must overwrite every recorded tag up to its delivery
     * tag, so awaitConfirm() consumes the earliest tag with that ack result
     * instead of an earlier nack (#460).
     */
    public function testRecordedMultipleAckConfirmsEarlierDeliveryTags(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $ack = null;
        $nack = null;
        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $channel->expects($this->once())->method('setConfirmCallback')->willReturnCallback(
            function (?callable $ackCallback, ?callable $nackCallback = null) use (&$ack, &$nack): void {
                $ack = $ackCallback;
                $nack = $nackCallback;
            },
        );
        $channel->expects($this->once())->method('waitForConfirm')->with(5.0)->willReturnCallback(
            static function () use (&$ack, &$nack): void {
                self::assertIsCallable($ack);
                self::assertIsCallable($nack);
                // Seed earlier delivery tags with a nack so a broken multiple=true
                // loop makes awaitConfirm() fail on the earliest tag.
                self::assertFalse($nack(1, false, true));
                self::assertFalse($nack(2, false, true));
                // A single multiple=true ack for tag 3 covers tags 1..3.
                self::assertFalse($ack(3, true));
            },
        );

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');

        $sender = $this->createSender($options);
        $sender->send(new Envelope(new \stdClass()));

        // awaitConfirm() consumed tag 1; tags 2 and 3 keep the multiple ack result.
        $reflection = new \ReflectionClass(Sender::class);
        $this->assertSame([
            2 => ['ack' => true, 'requeue' => false],
            3 => ['ack' => true, 'requeue' => false],
        ], $reflection->getProperty('confirmResults')->getValue($sender));
    }

    public function testRecordedNackWithRequeueNamesRequeueInException(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $nack = null;
        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $channel->expects($this->once())->method('setConfirmCallback')->willReturnCallback(
            function (?callable $ackCallback, ?callable $nackCallback = null) use (&$nack): void {
                self::assertIsCallable($ackCallback);
                $nack = $nackCallback;
            },
        );
        $channel->expects($this->once())->method('waitForConfirm')->with(5.0)->willReturnCallback(
            static function () use (&$nack): void {
                self::assertIsCallable($nack);
                self::assertFalse($nack(1, false, true));
            },
        );

        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');

        $this->expectException(\AMQPException::class);
        $this->expectExceptionMessage('Broker nacked published message (delivery tag 1), requeue requested.');

        $this->createSender($options)->send(new Envelope(new \stdClass()));
    }

    public function testConfirmSelectCalledOncePerChannelAcrossMultiplePublishes(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $channel = $this->createMock(\AMQPChannel::class);
        // confirm.select is a per-channel setting; it must be sent only once
        // even across many publishes on the same channel (#307).
        $channel->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channel, 5.0, 3);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->expects($this->exactly(3))
            ->method('updateActivity');

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->exactly(3))
            ->method('publish');

        $sender = $this->createSender($options);
        $sender->send(new Envelope(new \stdClass()));
        $sender->send(new Envelope(new \stdClass()));
        $sender->send(new Envelope(new \stdClass()));
    }

    public function testConfirmSelectReEnabledAfterReconnect(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];

        $channelBefore = $this->createMock(\AMQPChannel::class);
        $channelBefore->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channelBefore, 5.0, 1);

        $channelAfter = $this->createMock(\AMQPChannel::class);
        $channelAfter->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channelAfter, 5.0, 1);

        // getChannel is called: 1) confirmChannel() in 1st send,
        // 2) connect() during reconnect, 3) confirmChannel() in 2nd send.
        $this->connection
            ->method('getChannel')
            ->willReturnOnConsecutiveCalls($channelBefore, $channelAfter, $channelAfter);

        // checkHeartbeat: 1st send → false, 2nd send → true (reconnect).
        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false, true);

        $this->connection
            ->expects($this->once())
            ->method('reconnect');

        // After reconnect, connect() recreates the exchange via the factory.
        $this->factory
            ->method('createExchange')
            ->willReturn($this->exchange);

        $this->connection
            ->expects($this->exactly(2))
            ->method('updateActivity');

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->exactly(2))
            ->method('publish');

        $sender = $this->createSender($options);
        $sender->send(new Envelope(new \stdClass()));
        $sender->send(new Envelope(new \stdClass()));
    }

    public function testSendWithoutConfirmTimeoutDoesNotEnableConfirms(): void
    {
        $options = ['exchange' => 'test_exchange'];

        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->never())->method('confirmSelect');
        $channel->expects($this->never())->method('setConfirmCallback');
        $channel->expects($this->never())->method('waitForConfirm');

        $this->connection
            ->expects($this->never())
            ->method('getChannel');

        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->expects($this->once())
            ->method('updateActivity');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithZeroConfirmTimeoutDoesNotEnableConfirms(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 0];

        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->never())->method('confirmSelect');
        $channel->expects($this->never())->method('setConfirmCallback');
        $channel->expects($this->never())->method('waitForConfirm');

        $this->connection
            ->expects($this->never())
            ->method('getChannel');

        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->expects($this->once())
            ->method('updateActivity');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    /**
     * `confirm_timeout=0` is a duration, not a feature flag (#244): with
     * confirms enabled it means "wait indefinitely", matching ext-amqp.
     */
    public function testPublisherConfirmsWithZeroTimeoutWaitsIndefinitely(): void
    {
        $options = ['exchange' => 'test_exchange', 'publisher_confirms' => true, 'confirm_timeout' => 0];

        $channel = $this->createMock(\AMQPChannel::class);
        $channel->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channel, 0.0, 1);

        $this->connection->method('getChannel')->willReturn($channel);

        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->once())->method('updateActivity');

        $this->createSender($options)->send(new Envelope(new \stdClass()));
    }

    public function testPublisherConfirmsExplicitFalseDisablesEvenWithPositiveTimeout(): void
    {
        $options = ['exchange' => 'test_exchange', 'publisher_confirms' => false, 'confirm_timeout' => 5];

        $this->connection->expects($this->never())->method('getChannel');

        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->once())->method('publish');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->once())->method('updateActivity');

        $this->createSender($options)->send(new Envelope(new \stdClass()));
    }

    public function testInvalidPublisherConfirmsThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('publisher_confirms');

        $this->createSender(['exchange' => 'test_exchange', 'publisher_confirms' => 'maybe']);
    }

    public function testSendWithConfirmTimeoutAndRetryCallsConfirmSelectOnceButWaitsForEachPublish(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5, 'retry' => true];

        $channel = $this->createMock(\AMQPChannel::class);
        // confirm.select is a per-channel setting; it is sent only once even
        // when retry re-invokes the publish callback on the same channel (#307).
        $channel->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channel, 5.0, 2);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('isConnected')
            ->willReturn(true);

        $this->connection
            ->expects($this->exactly(2))
            ->method('updateActivity');

        $envelope = new Envelope(new \stdClass());

        $retry = $this->createMock(ConnectionRetryInterface::class);
        $retry
            ->method('withRetry')
            ->willReturnCallback(function (callable $callback): void {
                $callback();
                $callback();
            });

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->exactly(2))
            ->method('publish');

        $sender = $this->createSenderWithRetry($options, $retry);
        $sender->send($envelope);
    }

    public function testSendWithNegativeConfirmTimeoutThrowsException(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => -1];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('confirm_timeout must be a non-negative value');

        new Sender($this->factory, $this->connection, $this->serializer, $options, $this->setup);
    }

    public function testSendWithNegativeFloatConfirmTimeoutThrowsException(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => -0.5];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('confirm_timeout must be a non-negative value');

        new Sender($this->factory, $this->connection, $this->serializer, $options, $this->setup);
    }

    public function testSendWithPriorityStampAddsPriorityToAttributes(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $priorityStamp = new AmqpPriorityStamp(7);
        $envelope = new Envelope(new \stdClass(), [$priorityStamp]);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                '',
                \AMQP_NOPARAM,
                ['priority' => 7],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithPriorityStampOverridesAmqpStampPriority(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $amqpStamp = new AmqpStamp('key', \AMQP_NOPARAM, ['priority' => 2]);
        $priorityStamp = new AmqpPriorityStamp(8);
        $envelope = new Envelope(new \stdClass(), [$amqpStamp, $priorityStamp]);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                'key',
                \AMQP_NOPARAM,
                ['priority' => 8],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithoutPriorityStampDoesNotAddPriority(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                'test',
                '',
                \AMQP_NOPARAM,
                [],
            );

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithDelayStampUsesDelayExchange(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $delayMs = 5000;
        $delayStamp = new AmqpDelayStamp($delayMs);
        $envelope = new Envelope(new \stdClass(), [$delayStamp]);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->expects($this->once())
            ->method('createExchange')
            ->with($channel)
            ->willReturn($delayExchange);

        $delayExchange
            ->expects($this->once())
            ->method('setName')
            ->with('test_exchange_delay');

        $delayExchange
            ->expects($this->once())
            ->method('setType')
            ->with(\AMQP_EX_TYPE_DIRECT);

        $delayExchange
            ->expects($this->once())
            ->method('setFlags')
            ->with(\AMQP_DURABLE);

        $delayExchange
            ->expects($this->once())
            ->method('declareExchange');

        $queue = $this->createMock(\AMQPQueue::class);
        $queue->expects($this->once())->method('setName')->with('delay_5000_');
        $queue->expects($this->once())->method('setFlags')->with(\AMQP_DURABLE);
        $queue->expects($this->exactly(2))->method('setArgument')->willReturnCallback(function (string $key, mixed $value) use ($delayMs): void {
            static $call = 0;
            ++$call;
            if ($call === 1) {
                $this->assertSame('x-message-ttl', $key);
                $this->assertSame($delayMs, $value);
            } elseif ($call === 2) {
                $this->assertSame('x-dead-letter-exchange', $key);
                $this->assertSame('test_exchange', $value);
            } else {
                $this->fail('unexpected extra queue argument: ' . $key);
            }
        });
        $queue->expects($this->once())->method('declareQueue');
        // Bound with the message's own routing key (#276), not the queue name.
        $queue->expects($this->once())->method('bind')->with('test_exchange_delay', '');

        $this->factory
            ->expects($this->once())
            ->method('createQueue')
            ->with($channel)
            ->willReturn($queue);

        $delayExchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                '{"message":"test"}',
                '',
                \AMQP_NOPARAM,
                [],
            );

        $this->serializer
            ->expects($this->once())
            ->method('encode')
            ->with($envelope)
            ->willReturn(['body' => '{"message":"test"}', 'headers' => []]);

        $this->setup
            ->expects($this->once())
            ->method('setupExchange');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithDelayUsesRoutingKeyFromStamp(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $routingKey = 'my.routing.key';
        $delayMs = 3000;
        $delayStamp = new AmqpDelayStamp($delayMs);
        $amqpStamp = new AmqpStamp($routingKey);
        $envelope = new Envelope(new \stdClass(), [$amqpStamp, $delayStamp]);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->expects($this->once())
            ->method('createExchange')
            ->with($channel)
            ->willReturn($delayExchange);

        $delayExchange
            ->expects($this->once())
            ->method('setName')
            ->with('test_exchange_delay');

        $delayExchange
            ->expects($this->once())
            ->method('setType')
            ->with(\AMQP_EX_TYPE_DIRECT);

        $delayExchange
            ->expects($this->once())
            ->method('setFlags')
            ->with(\AMQP_DURABLE);

        $delayExchange
            ->expects($this->once())
            ->method('declareExchange');

        $queue = $this->createMock(\AMQPQueue::class);
        $queue->expects($this->once())->method('setName')->with('delay_3000_my.routing.key');
        $queue->expects($this->once())->method('setFlags')->with(\AMQP_DURABLE);
        $queue->expects($this->exactly(2))->method('setArgument')->willReturnCallback(function (string $key, mixed $value) use ($delayMs): void {
            static $call = 0;
            ++$call;
            if ($call === 1) {
                $this->assertSame('x-message-ttl', $key);
                $this->assertSame($delayMs, $value);
            } elseif ($call === 2) {
                $this->assertSame('x-dead-letter-exchange', $key);
                $this->assertSame('test_exchange', $value);
            } else {
                $this->fail('unexpected extra queue argument: ' . $key);
            }
        });
        $queue->expects($this->once())->method('declareQueue');
        // Bound with the message's own routing key (#276), not the queue name.
        $queue->expects($this->once())->method('bind')->with('test_exchange_delay', $routingKey);

        $this->factory
            ->expects($this->once())
            ->method('createQueue')
            ->with($channel)
            ->willReturn($queue);

        $delayExchange
            ->expects($this->once())
            ->method('publish')
            ->with(
                '{"message":"test"}',
                'my.routing.key',
                \AMQP_NOPARAM,
                [],
            );

        $this->serializer
            ->expects($this->once())
            ->method('encode')
            ->with($envelope)
            ->willReturn(['body' => '{"message":"test"}', 'headers' => []]);

        $this->setup
            ->expects($this->once())
            ->method('setupExchange');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithDelayAndConfirmTimeoutEnablesConfirms(): void
    {
        $options = ['exchange' => 'test_exchange', 'confirm_timeout' => 5];
        $delayStamp = new AmqpDelayStamp(1000);
        $envelope = new Envelope(new \stdClass(), [$delayStamp]);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $channel = $this->createMock(\AMQPChannel::class);

        $channel->expects($this->once())->method('confirmSelect');
        $this->expectConfirmCallbacks($channel, 5.0, 1);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->method('createExchange')
            ->willReturn($delayExchange);

        $delayExchange
            ->method('declareExchange');

        $queue = $this->createMock(\AMQPQueue::class);
        $queue->method('declareQueue');

        $this->factory
            ->method('createQueue')
            ->willReturn($queue);

        $delayExchange
            ->expects($this->once())
            ->method('publish');

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->setup->method('setupExchange');

        $this->connection
            ->expects($this->once())
            ->method('updateActivity');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithDelayQueueIsCreatedOnlyOnceForSameDelayAndRoutingKey(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $delayStamp = new AmqpDelayStamp(2000);
        $envelope1 = new Envelope(new \stdClass(), [$delayStamp]);
        $envelope2 = new Envelope(new \stdClass(), [$delayStamp]);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->method('createExchange')
            ->willReturn($delayExchange);

        $delayExchange
            ->method('declareExchange');

        $queue = $this->createMock(\AMQPQueue::class);
        $queue->method('declareQueue');

        // Factory should only create one queue for the same delay/routing key combo
        $this->factory
            ->expects($this->once())
            ->method('createQueue')
            ->willReturn($queue);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $delayExchange
            ->expects($this->exactly(2))
            ->method('publish');

        $this->setup->method('setupExchange');

        $sender = $this->createSender($options);
        $sender->send($envelope1);
        $sender->send($envelope2);
    }

    public function testSendWithoutDelayStampDoesNotCreateDelayExchange(): void
    {
        $options = ['exchange' => 'test_exchange'];
        $envelope = new Envelope(new \stdClass());

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        // Factory should only create the main exchange, not the delay exchange
        $this->factory
            ->expects($this->never())
            ->method('createQueue');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithCustomDelayExchangeName(): void
    {
        $options = [
            'exchange' => 'test_exchange',
            'delay' => ['exchange_name' => 'custom_delay_exchange'],
        ];
        $delayStamp = new AmqpDelayStamp(1000);
        $envelope = new Envelope(new \stdClass(), [$delayStamp]);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->method('createExchange')
            ->willReturn($delayExchange);

        $delayExchange
            ->expects($this->once())
            ->method('setName')
            ->with('custom_delay_exchange');

        $delayExchange
            ->method('declareExchange');

        $this->factory
            ->method('createQueue')
            ->willReturn($this->createMock(\AMQPQueue::class));

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->setup->method('setupExchange');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    public function testSendWithCustomDelayQueueNamePattern(): void
    {
        $options = [
            'exchange' => 'test_exchange',
            'delay' => ['queue_name_pattern' => 'custom_{delay}_ms_{queue}'],
        ];
        $delayStamp = new AmqpDelayStamp(2000);
        $routingKey = 'my.routing.key';
        $amqpStamp = new AmqpStamp($routingKey);
        $envelope = new Envelope(new \stdClass(), [$amqpStamp, $delayStamp]);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->method('createExchange')
            ->willReturn($delayExchange);

        $delayExchange
            ->method('declareExchange');

        $queue = $this->createMock(\AMQPQueue::class);
        $queue->expects($this->once())->method('setName')->with('custom_2000_ms_my.routing.key');

        $this->factory
            ->method('createQueue')
            ->willReturn($queue);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        // Published with the message's own routing key (#276).
        $delayExchange
            ->method('publish')
            ->with('test', 'my.routing.key', \AMQP_NOPARAM, []);

        $this->setup->method('setupExchange');

        $sender = $this->createSender($options);
        $sender->send($envelope);
    }

    /**
     * A custom pattern without {queue} maps several routing keys to one delay
     * queue; each key must still be bound and published under its own routing
     * key so the dead-lettered message is not rewritten to the first key
     * (#276).
     */
    public function testCustomDelayPatternWithoutQueueKeepsEachRoutingKey(): void
    {
        $options = ['exchange' => 'test_exchange', 'delay' => ['queue_name_pattern' => 'dl_{delay}']];
        $envelope = fn(string $routingKey): Envelope => new Envelope(new \stdClass(), [
            new AmqpStamp($routingKey),
            new AmqpDelayStamp(500),
        ]);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $channel = $this->createMock(\AMQPChannel::class);
        $queue = $this->createMock(\AMQPQueue::class);

        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createExchange')->willReturn($delayExchange);
        $delayExchange->method('declareExchange');
        $queue->method('setName')->with('dl_500');
        $this->factory->method('createQueue')->willReturn($queue);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->setup->method('setupExchange');

        // Declared once, bound once per distinct routing key.
        $queue->expects($this->once())->method('declareQueue');
        $bindings = [];
        $queue
            ->expects($this->exactly(2))
            ->method('bind')
            ->willReturnCallback(function (string $exchange, string $routingKey) use (&$bindings): void {
                $bindings[] = $routingKey;
            });

        $published = [];
        $delayExchange
            ->expects($this->exactly(2))
            ->method('publish')
            ->willReturnCallback(function (string $body, string $routingKey) use (&$published): void {
                $published[] = $routingKey;
            });

        $sender = $this->createSender($options);
        $sender->send($envelope('rk1'));
        $sender->send($envelope('rk2'));

        $this->assertSame(['rk1', 'rk2'], $bindings);
        $this->assertSame(['rk1', 'rk2'], $published);
    }

    /**
     * The in-process delay-queue cache must not grow without bound when a
     * worker publishes many distinct (delay, routing key) pairs (#211).
     */
    public function testDelayQueueCacheIsBoundedByMaxTrackedQueues(): void
    {
        $options = [
            'exchange' => 'test_exchange',
            'delay' => ['max_tracked_queues' => 3],
        ];

        $delayExchange = $this->createMock(\AMQPExchange::class);

        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('isConnected')->willReturn(true);
        $this->connection->method('getChannel')->willReturn($this->createMock(\AMQPChannel::class));
        $this->factory->method('createExchange')->willReturn($delayExchange);
        $delayExchange->method('declareExchange');
        $delayExchange->method('publish');
        $this->factory->method('createQueue')->willReturn($this->createMock(\AMQPQueue::class));
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->setup->method('setupExchange');

        $sender = $this->createSender($options);

        for ($i = 1; $i <= 10; $i++) {
            $sender->send(new Envelope(new \stdClass(), [
                new AmqpStamp('rk' . $i),
                new AmqpDelayStamp($i * 1000),
            ]));
        }

        $reflection = new \ReflectionClass(Sender::class);
        /** @var array<string, true> $created */
        $created = $reflection->getProperty('delayQueuesCreated')->getValue($sender);
        /** @var array<string, array<string, true>> $bindings */
        $bindings = $reflection->getProperty('delayQueueBindings')->getValue($sender);

        $this->assertCount(3, $created);
        $this->assertLessThanOrEqual(3, count($bindings));
    }

    /**
     * Evicting an entry only forgets the local optimisation: the next publish
     * re-declares the queue, which must stay safe (idempotent on the broker).
     */
    public function testEvictedDelayQueueIsRedeclaredOnNextSend(): void
    {
        $options = [
            'exchange' => 'test_exchange',
            'delay' => ['max_tracked_queues' => 2],
        ];

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $queue = $this->createMock(\AMQPQueue::class);

        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('isConnected')->willReturn(true);
        $this->connection->method('getChannel')->willReturn($this->createMock(\AMQPChannel::class));
        $this->factory->method('createExchange')->willReturn($delayExchange);
        $delayExchange->method('declareExchange');
        $delayExchange->method('publish');
        $this->factory->method('createQueue')->willReturn($queue);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->setup->method('setupExchange');

        // rk1, rk2, rk3 evicts rk1; sending rk1 again re-declares it.
        $queue->expects($this->exactly(4))->method('declareQueue');

        $sender = $this->createSender($options);

        foreach (['rk1', 'rk2', 'rk3', 'rk1'] as $routingKey) {
            $sender->send(new Envelope(new \stdClass(), [
                new AmqpStamp($routingKey),
                new AmqpDelayStamp(500),
            ]));
        }
    }

    /**
     * A non-positive limit would make the cache useless (and could evict the
     * entry just inserted); it is clamped to at least 1 (#211).
     */
    public function testMaxTrackedQueuesIsClampedToAtLeastOne(): void
    {
        $sender = $this->createSender([
            'exchange' => 'test_exchange',
            'delay' => ['max_tracked_queues' => 0],
        ]);

        $reflection = new \ReflectionClass(Sender::class);
        $this->assertSame(1, $reflection->getProperty('maxTrackedDelayQueues')->getValue($sender));
    }

    /**
     * By default a reconnect does not re-declare durable topology (#308): the
     * setup flag is left alone, so setupExchange() after the reconnect is a
     * no-op at the InfrastructureSetup level.
     */
    public function testReconnectDoesNotResetSetupByDefault(): void
    {
        $options = ['exchange' => 'test_exchange', 'auto_setup' => true];

        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(true);

        $this->connection
            ->expects($this->once())
            ->method('reconnect');

        $this->setup
            ->expects($this->never())
            ->method('resetSetup');

        $this->setup
            ->expects($this->once())
            ->method('setupExchange');

        $this->factory
            ->method('createExchange')
            ->willReturn($this->exchange);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange->method('publish');

        $this->connection
            ->method('isConnected')
            ->willReturn(true);

        $sender = $this->createSender($options);
        $sender->send(new Envelope(new \stdClass()));
    }

    /**
     * With redeclare_on_reconnect=true, ensureConnected() resets the setup flag
     * after a heartbeat-stale reconnect so auto_setup re-declares topology on
     * the fresh connection (#308, #273).
     */
    public function testReconnectCallsResetSetupWhenEnabled(): void
    {
        $options = ['exchange' => 'test_exchange', 'auto_setup' => true, 'redeclare_on_reconnect' => true];

        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(true);

        $this->connection
            ->expects($this->once())
            ->method('reconnect');

        $this->setup
            ->expects($this->once())
            ->method('resetSetup');

        $this->setup
            ->expects($this->once())
            ->method('setupExchange');

        $this->factory
            ->method('createExchange')
            ->willReturn($this->exchange);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange->method('publish');

        $this->connection
            ->method('isConnected')
            ->willReturn(true);

        $sender = $this->createSender($options);
        $sender->send(new Envelope(new \stdClass()));
    }

    /**
     * Fix (b) for #273: when retry is enabled, the send path must check
     * isConnected() before publishing so that a total broker outage is
     * surfaced as an exception to the retry wrapper instead of being
     * swallowed by fire-and-forget publish.
     */
    public function testRetryChecksIsConnectedBeforePublish(): void
    {
        $options = ['exchange' => 'test_exchange', 'retry' => true];

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->expects($this->atLeastOnce())
            ->method('isConnected')
            ->willReturn(true);

        $this->connection
            ->expects($this->once())
            ->method('updateActivity');

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish');

        $retry = $this->createMock(ConnectionRetryInterface::class);
        $retry
            ->method('withRetry')
            ->willReturnCallback(function (callable $callback): void {
                $callback();
            });

        $sender = $this->createSenderWithRetry($options, $retry);
        $sender->send(new Envelope(new \stdClass()));
    }

    /**
     * Fix (b) for #273: when retry is enabled and isConnected() returns false,
     * the sender must reconnect and re-declare topology (resetSetup) before
     * the retry callback publishes — otherwise the publish is fire-and-forget
     * against a dead socket and the message is silently lost.
     */
    public function testRetryReconnectsWhenConnectionIsDown(): void
    {
        $options = ['exchange' => 'test_exchange', 'retry' => true, 'auto_setup' => true, 'redeclare_on_reconnect' => true];

        $channel = $this->createMock(\AMQPChannel::class);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        // First isConnected() returns false (broker down), then true (reconnected).
        $this->connection
            ->method('isConnected')
            ->willReturn(false, true);

        $this->connection
            ->expects($this->once())
            ->method('reconnect');

        $this->setup
            ->expects($this->once())
            ->method('resetSetup');

        // One pre-retry call, plus one after the mid-retry reconnect so the
        // exchange is declared for this attempt (#308).
        $this->setup
            ->expects($this->exactly(2))
            ->method('setupExchange');

        $this->connection
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->method('createExchange')
            ->willReturn($this->exchange);

        $this->connection
            ->expects($this->once())
            ->method('updateActivity');

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        $this->exchange
            ->expects($this->once())
            ->method('publish');

        $retry = $this->createMock(ConnectionRetryInterface::class);
        $retry
            ->method('withRetry')
            ->willReturnCallback(function (callable $callback): void {
                $callback();
            });

        $sender = $this->createSenderWithRetry($options, $retry);
        $sender->send(new Envelope(new \stdClass()));
    }

    /**
     * A mid-retry reconnect replaces the exchange with one bound to the new
     * channel, so the publish has to go through that fresh object. Capturing the
     * exchange when the closure was built would publish on the dead channel and
     * silently lose the message (#273/#308).
     *
     * This deliberately uses two distinct exchange mocks; the test above reuses
     * one mock for both, so it cannot tell the two apart. The Sender is built
     * directly rather than through createSenderWithRetry(), because that helper
     * pre-seeds the exchange property and so would skip the first
     * createExchange() call this test depends on.
     */
    public function testRetryPublishesThroughTheExchangeFromAfterTheReconnect(): void
    {
        $options = ['exchange' => 'test_exchange', 'retry' => true, 'auto_setup' => true, 'redeclare_on_reconnect' => true];

        $staleExchange = $this->createMock(\AMQPExchange::class);
        $freshExchange = $this->createMock(\AMQPExchange::class);

        $this->connection->method('checkHeartbeat')->willReturn(false);
        // First attempt finds the broker down; the retry is connected.
        $this->connection->method('isConnected')->willReturn(false, true);
        $this->connection->expects($this->once())->method('reconnect');
        $this->connection->method('getChannel')->willReturn($this->createMock(\AMQPChannel::class));

        $this->setup->expects($this->exactly(2))->method('setupExchange');
        $this->connection->expects($this->once())->method('updateActivity');

        // send() creates the exchange, then the mid-retry reconnect creates a new one.
        $this->factory
            ->expects($this->exactly(2))
            ->method('createExchange')
            ->willReturn($staleExchange, $freshExchange);

        $this->serializer
            ->method('encode')
            ->willReturn(['body' => 'test', 'headers' => []]);

        // The publish must land on the exchange created after the reconnect.
        $staleExchange->expects($this->never())->method('publish');
        $freshExchange->expects($this->once())->method('publish');

        $retry = $this->createMock(ConnectionRetryInterface::class);
        $retry
            ->method('withRetry')
            ->willReturnCallback(function (callable $callback): void {
                $callback();
            });

        $sender = new Sender($this->factory, $this->connection, $this->serializer, $options, $this->setup, $retry);
        $sender->send(new Envelope(new \stdClass()));
    }

    /**
     * A publisher-controlled routing key with characters that are unsafe for
     * AMQP entity names must be rejected before any declaration (#289).
     */
    public function testSendWithDelayRejectsUnsafeRoutingKey(): void
    {
        $this->serializer->method('encode')->willReturn(['body' => 'x', 'headers' => []]);

        $this->factory->expects($this->never())->method('createExchange');
        $this->factory->expects($this->never())->method('createQueue');

        $envelope = new Envelope(new \stdClass(), [
            new AmqpDelayStamp(1000),
            new AmqpStamp('evil{queue}/../x'),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('delay entity name');

        $this->createSender(['exchange' => 'test_exchange'])->send($envelope);
    }

    public function testSendWithDelayRejectsRoutingKeyLongerThanAmqpLimit(): void
    {
        $this->serializer->method('encode')->willReturn(['body' => 'x', 'headers' => []]);

        $envelope = new Envelope(new \stdClass(), [
            new AmqpDelayStamp(1000),
            new AmqpStamp(str_repeat('a', 256)),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('255-byte limit');

        $this->createSender(['exchange' => 'test_exchange'])->send($envelope);
    }

    public function testSendWithDelayRejectsOverlongDelayQueueName(): void
    {
        $this->serializer->method('encode')->willReturn(['body' => 'x', 'headers' => []]);

        $envelope = new Envelope(new \stdClass(), [
            new AmqpDelayStamp(1000),
            new AmqpStamp('abc'),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the AMQP 255-byte limit');

        $this->createSender([
            'exchange' => 'test_exchange',
            'delay' => ['queue_name_pattern' => str_repeat('p', 256)],
        ])->send($envelope);
    }

    /**
     * PCRE `$` also matches before a trailing newline; the safety check must
     * reject a key ending in "\n" (regression guard for the unanchored regex).
     */
    public function testSendWithDelayRejectsRoutingKeyWithTrailingNewline(): void
    {
        $this->serializer->method('encode')->willReturn(['body' => 'x', 'headers' => []]);

        $envelope = new Envelope(new \stdClass(), [
            new AmqpDelayStamp(1000),
            new AmqpStamp("abc\n"),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('delay entity name');

        $this->createSender(['exchange' => 'test_exchange'])->send($envelope);
    }

    /**
     * Validation runs before the retry wrapper, so a bad routing key keeps its
     * InvalidArgumentException type and is not retried (#289).
     */
    public function testSendWithDelayValidationIsNotWrappedByRetry(): void
    {
        $this->serializer->method('encode')->willReturn(['body' => 'x', 'headers' => []]);

        $retry = $this->createMock(ConnectionRetryInterface::class);
        $retry->expects($this->never())->method('withRetry');

        $envelope = new Envelope(new \stdClass(), [
            new AmqpDelayStamp(1000),
            new AmqpStamp('bad/key'),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('delay entity name');

        $this->createSenderWithRetry(['exchange' => 'test_exchange', 'retry' => true], $retry)->send($envelope);
    }

    /**
     * auto_setup runs inside the retried operation, so a transient declaration
     * failure is retried rather than escaping send() before the wrapper (#281).
     */
    public function testTransientSetupFailureIsRetriedWhenRetryEnabled(): void
    {
        $options = ['exchange' => 'test_exchange', 'retry' => true, 'auto_setup' => true];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('isConnected')->willReturn(true);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->method('publish');

        $attempts = 0;
        $this->setup
            ->expects($this->exactly(2))
            ->method('setupExchange')
            ->willReturnCallback(function () use (&$attempts): void {
                if (++$attempts === 1) {
                    throw new \AMQPConnectionException('broker hiccup');
                }
            });

        $retry = $this->createMock(\CrazyGoat\TheConsoomer\ConnectionRetryInterface::class);
        $retry->method('withRetry')->willReturnCallback(function (\Closure $operation): mixed {
            $tries = 0;
            while (true) {
                try {
                    $operation();

                    return null;
                } catch (\AMQPException $exception) {
                    if (++$tries >= 2) {
                        throw $exception;
                    }
                }
            }
        });

        $this->createSenderWithRetry($options, $retry)->send(new Envelope(new \stdClass()));

        $this->assertSame(2, $attempts);
    }

    /**
     * The options are typed with the shape Sender documents, so every one of the
     * ~50 call sites is checked against it rather than against
     * array<string, mixed>.
     *
     * @param array{
     *     exchange?: string,
     *     default_publish_routing_key?: string,
     *     auto_setup?: bool|int,
     *     redeclare_on_reconnect?: bool|int,
     *     retry?: bool|int,
     *     publisher_confirms?: bool|int|string,
     *     confirm_timeout?: float|int,
     *     delay?: array{
     *         exchange_name?: string,
     *         queue_name_pattern?: string,
     *         max_tracked_queues?: int,
     *     },
     * } $options
     */
    private function createSender(array $options, ?\Psr\Log\LoggerInterface $logger = null): Sender
    {
        $sender = new Sender($this->factory, $this->connection, $this->serializer, $options, $this->setup, null, $logger);

        $reflection = new \ReflectionClass(Sender::class);
        $exchangeProperty = $reflection->getProperty('exchange');
        $exchangeProperty->setValue($sender, $this->exchange);

        return $sender;
    }

    /**
     * @param array{
     *     exchange?: string,
     *     default_publish_routing_key?: string,
     *     auto_setup?: bool|int,
     *     redeclare_on_reconnect?: bool|int,
     *     retry?: bool|int,
     *     publisher_confirms?: bool|int|string,
     *     confirm_timeout?: float|int,
     *     delay?: array{
     *         exchange_name?: string,
     *         queue_name_pattern?: string,
     *         max_tracked_queues?: int,
     *     },
     *     routing_key?: string,
     * } $options
     */
    private function createSenderWithRetry(array $options, ConnectionRetryInterface $retry): Sender
    {
        $sender = new Sender($this->factory, $this->connection, $this->serializer, $options, $this->setup, $retry);

        $reflection = new \ReflectionClass(Sender::class);
        $exchangeProperty = $reflection->getProperty('exchange');
        $exchangeProperty->setValue($sender, $this->exchange);

        return $sender;
    }

    /**
     * The heartbeat-stale reconnect path in ensureConnected() must clear every
     * per-channel cache through the shared reset helper, including the
     * confirm/return buffers from #429 and #457 (#459).
     */
    public function testHeartbeatReconnectResetsAllPerChannelState(): void
    {
        $freshExchange = $this->createMock(\AMQPExchange::class);
        $freshChannel = $this->createMock(\AMQPChannel::class);

        $this->connection->method('checkHeartbeat')->willReturn(true);
        $this->connection->expects($this->once())->method('reconnect');
        $this->connection->method('getChannel')->willReturn($freshChannel);
        $this->factory->method('createExchange')->willReturn($freshExchange);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->never())->method('publish');
        $freshExchange->expects($this->once())->method('publish');

        $sender = $this->createSender(['exchange' => 'test_exchange']);
        $this->seedPerChannelState($sender, $this->exchange, $freshChannel);

        $sender->send(new Envelope(new \stdClass()));

        $this->assertStateAfterReconnect($sender, $freshExchange);
    }

    /**
     * The mid-retry reconnect path must clear the same per-channel state as
     * ensureConnected() (#459).
     */
    public function testRetryReconnectResetsAllPerChannelState(): void
    {
        $freshExchange = $this->createMock(\AMQPExchange::class);
        $freshChannel = $this->createMock(\AMQPChannel::class);

        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('isConnected')->willReturn(false, true);
        $this->connection->expects($this->once())->method('reconnect');
        $this->connection->method('getChannel')->willReturn($freshChannel);
        $this->factory->method('createExchange')->willReturn($freshExchange);
        $this->serializer->method('encode')->willReturn(['body' => 'test', 'headers' => []]);
        $this->exchange->expects($this->never())->method('publish');
        $freshExchange->expects($this->once())->method('publish');

        $retry = $this->createMock(ConnectionRetryInterface::class);
        $retry->method('withRetry')->willReturnCallback(function (callable $callback): void {
            $callback();
        });

        $sender = $this->createSenderWithRetry(['exchange' => 'test_exchange', 'retry' => true], $retry);
        $this->seedPerChannelState($sender, $this->exchange, $freshChannel);

        $sender->send(new Envelope(new \stdClass()));

        $this->assertStateAfterReconnect($sender, $freshExchange);
    }

    private function seedPerChannelState(Sender $sender, \AMQPExchange $staleExchange, \AMQPChannel $staleChannel): void
    {
        $reflection = new \ReflectionClass(Sender::class);
        $reflection->getProperty('exchange')->setValue($sender, $staleExchange);
        $reflection->getProperty('delayExchange')->setValue($sender, $staleExchange);
        $reflection->getProperty('delayQueuesCreated')->setValue($sender, ['delay_100_q' => true]);
        $reflection->getProperty('delayQueueBindings')->setValue($sender, ['delay_100_q' => ['rk' => true]]);
        $reflection->getProperty('confirmedChannel')->setValue($sender, $staleChannel);
        $reflection->getProperty('confirmResults')->setValue($sender, [1 => ['ack' => true, 'requeue' => false]]);
        $reflection->getProperty('returnedMessages')->setValue($sender, [[
            'reply_code' => 312,
            'reply_text' => 'NO_ROUTE',
            'exchange' => 'test_exchange',
            'routing_key' => 'rk',
            'body_size' => 4,
        ]]);
    }

    private function assertStateAfterReconnect(Sender $sender, \AMQPExchange $freshExchange): void
    {
        $reflection = new \ReflectionClass(Sender::class);
        $this->assertSame($freshExchange, $reflection->getProperty('exchange')->getValue($sender));
        $this->assertNull($reflection->getProperty('delayExchange')->getValue($sender));
        $this->assertSame([], $reflection->getProperty('delayQueuesCreated')->getValue($sender));
        $this->assertSame([], $reflection->getProperty('delayQueueBindings')->getValue($sender));
        $this->assertNull($reflection->getProperty('confirmedChannel')->getValue($sender));
        $this->assertSame([], $reflection->getProperty('confirmResults')->getValue($sender));
        $this->assertSame([], $reflection->getProperty('returnedMessages')->getValue($sender));
    }

    /**
     * Makes an AMQPChannel mock behave like ext-amqp with a confirm callback
     * registered (#429): waitForConfirm() invokes the ack or nack callback with
     * the next delivery tag, and the callback's false return ends the wait.
     */
    private function expectConfirmCallbacks(
        \AMQPChannel&MockObject $channel,
        float $timeout,
        int $waits,
        bool $nack = false,
        bool $returnTrue = false,
        bool $fireFrame = true,
    ): void {
        $ack = null;
        $nackCallback = null;
        $tag = 0;

        $channel->expects($this->once())->method('setConfirmCallback')->willReturnCallback(
            function (?callable $ackCallback, ?callable $nackCb = null) use (&$ack, &$nackCallback): void {
                $this->assertIsCallable($ackCallback);
                $this->assertIsCallable($nackCb);
                $ack = $ackCallback;
                $nackCallback = $nackCb;
            },
        );

        $channel->expects($this->exactly($waits))->method('waitForConfirm')->with($timeout)->willReturnCallback(
            function () use (&$ack, &$nackCallback, &$tag, $nack, $fireFrame, $returnTrue): void {
                if (!$fireFrame) {
                    return;
                }
                ++$tag;
                $callback = $nack ? $nackCallback : $ack;
                $this->assertIsCallable($callback);
                $result = $nack
                    ? $callback($tag, false, false)
                    : $callback($tag, false);
                $this->assertSame($returnTrue, $result);
            },
        );
    }
}
