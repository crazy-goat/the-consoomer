<?php

declare(strict_types=1);

namespace CrazyGoat\TheConsoomer;

use CrazyGoat\TheConsoomer\Clock\SystemClock;
use CrazyGoat\TheConsoomer\Clock\SystemSleeper;
use CrazyGoat\TheConsoomer\Exception\CircuitBreakerOpenException;
use CrazyGoat\TheConsoomer\Exception\RetryExhaustedException;
use CrazyGoat\TheConsoomer\Exception\UnexpectedOperationException;
use Psr\Log\LoggerInterface;

/**
 * Retry mechanism with exponential backoff, jitter, and circuit breaker support.
 *
 * Provides resilient retry logic for AMQP operations with configurable:
 * - Retry count and delay
 * - Exponential backoff
 * - Random jitter to prevent thundering herd
 * - Circuit breaker pattern for failure isolation
 */
final class ConnectionRetry implements ConnectionRetryInterface
{
    /** Jitter variation factor - 25% of delay is used as max variation range */
    public const JITTER_VARIATION_FACTOR = 0.25;

    /** AMQP reply codes that indicate permanent failures - should not retry */
    private const PERMANENT_FAILURE_CODES = [403, 404, 405, 406];

    /**
     * Symbolic AMQP reply-code names, as they appear in broker error messages.
     *
     * ext-amqp does not reliably put the reply code in `getCode()` (it is often
     * `0` or a librabbitmq errno), so a permanent `NOT_FOUND`/`PRECONDITION_FAILED`
     * may only be visible in the message text (#285).
     */
    private const PERMANENT_FAILURE_KEYWORDS = [
        'ACCESS_REFUSED' => 403,
        'NOT_FOUND' => 404,
        'RESOURCE_LOCKED' => 405,
        'PRECONDITION_FAILED' => 406,
    ];

    /**
     * Determines if an AMQP exception represents a permanent (non-retryable) failure.
     *
     * Connection-level exceptions (AMQPConnectionException, AMQPChannelException)
     * are considered transient — a reconnect may resolve them.
     *
     * Resource-level exceptions (AMQPQueueException, AMQPExchangeException) are
     * **not** blanket-classified as permanent (#285): ext-amqp raises
     * `AMQPQueueException("Consumer timeout exceed")` for a plain read timeout,
     * which is transient, so a queue/exchange error is permanent only when an
     * AMQP reply code proving it (403/404/405/406, from `getCode()` or the
     * message text) is present. Everything else defaults to retryable.
     *
     * For generic AMQPException the reply code is resolved the same way.
     */
    private function isPermanentFailure(\AMQPException $exception): bool
    {
        if ($exception instanceof \AMQPConnectionException || $exception instanceof \AMQPChannelException) {
            return false;
        }

        $replyCode = $this->extractReplyCode($exception);

        return $replyCode !== null && in_array($replyCode, self::PERMANENT_FAILURE_CODES, true);
    }

    /**
     * Extracts an AMQP reply code from an exception, if one can be determined.
     *
     * Prefers `getCode()` when it is a positive value, then falls back to the
     * symbolic reply-code name or an `error: NNN`/`code NNN` fragment in the
     * message. Returns null when no reply code can be established — the caller
     * then treats the failure as transient (#285).
     */
    private function extractReplyCode(\AMQPException $exception): ?int
    {
        $code = $exception->getCode();
        if ($code > 0) {
            return $code;
        }

        $message = $exception->getMessage();

        if (preg_match('/\b(ACCESS_REFUSED|NOT_FOUND|RESOURCE_LOCKED|PRECONDITION_FAILED)\b/', $message, $matches) === 1) {
            return self::PERMANENT_FAILURE_KEYWORDS[$matches[1]];
        }

        if (preg_match('/(?:error|code)[:\s]+(\d{3})\b/i', $message, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    private ?CircuitBreaker $circuitBreaker = null;
    private readonly RetryMetrics $metrics;

    /**
     * @param int                    $maxAttempts                       Maximum number of execution attempts (including the first, minimum: 1)
     * @param int                    $retryDelay                        Base delay between retries in microseconds
     * @param bool                   $retryBackoff                      Enable exponential backoff
     * @param int                    $retryMaxDelay                     Maximum delay cap in microseconds
     * @param bool                   $retryJitter                       Enable random jitter
     * @param bool                   $retryCircuitBreaker               Enable circuit breaker
     * @param int                    $retryCircuitBreakerThreshold      Failures before circuit opens
     * @param int                    $retryCircuitBreakerTimeout        Seconds circuit stays open
     * @param int                    $retryCircuitBreakerSuccessThreshold Successes to close circuit
     * @param LoggerInterface|null   $logger                            Logger instance
     * @param ClockInterface|null    $clock                             Clock for time tracking
     * @param SleeperInterface       $sleeper                           Sleeper for retry delays
     */
    public function __construct(
        private readonly int $maxAttempts = 3,
        private readonly int $retryDelay = 100000,
        private readonly bool $retryBackoff = false,
        private readonly int $retryMaxDelay = 30000000,
        private readonly bool $retryJitter = true,
        private readonly bool $retryCircuitBreaker = false,
        private readonly int $retryCircuitBreakerThreshold = 10,
        private readonly int $retryCircuitBreakerTimeout = 60,
        private readonly int $retryCircuitBreakerSuccessThreshold = 2,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ClockInterface $clock = new SystemClock(),
        private readonly SleeperInterface $sleeper = new SystemSleeper(),
    ) {
        if ($this->maxAttempts < 1) {
            throw new \InvalidArgumentException(sprintf(
                'maxAttempts must be at least 1, %d given',
                $this->maxAttempts,
            ));
        }

        // A negative base or cap makes the jitter range invalid
        // (random_int(min > max) throws ValueError) — reject it at
        // construction instead of crashing on the first retry (#282).
        if ($this->retryDelay < 0) {
            throw new \InvalidArgumentException(sprintf(
                'retryDelay must not be negative, %d given',
                $this->retryDelay,
            ));
        }

        if ($this->retryMaxDelay < 0) {
            throw new \InvalidArgumentException(sprintf(
                'retryMaxDelay must not be negative, %d given',
                $this->retryMaxDelay,
            ));
        }

        $this->metrics = new RetryMetrics();

        if ($this->retryCircuitBreaker) {
            $this->circuitBreaker = new CircuitBreaker(
                $this->retryCircuitBreakerThreshold,
                $this->retryCircuitBreakerTimeout,
                $this->retryCircuitBreakerSuccessThreshold,
                $this->logger,
                $this->clock,
            );
        }
    }

    /**
     * {@inheritdoc}
     *
     * @template T
     * @param callable(): T $operation Operation to execute with retry
     * @return T
     * @throws CircuitBreakerOpenException    When circuit breaker is open
     * @throws RetryExhaustedException        When all retry attempts fail
     * @throws UnexpectedOperationException   When non-AMQP exception occurs
     * @throws \AMQPException                 When permanent AMQP failure occurs
     */
    public function withRetry(callable $operation): mixed
    {
        if ($this->retryCircuitBreaker && $this->circuitBreaker instanceof \CrazyGoat\TheConsoomer\CircuitBreaker) {
            // acquire() (not isAvailable()) is the mutating execution-path call:
            // it performs the OPEN→HALF_OPEN transition once the timeout
            // elapsed, so observability polling cannot trigger it (#252).
            if (!$this->circuitBreaker->acquire()) {
                $this->logger?->error('Circuit breaker is open, rejecting operation');
                $this->metrics->recordCircuitBreakerOpen();
                $this->metrics->recordFailedOperation();
                throw new CircuitBreakerOpenException('Circuit breaker is open');
            }

            if ($this->circuitBreaker->getState() === CircuitState::HALF_OPEN) {
                return $this->executeHalfOpenProbe($operation);
            }
        }

        $attempt = 0;
        $lastException = null;

        while ($attempt < $this->maxAttempts) {
            $this->metrics->recordAttempt();

            try {
                $result = $operation();

                if ($this->retryCircuitBreaker && $this->circuitBreaker instanceof \CrazyGoat\TheConsoomer\CircuitBreaker) {
                    $this->circuitBreaker->recordSuccess();
                }

                if ($attempt > 0) {
                    $this->metrics->recordSuccess();
                }

                $this->metrics->recordSuccessfulOperation();

                return $result;
            } catch (\AMQPException $exception) {
                if ($this->isPermanentFailure($exception)) {
                    $this->metrics->recordFailure();
                    $this->metrics->recordFailedOperation();
                    $this->logger?->warning('Permanent AMQP failure, not retrying', [
                        'code' => $exception->getCode(),
                        'type' => $exception::class,
                        'error' => $exception->getMessage(),
                    ]);
                    throw $exception;
                }

                $lastException = $exception;
                $attempt++;

                if ($attempt >= $this->maxAttempts) {
                    break;
                }

                $delay = $this->calculateDelay($attempt);
                $this->logger?->error('Retry attempt failed', [
                    'attempt' => $attempt,
                    'max_attempts' => $this->maxAttempts,
                    'delay' => $delay,
                    'error' => $exception->getMessage(),
                ]);

                $this->sleeper->sleep($delay);
            } catch (\Throwable $exception) {
                $this->logger?->warning('Non-AMQP exception during retry', [
                    'error' => $exception->getMessage(),
                ]);
                $this->metrics->recordFailedOperation();
                throw UnexpectedOperationException::fromPrevious($exception);
            }
        }

        $this->metrics->recordFailure();
        $this->metrics->recordFailedOperation();

        if ($this->retryCircuitBreaker && $this->circuitBreaker instanceof \CrazyGoat\TheConsoomer\CircuitBreaker) {
            $this->circuitBreaker->recordFailure();
        }

        $this->logger?->error('Retry failed after max attempts', [
            'max_attempts' => $this->maxAttempts,
            'error' => $lastException->getMessage(),
        ]);

        // The constructor rejects maxAttempts < 1, so the loop above always runs
        // at least once and can only be left with an AMQPException recorded: the
        // Throwable branch converts every other failure into an
        // UnexpectedOperationException before it can reach this point.
        throw RetryExhaustedException::fromPrevious($lastException);
    }

    /**
     * {@inheritdoc}
     */
    public function isCircuitOpen(): bool
    {
        if (!$this->circuitBreaker instanceof \CrazyGoat\TheConsoomer\CircuitBreaker) {
            return false;
        }

        return !$this->circuitBreaker->isAvailable();
    }

    /**
     * {@inheritdoc}
     */
    public function getState(): CircuitState
    {
        if (!$this->circuitBreaker instanceof \CrazyGoat\TheConsoomer\CircuitBreaker) {
            return CircuitState::CLOSED;
        }

        return $this->circuitBreaker->getState();
    }

    /**
     * {@inheritdoc}
     */
    public function getMetrics(): RetryMetrics
    {
        return $this->metrics;
    }

    /**
     * {@inheritdoc}
     */
    public function reset(): void
    {
        $this->circuitBreaker?->reset();
        $this->metrics->reset();
    }

    /**
     * Executes operation exactly once as a half-open probe.
     *
     * In half-open state, no retry loop is used — exactly one attempt is made
     * and the result is recorded directly to the circuit breaker.
     *
     * @template T
     * @param callable(): T $operation Operation to execute
     * @return T
     * @throws \AMQPException When a transient AMQP operation fails (breaker is re-opened)
     * @throws \AMQPException When a permanent AMQP failure occurs (circuit stays HALF_OPEN, probing paused for the circuit timeout)
     * @throws UnexpectedOperationException When non-AMQP exception occurs
     */
    private function executeHalfOpenProbe(callable $operation): mixed
    {
        $this->metrics->recordAttempt();

        try {
            $result = $operation();

            $this->circuitBreaker?->recordSuccess();
            $this->metrics->recordSuccessfulOperation();

            return $result;
        } catch (\AMQPException $exception) {
            // Issue #355: align with the closed path — a permanent failure
            // (e.g. missing queue/exchange) is an application-level error,
            // not broker unhealthiness, so it must neither re-open the
            // circuit nor count toward it. The state stays HALF_OPEN; the
            // next operation probes again.
            if ($this->isPermanentFailure($exception)) {
                // #357: stay HALF_OPEN but pause probing for `timeout` seconds,
                // so a deterministic failure does not hit the broker on every call.
                $this->circuitBreaker?->recordPermanentProbeFailure();
                $this->metrics->recordFailure();
                $this->metrics->recordFailedOperation();

                $this->logger?->warning('Permanent AMQP failure during half-open probe, probing paused', [
                    'code' => $exception->getCode(),
                    'type' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);

                throw $exception;
            }

            $this->circuitBreaker?->recordFailure();
            $this->metrics->recordFailure();
            $this->metrics->recordFailedOperation();

            $this->logger?->warning('Half-open probe failed, circuit re-opening', [
                'code' => $exception->getCode(),
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        } catch (\Throwable $exception) {
            $this->logger?->warning('Non-AMQP exception during half-open probe', [
                'error' => $exception->getMessage(),
            ]);

            throw UnexpectedOperationException::fromPrevious($exception);
        }
    }

    /**
     * Calculates delay between retry attempts with optional backoff and jitter.
     *
     * @param int $attempt Current attempt number (1-based)
     * @return int Delay in microseconds
     */
    private function calculateDelay(int $attempt): int
    {
        // The exponential term is computed in floating point after bounding the
        // exponent, then clamped to retry_max_delay *before* it can overflow
        // PHP_INT_MAX and leak a float / garbage into the jitter computation
        // (#209). The base and cap are non-negative (validated in the
        // constructor, #282).
        if ($this->retryBackoff) {
            $exponent = min(max(0, $attempt - 1), 62);
            $delay = (int) min((float) $this->retryDelay * (2 ** $exponent), (float) $this->retryMaxDelay);
        } else {
            $delay = min($this->retryDelay, $this->retryMaxDelay);
        }

        if ($this->retryJitter) {
            // $delay is a non-negative int here, so the variation is too and
            // random_int() can never receive min > max (#282).
            $variation = max(0, (int) ($delay * self::JITTER_VARIATION_FACTOR));
            $delay += random_int(-$variation, $variation);
        }

        return max(0, min($delay, $this->retryMaxDelay));
    }
}
