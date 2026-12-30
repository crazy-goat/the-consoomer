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

    /**
     * Programmatic bool options accept the same values as the DSN path
     * (validateDsnOption): true, false, 0 and 1, nothing else (#484).
     */
    public function testBoolOptionsAcceptOnlyTrueFalseZeroAndOne(): void
    {
        foreach (OptionValidator::OPTION_TYPES as $option => $kind) {
            if ($kind !== 'bool') {
                continue;
            }
            foreach ([true, false, 0, 1] as $value) {
                OptionValidator::validate([$option => $value]);
                OptionValidator::validateDsnOption($option, $value);
            }
            foreach ([2, 42, -1] as $value) {
                foreach (['validate', 'validateDsnOption'] as $entry) {
                    try {
                        if ($entry === 'validate') {
                            OptionValidator::validate([$option => $value]);
                        } else {
                            OptionValidator::validateDsnOption($option, $value);
                        }
                        $this->fail(sprintf('%s accepted %s => %d', $entry, $option, $value));
                    } catch (\InvalidArgumentException $e) {
                        $this->assertStringContainsString(sprintf('"%s" must be a boolean', $option), $e->getMessage());
                    }
                }
            }
        }
    }

    public function testBoolLikeOptionsKeepTheirAcceptedValues(): void
    {
        foreach (OptionValidator::OPTION_TYPES as $option => $kind) {
            if ($kind !== 'bool_like') {
                continue;
            }
            foreach ([true, false, 0, 1, 'true', 'false', 'yes', 'no', 'on', 'off'] as $value) {
                OptionValidator::validate([$option => $value]);
            }
            try {
                OptionValidator::validate([$option => 2]);
                $this->fail(sprintf('validate accepted %s => 2', $option));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString(sprintf('"%s" must be a boolean', $option), $e->getMessage());
            }
        }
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
