<?php
namespace ESN\CalDAV;

use Sabre\VObject;

/**
 * How the TZID parameters of one calendar object are exported: a TZID the
 * object defines is renamed to the TZID its definition is exported under; a
 * TZID it does not define is left to UndefinedTzids.
 */
class TzidMapping {

    /**
     * @var array TZID => new TZID
     */
    private $renamedTzids;

    /**
     * @var array The TZIDs the object defines, as keys
     */
    private $definedTzids;

    /**
     * @var UndefinedTzids
     */
    private $undefinedTzids;

    /**
     * @param array $renamedTzids TZID => new TZID
     * @param array $definedTzids The TZIDs the object defines, as keys
     * @param UndefinedTzids $undefinedTzids
     */
    public function __construct(array $renamedTzids, array $definedTzids, UndefinedTzids $undefinedTzids) {
        $this->renamedTzids = $renamedTzids;
        $this->definedTzids = $definedTzids;
        $this->undefinedTzids = $undefinedTzids;
    }

    /**
     * @param VObject\Property $property A property of the exported copy of the object
     * @return void
     */
    public function map(VObject\Property $property) {
        if (!isset($property['TZID'])) {
            return;
        }

        $tzid = (string) $property['TZID'];
        if (isset($this->renamedTzids[$tzid])) {
            $property['TZID'] = $this->renamedTzids[$tzid];
        } elseif (!isset($this->definedTzids[$tzid])) {
            $this->undefinedTzids->add($property);
        }
    }
}
