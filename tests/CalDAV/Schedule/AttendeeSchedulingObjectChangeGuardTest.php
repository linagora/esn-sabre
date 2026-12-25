<?php

namespace ESN\CalDAV\Schedule;

use ESN\CalDAV\Schedule\Exception\ForbiddenAttendeeSchedulingObjectChange;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Sabre\VObject\Settings;

enum SeriesKind: string {
    case Timed = 'timed';
    case AllDay = 'all-day';
}

/**
 * Ways an attendee can reshape their copy while keeping an instance.
 */
enum ReshapeScenario: string {
    case NewOverride = 'new override of an implicit occurrence';
    case MasterTurnedIntoOverride = 'master turned into an override';
    case MasterDropped = 'master dropped, occurrence kept as an override';
    case OrganizerOverrideDropped = 'organizer override dropped in favour of the master';
    case ExistingOverrideChanged = 'existing override changed';
    case MasterChanged = 'master changed';
    case RecurrenceIdAsUtc = 'override recurrence id rewritten in UTC';
    case RecurrenceIdAsFloating = 'override recurrence id rewritten as floating';

    /**
     * Whether one side of the comparison is an occurrence generated from the
     * master, rather than both sides being explicit VEVENTs sharing a key.
     */
    function comparesGeneratedInstance(): bool {
        return match ($this) {
            self::NewOverride, self::MasterTurnedIntoOverride, self::MasterDropped, self::OrganizerOverrideDropped => true,
            default => false,
        };
    }
}

/**
 * An attendee must not change DTSTART, DTEND, SUMMARY, LOCATION or ORGANIZER
 * of any instance of their copy, whichever VEVENT (master or override) carries
 * that instance before and after the change.
 */
class AttendeeSchedulingObjectChangeGuardTest extends \PHPUnit\Framework\TestCase {
    private const FORBIDDEN_PROPERTIES = ['DTSTART', 'DTEND', 'LOCATION', 'SUMMARY', 'ORGANIZER'];

    private const SERIES_START = '20350101';
    private const OCCURRENCE = '20350107';

    public static function forbiddenChanges(): iterable {
        foreach (SeriesKind::cases() as $kind) {
            foreach (ReshapeScenario::cases() as $scenario) {
                if (!self::appliesTo($kind, $scenario)) {
                    continue;
                }
                foreach (self::forbiddenChangesOf($kind, self::scenarioDay($scenario)) as $label => [$changes, $propertyName]) {
                    yield "$kind->value / $scenario->value / $label" => [$kind, $scenario, $changes, $propertyName];
                }
            }
        }
    }

    public static function allowedChanges(): iterable {
        foreach (SeriesKind::cases() as $kind) {
            foreach (ReshapeScenario::cases() as $scenario) {
                if (!self::appliesTo($kind, $scenario)) {
                    continue;
                }
                if ($scenario === ReshapeScenario::RecurrenceIdAsFloating) {
                    // A floating RECURRENCE-ID only matches the zoned one in the master's time zone, see below.
                    continue;
                }
                $changes = self::attendeeLocalChangesOf();
                if ($scenario->comparesGeneratedInstance()) {
                    // Generated occurrences are compared by value, so equivalent spellings are fine.
                    $changes += self::equivalentSpellingsOf($kind, self::scenarioDay($scenario));
                }
                foreach ($changes as $label => $change) {
                    yield "$kind->value / $scenario->value / $label" => [$kind, $scenario, $change];
                }
            }
        }
    }

    #[DataProvider('forbiddenChanges')]
    function testAttendeeCannotChangeOrganizerOwnedFieldOfAnyInstance(SeriesKind $kind, ReshapeScenario $scenario, array $changes, string $propertyName) {
        [$oldObject, $newObject] = self::reshape($kind, $scenario, $changes);

        $this->assertRefused($oldObject, $newObject, $propertyName);
    }

    #[DataProvider('allowedChanges')]
    function testAttendeeCanReshapeTheirCopyWithoutChangingOrganizerOwnedFields(SeriesKind $kind, ReshapeScenario $scenario, array $changes) {
        [$oldObject, $newObject] = self::reshape($kind, $scenario, $changes);

        $this->assertAllowed($oldObject, $newObject);
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanTurnMasterIntoOverrideKeepingTheOccurrenceUnchanged(SeriesKind $kind) {
        // Truncating the series to one occurrence only removes instances from the attendee's copy.
        $this->assertAllowed(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind, ['RECURRENCE-ID' => self::recurrenceIdLine($kind, self::SERIES_START)]))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanExcludeAnOccurrenceFromTheirCopy(SeriesKind $kind) {
        $this->assertAllowed(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind, ['EXDATE' => self::exdateLine($kind, self::OCCURRENCE)]))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanExcludeAnOrganizerOverrideFromTheirCopy(SeriesKind $kind) {
        $this->assertAllowed(
            self::calendar(self::master($kind), self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Moved by organizer'])),
            self::calendar(self::master($kind, ['EXDATE' => self::exdateLine($kind, self::OCCURRENCE)]))
        );
    }

    public static function organizerScheduleStatusSpellings(): iterable {
        $stored = 'ORGANIZER;SCHEDULE-STATUS=1.0:mailto:bob@example.org';
        $plain = 'ORGANIZER:mailto:bob@example.org';
        foreach (SeriesKind::cases() as $kind) {
            yield "$kind->value / dropped from the master" => [$kind, $stored, $plain, $plain, $plain];
            yield "$kind->value / added to the override" => [$kind, $stored, $plain, $stored, $stored];
            yield "$kind->value / other status" => [$kind, $stored, $plain, 'ORGANIZER;SCHEDULE-STATUS=5.3:mailto:bob@example.org', $plain];
        }
    }

    /**
     * SCHEDULE-STATUS is set by the server, which ignores the value a client
     * sends (RFC 6638 section 3.2.9): a client not echoing it is not changing
     * the ORGANIZER.
     */
    #[DataProvider('organizerScheduleStatusSpellings')]
    function testAttendeeCanAnswerWithoutEchoingTheOrganizerScheduleStatus(SeriesKind $kind, string $oldMasterOrganizer, string $oldOverrideOrganizer, string $newMasterOrganizer, string $newOverrideOrganizer) {
        $answer = ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.org'];

        $this->assertAllowed(
            self::calendar(self::master($kind, ['ORGANIZER' => $oldMasterOrganizer]), self::override($kind, self::OCCURRENCE, ['ORGANIZER' => $oldOverrideOrganizer])),
            self::calendar(self::master($kind, ['ORGANIZER' => $newMasterOrganizer]), self::override($kind, self::OCCURRENCE, ['ORGANIZER' => $newOverrideOrganizer] + $answer))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotChangeTheOrganizerAddressAlongWithItsScheduleStatus(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind, ['ORGANIZER' => 'ORGANIZER;SCHEDULE-STATUS=1.0:mailto:bob@example.org'])),
            self::calendar(self::master($kind, ['ORGANIZER' => 'ORGANIZER:mailto:mallory@example.org'])),
            'ORGANIZER'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotChangeOtherOrganizerParameters(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind, ['ORGANIZER' => 'ORGANIZER;SCHEDULE-STATUS=1.0:mailto:bob@example.org'])),
            self::calendar(self::master($kind, ['ORGANIZER' => 'ORGANIZER;CN=Mallory:mailto:bob@example.org'])),
            'ORGANIZER'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanAnswerTheOnlyOccurrenceTheyAreInvitedTo(SeriesKind $kind) {
        $this->assertAllowed(
            self::calendar(self::override($kind, self::OCCURRENCE)),
            self::calendar(self::override($kind, self::OCCURRENCE, ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org']))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanDropOneOfTheOccurrencesTheyAreInvitedTo(SeriesKind $kind) {
        $otherOccurrence = self::addDays(self::OCCURRENCE, 1);

        $this->assertAllowed(
            self::calendar(self::override($kind, self::OCCURRENCE), self::override($kind, $otherOccurrence)),
            self::calendar(self::override($kind, $otherOccurrence))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotAddAMasterToACopyWithoutOne(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::override($kind, self::OCCURRENCE)),
            self::calendar(self::master($kind), self::override($kind, self::OCCURRENCE)),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotOverrideAnOccurrenceBeyondTheEndOfTheSeries(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind), self::override($kind, '20350301')),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotOverrideAnOccurrenceTheOrganizerExcluded(SeriesKind $kind) {
        $master = self::master($kind, ['EXDATE' => self::exdateLine($kind, self::OCCURRENCE)]);

        $this->assertRefused(
            self::calendar($master),
            self::calendar($master, self::override($kind, self::OCCURRENCE)),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotAddAnOverrideWithAnUnparsableRecurrenceId(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind), self::override($kind, self::OCCURRENCE, ['RECURRENCE-ID' => 'RECURRENCE-ID:not-a-date'])),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotKeepAnUnparsableRecurrenceIdOverrideWhileChangingIt(SeriesKind $kind) {
        $override = ['RECURRENCE-ID' => 'RECURRENCE-ID:not-a-date'];

        $this->assertRefused(
            self::calendar(self::master($kind), self::override($kind, self::OCCURRENCE, $override)),
            self::calendar(self::master($kind), self::override($kind, self::OCCURRENCE, $override + ['SUMMARY' => 'SUMMARY:Daily changed'])),
            'SUMMARY'
        );
    }

    function testAttendeeCannotOverrideATimedOccurrenceAtAnotherTimeOfTheSameDay() {
        $this->assertRefused(
            self::calendar(self::master(SeriesKind::Timed)),
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, ['RECURRENCE-ID' => 'RECURRENCE-ID:' . self::OCCURRENCE . 'T120000Z'])),
            'DTSTART'
        );
    }

    function testAttendeeCannotOverrideATimedOccurrenceWithADateRecurrenceId() {
        $this->assertRefused(
            self::calendar(self::master(SeriesKind::Timed)),
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, ['RECURRENCE-ID' => 'RECURRENCE-ID;VALUE=DATE:' . self::OCCURRENCE])),
            'DTSTART'
        );
    }

    function testAttendeeCannotOverrideAnAllDayOccurrenceWithATimedRecurrenceId() {
        $this->assertRefused(
            self::calendar(self::master(SeriesKind::AllDay)),
            self::calendar(self::master(SeriesKind::AllDay), self::override(SeriesKind::AllDay, self::OCCURRENCE, ['RECURRENCE-ID' => 'RECURRENCE-ID:' . self::OCCURRENCE . 'T120000Z'])),
            'DTSTART'
        );
    }

    function testAttendeeCannotChangeAFarOccurrenceOfAnEndlessSeries() {
        $master = self::master(SeriesKind::Timed, ['RRULE' => 'RRULE:FREQ=DAILY']);
        $farOccurrence = '20360107';

        $this->assertRefused(
            self::calendar($master),
            self::calendar($master, self::override(SeriesKind::Timed, $farOccurrence, ['SUMMARY' => 'SUMMARY:Daily changed'])),
            'SUMMARY'
        );
    }

    function testAttendeeCanAnswerAFarOccurrenceOfAnEndlessSeries() {
        $master = self::master(SeriesKind::Timed, ['RRULE' => 'RRULE:FREQ=DAILY']);
        $farOccurrence = '20360107';

        $this->assertAllowed(
            self::calendar($master),
            self::calendar($master, self::override(SeriesKind::Timed, $farOccurrence, ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.org']))
        );
    }

    function testAttendeeChangeOfAnOccurrenceBeyondTheRecurrenceExpansionLimitIsRefused() {
        // The guard fails closed: an occurrence it cannot expand cannot be proven unchanged.
        $previousLimit = Settings::$maxRecurrences;
        Settings::$maxRecurrences = 10;
        try {
            $master = self::master(SeriesKind::Timed, ['RRULE' => 'RRULE:FREQ=DAILY']);

            $this->assertRefused(
                self::calendar($master),
                self::calendar($master, self::override(SeriesKind::Timed, self::addDays(self::SERIES_START, 20))),
                'DTSTART'
            );
        } finally {
            Settings::$maxRecurrences = $previousLimit;
        }
    }

    function testRecurrenceRuleChangeOfTheMasterIsRefused() {
        $master = fn(string $rule) => [
            'UID:event-uid',
            'DTSTART:20350104T090000Z',
            'DTEND:20350104T100000Z',
            $rule,
            'SUMMARY:Daily',
            'LOCATION:Room 1',
            'ORGANIZER:mailto:org@example.org',
            'ATTENDEE:mailto:att@example.org',
        ];

        $this->assertRefused(
            self::calendar($master('RRULE:FREQ=DAILY;COUNT=5')),
            self::calendar($master('RRULE:FREQ=WEEKLY;COUNT=5')),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotAddOccurrencesThroughTheRecurrenceRule(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind, ['RRULE' => 'RRULE:FREQ=DAILY;COUNT=31'])),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotAddOccurrencesThroughAnRdate(SeriesKind $kind) {
        $rdate = $kind === SeriesKind::Timed
            ? 'RDATE;TZID=Europe/Paris:20350301T090000'
            : 'RDATE;VALUE=DATE:20350301';

        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind, ['RDATE' => $rdate])),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotMakeTheSeriesEndless(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind, ['RRULE' => 'RRULE:FREQ=DAILY'])),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotBringBackAnOccurrenceTheOrganizerExcluded(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind, ['EXDATE' => self::exdateLine($kind, self::OCCURRENCE)])),
            self::calendar(self::master($kind)),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanShortenTheSeries(SeriesKind $kind) {
        $this->assertAllowed(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind, ['RRULE' => 'RRULE:FREQ=DAILY;COUNT=10']))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanEndTheSeriesEarlier(SeriesKind $kind) {
        $until = $kind === SeriesKind::Timed ? '20350110T080000Z' : '20350110';

        $this->assertAllowed(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind, ['RRULE' => 'RRULE:FREQ=DAILY;UNTIL=' . $until]))
        );
    }

    function testAttendeeCanEndAnEndlessSeries() {
        $this->assertAllowed(
            self::calendar(self::master(SeriesKind::Timed, ['RRULE' => 'RRULE:FREQ=DAILY'])),
            self::calendar(self::master(SeriesKind::Timed, ['RRULE' => 'RRULE:FREQ=DAILY;COUNT=10']))
        );
    }

    function testAttendeeCanExcludeAnOccurrenceOfAnEndlessSeries() {
        $this->assertAllowed(
            self::calendar(self::master(SeriesKind::Timed, ['RRULE' => 'RRULE:FREQ=DAILY'])),
            self::calendar(self::master(SeriesKind::Timed, ['RRULE' => 'RRULE:FREQ=DAILY', 'EXDATE' => self::exdateLine(SeriesKind::Timed, self::OCCURRENCE)]))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanShortenTheSeriesKeepingAnOrganizerOverride(SeriesKind $kind) {
        $override = self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Moved by organizer']);

        $this->assertAllowed(
            self::calendar(self::master($kind), $override),
            self::calendar(self::master($kind, ['RRULE' => 'RRULE:FREQ=DAILY;COUNT=10']), $override)
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotChangeTheDurationOfTheMaster(SeriesKind $kind) {
        $duration = fn(string $value) => self::master($kind, ['DTEND' => null, 'DURATION' => 'DURATION:' . $value]);
        [$organizerDuration, $attendeeDuration] = $kind === SeriesKind::Timed ? ['PT1H', 'PT2H'] : ['P1D', 'P2D'];

        $this->assertRefused(
            self::calendar($duration($organizerDuration)),
            self::calendar($duration($attendeeDuration)),
            'DTEND'
        );
    }

    function testAttendeeCannotRewriteAnOverrideRecurrenceIdAsFloating() {
        $this->assertRefused(
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE)),
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, ['RECURRENCE-ID' => self::floatingRecurrenceIdLine(self::OCCURRENCE)])),
            'DTSTART'
        );
    }

    function testAttendeeCannotBringBackAMovedOccurrenceByMakingTheOverrideRecurrenceIdFloating() {
        // Expanded in UTC, the floating RECURRENCE-ID no longer replaces the 09:00 Paris occurrence,
        // which shows up again next to the override the organizer moved to 11:00.
        $moved = ['DTSTART' => 'DTSTART;TZID=Europe/Paris:' . self::OCCURRENCE . 'T110000', 'DTEND' => 'DTEND;TZID=Europe/Paris:' . self::OCCURRENCE . 'T120000'];

        $this->assertRefused(
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, $moved)),
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, ['RECURRENCE-ID' => self::floatingRecurrenceIdLine(self::OCCURRENCE)] + $moved)),
            'DTSTART'
        );
    }

    function testAttendeeCannotOverrideAZonedOccurrenceWithAFloatingRecurrenceId() {
        $this->assertRefused(
            self::calendar(self::master(SeriesKind::Timed)),
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, ['RECURRENCE-ID' => self::floatingRecurrenceIdLine(self::OCCURRENCE)])),
            'DTSTART'
        );
    }

    function testAttendeeCanAnswerAnOccurrenceOfAFloatingSeries() {
        $floating = fn(string $day) => ['DTSTART' => 'DTSTART:' . $day . 'T090000', 'DTEND' => 'DTEND:' . $day . 'T100000'];
        $master = self::master(SeriesKind::Timed, $floating(self::SERIES_START));

        $this->assertAllowed(
            self::calendar($master),
            self::calendar($master, self::override(SeriesKind::Timed, self::OCCURRENCE, [
                'RECURRENCE-ID' => self::floatingRecurrenceIdLine(self::OCCURRENCE),
                'ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org',
            ] + $floating(self::OCCURRENCE)))
        );
    }

    function testAttendeeCannotOverrideAZonedOccurrenceWithAFloatingStart() {
        // Resolved in the master's zone, the floating DTSTART matches the generated instance;
        // expanded in UTC, it is an hour later than the organizer scheduled.
        $this->assertRefused(
            self::calendar(self::master(SeriesKind::Timed)),
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, [
                'DTSTART' => 'DTSTART:' . self::OCCURRENCE . 'T090000',
                'DTEND' => 'DTEND:' . self::OCCURRENCE . 'T100000',
            ])),
            'DTSTART'
        );
    }

    function testAttendeeCannotOverrideAZonedOccurrenceWithAFloatingEnd() {
        $this->assertRefused(
            self::calendar(self::master(SeriesKind::Timed)),
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, [
                'DTEND' => 'DTEND:' . self::OCCURRENCE . 'T100000',
            ])),
            'DTEND'
        );
    }

    function testAttendeeCannotTurnTheMasterIntoAnOverrideWithAFloatingEnd() {
        $this->assertRefused(
            self::calendar(self::master(SeriesKind::Timed)),
            self::calendar(self::master(SeriesKind::Timed, [
                'RECURRENCE-ID' => self::recurrenceIdLine(SeriesKind::Timed, self::SERIES_START),
                'DTEND' => 'DTEND:' . self::SERIES_START . 'T100000',
            ])),
            'DTEND'
        );
    }

    function testAttendeeCanOverrideAZonedOccurrenceWithItsStartInUtc() {
        // Another zoned spelling of the same instant: every reader sees the organizer's time.
        $this->assertAllowed(
            self::calendar(self::master(SeriesKind::Timed)),
            self::calendar(self::master(SeriesKind::Timed), self::override(SeriesKind::Timed, self::OCCURRENCE, [
                'DTSTART' => 'DTSTART:' . self::OCCURRENCE . 'T080000Z',
                'DTEND' => 'DTEND:' . self::OCCURRENCE . 'T090000Z',
            ]))
        );
    }

    function testAttendeeCannotMoveTheSeriesByRedefiningItsTimeZone() {
        $this->assertRefused(
            self::customTimeZoneCalendar('X-LIC-LOCATION:Europe/Paris', self::customTimeZoneSeries('COUNT=5')),
            self::customTimeZoneCalendar('X-LIC-LOCATION:America/New_York', self::customTimeZoneSeries('COUNT=5'), '-0500'),
            'DTSTART'
        );
    }

    function testAttendeeCannotMoveAnOverrideByRedefiningItsTimeZone() {
        // The attendee is only invited to this occurrence: their copy has no master.
        $override = "BEGIN:VEVENT\r\nUID:event-uid\r\nRECURRENCE-ID:20350105T090000Z\r\n"
            . "DTSTART;TZID=Custom:20350105T100000\r\nDTEND;TZID=Custom:20350105T110000\r\n"
            . "SUMMARY:Daily\r\nORGANIZER:mailto:org@example.org\r\nATTENDEE:mailto:att@example.org\r\n"
            . "DTSTAMP:20350101T000000Z\r\nEND:VEVENT\r\n";

        $this->assertRefused(
            self::customTimeZoneCalendar('X-LIC-LOCATION:Europe/Paris', $override),
            self::customTimeZoneCalendar('X-LIC-LOCATION:America/New_York', $override, '-0500'),
            'DTSTART'
        );
    }

    function testAttendeeCannotShiftTheOccurrencesAfterADstChangeByRedefiningTheTimeZone() {
        // The first instant is the same in both zones, the occurrences after the end of March are not.
        $this->assertRefused(
            self::customTimeZoneCalendar('X-LIC-LOCATION:Europe/Paris', self::customTimeZoneSeries('COUNT=100')),
            self::customTimeZoneCalendar('X-LIC-LOCATION:Africa/Lagos', self::customTimeZoneSeries('COUNT=100')),
            'DTSTART'
        );
    }

    function testAttendeeCanRefreshTheDefinitionOfTheTimeZone() {
        $this->assertAllowed(
            self::customTimeZoneCalendar('X-LIC-LOCATION:Europe/Paris', self::customTimeZoneSeries('COUNT=5')),
            self::customTimeZoneCalendar("X-LIC-LOCATION:Europe/Paris\r\nLAST-MODIFIED:20350101T000000Z", self::customTimeZoneSeries('COUNT=5'))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotGiveAnOverrideATextOrganizer(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind), self::override($kind, self::OCCURRENCE, ['ORGANIZER' => 'ORGANIZER;VALUE=TEXT:org@example.org'])),
            'ORGANIZER'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanAnswerAnOccurrenceOfASeriesWithATextOrganizer(SeriesKind $kind) {
        $organizer = ['ORGANIZER' => 'ORGANIZER;VALUE=TEXT:org@example.org'];

        $this->assertAllowed(
            self::calendar(self::master($kind, $organizer)),
            self::calendar(self::master($kind, $organizer), self::override($kind, self::OCCURRENCE, $organizer + ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org']))
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanAnswerSeveralOccurrencesListedOutOfChronologicalOrder(SeriesKind $kind) {
        $answer = ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org'];

        $this->assertAllowed(
            self::calendar(self::master($kind)),
            self::calendar(
                self::master($kind),
                self::override($kind, self::addDays(self::OCCURRENCE, 10), $answer),
                self::override($kind, self::OCCURRENCE, $answer),
                self::override($kind, self::addDays(self::OCCURRENCE, 5), $answer)
            )
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotChangeOneOfSeveralOccurrencesListedOutOfChronologicalOrder(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(
                self::master($kind),
                self::override($kind, self::addDays(self::OCCURRENCE, 10)),
                self::override($kind, self::OCCURRENCE),
                self::override($kind, self::addDays(self::OCCURRENCE, 5), ['SUMMARY' => 'SUMMARY:Daily changed'])
            ),
            'SUMMARY'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotChangeAnInstanceThroughADuplicateOverride(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(
                self::master($kind),
                self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Moved by attendee']),
                self::override($kind, self::OCCURRENCE)
            ),
            'SUMMARY'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotChangeAnInstanceThroughADuplicateOverrideInAnotherForm(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(
                self::master($kind),
                self::override($kind, self::OCCURRENCE, ['LOCATION' => 'LOCATION:mailto:mallory@example.org']),
                self::override($kind, self::OCCURRENCE, ['RECURRENCE-ID' => $kind === SeriesKind::Timed
                    ? 'RECURRENCE-ID:' . self::OCCURRENCE . 'T080000Z'
                    : self::recurrenceIdLine($kind, self::OCCURRENCE)])
            ),
            'LOCATION'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotEditTheFirstOfTwoIdenticalOrganizerOverrides(SeriesKind $kind) {
        $organizerOverride = self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Moved by organizer']);

        $this->assertRefused(
            self::calendar(self::master($kind), $organizerOverride, $organizerOverride),
            self::calendar(
                self::master($kind),
                self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Daily']),
                $organizerOverride
            ),
            'SUMMARY'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCannotDropTheOrganizerOverrideReadersApply(SeriesKind $kind) {
        $this->assertRefused(
            self::calendar(
                self::master($kind),
                self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Moved by organizer']),
                self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Shadowed'])
            ),
            self::calendar(self::master($kind), self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Shadowed'])),
            'SUMMARY'
        );
    }

    #[DataProvider('seriesKinds')]
    function testAttendeeCanAnswerEveryDuplicateOverrideTheOrganizerSent(SeriesKind $kind) {
        $organizerOverride = self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Moved by organizer']);
        $answer = ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org'];

        $this->assertAllowed(
            self::calendar(self::master($kind), $organizerOverride, $organizerOverride),
            self::calendar(
                self::master($kind),
                self::applyChanges($organizerOverride, $answer),
                self::applyChanges($organizerOverride, $answer)
            )
        );
    }

    public static function seriesKinds(): iterable {
        foreach (SeriesKind::cases() as $kind) {
            yield $kind->value => [$kind];
        }
    }

    /**
     * @return array{0: string, 1: string} old and new copies of the attendee's scheduling object
     */
    private static function reshape(SeriesKind $kind, ReshapeScenario $scenario, array $changes): array {
        $day = self::scenarioDay($scenario);
        $master = self::master($kind);

        return match ($scenario) {
            ReshapeScenario::NewOverride => [
                self::calendar($master),
                self::calendar($master, self::override($kind, $day, $changes)),
            ],
            ReshapeScenario::MasterTurnedIntoOverride => [
                self::calendar($master),
                self::calendar(self::master($kind, ['RECURRENCE-ID' => self::recurrenceIdLine($kind, $day)] + $changes)),
            ],
            ReshapeScenario::MasterDropped => [
                self::calendar($master),
                self::calendar(self::override($kind, $day, $changes)),
            ],
            ReshapeScenario::OrganizerOverrideDropped => [
                self::calendar($master, self::override($kind, $day, $changes)),
                self::calendar($master),
            ],
            ReshapeScenario::ExistingOverrideChanged => [
                self::calendar($master, self::override($kind, $day)),
                self::calendar($master, self::override($kind, $day, $changes)),
            ],
            ReshapeScenario::MasterChanged => [
                self::calendar($master),
                self::calendar(self::master($kind, $changes)),
            ],
            ReshapeScenario::RecurrenceIdAsUtc => [
                self::calendar($master, self::override($kind, $day)),
                self::calendar($master, self::override($kind, $day, ['RECURRENCE-ID' => 'RECURRENCE-ID:' . $day . 'T080000Z'] + $changes)),
            ],
            ReshapeScenario::RecurrenceIdAsFloating => [
                self::calendar($master, self::override($kind, $day)),
                self::calendar($master, self::override($kind, $day, ['RECURRENCE-ID' => 'RECURRENCE-ID:' . $day . 'T090000'] + $changes)),
            ],
        };
    }

    private static function appliesTo(SeriesKind $kind, ReshapeScenario $scenario): bool {
        // An all-day RECURRENCE-ID only has the DATE form.
        return $kind === SeriesKind::Timed || !in_array($scenario, [ReshapeScenario::RecurrenceIdAsUtc, ReshapeScenario::RecurrenceIdAsFloating], true);
    }

    private static function scenarioDay(ReshapeScenario $scenario): string {
        return in_array($scenario, [ReshapeScenario::MasterTurnedIntoOverride, ReshapeScenario::MasterChanged], true)
            ? self::SERIES_START
            : self::OCCURRENCE;
    }

    /**
     * @return array<string, array{0: array, 1: string}> label => [property changes, property the guard must report]
     */
    private static function forbiddenChangesOf(SeriesKind $kind, string $day): array {
        $timed = $kind === SeriesKind::Timed;

        return [
            'DTSTART moved' => [['DTSTART' => $timed
                ? 'DTSTART;TZID=Europe/Paris:' . $day . 'T093000'
                : 'DTSTART;VALUE=DATE:' . self::addDays($day, 1)], 'DTSTART'],
            'DTSTART and DTEND moved together' => [$timed
                ? ['DTSTART' => 'DTSTART;TZID=Europe/Paris:' . $day . 'T100000', 'DTEND' => 'DTEND;TZID=Europe/Paris:' . $day . 'T110000']
                : ['DTSTART' => 'DTSTART;VALUE=DATE:' . self::addDays($day, 1), 'DTEND' => 'DTEND;VALUE=DATE:' . self::addDays($day, 2)], 'DTSTART'],
            'DTSTART switched to another value type' => [$timed
                ? ['DTSTART' => 'DTSTART;VALUE=DATE:' . $day, 'DTEND' => 'DTEND;VALUE=DATE:' . self::addDays($day, 1)]
                : ['DTSTART' => 'DTSTART;TZID=Europe/Paris:' . $day . 'T000000', 'DTEND' => 'DTEND;TZID=Europe/Paris:' . self::addDays($day, 1) . 'T000000'], 'DTSTART'],
            'DTEND moved' => [['DTEND' => $timed
                ? 'DTEND;TZID=Europe/Paris:' . $day . 'T110000'
                : 'DTEND;VALUE=DATE:' . self::addDays($day, 2)], 'DTEND'],
            'DTEND replaced by a longer DURATION' => [['DTEND' => null, 'DURATION' => $timed ? 'DURATION:PT2H' : 'DURATION:P2D'], 'DTEND'],
            'SUMMARY changed' => [['SUMMARY' => 'SUMMARY:Daily changed'], 'SUMMARY'],
            'SUMMARY changed by a trailing space' => [['SUMMARY' => 'SUMMARY:Daily '], 'SUMMARY'],
            'SUMMARY removed' => [['SUMMARY' => null], 'SUMMARY'],
            'second SUMMARY added' => [['SUMMARY-2' => 'SUMMARY:Daily changed'], 'SUMMARY'],
            'LOCATION changed' => [['LOCATION' => 'LOCATION:Room B'], 'LOCATION'],
            'LOCATION removed' => [['LOCATION' => null], 'LOCATION'],
            'second LOCATION added' => [['LOCATION-2' => 'LOCATION:Room B'], 'LOCATION'],
            'ORGANIZER changed' => [['ORGANIZER' => 'ORGANIZER:mailto:mallory@example.org'], 'ORGANIZER'],
            'ORGANIZER removed' => [['ORGANIZER' => null], 'ORGANIZER'],
            'second ORGANIZER added' => [['ORGANIZER-2' => 'ORGANIZER:mailto:mallory@example.org'], 'ORGANIZER'],
        ];
    }

    /**
     * @return array<string, array> label => property changes RFC 6638 leaves to the attendee
     */
    private static function attendeeLocalChangesOf(): array {
        return [
            'unchanged' => [],
            'attendee answered' => ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.org'],
            'transparency changed' => ['TRANSP' => 'TRANSP:TRANSPARENT'],
            'personal alarm added' => ['VALARM' => "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT5M\r\nDESCRIPTION:Reminder\r\nEND:VALARM"],
        ];
    }

    /**
     * @return array<string, array> label => property changes spelling the same values differently
     */
    private static function equivalentSpellingsOf(SeriesKind $kind, string $day): array {
        $spellings = [
            'DTEND written as the equivalent DURATION' => ['DTEND' => null, 'DURATION' => $kind === SeriesKind::Timed ? 'DURATION:PT1H' : 'DURATION:P1D'],
            'ORGANIZER written in another case' => ['ORGANIZER' => 'ORGANIZER:MAILTO:BOB@EXAMPLE.ORG'],
        ];
        if ($kind === SeriesKind::Timed) {
            $spellings['DTSTART and DTEND written in UTC'] = ['DTSTART' => 'DTSTART:' . $day . 'T080000Z', 'DTEND' => 'DTEND:' . $day . 'T090000Z'];
        }

        return $spellings;
    }

    private static function master(SeriesKind $kind, array $changes = []): array {
        return self::applyChanges(
            ['UID' => 'UID:event-uid']
            + self::boundsOf($kind, self::SERIES_START)
            + ['RRULE' => 'RRULE:FREQ=DAILY;COUNT=30']
            + self::sharedPropertiesOf(),
            $changes
        );
    }

    private static function override(SeriesKind $kind, string $day, array $changes = []): array {
        return self::applyChanges(
            ['UID' => 'UID:event-uid', 'RECURRENCE-ID' => self::recurrenceIdLine($kind, $day)]
            + self::boundsOf($kind, $day)
            + self::sharedPropertiesOf(),
            $changes
        );
    }

    private static function boundsOf(SeriesKind $kind, string $day): array {
        return $kind === SeriesKind::Timed
            ? ['DTSTART' => 'DTSTART;TZID=Europe/Paris:' . $day . 'T090000', 'DTEND' => 'DTEND;TZID=Europe/Paris:' . $day . 'T100000']
            : ['DTSTART' => 'DTSTART;VALUE=DATE:' . $day, 'DTEND' => 'DTEND;VALUE=DATE:' . self::addDays($day, 1)];
    }

    private static function sharedPropertiesOf(): array {
        return [
            'SUMMARY' => 'SUMMARY:Daily',
            'LOCATION' => 'LOCATION:Room A',
            'ORGANIZER' => 'ORGANIZER:mailto:bob@example.org',
            'ATTENDEE-BOB' => 'ATTENDEE:mailto:bob@example.org',
            'ATTENDEE-ALICE' => 'ATTENDEE:mailto:alice@example.org',
        ];
    }

    private static function recurrenceIdLine(SeriesKind $kind, string $day): string {
        return $kind === SeriesKind::Timed
            ? 'RECURRENCE-ID;TZID=Europe/Paris:' . $day . 'T090000'
            : 'RECURRENCE-ID;VALUE=DATE:' . $day;
    }

    private static function floatingRecurrenceIdLine(string $day): string {
        return 'RECURRENCE-ID:' . $day . 'T090000';
    }

    private static function exdateLine(SeriesKind $kind, string $day): string {
        return $kind === SeriesKind::Timed
            ? 'EXDATE;TZID=Europe/Paris:' . $day . 'T090000'
            : 'EXDATE;VALUE=DATE:' . $day;
    }

    /**
     * @param array<string, ?string> $changes property key => replacement line, or null to remove it
     */
    private static function applyChanges(array $properties, array $changes): array {
        foreach ($changes as $key => $line) {
            if ($line === null) {
                unset($properties[$key]);
            } else {
                $properties[$key] = $line;
            }
        }

        return $properties;
    }

    private static function calendar(array ...$events): string {
        $calendar = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n";
        foreach ($events as $properties) {
            $calendar .= "BEGIN:VEVENT\r\n" . implode("\r\n", $properties) . "\r\nEND:VEVENT\r\n";
        }

        return $calendar . "END:VCALENDAR\r\n";
    }

    /**
     * A calendar whose events use a time zone the zone database does not know
     * by its TZID, which vobject resolves from the embedded VTIMEZONE.
     */
    private static function customTimeZoneCalendar(string $timeZoneProperties, string $events, string $offset = '+0100'): string {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\n"
            . "BEGIN:VTIMEZONE\r\nTZID:Custom\r\n$timeZoneProperties\r\n"
            . "BEGIN:STANDARD\r\nDTSTART:19700101T000000\r\nTZOFFSETFROM:$offset\r\nTZOFFSETTO:$offset\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
            . $events
            . "END:VCALENDAR\r\n";
    }

    private static function customTimeZoneSeries(string $count): string {
        return "BEGIN:VEVENT\r\nUID:event-uid\r\nDTSTART;TZID=Custom:20350104T100000\r\nDTEND;TZID=Custom:20350104T110000\r\n"
            . "RRULE:FREQ=DAILY;$count\r\nSUMMARY:Daily\r\nORGANIZER:mailto:org@example.org\r\n"
            . "ATTENDEE:mailto:att@example.org\r\nDTSTAMP:20350101T000000Z\r\nEND:VEVENT\r\n";
    }

    private static function addDays(string $day, int $days): string {
        return (new \DateTimeImmutable($day))->modify('+' . $days . ' day')->format('Ymd');
    }

    private function assertRefused(string $oldObject, string $newObject, string $propertyName): void {
        $this->assertParsedRefused(Reader::read($oldObject), Reader::read($newObject), $propertyName);
    }

    private function assertParsedRefused(VCalendar $oldObject, VCalendar $newObject, string $propertyName): void {
        try {
            AttendeeSchedulingObjectChangeGuard::assertAllowed($oldObject, $newObject, self::FORBIDDEN_PROPERTIES);
            $this->fail($propertyName . ' change should be refused');
        } catch (ForbiddenAttendeeSchedulingObjectChange $e) {
            $this->assertSame('Attendees are not allowed to change ' . $propertyName . ' on scheduling objects', $e->getMessage());
        }
    }

    private function assertAllowed(string $oldObject, string $newObject): void {
        AttendeeSchedulingObjectChangeGuard::assertAllowed(Reader::read($oldObject), Reader::read($newObject), self::FORBIDDEN_PROPERTIES);

        $this->addToAssertionCount(1);
    }

    // GHSA-wv3w-xq76-fc47: a copy without master whose override carries an RRULE is expanded by EventIterator
    #[DataProvider('seriesKinds')]
    public function testRecurringOverrideWithoutMasterIsRefused(SeriesKind $kind): void {
        $movedOverride = self::override($kind, self::OCCURRENCE, ['SUMMARY' => 'SUMMARY:Moved by organizer']);

        $this->assertRefused(
            self::calendar(self::master($kind), $movedOverride),
            self::calendar(self::override($kind, self::OCCURRENCE, [
                'SUMMARY' => 'SUMMARY:Moved by organizer',
                'RRULE' => 'RRULE:FREQ=DAILY;COUNT=5',
            ])),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    public function testAMasterTurnedIntoAnOverrideMayNotChangeItsRecurrence(SeriesKind $kind): void {
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind, [
                'RECURRENCE-ID' => self::recurrenceIdLine($kind, self::SERIES_START),
                'RRULE' => 'RRULE:FREQ=DAILY;COUNT=60',
            ])),
            'DTSTART'
        );
    }

    #[DataProvider('seriesKinds')]
    public function testAMasterTurnedIntoAnOverrideKeepsTheOrganizerExclusions(SeriesKind $kind): void {
        $exdate = self::exdateLine($kind, self::OCCURRENCE);
        $other = self::exdateLine($kind, self::addDays(self::OCCURRENCE, 1));
        $old = self::calendar(self::master($kind, ['EXDATE' => $exdate]));
        $override = fn(array $changes) => self::calendar(self::master($kind,
            ['RECURRENCE-ID' => self::recurrenceIdLine($kind, self::SERIES_START)] + $changes));

        $this->assertRefused($old, $override([]), 'DTSTART');
        // Excluding more, in other lines, only removes instances
        $this->assertAllowed($old, $override(['EXDATE' => $other, 'EXDATE-2' => $exdate]));
    }

    #[DataProvider('seriesKinds')]
    public function testDroppingOneOfTheOrganizerMastersIsRefused(SeriesKind $kind): void {
        $first = self::master($kind);
        $last = self::master($kind, ['SUMMARY' => 'SUMMARY:Second']);

        $this->assertRefused(self::calendar($first, $last), self::calendar($first), 'DTSTART');
        $this->assertRefused(self::calendar($first, $last), self::calendar($last), 'DTSTART');
    }

    #[DataProvider('seriesKinds')]
    public function testDroppingEveryOrganizerMasterKeepsTheOverrides(SeriesKind $kind): void {
        $answered = self::override($kind, self::OCCURRENCE, ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org']);

        $this->assertAllowed(
            self::calendar(self::master($kind), self::master($kind, ['SUMMARY' => 'SUMMARY:Second']), self::override($kind, self::OCCURRENCE)),
            self::calendar($answered)
        );
    }

    #[DataProvider('seriesKinds')]
    public function testCopiesOfTheSameMasterMayBeMerged(SeriesKind $kind): void {
        $this->assertAllowed(
            self::calendar(self::master($kind), self::master($kind)),
            self::calendar(self::master($kind, ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org']))
        );
    }

    #[DataProvider('seriesKinds')]
    public function testOneOfTheCopiesOfTheSameMasterMayBeAnswered(SeriesKind $kind): void {
        $old = self::calendar(self::master($kind), self::master($kind));
        $answered = self::master($kind, ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org']);

        $this->assertAllowed($old, self::calendar($answered, self::master($kind)));
        $this->assertAllowed($old, self::calendar(self::master($kind), $answered));
        // An organizer-owned change still makes another series
        $this->assertRefused($old, self::calendar($answered, self::master($kind, ['SUMMARY' => 'SUMMARY:Rewritten'])), 'DTSTART');
    }

    #[DataProvider('seriesKinds')]
    public function testAnInvitationToOneOccurrenceCanStillBeAnswered(SeriesKind $kind): void {
        $occurrence = self::override($kind, self::OCCURRENCE);

        $this->assertAllowed(
            self::calendar($occurrence),
            self::calendar(self::override($kind, self::OCCURRENCE, [
                'ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org',
            ]))
        );
    }

    #[DataProvider('seriesKinds')]
    public function testAnOrganizerSentRecurringOverrideWithoutMasterCanBeAnsweredButNotRewritten(SeriesKind $kind): void {
        $promoted = self::override($kind, self::OCCURRENCE, ['RRULE' => 'RRULE:FREQ=DAILY;COUNT=5']);
        $old = self::calendar($promoted);

        $this->assertAllowed($old, self::calendar(self::override($kind, self::OCCURRENCE, [
            'RRULE' => 'RRULE:FREQ=DAILY;COUNT=5',
            'ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org',
        ])));
        $this->assertRefused($old, self::calendar(self::override($kind, self::OCCURRENCE, [
            'RRULE' => 'RRULE:FREQ=DAILY;COUNT=9',
        ])), 'DTSTART');
        $this->assertRefused($old, self::calendar(self::override($kind, self::OCCURRENCE, [
            'RRULE' => 'RRULE:FREQ=DAILY;COUNT=5',
            'SUMMARY' => 'SUMMARY:Rewritten',
        ])), 'SUMMARY');
    }

    #[DataProvider('seriesKinds')]
    public function testASecondMasterIsRefused(SeriesKind $kind): void {
        // EventIterator expands the last VEVENT without RECURRENCE-ID
        $this->assertRefused(
            self::calendar(self::master($kind)),
            self::calendar(self::master($kind), self::master($kind, ['SUMMARY' => 'SUMMARY:Rewritten'])),
            'DTSTART'
        );
    }

    public static function organizerOwnedLinesWhoseNameSabreRepairs(): iterable {
        foreach (SeriesKind::cases() as $kind) {
            yield "$kind->value / SUMMARY" => [$kind, '..SUMMARY:Rewritten', 'SUMMARY'];
            yield "$kind->value / LOCATION" => [$kind, '..LOCATION:Elsewhere', 'LOCATION'];
            yield "$kind->value / ORGANIZER" => [$kind, '..ORGANIZER:mailto:mallory@example.org', 'ORGANIZER'];
            yield "$kind->value / DTSTART" => [$kind, '..DTSTART;VALUE=DATE:20350102', 'DTSTART'];
        }
    }

    // linagora/esn-sabre#1030: Sabre's REPAIR renames ".SUMMARY" to SUMMARY but leaves it filed under its old name
    #[DataProvider('organizerOwnedLinesWhoseNameSabreRepairs')]
    public function testAttendeeCannotChangeAnOrganizerOwnedFieldThroughALineWhoseNameSabreRepaired(SeriesKind $kind, string $line, string $propertyName): void {
        $newObject = Reader::read(self::calendar(['REPAIRED' => $line] + self::master($kind)));
        // what Sabre\CalDAV\Plugin::validateICalendar does before emitting calendarObjectChange
        $newObject->validate(\Sabre\VObject\Node::PROFILE_CALDAV | \Sabre\VObject\Node::REPAIR);

        $this->assertParsedRefused(Reader::read(self::calendar(self::master($kind))), $newObject, $propertyName);
    }

    #[DataProvider('seriesKinds')]
    public function testOrganizerSentMastersCanBeAnsweredButNotRewritten(SeriesKind $kind): void {
        $old = self::calendar(self::master($kind), self::master($kind, ['SUMMARY' => 'SUMMARY:Second']));

        $this->assertAllowed($old, self::calendar(
            self::master($kind, ['ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org']),
            self::master($kind, ['SUMMARY' => 'SUMMARY:Second', 'ATTENDEE-ALICE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org'])
        ));
        $this->assertRefused($old, self::calendar(
            self::master($kind),
            self::master($kind, ['SUMMARY' => 'SUMMARY:Rewritten'])
        ), 'SUMMARY');
    }
}
