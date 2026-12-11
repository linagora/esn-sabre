<?php

namespace ESN\JSON;

use ESN\CalDAV\VObjectPropertyRegistry;
use ESN\DAV\VObjectCachePlugin;
use ESN\JSON\CalDAV\CalendarHandler;
use ESN\JSON\CalDAV\CalendarObjectHandler;
use ESN\JSON\CalDAV\SubscriptionHandler;
use ESN\JSON\CardDAV\AddressBookHandler;
use ESN\Utils\Utils;
use \Sabre\DAV\Exception\Forbidden;
use \Sabre\VObject,
    \Sabre\DAV;
use Sabre\VObject\ITip\Message;
use \ESN\Utils\TenantType;
use \ESN\Utils\AuthTenant;

#[\AllowDynamicProperties]
class Plugin extends \Sabre\CalDAV\Plugin {

    const FREE_BUSY_QUERY = 'free-busy-query';
    const ACCEPT_JSON_VALUES = [
        'application/calendar+json',
        'application/vcard+json',
        'application/json'
    ];

    protected $root;
    protected $server;
    protected $acceptHeader;
    protected $currentUser;

    // Handlers
    protected $calendarHandler;
    protected $calendarObjectHandler;
    protected $subscriptionHandler;
    protected $addressBookHandler;

    protected ?AuthTenant $authTenant = null;

    function __construct($root) {
        $this->root = $root;
    }

    function initialize(DAV\Server $server) {
        VObjectPropertyRegistry::register();

        $this->server = $server;
        $server->on('beforeMethod:*', [$this, 'beforeMethod'], 15); // 15 is after Auth and before ACL
        $server->on('beforeWriteContent', [$this, 'beforeWriteContent']);
        $server->on('beforeUnbind', [$this, 'beforeUnbind']);
        $server->on('method:REPORT', [$this, 'httpReport'], 80);
        $server->on('method:POST', [$this, 'calendarHomeEvents'], 75);
        $server->on('method:POST', [$this, 'post'], 80);
        $server->on('method:GET', [$this, 'get'], 80);
        $server->on('method:PROPPATCH', [$this, 'proppatch'], 80);
        $server->on('method:PROPFIND', [$this, 'findProperties'], 80);
        $server->on('method:ACL', [$this, 'changePublicRights'], 80);
        $server->on('afterMethod:REPORT', [$this, 'afterMethodReport']);
        $server->on('auth:success',
                    function(AuthTenant $authTenant) {
                        $this->authTenant = $authTenant;
                    });
    }

    protected function getCalendarHandler() {
        if (!$this->calendarHandler) {
            $this->calendarHandler = new CalendarHandler($this->server, $this->currentUser);
        }
        return $this->calendarHandler;
    }

    protected function getCalendarObjectHandler() {
        if (!$this->calendarObjectHandler) {
            $this->calendarObjectHandler = new CalendarObjectHandler($this->server, $this->currentUser);
        }
        return $this->calendarObjectHandler;
    }

    protected function getSubscriptionHandler() {
        if (!$this->subscriptionHandler) {
            $this->subscriptionHandler = new SubscriptionHandler($this->server, $this->currentUser);
        }
        return $this->subscriptionHandler;
    }

    protected function getAddressBookHandler() {
        if (!$this->addressBookHandler) {
            $this->addressBookHandler = new AddressBookHandler($this->server);
        }
        return $this->addressBookHandler;
    }

    function afterMethodReport($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $data = $response->getBodyAsString();

        if (isset($data) && $data !== "") {
            $contentTypes = $response->getHeaderAsArray('Content-Type');

            $isIcal = in_array('text/calendar', $contentTypes);
            $isXml = in_array('application/xml', $contentTypes);

            if ($isIcal || $isXml) {
                if ($isIcal) {
                    $result = \Sabre\VObject\Reader::read($data);

                    // Sanitize private events, tasks and journals for non-owners
                    if (Utils::privacyComponents($result)) {
                        $path = $request->getPath();
                        $parentNode = $this->getParentCalendarNode($path);
                        if ($parentNode) {
                            $result = Utils::hidePrivateEventInfoForUser($result, $parentNode, $this->currentUser);
                        }
                    }
                } else {
                    $result = $this->server->xml->parse($data);
                }

                $path = $request->getPath();
                $body = [
                    '_links' => [
                        'self' => [ 'href' =>  $this->server->getBaseUri().$path ]
                    ],
                    'data' => $result
                ];

                $json_encode = \ESN\Utils\Utils::jsonEncode($body);

                $response->removeHeader('Content-Type');
                $response->setHeader('Content-Type', 'application/json; charset=utf-8');

                $response->removeHeader('Content-Length');
                $response->setHeader('Content-Length', strlen($json_encode));

                $response->setBody($json_encode);
            }
        }

        return true;
    }

    /**
     * Get the parent calendar node from an event path.
     *
     * @param string $path The request path (can be calendar or event path)
     * @return \Sabre\CalDAV\ICalendarObjectContainer|null The calendar node or null
     */
    private function getParentCalendarNode($path) {
        try {
            $node = $this->server->tree->getNodeForPath($path);

            // If path is a calendar object, get its parent calendar
            if ($node instanceof \Sabre\CalDAV\ICalendarObject) {
                $pathParts = explode('/', trim($path, '/'));
                array_pop($pathParts);
                $parentPath = implode('/', $pathParts);
                return $this->server->tree->getNodeForPath($parentPath);
            }

            // If path is already a calendar, return it
            if ($node instanceof \Sabre\CalDAV\ICalendarObjectContainer) {
                return $node;
            }
        } catch (\Sabre\DAV\Exception\NotFound $e) {
            // Node not found
        }

        return null;
    }

    function beforeMethod($request, $response) {
        BasePlugin::removeJsonExtension($request);

        $this->acceptHeader = explode(', ', $request->getHeader('Accept') ?? '');
        $newUser = $this->server->getPlugin('auth')->getCurrentPrincipal();

        // Invalidate cached handlers if user has changed
        if ($this->currentUser !== $newUser) {
            $this->calendarHandler = null;
            $this->calendarObjectHandler = null;
            $this->subscriptionHandler = null;
            $this->addressBookHandler = null;
        }

        $this->currentUser = $newUser;

        // POST /events queries sources; keep GET/REPORT's legacy default-calendar alias.
        if ($request->getMethod() === 'POST'
            && preg_match('#^calendars/[^/]+/events$#', $request->getPath())) {
            return true;
        }

        $calendarHandler = $this->getCalendarHandler();
        if ($calendarHandler->isOldDefaultCalendarUriNotFound($request->getPath())) {
            $defaultCalendarUri = $calendarHandler->getDefaultCalendarUri($request->getPath());
            $request->setUrl($calendarHandler->replaceOldDefaultCalendarUri($request->getUrl(), $defaultCalendarUri));
        }

        return true;
    }

    function beforeUnbind($path) {
        $node = $this->server->tree->getNodeForPath($path);

        if ($node instanceof \Sabre\DAV\IFile) {
            return $this->checkModificationsRights($path, $node);
        }

        if ($node instanceof \Sabre\CalDAV\CalendarHome) {
            return $this->checkCalendarHomeDeletion();
        }

        if ($node instanceof \Sabre\CalDAV\Calendar && $this->isMainCalendarOfHome($path, $node)) {
            throw new DAV\Exception\Forbidden('Forbidden: You can not delete your main calendar');
        }
    }

    /**
     * Deleting a calendar home deletes all its calendars, the main one included,
     * which its owner is not allowed to delete. Cleaning a home is thus an
     * administrative operation, reserved to technical users. A home is never a
     * valid COPY / MOVE destination either: Sabre would delete it before even
     * resolving the source.
     */
    private function checkCalendarHomeDeletion() {
        if ($this->server->httpRequest->getMethod() !== 'DELETE') {
            throw new Forbidden('Forbidden: A calendar home can not be overwritten');
        }

        if ($this->authTenant?->tenantType !== TenantType::Technical) {
            throw new Forbidden('Forbidden: Only technical users can delete a calendar home');
        }

        return true;
    }

    // The main calendar is the one of the home owner, not of the actor: the
    // technical user or a delegate may delete calendars of another home.
    private function isMainCalendarOfHome($path, \Sabre\CalDAV\Calendar $node) {
        list($homePath) = \Sabre\Uri\split($path);
        list(, $homeId) = \Sabre\Uri\split($homePath);

        return $node->getName() === \ESN\CalDAV\Backend\Esn::EVENTS_URI || $node->getName() === $homeId;
    }

    function beforeWriteContent($path, \Sabre\DAV\IFile $node, &$data, &$modified) {
        return $this->checkModificationsRights($path, $node);
    }

    function checkModificationsRights($path, \Sabre\DAV\IFile $node) {
        if ($node instanceof \Sabre\CalDAV\ICalendarObject) {
            // Shared instance: the privacy check only reads the components.
            $vcalendar = VObjectCachePlugin::cacheFor($this->server)->read($node->get());
            // Ownership is read on the calendar: the objects of a delegated calendar
            // carry the principal of the delegate, not the one of the owner.
            list($calendarPath) = \Sabre\Uri\split($path);
            $calendar = $this->server->tree->getNodeForPath($calendarPath);
            // Any component: a private override of a public series, or a private task, is private too.
            if (Utils::hasHiddenPrivateComponent($vcalendar, $calendar, $this->currentUser)) {
                throw new DAV\Exception\Forbidden('You can not modify private events you do not own');
            }
        }
        return true;
    }

    function httpReport($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $jsonData = json_decode($request->getBodyAsString());

        if (isset($jsonData->type) && $jsonData->type === self::FREE_BUSY_QUERY) {
            if (\ESN\JSON\CalDAV\TimeRange::fromJson($jsonData) === null) {
                throw new DAV\Exception\BadRequest('Missing or invalid time range in JSON body');
            }

            $writer = new \Sabre\Xml\Writer();
            $writer->openMemory();
            $writer->startDocument('1.0', 'UTF-8');
            $writer->startElement('{' . Plugin::NS_CALDAV . '}' . self::FREE_BUSY_QUERY);
            $writer->startElement('{' . Plugin::NS_CALDAV . '}time-range');
            $writer->writeAttributes(['start' => $jsonData->match->start, 'end' => $jsonData->match->end]);
            $writer->endElement();
            $writer->endElement();

            $request->setBody($writer->outputMemory());

            return true;
        }

        $code = null;
        $body = null;
        $path = $request->getPath();
        $node = $this->server->tree->getNodeForPath($path);

        // Handle sync-token based requests
        if (isset($jsonData->{'sync-token'})) {
            $this->assertCanReadReportPath($path);
            list($code, $body) = $this->handleSyncTokenReport($path, $node, $jsonData);
        } else if ($node instanceof \Sabre\CalDAV\CalendarHome) {
            $this->assertCanReadReportPath($path);
            list($code, $body) = $this->getCalendarObjectHandler()->getCalendarObjectByUID($path, $node, $jsonData);
        } else if ($node instanceof \Sabre\CalDAV\Subscriptions\Subscription) {
            // Check Subscription before ICalendarObjectContainer since Subscription now implements it
            $this->assertCanReadReportPath($path);
            list($code, $body) = $this->getSubscriptionHandler()->getCalendarObjectsForSubscription($node, $jsonData);
        } else if ($node instanceof \Sabre\CalDAV\ICalendarObjectContainer) {
            $this->assertCanReadReportPath($path);
            list($code, $body) = $this->getCalendarObjectHandler()->getCalendarObjects($path, $node, $jsonData);
        } else if ($node instanceof \ESN\CalDAV\CalendarRoot) {
            $this->assertCanReadReportEventPaths($jsonData);
            list($code, $body) = $this->getCalendarObjectHandler()->getMultipleCalendarObjectsFromPaths($path, $jsonData);
        } else if ($node instanceof \Sabre\CalDAV\ICalendarObject) {
            $this->assertCanReadReportPath($path);
            list($code, $body) = $this->handleCalendarObjectReport($path, $node, $jsonData);
        } else {
            $code = 200;
            $body = [];
        }

        return $this->send($code, $body);
    }

    private function assertCanReadReportPath($path) {
        $aclPlugin = $this->server->getPlugin('acl');
        if ($aclPlugin) {
            // JSON REPORT bypasses Sabre's XML REPORT pipeline, so enforce ACL here.
            $aclPlugin->checkPrivileges($path, '{DAV:}read', \Sabre\DAVACL\Plugin::R_PARENT);
        }
    }

    private function assertCanReadReportEventPaths($jsonData) {
        if (!isset($jsonData->eventPaths)) {
            return;
        }

        foreach ($jsonData->eventPaths as $eventPath) {
            list($calendarPath) = Utils::splitEventPath($eventPath);
            if ($calendarPath) {
                $this->assertCanReadReportPath($calendarPath);
            }
        }
    }

    private function handleSyncTokenReport($path, $node, $jsonData) {
        if ($node instanceof \Sabre\CardDAV\IAddressBook) {
            return $this->getAddressBookHandler()->getCardsBySyncToken($path, $node, $jsonData);
        }
        if ($node instanceof \Sabre\CalDAV\ICalendarObjectContainer) {
            return $this->getCalendarObjectHandler()->getCalendarObjectsBySyncToken($path, $node, $jsonData);
        }
        throw new DAV\Exception\BadRequest('sync-token is only supported on calendars and address books');
    }

    private function handleCalendarObjectReport($path, $node, $jsonData) {
        if (isset($jsonData->match) && isset($jsonData->match->start) && isset($jsonData->match->end)) {
            return $this->getCalendarObjectHandler()->expandEvent($path, $node, $jsonData);
        }
        return [400, null];
    }

    private function isValidCalendarEventFilter($filters) {
        if (!is_object($filters)) {
            return false;
        }
        if (array_keys(get_object_vars($filters)) !== ['uid']) {
            return false;
        }
        return is_string($filters->uid) && trim($filters->uid) !== '';
    }

    private function parseCalendarSourceSelectors(array $query): array {
        $sources = [];
        foreach ([
            'ownCalendar',
            'teamCalendars',
            'publicSubscriptions',
            'sharedCalendars',
            'resourceCalendars'
        ] as $selector) {
            if (isset($query[$selector]) && !in_array($query[$selector], ['true', 'false'], true)) {
                throw new DAV\Exception\BadRequest('Source selectors must be true or false');
            }
            $sources[$selector] = ($query[$selector] ?? 'false') === 'true';
        }

        return $sources;
    }

    function calendarHomeEvents($request, $response) {
        if (!preg_match('#^calendars/[^/]+/events$#', $request->getPath())) {
            return true;
        }

        $contentType = strtolower(trim(
            explode(';', $request->getHeader('Content-Type') ?? '')[0]
        ));
        if ($contentType !== 'application/json') {
            throw new DAV\Exception\UnsupportedMediaType('Expected application/json');
        }

        $filters = json_decode($request->getBodyAsString());
        if (!$this->isValidCalendarEventFilter($filters)) {
            throw new DAV\Exception\BadRequest('Expected a non-empty uid filter');
        }

        $sources = $this->parseCalendarSourceSelectors($request->getQueryParameters());

        $homePath = substr($request->getPath(), 0, -strlen('/events'));
        $home = $this->server->tree->getNodeForPath($homePath);
        if (!$home instanceof \ESN\CalDAV\CalendarHome) {
            throw new DAV\Exception\NotFound('Calendar home not found');
        }

        $this->assertCanReadReportPath($homePath);
        $calendars = $this->getCalendarHandler()->listAllCalendarsWithReadRight(
            $homePath,
            $home,
            false,
            [
                'includePersonal' => true,
                'includeShared' => true,
                'includeSharedPublicSubscription' => true,
                'sharedDelegationStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED
            ],
            false
        );

        list($code, $body) = $this->getCalendarObjectHandler()->queryCalendarSources(
            $homePath,
            $home,
            $calendars,
            $sources,
            $filters
        );

        return $this->send($code, $body);
    }

    function post($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $path = $request->getPath();
        $code = null;
        $body = null;

        $node = $this->server->tree->getNodeForPath($path);

        // Only handle calendar nodes, let other plugins handle other nodes (like addressbooks)
        if ($node instanceof \Sabre\CalDAV\ICalendarObjectContainer) {
            $jsonData = $this->decodeJsonObjectBody($request);
            list($code, $body) = $this->handleJsonRequest($path, $node, $jsonData);
        } else if ($node instanceof \Sabre\CalDAV\CalendarHome) {
            $jsonData = $this->decodeJsonObjectBody($request);
            list($code, $body) = $this->handleCalendarHomePost($path, $jsonData);
        } else {
            // Not a calendar node - let other plugins handle it
            return true;
        }

        return $this->send($code, $body);
    }

    private function handleCalendarHomePost($path, $jsonData) {
        if ($this->getSubscriptionHandler()->isBodyForSubscription($jsonData)) {
            return $this->getSubscriptionHandler()->createSubscription($path, $jsonData);
        }
        return $this->getCalendarHandler()->createCalendar($path, $jsonData);
    }

    function get($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $path = $request->getPath();
        $node = $this->server->tree->getNodeForPath($path);
        $queryParams = $request->getQueryParameters();

        $code = null;
        $body = null;

        if ($node instanceof \ESN\CalDAV\CalendarRoot) {
            list($code, $body) = $this->getCalendarRoot($node);
        } else if ($node instanceof \Sabre\CalDAV\CalendarHome) {
            list($code, $body) = $this->getCalendarHome($path, $node, $queryParams);
        } else if ($node instanceof \Sabre\CalDAV\Calendar) {
            list($code, $body) = $this->getCalendar($path, $node, $queryParams);
        } else if ($node instanceof \Sabre\CalDAV\Subscriptions\Subscription) {
            list($code, $body) = $this->getSubscription($path, $node, $queryParams);
        }

        return $this->send($code, $body);
    }

    private function getCalendarRoot($node) {
        if ($this->authTenant?->tenantType !== TenantType::Technical)
                throw new Forbidden('Only technical users');

        $calendarHomes = $node->getChildren();
        $items = [];
        foreach ($calendarHomes as $home) {
            $items[$home->getName()] = $this->getCalendarHandler()->listAllPersonalCalendars($home);
        }

        return [200, $items];
    }

    private function getCalendarHome($path, $node, $queryParams) {
        $withFreeBusy = $this->getBooleanParameter($queryParams, 'withFreeBusy');
        $withRights = $this->getBooleanParameter($queryParams, 'withRights');
        $sharedPublic = $this->getBooleanParameter($queryParams, 'sharedPublic');
        $calendarFilterParameters = $this->getCalendarFilterParameters($queryParams);

        return $this->getCalendarHandler()->listCalendars($path, $node, $withRights, $calendarFilterParameters, $sharedPublic, $withFreeBusy);
    }

    private function getCalendar($path, $node, $queryParams) {
        $withRights = $this->getBooleanParameter($queryParams, 'withRights');
        return $this->getCalendarHandler()->getCalendarInformation($path, $node, $withRights);
    }

    private function getSubscription($path, $node, $queryParams) {
        $withRights = $this->getBooleanParameter($queryParams, 'withRights');
        return $this->getCalendarHandler()->getSubscriptionInformation($path, $node, $withRights);
    }

    private function getCalendarFilterParameters($queryParams) {

        $filter = isset($queryParams['personal']) || isset($queryParams['sharedPublicSubscription']) || isset($queryParams['sharedDelegationStatus']);

        $includePersonal = isset($queryParams['personal']) ? $queryParams['personal'] === 'true' : !$filter;
        $includeSharedPublicSubscription = isset($queryParams['sharedPublicSubscription']) ? $queryParams['sharedPublicSubscription'] === 'true' : !$filter;
        $includeShared = isset($queryParams['sharedDelegationStatus']);
        $sharedDelegationStatus = $includeShared ? $this->parseSharedDelegationStatus($queryParams['sharedDelegationStatus']) : null;

        return compact('includePersonal', 'includeSharedPublicSubscription', 'includeShared', 'sharedDelegationStatus');
    }

    private function parseSharedDelegationStatus($value) {
        $statuses = [
            'accepted' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            'noresponse' => \Sabre\DAV\Sharing\Plugin::INVITE_NORESPONSE,
        ];

        if (!is_string($value) || !isset($statuses[$value])) {
            throw new DAV\Exception\BadRequest('Unknown sharedDelegationStatus');
        }

        return $statuses[$value];
    }

    function proppatch($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $path = $request->getPath();
        $node = $this->server->tree->getNodeForPath($path);
        $code = null;
        $body = null;

        if ($node instanceof \Sabre\CalDAV\Calendar) {
            $jsonData = $this->decodeJsonObjectBody($request);
            list($code, $body) = $this->handleCalendarProppatch($path, $jsonData);
        } else if ($node instanceof \Sabre\CalDAV\Subscriptions\Subscription) {
            $jsonData = $this->decodeJsonObjectBody($request);
            list($code, $body) = $this->handleSubscriptionProppatch($path, $jsonData);
        }

        return $this->send($code, $body);
    }

    private function handleCalendarProppatch($path, $jsonData) {
        return $this->getCalendarHandler()->changeCalendarProperties($path, $jsonData);
    }

    private function handleSubscriptionProppatch($path, $jsonData) {
        return $this->getSubscriptionHandler()->changeSubscriptionProperties($path, $jsonData);
    }

    function findProperties($request) {
        if (!$this->acceptJson()) {
            return true;
        }

        $path = $request->getPath();
        $code = null;
        $body = null;
        $node = $this->server->tree->getNodeForPath($path);

        if ($node instanceof \Sabre\CalDAV\SharedCalendar) {
            $props = $this->requestedProperties($this->decodeJsonObjectBody($request));
            $result = array();
            if (in_array('cs:invite', $props, true)) {
                $result['invite'] = $node->getInvites();
            }
            if (in_array('acl', $props, true)) {
                $result['acl'] = $node instanceof \ESN\CalDAV\SharedCalendar ? $node->getReportedACL() : $node->getACL();
            }

            $this->send(200, $result);
            return false;
        }

        return true;
    }

    private function decodeJsonObjectBody($request) {
        $jsonData = json_decode($request->getBodyAsString());

        if (!is_object($jsonData)) {
            throw new DAV\Exception\BadRequest('JSON body must be an object');
        }

        return $jsonData;
    }

    private function requestedProperties($jsonData): array {
        $props = $jsonData->prop ?? null;

        if (!is_array($props) || !empty(array_filter($props, fn($prop) => !is_string($prop)))) {
            throw new DAV\Exception\BadRequest('prop must be an array of strings');
        }

        return $props;
    }

    function handleJsonRequest($path, $node, $jsonData) {
        $calendarHandler = $this->getCalendarHandler();

        if (isset($jsonData->{'invite-reply'})) {
            // The invitation belongs to this home, including shares that only grant free/busy access.
            list($homePath) = \Sabre\Uri\split($path);
            $this->server->getPlugin('acl')->checkPrivileges($homePath, '{DAV:}write-properties');
            return $calendarHandler->updateInviteStatus($node, $jsonData);
        } else if (isset($jsonData->share)) {
            return $calendarHandler->updateSharees($path, $jsonData);
        }

        return [400, null];
    }

    function changePublicRights($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        // Try calendar handler
        $result = $this->getCalendarHandler()->changePublicRights($request);

        if ($result !== null) {
            $this->send($result[0], $result[1]);
            return false;
        }

        return true;
    }

    function acceptJson() {
        return count(array_intersect(self::ACCEPT_JSON_VALUES, $this->acceptHeader)) > 0;
    }

    function send($code, $body, $setContentType = true) {
        if (!isset($code)) {
            return true;
        }

        if ($body) {
            if ($setContentType) {
                $this->server->httpResponse->setHeader('Content-Type','application/json; charset=utf-8');
            }
            $this->server->httpResponse->setBody(\ESN\Utils\Utils::jsonEncode($body));
        }
        $this->server->httpResponse->setStatus($code);
        return false;
    }

    private function propertyOrDefault($jsonData) {
        return function($key, $default = null) use ($jsonData) {
            return isset($jsonData->{$key}) ? $jsonData->{$key} : $default;
        };
    }

    private function getBooleanParameter($queryParams, $str) {
        return isset($queryParams[$str]) && $queryParams[$str] === 'true';
    }
}
