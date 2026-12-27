<?php

namespace ESN\CalDAV\Validation;

use ESN\Utils\Env;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;

/**
 * Upper bounds on the content of the events stored by the server.
 *
 * Each limit is configured through its own setting, with the conventions of
 * SABRE_MAX_RECURRENCES:
 *   - a positive value is used as the limit
 *   - a negative value disables the limit altogether
 *   - unset, zero or unparseable values keep the default
 *
 * An object stored above a limit (before the limit existed, or before it was
 * lowered) stays usable: it can be written as long as the exceeding count does
 * not grow, and it keeps being scheduled.
 */
class CalendarObjectLimits {

    const MAX_ALARMS_PER_EVENT = 'SABRE_MAX_ALARMS_PER_EVENT';
    const MAX_OVERRIDES_PER_OBJECT = 'SABRE_MAX_OVERRIDES_PER_OBJECT';
    const MAX_ATTENDEES_PER_EVENT = 'SABRE_MAX_ATTENDEES_PER_EVENT';

    const DEFAULTS = [
        self::MAX_ALARMS_PER_EVENT => 50,
        self::MAX_OVERRIDES_PER_OBJECT => 1000,
        self::MAX_ATTENDEES_PER_EVENT => 1000,
    ];

    const UNLIMITED = Env::UNLIMITED;

    static function resolve(string $setting): int {
        return Env::getLimit($setting, self::DEFAULTS[$setting]);
    }

    /**
     * A client writes $calendar: it may not exceed a limit, unless the stored object already
     * has as much.
     *
     * @param callable(): ?VCalendar $storedCalendar the object being replaced, only read when a limit is exceeded
     * @throws CalendarObjectLimitExceeded
     */
    function assertWritable(VCalendar $calendar, callable $storedCalendar): void {
        $this->assertNoMoreThanIn($storedCalendar, $this->exceededLimits($calendar));
    }

    /**
     * An iTIP REQUEST brings $calendar to its recipient: it may not take the recipient's copy
     * over a limit, unless the organizer stores an event having as much on this server. A copy
     * already above a limit follows the event of its organizer.
     *
     * @param ?VCalendar $storedCalendar the copy before the message, null when there is none
     * @param callable(): ?VCalendar $organizerCalendar the organizer's object, only read when a limit is exceeded
     * @param ?string[] $settings the limits to check, all of them by default
     * @throws CalendarObjectLimitExceeded
     */
    function assertDeliverable(VCalendar $calendar, ?VCalendar $storedCalendar, callable $organizerCalendar,
        ?array $settings = null): void {
        $exceeded = $this->exceededLimits($calendar, $settings);
        if ($exceeded && $storedCalendar) {
            $exceeded = array_diff_key($exceeded, $this->exceededLimits($storedCalendar, array_keys($exceeded)));
        }

        $this->assertNoMoreThanIn($organizerCalendar, $exceeded);
    }

    /**
     * @param callable(): ?VCalendar $reference
     * @param array<string, int> $exceeded counts above their limit, by setting
     */
    private function assertNoMoreThanIn(callable $reference, array $exceeded): void {
        if (!$exceeded) {
            return;
        }

        $calendar = $reference();
        foreach ($exceeded as $setting => $count) {
            if (!$calendar || $count > $this->count($setting, $calendar)) {
                throw $this->limitExceeded($setting, $count, self::resolve($setting));
            }
        }
    }

    /**
     * @return array<string, int> the count of $calendar for each limit it exceeds, by setting
     */
    private function exceededLimits(VCalendar $calendar, ?array $settings = null): array {
        $exceeded = [];
        foreach ($settings ?? array_keys(self::DEFAULTS) as $setting) {
            $limit = self::resolve($setting);
            if ($limit === self::UNLIMITED) {
                continue;
            }
            $count = $this->count($setting, $calendar);
            if ($count > $limit) {
                $exceeded[$setting] = $count;
            }
        }

        return $exceeded;
    }

    private function count(string $setting, VCalendar $calendar): int {
        // select() also returns the properties named VEVENT of a stored object
        $vevents = array_filter($calendar->select('VEVENT'), fn($vevent) => $vevent instanceof Component);

        return match ($setting) {
            self::MAX_ALARMS_PER_EVENT => $this->maxPerEvent($vevents, 'VALARM'),
            self::MAX_OVERRIDES_PER_OBJECT => count(array_filter($vevents, fn(Component $vevent) => isset($vevent->{'RECURRENCE-ID'}))),
            self::MAX_ATTENDEES_PER_EVENT => max($this->maxPerEvent($vevents, 'ATTENDEE'), $this->distinctAttendees($vevents)),
        };
    }

    /**
     * The count of the VEVENT having the most of them: an override added to an event already
     * above the limit repeats what its master has.
     */
    private function maxPerEvent(array $vevents, string $name): int {
        return max([0, ...array_map(fn(Component $vevent) => count($vevent->select($name)), $vevents)]);
    }

    /**
     * The attendees of the event over all its occurrences: a write sends each of them a
     * message holding the whole object.
     */
    private function distinctAttendees(array $vevents): int {
        $attendees = [];
        foreach ($vevents as $vevent) {
            foreach ($vevent->select('ATTENDEE') as $attendee) {
                $attendees[strtolower(trim((string) $attendee->getValue()))] = true;
            }
        }

        return count($attendees);
    }

    private function limitExceeded(string $setting, int $count, int $limit): CalendarObjectLimitExceeded {
        return match ($setting) {
            self::MAX_ALARMS_PER_EVENT => new CalendarObjectLimitExceeded("A VEVENT has $count VALARM components, at most $limit are allowed"),
            self::MAX_OVERRIDES_PER_OBJECT => new CalendarObjectLimitExceeded("The calendar object has $count VEVENT components with a RECURRENCE-ID, at most $limit are allowed"),
            self::MAX_ATTENDEES_PER_EVENT => new MaxAttendeesPerInstanceExceeded("The event has $count attendees, at most $limit are allowed in one VEVENT and over all its occurrences"),
        };
    }
}
