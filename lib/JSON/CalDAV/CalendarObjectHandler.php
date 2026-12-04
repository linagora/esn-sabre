<?php

namespace ESN\JSON\CalDAV;

use ESN\CalDAV\InvalidStoredRecurrence;
use ESN\CalDAV\RecurrenceExpansionLimitExceeded;
use ESN\Utils\Utils;
use \Sabre\VObject,
    \Sabre\DAV;

/**
 * Calendar Object Handler
 *
 * Handles calendar object (events) operations including:
 * - Event querying and filtering
 * - Event expansion (recurring events)
 * - Sync-token based synchronization
 * - Multi-calendar queries
 */
class CalendarObjectHandler {
    protected $server;
    protected $currentUser;

    const NS_CALDAV = 'urn:ietf:params:xml:ns:caldav';

    public function __construct($server, $currentUser) {
        $this->server = $server;
        $this->currentUser = $currentUser;
    }

    public function queryCalendarSources($homePath, $home, array $calendars, array $sources, $filters) {
        $selected = $this->selectReadableCalendarSources($home, $calendars, $sources);

        $items = [];
        if ($selected) {
            foreach ($home->getCalDAVBackend()->findCalendarObjectsByUid($filters->uid, array_keys($selected)) as $object) {
                $source = $selected[(string) $object['calendarid']];
                $result = $this->getMultipleDAVItems(
                    $source['path'],
                    $source['node'],
                    [$object['uri']]
                );
                $items = array_merge($items, $result['_embedded']['dav:item']);
            }
        }

        return [200, [
            '_links' => [
                'self' => [
                    'href' => $this->server->getBaseUri() . $homePath . '/events'
                ]
            ],
            '_embedded' => [
                'dav:item' => $items
            ]
        ]];
    }

    private function selectReadableCalendarSources($home, array $calendars, array $sources) {
        $selected = [];
        $acl = $this->server->getPlugin('acl');

        foreach ($calendars as $calendar) {
            $subscription = isset($calendar['calendarserver:source']);
            $source = $calendar['calendarserver:source'] ?? $calendar;
            $href = $source['calendarserver:delegatedsource'] ?? $source['_links']['self']['href'];
            $path = $this->server->calculateUri($href);
            $path = preg_replace('/\.json$/', '', $path);

            try {
                $node = $this->server->tree->getNodeForPath($path);
            } catch (DAV\Exception\NotFound $e) {
                continue;
            }

            if (!$node instanceof \ESN\CalDAV\SharedCalendar) {
                continue;
            }

            $owner = $node->getOwner();
            if (Utils::isTeamCalendarFromPrincipal($owner)) {
                $type = 'teamCalendars';
            } else if (Utils::isResourceFromPrincipal($owner)) {
                $type = 'resourceCalendars';
            } else if ($subscription) {
                $type = 'publicSubscriptions';
            } else {
                $type = $owner === $home->getPrincipalUri() ? 'ownCalendar' : 'sharedCalendars';
            }

            // Resolve to the source, then check its read ACL as well as the home instance's ACL.
            if ($sources[$type]
                && $acl->checkPrivileges($path, '{DAV:}read', \Sabre\DAVACL\Plugin::R_PARENT, false)) {
                $selected[(string) $node->getCalendarId()] = [
                    'path' => $path,
                    'node' => $node
                ];
            }
        }

        return $selected;
    }

    public function getCalendarObjectByUID($nodePath, $node, $jsonData) {
        // A non-string uid (e.g. {"$regex": "..."}) would reach the MongoDB
        // query as an operator document.
        if (!isset($jsonData->uid) || !is_string($jsonData->uid) || '' === trim($jsonData->uid)) {
            return [400, null];
        }

        $eventPath = $node->getCalendarObjectByUID($jsonData->uid);

        // Any user of the domain may read a calendar home: an object the
        // requester cannot read answers like a missing one, so the lookup does
        // not tell which UIDs the home holds.
        if (!$eventPath || !$this->canReadObject($nodePath . '/' . $eventPath)) {
            return [404, null];
        }

        return [200, $this->getMultipleDAVItems($nodePath, $node, [$eventPath])];
    }

    private function canReadObject(string $path): bool {
        $acl = $this->server->getPlugin('acl');

        return !$acl || $acl->checkPrivileges($path, '{DAV:}read', \Sabre\DAVACL\Plugin::R_PARENT, false);
    }

    public function getMultipleCalendarObjectsFromPaths($nodePath, $jsonData) {
        if (!isset($jsonData->eventPaths)) {
            return [400, null];
        }

        $eventUrisByCalendar = [];
        foreach ($jsonData->eventPaths as $eventPath) {
            list($calendarPath, $eventUri) = Utils::splitEventPath($eventPath);

            if (!$calendarPath) continue;

            if (isset($eventUrisByCalendar[$calendarPath])) {
                $eventUrisByCalendar[$calendarPath][] = $eventUri;
            } else {
                $eventUrisByCalendar[$calendarPath] = [$eventUri];
            }
        }

        $items = [];
        foreach ($eventUrisByCalendar as $calendarPath => $eventUris) {
            $calendarNode = $this->server->tree->getNodeForPath($calendarPath);

            $davItems = $this->getMultipleDAVItems(
                $calendarPath,
                $calendarNode,
                $eventUris
            )['_embedded']['dav:item'];

            foreach ($davItems as $davItem) {
                $items[] = $davItem;
            }
        }

        return [207, [
            '_links' => [
                'self' => [ 'href' => $this->server->getBaseUri() . $nodePath . '.json']
            ],
            '_embedded' => [ 'dav:item' => $items ]
        ]];
    }

    public function getCalendarObjects($nodePath, $node, $jsonData) {
        $timeRange = TimeRange::fromJson($jsonData);
        if ($timeRange === null) {
            return [400, null];
        }

        list($start, $end) = $timeRange;
        $filters = [
            'name' => 'VCALENDAR',
            'comp-filters' => [
                [
                    'name' => 'VEVENT',
                    'comp-filters' => [],
                    'prop-filters' => [],
                    'is-not-defined' => false,
                    'time-range' => [
                        'start' => $start,
                        'end' => $end,
                    ],
                ],
            ],
            'prop-filters' => [],
            'is-not-defined' => false,
            'time-range' => null,
        ];

        // Use optimized method if available (Mongo backend with SharedCalendar node)
        if ($node instanceof \ESN\CalDAV\SharedCalendar && $node->getBackend() instanceof \ESN\CalDAV\Backend\Mongo) {
            // getFullCalendarId returns the full calendar id array [calendarId, instanceId]
            return [200, $this->getMultipleDAVItemsOptimized($nodePath, $node, $filters, [$start, $end])];
        }

        // Fallback to standard method for other backends
        return [200, $this->getMultipleDAVItems($nodePath, $node, $node->calendarQuery($filters), [$start, $end])];
    }

    /**
     * Get calendar objects based on sync-token for incremental synchronization.
     *
     * This method implements CalDAV sync-token based synchronization, allowing clients to
     * retrieve only the calendar changes (added, modified, deleted) since a previous sync state.
     *
     * PERFORMANCE: This optimized implementation only reads the calendarchanges table without
     * reading or parsing individual calendar events, providing fast synchronization.
     *
     * Workflow:
     * 1. Extracts and normalizes the sync-token from the request (supports URL and numeric formats)
     * 2. Retrieves the calendar backend and calendar ID
     * 3. Calls backend's getChangesForCalendar() to get changes since the sync-token
     * 4. Builds a multistatus response with:
     *    - Added/modified events: status 200 with href only (no etag, no calendar-data)
     *    - Deleted events: status 404 with only the URI
     *    - New sync-token for the next synchronization
     *
     * Sync-token formats supported:
     * - Empty string "": Initial sync, returns all calendar objects
     * - Numeric: "123" - Sync since token 123
     * - URL format: "http://sabre.io/ns/sync/123" - Extracts numeric token 123
     *
     * Response format:
     * {
     *   "_links": {"self": {"href": "/calendars/userId/calendarId.json"}},
     *   "_embedded": {
     *     "dav:item": [
     *       {
     *         "_links": {"self": {"href": "/calendars/.../event.ics"}},
     *         "status": 200
     *       },
     *       {
     *         "_links": {"self": {"href": "/calendars/.../deleted.ics"}},
     *         "status": 404
     *       }
     *     ]
     *   },
     *   "sync-token": "http://sabre.io/ns/sync/124"
     * }
     *
     * @param string $nodePath Path to the calendar resource (e.g., "/calendars/userId/calendarId")
     * @param \Sabre\CalDAV\ICalendarObjectContainer $node Calendar node instance (Calendar, SharedCalendar or Subscription)
     * @param object $jsonData JSON request data containing the 'sync-token' property
     * @return array Tuple of [int $statusCode, array|null $responseBody]
     *               - [207, array] on success with multistatus response
     *               - [400, null] if calendar not found or invalid request
     */
    public function getCalendarObjectsBySyncToken($nodePath, $node, $jsonData) {
        $syncToken = $this->getSyncTokenFromRequest($jsonData);

        // Validate that sync token is numeric (empty string is valid for initial sync)
        if (!$this->isValidSyncToken($syncToken)) {
            return [400, null];
        }

        $changes = $this->getChangesForNode($node, $syncToken);

        // If null is returned, the sync token is invalid
        if ($changes === null) {
            return [400, null];
        }

        $baseUri = $this->server->getBaseUri();
        $items = $this->buildSyncItems($changes, $baseUri, $nodePath);

        // Build sync-token URL
        $newSyncToken = 'http://sabre.io/ns/sync/' . $changes['syncToken'];

        $result = [
            '_links' => [
                'self' => [ 'href' => $baseUri . $nodePath . '.json' ]
            ],
            '_embedded' => [
                'dav:item' => $items
            ],
            'sync-token' => $newSyncToken
        ];

        return [207, $result];
    }

    /**
     * Returns the changes of the calendar objects of $node since $syncToken, or null when unavailable.
     *
     * syncLevel 1 = include calendar object changes (added, modified, deleted)
     */
    private function getChangesForNode($node, $syncToken) {
        // A subscription exposes the changes of its source calendar
        if ($node instanceof \ESN\CalDAV\Subscriptions\Subscription) {
            return $node->getChanges($syncToken, 1);
        }

        $backend = method_exists($node, 'getBackend') ? $node->getBackend() : $node->getCalDAVBackend();

        $calendarId = $this->getCalendarId($node, $backend);
        if ($calendarId === null) {
            return null;
        }

        return $backend->getChangesForCalendar($calendarId, $syncToken, 1);
    }

    private function getSyncTokenFromRequest($jsonData) {
        $syncToken = isset($jsonData->{'sync-token'}) ? $jsonData->{'sync-token'} : null;

        // Extract numeric sync token from URL format if needed
        // Format can be: "http://example.com/sync/153" or just "153"
        // Handle trailing slashes: "http://example.com/sync/153/" -> "153"
        if ($syncToken && is_string($syncToken)) {
            $parts = explode('/', rtrim($syncToken, '/'));
            $syncToken = end($parts);
        }

        return $syncToken;
    }

    private function isValidSyncToken($syncToken) {
        if ($syncToken === '' || $syncToken === null) {
            return true;
        }

        return is_numeric($syncToken);
    }

    private function getCalendarId($node, $backend) {
        // Use the same approach as getMultipleDAVItemsOptimized
        if ($node instanceof \ESN\CalDAV\SharedCalendar) {
            $calendarId = $node->getFullCalendarId();
            if (!is_array($calendarId)) {
                return null;
            }
        } else {
            // For standard Sabre calendars, get ID from backend
            $principalUri = $node->getOwner();
            $calendarUri = $node->getName();
            $calendars = $backend->getCalendarsForUser($principalUri);
            $calendarId = null;
            foreach ($calendars as $calendar) {
                if ($calendar['uri'] === $calendarUri) {
                    $calendarId = $calendar['id'];
                    break;
                }
            }
            if ($calendarId === null) {
                return null;
            }
            // Ensure it's an array for getChangesForCalendar
            if (!is_array($calendarId)) {
                $calendarId = [$calendarId, null];
            }
        }

        return $calendarId;
    }

    private function buildSyncItems($changes, $baseUri, $nodePath) {
        $items = [];

        // Process added and modified events
        // Optimized: build href directly from URI without reading or parsing each event
        foreach (array_merge($changes['added'], $changes['modified']) as $uri) {
            $items[] = [
                '_links' => [
                    'self' => [ 'href' => $baseUri . $nodePath . '/' . $uri ]
                ],
                'status' => 200
            ];
        }

        // Process deleted events
        foreach ($changes['deleted'] as $uri) {
            $items[] = [
                '_links' => [
                    'self' => [ 'href' => $baseUri . $nodePath . '/' . $uri ]
                ],
                'status' => 404
            ];
        }

        return $items;
    }

    /**
     * Expands a single calendar event within a time range.
     *
     * This method is used when the client needs to retrieve a specific event
     * (identified by its URI) and expand it within a time window. This is typically
     * used after a sync-token sync to get the full expanded data for changed events.
     *
     * Workflow:
     * 1. Parse the time-range from the request (match.start and match.end)
     * 2. Read the calendar event data from the node
     * 3. Expand recurring events within the specified time range
     * 4. Hide private event info if necessary
     * 5. Return the expanded event in JSON format
     *
     * @param string $nodePath Path to the calendar object (e.g., "/calendars/userId/calendarId/event.ics")
     * @param \Sabre\CalDAV\ICalendarObject $node Calendar object node instance
     * @param object $jsonData JSON request data containing match.start and match.end
     * @return array Tuple of [int $statusCode, array|null $responseBody]
     *               - [200, array] on success with event data
     *               - [400, null] if time-range parameters are invalid
     * @throws RecurrenceExpansionLimitExceeded (422) if the series generates too many
     *         occurrences before the time range to be expanded
     * @throws InvalidStoredRecurrence (422) if vobject refuses the stored recurrence
     *         (e.g. an RRULE with WKST=2)
     */
    public function expandEvent($nodePath, $node, $jsonData) {
        // Parse time-range parameters
        $timeRange = TimeRange::fromJson($jsonData);
        if ($timeRange === null) {
            return [400, null];
        }

        list($start, $end) = $timeRange;

        // Read the calendar event data
        $calendarData = $node->get();
        $vObject = VObject\Reader::read($calendarData);

        // Get parent calendar node for permission checks
        $pathParts = explode('/', trim($nodePath, '/'));
        array_pop($pathParts);
        $parentPath = '/' . implode('/', $pathParts);
        $parentNode = $this->server->tree->getNodeForPath($parentPath);

        // Hide private event info BEFORE expansion (sanitize original data first)
        $vObject = Utils::hidePrivateEventInfoForUser($vObject, $parentNode, $this->currentUser);

        // Expand the event in the time range
        $vObject = $this->expandAndNormalizeVObject($vObject, $start, $end);

        $this->removeEventsOutsideTimeRange($vObject, $start, $end);

        // Get etag
        $etag = $node->getETag();

        // Format response
        $baseUri = $this->server->getBaseUri();

        $result = [
            '_links' => [
                'self' => [ 'href' => $baseUri . $nodePath ]
            ],
            'data' => $vObject->jsonSerialize(),
            'etag' => $etag
        ];

        $vObject->destroy();

        return [200, $result];
    }

    private function removeEventsOutsideTimeRange($vObject, $start, $end) {
        // Post-filtering: Remove events outside the time range
        foreach ($this->eventComponents($vObject) as $vevent) {
            // A VEVENT without a usable DTSTART cannot be positioned in time: leave it untouched
            if (!$this->isDateTimeProperty($vevent->DTSTART)) {
                continue;
            }
            $eventStart = $vevent->DTSTART->getDateTime();
            $eventEnd = $this->computeEventEnd($vevent, $eventStart);

            if ($eventEnd <= $start || $eventStart >= $end) {
                $vObject->remove($vevent);
            }
        }
    }

    /**
     * Computes the end of a VEVENT as defined by RFC 5545 3.6.1: DTEND, else DTSTART + DURATION,
     * else one day for an all-day DTSTART and the DTSTART instant otherwise.
     *
     * getDateTime() returns a \DateTimeImmutable: add() returns a new instance and leaves the receiver untouched.
     */
    private function computeEventEnd($vevent, \DateTimeImmutable $eventStart) {
        if ($this->isDateTimeProperty($vevent->DTEND)) {
            return $vevent->DTEND->getDateTime();
        }
        if (isset($vevent->DURATION)) {
            return $eventStart->add($vevent->DURATION->getDateInterval());
        }
        if (!$vevent->DTSTART->hasTime()) {
            return $eventStart->add(new \DateInterval('P1D'));
        }
        return $eventStart;
    }

    /**
     * Expands and normalizes a VObject for recurring events.
     * Handles event expansion between dates, RECURRENCE-ID addition, and UTC conversion.
     *
     * @param VObject\Component\VCalendar $vObject The calendar object to process
     * @param \DateTime|false $start Start date for expansion
     * @param \DateTime|false $end End date for expansion
     * @return VObject\Component\VCalendar The processed calendar object
     */
    private function expandAndNormalizeVObject($vObject, $start, $end) {
        // If we have start and end date, we're getting an expanded list of occurrences between these dates
        if (!$start || !$end) {
            return $vObject;
        }

        // When an event has only RECURRENCE-ID exceptions without a master event (RRULE),
        // the expand() method returns an empty VCALENDAR with no VEVENT.
        // This happens when a user is invited to only one occurrence of a recurring event.
        // In this case, we use the original unexpanded object and normalize it.
        if (!Utils::hasMasterEvent($vObject)) {
            $this->normalizeEventsWithoutMaster($vObject);

            return $vObject;
        }

        // Without any recurrence, expand() would only copy the object to give
        // what the normalizer gives in place.
        $nonRecurringNormalizer = new NonRecurringEventNormalizer();
        if ($nonRecurringNormalizer->supports($vObject)) {
            return $nonRecurringNormalizer->normalize($vObject, $start, $end);
        }

        // When a master exists, the expansion is authoritative: it may be empty when
        // no occurrence falls in the range (e.g. the only one was moved out by an override).
        $expandedObject = $this->expand($vObject, $start, $end);

        // Sabre's VObject doesn't return the RECURRENCE-ID in the first
        // occurrence, we'll need to do this ourselves on the first one.
        $vevent = current($this->eventComponents($expandedObject));
        if ($vevent !== false) {
            $this->addRecurrenceIdToFirstOccurrence($vevent);
        }

        return $expandedObject;
    }

    private function expand($vObject, $start, $end) {
        try {
            return $vObject->expand($start, $end);
        } catch (VObject\Recur\MaxInstancesExceededException $e) {
            throw new RecurrenceExpansionLimitExceeded($e);
        } catch (VObject\InvalidDataException $e) {
            throw new InvalidStoredRecurrence($e);
        }
    }

    private function hasNoOccurrenceInRange($vObject, $hadMasterEvent, $timeRange) {
        [$start, $end] = $timeRange;

        return $start && $end && $hadMasterEvent && empty($this->eventComponents($vObject));
    }

    private function normalizeEventsWithoutMaster($vObject) {
        // Convert dates to UTC to match expand() behavior
        // IMPORTANT: Must be done BEFORE removing VTIMEZONE, as conversion needs timezone info
        foreach ($this->eventComponents($vObject) as $vevent) {
            $this->convertDateTimeToUTC($vevent, 'DTSTART');
            $this->convertDateTimeToUTC($vevent, 'DTEND');
            $this->convertDateTimeToUTC($vevent, 'RECURRENCE-ID');
        }

        // Remove VTIMEZONE to match expand() behavior
        unset($vObject->VTIMEZONE);
        // Keep the original vObject instead of the empty expanded one
    }

    /**
     * The VEVENT components of the object: select('VEVENT') also returns calendar-level
     * properties named VEVENT, which are not events (issue #973).
     */
    private function eventComponents($vObject) {
        return array_values(array_filter(
            $vObject->select('VEVENT'),
            fn($child) => $child instanceof VObject\Component\VEvent
        ));
    }

    private function addRecurrenceIdToFirstOccurrence($vevent) {
        if (isset($vevent->RRULE) && !isset($vevent->{'RECURRENCE-ID'})) {
            $recurid = clone $vevent->DTSTART;
            $recurid->name = 'RECURRENCE-ID';
            $vevent->add($recurid);
        }
    }

    private function getMultipleDAVItems($parentNodePath, $parentNode, $calendarObjectUris, $timeRange = [false, false]) {
        $baseUri = $this->server->getBaseUri();
        $props = [ '{' . self::NS_CALDAV . '}calendar-data', '{DAV:}getetag' ];

        $syncToken = $this->getSyncToken($parentNode);

        $paths = [];
        foreach ($calendarObjectUris as $calendarObjectUri) {
            $paths[] = $parentNodePath . '/' . $calendarObjectUri;
        }

        $propertyList = [];
        foreach ($this->server->getPropertiesForMultiplePaths($paths, $props) as $objProps) {
            try {
                $vObject = VObject\Reader::read($objProps[200][$props[0]]);
                $vObject = $this->normalizeCalendarObject($vObject, $parentNode, $timeRange);
                if ($vObject === null) {
                    continue;
                }
                $objProps[200][$props[0]] = $vObject->jsonSerialize();
                $vObject->destroy();

                $propertyList[] = $objProps;
            } catch (\Exception $e) {
                $this->logMalformedCalendarObject($e);
            }
        }

        return $this->buildMultipleDAVItemsResponse($baseUri, $parentNodePath, $propertyList, $syncToken);
    }

    /**
     * Optimized version of getMultipleDAVItems that works with data already fetched from the database.
     * This avoids the expensive getPropertiesForMultiplePaths call.
     *
     * @param string $parentNodePath
     * @param mixed $parentNode
     * @param array $filters Calendar query filters
     * @param array $timeRange Start and end dates for expansion
     * @return array
     */
    private function getMultipleDAVItemsOptimized($parentNodePath, $parentNode, $filters, $timeRange = [false, false]) {
        $baseUri = $this->server->getBaseUri();
        $props = [ '{' . self::NS_CALDAV . '}calendar-data', '{DAV:}getetag' ];

        $syncToken = $this->getSyncToken($parentNode);

        $propertyList = [];
        $backend = $parentNode->getBackend();
        $id = $parentNode->getFullCalendarId();
        // Each object is expanded over the range below, which drops a series
        // without occurrence in it: the backend need not match it first.
        $expandsTimeRange = $timeRange[0] && $timeRange[1];
        foreach ($backend->calendarQueryWithAllData($id, $filters, $expandsTimeRange) as $calendarObject) {
            try {
                // Use pre-parsed VObject if available (from requirePostFilter), otherwise parse now
                $vObject = $calendarObject['vObject'] ?? VObject\Reader::read($calendarObject['calendardata']);
                $vObject = $this->normalizeCalendarObject($vObject, $parentNode, $timeRange);
                if ($vObject === null) {
                    continue;
                }

                // Build the property list in the same format as getPropertiesForMultiplePaths would return
                $objProps = [
                    200 => [
                        $props[0] => $vObject->jsonSerialize(),
                        $props[1] => $calendarObject['etag']
                    ],
                    404 => [],  // Required by Utils::generateJSONMultiStatus
                    'href' => $parentNodePath . '/' . $calendarObject['uri']
                ];
                $vObject->destroy();

                $propertyList[] = $objProps;
            } catch (\Exception $e) {
                $this->logMalformedCalendarObject($e);
            }
        }

        return $this->buildMultipleDAVItemsResponse($baseUri, $parentNodePath, $propertyList, $syncToken);
    }

    private function getSyncToken($parentNode) {
        // Retrieve the syncToken from the calendar (only for ICalendarObjectContainer nodes)
        $syncToken = null;
        if ($parentNode instanceof \Sabre\CalDAV\ICalendarObjectContainer && method_exists($parentNode, 'getProperties')) {
            $calendarProps = $parentNode->getProperties(['{http://sabredav.org/ns}sync-token']);
            $syncToken = isset($calendarProps['{http://sabredav.org/ns}sync-token'])
                ? $calendarProps['{http://sabredav.org/ns}sync-token']
                : null;
        }

        return $syncToken;
    }

    /**
     * @return VObject\Component\VCalendar|null null when a recurring master has no occurrence in the time range
     */
    private function normalizeCalendarObject($vObject, $parentNode, $timeRange) {
        [$start, $end] = $timeRange;
        $hadMasterEvent = Utils::hasMasterEvent($vObject);
        $expanded = $this->expandAndNormalizeVObject($vObject, $start, $end);
        if ($expanded !== $vObject) {
            // The row's own object, used nowhere else: free its cyclic tree now
            // rather than leave it to the cycle collector.
            $vObject->destroy();
        }

        if ($this->hasNoOccurrenceInRange($expanded, $hadMasterEvent, $timeRange)) {
            $expanded->destroy();

            return null;
        }

        $sanitized = Utils::hidePrivateEventInfoForUser($expanded, $parentNode, $this->currentUser);
        if ($sanitized !== $expanded) {
            $expanded->destroy();
        }

        return $sanitized;
    }

    private function logMalformedCalendarObject($exception) {
        // Be lenient on read: a single malformed event (e.g. an invalid RRULE UNTIL value)
        // must not make the whole report fail. Log it and filter it out of the result.
        error_log('CalendarObjectHandler: skipping malformed calendar object during expansion: '
            . $exception->getMessage());
    }

    private function buildMultipleDAVItemsResponse($baseUri, $parentNodePath, $propertyList, $syncToken) {
        $dataKey = '{' . self::NS_CALDAV . '}calendar-data';
        $embedded = [
            'dav:item' => Utils::generateJSONMultiStatus([
                'fileProperties' => $propertyList,
                'dataKey' => $dataKey,
                'baseUri' => $baseUri
            ])
        ];

        // Add the syncToken if it exists
        if ($syncToken !== null) {
            $embedded['sync-token'] = 'http://sabre.io/ns/sync/' . $syncToken;
        }

        return [
            '_links' => [
                'self' => [ 'href' => $baseUri . $parentNodePath . '.json']
            ],
            '_embedded' => $embedded
        ];
    }

    /**
     * Converts a date/time property to UTC timezone and removes TZID parameter.
     *
     * @param \Sabre\VObject\Component $vevent The event component
     * @param string $propertyName The property name (DTSTART or DTEND)
     */
    private function convertDateTimeToUTC($vevent, $propertyName) {
        if ($this->isDateTimeProperty($vevent->$propertyName) && $vevent->$propertyName->hasTime()) {
            $dt = $vevent->$propertyName->getDateTime();
            // DateTimeImmutable::setTimezone() returns a new object — must reassign.
            $dt = $dt->setTimezone(new \DateTimeZone('UTC'));

            // Recreate the property with UTC value
            // setDateTime() alone doesn't properly convert, we need to set the raw value
            $vevent->$propertyName->setValue($dt->format('Ymd\THis\Z'));
            unset($vevent->$propertyName['TZID']);
        }
    }

    private function isDateTimeProperty($property) {
        return $property instanceof VObject\Property\ICalendar\DateTime;
    }
}
