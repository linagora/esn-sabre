<?php

namespace ESN\CalDAV\Validation;

use Sabre\DAV\Exception\Forbidden;

/**
 * A calendar object goes over one of the limits of CalendarObjectLimits.
 */
class CalendarObjectLimitExceeded extends Forbidden {
}
