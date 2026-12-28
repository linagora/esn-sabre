<?php
namespace ESN\CalDAV;

use Sabre\VObject;

/**
 * Sabre's ICS export, with the merge of the calendar objects fixed.
 *
 * - Only the components of each object are merged: sabre/dav 4.7.1 also
 *   looks at its properties, and a property named VTIMEZONE makes the
 *   export fail (linagora/sabre-vobject#172).
 * - Two objects defining one TZID differently both keep their definition:
 *   sabre/dav 4.7.1 keeps the first one only, and the events of the other
 *   object are exported at the wrong time (linagora/sabre-vobject#173). The
 *   second definition is exported under a TZID of its own, which the TZID
 *   parameters of its object are rewritten to.
 */
class ICSExportPlugin extends \Sabre\CalDAV\ICSExportPlugin {

    const OBJECT_COMPONENTS = ['VEVENT', 'VTODO', 'VJOURNAL'];

    /**
     * A line folded onto the next one that is, or may become once unfolded,
     * a BEGIN or END line: shorter than "BEGIN:", or starting like one.
     */
    const FOLDED_DELIMITER = '/(?:\A|(?<=\n))(?:(?i:BEGIN:|END:)[^\n]*|[^\r\n]{0,5}\r*)\n[ \t]/';

    /**
     * A BEGIN:VTIMEZONE line, as the parser reads it (ignoring the case and the trailing CRs).
     */
    const VTIMEZONE_BEGIN = '/(?<=\n)BEGIN:VTIMEZONE\r*\n/i';

    /**
     * A VTIMEZONE, from its BEGIN line to the first END:VTIMEZONE line.
     */
    const VTIMEZONE_BLOCK = '/(?<=\n)BEGIN:VTIMEZONE\r*\n.*?(?<=\n)END:VTIMEZONE\r*(?=\n|\z)/is';

    /**
     * Merges all calendar objects, and builds one big iCalendar blob.
     *
     * @param array $properties Some CalDAV properties
     * @param array $inputObjects The calendar data of the objects
     * @return VObject\Component\VCalendar
     */
    public function mergeObjects(array $properties, array $inputObjects) {
        // The calendar itself, with its properties and no object.
        $calendar = parent::mergeObjects($properties, []);

        $timezones = new ExportedTimezones();
        $objects = [];
        $deferred = [];
        foreach ($inputObjects as $key => $inputObject) {
            try {
                $nodeComp = VObject\Reader::read($inputObject);
            } catch (VObject\ParseException $e) {
                // An object stored before a parser got stricter, such as one
                // nesting components deeper than vobject now reads: it must not
                // fail the export of its whole calendar. Log it and leave it out.
                error_log('ICSExportPlugin: skipping unreadable calendar object ' . \ESN\Utils\Utils::quoted($key) . ': ' . \ESN\Utils\Utils::quoted($e->getMessage()));
                continue;
            }

            // getComponents(), not children(): a property of the VCALENDAR
            // named like a component is not one.
            $components = $nodeComp->getComponents();
            $raws = $nodeComp instanceof VObject\Component\VCalendar
                ? $this->rawTimezones($inputObject, $components)
                : [];
            $renamedTzids = $this->exportTimezones($nodeComp, $components, $raws, $timezones);
            $undefinedTzids = $this->undefinedTzids($nodeComp, $components);
            $first = count($objects);
            // Appended one by one: array_merge() would copy the growing list for every object.
            // An object using a TZID it does not define is renamed once every
            // definition is known: whether its TZID keeps its name depends on
            // the definitions of the objects after it.
            foreach ($this->exportedObjects($components, $undefinedTzids ? [] : $renamedTzids) as $object) {
                $objects[] = $object;
            }
            if ($undefinedTzids) {
                $deferred[] = [$first, count($objects), $renamedTzids, $undefinedTzids];
            }

            // Destroy circular references to PHP will GC the object.
            $nodeComp->destroy();
        }

        if ($deferred) {
            $this->renameUndefinedTzids($objects, $deferred, $timezones);
        }

        foreach (array_merge($timezones->components(), $objects) as $component) {
            $calendar->add($component);
        }

        return $calendar;
    }

    /**
     * The text of each VTIMEZONE of $components, in order, as read from
     * $input. Empty when it cannot be told for sure which text is which
     * VTIMEZONE: ExportedTimezones then serializes them.
     *
     * Once no BEGIN or END line is folded, every BEGIN:VTIMEZONE line of the
     * document opens a VTIMEZONE. As many of them as top-level VTIMEZONEs
     * means that none is nested in another component and that none follows
     * the end of the document, which the parser ignores. The first
     * END:VTIMEZONE line after each one then closes it.
     *
     * @param mixed $input The calendar data of the object
     * @param VObject\Component[] $components The components read from it
     * @return string[] Index of the VTIMEZONE among the VTIMEZONEs of $components => its text
     */
    private function rawTimezones($input, array $components) {
        $count = count($this->vtimezones($components));
        if ($count === 0
            || !is_string($input)
            || preg_match(self::FOLDED_DELIMITER, $input) !== 0
            || preg_match_all(self::VTIMEZONE_BEGIN, $input) !== $count
            || preg_match_all(self::VTIMEZONE_BLOCK, $input, $matches) !== $count) {
            return [];
        }

        return $matches[0];
    }

    /**
     * Adds the time zones of one object to the export.
     *
     * @param VObject\Component $object The object
     * @param VObject\Component[] $components The components of the object
     * @param string[] $raws The text of each VTIMEZONE, see rawTimezones()
     * @param ExportedTimezones $timezones
     * @return array TZID in the object => TZID it is exported under, when they differ
     */
    private function exportTimezones(VObject\Component $object, array $components, array $raws, ExportedTimezones $timezones) {
        $renamedTzids = [];
        foreach ($this->readDefinitions($object, $components) as $index => $vtimezone) {
            $tzid = (string) $vtimezone->TZID;
            $exportedTzid = $timezones->add($vtimezone, $raws[$index] ?? null);
            if ($exportedTzid !== $tzid) {
                $renamedTzids[$tzid] = $exportedTzid;
            }
        }

        return $renamedTzids;
    }

    /**
     * The VTIMEZONE of each TZID that the object reads its TZID with.
     *
     * vobject tries each VTIMEZONE of a TZID in turn and keeps the first one
     * it resolves (linagora/esn-sabre#974): when a TZID is defined more than
     * once, the definition exported is the first one that, alone in a
     * calendar, resolves to the zone the object reads the TZID in. When none
     * does, the first one.
     *
     * @param VObject\Component $object
     * @param VObject\Component[] $components The components of $object
     * @return VObject\Component[] Index of the VTIMEZONE among the VTIMEZONEs of $components => VTIMEZONE
     */
    private function readDefinitions(VObject\Component $object, array $components) {
        $definitions = [];
        foreach ($this->timezonesByTzid($components) as $tzid => $candidates) {
            $chosen = $this->readDefinition($object, (string) $tzid, $candidates);
            $definitions[$chosen] = $candidates[$chosen];
        }
        ksort($definitions);

        return $definitions;
    }

    /**
     * @param VObject\Component[] $components
     * @return array TZID => [index of the VTIMEZONE among the VTIMEZONEs of $components => VTIMEZONE]
     */
    private function timezonesByTzid(array $components) {
        $byTzid = [];
        foreach ($this->vtimezones($components) as $index => $vtimezone) {
            $byTzid[(string) $vtimezone->TZID][$index] = $vtimezone;
        }

        return $byTzid;
    }

    /**
     * The index of the definition of $tzid that $object reads $tzid with,
     * see readDefinitions().
     *
     * @param VObject\Component $object
     * @param string $tzid
     * @param VObject\Component[] $candidates Index => VTIMEZONE of $tzid, at least one
     * @return int
     */
    private function readDefinition(VObject\Component $object, $tzid, array $candidates) {
        $read = count($candidates) > 1 ? ExportedTimezones::zoneName($tzid, $object) : null;
        if ($read === null) {
            return array_key_first($candidates);
        }

        foreach ($candidates as $index => $candidate) {
            if (ExportedTimezones::standaloneZoneName($candidate) === $read) {
                return $index;
            }
        }

        return array_key_first($candidates);
    }

    /**
     * @param VObject\Component[] $components
     * @return VObject\Component[] The VTIMEZONEs of $components, indexed from 0
     */
    private function vtimezones(array $components) {
        return array_values(array_filter($components, fn($component) => $component->name === 'VTIMEZONE'));
    }

    /**
     * The TZIDs the objects of $components use without a VTIMEZONE of their
     * own, with the zone the object reads each of them in.
     *
     * @param VObject\Component $object
     * @param VObject\Component[] $components The components of $object
     * @return array TZID => name of the zone, null when it cannot be told
     */
    private function undefinedTzids(VObject\Component $object, array $components) {
        $defined = [];
        $used = [];
        foreach ($components as $component) {
            if ($component->name === 'VTIMEZONE') {
                $defined[(string) $component->TZID] = true;
            } elseif (in_array($component->name, self::OBJECT_COMPONENTS, true)) {
                $this->collectTzids($component, $used);
            }
        }

        $undefined = [];
        foreach (array_keys(array_diff_key($used, $defined)) as $tzid) {
            $tzid = (string) $tzid;
            $undefined[$tzid] = ExportedTimezones::zoneName($tzid, $object);
        }

        return $undefined;
    }

    /**
     * @param VObject\Component $component
     * @param array $tzids TZID => true, completed
     * @return void
     */
    private function collectTzids(VObject\Component $component, array &$tzids) {
        foreach ($component->children() as $child) {
            if ($child instanceof VObject\Component) {
                $this->collectTzids($child, $tzids);
            } elseif (isset($child['TZID'])) {
                $tzids[(string) $child['TZID']] = true;
            }
        }
    }

    /**
     * Renames the TZID parameters of the objects that use a TZID they do not
     * define, once every definition is exported.
     *
     * Such a TZID binds, in the export, to the definition another object
     * gives it (linagora/esn-sabre#976): it keeps its name only when that
     * resolves to the zone its own object reads it in, as when no object
     * defines it. Otherwise it is exported under a TZID whose definition does.
     *
     * @param VObject\Component[] $objects The exported objects, renamed in place
     * @param array $deferred [first index, end index, TZIDs renamed by their definition, undefined TZID => zone] of each object
     * @param ExportedTimezones $timezones
     * @return void
     */
    private function renameUndefinedTzids(array $objects, array $deferred, ExportedTimezones $timezones) {
        foreach ($deferred as [, , , $undefinedTzids]) {
            $timezones->reserve(array_keys($undefinedTzids));
        }

        foreach ($deferred as [$first, $end, $renamedTzids, $undefinedTzids]) {
            $renamedTzids = array_replace($renamedTzids, $this->renamedUndefinedTzids($undefinedTzids, $timezones));
            if ($renamedTzids) {
                foreach (array_slice($objects, $first, $end - $first) as $object) {
                    $this->renameTzidParameters($object, $renamedTzids);
                }
            }
        }
    }

    /**
     * @param array $undefinedTzids Undefined TZID => zone its object reads it in
     * @param ExportedTimezones $timezones
     * @return array Undefined TZID => TZID it is exported under, when they differ
     */
    private function renamedUndefinedTzids(array $undefinedTzids, ExportedTimezones $timezones) {
        $renamedTzids = [];
        foreach ($undefinedTzids as $tzid => $zone) {
            $tzid = (string) $tzid;
            $exportedTzid = $timezones->tzidFor($tzid, $zone);
            if ($exportedTzid !== $tzid) {
                $renamedTzids[$tzid] = $exportedTzid;
            }
        }

        return $renamedTzids;
    }

    /**
     * Copies of the objects of $components, with their TZID parameters renamed.
     *
     * @param VObject\Component[] $components
     * @param array $renamedTzids TZID => new TZID
     * @return VObject\Component[]
     */
    private function exportedObjects(array $components, array $renamedTzids) {
        $objects = [];
        foreach ($components as $component) {
            if (in_array($component->name, self::OBJECT_COMPONENTS, true)) {
                $object = clone $component;
                $this->renameTzidParameters($object, $renamedTzids);
                $objects[] = $object;
            }
        }

        return $objects;
    }

    /**
     * Rewrites the TZID parameters of the properties of $component and of its
     * sub-components (VALARM...).
     *
     * @param VObject\Component $component
     * @param array $renamedTzids TZID => new TZID
     * @return void
     */
    private function renameTzidParameters(VObject\Component $component, array $renamedTzids) {
        foreach ($component->children() as $child) {
            if ($child instanceof VObject\Component) {
                $this->renameTzidParameters($child, $renamedTzids);
            } else {
                $this->renameTzidParameter($child, $renamedTzids);
            }
        }
    }

    /**
     * @param VObject\Property $property
     * @param array $renamedTzids TZID => new TZID
     * @return void
     */
    private function renameTzidParameter(VObject\Property $property, array $renamedTzids) {
        if (!isset($property['TZID'])) {
            return;
        }

        $tzid = (string) $property['TZID'];
        if (isset($renamedTzids[$tzid])) {
            $property['TZID'] = $renamedTzids[$tzid];
        }
    }
}
