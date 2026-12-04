<?php

namespace ESN\JSON\CalDAV;

use ESN\Utils\Utils;
use Sabre\VObject;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Property\ICalendar\Duration as DurationProperty;

/**
 * Gives, in place, the result VCalendar::expand() would give for a calendar
 * object holding no recurrence at all: VEVENTs outside the range and every
 * other component (VTIMEZONE included) dropped, DATE-TIMEs in UTC, an end
 * before the start replaced by the start, PRODID of sabre/vobject.
 *
 * expand() builds a new VCALENDAR and clones each event into it: for an object
 * without recurrence that copy is all it costs, and it is avoided here.
 */
class NonRecurringEventNormalizer {

    /**
     * Whether the object holds no RRULE, RDATE nor RECURRENCE-ID, i.e. expand()
     * would only copy, filter and convert its VEVENTs.
     */
    public function supports(VCalendar $vObject): bool {
        foreach (Utils::eventComponents($vObject) as $vevent) {
            if ($this->isRecurrent($vevent)) {
                return false;
            }
        }

        return true;
    }

    public function normalize(VCalendar $vObject, \DateTimeInterface $start, \DateTimeInterface $end): VCalendar {
        $utc = new \DateTimeZone('UTC');
        $utcStart = \DateTimeImmutable::createFromInterface($start)->setTimezone($utc);
        $utcEnd = \DateTimeImmutable::createFromInterface($end)->setTimezone($utc);

        $components = $vObject->getComponents();
        $events = array_filter($components, fn($component) => $component instanceof VEvent);
        $dates = array_map(fn(VEvent $vevent) => EventDates::of($vevent), $events);
        $kept = array_filter(
            $events,
            fn($key) => $dates[$key]->overlaps($utcStart, $utcEnd),
            ARRAY_FILTER_USE_KEY
        );

        // Converted while the VTIMEZONEs their TZIDs refer to are still there.
        array_walk($kept, function (VEvent $vevent, $key) use ($dates) {
            $this->convertToUtc($vevent, $dates[$key]);
            $this->replaceInvertedEnd($vevent, $dates[$key]);
        });
        $dropped = array_filter($components, fn($component) => !in_array($component, $kept, true));
        if ($dropped) {
            $vObject->removeChildren($dropped);
        }
        $this->putDefaultPropertiesFirst($vObject);

        return $vObject;
    }

    private function isRecurrent($vevent): bool {
        return isset($vevent->{'RECURRENCE-ID'}) || isset($vevent->RRULE) || isset($vevent->RDATE);
    }

    private function convertToUtc(VObject\Component $component, EventDates $dates): void {
        foreach ($component->children() as $child) {
            if ($child instanceof DateTimeProperty && $child->hasTime()) {
                $this->convertDateTimeToUtc($child, $dates->dateTimesOf($child));
            } elseif ($child instanceof VObject\Component) {
                $this->convertToUtc($child, $dates);
            }
        }
    }

    /**
     * @param \DateTimeImmutable[]|null $parsedDateTimes its values read in UTC
     *     when already parsed, so that they are not parsed again
     */
    private function convertDateTimeToUtc(DateTimeProperty $property, ?array $parsedDateTimes): void {
        if ($this->isUtc($property)) {
            return;
        }
        $dateTimes = $parsedDateTimes ?? $property->getDateTimes(new \DateTimeZone('UTC'));
        // setDateTimes() matches the other values to the zone of the first.
        $dateTimes[0] = $dateTimes[0]->setTimezone(new \DateTimeZone('UTC'));
        $property->setDateTimes($dateTimes);
    }

    private function isUtc(DateTimeProperty $property): bool {
        $parts = $property->getParts();

        return !isset($property['TZID'])
            && $parts !== []
            && array_reduce(
                $parts,
                fn($allUtc, $part) => $allUtc
                    && str_ends_with((string) $part, 'Z')
                    && VObject\DateTimeParser::isDateTime((string) $part),
                true
            );
    }

    private function replaceInvertedEnd(VEvent $vevent, EventDates $dates): void {
        if ($dates->endsBeforeItStarts()) {
            $end = clone $vevent->DTSTART;
            $end->name = 'DTEND';
            unset($vevent->DTEND);
            $vevent->add($end);
        } elseif ($vevent->DURATION instanceof DurationProperty && $vevent->DURATION->getDateInterval()->invert === 1) {
            $vevent->DURATION = 'PT0S';
        }
    }

    /**
     * expand() gives a new VCALENDAR: its defaults it lacks (always PRODID,
     * which it replaces) come first, then the properties of the object.
     */
    private function putDefaultPropertiesFirst(VCalendar $vObject): void {
        $properties = array_values(array_filter(
            $vObject->children(),
            fn($child) => $child instanceof VObject\Property && $child->name !== 'PRODID'
        ));
        $propertyNames = array_unique(array_map(fn($property) => $property->name, $properties));
        $missingDefaults = array_diff_key(
            [
                'VERSION' => '2.0',
                'PRODID' => '-//Sabre//Sabre VObject ' . VObject\Version::VERSION . '//EN',
                'CALSCALE' => 'GREGORIAN',
            ],
            array_flip($propertyNames)
        );

        // Removed by name, so that each name is filed again after the
        // defaults, as in the VCALENDAR expand() builds; removeChildren()
        // would keep the names in place. Removing a name also drops the
        // components sharing it, like the event for a calendar-level property
        // named VEVENT (issue #973): they are put back after the properties.
        $components = array_values(array_filter(
            $vObject->getComponents(),
            fn($component) => in_array($component->name, $propertyNames, true)
        ));

        unset($vObject->PRODID);
        array_walk($propertyNames, fn($name) => $vObject->remove($name));
        array_walk($missingDefaults, fn($value, $name) => $vObject->add($name, $value));
        array_walk($properties, fn($property) => $vObject->add($property));
        array_walk($components, fn($component) => $vObject->add($component));
    }
}
