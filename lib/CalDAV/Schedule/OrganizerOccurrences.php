<?php

namespace ESN\CalDAV\Schedule;

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Recur\EventIterator;

/**
 * Looks up occurrences of an organizer's calendar object by instant. The
 * overrides are indexed and the series is expanded at most once, whatever the
 * number of lookups: the object must not change in between.
 */
class OrganizerOccurrences {
    private VCalendar $calendarObject;

    /** @var array<int, true>|null instants of the RECURRENCE-IDs */
    private ?array $exceptionTimestamps = null;

    /** @var array<int, array>|null overrides by the instant they start at */
    private ?array $exceptionsByStart = null;

    private ?EventIterator $iterator = null;

    /** @var array<int, true> instants the series was expanded to, each later than all the previous ones */
    private array $generatedTimestamps = [];

    private int $lastGeneratedTimestamp = PHP_INT_MIN;

    /** No occurrence can be read after $lastGeneratedTimestamp. */
    private bool $isExpanded = false;

    public function __construct(VCalendar $calendarObject) {
        $this->calendarObject = $calendarObject;
    }

    public function hasExceptionWithRecurrenceTimestamp(int $timestamp): bool {
        if ($this->exceptionTimestamps === null) {
            $this->exceptionTimestamps = [];
            foreach ($this->calendarObject->VEVENT as $vevent) {
                $recurrenceTimestamp = isset($vevent->{'RECURRENCE-ID'})
                    ? CalendarObjectHelper::dateTimeTimestamp($vevent->{'RECURRENCE-ID'})
                    : null;
                if ($recurrenceTimestamp !== null) {
                    $this->exceptionTimestamps[$recurrenceTimestamp] = true;
                }
            }
        }

        return isset($this->exceptionTimestamps[$timestamp]);
    }

    /**
     * Whether the master VEVENT's recurrence set (RRULE / RDATE minus EXDATE)
     * has an occurrence starting at the given instant, overrides aside.
     */
    public function masterGeneratesOccurrenceAt(int $timestamp): bool {
        if ($timestamp > $this->lastGeneratedTimestamp && !$this->isExpanded) {
            $this->expandUntil($timestamp);
        }

        return isset($this->generatedTimestamps[$timestamp]);
    }

    private function expandUntil(int $timestamp): void {
        try {
            if ($this->iterator === null) {
                if (!CalendarObjectHelper::hasMasterEvent($this->calendarObject)) {
                    $this->isExpanded = true;
                    return;
                }
                $this->iterator = new EventIterator([CalendarObjectHelper::findMasterEvent($this->calendarObject)]);
            }

            for (; $this->iterator->valid(); $this->iterator->next()) {
                $start = $this->iterator->getDtStart()->getTimestamp();
                if ($start > $this->lastGeneratedTimestamp) {
                    $this->generatedTimestamps[$start] = true;
                    $this->lastGeneratedTimestamp = $start;
                }
                if ($start >= $timestamp) {
                    return;
                }
            }
        } catch (\Throwable) {
            // The occurrences read so far stand, the later ones cannot be told.
        }
        $this->isExpanded = true;
    }

    /**
     * The only override starting at the timestamp, or null when none or several do.
     */
    public function findSingleExceptionByStartTimestamp(int $timestamp) {
        if ($this->exceptionsByStart === null) {
            $this->exceptionsByStart = [];
            foreach ($this->calendarObject->select('VEVENT') as $vevent) {
                // Skips the master VEVENT, and overrides whose RECURRENCE-ID is not a date-time.
                if (CalendarObjectHelper::dateTimeTimestamp($vevent->{'RECURRENCE-ID'}) === null) {
                    continue;
                }
                $start = CalendarObjectHelper::dateTimeTimestamp($vevent->DTSTART);
                if ($start !== null) {
                    $this->exceptionsByStart[$start][] = $vevent;
                }
            }
        }
        $matchingExceptions = $this->exceptionsByStart[$timestamp] ?? [];

        return count($matchingExceptions) === 1 ? $matchingExceptions[0] : null;
    }
}
