<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Tests\Unit\Clock;

use CrazyGoat\TheConsoomer\SleeperInterface;

/**
 * Records requested sleep durations without actually sleeping.
 */
final class RecordingSleeper implements SleeperInterface
{
    /** @var list<int> */
    private array $delays = [];

    public function sleep(int $microseconds): void
    {
        $this->delays[] = $microseconds;
    }

    /** @return list<int> */
    public function delays(): array
    {
        return $this->delays;
    }
}
