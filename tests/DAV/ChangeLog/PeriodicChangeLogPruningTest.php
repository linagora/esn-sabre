<?php

namespace ESN\DAV\ChangeLog;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class PeriodicChangeLogPruningTest extends TestCase
{
    private TestHandler $logs;
    private array $sleeps = [];
    private int $passes = 0;
    private PeriodicChangeLogPruning $pruning;

    protected function setUp(): void
    {
        $this->logs = new TestHandler();
        $this->pruning = new PeriodicChangeLogPruning(
            new Logger('PeriodicChangeLogPruningTest', [$this->logs]),
            fn(string $message) => str_replace('secret', '***', $message),
            function (int $seconds) {
                $this->sleeps[] = $seconds;
            }
        );
    }

    public function testNoIntervalRunsASinglePass(): void
    {
        $this->assertTrue($this->pruning->run($this->countingPass(), 0));

        $this->assertSame(1, $this->passes);
        $this->assertSame([], $this->sleeps);
    }

    public function testIntervalPrunesAgainAfterEachDelay(): void
    {
        $this->assertTrue($this->pruning->run($this->countingPass(), 24, 3));

        $this->assertSame(3, $this->passes);
        $this->assertSame([86400, 86400], $this->sleeps);
    }

    public function testFailedPassIsLoggedAndRetriedAtTheNextInterval(): void
    {
        $pass = function () {
            $this->passes++;
            if ($this->passes === 1) {
                throw new \RuntimeException('MongoDB unreachable at mongodb://user:secret@mongo');
            }
        };

        $this->assertTrue($this->pruning->run($pass, 1, 2));

        $this->assertSame(2, $this->passes);
        $this->assertTrue($this->logs->hasErrorThatContains('Change log pruning failed'));
        $reason = $this->logs->getRecords()[0]['context']['reason'];
        $this->assertStringNotContainsString('secret', $reason);
    }

    public function testFailedSinglePassReportsTheFailure(): void
    {
        $this->assertFalse($this->pruning->run(fn() => throw new \RuntimeException('boom'), 0));
    }

    private function countingPass(): callable
    {
        return function () {
            $this->passes++;
        };
    }
}
