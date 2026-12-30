<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\Unit;

use CrazyGoat\TheConsoomer\AmqpFactoryInterface;
use CrazyGoat\TheConsoomer\AmqpTransport;
use CrazyGoat\TheConsoomer\AmqpTransportFactory;
use CrazyGoat\TheConsoomer\InfrastructureSetup;
use CrazyGoat\TheConsoomer\OptionValidator;
use CrazyGoat\TheConsoomer\Receiver;
use CrazyGoat\TheConsoomer\Sender;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @phpstan-import-type AmqpOptions from AmqpTransportFactory
 */
class AmqpTransportFactoryTest extends TestCase
{
    public function testSupportsReturnsTrueForAmqpConsoomerDsn(): void
    {
        $factory = new AmqpTransportFactory();

        $result = $factory->supports('amqp-consoomer://localhost:5672/%2f/messages', []);

        $this->assertTrue($result);
    }

    public function testSupportsReturnsTrueForAmqpsConsoomerScheme(): void
    {
        $factory = new AmqpTransportFactory();

        $result = $factory->supports('amqps-consoomer://localhost:5672/%2f/messages', []);

        $this->assertTrue($result);
    }

    public function testSupportsReturnsFalseForOtherDsn(): void
    {
        $factory = new AmqpTransportFactory();

        $result = $factory->supports('doctrine://default', []);

        $this->assertFalse($result);
    }

    /**
     * @return array{AmqpFactoryInterface&\PHPUnit\Framework\MockObject\MockObject, \AMQPConnection&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function createMockFactoryAndConnection(): array
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->willReturn($connection);

        $connection
            ->expects($this->never())
            ->method('connect');

        $connection
            ->expects($this->never())
            ->method('pconnect');

        return [$factory, $connection];
    }

    public function testCreateTransportCreatesAmqpTransport(): void
    {
        [$factory, $connection] = $this->createMockFactoryAndConnection();
        $serializer = $this->createMock(SerializerInterface::class);

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange',
            ['queue' => 'test-queue'],
            $serializer,
            $factory,
        );

        $this->assertInstanceOf(AmqpTransport::class, $transport);
    }

    public function testCreateTransportAppliesReadWriteAndConnectTimeouts(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);
        $serializer = $this->createMock(SerializerInterface::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->with($this->callback(static fn(array $options): bool => ($options['connect_timeout'] ?? null) === 5))
            ->willReturn($connection);

        $connection->expects($this->once())->method('setReadTimeout')->with(2.0);
        $connection->expects($this->once())->method('setWriteTimeout')->with(3.0);
        $connection->expects($this->never())->method('connect');

        AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange?read_timeout=2&write_timeout=3&connect_timeout=5',
            ['queue' => 'test-queue'],
            $serializer,
            $factory,
        );
    }

    public function testLegacyTimeoutSetsReadTimeoutOnly(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);
        $serializer = $this->createMock(SerializerInterface::class);

        $factory->method('createConnection')->willReturn($connection);

        $connection->expects($this->once())->method('setReadTimeout')->with(4.0);
        $connection->expects($this->never())->method('setWriteTimeout');

        AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange?timeout=4',
            ['queue' => 'test-queue'],
            $serializer,
            $factory,
        );
    }

    public function testProgrammaticTimeoutIsHonoured(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);
        $serializer = $this->createMock(SerializerInterface::class);

        $factory->method('createConnection')->willReturn($connection);

        // #278: `timeout` used to be read from the parsed DSN only, so a
        // programmatic override was silently ignored.
        $connection->expects($this->once())->method('setReadTimeout')->with(7.0);

        AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange',
            ['queue' => 'test-queue', 'timeout' => 7],
            $serializer,
            $factory,
        );
    }

    /**
     * A publish-only transport must be creatable without a queue (#279).
     */
    public function testCreateSendOnlyTransportWithoutQueue(): void
    {
        [$factory, $connection] = $this->createMockFactoryAndConnection();
        $serializer = $this->createMock(SerializerInterface::class);

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange?auto_setup=false',
            [],
            $serializer,
            $factory,
        );

        $this->assertInstanceOf(AmqpTransport::class, $transport);
    }

    public function testCreateTransportWithAmqpsScheme(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->willReturn($connection);

        $factory
            ->expects($this->once())
            ->method('configureSsl')
            ->with(
                $connection,
                $this->callback(function (array $options): true {
                    $this->assertTrue($options['ssl'] ?? false);
                    $this->assertSame(5671, $options['port']);
                    return true;
                }),
            );

        $connection
            ->expects($this->once())
            ->method('setHost')
            ->with('localhost');

        $connection
            ->expects($this->once())
            ->method('setPort')
            ->with(5671);

        $connection
            ->expects($this->never())
            ->method('connect');

        $connection
            ->expects($this->never())
            ->method('pconnect');

        $transport = AmqpTransportFactory::create(
            'amqps-consoomer://guest:guest@localhost/%2f/my_exchange',
            ['exchange' => 'my_exchange', 'queue' => 'my_queue'],
            $this->createMock(SerializerInterface::class),
            $factory,
        );

        $this->assertInstanceOf(AmqpTransport::class, $transport);
    }

    public function testCreateTransportMergesOptionsWithProgrammaticOptionsTakingPrecedence(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);
        $serializer = $this->createMock(SerializerInterface::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->with(
                $this->callback(function (array $options): true {
                    // Programmatic options (retry_count=5) should override DSN options (retry_count=3)
                    $this->assertSame(5, $options['retry_count']);
                    // DSN options should still be present if not overridden
                    $this->assertSame(100000, $options['retry_delay']);
                    return true;
                }),
            )
            ->willReturn($connection);

        $connection
            ->expects($this->never())
            ->method('connect');

        $connection
            ->expects($this->never())
            ->method('pconnect');

        AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/exchange?retry_count=3&retry_delay=100000',
            ['exchange' => 'test-exchange', 'queue' => 'test-queue', 'retry_count' => 5],
            $serializer,
            $factory,
        );
    }

    public function testCreateTransportDoesNotConnectEagerly(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->willReturn($connection);

        $connection
            ->expects($this->never())
            ->method('connect');

        $connection
            ->expects($this->never())
            ->method('pconnect');

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange',
            ['queue' => 'test-queue'],
            $this->createMock(SerializerInterface::class),
            $factory,
        );

        $this->assertInstanceOf(AmqpTransport::class, $transport);
    }

    public function testCreateTransportPersistentDoesNotConnectEagerly(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->willReturn($connection);

        $connection
            ->expects($this->never())
            ->method('connect');

        $connection
            ->expects($this->never())
            ->method('pconnect');

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange',
            ['queue' => 'test-queue', 'persistent' => true],
            $this->createMock(SerializerInterface::class),
            $factory,
        );

        $this->assertInstanceOf(AmqpTransport::class, $transport);
    }

    public function testCreateTransportLazyConnectOccursOnFirstUse(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);
        $channel = $this->createMock(\AMQPChannel::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->willReturn($connection);

        $connection->method('isConnected')->willReturnOnConsecutiveCalls(false, true);
        $factory->method('createChannel')->willReturn($channel);
        $channel->method('isConnected')->willReturn(true);

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange',
            ['queue' => 'test-queue'],
            $this->createMock(SerializerInterface::class),
            $factory,
        );

        $connection
            ->expects($this->once())
            ->method('connect');

        // Trigger lazy connect via getChannel on the underlying Connection
        $ref = new \ReflectionClass($transport);
        $connProp = $ref->getProperty('connection');
        /** @var \CrazyGoat\TheConsoomer\ConnectionInterface $amqpConnection */
        $amqpConnection = $connProp->getValue($transport);
        $amqpConnection->getChannel();
    }

    public function testCreateTransportLazyConnectWithRetryRetriesOnBrokerDown(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);
        $channel = $this->createMock(\AMQPChannel::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->willReturn($connection);

        // First connect fails (broker down), second succeeds
        $connection
            ->expects($this->exactly(2))
            ->method('connect')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new \AMQPConnectionException('Connection refused')),
                null,
            );

        $connection->method('isConnected')->willReturnOnConsecutiveCalls(false, false, true);
        $factory->method('createChannel')->willReturn($channel);
        $channel->method('isConnected')->willReturn(true);

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/exchange?retry=1&retry_count=2&retry_delay=1',
            ['queue' => 'test-queue'],
            $this->createMock(SerializerInterface::class),
            $factory,
        );

        $ref = new \ReflectionClass($transport);
        $connProp = $ref->getProperty('connection');
        /** @var \CrazyGoat\TheConsoomer\ConnectionInterface $amqpConnection */
        $amqpConnection = $connProp->getValue($transport);

        // Should succeed after one retry
        $result = $amqpConnection->getChannel();
        $this->assertSame($channel, $result);
    }

    public function testCreateTransportPassesInfrastructureSetupToReceiverAndSender(): void
    {
        [$factory, $connection] = $this->createMockFactoryAndConnection();
        $serializer = $this->createMock(SerializerInterface::class);

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/vhost/test-exchange',
            ['queue' => 'test-queue'],
            $serializer,
            $factory,
        );

        $reflection = new \ReflectionClass($transport);
        $receiverProperty = $reflection->getProperty('receiver');
        $senderProperty = $reflection->getProperty('sender');

        $receiver = $receiverProperty->getValue($transport);
        $sender = $senderProperty->getValue($transport);

        // The properties are reflected, so nothing about them is typed until it
        // is checked. Both were reflected over without ever being confirmed to
        // be the collaborators the transport is supposed to hold.
        self::assertInstanceOf(Receiver::class, $receiver);
        self::assertInstanceOf(Sender::class, $sender);

        $receiverReflection = new \ReflectionClass($receiver);
        $senderReflection = new \ReflectionClass($sender);

        $receiverSetupProperty = $receiverReflection->getProperty('setup');
        $senderSetupProperty = $senderReflection->getProperty('setup');

        $receiverSetup = $receiverSetupProperty->getValue($receiver);
        $senderSetup = $senderSetupProperty->getValue($sender);

        $this->assertInstanceOf(InfrastructureSetup::class, $receiverSetup);
        $this->assertInstanceOf(InfrastructureSetup::class, $senderSetup);
        $this->assertSame($receiverSetup, $senderSetup);
    }

    /**
     * One invalid value per option in the documented AmqpOptions shape (#428).
     *
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidOptionValues(): iterable
    {
        yield 'host' => ['host', []];
        yield 'port' => ['port', 'not-a-port'];
        yield 'user' => ['user', 42];
        yield 'password' => ['password', []];
        yield 'vhost' => ['vhost', true];
        yield 'exchange' => ['exchange', []];
        yield 'queue' => ['queue', 42];
        yield 'queues' => ['queues', 'not-an-array'];
        yield 'routing_key' => ['routing_key', []];
        yield 'default_publish_routing_key' => ['default_publish_routing_key', 42];
        yield 'publisher_confirms' => ['publisher_confirms', 'maybe'];
        yield 'confirm_timeout' => ['confirm_timeout', 'not-a-number'];
        yield 'delay' => ['delay', 'not-an-array'];
        yield 'timeout' => ['timeout', []];
        yield 'read_timeout' => ['read_timeout', 'slow'];
        yield 'write_timeout' => ['write_timeout', true];
        yield 'connect_timeout' => ['connect_timeout', []];
        yield 'exchange_type' => ['exchange_type', ['topic']];
        yield 'queue_arguments' => ['queue_arguments', 'not-an-array'];
        yield 'binding_keys' => ['binding_keys', 'not-an-array'];
        yield 'binding_arguments' => ['binding_arguments', 'not-an-array'];
        yield 'exchange_bindings' => ['exchange_bindings', 'not-an-array'];
        yield 'max_unacked_messages' => ['max_unacked_messages', 'many'];
        yield 'batch_size' => ['batch_size', []];
        yield 'max_body_bytes' => ['max_body_bytes', 'big'];
        yield 'auto_setup' => ['auto_setup', 'maybe'];
        yield 'redeclare_on_reconnect' => ['redeclare_on_reconnect', []];
        yield 'retry' => ['retry', 'maybe'];
        yield 'retry_count' => ['retry_count', []];
        yield 'retry_delay' => ['retry_delay', 'long'];
        yield 'retry_backoff' => ['retry_backoff', []];
        yield 'retry_max_delay' => ['retry_max_delay', 'long'];
        yield 'retry_jitter' => ['retry_jitter', []];
        yield 'retry_circuit_breaker' => ['retry_circuit_breaker', 'maybe'];
        yield 'retry_circuit_breaker_threshold' => ['retry_circuit_breaker_threshold', []];
        yield 'retry_circuit_breaker_timeout' => ['retry_circuit_breaker_timeout', 'long'];
        yield 'retry_circuit_breaker_success_threshold' => ['retry_circuit_breaker_success_threshold', []];
        yield 'heartbeat' => ['heartbeat', 'fast'];
        yield 'ssl' => ['ssl', 'maybe'];
        yield 'ssl_cert' => ['ssl_cert', []];
        yield 'ssl_key' => ['ssl_key', 42];
        yield 'ssl_cacert' => ['ssl_cacert', []];
        yield 'ssl_verify' => ['ssl_verify', 'maybe'];
        yield 'ssl_verify empty string' => ['ssl_verify', ''];
        yield 'allow_insecure_verify' => ['allow_insecure_verify', []];
        yield 'exchange_flags' => ['exchange_flags', [1, 2]];
        yield 'queue_flags' => ['queue_flags', [1, 2]];
        yield 'persistent' => ['persistent', []];
        yield 'durable' => ['durable', 'maybe'];
    }

    /**
     * Guards against drift between the documented contract and the boundary
     * validator table: a new option in AmqpOptions must be validated too (#428).
     */
    public function testEveryDocumentedOptionHasABoundaryValidator(): void
    {
        $reflection = new \ReflectionClass(OptionValidator::class);
        $doc = (new \ReflectionClass(AmqpTransportFactory::class))->getDocComment();
        $this->assertIsString($doc);
        $this->assertSame(1, preg_match('/@phpstan-type AmqpOptions array\{(.*?)\n \* \}/s', $doc, $matches));
        $this->assertGreaterThan(0, preg_match_all('/^ \*     ([a-z_]+)\?:/m', $matches[1], $documented));

        $constant = $reflection->getReflectionConstant('OPTION_TYPES');
        $this->assertInstanceOf(\ReflectionClassConstant::class, $constant);
        $validators = $constant->getValue();
        $this->assertIsArray($validators);
        $this->assertSame($documented[1], array_keys($validators));
    }

    /**
     * @dataProvider invalidOptionValues
     */
    public function testCreateRejectsInvalidOptionAtBoundary(string $option, mixed $value): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $factory->expects($this->never())->method('createConnection');

        /** @var AmqpOptions $options */
        $options = ['queue' => 'test-queue', $option => $value];

        try {
            AmqpTransportFactory::create(
                'amqp-consoomer://guest:guest@localhost:5672/%2f/test-exchange',
                $options,
                $this->createMock(SerializerInterface::class),
                $factory,
            );
            $this->fail(sprintf('Expected InvalidArgumentException for option "%s".', $option));
        } catch (\InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            $this->assertStringContainsString(sprintf('"%s"', $option), $message);
            $this->assertStringContainsString(get_debug_type($value), $message);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidNestedOptionValues(): iterable
    {
        yield 'queues key is not a string' => [['queues' => [0 => []]], 'queues'];
        yield 'queues entry is not an array' => [['queues' => ['q' => 'bad']], 'queues[q]'];
        yield 'queues binding_keys entry is not a string' => [['queues' => ['q' => ['binding_keys' => [1]]]], 'queues[q].binding_keys[0]'];
        yield 'queues arguments has a non-string key' => [['queues' => ['q' => ['arguments' => [1 => 'v']]]], 'queues[q].arguments'];
        yield 'queues binding_arguments has a non-string key' => [['queues' => ['q' => ['binding_arguments' => [1 => 'v']]]], 'queues[q].binding_arguments'];
        yield 'binding_keys entry is not a string' => [['binding_keys' => [1]], 'binding_keys[0]'];
        yield 'queue_arguments has a non-string key' => [['queue_arguments' => [123 => 1]], 'queue_arguments'];
        yield 'binding_arguments has a non-string key' => [['binding_arguments' => [123 => 1]], 'binding_arguments'];
        yield 'delay.exchange_name is not a string' => [['delay' => ['exchange_name' => []]], 'delay.exchange_name'];
        yield 'delay.queue_name_pattern is not a string' => [['delay' => ['queue_name_pattern' => 42]], 'delay.queue_name_pattern'];
        yield 'delay.max_tracked_queues is not an integer' => [['delay' => ['max_tracked_queues' => 'many']], 'delay.max_tracked_queues'];
        yield 'exchange_bindings entry is not an array' => [['exchange_bindings' => ['bad']], 'exchange_bindings[0]'];
        yield 'exchange_bindings target is not a string' => [['exchange_bindings' => [['target' => []]]], 'exchange_bindings[0].target'];
        yield 'exchange_bindings routing_keys entry is not a string' => [['exchange_bindings' => [['target' => ' dest', 'routing_keys' => [1]]]], 'exchange_bindings[0].routing_keys[0]'];
    }

    /**
     * @dataProvider invalidNestedOptionValues
     * @param array<string, mixed> $invalidOption
     */
    public function testCreateRejectsInvalidNestedOptionAtBoundary(array $invalidOption, string $expectedPath): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $factory->expects($this->never())->method('createConnection');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('"%s"', $expectedPath));

        /** @var AmqpOptions $options */
        $options = ['queue' => 'test-queue', ...$invalidOption];

        AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/test-exchange',
            $options,
            $this->createMock(SerializerInterface::class),
            $factory,
        );
    }

    public function testCreateRejectsUnknownExchangeTypeAtBoundary(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $factory->expects($this->never())->method('createConnection');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"exchange_type" must be one of direct, fanout, topic, headers, got "topci" (string)');

        AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/test-exchange',
            ['queue' => 'test-queue', 'exchange_type' => 'topci'],
            $this->createMock(SerializerInterface::class),
            $factory,
        );
    }

    public function testCreateAcceptsNullableExchangeType(): void
    {
        [$factory, ] = $this->createMockFactoryAndConnection();

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/test-exchange',
            ['queue' => 'test-queue', 'exchange_type' => null],
            $this->createMock(SerializerInterface::class),
            $factory,
        );

        $this->assertInstanceOf(AmqpTransport::class, $transport);
    }

    public function testCreateAcceptsUnknownOptionKeysForCustomFactory(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->with($this->callback(static fn(array $options): bool => ($options['custom_setting'] ?? null) === 'kept'))
            ->willReturn($connection);
        $factory
            ->expects($this->once())
            ->method('configureSsl')
            ->with(
                $connection,
                $this->callback(static fn(array $options): bool => ($options['custom_setting'] ?? null) === 'kept'),
            );

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/test-exchange',
            ['queue' => 'test-queue', 'custom_setting' => 'kept'],
            $this->createMock(SerializerInterface::class),
            $factory,
        );

        $this->assertInstanceOf(AmqpTransport::class, $transport);
    }

    public function testCreateNormalizesNumericStringFlagsBeforePassingThemOn(): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $connection = $this->createMock(\AMQPConnection::class);

        $factory
            ->expects($this->once())
            ->method('createConnection')
            ->with($this->callback(static fn(array $options): bool => $options['exchange_flags'] === 2 && $options['queue_flags'] === 2))
            ->willReturn($connection);

        $transport = AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/test-exchange',
            ['queue' => 'test-queue', 'exchange_flags' => '2', 'queue_flags' => '2'],
            $this->createMock(SerializerInterface::class),
            $factory,
        );

        $this->assertInstanceOf(AmqpTransport::class, $transport);
    }

    /**
     * @dataProvider forbiddenFlagValues
     */
    public function testCreateRejectsNumericStringFlagsWithForbiddenBits(string $option, string $flags): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $factory->expects($this->never())->method('createConnection');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('%s must not contain AMQP_EXCLUSIVE or AMQP_AUTODELETE flags', $option));

        /** @var AmqpOptions $options */
        $options = ['queue' => 'test-queue', $option => $flags];

        AmqpTransportFactory::create(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/test-exchange',
            $options,
            $this->createMock(SerializerInterface::class),
            $factory,
        );
    }

    /**
     * Drift guard: every forbidden bit must be refused at the factory boundary,
     * both as int and numeric string (#450).
     *
     * @dataProvider forbiddenFlagBits
     */
    public function testCreateRejectsEachForbiddenFlagBit(int $bit): void
    {
        $factory = $this->createMock(AmqpFactoryInterface::class);
        $factory->expects($this->never())->method('createConnection');

        foreach (['exchange_flags', 'queue_flags'] as $option) {
            foreach ([$bit, (string) $bit] as $flags) {
                try {
                    AmqpTransportFactory::create(
                        'amqp-consoomer://guest:guest@localhost:5672/%2f/test-exchange',
                        ['queue' => 'test-queue', $option => $flags],
                        $this->createMock(SerializerInterface::class),
                        $factory,
                    );
                    $this->fail(sprintf('Expected InvalidArgumentException for %s = %s.', $option, var_export($flags, true)));
                } catch (\InvalidArgumentException $exception) {
                    $this->assertStringContainsString(sprintf('%s must not contain AMQP_EXCLUSIVE or AMQP_AUTODELETE flags', $option), $exception->getMessage());
                }
            }
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function forbiddenFlagBits(): iterable
    {
        yield 'AMQP_EXCLUSIVE' => [\AMQP_EXCLUSIVE];
        yield 'AMQP_AUTODELETE' => [\AMQP_AUTODELETE];
        yield 'both' => [\AMQP_EXCLUSIVE | \AMQP_AUTODELETE];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forbiddenFlagValues(): iterable
    {
        yield 'exchange_flags with exclusive' => ['exchange_flags', (string) (\AMQP_EXCLUSIVE | \AMQP_DURABLE)];
        yield 'queue_flags with autodelete' => ['queue_flags', (string) (\AMQP_AUTODELETE | \AMQP_DURABLE)];
    }
}
