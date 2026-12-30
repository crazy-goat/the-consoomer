<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Factory for creating AMQP transport instances.
 *
 * Supports both Symfony Messenger transport factory interface and
 * direct instantiation via static create() method.
 *
 * @phpstan-type AmqpOptions array{
 *     host?: string,
 *     port?: int,
 *     user?: string,
 *     password?: string,
 *     vhost?: string,
 *     exchange?: string,
 *     queue?: string,
 *     queues?: array<string, array{binding_keys?: list<string>, binding_arguments?: array<string, mixed>, arguments?: array<string, mixed>}>,
 *     routing_key?: string,
 *     default_publish_routing_key?: string,
 *     publisher_confirms?: bool|string|int,
 *     confirm_timeout?: float|int,
 *     delay?: array{
 *         exchange_name?: string,
 *         queue_name_pattern?: string,
 *         max_tracked_queues?: int,
 *     },
 *     timeout?: float|int,
 *     read_timeout?: float|int,
 *     write_timeout?: float|int,
 *     connect_timeout?: float|int,
 *     exchange_type?: string|null,
 *     queue_arguments?: array<string, mixed>,
 *     binding_keys?: list<string>,
 *     binding_arguments?: array<string, mixed>,
 *     exchange_bindings?: array<array{target: string, routing_keys?: list<string>}>,
 *     max_unacked_messages?: int,
 *     batch_size?: int,
 *     max_body_bytes?: int,
 *     auto_setup?: bool|int,
 *     redeclare_on_reconnect?: bool|int,
 *     retry?: bool|int,
 *     retry_count?: int,
 *     retry_delay?: int,
 *     retry_backoff?: bool|int,
 *     retry_max_delay?: int,
 *     retry_jitter?: bool|int,
 *     retry_circuit_breaker?: bool|int,
 *     retry_circuit_breaker_threshold?: int,
 *     retry_circuit_breaker_timeout?: int,
 *     retry_circuit_breaker_success_threshold?: int,
 *     heartbeat?: int,
 *     ssl?: bool|int,
 *     ssl_cert?: string,
 *     ssl_key?: string,
 *     ssl_cacert?: string,
 *     ssl_verify?: bool|string|int,
 *     allow_insecure_verify?: bool|string|int,
 *     exchange_flags?: int|numeric-string,
 *     queue_flags?: int|numeric-string,
 *     persistent?: bool|int,
 *     durable?: bool|int,
 * }
 *
 * @implements TransportFactoryInterface<TransportInterface>
 */
class AmqpTransportFactory implements TransportFactoryInterface
{
    private const DEFAULT_READ_TIMEOUT = 0.1;
    private const DEFAULT_MAX_ATTEMPTS = 3;
    private const DEFAULT_RETRY_DELAY = 100_000;
    private const DEFAULT_RETRY_MAX_DELAY = 30_000_000;

    /**
     * The type kind of every option in {@see AmqpOptions}, used by
     * {@see validateOptions()} to check programmatic options at the factory
     * boundary (#428). Options not listed here are unknown keys and are passed
     * through unchanged: a user-supplied AmqpFactoryInterface may read its own
     * options, so the vocabulary is not closed.
     *
     * @var array<string, 'string'|'int'|'number'|'bool'|'bool_like'|'flags'|'exchange_type'|'string_list'|'argument_table'|'queues'|'delay'|'exchange_bindings'>
     */
    private const OPTION_TYPES = [
        'host' => 'string',
        'port' => 'int',
        'user' => 'string',
        'password' => 'string',
        'vhost' => 'string',
        'exchange' => 'string',
        'queue' => 'string',
        'queues' => 'queues',
        'routing_key' => 'string',
        'default_publish_routing_key' => 'string',
        'publisher_confirms' => 'bool_like',
        'confirm_timeout' => 'number',
        'delay' => 'delay',
        'timeout' => 'number',
        'read_timeout' => 'number',
        'write_timeout' => 'number',
        'connect_timeout' => 'number',
        'exchange_type' => 'exchange_type',
        'queue_arguments' => 'argument_table',
        'binding_keys' => 'string_list',
        'binding_arguments' => 'argument_table',
        'exchange_bindings' => 'exchange_bindings',
        'max_unacked_messages' => 'int',
        'batch_size' => 'int',
        'max_body_bytes' => 'int',
        'auto_setup' => 'bool',
        'redeclare_on_reconnect' => 'bool',
        'retry' => 'bool',
        'retry_count' => 'int',
        'retry_delay' => 'int',
        'retry_backoff' => 'bool',
        'retry_max_delay' => 'int',
        'retry_jitter' => 'bool',
        'retry_circuit_breaker' => 'bool',
        'retry_circuit_breaker_threshold' => 'int',
        'retry_circuit_breaker_timeout' => 'int',
        'retry_circuit_breaker_success_threshold' => 'int',
        'heartbeat' => 'int',
        'ssl' => 'bool',
        'ssl_cert' => 'string',
        'ssl_key' => 'string',
        'ssl_cacert' => 'string',
        'ssl_verify' => 'bool_like',
        'allow_insecure_verify' => 'bool_like',
        'exchange_flags' => 'flags',
        'queue_flags' => 'flags',
        'persistent' => 'bool',
        'durable' => 'bool',
    ];

    private static ?DsnParser $dsnParser = null;

    /**
     * {@inheritdoc}
     *
     * @param string              $dsn     DSN string
     * @param array<string, mixed> $options Additional options
     * @return bool True if DSN is supported (amqp-consoomer:// or amqps-consoomer://)
     */
    public function supports(string $dsn, array $options): bool
    {
        return str_starts_with($dsn, 'amqp-consoomer://') || str_starts_with($dsn, 'amqps-consoomer://');
    }

    /**
     * {@inheritdoc}
     *
     * The options carry the contract {@see create()} documents - one option
     * vocabulary for both entry points. Symfony's TransportFactoryInterface
     * types them as `array<string, mixed>`, so the shape has to be stated here
     * rather than inherited: without it the two entry points of the same class
     * disagree about what an option is, and an option outside this shape is a
     * configuration error that surfaces where it is read.
     *
     * @phpstan-import-type AmqpOptions from AmqpTransportFactory
     *
     * @param string              $dsn        DSN string
     * @param SerializerInterface $serializer Message serializer
     *
     * @phpstan-param AmqpOptions $options Additional options
     */
    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        return self::create($dsn, $options, $serializer);
    }

    /**
     * Convenience method for direct instantiation outside Symfony DI.
     * Use createTransport() when integrating with Symfony Messenger transport factory system.
     *
     * @phpstan-import-type AmqpOptions from AmqpTransportFactory
     *
     * @param string                 $dsn        DSN string
     * @param SerializerInterface    $serializer Message serializer
     * @param AmqpFactoryInterface|null $factory    AMQP factory (optional)
     * @param LoggerInterface|null      $logger     Logger (optional)
     *
     * @phpstan-param AmqpOptions $options Transport options
     *
     * @throws \InvalidArgumentException When the DSN is invalid or a known option has the wrong type
     */
    public static function create(
        string $dsn,
        array $options,
        SerializerInterface $serializer,
        ?AmqpFactoryInterface $factory = null,
        ?LoggerInterface $logger = null,
    ): TransportInterface {
        self::$dsnParser ??= new DsnParser();
        $parsedDsn = self::$dsnParser->parse($dsn);
        $mergedOptions = [...$parsedDsn, ...$options];
        self::validateOptions($mergedOptions);

        // Numeric-string flags are accepted by the documented contract and
        // normalized once here so custom AmqpFactoryInterface implementations
        // receive the same int bitmask that InfrastructureSetup uses (#428).
        foreach (['exchange_flags', 'queue_flags'] as $flagKey) {
            if (isset($mergedOptions[$flagKey]) && is_string($mergedOptions[$flagKey])) {
                $mergedOptions[$flagKey] = (int) $mergedOptions[$flagKey];
            }
        }

        $factory ??= new AmqpFactory();

        // Native AMQP heartbeat - negotiated with broker at protocol level
        // Set via constructor to ensure RabbitMQ sees the heartbeat value
        $connection = $factory->createConnection($mergedOptions);

        // Connection authority (host, port, vhost, user, password) is always taken
        // from $parsedDsn, not from $mergedOptions. These are part of the DSN
        // authority/path and cannot be overridden by programmatic $options. The DSN
        // query string is likewise barred from overriding them (#207: DsnParser refuses
        // reserved keys in the query string rather than silently clobbering authority).
        $connection->setHost($parsedDsn['host']);
        $connection->setPort($parsedDsn['port']);
        $connection->setVhost($parsedDsn['vhost']);
        $connection->setLogin($parsedDsn['user']);
        $connection->setPassword($parsedDsn['password']);

        // Timeouts are ordinary options, not authority/path, so they are read from
        // $mergedOptions — the DSN query string and programmatic options can both set
        // them (#278). `read_timeout`/`write_timeout` are explicit; the legacy
        // `timeout` remains the fallback, and only `read_timeout` has a default.
        $connection->setReadTimeout((float) (
            $mergedOptions['read_timeout']
            ?? $mergedOptions['timeout']
            ?? self::DEFAULT_READ_TIMEOUT
        ));

        // Only an explicit `write_timeout` sets the write timeout; the legacy
        // `timeout` keeps meaning "read timeout" (as documented) so existing
        // configs do not suddenly start timing out writes.
        if (isset($mergedOptions['write_timeout'])) {
            $connection->setWriteTimeout((float) $mergedOptions['write_timeout']);
        }
        // ext-amqp has no setConnectTimeout(); `connect_timeout` is applied by
        // AmqpFactory::createConnection() through the AMQPConnection constructor.

        $factory->configureSsl($connection, $mergedOptions, $logger);

        $persistent = (bool) ($mergedOptions['persistent'] ?? false);

        $retry = self::createRetry($mergedOptions, $logger);

        // Client-side heartbeat tracking for auto-reconnect detection.
        // The connection is established lazily on first use (via Connection::ensureConnected
        // → getChannel), wrapped in $retry when configured, so a briefly-unavailable
        // broker no longer fails app boot (#230).
        $amqpConnection = new Connection($factory, $connection, $persistent, $retry);
        if (isset($mergedOptions['heartbeat'])) {
            $amqpConnection->setHeartbeat($mergedOptions['heartbeat']);
        }
        if ($logger instanceof LoggerInterface) {
            $amqpConnection->setLogger($logger);
        }

        $setup = new InfrastructureSetup($factory, $amqpConnection, $mergedOptions);

        return new AmqpTransport(
            new Receiver($factory, $amqpConnection, $serializer, $mergedOptions, $setup, $retry),
            new Sender($factory, $amqpConnection, $serializer, $mergedOptions, $setup, $retry, $logger),
            $setup,
            $amqpConnection,
        );
    }

    /**
     * Validates the documented option shape at the factory boundary (#428).
     *
     * DsnParser already validates the DSN query string, but programmatic
     * options are merged on top of it and used to reach an opaque TypeError or
     * a silent coercion deep in Receiver/Sender/InfrastructureSetup. Checking
     * every known key here gives one readable InvalidArgumentException naming
     * the option and the type it received before any AMQP factory is called.
     * Unknown keys are left untouched for custom AmqpFactoryInterface users.
     *
     * @param array<string, mixed> $options Merged DSN and programmatic options
     * @throws \InvalidArgumentException When a known option has the wrong type
     */
    private static function validateOptions(array $options): void
    {
        foreach (self::OPTION_TYPES as $key => $kind) {
            if (array_key_exists($key, $options)) {
                self::validateOption($key, $options[$key], $kind);
            }
        }
    }

    private static function validateOption(string $key, mixed $value, string $kind): void
    {
        match ($kind) {
            'string' => self::requireString($key, $value),
            'int' => self::requireInt($key, $value),
            'number' => self::requireNumber($key, $value),
            'bool' => self::requireBool($key, $value),
            'bool_like' => self::requireBoolLike($key, $value),
            'flags' => self::requireFlags($key, $value),
            'exchange_type' => self::requireExchangeType($key, $value),
            'string_list' => self::requireStringList($key, $value),
            'argument_table' => self::requireArgumentTable($key, $value),
            'queues' => self::requireQueues($key, $value),
            'delay' => self::requireDelay($key, $value),
            'exchange_bindings' => self::requireExchangeBindings($key, $value),
            default => throw new \LogicException(sprintf('Unknown option validation kind "%s".', $kind)),
        };
    }

    private static function requireString(string $key, mixed $value): void
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be a string, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }
    }

    private static function requireInt(string $key, mixed $value): void
    {
        if (!is_int($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be an integer, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }
    }

    private static function requireNumber(string $key, mixed $value): void
    {
        if (!is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be a number, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }
    }

    private static function requireBool(string $key, mixed $value): void
    {
        if (!is_bool($value) && !is_int($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be a boolean, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }
    }

    /**
     * Options that downstream code resolves with filter_var(FILTER_VALIDATE_BOOLEAN).
     *
     * An empty string is refused explicitly: filter_var('', FILTER_VALIDATE_BOOLEAN,
     * FILTER_NULL_ON_FAILURE) returns false, so it used to pass the boundary and
     * fail later in AmqpFactory without naming the type received (#428).
     */
    private static function requireBoolLike(string $key, mixed $value): void
    {
        if (is_bool($value) || is_int($value) || (is_string($value) && $value !== '')) {
            if (filter_var($value, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE) !== null) {
                return;
            }
        }

        throw new \InvalidArgumentException(sprintf(
            'Option "%s" must be a boolean, got "%s".',
            $key,
            get_debug_type($value),
        ));
    }

    /**
     * Exchange and queue flags are read as an int|string bitmask and cast to int
     * by InfrastructureSetup::resolveFlags(). Normalize a numeric string once
     * here so an array or non-numeric string fails with a readable message
     * instead of a TypeError from a private method later (#428).
     */
    private static function requireFlags(string $key, mixed $value): void
    {
        $flags = is_int($value) || is_string($value)
            ? filter_var($value, \FILTER_VALIDATE_INT)
            : false;
        if ($flags === false) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be an integer or numeric string, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        if (($flags & (\AMQP_EXCLUSIVE | \AMQP_AUTODELETE)) !== 0) {
            throw new \InvalidArgumentException(sprintf(
                '%s must not contain AMQP_EXCLUSIVE or AMQP_AUTODELETE flags (got %d)',
                $key,
                $flags,
            ));
        }
    }

    private static function requireExchangeType(string $key, mixed $value): void
    {
        if ($value === null) {
            return;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be a string or null, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        if (\CrazyGoat\TheConsoomer\Enum\ExchangeType::tryFrom($value) === null) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be one of %s, got "%s" (%s).',
                $key,
                implode(', ', array_column(\CrazyGoat\TheConsoomer\Enum\ExchangeType::cases(), 'value')),
                $value,
                get_debug_type($value),
            ));
        }
    }

    private static function requireStringList(string $key, mixed $value): void
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be an array of strings, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        foreach ($value as $index => $item) {
            if (!is_string($item)) {
                throw new \InvalidArgumentException(sprintf(
                    'Option "%s[%s]" must be a string, got "%s".',
                    $key,
                    (string) $index,
                    get_debug_type($item),
                ));
            }
        }
    }

    /**
     * Refuses non-string keys before ext-amqp silently drops the entry
     * ("Ignoring non-string header field") (#426).
     */
    private static function requireArgumentTable(string $key, mixed $value): void
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be an array of string-keyed arguments, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        foreach (array_keys($value) as $argumentKey) {
            if (!is_string($argumentKey)) {
                throw new \InvalidArgumentException(sprintf(
                    'Option "%s" key [%d] must be a string, got "%s".',
                    $key,
                    $argumentKey,
                    get_debug_type($argumentKey),
                ));
            }
        }
    }

    private static function requireQueues(string $key, mixed $value): void
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be an array, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        foreach ($value as $name => $config) {
            if (!is_string($name) || $name === '') {
                throw new \InvalidArgumentException(sprintf(
                    'Option "%s" key must be a non-empty string, got "%s".',
                    $key,
                    get_debug_type($name),
                ));
            }
            $path = sprintf('%s[%s]', $key, $name);
            if (!is_array($config)) {
                throw new \InvalidArgumentException(sprintf(
                    'Option "%s" must be an array, got "%s".',
                    $path,
                    get_debug_type($config),
                ));
            }

            if (array_key_exists('binding_keys', $config)) {
                self::requireStringList($path . '.binding_keys', $config['binding_keys']);
            }
            if (array_key_exists('binding_arguments', $config)) {
                self::requireArgumentTable($path . '.binding_arguments', $config['binding_arguments']);
            }
            if (array_key_exists('arguments', $config)) {
                self::requireArgumentTable($path . '.arguments', $config['arguments']);
            }
        }
    }

    private static function requireDelay(string $key, mixed $value): void
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be an array, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        foreach (['exchange_name' => 'string', 'queue_name_pattern' => 'string', 'max_tracked_queues' => 'int'] as $subKey => $kind) {
            if (array_key_exists($subKey, $value)) {
                self::validateOption($key . '.' . $subKey, $value[$subKey], $kind);
            }
        }
    }

    private static function requireExchangeBindings(string $key, mixed $value): void
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be an array, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        foreach ($value as $index => $binding) {
            $path = sprintf('%s[%s]', $key, (string) $index);
            if (!is_array($binding)) {
                throw new \InvalidArgumentException(sprintf(
                    'Option "%s" must be an array, got "%s".',
                    $path,
                    get_debug_type($binding),
                ));
            }
            if (!isset($binding['target']) || !is_string($binding['target']) || $binding['target'] === '') {
                throw new \InvalidArgumentException(sprintf(
                    'Option "%s.target" must be a non-empty string, got "%s".',
                    $path,
                    get_debug_type($binding['target'] ?? null),
                ));
            }
            if (array_key_exists('routing_keys', $binding)) {
                self::requireStringList($path . '.routing_keys', $binding['routing_keys']);
            }
        }
    }

    /**
     * Creates retry configuration based on options.
     *
     * @param array{
     *     retry?: bool|int,
     *     retry_count?: int,
     *     retry_delay?: int,
     *     retry_backoff?: bool|int,
     *     retry_max_delay?: int,
     *     retry_jitter?: bool|int,
     *     retry_circuit_breaker?: bool|int,
     *     retry_circuit_breaker_threshold?: int,
     *     retry_circuit_breaker_timeout?: int,
     *     retry_circuit_breaker_success_threshold?: int,
     * } $options Retry configuration options
     * @param LoggerInterface|null $logger Logger instance
     */
    private static function createRetry(array $options, ?LoggerInterface $logger = null): ?ConnectionRetryInterface
    {
        if ($options['retry'] ?? false) {
            return new ConnectionRetry(
                maxAttempts: (int) ($options['retry_count'] ?? self::DEFAULT_MAX_ATTEMPTS),
                retryDelay: (int) ($options['retry_delay'] ?? self::DEFAULT_RETRY_DELAY),
                retryBackoff: (bool) ($options['retry_backoff'] ?? false),
                retryMaxDelay: (int) ($options['retry_max_delay'] ?? self::DEFAULT_RETRY_MAX_DELAY),
                retryJitter: (bool) ($options['retry_jitter'] ?? true),
                retryCircuitBreaker: (bool) ($options['retry_circuit_breaker'] ?? false),
                retryCircuitBreakerThreshold: (int) ($options['retry_circuit_breaker_threshold'] ?? 10),
                retryCircuitBreakerTimeout: (int) ($options['retry_circuit_breaker_timeout'] ?? 60),
                retryCircuitBreakerSuccessThreshold: (int) ($options['retry_circuit_breaker_success_threshold'] ?? 2),
                logger: $logger,
            );
        }

        return null;
    }
}
