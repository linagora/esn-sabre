<?php
namespace ESN\Publisher\CalDAV;

use \Sabre\DAV\Server;
use \Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\VObject;
use Sabre\Uri;
use \ESN\CalDAV\Subscriptions\SubscriberAccess;
use \ESN\DAV\VObjectCachePlugin;
use \ESN\Utils\Utils as Utils;
#[\AllowDynamicProperties]
class EventRealTimePlugin extends \ESN\Publisher\RealTimePlugin {
    const PRIORITY_LOWER_THAN_SCHEDULE_PLUGIN = 101;
    // Run after Sabre's CalDAV plugin (priority 100) to get the converted ICS data
    const PRIORITY_AFTER_CALDAV_PLUGIN = 150;

    const SCHEDSTAT_SUCCESS_PENDING = '1.0';
    const SCHEDSTAT_FAIL_TEMPORARY  = '5.1';
    const SCHEDSTAT_FAIL_PERMANENT  = '5.2';
    // RFC 5545 REQUEST-STATUS classes: 3.x (client error, e.g. refused delivery) and 5.x (scheduling error)
    const SCHEDSTAT_FAILED_CLASSES  = ['3', '5'];

    protected $caldavBackend;

    private $etagsByPath = [];
    private $syncTokensByCalendarPath = [];

    // We use a topic per action, as in OP
    private $EVENT_TOPICS = [
        'EVENT_CREATED' => 'calendar:event:created',
        'EVENT_UPDATED' => 'calendar:event:updated',
        'EVENT_DELETED' => 'calendar:event:deleted',
        'EVENT_REQUEST' => 'calendar:event:request',
        'EVENT_ALARM_CREATED' => 'calendar:event:alarm:created',
        'EVENT_ALARM_UPDATED' => 'calendar:event:alarm:updated',
        'EVENT_ALARM_DELETED' => 'calendar:event:alarm:deleted',
        'EVENT_ALARM_REQUEST' => 'calendar:event:alarm:request',
        'EVENT_ALARM_CANCEL' => 'calendar:event:alarm:cancel',
        'EVENT_REPLY' => 'calendar:event:reply',
        'EVENT_CANCEL' => 'calendar:event:cancel',
        'RESOURCE_EVENT_CREATED' => 'resource:calendar:event:created',
        'RESOURCE_EVENT_ACCEPTED' => 'resource:calendar:event:accepted',
        'RESOURCE_EVENT_DECLINED' => 'resource:calendar:event:declined'
    ];

    function __construct($client, $caldavBackend) {
        parent::__construct($client);
        $this->caldavBackend = $caldavBackend;
    }

    function initialize(Server $server) {
        parent::initialize($server);

        // Use lower priority (higher number) to run after Sabre's CalDAV plugin
        // which converts jCal/JSON to ICS format at priority 100
        $server->on('beforeCreateFile',   [$this, 'beforeCreateFile'], self::PRIORITY_AFTER_CALDAV_PLUGIN);
        $server->on('afterCreateFile',    [$this, 'after']);

        $server->on('beforeWriteContent', [$this, 'beforeWriteContent'], self::PRIORITY_AFTER_CALDAV_PLUGIN);
        $server->on('afterWriteContent',  [$this, 'after']);

        $server->on('beforeUnbind',       [$this, 'beforeUnbind']);
        $server->on('afterUnbind',        [$this, 'after']);

        $server->on('afterMove',          [$this, 'afterMove']);
        //we want that the schedule plugin get called before so attendee's event are created
        $server->on('schedule', [$this, 'schedule'], self::PRIORITY_LOWER_THAN_SCHEDULE_PLUGIN);
        $server->on('iTip', [$this, 'itip']);
    }

    function ensureRequiredFields($vobject) {
        // Ensure PRODID is present in VCALENDAR (required by RFC 5545)
        if (!isset($vobject->PRODID)) {
            $vobject->PRODID = '-//Sabre//Sabre VObject ' . VObject\Version::VERSION . '//EN';
        }

        // Ensure DTSTAMP is present in all VEVENTs (required for iTIP)
        if (isset($vobject->VEVENT)) {
            foreach ($vobject->VEVENT as $vevent) {
                if (!isset($vevent->DTSTAMP)) {
                    $vevent->DTSTAMP = gmdate('Ymd\THis\Z');
                }
            }
        }

        return $vobject;
    }

    function buildData($data) {
        if(isset( $data['eventSourcePath'])) {
            $path = '/' . $data['eventSourcePath'];
        } else  {
            $path = $data['eventPath'];
        }

        $etag = $this->etagOf($path);
        if ($etag !== null) {
            $data['etag'] = $etag;

            // The etag depends on the content only: an event deleted then recreated with the same content keeps it.
            // The sync token of its calendar grows with each change, so that a consumer tells the two writes apart.
            $syncToken = $this->syncTokenOf(Uri\split(ltrim($path, '/'))[0]);
            if ($syncToken !== null) {
                $data['syncToken'] = $syncToken;
            }
        }

        // Ensure required fields are present before publishing
        if (isset($data['event']) && $data['event'] instanceof VObject\Component) {
            $data['event'] = $this->ensureRequiredFields($data['event']);
        }

        return $data;
    }

    /**
     * Each queued message would look its event up again, and most of them share
     * a path: an absent event (after a delete) is not cached by the tree, so the
     * lookups are memoized for the batch being published, during which nothing
     * is written.
     */
    public function publishMessages() {
        try {
            parent::publishMessages();
        } finally {
            $this->etagsByPath = [];
            $this->syncTokensByCalendarPath = [];
        }
    }

    private function etagOf($path) {
        if (!array_key_exists($path, $this->etagsByPath)) {
            $this->etagsByPath[$path] = $this->lookUpEtag($path);
        }

        return $this->etagsByPath[$path];
    }

    private function syncTokenOf($calendarPath) {
        if (!array_key_exists($calendarPath, $this->syncTokensByCalendarPath)) {
            $this->syncTokensByCalendarPath[$calendarPath] = $this->lookUpSyncToken($calendarPath);
        }

        return $this->syncTokensByCalendarPath[$calendarPath];
    }

    /**
     * The calendar node cached by the tree was loaded before the write: it is reloaded to read the sync token the
     * write gave the calendar.
     */
    private function lookUpSyncToken($calendarPath) {
        $this->server->tree->markDirty($calendarPath);
        if (!$this->server->tree->nodeExists('/' . $calendarPath)) {
            return null;
        }

        $calendar = $this->server->tree->getNodeForPath('/' . $calendarPath);
        if (!($calendar instanceof \Sabre\DAV\Sync\ISyncCollection)) {
            return null;
        }

        $syncToken = $calendar->getSyncToken();

        return $syncToken === null ? null : (int) $syncToken;
    }

    private function lookUpEtag($path) {
        if (!$this->server->tree->nodeExists($path)) {
            return null;
        }

        return $this->server->tree->getNodeForPath($path)->getETag();
    }

    function afterMove($path, $destinationPath) {
        $eventPath = '/' . ltrim($destinationPath, '/');
        list($calendarNodePath, $eventURI) = Utils::splitEventPath($eventPath);
        if ($calendarNodePath === null || $eventURI === null) {
            return true;
        }

        $eventNode = $this->server->tree->getNodeForPath($destinationPath);
        $calendar = $this->server->tree->getNodeForPath($calendarNodePath);

        $parts = explode('/', $calendarNodePath);
        if (count($parts) < 3) {
            return true; // Not a calendar
        }

        list(,, $calendarUid) = $parts;

        $options = [
            'action' => 'CREATED',
            'eventSourcePath' => $destinationPath,
            'objectUri' => $eventURI,
            'calendarid' => $calendar->getCalendarId(),
            'calendarUri' => $calendarUid,
        ];

        $dataMessage = [
            'eventPath' => $eventPath,
            'event' => VObject\Reader::read($eventNode->get())
        ];

        $this->notifySubscribers($calendar, $dataMessage, $options);
        $this->notifyInvites($calendar->getInvites(), $dataMessage, $options);
        $this->publishMessages();

        return true;
    }

    function after($path) {
        $this->publishMessages();
        return true;
    }

    function beforeUnbind($path) {
        $node = $this->server->tree->getNodeForPath('/'.$path);

        if ($node instanceof \Sabre\CalDAV\CalendarObject) {
            list($parentUri) = Uri\split($path);
            $nodeParent = $this->server->tree->getNodeForPath('/'.$parentUri);
            $this->addSharedUsers('DELETED', $nodeParent, $path, $node->get());
        }

        return true;
    }

    function beforeCreateFile($path, &$data, \Sabre\DAV\ICollection $parent, &$modified) {
        $this->addSharedUsers('CREATED', $parent, $path, $data);

        return true;
    }

    function beforeWriteContent($path, \Sabre\DAV\IFile $node, &$data, &$modified) {
        list($parentUri) = Uri\split($path);

        $nodeParent = $this->server->tree->getNodeForPath('/'.$parentUri);

        // Shared instance: the previous revision is only read from here on (UID
        // comparison and serialization for the outgoing message).
        $oldVcal = VObjectCachePlugin::cacheFor($this->server)->read($node->get());
        $this->addSharedUsers('UPDATED', $nodeParent, $path, $data, $oldVcal);

        return true;
    }

    function addSharedUsers($action, $calendar, $calendarPathObject, $data, $old_event = null) {
        if (!($calendar instanceof \ESN\CalDAV\SharedCalendar)) {
            return;
        }

        $payload = $this->parseEventPayload($data);
        if ($payload === null) {
            return;
        }
        list($event, $dataAsString) = $payload;

        $pathExploded = explode('/', $calendarPathObject);

        $dataMessage = [
            'eventPath' => '/' . $calendarPathObject,
            'event' => $event,
            'rawEvent' => $dataAsString,
            'import' => array_key_exists('import', $this->server->httpRequest->getQueryParameters())
        ];

        if($old_event) {
            $dataMessage['old_event'] = $old_event;
        }

        $options = [
            'action' => $action,
            'eventSourcePath' => $calendarPathObject,
            'calendarid' => $calendar->getCalendarId(),
            'objectUri' => $pathExploded[3],
            'calendarUri' => $pathExploded[2]
        ];

        $this->cancelOrphanedAlarmOnUidChange($action, $old_event, $event, $calendarPathObject);

        if ($this->hasAlarm($event) || $this->hasAlarm($old_event)) {
            $this->createMessage($this->EVENT_TOPICS['EVENT_ALARM_'.$action], $dataMessage);
        }
        $this->notifySubscribers($calendar, $dataMessage, $options);
        $this->notifyInvites($calendar->getInvites(), $dataMessage, $options);
    }

    /**
     * Whether any component of the calendar object (recurrence overrides included) carries a VALARM.
     * Alarm consumers have nothing to schedule nor to clean up for an object that neither has nor had one.
     */
    private function hasAlarm($vcalendar): bool {
        if (!$vcalendar) {
            return false;
        }

        foreach ($vcalendar->getComponents() as $component) {
            if (count($component->select('VALARM')) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parses the raw event payload (iCalendar or jCal, string or stream).
     *
     * @return array|null [$event, $dataAsString], or null when $data is not a
     *                    parseable type.
     */
    private function parseEventPayload($data): ?array {
        // Validate that $data is a string or resource before parsing
        if (!is_string($data) && !is_resource($data)) {
            error_log('EventRealTimePlugin: Invalid data type in addSharedUsers, expected string or resource, got ' . gettype($data));
            return null;
        }

        // Mutable copy: the payload gets its METHOD stripped and, later on,
        // PRODID/DTSTAMP injected before publication. Going through the cache
        // still means this payload is parsed once for the whole request -- the
        // backend denormalizes the very same bytes a moment later.
        $event = VObjectCachePlugin::cacheFor($this->server)->readMutable($data);

        $dataAsString = $data;
        if (is_resource($data)) {
            rewind($data);
            $dataAsString = stream_get_contents($data);
            rewind($data);
        }

        $event->remove('method');

        return [$event, $dataAsString];
    }

    /**
     * When a PUT replaces the content of an existing resource with a different UID
     * (client reuses the same .ics filename for a completely different event), the
     * old alarm must be cancelled before the new one is created, otherwise consumers
     * are left with an orphaned alarm indexed on the old UID.
     */
    private function cancelOrphanedAlarmOnUidChange($action, $old_event, $event, $calendarPathObject): void {
        if ($action !== 'UPDATED') {
            return;
        }
        if (!$this->hasAlarm($old_event)) {
            return;
        }

        $oldUid = isset($old_event->VEVENT->UID) ? (string)$old_event->VEVENT->UID : null;
        $newUid = isset($event->VEVENT->UID) ? (string)$event->VEVENT->UID : null;

        if ($this->uidChanged($oldUid, $newUid)) {
            $this->createMessage($this->EVENT_TOPICS['EVENT_ALARM_CANCEL'], [
                'eventPath' => '/' . $calendarPathObject,
                'event'     => $old_event,
                'rawEvent'  => $old_event->serialize(),
            ]);
        }
    }

    private function uidChanged(?string $oldUid, ?string $newUid): bool {
        return $oldUid && $newUid && $oldUid !== $newUid;
    }

    /**
     * Each subscriber gets what the read path of its subscription serves (Subscription::getSourceCalendarInfo()):
     * nothing once the source calendar is no longer readable to them, its free/busy skeleton when they only
     * read its free/busy, and its events otherwise, the private ones hidden from all but the owner.
     */
    private function notifySubscribers($calendar, $dataMessage, $options) {
        $subscribers = $calendar->getSubscribers();
        if (!$subscribers || $this->isSharedInstance($calendar)) {
            return;
        }
        // The owner of the calendar, as the read path names it (Subscription::getSourceOwner()): on a shared
        // instance, the sharer and not the sharee, who never reads the sharer's private events in full
        $sourceOwner = method_exists($calendar, 'getOwner') ? $calendar->getOwner() : null;
        $access = $this->subscriberAccessTo($calendar, $sourceOwner);
        // Reduced once, on the first subscriber who needs it, for all of them
        $freeBusyMessage = null;
        $hiddenMessage = null;

        foreach($subscribers as $subscriber) {
            $subscriberMessage = match ($access->of($subscriber['principaluri'])) {
                SubscriberAccess::NONE => null,
                SubscriberAccess::FREE_BUSY => $freeBusyMessage ??= $this->reduceToFreeBusy($dataMessage),
                SubscriberAccess::FULL => Utils::subscriptionHidesPrivateEventsFrom($sourceOwner, $subscriber['principaluri'])
                    ? ($hiddenMessage ??= $this->hidePrivateEventsFromSubscriber($dataMessage, $sourceOwner, $subscriber['principaluri']))
                    : $dataMessage,
            };
            if ($subscriberMessage === null) {
                continue;
            }
            $subscriberMessage['eventPath'] = Utils::objectPathFromUri($subscriber['principaluri'],  $subscriber['uri'], $options['objectUri']);
            $subscriberMessage['eventSourcePath'] = '/' . $options['eventSourcePath'];

            $this->createMessage($this->EVENT_TOPICS['EVENT_'.$options['action']], $subscriberMessage);
        }
    }

    /**
     * The read path serves no subscription to a shared instance: its sharee does not own its events.
     */
    private function isSharedInstance($calendar): bool {
        return method_exists($calendar, 'isSharedInstance') && $calendar->isSharedInstance();
    }

    private function subscriberAccessTo($calendar, $sourceOwner): SubscriberAccess {
        return new SubscriberAccess(
            method_exists($calendar, 'getPublicRight') ? $calendar->getPublicRight() : null,
            $sourceOwner,
            $calendar->getInvites(),
            SubscriberAccess::principalBackendOf($this->caldavBackend)
        );
    }

    /**
     * Every subscriber from whom private events are hidden gets the same reduced copy: the reduction
     * does not depend on who they are.
     */
    private function hidePrivateEventsFromSubscriber(array $dataMessage, $sourceOwner, $subscriberPrincipal): array {
        $event = $dataMessage['event'];
        $dataMessage['event'] = Utils::hidePrivateEventInfoForSubscriber($event, $sourceOwner, $subscriberPrincipal);
        if ($dataMessage['event'] !== $event && isset($dataMessage['rawEvent'])) {
            $dataMessage['rawEvent'] = $this->ensureRequiredFields($dataMessage['event'])->serialize();
        }
        if (isset($dataMessage['old_event'])) {
            $dataMessage['old_event'] = Utils::hidePrivateEventInfoForSubscriber($dataMessage['old_event'], $sourceOwner, $subscriberPrincipal);
        }

        return $dataMessage;
    }

    private function notifyInvites($invites, $dataMessage, $options) {
        // Reduced once, on the first free/busy sharee, for all of them
        $freeBusyMessage = null;

        foreach($invites as $user) {
            if($user->inviteStatus === \Sabre\DAV\Sharing\Plugin::INVITE_INVALID) {
                continue;
            }
            // A sharee who declined the share is refused read access to the calendar (SharedCalendar::getACL):
            // it is not told about its events either
            if ((int) $user->inviteStatus === \Sabre\DAV\Sharing\Plugin::INVITE_DECLINED) {
                continue;
            }

            $inviteeCalendar = $this->findInviteeCalendar($user->principal, $options['calendarid']);
            // An invitee without an instance of the calendar has no path to be notified on
            if ($inviteeCalendar === null) {
                continue;
            }

            // A free/busy sharee cannot read the events of the calendar: it only learns when they take place.
            // Its copy is already reduced: hiding its (PRIVATE) skeleton again would drop TRANSP and STATUS.
            $inviteeMessage = (int) $user->access === \ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY
                ? $this->withInviteeEventPath(
                    $freeBusyMessage ??= $this->reduceToFreeBusy($dataMessage),
                    $user->principal, $inviteeCalendar, $options['objectUri'])
                : $this->buildInviteeMessage($dataMessage, $user->principal, $inviteeCalendar, $options['objectUri']);

            $this->createMessage($this->EVENT_TOPICS['EVENT_'.$options['action']], $inviteeMessage);
        }
    }

    /**
     * Reduces every copy of the event the message carries (event, rawEvent, old_event) to its free/busy skeleton.
     */
    private function reduceToFreeBusy(array $dataMessage): array {
        $dataMessage['event'] = $this->ensureRequiredFields(Utils::reduceEventsToFreeBusy($dataMessage['event']));
        if (isset($dataMessage['rawEvent'])) {
            $dataMessage['rawEvent'] = $dataMessage['event']->serialize();
        }
        if (isset($dataMessage['old_event'])) {
            $dataMessage['old_event'] = Utils::reduceEventsToFreeBusy($dataMessage['old_event']);
        }

        return $dataMessage;
    }

    /**
     * An invitee from whom something is hidden gets its own copy of the
     * original event, sanitised for that invitee only, so that sanitising
     * never leaks from one invitee to the next. The others share the original
     * event, which hidePrivateEventInfoForUser() never modifies.
     */
    private function buildInviteeMessage($dataMessage, $principal, array $inviteeCalendar, $objectUri): array {
        list(, $eventCalendar) = $inviteeCalendar;

        $event = $dataMessage['event'];
        $dataMessage['event'] = Utils::hidePrivateEventInfoForUser($event, $eventCalendar, $principal);
        // rawEvent holds the bytes as written: once the event is reduced it must be rebuilt from the reduced copy,
        // carrying the fields buildData() adds to the published event
        if (isset($dataMessage['rawEvent']) && $this->hasHiddenPrivateEvent($event, $eventCalendar, $principal)) {
            $dataMessage['rawEvent'] = $this->ensureRequiredFields($dataMessage['event'])->serialize();
        }
        // The previous revision is only read from here on: it is copied only when one of its events is hidden
        if (isset($dataMessage['old_event'])
            && $this->hasHiddenPrivateEvent($dataMessage['old_event'], $eventCalendar, $principal)) {
            $dataMessage['old_event'] = Utils::hidePrivateEventInfoForUser($dataMessage['old_event'], $eventCalendar, $principal);
        }

        return $this->withInviteeEventPath($dataMessage, $principal, $inviteeCalendar, $objectUri);
    }

    private function withInviteeEventPath(array $dataMessage, $principal, array $inviteeCalendar, $objectUri): array {
        $dataMessage['eventPath'] = Utils::objectPathFromUri($principal, $inviteeCalendar[0], $objectUri);

        return $dataMessage;
    }

    private function hasHiddenPrivateEvent($vCalendar, $eventCalendar, $principal): bool {
        return Utils::hasHiddenPrivateComponent($vCalendar, $eventCalendar, $principal);
    }

    /**
     * Finds the invitee's instance of the shared calendar.
     *
     * @return array|null [$calendarUri, $eventCalendar node], or null when the
     *                    invitee has no instance of the calendar.
     */
    private function findInviteeCalendar($principal, $calendarid): ?array {
        $found = null;

        foreach($this->caldavBackend->getCalendarsForUser($principal) as $calendarUser) {
            if($calendarUser['id'][0] == $calendarid) {
                $calendarUri = $calendarUser['uri'];

                list(,, $userId) = explode('/', $principal);
                $found = [$calendarUri, $this->server->tree->getNodeForPath('calendars/' . $userId . '/' . $calendarUri)];
            }
        }

        return $found;
    }

    function schedule(\Sabre\VObject\ITip\Message $iTipMessage) {
        if($iTipMessage->method === 'COUNTER') {
            return true;
        }

        if ($this->hasPendingOrFailedScheduleStatus($iTipMessage)) {
            return false;
        }

        // Nothing to publish for a method without a topic (e.g. ADD, REFRESH)
        if (!isset($this->EVENT_TOPICS['EVENT_'.$iTipMessage->method])) {
            return true;
        }

        $recipientPrincipalUri = $this->resolveRecipientPrincipalUri($iTipMessage);

        // If we still don't have a principal URI, we can't process this iTip message
        if (!$recipientPrincipalUri) {
            return true;
        }

        // Get sender principal URI to check if recipient is the organizer themselves
        $senderPrincipalUri = Utils::getPrincipalByUri($iTipMessage->sender, $this->server);

        if ($this->isSelfAddressedRequest($iTipMessage, $recipientPrincipalUri, $senderPrincipalUri)) {
            return true;
        }

        try {
            $delivery = $this->resolveEventDelivery($iTipMessage, $recipientPrincipalUri);
            if ($delivery === null) {
                return false;
            }
            list($eventPath, $upToDateEventIcs, $foundInCalendar) = $delivery;
            list($calendarPath) = Uri\split($eventPath);
            $calendar = $this->server->tree->getNodeForPath($calendarPath);
        } catch (\Sabre\DAV\Exception\NotFound $e) {
            // Delivery already ran: a concurrently removed object must not turn
            // its successful response into a 404 or produce a phantom event path.
            return false;
        }

        $dataMessage = [
            'eventPath' => '/' . $eventPath,
            // Mutable copy: buildData() injects PRODID/DTSTAMP before publishing.
            // Going through the cache means the object the scheduling delivery
            // just wrote is reused instead of these bytes being parsed again.
            'event'     => VObjectCachePlugin::cacheFor($this->server)->readMutable($upToDateEventIcs),
            'rawEvent'  => $upToDateEventIcs,
        ];

        $this->createMessage(
            $this->EVENT_TOPICS['EVENT_'.$iTipMessage->method],
            $dataMessage
        );

        list(,, $calendarUri, $objectUri) = explode('/', $eventPath);

        $options = [
            'action' => $iTipMessage->method,
            'eventSourcePath' => $eventPath,
            'calendarid' => $calendar->getCalendarId(),
            'objectUri' => $objectUri,
            'calendarUri' => $calendarUri
        ];

        $this->notifySubscribers($calendar, $dataMessage, $options);

        $this->notifyAlarm($iTipMessage, $dataMessage);

        $this->notifyResourceEventCreated($iTipMessage, $recipientPrincipalUri, $eventPath, $upToDateEventIcs);

        $this->emitSearchIndexingEvent($iTipMessage->method, $foundInCalendar, $dataMessage);

        if (!$this->notifyResourceReplyStatus($iTipMessage, $senderPrincipalUri)) {
            return false;
        }

        $this->publishMessages();
        return true;
    }

    private function hasPendingOrFailedScheduleStatus(\Sabre\VObject\ITip\Message $iTipMessage): bool {
        // Statuses set by local delivery carry a text after the code, e.g. "5.2;Could not find local inbox"
        $statusCode = explode(';', (string) $iTipMessage->scheduleStatus)[0];

        return $statusCode === self::SCHEDSTAT_SUCCESS_PENDING
            || in_array(explode('.', $statusCode)[0], self::SCHEDSTAT_FAILED_CLASSES, true);
    }

    private function resolveRecipientPrincipalUri(\Sabre\VObject\ITip\Message $iTipMessage): ?string {
        $recipientPrincipalUri = Utils::getPrincipalByUri($iTipMessage->recipient, $this->server);
        if ($recipientPrincipalUri) {
            return $recipientPrincipalUri;
        }

        // If getPrincipalByUri fails (external recipient), try to find principal by email
        $recipientEmail = $iTipMessage->recipient;
        if (strpos($recipientEmail, 'mailto:') === 0) {
            $recipientEmail = substr($recipientEmail, 7);
        }

        // Use PrincipalBackend from CalDAV backend to find user by email
        if ($this->caldavBackend && method_exists($this->caldavBackend, 'getPrincipalBackend')) {
            $principalBackend = $this->caldavBackend->getPrincipalBackend();
            if ($principalBackend && method_exists($principalBackend, 'getAuthTenantByEmail')) {
                $tenant = $principalBackend->getAuthTenantByEmail($recipientEmail);
                if ($tenant) {
                    return (string) $tenant->getPrincipal();
                }
            }
        }

        return null;
    }

    /**
     * Don't send REQUEST to organizer themselves (fixes #215)
     * This happens when ATTENDEE doesn't have mailto: prefix and matches the organizer
     */
    private function isSelfAddressedRequest(\Sabre\VObject\ITip\Message $iTipMessage, string $recipientPrincipalUri, $senderPrincipalUri): bool {
        return $iTipMessage->method === 'REQUEST' &&
            $senderPrincipalUri &&
            $recipientPrincipalUri === $senderPrincipalUri;
    }

    /**
     * Locates the stored event in the recipient's calendar after delivery.
     * An iCalendar UID is not a filename: delivery may have generated one.
     *
     * @return array|null [$eventPath (relative), $upToDateEventIcs, $foundInCalendar],
     *                    or null when delivery cannot be resolved.
     */
    private function resolveEventDelivery(\Sabre\VObject\ITip\Message $iTipMessage, string $recipientPrincipalUri): ?array {
        list($eventPath, $upToDateEventIcs) = Utils::getEventObjectFromAnotherPrincipalHome($recipientPrincipalUri, $iTipMessage->uid, $iTipMessage->method, $this->server);

        // Track whether the event already existed in the recipient's calendar before delivery.
        // Used to choose between EVENT_CREATED and EVENT_UPDATED for search indexing.
        $foundInCalendar = ($eventPath !== null);

        if (!$eventPath) {
            // POST /itip rejects mismatched UIDs, but other hook callers may
            // still carry a different payload UID from the event that was stored.
            $eventUid = isset($iTipMessage->message->VEVENT->UID) ? (string) $iTipMessage->message->VEVENT->UID : '';
            if ($eventUid !== '' && $eventUid !== $iTipMessage->uid) {
                list($eventPath, $upToDateEventIcs) = Utils::getEventObjectFromAnotherPrincipalHome($recipientPrincipalUri, $eventUid, $iTipMessage->method, $this->server);
            }
        }

        if (!$eventPath) {
            return null;
        }

        // Normalize to relative path — getEventObjectFromAnotherPrincipalHome() returns an
        // absolute path ('/calendars/...') but all downstream code assumes relative (no leading slash).
        return [ltrim($eventPath, '/'), $upToDateEventIcs, $foundInCalendar];
    }

    private function notifyAlarm(\Sabre\VObject\ITip\Message $iTipMessage, array $dataMessage): void {
        if ($iTipMessage->method === 'REQUEST' && $iTipMessage->significantChange) {
            // Only notify the alarm service if the recipient has accepted the event.
            // The ICS in $dataMessage is fetched after scheduleLocalDelivery has merged
            // the organizer's changes, so the recipient's PARTSTAT reflects the current state.
            if ($this->recipientHasAcceptedMaster($dataMessage['event'], strtolower($iTipMessage->recipient))) {
                $this->createMessage($this->EVENT_TOPICS['EVENT_ALARM_UPDATED'], $dataMessage);
            }
        } elseif ($iTipMessage->method === 'CANCEL') {
            $this->createMessage($this->EVENT_TOPICS['EVENT_ALARM_CANCEL'], $dataMessage);
        }
    }

    private function recipientHasAcceptedMaster($vcalendar, string $recipientUri): bool {
        $masterVEvent = $this->findMasterVEvent($vcalendar);

        if (!$masterVEvent || !isset($masterVEvent->ATTENDEE)) {
            return false;
        }

        return $this->attendeePartstat($masterVEvent, $recipientUri) === 'ACCEPTED';
    }

    private function findMasterVEvent($vcalendar) {
        foreach ($vcalendar->select('VEVENT') as $vevent) {
            if (!isset($vevent->{'RECURRENCE-ID'})) {
                return $vevent;
            }
        }

        return null;
    }

    /**
     * Returns the uppercased PARTSTAT of the attendee matching the recipient
     * (NEEDS-ACTION when the parameter is absent), or null when the recipient
     * is not an attendee.
     */
    private function attendeePartstat($vevent, string $recipientUri): ?string {
        foreach ($vevent->select('ATTENDEE') as $attendee) {
            if (strtolower($attendee->getValue()) === $recipientUri) {
                return isset($attendee['PARTSTAT'])
                    ? strtoupper(trim($attendee['PARTSTAT']->getValue()))
                    : 'NEEDS-ACTION';
            }
        }

        return null;
    }

    private function notifyResourceEventCreated(\Sabre\VObject\ITip\Message $iTipMessage, string $recipientPrincipalUri, string $eventPath, $upToDateEventIcs): void {
        if ($iTipMessage->method !== 'REQUEST' || !$iTipMessage->significantChange) {
            return;
        }
        if (!Utils::isResourceFromPrincipal($recipientPrincipalUri)) {
            return;
        }

        $pathExploded = explode('/', $eventPath);

        $this->createMessage($this->EVENT_TOPICS['RESOURCE_EVENT_CREATED'], [
            'resourceId' => $pathExploded[1],
            'eventId' => $pathExploded[3],
            'eventPath' => '/' . $eventPath,
            'ics' => $upToDateEventIcs
        ]);
    }

    /**
     * scheduleLocalDelivery writes directly to the backend (bypassing the HTTP layer),
     * so beforeCreateFile / beforeWriteContent never fire and the search index is never
     * notified.  Emit the appropriate search-indexing event explicitly here.
     *
     * • REQUEST → created (new invite) or updated (re-invite / modification)
     * • CANCEL  → deleted
     * REPLY is intentionally omitted: the organiser's calendar is updated via a normal
     * PUT on the attendee side which already triggers beforeWriteContent on the organiser.
     */
    private function emitSearchIndexingEvent(string $method, bool $foundInCalendar, array $dataMessage): void {
        if ($method === 'REQUEST') {
            $indexTopic = $foundInCalendar
                ? $this->EVENT_TOPICS['EVENT_UPDATED']
                : $this->EVENT_TOPICS['EVENT_CREATED'];
            $this->createMessage($indexTopic, $dataMessage);
        } elseif ($method === 'CANCEL') {
            $this->createMessage($this->EVENT_TOPICS['EVENT_DELETED'], $dataMessage);
        }
    }

    /**
     * When a resource replies, notifies the resource service of the accepted
     * or declined status. Returns false when the resource's own copy of the
     * event cannot be found, aborting the scheduling flow like before.
     */
    private function notifyResourceReplyStatus(\Sabre\VObject\ITip\Message $iTipMessage, $senderPrincipalUri): bool {
        if (!$senderPrincipalUri || $iTipMessage->method !== 'REPLY') {
            return true;
        }
        if (!Utils::isResourceFromPrincipal($senderPrincipalUri)) {
            return true;
        }

        list($eventPath, $upToDateEventIcs) = Utils::getEventObjectFromAnotherPrincipalHome($senderPrincipalUri, $iTipMessage->uid, $iTipMessage->method, $this->server);

        if (!$eventPath) {
            return false;
        }

        $partstat = $this->isClientWrittenItip()
            ? $this->resourceReplyPartstat($iTipMessage, $senderPrincipalUri, $upToDateEventIcs)
            : $this->messageReplyPartstat($iTipMessage);
        $topic = $this->resourceReplyTopic($partstat);
        if ($topic !== null) {
            $explodedSenderPrincipalUri = explode('/', $senderPrincipalUri);
            $this->createMessage($topic, [
                'resourceId' => $explodedSenderPrincipalUri[2],
                'eventId' => $iTipMessage->uid,
                'eventPath' => '/' . $eventPath,
                'ics' => $upToDateEventIcs
            ]);
        }

        return true;
    }

    /**
     * A REPLY handed over through the ITIP verb or POST /itip is written by the client, every
     * field of it: any user can name a resource as its sender. Any other REPLY was built by the
     * broker of this server from the write of the current request, which only someone allowed
     * to write the resource's calendar can make.
     */
    private function isClientWrittenItip(): bool {
        $request = $this->server->httpRequest;

        return $request === null || $request->getMethod() === 'ITIP' || $request->getPath() === 'itip';
    }

    /**
     * The PARTSTAT a REPLY the broker built from the resource's write answers, in its first
     * VEVENT. With synchronous scheduling it is delivered while the resource's PUT is
     * handled, before the stored copy holds the answer.
     */
    private function messageReplyPartstat(\Sabre\VObject\ITip\Message $iTipMessage): ?string {
        $vevents = $iTipMessage->message->select('VEVENT');

        return $vevents ? $this->attendeePartstat(reset($vevents), strtolower($iTipMessage->sender)) : null;
    }

    /**
     * Returns the uppercased PARTSTAT the resource holds, in its own stored copy, for the
     * occurrence the first VEVENT of the REPLY answers, or null when the reply holds no VEVENT
     * or the resource is not one of the attendees of that occurrence.
     *
     * The PARTSTAT of a client-written message is never trusted. Only the resource's
     * administrators can write its copy, and with asynchronous scheduling, which production
     * runs, the REPLY is only published once that write is stored.
     */
    private function resourceReplyPartstat(\Sabre\VObject\ITip\Message $iTipMessage, string $resourcePrincipalUri, $resourceEventIcs): ?string {
        $vevents = $iTipMessage->message->select('VEVENT');
        if (empty($vevents) || $resourceEventIcs === null) {
            return null;
        }

        try {
            $stored = VObjectCachePlugin::cacheFor($this->server)->read($resourceEventIcs);
        } catch (\Throwable $e) {
            // The vobject fork also throws Error or TypeError on some unparsable data: publish no status
            error_log('EventRealTimePlugin: could not parse the stored copy of resource reply ' . \ESN\Utils\Utils::quoted($iTipMessage->uid)
                . ': ' . get_class($e) . ': ' . \ESN\Utils\Utils::quoted($e->getMessage()));
            return null;
        }
        $replied = reset($vevents);
        $recurrenceId = $this->occurrenceTimestamp($replied);
        if (isset($replied->{'RECURRENCE-ID'}) && $recurrenceId === null) {
            return null;
        }

        $override = $recurrenceId === null ? null : current(array_filter($stored->select('VEVENT'),
            fn($vevent) => $this->occurrenceTimestamp($vevent) === $recurrenceId));
        // Whatever address of the resource the REPLY is sent from: the side service writes its <id>@<domain> line
        $isResourceAddress = \ESN\CalDAV\Schedule\ResourcePartStatGuard::resourceAddressMatcher($resourcePrincipalUri, $iTipMessage->sender, $this->server);
        if ($override) {
            return \ESN\CalDAV\Schedule\ResourcePartStatGuard::resourcePartStat($override, $isResourceAddress, $resourcePrincipalUri);
        }

        // An occurrence without an override follows the series, unless the resource excluded it
        $master = $this->findMasterVEvent($stored);
        if (!$master) {
            return null;
        }
        if ($recurrenceId !== null && $this->excludes($master, $recurrenceId)) {
            return 'DECLINED';
        }

        return \ESN\CalDAV\Schedule\ResourcePartStatGuard::resourcePartStat($master, $isResourceAddress, $resourcePrincipalUri);
    }

    private function excludes($master, int $instant): bool {
        foreach ($master->select('EXDATE') as $exdate) {
            try {
                foreach ($exdate->getDateTimes(new \DateTimeZone('UTC')) as $excluded) {
                    if ($excluded->getTimestamp() === $instant) {
                        return true;
                    }
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return false;
    }

    private function occurrenceTimestamp($vevent): ?int {
        if (!isset($vevent->{'RECURRENCE-ID'})) {
            return null;
        }
        try {
            return $vevent->{'RECURRENCE-ID'}->getDateTime(new \DateTimeZone('UTC'))->getTimestamp();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function resourceReplyTopic(?string $partstat): ?string {
        switch($partstat) {
            case 'ACCEPTED':
                return $this->EVENT_TOPICS['RESOURCE_EVENT_ACCEPTED'];
            case 'DECLINED':
                return $this->EVENT_TOPICS['RESOURCE_EVENT_DECLINED'];
        }

        return null;
    }

    function itip(\Sabre\VObject\ITip\Message $iTipMessage) {
        if ($this->schedule($iTipMessage)) {
            $this->publishMessages();
        }
    }
}
