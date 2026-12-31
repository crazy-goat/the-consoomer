<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\Unit;

use CrazyGoat\TheConsoomer\DsnParser;
use CrazyGoat\TheConsoomer\Enum\ExchangeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DsnParserTest extends TestCase
{
    public function testParsesBasicDsn(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange');

        $this->assertSame('localhost', $result['host']);
        $this->assertSame(5672, $result['port']);
        $this->assertSame('guest', $result['user']);
        $this->assertSame('guest', $result['password']);
        $this->assertSame('/', $result['vhost']);
        $this->assertSame('my_exchange', $result['exchange']);
    }

    public function testNonSslDsnDoesNotIncludeSslKey(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange');

        $this->assertArrayNotHasKey('ssl', $result);
        $this->assertSame(5672, $result['port']);
    }

    public function testParsesQueryOptions(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?heartbeat=60&retry_count=3');

        $this->assertArrayHasKey('heartbeat', $result);
        $this->assertSame(60, $result['heartbeat']);
        $this->assertArrayHasKey('retry_count', $result);
        $this->assertSame(3, $result['retry_count']);
    }

    public function testParsesSslOptions(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?ssl_cert=/path/to/cert.pem&ssl_key=/path/to/key.pem&ssl_cacert=/path/to/ca.pem');

        $this->assertArrayHasKey('ssl_cert', $result);
        $this->assertSame('/path/to/cert.pem', $result['ssl_cert']);
        $this->assertArrayHasKey('ssl_key', $result);
        $this->assertSame('/path/to/key.pem', $result['ssl_key']);
        $this->assertArrayHasKey('ssl_cacert', $result);
        $this->assertSame('/path/to/ca.pem', $result['ssl_cacert']);
    }

    public function testParsesQueueOptions(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?queue=my_queue&routing_key=my.key');

        $this->assertArrayHasKey('queue', $result);
        $this->assertSame('my_queue', $result['queue']);
        $this->assertArrayHasKey('routing_key', $result);
        $this->assertSame('my.key', $result['routing_key']);
    }

    public function testParsesDefaultPublishRoutingKey(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?default_publish_routing_key=my.default.key');

        $this->assertArrayHasKey('default_publish_routing_key', $result);
        $this->assertSame('my.default.key', $result['default_publish_routing_key']);
    }

    public function testNormalizesQueueArguments(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?queue_arguments[x-max-priority]=10&queue_arguments[x-message-ttl]=60000');

        // One structural assertion instead of an is_array() plus a check per key: it
        // pins the exact key set, so a stray extra argument now fails too.
        $this->assertArrayHasKey('queue_arguments', $result);
        $this->assertSame(
            ['x-max-priority' => 10, 'x-message-ttl' => 60000],
            $result['queue_arguments'],
        );
    }

    public function testNestedQueueArgumentsThrow(): void
    {
        $parser = new DsnParser();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Nested queue arguments are not supported');

        $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?queue_arguments[a][b]=1');
    }

    public function testNonIntegerOptionThrows(): void
    {
        $parser = new DsnParser();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"heartbeat" must be an integer');

        $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?heartbeat=abc');
    }

    public function testNonBooleanOptionThrows(): void
    {
        $parser = new DsnParser();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"retry" must be a boolean');

        $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?retry=maybe');
    }

    public function testValidOptionTypesAreAccepted(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?heartbeat=60&timeout=5.5&retry=true&max_unacked_messages=10');

        $this->assertArrayHasKey('heartbeat', $result);
        $this->assertSame(60, $result['heartbeat']);
        $this->assertArrayHasKey('timeout', $result);
        $this->assertSame(5.5, $result['timeout']);
        $this->assertArrayHasKey('retry', $result);
        $this->assertTrue($result['retry']);
        $this->assertArrayHasKey('max_unacked_messages', $result);
        $this->assertSame(10, $result['max_unacked_messages']);
    }

    public function testValidatesOptionsAutomaticallyForValidDsn(): void
    {
        $parser = new DsnParser();
        // Should not throw - valid DSN with exchange
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?queue=my_queue');

        $this->assertSame('my_exchange', $result['exchange']);
    }

    public function testParseAcceptsZeroExchangeName(): void
    {
        $parser = new DsnParser();
        // '0' is a valid AMQP exchange name; empty('0') is true in PHP, so
        // the missing-exchange check must not use empty() (#464).
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/0');

        $this->assertSame('0', $result['exchange']);
    }

    public function testParseThrowsExceptionWhenExchangeMissing(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DSN is missing required exchange name');
        $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/');
    }

    public function testParseThrowsExceptionForInvalidExchangeType(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid exchange_type "invalid"');
        $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?exchange_type=invalid');
    }

    /**
     * Per-key coercion (#450) leaves exchange_type as a string, so the DSN
     * reports the string value while programmatic/validateOptions() booleans
     * still report "bool" (#444).
     */
    #[DataProvider('booleanExchangeTypeProvider')]
    public function testParseInvalidBooleanExchangeTypeReportsString(string $dsnValue): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'Invalid exchange_type "%s". Valid types are: direct, fanout, topic, headers',
            $dsnValue,
        ));
        $parser->parse(sprintf(
            'amqp-consoomer://guest:guest@localhost:5672/%%2f/my_exchange?exchange_type=%s',
            $dsnValue,
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function booleanExchangeTypeProvider(): iterable
    {
        yield 'true' => ['true'];
        yield 'false' => ['false'];
    }

    public function testValidatesOptionsAutomaticallyForValidExchangeType(): void
    {
        $parser = new DsnParser();
        // Should not throw - valid exchange_type
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?exchange_type=fanout');

        $this->assertArrayHasKey('exchange_type', $result);
        $this->assertSame('fanout', $result['exchange_type']);
    }

    public function testParsesMultipleQueues(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?queues[queue1][binding_keys][0]=key1&queues[queue2][binding_keys][0]=key2');

        $this->assertArrayHasKey('queues', $result);
        $this->assertSame(
            [
                'queue1' => ['binding_keys' => ['key1']],
                'queue2' => ['binding_keys' => ['key2']],
            ],
            $result['queues'],
        );
    }

    public function testThrowsExceptionForMalformedDsn(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $parser->parse(':');
    }

    public function testMalformedDsnExceptionDoesNotLeakPassword(): void
    {
        $parser = new DsnParser();
        $password = 'S3cretPass';

        try {
            // Invalid port (-1) makes parse_url() return false, triggering the
            // malformed-DSN path while the userinfo still carries the cleartext password.
            $parser->parse('amqp-consoomer://user:' . $password . '@host:-1/vh/ex');
            $this->fail('Expected InvalidArgumentException for malformed DSN');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString(
                $password,
                $e->getMessage(),
                'Password must be redacted from the malformed-DSN exception message (#287)',
            );
            $this->assertStringContainsString('***', $e->getMessage());
            $this->assertStringContainsString('host:-1', $e->getMessage());
        }
    }

    public function testMalformedDsnRedactsBothUserAndPassword(): void
    {
        $parser = new DsnParser();
        $user = 'lea.ked.user';
        $password = 'lea.ked.pass';

        try {
            $parser->parse('amqp-consoomer://' . $user . ':' . $password . '@host:-1/vh/ex');
            $this->fail('Expected InvalidArgumentException for malformed DSN');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString($user, $e->getMessage());
            $this->assertStringNotContainsString($password, $e->getMessage());
            $this->assertStringContainsString('://***@', $e->getMessage());
        }
    }

    public function testMalformedDsnWithoutCredentialsStillReportsError(): void
    {
        $parser = new DsnParser();

        try {
            $parser->parse('amqp-consoomer://host:-1/vh/ex');
            $this->fail('Expected InvalidArgumentException for malformed DSN');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Malformed DSN:', $e->getMessage());
            $this->assertStringContainsString('host:-1', $e->getMessage());
        }
    }

    public function testExchangeTypeEnumExists(): void
    {
        $this->assertTrue(enum_exists(\CrazyGoat\TheConsoomer\Enum\ExchangeType::class));
    }

    /**
     * The exchange_type values are part of the public DSN contract, so they are
     * checked through the parser rather than against the enum literals: an
     * inline `assertSame('direct', ExchangeType::DIRECT->value)` is a tautology
     * for the analyser, which knows every backing value already.
     */
    #[DataProvider('exchangeTypeProvider')]
    public function testExchangeTypeEnumHasCorrectValues(string $dsnValue, ExchangeType $expected): void
    {
        $parser = new DsnParser();
        // %%2f escapes the literal vhost separator: a bare %2f is read as a
        // width-2 float conversion by sprintf, and PHP 8.5 turns the resulting
        // "too few arguments" into an ArgumentCountError.
        $result = $parser->parse(sprintf(
            'amqp-consoomer://guest:guest@localhost/%%2f/my_exchange?exchange_type=%s',
            $dsnValue,
        ));

        $this->assertArrayHasKey('exchange_type', $result);
        $this->assertSame($dsnValue, $result['exchange_type']);
        $this->assertSame($expected, ExchangeType::from($result['exchange_type']));
    }

    /**
     * @return iterable<string, array{string, ExchangeType}>
     */
    public static function exchangeTypeProvider(): iterable
    {
        yield 'direct' => ['direct', ExchangeType::DIRECT];
        yield 'fanout' => ['fanout', ExchangeType::FANOUT];
        yield 'topic' => ['topic', ExchangeType::TOPIC];
        yield 'headers' => ['headers', ExchangeType::HEADERS];
    }

    public function testParsesAmqpsConsoomerScheme(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqps-consoomer://guest:guest@localhost/%2f/my_exchange');

        $this->assertSame('localhost', $result['host']);
        $this->assertSame(5671, $result['port']);
        $this->assertArrayHasKey('ssl', $result);
        $this->assertTrue($result['ssl']);
        $this->assertSame('/', $result['vhost']);
        $this->assertSame('my_exchange', $result['exchange']);
    }

    public function testAmqpsConsoomerSchemeWithCustomPort(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqps-consoomer://guest:guest@localhost:5673/%2f/my_exchange');

        $this->assertSame(5673, $result['port']);
        $this->assertArrayHasKey('ssl', $result);
        $this->assertTrue($result['ssl']);
    }

    public function testParsesLegacyAmqpsScheme(): void
    {
        $parser = new DsnParser();

        $caught = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$caught): bool {
            if ($errno === \E_USER_DEPRECATED) {
                $caught = $errstr;
                return true;
            }
            return false;
        });

        try {
            $result = $parser->parse('amqps://guest:guest@localhost/%2f/my_exchange');
        } finally {
            restore_error_handler();
        }

        $this->assertSame('The amqps:// scheme is deprecated and will be removed in 1.0. Use amqps-consoomer:// instead.', $caught);

        $this->assertSame('localhost', $result['host']);
        $this->assertSame(5671, $result['port']);
        $this->assertSame('guest', $result['user']);
        $this->assertSame('guest', $result['password']);
        $this->assertArrayHasKey('ssl', $result);
        $this->assertTrue($result['ssl']);
        $this->assertSame('/', $result['vhost']);
        $this->assertSame('my_exchange', $result['exchange']);
    }

    public function testParsesUrlEncodedUserAndPassword(): void
    {
        $parser = new DsnParser();
        // User: user@domain.com (URL-encoded as user%40domain.com)
        // Password: pass#word (URL-encoded as pass%23word)
        $result = $parser->parse('amqp-consoomer://user%40domain.com:pass%23word@localhost:5672/%2f/my_exchange');

        $this->assertSame('user@domain.com', $result['user']);
        $this->assertSame('pass#word', $result['password']);
    }

    public function testParsesUrlEncodedSpecialCharactersInCredentials(): void
    {
        $parser = new DsnParser();
        // Test various URL-encoded special characters
        // %2B = +, %2F = /, %3A = :, %3D = =, %26 = &
        $result = $parser->parse('amqp-consoomer://user%2Bname:pass%2Fword%3Atest@localhost/%2f/my_exchange');

        $this->assertSame('user+name', $result['user']);
        $this->assertSame('pass/word:test', $result['password']);
    }

    public function testParsesNonEncodedCredentials(): void
    {
        $parser = new DsnParser();
        // Verify that plain credentials (without URL encoding) still work correctly
        $result = $parser->parse('amqp-consoomer://simpleuser:simplepass@localhost/%2f/my_exchange');

        $this->assertSame('simpleuser', $result['user']);
        $this->assertSame('simplepass', $result['password']);
    }

    public function testParsesDefaultCredentials(): void
    {
        $parser = new DsnParser();
        // Verify that default 'guest' credentials work after urldecode
        $result = $parser->parse('amqp-consoomer://localhost/%2f/my_exchange');

        $this->assertSame('guest', $result['user']);
        $this->assertSame('guest', $result['password']);
    }

    public function testParsesUrlEncodedPercentSign(): void
    {
        $parser = new DsnParser();
        // Test percent-encoded percent sign (%25)
        // Password: pass%word (URL-encoded as pass%25word)
        $result = $parser->parse('amqp-consoomer://user:pass%25word@localhost/%2f/my_exchange');

        $this->assertSame('user', $result['user']);
        $this->assertSame('pass%word', $result['password']);
    }

    public function testParsesUrlEncodedSpaceAndLiteralPlus(): void
    {
        $parser = new DsnParser();
        // %20 decodes to space; + is literal in URI userinfo (not a space)
        // rawurldecode correctly preserves +, unlike urldecode which converts it to space
        $result = $parser->parse('amqp-consoomer://user%20name:pass+word@localhost/%2f/my_exchange');

        $this->assertSame('user name', $result['user']);
        $this->assertSame('pass+word', $result['password']);
    }

    /**
     * Only numeric/boolean option kinds coerce DSN query values (#450).
     * String options such as queue, routing_key and ssl_cert must keep literal
     * "true" and "123" instead of failing with "queue must be a string".
     */
    #[DataProvider('stringOptionValueProvider')]
    public function testStringOptionsKeepBooleanAndNumericQueryValues(string $key, string $value): void
    {
        $parser = new DsnParser();
        $result = $parser->parse(sprintf(
            'amqp-consoomer://guest:guest@localhost:5672/%%2f/my_exchange?%s=%s',
            $key,
            $value,
        ));

        $this->assertSame($value, $result[$key]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stringOptionValueProvider(): iterable
    {
        foreach (['queue', 'routing_key', 'default_publish_routing_key', 'ssl_cert'] as $key) {
            yield $key . ' true' => [$key, 'true'];
            yield $key . ' numeric' => [$key, '123'];
        }
    }

    public function testBooleanAndNumericOptionsStillCoerce(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse(
            'amqp-consoomer://guest:guest@localhost:5672/%2f/my_exchange?retry=true&ssl_verify=false&publisher_confirms=1&heartbeat=60&timeout=5.5&queue_arguments[x-message-ttl]=1000&queue_arguments[x-boolean]=true',
        );

        foreach (['retry', 'ssl_verify', 'publisher_confirms', 'heartbeat', 'timeout', 'queue_arguments'] as $key) {
            $this->assertArrayHasKey($key, $result);
        }
        $this->assertArrayHasKey('x-message-ttl', $result['queue_arguments']);
        $this->assertArrayHasKey('x-boolean', $result['queue_arguments']);

        $this->assertTrue($result['retry']);
        $this->assertFalse($result['ssl_verify']);
        $this->assertSame(1, $result['publisher_confirms']);
        $this->assertSame(60, $result['heartbeat']);
        $this->assertSame(5.5, $result['timeout']);
        $this->assertSame(1000, $result['queue_arguments']['x-message-ttl']);
        $this->assertTrue($result['queue_arguments']['x-boolean']);
    }

    public function testNormalizeValueHandlesScientificNotationUpperCase(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?timeout=1E5');

        $this->assertArrayHasKey('timeout', $result);
        $this->assertSame(100000.0, $result['timeout']);
    }

    public function testNormalizeValueHandlesScientificNotationLowerCase(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?timeout=1e5');

        $this->assertArrayHasKey('timeout', $result);
        $this->assertSame(100000.0, $result['timeout']);
    }

    public function testNormalizeValueHandlesScientificNotationWithDecimal(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?timeout=2.5e3');

        $this->assertArrayHasKey('timeout', $result);
        $this->assertSame(2500.0, $result['timeout']);
    }

    public function testNormalizeValueHandlesNegativeScientificNotation(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?timeout=1e-2');

        $this->assertArrayHasKey('timeout', $result);
        $this->assertSame(0.01, $result['timeout']);
    }

    public function testNormalizeValueDoesNotAffectPlainIntegers(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?heartbeat=60');

        // assertSame(60, ...) already proves the value is the int 60 and not the
        // string '60', which is the whole point of this normalization test.
        $this->assertArrayHasKey('heartbeat', $result);
        $this->assertSame(60, $result['heartbeat']);
    }

    public function testNormalizeValueDoesNotAffectPlainFloats(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?timeout=5.5');

        // assertSame(5.5, ...) already proves a float, not the string '5.5'.
        $this->assertArrayHasKey('timeout', $result);
        $this->assertSame(5.5, $result['timeout']);
    }

    public function testNormalizeValueDoesNotAffectNonNumericStrings(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?queue=my_queue');

        // assertSame('my_queue', ...) already proves a string was left alone.
        $this->assertArrayHasKey('queue', $result);
        $this->assertSame('my_queue', $result['queue']);
    }

    public function testDoubleSlashMeansDefaultVhostWithExchange(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost:5672//my_exchange');

        $this->assertSame('localhost', $result['host']);
        $this->assertSame(5672, $result['port']);
        $this->assertSame('/', $result['vhost']);
        $this->assertSame('my_exchange', $result['exchange']);
    }

    public function testDoubleSlashWithAmqpsScheme(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqps-consoomer://guest:guest@localhost//my_exchange');

        $this->assertSame('localhost', $result['host']);
        $this->assertSame(5671, $result['port']);
        $this->assertArrayHasKey('ssl', $result);
        $this->assertTrue($result['ssl']);
        $this->assertSame('/', $result['vhost']);
        $this->assertSame('my_exchange', $result['exchange']);
    }

    public function testHostLessDsnDefaultsToLocalhostAndDefaultVhost(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer:///my_exchange');

        $this->assertSame('localhost', $result['host']);
        $this->assertSame('/', $result['vhost']);
        $this->assertSame('my_exchange', $result['exchange']);
    }

    public function testHostLessDsnWithQueryParams(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer:///my_exchange?heartbeat=30&queue=my_queue');

        $this->assertSame('localhost', $result['host']);
        $this->assertSame('/', $result['vhost']);
        $this->assertSame('my_exchange', $result['exchange']);
        $this->assertArrayHasKey('heartbeat', $result);
        $this->assertSame(30, $result['heartbeat']);
        $this->assertArrayHasKey('queue', $result);
        $this->assertSame('my_queue', $result['queue']);
    }

    public function testPathWithTwoSegmentsParsesVhostAndExchange(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/my_vhost/my_exchange?queue=my_queue');

        $this->assertSame('my_vhost', $result['vhost']);
        $this->assertSame('my_exchange', $result['exchange']);
    }

    public function testPathWithMoreThanTwoSegmentsThrows(): void
    {
        $parser = new DsnParser();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('at most two segments');

        $parser->parse('amqp-consoomer://guest:guest@localhost/a/b/c?queue=q');
    }

    public function testSingleSegmentPathIsVhostOnlyAndStillRequiresExchange(): void
    {
        $parser = new DsnParser();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('missing required exchange name');

        $parser->parse('amqp-consoomer://guest:guest@localhost/my_vhost');
    }

    public function testAmqpsConsoomerSchemeRejectsSslFalseInQuery(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Refusing to disable TLS via "?ssl=false"');
        $parser->parse('amqps-consoomer://guest:guest@localhost/%2f/my_exchange?ssl=false');
    }

    public function testAmqpsConsoomerSchemeRejectsSslZeroInQuery(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Refusing to disable TLS via "?ssl=false"');
        $parser->parse('amqps-consoomer://guest:guest@localhost/%2f/my_exchange?ssl=0');
    }

    public function testAmqpsConsoomerSchemeIgnoresRedundantSslTrueInQuery(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqps-consoomer://guest:guest@localhost/%2f/my_exchange?ssl=true');

        $this->assertArrayHasKey('ssl', $result);
        $this->assertTrue($result['ssl']);
        $this->assertSame(5671, $result['port']);
    }

    public function testAmqpsConsoomerSchemeKeepsSslTrueWhenSslQueryAbsent(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqps-consoomer://guest:guest@localhost/%2f/my_exchange?ssl_verify=false');

        $this->assertArrayHasKey('ssl', $result);
        $this->assertTrue($result['ssl']);
        $this->assertArrayHasKey('ssl_verify', $result);
        $this->assertFalse($result['ssl_verify']);
    }

    public function testLegacyAmqpsSchemeRejectsSslFalseInQuery(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Refusing to disable TLS via "?ssl=false"');

        // Suppress the E_USER_DEPRECATED emitted for the legacy amqps:// scheme —
        // this test targets the security guard, not the deprecation notice (#342).
        set_error_handler(static fn(int $errno): bool => $errno === \E_USER_DEPRECATED);
        try {
            $parser->parse('amqps://guest:guest@localhost/%2f/my_exchange?ssl=false');
        } finally {
            restore_error_handler();
        }
    }

    public function testPlaintextSchemeAllowsSslTrueAsOptInUpgrade(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?ssl=true');

        $this->assertArrayHasKey('ssl', $result);
        $this->assertTrue($result['ssl']);
    }

    public function testPlaintextSchemeAllowsSslFalse(): void
    {
        $parser = new DsnParser();
        $result = $parser->parse('amqp-consoomer://guest:guest@localhost/%2f/my_exchange?ssl=false');

        // On a plaintext scheme ?ssl=false is a redundant no-op (configureSsl early-returns
        // on empty($options['ssl'])), but it must not be refused — only the TLS scheme is locked.
        $this->assertArrayHasKey('ssl', $result);
        $this->assertFalse($result['ssl']);
    }

    public function testValidateOptionsReturnsTrueForValidOptions(): void
    {
        $parser = new DsnParser();
        $this->assertTrue($this->validateOptionsSuppressed($parser, [
            'host' => 'localhost',
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'vhost' => '/',
            'exchange' => 'my_exchange',
        ]));
    }

    public function testValidateOptionsReturnsTrueForZeroExchangeName(): void
    {
        $parser = new DsnParser();
        $this->assertTrue($this->validateOptionsSuppressed($parser, [
            'host' => 'localhost',
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'vhost' => '/',
            'exchange' => '0',
        ]));
    }

    public function testValidateOptionsReturnsFalseForMissingExchange(): void
    {
        $parser = new DsnParser();
        $this->assertFalse($this->validateOptionsSuppressed($parser, [
            'host' => 'localhost',
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'vhost' => '/',
        ]));
    }

    public function testValidateOptionsReturnsFalseForInvalidOptions(): void
    {
        $parser = new DsnParser();
        $this->assertFalse($this->validateOptionsSuppressed($parser, [
            'host' => 'localhost',
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'vhost' => '/',
            'exchange' => '',
        ]));
    }

    public function testValidateOptionsReturnsFalseForInvalidExchangeType(): void
    {
        $parser = new DsnParser();
        $this->assertFalse($this->validateOptionsSuppressed($parser, [
            'host' => 'localhost',
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'vhost' => '/',
            'exchange' => 'my_exchange',
            'exchange_type' => 'invalid',
        ]));
    }

    /**
     * validateOptions() delegates to validateParsedOptions() and returns false
     * on InvalidArgumentException, so invoke the shared validator directly to
     * check the message it builds for booleans and strings.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidExchangeTypeProvider')]
    public function testValidateParsedOptionsReportsInvalidExchangeTypeValue(array $options, string $expectedDescription): void
    {
        $parser = new DsnParser();
        $method = new \ReflectionMethod(DsnParser::class, 'validateParsedOptions');

        try {
            $method->invoke($parser, $options);
            $this->fail('Expected InvalidArgumentException for invalid exchange_type');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                sprintf('Invalid exchange_type "%s".', $expectedDescription),
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('"1"', $exception->getMessage());
        }
    }

    public function testValidateOptionsReturnsFalseForBooleanExchangeType(): void
    {
        $parser = new DsnParser();
        $this->assertFalse($this->validateOptionsSuppressed($parser, [
            'host' => 'localhost',
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'vhost' => '/',
            'exchange' => 'my_exchange',
            'exchange_type' => true,
        ]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidExchangeTypeProvider(): iterable
    {
        $baseOptions = [
            'host' => 'localhost',
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'vhost' => '/',
            'exchange' => 'my_exchange',
        ];

        yield 'true' => [$baseOptions + ['exchange_type' => true], 'bool'];
        yield 'false' => [$baseOptions + ['exchange_type' => false], 'bool'];
        yield 'string' => [$baseOptions + ['exchange_type' => 'topci'], 'topci'];
    }

    public function testValidateOptionsReturnsTrueForValidExchangeType(): void
    {
        $parser = new DsnParser();
        $this->assertTrue($this->validateOptionsSuppressed($parser, [
            'host' => 'localhost',
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'vhost' => '/',
            'exchange' => 'my_exchange',
            'exchange_type' => 'fanout',
        ]));
    }

    /**
     * Calls validateOptions() while suppressing the E_USER_DEPRECATED
     * notice it emits (#342). Use this in tests that check the validation
     * result, not the deprecation itself.
     *
     * @param array<string, mixed> $options
     */
    private function validateOptionsSuppressed(DsnParser $parser, array $options): bool
    {
        set_error_handler(static fn(int $errno): bool => $errno === \E_USER_DEPRECATED);
        try {
            return $parser->validateOptions($options);
        } finally {
            restore_error_handler();
        }
    }

    public function testValidateOptionsEmitsDeprecation(): void
    {
        $parser = new DsnParser();

        $caught = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$caught): bool {
            if ($errno === \E_USER_DEPRECATED) {
                $caught = $errstr;
                return true;
            }
            return false;
        });

        try {
            $result = $parser->validateOptions([
                'host' => 'localhost',
                'port' => 5672,
                'user' => 'guest',
                'password' => 'guest',
                'vhost' => '/',
                'exchange' => 'my_exchange',
            ]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame('DsnParser::validateOptions() is deprecated and will be removed in 1.0. Validation now happens automatically in parse().', $caught);
        $this->assertTrue($result);
    }

    public function testQueryHostDoesNotOverrideAuthorityHost(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');
        $parser->parse('amqp-consoomer://guest:guest@realhost/%2f/my_exchange?host=evil');
    }

    public function testQueryPasswordDoesNotOverrideAuthorityPassword(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');
        $parser->parse('amqp-consoomer://guest:guest@realhost/%2f/my_exchange?password=secret');
    }

    public function testQueryPortDoesNotOverrideAuthorityPort(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');
        $parser->parse('amqp-consoomer://guest:guest@realhost/%2f/my_exchange?port=9999');
    }

    public function testQueryVhostDoesNotOverridePathVhost(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');
        $parser->parse('amqp-consoomer://guest:guest@realhost/%2f/my_exchange?vhost=evil');
    }

    public function testQueryExchangeDoesNotOverridePathExchange(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');
        $parser->parse('amqp-consoomer://guest:guest@realhost/%2f/my_exchange?exchange=evil');
    }

    public function testQueryUserDoesNotOverrideAuthorityUser(): void
    {
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');
        $parser->parse('amqp-consoomer://guest:guest@realhost/%2f/my_exchange?user=evil');
    }

    public function testNonReservedQueryKeyKeepsAuthorityHost(): void
    {
        $parser = new DsnParser();
        // A non-reserved query key must not trip the guard; the authority host wins.
        $result = $parser->parse('amqp-consoomer://guest:guest@realhost/%2f/my_exchange?heartbeat=60');

        $this->assertSame('realhost', $result['host']);
        $this->assertArrayHasKey('heartbeat', $result);
        $this->assertSame(60, $result['heartbeat']);
    }

    public function testDsnRefusesAllowInsecureVerifyInQuery(): void
    {
        // #361: allow_insecure_verify is a programmatic opt-in for ssl_verify=false.
        // It must NOT be settable from the DSN query string — a DSN is config-file /
        // env-var content and must not self-authorize a TLS verification downgrade.
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('allow_insecure_verify');
        $parser->parse('amqps-consoomer://guest:guest@localhost/%2f/my_exchange?ssl_verify=false&allow_insecure_verify=true');
    }

    public function testDsnRefusesAllowInsecureVerifyEvenWithoutSslVerify(): void
    {
        // The guard fires on the key alone, regardless of other params.
        $parser = new DsnParser();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('allow_insecure_verify');
        $parser->parse('amqps-consoomer://guest:guest@localhost/%2f/my_exchange?allow_insecure_verify=true');
    }
}
