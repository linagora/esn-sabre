<?php
namespace ESN\CalDAV;

use Sabre\VObject;

/**
 * The TZID parameters of a calendar export that their object uses without
 * defining a VTIMEZONE of that TZID (RFC 5545 §3.2.19 requires one, but such
 * objects are stored).
 *
 * In its object, such a TZID resolves without a definition: to the zone a
 * known (IANA, Windows...) name maps to, else to the default zone. In the
 * export, a VTIMEZONE of that TZID contributed by another object may make it
 * resolve to another zone, and the event would be read at another time.
 * Such a parameter is then rewritten to the name of the zone it resolves to
 * in its object, or, when the export also resolves that name differently, the
 * value is written in UTC.
 */
class UndefinedTzids {

    const UTC = 'UTC';

    /**
     * TZID => the properties using it without a definition in their object
     *
     * @var array
     */
    private $properties = [];

    /**
     * @param VObject\Property $property A property whose TZID its object does not define
     * @return void
     */
    public function add(VObject\Property $property) {
        $this->properties[(string) $property['TZID']][] = $property;
    }

    /**
     * Rewrites the TZID parameters that $calendar, holding every exported
     * VTIMEZONE, resolves to another zone than their object.
     *
     * @param VObject\Component $calendar
     * @return void
     */
    public function bindTo(VObject\Component $calendar) {
        foreach ($this->properties as $tzid => $properties) {
            $zone = VObject\TimeZoneUtil::getTimeZone((string) $tzid);
            if (self::resolvesTo((string) $tzid, $zone, $calendar)) {
                continue;
            }

            $zoneName = $zone->getName();
            $rewrite = self::resolvesTo($zoneName, $zone, $calendar)
                ? fn(VObject\Property $property) => $property['TZID'] = $zoneName
                : fn(VObject\Property $property) => self::writeInUtc($property, $zone);
            array_walk($properties, $rewrite);
        }
    }

    /**
     * @param string $tzid
     * @param \DateTimeZone $zone
     * @param VObject\Component $calendar
     * @return bool Whether $tzid resolves to $zone in $calendar
     */
    private static function resolvesTo($tzid, \DateTimeZone $zone, VObject\Component $calendar) {
        try {
            return VObject\TimeZoneUtil::getTimeZone($tzid, $calendar)->getName() === $zone->getName();
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Writes the DATE-TIME values of $property, read in $zone, in UTC. Other
     * values do not depend on the TZID parameter and are left as they are.
     *
     * @param VObject\Property $property
     * @param \DateTimeZone $zone
     * @return void
     */
    private static function writeInUtc(VObject\Property $property, \DateTimeZone $zone) {
        if (!$property instanceof VObject\Property\ICalendar\DateTime || !$property->hasTime()) {
            return;
        }

        try {
            $instants = array_map(
                fn($part) => VObject\DateTimeParser::parse((string) $part, $zone),
                $property->getParts()
            );
        } catch (\Exception $e) {
            return;
        }

        if (array_filter($instants, fn($instant) => !$instant instanceof \DateTimeImmutable)) {
            return;
        }

        $utc = new \DateTimeZone(self::UTC);
        $property->setDateTimes(array_map(fn(\DateTimeImmutable $instant) => $instant->setTimezone($utc), $instants));
    }
}
