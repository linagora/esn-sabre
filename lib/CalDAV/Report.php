<?php
namespace ESN\CalDAV;

use DateTimeZone;
use Sabre\CalDAV\ICalendarObject;
use Sabre\CalDAV\ICalendarObjectContainer;
use Sabre\DAV\Server;
use Sabre\VObject\Reader;

/**
 * Holds the ESN specific calendar-query and calendar-multiget REPORT overrides
 * so that they are isolated from the rest of the MongoDB CalDAV Plugin. The
 * Plugin simply delegates its report handling to this class.
 */
class Report {
    const NS_CALDAV = \Sabre\CalDAV\Plugin::NS_CALDAV;

    private $server;

    function __construct(Server $server) {
        $this->server = $server;
    }

    /**
     * This function handles the calendar-query REPORT.
     *
     * The stock Sabre implementation fetches the matching URIs with a single
     * query but then reloads every object one at a time through
     * getPropertiesForPath(). On a calendar holding tens of thousands of events
     * that N+1 turns a filter-less REPORT (the one issued by the reindex task,
     * see linagora/esn-sabre#403) into as many Mongo round-trips as there are
     * objects, which blows past every reasonable timeout.
     *
     * We override the Depth: 1 calendar-collection case to fetch the calendar
     * data of all matching objects in a single batch, exactly like
     * ICSExportPlugin does for export. A calendar object queried directly
     * (Depth: 0) is matched here too, as the stock implementation does but with
     * {@see CalendarQueryValidator}. Every other shape is rare and delegated to
     * $fallback, which runs the stock implementation.
     *
     * @param \Sabre\CalDAV\Xml\Request\CalendarQueryReport $report
     * @param callable $fallback Runs the stock Sabre implementation.
     * @return void
     */
    function calendarQueryReport($report, callable $fallback) {
        $path = $this->server->getRequestUri();
        $node = $this->server->tree->getNodeForPath($path);
        $depth = $this->server->getHTTPDepth(0);

        if ($node instanceof ICalendarObject && $depth == 0) {
            $this->sendMultiStatus($this->buildCalendarObjectResult($report, $path));

            return;
        }

        if (!($node instanceof ICalendarObjectContainer) || ($depth != 1 && !$this->isMicrosoftDepthZero($depth))) {
            $fallback();

            return;
        }

        $this->sendMultiStatus($this->buildCalendarQueryReportResult($report, $path, $node));
    }

    /**
     * This function handles the calendar-multiget REPORT, as the stock Sabre
     * implementation does, but renders the calendar-data as calendar-query
     * does: an object that cannot be expanded (too many occurrences, a
     * recurrence vobject refuses) no longer fails the whole multistatus with
     * a 500. Its response is kept, with its calendar-data in a 422 propstat:
     * leaving the href out would read as a deleted object.
     *
     * @param \Sabre\CalDAV\Xml\Request\CalendarMultiGetReport $report
     * @return void
     */
    function calendarMultiGetReport($report) {
        $calendarDataProp = '{' . self::NS_CALDAV . '}calendar-data';
        $needsJson = $report->contentType === 'application/calendar+json';
        $paths = array_map([$this->server, 'calculateUri'], $report->hrefs);

        $timeZones = [];
        $result = [];
        foreach ($this->server->getPropertiesForMultiplePaths($paths, $report->properties) as $uri => $properties) {
            $calendarTimeZone = null;
            // As the stock report: the calendar's time zone is only read for an
            // object whose calendar-data is expanded.
            if ($report->expand && isset($properties[200][$calendarDataProp])) {
                list($calendarPath) = \Sabre\Uri\split($uri);
                $calendarTimeZone = $timeZones[$calendarPath] ??= $this->resolveCalendarTimeZone($calendarPath);
            }

            try {
                $result[] = $this->renderBatchedProperties($properties, $report, $needsJson, $calendarTimeZone);
            } catch (RecurrenceExpansionLimitExceeded | InvalidStoredRecurrence $e) {
                error_log('Report: calendar object that cannot be expanded in a multiget: ' . \ESN\Utils\Utils::quoted($e->getMessage()));
                unset($properties[200][$calendarDataProp]);
                $properties[$e->getHTTPCode()][$calendarDataProp] = null;
                $result[] = $properties;
            } catch (\Sabre\VObject\ParseException $e) {
                // Nor one stored before a parser got stricter.
                error_log('Report: unreadable calendar object ' . \ESN\Utils\Utils::quoted($uri) . ' in a multiget: ' . \ESN\Utils\Utils::quoted($e->getMessage()));
                unset($properties[200][$calendarDataProp]);
                $properties[422][$calendarDataProp] = null;
                $result[] = $properties;
            }
        }

        $this->sendMultiStatus($result);
    }

    /**
     * Microsoft clients send Depth: 0 when they mean Depth: 1, which the stock implementation accepts:
     * served here too, so that it goes through the same matching.
     *
     * @param int $depth
     * @return bool
     */
    private function isMicrosoftDepthZero($depth) {
        return $depth == 0
            && strpos((string) $this->server->httpRequest->getHeader('User-Agent'), 'MSFT-') === 0;
    }

    /**
     * The multistatus response entries of a calendar-query REPORT on a calendar
     * object (Depth: 0): the object itself when it matches the filters, as the
     * stock implementation does, but matched with {@see CalendarQueryValidator}
     * (linagora/sabre-vobject#170). The calendar-data property it is matched on
     * is the one PrivateEventPlugin already sanitizes.
     *
     * @param \Sabre\CalDAV\Xml\Request\CalendarQueryReport $report
     * @param string $path
     * @return array
     */
    private function buildCalendarObjectResult($report, $path) {
        $calendarDataProp = '{' . self::NS_CALDAV . '}calendar-data';

        $requestedProperties = $report->properties;
        $requestedCalendarData = in_array($calendarDataProp, $requestedProperties);
        if (!$requestedCalendarData) {
            // Always retrieved, as it is needed for filtering.
            $requestedProperties[] = $calendarDataProp;
        }

        $properties = current($this->server->getPropertiesForPath($path, $requestedProperties, 0));
        if (!isset($properties[200][$calendarDataProp])) {
            return [];
        }

        $vObject = Reader::read($properties[200][$calendarDataProp]);
        try {
            $matches = (new CalendarQueryValidator())->validate($vObject, $report->filters);
        } finally {
            $vObject->destroy();
        }

        if (!$matches) {
            return [];
        }

        if (!$requestedCalendarData) {
            unset($properties[200][$calendarDataProp]);

            return [$properties];
        }

        $needsJson = $report->contentType === 'application/calendar+json';
        $calendarTimeZone = $report->expand ? $this->resolveCalendarTimeZone($path) : null;

        return [$this->renderBatchedProperties($properties, $report, $needsJson, $calendarTimeZone)];
    }

    /**
     * Builds the multistatus response entries for a Depth: 1 calendar-query
     * REPORT on a calendar collection.
     *
     * The filter-less case is served straight from a single query (see
     * {@see SingleQueryReport}); every other shape resolves the matching URIs
     * and fetches their properties in one batch through
     * getPropertiesForMultiplePaths(), turning the stock per-object N+1 into a
     * single additional query.
     *
     * @param \Sabre\CalDAV\Xml\Request\CalendarQueryReport $report
     * @param string $path
     * @param ICalendarObjectContainer $node
     * @return array
     */
    protected function buildCalendarQueryReportResult($report, $path, ICalendarObjectContainer $node) {
        $singleQueryResult = (new SingleQueryReport($this->server))->tryBuild($report, $path, $node);
        if ($singleQueryResult !== null) {
            return $singleQueryResult;
        }

        return $this->buildBatchedResult($report, $path, $node);
    }

    /**
     * Standard path: resolve the matching URIs then fetch their properties in a
     * single batch, rendering calendar-data (json/expand) as needed.
     *
     * @param \Sabre\CalDAV\Xml\Request\CalendarQueryReport $report
     * @param string $path
     * @param ICalendarObjectContainer $node
     * @return array
     */
    private function buildBatchedResult($report, $path, ICalendarObjectContainer $node) {
        $needsJson = $report->contentType === 'application/calendar+json';
        $calendarTimeZone = $report->expand ? $this->resolveCalendarTimeZone($path) : null;

        $paths = array_map(function ($nodePath) use ($path) {
            return $path . '/' . $nodePath;
        }, $this->calendarQuery($node, $report->filters));

        $result = [];
        foreach ($this->server->getPropertiesForMultiplePaths($paths, $report->properties) as $properties) {
            try {
                $result[] = $this->renderBatchedProperties($properties, $report, $needsJson, $calendarTimeZone);
            } catch (RecurrenceExpansionLimitExceeded | InvalidStoredRecurrence $e) {
                // As the JSON API does: one object that cannot be expanded must
                // not make the whole calendar fail. Log it and leave it out.
                error_log('Report: skipping calendar object that cannot be expanded: ' . \ESN\Utils\Utils::quoted($e->getMessage()));
            } catch (\Sabre\VObject\ParseException $e) {
                // Nor one stored before a parser got stricter.
                error_log('Report: skipping unreadable calendar object ' . \ESN\Utils\Utils::quoted($properties['href']) . ': ' . \ESN\Utils\Utils::quoted($e->getMessage()));
            }
        }

        return $result;
    }

    /**
     * The URIs of the objects matching the filters, as the current user reads them: PRIVATE /
     * CONFIDENTIAL objects are matched on their sanitized form when the calendar hides them, so
     * that the result does not depend on their hidden fields.
     *
     * @param ICalendarObjectContainer $node
     * @param array $filters
     * @return string[]
     */
    private function calendarQuery(ICalendarObjectContainer $node, array $filters) {
        $matchedUris = $node->calendarQuery($filters);

        $privateEventQuery = PrivateEventCalendarQuery::forCalendar($node, $this->getCurrentUserPrincipal());
        if ($privateEventQuery === null) {
            return $matchedUris;
        }

        return $privateEventQuery->filterUris($matchedUris, $filters);
    }

    private function getCurrentUserPrincipal() {
        $authPlugin = $this->server->getPlugin('auth');

        return $authPlugin ? $authPlugin->getCurrentPrincipal() : null;
    }

    /**
     * Renders the calendar-data of a single getPropertiesForMultiplePaths entry
     * when the client asked for json output or an expand; otherwise the entry is
     * returned untouched.
     *
     * @param array $properties
     * @param \Sabre\CalDAV\Xml\Request\CalendarQueryReport $report
     * @param bool $needsJson
     * @param DateTimeZone|null $calendarTimeZone
     * @return array
     */
    private function renderBatchedProperties($properties, $report, $needsJson, $calendarTimeZone) {
        $calendarDataProp = '{' . self::NS_CALDAV . '}calendar-data';

        if (!$needsJson && !$report->expand) {
            return $properties;
        }
        if (!isset($properties[200][$calendarDataProp])) {
            return $properties;
        }

        $vObject = Reader::read($properties[200][$calendarDataProp]);

        if ($report->expand) {
            $vObject = $this->expand($vObject, $report->expand, $calendarTimeZone);
        }

        $properties[200][$calendarDataProp] = $needsJson
            ? \ESN\Utils\Utils::jsonEncode($vObject->jsonSerialize())
            : $vObject->serialize();

        // Destroy circular references so PHP will garbage collect the object.
        $vObject->destroy();

        return $properties;
    }

    /**
     * @throws RecurrenceExpansionLimitExceeded (422) if the series generates too many
     *         occurrences before the requested range
     * @throws InvalidStoredRecurrence (422) if vobject refuses the stored recurrence
     */
    private function expand($vObject, array $range, $calendarTimeZone) {
        try {
            $expanded = $vObject->expand($range['start'], $range['end'], $calendarTimeZone);
            // The parsed object is only read by the expansion: free its cyclic tree now.
            $vObject->destroy();

            return $expanded;
        } catch (\Sabre\VObject\Recur\MaxInstancesExceededException $e) {
            $vObject->destroy();
            throw new RecurrenceExpansionLimitExceeded($e);
        } catch (\Sabre\VObject\InvalidDataException $e) {
            $vObject->destroy();
            throw new InvalidStoredRecurrence($e);
        }
    }

    /**
     * Figures out the calendar's timezone, needed when expanding recurrences.
     *
     * @param string $path
     * @return DateTimeZone
     */
    private function resolveCalendarTimeZone($path) {
        $tzProp = '{' . self::NS_CALDAV . '}calendar-timezone';
        $tzResult = $this->server->getProperties($path, [$tzProp]);

        if (!isset($tzResult[$tzProp])) {
            return new DateTimeZone('UTC');
        }

        $vtimezoneObj = Reader::read($tzResult[$tzProp]);
        $calendarTimeZone = $vtimezoneObj->VTIMEZONE->getTimeZone();
        $vtimezoneObj->destroy();

        return $calendarTimeZone;
    }

    private function sendMultiStatus($result) {
        $prefer = $this->server->getHTTPPrefer();

        $this->server->httpResponse->setStatus(207);
        $this->server->httpResponse->setHeader('Content-Type', 'application/xml; charset=utf-8');
        $this->server->httpResponse->setHeader('Vary', 'Brief,Prefer');
        $this->server->httpResponse->setBody($this->server->generateMultiStatus($result, $prefer['return'] === 'minimal'));
    }
}
