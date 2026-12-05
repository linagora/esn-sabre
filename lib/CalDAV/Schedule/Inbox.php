<?php

namespace ESN\CalDAV\Schedule;

/**
 * The scheduling inbox, readable only by its owner and the owner's delegates.
 *
 * sabre/dav lets every authenticated user read the inbox container, for availability. Its messages stay private,
 * but a calendar-query REPORT on the container matches its filters on every message and keeps a response for each
 * match: the presence of that response tells anyone what the owner's invitations hold, one filter at a time.
 *
 * Nothing else needs that read: delivery and free-busy rely on schedule-deliver, which stays granted to everyone,
 * and the calendar-availability property sabre reads on the inbox for free-busy is never stored here, as no
 * property storage is registered.
 */
class Inbox extends \Sabre\CalDAV\Schedule\Inbox {

    function getACL() {
        $owner = $this->getOwner();
        $readers = [$owner, $owner . '/calendar-proxy-read', $owner . '/calendar-proxy-write'];

        $acl = array_values(array_filter(parent::getACL(), fn($ace) =>
            !($ace['privilege'] === '{DAV:}read' && $ace['principal'] === '{DAV:}authenticated')));

        foreach ($readers as $principal) {
            $acl[] = ['privilege' => '{DAV:}read', 'principal' => $principal, 'protected' => true];
        }

        return $acl;
    }
}
