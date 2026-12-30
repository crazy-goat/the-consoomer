<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\E2E;

/**
 * Regression tests for #453: E2E tearDown() cleanup must not turn an early
 * setUp() failure into an uninitialized-$channel error, and must still remove
 * topology on the normal path.
 */
final class SetUpFailureTearDownTest extends TestCase
{
    private const QUEUE_NAME = 'test_teardown_cleanup_queue';
    private const EXCHANGE_NAME = 'test_teardown_cleanup_exchange';

    public function testEarlySetUpFailureIsNotHiddenByTearDownCleanup(): void
    {
        $harness = new class ('testEarlySetUpFailureIsNotHiddenByTearDownCleanup') extends TestCase {
            protected function getDsnParams(): array
            {
                $params = parent::getDsnParams();
                $params['port'] = 1;

                return $params;
            }

            protected function tearDown(): void
            {
                $this->purgeQueue('test_teardown_cleanup_queue');
                $this->deleteQueue('test_teardown_cleanup_queue');
                $this->deleteExchange('test_teardown_cleanup_exchange');
                parent::tearDown();
            }

            public function runSetUpAndTearDown(): void
            {
                try {
                    $this->setUp();
                } finally {
                    $this->tearDown();
                }
            }
        };

        try {
            $harness->runSetUpAndTearDown();
            $this->fail('Expected the AMQP connection failure from setUp()');
        } catch (\AMQPConnectionException $e) {
            $this->assertStringNotContainsString(
                'must not be accessed before initialization',
                $e->getMessage(),
            );
        }
    }

    public function testCleanupHelpersRemoveQueueAndExchangeOnNormalPath(): void
    {
        $this->declareExchange(self::EXCHANGE_NAME);
        $this->declareQueue(self::QUEUE_NAME);
        $this->bindQueue(self::QUEUE_NAME, self::EXCHANGE_NAME);

        $this->purgeQueue(self::QUEUE_NAME);
        $this->deleteQueue(self::QUEUE_NAME);
        $this->deleteExchange(self::EXCHANGE_NAME);

        $this->assertFalse($this->passiveDeclareSucceeds(static function (\AMQPChannel $channel): void {
            $queue = new \AMQPQueue($channel);
            $queue->setName('test_teardown_cleanup_queue');
            $queue->setFlags(\AMQP_PASSIVE);
            $queue->declareQueue();
        }));

        $this->assertFalse($this->passiveDeclareSucceeds(static function (\AMQPChannel $channel): void {
            $exchange = new \AMQPExchange($channel);
            $exchange->setName('test_teardown_cleanup_exchange');
            $exchange->setFlags(\AMQP_PASSIVE);
            $exchange->declareExchange();
        }));
    }

    private function passiveDeclareSucceeds(callable $declare): bool
    {
        $params = $this->getDsnParams();
        $connection = new \AMQPConnection();
        $connection->setHost($params['host']);
        $connection->setPort($params['port']);
        $connection->setLogin($params['user']);
        $connection->setPassword($params['password']);
        $connection->setVhost($params['vhost']);
        $connection->connect();

        try {
            $declare(new \AMQPChannel($connection));

            return true;
        } catch (\AMQPException) {
            return false;
        } finally {
            if ($connection->isConnected()) {
                $connection->disconnect();
            }
        }
    }
}
