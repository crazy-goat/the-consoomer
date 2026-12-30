<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\Unit;

use CrazyGoat\TheConsoomer\AmqpTransportFactory;
use CrazyGoat\TheConsoomer\DsnParser;
use CrazyGoat\TheConsoomer\InfrastructureSetup;
use CrazyGoat\TheConsoomer\OptionValidator;
use CrazyGoat\TheConsoomer\Receiver;
use PHPUnit\Framework\TestCase;

/**
 * Drift guards for the single source of truth of option types and forbidden
 * flags (#450). Adding a second type list or forbidden-bit constant to any of
 * the consumers fails these tests.
 */
class OptionValidatorTest extends TestCase
{
    private const DUPLICATED_CONSTANTS = [
        'OPTION_TYPES',
        'INT_OPTIONS',
        'FLOAT_OPTIONS',
        'BOOL_OPTIONS',
        'FORBIDDEN_FLAGS',
    ];

    public function testForbiddenFlagsMatchAmqpBits(): void
    {
        $constant = (new \ReflectionClass(OptionValidator::class))->getReflectionConstant('FORBIDDEN_FLAGS');
        $this->assertInstanceOf(\ReflectionClassConstant::class, $constant);
        $this->assertSame(\AMQP_EXCLUSIVE | \AMQP_AUTODELETE, $constant->getValue());
    }

    /**
     * @dataProvider consumerClasses
     * @param class-string $class
     */
    public function testConsumersDoNotDuplicateOptionMapsOrForbiddenFlags(string $class): void
    {
        $reflection = new \ReflectionClass($class);
        foreach (self::DUPLICATED_CONSTANTS as $name) {
            $this->assertFalse(
                $reflection->hasConstant($name),
                sprintf('%s must not redeclare %s; use OptionValidator instead.', $class, $name),
            );
        }
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function consumerClasses(): iterable
    {
        yield 'AmqpTransportFactory' => [AmqpTransportFactory::class];
        yield 'DsnParser' => [DsnParser::class];
        yield 'InfrastructureSetup' => [InfrastructureSetup::class];
        yield 'Receiver' => [Receiver::class];
    }

    public function testOptionTypesKindsAreKnown(): void
    {
        $kinds = [
            'string', 'int', 'number', 'bool', 'bool_like', 'flags',
            'exchange_type', 'string_list', 'argument_table', 'queues', 'delay', 'exchange_bindings',
        ];

        foreach (OptionValidator::OPTION_TYPES as $option => $kind) {
            $this->assertContains($kind, $kinds, sprintf('Unknown kind for option "%s".', $option));
        }
    }
}
