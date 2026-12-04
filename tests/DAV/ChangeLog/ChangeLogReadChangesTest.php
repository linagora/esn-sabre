<?php

namespace ESN\DAV\ChangeLog;

use PHPUnit\Framework\TestCase;

class ChangeLogReadChangesTest extends TestCase
{
    function testWithoutLimitAllChangesCarryTheCurrentToken()
    {
        $this->assertSame(
            ['syncToken' => 4, 'added' => ['a', 'c'], 'modified' => [], 'deleted' => ['b']],
            $this->read([[1, 'a', 1], [2, 'b', 1], [3, 'b', 3], [3, 'c', 1]], null, 4)
        );
    }

    function testAPageHoldingEveryChangeCarriesTheCurrentToken()
    {
        $this->assertSame(
            ['syncToken' => 3, 'added' => ['a', 'b'], 'modified' => [], 'deleted' => []],
            $this->read([[1, 'a', 1], [2, 'b', 1]], 2, 3)
        );
    }

    function testATruncatedPageResumesAtTheFirstChangeLeftOut()
    {
        $this->assertSame(
            ['syncToken' => 3, 'result_truncated' => true, 'added' => ['a', 'b'], 'modified' => [], 'deleted' => []],
            $this->read([[1, 'a', 1], [2, 'b', 1], [3, 'c', 1], [4, 'd', 1]], 2, 5)
        );
    }

    function testATruncatedPageKeepsTheRowsOfATokenTogether()
    {
        $this->assertSame(
            ['syncToken' => 2, 'result_truncated' => true, 'added' => ['a'], 'modified' => [], 'deleted' => []],
            $this->read([[1, 'a', 1], [2, 'b', 1], [2, 'c', 1], [3, 'd', 1]], 2, 4)
        );
    }

    function testAPageThatCannotBeSplitIsAnsweredWhole()
    {
        $this->assertSame(
            ['syncToken' => 3, 'added' => ['a', 'b', 'c'], 'modified' => [], 'deleted' => []],
            $this->read([[2, 'a', 1], [2, 'b', 1], [2, 'c', 1]], 2, 3)
        );
    }

    private function read(array $rows, $limit, int $currentToken): array
    {
        $rows = array_map(fn($row) => ['synctoken' => $row[0], 'uri' => $row[1], 'operation' => $row[2]], $rows);

        return ChangeLog::readChangesSince(
            fn($pageLimit) => $pageLimit ? array_slice($rows, 0, $pageLimit) : $rows,
            $limit,
            $currentToken
        );
    }
}
