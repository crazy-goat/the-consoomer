<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\Unit;

use CrazyGoat\TheConsoomer\AmqpFactory;
use CrazyGoat\TheConsoomer\AmqpReceivedStamp;
use CrazyGoat\TheConsoomer\ConnectionInterface;
use CrazyGoat\TheConsoomer\Exception\MissingStampException;
use CrazyGoat\TheConsoomer\InfrastructureSetupInterface;
use CrazyGoat\TheConsoomer\Receiver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

class ReceiverTest extends TestCase
{
    private AmqpFactory&MockObject $factory;
    private ConnectionInterface&MockObject $connection;
    private SerializerInterface&MockObject $serializer;
    private \AMQPQueue&MockObject $queue;
    private InfrastructureSetupInterface&MockObject $setup;

    protected function setUp(): void
    {
        $this->factory = $this->createMock(AmqpFactory::class);
        $this->connection = $this->createMock(ConnectionInterface::class);
        $this->serializer = $this->createMock(SerializerInterface::class);
        $this->queue = $this->createMock(\AMQPQueue::class);
        $this->setup = $this->createMock(InfrastructureSetupInterface::class);
    }

    /**
     * The options are typed with the shape Receiver documents, so every one of
     * the ~120 call sites is checked against it rather than against
     * array<string, mixed>.
     *
     * @param array{
     *     queue?: string,
     *     queues?: array<string, array{binding_keys?: list<string>}>,
     *     exchange?: string,
     *     max_unacked_messages?: int,
     *     batch_size?: int,
     *     max_body_bytes?: int|string,
     *     auto_setup?: bool|int,
     *     redeclare_on_reconnect?: bool|int,
     *     routing_key?: string,
     * } $options
     */
    private function createReceiverWithQueue(array $options): Receiver
    {
        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queueName = isset($options['queues'])
            ? array_key_first($options['queues'])
            : ($options['queue'] ?? 'test_queue');
        // array_key_first() answers null for an empty `queues`, and a null key
        // would silently become '' — name the queue rather than guess it.
        self::assertIsString($queueName, 'the queue name injected into the receiver must be a string');
        $queuesProperty->setValue($receiver, [$queueName => $this->queue]);

        return $receiver;
    }

    /**
     * @param array{
     *     queue?: string,
     *     queues?: array<string, array{binding_keys?: list<string>}>,
     *     exchange?: string,
     *     max_unacked_messages?: int,
     *     batch_size?: int,
     *     max_body_bytes?: int|string,
     *     auto_setup?: bool|int,
     *     redeclare_on_reconnect?: bool|int,
     *     routing_key?: string,
     * } $options
     */
    private function createReceiverWithQueueAndRetry(array $options, \CrazyGoat\TheConsoomer\ConnectionRetryInterface $retry): Receiver
    {
        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup, $retry);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queueName = isset($options['queues'])
            ? array_key_first($options['queues'])
            : ($options['queue'] ?? 'test_queue');
        self::assertIsString($queueName, 'the queue name injected into the receiver must be a string');
        $queuesProperty->setValue($receiver, [$queueName => $this->queue]);

        return $receiver;
    }

    /**
     * Symfony 8.1 added a fourth $encodedEnvelope argument to
     * MessageDecodingFailedException; Symfony 6.4/7.4 accept only three (#447).
     *
     * @param array<string, mixed> $encodedEnvelope
     */
    private function createDecodingFailure(string $message, int $code = 0, array $encodedEnvelope = []): MessageDecodingFailedException
    {
        $arguments = [$message, $code, null];
        $reflection = new \ReflectionClass(MessageDecodingFailedException::class);
        if (($reflection->getConstructor()?->getNumberOfParameters() ?? 0) >= 4) {
            $arguments[] = $encodedEnvelope;
        }

        return $reflection->newInstanceArgs($arguments);
    }

    public function testGetCallsSetupFirst(): void
    {
        $setup = $this->createMock(InfrastructureSetupInterface::class);
        $setup->expects($this->once())->method('setup');

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);
        $this->queue->method('getConsumerTag')->willReturn('consumer_tag');

        $options = ['queue' => 'test_queue'];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $setup);

        try {
            $receiver->get();
        } catch (\AMQPException) {
            // Expected - queue not fully mocked, but setup was called
        }
    }

    public function testGetReturnsEmptyArrayWhenNoMessage(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willThrowException(new \AMQPQueueException('Consumer timeout exceeded'));

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $result = $receiver->get();

        $this->assertSame([], $result);
    }

    public function testGetReturnsMessageWhenAvailable(): void
    {
        $options = ['queue' => 'test_queue'];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope
            ->method('getBody')
            ->willReturn('{"data":"test"}');

        $messageEnvelope = new Envelope(new \stdClass());

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => '{"data":"test"}', 'headers' => []])
            ->willReturn($messageEnvelope);

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    // Invoke the inline callback with a message
                    $amqpEnvelope = new \AMQPEnvelope();
                    $refl = new \ReflectionClass(\AMQPEnvelope::class);
                    $bodyProp = $refl->getProperty('body');
                    $bodyProp->setValue($amqpEnvelope, '{"data":"test"}');
                    $callback($amqpEnvelope);
                }
            });

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $result = $receiver->get();

        $this->assertCount(1, $result);
        // The receiver re-wraps the envelope to attach the received stamp, so
        // identity is not preserved; what must survive is the decoded payload.
        // An instanceof check against the declared list<Envelope> return type
        // would be a tautology for the analyser and prove nothing here.
        $this->assertSame($messageEnvelope->getMessage(), $result[0]->getMessage());
        $this->assertInstanceOf(AmqpReceivedStamp::class, $result[0]->last(AmqpReceivedStamp::class));
    }

    /**
     * The collected batch must not be stored as instance state: keeping it on
     * the Receiver retained the whole previous batch (envelopes + decoded
     * messages) alive until the next get(), roughly doubling peak memory for
     * large payloads in a long-running worker (#312).
     */
    public function testBatchIsNotStoredOnTheReceiver(): void
    {
        $this->assertFalse(
            (new \ReflectionClass(Receiver::class))->hasProperty('messages'),
            'get() must return a local batch, not retain it on the Receiver (#312)',
        );
    }

    public function testGetPassesHeadersToDecode(): void
    {
        $options = ['queue' => 'test_queue'];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope
            ->method('getBody')
            ->willReturn('{"data":"test"}');
        $amqpEnvelope
            ->method('getHeaders')
            ->willReturn(['type' => 'App\\Msg', 'X-Message-Stamp-Foo' => '[{}]']);

        $messageEnvelope = new Envelope(new \stdClass());

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => '{"data":"test"}', 'headers' => ['type' => 'App\\Msg', 'X-Message-Stamp-Foo' => '[{}]']])
            ->willReturn($messageEnvelope);

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $result = $receiver->get();

        $this->assertCount(1, $result);
    }

    public function testAckThrowsExceptionWithoutStamp(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $envelope = new Envelope(new \stdClass());

        $this->expectException(MissingStampException::class);
        $this->expectExceptionMessage('No AMQP received stamp');

        $receiver->ack($envelope);
    }

    public function testRejectThrowsExceptionWithoutStamp(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $envelope = new Envelope(new \stdClass());

        $this->expectException(MissingStampException::class);
        $this->expectExceptionMessage('No AMQP received stamp');

        $receiver->reject($envelope);
    }

    public function testAckAcknowledgesMessage(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 1];

        $receiver = $this->createReceiverWithQueue($options);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope
            ->method('getDeliveryTag')
            ->willReturn(123);

        $stamp = new AmqpReceivedStamp($amqpEnvelope, 'test_queue');
        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->queue
            ->expects($this->once())
            ->method('ack')
            ->with(123, AMQP_MULTIPLE);

        $receiver->ack($envelope);
    }

    /**
     * ext-amqp reports no delivery tag for an envelope that was never
     * delivered, and (int) null is 0. Buffering that 0 makes the flush send
     * ack(0, AMQP_MULTIPLE), which ext-amqp returns from silently: the broker
     * only answers 406 PRECONDITION_FAILED - unknown delivery tag 0, and that
     * closes the channel, taking every other ack buffered on it with it. The
     * guard must refuse the envelope instead of queueing the poisoned tag —
     * the mirror image of the reject() guard added in #411.
     */
    public function testAckThrowsWhenTheEnvelopeCarriesNoDeliveryTag(): void
    {
        // max_unacked_messages => 1 flushes on this very ack, so without the
        // guard the 0 really reaches AMQPQueue::ack().
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 1];

        $receiver = $this->createReceiverWithQueue($options);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope
            ->method('getDeliveryTag')
            ->willReturn(null);

        $stamp = new AmqpReceivedStamp($amqpEnvelope, 'test_queue');
        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->queue
            ->expects($this->never())
            ->method('ack');

        $caught = null;
        try {
            $receiver->ack($envelope);
        } catch (\InvalidArgumentException $e) {
            $caught = $e;
        }

        self::assertInstanceOf(\InvalidArgumentException::class, $caught, 'ack() must refuse an envelope that carries no delivery tag');
        self::assertSame(
            'Cannot acknowledge the message received from queue "test_queue": it carries no AMQP delivery tag',
            $caught->getMessage(),
        );

        // Nothing may be left behind for the flush to send later: the buffer is
        // where a tag-0 becomes a channel-killing 406, and the flush cannot tell
        // a poisoned tag from a real one.
        $reflection = new \ReflectionClass(Receiver::class);
        $pendingAcks = $reflection->getProperty('pendingAcks')->getValue($receiver);
        self::assertIsArray($pendingAcks);
        self::assertArrayNotHasKey('test_queue', $pendingAcks);
        self::assertSame([], $reflection->getProperty('unacked')->getValue($receiver));
    }

    /**
     * An envelope naming a queue that is not on the channel is invalid state
     * (#432). ack() must refuse it with the same exception and message as
     * reject(), instead of silently ignoring it.
     */
    public function testAckThrowsOnUnknownQueueName(): void
    {
        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, ['queues' => ['queue_a' => []]], $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $reflection->getProperty('queues')->setValue($receiver, ['queue_a' => $this->createMock(\AMQPQueue::class)]);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(42);

        $envelope = new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'unknown_queue')]);

        $this->queue->expects($this->never())->method('ack');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown queue "unknown_queue" in received message');

        $receiver->ack($envelope);
    }

    public function testBatchAckTriggersAfterMaxUnackedMessages(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 3];

        $receiver = $this->createReceiverWithQueue($options);

        $envelopes = [];
        for ($i = 1; $i <= 6; $i++) {
            $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
            $amqpEnvelope->method('getDeliveryTag')->willReturn($i);
            $stamps = [new AmqpReceivedStamp($amqpEnvelope, 'test_queue')];
            $envelopes[] = new Envelope(new \stdClass(), $stamps);
        }

        $ackCallCount = 0;
        $ackedTags = [];

        $this->queue
            ->expects($this->exactly(2))
            ->method('ack')
            ->willReturnCallback(function ($tag, $flags) use (&$ackCallCount, &$ackedTags): void {
                $ackCallCount++;
                $ackedTags[] = $tag;
                $this->assertSame(AMQP_MULTIPLE, $flags);
            });

        $receiver->ack($envelopes[0]);
        $receiver->ack($envelopes[1]);
        $receiver->ack($envelopes[2]);
        $receiver->ack($envelopes[3]);
        $receiver->ack($envelopes[4]);
        $receiver->ack($envelopes[5]);

        $this->assertSame([3, 6], $ackedTags);
    }

    public function testRejectRejectsMessage(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope
            ->method('getDeliveryTag')
            ->willReturn(456);

        $stamp = new AmqpReceivedStamp($amqpEnvelope, 'test_queue');
        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->queue
            ->expects($this->once())
            ->method('reject')
            ->with(456);

        $receiver->reject($envelope);
    }

    /**
     * ext-amqp reports no delivery tag for an envelope that was never
     * delivered. Rejecting it is impossible; the guard must say so instead of
     * handing null to AMQPQueue::reject(int) and surfacing a bare TypeError.
     */
    public function testRejectThrowsWhenTheEnvelopeCarriesNoDeliveryTag(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope
            ->method('getDeliveryTag')
            ->willReturn(null);

        $envelope = new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'test_queue')]);

        $this->queue
            ->expects($this->never())
            ->method('reject');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('carries no AMQP delivery tag');

        $receiver->reject($envelope);
    }

    /**
     * A refused reject() must have no side effect (#432): previously it
     * flushed pendingAcks and reset unacked before checking the delivery tag,
     * so an exception still sent buffered acks for unrelated messages.
     */
    public function testRejectThrowsWhenTheEnvelopeCarriesNoDeliveryTagWithoutFlushingPendingAcks(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 100];
        $receiver = $this->createReceiverWithQueue($options);

        // Buffer an ack for an earlier message; it must survive the refusal.
        $receiver->ack($this->makeEnvelope(1, 'test_queue'));

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(null);
        $envelope = new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'test_queue')]);

        $this->queue->expects($this->never())->method('ack');
        $this->queue->expects($this->never())->method('reject');

        try {
            $receiver->reject($envelope);
            self::fail('reject() must refuse an envelope that carries no delivery tag');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(
                'Cannot reject the message received from queue "test_queue": it carries no AMQP delivery tag',
                $e->getMessage(),
            );
        }

        $reflection = new \ReflectionClass(Receiver::class);
        self::assertSame(['test_queue' => [1]], $reflection->getProperty('pendingAcks')->getValue($receiver));
        self::assertSame(['test_queue' => 1], $reflection->getProperty('unacked')->getValue($receiver));
    }

    public function testMaxUnackedMessagesConfigurationDefaultsTo100(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $maxUnackedProperty = $reflection->getProperty('maxUnackedMessages');

        $this->assertSame(Receiver::DEFAULT_MAX_UNACKED_MESSAGES, $maxUnackedProperty->getValue($receiver));
    }

    public function testMaxUnackedMessagesConfigurationOverridesDefault(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 50];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $maxUnackedProperty = $reflection->getProperty('maxUnackedMessages');

        $this->assertSame(50, $maxUnackedProperty->getValue($receiver));
    }

    public function testMaxUnackedMessagesConfigurationIsAtLeastOne(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 0];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $maxUnackedProperty = $reflection->getProperty('maxUnackedMessages');

        $this->assertSame(1, $maxUnackedProperty->getValue($receiver));
    }

    public function testMaxUnackedMessagesConfigurationWithNegativeValue(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => -5];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $maxUnackedProperty = $reflection->getProperty('maxUnackedMessages');

        $this->assertSame(1, $maxUnackedProperty->getValue($receiver));
    }

    public function testMaxUnackedMessagesConfigurationRespectsLargeValues(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 1000];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $maxUnackedProperty = $reflection->getProperty('maxUnackedMessages');

        $this->assertSame(1000, $maxUnackedProperty->getValue($receiver));
    }

    public function testGetCallsUpdateActivityAfterConsume(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->method('consume')
            ->willThrowException(new \AMQPQueueException('Consumer timeout exceeded'));

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        // Once at the start of the consume cycle (#235), once when it returns.
        $this->connection
            ->expects($this->exactly(2))
            ->method('updateActivity');

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $receiver->get();
    }

    public function testGetHandlesAmqpExceptionGracefully(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willThrowException(new \AMQPException('Connection failed'));

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->expects($this->once())
            ->method('clearChannelCache');

        $receiver->get();
    }

    public function testGetResetsQueuesOnAmqpException(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willThrowException(new \AMQPException('Channel error'));

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('clearChannelCache');

        $receiver->get();

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $this->assertSame([], $queuesProperty->getValue($receiver));
    }

    public function testGetResetsUnackedMessagesOnAmqpException(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willThrowException(new \AMQPException('Consumer cancelled'));

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('clearChannelCache');

        $receiver->get();

        $reflection = new \ReflectionClass(Receiver::class);
        $this->assertSame([], $reflection->getProperty('unacked')->getValue($receiver));
        $this->assertSame([], $reflection->getProperty('pendingAcks')->getValue($receiver));
    }

    public function testGetReturnsMessagesWhenExceptionOccursAfterPartialConsume(): void
    {
        $options = ['queue' => 'test_queue', 'batch_size' => 5];

        $this->serializer
            ->method('decode')
            ->willReturn(new Envelope(new \stdClass()));

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['test_queue' => $this->queue]);

        $callbackCapture = null;

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use (&$callbackCapture): void {
                $callbackCapture = $callback;
                // Deliver one message via callback before throwing
                $amqpEnvelope = new \AMQPEnvelope();
                $refl = new \ReflectionClass(\AMQPEnvelope::class);
                $bodyProp = $refl->getProperty('body');
                $bodyProp->setValue($amqpEnvelope, '{"data":"test"}');
                if ($callback !== null) {
                    $callback($amqpEnvelope);
                }
                throw new \AMQPException('Consumer cancelled server-side');
            });

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('clearChannelCache');

        $result = $receiver->get();

        $this->assertCount(1, $result);
    }

    public function testGetReturnsEmptyArrayOnAmqpExceptionWithoutMessages(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willThrowException(new \AMQPException('Consumer cancelled server-side'));

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $this->connection
            ->method('clearChannelCache');

        $result = $receiver->get();

        $this->assertSame([], $result);
    }

    public function testConnectIsLazy(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');

        $this->assertSame([], $queuesProperty->getValue($receiver));
    }

    public function testConnectUsesFactoryToCreateChannelAndQueue(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 10];

        $channel = $this->createMock(\AMQPChannel::class);

        $channel
            ->expects($this->once())
            ->method('qos')
            ->with(0, 10);

        $this->queue
            ->expects($this->once())
            ->method('setName')
            ->with('test_queue');

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->expects($this->once())
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->expects($this->once())
            ->method('createQueue')
            ->with($channel)
            ->willReturn($this->queue);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $receiver->get();
    }

    public function testConnectUsesFactoryToCreateMultipleQueues(): void
    {
        $options = ['queues' => ['queue_a' => ['binding_keys' => ['key_a']], 'queue_b' => ['binding_keys' => ['key_b']]], 'max_unacked_messages' => 10];

        $channel = $this->createMock(\AMQPChannel::class);

        $channel
            ->expects($this->once())
            ->method('qos')
            // max_unacked_messages (10) divided across the two queues (#239).
            ->with(0, 5);

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $queueA->method('getConsumerTag')->willReturn('tag_a');
        $queueB->method('getConsumerTag')->willReturn('tag_b');

        $this->connection
            ->expects($this->once())
            ->method('getChannel')
            ->willReturn($channel);

        $this->factory
            ->expects($this->exactly(2))
            ->method('createQueue')
            ->with($channel)
            ->willReturnOnConsecutiveCalls($queueA, $queueB);

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $receiver->get();
    }

    public function testPrefetchIsDividedAcrossQueuesWithFloorDivision(): void
    {
        $options = ['queues' => ['q1' => [], 'q2' => [], 'q3' => []], 'max_unacked_messages' => 7];

        $channel = $this->createMock(\AMQPChannel::class);
        // 7 across 3 queues → 2 per consumer (floor); total in-flight <= 7.
        $channel->expects($this->once())->method('qos')->with(0, 2);

        $queues = [];
        foreach (array_keys(['q1', 'q2', 'q3']) as $index) {
            $queue = $this->createMock(\AMQPQueue::class);
            $queue->method('getConsumerTag')->willReturn('tag_' . $index);
            $queues[] = $queue;
        }

        $this->connection->expects($this->once())->method('getChannel')->willReturn($channel);
        $this->factory
            ->expects($this->exactly(3))
            ->method('createQueue')
            ->with($channel)
            ->willReturnOnConsecutiveCalls(...$queues);

        $this->connection->method('checkHeartbeat')->willReturn(false);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);
        $receiver->get();
    }

    public function testRejectRoutesToCorrectQueue(): void
    {
        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, ['queues' => ['queue_a' => [], 'queue_b' => []]], $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);
        $queuesProperty->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(42);

        $stamp = new AmqpReceivedStamp($amqpEnvelope, 'queue_b');
        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $queueA->expects($this->never())->method('reject');
        $queueB
            ->expects($this->once())
            ->method('reject')
            ->with(42);

        $receiver->reject($envelope);
    }

    public function testRejectThrowsOnUnknownQueueName(): void
    {
        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, ['queues' => ['queue_a' => []]], $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['queue_a' => $this->createMock(\AMQPQueue::class)]);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $stamp = new AmqpReceivedStamp($amqpEnvelope, 'unknown_queue');
        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown queue "unknown_queue"');

        $receiver->reject($envelope);
    }

    public function testGetMessageCountSumsAcrossMultipleQueues(): void
    {
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []]];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $queueA->method('getFlags')->willReturn(0);
        $queueA->method('setFlags');
        $queueA->expects($this->once())->method('declareQueue')->willReturn(30);

        $queueB->method('getFlags')->willReturn(0);
        $queueB->method('setFlags');
        $queueB->expects($this->once())->method('declareQueue')->willReturn(70);

        $this->factory
            ->method('createQueue')
            ->willReturnOnConsecutiveCalls($queueA, $queueB);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(100, $receiver->getMessageCount());
    }

    public function testGetMessageCountCallsSetupBeforeConnection(): void
    {
        $setup = $this->createMock(InfrastructureSetupInterface::class);
        $setup->expects($this->once())->method('setup');

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue
            ->expects($this->once())
            ->method('declareQueue')
            ->willReturn(42);

        $options = ['queue' => 'test_queue'];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $setup);

        $this->assertSame(42, $receiver->getMessageCount());
    }

    public function testGetMessageCountReturnsQueueMessageCount(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue
            ->expects($this->once())
            ->method('declareQueue')
            ->willReturn(100);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(100, $receiver->getMessageCount());
    }

    public function testGetMessageCountUsesPassiveFlag(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        // Original flags should be 0
        $this->queue->method('getFlags')->willReturn(0);

        // Expect setFlags to be called with AMQP_PASSIVE (1) before declareQueue, then restore (0)
        $capturedFlags = [];
        $this->queue
            ->expects($this->exactly(2))
            ->method('setFlags')
            ->willReturnOnConsecutiveCalls(
                $this->returnCallback(function (int $flags) use (&$capturedFlags): void {
                    $capturedFlags[] = $flags;
                }),
                $this->returnCallback(function (int $flags) use (&$capturedFlags): void {
                    $capturedFlags[] = $flags;
                }),
            );

        $this->queue
            ->expects($this->once())
            ->method('declareQueue')
            ->willReturn(50);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(50, $receiver->getMessageCount());

        // Verify flags were set correctly
        $this->assertCount(2, $capturedFlags);
        $this->assertSame(\AMQP_PASSIVE, $capturedFlags[0]);
        $this->assertSame(0, $capturedFlags[1]);
    }

    public function testGetMessageCountRestoresFlagsWhenExceptionThrown(): void
    {
        $options = ['queue' => 'test_queue', 'auto_setup' => false];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue->method('getFlags')->willReturn(0);

        $capturedFlags = [];
        $this->queue
            ->expects($this->exactly(2))
            ->method('setFlags')
            ->willReturnCallback(function (int $flags) use (&$capturedFlags): void {
                $capturedFlags[] = $flags;
            });

        $this->queue
            ->expects($this->once())
            ->method('declareQueue')
            ->willThrowException(new \AMQPQueueException('PRECONDITION_FAILED - queue does not exist'));

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        try {
            $receiver->getMessageCount();
            $this->fail('Expected AMQPQueueException to be thrown');
        } catch (\AMQPQueueException $e) {
            // Verify flags were restored even when exception was thrown
            $this->assertCount(2, $capturedFlags);
            $this->assertSame(\AMQP_PASSIVE, $capturedFlags[0]);
            $this->assertSame(0, $capturedFlags[1]);
            $this->assertSame('PRECONDITION_FAILED - queue does not exist', $e->getMessage());
        }
    }

    public function testGetMessageCountPreservesExistingFlags(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        // Original flags include AMQP_DURABLE (2)
        $originalFlags = \AMQP_DURABLE;
        $this->queue->method('getFlags')->willReturn($originalFlags);

        $capturedFlags = [];
        $this->queue
            ->expects($this->exactly(2))
            ->method('setFlags')
            ->willReturnCallback(function (int $flags) use (&$capturedFlags): void {
                $capturedFlags[] = $flags;
            });

        $this->queue
            ->expects($this->once())
            ->method('declareQueue')
            ->willReturn(75);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(75, $receiver->getMessageCount());

        // Verify flags were combined correctly and restored
        $this->assertCount(2, $capturedFlags);
        $this->assertSame($originalFlags | \AMQP_PASSIVE, $capturedFlags[0]);
        $this->assertSame($originalFlags, $capturedFlags[1]);
    }

    public function testGetMessageCountUsesRetryWhenConfigured(): void
    {
        $options = ['queue' => 'test_queue'];
        $retry = $this->createMock(\CrazyGoat\TheConsoomer\ConnectionRetryInterface::class);

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue->method('getFlags')->willReturn(0);
        $this->queue->method('setFlags');
        $this->queue->method('declareQueue')->willReturn(42);

        // Verify that retry->withRetry is called with the operation
        $retry
            ->expects($this->once())
            ->method('withRetry')
            ->willReturnCallback(fn(\Closure $operation): int => $operation());

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup, $retry);

        $this->assertSame(42, $receiver->getMessageCount());
    }

    public function testGetMessageCountWithoutRetryCallsDirectly(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue->method('getFlags')->willReturn(0);
        $this->queue->method('setFlags');
        $this->queue
            ->expects($this->once())
            ->method('declareQueue')
            ->willReturn(99);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(99, $receiver->getMessageCount());
    }

    public function testGetMessageCountThrowsExceptionWhenAutoSetupDisabledAndQueueNotExists(): void
    {
        $options = ['queue' => 'non_existent_queue', 'auto_setup' => false];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue->method('getFlags')->willReturn(0);
        $this->queue->method('setFlags');

        // Simulate queue not existing - declareQueue with AMQP_PASSIVE throws when queue doesn't exist
        $this->queue
            ->expects($this->once())
            ->method('declareQueue')
            ->willThrowException(new \AMQPQueueException('PRECONDITION_FAILED - queue non_existent_queue does not exist'));

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->expectException(\AMQPQueueException::class);
        $this->expectExceptionMessage('PRECONDITION_FAILED - queue non_existent_queue does not exist');

        $receiver->getMessageCount();
    }

    public function testGetMessageCountHandlesReconnectionWhenHeartbeatStale(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        // Simulate stale connection - checkHeartbeat returns true (needs reconnect)
        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(true);

        // Reconnect should be called when heartbeat is stale
        $this->connection
            ->expects($this->once())
            ->method('reconnect');

        $this->queue->method('getFlags')->willReturn(0);
        $this->queue->method('setFlags');
        $this->queue
            ->expects($this->once())
            ->method('declareQueue')
            ->willReturn(42);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        // This should work even after reconnection (queue is reset and reconnected)
        $this->assertSame(42, $receiver->getMessageCount());
    }

    public function testGetMessageCountDoesNotStartConsumers(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue->method('getFlags')->willReturn(0);
        $this->queue->method('setFlags');
        $this->queue->method('declareQueue')->willReturn(42);

        // Consume must NEVER be called from getMessageCount()
        $this->queue
            ->expects($this->never())
            ->method('consume');

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $receiver->getMessageCount();
    }

    public function testGetMessageCountDoesNotAlterReceiverState(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue->method('getFlags')->willReturn(0);
        $this->queue->method('setFlags');
        $this->queue->method('declareQueue')->willReturn(42);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');

        // Before getMessageCount, queues should be empty
        $this->assertSame([], $queuesProperty->getValue($receiver));

        $receiver->getMessageCount();

        // After getMessageCount, queues should still be empty (no consumer state left)
        $this->assertSame([], $queuesProperty->getValue($receiver));
    }

    public function testGetMessageCountReturnsZeroForNoQueues(): void
    {
        $options = [];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(0, $receiver->getMessageCount());
    }

    public function testPurgeQueuePurgingConfiguredQueue(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $purgeQueue = $this->createMock(\AMQPQueue::class);
        $purgeQueue
            ->expects($this->once())
            ->method('setName')
            ->with('test_queue');
        $purgeQueue
            ->expects($this->once())
            ->method('purge')
            ->willReturn(42);

        $this->factory
            ->expects($this->once())
            ->method('createQueue')
            ->with($channel)
            ->willReturn($purgeQueue);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(42, $receiver->purgeQueue());
    }

    public function testPurgeQueueWithCustomQueueName(): void
    {
        $options = ['queue' => 'default_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $purgeQueue = $this->createMock(\AMQPQueue::class);
        $purgeQueue
            ->expects($this->once())
            ->method('setName')
            ->with('custom_queue');
        $purgeQueue
            ->expects($this->once())
            ->method('purge')
            ->willReturn(10);

        $this->factory
            ->expects($this->once())
            ->method('createQueue')
            ->with($channel)
            ->willReturn($purgeQueue);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(10, $receiver->purgeQueue('custom_queue'));
    }

    public function testPurgeQueueCallsSetupFirst(): void
    {
        $setup = $this->createMock(InfrastructureSetupInterface::class);
        $setup->expects($this->once())->method('setup');

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $purgeQueue = $this->createMock(\AMQPQueue::class);
        $purgeQueue->method('purge')->willReturn(0);

        $this->factory
            ->method('createQueue')
            ->willReturn($purgeQueue);

        $options = ['queue' => 'test_queue'];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $setup);

        $receiver->purgeQueue();
    }

    public function testPurgeQueueCallsUpdateActivity(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $purgeQueue = $this->createMock(\AMQPQueue::class);
        $purgeQueue->method('purge')->willReturn(0);

        $this->factory
            ->method('createQueue')
            ->willReturn($purgeQueue);

        $this->connection
            ->expects($this->once())
            ->method('updateActivity');

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $receiver->purgeQueue();
    }

    public function testPurgeQueueUsesRetryWhenConfigured(): void
    {
        $options = ['queue' => 'test_queue'];
        $retry = $this->createMock(\CrazyGoat\TheConsoomer\ConnectionRetryInterface::class);

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $purgeQueue = $this->createMock(\AMQPQueue::class);
        $purgeQueue->method('purge')->willReturn(42);

        $this->factory
            ->method('createQueue')
            ->willReturn($purgeQueue);

        $retry
            ->expects($this->once())
            ->method('withRetry')
            ->willReturnCallback(fn(\Closure $operation): int => $operation());

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup, $retry);

        $this->assertSame(42, $receiver->purgeQueue());
    }

    public function testPurgeQueueHandlesReconnectionWhenHeartbeatStale(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $purgeQueue = $this->createMock(\AMQPQueue::class);
        $purgeQueue->method('purge')->willReturn(42);

        $this->factory
            ->method('createQueue')
            ->willReturn($purgeQueue);

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(true);

        $this->connection
            ->expects($this->once())
            ->method('reconnect');

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(42, $receiver->purgeQueue());
    }

    public function testPurgeQueueThrowsWhenPurgeFails(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $purgeQueue = $this->createMock(\AMQPQueue::class);
        $purgeQueue
            ->expects($this->once())
            ->method('purge')
            ->willThrowException(new \AMQPException('Failed to purge queue'));

        $this->factory
            ->method('createQueue')
            ->willReturn($purgeQueue);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->expectException(\AMQPException::class);
        $this->expectExceptionMessage('Failed to purge queue');

        $receiver->purgeQueue();
    }

    public function testPurgeQueueSkipsSetupWhenAutoSetupDisabled(): void
    {
        $setup = $this->createMock(InfrastructureSetupInterface::class);
        $setup->expects($this->never())->method('setup');

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $purgeQueue = $this->createMock(\AMQPQueue::class);
        $purgeQueue->method('purge')->willReturn(0);

        $this->factory
            ->method('createQueue')
            ->willReturn($purgeQueue);

        $options = ['queue' => 'test_queue', 'auto_setup' => false];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $setup);

        $receiver->purgeQueue();
    }

    public function testPurgeQueueThrowsWhenNoQueueName(): void
    {
        $options = [];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Queue name must be provided');

        $receiver->purgeQueue();
    }

    /**
     * In multi-queue mode a null queue name purges every configured queue and
     * returns the total, instead of silently purging only the first (#243).
     */
    public function testPurgeQueueWithQueuesOptionPurgesAllQueues(): void
    {
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []]];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueA->expects($this->once())->method('setName')->with('queue_a');
        $queueA->expects($this->once())->method('purge')->willReturn(42);

        $queueB = $this->createMock(\AMQPQueue::class);
        $queueB->expects($this->once())->method('setName')->with('queue_b');
        $queueB->expects($this->once())->method('purge')->willReturn(8);

        $this->factory
            ->expects($this->exactly(2))
            ->method('createQueue')
            ->willReturnOnConsecutiveCalls($queueA, $queueB);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $this->assertSame(50, $receiver->purgeQueue());
    }

    public function testGetMessageCountCallsUpdateActivity(): void
    {
        $options = ['queue' => 'test_queue'];

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);

        $this->queue->method('getFlags')->willReturn(0);
        $this->queue->method('setFlags');
        $this->queue->method('declareQueue')->willReturn(42);

        // Verify updateActivity is called after operation
        $this->connection
            ->expects($this->once())
            ->method('updateActivity');

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $receiver->getMessageCount();
    }

    public function testBatchSizeDefaultsToOne(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $batchSizeProperty = $reflection->getProperty('batchSize');

        $this->assertSame(1, $batchSizeProperty->getValue($receiver));
    }

    public function testBatchSizeConfiguration(): void
    {
        $options = ['queue' => 'test_queue', 'batch_size' => 10];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $batchSizeProperty = $reflection->getProperty('batchSize');

        $this->assertSame(10, $batchSizeProperty->getValue($receiver));
    }

    public function testBatchSizeIsAtLeastOne(): void
    {
        $options = ['queue' => 'test_queue', 'batch_size' => 0];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $batchSizeProperty = $reflection->getProperty('batchSize');

        $this->assertSame(1, $batchSizeProperty->getValue($receiver));
    }

    public function testBatchSizeWithNegativeValue(): void
    {
        $options = ['queue' => 'test_queue', 'batch_size' => -5];

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $batchSizeProperty = $reflection->getProperty('batchSize');

        $this->assertSame(1, $batchSizeProperty->getValue($receiver));
    }

    public function testCloseFlushesPendingAcks(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $amqpEnvelope1 = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope1->method('getDeliveryTag')->willReturn(1);
        $amqpEnvelope2 = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope2->method('getDeliveryTag')->willReturn(2);

        $stamp1 = new AmqpReceivedStamp($amqpEnvelope1, 'test_queue');
        $stamp2 = new AmqpReceivedStamp($amqpEnvelope2, 'test_queue');
        $envelope1 = new Envelope(new \stdClass(), [$stamp1]);
        $envelope2 = new Envelope(new \stdClass(), [$stamp2]);

        $receiver->ack($envelope1);
        $receiver->ack($envelope2);

        $this->queue
            ->expects($this->once())
            ->method('ack')
            ->with(2, AMQP_MULTIPLE);

        $receiver->close();
    }

    public function testCloseWithNoPendingAcksDoesNothing(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->never())
            ->method('ack');

        $receiver->close();
    }

    public function testGetReturnsMultipleMessagesWhenAvailable(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 5, 'batch_size' => 5];

        $this->serializer
            ->expects($this->exactly(3))
            ->method('decode')
            ->willReturnCallback(fn(array $data): Envelope => new Envelope(new \stdClass()));

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['test_queue' => $this->queue]);
        $invokedCallback = null;

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use (&$invokedCallback): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $invokedCallback = $callback;
                }
            });

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        // Invoke the actual inline callback 3 times with fake messages
        $receiver->get();

        // Now simulate invoking the callback that was captured
        if ($invokedCallback !== null) {
            for ($i = 0; $i < 3; $i++) {
                $envelope = $this->createMock(\AMQPEnvelope::class);
                $envelope->method('getBody')->willReturn('{"data":"test' . $i . '"}');
                $invokedCallback($envelope);
            }
        }
    }

    public function testGetStopsAtBatchSize(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 5, 'batch_size' => 2];

        $this->serializer
            ->expects($this->exactly(2))
            ->method('decode')
            ->willReturnCallback(fn(array $data): Envelope => new Envelope(new \stdClass()));

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['test_queue' => $this->queue]);

        $invokedCallback = null;

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use (&$invokedCallback): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $invokedCallback = $callback;
                }
            });

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $receiver->get();

        // Invoke the actual inline callback with 5 messages - should stop at 2
        $callbackCalls = 0;
        if ($invokedCallback !== null) {
            for ($i = 0; $i < 5; $i++) {
                $envelope = $this->createMock(\AMQPEnvelope::class);
                $envelope->method('getBody')->willReturn('{"data":"test' . $i . '"}');
                $shouldContinue = $invokedCallback($envelope);
                $callbackCalls++;
                if (!$shouldContinue) {
                    break;
                }
            }
        }

        $this->assertSame(2, $callbackCalls);
    }

    public function testGetReturnsCollectedMessagesOnTimeout(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 10, 'batch_size' => 10];

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->willReturnCallback(fn(array $data): Envelope => new Envelope(new \stdClass()));

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['test_queue' => $this->queue]);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag): void {
                if ($flags !== AMQP_JUST_CONSUME || $callback === null) {
                    return;
                }
                // Invoke callback once then throw timeout
                $amqpEnvelope = new \AMQPEnvelope();
                $refl = new \ReflectionClass(\AMQPEnvelope::class);
                $bodyProp = $refl->getProperty('body');
                $bodyProp->setValue($amqpEnvelope, '{"data":"test"}');
                $callback($amqpEnvelope);
                throw new \AMQPQueueException('Consumer timeout exceeded');
            });

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->expects($this->once())
            ->method('checkHeartbeat')
            ->willReturn(false);

        $result = $receiver->get();

        $this->assertCount(1, $result);
    }

    public function testBatchAckWorksWithBatchFetching(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 3];

        $receiver = $this->createReceiverWithQueue($options);

        $envelopes = [];
        for ($i = 1; $i <= 6; $i++) {
            $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
            $amqpEnvelope->method('getDeliveryTag')->willReturn($i);
            $stamps = [new AmqpReceivedStamp($amqpEnvelope, 'test_queue')];
            $envelopes[] = new Envelope(new \stdClass(), $stamps);
        }

        $ackCallCount = 0;
        $ackedTags = [];

        $this->queue
            ->expects($this->exactly(2))
            ->method('ack')
            ->willReturnCallback(function ($tag, $flags) use (&$ackCallCount, &$ackedTags): void {
                $ackCallCount++;
                $ackedTags[] = $tag;
                $this->assertSame(AMQP_MULTIPLE, $flags);
            });

        $receiver->ack($envelopes[0]);
        $receiver->ack($envelopes[1]);
        $receiver->ack($envelopes[2]);
        $receiver->ack($envelopes[3]);
        $receiver->ack($envelopes[4]);
        $receiver->ack($envelopes[5]);

        $this->assertSame([3, 6], $ackedTags);
    }

    public function testGetRejectsMessageWhenDecodeFails(): void
    {
        $options = ['queue' => 'test_queue'];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope
            ->method('getBody')
            ->willReturn('not-json');
        $amqpEnvelope
            ->method('getDeliveryTag')
            ->willReturn(99);

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => 'not-json', 'headers' => []])
            ->willThrowException(new MessageDecodingFailedException('Cannot decode message'));

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue
            ->expects($this->once())
            ->method('reject')
            ->with(99);

        $this->queue
            ->method('getConsumerTag')
            ->willReturn('test_tag');

        $this->connection
            ->method('checkHeartbeat')
            ->willReturn(false);

        // The poison message is rejected and the batch survives (#288) — the
        // decode failure must NOT abort the whole get() cycle.
        $this->assertSame([], iterator_to_array($receiver->get()));
    }

    public function testGetStillThrowsDecodeFailureWhenRejectThrows(): void
    {
        $options = ['queue' => 'test_queue'];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('not-json');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(99);

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => 'not-json', 'headers' => []])
            ->willThrowException(new MessageDecodingFailedException('Cannot decode message'));

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        // reject() itself fails (e.g. broken channel) — the decode exception
        // must still propagate and abort the cycle: the poison message stays
        // on the queue and would redeliver forever if we swallowed it.
        $this->queue
            ->expects($this->once())
            ->method('reject')
            ->with(99)
            ->willThrowException(new \AMQPChannelException('Channel closed'));

        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $this->expectException(MessageDecodingFailedException::class);
        $this->expectExceptionMessage('Cannot decode message');

        $receiver->get();
    }

    public function testGetPreservesRejectFailureOnDecodeFailure(): void
    {
        $options = ['queue' => 'test_queue'];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('not-json');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(99);

        $decodeFailure = $this->createDecodingFailure('Cannot decode message', 42, ['body' => 'not-json']);
        $rejectFailure = new \AMQPChannelException('Channel closed');

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => 'not-json', 'headers' => []])
            ->willThrowException($decodeFailure);

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue
            ->expects($this->once())
            ->method('reject')
            ->with(99)
            ->willThrowException($rejectFailure);

        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        try {
            $receiver->get();
            $this->fail('A failed poison reject must abort the get() cycle');
        } catch (MessageDecodingFailedException $e) {
            $this->assertSame('Cannot decode message (could not reject poison message from queue "test_queue": Channel closed)', $e->getMessage());
            $this->assertSame(42, $e->getCode());
            $failureReflection = new \ReflectionObject($e);
            if ($failureReflection->hasProperty('encodedEnvelope')) {
                $this->assertSame(['body' => 'not-json'], $failureReflection->getProperty('encodedEnvelope')->getValue($e));
            }
            $this->assertSame($rejectFailure, $e->getPrevious());
        }
    }

    public function testGetRejectsPoisonMessageViaRetryWhenConfigured(): void
    {
        $options = ['queue' => 'test_queue'];
        $retry = $this->createMock(\CrazyGoat\TheConsoomer\ConnectionRetryInterface::class);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('not-json');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(77);

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => 'not-json', 'headers' => []])
            ->willThrowException(new MessageDecodingFailedException('Cannot decode message'));

        $receiver = $this->createReceiverWithQueueAndRetry($options, $retry);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        // The reject must go through the retry wrapper, not bypass it.
        $retry
            ->expects($this->once())
            ->method('withRetry')
            ->willReturnCallback(function (\Closure $operation): mixed {
                $operation();

                return null;
            });

        $this->queue
            ->expects($this->once())
            ->method('reject')
            ->with(77);

        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->atLeastOnce())->method('updateActivity');

        // Poison message rejected via the retry wrapper and the batch
        // survives (#288) — the decode failure must NOT abort the get() cycle.
        $this->assertSame([], iterator_to_array($receiver->get()));
    }

    public function testGetPoisonMessageInFirstQueuePropagatesAndSkipsSecondQueue(): void
    {
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []]];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('not-json');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(5);

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => 'not-json', 'headers' => []])
            ->willThrowException(new MessageDecodingFailedException('Cannot decode message'));

        $queueA
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        // The poison message's reject() itself fails (broken channel), so the
        // decode failure must propagate and abort the cycle before queue_b.
        $queueA
            ->expects($this->once())
            ->method('reject')
            ->with(5)
            ->willThrowException(new \AMQPChannelException('Channel closed'));
        $queueA->method('getConsumerTag')->willReturn('tag_a');

        // queue_b must never be consumed this round — the poison message could
        // not be rejected (reject() throws), so the decode failure propagates
        // and aborts the get() cycle instead of silently looping.
        $queueB->expects($this->never())->method('consume');
        $queueB->method('getConsumerTag')->willReturn('tag_b');

        $this->connection->method('checkHeartbeat')->willReturn(false);

        $this->expectException(MessageDecodingFailedException::class);
        $this->expectExceptionMessage('Cannot decode message');

        $receiver->get();
    }

    public function testGetRejectsOversizedBodyWithoutDecoding(): void
    {
        $options = ['queue' => 'test_queue', 'max_body_bytes' => 10];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('12345678901'); // 11 bytes > 10
        $amqpEnvelope->method('getDeliveryTag')->willReturn(7);

        // The oversized body must never reach the serializer.
        $this->serializer->expects($this->never())->method('decode');

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue->expects($this->once())->method('reject')->with(7);
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->atLeastOnce())->method('updateActivity');

        $this->assertSame([], iterator_to_array($receiver->get()));
    }

    public function testGetPropagatesRejectFailureForOversizedBody(): void
    {
        $options = ['queue' => 'test_queue', 'max_body_bytes' => 10];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('12345678901');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(7);

        $this->serializer->expects($this->never())->method('decode');

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $rejectFailure = new \AMQPChannelException('Channel closed');
        $this->queue->expects($this->once())->method('reject')->with(7)->willThrowException($rejectFailure);
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        // The reject failure is an AMQPException, so get()'s consume-time
        // catch must not swallow it: a failed reject aborts the cycle on the
        // oversized-body path as it does on the decode-failure path (#447).
        $this->expectException(\AMQPChannelException::class);
        $this->expectExceptionMessage('Channel closed');

        $receiver->get();
    }

    /**
     * ext-amqp reports no delivery tag for an envelope that was never delivered
     * by the broker, and (int) null is 0. reject(0, ...) is accepted silently
     * by ext-amqp and closes the channel with 406 PRECONDITION_FAILED -
     * unknown delivery tag 0, the same failure shape as #425 for ack(). The
     * poison-message guard must refuse the envelope before any I/O (#431).
     * This is defence in depth: real basic.deliver envelopes carry tags >= 1,
     * so reaching this path needs a hand-built envelope.
     */
    public function testGetRefusesOversizedMessageWithNoDeliveryTag(): void
    {
        $options = ['queue' => 'test_queue', 'max_body_bytes' => 10];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('12345678901');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(null);

        $this->serializer->expects($this->never())->method('decode');

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue->expects($this->never())->method('reject');
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot reject the poison message received from queue "test_queue": it carries no AMQP delivery tag');

        $receiver->get();
    }

    /**
     * On a decode failure the reject runs inside a catch that rethrows the
     * original decode exception when rejection fails. With a null delivery tag
     * the guard must prevent reject(0) and the retry wrapper from running,
     * while the decode failure stays visible (#431).
     */
    public function testGetRefusesPoisonMessageWithNoDeliveryTagBeforeRetryOrReject(): void
    {
        $options = ['queue' => 'test_queue'];
        $retry = $this->createMock(\CrazyGoat\TheConsoomer\ConnectionRetryInterface::class);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('not-json');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(null);

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->willThrowException(new MessageDecodingFailedException('Cannot decode message'));

        $receiver = $this->createReceiverWithQueueAndRetry($options, $retry);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $retry->expects($this->never())->method('withRetry');
        $this->queue->expects($this->never())->method('reject');
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $this->expectException(MessageDecodingFailedException::class);
        $this->expectExceptionMessage('Cannot decode message');

        $receiver->get();
    }

    /**
     * The guard is a null check before the cast, not a ban on tag 0 (#431).
     */
    public function testGetStillPassesZeroDeliveryTagToReject(): void
    {
        $options = ['queue' => 'test_queue', 'max_body_bytes' => 10];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('12345678901');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(0);

        $this->serializer->expects($this->never())->method('decode');

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue->expects($this->once())->method('reject')->with(0);
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->expects($this->atLeastOnce())->method('updateActivity');

        $this->assertSame([], iterator_to_array($receiver->get()));
    }

    public function testGetRejectsEachOversizedMessageAndKeepsValidOnes(): void
    {
        $options = ['queue' => 'test_queue', 'batch_size' => 5, 'max_body_bytes' => 10];

        $oversized1 = $this->createMock(\AMQPEnvelope::class);
        $oversized1->method('getBody')->willReturn(str_repeat('x', 20));
        $oversized1->method('getDeliveryTag')->willReturn(1);

        $valid = $this->createMock(\AMQPEnvelope::class);
        $valid->method('getBody')->willReturn('ok');
        $valid->method('getDeliveryTag')->willReturn(2);

        $oversized2 = $this->createMock(\AMQPEnvelope::class);
        $oversized2->method('getBody')->willReturn(str_repeat('y', 20));
        $oversized2->method('getDeliveryTag')->willReturn(3);

        // Only the single valid body is decoded — oversized ones are skipped.
        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => 'ok', 'headers' => []])
            ->willReturn(new Envelope(new \stdClass()));

        $receiver = $this->createReceiverWithQueue($options);

        $delivered = [$oversized1, $valid, $oversized2];
        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($delivered): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    foreach ($delivered as $amqpEnvelope) {
                        $callback($amqpEnvelope);
                    }
                }
            });

        $rejectedTags = [];
        $this->queue
            ->expects($this->exactly(2))
            ->method('reject')
            ->willReturnCallback(function (int $deliveryTag) use (&$rejectedTags): void {
                $rejectedTags[] = $deliveryTag;
            });

        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('updateActivity');

        $messages = iterator_to_array($receiver->get());

        $this->assertSame([1, 3], $rejectedTags);
        $this->assertCount(1, $messages);
    }

    public function testMaxBodyBytesZeroDisablesSizeGuard(): void
    {
        $options = ['queue' => 'test_queue', 'max_body_bytes' => 0];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn(str_repeat('a', 20));
        $amqpEnvelope->method('getDeliveryTag')->willReturn(4);
        $amqpEnvelope->method('getHeaders')->willReturn([]);

        // Guard disabled: the body is handed to the serializer as before.
        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => str_repeat('a', 20), 'headers' => []])
            ->willReturn(new Envelope(new \stdClass()));

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue->expects($this->never())->method('reject');
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $this->assertCount(1, iterator_to_array($receiver->get()));
    }

    public function testMaxBodyBytesGuardIsActiveByDefault(): void
    {
        $options = ['queue' => 'test_queue'];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn(str_repeat('a', 17 * 1024 * 1024));
        $amqpEnvelope->method('getDeliveryTag')->willReturn(9);

        $this->serializer->expects($this->never())->method('decode');

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue->expects($this->once())->method('reject')->with(9);
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('updateActivity');

        $this->assertSame([], iterator_to_array($receiver->get()));
    }

    /**
     * A body of exactly max_body_bytes must pass the guard (strict >), and the
     * limit must be enforced before the serializer ever sees the payload.
     */
    public function testBodyExactlyAtLimitIsDecoded(): void
    {
        $options = ['queue' => 'test_queue', 'max_body_bytes' => 10];

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('1234567890'); // exactly 10 bytes
        $amqpEnvelope->method('getDeliveryTag')->willReturn(11);
        $amqpEnvelope->method('getHeaders')->willReturn([]);

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->with(['body' => '1234567890', 'headers' => []])
            ->willReturn(new Envelope(new \stdClass()));

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });

        $this->queue->expects($this->never())->method('reject');
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $this->assertCount(1, iterator_to_array($receiver->get()));
    }

    /**
     * A multi-queue cycle must survive a poison message whose reject succeeds:
     * the batch flows on and later queues are still consumed (#288 × #204).
     */
    public function testPoisonMessageInFirstQueueDoesNotStarveSecondQueue(): void
    {
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []]];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);

        $poison = $this->createMock(\AMQPEnvelope::class);
        $poison->method('getBody')->willReturn('not-json');
        $poison->method('getDeliveryTag')->willReturn(5);

        $valid = $this->createMock(\AMQPEnvelope::class);
        $valid->method('getBody')->willReturn('good');
        $valid->method('getDeliveryTag')->willReturn(6);
        $valid->method('getHeaders')->willReturn([]);

        $this->serializer
            ->method('decode')
            ->willReturnCallback(static fn(array $encoded): Envelope => match ($encoded['body']) {
                'not-json' => throw new MessageDecodingFailedException('Cannot decode message'),
                default => new Envelope(new \stdClass()),
            });

        $queueA
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($poison): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($poison);
                }
            });
        $queueA->expects($this->once())->method('reject')->with(5);
        $queueA->method('getConsumerTag')->willReturn('tag_a');

        // The poison message is rejected and the cycle continues into queue_b.
        $queueB
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($valid): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($valid);
                }
            });
        $queueB->expects($this->never())->method('reject');
        $queueB->method('getConsumerTag')->willReturn('tag_b');

        $this->connection->method('checkHeartbeat')->willReturn(false);

        $messages = iterator_to_array($receiver->get());

        $this->assertCount(1, $messages);
        $this->assertSame('queue_b', $messages[0]->last(AmqpReceivedStamp::class)?->getQueueName());
    }

    public function testConstructorThrowsOnNegativeMaxBodyBytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_body_bytes');

        new Receiver($this->factory, $this->connection, $this->serializer, ['queue' => 'q', 'max_body_bytes' => -1], $this->setup);
    }

    /**
     * Strict is_int() on direct construction: filter_var(FILTER_VALIDATE_INT)
     * used to accept true (1) and numeric strings such as '10' (#450).
     *
     * @dataProvider nonIntegerOptionValues
     */
    public function testConstructorThrowsOnNonIntegerMaxBodyBytes(mixed $value, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Option "max_body_bytes" must be an integer, got "%s".', $type));

        new Receiver($this->factory, $this->connection, $this->serializer, ['queue' => 'q', 'max_body_bytes' => $value], $this->setup);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function nonIntegerOptionValues(): iterable
    {
        yield 'word' => ['many', 'string'];
        yield 'array' => [[], 'array'];
        yield 'numeric string' => ['5', 'string'];
        yield 'float' => [1.5, 'float'];
        yield 'bool' => [true, 'bool'];
        yield 'null' => [null, 'null'];
    }

    /**
     * @dataProvider nonIntegerOptionValues
     */
    public function testConstructorThrowsWhenMaxUnackedMessagesIsNotAnInteger(mixed $value, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Option "max_unacked_messages" must be an integer, got "%s".', $type));

        new Receiver($this->factory, $this->connection, $this->serializer, [
            'queue' => 'q',
            'max_unacked_messages' => $value,
        ], $this->setup);
    }

    /**
     * @dataProvider nonIntegerOptionValues
     */
    public function testConstructorThrowsWhenBatchSizeIsNotAnInteger(mixed $value, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Option "batch_size" must be an integer, got "%s".', $type));

        new Receiver($this->factory, $this->connection, $this->serializer, [
            'queue' => 'q',
            'batch_size' => $value,
        ], $this->setup);
    }

    public function testConstructorThrowsWhenBatchSizeExceedsMaxUnackedMessages(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not exceed max_unacked_messages');

        new Receiver($this->factory, $this->connection, $this->serializer, [
            'queue' => 'q',
            'batch_size' => 10,
            'max_unacked_messages' => 5,
        ], $this->setup);
    }

    public function testConstructorAllowsBatchSizeEqualToMaxUnackedMessages(): void
    {
        // The boundary is only interesting if neither value is clamped, so assert
        // the resolved properties - the same idiom the neighbouring
        // max_unacked_messages / batch_size tests use.
        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, [
            'queue' => 'q',
            'batch_size' => 5,
            'max_unacked_messages' => 5,
        ], $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $batchSizeProperty = $reflection->getProperty('batchSize');
        $maxUnackedProperty = $reflection->getProperty('maxUnackedMessages');

        $this->assertSame(5, $batchSizeProperty->getValue($receiver));
        $this->assertSame(5, $maxUnackedProperty->getValue($receiver));
    }

    /**
     * A stale heartbeat after a slow-but-healthy handler must NOT reconnect
     * inside ack(): doing so would wipe in-flight delivery tags and redeliver
     * messages (#235). The ack is sent on the current channel instead.
     */
    public function testAckDoesNotReconnectOnStaleHeartbeat(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 1];

        $receiver = $this->createReceiverWithQueue($options);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(123);

        $stamp = new AmqpReceivedStamp($amqpEnvelope, 'test_queue');
        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->connection->method('checkHeartbeat')->willReturn(true);
        $this->connection->expects($this->never())->method('reconnect');
        $this->connection->expects($this->atLeastOnce())->method('updateActivity');
        $this->setup->expects($this->never())->method('resetSetup');

        $this->queue->expects($this->once())->method('ack')->with(123);

        $receiver->ack($envelope);
    }

    /**
     * Symmetric to {@see testAckDoesNotReconnectOnStaleHeartbeat} for reject().
     */
    public function testRejectDoesNotReconnectOnStaleHeartbeat(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(456);

        $stamp = new AmqpReceivedStamp($amqpEnvelope, 'test_queue');
        $envelope = new Envelope(new \stdClass(), [$stamp]);

        $this->connection->method('checkHeartbeat')->willReturn(true);
        $this->connection->expects($this->never())->method('reconnect');
        $this->connection->expects($this->atLeastOnce())->method('updateActivity');
        $this->setup->expects($this->never())->method('resetSetup');

        $this->queue->expects($this->once())->method('reject')->with(456);

        $receiver->reject($envelope);
    }

    public function testCloseDoesNotFatalAfterReconnectWipedQueueMap(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        // Buffer two acks without flushing (max_unacked_messages default is 100).
        $amqpEnvelope1 = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope1->method('getDeliveryTag')->willReturn(1);
        $amqpEnvelope2 = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope2->method('getDeliveryTag')->willReturn(2);

        $envelope1 = new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope1, 'test_queue')]);
        $envelope2 = new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope2, 'test_queue')]);

        // First two acks succeed (heartbeat healthy).
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $receiver->ack($envelope1);
        $receiver->ack($envelope2);

        // Now simulate a reconnect that wipes the queue map before close().
        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, []);

        // close() must not fatal on the missing queue — acks are silently dropped.
        $this->queue->expects($this->never())->method('ack');

        $receiver->close();
    }

    public function testIdleTimeoutDoesNotClearChannelCache(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->method('consume')
            ->willThrowException(new \AMQPQueueException('Consumer timeout exceeded'));

        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        // An idle consume timeout must NOT tear down the channel.
        $this->connection->expects($this->never())->method('clearChannelCache');

        $receiver->get();
    }

    public function testIdleTimeoutPreservesQueuesAndUnacked(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue
            ->method('consume')
            ->willThrowException(new \AMQPQueueException('Consumer timeout exceeded'));

        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $receiver->get();

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $unackedProperty = $reflection->getProperty('unacked');
        $pendingAcksProperty = $reflection->getProperty('pendingAcks');

        // The queue map must survive an idle timeout.
        $this->assertSame(['test_queue' => $this->queue], $queuesProperty->getValue($receiver));
        $this->assertSame([], $unackedProperty->getValue($receiver));
        $this->assertSame([], $pendingAcksProperty->getValue($receiver));
    }

    public function testIdleTimeoutPreservesBufferedAcks(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        // Buffer an ack without flushing (max_unacked_messages default is 100).
        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(7);
        $envelope = new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'test_queue')]);

        $this->connection->method('checkHeartbeat')->willReturn(false);
        $receiver->ack($envelope);

        // Now an idle get() must not wipe the buffered ack.
        $this->queue
            ->method('consume')
            ->willThrowException(new \AMQPQueueException('Consumer timeout exceeded'));

        $this->queue->method('getConsumerTag')->willReturn('test_tag');

        $receiver->get();

        $reflection = new \ReflectionClass(Receiver::class);
        $unackedProperty = $reflection->getProperty('unacked');
        $pendingAcksProperty = $reflection->getProperty('pendingAcks');

        $unacked = $unackedProperty->getValue($receiver);
        $pendingAcks = $pendingAcksProperty->getValue($receiver);
        // Both are reflected, so both are mixed until they are checked. The
        // per-queue read below is only meaningful if the map really is one.
        self::assertIsArray($unacked);
        self::assertIsArray($pendingAcks);

        $this->assertSame(['test_queue' => 1], $unacked);
        $this->assertSame([7], $pendingAcks['test_queue']);
    }

    public function testGenuineFailureFlushesBufferedAcksBeforeTeardown(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        // Buffer an ack without flushing.
        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(11);
        $envelope = new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'test_queue')]);

        $this->connection->method('checkHeartbeat')->willReturn(false);
        $receiver->ack($envelope);

        // A genuine connection failure must best-effort flush before clearing.
        $this->queue
            ->method('consume')
            ->willThrowException(new \AMQPException('Connection lost'));

        $this->queue->method('getConsumerTag')->willReturn('test_tag');

        $this->queue
            ->expects($this->once())
            ->method('ack')
            ->with(11, AMQP_MULTIPLE);

        $this->connection->expects($this->once())->method('clearChannelCache');

        $receiver->get();
    }

    public function testMultiQueueIdleSecondQueueDoesNotFatalOnAckFlush(): void
    {
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []], 'batch_size' => 2];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('{"data":"test"}');
        $amqpEnvelope->method('getDeliveryTag')->willReturn(5);

        $this->serializer
            ->expects($this->once())
            ->method('decode')
            ->willReturn(new Envelope(new \stdClass()));

        // queue_a yields a message; queue_b throws an idle timeout — the
        // expected outcome of polling a queue with no messages ready (#271).
        $queueA
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($amqpEnvelope): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($amqpEnvelope);
                }
            });
        $queueA->method('getConsumerTag')->willReturn('tag_a');
        // Multi-queue mode: ack must be individual (AMQP_NOPARAM), not
        // AMQP_MULTIPLE — a batched ack would cross queue boundaries (#202).
        $queueA->expects($this->once())->method('ack')->with(5, \AMQP_NOPARAM);

        $queueB
            ->expects($this->once())
            ->method('consume')
            ->willThrowException(new \AMQPQueueException('Consumer timeout exceeded'));
        $queueB->method('getConsumerTag')->willReturn('tag_b');

        $this->connection->method('checkHeartbeat')->willReturn(false);

        // get() returns queue_a's message and breaks early.
        $result = $receiver->get();
        $this->assertCount(1, $result);

        $stamp = $result[0]->last(AmqpReceivedStamp::class);
        // last() returns null when the envelope carries no such stamp; that the stamp is
        // really there is part of what this test checks.
        $this->assertInstanceOf(AmqpReceivedStamp::class, $stamp);
        $this->assertSame('queue_a', $stamp->getQueueName());

        // The worker acknowledges the returned envelope — must not fatal.
        $receiver->ack($result[0]);

        // close() flushes the buffered ack — must not raise Error and must not
        // lose the ack silently (the queue map survived the idle timeout).
        $receiver->close();
    }

    public function testAckDoesNotBufferWhenQueueMissingFromMap(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(42);
        $envelope = new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'test_queue', 0)]);

        $this->connection->method('checkHeartbeat')->willReturn(false);

        // Simulate a genuine AMQPException clearing the queue map and bumping
        // the channel generation between get() and ack() (#219/#220/#272) —
        // the delivery tag belongs to the dead channel, so ack() is a no-op.
        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, []);
        $reflection->getProperty('channelGeneration')->setValue($receiver, 1);

        $this->queue->expects($this->never())->method('ack');

        $receiver->ack($envelope);

        // No tracking state must have been written.
        $unackedProperty = $reflection->getProperty('unacked');
        $pendingAcksProperty = $reflection->getProperty('pendingAcks');
        $this->assertSame([], $unackedProperty->getValue($receiver));
        $this->assertSame([], $pendingAcksProperty->getValue($receiver));
    }

    public function testMultiQueueAckDoesNotAckOtherQueuesMessages(): void
    {
        // Reproduces #202: two queues on one shared channel with interleaved
        // delivery tags. Acking queue_b's batch must NOT ack queue_a's
        // in-flight messages.
        //
        // tag 1 -> queue_a (in flight)
        // tag 2 -> queue_b
        // tag 3 -> queue_a (in flight)
        // tag 4 -> queue_b   <- queue_b hits max_unacked_messages, flushes
        //
        // AMQP_MULTIPLE ack(4) would ack tags 1,2,3,4 — losing queue_a's
        // in-flight messages. The fix acks only queue_b's own tags (2, 4).
        //
        // The per-queue flush threshold is max_unacked_messages divided across
        // the queues (#239), so max_unacked_messages=6 gives a threshold of 3
        // per queue: queue_a (2 msgs) stays buffered while queue_b (3 msgs)
        // flushes.
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []], 'max_unacked_messages' => 6];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);

        $this->connection->method('checkHeartbeat')->willReturn(false);

        // Build envelopes with interleaved delivery tags.
        $envA1 = $this->makeEnvelope(1, 'queue_a');
        $envB2 = $this->makeEnvelope(2, 'queue_b');
        $envA3 = $this->makeEnvelope(3, 'queue_a');
        $envB4 = $this->makeEnvelope(4, 'queue_b');
        $envB5 = $this->makeEnvelope(5, 'queue_b');

        // queue_a must NEVER be acked — its messages are still in flight.
        $queueA->expects($this->never())->method('ack');

        // queue_b must be acked with individual tags (NOT AMQP_MULTIPLE).
        $ackCalls = [];
        $queueB
            ->expects($this->exactly(3))
            ->method('ack')
            ->willReturnCallback(function (int $tag, int $flags = \AMQP_NOPARAM) use (&$ackCalls): void {
                $ackCalls[] = ['tag' => $tag, 'flags' => $flags];
            });

        $receiver->ack($envA1); // queue_a: unacked=1 (buffered)
        $receiver->ack($envB2); // queue_b: unacked=1 (buffered)
        $receiver->ack($envA3); // queue_a: unacked=2 (buffered, threshold=3)
        $receiver->ack($envB4); // queue_b: unacked=2 (buffered, threshold=3)
        $receiver->ack($envB5); // queue_b: unacked=3 -> flush! acks tags 2, 4, 5 individually

        // queue_b was acked exactly 3 times, each with an individual tag.
        $this->assertCount(3, $ackCalls);
        $this->assertSame(2, $ackCalls[0]['tag']);
        $this->assertSame(4, $ackCalls[1]['tag']);
        $this->assertSame(5, $ackCalls[2]['tag']);
        // Neither ack uses AMQP_MULTIPLE — that flag would ack cross-queue.
        $this->assertNotContains(\AMQP_MULTIPLE, array_column($ackCalls, 'flags'));
    }

    public function testMultiQueueCloseFlushesAllQueuesIndividually(): void
    {
        // close() must flush buffered acks for every queue, each with
        // individual tags (never AMQP_MULTIPLE) in multi-queue mode (#202).
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []]];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);

        $this->connection->method('checkHeartbeat')->willReturn(false);

        // Buffer one ack per queue (max_unacked_messages default is 100).
        $receiver->ack($this->makeEnvelope(1, 'queue_a'));
        $receiver->ack($this->makeEnvelope(2, 'queue_b'));

        $ackCalls = [];
        $queueA
            ->expects($this->once())
            ->method('ack')
            ->willReturnCallback(function (int $tag, int $flags = \AMQP_NOPARAM) use (&$ackCalls): void {
                $ackCalls[] = ['queue' => 'a', 'tag' => $tag, 'flags' => $flags];
            });
        $queueB
            ->expects($this->once())
            ->method('ack')
            ->willReturnCallback(function (int $tag, int $flags = \AMQP_NOPARAM) use (&$ackCalls): void {
                $ackCalls[] = ['queue' => 'b', 'tag' => $tag, 'flags' => $flags];
            });

        $receiver->close();

        // Each queue acked once, individually (no AMQP_MULTIPLE).
        $this->assertCount(2, $ackCalls);
        $this->assertSame(1, $ackCalls[0]['tag']);
        $this->assertSame(2, $ackCalls[1]['tag']);
        $this->assertNotContains(\AMQP_MULTIPLE, array_column($ackCalls, 'flags'));
    }

    public function testSingleQueueAckStillUsesAmqpMultiple(): void
    {
        // Single-queue mode must keep the AMQP_MULTIPLE optimization — the
        // channel carries only this queue's tags, so batching is safe.
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 2];

        $receiver = $this->createReceiverWithQueue($options);

        $ackCalls = [];
        $this->queue
            ->expects($this->once())
            ->method('ack')
            ->willReturnCallback(function (int $tag, int $flags) use (&$ackCalls): void {
                $ackCalls[] = ['tag' => $tag, 'flags' => $flags];
            });

        $receiver->ack($this->makeEnvelope(1, 'test_queue'));
        $receiver->ack($this->makeEnvelope(2, 'test_queue')); // threshold=2 -> flush

        $this->assertCount(1, $ackCalls);
        $this->assertSame(2, $ackCalls[0]['tag']);
        $this->assertSame(\AMQP_MULTIPLE, $ackCalls[0]['flags']);
    }

    /**
     * Reproduces #220: an envelope delivered on a previous channel generation
     * must never be acked after a reconnect — even when a later get() rebuilt
     * the queue map on the new channel. The stale delivery tag belongs to the
     * dead channel; acking it on the current one is a protocol error
     * (PRECONDITION_FAILED / unknown-delivery-tag) and would crash the worker.
     */
    public function testAckIsNoOpForStaleGenerationEvenWhenQueueMapRebuilt(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 1];

        $receiver = $this->createReceiverWithQueue($options);

        // Simulate a reconnect having bumped the generation from 0 to 1, and a
        // subsequent get() having rebuilt the queue map (so queues[test_queue]
        // exists again on the NEW channel). An envelope stamped with generation
        // 0 carries a delivery tag from the dead channel.
        $reflection = new \ReflectionClass(Receiver::class);
        $reflection->getProperty('channelGeneration')->setValue($receiver, 1);

        $envelope = $this->makeEnvelope(123, 'test_queue', 0);

        // No ack must be sent — the tag is from the old channel.
        $this->queue->expects($this->never())->method('ack');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $receiver->ack($envelope);
    }

    /**
     * The symmetric case for reject(): a stale-generation envelope must be a
     * no-op even when the queue map is populated on the new channel (#220).
     */
    public function testRejectIsNoOpForStaleGenerationEvenWhenQueueMapRebuilt(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $reflection = new \ReflectionClass(Receiver::class);
        $reflection->getProperty('channelGeneration')->setValue($receiver, 1);

        $envelope = $this->makeEnvelope(456, 'test_queue', 0);

        $this->queue->expects($this->never())->method('reject');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $receiver->reject($envelope);
    }

    /**
     * ack() must not bump the channel generation on heartbeat staleness: only a
     * real reconnect (heartbeat check in get(), or a genuine failure) does, so
     * an envelope from the current channel stays ackable (#235/#220).
     */
    public function testAckDoesNotBumpGenerationOnStaleHeartbeat(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 1];

        $receiver = $this->createReceiverWithQueue($options);

        $this->connection->method('checkHeartbeat')->willReturn(true);
        $this->connection->expects($this->never())->method('reconnect');
        $this->queue->expects($this->once())->method('ack');

        $receiver->ack($this->makeEnvelope(7, 'test_queue', 0));

        $reflection = new \ReflectionClass(Receiver::class);
        $this->assertSame(0, $reflection->getProperty('channelGeneration')->getValue($receiver));
    }

    /**
     * Retrying the ack flush must not re-run the non-idempotent bookkeeping: the
     * delivery tag is buffered once and the counters are not inflated across
     * attempts (#277).
     */
    public function testAckFlushRetryDoesNotInflateBookkeeping(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 1];

        $retry = $this->createMock(\CrazyGoat\TheConsoomer\ConnectionRetryInterface::class);
        $retry->method('withRetry')->willReturnCallback(function (\Closure $operation): mixed {
            $attempts = 0;
            while (true) {
                try {
                    $operation();

                    return null;
                } catch (\AMQPException $exception) {
                    if (++$attempts >= 3) {
                        throw $exception;
                    }
                }
            }
        });

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup, $retry);

        $reflection = new \ReflectionClass(Receiver::class);
        $reflection->getProperty('queues')->setValue($receiver, ['test_queue' => $this->queue]);

        $this->connection->method('checkHeartbeat')->willReturn(false);

        // The flush fails twice, then succeeds, all for the same delivery tag.
        $ackCalls = 0;
        $ackedTags = [];
        $this->queue
            ->method('ack')
            ->willReturnCallback(function (int $tag, int $flags = \AMQP_NOPARAM) use (&$ackCalls, &$ackedTags): void {
                ++$ackCalls;
                $ackedTags[] = $tag;
                if ($ackCalls <= 2) {
                    throw new \AMQPChannelException('channel temporarily closed');
                }
            });

        $receiver->ack($this->makeEnvelope(42, 'test_queue'));

        // The tag was buffered exactly once and the buffer is empty afterwards.
        // The reflected maps are mixed, and `?? 0` / `?? []` made each assertion
        // compare against its own fallback: had the receiver kept no entry for this
        // queue at all, both would still have passed. Assert the entries exist.
        $unacked = $reflection->getProperty('unacked')->getValue($receiver);
        $pendingAcks = $reflection->getProperty('pendingAcks')->getValue($receiver);
        self::assertIsArray($unacked);
        self::assertIsArray($pendingAcks);
        self::assertArrayHasKey('test_queue', $unacked, 'the flushed queue must keep an unacked entry');
        self::assertArrayHasKey('test_queue', $pendingAcks, 'the flushed queue must keep a pending-acks entry');

        $this->assertSame(0, $unacked['test_queue']);
        $this->assertSame([], $pendingAcks['test_queue']);

        // Every attempt used the same single tag — no duplication/inflation.
        $this->assertSame([42, 42, 42], $ackedTags);
    }

    /**
     * get() marks the start of the consume cycle as activity, so a long consume
     * loop is not counted against the staleness window (#235).
     */
    public function testGetRefreshesActivityAtStartOfCycle(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue->method('consume')->willThrowException(new \AMQPQueueException('idle'));
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        // At least one bump for the start of the cycle, one for the end.
        $this->connection->expects($this->atLeastOnce())->method('updateActivity');

        iterator_to_array($receiver->get());
    }

    /**
     * A genuine AMQPException in get() tears down the channel and must bump the
     * generation, so in-flight envelopes carried out of that get() (partial
     * batch) cannot be acked on the next channel (#220).
     */
    public function testAmqpExceptionInGetBumpsGeneration(): void
    {
        $options = ['queue' => 'test_queue', 'batch_size' => 5];

        $this->serializer->method('decode')->willReturn(new Envelope(new \stdClass()));

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['test_queue' => $this->queue]);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $amqpEnvelope = new \AMQPEnvelope();
                    $refl = new \ReflectionClass(\AMQPEnvelope::class);
                    $refl->getProperty('body')->setValue($amqpEnvelope, '{"data":"test"}');
                    $callback($amqpEnvelope);
                }
                throw new \AMQPException('Channel lost');
            });
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('clearChannelCache');

        $result = $receiver->get();
        $this->assertCount(1, $result);

        // Generation bumped to 1 — the delivered envelope is stamped 0 and must
        // be a no-op to ack on the next channel.
        $this->assertSame(1, $reflection->getProperty('channelGeneration')->getValue($receiver));

        $stamp = $result[0]->last(AmqpReceivedStamp::class);
        // last() returns null when the envelope carries no such stamp; that the stamp is
        // really there is part of what this test checks.
        $this->assertInstanceOf(AmqpReceivedStamp::class, $stamp);
        $this->assertSame(0, $stamp->getChannelGeneration());

        // Rebuild the queue map (as a later get() would) and confirm the stale
        // envelope is still a no-op.
        $queuesProperty->setValue($receiver, ['test_queue' => $this->queue]);
        $this->queue->expects($this->never())->method('ack');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $receiver->ack($result[0]);
    }

    /**
     * Fresh-generation envelopes on the current channel are acked normally —
     * the generation guard must not suppress legitimate acks (#220).
     */
    public function testAckSucceedsForCurrentGeneration(): void
    {
        $options = ['queue' => 'test_queue', 'max_unacked_messages' => 1];

        $receiver = $this->createReceiverWithQueue($options);

        $reflection = new \ReflectionClass(Receiver::class);
        $reflection->getProperty('channelGeneration')->setValue($receiver, 2);

        $this->queue->expects($this->once())->method('ack')->with(9, AMQP_MULTIPLE);
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $receiver->ack($this->makeEnvelope(9, 'test_queue', 2));
    }

    /**
     * The consume callback must stamp every delivered envelope with the current
     * channel generation, so ack/reject can detect staleness after a reconnect.
     */
    public function testGetStampsEnvelopesWithCurrentGeneration(): void
    {
        $options = ['queue' => 'test_queue'];

        $this->serializer->method('decode')->willReturn(new Envelope(new \stdClass()));

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['test_queue' => $this->queue]);
        // Pretend one reconnect already happened.
        $reflection->getProperty('channelGeneration')->setValue($receiver, 3);

        $this->queue
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $amqpEnvelope = new \AMQPEnvelope();
                    $refl = new \ReflectionClass(\AMQPEnvelope::class);
                    $refl->getProperty('body')->setValue($amqpEnvelope, '{"data":"test"}');
                    $callback($amqpEnvelope);
                }
            });
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $result = $receiver->get();

        $this->assertCount(1, $result);
        $stamp = $result[0]->last(AmqpReceivedStamp::class);
        // last() returns null when the envelope carries no such stamp; that the stamp is
        // really there is part of what this test checks.
        $this->assertInstanceOf(AmqpReceivedStamp::class, $stamp);
        $this->assertSame(3, $stamp->getChannelGeneration());
    }

    public function testMultiQueueGetDistributesFairly(): void
    {
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []], 'batch_size' => 4];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);

        // Serializer returns a fresh envelope regardless of body.
        $this->serializer->method('decode')->willReturn(new Envelope(new \stdClass()));

        // Simulate the broker delivering messages one at a time, stopping once
        // the callback returns false for that queue.
        $makeFeed = (fn(int $count): \Closure => function (?callable $callback, int $flags, ?string $consumerTag) use ($count): void {
            if ($flags !== AMQP_JUST_CONSUME || $callback === null) {
                return;
            }
            for ($i = 0; $i < $count; $i++) {
                $amqpEnvelope = new \AMQPEnvelope();
                $refl = new \ReflectionClass(\AMQPEnvelope::class);
                $refl->getProperty('body')->setValue($amqpEnvelope, '{"n":' . $i . '}');
                if (!$callback($amqpEnvelope)) {
                    break;
                }
            }
        });

        $queueA
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback($makeFeed(10));
        $queueA->method('getConsumerTag')->willReturn('tag_a');

        $queueB
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback($makeFeed(10));
        $queueB->method('getConsumerTag')->willReturn('tag_b');

        $this->connection->method('checkHeartbeat')->willReturn(false);

        $result = $receiver->get();

        // Total batch never exceeds batch_size.
        $this->assertCount(4, $result);

        // Fair distribution across the two queues, not all from the first.
        $byQueue = [];
        foreach ($result as $envelope) {
            $stamp = $envelope->last(AmqpReceivedStamp::class);
            $this->assertInstanceOf(AmqpReceivedStamp::class, $stamp);
            $byQueue[$stamp->getQueueName()] = ($byQueue[$stamp->getQueueName()] ?? 0) + 1;
        }
        $this->assertSame(['queue_a' => 2, 'queue_b' => 2], $byQueue);
    }

    public function testMultiQueueGetNeverExceedsBatchSizeWithManyQueues(): void
    {
        // batch_size = 2 over 3 queues: per-queue budget is 1 each, so the
        // returned batch must stop at the global budget (2) and the first two
        // queues alone must not overshoot to 2 + (N - 1) = 4 (#204).
        $options = ['queues' => ['queue_a' => [], 'queue_b' => [], 'queue_c' => []], 'batch_size' => 2];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);
        $queueC = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $queuesProperty = $reflection->getProperty('queues');
        $queuesProperty->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB, 'queue_c' => $queueC]);

        $this->serializer->method('decode')->willReturn(new Envelope(new \stdClass()));

        $makeFeed = (fn(int $count): \Closure => function (?callable $callback, int $flags, ?string $consumerTag) use ($count): void {
            if ($flags !== AMQP_JUST_CONSUME || $callback === null) {
                return;
            }
            for ($i = 0; $i < $count; $i++) {
                $amqpEnvelope = new \AMQPEnvelope();
                $refl = new \ReflectionClass(\AMQPEnvelope::class);
                $refl->getProperty('body')->setValue($amqpEnvelope, '{"n":' . $i . '}');
                if (!$callback($amqpEnvelope)) {
                    break;
                }
            }
        });

        // Both leading queues have more messages than their per-queue share.
        $queueA->expects($this->once())->method('consume')->willReturnCallback($makeFeed(5));
        $queueA->method('getConsumerTag')->willReturn('tag_a');
        $queueB->expects($this->once())->method('consume')->willReturnCallback($makeFeed(5));
        $queueB->method('getConsumerTag')->willReturn('tag_b');

        // Once the global budget (2) is spent, queue_c must not be entered.
        $queueC->expects($this->never())->method('consume');
        $queueC->method('getConsumerTag')->willReturn('tag_c');

        $this->connection->method('checkHeartbeat')->willReturn(false);

        $result = $receiver->get();

        $this->assertCount(2, $result);
    }

    /**
     * A delivery received during one queue's consume loop but owned by another
     * queue's consumer must be attributed to the owning queue, not the loop
     * queue (#309).
     */
    public function testDeliveryIsAttributedToOwningQueueFromConsumerTag(): void
    {
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []]];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $reflection->getProperty('queues')->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);
        $reflection->getProperty('tagToQueue')->setValue($receiver, ['tag_a' => 'queue_a', 'tag_b' => 'queue_b']);

        $message = $this->createMock(\AMQPEnvelope::class);
        $message->method('getBody')->willReturn('good');
        $message->method('getHeaders')->willReturn([]);
        $message->method('getConsumerTag')->willReturn('tag_b');
        $message->method('getDeliveryTag')->willReturn(7);

        $this->serializer->method('decode')->willReturn(new Envelope(new \stdClass()));

        // queue_a's loop receives a delivery that belongs to queue_b's consumer.
        $queueA
            ->expects($this->once())
            ->method('consume')
            ->willReturnCallback(function (?callable $callback, int $flags, ?string $consumerTag) use ($message): void {
                if ($flags === AMQP_JUST_CONSUME && $callback !== null) {
                    $callback($message);
                }
            });
        $queueA->method('getConsumerTag')->willReturn('tag_a');
        $queueB->method('getConsumerTag')->willReturn('tag_b');

        $this->connection->method('checkHeartbeat')->willReturn(false);

        $messages = iterator_to_array($receiver->get());

        $this->assertCount(1, $messages);
        $this->assertSame('queue_b', $messages[0]->last(AmqpReceivedStamp::class)?->getQueueName());
    }

    /**
     * Only the first queue waits the configured read_timeout; every later queue
     * is probed with a short timeout and the original is restored (#309).
     */
    public function testNonFirstQueueIsProbedWithShortReadTimeout(): void
    {
        $options = ['queues' => ['queue_a' => [], 'queue_b' => []]];

        $queueA = $this->createMock(\AMQPQueue::class);
        $queueB = $this->createMock(\AMQPQueue::class);

        $receiver = new Receiver($this->factory, $this->connection, $this->serializer, $options, $this->setup);

        $reflection = new \ReflectionClass(Receiver::class);
        $reflection->getProperty('queues')->setValue($receiver, ['queue_a' => $queueA, 'queue_b' => $queueB]);
        $reflection->getProperty('tagToQueue')->setValue($receiver, ['tag_a' => 'queue_a', 'tag_b' => 'queue_b']);

        $queueA->method('consume')->willThrowException(new \AMQPQueueException('idle'));
        $queueA->method('getConsumerTag')->willReturn('tag_a');
        $queueB->method('consume')->willThrowException(new \AMQPQueueException('idle'));
        $queueB->method('getConsumerTag')->willReturn('tag_b');

        $amqpConnection = $this->createMock(\AMQPConnection::class);
        $amqpConnection->method('getReadTimeout')->willReturn(0.25);

        $appliedTimeouts = [];
        $amqpConnection
            ->expects($this->exactly(2))
            ->method('setReadTimeout')
            ->willReturnCallback(function (float $timeout) use (&$appliedTimeouts): void {
                $appliedTimeouts[] = $timeout;
            });

        $this->connection->method('getConnection')->willReturn($amqpConnection);
        $this->connection->method('checkHeartbeat')->willReturn(false);

        $receiver->get();

        // queue_a (first) keeps the configured timeout; queue_b is shrunk and
        // then restored to the original.
        $this->assertSame([0.01, 0.25], $appliedTimeouts);
    }

    /**
     * By default a reconnect must not reset the setup flag: durable topology
     * survives a disconnect, so re-declaring it is wasted work (#308).
     */
    public function testReconnectDoesNotResetSetupByDefault(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $channel = $this->createMock(\AMQPChannel::class);
        $this->connection->method('getChannel')->willReturn($channel);
        $this->factory->method('createQueue')->willReturn($this->queue);
        $this->queue->method('getConsumerTag')->willReturn('test_tag');

        // get() is where a stale heartbeat still reconnects (#235).
        $this->connection->method('checkHeartbeat')->willReturn(true);
        $this->connection->expects($this->once())->method('reconnect');
        $this->setup->expects($this->never())->method('resetSetup');

        iterator_to_array($receiver->get());
    }

    /**
     * A genuine channel failure during get() tears the channel down and the
     * next get() reconnects lazily; when redeclare_on_reconnect is enabled the
     * setup flag must be reset then too, not only on a heartbeat-stale
     * reconnect (#308).
     */
    public function testGenuineFailureResetsSetupWhenRedeclareOnReconnectEnabled(): void
    {
        $options = ['queue' => 'test_queue', 'redeclare_on_reconnect' => true];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue->method('consume')->willThrowException(new \AMQPException('Connection lost'));
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('clearChannelCache');

        $this->setup->expects($this->once())->method('resetSetup');

        $receiver->get();
    }

    /**
     * By default a genuine channel failure does not reset the setup flag (#308).
     */
    public function testGenuineFailureDoesNotResetSetupByDefault(): void
    {
        $options = ['queue' => 'test_queue'];

        $receiver = $this->createReceiverWithQueue($options);

        $this->queue->method('consume')->willThrowException(new \AMQPException('Connection lost'));
        $this->queue->method('getConsumerTag')->willReturn('test_tag');
        $this->connection->method('checkHeartbeat')->willReturn(false);
        $this->connection->method('clearChannelCache');

        $this->setup->expects($this->never())->method('resetSetup');

        $receiver->get();
    }

    /**
     * Helper: build an Envelope with an AmqpReceivedStamp carrying the given
     * delivery tag and queue name (and optional channel generation).
     */
    private function makeEnvelope(int $deliveryTag, string $queueName, int $channelGeneration = 0): Envelope
    {
        $amqpEnvelope = $this->createMock(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn($deliveryTag);

        return new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, $queueName, $channelGeneration)]);
    }
}
