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
 * - A TZID an object uses without defining it is not read through another
 *   object's definition of that TZID: it is rewritten when the export would
 *   resolve it to another zone than its object does (see UndefinedTzids).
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
        $undefinedTzids = new UndefinedTzids();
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
            $definitions = $this->firstDefinitions($components);
            $tzidMapping = new TzidMapping(
                $this->exportTimezones($definitions, $raws, $timezones),
                $this->definedTzids($definitions),
                $undefinedTzids
            );
            // Appended one by one: array_merge() would copy the growing list for every object.
            foreach ($this->exportedObjects($components, $tzidMapping) as $object) {
                $objects[] = $object;
            }

            // Destroy circular references to PHP will GC the object.
            $nodeComp->destroy();
        }

        foreach ($timezones->components() as $timezone) {
            $calendar->add($timezone);
        }
        // Once every VTIMEZONE is known, whatever the order of the objects.
        $undefinedTzids->bindTo($calendar);
        foreach ($objects as $object) {
            $calendar->add($object);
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
     * @param VObject\Component[] $definitions The first VTIMEZONE of each TZID, see firstDefinitions()
     * @param string[] $raws The text of each VTIMEZONE, see rawTimezones()
     * @param ExportedTimezones $timezones
     * @return array TZID in the object => TZID it is exported under, when they differ
     */
    private function exportTimezones(array $definitions, array $raws, ExportedTimezones $timezones) {
        $renamedTzids = [];
        foreach ($definitions as $index => $vtimezone) {
            $tzid = (string) $vtimezone->TZID;
            $exportedTzid = $timezones->add($vtimezone, $raws[$index] ?? null);
            if ($exportedTzid !== $tzid) {
                $renamedTzids[$tzid] = $exportedTzid;
            }
        }

        return $renamedTzids;
    }

    /**
     * The first VTIMEZONE of each TZID: the object itself reads its TZID with it.
     *
     * @param VObject\Component[] $components
     * @return VObject\Component[] Index of the VTIMEZONE among the VTIMEZONEs of $components => VTIMEZONE
     */
    private function firstDefinitions(array $components) {
        $definitions = [];
        $tzids = [];
        $index = 0;
        foreach ($components as $component) {
            if ($component->name !== 'VTIMEZONE') {
                continue;
            }
            $tzid = (string) $component->TZID;
            if (!isset($tzids[$tzid])) {
                $tzids[$tzid] = true;
                $definitions[$index] = $component;
            }
            $index++;
        }

        return $definitions;
    }

    /**
     * The TZIDs of $definitions, as keys.
     *
     * @param VObject\Component[] $definitions
     * @return array
     */
    private function definedTzids(array $definitions) {
        return array_fill_keys(
            array_map(fn(VObject\Component $vtimezone) => (string) $vtimezone->TZID, array_values($definitions)),
            true
        );
    }

    /**
     * Copies of the objects of $components, with their TZID parameters mapped.
     *
     * @param VObject\Component[] $components
     * @param TzidMapping $tzidMapping
     * @return VObject\Component[]
     */
    private function exportedObjects(array $components, TzidMapping $tzidMapping) {
        $objects = [];
        foreach ($components as $component) {
            if (in_array($component->name, self::OBJECT_COMPONENTS, true)) {
                $object = clone $component;
                $this->mapTzidParameters($object, $tzidMapping);
                $objects[] = $object;
            }
        }

        return $objects;
    }

    /**
     * Maps the TZID parameters of the properties of $component and of its
     * sub-components (VALARM...).
     *
     * @param VObject\Component $component
     * @param TzidMapping $tzidMapping
     * @return void
     */
    private function mapTzidParameters(VObject\Component $component, TzidMapping $tzidMapping) {
        foreach ($component->children() as $child) {
            if ($child instanceof VObject\Component) {
                $this->mapTzidParameters($child, $tzidMapping);
            } else {
                $tzidMapping->map($child);
            }
        }
    }
}
