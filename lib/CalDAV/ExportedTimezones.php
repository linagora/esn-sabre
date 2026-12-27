<?php
namespace ESN\CalDAV;

use Sabre\VObject;

/**
 * The VTIMEZONEs of a calendar export. Each definition of a TZID is kept: one
 * that is neither the same text nor the same time zone as a definition
 * already exported is exported under a TZID of its own (Custom-2, ...).
 */
class ExportedTimezones {

    /**
     * TZID => [serialized VTIMEZONE => [TZID it is exported under, name of the zone it resolves to]]
     *
     * @var array
     */
    private $definitions = [];

    /**
     * Raw text of a VTIMEZONE in its object => TZID it is exported under.
     *
     * Only for a text whose serialized form is in $definitions: the TZID is
     * then the one add() returns for that text whatever object it is read in.
     *
     * @var array
     */
    private $byRaw = [];

    /**
     * TZID => [name of the zone it resolves to => TZID its first definition is exported under]
     *
     * @var array
     */
    private $byZone = [];

    /**
     * Every TZID exported so far, as keys.
     *
     * @var array
     */
    private $usedTzids = [];

    /**
     * TZID => the "-N" suffix to try first for its next definition. Every
     * smaller suffix is taken: $usedTzids only grows.
     *
     * @var array
     */
    private $nextSuffix = [];

    /**
     * Exported TZID => name of the zone its exported definition resolves to
     * on its own, null when it cannot be told.
     *
     * @var array
     */
    private $exportedZones = [];

    /**
     * Zones a definition could not be generated for, as keys.
     *
     * @var array
     */
    private $ungenerated = [];

    /**
     * @var VObject\Component[]
     */
    private $components = [];

    /**
     * An empty calendar to read a definition alone in, see zoneAlone().
     *
     * @var VObject\Component\VCalendar|null
     */
    private $scratch;

    /**
     * The first year and the year after the last of the transitions a
     * generated definition is built from.
     */
    const GENERATED_FROM = 1970;
    const GENERATED_UNTIL = 2100;

    /**
     * Adds $vtimezone, read in its own object, unless the same zone is already exported.
     *
     * $raw is trusted as is: a text already seen gives the TZID recorded for
     * it, whatever $vtimezone is. It must be the exact text $vtimezone was
     * parsed from in a VCALENDAR, as ICSExportPlugin::rawTimezones() finds it
     * and pairs it by index; when that is not certain, pass null.
     *
     * @param VObject\Component $vtimezone
     * @param string|null $raw The text $vtimezone was read from, from its
     *                         BEGIN:VTIMEZONE line to its END:VTIMEZONE line
     *                         (without the line break after it), null when
     *                         it is not known for sure
     * @return string The TZID it is exported under
     */
    public function add(VObject\Component $vtimezone, ?string $raw = null) {
        // The same text as a definition already exported, which is the case of
        // nearly every object of a calendar: one text is read into one
        // component, so neither the serialization nor the zone is needed.
        if ($raw !== null && isset($this->byRaw[$raw])) {
            return $this->byRaw[$raw];
        }

        $tzid = (string) $vtimezone->TZID;
        $serialized = $vtimezone->serialize();

        // The same serialized text: no need to resolve the zone.
        if (isset($this->definitions[$tzid][$serialized])) {
            return $this->rememberRaw($raw, $this->definitions[$tzid][$serialized][0]);
        }

        $resolvedName = self::resolvedName($vtimezone);
        $exportedTzid = $this->findSameZone($tzid, $resolvedName);
        if ($exportedTzid !== null) {
            // Not recorded in $byRaw: the zone a text resolves to may depend
            // on the other VTIMEZONEs of its object.
            return $exportedTzid;
        }

        $exportedTzid = $this->export($vtimezone, $tzid, $resolvedName);
        $this->definitions[$tzid][$serialized] = [$exportedTzid, $resolvedName];

        return $this->rememberRaw($raw, $exportedTzid);
    }

    /**
     * Records that the text $raw is exported under $exportedTzid, when it is known.
     *
     * @param string|null $raw
     * @param string $exportedTzid
     * @return string $exportedTzid
     */
    private function rememberRaw(?string $raw, $exportedTzid) {
        if ($raw !== null) {
            $this->byRaw[$raw] = $exportedTzid;
        }

        return $exportedTzid;
    }

    /**
     * Exports a copy of $vtimezone, a definition of $tzid, under a TZID not used yet.
     *
     * @param VObject\Component $vtimezone
     * @param string $tzid
     * @param string|null $resolvedName The zone its object reads it in
     * @return string The TZID it is exported under
     */
    private function export(VObject\Component $vtimezone, $tzid, $resolvedName) {
        $exportedTzid = $this->uniqueTzid($tzid);
        [$timezone, $exportedZone] = $this->exportedCopy($vtimezone, $exportedTzid, $resolvedName);

        $this->components[] = $timezone;
        $this->exportedZones[$exportedTzid] = $exportedZone;
        if ($resolvedName !== null && $exportedZone === $resolvedName) {
            $this->byZone[$tzid][$resolvedName] ??= $exportedTzid;
        }
        $this->usedTzids[$exportedTzid] = true;

        return $exportedTzid;
    }

    /**
     * The copy of $vtimezone exported under $exportedTzid, resolving to
     * $resolvedName on its own when it can be made to.
     *
     * @param VObject\Component $vtimezone
     * @param string $exportedTzid
     * @param string|null $resolvedName The zone its object reads it in
     * @return array [VTIMEZONE, name of the zone it resolves to on its own]
     */
    private function exportedCopy(VObject\Component $vtimezone, $exportedTzid, $resolvedName) {
        $timezone = clone $vtimezone;
        if ($exportedTzid !== (string) $vtimezone->TZID) {
            $timezone->TZID = $exportedTzid;
        }
        $exportedZone = $this->keepZone($timezone, $resolvedName);
        if ($resolvedName === null || $exportedZone === $resolvedName) {
            return [$timezone, $exportedZone];
        }

        // Its rules are not those of its zone, and X-LIC-LOCATION does not
        // name it: export the zone itself.
        return $this->generated($resolvedName, $exportedTzid) ?? [$timezone, $exportedZone];
    }

    /**
     * Keeps $tzids from being given to a definition renamed from now on:
     * objects use them without defining them.
     *
     * @param string[] $tzids
     * @return void
     */
    public function reserve(array $tzids) {
        foreach ($tzids as $tzid) {
            $this->usedTzids[(string) $tzid] = true;
        }
    }

    /**
     * The TZID to export a TZID that its object uses without defining it
     * under, so that it resolves to the zone its object reads it in.
     *
     * Without an exported definition, the TZID resolves in the export as in
     * its object: it keeps its name. So does it when its exported definition
     * resolves to that zone. Otherwise, a definition of $tzid exported under
     * another TZID that does, else a definition generated from the zone.
     *
     * @param string $tzid
     * @param string|null $zone The zone its object reads it in
     * @return string
     */
    public function tzidFor($tzid, $zone) {
        if ($zone === null || !array_key_exists($tzid, $this->exportedZones)
            || $this->exportedZones[$tzid] === $zone) {
            return $tzid;
        }

        $exportedTzid = $this->byZone[$tzid][$zone] ?? null;
        if ($exportedTzid !== null && ($this->exportedZones[$exportedTzid] ?? null) === $zone) {
            return $exportedTzid;
        }

        if (isset($this->ungenerated[$zone])) {
            return $tzid;
        }
        $exportedTzid = $this->uniqueTzid($tzid);
        $generated = $this->generated($zone, $exportedTzid);
        if ($generated === null) {
            // Nothing better to give it: not tried again for every object.
            $this->ungenerated[$zone] = true;

            return $tzid;
        }

        $this->components[] = $generated[0];
        $this->exportedZones[$exportedTzid] = $generated[1];
        $this->byZone[$tzid][$zone] = $exportedTzid;
        $this->usedTzids[$exportedTzid] = true;

        return $exportedTzid;
    }

    /**
     * A definition of $zone generated under $tzid, if it resolves to $zone on its own.
     *
     * @param string $zone
     * @param string $tzid
     * @return array|null [VTIMEZONE, $zone]
     */
    private function generated($zone, $tzid) {
        try {
            $timezone = self::generate($zone);
        } catch (\Exception $e) {
            return null;
        }
        $timezone->TZID = $tzid;
        if ($this->keepZone($timezone, $zone) !== $zone) {
            return null;
        }

        return [$timezone, $zone];
    }

    /**
     * A VTIMEZONE of $zone: its transitions from GENERATED_FROM to
     * GENERATED_UNTIL, and X-LIC-LOCATION naming it. The yearly rule each
     * kind of transition follows at the end of that range, if any, is
     * written as an RRULE from the first transition it gives, in place of
     * the transitions it gives: the definition stays short, and a client
     * reading the rules keeps the zone's offsets after GENERATED_UNTIL.
     *
     * @param string $zone
     * @return VObject\Component\VTimeZone
     */
    private static function generate($zone) {
        $timezone = new \DateTimeZone($zone);
        $calendar = new VObject\Component\VCalendar();
        $vtimezone = $calendar->createComponent('VTIMEZONE');
        $vtimezone->TZID = $zone;
        $vtimezone->{'X-LIC-LOCATION'} = $zone;

        $until = gmmktime(0, 0, 0, 1, 1, self::GENERATED_UNTIL);
        $onsets = self::onsets($timezone, gmmktime(0, 0, 0, 1, 1, self::GENERATED_FROM), $until);
        [$rules, $covered] = self::yearlyRules($onsets, $until);
        foreach ($onsets as $index => $onset) {
            if (!isset($covered[$index])) {
                $vtimezone->add(self::observance($calendar, $onset, $rules[$index] ?? null));
            }
        }

        return $vtimezone;
    }

    /**
     * The state of $timezone at $begin, then each of its transitions up to $until.
     *
     * @param \DateTimeZone $timezone
     * @param int $begin
     * @param int $until
     * @return array[] Each onset: its timestamp, the offsets before and after, whether it is DST, its abbreviation
     */
    private static function onsets(\DateTimeZone $timezone, $begin, $until) {
        $onsets = [];
        $previous = null;
        foreach ($timezone->getTransitions($begin, $until) ?: [] as $transition) {
            $onsets[] = [
                'ts' => max($transition['ts'], $begin),
                'from' => $previous === null ? $transition['offset'] : $previous['offset'],
                'to' => $transition['offset'],
                'dst' => (bool) $transition['isdst'],
                'abbr' => $transition['abbr'] ?? '',
            ];
            $previous = $transition;
        }
        if (!$onsets) {
            $offset = $timezone->getOffset(new \DateTime('@' . $begin));
            $onsets[] = ['ts' => $begin, 'from' => $offset, 'to' => $offset, 'dst' => false, 'abbr' => ''];
        }

        return $onsets;
    }

    /**
     * The yearly rule each kind of onset follows at the end of the range, if any.
     *
     * @param array[] $onsets
     * @param int $until
     * @return array [index of the first onset of a yearly rule => its RRULE, the onsets it gives after that one as keys]
     */
    private static function yearlyRules(array $onsets, $until) {
        $rules = [];
        $covered = [];
        foreach ([true, false] as $dst) {
            // The first onset is the state at $begin, not a transition.
            $indexes = array_values(array_filter(
                array_keys($onsets),
                fn($index) => $index > 0 && $onsets[$index]['dst'] === $dst
            ));
            $rule = self::yearlyRule($onsets, $indexes, $until);
            if ($rule === null) {
                continue;
            }
            [$run, $rrule] = $rule;
            $rules[$run[0]] = $rrule;
            $covered += array_fill_keys(array_slice($run, 1), true);
        }

        return [$rules, $covered];
    }

    /**
     * The DAYLIGHT or STANDARD component of $onset.
     *
     * @param VObject\Component\VCalendar $calendar
     * @param array $onset
     * @param string|null $rrule The yearly rule it starts, if any
     * @return VObject\Component
     */
    private static function observance(VObject\Component\VCalendar $calendar, array $onset, $rrule) {
        $observance = $calendar->createComponent($onset['dst'] ? 'DAYLIGHT' : 'STANDARD');
        $observance->DTSTART = gmdate('Ymd\THis', $onset['ts'] + $onset['from']);
        if ($rrule !== null) {
            $observance->RRULE = $rrule;
        }
        $observance->TZOFFSETFROM = self::offset($onset['from']);
        $observance->TZOFFSETTO = self::offset($onset['to']);
        if ($onset['abbr'] !== '') {
            $observance->TZNAME = $onset['abbr'];
        }

        return $observance;
    }

    /**
     * The yearly rule the last onsets of $indexes follow, when the zone
     * still follows it at the end of the range: the onsets, one a year up to
     * the last, on the same weekday of the same month, within the same seven
     * days of the month, at the same local time, with the same offsets.
     *
     * @param array $onsets
     * @param int[] $indexes The indexes in $onsets of one kind of onset, in order
     * @param int $until
     * @return array|null [indexes of the onsets it gives, RRULE]
     */
    private static function yearlyRule(array $onsets, array $indexes, $until) {
        if (!$indexes) {
            return null;
        }
        $lastIndex = end($indexes);
        $last = self::localParts($onsets[$lastIndex]);
        // Still followed: the last onset is in the last year of the range.
        if ($last['year'] < (int) gmdate('Y', $until) - 1) {
            return null;
        }

        $run = [];
        $year = $last['year'];
        $first = $last['day'];
        $latest = $last['day'];
        for ($k = count($indexes) - 1; $k >= 0; $k--) {
            $onset = $onsets[$indexes[$k]];
            $parts = self::localParts($onset);
            if ($parts['year'] !== $year || $parts['month'] !== $last['month']
                || $parts['weekday'] !== $last['weekday'] || $parts['time'] !== $last['time']
                || $onset['from'] !== $onsets[$lastIndex]['from'] || $onset['to'] !== $onsets[$lastIndex]['to']
                || max($latest, $parts['day']) - min($first, $parts['day']) > 6) {
                break;
            }
            $first = min($first, $parts['day']);
            $latest = max($latest, $parts['day']);
            array_unshift($run, $indexes[$k]);
            $year--;
        }
        if (count($run) < 2) {
            return null;
        }

        return [$run, 'FREQ=YEARLY;BYMONTH=' . $last['month'] . ';BYDAY=' . self::byDay($last, $first, $latest)];
    }

    /**
     * The BYDAY part of a yearly rule whose onsets fall on the weekday of
     * $last, from day $first to day $latest of its month.
     *
     * @param array $last The local parts of the last onset of the rule
     * @param int $first
     * @param int $latest
     * @return string
     */
    private static function byDay(array $last, $first, $latest) {
        // The seven days the weekday falls in: from $latest - 6 to $first.
        $weekday = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'][$last['weekday'] - 1];
        if ($last['month'] !== 2 && $last['days'] - 6 >= $latest - 6 && $last['days'] - 6 <= $first) {
            return '-1' . $weekday;
        }

        $start = $latest - 6;
        $nth = intdiv($start + 5, 7) * 7 + 1;
        if ($nth <= $first && $nth + 6 <= 28) {
            return (intdiv($nth - 1, 7) + 1) . $weekday;
        }

        return $weekday . ';BYMONTHDAY=' . implode(',', range($start, $start + 6));
    }

    /**
     * @param array $onset
     * @return array The local date and time of the onset, before it
     */
    private static function localParts(array $onset) {
        $local = $onset['ts'] + $onset['from'];

        return [
            'year' => (int) gmdate('Y', $local),
            'month' => (int) gmdate('n', $local),
            'day' => (int) gmdate('j', $local),
            'days' => (int) gmdate('t', $local),
            'weekday' => (int) gmdate('N', $local),
            'time' => gmdate('His', $local),
        ];
    }

    /**
     * @param int $seconds
     * @return string The UTC offset as in TZOFFSETFROM: +HHMM, or +HHMMSS
     */
    private static function offset($seconds) {
        $sign = $seconds < 0 ? '-' : '+';
        $seconds = abs($seconds);
        $text = sprintf('%s%02d%02d', $sign, intdiv($seconds, 3600), intdiv($seconds % 3600, 60));

        return $seconds % 60 === 0 ? $text : $text . sprintf('%02d', $seconds % 60);
    }

    /**
     * @return VObject\Component[]
     */
    public function components() {
        return $this->components;
    }

    /**
     * The TZID an exported definition of $tzid resolving to the same time
     * zone is exported under, null when there is none.
     *
     * @param string $tzid
     * @param string|null $resolvedName
     * @return string|null
     */
    private function findSameZone($tzid, $resolvedName) {
        if ($resolvedName === null) {
            return null;
        }

        // Clients write their own definition of the same well-known zone.
        return $this->byZone[$tzid][$resolvedName] ?? null;
    }

    /**
     * $tzid, or $tzid followed by the first free "-N" suffix.
     *
     * The probe starts where the previous definition of $tzid stopped, rather
     * than from 2 again, so that n definitions of one TZID cost n probes, not
     * n²/2. A suffix that another object uses as its own TZID is still skipped.
     *
     * @param string $tzid
     * @return string
     */
    private function uniqueTzid($tzid) {
        if (!isset($this->usedTzids[$tzid])) {
            return $tzid;
        }

        $suffix = $this->nextSuffix[$tzid] ?? 2;
        while (isset($this->usedTzids[$tzid . '-' . $suffix])) {
            $suffix++;
        }
        $this->nextSuffix[$tzid] = $suffix + 1;

        return $tzid . '-' . $suffix;
    }

    /**
     * Makes the exported copy of a definition resolve to the zone its object
     * read it in, when it does not on its own.
     *
     * vobject prefers a known TZID to the rules of its VTIMEZONE, so an
     * incomplete definition named Asia/Tokyo resolves to Asia/Tokyo through
     * its name alone: renamed Asia/Tokyo-2, it no longer resolves
     * (linagora/esn-sabre#975). X-LIC-LOCATION gives the zone back to
     * vobject, which reads it first, and to the clients that read it.
     *
     * @param VObject\Component $timezone The exported copy
     * @param string|null $resolvedName The zone its object reads it in
     * @return string|null The zone the copy resolves to on its own
     */
    private function keepZone(VObject\Component $timezone, $resolvedName) {
        $standalone = $this->zoneAlone($timezone);
        if ($resolvedName === null || $standalone === $resolvedName) {
            return $standalone;
        }

        $locations = [];
        foreach ($timezone->select('X-LIC-LOCATION') as $location) {
            $locations[] = $location;
        }
        $timezone->{'X-LIC-LOCATION'} = $resolvedName;
        $located = $this->zoneAlone($timezone);
        if ($located === $resolvedName) {
            return $located;
        }

        // Not a name vobject knows: leave the definition as it was.
        unset($timezone->{'X-LIC-LOCATION'});
        foreach ($locations as $location) {
            $timezone->add($location);
        }

        return $standalone;
    }

    /**
     * The name of the time zone $document reads $tzid in, null when it cannot be told.
     *
     * @param string $tzid
     * @param VObject\Component|null $document
     * @return string|null
     */
    public static function zoneName($tzid, ?VObject\Component $document) {
        try {
            return VObject\TimeZoneUtil::getTimeZone($tzid, $document)->getName();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * standaloneZoneName() of a copy that no calendar holds yet, without
     * copying it again, nor making a calendar for each one.
     *
     * @param VObject\Component $timezone
     * @return string|null
     */
    private function zoneAlone(VObject\Component $timezone) {
        $this->scratch ??= new VObject\Component\VCalendar([], false);
        $this->scratch->add($timezone);
        try {
            return self::zoneName((string) $timezone->TZID, $this->scratch);
        } finally {
            $this->scratch->remove($timezone);
        }
    }

    /**
     * The name of the time zone a copy of $vtimezone, alone in a calendar,
     * resolves to: the zone it gives a reader of the export, where it is the
     * only definition of its TZID.
     *
     * @param VObject\Component $vtimezone
     * @return string|null
     */
    public static function standaloneZoneName(VObject\Component $vtimezone) {
        $calendar = new VObject\Component\VCalendar();
        $copy = $calendar->add(clone $vtimezone);
        $name = self::zoneName((string) $copy->TZID, $calendar);
        $calendar->destroy();

        return $name;
    }

    /**
     * The name of the time zone a VTIMEZONE resolves to in its object, null
     * when it does not resolve.
     *
     * @param VObject\Component $vtimezone
     * @return string|null
     */
    private static function resolvedName(VObject\Component $vtimezone) {
        if (!$vtimezone instanceof VObject\Component\VTimeZone) {
            return null;
        }

        try {
            return $vtimezone->getTimeZone()->getName();
        } catch (\Exception $e) {
            return null;
        }
    }
}
