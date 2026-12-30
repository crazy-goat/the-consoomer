<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\E2E;

use CrazyGoat\TheConsoomer\AmqpStamp;
use CrazyGoat\TheConsoomer\AmqpTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

class PublisherConfirmTest extends TestCase
{
    private const QUEUE_NAME = 'test_pub_confirm_queue';
    private const EXCHANGE_NAME = 'test_pub_confirm_exchange';

    protected function setUp(): void
    {
        parent::setUp();

        $this->declareExchange(self::EXCHANGE_NAME);
        $this->declareQueue(self::QUEUE_NAME);
        $this->bindQueue(self::QUEUE_NAME, self::EXCHANGE_NAME);
    }

    protected function tearDown(): void
    {
        $this->deleteQueue(self::QUEUE_NAME);
        $this->deleteExchange(self::EXCHANGE_NAME);

        parent::tearDown();
    }

    public function testPublishWithConfirmsDeliversMessage(): void
    {
        $dsn = $this->buildDsn(self::EXCHANGE_NAME, self::QUEUE_NAME, [
            'confirm_timeout' => 5,
            'timeout' => 0.1,
            'auto_setup' => false,
        ]);

        $serializer = new PhpSerializer();
        $transport = AmqpTransportFactory::create($dsn, [], $serializer);

        $testMessage = new \stdClass();
        $testMessage->content = 'Confirmed message';
        $envelope = new Envelope($testMessage);

        $transport->send($envelope);

        $messages = $transport->get();
        $messages = iterator_to_array($messages);

        $this->assertCount(1, $messages);

        /** @var Envelope $receivedEnvelope */
        $receivedEnvelope = $messages[0];
        $this->assertSame('Confirmed message', $this->messageContent($receivedEnvelope));
        $transport->ack($receivedEnvelope);
    }

    public function testPublishWithConfirmsAndRetryDeliversMessage(): void
    {
        $dsn = $this->buildDsn(self::EXCHANGE_NAME, self::QUEUE_NAME, [
            'confirm_timeout' => 5,
            'retry' => true,
            'timeout' => 0.1,
            'auto_setup' => false,
        ]);

        $serializer = new PhpSerializer();
        $transport = AmqpTransportFactory::create($dsn, [], $serializer);

        $testMessage = new \stdClass();
        $testMessage->content = 'Confirmed with retry';
        $envelope = new Envelope($testMessage);

        $transport->send($envelope);

        $messages = $transport->get();
        $messages = iterator_to_array($messages);

        $this->assertCount(1, $messages);

        /** @var Envelope $receivedEnvelope */
        $receivedEnvelope = $messages[0];
        $this->assertSame('Confirmed with retry', $this->messageContent($receivedEnvelope));
        $transport->ack($receivedEnvelope);
    }

    /**
     * With publisher_confirms enabled and confirm_timeout=0 (wait
     * indefinitely), the confirm callback must stop waitForConfirm() as soon
     * as the ack frame arrives (#429, #244).
     */
    public function testPublishWithConfirmsAndIndefiniteWaitDeliversMessage(): void
    {
        $dsn = $this->buildDsn(self::EXCHANGE_NAME, self::QUEUE_NAME, [
            'publisher_confirms' => true,
            'confirm_timeout' => 0,
            'timeout' => 0.1,
            'auto_setup' => false,
        ]);

        $serializer = new PhpSerializer();
        $transport = AmqpTransportFactory::create($dsn, [], $serializer);

        $testMessage = new \stdClass();
        $testMessage->content = 'Indefinite confirmed message';
        $transport->send(new Envelope($testMessage));

        $messages = iterator_to_array($transport->get());
        $this->assertCount(1, $messages);

        /** @var Envelope $receivedEnvelope */
        $receivedEnvelope = $messages[0];
        $this->assertSame('Indefinite confirmed message', $this->messageContent($receivedEnvelope));
        $transport->ack($receivedEnvelope);
    }

    public function testPublishWithoutConfirmsStillWorks(): void
    {
        $dsn = $this->buildDsn(self::EXCHANGE_NAME, self::QUEUE_NAME, [
            'timeout' => 0.1,
        ]);

        $serializer = new PhpSerializer();
        $transport = AmqpTransportFactory::create($dsn, [], $serializer);

        $testMessage = new \stdClass();
        $testMessage->content = 'No confirm message';
        $envelope = new Envelope($testMessage);

        $transport->send($envelope);

        $messages = $transport->get();
        $messages = iterator_to_array($messages);

        $this->assertCount(1, $messages);

        /** @var Envelope $receivedEnvelope */
        $receivedEnvelope = $messages[0];
        $this->assertSame('No confirm message', $this->messageContent($receivedEnvelope));
        $transport->ack($receivedEnvelope);
    }

    /**
     * confirm.select is a per-channel setting; it must be sent only once per
     * channel, not on every publish (#307). This E2E test publishes a batch of
     * messages with confirms enabled on one transport (one channel) and
     * asserts every message is delivered — proving the single confirmSelect
     * is sufficient for the whole batch.
     */
    /**
     * #457: an unroutable mandatory publish triggers basic.return before
     * basic.ack. ext-amqp must not emit an unhandled basic.return notice, the
     * return must be reported explicitly, and the following publish must still
     * get its confirm.
     */
    public function testMandatoryUnroutablePublishReportsReturnAndKeepsConfirmWaiting(): void
    {
        $dsn = $this->buildDsn(self::EXCHANGE_NAME, self::QUEUE_NAME, [
            'confirm_timeout' => 5,
            'timeout' => 0.1,
            'auto_setup' => false,
        ]);

        $transport = AmqpTransportFactory::create($dsn, [], new PhpSerializer());

        $errors = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = ['errno' => $errno, 'message' => $errstr];

            return true;
        });

        try {
            $unroutable = new \stdClass();
            $unroutable->content = 'Unroutable mandatory message';
            $envelope = new Envelope(
                $unroutable,
                [new AmqpStamp('no.such.route.457', \AMQP_MANDATORY)],
            );
            $this->assertSame($envelope, $transport->send($envelope));

            // The ack that follows basic.return must have been consumed, so the
            // next publish gets its own confirm and is delivered normally.
            $routable = new \stdClass();
            $routable->content = 'Routable after return';
            $transport->send(new Envelope($routable, [new AmqpStamp('')]));
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $errors);
        $this->assertSame(E_USER_WARNING, $errors[0]['errno']);
        $this->assertStringContainsString('312 NO_ROUTE', $errors[0]['message']);
        $this->assertStringContainsString(self::EXCHANGE_NAME, $errors[0]['message']);
        $this->assertStringContainsString('no.such.route.457', $errors[0]['message']);

        $messages = iterator_to_array($transport->get());
        $this->assertCount(1, $messages);

        /** @var Envelope $receivedEnvelope */
        $receivedEnvelope = $messages[0];
        $this->assertSame('Routable after return', $this->messageContent($receivedEnvelope));
        $transport->ack($receivedEnvelope);
    }

    /**
     * When a PSR-3 logger is passed to AmqpTransportFactory::create(), the
     * returned message is logged as a warning instead of emitting E_USER_WARNING
     * (#457).
     */
    public function testMandatoryUnroutablePublishLogsReturnWhenLoggerIsWired(): void
    {
        $dsn = $this->buildDsn(self::EXCHANGE_NAME, self::QUEUE_NAME, [
            'confirm_timeout' => 5,
            'timeout' => 0.1,
            'auto_setup' => false,
        ]);

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            self::stringContains('312 NO_ROUTE'),
            self::callback(static fn(array $context): bool =>
                ($context['routing_key'] ?? null) === 'no.such.route.457'),
        );

        $transport = AmqpTransportFactory::create($dsn, [], new PhpSerializer(), null, $logger);

        $message = new \stdClass();
        $message->content = 'Logged return';
        $transport->send(new Envelope($message, [new AmqpStamp('no.such.route.457', \AMQP_MANDATORY)]));
    }

    public function testPublishBatchWithConfirmsDeliversAllMessages(): void
    {
        $dsn = $this->buildDsn(self::EXCHANGE_NAME, self::QUEUE_NAME, [
            'confirm_timeout' => 5,
            'timeout' => 0.1,
            'auto_setup' => false,
        ]);

        $serializer = new PhpSerializer();
        $transport = AmqpTransportFactory::create($dsn, [], $serializer);

        $count = 100;
        $sent = [];
        for ($i = 0; $i < $count; ++$i) {
            $msg = new \stdClass();
            $msg->content = 'batch-' . $i;
            $envelope = new Envelope($msg);
            $transport->send($envelope);
            $sent[] = 'batch-' . $i;
        }

        $received = [];
        $deadline = microtime(true) + 10;
        while (count($received) < $count && microtime(true) < $deadline) {
            foreach ($transport->get() as $envelope) {
                $received[] = $this->messageContent($envelope);
                $transport->ack($envelope);
            }
        }

        $this->assertCount($count, $received);
        $this->assertSame($sent, $received);
    }
}
