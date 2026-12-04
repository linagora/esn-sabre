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
 * - An object defining one TZID several times exports the definition it
 *   reads that TZID with, which is not always its first one
 *   (linagora/esn-sabre#974).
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
        foreach ($inputObjects as $key => $inputObject) {
            try {
                $nodeComp = VObject\Reader::read($inputObject);
            } catch (VObject\ParseException $e) {
                // An object stored before a parser got stricter, such as one
                // nesting components deeper than vobject now reads: it must not
                // fail the export of its whole calendar. Log it and leave it out.
                error_log('ICSExportPlugin: skipping unreadable calendar object ' . $key . ': ' . $e->getMessage());
                continue;
            }

            // getComponents(), not children(): a property of the VCALENDAR
            // named like a component is not one.
            $components = $nodeComp->getComponents();
            $raws = $nodeComp instanceof VObject\Component\VCalendar
                ? $this->rawTimezones($inputObject, $components)
                : [];
            $renamedTzids = $this->exportTimezones($nodeComp, $components, $raws, $timezones);
            // Appended one by one: array_merge() would copy the growing list for every object.
            foreach ($this->exportedObjects($components, $renamedTzids) as $object) {
                $objects[] = $object;
            }

            // Destroy circular references to PHP will GC the object.
            $nodeComp->destroy();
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
        $count = 0;
        foreach ($components as $component) {
            if ($component->name === 'VTIMEZONE') {
                $count++;
            }
        }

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
     * One VTIMEZONE per TZID: the one the object reads its TZID with.
     *
     * @param VObject\Component $object
     * @param VObject\Component[] $components The components of $object
     * @return VObject\Component[] Index of the VTIMEZONE among the VTIMEZONEs of $components => VTIMEZONE
     */
    private function readDefinitions(VObject\Component $object, array $components) {
        $definitions = [];
        foreach ($this->definitionsByTzid($components) as $tzid => $vtimezones) {
            $index = count($vtimezones) === 1
                ? array_key_first($vtimezones)
                : $this->readDefinitionIndex($object, $tzid, $vtimezones);
            $definitions[$index] = $vtimezones[$index];
        }

        return $definitions;
    }

    /**
     * The VTIMEZONEs of $components, grouped by TZID, in document order.
     *
     * @param VObject\Component[] $components
     * @return array TZID => [index of the VTIMEZONE among the VTIMEZONEs of $components => VTIMEZONE]
     */
    private function definitionsByTzid(array $components) {
        $vtimezones = array_values(array_filter($components, function ($component) {
            return $component->name === 'VTIMEZONE';
        }));

        $byTzid = [];
        foreach ($vtimezones as $index => $vtimezone) {
            $byTzid[(string) $vtimezone->TZID][$index] = $vtimezone;
        }

        return $byTzid;
    }

    /**
     * Among several definitions of $tzid in one object, the index of the one
     * the object reads $tzid with.
     *
     * vobject does not read a repeated TZID with its first definition: it
     * tries each of them in turn and takes the first one it resolves. The
     * definition exported is thus the first one that, on its own, resolves
     * to the zone the object reads $tzid with. When none does, the first one.
     *
     * @param VObject\Component $object
     * @param string $tzid
     * @param VObject\Component[] $vtimezones Index => VTIMEZONE, the definitions of $tzid in $object
     * @return int
     */
    private function readDefinitionIndex(VObject\Component $object, $tzid, array $vtimezones) {
        $first = array_key_first($vtimezones);
        $readZone = self::zoneName($tzid, $object, false);
        if ($readZone === null) {
            return $first;
        }

        $matching = array_filter($vtimezones, function ($vtimezone) use ($tzid, $readZone) {
            return self::zoneName($tzid, self::calendarOf($vtimezone), true) === $readZone;
        });

        return array_key_first($matching) ?? $first;
    }

    /**
     * A calendar holding only a copy of $vtimezone.
     *
     * @param VObject\Component $vtimezone
     * @return VObject\Component\VCalendar
     */
    private static function calendarOf(VObject\Component $vtimezone) {
        $calendar = new VObject\Component\VCalendar();
        $calendar->add(clone $vtimezone);

        return $calendar;
    }

    /**
     * The name of the zone $calendar reads $tzid with, null when it cannot be told.
     *
     * @param string $tzid
     * @param VObject\Component $calendar
     * @param bool $failIfUncertain
     * @return string|null
     */
    private static function zoneName($tzid, VObject\Component $calendar, $failIfUncertain) {
        try {
            return VObject\TimeZoneUtil::getTimeZone($tzid, $calendar, $failIfUncertain)->getName();
        } catch (\Exception $e) {
            return null;
        }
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
