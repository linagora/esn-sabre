<?php

namespace ESN\CalDAV\Backend\Service;

use ESN\CalDAV\RecurrenceExpansionLimit;
use ESN\Utils\Utils;
use ESN\Utils\VObjectCache;
use \Sabre\DAV\Exception\BadRequest;
use \Sabre\VObject;
use \Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;

/**
 * Calendar Data Normalizer
 *
 * Handles normalization and extraction of calendar data metadata including:
 * - Component type detection
 * - UID extraction
 * - Occurrence date calculations (first/last)
 * - Recurring event handling
 * - ETags and size calculation
 */
class CalendarDataNormalizer {
    /**
     * The end of the window of a series whose last instance is not computed (infinite, beyond the walk budget,
     * unexpandable): the series stays in every time-range query from its start on, the post-filter decides. It
     * used to be 2038-01-01, which dropped every instance after it, and a series starting later altogether.
     */
    const OPEN_END = '9999-12-31T23:59:59Z';

    private const ONE_DAY = 86400;

    /** Indexed as DateTime::format('w') numbers them */
    private const WEEK_DAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];

    /** The RRULE parts a COUNT series may hold to be bounded without a walk, by FREQ */
    private const COUNT_BOUND_PARTS = [
        'DAILY' => ['FREQ', 'COUNT', 'INTERVAL', 'UNTIL', 'WKST'],
        'WEEKLY' => ['FREQ', 'COUNT', 'INTERVAL', 'UNTIL', 'WKST', 'BYDAY'],
    ];

    /** @var VObjectCache */
    private $vObjectCache;

    /**
     * @param VObjectCache|null $vObjectCache Shared with the plugins handling the
     *                                        request, so denormalizing the payload
     *                                        a plugin just parsed costs nothing.
     */
    public function __construct(?VObjectCache $vObjectCache = null) {
        $this->vObjectCache = $vObjectCache ?: new VObjectCache();
    }

    /**
     * Extract denormalized metadata from calendar data
     *
     * @param string $calendarData iCalendar data
     * @return array Array with etag, size, componentType, firstOccurence, lastOccurence, uid, classification, recurring
     * @throws \Sabre\DAV\Exception\BadRequest If no valid component found
     */
    public function getDenormalizedData($calendarData) {
        // Read only: every helper below inspects the tree without touching it,
        // so the shared document can be used as is.
        $vObject = $this->vObjectCache->read($calendarData);

        $component = $this->findMainComponent($vObject);
        $this->validateComponent($component);

        $componentType = $component->name;
        $uid = (string) $component->UID;
        $classification = $this->calculateClassification($vObject);

        list($firstOccurence, $lastOccurence) = $this->calculateOccurrences($component, $vObject);

        return [
            'etag' => md5($calendarData),
            'size' => strlen($calendarData),
            'componentType' => $componentType,
            'firstOccurence' => $firstOccurence,
            'lastOccurence'  => $lastOccurence,
            'uid' => $uid,
            'classification' => $classification,
            'recurring' => $this->isRecurring($vObject),
        ];
    }

    /**
     * Whether the occurrence range may be a hull rather than the exact bounds
     * of a single event: a time-range calendar-query can then only be answered
     * by expanding the object.
     *
     * A lone VEVENT without RRULE nor RDATE has a single instance whose bounds
     * are exactly the stored firstoccurence / lastoccurence, computed as
     * VEvent::isInTimeRange computes them.
     *
     * @param VObject\Component\VCalendar $vObject
     * @return bool
     */
    private function isRecurring($vObject) {
        $events = Utils::eventComponents($vObject);

        return count($events) !== 1
            || isset($events[0]->RRULE)
            || isset($events[0]->RDATE);
    }

    /**
     * Every read-side privacy gate trusts the stored classification: an object
     * is private as soon as one of its components is, typically a private
     * override of a public series, whatever the component order.
     *
     * @param VObject\Component\VCalendar $vObject
     * @return string|null The first private CLASS, else the first CLASS
     */
    private function calculateClassification($vObject) {
        $classification = null;
        // The components the read-side sanitiser reduces: the two rules must not drift apart
        foreach (Utils::privacyComponents($vObject) as $component) {
            if (!isset($component->CLASS)) {
                continue;
            }
            $value = Utils::normalizeClassification($component->CLASS);
            if ($classification === null
                || (Utils::isPrivateClassification($value) && !Utils::isPrivateClassification($classification))) {
                $classification = $value;
            }
        }
        return $classification;
    }

    /**
     * Find the main component (non-VTIMEZONE)
     *
     * @param VObject\Component\VCalendar $vObject
     * @return VObject\Component|null Main component or null
     */
    private function findMainComponent($vObject) {
        foreach($vObject->getComponents() as $component) {
            if ($component->name !== 'VTIMEZONE') {
                return $component;
            }
        }
        return null;
    }

    /**
     * Validate that a valid component was found
     *
     * @param VObject\Component|null $component
     * @throws \Sabre\DAV\Exception\BadRequest If component is null
     */
    private function validateComponent($component) {
        if (!$component) {
            throw new \Sabre\DAV\Exception\BadRequest('Calendar objects must have a VJOURNAL, VEVENT or VTODO component');
        }
    }

    /**
     * Calculate first and last occurrence timestamps
     *
     * @param VObject\Component $component
     * @param VObject\Component\VCalendar $vObject
     * @return array [firstOccurence, lastOccurence] or [null, null] for non-VEVENT
     */
    private function calculateOccurrences($component, $vObject) {
        if ($component->name !== 'VEVENT') {
            return [null, null];
        }

        $firstOccurence = null;
        $lastOccurence = null;

        // An attendee calendar object may contain detached instances without a
        // recurring master. Include every stored VEVENT in the denormalized
        // range so MongoDB does not discard later instances before post-filtering.
        foreach (Utils::eventComponents($vObject) as $event) {
            $this->validateEventDates($event);

            list($start, $end) = $this->calculateEventWindow($event);
            // A negative DURATION must never yield a window ending before it starts.
            $end = max($start, $end);

            $firstOccurence = $firstOccurence === null ? $start : min($firstOccurence, $start);
            $lastOccurence = $lastOccurence === null ? $end : max($lastOccurence, $end);
        }

        return [$firstOccurence, $lastOccurence];
    }

    /**
     * Ensure the dates the occurrence range is computed from can be read:
     * neither the CalDAV write pipeline nor iTIP delivery guarantee that
     * DTSTART/DTEND hold date-times (VALUE=PERIOD is legal syntax) nor that
     * DURATION is non empty.
     *
     * @param VObject\Component $event
     * @throws BadRequest If a date property cannot be read
     */
    private function validateEventDates($event) {
        if (!$event->DTSTART instanceof DateTimeProperty) {
            throw new BadRequest('VEVENT must have a DTSTART holding a DATE or DATE-TIME value');
        }

        if (isset($event->DTEND) && !$event->DTEND instanceof DateTimeProperty) {
            throw new BadRequest('VEVENT DTEND must hold a DATE or DATE-TIME value');
        }

        if (isset($event->DURATION)) {
            $this->parseDuration($event->DURATION);
        }
    }

    /**
     * @param VObject\Property $duration
     * @return \DateInterval
     * @throws BadRequest If the value is not a valid DURATION
     */
    private function parseDuration($duration) {
        $value = (string) $duration->getValue();

        try {
            // An empty value is not rejected by the parser but read out of bounds.
            if ($value !== '') {
                return VObject\DateTimeParser::parseDuration($value);
            }
        } catch (VObject\InvalidDataException $e) {
            // Rejected below, like an empty value
        }

        throw new BadRequest('VEVENT DURATION must hold a valid DURATION value');
    }

    /**
     * Calculate the first and last occurrence timestamps of a VEVENT
     *
     * A recurring event (RRULE or RDATE: only the iterator sees the instances
     * an RDATE generates, possibly before DTSTART) is expanded by a single
     * iterator: its first position gives the start, and the end walk goes on
     * from there.
     *
     * @param VObject\Component $component
     * @return int[] [first occurrence, last occurrence]
     */
    private function calculateEventWindow($component) {
        $start = $component->DTSTART->getDateTime()->getTimeStamp();

        if (!isset($component->RRULE) && !isset($component->RDATE)) {
            return [$start, $this->calculateSimpleEndDate($component)];
        }

        try {
            $it = new VObject\Recur\EventIterator($component);

            // The iterator yields instances in chronological order, RDATE values
            // included, so its first instance is the earliest one.
            $first = $it->valid() ? $it->getDtStart()->getTimeStamp() : $start;
        } catch (\Exception $e) {
            // The start falls back to DTSTART, the end to an open-ended window.
            return [$start, $this->openEndedFallback($component, $e)];
        }

        return [min($start, $first), $this->calculateRecurringEndDate($component, $it)];
    }

    /**
     * Calculate end date for non-recurring event
     *
     * @param VObject\Component $component
     * @return int End timestamp
     */
    private function calculateSimpleEndDate($component) {
        // Has explicit DTEND
        if (isset($component->DTEND)) {
            return $component->DTEND->getDateTime()->getTimeStamp();
        }

        // Has DURATION
        if (isset($component->DURATION)) {
            $endDate = $component->DTSTART->getDateTime()->add(
                $this->parseDuration($component->DURATION)
            );
            return $endDate->getTimeStamp();
        }

        // All-day event (no time)
        if (!$component->DTSTART->hasTime()) {
            $endDate = $component->DTSTART->getDateTime()->modify('+1 day');
            return $endDate->getTimeStamp();
        }

        // Instantaneous event (same as start)
        return $component->DTSTART->getDateTime()->getTimeStamp();
    }

    /**
     * Calculate end date for recurring event
     *
     * The event is expanded on its own, as the calendar-query post-filter
     * does (VEvent::isInTimeRange). An override is a single instance: the
     * iterator ignores an RRULE or RDATE it carries. Instances moved by an
     * override are covered by that override's own entry.
     *
     * @param VObject\Component $component
     * @param VObject\Recur\EventIterator $it rewound on the first instance
     * @return int End timestamp
     */
    private function calculateRecurringEndDate($component, $it) {
        try {
            if ($it->isInfinite()) {
                return self::openEnd();
            }

            $bound = $this->recurrenceRuleBound($component, $it);
            if ($bound !== null) {
                return $bound;
            }

            return $this->findLastRecurrenceDate($it);
        } catch (\Throwable $e) {
            // vobject also throws Error and TypeError on malformed rules, and DateTime past its years.
            return $this->openEndedFallback($component, $e);
        }
    }

    /**
     * Be lenient: a malformed recurrence (e.g. an invalid RRULE UNTIL value) must not
     * crash the whole request. We log the problem and fall back to treating the event as
     * open-ended so it stays discoverable by time-range queries instead of being lost.
     *
     * @param VObject\Component $component
     * @param \Throwable $e
     * @return int OPEN_END
     */
    private function openEndedFallback($component, \Throwable $e) {
        error_log('CalendarDataNormalizer: could not expand recurrence for UID '
            . \ESN\Utils\Utils::quoted((string) $component->UID) . ', falling back to open-ended: ' . \ESN\Utils\Utils::quoted($e->getMessage()));

        return self::openEnd();
    }

    private static function openEnd(): int {
        return (new \DateTime(self::OPEN_END))->getTimeStamp();
    }

    /**
     * The end of the window of a series bounded by its RRULE alone, without
     * walking its instances, or null when the instances must be walked.
     *
     * The window of a recurring row is a hull, always post-filtered: it must
     * never end before an instance does, and may end later.
     * - UNTIL, without COUNT nor RDATE: no instance starts after UNTIL
     *   (RFC 5545 3.3.10), and each one lasts as long as the master (EXDATE
     *   only removes instances). A day is added when UNTIL is a DATE or the
     *   times are floating or all-day, whose reading depends on a time zone.
     * - COUNT: see countBound().
     *
     * @param VObject\Component $component
     * @param VObject\Recur\EventIterator $it rewound on the first instance
     * @return int|null
     */
    private function recurrenceRuleBound($component, $it) {
        // The iterator ignores the RRULE of an override and prefers RDATE to it.
        if (isset($component->{'RECURRENCE-ID'}) || isset($component->RDATE)
            || count($component->select('RRULE')) !== 1) {
            return null;
        }

        $parts = array_change_key_case($component->RRULE->getParts(), CASE_UPPER);

        if (isset($parts['COUNT'])) {
            return $this->countBound($component, $it, $parts);
        }

        if (!isset($parts['UNTIL']) || !is_string($parts['UNTIL'])) {
            return null;
        }

        $firstStart = $it->getDtStart();
        // Read as the iterator reads it.
        $until = VObject\DateTimeParser::parse($parts['UNTIL'], $firstStart->getTimezone());

        $end = max($until->getTimeStamp(), $firstStart->getTimeStamp()) + $this->instanceDuration($it);
        if (strlen($parts['UNTIL']) === 8 || $this->readInAZone($component)) {
            $end += self::ONE_DAY;
        }

        return min($end, self::openEnd());
    }

    /**
     * The end of the window of a series bounded by COUNT, or null when its
     * instances must be walked.
     *
     * - COUNT above the walk budget: OPEN_END, as the walk would give up.
     * - A rule generating its instances in every period (see
     *   countSpanInDays()): its last instance starts that many days after the
     *   first one. EXDATE only removes instances, so the window never ends
     *   before the last one. A day is added unless DTSTART is an UTC time, for
     *   DST changes and times read in a time zone.
     *
     * @param VObject\Component $component
     * @param VObject\Recur\EventIterator $it rewound on the first instance
     * @param array $parts RRULE parts, upper-case names
     * @return int|null
     */
    private function countBound($component, $it, array $parts) {
        if ((int) $parts['COUNT'] > $this->walkBudget()) {
            return self::openEnd();
        }

        // An excluded DTSTART makes the first instance later: the span counted
        // from there only ends later than the series does.
        $firstStart = $it->getDtStart();
        $spanInDays = $this->countSpanInDays($parts, $firstStart);
        if ($spanInDays === null) {
            return null;
        }

        // Past OPEN_END, the date arithmetic below would leave the years DateTime can write.
        if ($spanInDays * self::ONE_DAY >= self::openEnd() - $firstStart->getTimeStamp()) {
            return self::openEnd();
        }

        $lastStart = $firstStart->add(new \DateInterval('P' . $spanInDays . 'D'));
        $slack = $this->startsInUtc($component) ? 0 : self::ONE_DAY;

        return min($lastStart->getTimeStamp() + $this->instanceDuration($it) + $slack, self::openEnd());
    }

    /**
     * How many days separate the first and the last instance of a COUNT
     * series, or null when the rule may skip periods and its instances must be
     * walked.
     *
     * Only rules generating their instances in every period are computed:
     * FREQ=DAILY without BY part, and FREQ=WEEKLY with at most a BYDAY
     * without ordinal.
     *
     * @param array $parts RRULE parts, upper-case names
     * @param \DateTimeInterface $firstStart
     * @return int|null
     */
    private function countSpanInDays(array $parts, $firstStart) {
        $freq = is_string($parts['FREQ'] ?? null) ? strtoupper($parts['FREQ']) : '';
        $count = $this->positiveInteger($parts['COUNT']);
        $interval = $this->positiveInteger($parts['INTERVAL'] ?? '1');
        $unsupportedParts = array_diff(array_keys($parts), self::COUNT_BOUND_PARTS[$freq] ?? []);

        if (!isset(self::COUNT_BOUND_PARTS[$freq]) || $count === null || $interval === null || $unsupportedParts) {
            return null;
        }

        return $freq === 'DAILY'
            ? ($count - 1) * $interval
            : $this->weeklySpanInDays($parts, $count, $interval, $firstStart);
    }

    /**
     * How many days separate the first and the last instance of a weekly
     * COUNT series, or null when its WKST or BYDAY is not supported.
     *
     * As Sabre expands it, DTSTART is the first instance even off BYDAY; the
     * following ones are the BYDAY days left in its week, then those of every
     * INTERVAL-th week, weeks starting on WKST.
     *
     * @param array $parts RRULE parts, upper-case names
     * @param int $count
     * @param int $interval
     * @param \DateTimeInterface $firstStart
     * @return int|null
     */
    private function weeklySpanInDays(array $parts, $count, $interval, $firstStart) {
        $weekStart = $this->weekDayNumbers((array) ($parts['WKST'] ?? 'MO'));
        $startDay = (int) $firstStart->format('w');
        $days = isset($parts['BYDAY']) ? $this->weekDayNumbers((array) $parts['BYDAY']) : [$startDay];
        if ($weekStart === null || count($weekStart) !== 1 || $days === null) {
            return null;
        }

        $offsetInWeek = fn (int $day) => ($day - $weekStart[0] + 7) % 7;
        $offsets = array_values(array_unique(array_map($offsetInWeek, $days)));
        sort($offsets);
        $startOffset = $offsetInWeek($startDay);
        $laterInFirstWeek = array_values(array_filter($offsets, fn (int $offset) => $offset > $startOffset));

        $following = $count - 1;
        if ($following <= count($laterInFirstWeek)) {
            return $following === 0 ? 0 : $laterInFirstWeek[$following - 1] - $startOffset;
        }

        $inLaterWeeks = $following - count($laterInFirstWeek);
        $weeks = intdiv($inLaterWeeks - 1, count($offsets)) + 1;
        $lastOffset = $offsets[($inLaterWeeks - 1) % count($offsets)];

        return $weeks * $interval * 7 + $lastOffset - $startOffset;
    }

    /**
     * The numbers (0 for Sunday) of week days without ordinal, or null when
     * one of them is not such a day. Sabre reads WKST as written: another
     * case is left to the walk.
     *
     * @param array $days
     * @return int[]|null
     */
    private function weekDayNumbers(array $days) {
        $numbers = array_map(fn ($day) => array_search($day, self::WEEK_DAYS, true), $days);

        return in_array(false, $numbers, true) ? null : $numbers;
    }

    /**
     * @param mixed $value
     * @return int|null the value when it is a positive integer
     */
    private function positiveInteger($value) {
        return is_string($value) && preg_match('/^0*[1-9]\d{0,8}$/', $value) ? (int) $value : null;
    }

    /**
     * How long each instance of the master lasts, never negative.
     *
     * @param VObject\Recur\EventIterator $it rewound on the first instance
     * @return int seconds
     */
    private function instanceDuration($it) {
        return max(0, $it->getDtEnd()->getTimeStamp() - $it->getDtStart()->getTimeStamp());
    }

    /**
     * Whether the times of the event depend on the time zone they are read in.
     *
     * @param VObject\Component $component
     * @return bool
     */
    private function readInAZone($component) {
        return !$component->DTSTART->hasTime() || $component->DTSTART->isFloating();
    }

    /**
     * Whether DTSTART is an UTC time, whose days all last 24 hours.
     *
     * @param VObject\Component $component
     * @return bool
     */
    private function startsInUtc($component) {
        return !$this->readInAZone($component)
            && $component->DTSTART->getDateTime()->getTimezone()->getName() === 'UTC';
    }

    /**
     * Find the last recurrence date by iterating through occurrences
     *
     * Each instance contributes the later of its start and end, so that a
     * negative duration cannot hide the instances themselves.
     *
     * A series with instances left once the walk has spent its budget is
     * open-ended: the window is a hull and may end later than the last
     * instance, never before. The walk is bounded by the budget only, not by
     * a date, so that a series starting after any date is walked too.
     *
     * @param VObject\Recur\EventIterator $it
     * @return int Last occurrence timestamp
     */
    private function findLastRecurrenceDate($it) {
        $end = max($it->getDtStart(), $it->getDtEnd());
        $budget = $this->walkBudget();

        for ($steps = 0; $it->valid(); $steps++) {
            if ($steps === $budget || $end->getTimeStamp() >= self::openEnd()) {
                return self::openEnd();
            }
            $end = max($end, $it->getDtStart(), $it->getDtEnd());
            $it->next();
        }

        return min($end->getTimeStamp(), self::openEnd());
    }

    /**
     * How many instances the window computation may walk.
     *
     * A positive Settings::$maxRecurrences already stops the iterator. When
     * the limit is disabled, the walk keeps its own bound, so that a dense
     * series (FREQ=HOURLY from year 1015, FREQ=SECONDLY...) cannot hold the
     * request for millions of instances.
     *
     * @return int
     */
    private function walkBudget() {
        $cap = VObject\Settings::$maxRecurrences;

        return $cap > 0 ? $cap : RecurrenceExpansionLimit::DEFAULT_LIMIT;
    }
}
