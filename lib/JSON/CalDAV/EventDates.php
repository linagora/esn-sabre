<?php

namespace ESN\JSON\CalDAV;

use Sabre\VObject;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;

/**
 * DTSTART and DTEND of a non-recurring VEVENT, each parsed once, floating
 * values read in UTC as expand() reads them. They give the span
 * VEvent::isInTimeRange() computes, and are reused to write the values in UTC
 * and to find an end before the start, rather than parsed again.
 */
final class EventDates {

    /**
     * @param \DateTimeImmutable[] $startDateTimes
     * @param \DateTimeImmutable[]|null $endDateTimes
     */
    private function __construct(
        private readonly DateTimeProperty $dtStart,
        private readonly array $startDateTimes,
        private readonly ?DateTimeProperty $dtEnd,
        private readonly ?array $endDateTimes,
        private readonly \DateTimeImmutable $effectiveEnd,
    ) {
    }

    public static function of(VEvent $vevent): self {
        $utc = new \DateTimeZone('UTC');
        $dtStart = self::dateTimeProperty($vevent, 'DTSTART');
        $dtEnd = isset($vevent->DTEND) ? self::dateTimeProperty($vevent, 'DTEND') : null;
        $startDateTimes = $dtStart->getDateTimes($utc);
        $endDateTimes = $dtEnd?->getDateTimes($utc);

        return new self(
            $dtStart,
            $startDateTimes,
            $dtEnd,
            $endDateTimes,
            self::effectiveEnd($vevent, $startDateTimes[0], $endDateTimes)
        );
    }

    /**
     * Same rule as VEvent::isInTimeRange(): DTEND is not inclusive, and an end
     * before the start makes the event last zero seconds.
     */
    public function overlaps(\DateTimeInterface $rangeStart, \DateTimeInterface $rangeEnd): bool {
        return $rangeStart < $this->effectiveEnd && $rangeEnd > $this->startDateTimes[0];
    }

    /**
     * @return \DateTimeImmutable[]|null the values already parsed for this
     *     property, null for another one
     */
    public function dateTimesOf(DateTimeProperty $property): ?array {
        return match ($property) {
            $this->dtStart => $this->startDateTimes,
            $this->dtEnd => $this->endDateTimes,
            default => null,
        };
    }

    /**
     * Compared as expand() compares them once in UTC. A DATE against a
     * DATE-TIME is read again, as expand() does, its instant depending on
     * the default zone.
     */
    public function endsBeforeItStarts(): bool {
        if ($this->dtEnd === null) {
            return false;
        }
        if ($this->dtStart->hasTime() !== $this->dtEnd->hasTime()) {
            return $this->dtEnd->getDateTime() < $this->dtStart->getDateTime();
        }

        return $this->endDateTimes[0] < $this->startDateTimes[0];
    }

    private static function dateTimeProperty(VEvent $vevent, string $name): DateTimeProperty {
        $property = $vevent->{$name};
        if (!$property instanceof DateTimeProperty) {
            throw new VObject\InvalidDataException($name . ' must be a date or date-time value');
        }

        return $property;
    }

    private static function effectiveEnd(VEvent $vevent, \DateTimeImmutable $start, ?array $endDateTimes): \DateTimeImmutable {
        $end = match (true) {
            $endDateTimes !== null => $endDateTimes[0],
            isset($vevent->DURATION) => $start->add(VObject\DateTimeParser::parseDuration((string) $vevent->DURATION)),
            !$vevent->DTSTART->hasTime() => $start->modify('+1 day'),
            default => $start,
        };

        return max($start, $end);
    }
}
