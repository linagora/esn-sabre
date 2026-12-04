<?php

namespace ESN\JSON\CalDAV;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

class NonRecurringEventNormalizerTest extends TestCase {

    private const PARIS_TIMEZONE = [
        'BEGIN:VTIMEZONE',
        'TZID:Europe/Paris',
        'BEGIN:STANDARD',
        'DTSTART:19701025T030000',
        'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU',
        'TZOFFSETFROM:+0200',
        'TZOFFSETTO:+0100',
        'END:STANDARD',
        'BEGIN:DAYLIGHT',
        'DTSTART:19700329T020000',
        'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU',
        'TZOFFSETFROM:+0100',
        'TZOFFSETTO:+0200',
        'END:DAYLIGHT',
        'END:VTIMEZONE',
    ];

    private NonRecurringEventNormalizer $normalizer;

    protected function setUp(): void {
        $this->normalizer = new NonRecurringEventNormalizer();
    }

    public static function nonRecurringObjects(): array {
        return [
            'zoned event' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:zoned',
                'DTSTAMP:20261101T080000Z',
                'DTSTART;TZID=Europe/Paris:20261110T100000',
                'DTEND;TZID=Europe/Paris:20261110T110000',
                'SUMMARY:Zoned',
                'END:VEVENT',
            ])],
            'utc event' => [self::calendar([], [
                'BEGIN:VEVENT',
                'UID:utc',
                'DTSTAMP:20261101T080000Z',
                'DTSTART:20261110T100000Z',
                'DTEND:20261110T110000Z',
                'END:VEVENT',
            ])],
            'calendar property named VEVENT (#973)' => [self::calendar([], [
                'BEGIN:VEVENT',
                'UID:utc',
                'DTSTAMP:20261101T080000Z',
                'DTSTART:20261110T100000Z',
                'DTEND:20261110T110000Z',
                'END:VEVENT',
                'VEVENT:x',
            ])],
            'floating event' => [self::calendar([], [
                'BEGIN:VEVENT',
                'UID:floating',
                'DTSTART:20261110T100000',
                'DURATION:PT1H',
                'END:VEVENT',
            ])],
            'all-day event' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:all-day',
                'DTSTART;VALUE=DATE:20261110',
                'DTEND;VALUE=DATE:20261111',
                'END:VEVENT',
            ])],
            'zoned event with alarms and attendee' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:alarm',
                'DTSTART;TZID=Europe/Paris:20261110T100000',
                'DTEND;TZID=Europe/Paris:20261110T110000',
                'ORGANIZER:mailto:organizer@example.com',
                'ATTENDEE;PARTSTAT=ACCEPTED:mailto:attendee@example.com',
                'BEGIN:VALARM',
                'ACTION:DISPLAY',
                'TRIGGER;VALUE=DATE-TIME:20261110T080000Z',
                'END:VALARM',
                'BEGIN:VALARM',
                'ACTION:DISPLAY',
                'TRIGGER:-PT15M',
                'END:VALARM',
                'END:VEVENT',
            ])],
            'end before start' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:inverted-end',
                'DTSTART;TZID=Europe/Paris:20261110T100000',
                'DTEND;TZID=Europe/Paris:20261110T090000',
                'SUMMARY:After DTEND',
                'END:VEVENT',
            ])],
            'negative duration' => [self::calendar([], [
                'BEGIN:VEVENT',
                'UID:inverted-duration',
                'DTSTART:20261110T100000Z',
                'DURATION:-PT1H',
                'END:VEVENT',
            ])],
            'all-day event ending before it starts' => [self::calendar([], [
                'BEGIN:VEVENT',
                'UID:inverted-all-day',
                'DTSTART;VALUE=DATE:20261110',
                'DTEND;VALUE=DATE:20261109',
                'END:VEVENT',
            ])],
            'date-time end before an all-day start' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:inverted-mixed',
                'DTSTART;VALUE=DATE:20261110',
                'DTEND;TZID=Europe/Paris:20261109T230000',
                'END:VEVENT',
            ])],
            'all-day event without end on the last day of the range' => [self::calendar([], [
                'BEGIN:VEVENT',
                'UID:last-day',
                'DTSTART;VALUE=DATE:20261130',
                'END:VEVENT',
            ])],
            'event overlapping the start of the range' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:overlapping',
                'DTSTART;TZID=Europe/Paris:20261031T230000',
                'DTEND;TZID=Europe/Paris:20261101T020000',
                'END:VEVENT',
            ])],
            'events ending at the start of the range' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:ending-at-start',
                'DTSTART;TZID=Europe/Paris:20261031T230000',
                'DTEND;TZID=Europe/Paris:20261101T010000',
                'END:VEVENT',
                'BEGIN:VEVENT',
                'UID:lasting-until-start',
                'DTSTART:20261031T230000Z',
                'DURATION:PT1H',
                'END:VEVENT',
                'BEGIN:VEVENT',
                'UID:ending-before-it-starts-before-the-range',
                'DTSTART:20261031T230000Z',
                'DTEND:20261031T220000Z',
                'END:VEVENT',
            ])],
            'event out of range' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:out-of-range',
                'DTSTART;TZID=Europe/Paris:20261210T100000',
                'DTEND;TZID=Europe/Paris:20261210T110000',
                'END:VEVENT',
            ])],
            'events in and out of range with a todo' => [self::calendar(self::PARIS_TIMEZONE, [
                'BEGIN:VEVENT',
                'UID:out',
                'DTSTART:20261210T100000Z',
                'END:VEVENT',
                'BEGIN:VTODO',
                'UID:todo',
                'END:VTODO',
                'BEGIN:VEVENT',
                'UID:in',
                'DTSTART;TZID=Europe/Paris:20261110T100000',
                'END:VEVENT',
            ])],
            'without CALSCALE nor PRODID, with METHOD' => [implode("\r\n", [
                'BEGIN:VCALENDAR',
                'METHOD:REQUEST',
                'VERSION:2.0',
                'X-WR-CALNAME:Name',
                'BEGIN:VEVENT',
                'UID:no-calscale',
                'DTSTART:20261110T100000Z',
                'END:VEVENT',
                'END:VCALENDAR',
            ]) . "\r\n"],
        ];
    }

    #[DataProvider('nonRecurringObjects')]
    public function testNormalizeGivesTheJCalOfExpand(string $ics): void {
        $start = new \DateTime('2026-11-01T00:00:00Z');
        $end = new \DateTime('2026-12-01T00:00:00Z');
        $expanded = Reader::read($ics)->expand($start, $end);

        $vObject = Reader::read($ics);
        $this->assertTrue($this->normalizer->supports($vObject));

        $this->assertJCalEquals($expanded, $this->normalizer->normalize($vObject, $start, $end));
    }

    public function testNormalizeAcceptsARangeInAnotherZone(): void {
        $ics = self::calendar(self::PARIS_TIMEZONE, [
            'BEGIN:VEVENT',
            'UID:edge',
            'DTSTART;TZID=Europe/Paris:20261101T003000',
            'DTEND;TZID=Europe/Paris:20261101T013000',
            'END:VEVENT',
        ]);
        $start = new \DateTime('2026-11-01T00:00:00', new \DateTimeZone('Europe/Paris'));
        $end = new \DateTime('2026-12-01T00:00:00', new \DateTimeZone('Europe/Paris'));

        $expanded = Reader::read($ics)->expand($start, $end);

        $this->assertJCalEquals($expanded, $this->normalizer->normalize(Reader::read($ics), $start, $end));
    }

    public static function recurringEvents(): array {
        return [
            'RRULE' => ['RRULE:FREQ=DAILY;COUNT=3'],
            'RDATE' => ['RDATE:20261112T100000Z'],
            'RECURRENCE-ID' => ['RECURRENCE-ID:20261110T100000Z'],
        ];
    }

    #[DataProvider('recurringEvents')]
    public function testDoesNotSupportARecurringObject(string $recurrence): void {
        $vObject = Reader::read(self::calendar([], [
            'BEGIN:VEVENT',
            'UID:single',
            'DTSTART:20261110T100000Z',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'UID:recurring',
            'DTSTART:20261110T100000Z',
            $recurrence,
            'END:VEVENT',
        ]));

        $this->assertFalse($this->normalizer->supports($vObject));
    }

    private function assertJCalEquals($expected, $actual): void {
        $this->assertSame(json_encode($expected), json_encode($actual));
    }

    private static function calendar(array $timezone, array $events): string {
        return implode("\r\n", array_merge(
            ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Example//Client//EN', 'CALSCALE:GREGORIAN'],
            $timezone,
            $events,
            ['END:VCALENDAR']
        )) . "\r\n";
    }
}
