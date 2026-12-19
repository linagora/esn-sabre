<?php

namespace ESN\CalDAV\Schedule;

use Sabre\VObject\Reader;

class OrganizerOccurrencesTest extends \PHPUnit\Framework\TestCase {

    private function occurrences(array ...$vevents): OrganizerOccurrences {
        $lines = array_map(
            fn(array $vevent) => array_merge(['BEGIN:VEVENT', 'UID:series', 'DTSTAMP:20260101T000000Z'], $vevent, ['END:VEVENT']),
            $vevents
        );

        return new OrganizerOccurrences(Reader::read(implode("\r\n", array_merge(
            ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Test//Test//EN'],
            array_merge(...$lines),
            ['END:VCALENDAR', '']
        ))));
    }

    private function generated(OrganizerOccurrences $occurrences, string ...$instants): array {
        return array_map(fn(string $instant) => $occurrences->masterGeneratesOccurrenceAt(strtotime($instant)), $instants);
    }

    function testOccurrencesAreFoundInAnyOrder() {
        $occurrences = $this->occurrences(['DTSTART:20270101T100000Z', 'RRULE:FREQ=DAILY;COUNT=5', 'EXDATE:20270103T100000Z']);

        $this->assertSame(
            [true, true, false, false, true, false, false, true],
            $this->generated($occurrences,
                '2027-01-04T10:00:00Z', '2027-01-01T10:00:00Z', '2027-01-03T10:00:00Z', '2027-01-02T11:00:00Z',
                '2027-01-05T10:00:00Z', '2027-01-06T10:00:00Z', '2026-12-31T10:00:00Z', '2027-01-02T10:00:00Z')
        );
    }

    function testOccurrencesBeforeTheRecurrenceLimitAreStillFoundAfterALookupBeyondIt() {
        $occurrences = $this->occurrences(['DTSTART:20270101T100000Z', 'RRULE:FREQ=DAILY']);

        $this->assertSame([true, false, true, false],
            $this->generated($occurrences, '2027-01-02T10:00:00Z', '2099-01-01T10:00:00Z', '2027-02-01T10:00:00Z', '2099-01-02T10:00:00Z'));
    }

    function testACalendarWithoutMasterGeneratesNothing() {
        $occurrences = $this->occurrences(['RECURRENCE-ID:20270102T100000Z', 'DTSTART:20270102T100000Z']);

        $this->assertSame([false], $this->generated($occurrences, '2027-01-02T10:00:00Z'));
        $this->assertTrue($occurrences->hasExceptionWithRecurrenceTimestamp(strtotime('2027-01-02T10:00:00Z')));
    }

    function testExceptionsAreLookedUpByRecurrenceIdAndByStart() {
        $occurrences = $this->occurrences(
            ['DTSTART:20270101T100000Z', 'RRULE:FREQ=DAILY;COUNT=9'],
            ['RECURRENCE-ID:20270102T100000Z', 'DTSTART:20270102T120000Z', 'SUMMARY:moved'],
            ['RECURRENCE-ID:20270103T100000Z', 'DTSTART:20270104T150000Z'],
            ['RECURRENCE-ID:20270104T100000Z', 'DTSTART:20270104T150000Z']
        );

        $this->assertTrue($occurrences->hasExceptionWithRecurrenceTimestamp(strtotime('2027-01-03T10:00:00Z')));
        $this->assertFalse($occurrences->hasExceptionWithRecurrenceTimestamp(strtotime('2027-01-01T10:00:00Z')));
        $this->assertSame('moved', (string)$occurrences->findSingleExceptionByStartTimestamp(strtotime('2027-01-02T12:00:00Z'))->SUMMARY);
        $this->assertNull($occurrences->findSingleExceptionByStartTimestamp(strtotime('2027-01-04T15:00:00Z')), 'two overrides start then');
        $this->assertNull($occurrences->findSingleExceptionByStartTimestamp(strtotime('2027-01-01T10:00:00Z')), 'the master is not an override');
    }
}
