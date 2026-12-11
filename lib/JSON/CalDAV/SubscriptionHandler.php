<?php

namespace ESN\JSON\CalDAV;

use ESN\CalDAV\Subscriptions\Subscription;
use ESN\CalDAV\Subscriptions\SubscriptionSource;
use ESN\DAV\SubscriptionSource as SubscriptionSourceHref;
use \Sabre\DAV;
use \Sabre\DAV\Exception\BadRequest;

/**
 * Subscription Handler
 *
 * Handles calendar subscription operations including:
 * - Subscription creation
 * - Subscription property management
 * - Subscription information retrieval
 * - Subscription calendar object queries
 */
class SubscriptionHandler {
    use ValidatesResourceIds;
    use ValidatesPropertyTypes;

    private const WRITABLE_JSON_PROPERTIES = ['dav:name', 'apple:color', 'apple:order'];

    protected $server;
    protected $currentUser;

    public function __construct($server, $currentUser) {
        $this->server = $server;
        $this->currentUser = $currentUser;
    }

    public function createSubscription($homePath, $jsonData) {
        $issetdef = $this->propertyOrDefault($jsonData);

        $this->assertValidResourceId($jsonData->id ?? null);
        $this->assertWellTypedProperties($jsonData, self::WRITABLE_JSON_PROPERTIES);

        // Validate calendarserver:source exists and has a valid href
        $source = $issetdef('calendarserver:source');
        if (!$source || !is_object($source) || !isset($source->href) || !is_string($source->href) || $source->href === '') {
            throw new BadRequest('calendarserver:source must be an object containing a non-empty href string');
        }

        $sourcePath = SubscriptionSourceHref::pathOf($this->server, $source->href);

        if (substr($sourcePath, -5) == '.json') {
            $sourcePath = substr($sourcePath, 0, -5);
        }

        if (!preg_match('|^calendars/[^/]+/[^/]+$|', $sourcePath)) {
            throw new BadRequest('A subscription source must be a calendar');
        }

        // Check if source calendar exists
        if (!$this->server->tree->nodeExists($sourcePath)) {
            return [404, null];
        }

        $sourceNode = $this->server->tree->getNodeForPath($sourcePath);
        if (!$sourceNode instanceof \Sabre\CalDAV\Calendar) {
            throw new BadRequest('A subscription source must be a calendar');
        }

        // A shared instance belongs to its sharee: subscribe to the owner's instance instead
        if (method_exists($sourceNode, 'isSharedInstance') && $sourceNode->isSharedInstance()) {
            throw new BadRequest('A subscription source must not be a shared instance of a calendar');
        }

        // Check if user has read access to the source calendar
        // This will reject subscriptions to private calendars if the user doesn't have explicit access
        $aclPlugin = $this->server->getPlugin('acl');
        if (!$aclPlugin || !$aclPlugin->checkPrivileges($sourcePath, '{DAV:}read', \Sabre\DAVACL\Plugin::R_PARENT, false)) {
            return [403, null];
        }

        // Restore hidden delegation if one exists instead of creating a subscription
        if ($this->restoreHiddenDelegationIfExists($sourcePath, $issetdef)) {
            return [201, null];
        }

        $rt = ['{DAV:}collection', '{http://calendarserver.org/ns/}subscribed'];
        $props = [
            '{DAV:}displayname' => $issetdef('dav:name'),
            '{http://apple.com/ns/ical/}calendar-color' => $issetdef('apple:color'),
            '{http://apple.com/ns/ical/}calendar-order' => $issetdef('apple:order'),
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href($sourcePath, false)
        ];

        $this->server->createCollection($homePath . '/' . $jsonData->id, new \Sabre\DAV\MkCol($rt, $props));

        return [201, null];
    }

    public function changeSubscriptionProperties($nodePath, $jsonData) {
        $this->assertWellTypedProperties($jsonData, self::WRITABLE_JSON_PROPERTIES);

        $returncode = 204;
        $davProps = [];
        $propnameMap = [
            'dav:name' => '{DAV:}displayname',
            'apple:color' => '{http://apple.com/ns/ical/}calendar-color',
            'apple:order' => '{http://apple.com/ns/ical/}calendar-order'
        ];

        foreach ($jsonData as $jsonProp => $value) {
            if (isset($propnameMap[$jsonProp])) {
                $davProps[$propnameMap[$jsonProp]] = $value;
            }
        }

        $result = $this->server->updateProperties($nodePath, $davProps);

        foreach ($result as $code) {
            if ((int)$code > 299) {
                $returncode = (int)$code;
                break;
            }
        }

        return [$returncode, null];
    }

    public function getCalendarObjectsForSubscription($subscription, $jsonData) {
        // The source is read from the tree below, which applies no ACL: only the subscription
        // node knows whether its subscriber may still read it.
        if (!$subscription instanceof Subscription || !$subscription->hasReadableSource()) {
            return [404, null];
        }

        $propertiesList = ['{http://calendarserver.org/ns/}source'];
        $subprops = $subscription->getProperties($propertiesList);

        if (isset($subprops['{http://calendarserver.org/ns/}source'])) {
            // Same parser as the subscription node, so this reads the calendar it reads
            $sourcePath = SubscriptionSource::toPath($subprops['{http://calendarserver.org/ns/}source']->getHref());

            if ($sourcePath === null || !$this->server->tree->nodeExists($sourcePath)) {
                return [404, null];
            }

            $sourceNode = $this->server->tree->getNodeForPath($sourcePath);

            $calendarObjectHandler = new CalendarObjectHandler($this->server, $this->currentUser);
            return $calendarObjectHandler->getCalendarObjects($sourcePath, $sourceNode, $jsonData);
        }

        return [404, null];
    }

    public function isBodyForSubscription($jsonData) {
        $issetdef = $this->propertyOrDefault($jsonData);
        return $issetdef('calendarserver:source');
    }

    private function restoreHiddenDelegationIfExists($sourcePath, $issetdef) {
        $calendarId = basename($sourcePath);
        $homeNode = $this->server->tree->getNodeForPath(dirname($sourcePath));
        $backend = $homeNode->getCalDAVBackend();
        $ownerPrincipalUri = $homeNode->getPrincipalUri();

        $properties = array_filter([
            'calendarcolor' => $issetdef('apple:color'),
        ]);

        return $backend->restoreHiddenDelegation($this->currentUser, $ownerPrincipalUri, $calendarId, $properties);
    }

    private function propertyOrDefault($jsonData) {
        return function($key, $default = null) use ($jsonData) {
            return isset($jsonData->{$key}) ? $jsonData->{$key} : $default;
        };
    }
}
