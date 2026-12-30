<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer;

use CrazyGoat\TheConsoomer\Exception\CircuitBreakerOpenException;
use CrazyGoat\TheConsoomer\Exception\RetryExhaustedException;
use CrazyGoat\TheConsoomer\Exception\UnexpectedOperationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * AMQP message sender for Symfony Messenger.
 *
 * Handles publishing messages to AMQP exchange with support for
 * publisher confirms, retry logic and connection recovery.
 */
final class Sender implements SenderInterface
{
    /**
     * AMQP entity names and shortstr values (including routing keys) are
     * limited to 255 bytes by the protocol.
     */
    private const MAX_AMQP_NAME_BYTES = 255;
    /**
     * Characters allowed in a routing key that is templated into a delay queue
     * name (#289). Routing keys are frequently derived from message content or
     * tenant IDs, so an unrestricted key would let a publisher shape the AMQP
     * entity name (queue name, dead-letter routing key) far beyond its
     * intended meaning. Anchored with `\z` (not `$`, which also matches before
     * a trailing newline) so a control byte cannot slip through.
     */
    private const SAFE_ROUTING_KEY_PATTERN = '/^[A-Za-z0-9._-]*\z/';
    /**
     * Default upper bound on the number of delay queues (and per-queue
     * bindings) remembered in-process.
     *
     * The delay-queue cache is only a local optimisation: re-declaring a queue
     * and re-binding a routing key are idempotent on the broker. A bounded cache
     * therefore never changes behaviour, it only avoids repeating round-trips
     * for the queues that are actually reused. Without a bound a worker that
     * publishes many distinct `(delay, routing key)` pairs leaks memory for the
     * whole process lifetime (#211).
     */
    private const DEFAULT_MAX_TRACKED_DELAY_QUEUES = 1000;
    private ?\AMQPExchange $exchange = null;
    private ?\AMQPExchange $delayExchange = null;
    private readonly float $confirmTimeout;
    /**
     * Whether publisher confirms are enabled.
     *
     * Decoupled from {@see $confirmTimeout} (#244): the timeout is a duration
     * (0 = wait indefinitely, matching ext-amqp's `waitForConfirm(0)`), not a
     * feature flag. When `publisher_confirms` is absent this defaults to true
     * iff a positive `confirm_timeout` is configured, preserving the behaviour
     * before the flag existed; set it explicitly to override either way.
     */
    private readonly bool $publisherConfirms;
    /**
     * Whether the durable topology is re-declared after a reconnect.
     *
     * Durable exchanges/queues survive client disconnects by definition, so
     * re-declaring on every reconnect (including wall-clock idle reconnects,
     * #235) is wasted work; it is only needed when an operator may have
     * deleted the topology while the worker was connected. Default: false.
     */
    private readonly bool $redeclareOnReconnect;
    /**
     * Channel already placed in confirm mode via confirmSelect().
     * confirm.select is a per-channel setting that persists for the channel
     * lifetime, so it must be sent only once per channel — not on every
     * publish (#307). Reset to null whenever the channel is lost (reconnect).
     */
    private ?\AMQPChannel $confirmedChannel = null;
    /**
     * Broker confirm results recorded by the AMQPChannel::setConfirmCallback()
     * registered in confirmChannel(), keyed by delivery tag (#429).
     *
     * A basic.ack records true, a basic.nack records false. waitForConfirm()
     * consumes the oldest tag after each publish; resetConnectionState()
     * discards results from the lost channel on reconnect.
     *
     * @var array<int, array{ack: bool, requeue: bool}>
     */
    private array $confirmResults = [];
    /**
     * basic.return frames recorded by the AMQPChannel::setReturnCallback()
     * registered in confirmChannel() (#457).
     *
     * A mandatory publish with no route triggers basic.return before the
     * broker's basic.ack. The callback records the frame and returns true so
     * waitForConfirm() continues to the confirm; reportReturnedMessages()
     * emits one explicit signal per frame after the wait. Reset when the
     * channel changes.
     *
     * @var list<array{reply_code: int, reply_text: string, exchange: string, routing_key: string, body_size: int}>
     */
    private array $returnedMessages = [];
    /** @var array<string, true> */
    private array $delayQueuesCreated = [];
    /**
     * Delay-exchange bindings already created, keyed by queue name then routing
     * key. The delay queue's dead-letter routing key is no longer fixed at
     * creation (#276): the queue is bound for the message's own routing key and
     * the delayed message keeps that key, so a custom `queue_name_pattern`
     * without `{queue}` cannot rewrite the routing of later messages.
     *
     * @var array<string, array<string, true>>
     */
    private array $delayQueueBindings = [];
    private readonly string $delayExchangeName;
    private readonly string $delayQueueNamePattern;
    /**
     * Upper bound on the number of delay queue entries kept in
     * {@see $delayQueuesCreated} and {@see $delayQueueBindings} (#211).
     */
    private readonly int $maxTrackedDelayQueues;

    /**
     * @param array{
     *     exchange?: string,
     *     default_publish_routing_key?: string,
     *     auto_setup?: bool|int,
     *     redeclare_on_reconnect?: bool|int,
     *     retry?: bool|int,
     *     publisher_confirms?: bool|string|int,
     *     confirm_timeout?: float|int,
     *     delay?: array{
     *         exchange_name?: string,
     *         queue_name_pattern?: string,
     *         max_tracked_queues?: int,
     *     },
     *     routing_key?: string,
     * } $options `routing_key` belongs to the transport (Receiver consumes it)
     *     and reaches this constructor through the merged option array, where it
     *     is deliberately ignored - {@see getRoutingKeyForMessage()} uses the
     *     stamp and `default_publish_routing_key` only.
     */
    public function __construct(
        private readonly AmqpFactoryInterface $factory,
        private readonly ConnectionInterface $connection,
        private readonly SerializerInterface $serializer,
        private readonly array $options,
        private readonly InfrastructureSetupInterface $setup,
        private readonly ?ConnectionRetryInterface $retry = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $confirmTimeout = $this->options['confirm_timeout'] ?? 0.0;
        if ($confirmTimeout < 0) {
            throw new \InvalidArgumentException('confirm_timeout must be a non-negative value');
        }
        $this->confirmTimeout = (float) $confirmTimeout;
        $this->publisherConfirms = $this->resolvePublisherConfirms();
        $this->redeclareOnReconnect = (bool) ($this->options['redeclare_on_reconnect'] ?? false);

        $this->delayExchangeName = $this->options['delay']['exchange_name']
            ?? ($this->options['exchange'] ?? '') . '_delay';
        $this->delayQueueNamePattern = $this->options['delay']['queue_name_pattern']
            ?? 'delay_{delay}_{queue}';
        $this->maxTrackedDelayQueues = max(
            1,
            (int) ($this->options['delay']['max_tracked_queues'] ?? self::DEFAULT_MAX_TRACKED_DELAY_QUEUES),
        );
    }

    /**
     * Resolves whether publisher confirms are enabled (#244).
     *
     * An explicit `publisher_confirms` wins; otherwise a positive
     * `confirm_timeout` enables confirms (backwards compatibility with the
     * pre-#244 overloaded semantics), and an absent/0 timeout leaves them off.
     */
    private function resolvePublisherConfirms(): bool
    {
        $explicit = $this->options['publisher_confirms'] ?? null;

        if ($explicit === null) {
            return $this->confirmTimeout > 0.0;
        }

        $resolved = filter_var($explicit, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE);
        if (!is_bool($resolved)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "publisher_confirms" must be a boolean, got "%s".',
                get_debug_type($explicit),
            ));
        }

        return $resolved;
    }

    /**
     * Initializes AMQP exchange connection.
     * Idempotent - safe to call multiple times.
     *
     * Returns the exchange so callers publish through a value that is known to
     * be non-null instead of re-reading the nullable property.
     */
    private function connect(): \AMQPExchange
    {
        if ($this->exchange instanceof \AMQPExchange) {
            return $this->exchange;
        }

        $this->exchange = $this->factory->createExchange($this->connection->getChannel());
        $this->exchange->setName($this->options['exchange'] ?? '');

        return $this->exchange;
    }

    /**
     * Clears all state tied to the lost channel after a reconnect (#459).
     *
     * Both reconnect paths in send() call this helper so that any new
     * per-channel state is reset in one place. The confirm/return buffers
     * are also cleared here: confirmChannel() clears them when it sees a new
     * channel, but clearing them at reconnect keeps the reset complete even
     * before the next publish or when publisher confirms are disabled.
     */
    private function resetConnectionState(): void
    {
        $this->exchange = null;
        $this->delayExchange = null;
        $this->delayQueuesCreated = [];
        $this->delayQueueBindings = [];
        $this->confirmedChannel = null;
        $this->confirmResults = [];
        $this->returnedMessages = [];
    }

    /**
     * Checks connection heartbeat and reconnects if stale.
     *
     * On reconnect the channel is lost, so resetConnectionState() clears the
     * exchange objects, confirm-mode state and delay-queue cache. The setup
     * flag is only reset when the `redeclare_on_reconnect` option is enabled
     * (default false): durable topology survives a disconnect, so
     * re-declaring it on every reconnect is unnecessary work. Enable the
     * option when an operator may delete the topology while the worker is
     * connected (#308, #273).
     */
    private function ensureConnected(): void
    {
        if ($this->connection->checkHeartbeat()) {
            $this->connection->reconnect();
            if ($this->redeclareOnReconnect) {
                $this->setup->resetSetup();
            }
            $this->resetConnectionState();
            $this->connect();
        }
    }

    /**
     * Returns the current channel in publisher-confirm mode.
     *
     * `confirm.select` is a per-channel setting that persists for the channel
     * lifetime, so it is sent only once per channel — not on every publish
     * (#307). On reconnect `resetConnectionState()` resets
     * `$confirmedChannel`, so the next call re-enables confirms on the fresh
     * channel.
     *
     * Alongside confirmSelect(), this registers an AMQPChannel::setConfirmCallback()
     * pair so every basic.ack/basic.nack frame is observed instead of emitting
     * ext-amqp's "Unhandled basic.ack method" notice (#429). Both callbacks
     * return false to end the waitForConfirm() loop after one frame. It also
     * registers setReturnCallback() to observe basic.return frames from
     * unroutable mandatory publishes; that callback returns true so
     * waitForConfirm() continues to the confirm (#457).
     *
     * @return \AMQPChannel|null The channel in confirm mode, or null when
     *                           confirms are disabled (`publisher_confirms` off)
     */
    private function confirmChannel(): ?\AMQPChannel
    {
        if (!$this->publisherConfirms) {
            return null;
        }

        $channel = $this->connection->getChannel();
        if ($this->confirmedChannel !== $channel) {
            $channel->confirmSelect();
            $this->confirmResults = [];
            $this->returnedMessages = [];
            $channel->setConfirmCallback(
                function (int $deliveryTag, bool $multiple): bool {
                    $this->recordConfirm($deliveryTag, $multiple, true, false);

                    return false;
                },
                function (int $deliveryTag, bool $multiple, bool $requeue): bool {
                    $this->recordConfirm($deliveryTag, $multiple, false, $requeue);

                    return false;
                },
            );
            // #457: without a return callback ext-amqp emits "Unhandled
            // basic.return method from server received" for an unroutable
            // mandatory publish. The callback records the frame and returns
            // true; returning false would end waitForConfirm() before the
            // matching basic.ack arrives.
            $channel->setReturnCallback(
                function (int $replyCode, string $replyText, string $exchange, string $routingKey, mixed $properties, string $body): bool {
                    $this->returnedMessages[] = [
                        'reply_code' => $replyCode,
                        'reply_text' => $replyText,
                        'exchange' => $exchange,
                        'routing_key' => $routingKey,
                        'body_size' => \strlen($body),
                    ];

                    return true;
                },
            );
            $this->confirmedChannel = $channel;
        }

        return $channel;
    }

    /**
     * Records one broker confirm frame by delivery tag (#429).
     *
     * A confirm with multiple=true covers every earlier tag on the channel,
     * so all recorded tags up to $deliveryTag get the same result.
     */
    private function recordConfirm(int $deliveryTag, bool $multiple, bool $ack, bool $requeue): void
    {
        if ($multiple) {
            foreach (array_keys($this->confirmResults) as $tag) {
                if ($tag <= $deliveryTag) {
                    $this->confirmResults[$tag] = ['ack' => $ack, 'requeue' => $requeue];
                }
            }
        }

        $this->confirmResults[$deliveryTag] = ['ack' => $ack, 'requeue' => $requeue];
        ksort($this->confirmResults);
    }

    /**
     * Waits for the broker's confirm of a single publish and checks the result
     * recorded by the callbacks registered in confirmChannel() (#429).
     *
     * A timeout is already a failure; recorded confirms from earlier publishes
     * are discarded. A nack raises AMQPException so a broker-side rejection is
     * never silently treated as a successful publish (with retry enabled it is
     * retried as transient).
     *
     * Limitation (#457): ext-amqp does not expose the delivery tag of a
     * publish, so a late basic.ack/basic.nack frame that arrives during the
     * next waitForConfirm() is still recorded by recordConfirm() and can be
     * consumed as the next publish's result. Clearing $confirmResults on a
     * timeout only removes frames recorded before that timeout; exact
     * correlation of a late frame requires an API ext-amqp 2.x does not offer.
     *
     * @throws \AMQPQueueException When the wait times out or no confirm arrives
     * @throws \AMQPException When the broker nacks the publish
     */
    private function awaitConfirm(?\AMQPChannel $channel): void
    {
        if (!$channel instanceof \AMQPChannel) {
            return;
        }

        try {
            $channel->waitForConfirm($this->confirmTimeout);
        } catch (\AMQPQueueException $exception) {
            $this->confirmResults = [];

            throw $exception;
        }

        $deliveryTag = array_key_first($this->confirmResults);
        if ($deliveryTag === null) {
            throw new \AMQPQueueException('Publisher confirm was not received from the broker.');
        }

        $result = $this->confirmResults[$deliveryTag];
        unset($this->confirmResults[$deliveryTag]);

        if (!$result['ack']) {
            throw new \AMQPException(sprintf(
                'Broker nacked published message (delivery tag %d)%s.',
                $deliveryTag,
                $result['requeue'] ? ', requeue requested' : '',
            ));
        }
    }

    /**
     * Reports basic.return frames recorded by setReturnCallback() (#457).
     *
     * RabbitMQ sends basic.return before basic.ack for an unroutable mandatory
     * publish; awaitConfirm() consumes the ack first, so this emits one
     * explicit signal per returned message afterwards — a PSR-3 warning when a
     * logger is wired, otherwise an E_USER_WARNING — and never depends on
     * logger wiring (#351). Only the body size is recorded, not the payload,
     * so sensitive message contents are never written to log sinks.
     */
    private function reportReturnedMessages(): void
    {
        if ($this->returnedMessages === []) {
            return;
        }

        $returnedMessages = $this->returnedMessages;
        $this->returnedMessages = [];

        foreach ($returnedMessages as $returned) {
            $warning = sprintf(
                'Mandatory published message was returned by the broker (reply %d %s): exchange "%s", routing key "%s" (%d bytes).',
                $returned['reply_code'],
                $returned['reply_text'],
                $returned['exchange'],
                $returned['routing_key'],
                $returned['body_size'],
            );

            if ($this->logger instanceof LoggerInterface) {
                $this->logger->warning($warning, $returned);
            } else {
                trigger_error($warning, E_USER_WARNING);
            }
        }
    }

    /**
     * Resolves the routing key for a message.
     *
     * Priority: Stamp routing key > default_publish_routing_key option > Empty string
     */
    private function getRoutingKeyForMessage(?AmqpStamp $stamp): string
    {
        $routingKey = $stamp?->getRoutingKey();
        if ($routingKey !== null) {
            return $routingKey;
        }

        return $this->options['default_publish_routing_key'] ?? '';
    }

    /**
     * Builds the AMQP message attributes for publish.
     *
     * Serializer headers are not AMQP basic-property names (ext-amqp only
     * understands `content_type`, `delivery_mode`, …, `headers`), so they are
     * nested under the AMQP `headers` table to survive transport intact and be
     * handed back to `decode()` on the consumer (see #274), mirroring
     * symfony/amqp-messenger. The serializer's `Content-Type` header is mapped
     * to the AMQP `content_type` basic property (unless the stamp already sets
     * one); stamp headers win over serializer headers on key collision.
     *
     * @param array{body: string, headers?: array<string, mixed>} $data
     * @return array<string, mixed>
     */
    private function buildAttributes(?AmqpStamp $stamp, array $data): array
    {
        $attributes = $stamp?->getAttributes() ?? [];
        $serializerHeaders = $data['headers'] ?? [];

        // `headers` is one of the documented AMQP attributes, but the attribute
        // bag is deliberately open (see AmqpStamp::__construct()), so
        // withAttribute('headers', ...) can put anything in there. Merging a
        // non-table value fails as "Unsupported operand types: string + array"
        // from inside the merge, with nothing naming the offending attribute,
        // so it is refused here instead.
        $stampHeaders = $attributes['headers'] ?? [];
        if (!is_array($stampHeaders)) {
            throw new \InvalidArgumentException(sprintf(
                'AMQP attribute "headers" must be an array, got "%s".',
                get_debug_type($stampHeaders),
            ));
        }

        $headers = $stampHeaders + $serializerHeaders;
        unset($attributes['headers']);

        if (!isset($attributes['content_type']) && isset($headers['Content-Type'])) {
            $attributes['content_type'] = $headers['Content-Type'];
        }
        unset($headers['Content-Type']);

        if ($headers !== []) {
            $attributes['headers'] = $headers;
        }

        return $attributes;
    }

    /**
     * {@inheritdoc}
     *
     * @param Envelope $envelope The envelope to send
     * @return Envelope The sent envelope
     * @throws \AMQPException When connection or publish fails
     * @throws RetryExhaustedException When retries are exhausted (retry enabled)
     * @throws CircuitBreakerOpenException When the circuit breaker is open (retry circuit breaker enabled)
     * @throws UnexpectedOperationException When a non-AMQP failure is wrapped (retry enabled)
     * @throws \InvalidArgumentException When a stamp sets the AMQP `headers` attribute to a non-array value
     */
    public function send(Envelope $envelope): Envelope
    {
        $this->ensureConnected();
        $this->connect();

        $stamp = $envelope->last(AmqpStamp::class);

        $data = $this->serializer->encode($envelope);

        $routingKey = $this->getRoutingKeyForMessage($stamp);
        $flags = $stamp?->getFlags() ?? \AMQP_NOPARAM;
        $attributes = $this->buildAttributes($stamp, $data);

        $priorityStamp = $envelope->last(AmqpPriorityStamp::class);
        if ($priorityStamp instanceof AmqpPriorityStamp) {
            $attributes['priority'] = $priorityStamp->getPriority();
        }

        $delayStamp = $envelope->last(AmqpDelayStamp::class);
        if ($delayStamp instanceof AmqpDelayStamp) {
            // Validate before the retry wrapper: a routing key that cannot be
            // turned into a safe entity name is a caller error, not a transient
            // failure, and must not be retried or re-typed (#289).
            $delayQueueName = $this->prepareDelayQueueName($routingKey, $delayStamp->getDelay());

            $publishCallback = function () use ($data, $routingKey, $flags, $attributes, $delayStamp, $delayQueueName): void {
                $this->sendWithDelay($data, $routingKey, $flags, $attributes, $delayStamp, $delayQueueName);
            };
        } else {
            $publishCallback = function () use ($data, $routingKey, $flags, $attributes): void {
                $channel = $this->confirmChannel();

                // Read the exchange at publish time, not when the closure was
                // built: a retry can reconnect in between, which replaces
                // $this->exchange with one bound to the new channel (#273/#308).
                $this->connect()->publish(
                    $data['body'],
                    $routingKey,
                    $flags,
                    $attributes,
                );

                try {
                    $this->awaitConfirm($channel);
                } finally {
                    $this->reportReturnedMessages();
                }
            };
        }

        if ($this->retry instanceof ConnectionRetryInterface) {
            $this->retry->withRetry(function () use ($publishCallback): void {
                // auto_setup runs inside the retried operation so a transient
                // declaration failure is retried instead of escaping send()
                // before the retry wrapper (#281). A producer only needs its
                // exchange (#308).
                if ($this->options['auto_setup'] ?? true) {
                    $this->setup->setupExchange();
                }

                // Without publisher confirms, AMQPExchange::publish() is
                // fire-and-forget: it writes to the socket buffer and returns
                // immediately, even when the broker is down or the exchange is
                // missing. The retry wrapper would never see an exception and
                // the message would silently evaporate. Guard the send path
                // with an explicit connection check so retry has an error
                // signal to act on (#273). When publisher_confirms is enabled,
                // awaitConfirm() surfaces broker-side rejects (waiting
                // indefinitely when confirm_timeout is 0, #244), but the
                // connection check still catches total broker outages that
                // would otherwise be swallowed before the confirm wait.
                if (!$this->connection->isConnected()) {
                    $this->connection->reconnect();
                    if ($this->redeclareOnReconnect) {
                        $this->setup->resetSetup();
                    }
                    $this->resetConnectionState();
                    $this->connect();

                    // The pre-retry setupExchange() ran before this reconnect,
                    // and the reconnect may have cleared the setup flag, so the
                    // exchange must be (re-)declared for this attempt — not only
                    // on the next send() (#308).
                    if ($this->options['auto_setup'] ?? true) {
                        $this->setup->setupExchange();
                    }
                }

                $publishCallback();
                $this->connection->updateActivity();
            });
        } else {
            if ($this->options['auto_setup'] ?? true) {
                $this->setup->setupExchange();
            }
            $publishCallback();
            $this->connection->updateActivity();
        }

        return $envelope;
    }

    /**
     * Declares the delay exchange once and returns it, so the caller publishes
     * through a value known to be non-null.
     */
    private function ensureDelayExchange(): \AMQPExchange
    {
        if ($this->delayExchange instanceof \AMQPExchange) {
            return $this->delayExchange;
        }

        $this->delayExchange = $this->factory->createExchange($this->connection->getChannel());
        $this->delayExchange->setName($this->delayExchangeName);
        $this->delayExchange->setType(\AMQP_EX_TYPE_DIRECT);
        $this->delayExchange->setFlags(\AMQP_DURABLE);
        $this->delayExchange->declareExchange();

        return $this->delayExchange;
    }

    /**
     * @param array{body: string, headers?: array<string, string>} $data       Encoded envelope
     * @param array<string, mixed>                              $attributes AMQP message attributes
     */
    private function sendWithDelay(
        array $data,
        string $routingKey,
        int $flags,
        array $attributes,
        AmqpDelayStamp $delayStamp,
        string $delayQueueName,
    ): void {
        $delayExchange = $this->ensureDelayExchange();

        if (!isset($this->delayQueuesCreated[$delayQueueName])) {
            $this->createDelayQueue($delayQueueName, $delayStamp->getDelay(), $routingKey);
            $this->trackCreatedDelayQueue($delayQueueName, $routingKey);
        } else {
            $this->ensureDelayBinding($delayQueueName, $routingKey);
        }

        $channel = $this->confirmChannel();

        // Publish with the message's own routing key (#276). The delay queue has
        // only `x-dead-letter-exchange` set, so on TTL expiry the broker
        // dead-letters with this same key — no per-queue routing key to freeze.
        $delayExchange->publish(
            $data['body'],
            $routingKey,
            $flags,
            $attributes,
        );

        try {
            $this->awaitConfirm($channel);
        } finally {
            $this->reportReturnedMessages();
        }
    }

    /**
     * Validates the publisher-controlled inputs and builds the delay queue name.
     *
     * Called from {@see send()} *before* the retry wrapper so a validation
     * failure keeps its {@see \InvalidArgumentException} type instead of being
     * re-wrapped as {@see UnexpectedOperationException} by the retry path, and
     * before any declaration side effect (#289).
     *
     * @throws \InvalidArgumentException When the routing key is too long or
     *                                   unsafe, or the queue name is too long
     */
    private function prepareDelayQueueName(string $routingKey, int $delay): string
    {
        $this->assertSafeEntityRoutingKey($routingKey);

        $delayQueueName = $this->getDelayQueueName($routingKey, $delay);

        if (\strlen($delayQueueName) > self::MAX_AMQP_NAME_BYTES) {
            throw new \InvalidArgumentException(sprintf(
                'Delay queue name "%s" exceeds the AMQP %d-byte limit; shorten the delay queue_name_pattern or the routing key.',
                $delayQueueName,
                self::MAX_AMQP_NAME_BYTES,
            ));
        }

        return $delayQueueName;
    }

    private function getDelayQueueName(string $routingKey, int $delay): string
    {
        return str_replace(
            ['{delay}', '{queue}'],
            [(string) $delay, $routingKey],
            $this->delayQueueNamePattern,
        );
    }

    /**
     * Validates a routing key that will be templated into delay entity names.
     *
     * @throws \InvalidArgumentException When the key is too long or contains
     *                                   characters unsafe for AMQP entity names
     */
    private function assertSafeEntityRoutingKey(string $routingKey): void
    {
        if (\strlen($routingKey) > self::MAX_AMQP_NAME_BYTES) {
            throw new \InvalidArgumentException(sprintf(
                'Routing key exceeds the AMQP %d-byte limit (%d bytes).',
                self::MAX_AMQP_NAME_BYTES,
                \strlen($routingKey),
            ));
        }

        if (preg_match(self::SAFE_ROUTING_KEY_PATTERN, $routingKey) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Routing key "%s" contains characters not allowed in a delay entity name; only A-Z, a-z, 0-9, ".", "_" and "-" are permitted.',
                $routingKey,
            ));
        }
    }

    private function createDelayQueue(string $queueName, int $delay, string $routingKey): void
    {
        $queue = $this->factory->createQueue($this->connection->getChannel());
        $queue->setName($queueName);
        $queue->setFlags(\AMQP_DURABLE);
        $queue->setArgument('x-message-ttl', $delay);
        // No x-dead-letter-routing-key: the dead-lettered message keeps its own
        // routing key, so the queue's properties do not depend on which routing
        // key happened to create it (#276).
        $queue->setArgument('x-dead-letter-exchange', $this->options['exchange'] ?? '');
        $queue->declareQueue();
        $queue->bind($this->delayExchangeName, $routingKey);
    }

    /**
     * Binds the delay queue to the delay exchange for one routing key.
     *
     * A custom `queue_name_pattern` without `{queue}` maps several routing keys
     * to one queue; each key needs its own binding, and the cached queue
     * declaration alone would otherwise leave later keys unroutable (#276).
     */
    private function ensureDelayBinding(string $queueName, string $routingKey): void
    {
        if (isset($this->delayQueueBindings[$queueName][$routingKey])) {
            return;
        }

        $queue = $this->factory->createQueue($this->connection->getChannel());
        $queue->setName($queueName);
        $queue->setFlags(\AMQP_DURABLE);
        $queue->bind($this->delayExchangeName, $routingKey);

        $this->trackDelayBinding($queueName, $routingKey);
    }

    /**
     * Remembers a freshly declared delay queue and its first binding (#211).
     *
     * The map is kept insertion-ordered (PHP array semantics) and trimmed
     * first-in-first-out once it exceeds {@see $maxTrackedDelayQueues}. Eviction
     * only forgets the local optimisation: the next publish re-declares the
     * queue and re-binds the routing key, both idempotent on the broker.
     */
    private function trackCreatedDelayQueue(string $queueName, string $routingKey): void
    {
        $this->delayQueuesCreated[$queueName] = true;

        if (count($this->delayQueuesCreated) > $this->maxTrackedDelayQueues) {
            // The map is non-empty (its count exceeds maxTrackedDelayQueues >= 1),
            // so array_key_first() cannot return null here.
            $oldest = array_key_first($this->delayQueuesCreated);
            unset($this->delayQueuesCreated[$oldest], $this->delayQueueBindings[$oldest]);
        }

        $this->trackDelayBinding($queueName, $routingKey);
    }

    /**
     * Remembers one `(queue, routing key)` binding, bounded per queue (#211).
     *
     * A shared `queue_name_pattern` that omits `{queue}` maps many routing keys
     * onto one queue, so the inner map needs its own bound to avoid unbounded
     * growth within a single cached queue.
     */
    private function trackDelayBinding(string $queueName, string $routingKey): void
    {
        $this->delayQueueBindings[$queueName][$routingKey] = true;

        while (count($this->delayQueueBindings[$queueName]) > $this->maxTrackedDelayQueues) {
            // The assignment above always creates the key, so the map is
            // non-empty while its count exceeds maxTrackedDelayQueues >= 1.
            $oldest = array_key_first($this->delayQueueBindings[$queueName]);
            unset($this->delayQueueBindings[$queueName][$oldest]);
        }
    }
}
