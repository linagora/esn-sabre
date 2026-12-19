<?php

namespace ESN\CalDAV;

use ESN\DAV\UserCollectionLimit;
use Sabre\DAV\MkCol;

#[\AllowDynamicProperties]
class CalendarHome extends \Sabre\CalDAV\CalendarHome {

    function getChild($name) {
        try {
            return $this->wrapCalendarForACLs(parent::getChild($name));
        } catch (\Sabre\DAV\Exception\NotFound $e) {
            // A principal that only owns delegated calendars never triggers the
            // lazy creation of its own default calendar (that path is guarded by
            // "no calendars at all"). Resolving /calendars/{id}/{id} directly
            // (e.g. a PUT into the default calendar) must still succeed, so we
            // create the missing default on demand. Listing is left untouched.
            if ($this->isOwnDefaultCalendar($name) && method_exists($this->caldavBackend, 'createDefaultCalendar')) {
                $this->caldavBackend->createDefaultCalendar($this->principalInfo['uri']);

                return $this->wrapCalendarForACLs(parent::getChild($name));
            }

            throw $e;
        }
    }

    /**
     * Creates a calendar or a subscription asked by a client.
     */
    function createExtendedCollection($name, MkCol $mkCol) {
        if ($this->holdsMaximumOfCalendars()) {
            throw UserCollectionLimit::exceeded(UserCollectionLimit::MAX_CALENDARS, 'calendars');
        }

        parent::createExtendedCollection($name, $mkCol);
    }

    private function holdsMaximumOfCalendars(): bool {
        return $this->caldavBackend instanceof Backend\Mongo && UserCollectionLimit::isReached(
            UserCollectionLimit::MAX_CALENDARS,
            $this->principalInfo['uri'],
            fn() => $this->caldavBackend->countCalendarsForUser($this->principalInfo['uri'])
        );
    }

    private function isOwnDefaultCalendar($name) {
        $principalExploded = explode('/', $this->principalInfo['uri']);

        return end($principalExploded) === $name;
    }

    function getChildren() {
        return array_map([$this, 'wrapCalendarForACLs'], parent::getChildren());
    }

    /**
     * Deletes this object
     *
     * @return void
     */
    function delete() {

        $children = $this->getChildren();

        foreach ($children as $child) {
            if($child instanceof \Sabre\CalDAV\Calendar) {
                $child->delete();
            }
        }

    }

    private function wrapCalendarForACLs($cal) {
        if ($cal instanceof \Sabre\CalDAV\Schedule\Inbox && !$cal instanceof Schedule\Inbox) {
            return new Schedule\Inbox($this->caldavBackend, $this->principalInfo['uri']);
        }

        if ($cal instanceof \Sabre\CalDAV\SharedCalendar) {
            return new SharedCalendar($cal);
        }

        // Wrap Sabre's default Subscription with our custom one that exposes source calendar events
        if ($cal instanceof \Sabre\CalDAV\Subscriptions\Subscription && !$cal instanceof \ESN\CalDAV\Subscriptions\Subscription) {
            // Get the subscription info from the original subscription
            $subscriptionInfo = $this->getSubscriptionInfoForNode($cal);
            if ($subscriptionInfo) {
                return new \ESN\CalDAV\Subscriptions\Subscription($this->caldavBackend, $subscriptionInfo);
            }
        }

        return $cal;
    }

    /**
     * Get subscription info for a subscription node
     *
     * @param \Sabre\CalDAV\Subscriptions\Subscription $subscription
     * @return array|null
     */
    private function getSubscriptionInfoForNode($subscription) {
        $uri = $subscription->getName();
        $subscriptions = $this->caldavBackend->getSubscriptionsForUser($this->principalInfo['uri']);

        foreach ($subscriptions as $sub) {
            if ($sub['uri'] === $uri) {
                return $sub;
            }
        }

        return null;
    }

    function getACL() {
        return [
            [
                'privilege' => '{DAV:}read',
                'principal' => '{DAV:}authenticated',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}write',
                'principal' => $this->principalInfo['uri'],
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => $this->principalInfo['uri'] . '/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}write',
                'principal' => $this->principalInfo['uri'] . '/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => $this->principalInfo['uri'] . '/calendar-proxy-read',
                'protected' => true,
            ],

        ];
    }

    /**
     * Paths, relative to this home, of the other copies (same UID) of the object
     * $calendarUri/$objectUri in the calendars owned by the principal.
     */
    function getDuplicateCalendarObjects($calendarUri, $objectUri) {
        return $this->caldavBackend->getDuplicateCalendarObjects($this->principalInfo['uri'], $calendarUri, $objectUri);
    }

    function getCalDAVBackend() {
        return $this->caldavBackend;
    }

    function getPrincipalUri() {
        return $this->principalInfo['uri'];
    }
}
