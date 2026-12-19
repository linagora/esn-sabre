<?php

namespace ESN\CalDAV\Validation;

use Sabre\CalDAV\Plugin as SabreCalDAVPlugin;
use Sabre\DAV\Server;

/**
 * The CALDAV:max-attendees-per-instance precondition (RFC 4791 section 5.3.2.1).
 */
class MaxAttendeesPerInstanceExceeded extends CalendarObjectLimitExceeded {
    public function serialize(Server $server, \DOMElement $errorNode) {
        $errorNode->appendChild($errorNode->ownerDocument->createElementNS(SabreCalDAVPlugin::NS_CALDAV, 'cal:max-attendees-per-instance'));
    }
}
