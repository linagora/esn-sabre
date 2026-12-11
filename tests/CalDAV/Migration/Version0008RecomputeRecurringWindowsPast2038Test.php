<?php

namespace ESN\CalDAV\Migration;

use ESN\CalDAV\Backend\Service\CalendarDataNormalizer;
use ESN\Utils\Migration\MigrationRunner;
use MongoDB\Client;
use MongoDB\Database;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class Version0008RecomputeRecurringWindowsPast2038Test extends TestCase
{
    private Database $database;
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->database = (new Client(ESN_MONGO_SABREURI))->selectDatabase(ESN_MONGO_SABREDB . '_windows');
        $this->database->drop();
        // Only this migration runs.
        $this->database->db_version->insertOne(['_id' => 'schema', 'version' => 7]);
        $this->logs = new TestHandler();
    }

    protected function tearDown(): void
    {
        $this->database->drop();
    }

    private function event(string $dates): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:e\r\nDTSTAMP:20260101T000000Z\r\n" . $dates
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    public function testWindowsStoppedAt2038AreRecomputed(): void
    {
        $after2038 = $this->event("DTSTART:20400101T100000Z\r\nDTEND:20400101T110000Z\r\nRRULE:FREQ=DAILY;COUNT=10\r\n");
        $infinite = $this->event("DTSTART:20260105T080000Z\r\nDTEND:20260105T090000Z\r\nRRULE:FREQ=WEEKLY\r\n");
        $before2038 = $this->event("DTSTART:20260105T080000Z\r\nDTEND:20260105T090000Z\r\nRRULE:FREQ=DAILY;COUNT=2\r\n");
        $this->database->calendarobjects->insertMany([
            ['_id' => 1, 'componenttype' => 'VEVENT', 'recurring' => true, 'calendardata' => $after2038,
                'firstoccurence' => 2209024800, 'lastoccurence' => 2209024800, 'etag' => 'e1'],
            ['_id' => 2, 'componenttype' => 'VEVENT', 'recurring' => true, 'calendardata' => $infinite,
                'firstoccurence' => 1767600000, 'lastoccurence' => Version0008RecomputeRecurringWindowsPast2038::FORMER_CAP],
            // Out of the selection: left as stored.
            ['_id' => 3, 'componenttype' => 'VEVENT', 'recurring' => true, 'calendardata' => $before2038,
                'firstoccurence' => 1, 'lastoccurence' => 2],
            ['_id' => 4, 'componenttype' => 'VEVENT', 'recurring' => true, 'calendardata' => 'not a calendar',
                'firstoccurence' => 1, 'lastoccurence' => Version0008RecomputeRecurringWindowsPast2038::FORMER_CAP],
        ]);

        (new MigrationRunner($this->database, new Logger('MigrationTest', [$this->logs])))->run();

        $object = fn ($id) => $this->database->calendarobjects->findOne(['_id' => $id]);
        $this->assertSame(strtotime('20400101T100000Z'), $object(1)['firstoccurence']);
        $this->assertSame(strtotime('20400110T110000Z'), $object(1)['lastoccurence']);
        $this->assertSame('e1', $object(1)['etag']);
        $this->assertSame(strtotime(CalendarDataNormalizer::OPEN_END), $object(2)['lastoccurence']);
        $this->assertSame(2, $object(3)['lastoccurence']);
        $this->assertSame(Version0008RecomputeRecurringWindowsPast2038::FORMER_CAP, $object(4)['lastoccurence']);
        $this->assertSame(10, $this->database->db_version->findOne(['_id' => 'schema'])['version']);
        $this->assertTrue($this->logs->hasWarningThatContains('Skipping calendar object'));
        $this->assertFalse($this->logs->hasErrorRecords());
    }
}
