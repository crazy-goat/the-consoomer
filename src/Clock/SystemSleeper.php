<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer\Clock;

use CrazyGoat\TheConsoomer\SleeperInterface;

/**
 * Production sleeper backed by usleep().
 */
final class SystemSleeper implements SleeperInterface
{
    /**
     * {@inheritdoc}
     */
    public function sleep(int $microseconds): void
    {
        usleep($microseconds);
    }
}
