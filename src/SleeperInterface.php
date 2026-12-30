<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer;

/**
 * Sleeps for a requested number of microseconds.
 *
 * Separating the sleep call from ConnectionRetry lets tests observe the
 * computed retry delays without relying on wall-clock time (#423).
 */
interface SleeperInterface
{
    /**
     * Pause execution for the given number of microseconds.
     */
    public function sleep(int $microseconds): void;
}
