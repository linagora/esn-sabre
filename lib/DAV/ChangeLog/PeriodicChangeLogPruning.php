<?php

namespace ESN\DAV\ChangeLog;

use Psr\Log\LoggerInterface;

/**
 * Runs a change log pruning pass at startup, then again every interval, so that a long-running server keeps no change
 * much past its retention (at most retention + interval). A failed pass is logged and retried at the next interval:
 * MongoDB being briefly unreachable must not stop the pruning for the life of the container.
 */
class PeriodicChangeLogPruning
{
    private const SECONDS_PER_HOUR = 3600;

    /** @var callable fn(int $seconds): void */
    private $sleep;

    /** @var callable fn(string $message): string */
    private $redact;

    /**
     * @param callable|null $redact fn(string $message): string, removes the secrets an error message may quote
     * @param callable|null $sleep fn(int $seconds): void, defaults to sleep()
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        ?callable $redact = null,
        ?callable $sleep = null
    ) {
        $this->redact = $redact ?? fn(string $message) => $message;
        $this->sleep = $sleep ?? fn(int $seconds) => sleep($seconds);
    }

    /**
     * @param callable $pass fn(): void, one pruning pass of every change log
     * @param int $intervalInHours the delay between two passes; 0 or less runs a single pass
     * @param int|null $maxPasses stops after that many passes, null runs forever when an interval is set
     * @return bool whether the last pass succeeded
     */
    public function run(callable $pass, int $intervalInHours, ?int $maxPasses = null): bool
    {
        $succeeded = $this->runPass($pass);
        $passes = 1;
        while ($intervalInHours > 0 && ($maxPasses === null || $passes < $maxPasses)) {
            ($this->sleep)($intervalInHours * self::SECONDS_PER_HOUR);
            $succeeded = $this->runPass($pass);
            $passes++;
        }
        return $succeeded;
    }

    private function runPass(callable $pass): bool
    {
        try {
            $pass();
            return true;
        } catch (\Throwable $error) {
            $this->logger->error('Change log pruning failed', [
                'reason' => ($this->redact)($error->getMessage()),
                'error' => get_class($error),
                'error_code' => $error->getCode(),
            ]);
            return false;
        }
    }
}
