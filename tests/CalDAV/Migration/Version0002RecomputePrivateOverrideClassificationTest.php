<?php

namespace ESN\CalDAV\Migration;

use ESN\Utils\Migration\MigrationRunner;
use MongoDB\Client;
use MongoDB\Database;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class Version0002RecomputePrivateOverrideClassificationTest extends TestCase
{
    private Database $database;
    private TestHandler $logs;
    private Logger $logger;

    protected function setUp(): void
    {
        $this->database = (new Client(ESN_MONGO_SABREURI))->selectDatabase(ESN_MONGO_SABREDB . '_classification');
        $this->database->drop();
        $this->logs = new TestHandler();
        $this->logger = new Logger('MigrationTest', [$this->logs]);
    }

    protected function tearDown(): void
    {
        $this->database->drop();
    }

    private function series(string $masterClass, string $overrideClass, ?string $overrideClassLine = null): string
    {
        $overrideClassLine ??= "CLASS:$overrideClass";
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:s\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20260101T090000Z\r\n"
            . "RRULE:FREQ=WEEKLY;COUNT=3\r\nCLASS:$masterClass\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:s\r\nDTSTAMP:20260101T000000Z\r\nRECURRENCE-ID:20260108T090000Z\r\n"
            . "DTSTART:20260108T090000Z\r\n$overrideClassLine\r\nSUMMARY:Doctor\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n";
    }

    public function testPrivateOverrideOfPublicSeriesBecomesPrivate(): void
    {
        $this->database->calendarobjects->insertMany([
            ['_id' => 1, 'calendardata' => $this->series('PUBLIC', 'PRIVATE'), 'classification' => 'PUBLIC', 'etag' => 'e1'],
            ['_id' => 2, 'calendardata' => $this->series('PUBLIC', 'Confidential'), 'classification' => null, 'etag' => 'e2'],
            ['_id' => 3, 'calendardata' => $this->series('PUBLIC', 'PUBLIC'), 'classification' => 'PUBLIC', 'etag' => 'e3'],
            ['_id' => 4, 'calendardata' => $this->series('PRIVATE', 'PUBLIC'), 'classification' => 'PRIVATE', 'etag' => 'e4'],
            ['_id' => 5, 'calendardata' => "CLASS:PRIVATE\r\nnot a calendar", 'classification' => null, 'etag' => 'e5'],
        ]);

        (new MigrationRunner($this->database, $this->logger))->run();

        $classification = fn ($id) => $this->database->calendarobjects->findOne(['_id' => $id])['classification'];
        $this->assertSame('PRIVATE', $classification(1));
        $this->assertSame('CONFIDENTIAL', $classification(2));
        $this->assertSame('PUBLIC', $classification(3));
        $this->assertSame('PRIVATE', $classification(4));
        $this->assertNull($classification(5));
        $this->assertSame('e1', $this->database->calendarobjects->findOne(['_id' => 1])['etag']);
        $this->assertSame(8, $this->database->db_version->findOne(['_id' => 'schema'])['version']);
        $this->assertTrue($this->logs->hasWarningThatContains('Skipping calendar object'));
        $this->assertFalse($this->logs->hasErrorRecords());
    }

    public function testPrivateOverrideWrittenByAnOlderReplicaAfterVersion2IsRepairedByVersion5(): void
    {
        // Version 2 already ran on the first upgraded replica, then a replica still on the older code
        // stored the CLASS of the first component only
        $this->database->db_version->insertOne(['_id' => 'schema', 'version' => 4]);
        $this->database->calendarobjects->insertOne(
            ['_id' => 1, 'calendardata' => $this->series('PUBLIC', 'PRIVATE'), 'classification' => 'PUBLIC', 'etag' => 'e1']
        );

        (new MigrationRunner($this->database, $this->logger))->run();

        $this->assertSame('PRIVATE', $this->database->calendarobjects->findOne(['_id' => 1])['classification']);
        $this->assertSame(8, $this->database->db_version->findOne(['_id' => 'schema'])['version']);
        $this->assertTrue($this->logs->hasInfoThatContains('Database migration starting'));
        $this->assertFalse($this->logs->hasErrorRecords());
    }

    public static function privateClassLinesTheParserReads(): array
    {
        return [
            'value folded' => ["CLASS:PRIV\r\n ATE", 'PRIVATE'],
            'name folded' => ["CL\r\n\tASS:CONFIDENTIAL", 'CONFIDENTIAL'],
            'folded before the colon' => ["CLASS\r\n :PRIVATE", 'PRIVATE'],
            'group prefix' => ['grp.CLASS:PRIVATE', 'PRIVATE'],
            'quoted parameter holding a colon' => ['CLASS;X-P="a:b":PRIVATE', 'PRIVATE'],
        ];
    }

    #[DataProvider('privateClassLinesTheParserReads')]
    public function testPrivateOverrideIsFoundWhateverTheShapeOfItsClassLine(string $classLine, string $expected): void
    {
        $this->database->calendarobjects->insertOne(
            ['_id' => 1, 'calendardata' => $this->series('PUBLIC', '', $classLine), 'classification' => 'PUBLIC', 'etag' => 'e1']
        );

        (new MigrationRunner($this->database, $this->logger))->run();

        $this->assertSame($expected, $this->database->calendarobjects->findOne(['_id' => 1])['classification']);
    }

    public function testLooseClassLineLeftPublicByVersion5IsRepairedByVersion8(): void
    {
        $this->database->db_version->insertOne(['_id' => 'schema', 'version' => 7]);
        $this->database->calendarobjects->insertOne(
            ['_id' => 1, 'calendardata' => $this->series('PUBLIC', '', 'grp.CLASS:PRIVATE'), 'classification' => 'PUBLIC', 'etag' => 'e1']
        );

        (new MigrationRunner($this->database, $this->logger))->run();

        $this->assertSame('PRIVATE', $this->database->calendarobjects->findOne(['_id' => 1])['classification']);
        $this->assertSame(8, $this->database->db_version->findOne(['_id' => 'schema'])['version']);
    }
}
