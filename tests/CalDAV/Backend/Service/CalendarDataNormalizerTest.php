<?php

namespace ESN\CalDAV\Backend\Service;

use PHPUnit\Framework\TestCase;
use Sabre\DAV\Exception\BadRequest;

/**
 * The stored first/last occurrence window is what the backend uses to discard
 * objects before post-filtering time-range queries: it must always cover every
 * instance the event generates.
 */
class CalendarDataNormalizerTest extends TestCase {
    private $normalizer;

    protected function setUp(): void {
        $this->normalizer = new CalendarDataNormalizer();
    }

    function testDurationShouldExtendLastOccurrence() {
        $data = $this->normalizer->getDenormalizedData($this->eventWith([
            'DTSTART:20260101T100000Z',
            'DURATION:PT1H'
        ]));

        $this->assertSame(strtotime('2026-01-01T10:00:00Z'), $data['firstOccurence']);
        $this->assertSame(strtotime('2026-01-01T11:00:00Z'), $data['lastOccurence']);
    }

    function testPeriodDtStartShouldBeRejected() {
        $this->assertRejected([
            'DTSTART;VALUE=PERIOD:20260101T100000Z/20260101T110000Z'
        ]);
    }

    function testPeriodDtEndShouldBeRejected() {
        $this->assertRejected([
            'DTSTART:20260101T100000Z',
            'DTEND;VALUE=PERIOD:20260101T100000Z/20260101T110000Z'
        ]);
    }

    function testPeriodDtEndOfRecurringEventShouldBeRejected() {
        $this->assertRejected([
            'DTSTART:20260101T100000Z',
            'DTEND;VALUE=PERIOD:20260101T100000Z/20260101T110000Z',
            'RRULE:FREQ=DAILY;COUNT=3'
        ]);
    }

    function testMissingDtStartShouldBeRejected() {
        $this->assertRejected([
            'DTEND:20260101T110000Z'
        ]);
    }

    function testEmptyDurationShouldBeRejected() {
        $this->assertRejected([
            'DTSTART:20260101T100000Z',
            'DURATION:'
        ]);
    }

    function testInvalidDurationShouldBeRejected() {
        $this->assertRejected([
            'DTSTART:20260101T100000Z',
            'DURATION:one hour'
        ]);
    }

    private function assertRejected(array $dateLines): void {
        $this->expectException(BadRequest::class);

        $this->normalizer->getDenormalizedData($this->eventWith($dateLines));
    }

    private function eventWith(array $dateLines): string {
        return implode("\r\n", array_merge([
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//test//EN',
            'BEGIN:VEVENT',
            'UID:event-1',
            'DTSTAMP:20260101T000000Z'
        ], $dateLines, [
            'END:VEVENT',
            'END:VCALENDAR'
        ])) . "\r\n";
    }

    private function denormalize(string $vevent): array {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example//EN\r\n"
             . $vevent
             . "END:VCALENDAR\r\n";

        return (new CalendarDataNormalizer())->getDenormalizedData($ics);
    }

    public function testNegativeDurationDoesNotInvertOccurrenceWindow(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:neg\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260515T090000Z\r\nDURATION:-PT1H\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20260515T090000Z'), $d['firstOccurence']);
        $this->assertGreaterThanOrEqual($d['firstOccurence'], $d['lastOccurence']);
    }

    public function testNegativeDurationRecurringEventCoversLastInstanceStart(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:neg-rrule\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260515T090000Z\r\nDURATION:-PT1H\r\nRRULE:FREQ=DAILY;COUNT=3\r\nEND:VEVENT\r\n");

        $this->assertGreaterThanOrEqual(strtotime('20260517T090000Z'), $d['lastOccurence']);
    }

    public function testRdateInstancesAreCoveredByLastOccurrence(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:r\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260515T090000Z\r\nDTEND:20260515T100000Z\r\n"
            . "RDATE:20260520T090000Z,20260601T090000Z\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20260515T090000Z'), $d['firstOccurence']);
        $this->assertEquals(strtotime('20260601T100000Z'), $d['lastOccurence']);
    }

    public function testRdateBeforeDtStartShouldLowerFirstOccurrence(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:rdate\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260601T090000Z\r\nDURATION:PT1H\r\nRRULE:FREQ=DAILY;COUNT=2\r\n"
            . "RDATE:20260520T090000Z\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20260520T090000Z'), $d['firstOccurence']);
        $this->assertEquals(strtotime('20260602T100000Z'), $d['lastOccurence']);
    }

    public function testRdatePeriodBeforeDtStartShouldLowerFirstOccurrence(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:rdate\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260601T090000Z\r\nDURATION:PT1H\r\nRRULE:FREQ=DAILY;COUNT=2\r\n"
            . "RDATE;VALUE=PERIOD:20260520T090000Z/PT1H\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20260520T090000Z'), $d['firstOccurence']);
    }

    public function testRdateOnlyBeforeDtStartShouldLowerFirstOccurrence(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:rdate\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260601T090000Z\r\nDTEND:20260601T100000Z\r\n"
            . "RDATE:20260701T090000Z,20260520T090000Z\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20260520T090000Z'), $d['firstOccurence']);
        $this->assertEquals(strtotime('20260701T100000Z'), $d['lastOccurence']);
    }

    public function testExcludedDtStartKeepsDtStartAsFirstOccurrence(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:ex\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260601T090000Z\r\nDTEND:20260601T100000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\n"
            . "EXDATE:20260601T090000Z\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20260601T090000Z'), $d['firstOccurence']);
    }

    public function testInfiniteRuleStartingAfterMaxDateKeepsWindowOrdered(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:far\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20400101T090000Z\r\nDTEND:20400101T100000Z\r\nRRULE:FREQ=DAILY\r\nEND:VEVENT\r\n");

        $this->assertGreaterThanOrEqual($d['firstOccurence'], $d['lastOccurence']);
    }

    public static function seriesStartingAfter2038(): array {
        return [
            'COUNT' => ['FREQ=DAILY;COUNT=10', '20400110T110000Z'],
            'infinite' => ['FREQ=DAILY', CalendarDataNormalizer::OPEN_END],
            'UNTIL' => ['FREQ=DAILY;UNTIL=20400110T100000Z', '20400110T110000Z'],
            'walked' => ['FREQ=MONTHLY;BYMONTHDAY=1,15;COUNT=4', '20400215T110000Z'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('seriesStartingAfter2038')]
    public function testSeriesStartingAfter2038CoversItsLaterInstances(string $rule, string $lastEnd): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:far\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20400101T100000Z\r\nDTEND:20400101T110000Z\r\nRRULE:$rule\r\nEND:VEVENT\r\n");

        $this->assertSame(strtotime('20400101T100000Z'), $d['firstOccurence']);
        $this->assertSame(strtotime($lastEnd), $d['lastOccurence']);
    }

    public static function seriesReachingTheYear9999(): array {
        return [
            'UNTIL' => ["DTSTART;VALUE=DATE:99991201\r\nRRULE:FREQ=DAILY;UNTIL=99991231\r\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('seriesReachingTheYear9999')]
    public function testWindowNeverEndsAfterTheOpenEnd(string $dates): void {
        $log = ini_set('error_log', '/dev/null');
        try {
            $d = $this->denormalize("BEGIN:VEVENT\r\nUID:far\r\nDTSTAMP:20260101T000000Z\r\n" . $dates . "END:VEVENT\r\n");
        } finally {
            ini_set('error_log', $log);
        }

        $this->assertLessThanOrEqual(strtotime(CalendarDataNormalizer::OPEN_END), $d['lastOccurence']);
        $this->assertGreaterThan(strtotime('99990101T000000Z'), $d['lastOccurence']);
    }

    public function testInfiniteSeriesCrossing2038StaysInLaterRanges(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:weekly\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\nRRULE:FREQ=WEEKLY\r\nEND:VEVENT\r\n");

        $this->assertGreaterThan(strtotime('20500101T000000Z'), $d['lastOccurence']);
    }

    public function testSimpleEventWindowIsUnchanged(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:simple\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260515T090000Z\r\nDTEND:20260515T100000Z\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20260515T090000Z'), $d['firstOccurence']);
        $this->assertEquals(strtotime('20260515T100000Z'), $d['lastOccurence']);
    }

    public function testOverrideOwnRruleDoesNotExtendLastOccurrence(): void {
        $d = $this->denormalize(
            "BEGIN:VEVENT\r\nUID:o\r\nDTSTAMP:20250101T000000Z\r\n"
            . "DTSTART:20250101T100000Z\r\nDTEND:20250101T110000Z\r\nRRULE:FREQ=DAILY;COUNT=2\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:o\r\nDTSTAMP:20250101T000000Z\r\nRECURRENCE-ID:20250101T100000Z\r\n"
            . "DTSTART:20250105T140000Z\r\nDTEND:20250105T150000Z\r\nRRULE:FREQ=DAILY;COUNT=2\r\nEND:VEVENT\r\n");

        // An override is a single instance (RFC 4791 9.6.5): Sabre's post-filter
        // ignores its own RRULE, so its window stops at its own DTEND.
        $this->assertEquals(strtotime('20250101T100000Z'), $d['firstOccurence']);
        $this->assertEquals(strtotime('20250105T150000Z'), $d['lastOccurence']);
    }

    public function testOverrideOwnRdateDoesNotExtendLastOccurrence(): void {
        $d = $this->denormalize(
            "BEGIN:VEVENT\r\nUID:o\r\nDTSTAMP:20250101T000000Z\r\n"
            . "DTSTART:20250101T100000Z\r\nDTEND:20250101T110000Z\r\nRRULE:FREQ=DAILY;COUNT=2\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:o\r\nDTSTAMP:20250101T000000Z\r\nRECURRENCE-ID:20250101T100000Z\r\n"
            . "DTSTART:20250105T140000Z\r\nDTEND:20250105T150000Z\r\nRDATE:20250106T140000Z\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20250101T100000Z'), $d['firstOccurence']);
        $this->assertEquals(strtotime('20250105T150000Z'), $d['lastOccurence']);
    }

    public function testInstanceMovedLaterByOverrideIsCoveredByLastOccurrence(): void {
        $d = $this->denormalize(
            "BEGIN:VEVENT\r\nUID:m\r\nDTSTAMP:20250101T000000Z\r\n"
            . "DTSTART:20250101T100000Z\r\nDTEND:20250101T110000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:m\r\nDTSTAMP:20250101T000000Z\r\nRECURRENCE-ID:20250103T100000Z\r\n"
            . "DTSTART:20250110T140000Z\r\nDTEND:20250110T150000Z\r\nEND:VEVENT\r\n");

        $this->assertEquals(strtotime('20250101T100000Z'), $d['firstOccurence']);
        $this->assertEquals(strtotime('20250110T150000Z'), $d['lastOccurence']);
    }

    /**
     * Expands the single VEVENT of $vevent and checks that the stored window
     * covers every instance, returning the stored window.
     */
    private function assertWindowCoversEveryInstance(string $vevent): array {
        $d = $this->denormalize($vevent);

        $this->assertGreaterThanOrEqual($this->walkedEnd($vevent), $d['lastOccurence']);

        return $d;
    }

    /**
     * The latest start or end of the instances of the single VEVENT of $vevent.
     */
    private function walkedEnd(string $vevent): int {
        $vcal = \Sabre\VObject\Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example//EN\r\n"
            . $vevent . "END:VCALENDAR\r\n");

        $lastEnd = 0;
        $cap = \Sabre\VObject\Settings::$maxRecurrences;
        \Sabre\VObject\Settings::$maxRecurrences = -1;
        try {
            $it = new \Sabre\VObject\Recur\EventIterator($vcal->VEVENT);
            for (; $it->valid(); $it->next()) {
                $lastEnd = max($lastEnd, $it->getDtStart()->getTimestamp(), $it->getDtEnd()->getTimestamp());
            }
        } finally {
            \Sabre\VObject\Settings::$maxRecurrences = $cap;
        }

        return $lastEnd;
    }

    public function testUntilBoundedSeriesEndsAtUntilPlusItsDuration(): void {
        $d = $this->assertWindowCoversEveryInstance("BEGIN:VEVENT\r\nUID:standup\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\n"
            . "RRULE:FREQ=DAILY;UNTIL=20371231T080000Z\r\nEND:VEVENT\r\n");

        // Beyond Settings::$maxRecurrences: the walk would give up
        $this->assertSame(strtotime('20371231T081500Z'), $d['lastOccurence']);
    }

    public function testUntilBoundedSeriesBeyond2038EndsAtUntilPlusItsDuration(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:far\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\n"
            . "RRULE:FREQ=MONTHLY;UNTIL=20991231T080000Z\r\nEND:VEVENT\r\n");

        $this->assertSame(strtotime('20991231T081500Z'), $d['lastOccurence']);
    }

    public function testUntilBeforeDtStartStillCoversTheFirstInstance(): void {
        $d = $this->assertWindowCoversEveryInstance("BEGIN:VEVENT\r\nUID:early\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260601T090000Z\r\nDTEND:20260601T100000Z\r\n"
            . "RRULE:FREQ=DAILY;UNTIL=20260101T000000Z\r\nEND:VEVENT\r\n");

        $this->assertSame(strtotime('20260601T100000Z'), $d['lastOccurence']);
    }

    public function testUntilBoundedSeriesWithANegativeDurationCoversItsLastStart(): void {
        $this->assertWindowCoversEveryInstance("BEGIN:VEVENT\r\nUID:neg\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260515T090000Z\r\nDURATION:-PT1H\r\n"
            . "RRULE:FREQ=DAILY;UNTIL=20260520T090000Z\r\nEND:VEVENT\r\n");
    }

    public static function untilBoundedSeries(): array {
        return [
            'local time across DST' => ["DTSTART;TZID=Europe/Paris:20260105T090000\r\nDTEND;TZID=Europe/Paris:20260105T091500\r\n"
                . "RRULE:FREQ=DAILY;UNTIL=20261231T080000Z\r\n"],
            'DATE UNTIL on a local time' => ["DTSTART;TZID=America/New_York:20260105T220000\r\nDTEND;TZID=America/New_York:20260105T230000\r\n"
                . "RRULE:FREQ=WEEKLY;UNTIL=20261228\r\n"],
            'floating' => ["DTSTART:20260105T233000\r\nDTEND:20260106T003000\r\nRRULE:FREQ=DAILY;UNTIL=20260131T233000\r\n"],
            'all-day' => ["DTSTART;VALUE=DATE:20260105\r\nRRULE:FREQ=WEEKLY;UNTIL=20261228\r\n"],
            'with EXDATE' => ["DTSTART:20260105T090000Z\r\nDTEND:20260105T100000Z\r\nRRULE:FREQ=DAILY;UNTIL=20260110T090000Z\r\n"
                . "EXDATE:20260110T090000Z\r\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('untilBoundedSeries')]
    public function testUntilBoundedSeriesWindowCoversEveryInstance(string $dates): void {
        $this->assertWindowCoversEveryInstance("BEGIN:VEVENT\r\nUID:u\r\nDTSTAMP:20260101T000000Z\r\n"
            . $dates . "END:VEVENT\r\n");
    }

    public function testCountAboveTheExpansionLimitIsOpenEnded(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:count\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\n"
            . "RRULE:FREQ=HOURLY;COUNT=" . (\Sabre\VObject\Settings::$maxRecurrences + 1) . "\r\nEND:VEVENT\r\n");

        $this->assertSame(strtotime(CalendarDataNormalizer::OPEN_END), $d['lastOccurence']);
    }

    public static function denseSeriesWithTheLimitDisabled(): array {
        return [
            'huge COUNT' => ['RRULE:FREQ=HOURLY;COUNT=922337203685477583'],
            'two UNTIL rules' => ["RRULE:FREQ=HOURLY;UNTIL=20371231T000000\r\nRRULE:FREQ=HOURLY;UNTIL=20371231T000000"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('denseSeriesWithTheLimitDisabled')]
    public function testUnlimitedRecurrencesShouldNotWalkADenseSeriesInstanceByInstance(string $rule): void {
        $cap = \Sabre\VObject\Settings::$maxRecurrences;
        \Sabre\VObject\Settings::$maxRecurrences = -1;
        try {
            $started = microtime(true);
            $d = $this->denormalize("BEGIN:VEVENT\r\nUID:dense\r\nDTSTAMP:20260101T000000Z\r\n"
                . "DTSTART:10150206T100000\r\n" . $rule . "\r\nEND:VEVENT\r\n");

            $this->assertLessThan(2, microtime(true) - $started);
            $this->assertSame(strtotime(CalendarDataNormalizer::OPEN_END), $d['lastOccurence']);
        } finally {
            \Sabre\VObject\Settings::$maxRecurrences = $cap;
        }
    }

    public static function walkBudgetBoundary(): array {
        // Two RRULEs: no COUNT shortcut, the instances are walked.
        return [
            'within the budget' => [3500, '20260422T000000Z'],
            'beyond the budget' => [3501, CalendarDataNormalizer::OPEN_END],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('walkBudgetBoundary')]
    public function testUnlimitedRecurrencesWalkAtMostTheDefaultLimit(int $count, string $expectedEnd): void {
        $cap = \Sabre\VObject\Settings::$maxRecurrences;
        \Sabre\VObject\Settings::$maxRecurrences = -1;
        try {
            $rule = "RRULE:FREQ=HOURLY;COUNT=" . $count . "\r\n";
            $d = $this->denormalize("BEGIN:VEVENT\r\nUID:edge\r\nDTSTAMP:20260101T000000Z\r\n"
                . "DTSTART:20251127T040000Z\r\nDTEND:20251127T050000Z\r\n" . $rule . $rule . "END:VEVENT\r\n");

            $this->assertSame(strtotime($expectedEnd), $d['lastOccurence']);
        } finally {
            \Sabre\VObject\Settings::$maxRecurrences = $cap;
        }
    }

    public function testUnlimitedRecurrencesStillEndAShortSeriesAtItsLastInstance(): void {
        $cap = \Sabre\VObject\Settings::$maxRecurrences;
        \Sabre\VObject\Settings::$maxRecurrences = -1;
        try {
            $d = $this->denormalize("BEGIN:VEVENT\r\nUID:count\r\nDTSTAMP:20260101T000000Z\r\n"
                . "DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\n"
                . "RRULE:FREQ=DAILY;COUNT=10\r\nEND:VEVENT\r\n");

            $this->assertSame(strtotime('20260114T081500Z'), $d['lastOccurence']);
        } finally {
            \Sabre\VObject\Settings::$maxRecurrences = $cap;
        }
    }

    public function testCountWithinTheExpansionLimitStillEndsAtItsLastInstance(): void {
        $d = $this->assertWindowCoversEveryInstance("BEGIN:VEVENT\r\nUID:count\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=10\r\nEND:VEVENT\r\n");

        $this->assertSame(strtotime('20260114T081500Z'), $d['lastOccurence']);
    }

    public static function countBoundedSeries(): array {
        return [
            'daily' => ["DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\nRRULE:FREQ=DAILY;COUNT=3000\r\n"],
            'daily with INTERVAL' => ["DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\nRRULE:FREQ=DAILY;INTERVAL=3;COUNT=40\r\n"],
            'daily across DST' => ["DTSTART;TZID=Europe/Paris:20260301T023000\r\nDTEND;TZID=Europe/Paris:20260301T033000\r\n"
                . "RRULE:FREQ=DAILY;COUNT=60\r\n"],
            'daily floating' => ["DTSTART:20260105T233000\r\nDTEND:20260106T003000\r\nRRULE:FREQ=DAILY;COUNT=20\r\n"],
            'daily all-day' => ["DTSTART;VALUE=DATE:20260105\r\nRRULE:FREQ=DAILY;COUNT=20\r\n"],
            'daily with EXDATE on its first instance' => ["DTSTART:20260105T080000Z\r\nDTEND:20260105T090000Z\r\n"
                . "RRULE:FREQ=DAILY;COUNT=5\r\nEXDATE:20260105T080000Z\r\n"],
            'daily with a negative duration' => ["DTSTART:20260515T090000Z\r\nDURATION:-PT1H\r\nRRULE:FREQ=DAILY;COUNT=3\r\n"],
            'single instance' => ["DTSTART:20260105T080000Z\r\nDTEND:20260105T090000Z\r\nRRULE:FREQ=WEEKLY;COUNT=1\r\n"],
            'weekly' => ["DTSTART:20260105T080000Z\r\nDTEND:20260105T090000Z\r\nRRULE:FREQ=WEEKLY;COUNT=12\r\n"],
            'weekly on a BYDAY' => ["DTSTART;TZID=Europe/Paris:20260105T090000\r\nDTEND;TZID=Europe/Paris:20260105T100000\r\n"
                . "RRULE:FREQ=WEEKLY;BYDAY=MO;COUNT=12\r\nEXDATE;TZID=Europe/Paris:20260112T090000\r\n"],
            'weekly on several days across DST' => ["DTSTART;TZID=America/New_York:20260302T220000\r\n"
                . "DTEND;TZID=America/New_York:20260302T230000\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,WE,FR;COUNT=10\r\n"],
            'weekly with INTERVAL and WKST' => ["DTSTART:20260105T080000Z\r\nDTEND:20260105T090000Z\r\n"
                . "RRULE:FREQ=WEEKLY;INTERVAL=2;WKST=SU;BYDAY=TU,TH,SU;COUNT=8\r\n"],
            'weekly starting off BYDAY' => ["DTSTART:20260109T080000Z\r\nDTEND:20260109T090000Z\r\n"
                . "RRULE:FREQ=WEEKLY;BYDAY=MO,TU;COUNT=7\r\n"],
            'weekly starting on the last BYDAY of its week' => ["DTSTART:20260107T080000Z\r\nDTEND:20260107T090000Z\r\n"
                . "RRULE:FREQ=WEEKLY;BYDAY=MO,WE;COUNT=6\r\n"],
            'weekly with EXDATE on its first instance' => ["DTSTART:20260107T080000Z\r\nDTEND:20260107T090000Z\r\n"
                . "RRULE:FREQ=WEEKLY;BYDAY=MO,WE,FR;COUNT=7\r\nEXDATE:20260107T080000Z\r\n"],
            'weekly all-day' =>["DTSTART;VALUE=DATE:20260105\r\nRRULE:FREQ=WEEKLY;BYDAY=SA,SU;COUNT=9\r\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('countBoundedSeries')]
    public function testCountBoundedSeriesWindowEndsWithinAWeekAfterItsLastInstance(string $dates): void {
        $vevent = "BEGIN:VEVENT\r\nUID:c\r\nDTSTAMP:20260101T000000Z\r\n" . $dates . "END:VEVENT\r\n";

        $lastOccurence = $this->denormalize($vevent)['lastOccurence'];
        $walkedEnd = $this->walkedEnd($vevent);

        $this->assertGreaterThanOrEqual($walkedEnd, $lastOccurence);
        $this->assertLessThanOrEqual($walkedEnd + 8 * 86400, $lastOccurence);
    }

    public function testZonedWeeklyCountSeriesIsBoundedWithoutWalkingItsInstances(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:weekly\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART;TZID=Europe/Paris:20260105T090000\r\nDTEND;TZID=Europe/Paris:20260105T100000\r\n"
            . "RRULE:FREQ=WEEKLY;BYDAY=MO;COUNT=12\r\nEND:VEVENT\r\n");

        // Last instance on 2026-03-23 10:00 Paris (09:00 UTC), plus the day of slack
        $this->assertSame(strtotime('20260324T090000Z'), $d['lastOccurence']);
    }

    public static function weeklyRules(): array {
        $byDays = ['', ';BYDAY=MO', ';BYDAY=SU,WE', ';BYDAY=FR,TU,SA', ';BYDAY=MO,TU,WE,TH,FR,SA,SU'];
        $weekStarts = ['', ';WKST=SU', ';WKST=WE'];

        return array_merge(...array_map(
            fn (string $byDay) => array_combine(
                array_map(fn (string $weekStart) => 'WEEKLY' . $byDay . $weekStart, $weekStarts),
                array_map(fn (string $weekStart) => ['FREQ=WEEKLY' . $byDay . $weekStart], $weekStarts)
            ),
            $byDays
        ));
    }

    /**
     * An UTC series is bounded exactly, whatever its first day and its week.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('weeklyRules')]
    public function testUtcWeeklyCountSeriesEndsAtItsLastInstance(string $rule): void {
        foreach (range(5, 11) as $startDay) {
            foreach (range(1, 3) as $interval) {
                foreach (range(1, 9) as $count) {
                    $vevent = "BEGIN:VEVENT\r\nUID:w\r\nDTSTAMP:20260101T000000Z\r\n"
                        . sprintf("DTSTART:202601%02dT080000Z\r\nDURATION:PT1H\r\n", $startDay)
                        . "RRULE:" . $rule . ";INTERVAL=" . $interval . ";COUNT=" . $count . "\r\nEND:VEVENT\r\n";

                    $this->assertSame($this->walkedEnd($vevent), $this->denormalize($vevent)['lastOccurence'], $vevent);
                }
            }
        }
    }

    public static function countSeriesThatMaySkipPeriods(): array {
        return [
            'monthly' => ['FREQ=MONTHLY;BYMONTHDAY=31;COUNT=5'],
            'ordinal BYDAY' => ['FREQ=MONTHLY;BYDAY=1MO;COUNT=5'],
            'daily with BYDAY' => ['FREQ=DAILY;BYDAY=MO;COUNT=5'],
            'weekly with BYSETPOS' => ['FREQ=WEEKLY;BYDAY=MO,TU;BYSETPOS=1;COUNT=5'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('countSeriesThatMaySkipPeriods')]
    public function testCountSeriesThatMaySkipPeriodsEndAtTheirLastInstance(string $rule): void {
        $vevent = "BEGIN:VEVENT\r\nUID:c\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T080000Z\r\nDTEND:20260105T090000Z\r\nRRULE:" . $rule . "\r\nEND:VEVENT\r\n";

        $this->assertSame($this->walkedEnd($vevent), $this->denormalize($vevent)['lastOccurence']);
    }

    public function testCountBoundedSeriesBeyondTheYear9999IsOpenEnded(): void {
        $d = $this->denormalize("BEGIN:VEVENT\r\nUID:far\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T080000Z\r\nDTEND:20260105T081500Z\r\n"
            . "RRULE:FREQ=WEEKLY;INTERVAL=999999999;COUNT=3\r\nEND:VEVENT\r\n");

        $this->assertSame(strtotime(CalendarDataNormalizer::OPEN_END), $d['lastOccurence']);
    }

    public function testUnexpandableRuleFallsBackToDtStartAndAnOpenEndedWindow(): void {
        $log = ini_set('error_log', '/dev/null');
        try {
            $d = $this->denormalize("BEGIN:VEVENT\r\nUID:bad\r\nDTSTAMP:20260101T000000Z\r\n"
                . "DTSTART:20260601T090000Z\r\nDTEND:20260601T100000Z\r\n"
                . "RRULE:FREQ=DAILY;COUNT=2\r\nEXDATE:20260601T090000Z,20260602T090000Z\r\nEND:VEVENT\r\n");
        } finally {
            ini_set('error_log', $log);
        }

        // Every instance is excluded: the iterator cannot be built
        $this->assertSame(strtotime('20260601T090000Z'), $d['firstOccurence']);
        $this->assertSame(strtotime(CalendarDataNormalizer::OPEN_END), $d['lastOccurence']);
    }

    private const PUBLIC_MASTER = "BEGIN:VEVENT\r\nUID:c\r\nDTSTAMP:20250101T000000Z\r\n"
        . "DTSTART:20250101T100000Z\r\nDTEND:20250101T110000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nCLASS:PUBLIC\r\nEND:VEVENT\r\n";

    private static function override(string $class): string {
        return "BEGIN:VEVENT\r\nUID:c\r\nDTSTAMP:20250101T000000Z\r\nRECURRENCE-ID:20250102T100000Z\r\n"
            . "DTSTART:20250102T100000Z\r\nDTEND:20250102T110000Z\r\nCLASS:$class\r\nSUMMARY:Doctor\r\nEND:VEVENT\r\n";
    }

    public static function privateOverrideOrders(): array {
        return [
            'private override after public master' => [self::PUBLIC_MASTER . self::override('PRIVATE'), 'PRIVATE'],
            'private override before public master' => [self::override('PRIVATE') . self::PUBLIC_MASTER, 'PRIVATE'],
            'confidential override after public master' => [self::PUBLIC_MASTER . self::override('confidential'), 'CONFIDENTIAL'],
            'padded private override after public master' => [self::PUBLIC_MASTER . self::override(' PRIVATE '), 'PRIVATE'],
            'padded private override alone' => [self::override(" private\t"), 'PRIVATE'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateOverrideOrders')]
    public function testPrivateOverrideMakesTheObjectPrivate(string $vevents, string $expected): void {
        $this->assertSame($expected, $this->denormalize($vevents)['classification']);
    }

    public function testPrivateEventAfterPublicTodoMakesTheObjectPrivate(): void {
        $todo = "BEGIN:VTODO\r\nUID:t\r\nDTSTAMP:20250101T000000Z\r\nCLASS:PUBLIC\r\nEND:VTODO\r\n";

        $this->assertSame('PRIVATE', $this->denormalize($todo . self::override('PRIVATE'))['classification']);
    }

    public function testOverrideWithAnUnrecognisedClassMakesTheObjectPrivate(): void {
        $this->assertSame('X-PERSONAL', $this->denormalize(self::PUBLIC_MASTER . self::override('X-PERSONAL'))['classification']);
    }

    public function testPublicSeriesKeepsItsClassification(): void {
        $this->assertSame('PUBLIC', $this->denormalize(self::PUBLIC_MASTER . self::override('PUBLIC'))['classification']);
    }

    public function testClassificationIsNullWithoutClass(): void {
        $this->assertNull($this->denormalize("BEGIN:VEVENT\r\nUID:n\r\nDTSTAMP:20250101T000000Z\r\n"
            . "DTSTART:20250101T100000Z\r\nEND:VEVENT\r\n")['classification']);
    }

    public function testSingleEventIsNotRecurring(): void {
        $this->assertFalse($this->denormalize("BEGIN:VEVENT\r\nUID:s\r\nDTSTAMP:20250101T000000Z\r\n"
            . "DTSTART:20250101T100000Z\r\nDTEND:20250101T110000Z\r\nEND:VEVENT\r\n")['recurring']);
    }

    public function testLoneOverrideIsNotRecurring(): void {
        $this->assertFalse($this->denormalize("BEGIN:VEVENT\r\nUID:o\r\nDTSTAMP:20250101T000000Z\r\n"
            . "RECURRENCE-ID:20250101T100000Z\r\nDTSTART:20250101T140000Z\r\nEND:VEVENT\r\n")['recurring']);
    }

    public function testRruleIsRecurring(): void {
        $this->assertTrue($this->denormalize("BEGIN:VEVENT\r\nUID:r\r\nDTSTAMP:20250101T000000Z\r\n"
            . "DTSTART:20250101T100000Z\r\nRRULE:FREQ=DAILY;COUNT=2\r\nEND:VEVENT\r\n")['recurring']);
    }

    public function testRdateIsRecurring(): void {
        $this->assertTrue($this->denormalize("BEGIN:VEVENT\r\nUID:r\r\nDTSTAMP:20250101T000000Z\r\n"
            . "DTSTART:20250101T100000Z\r\nRDATE:20250105T100000Z\r\nEND:VEVENT\r\n")['recurring']);
    }

    public function testSeveralEventsAreRecurring(): void {
        // Detached instances without their master: the stored range is their hull
        $this->assertTrue($this->denormalize(
            "BEGIN:VEVENT\r\nUID:d\r\nDTSTAMP:20250101T000000Z\r\nRECURRENCE-ID:20250101T100000Z\r\n"
            . "DTSTART:20250101T100000Z\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:d\r\nDTSTAMP:20250101T000000Z\r\nRECURRENCE-ID:20250108T100000Z\r\n"
            . "DTSTART:20250108T100000Z\r\nEND:VEVENT\r\n")['recurring']);
    }
}
