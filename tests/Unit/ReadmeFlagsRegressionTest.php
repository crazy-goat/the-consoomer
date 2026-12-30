<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\Unit;

use CrazyGoat\TheConsoomer\OptionValidator;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for #451: every documented exchange/queue flag example must
 * pass OptionValidator::requireFlags(), and the README must name the flags it
 * refuses.
 */
class ReadmeFlagsRegressionTest extends TestCase
{
    public function testDocumentedFlagExamplesPassValidation(): void
    {
        $readme = file_get_contents(__DIR__ . '/../../README.md');
        self::assertIsString($readme);

        $documentedRows = [];
        foreach (explode("\n", $readme) as $line) {
            if (!preg_match('/^\|\s*`(exchange_flags|queue_flags)`\s*\|(.+)\|/', $line, $matches)) {
                continue;
            }

            preg_match_all('/`(AMQP_[A-Z_]+)`/', $matches[2], $examples);
            self::assertNotEmpty($examples[1], sprintf('README row for %s has no AMQP flag example', $matches[1]));

            foreach ($examples[1] as $flagName) {
                $flag = constant($flagName);
                self::assertIsInt($flag);
                self::assertSame($flag, OptionValidator::requireFlags($matches[1], $flag));
                self::assertSame(
                    0,
                    $flag & (OptionValidator::FORBIDDEN_FLAGS | \AMQP_PASSIVE),
                    'Documented flag example must not be forbidden or turn declaration into a passive existence check',
                );
                $documentedRows[] = $matches[1];
            }
        }

        self::assertSame(['exchange_flags', 'queue_flags'], $documentedRows);
    }

    public function testReadmeStatesForbiddenFlagsAreRefused(): void
    {
        $readme = file_get_contents(__DIR__ . '/../../README.md');
        self::assertIsString($readme);

        self::assertMatchesRegularExpression(
            '/`AMQP_EXCLUSIVE` and `AMQP_AUTODELETE` are refused/',
            $readme,
        );
        self::assertStringContainsString('`AMQP_PASSIVE` turns declaration into an existence check', $readme);
    }
}
