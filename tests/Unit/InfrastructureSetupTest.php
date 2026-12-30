<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\Unit;

use CrazyGoat\TheConsoomer\AmqpFactoryInterface;
use CrazyGoat\TheConsoomer\ConnectionInterface;
use CrazyGoat\TheConsoomer\InfrastructureSetup;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class InfrastructureSetupTest extends TestCase
{
    private AmqpFactoryInterface&MockObject $factory;
    private ConnectionInterface&MockObject $connection;
    private \AMQPChannel&MockObject $channel;
    private \AMQPExchange&MockObject $exchange;
    private \AMQPQueue&MockObject $queue;

    protected function setUp(): void
    {
        $this->factory = $this->createMock(AmqpFactoryInterface::class);
        $this->connection = $this->createMock(ConnectionInterface::class);
        $this->channel = $this->createMock(\AMQPChannel::class);
        $this->exchange = $this->createMock(\AMQPExchange::class);
        $this->queue = $this->createMock(\AMQPQueue::class);
    }

    public function testSetupIsIdempotentAndOnlyExecutesOnce(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('setName')->with('test_exchange');
        $this->exchange->expects($this->once())->method('setType')->with(AMQP_EX_TYPE_DIRECT);
        $this->exchange->expects($this->once())->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->once())->method('setName')->with('test_queue');
        $this->queue->expects($this->once())->method('declareQueue');
        $this->queue->expects($this->once())->method('bind')->with('test_exchange', 'test_key');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'routing_key' => 'test_key',
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);

        $setup->setup();
        $setup->setup();
    }

    public function testSetupReExecutesAfterReset(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->exactly(2))->method('setName')->with('test_exchange');
        $this->exchange->expects($this->exactly(2))->method('setType')->with(AMQP_EX_TYPE_DIRECT);
        $this->exchange->expects($this->exactly(2))->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->exactly(2))->method('setName')->with('test_queue');
        $this->queue->expects($this->exactly(2))->method('declareQueue');
        $this->queue->expects($this->exactly(2))->method('bind')->with('test_exchange', 'test_key');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'routing_key' => 'test_key',
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);

        $setup->setup();
        $setup->resetSetup();
        $setup->setup();
    }

    public function testResetSetupCanBeCalledBeforeFirstSetup(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->queue->expects($this->once())->method('declareQueue');
        $this->queue->expects($this->once())->method('bind');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'routing_key' => 'test_key',
        ]);

        $setup->resetSetup();
        $setup->setup();
    }

    public function testSetupCreatesExchangeAndQueueWithCorrectParameters(): void
    {
        $this->connection
            ->expects($this->once())
            ->method('getChannel')
            ->willReturn($this->channel);

        $this->factory
            ->method('createExchange')
            ->willReturn($this->exchange);

        $this->factory
            ->method('createQueue')
            ->willReturn($this->queue);

        $this->exchange
            ->expects($this->once())
            ->method('setName')
            ->with('my_exchange');

        $this->exchange
            ->expects($this->once())
            ->method('setType')
            ->with(AMQP_EX_TYPE_DIRECT);

        $this->exchange
            ->expects($this->once())
            ->method('declareExchange');

        $this->exchange
            ->method('getName')
            ->willReturn('my_exchange');

        $this->queue
            ->expects($this->once())
            ->method('setName')
            ->with('my_queue');

        $this->queue
            ->expects($this->once())
            ->method('declareQueue');

        $this->queue
            ->expects($this->once())
            ->method('bind')
            ->with('my_exchange', 'my_key');

        $options = [
            'exchange' => 'my_exchange',
            'queue' => 'my_queue',
            'routing_key' => 'my_key',
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithFanoutExchangeType(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('setType')->with(AMQP_EX_TYPE_FANOUT);
        $this->exchange->method('getName')->willReturn('test_exchange');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_type' => 'fanout',
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithTopicExchangeType(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('setType')->with(AMQP_EX_TYPE_TOPIC);
        $this->exchange->method('getName')->willReturn('test_exchange');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_type' => 'topic',
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithHeadersExchangeType(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('setType')->with(AMQP_EX_TYPE_HEADERS);
        $this->exchange->method('getName')->willReturn('test_exchange');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_type' => 'headers',
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidExchangeTypes(): iterable
    {
        yield 'typo' => ['topci', 'topci'];
        yield 'unknown word' => ['invalid_type', 'invalid_type'];
        yield 'array' => [['topic'], 'array'];
        yield 'integer' => [123, 'int'];
        yield 'boolean' => [true, 'bool'];
    }

    /**
     * @dataProvider invalidExchangeTypes
     */
    public function testConstructorRejectsInvalidExchangeType(mixed $exchangeType, string $described): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'Invalid exchange_type "%s". Valid types are: direct, fanout, topic, headers',
            $described,
        ));

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_type' => $exchangeType,
        ]);
    }

    public function testSetupWithNullExchangeTypeFallsBackToDirect(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('setType')->with(AMQP_EX_TYPE_DIRECT);
        $this->exchange->method('getName')->willReturn('test_exchange');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_type' => null,
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupAppliesQueueArgumentsToQueue(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->method('getName')->willReturn('test_exchange');

        $expectedArguments = [
            'x-max-priority' => 10,
            'x-message-ttl' => 60000,
            'x-dead-letter-exchange' => 'dlx',
        ];

        $this->queue->expects($this->once())->method('setArguments')->with($expectedArguments);
        $this->queue->expects($this->once())->method('declareQueue');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'queue_arguments' => $expectedArguments,
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupDoesNotSetArgumentsWhenQueueArgumentsNotProvided(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->method('getName')->willReturn('test_exchange');

        // setArguments should never be called when queue_arguments is not in options
        $this->queue->expects($this->never())->method('setArguments');
        $this->queue->expects($this->once())->method('declareQueue');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithMultipleQueues(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')
            ->willReturnOnConsecutiveCalls(
                $this->queue,
                $this->createMock(\AMQPQueue::class),
            );

        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->exchange->expects($this->once())->method('setName')->with('test_exchange');
        $this->exchange->expects($this->once())->method('setType')->with(AMQP_EX_TYPE_DIRECT);
        $this->exchange->expects($this->once())->method('declareExchange');

        $this->queue->expects($this->once())->method('setName')->with('queue_a');
        $this->queue->expects($this->once())->method('declareQueue');
        $this->queue->expects($this->once())->method('bind')->with('test_exchange', '');

        $options = [
            'exchange' => 'test_exchange',
            'queues' => [
                'queue_a' => [],
                'queue_b' => [],
            ],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithMultipleQueuesAndBindingKeys(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $this->factory->method('createQueue')
            ->willReturnOnConsecutiveCalls($queueA, $queueB);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $bindCallCount = 0;
        $queueA->expects($this->exactly(2))->method('bind')
            ->willReturnCallback(function ($exchange, $key, $args = []) use (&$bindCallCount): void {
                if ($bindCallCount === 0) {
                    $this->assertSame('test_exchange', $exchange);
                    $this->assertSame('order.created', $key);
                } elseif ($bindCallCount === 1) {
                    $this->assertSame('test_exchange', $exchange);
                    $this->assertSame('order.updated', $key);
                }
                $bindCallCount++;
            });

        $queueB->expects($this->once())->method('setName')->with('notifications');
        $queueB->expects($this->once())->method('declareQueue');
        $queueB->expects($this->once())->method('bind')->with('test_exchange', 'notification.*');

        $options = [
            'exchange' => 'test_exchange',
            'queues' => [
                'orders' => [
                    'binding_keys' => ['order.created', 'order.updated'],
                ],
                'notifications' => [
                    'binding_keys' => ['notification.*'],
                ],
            ],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithMultipleQueuesAndBindingArguments(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $queueA = $this->createMock(\AMQPQueue::class);

        $this->factory->method('createQueue')->willReturn($queueA);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $queueA->expects($this->once())->method('setName')->with('my_queue');
        $queueA->expects($this->once())->method('declareQueue');
        $queueA->expects($this->once())->method('bind')
            ->with('test_exchange', 'my.key', ['x-match' => 'any']);

        $options = [
            'exchange' => 'test_exchange',
            'queues' => [
                'my_queue' => [
                    'binding_keys' => ['my.key'],
                    'binding_arguments' => ['x-match' => 'any'],
                ],
            ],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithMultipleQueuesAndPerQueueArguments(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $queueA = $this->createMock(\AMQPQueue::class);

        $this->factory->method('createQueue')->willReturn($queueA);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $queueA->expects($this->once())->method('setName')->with('priority_queue');
        $queueA->expects($this->once())->method('setArguments')->with(['x-max-priority' => 10]);
        $queueA->expects($this->once())->method('declareQueue');
        $queueA->expects($this->once())->method('bind')->with('test_exchange', '');

        $options = [
            'exchange' => 'test_exchange',
            'queues' => [
                'priority_queue' => [
                    'binding_keys' => [''],
                    'arguments' => ['x-max-priority' => 10],
                ],
            ],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    /**
     * The queue is required only to declare consumer topology (#279): the
     * constructor accepts a publish-only setup, and setup() is where the
     * requirement is enforced.
     */
    public function testSetupThrowsWhenNeitherQueueNorQueuesProvided(): void
    {
        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('either queue or queues option is required');

        $setup->setup();
    }

    public function testConstructorThrowsWhenExchangeIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exchange option is required');

        new InfrastructureSetup($this->factory, $this->connection, [
            'queue' => 'test_queue',
        ]);
    }

    /**
     * @dataProvider nonStringOptionValues
     */
    public function testConstructorThrowsWhenExchangeIsNotAString(mixed $exchange, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Option "exchange" must be a string, got "%s".', $type));

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => $exchange,
            'queue' => 'test_queue',
        ]);
    }

    /**
     * A truthy string like 'false' would otherwise add AMQP_DURABLE in
     * resolveFlags() and silently make a non-durable topology durable (#450).
     *
     * @dataProvider invalidDurableValues
     */
    public function testConstructorRejectsInvalidDurable(mixed $durable, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Option "durable" must be a boolean, got "%s".', $type));

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'durable' => $durable,
        ]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidDurableValues(): iterable
    {
        yield 'false string' => ['false', 'string'];
        yield 'zero string' => ['0', 'string'];
        yield 'array' => [[], 'array'];
        yield 'null' => [null, 'null'];
        yield 'float' => [1.5, 'float'];
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function nonStringOptionValues(): iterable
    {
        yield 'array' => [[], 'array'];
        yield 'int' => [42, 'int'];
        yield 'bool' => [true, 'bool'];
        yield 'null' => [null, 'null'];
    }

    /**
     * @dataProvider nonStringOptionValues
     */
    public function testConstructorThrowsWhenRoutingKeyIsNotAString(mixed $routingKey, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Option "routing_key" must be a string, got "%s".', $type));

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'routing_key' => $routingKey,
        ]);
    }

    /**
     * @dataProvider nonStringOptionValues
     */
    public function testConstructorThrowsWhenQueueIsNotAString(mixed $queue, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Option "queue" must be a string, got "%s".', $type));

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => $queue,
        ]);
    }

    public function testConstructorThrowsWhenBindingArgumentsIsNotAnArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('binding_arguments must be an array');

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'binding_arguments' => 'not-an-array',
        ]);
    }

    public function testConstructorThrowsWhenBindingArgumentsHasNonStringKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('binding_arguments key [123] must be a string');

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'binding_arguments' => [123 => 'x-match'],
        ]);
    }

    public function testConstructorThrowsWhenQueuesIsNotAnArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => 'not-an-array',
        ]);
    }

    public function testConstructorThrowsWhenQueuesIsEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [],
        ]);
    }

    public function testConstructorThrowsWhenQueueNameIsEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                '' => [],
            ],
        ]);
    }

    public function testConstructorThrowsWhenQueueConfigIsNotArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'test_queue' => 'not-an-array',
            ],
        ]);
    }

    public function testConstructorThrowsWhenBindingKeysIsNotArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'test_queue' => ['binding_keys' => 'not-an-array'],
            ],
        ]);
    }

    public function testConstructorThrowsWhenBindingKeyIsNotString(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'test_queue' => ['binding_keys' => [123]],
            ],
        ]);
    }

    public function testConstructorThrowsWhenBindingArgumentsIsNotArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'test_queue' => ['binding_arguments' => 'not-an-array'],
            ],
        ]);
    }

    public function testConstructorThrowsWhenQueueBindingArgumentsHasNonStringKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('queues[test_queue].binding_arguments key [123] must be a string');

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'test_queue' => ['binding_arguments' => [123 => 'x-match']],
            ],
        ]);
    }

    public function testConstructorThrowsWhenQueueArgumentsIsNotArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'test_queue' => ['arguments' => 'not-an-array'],
            ],
        ]);
    }

    public function testConstructorThrowsWhenQueueArgumentsHasNonStringKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('queues[test_queue].arguments key [123] must be a string');

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'test_queue' => ['arguments' => [123 => 'x-max-priority']],
            ],
        ]);
    }

    public function testSetupIdempotentWithMultipleQueues(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $queueA = $this->createMock(\AMQPQueue::class);

        $this->factory->method('createQueue')->willReturn($queueA);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $queueA->expects($this->once())->method('setName')->with('my_queue');
        $queueA->expects($this->once())->method('declareQueue');
        $queueA->expects($this->once())->method('bind');

        $options = [
            'exchange' => 'test_exchange',
            'queues' => [
                'my_queue' => [],
            ],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
        $setup->setup();
    }

    public function testSetupWithMultipleQueuesUsesGlobalQueueArguments(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $queueA = $this->createMock(\AMQPQueue::class);

        $this->factory->method('createQueue')->willReturn($queueA);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $queueA->expects($this->once())->method('setName')->with('my_queue');
        $queueA->expects($this->once())->method('setArguments')->with(['x-message-ttl' => 60000]);
        $queueA->expects($this->once())->method('declareQueue');
        $queueA->expects($this->once())->method('bind')->with('test_exchange', '');

        $options = [
            'exchange' => 'test_exchange',
            'queues' => [
                'my_queue' => [],
            ],
            'queue_arguments' => ['x-message-ttl' => 60000],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithSingleQueueAndBindingKeys(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $bindCallCount = 0;
        $this->queue->expects($this->exactly(2))->method('bind')
            ->willReturnCallback(function ($exchange, $key, $args = []) use (&$bindCallCount): void {
                if ($bindCallCount === 0) {
                    $this->assertSame('test_exchange', $exchange);
                    $this->assertSame('order.created', $key);
                } elseif ($bindCallCount === 1) {
                    $this->assertSame('test_exchange', $exchange);
                    $this->assertSame('order.updated', $key);
                }
                $bindCallCount++;
            });

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'binding_keys' => ['order.created', 'order.updated'],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithSingleQueueAndBindingArguments(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $this->queue->expects($this->once())->method('bind')
            ->with('test_exchange', 'my.key', ['x-match' => 'any']);

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'binding_keys' => ['my.key'],
            'binding_arguments' => ['x-match' => 'any'],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testConstructorThrowsWhenTopLevelBindingKeysIsNotArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'binding_keys' => 'not-an-array',
        ]);
    }

    public function testConstructorThrowsWhenTopLevelBindingKeyIsNotString(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'binding_keys' => [123],
        ]);
    }

    public function testConstructorThrowsWhenTopLevelBindingArgumentsIsNotArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'binding_arguments' => 'not-an-array',
        ]);
    }

    public function testConstructorThrowsWhenTopLevelBindingKeysIsEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'binding_keys' => [],
        ]);
    }

    public function testSetupWithSingleQueueFallsBackToRoutingKeyWhenNoBindingKeys(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $this->queue->expects($this->once())->method('bind')
            ->with('test_exchange', 'fallback_key');

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'routing_key' => 'fallback_key',
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupWithSingleQueuePassesBindingArgumentsWithRoutingKeyFallback(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $this->queue->expects($this->once())->method('bind')
            ->with('test_exchange', 'routing_key_val', ['x-match' => 'all']);

        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'routing_key' => 'routing_key_val',
            'binding_arguments' => ['x-match' => 'all'],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testConstructorRejectsExchangeFlagsWithExclusive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_flags' => \AMQP_EXCLUSIVE,
        ]);
    }

    public function testConstructorRejectsExchangeFlagsWithAutoDelete(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_flags' => \AMQP_AUTODELETE,
        ]);
    }

    public function testConstructorRejectsQueueFlagsWithExclusive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'queue_flags' => \AMQP_EXCLUSIVE,
        ]);
    }

    public function testConstructorRejectsQueueFlagsWithAutoDelete(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'queue_flags' => \AMQP_AUTODELETE,
        ]);
    }

    public function testConstructorRejectsFlagsWithCombinedForbiddenBits(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_flags' => \AMQP_EXCLUSIVE | \AMQP_AUTODELETE,
        ]);
    }

    /**
     * Wires the mocks for a full setup() run and returns the expected flags
     * that must reach AMQPExchange::setFlags()/AMQPQueue::setFlags().
     *
     * Asserting the object identity after the constructor proves nothing: the
     * constructor's real job for these options is to accept them and to keep
     * them out of the FORBIDDEN_FLAGS guard, which only shows up in the flags
     * the broker is asked for.
     */
    private function expectSetupFlags(int $expectedFlags): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('setFlags')->with($expectedFlags);
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->once())->method('setFlags')->with($expectedFlags);
        $this->queue->method('setName');
        $this->queue->method('declareQueue');
        $this->queue->method('bind');
    }

    public function testConstructorAcceptsDurableOnlyFlag(): void
    {
        $this->expectSetupFlags(\AMQP_DURABLE);

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_flags' => \AMQP_DURABLE,
        ]);

        $setup->setup();
    }

    public function testConstructorAcceptsZeroFlags(): void
    {
        // durable defaults to true, so an explicit 0 still resolves to
        // AMQP_DURABLE and must not be mistaken for "no flags at all".
        $this->expectSetupFlags(\AMQP_DURABLE);

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_flags' => 0,
            'queue_flags' => 0,
        ]);

        $setup->setup();
    }

    public function testConstructorAcceptsNoFlags(): void
    {
        $this->expectSetupFlags(\AMQP_DURABLE);

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
        ]);

        $setup->setup();
    }

    public function testSetupAppliesDurableByDefault(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('setFlags')->with(\AMQP_DURABLE);
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->once())->method('setFlags')->with(\AMQP_DURABLE);
        $this->queue->method('setName');
        $this->queue->method('declareQueue');
        $this->queue->method('bind');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
        ]);

        $setup->setup();
    }

    public function testSetupWithoutDurableDoesNotSetDurableFlag(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        // Without AMQP_DURABLE (2), the flag should be 0 (AMQP_NOPARAM)
        $this->exchange->expects($this->once())->method('setFlags')->with(0);
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->once())->method('setFlags')->with(0);
        $this->queue->method('setName');
        $this->queue->method('declareQueue');
        $this->queue->method('bind');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'durable' => false,
        ]);

        $setup->setup();
    }

    public function testSetupWithDurableFalseAndCustomQueueFlags(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('setFlags')->with(0);
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->once())->method('setFlags')->with(0);
        $this->queue->method('setName');
        $this->queue->method('declareQueue');
        $this->queue->method('bind');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'durable' => false,
            'exchange_flags' => 0,
            'queue_flags' => 0,
        ]);

        $setup->setup();
    }

    public function testSetupWithMultipleQueuesAppliesQueueFlags(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $this->factory->method('createQueue')
            ->willReturnOnConsecutiveCalls($queueA, $queueB);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $queueA->expects($this->once())->method('setFlags')->with(\AMQP_DURABLE);
        $queueB->expects($this->once())->method('setFlags')->with(\AMQP_DURABLE);
        $queueA->method('setName');
        $queueB->method('setName');
        $queueA->method('declareQueue');
        $queueB->method('declareQueue');
        $queueA->method('bind');
        $queueB->method('bind');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'queue_a' => [],
                'queue_b' => [],
            ],
        ]);

        $setup->setup();
    }

    public function testSetupWithMultipleQueuesAndDurableFalse(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $this->factory->method('createQueue')
            ->willReturnOnConsecutiveCalls($queueA, $queueB);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        $queueA->expects($this->once())->method('setFlags')->with(0);
        $queueB->expects($this->once())->method('setFlags')->with(0);
        $queueA->method('setName');
        $queueB->method('setName');
        $queueA->method('declareQueue');
        $queueB->method('declareQueue');
        $queueA->method('bind');
        $queueB->method('bind');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queues' => [
                'queue_a' => [],
                'queue_b' => [],
            ],
            'durable' => false,
        ]);

        $setup->setup();
    }

    public function testSetupWithMultipleQueuesPerQueueArgumentsOverrideGlobal(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $queueA = $this->createMock(\AMQPQueue::class);

        $this->factory->method('createQueue')->willReturn($queueA);

        $this->exchange->method('getName')->willReturn('test_exchange');
        $this->exchange->method('setName');
        $this->exchange->method('setType');
        $this->exchange->method('declareExchange');

        // Per-queue arguments should override global queue_arguments
        $queueA->expects($this->once())->method('setName')->with('my_queue');
        $queueA->expects($this->once())->method('setArguments')->with(['x-max-priority' => 10]);
        $queueA->expects($this->once())->method('declareQueue');
        $queueA->expects($this->once())->method('bind')->with('test_exchange', '');

        $options = [
            'exchange' => 'test_exchange',
            'queues' => [
                'my_queue' => [
                    'arguments' => ['x-max-priority' => 10],
                ],
            ],
            'queue_arguments' => ['x-message-ttl' => 60000],
        ];

        $setup = new InfrastructureSetup($this->factory, $this->connection, $options);
        $setup->setup();
    }

    public function testSetupExchangeDeclaresOnlyTheExchange(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->expects($this->once())->method('createExchange')->willReturn($this->exchange);

        $this->exchange->expects($this->once())->method('declareExchange');
        $this->factory->expects($this->never())->method('createQueue');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
        ]);

        // Idempotent: the second call is a no-op.
        $setup->setupExchange();
        $setup->setupExchange();
    }

    public function testSetupQueuesDeclaresExchangeAndQueuesWhenExchangeNotYetSetUp(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->once())->method('declareQueue');
        $this->queue->expects($this->once())->method('bind')->with('test_exchange', '');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
        ]);

        $setup->setupQueues();
    }

    public function testSetupQueuesDoesNotRedeclareAnAlreadySetUpExchange(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->expects($this->once())->method('createQueue')->willReturn($this->queue);

        // The exchange was declared once by setupExchange(); setupQueues() only
        // needs a handle to bind queues to.
        $this->exchange->expects($this->once())->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->once())->method('declareQueue');
        $this->queue->expects($this->once())->method('bind')->with('test_exchange', '');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
        ]);

        $setup->setupExchange();
        $setup->setupQueues();
    }

    public function testSetupExchangeAfterFullSetupIsNoOp(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->exchange->expects($this->once())->method('declareExchange');
        $this->exchange->method('getName')->willReturn('test_exchange');

        $this->queue->expects($this->once())->method('declareQueue');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
        ]);

        $setup->setup();
        $setup->setupExchange();
        $setup->setupQueues();
    }

    public function testSetupExchangeReExecutesAfterReset(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $this->exchange->expects($this->exactly(2))->method('declareExchange');
        $this->factory->method('createQueue')->willReturn($this->queue);

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
        ]);

        $setup->setupExchange();
        $setup->resetSetup();
        $setup->setupExchange();
    }

    public function testSetupExchangeWithoutQueueDoesNotThrow(): void
    {
        $this->connection->method('getChannel')->willReturn($this->channel);
        $this->factory->method('createExchange')->willReturn($this->exchange);

        $this->exchange->expects($this->once())->method('declareExchange');
        $this->factory->expects($this->never())->method('createQueue');

        $setup = new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
        ]);

        $setup->setupExchange();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function numericStringForbiddenFlags(): iterable
    {
        yield 'exchange_flags with exclusive' => ['exchange_flags', (string) (\AMQP_EXCLUSIVE | \AMQP_DURABLE)];
        yield 'exchange_flags with autodelete' => ['exchange_flags', (string) (\AMQP_AUTODELETE | \AMQP_DURABLE)];
        yield 'queue_flags with exclusive' => ['queue_flags', (string) (\AMQP_EXCLUSIVE | \AMQP_DURABLE)];
        yield 'queue_flags with autodelete' => ['queue_flags', (string) (\AMQP_AUTODELETE | \AMQP_DURABLE)];
    }

    /**
     * @dataProvider numericStringForbiddenFlags
     */
    public function testConstructorRejectsNumericStringFlagsWithForbiddenBits(string $option, string $flags): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('%s must not contain AMQP_EXCLUSIVE or AMQP_AUTODELETE flags', $option));

        /** @var array{exchange: string, queue: string, exchange_flags?: mixed, queue_flags?: mixed} $options */
        $options = [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            $option => $flags,
        ];

        new InfrastructureSetup($this->factory, $this->connection, $options);
    }

    public function testConstructorRejectsNonArrayFlags(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"exchange_flags" must be an integer or numeric string, got "array"');

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'exchange_flags' => [1, 2],
        ]);
    }

    /**
     * Drift guard: the forbidden bits used by direct construction must stay
     * the same bits the factory boundary refuses (#450).
     *
     * @dataProvider forbiddenFlagBits
     */
    public function testConstructorRejectsEachForbiddenFlagBit(int $bit): void
    {
        foreach (['exchange_flags', 'queue_flags'] as $option) {
            foreach ([$bit, (string) $bit] as $flags) {
                try {
                    new InfrastructureSetup($this->factory, $this->connection, [
                        'exchange' => 'test_exchange',
                        'queue' => 'test_queue',
                        $option => $flags,
                    ]);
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

    public function testConstructorRejectsNonStringQueueArgumentKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('queue_arguments key [123] must be a string');

        new InfrastructureSetup($this->factory, $this->connection, [
            'exchange' => 'test_exchange',
            'queue' => 'test_queue',
            'queue_arguments' => [123 => 1],
        ]);
    }
}
