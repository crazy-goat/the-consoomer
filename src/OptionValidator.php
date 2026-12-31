<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer;

/**
 * Single source of truth for option type kinds and forbidden AMQP flags (#450).
 *
 * {@see self::OPTION_TYPES} is the type kind of every documented option in
 * {@see AmqpTransportFactory::create()}. It drives the factory boundary
 * ({@see self::validate()}), per-key DSN value coercion and type checks
 * ({@see self::normalizeDsnValue()}, {@see self::validateDsnOption()}), and the
 * type guards on direct {@see InfrastructureSetup} and {@see Receiver}
 * construction. {@see self::FORBIDDEN_FLAGS} is shared by the factory and
 * {@see InfrastructureSetup::validateFlags()}.
 *
 * Options not listed in OPTION_TYPES are unknown keys and are passed through
 * unchanged: a user-supplied AmqpFactoryInterface may read its own options, so
 * the vocabulary is not closed.
 */
final class OptionValidator
{
    /** Flags that would make a transport-owned exchange or queue vanish behind the consumer's back (#428). */
    public const FORBIDDEN_FLAGS = \AMQP_EXCLUSIVE | \AMQP_AUTODELETE;

    /**
     * @var array<string, 'string'|'int'|'number'|'bool'|'bool_like'|'flags'|'exchange_type'|'string_list'|'argument_table'|'queues'|'delay'|'exchange_bindings'>
     */
    public const OPTION_TYPES = [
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

    /** Kinds whose DSN query values are numeric or boolean rather than opaque strings. */
    private const COERCIBLE_DSN_KINDS = ['int', 'number', 'bool', 'bool_like', 'flags'];

    /**
     * Validates every documented option in a merged DSN + programmatic array.
     *
     * @param array<string, mixed> $options
     * @throws \InvalidArgumentException When a known option has the wrong type
     */
    public static function validate(array $options): void
    {
        foreach (self::OPTION_TYPES as $key => $kind) {
            if (array_key_exists($key, $options)) {
                self::validateOption($key, $options[$key], $kind);
            }
        }
    }

    /**
     * Coerces one DSN query value according to its option kind (#450).
     *
     * A null key means an AMQP field value (normalizeQueueArguments()), which
     * has no option name and keeps the historical numeric/boolean coercion.
     * String, exchange_type and structure kinds are left untouched so that
     * `?queue=true`, `?queue=123` and `?exchange_type=true` stay strings
     * while `?retry=true`, `?heartbeat=60` and `?timeout=5.5` coerce.
     */
    public static function normalizeDsnValue(?string $key, mixed $value): mixed
    {
        if ($key !== null && !in_array(self::OPTION_TYPES[$key] ?? null, self::COERCIBLE_DSN_KINDS, true)) {
            return $value;
        }

        return self::normalizeScalar($value);
    }

    /**
     * Validates one parsed DSN query value against its declared option kind (#212, #450).
     *
     * DSN booleans may arrive as 1/0 alongside true/false; anything else fails
     * here at parse time before reaching the factory boundary.
     *
     * @throws \InvalidArgumentException When a known DSN option has the wrong type
     */
    public static function validateDsnOption(string $key, mixed $value): void
    {
        $kind = self::OPTION_TYPES[$key] ?? null;
        if ($kind === null) {
            return;
        }

        if (in_array($kind, ['int', 'flags'], true)) {
            if (!is_int($value)) {
                throw new \InvalidArgumentException(sprintf(
                    'DSN option "%s" must be an integer, got "%s".',
                    $key,
                    self::describeValue($value),
                ));
            }

            return;
        }

        if ($kind === 'number') {
            if (!is_int($value) && !is_float($value)) {
                throw new \InvalidArgumentException(sprintf(
                    'DSN option "%s" must be a number, got "%s".',
                    $key,
                    self::describeValue($value),
                ));
            }

            return;
        }

        if (in_array($kind, ['bool', 'bool_like'], true) && !is_bool($value) && $value !== 0 && $value !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'DSN option "%s" must be a boolean, got "%s".',
                $key,
                self::describeValue($value),
            ));
        }
    }

    /** Only strings are shown verbatim; every other type uses get_debug_type(). */
    public static function describeValue(mixed $value): string
    {
        return is_string($value) ? $value : get_debug_type($value);
    }

    public static function validateOption(string $key, mixed $value, string $kind): void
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

    public static function requireString(string $key, mixed $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be a string, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    public static function requireInt(string $key, mixed $value): int
    {
        if (!is_int($value)) {
            throw new \InvalidArgumentException(sprintf(
                'Option "%s" must be an integer, got "%s".',
                $key,
                get_debug_type($value),
            ));
        }

        return $value;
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

    /**
     * Only true, false, 0 and 1, matching validateDsnOption(): any other int
     * used to pass here and be read as truthy downstream, so durable => 2 and
     * ssl => 42 were accepted programmatically but refused in a DSN (#484).
     */
    private static function requireBool(string $key, mixed $value): void
    {
        if (!is_bool($value) && $value !== 0 && $value !== 1) {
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
     * Normalizes an exchange/queue flag option to int and refuses forbidden
     * bits once, before any flag reaches ext-amqp (#428, #450).
     *
     * A numeric string used to pass the is_int() forbidden-bit guard and then
     * have resolveFlags() cast it to an int, smuggling AMQP_EXCLUSIVE /
     * AMQP_AUTODELETE to the broker.
     *
     * @throws \InvalidArgumentException When the flags are not an integer or contain a forbidden bit
     */
    public static function requireFlags(string $key, mixed $value): int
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

        if (($flags & self::FORBIDDEN_FLAGS) !== 0) {
            throw new \InvalidArgumentException(sprintf(
                '%s must not contain AMQP_EXCLUSIVE or AMQP_AUTODELETE flags (got %d)',
                $key,
                $flags,
            ));
        }

        return $flags;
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

    /** Converts numeric strings to int/float and 'true'/'false' to booleans (#246). */
    private static function normalizeScalar(mixed $value): mixed
    {
        if (is_numeric($value)) {
            $strValue = (string) $value;
            if (stripos($strValue, 'e') !== false) {
                return (float) $strValue;
            }
            return str_contains($strValue, '.') ? (float) $strValue : (int) $strValue;
        }

        if ($value === 'true') {
            return true;
        }
        if ($value === 'false') {
            return false;
        }

        return $value;
    }
}
