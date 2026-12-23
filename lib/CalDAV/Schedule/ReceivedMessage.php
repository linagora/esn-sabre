<?php

namespace ESN\CalDAV\Schedule;

use Sabre\VObject\ITip;

/**
 * An iTIP message handed over by a client, whose EMAIL alarms are filtered before its delivery.
 */
class ReceivedMessage extends ITip\Message {
    /**
     * The UIDs its EMAIL alarms had: the copy of the recipient may still hold these alarms under them.
     *
     * @var string[]
     */
    public array $emailAlarmUids = [];
}
