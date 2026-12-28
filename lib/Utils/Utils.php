<?php

namespace ESN\Utils;

use ESN\DAVACL\PrincipalBackend\PrivatePrincipalBackend;

#[\AllowDynamicProperties]
class Utils {

    const TEAM_ADDRESS_BOOKS_PREFIX = 'principals/team-addressbooks/';

    /** The normalized CLASS values that do not make a component private, an empty CLASS being public */
    const PUBLIC_CLASSIFICATIONS = ['', 'PUBLIC'];

    static function firstEmailAddress($user) {
        if (is_array($user) && array_key_exists('accounts', $user)) {
            $accounts = $user['accounts'];
        } elseif (is_object($user) && isset($user->accounts)) {
            $accounts = $user->accounts;
        } else {
            return null;
        }

        foreach ($accounts as $account) {
            if (self::isEmailAccount($account)) {
                return is_array($account) ? $account['emails'][0] : $account->emails[0];
            }
        }

        return null;
    }

    private static function isEmailAccount($account) {
        if (is_array($account)) {
            return $account['type'] === 'email';
        }

        if (is_object($account)) {
            return $account->type === 'email';
        }

        return false;
    }

    /**
     * The forms a DAV path may be stored in: as is, with a leading slash, a trailing slash, or both.
     */
    static function slashVariants(string $path): array {
        $path = trim($path, '/');

        return [ $path, '/' . $path, $path . '/', '/' . $path . '/' ];
    }

    static function calendarPathFromUri($principal, $calendarUri) {
        $uriExploded = explode('/', $principal);

        return '/calendars/' . $uriExploded[2] . '/' . $calendarUri;
    }

    static function objectPathFromUri($principal, $calendarUri, $objectUri) {
        $uriExploded = explode('/', $principal);

        return '/calendars/' . $uriExploded[2] . '/' . $calendarUri . '/' . $objectUri;
    }

    static function getCalendarHomePathFromEventPath($eventPath) {
        list($namespace, $homeId, $calendarUri, $objectUri) = explode('/', $eventPath);

        return $namespace . '/' . $homeId;
    }

    static function isResourceFromPrincipal($principal) {
        if ($principal === null) {
            return false;
        }
        return strpos($principal, 'resources') !== false;
    }

    static function isTeamCalendarFromPrincipal($principal) {
        if ($principal === null) {
            return false;
        }
        return strpos($principal, 'team-calendars') !== false;
    }

    static function isTeamAddressBookPrincipal($principal): bool {
        return is_string($principal) && str_starts_with($principal, self::TEAM_ADDRESS_BOOKS_PREFIX);
    }

    static function isUserPrincipal($principal) {
        if ($principal === null) {
            return false;
        }
        return strpos($principal, '/users/') !== false;
    }

    /**
     * A value written by a client or read from another system, on one line of the log whatever it holds.
     */
    static function quoted($value): string {
        return json_encode((string) $value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    static function getPrincipalByUri($uri, \Sabre\DAV\Server $server) {
        // Issue #242: Handle null or empty URI to prevent TypeError in substr()
        if ($uri === null || $uri === '') {
            error_log('3.7;getPrincipalByUri called with null or empty URI.');
            return;
        }

        $aclPlugin = $server->getPlugin('acl');

        if (!$aclPlugin) {
            error_log('No aclPlugin');
            return;
        }

        $principalUri = $aclPlugin->getPrincipalByUri(self::normalizeCalendarLookupUri($uri));
        if (!$principalUri) {
            error_log('3.7;Could not find principal for ' . self::quoted($uri) . '.');

            return;
        }

        return $principalUri;
    }

    private static function normalizeCalendarLookupUri($uri) {
        if (!is_string($uri)) {
            return $uri;
        }

        if (stripos($uri, 'mailto:') === 0) {
            return 'mailto:' . substr($uri, 7);
        }

        return $uri;
    }

    static function getEventObjectFromAnotherPrincipalHome($principalUri, $eventUid, $method, \Sabre\DAV\Server $server) {
        if ($principalUri === null) {
            return;
        }

        $aclPlugin = $server->getPlugin('acl');

        if (!$aclPlugin) {
            error_log('No aclPlugin');
            return;
        }

        $caldavNS = '{' . \Sabre\CalDAV\Schedule\Plugin::NS_CALDAV . '}';

        // We have a principal URL, now we need to find its inbox.
        // Unfortunately we may not have sufficient privileges to find this, so
        // we are temporarily turning off ACL to let this come through.
        $server->removeListener('propFind', [$aclPlugin, 'propFind']);
        try {
            $result = $server->getProperties(
                $principalUri,
                [
                    '{DAV:}principal-URL',
                    $caldavNS . 'calendar-home-set',
                    '{http://sabredav.org/ns}email-address',
                ]
            );
        } finally {
            // Re-registering the ACL event
            $server->on('propFind', [$aclPlugin, 'propFind'], 20);
        }
        if (!isset($result[$caldavNS . 'calendar-home-set'])) {
            error_log('5.2;Could not locate a calendar-home-set');
            return;
        }
        $homePath = $result[$caldavNS . 'calendar-home-set']->getHref();
        // Next, we're going to find out if the item already exits in one of
        // the users' calendars.
        $home = $server->tree->getNodeForPath($homePath);
        $eventPath = $home->getCalendarObjectByUID($eventUid);

        if (!$eventPath) {
            error_log('5.0;Event ' . self::quoted($eventUid) . ' not found in home ' . self::quoted($homePath) . '.');
            return;
        }

        list($calendarUri, $eventUri) = explode('/', $eventPath);
        $calendar = $home->getChild($calendarUri);
        $event = $calendar->getChild($eventUri);

        $eventFullPath = $homePath . $eventPath;

        return [$eventFullPath, $event->get()];
    }

    static function getPrincipalIdFromPrincipalUri($principalUri) {
        $parts = explode('/', trim($principalUri, '/'));

        if (count($parts) !== 3) return;
        if ($parts[0] !== 'principals') return;

        if (!in_array($parts[1], ['users', 'domains', 'team-addressbooks'])) return;

        return $parts[2];
    }

    static function getArrayValue($array, $key, $default = null){
        return isset($array[$key]) ? $array[$key] : $default;
    }

    static function getJsonValue($jsonData, $key, $default = null) {
        return isset($jsonData->{$key}) ? $jsonData->{$key} : $default;
    }

    /**
     * Clients may store non-UTF-8 parameter values (Sabre only repairs property
     * values), which json_encode() rejects by returning false: substitute them,
     * and throw rather than silently answering an empty body.
     */
    static function jsonEncode($value) {
        return json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * The calendar as this user may read it: each PRIVATE / CONFIDENTIAL
     * component (see privacyComponents(): events, tasks, journals) the user may
     * not read in full is replaced by a "Busy" one rebuilt from an allowlist.
     *
     * The input is never modified. When nothing is hidden it is returned as is
     * (copying it would only cost time and memory): callers that must not
     * share it with another reader compare the result with the input. When
     * something is hidden the result is a new calendar of its own: the other
     * children are cloned, and the hidden components are rebuilt straight from
     * the input, never cloned first. As before, these components come after
     * the other children, in their original order.
     *
     * @param \Sabre\VObject\Component\VCalendar $vCalendar
     * @param mixed $parentNode The calendar (or calendar object) the events are read through
     * @param string|null $userPrincipal
     * @return \Sabre\VObject\Component\VCalendar
     */
    static function hidePrivateEventInfoForUser($vCalendar, $parentNode, $userPrincipal) {
        return self::hidePrivateEventInfo($vCalendar, fn () => self::hidesPrivateEventsFrom($parentNode, $userPrincipal));
    }

    /**
     * The event as a subscriber reads it through its subscription: see hidesPrivateEventsFrom().
     *
     * @param string|null $sourceOwner The principal whose calendar home holds the subscribed calendar
     */
    static function hidePrivateEventInfoForSubscriber($vCalendar, $sourceOwner, $subscriberPrincipal) {
        return self::hidePrivateEventInfo(
            $vCalendar,
            fn () => self::subscriptionHidesPrivateEventsFrom($sourceOwner, $subscriberPrincipal)
        );
    }

    private static function hidePrivateEventInfo($vCalendar, callable $hidesPrivateEvents) {
        $events = self::privacyComponents($vCalendar);
        $hidden = self::hiddenPrivateEvents($events, $hidesPrivateEvents);
        if (!$hidden) {
            return $vCalendar;
        }

        $eventIds = [];
        foreach ($events as $event) {
            $eventIds[spl_object_id($event)] = true;
        }

        // An empty calendar without default properties, as cloneVCalendar() builds it
        $result = new \Sabre\VObject\Component\VCalendar([], false);
        foreach ($vCalendar->children() as $child) {
            if (!isset($eventIds[spl_object_id($child)])) {
                $result->add(@clone $child);
            }
        }
        foreach ($events as $event) {
            $result->add(isset($hidden[spl_object_id($event)])
                ? self::createSanitizedPrivateEvent($result, $event)
                : @clone $event);
        }

        return $result;
    }

    /**
     * A copy of the calendar reduced to what free/busy exposes: the times, recurrence, transparency and status of its
     * events, whatever their classification. Every other component (VTODO, VJOURNAL, X- components) and every
     * calendar property but VERSION, PRODID and CALSCALE are dropped; the time zones are kept to read the times.
     */
    static function reduceEventsToFreeBusy($vCalendar) {
        $clonedCalendar = self::safeCloneVObject($vCalendar);

        $events = [];
        foreach ($clonedCalendar->select('VEVENT') as $vevent) {
            $events[] = self::createSanitizedPrivateEvent($clonedCalendar, $vevent, true);
        }
        foreach ($clonedCalendar->children() as $child) {
            $kept = $child instanceof \Sabre\VObject\Component
                ? $child->name === 'VTIMEZONE'
                : in_array($child->name, ['VERSION', 'PRODID', 'CALSCALE'], true);
            if (!$kept) {
                $clonedCalendar->remove($child);
            }
        }
        foreach ($events as $event) {
            $clonedCalendar->add($event);
        }

        return $clonedCalendar;
    }

    /**
     * The components whose CLASS makes an object private: every one but VTIMEZONE, the rule
     * CalendarDataNormalizer stores the classification with. Tasks (VTODO) and journals (VJOURNAL)
     * are reduced like events.
     *
     * @return \Sabre\VObject\Component[]
     */
    static function privacyComponents($vCalendar): array {
        return array_values(array_filter(
            $vCalendar->getComponents(),
            fn ($component) => $component->name !== 'VTIMEZONE'
        ));
    }

    static function hasPrivateComponent($vCalendar): bool {
        foreach (self::privacyComponents($vCalendar) as $component) {
            if (self::isPrivateClassification((string) $component->CLASS)) {
                return true;
            }
        }

        return false;
    }

    static function hasHiddenPrivateComponent($vCalendar, $node, $userPrincipal): bool {
        foreach (self::privacyComponents($vCalendar) as $component) {
            if (self::isHiddenPrivateEvent($component, $node, $userPrincipal)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array spl_object_id => true, for each of these events hidden from the user
     */
    private static function hiddenPrivateEvents(array $events, callable $hidesPrivateEvents) {
        $hidden = [];
        // Whether the calendar hides its private events from the user does not
        // depend on the event: asked once, and only if one is private.
        $hides = null;

        foreach ($events as $event) {
            if (!self::isPrivateClassification((string) $event->CLASS)) {
                continue;
            }

            $hides ??= $hidesPrivateEvents();
            if (!$hides) {
                return [];
            }

            $hidden[spl_object_id($event)] = true;
        }

        return $hidden;
    }

    private static function createSanitizedPrivateEvent($vCalendar, $vevent, bool $freeBusy = false) {
        // Keeps the component name: a private task stays a task, only reduced
        $sanitizedEvent = $vCalendar->createComponent($vevent->name, [], false);

        // Rebuild from an allowlist so nested components such as VALARM and
        // arbitrary custom properties cannot retain private details.
        $allowedProperties = [
            'UID' => [],
            'DTSTAMP' => [],
            'ORGANIZER' => [],
            'DTSTART' => ['VALUE', 'TZID'],
            'DTEND' => ['VALUE', 'TZID'],
            'DURATION' => [],
            'DUE' => ['VALUE', 'TZID'],
            'RRULE' => [],
            'RDATE' => ['VALUE', 'TZID'],
            'EXDATE' => ['VALUE', 'TZID'],
            'RECURRENCE-ID' => ['VALUE', 'TZID', 'RANGE']
        ];
        if ($freeBusy) {
            // What a free-busy query reads: who organizes the event is not part of it, whether it blocks time is
            unset($allowedProperties['ORGANIZER']);
            $allowedProperties['TRANSP'] = [];
            $allowedProperties['STATUS'] = [];
        }

        foreach ($allowedProperties as $propertyName => $parameterNames) {
            foreach ($vevent->select($propertyName) as $property) {
                $sanitizedEvent->add(self::clonePropertyWithAllowedParameters($property, $parameterNames));
            }
        }

        $sanitizedEvent->SUMMARY = 'Busy';
        $sanitizedEvent->CLASS = 'PRIVATE';

        return $sanitizedEvent;
    }

    private static function clonePropertyWithAllowedParameters($property, $allowedParameters) {
        $clonedProperty = clone $property;
        $clonedProperty->group = null;
        $clonedProperty->lineIndex = null;
        $clonedProperty->lineString = null;

        // VALUE only names the value type, and without it the value is read again with the
        // property's default type (RRULE;VALUE=PERIOD:weekly would no longer parse).
        $allowedParameters[] = 'VALUE';
        foreach ($clonedProperty->parameters() as $parameter) {
            if (!in_array($parameter->name, $allowedParameters, true)) {
                unset($clonedProperty[$parameter->name]);
            }
        }

        return $clonedProperty;
    }

    /**
     * Whether the calendar holds a VEVENT without RECURRENCE-ID: a series or a
     * single event, rather than only overrides of a series stored elsewhere.
     * VCalendar::expand() is authoritative for such a calendar: it yields
     * exactly the occurrences of the range, and nothing when none falls in it.
     *
     * @param \Sabre\VObject\Component\VCalendar $vCalendar
     * @return bool
     */
    static function hasMasterEvent($vCalendar) {
        foreach (self::eventComponents($vCalendar) as $vevent) {
            if (!isset($vevent->{'RECURRENCE-ID'})) {
                return true;
            }
        }

        return false;
    }

    /**
     * The VEVENT components of the calendar: select('VEVENT') also returns
     * calendar-level properties named VEVENT, which are not events (issue #973).
     *
     * @param \Sabre\VObject\Component $vCalendar
     * @return \Sabre\VObject\Component\VEvent[]
     */
    static function eventComponents($vCalendar): array {
        return array_values(array_filter(
            $vCalendar->select('VEVENT'),
            fn ($child) => $child instanceof \Sabre\VObject\Component\VEvent
        ));
    }

    static function isHiddenPrivateEvent($vevent, $node, $userPrincipal) {
        return self::isPrivateClassification((string) $vevent->CLASS)
            && self::hidesPrivateEventsFrom($node, $userPrincipal);
    }

    /**
     * Whether a CLASS value makes a component private: any value but PUBLIC, as RFC 5545 3.8.1.3 requires
     * an unrecognised one (x-name, iana-token) to be treated as PRIVATE. No CLASS, or an empty one, is public.
     */
    static function isPrivateClassification($classification) {
        return !in_array(self::normalizeClassification($classification), self::PUBLIC_CLASSIFICATIONS, true);
    }

    /**
     * A CLASS value as it is compared and stored: sabre/vobject keeps the whitespace around
     * a text value, and "CLASS: PRIVATE " still is a private event (issue #1004).
     */
    static function normalizeClassification($classification): string {
        return strtoupper(trim((string) $classification));
    }

    /**
     * Whether the PRIVATE / CONFIDENTIAL events of this calendar are reduced when read by this user.
     *
     * The technical user reads them in full: it serves the internal workflows of its domain
     * (resource participation, exports, reindexing), and CalendarRoot already denies it the
     * calendars of other domains.
     *
     * @param mixed $node The calendar (or calendar object) the events are read through
     * @param string|null $userPrincipal
     * @return bool
     */
    static function hidesPrivateEventsFrom($node, $userPrincipal) {
        if ($userPrincipal === PrivatePrincipalBackend::TECHNICAL_PRINCIPAL) {
            return false;
        }

        // For subscriptions, check against the source calendar owner
        if (method_exists($node, 'getSourceOwner')) {
            return self::subscriptionHidesPrivateEventsFrom($node->getSourceOwner(), $userPrincipal);
        }

        if (self::isTeamCalendarReadByMember($node, $userPrincipal)) {
            return false;
        }

        return $node->getOwner() !== $userPrincipal;
    }

    /**
     * A subscription only shows its private events in full to the owner of the subscribed calendar.
     */
    static function subscriptionHidesPrivateEventsFrom($sourceOwner, $userPrincipal) {
        return $userPrincipal !== PrivatePrincipalBackend::TECHNICAL_PRINCIPAL && $sourceOwner !== $userPrincipal;
    }

    /**
     * Team calendar members read it either through their own shared instance, or through the team calendar
     * itself, where they are sharees. A member's instance is readable by others too (public right,
     * free/busy), and they must not inherit the member's exemption.
     */
    private static function isTeamCalendarReadByMember($node, $userPrincipal) {
        if ($userPrincipal === null) {
            return false;
        }
        if (!method_exists($node, 'getOwner') || !self::isTeamCalendarFromPrincipal($node->getOwner())) {
            return false;
        }

        return self::isOwnSharedInstance($node, $userPrincipal) || self::isReadEnabledSharee($node, $userPrincipal);
    }

    private static function isOwnSharedInstance($node, $userPrincipal) {
        return method_exists($node, 'isSharedInstance') && $node->isSharedInstance()
            && method_exists($node, 'getInstancePrincipal') && $node->getInstancePrincipal() === $userPrincipal;
    }

    private static function isReadEnabledSharee($node, $userPrincipal) {
        return method_exists($node, 'isReadEnabledSharee') && $node->isReadEnabledSharee($userPrincipal);
    }

    /**
     * Generates a list of DAV items in a JSON format with status for each individual item based on a list of file properties.
     *
     * If 'strip404s' is set to true, all 404 items will be removed.
     *
     * @param array $responseDetails
     * <p>$responseDetails['fileProperties'] array An array of the file properties to analyze, could contain VEVENTs or VCARDs.</p>
     * <p>$responseDetails['dataKey'] string The data key used to get the data of a VEVENT or VCARD in a file property.</p>
     * <p>$responseDetails['baseUri'] string The base URI of the Sabre server.</p>
     * <p>$responseDetails['strip404s'] boolean Should strip 404s out of the results or not.</p>
     * @return array The array of JSON items with status of each item
     */
    static function generateJSONMultiStatus(array $responseDetails = []) {
        $params = array_replace([
            'fileProperties' => [],
            'dataKey' => '',
            'baseUri' => '',
            'strip404s' => false
        ], $responseDetails);

        $items = [];

        foreach ($params['fileProperties'] as $entry) {
            if (count((array)$entry[404])) {
                if (!$params['strip404s']) {
                    $items[] = [
                        '_links' => [
                            'self' => ['href' => $params['baseUri'] . \Sabre\HTTP\encodePath($entry['href'])]
                        ],
                        'status' => 404
                    ];
                }

                continue;
            }

            $items[] = [
                '_links' => [
                    'self' => [ 'href' => $params['baseUri'] . \Sabre\HTTP\encodePath($entry['href']) ]
                ],
                'etag' => $entry[200]['{DAV:}getetag'],
                'data' => $entry[200][$params['dataKey']],
                'status' => 200
            ];
        }

        return $items;
    }

    /**
     * Split an event path into a calendar node path and an event's URI.
     *
     * @param $eventPath string The event path, must be in the following format:
     *                          /calendars/calendarHomeId/calendarId/eventUid.ics'
     * @return array An array where the first element is the calendar node path, and the second one is the event's URI.
     *               If validation fails, an array with two 'null' elements will be returned instead.
     */
    static function splitEventPath($eventPath) {
        if (!preg_match('~^/calendars/[\w-]+/[\w-]+/[\w.-]+\.ics$~', $eventPath)) {
            return [null, null];
        }

        $lastSlashPos = strrpos($eventPath, '/');

        return [substr($eventPath, 1, $lastSlashPos - 1), substr($eventPath, $lastSlashPos + 1)];
    }

    static function getEventUriFromPath($eventPath) {
        list(,,, $eventURI) = explode('/', $eventPath);

        return $eventURI;
    }

    /**
     * Tells whether a principal turned an event down.
     *
     * An event sitting in a calendar occupies it, so only an explicit refusal
     * frees the slot back up. Everything else answers false: an unanswered
     * invitation holds the slot until its recipient declines it, and so does an
     * event the principal is not even listed as an ATTENDEE of, which is what a
     * booking in a team calendar looks like.
     *
     * @param VEVENT $vevent    the event object VEVENT.
     * @param String $email     the email of the principal, as mailto: address.
     *
     * @return Boolean          true if the principal declined the event, false otherwise.
     */
    static function hasPrincipalDeclinedEvent($vevent, $email) {
        if (empty($email)) {
            return false;
        }

        $emailLower = strtolower($email);
        foreach ($vevent->ATTENDEE as $attendee) {
            if (strtolower($attendee->getValue()) !== $emailLower) {
                continue;
            }

            // Return on the first matching attendee to avoid scanning events
            // with hundreds of attendees, as the original implementation did.
            return isset($attendee['PARTSTAT'])
                && strtoupper(trim($attendee['PARTSTAT']->getValue())) === 'DECLINED';
        }

        return false;
    }

    /**
     * @param String $principal    the pricipal uri for the desired user.
     * @param Object $server       the sabre \Sabre\DAV\Server instance.
     *
     * @return String              the email adress of the principal
     */
    static function getPrincipalEmail($principal, $server) {
        $CUAS = '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set';

        $properties = $server->getProperties(
            $principal,
            [$CUAS]
        );

        if (!isset($properties[$CUAS])) return;

        $addresses = $properties[$CUAS]->getHrefs();

        return $addresses[0];
    }

    /**
     * Safely clone a VObject component by serializing and deserializing
     *
     * This avoids infinite recursion issues that can occur with the clone operator
     * when VObject properties have circular references through their parent pointers.
     *
     * @param \Sabre\VObject\Component $component The component to clone (VCalendar or VEVENT)
     * @return \Sabre\VObject\Component The cloned component
     */
    static function safeCloneVObject($component) {
        // If it's a VCalendar, clone manually to preserve property order and avoid infinite loops
        if ($component instanceof \Sabre\VObject\Component\VCalendar) {
            return self::cloneVCalendar($component);
        }

        // For other components (VEVENT, etc.), serialize the parent VCalendar
        $parent = $component->parent;
        if ($parent instanceof \Sabre\VObject\Component\VCalendar) {
            $clonedComponent = self::cloneComponentFromParentCalendar($component, $parent);
            if ($clonedComponent !== null) {
                return $clonedComponent;
            }
        }

        // Last resort: try using PHP's clone with error suppression
        // This shouldn't happen in practice
        return @clone $component;
    }

    private static function cloneVCalendar($component) {
        // Create empty calendar without default properties
        $clone = new \Sabre\VObject\Component\VCalendar([], false);

        // Copy all children in original order
        foreach ($component->children() as $child) {
            // Use @ to suppress potential warnings from clone
            $clonedChild = @clone $child;
            $clone->add($clonedChild);
        }

        return $clone;
    }

    private static function cloneComponentFromParentCalendar($component, $parent) {
        // Parse the entire parent calendar
        $clonedCalendar = \Sabre\VObject\Reader::read($parent->serialize());
        $componentName = $component->name;
        $clonedComponent = self::findMatchingClonedComponent($component, $clonedCalendar, $componentName);

        if ($clonedComponent !== null) {
            return $clonedComponent;
        }

        // Fallback: return first component of same type
        if (isset($clonedCalendar->{$componentName})) {
            return $clonedCalendar->{$componentName};
        }

        return null;
    }

    private static function findMatchingClonedComponent($component, $clonedCalendar, $componentName) {
        if (!isset($component->UID)) {
            return null;
        }

        $uid = $component->UID->getValue();
        $recurrenceId = isset($component->{'RECURRENCE-ID'})
            ? $component->{'RECURRENCE-ID'}->getValue()
            : null;

        foreach ($clonedCalendar->{$componentName} as $child) {
            if (self::isMatchingClonedComponent($child, $uid, $recurrenceId)) {
                return $child;
            }
        }

        return null;
    }

    private static function isMatchingClonedComponent($child, $uid, $recurrenceId) {
        if (!isset($child->UID) || $child->UID->getValue() !== $uid) {
            return false;
        }

        // Recurring instances must match RECURRENCE-ID; master and
        // non-recurring events must match a component without one.
        if ($recurrenceId !== null) {
            return isset($child->{'RECURRENCE-ID'})
                && $child->{'RECURRENCE-ID'}->getValue() === $recurrenceId;
        }

        return !isset($child->{'RECURRENCE-ID'});
    }

  static function getDatabaseName($dbKind, $connectionString, $dbConfig) {
    $parsedUrl = parse_url($connectionString);
    $pathSegments = explode("/", $parsedUrl['path']);
    $lastSegment = array_pop($pathSegments);
    if ($lastSegment) {
        return $lastSegment;
    } else {
        // support old style database name
        return $dbConfig[$dbKind]['db'];
    }
  }

}
