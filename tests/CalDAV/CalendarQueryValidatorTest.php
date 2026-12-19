<?php

namespace ESN\CalDAV;

use Sabre\VObject\Reader;

/**
 * VALARM time-range on a recurring event (linagora/sabre-vobject#170).
 */
class CalendarQueryValidatorTest extends \PHPUnit\Framework\TestCase {

    const MASTER = [
        'BEGIN:VEVENT',
        'UID:e1',
        'DTSTAMP:20260101T000000Z',
        'DTSTART:20260101T100000Z',
        'RRULE:FREQ=DAILY;COUNT=20',
        'BEGIN:VALARM',
        'TRIGGER:-PT30M',
        'ACTION:DISPLAY',
        'DESCRIPTION:x',
        'END:VALARM',
        'END:VEVENT',
    ];

    const OVERRIDE_WITHOUT_ALARM = [
        'BEGIN:VEVENT',
        'UID:e1',
        'DTSTAMP:20260101T000000Z',
        'RECURRENCE-ID:20260101T100000Z',
        'DTSTART:20260101T150000Z',
        'END:VEVENT',
    ];

    private function calendar(array ...$components) {
        return Reader::read(implode("\r\n", array_merge(
            ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//a//EN'],
            array_merge(...$components),
            ['END:VCALENDAR', '']
        )));
    }

    private function alarmFilter($start, $end) {
        return [
            'name' => 'VCALENDAR', 'is-not-defined' => false, 'time-range' => null, 'prop-filters' => [],
            'comp-filters' => [[
                'name' => 'VEVENT', 'is-not-defined' => false, 'time-range' => null, 'prop-filters' => [],
                'comp-filters' => [[
                    'name' => 'VALARM', 'is-not-defined' => false, 'prop-filters' => [], 'comp-filters' => [],
                    'time-range' => [
                        'start' => $start === null ? null : new \DateTime($start),
                        'end' => $end === null ? null : new \DateTime($end),
                    ],
                ]],
            ]],
        ];
    }

    private function validate($vcal, $start, $end) {
        return (new CalendarQueryValidator())->validate($vcal, $this->alarmFilter($start, $end));
    }

    function testValarmRecurringOverrideWithoutAlarm() {
        $vcal = $this->calendar(self::MASTER, self::OVERRIDE_WITHOUT_ALARM);

        $this->assertTrue($this->validate($vcal, '2026-01-01T00:00:00Z', '2026-01-05T18:00:00Z'));
    }

    function testValarmRecurringWithoutOverride() {
        $vcal = $this->calendar(self::MASTER);

        $this->assertTrue($this->validate($vcal, '2026-01-01T00:00:00Z', '2026-01-05T18:00:00Z'));
    }

    function testValarmRecurringOverrideWithoutAlarmInTheMiddle() {
        $override = self::OVERRIDE_WITHOUT_ALARM;
        $override[3] = 'RECURRENCE-ID:20260103T100000Z';
        $override[4] = 'DTSTART:20260103T150000Z';
        $vcal = $this->calendar(self::MASTER, $override);

        // Only the reminder of 4 January (09:30Z) is in the range
        $this->assertTrue($this->validate($vcal, '2026-01-03T00:00:00Z', '2026-01-04T10:00:00Z'));
        // The 3 January instance is the override, which has no reminder
        $this->assertFalse($this->validate($vcal, '2026-01-03T00:00:00Z', '2026-01-04T09:00:00Z'));
    }

    function testValarmRecurringRangeWithoutReminder() {
        $vcal = $this->calendar(self::MASTER, self::OVERRIDE_WITHOUT_ALARM);

        $this->assertFalse($this->validate($vcal, '2026-01-02T10:00:00Z', '2026-01-03T09:00:00Z'));
        $this->assertFalse($this->validate($vcal, '2026-03-01T00:00:00Z', '2026-04-01T00:00:00Z'));
    }

    function testValarmRecurringRangeEndingAtTheReminder() {
        $vcal = $this->calendar(self::MASTER, self::OVERRIDE_WITHOUT_ALARM);

        $this->assertFalse($this->validate($vcal, '2026-01-02T00:00:00Z', '2026-01-02T09:30:00Z'));
        $this->assertTrue($this->validate($vcal, '2026-01-02T09:30:00Z', '2026-01-02T09:31:00Z'));
    }

    function testValarmInfiniteSeriesBeforeTheRangeStops() {
        $master = self::MASTER;
        $master[4] = 'RRULE:FREQ=DAILY';
        $vcal = $this->calendar($master, self::OVERRIDE_WITHOUT_ALARM);

        // The series starts after the range: no instance is expanded past it
        $this->assertFalse($this->validate($vcal, '2025-01-01T00:00:00Z', '2025-02-01T00:00:00Z'));
        $this->assertTrue($this->validate($vcal, '2026-06-01T00:00:00Z', '2026-06-02T00:00:00Z'));
    }

    function testValarmWithALongLeadOnALaterInstance() {
        $master = self::MASTER;
        $master[6] = 'TRIGGER:-P3D';
        $vcal = $this->calendar($master, self::OVERRIDE_WITHOUT_ALARM);

        // The reminder of the 10 January instance fires on 7 January
        $this->assertTrue($this->validate($vcal, '2026-01-07T10:00:00Z', '2026-01-07T10:01:00Z'));
    }

    function testValarmAbsoluteTriggerOnTheMaster() {
        $master = self::MASTER;
        $master[6] = 'TRIGGER;VALUE=DATE-TIME:20251201T080000Z';
        $vcal = $this->calendar($master, self::OVERRIDE_WITHOUT_ALARM);

        $this->assertTrue($this->validate($vcal, '2025-12-01T00:00:00Z', '2025-12-02T00:00:00Z'));
        $this->assertFalse($this->validate($vcal, '2026-01-01T00:00:00Z', '2026-01-05T18:00:00Z'));
    }

    function testValarmOnTheOverrideOnly() {
        $master = array_merge(array_slice(self::MASTER, 0, 5), ['END:VEVENT']);
        $override = array_merge(array_slice(self::OVERRIDE_WITHOUT_ALARM, 0, 5), [
            'BEGIN:VALARM', 'TRIGGER:-PT1H', 'ACTION:DISPLAY', 'DESCRIPTION:x', 'END:VALARM',
            'END:VEVENT',
        ]);
        $override[3] = 'RECURRENCE-ID:20260110T100000Z';
        $override[4] = 'DTSTART:20260110T150000Z';
        $vcal = $this->calendar($override, $master);

        // The override is a child of a VEVENT without RRULE: matched by Sabre on its own
        $this->assertTrue($this->validate($vcal, '2026-01-10T14:00:00Z', '2026-01-10T14:01:00Z'));
        $this->assertFalse($this->validate($vcal, '2026-01-02T00:00:00Z', '2026-01-03T00:00:00Z'));
    }

    private function dailyStandUpSince2023(array $alarm, array $extra = []) {
        return array_merge([
            'BEGIN:VEVENT',
            'UID:e1',
            'DTSTAMP:20230101T000000Z',
            'DTSTART:20230102T090000Z',
        ], $extra ?: ['DTEND:20230102T091500Z'], [
            'RRULE:FREQ=DAILY',
            'BEGIN:VALARM',
        ], $alarm, [
            'ACTION:DISPLAY',
            'DESCRIPTION:x',
            'END:VALARM',
            'END:VEVENT',
        ]);
    }

    function testValarmOnAnOldDailySeriesIsFoundInTheQueriedWeek() {
        $vcal = $this->calendar($this->dailyStandUpSince2023(['TRIGGER:-PT15M']));

        $this->assertTrue($this->validate($vcal, '2026-11-16T00:00:00Z', '2026-11-23T00:00:00Z'));
        $this->assertTrue($this->validate($vcal, '2026-11-18T08:45:00Z', '2026-11-18T08:46:00Z'));
        $this->assertFalse($this->validate($vcal, '2026-11-18T08:46:00Z', '2026-11-19T08:45:00Z'));
    }

    function testValarmWithALongPositiveOffsetOnAnEarlierInstance() {
        // The reminder of the 1 November instance fires on 11 November
        $vcal = $this->calendar($this->dailyStandUpSince2023(['TRIGGER:P10D']));

        $this->assertTrue($this->validate($vcal, '2026-11-11T09:00:00Z', '2026-11-11T09:01:00Z'));
        $this->assertFalse($this->validate($vcal, '2026-11-11T09:01:00Z', '2026-11-12T09:00:00Z'));
    }

    function testValarmRelatedToTheEndOfALongInstance() {
        $vcal = $this->calendar($this->dailyStandUpSince2023(
            ['TRIGGER;RELATED=END:PT0S'],
            ['DTEND:20230112T090000Z']
        ));

        // Each instance ends ten days after it starts
        $this->assertTrue($this->validate($vcal, '2026-11-11T09:00:00Z', '2026-11-11T09:01:00Z'));
    }

    function testValarmRepetitionOfAnEarlierInstance() {
        // The fourth reminder of the 18 November instance fires on 21 November at 09:00Z
        $vcal = $this->calendar($this->dailyStandUpSince2023(
            ['TRIGGER:PT0S', 'DURATION:P1DT1H', 'REPEAT:3'],
            ['DTEND:20230102T091500Z']
        ));
        $vcal->VEVENT->RRULE = 'FREQ=WEEKLY;BYDAY=WE';
        $vcal->VEVENT->DTSTART = '20230104T090000Z';
        $vcal->VEVENT->DTEND = '20230104T091500Z';

        $this->assertTrue($this->validate($vcal, '2026-11-21T12:00:00Z', '2026-11-21T12:01:00Z'));
        $this->assertFalse($this->validate($vcal, '2026-11-21T12:01:00Z', '2026-11-22T00:00:00Z'));
    }

    function testValarmWithoutRangeBoundsMatches() {
        $vcal = $this->calendar(self::MASTER, self::OVERRIDE_WITHOUT_ALARM);

        $this->assertTrue($this->validate($vcal, null, null));
    }

    private function alarm($trigger) {
        return ['BEGIN:VALARM', 'TRIGGER:' . $trigger, 'ACTION:DISPLAY', 'DESCRIPTION:x', 'END:VALARM'];
    }

    private function series($uid, $start, array ...$alarms) {
        return array_merge(
            ['BEGIN:VEVENT', 'UID:' . $uid, 'DTSTAMP:20260101T000000Z', 'DTSTART:' . $start, 'RRULE:FREQ=DAILY;COUNT=20'],
            array_merge(...$alarms),
            ['END:VEVENT']
        );
    }

    function testValarmRecurringWithSeveralAlarms() {
        $vcal = $this->calendar($this->series('e1', '20260101T100000Z', $this->alarm('-PT30M'), $this->alarm('-PT2H'), $this->alarm('PT3H')));

        $this->assertTrue($this->validate($vcal, '2026-01-05T09:30:00Z', '2026-01-05T09:31:00Z'));
        $this->assertTrue($this->validate($vcal, '2026-01-05T08:00:00Z', '2026-01-05T08:01:00Z'));
        $this->assertTrue($this->validate($vcal, '2026-01-05T13:00:00Z', '2026-01-05T13:01:00Z'));
        $this->assertFalse($this->validate($vcal, '2026-01-05T10:00:00Z', '2026-01-05T10:01:00Z'));
    }

    function testEachSeriesOfTheCalendarIsEvaluated() {
        $vcal = $this->calendar(
            $this->series('e1', '20260101T100000Z', $this->alarm('-PT30M')),
            $this->series('e2', '20260101T180000Z', $this->alarm('-PT30M'))
        );

        $this->assertTrue($this->validate($vcal, '2026-01-05T17:30:00Z', '2026-01-05T17:31:00Z'));
        $this->assertFalse($this->validate($vcal, '2026-01-05T12:30:00Z', '2026-01-05T12:31:00Z'));
    }

    function testEachRangeOfTheFilterIsEvaluated() {
        $vcal = $this->calendar($this->series('e1', '20260101T100000Z', $this->alarm('-PT30M')));
        $matching = $this->alarmFilter('2026-01-05T09:30:00Z', '2026-01-05T09:31:00Z');
        $other = $this->alarmFilter('2026-01-05T12:30:00Z', '2026-01-05T12:31:00Z');
        $matching['comp-filters'][0]['comp-filters'][] = $other['comp-filters'][0]['comp-filters'][0];

        $this->assertFalse((new CalendarQueryValidator())->validate($vcal, $matching));
    }

    function testAValidatorCanBeUsedForSeveralCalendars() {
        $validator = new CalendarQueryValidator();
        $filter = $this->alarmFilter('2026-01-05T09:30:00Z', '2026-01-05T09:31:00Z');

        $this->assertTrue($validator->validate($this->calendar($this->series('e1', '20260101T100000Z', $this->alarm('-PT30M'))), $filter));
        $this->assertFalse($validator->validate($this->calendar($this->series('e1', '20260101T180000Z', $this->alarm('-PT30M'))), $filter));
    }

    function testStockValidatorStillFails() {
        // Documents the sabre/dav 4.7.1 behaviour this class works around: remove
        // the override once sabre/dav is fixed.
        $vcal = $this->calendar(self::MASTER, self::OVERRIDE_WITHOUT_ALARM);
        $filter = $this->alarmFilter('2026-01-01T00:00:00Z', '2026-01-05T18:00:00Z');

        $this->assertFalse((new \Sabre\CalDAV\CalendarQueryValidator())->validate($vcal, $filter));
    }
}
