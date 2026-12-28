<?php

namespace ESN\CalDAV\Backend\Service;

use ESN\CalDAV\Backend\DAO\CalendarObjectDAO;
use ESN\Utils\Utils;
use \Sabre\VObject;

/**
 * Calendar Object Service
 *
 * Handles calendar object (events, todos) operations including:
 * - CRUD operations on calendar objects
 * - Calendar queries with filtering
 * - Validation and normalization
 */
class CalendarObjectService {
    const LIGHT_PROJECTION = [
        '_id' => 1,
        'uri' => 1,
        'lastmodified' => 1,
        'etag' => 1,
        'calendarid' => 1,
        'size' => 1,
        'componenttype' => 1,
        'classification' => 1
    ];

    const FULL_PROJECTION = self::LIGHT_PROJECTION + [
        'calendardata' => 1
    ];

    // Maximum number of URIs per query of a multi-get, so that a request carrying thousands of hrefs does not turn
    // into a single query that could hit the database timeout
    const MULTIGET_BATCH_SIZE = 512;

    private $calendarObjectDAO;
    private $calendarDataNormalizer;

    public function __construct(
        CalendarObjectDAO $calendarObjectDAO,
        CalendarDataNormalizer $calendarDataNormalizer
    ) {
        $this->calendarObjectDAO = $calendarObjectDAO;
        $this->calendarDataNormalizer = $calendarDataNormalizer;
    }

    /**
     * Transform MongoDB row to domain object
     *
     * @param array $row MongoDB document
     * @param bool $includeCalendarData Whether to include calendar data
     * @return array Domain object
     */
    private function asDomainObject($row, $includeCalendarData = false) {
        $domainObject = [
            'id'           => (string) $row['_id'],
            'uri'          => $row['uri'],
            'lastmodified' => $row['lastmodified'],
            'etag'         => '"' . $row['etag'] . '"',
            'size'         => (int) $row['size'],
            'component'    => strtolower($row['componenttype']),
            'classification' => isset($row['classification']) ? $row['classification'] : null,
        ];

        if ($includeCalendarData && isset($row['calendardata'])) {
            $domainObject['calendardata'] = $row['calendardata'];
        }

        return $domainObject;
    }

    /**
     * Transform domain data to MongoDB document (for create/update)
     *
     * @param string $calendarId Calendar ID
     * @param string $objectUri Object URI
     * @param string $calendarData iCalendar data
     * @return array MongoDB document
     */
    private function asDocument($calendarId, $objectUri, $calendarData) {
        $extraData = $this->calendarDataNormalizer->getDenormalizedData($calendarData);

        return [
            'calendarid' => $calendarId,
            'uri' => $objectUri,
            'calendardata' => $calendarData,
            'lastmodified' => time(),
            'etag' => $extraData['etag'],
            'size' => $extraData['size'],
            'componenttype' => $extraData['componentType'],
            'firstoccurence' => $extraData['firstOccurence'],
            'lastoccurence' => $extraData['lastOccurence'],
            'uid' => $extraData['uid'],
            'classification' => $extraData['classification'],
            'recurring' => $extraData['recurring']
        ];
    }

    /**
     * Get all calendar objects for a calendar
     *
     * @param array $calendarId [calendarId, instanceId]
     * @return array Array of calendar objects with metadata
     */
    public function getCalendarObjects($calendarId) {
        $calendarId = $calendarId[0];

        $result = [];
        foreach ($this->calendarObjectDAO->findByCalendarId($calendarId, self::LIGHT_PROJECTION) as $row) {
            $result[] = $this->asDomainObject($row, false);
        }

        return $result;
    }

    /**
     * Get all URIs for a calendar (used for initial sync)
     *
     * @param array $calendarId [calendarId, instanceId]
     * @return array Array of URIs
     */
    public function getAllUris($calendarId) {
        $calendarId = $calendarId[0];

        $uris = [];
        foreach ($this->calendarObjectDAO->findByCalendarId($calendarId, ['uri' => 1]) as $row) {
            $uris[] = $row['uri'];
        }

        return $uris;
    }

    /**
     * Get a single calendar object
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param string $objectUri URI of the object
     * @return array|null Calendar object data or null
     */
    public function getCalendarObject($calendarId, $objectUri) {
        $result = $this->getMultipleCalendarObjects($calendarId, [ $objectUri ]);
        return array_shift($result);
    }

    public function hasCalendarObjectWithUid(string $calendarId, string $uid): bool {
        return $this->calendarObjectDAO->findByUid([$calendarId], $uid, ['_id' => 1]) !== null;
    }

    public function getSchedulingRecipient(string $calendarId, string $objectUri): ?string {
        $object = $this->calendarObjectDAO->findByUri([$calendarId], $objectUri, ['metadata.schedulingRecipientPrincipalUri' => 1]);
        return $object['metadata']['schedulingRecipientPrincipalUri'] ?? null;
    }

    public function setSchedulingRecipient(string $calendarId, string $objectUri, string $principalUri): void {
        $result = $this->calendarObjectDAO->updateCalendarObject($calendarId, $objectUri, [
            'metadata.schedulingRecipientPrincipalUri' => $principalUri
        ]);
        if ($result->getMatchedCount() !== 1) {
            throw new \RuntimeException('Cannot save scheduling recipient: calendar object not found');
        }
    }

    /**
     * @param bool $withId also return the _id, whose ObjectId orders the objects by creation
     */
    public function findByUid(string $uid, array $calendarIds, array $filters = [], bool $withId = false): array {
        return iterator_to_array(
            $this->calendarObjectDAO->findWithQuery(
                [
                    'uid' => $uid,
                    'calendarid' => ['$in' => $calendarIds],
                    'componenttype' => 'VEVENT'
                ] + $filters,
                [
                    '_id' => $withId ? 1 : 0,
                    'calendarid' => 1,
                    'uri' => 1
                ]
            ),
            false
        );
    }

    /**
     * Get multiple calendar objects by URIs
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param array $uris Array of object URIs
     * @return array Array of calendar objects
     */
    public function getMultipleCalendarObjects($calendarId, array $uris) {
        $calendarId = $calendarId[0];

        $result = [];
        foreach (array_chunk($uris, self::MULTIGET_BATCH_SIZE) as $batch) {
            foreach ($this->calendarObjectDAO->findByCalendarIdAndUris($calendarId, $batch, self::FULL_PROJECTION) as $row) {
                $result[] = $this->asDomainObject($row, true);
            }
        }

        return $result;
    }

    /**
     * Create a new calendar object
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param string $objectUri URI for the new object
     * @param string $calendarData iCalendar data
     * @param callable $addChangeCallback Callback to add change tracking
     * @return string ETag of the created object
     */
    public function createCalendarObject($calendarId, $objectUri, $calendarData, $addChangeCallback) {
        $calendarId = $calendarId[0];

        $document = $this->asDocument($calendarId, $objectUri, $calendarData);
        $this->calendarObjectDAO->createCalendarObject($document);
        $addChangeCallback($calendarId, $objectUri, 1);

        return '"' . $document['etag'] . '"';
    }

    /**
     * Update an existing calendar object
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param string $objectUri URI of the object to update
     * @param string $calendarData New iCalendar data
     * @param callable $addChangeCallback Callback to add change tracking
     * @return string ETag of the updated object
     */
    public function updateCalendarObject($calendarId, $objectUri, $calendarData, $addChangeCallback) {
        $calendarId = $calendarId[0];

        $document = $this->asDocument($calendarId, $objectUri, $calendarData);

        // For updates, we don't update calendarid and uri
        unset($document['calendarid'], $document['uri']);

        $this->calendarObjectDAO->updateCalendarObject($calendarId, $objectUri, $document);
        $addChangeCallback($calendarId, $objectUri, 2);

        return '"' . $document['etag'] . '"';
    }

    /**
     * Delete a calendar object
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param string $objectUri URI of the object to delete
     * @param callable $addChangeCallback Callback to add change tracking
     */
    public function deleteCalendarObject($calendarId, $objectUri, $addChangeCallback) {
        $calendarId = $calendarId[0];

        $this->calendarObjectDAO->deleteCalendarObject($calendarId, $objectUri);
        $addChangeCallback($calendarId, $objectUri, 3);
    }

    /**
     * Perform a calendar query returning URIs
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param array $filters CalDAV filters
     * @return array Array of URIs matching the filters
     */
    public function calendarQuery($calendarId, array $filters) {
        $result = [];
        foreach ($this->executeCalendarQuery($calendarId, $filters, false) as $item) {
            $result[] = $item['uri'];
        }
        return $result;
    }

    /**
     * Returns the private objects of a calendar (Utils::isPrivateClassification) with their data, whatever their content:
     * the callers evaluate a calendar-query on their sanitized form, which can match where the stored one
     * does not.
     *
     * @param array $calendarId [calendarId, instanceId]
     * @return \Generator Yields ['uri' => string, 'calendardata' => string]
     */
    public function getPrivateCalendarObjects($calendarId) {
        $query = [
            'calendarid' => $calendarId[0],
            // Utils::isPrivateClassification() as a query; null also excludes the objects without the field
            'classification' => ['$nin' => [null, ...Utils::PUBLIC_CLASSIFICATIONS]]
        ];

        foreach ($this->calendarObjectDAO->findWithQuery($query, ['uri' => 1, 'calendardata' => 1]) as $row) {
            yield ['uri' => $row['uri'], 'calendardata' => $row['calendardata']];
        }
    }

    /**
     * Optimized version of calendarQuery that returns full object data (uri, calendardata, etag)
     * instead of just URIs. This avoids the need for a subsequent getPropertiesForMultiplePaths call.
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param array $filters CalDAV filters
     * @param bool $callerExpandsTimeRange The caller expands each object over the
     *             time range of the filters, and drops one without occurrence in
     *             it (CalendarObjectHandler::normalizeCalendarObject): when the
     *             filters hold nothing but that VEVENT time range, an object with
     *             a master VEVENT is not matched here as well. One holding only
     *             overrides still is, as the caller does not check it.
     * @return array Array of objects with 'uri', 'calendardata', and 'etag' keys
     */
    public function calendarQueryWithAllData($calendarId, array $filters, $callerExpandsTimeRange = false) {
        return $this->executeCalendarQuery($calendarId, $filters, true, $callerExpandsTimeRange);
    }

    /**
     * Execute calendar query with optional full data return
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param array $filters CalDAV filters
     * @param bool $returnFullData If true, yields full data; if false, yields uri only
     * @return \Generator Yields calendar objects
     */
    private function executeCalendarQuery($calendarId, array $filters, $returnFullData, $callerExpandsTimeRange = false) {
        $calendarId = $calendarId[0];

        list($query, $projection, $requirePostFilter, $exactForSingleEvents, $timeRange) =
            $this->buildQueryFromFilters($calendarId, $filters, $returnFullData);

        // $exactForSingleEvents: the VEVENT time range is the only filter the post-filter checks
        $expandedByCaller = $callerExpandsTimeRange && $exactForSingleEvents
            && !empty($timeRange['start']) && !empty($timeRange['end']);

        foreach ($this->calendarObjectDAO->findWithQuery($query, $projection) as $row) {
            $rowRequiresPostFilter = $requirePostFilter && !($exactForSingleEvents && $this->isSingleEvent($row));
            $result = $this->processQueryResult($row, $filters, $rowRequiresPostFilter, $returnFullData, $expandedByCaller);

            if ($result !== null) {
                yield $result;
            }
        }
    }

    /**
     * Build MongoDB query and projection from CalDAV filters
     *
     * @param string $calendarId
     * @param array $filters
     * @param bool $returnFullData
     * @return array [query, projection, requirePostFilter, exactForSingleEvents, timeRange]
     */
    private function buildQueryFromFilters($calendarId, array $filters, $returnFullData) {
        $query = ['calendarid' => $calendarId];
        $requirePostFilter = true;

        // if no filters were specified, we don't need to filter after a query
        if (empty($filters['prop-filters']) && empty($filters['comp-filters'])) {
            $requirePostFilter = false;
        }

        list($componentType, $timeRange, $requirePostFilter, $onlyEventTimeRange) =
            $this->extractComponentFilters($filters, $requirePostFilter);

        // The validator compares the top-level name case-sensitively and rejects
        // anything that is not VCALENDAR: only the post-filter can reproduce that.
        $isVCalendarFilter = $this->isVCalendarFilter($filters);
        if (!$isVCalendarFilter) {
            $requirePostFilter = true;
        }

        // The Mongo range below is the exact RFC 4791 §9.9 overlap for the rows
        // holding a single non recurring event: only the others need the post-filter.
        $exactForSingleEvents = $isVCalendarFilter && $onlyEventTimeRange;

        if ($componentType) {
            $query['componenttype'] = $componentType;
        }

        // RFC 4791 §9.9: an event overlaps the range only when it ends strictly after its start
        if ($timeRange && $timeRange['start']) {
            $query['lastoccurence'] = ['$gt' => $timeRange['start']->getTimeStamp()];
        }
        if ($timeRange && $timeRange['end']) {
            $query['firstoccurence'] = ['$lt' => $timeRange['end']->getTimeStamp()];
        }

        $projection = $this->buildProjection($requirePostFilter, $returnFullData);

        return [$query, $projection, $requirePostFilter, $exactForSingleEvents, $timeRange];
    }

    /**
     * Objects stored before the recurring marker existed are treated as recurring.
     *
     * @param array|object $row Database row
     * @return bool true when the row is known to hold a single non recurring event
     */
    private function isSingleEvent($row) {
        return isset($row['recurring']) && $row['recurring'] === false;
    }

    /**
     * Extract component type and time range from filters
     *
     * @param array $filters
     * @param bool $requirePostFilter
     * @return array [componentType, timeRange, requirePostFilter, onlyEventTimeRange]
     *               onlyEventTimeRange: the VEVENT time-range is the only filter the post-filter checks
     */
    private function extractComponentFilters(array $filters, $requirePostFilter) {
        $componentType = null;
        $timeRange = null;
        $onlyEventTimeRange = false;

        // Figuring out if there's a component filter
        if (!empty($filters['comp-filters']) && is_array($filters['comp-filters']) && !$filters['comp-filters'][0]['is-not-defined']) {
            $compFilter = $filters['comp-filters'][0];
            // componenttype is stored upper-case, the validator matches component names case-insensitively
            $componentType = strtoupper($compFilter['name']);

            // Only the first comp-filter is pushed down: siblings must be checked by the post-filter
            $hasNoPropFilters = empty($filters['prop-filters']) && count($filters['comp-filters']) === 1;
            $hasNoOtherSubFilters = empty($compFilter['comp-filters']) && empty($compFilter['prop-filters']);

            // Checking if we need post-filters (no filters at all)
            if ($hasNoPropFilters && $hasNoOtherSubFilters && empty($compFilter['time-range'])) {
                $requirePostFilter = false;
            }

            // There was a time-range filter
            $hasTimeRange = $componentType == 'VEVENT' && is_array($compFilter['time-range']);
            if ($hasTimeRange) {
                $timeRange = $compFilter['time-range'];
                $onlyEventTimeRange = $hasNoPropFilters && $hasNoOtherSubFilters;

                $canOptimizeTimeRange = empty($timeRange['start']) || empty($timeRange['end']);

                // If start time OR the end time is not specified, we can do a 100% accurate query
                if ($hasNoPropFilters && $hasNoOtherSubFilters && $canOptimizeTimeRange) {
                    $requirePostFilter = false;
                }
            }
        }

        return [$componentType, $timeRange, $requirePostFilter, $onlyEventTimeRange];
    }

    /**
     * @param array $filters
     * @return bool true when the top-level comp-filter targets VCALENDAR, as the validator expects
     */
    private function isVCalendarFilter(array $filters) {
        return isset($filters['name']) && $filters['name'] === 'VCALENDAR';
    }

    /**
     * Build projection based on requirements
     *
     * @param bool $requirePostFilter
     * @param bool $returnFullData
     * @return array Projection array
     */
    private function buildProjection($requirePostFilter, $returnFullData) {
        if ($returnFullData) {
            return ['uri' => 1, 'calendardata' => 1, 'etag' => 1, 'classification' => 1, 'recurring' => 1];
        }

        if ($requirePostFilter) {
            return ['uri' => 1, 'calendardata' => 1, 'recurring' => 1];
        }

        return ['uri' => 1];
    }

    /**
     * Process a single query result row
     *
     * @param array $row Database row
     * @param array $filters CalDAV filters
     * @param bool $requirePostFilter Whether post-filtering is needed
     * @param bool $returnFullData Whether to return full data
     * @param bool $expandedByCaller The caller expands the object over the only filter, its VEVENT time range
     * @return array|null Processed result or null if filtered out
     */
    private function processQueryResult($row, $filters, $requirePostFilter, $returnFullData, $expandedByCaller = false) {
        $vObject = null;

        if ($requirePostFilter) {
            try {
                $vObject = VObject\Reader::read($row['calendardata']);
            } catch (VObject\ParseException $e) {
                // An object stored before a parser got stricter, such as one
                // nesting components deeper than vobject now reads: it must not
                // fail the whole query of its calendar. Log it and leave it out.
                error_log('CalendarObjectService: skipping unreadable calendar object ' . \ESN\Utils\Utils::quoted($row['uri']) . ': ' . \ESN\Utils\Utils::quoted($e->getMessage()));
                return null;
            }

            $matchedByExpansion = $expandedByCaller && \ESN\Utils\Utils::hasMasterEvent($vObject);
            if (!$matchedByExpansion && !$this->validateFilterForObjectWithVObject($vObject, $filters)) {
                $vObject->destroy();
                return null;
            }
        }

        if ($returnFullData) {
            return [
                'uri' => $row['uri'],
                'calendardata' => $row['calendardata'],
                'etag' => '"' . $row['etag'] . '"',
                'classification' => isset($row['classification']) ? $row['classification'] : null,
                'vObject' => $vObject
            ];
        }

        if ($vObject) {
            $vObject->destroy();
        }

        return ['uri' => $row['uri']];
    }

    /**
     * Optimized version of validateFilterForObject that accepts a pre-parsed VObject.
     * This avoids re-parsing the calendar data when the VObject is already available.
     *
     * @param VObject\Component\VCalendar $vObject
     * @param array $filters
     * @return bool
     */
    private function validateFilterForObjectWithVObject($vObject, array $filters) {
        $validator = new \ESN\CalDAV\CalendarQueryValidator();

        try {
            return $validator->validate($vObject, $filters);
        } catch (\Exception $e) {
            // Be lenient on read: a single malformed event (e.g. an invalid RRULE UNTIL value)
            // must not make the whole time-range REPORT fail with a 500. We log it and filter the
            // broken object out of the result instead of crashing.
            error_log('CalendarObjectService: skipping malformed calendar object during filtering: '
                . \ESN\Utils\Utils::quoted($e->getMessage()));

            return false;
        }
    }
}
