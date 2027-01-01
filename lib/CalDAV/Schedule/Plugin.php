<?php
namespace ESN\CalDAV\Schedule;

use ESN\CalDAV\Schedule\Exception\ForbiddenAttendeeSchedulingObjectChange;
use ESN\CalDAV\TeamCalendarSchedulingRecipientPlugin;
use ESN\CalDAV\Validation\CalendarObjectLimitExceeded;
use ESN\CalDAV\Validation\CalendarObjectLimits;
use ESN\CalDAV\Validation\CalendarObjectValidator;
use ESN\CalDAV\VObjectPropertyRegistry;
use ESN\DAV\VObjectCachePlugin;
use ESN\DAV\Sharing\Plugin as SharingPlugin;
use ESN\DAVACL\PrincipalBackend\BatchUserPrincipalLookup;
use ESN\Utils\Env;
use ESN\Utils\Utils;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Sabre\CalDAV\ICalendarObject;
use Sabre\CalDAV\Schedule\ISchedulingObject;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Server;
use
    Sabre\HTTP\RequestInterface,
    Sabre\HTTP\ResponseInterface,
    Sabre\VObject\Component\VCalendar,
    Sabre\VObject\ITip;
use Sabre\VObject\InvalidDataException;
use Sabre\VObject\Reader;

// @codeCoverageIgnoreEnd

/**
 * This is a hack for making email invitations work. SabreDAV doesn't find a
 * valid attendee or organizer because the group calendar doesn't have the
 * right owner. Using the currently authenticated user is not technically
 * correct, because in case of delegated access it will be the wrong user, but
 * for the ESN we assume that the user accessing is also the user being
 * processed.
 *
 * Most of this code is copied from SabreDAV, therefore we opt to not cover it
 * @codeCoverageIgnore
 */
#[\AllowDynamicProperties]
class Plugin extends \Sabre\CalDAV\Schedule\Plugin {
    private const DEFAULT_REPLY_PROPAGATION_THRESHOLD = 200;
    private const PRESERVABLE_RECIPIENT_LOCAL_PROPERTIES = ['VALARM', 'TRANSP', 'CLASS'];
    private const PRESERVABLE_RECIPIENT_LOCAL_PROPERTIES_WITH_MANAGED_ALARMS = ['TRANSP', 'CLASS'];
    private const FORBIDDEN_ATTENDEE_CHANGE_PROPERTIES = ['DTSTART', 'DTEND', 'LOCATION', 'SUMMARY', 'ORGANIZER'];
    private const PUBLIC_AGENDA_METADATA_PROPERTIES = ['X-PUBLICLY-CREATED', 'X-PUBLICLY-CREATOR', 'X-PUBLICLY-DELETED', 'X-PUBLICLY-CANCELLED-BY', 'X-OPENPAAS-BOOKING-LINK'];
    private const ENFORCE_RFC_6638_ENV = 'SABRE_ENFORCE_RFC_6638';
    private const EMAIL_VALARM_RECIPIENT_SCHEDULING_ENV = 'SABRE_EMAIL_VALARM_RECIPIENT_SCHEDULING';
    // The methods only the organizer of the stored copy may send
    private const ORGANIZER_METHODS = ['REQUEST', 'CANCEL'];

    private $logger;
    private $principalBackend;

    /**
     * The organizer's event whose REPLY is being propagated: its stored copy is not updated yet.
     *
     * @var VCalendar|null
     */
    private $propagatedEvent;

    public function __construct($principalBackend = null) {
        $this->logger = new Logger('esn-sabre');
        $this->logger->pushHandler(new StreamHandler('php://stderr', Logger::DEBUG));
        $this->principalBackend = $principalBackend;
    }

    function initialize(Server $server) {
        VObjectPropertyRegistry::register();
        parent::initialize($server);
    }

    protected function scheduleReply(RequestInterface $request) {

        if ($request->getMethod() === 'PUT' && array_key_exists('import', $request->getQueryParameters())) {
            return false;
        }

        $scheduleReply = $request->getHeader('Schedule-Reply');
        return $scheduleReply!=='F';

    }

    /**
     * Used to perform healthchecks on the Message before delivery.
     *
     * @param ITip\Message $iTipMessage The Message to deliver.
     */
    function deliver(ITip\Message $iTipMessage) {
        if ($iTipMessage->message->VEVENT->SEQUENCE && !$iTipMessage->message->VEVENT->SEQUENCE->getValue()) {
            $iTipMessage->message->VEVENT->SEQUENCE->setValue(0);
        } else if(!$iTipMessage->message->VEVENT->SEQUENCE) {
            $iTipMessage->message->VEVENT->SEQUENCE =0;
        }

        if (!isset($iTipMessage->recipient)) {
            $iTipMessage->recipient = '';
        }

        parent::deliver($iTipMessage);
    }

    /**
     * Override scheduleLocalDelivery to skip inbox creation for non-significant
     * REQUEST messages (e.g. pure PARTSTAT propagation after an attendee replies).
     *
     * When an attendee updates their PARTSTAT, Sabre fans out REQUEST messages to
     * all other attendees so they see the updated status. These messages have
     * hasChange=false (PARTSTAT is not in significantChangeProperties/changeProperties).
     * Creating an inbox item for each attendee is unnecessary in this case and causes
     * O(n) inbox writes. The calendar object is still updated so the PARTSTAT change
     * is visible to all attendees.
     */
    function scheduleLocalDelivery(ITip\Message $iTipMessage) {
        $aclPlugin = $this->server->getPlugin('acl');

        if (!$aclPlugin) {
            return;
        }

        $deliveryPaths = $this->resolveRecipientDeliveryPaths($aclPlugin, $iTipMessage);
        if (!$deliveryPaths) {
            return;
        }
        list($homePath, $inboxPath, $calendarPath, $principalUri) = $deliveryPaths;

        if (!$this->canDeliver($aclPlugin, $inboxPath, $iTipMessage)) {
            return;
        }

        $newFileName = 'sabredav-' . \Sabre\DAV\UUIDUtil::getUUID() . '.ics';

        $loaded = $this->loadCalendarObjectForDelivery($homePath, $iTipMessage, $principalUri);
        if ($loaded === null) return;
        $objectNode = $loaded['objectNode'];
        $oldICalendarData = $loaded['calendarData'];
        $currentObject = $loaded['calendarObject'];

        if (!$this->authorizeOrganizerMessage($iTipMessage, $currentObject)) {
            $this->refuseUnauthorizedOrganizerChange($iTipMessage);
            return;
        }

        $this->normalizeIncomingReplyMessage($iTipMessage, $currentObject);
        $this->ensureOrganizerValarmUidsForRequest($iTipMessage);

        $previousRevision = $this->snapshotPreviousRevision($iTipMessage, $currentObject);

        // Checked before the broker merges the overrides of a REQUEST one by one into the stored copy
        if (!$this->fitsCalendarObjectLimits($iTipMessage, $previousRevision, $iTipMessage->message, [CalendarObjectLimits::MAX_OVERRIDES_PER_OBJECT])
            || !$this->hasStorableRules($iTipMessage, $previousRevision)) {
            return;
        }

        try {
            $newObject = (new ITip\Broker())->processMessage($iTipMessage, $currentObject);
        } catch (ITip\ITipException | InvalidDataException $e) {
            $this->refuseUnprocessableDelivery($iTipMessage, $e);
            return;
        }

        if ($newObject && ResourcePartStatGuard::appliesTo($iTipMessage, $principalUri)) {
            ResourcePartStatGuard::keepStoredPartStats(ResourcePartStatGuard::resourceAddressMatcher($principalUri, $iTipMessage->recipient, $this->server),
                $principalUri, $previousRevision, $newObject);
        }

        if ($newObject && $iTipMessage->method === 'REQUEST') {
            $this->preserveRecipientLocalProperties($previousRevision, $newObject,
                $iTipMessage instanceof ReceivedMessage ? $iTipMessage->emailAlarmUids : []);
        }

        if ($newObject && !$this->fitsCalendarObjectLimits($iTipMessage, $previousRevision, $newObject)) {
            return;
        }

        $this->createInboxItemIfSignificant($inboxPath, $newFileName, $iTipMessage);

        if (!$newObject) {
            $iTipMessage->scheduleStatus = '5.0;iTip message was not processed by the server, likely because we didn\'t understand it.';
            return;
        }

        $this->deliverNewRevision($iTipMessage, $objectNode, $calendarPath, $newFileName, $previousRevision ?? $oldICalendarData, $newObject);
    }

    /**
     * Only a REQUEST is limited: a CANCEL marks or removes occurrences, and a REPLY only adds
     * the occurrences of the stored series it answers, as their master describes them.
     */
    private function fitsCalendarObjectLimits(ITip\Message $iTipMessage, ?VCalendar $previousRevision, VCalendar $calendar,
        ?array $settings = null): bool {
        if ($iTipMessage->method !== 'REQUEST') {
            return true;
        }

        try {
            (new CalendarObjectLimits())->assertDeliverable($calendar, $previousRevision, fn() => $this->organizerCopy($iTipMessage), $settings);
        } catch (CalendarObjectLimitExceeded $e) {
            $this->refuseUnprocessableDelivery($iTipMessage, $e);
            return false;
        }

        return true;
    }

    /**
     * The other messages bring no recurrence rule to the stored object.
     */
    private function hasStorableRules(ITip\Message $iTipMessage, ?VCalendar $previousRevision): bool {
        if ($iTipMessage->method !== 'REQUEST') {
            return true;
        }

        try {
            (new CalendarObjectValidator())->validateDailyRules($iTipMessage->message, fn() => $previousRevision, fn() => $this->organizerCopy($iTipMessage));
        } catch (BadRequest $e) {
            $this->refuseUnprocessableDelivery($iTipMessage, $e);
            return false;
        }

        return true;
    }

    /**
     * The event of the message as its sender organizes it on this server, in one of their own
     * calendars or in a Team Calendar. Null for an external sender.
     */
    private function organizerCopy(ITip\Message $iTipMessage): ?VCalendar {
        if ($this->propagatedEvent) {
            return $this->propagatedEvent;
        }

        $principal = Utils::getPrincipalByUri($iTipMessage->sender, $this->server);
        if (!$principal) {
            return null;
        }

        $homePath = 'calendars/' . basename($principal);
        try {
            $copy = $this->loadExistingCalendarObject($homePath, $iTipMessage->uid)['calendarObject'];
            if ($copy && $this->calendarObjectHasOrganizer($copy, $iTipMessage->sender)) {
                return $copy;
            }

            $reply = new ITip\Message();
            $reply->uid = $iTipMessage->uid;
            $reply->recipient = $iTipMessage->sender;
            return $this->loadTeamCalendarObjectForReply($this->emptyLoadedCalendarObject(), $homePath, $reply)['calendarObject'] ?? null;
        } catch (\Throwable $e) {
            // Unparsable stored data or no calendar home: there is nothing to compare with
            $this->logger->warning('Organizer copy lookup failed', ['reason' => get_class($e) . ': ' . $e->getMessage()]);
            return null;
        }
    }

    private function deliverNewRevision(ITip\Message $iTipMessage, $objectNode, string $calendarPath, string $newFileName,
        $previousRevision, VCalendar $newObject): void {
        try {
            if (!$objectNode) {
                $this->deliverToNewObject($iTipMessage, $calendarPath, $newFileName, $newObject);
            } else {
                $this->deliverToExistingObject($iTipMessage, $objectNode, $previousRevision, $newObject);
            }
        } catch (ITip\ITipException | InvalidDataException $e) {
            $this->refuseUnprocessableDelivery($iTipMessage, $e);
            return;
        }
        $iTipMessage->scheduleStatus = '1.2;Message delivered locally';
    }

    /**
     * The broker refuses the message or the recipient's copy (several organizers,
     * invalid data...): the delivery fails like any message it does not process,
     * instead of answering 500.
     */
    private function refuseUnprocessableDelivery(ITip\Message $iTipMessage, \Throwable $e): void {
        $this->logger->warning('iTip message could not be delivered locally', [
            'recipient' => $iTipMessage->recipient,
            'exception' => get_class($e) . ': ' . $e->getMessage()
        ]);
        $iTipMessage->scheduleStatus = '5.0;iTip message was not processed by the server: ' . $e->getMessage();
    }

    private function refuseUnauthorizedOrganizerChange(ITip\Message $iTipMessage): void {
        $this->logger->warning('iTip ' . $iTipMessage->method . ' from a sender who does not organize the stored event was refused', [
            'recipient' => $iTipMessage->recipient,
            'sender' => $iTipMessage->sender,
            'uid' => $iTipMessage->uid
        ]);
        $iTipMessage->scheduleStatus = '5.0;iTip message was not processed by the server: '
            . 'the sender is not the organizer of the stored event';
    }

    /**
     * Whether an organizer message (REQUEST or CANCEL) may change the recipient's copy.
     *
     * The stored copy is found by UID alone: anyone knowing the UID of an event could
     * otherwise rewrite or cancel another user's copy of it. Only the sender organizing the
     * stored copy may change it; a REQUEST may in addition take a Team Calendar event over,
     * see authorizeOrganizerHandover(). A CANCEL never hands an event over.
     */
    private function authorizeOrganizerMessage(ITip\Message $iTipMessage, ?VCalendar $currentObject): bool {
        $iTipMessage->authorizedFormerOrganizers = [];
        if (!in_array($iTipMessage->method, self::ORGANIZER_METHODS, true) || $currentObject === null) {
            return true;
        }

        $formerOrganizers = $this->storedOrganizersOtherThan($currentObject, $iTipMessage->sender);
        if (!$formerOrganizers) {
            return true;
        }

        return $iTipMessage->method === 'REQUEST' && $this->authorizeOrganizerHandover($iTipMessage, $formerOrganizers);
    }

    /**
     * The broker refuses a REQUEST onto a copy that its sender does not organize: the message
     * cannot prove an organizer change, its sender writes every property of it, the ATTENDEE
     * list included. The handover is therefore authorized here from who the sender is, see
     * isTeamCalendarOrganizerHandover(), and handed to the broker through
     * ITip\Message::$authorizedFormerOrganizers.
     */
    private function authorizeOrganizerHandover(ITip\Message $iTipMessage, array $formerOrganizers): bool {
        if (!$this->isTeamCalendarOrganizerHandover($iTipMessage, $formerOrganizers)) {
            return false;
        }

        $iTipMessage->authorizedFormerOrganizers = $formerOrganizers;
        return true;
    }

    private function storedOrganizersOtherThan(VCalendar $calendar, ?string $sender): array {
        $sender = $this->calendarAddressValue($sender);
        $organizers = array_map(
            fn($vevent) => $this->calendarAddressValue($vevent->ORGANIZER->getValue()),
            array_filter($calendar->select('VEVENT'), fn($vevent) => isset($vevent->ORGANIZER))
        );

        return array_values(array_unique(array_filter($organizers, fn($organizer) => $organizer !== null && $organizer !== $sender)));
    }

    /**
     * A member of a Team Calendar may hand one of its events over to another write-enabled
     * member, who then sends the REQUEST to every attendee, including ones whose copy sits in
     * a personal calendar.
     *
     * Such a REQUEST is only honoured when the sender writes to a Team Calendar whose copy of
     * the event is already organized by the sender, and every former organizer is a
     * write-enabled member of that same calendar: members organize on one another's behalf,
     * but nobody may take over the event of somebody outside the calendar.
     *
     * UIDs are only unique within a calendar: a member may create a Team Calendar copy of
     * any event whose UID they know. The event of a Team Calendar is organized from it, so
     * its organizer keeps no copy anywhere else: a former organizer still organizing a copy
     * in one of their own calendars, or in another Team Calendar, proves the event is not
     * this calendar's, and it is never handed over.
     */
    private function isTeamCalendarOrganizerHandover(ITip\Message $iTipMessage, array $formerOrganizers): bool {
        $plugin = $this->server->getPlugin(TeamCalendarSchedulingRecipientPlugin::PLUGIN_NAME);
        $senderPrincipal = Utils::getPrincipalByUri($iTipMessage->sender, $this->server);
        if (!$plugin || !$senderPrincipal) {
            return false;
        }

        try {
            $paths = $plugin->findCalendarObjectPathsWithoutSchedulingRecipient('calendars/' . basename($senderPrincipal), $iTipMessage->uid);
            return (bool) array_filter($paths,
                fn($path) => $this->handsOverTeamCalendarObject($path, $iTipMessage->sender, $iTipMessage->uid, $formerOrganizers));
        } catch (\Throwable $e) {
            // Unparsable stored data or a backend failure: refuse the handover
            $this->logger->warning('Organizer handover lookup failed', ['reason' => get_class($e) . ': ' . $e->getMessage()]);
            return false;
        }
    }

    private function handsOverTeamCalendarObject(string $objectPath, string $sender, string $uid, array $formerOrganizers): bool {
        $teamObject = $this->loadTeamCalendarObjectAtPath($objectPath, $sender)['calendarObject'];
        if (!$teamObject) {
            return false;
        }
        $teamObject->destroy();

        [$calendarPath] = \Sabre\Uri\split($objectPath);
        $formerOrganizersNotOrganizingFromIt = array_filter($formerOrganizers,
            fn($organizer) => !$this->mayScheduleAsOrganizer($organizer, $calendarPath)
                || $this->organizesCopyOutsideTeamCalendar($organizer, $uid, $calendarPath));

        return !$formerOrganizersNotOrganizingFromIt;
    }

    /**
     * Whether $organizer organizes a copy of $uid in one of their own calendars, or in a Team
     * Calendar they write to other than the one at $teamCalendarPath: the event is then not
     * that Team Calendar's own, whatever copy of the UID a member created in it.
     *
     * Any member of another Team Calendar may write a copy of the UID in it as well, so a copy
     * there only counts when it was created before the copy of this Team Calendar: the event
     * belongs to the calendar that held it first, and a copy cannot be planted before the UID
     * is known: the ObjectId dates the object, so a Team Calendar object may never change its
     * UID (ESN\CalDAV\Plugin::validateUniqueUidInTeamCalendar). ObjectIds only order to the second: a copy created within the same second, or
     * whose creation time is unknown, still counts.
     */
    private function organizesCopyOutsideTeamCalendar(string $organizer, string $uid, string $teamCalendarPath): bool {
        $principal = Utils::getPrincipalByUri($organizer, $this->server);
        if (!$principal) {
            return false;
        }
        $homePath = 'calendars/' . basename($principal);

        $copy = $this->loadExistingCalendarObject($homePath, $uid)['calendarObject'];
        if ($copy) {
            $organizesCopy = $this->calendarObjectHasOrganizer($copy, $organizer);
            $copy->destroy();
            if ($organizesCopy) {
                return true;
            }
        }

        $plugin = $this->server->getPlugin(TeamCalendarSchedulingRecipientPlugin::PLUGIN_NAME);
        if (!$plugin) {
            return false;
        }

        $teamCalendarId = $this->calendarIdAt($teamCalendarPath);
        $objects = $plugin->findCalendarObjectsWithoutSchedulingRecipientWithCreationTime($homePath, $uid);
        $ownCopies = array_filter($objects, fn($object) => $object['calendarId'] === $teamCalendarId);
        $ownCopyCreatedAt = $ownCopies ? min(array_map(fn($object) => $object['createdAt'] ?? PHP_INT_MAX, $ownCopies)) : PHP_INT_MAX;

        foreach ($objects as $object) {
            if ($object['calendarId'] === $teamCalendarId
                || ($object['createdAt'] !== null && $object['createdAt'] > $ownCopyCreatedAt)) {
                continue;
            }
            $teamObject = $this->loadTeamCalendarObjectAtPath($object['path'], $organizer)['calendarObject'];
            if ($teamObject) {
                $teamObject->destroy();
                return true;
            }
        }

        return false;
    }

    private function calendarIdAt(string $calendarPath): ?string {
        $calendar = $this->server->tree->getNodeForPath($calendarPath);
        return method_exists($calendar, 'getCalendarId') ? (string) $calendar->getCalendarId() : null;
    }

    /**
     * Copies the revision this delivery is about to replace.
     *
     * The broker rewrites the current object in place and hands it back as the
     * new one, so the previous revision only survives as a copy taken before
     * that. Copying is markedly cheaper than parsing the stored data all over
     * again, which is what the delivery used to do -- twice, on a REPLY. The
     * methods that never compare against the previous revision get nothing, and
     * pay nothing.
     */
    private function snapshotPreviousRevision(ITip\Message $iTipMessage, ?VCalendar $currentObject): ?VCalendar {
        if (!$currentObject || !in_array($iTipMessage->method, ['REPLY', 'REQUEST'], true)) {
            return null;
        }

        return clone $currentObject;
    }

    private function loadCalendarObjectForDelivery(string $homePath, ITip\Message $iTipMessage, ?string $principalUri = null): ?array {
        $result = $this->loadExistingCalendarObject($homePath, $iTipMessage->uid);
        if ($result['objectNode']) return $result;

        if ($principalUri && in_array($iTipMessage->method, ['REQUEST', 'CANCEL'], true)) {
            return $this->loadMovedTeamCalendarObjectOrFallback($result, $homePath, $iTipMessage, $principalUri);
        }
        if ($iTipMessage->method !== 'REPLY' || !$iTipMessage->recipient) {
            return $result;
        }

        return $this->loadTeamCalendarObjectForReply($result, $homePath, $iTipMessage);
    }

    private function loadTeamCalendarObjectForReply(array $fallback, string $homePath, ITip\Message $iTipMessage): ?array {
        $plugin = $this->server->getPlugin(TeamCalendarSchedulingRecipientPlugin::PLUGIN_NAME);
        try {
            foreach ($plugin ? $plugin->findCalendarObjectPathsWithoutSchedulingRecipient($homePath, $iTipMessage->uid) : [] as $path) {
                $candidate = $this->loadTeamCalendarObjectAtPath($path, $iTipMessage->recipient);
                if (!$candidate['objectNode']) continue;
                if ($fallback['objectNode']) {
                    $candidate['calendarObject']->destroy();
                    $fallback['calendarObject']->destroy();
                    throw new \Sabre\DAV\Exception('Multiple organizer copies match scheduling reply');
                }
                $fallback = $candidate;
            }
            return $fallback;
        } catch (\Sabre\DAV\Exception $e) {
            $this->logger->warning('Scheduling reply lookup failed', ['reason' => $e->getMessage()]);
            $iTipMessage->scheduleStatus = '5.0;Scheduling reply lookup failed';
            return null;
        }
    }

    private function loadMovedTeamCalendarObjectOrFallback(array $fallback, string $homePath,
        ITip\Message $iTipMessage, string $principalUri): ?array {
        try {
            return $this->loadMovedTeamCalendarObjectForDelivery($homePath, $iTipMessage->uid, $principalUri) ?? $fallback;
        } catch (\Sabre\DAV\Exception $e) {
            $this->logger->warning('Scheduling recipient lookup failed', ['reason' => $e->getMessage()]);
            $iTipMessage->scheduleStatus = '5.0;Scheduling recipient lookup failed';
            return null;
        }
    }

    private function loadMovedTeamCalendarObjectForDelivery(string $homePath, string $uid, string $principalUri): ?array {
        $plugin = $this->server->getPlugin(TeamCalendarSchedulingRecipientPlugin::PLUGIN_NAME);
        if (!$plugin) return null;

        $path = $plugin->findSchedulingRecipientObjectPath($homePath, $uid, $principalUri);
        if ($path === null) return null;

        $node = $this->server->tree->getNodeForPath($path);
        if (!$node instanceof ICalendarObject || $node instanceof ISchedulingObject) {
            throw new \Sabre\DAV\Exception('Scheduling recipient object is not a calendar object');
        }
        $data = $node->get();
        $data = is_resource($data) ? stream_get_contents($data) : $data;
        return [
            'objectNode' => $node,
            'calendarData' => $data,
            'calendarObject' => Reader::read($data)
        ];
    }

    /**
     * Loads the recipient's existing calendar object matching the iTIP UID.
     *
     * @return array Named calendar object data, with null values when the
     *               recipient has no copy of the event yet.
     */
    private function loadExistingCalendarObject(string $homePath, string $uid): array {
        $home = $this->server->tree->getNodeForPath($homePath);

        $result = $home->getCalendarObjectByUID($uid);
        if (!$result) {
            return $this->emptyLoadedCalendarObject();
        }

        $objectNode = $this->server->tree->getNodeForPath($homePath . '/' . $result);
        $oldICalendarData = $objectNode->get();

        return [
            'objectNode' => $objectNode,
            'calendarData' => $oldICalendarData,
            'calendarObject' => Reader::read($oldICalendarData)
        ];
    }

    private function emptyLoadedCalendarObject(): array {
        return ['objectNode' => null, 'calendarData' => null, 'calendarObject' => null];
    }

    private function canWriteCalendarObject(string $objectPath): bool {
        $aclPlugin = $this->server->getPlugin('acl');
        return !$aclPlugin || $aclPlugin->checkPrivileges($objectPath, '{DAV:}write', \Sabre\DAVACL\Plugin::R_PARENT, false);
    }

    private function loadTeamCalendarObjectAtPath(string $objectPath, string $organizer): array {
        $objectNode = $this->server->tree->getNodeForPath($objectPath);
        $oldICalendarData = $objectNode->get();
        $currentObject = Reader::read($oldICalendarData);

        if ($this->calendarObjectHasOrganizer($currentObject, $organizer)) {
            return [
                'objectNode' => $objectNode,
                'calendarData' => $oldICalendarData,
                'calendarObject' => $currentObject
            ];
        }
        $currentObject->destroy();
        return $this->emptyLoadedCalendarObject();
    }

    private function calendarObjectHasOrganizer(VCalendar $calendar, string $organizer): bool {
        $organizer = $this->calendarAddressValue($organizer);
        foreach ($calendar->VEVENT as $vevent) {
            if (isset($vevent->ORGANIZER) && $this->calendarAddressValue($vevent->ORGANIZER->getValue()) === $organizer) {
                return true;
            }
        }

        return false;
    }

    private function calendarAddressValue($calendarAddress): ?string {
        $calendarAddress = strtolower(trim((string)$calendarAddress));
        return $calendarAddress === '' ? null : (strpos($calendarAddress, ':') === false ? 'mailto:' . $calendarAddress : $calendarAddress);
    }

    private function normalizeIncomingReplyMessage(ITip\Message $iTipMessage, ?VCalendar $currentObject): void {
        if ($iTipMessage->method === 'REPLY' && $currentObject !== null) {
            $this->normalizeReplyRecurrenceId($iTipMessage, $currentObject);
        }
    }

    /**
     * Skip inbox creation for non-significant REQUEST messages (pure PARTSTAT
     * propagation). The calendar object is still updated by the caller so
     * attendees see the PARTSTAT change without polluting everyone's inbox.
     */
    private function createInboxItemIfSignificant(string $inboxPath, string $newFileName, ITip\Message $iTipMessage): void {
        if ($iTipMessage->method === 'REQUEST' && !$iTipMessage->hasChange) {
            return;
        }

        $inbox = $this->server->tree->getNodeForPath($inboxPath);
        $inbox->createFile($newFileName, $iTipMessage->message->serialize());
    }

    /**
     * Resolves the recipient's calendar-home, inbox and default calendar paths,
     * setting the iTIP schedule status and returning null when any of them
     * cannot be found.
     */
    private function resolveRecipientDeliveryPaths($aclPlugin, ITip\Message $iTipMessage): ?array {
        $caldavNS = '{' . self::NS_CALDAV . '}';

        $principalUri = $aclPlugin->getPrincipalByUri($iTipMessage->recipient);
        if (!$principalUri) {
            $iTipMessage->scheduleStatus = '3.7;Could not find principal.';
            return null;
        }

        $this->server->removeListener('propFind', [$aclPlugin, 'propFind']);

        $result = $this->server->getProperties(
            $principalUri,
            [
                '{DAV:}principal-URL',
                 $caldavNS . 'calendar-home-set',
                 $caldavNS . 'schedule-inbox-URL',
                 $caldavNS . 'schedule-default-calendar-URL',
                '{http://sabredav.org/ns}email-address',
            ]
        );

        $this->server->on('propFind', [$aclPlugin, 'propFind'], 20);

        $requiredProperties = [
            $caldavNS . 'schedule-inbox-URL' => '5.2;Could not find local inbox',
            $caldavNS . 'calendar-home-set' => '5.2;Could not locate a calendar-home-set',
            $caldavNS . 'schedule-default-calendar-URL' => '5.2;Could not find a schedule-default-calendar-URL property',
        ];
        foreach ($requiredProperties as $property => $failureStatus) {
            if (!isset($result[$property])) {
                $iTipMessage->scheduleStatus = $failureStatus;
                return null;
            }
        }

        return [
            $result[$caldavNS . 'calendar-home-set']->getHref(),
            $result[$caldavNS . 'schedule-inbox-URL']->getHref(),
            $result[$caldavNS . 'schedule-default-calendar-URL']->getHref(),
            $principalUri,
        ];
    }

    private function canDeliver($aclPlugin, string $inboxPath, ITip\Message $iTipMessage): bool {
        return $this->hasDeliveryPrivilege($aclPlugin, $inboxPath, $iTipMessage)
            && $this->hasReadableRecurrenceIds($iTipMessage);
    }

    /**
     * The broker reads every RECURRENCE-ID as a date-time and would fail on any other value.
     */
    private function hasReadableRecurrenceIds(ITip\Message $iTipMessage): bool {
        if (CalendarObjectHelper::hasReadableRecurrenceIds($iTipMessage->message)) {
            return true;
        }

        $iTipMessage->scheduleStatus = '5.3;Invalid RECURRENCE-ID in iTip message';
        return false;
    }

    private function hasDeliveryPrivilege($aclPlugin, string $inboxPath, ITip\Message $iTipMessage): bool {
        $privilege = $iTipMessage->method === 'REPLY' ? 'schedule-deliver-reply' : 'schedule-deliver-invite';

        // On the ITIP path (POST /itip) the Twake Side Service is an internal trusted caller
        // and recipientMatchesCurrentUser() in ITipPlugin already validated the recipient.
        // Skip the inbox ACL privilege check:
        //   • The Side Service may authenticate via a token that does not map to a Sabre
        //     principal, so getCurrentUserPrincipal() returns null.
        //   • DAVACL\Plugin::checkPrivileges() ignores $throwExceptions=false when the user is
        //     unauthenticated and allowUnauthenticatedAccess=true — it always throws
        //     NotAuthenticated (401) in that branch (Plugin.php:208).
        //   • This surfaces as a hard 401 for resource/room recipients whose inbox ACL does not
        //     explicitly grant schedule-deliver-* to {DAV:}unauthenticated.
        $req = $this->server->httpRequest;
        $isItipPath = $req->getMethod() === 'ITIP' || $req->getPath() === 'itip';
        if ($isItipPath) {
            return true;
        }

        $caldavNS = '{' . self::NS_CALDAV . '}';
        if (!$aclPlugin->checkPrivileges($inboxPath, $caldavNS . $privilege, \Sabre\DAVACL\Plugin::R_PARENT, false)) {
            $iTipMessage->scheduleStatus = '3.8;insufficient privileges: ' . $privilege . ' is required on the recipient schedule inbox.';
            return false;
        }

        return true;
    }

    private function deliverToNewObject(ITip\Message $iTipMessage, string $calendarPath, string $newFileName, VCalendar $newObject): void {
        // Do not re-create the event when the attendee already declined (issue-347).
        // An attendee who deleted their copy sends REPLY DECLINED; the organizer's
        // copy then reflects PARTSTAT=DECLINED.  Subsequent REQUEST messages (e.g.
        // reschedule, new attendee added, partstat propagation) must not resurrect
        // the event in the attendee's calendar.
        if ($iTipMessage->method === 'REQUEST' && $this->recipientHasDeclinedInMessage($iTipMessage)) {
            return;
        }
        $calendar = $this->server->tree->getNodeForPath($calendarPath);
        $calendar->createFile($newFileName, $this->serializeForDelivery($newObject));
    }

    /**
     * @param VCalendar|string|null $previousRevision the revision this delivery
     *        replaces, as an object when the caller already holds one
     */
    private function deliverToExistingObject(ITip\Message $iTipMessage, $objectNode, $previousRevision, VCalendar $newObject): void {
        if ($iTipMessage->method === 'REPLY' && !$this->shouldSkipReplyPropagation($previousRevision)) {
            $this->propagateReply($iTipMessage, $previousRevision, $newObject);
        }
        $objectNode->put($this->serializeForDelivery($newObject));
    }

    /**
     * Forwards the PARTSTAT a REPLY brought to the other attendees.
     *
     * The stored copy may hold data the broker refuses (an override with its own
     * ORGANIZER, an unsupported RRULE part...). The REPLY itself is already
     * merged, so such a copy only loses the propagation, not the answer.
     *
     * The replier is never sent its own answer back, whatever ATTENDEE address it is
     * listed under besides the one it replied from (issue #921).
     */
    private function propagateReply(ITip\Message $iTipMessage, $previousRevision, VCalendar $newObject): void {
        $this->propagatedEvent = $newObject;
        try {
            $this->withAttendeePrincipalsResolved($newObject, fn() => $this->processICalendarChange(
                $previousRevision,
                $newObject,
                [$iTipMessage->recipient],
                $this->replierAddresses($iTipMessage->sender, $newObject)
            ));
        } catch (ITip\ITipException | InvalidDataException $e) {
            $this->logger->warning('REPLY could not be propagated to the other attendees', ['uid' => $iTipMessage->uid, 'reason' => $e->getMessage()]);
        } finally {
            $this->propagatedEvent = null;
        }
    }

    /**
     * The sender of a REPLY, and every ATTENDEE address of the event resolving to its principal:
     * a resource answers to its <id>@<domain> and to its custom address, a user to each of its e-mails.
     *
     * @return string[]
     */
    private function replierAddresses(string $sender, VCalendar $event): array {
        $isReplierAddress = $this->replierAddressMatcher($sender);
        $replierAttendeeAddresses = $isReplierAddress ? array_filter(self::attendeeAddresses($event), $isReplierAddress) : [];

        return array_values(array_unique(array_merge([$sender], $replierAttendeeAddresses)));
    }

    /**
     * Matches the other addresses of the sender's principal, or null when it has none to match.
     *
     * A resource's addresses are read from its principal, a user's from the user lookups the
     * propagation resolves together: no other attendee is looked up in the directory.
     *
     * @return (callable(string): bool)|null
     */
    private function replierAddressMatcher(string $sender): ?callable {
        $senderPrincipal = $this->principalOfAddress($sender);
        if ($senderPrincipal === null) {
            return null;
        }
        if (strpos($senderPrincipal, 'principals/resources/') === 0) {
            return ResourcePartStatGuard::resourceAddressMatcher($senderPrincipal, $sender, $this->server);
        }
        if (strpos($senderPrincipal, 'principals/users/') === 0 && $this->principalBackend) {
            return fn(string $address) => $this->userPrincipalOfAddress($address) === $senderPrincipal;
        }

        return null;
    }

    private function principalOfAddress(string $address): ?string {
        $aclPlugin = $this->server->getPlugin('acl');

        return self::principalUriOrNull($aclPlugin ? $aclPlugin->getPrincipalByUri($address) : null);
    }

    private function userPrincipalOfAddress(string $address): ?string {
        $emailAddress = self::emailAddressOf($address);

        return $emailAddress === null
            ? null
            : self::principalUriOrNull($this->principalBackend->findByUri('mailto:' . $emailAddress, 'principals/users'));
    }

    private static function principalUriOrNull($principalUri): ?string {
        return is_string($principalUri) && $principalUri !== '' ? rtrim($principalUri, '/') : null;
    }

    /**
     * The calendar addresses of every ATTENDEE line of the event, as the broker writes the recipients.
     *
     * @return string[]
     */
    private static function attendeeAddresses(VCalendar $event): array {
        $attendees = array_merge(...array_map(
            fn($vevent) => $vevent->select('ATTENDEE'),
            array_values($event->select('VEVENT'))
        ));
        $addresses = array_map(fn($attendee) => CalendarObjectHelper::calendarAddress($attendee), $attendees);

        return array_values(array_unique(array_filter($addresses, fn($address) => is_string($address) && $address !== '')));
    }

    /**
     * Runs $operation with the user principals of the event's attendees resolved together.
     */
    private function withAttendeePrincipalsResolved(VCalendar $event, callable $operation): void {
        if (!$this->principalBackend instanceof BatchUserPrincipalLookup) {
            $operation();
            return;
        }

        $emailAddresses = array_filter(
            array_map(fn(string $address) => self::emailAddressOf($address), self::attendeeAddresses($event)),
            fn($address) => $address !== null
        );
        $this->principalBackend->withUserPrincipalsResolved(array_values($emailAddresses), $operation);
    }

    /**
     * Serializes an object being delivered and hands it to the request cache.
     *
     * These writes go straight to the node, outside the server's event
     * pipeline, so ESN\CalDAV\Plugin::validateICalendar never runs on them and
     * nothing would otherwise stop the backend -- and the real-time publisher --
     * from parsing these very bytes again.
     *
     * Ownership of $object moves to the cache: callers must be done with it.
     */
    private function serializeForDelivery(VCalendar $object): string {
        $data = $object->serialize();
        VObjectCachePlugin::cacheFor($this->server)->put($data, $object);

        return $data;
    }

    /**
     * Returns true when the iTIP message recipient already appears as DECLINED
     * in the message's master VEVENT (no RECURRENCE-ID), indicating that they
     * previously declined the event and the event must not be re-created.
     */
    private function recipientHasDeclinedInMessage(ITip\Message $iTipMessage): bool {
        foreach ($iTipMessage->message->select('VEVENT') as $vevent) {
            if (isset($vevent->{'RECURRENCE-ID'})) {
                continue; // skip overrides; check master only
            }
            $partstat = CalendarObjectHelper::attendeePartStat($vevent, $iTipMessage->recipient);
            if ($partstat !== null) {
                return $partstat === 'DECLINED';
            }
        }

        return false;
    }

    /**
     * @param VCalendar|string|null $previousRevision
     * @param string[] $receivedAlarmUids the UIDs of the organizer's EMAIL alarms before they were filtered
     */
    private function preserveRecipientLocalProperties($previousRevision, VCalendar $newObject, array $receivedAlarmUids = []): void {
        $oldObject = CalendarObjectHelper::readCalendarObject($previousRevision);
        if (!$oldObject) {
            return;
        }

        $oldEvents = CalendarObjectHelper::indexEventsByRecurrenceKey($oldObject);
        $omittedAlarms = 0;

        foreach ($newObject->select('VEVENT') as $newEvent) {
            $oldEvent = $oldEvents[CalendarObjectHelper::recurrenceKey($newEvent)] ?? null;
            if (!$oldEvent) {
                continue;
            }

            if ($this->shouldEnableEmailValarmRecipientScheduling()) {
                $omittedAlarms += $this->preserveRecipientLocalVALARMs($oldEvent, $newEvent, $receivedAlarmUids);
                $preservableProperties = self::PRESERVABLE_RECIPIENT_LOCAL_PROPERTIES_WITH_MANAGED_ALARMS;
            } else {
                $preservableProperties = self::PRESERVABLE_RECIPIENT_LOCAL_PROPERTIES;
            }

            foreach ($preservableProperties as $property) {
                $newEvent->remove($property);

                foreach ($oldEvent->select($property) as $oldProperty) {
                    $newEvent->add(clone $oldProperty);
                }
            }
        }

        if ($omittedAlarms > 0) {
            $this->logger->warning('Alarms of the organizer were left out of an update: the copy of the recipient has no room for them', [
                'uid' => (string) $newObject->VEVENT->UID,
                'omittedAlarms' => $omittedAlarms
            ]);
        }

        // Only what we parsed ourselves: a caller that handed us its own object
        // still owns it.
        if ($oldObject !== $previousRevision) {
            $oldObject->destroy();
        }
    }

    // Email VALARM recipient scheduling
    protected function shouldEnableEmailValarmRecipientScheduling(): bool {
        return Env::getBoolean(self::EMAIL_VALARM_RECIPIENT_SCHEDULING_ENV, true);
    }

    private function ensureOrganizerValarmUidsForRequest(ITip\Message $iTipMessage): void {
        if ($iTipMessage->method !== 'REQUEST') {
            return;
        }
        if (!$this->shouldEnableEmailValarmRecipientScheduling()) {
            return;
        }

        $this->ensureValarmUids($iTipMessage->message, false);
    }

    protected function ensureManagedEmailValarmUids(VCalendar $calendarObject, bool $isAttendeeCalendarWrite, bool &$modified): void {
        if (!$this->shouldEnableEmailValarmRecipientScheduling()) {
            return;
        }
        if ($this->ensureValarmUids($calendarObject, $isAttendeeCalendarWrite)) {
            $modified = true;
        }
    }

    protected function ensureValarmUids(VCalendar $calendarObject, bool $isAttendeeCalendarWrite): bool {
        $modified = false;

        foreach ($calendarObject->select('VEVENT') as $event) {
            foreach ($event->select('VALARM') as $alarm) {
                if (!isset($alarm->UID) || trim($alarm->UID->getValue()) === '') {
                    $prefix = EmailAlarms::isEmailAlarm($alarm)
                        ? ($isAttendeeCalendarWrite ? EmailAlarms::PERSONAL_UID_PREFIX : EmailAlarms::ORGANIZER_UID_PREFIX)
                        : 'alarm-';
                    $alarm->UID = $prefix . \Sabre\DAV\UUIDUtil::getUUID();
                    $modified = true;
                }
            }
        }

        return $modified;
    }

    /**
     * @return int the number of EMAIL alarms of the organizer left out because of SABRE_MAX_ALARMS_PER_EVENT
     */
    private function preserveRecipientLocalVALARMs($oldEvent, $newEvent, array $receivedAlarmUids): int {
        $newEmailAlarms = array_map(fn ($alarm) => clone $alarm, array_filter($newEvent->select('VALARM'), [EmailAlarms::class, 'isEmailAlarm']));

        $newEmailAlarmUids = array_filter(array_map(fn ($alarm) => isset($alarm->UID) ? $alarm->UID->getValue() : null, $newEmailAlarms));

        $replacedAlarmUids = array_merge($newEmailAlarmUids, $receivedAlarmUids);

        $oldAlarms = $oldEvent->select('VALARM');
        $keptAlarms = array_filter($oldAlarms, fn ($alarm) => !$this->shouldRemoveOldRecipientEmailAlarm($alarm, $replacedAlarmUids));

        // The recipient's own alarms never make the update undeliverable: those of the organizer take the room left
        $broughtAlarms = count($newEmailAlarms);
        $limit = CalendarObjectLimits::resolve(CalendarObjectLimits::MAX_ALARMS_PER_EVENT);
        if ($limit !== CalendarObjectLimits::UNLIMITED) {
            $newEmailAlarms = array_slice($newEmailAlarms, 0, max($limit, count($oldAlarms)) - count($keptAlarms));
        }

        $newEvent->remove('VALARM');
        foreach ($newEmailAlarms as $alarm) {
            $newEvent->add($alarm);
        }
        foreach ($keptAlarms as $alarm) {
            $newEvent->add(clone $alarm);
        }

        return $broughtAlarms - count($newEmailAlarms);
    }

    private function shouldRemoveOldRecipientEmailAlarm($alarm, array $replacedAlarmUids): bool {
        if (!EmailAlarms::isEmailAlarm($alarm)) {
            return false;
        }

        $alarmUid = isset($alarm->UID) ? (string) $alarm->UID->getValue() : '';
        return str_starts_with($alarmUid, EmailAlarms::ORGANIZER_UID_PREFIX) || in_array($alarmUid, $replacedAlarmUids, true);
    }

    /**
     * EMAIL alarms are recipient-specific: only deliver alarms that explicitly
     * name the iTIP recipient in their own ATTENDEE properties.
     *
     * @param array $sourceEvents the organizer's VEVENTs, by recurrence key
     */
    private function filterEmailAlarmsForRecipient(ITip\Message $message, array $sourceEvents): void {
        foreach ($message->message->select('VEVENT') as $vevent) {
            $sourceEvent = $sourceEvents[CalendarObjectHelper::recurrenceKey($vevent)] ?? null;

            // The broker may rewrite VALARM attendees to the message recipient,
            // so rebuild EMAIL alarms from the organizer's original calendar.
            foreach (array_filter($vevent->select('VALARM'), [EmailAlarms::class, 'isEmailAlarm']) as $alarm) {
                $vevent->remove($alarm);
            }

            if (!$sourceEvent) {
                continue;
            }

            foreach (array_filter($sourceEvent->select('VALARM'), [EmailAlarms::class, 'isEmailAlarm']) as $alarm) {
                $recipientAlarm = clone $alarm;
                // Organizer aliases must not leak into an attendee's copied event.
                if (EmailAlarms::addressTo($recipientAlarm, [$message->recipient])) {
                    $vevent->add($recipientAlarm);
                }
            }
        }
    }

    /**
     *
     * Override default method because:
     *  * ITIP operations must not be processed
     *  * user addresses must be the calendar owner ones to handle delegation
     *
     */
    function calendarObjectChange(RequestInterface $request, ResponseInterface $response, VCalendar $vCal, $calendarPath, &$modified, $isNew) {
        // ITIP operations are silent -> no email should be sent
        if ($request->getMethod() === 'ITIP' || !$this->scheduleReply($this->server->httpRequest)) {
            return;
        }

        // A public agenda booking nobody has answered yet is scheduled to nobody at all.
        if ($this->shouldSkipSchedulingForPendingPublicAgenda($vCal)) {
            return;
        }

        // Once the chair organizer refuses it, only the booker is told: the invited
        // attendees never learnt about a booking that got turned down.
        $restrictToBooker = $this->shouldRestrictSchedulingToBooker($vCal);

        $isTeamCalendar = $this->isTeamCalendarPath($calendarPath);
        $actorAddresses = $this->fetchActorAddresses($calendarPath, $isTeamCalendar);
        $schedulingAddresses = $this->resolveSchedulingAddresses($calendarPath, $isTeamCalendar, $vCal, $actorAddresses);

        if (!$isNew) {
            $node = $this->server->tree->getNodeForPath($request->getPath());
            // Shared instance: the change detection below and the iTIP broker
            // only read the previous revision, they never rewrite it.
            $oldObj = VObjectCachePlugin::cacheFor($this->server)->read($node->get());
        } else {
            $oldObj = null;
        }

        $isAttendeeCalendarWrite = $this->isAttendeeCalendarWrite( $oldObj ?? $vCal, $isTeamCalendar, $actorAddresses );
        $this->ensureManagedEmailValarmUids($vCal, $isAttendeeCalendarWrite, $modified);

        if ($oldObj && $this->shouldValidateAttendeeSchedulingObjectChange($request->getPath(), $isTeamCalendar)) {
            // RFC 6638 permits attendee-local updates, but not organizer-controlled event fields.
            $this->assertAllowedAttendeeSchedulingObjectChange($oldObj, $vCal, $actorAddresses);
        }

        $ignore = $restrictToBooker
            ? PublicAgendaScheduleUtils::recipientsExceptBooker([$oldObj, $vCal])
            : [];

        $this->processICalendarChange($oldObj, $vCal, $schedulingAddresses, $ignore, $modified);
    }

    protected function assertAllowedAttendeeSchedulingObjectChange(VCalendar $oldObject, VCalendar $newObject, array $addresses): void {
        if (!$this->shouldEnforceRfc6638() || !$this->isAttendeeSchedulingObject($oldObject, $addresses)) {
            return;
        }

        AttendeeSchedulingObjectChangeGuard::assertAllowed($oldObject, $newObject, self::FORBIDDEN_ATTENDEE_CHANGE_PROPERTIES);
    }

    protected function isAttendeeSchedulingObject(VCalendar $calendarObject, array $addresses): bool {
        $normalizedAddresses = array_map('strtolower', $addresses);
        $isAttendee = false;
        $hasOrganizer = false;

        foreach ($calendarObject->select('VEVENT') as $event) {
            if (isset($event->ORGANIZER)) {
                $hasOrganizer = true;
                if (in_array(strtolower((string)CalendarObjectHelper::calendarAddress($event->ORGANIZER)), $normalizedAddresses, true)) {
                    return false;
                }
            }
            $isAttendee = $isAttendee || CalendarObjectHelper::hasAttendeeInAddresses($event, $normalizedAddresses);
        }

        return $hasOrganizer && $isAttendee;
    }

    protected function isAttendeeCalendarWrite(VCalendar $calendarObject, bool $isTeamCalendar, array $actorAddresses): bool
    {
        // Team calendar changes are organizer-managed even when the connected member is an attendee.
        if ($isTeamCalendar) {
            return false;
        }

        return $this->isAttendeeSchedulingObject($calendarObject, $actorAddresses);
    }

    private function shouldEnforceRfc6638(): bool {
        return Env::getBoolean(self::ENFORCE_RFC_6638_ENV, true);
    }

    /**
     * Check if a message should be skipped for an unchanged occurrence
     *
     * When modifying one occurrence in a recurring event, SabreDAV's broker creates
     * messages for ALL occurrences, even those that haven't changed. This method
     * filters out messages for unchanged occurrences.
     *
     * @param ITip\Message $message The iTIP message to check
     * @param VCalendar $oldObject The old event
     * @param VCalendar $newObject The new event
     * @return bool True if the message should be skipped
     */
    protected function shouldSkipUnchangedOccurrence(ITip\Message $message, $oldObject, VCalendar $newObject) {
        // Only apply this filter to REQUEST messages for recurring events
        if ($message->method !== 'REQUEST') {
            return false;
        }

        $oldObject = CalendarObjectHelper::asFilterableRecurringCalendar($oldObject);
        if (!$oldObject) {
            return false;
        }

        $occurrencePair = CalendarObjectHelper::findMessageOccurrencePair($message, $oldObject, $newObject);
        if (!$occurrencePair) {
            return false;
        }
        list($recurrenceId, $oldVEvent, $newVEvent) = $occurrencePair;

        if ($recurrenceId === CalendarObjectHelper::MASTER_EVENT
            && $this->masterRequiresDelivery($message, $newVEvent, $oldObject, $newObject)) {
            return false;
        }

        if (CalendarObjectHelper::recipientAttendanceChanged($message->recipient, $oldVEvent, $newVEvent)) {
            return false;
        }

        if (CalendarObjectHelper::invitedExceptionCountChanged($message->recipient, $oldObject, $newObject)) {
            return false;
        }

        // Skip the message only when the occurrence hasn't changed significantly
        return !CalendarObjectHelper::occurrenceContentChanged($oldVEvent, $newVEvent);
    }

    private function masterRequiresDelivery(ITip\Message $message, $newVEvent, $oldObject, VCalendar $newObject): bool {
        return CalendarObjectHelper::exDatesDiffer($message->message->VEVENT, $newVEvent)
            // The broker sends the days the recipient is left out of as EXDATEs: one they are invited to again has none.
            || CalendarObjectHelper::excludedOccurrencesChanged($message->recipient, $oldObject, $newObject)
            // Public Agenda rule: organizer chair transition to ACCEPTED must trigger notification delivery.
            || PublicAgendaScheduleUtils::isChairOrganizerAcceptedTransition($oldObject, $newObject);
    }

    /*
     * Override to filter IMIP messages for partstat-only changes.
     * Performance optimization for issue #128:
     * When an attendee changes their PARTSTAT (accepts/declines), SabreDAV generates
     * IMIP messages to notify all other attendees. However, attendees don't need to
     * be notified when another attendee's participation status changes - only the
     * organizer needs this information.
     *
     * This override filters out IMIP messages that:
     * 1. Have no significant changes (empty $changes)
     * 2. Are sent to attendees about another attendee's participation change
     *
     * As suggested by chibenwa in PR #142 review.
     */
    protected function processICalendarChange($oldObject, VCalendar $newObject, array $addresses, array $ignore = [], &$modified = false, array $changeProperties = []) {
        $messages = $this->createBroker($changeProperties)->parseEvent($newObject, $addresses, $oldObject);

        if ($messages) $modified = true;

        $messages = $this->messagesNotIgnored($messages, $ignore);

        $this->withRecipientPrincipalsResolved($messages, function () use ($messages, $oldObject, $newObject) {
            $sourceEvents = null;
            foreach ($messages as $message) {
                // Fix for issue #152: Skip delivery for unchanged occurrences
                // When modifying one occurrence (e.g. creating exception #3), SabreDAV re-processes
                // all occurrences including unchanged ones (e.g. exception #2). We need to skip
                // delivering messages for occurrences that haven't actually changed.
                if ($oldObject && $this->shouldSkipUnchangedOccurrence($message, $oldObject, $newObject)) {
                    continue;
                }

                $sourceEvents ??= CalendarObjectHelper::indexEventsByRecurrenceKey($newObject);
                $this->preservePublicAgendaMetadata($message, $newObject, $sourceEvents);
                $this->prepareOutgoingSchedulingMessage($message, $newObject, $sourceEvents);

                $this->deliver($message);

                CalendarObjectHelper::updateScheduleStatus($newObject, $message);
            }
        });
    }

    protected function messagesNotIgnored(array $messages, array $ignore): array {
        return array_values(array_filter(
            $messages,
            fn(ITip\Message $message) => !in_array($message->recipient, $ignore)
        ));
    }

    /**
     * Runs the delivery of $messages with the user principals of their recipients and
     * senders resolved together, instead of one lookup per address during the delivery.
     * Messages the delivery ends up skipping only add their addresses to the same queries.
     */
    protected function withRecipientPrincipalsResolved(array $messages, callable $delivery): void {
        if (!$this->principalBackend instanceof BatchUserPrincipalLookup) {
            $delivery();
            return;
        }

        $this->principalBackend->withUserPrincipalsResolved(self::schedulingEmailAddresses($messages), $delivery);
    }

    private static function schedulingEmailAddresses(array $messages): array {
        $calendarAddresses = array_merge(...array_map(
            fn(ITip\Message $message) => [$message->recipient, $message->sender],
            $messages
        ));
        $emailAddresses = array_map(
            fn($calendarAddress) => self::emailAddressOf($calendarAddress),
            $calendarAddresses
        );

        return array_values(array_unique(array_filter($emailAddresses, fn($address) => $address !== null)));
    }

    /**
     * The address lookups strip a 'mailto:' scheme in any case (see Utils::getPrincipalByUri).
     */
    private static function emailAddressOf($calendarAddress): ?string {
        $isEmailAddress = is_string($calendarAddress) && stripos($calendarAddress, 'mailto:') === 0;

        return $isEmailAddress ? substr($calendarAddress, strlen('mailto:')) : null;
    }

    /**
     * Builds an iTIP broker with the ESN-specific significant change properties.
     */
    private function createBroker(array $changeProperties = []): ITip\Broker {
        $broker = new ITip\Broker();
        // Add SUMMARY, LOCATION, DESCRIPTION to significant change properties
        // These are important for email notifications even though they're not in RFC5546 list
        $broker->significantChangeProperties = array_merge(
            $broker->significantChangeProperties,
            ['SUMMARY', 'LOCATION', 'DESCRIPTION']
        );

        // OpenPaas extension properties (video conference / booking links) are neither
        // significant nor change properties in the RFC5546 default lists. A change limited
        // to one of them therefore yields hasChange=false, so the update never reaches the
        // attendee's synchronised calendar and per-attendee links can diverge. Track them as
        // change (not significant) properties so a link change propagates without resetting
        // participation status or re-sending the whole invitation.
        $broker->changeProperties = array_merge(
            $broker->changeProperties,
            ['X-OPENPAAS-VIDEOCONFERENCE', 'X-OPENPAAS-BOOKING-LINK'],
            $changeProperties
        );

        return $broker;
    }

    private function prepareOutgoingSchedulingMessage(ITip\Message $message, VCalendar $newObject, array $sourceEvents): void {
        if ($message->method === 'REQUEST') {
            // When a new attendee is added only to a RECURRENCE-ID override (not the master),
            // the Broker iterates only $attendee['newInstances'] which contains no 'master' key,
            // so it builds a message with just the override VEVENT. The attendee then receives
            // an orphaned exception with no knowledge of the recurring series.
            // Fix: inject the master VEVENT from $newObject so the attendee gets a complete
            // iTIP payload. Also strip RRULE from override VEVENTs (RFC 5545 §3.8.5.3 forbids
            // RRULE in a component that has RECURRENCE-ID; a misbehaving client may send it).
            $this->sanitizeOutgoingRequestMessage($message, $newObject, $sourceEvents);
        }
    }

    private function getReplyPropagationThreshold(): int {
        $threshold = Env::getInteger(
            'TW_CAL_REPLY_PROPAGATION_THRESHOLD',
            self::DEFAULT_REPLY_PROPAGATION_THRESHOLD
        );

        if ($threshold < 0) {
            return 0;
        }

        return $threshold;
    }

    private function shouldSkipReplyPropagation($oldObject): bool {
        $threshold = $this->getReplyPropagationThreshold();
        if ($threshold <= 0) {
            return false;
        }

        return $this->countEventAttendees($oldObject) >= $threshold;
    }

    private function countEventAttendees($calendarObject): int {
        $calendarObject = CalendarObjectHelper::readCalendarObject($calendarObject);
        if (!$calendarObject) {
            return 0;
        }

        $masterEvent = CalendarObjectHelper::findMasterEvent($calendarObject);
        if (!$masterEvent || !isset($masterEvent->ATTENDEE)) {
            return 0;
        }

        return CalendarObjectHelper::countUniqueAttendees($masterEvent->ATTENDEE);
    }

    /**
     * Correct a RECURRENCE-ID mismatch in incoming REPLY messages.
     *
     * Some CalDAV clients (e.g. Twake) create a new exception override when the
     * attendee accepts a moved occurrence.  Because the stored DTSTART is already
     * the moved time (e.g. 05:30 UTC), the client sets RECURRENCE-ID = DTSTART
     * (05:30 UTC) rather than preserving the original occurrence time (05:00 UTC)
     * that is the canonical RECURRENCE-ID in the organiser's calendar.
     *
     * Result: processMessageReply() receives RECURRENCE-ID:T053000Z but the
     * organiser's exception has RECURRENCE-ID:T050000Z → no match → silent no-op.
     *
     * Heuristic fix: if the REPLY carries a RECURRENCE-ID that does not match any
     * exception in the organiser's calendar, but that value equals the DTSTART of
     * exactly one of the organiser's exceptions, replace it with the canonical
     * RECURRENCE-ID so the broker can route the update correctly. The value is
     * kept when the master generates an occurrence at that instant: the REPLY
     * then targets it.
     */
    private function normalizeReplyRecurrenceId(ITip\Message $iTipMessage, VCalendar $organizerCalendar): void {
        $organizerOccurrences = new OrganizerOccurrences($organizerCalendar);
        foreach ($iTipMessage->message->select('VEVENT') as $replyVevent) {
            $replyRecurTs = CalendarObjectHelper::dateTimeTimestamp($replyVevent->{'RECURRENCE-ID'});
            if ($replyRecurTs === null) {
                continue; // No RECURRENCE-ID, or one that does not read as a date-time.
            }

            if ($organizerOccurrences->hasExceptionWithRecurrenceTimestamp($replyRecurTs)
                || $organizerOccurrences->masterGeneratesOccurrenceAt($replyRecurTs)) {
                continue; // Exact match on an override or a generated occurrence — no correction needed.
            }

            // No match by RECURRENCE-ID.  Try to find the single exception whose DTSTART
            // equals the REPLY's RECURRENCE-ID (the client used the moved time as key).
            $matchingException = $organizerOccurrences->findSingleExceptionByStartTimestamp($replyRecurTs);
            if ($matchingException) {
                // Correct: replace client's wrong RECURRENCE-ID with the canonical one.
                $replyVevent->{'RECURRENCE-ID'} = clone $matchingException->{'RECURRENCE-ID'};
            }
        }
    }

    /**
     * @param array|null $sourceEvents the VEVENTs of $sourceCalendar by recurrence key, when the caller
     *     already indexed them (it handles several messages of the same calendar)
     */
    protected function preservePublicAgendaMetadata(ITip\Message $message, VCalendar $sourceCalendar, ?array $sourceEvents = null): void {
        $sourceEvents ??= CalendarObjectHelper::indexEventsByRecurrenceKey($sourceCalendar);

        foreach ($message->message->select('VEVENT') as $messageEvent) {
            $sourceEvent = $sourceEvents[CalendarObjectHelper::recurrenceKey($messageEvent)] ?? null;
            if (!$sourceEvent) {
                continue;
            }

            foreach (self::PUBLIC_AGENDA_METADATA_PROPERTIES as $propertyName) {
                if ($messageEvent->select($propertyName)) {
                    continue;
                }

                foreach ($sourceEvent->select($propertyName) as $property) {
                    $messageEvent->add(clone $property);
                }
            }
        }
    }

    /**
     * Sanitises an outgoing REQUEST message that concerns a RECURRENCE-ID
     * override whose attendee is not present in the master VEVENT.
     *
     * The Sabre ITip\Broker builds each attendee's message by iterating only
     * the instances that attendee is invited to.  An attendee added exclusively
     * to an override (not the master) therefore receives a message with only
     * the override VEVENT — no master, no RRULE context.
     *
     * Two strategies are possible:
     *  A) Inject the master VEVENT → the attendee sees the whole recurring
     *     series in their calendar, including occurrences they are NOT part of.
     *     This confuses most calendar frontends.
     *  B) Strip RECURRENCE-ID (and any invalid RRULE) from the override VEVENT
     *     → the attendee receives a clean, standalone event for the one
     *     occurrence they were actually invited to.  If they are later invited
     *     to the master, the subsequent iTIP will carry the full master VEVENT
     *     and processMessage() will upgrade their entry naturally (same UID).
     *
     * Strategy B is applied here.
     *
     * As a secondary sanitisation, RRULE is stripped from any override VEVENT
     * (RFC 5545 §3.8.5.3: RRULE MUST NOT appear in a component that has
     * RECURRENCE-ID; some clients send it anyway).
     *
     * @param array|null $sourceEvents as for preservePublicAgendaMetadata()
     */
    private function sanitizeOutgoingRequestMessage(ITip\Message $message, VCalendar $sourceCalendar, ?array $sourceEvents = null): void {
        if ($this->shouldEnableEmailValarmRecipientScheduling()) {
            $this->filterEmailAlarmsForRecipient($message, $sourceEvents ?? CalendarObjectHelper::indexEventsByRecurrenceKey($sourceCalendar));
        }

        if (!CalendarObjectHelper::hasMasterEvent($message->message)) {
            // Override-only message: strip RRULE only (invalid per RFC 5545 §3.8.5.3
            // in a component that has RECURRENCE-ID), but KEEP RECURRENCE-ID.
            //
            // RECURRENCE-ID must be preserved so that when the attendee replies
            // (PARTSTAT change), the broker can route the REPLY back to the correct
            // occurrence in the organiser's calendar.  Without it, processMessage()
            // treats the REPLY as targeting the master VEVENT, propagating the
            // PARTSTAT change to all occurrences — which is wrong.
            //
            // Calendar clients that receive a VEVENT with RECURRENCE-ID but no
            // master VEVENT display it as a plain standalone event (the series
            // context is absent), so the attendee sees exactly one occurrence.
            foreach ($message->message->VEVENT as $vevent) {
                unset($vevent->RRULE);
            }
            return;
        }

        CalendarObjectHelper::stripRruleFromOverrides($message->message);
    }

    /**
     *
     * Override default method because:
     *  * user addresses must be the calendar owner ones to handle delegation
     *
     */
    function beforeUnbind($path) {

        // FIXME: We shouldn't trigger this functionality when we're issuing a
        // MOVE. This is a hack.
        if ($this->server->httpRequest->getMethod() === 'MOVE') return;

        $node = $this->server->tree->getNodeForPath($path);

        if (!$node instanceof ICalendarObject || $node instanceof ISchedulingObject) {
            return;
        }

        if (!$this->scheduleReply($this->server->httpRequest)) {
            return;
        }

        list($calendarPath,) = Utils::splitEventPath('/'.$path);

        if (!$calendarPath) {
            return;
        }

        $addresses = $this->fetchActorAddresses($calendarPath);

        if (empty($addresses)) {
            return;
        }

        // Shared instance: \ESN\Publisher\CalDAV\EventRealTimePlugin reads the very
        // same payload while handling this DELETE.
        $oldObject = VObjectCachePlugin::cacheFor($this->server)->read($node->get());

        // Cancelling a booking the chair organizer never accepted still has to reach the
        // booker, who is waiting on an answer; the attendees never saw the booking.
        $ignore = $this->shouldRestrictSchedulingToBooker($oldObject)
            ? PublicAgendaScheduleUtils::recipientsExceptBooker([$oldObject])
            : [];

        $messages = $this->messagesNotIgnored($this->createBroker()->parseEvent(null, $addresses, $oldObject), $ignore);

        $this->withRecipientPrincipalsResolved($messages, function () use ($messages, $oldObject) {
            $sourceEvents = null;
            foreach ($messages as $message) {
                $sourceEvents ??= CalendarObjectHelper::indexEventsByRecurrenceKey($oldObject);
                $this->preservePublicAgendaMetadata($message, $oldObject, $sourceEvents);
                $this->deliver($message);
            }
        });
    }

    /**
     * True while a public agenda booking is still awaiting the chair organizer's answer,
     * i.e. while nothing has happened worth telling anyone about.
     */
    protected function shouldSkipSchedulingForPendingPublicAgenda(?VCalendar $calendar): bool {
        return $calendar !== null && PublicAgendaScheduleUtils::isPubliclyCreatedAndChairOrganizerNeedsAction($calendar);
    }

    /**
     * True once a public agenda booking has been refused or is being cancelled: the
     * booker is owed an answer, the invited attendees were never told about it.
     */
    protected function shouldRestrictSchedulingToBooker(?VCalendar $calendar): bool {
        return $calendar !== null && PublicAgendaScheduleUtils::isPubliclyCreatedAndChairOrganizerNotAccepted($calendar);
    }

    /**
     * Fetches calendar owner email addresses
     *
     * @param $calendarPath
     * @return array
     * @throws \Sabre\DAV\Exception\NotFound
     */
    protected function fetchCalendarOwnerAddresses($calendarPath): array {
        $calendarNode = $this->server->tree->getNodeForPath($calendarPath);

        if ($calendarNode === null || !method_exists($calendarNode, 'getOwner')) {
            return [];
        }

        $owner = $calendarNode->getOwner();
        if ($owner === null) {
            return [];
        }

        $resourceAddresses = $this->getResourceOwnerAddresses($owner);
        if ($resourceAddresses !== null) {
            return $resourceAddresses;
        }

        return $this->getAddressesForPrincipalSafely($owner);
    }

    /**
     * The addresses of whoever the change is attributed to, which is the calendar owner.
     *
     * A team calendar is attributed to the connected member instead of to the technical
     * team-calendar owner, otherwise the iTIP broker cannot match ORGANIZER:mailto:<member>
     * with the scheduling identity.
     *
     * This is who acts, not necessarily who the resulting messages are sent under: see
     * resolveSchedulingAddresses() for the latter.
     */
    protected function fetchActorAddresses($calendarPath, ?bool $isTeamCalendar = null): array {
        if ($isTeamCalendar === null) {
            $isTeamCalendar = $this->isTeamCalendarPath($calendarPath);
        }

        if (!$isTeamCalendar) {
            return $this->fetchCalendarOwnerAddresses($calendarPath);
        }

        $authPlugin = $this->server->getPlugin('auth');
        return $authPlugin ? $this->getAddressesForPrincipalSafely($authPlugin->getCurrentPrincipal()) : [];
    }

    /**
     * Picks the identity scheduling runs under.
     *
     * A team calendar schedules under the ORGANIZER carried by the object rather than under
     * its technical owner, so that members can organise on their own behalf. That address is
     * client supplied, hence it is only granted to a write-enabled member; otherwise we fall
     * back to the connected user, who can still reply as an attendee but cannot send
     * invitations in somebody else's name.
     *
     * Nor in the name of a member for an event that member organizes outside this calendar:
     * UIDs are only unique within a calendar, so a member could otherwise create a copy of
     * another member's event here and rewrite or cancel its attendees' copies in their name.
     */
    protected function resolveSchedulingAddresses(string $calendarPath, bool $isTeamCalendar, VCalendar $vCal, array $actorAddresses): array {
        if (!$isTeamCalendar) {
            return $actorAddresses;
        }

        $organizerAddress = $this->extractSingleOrganizerAddress($vCal);

        return $organizerAddress && $this->mayScheduleAsOrganizer($organizerAddress, $calendarPath)
            && !$this->organizesItOutsideTeamCalendar($organizerAddress, $vCal, $calendarPath, $actorAddresses)
            ? [$organizerAddress]
            : $actorAddresses;
    }

    private function organizesItOutsideTeamCalendar(string $organizerAddress, VCalendar $vCal, string $calendarPath, array $actorAddresses): bool {
        $actors = array_map(fn($address) => $this->calendarAddressValue($address), $actorAddresses);
        $uid = isset($vCal->VEVENT->UID) ? (string) $vCal->VEVENT->UID : '';
        if ($uid === '' || in_array($this->calendarAddressValue($organizerAddress), $actors, true)) {
            return false;
        }

        try {
            return $this->organizesCopyOutsideTeamCalendar($organizerAddress, $uid, $calendarPath);
        } catch (\Throwable $e) {
            // Unparsable stored data or a backend failure: do not schedule in the organizer's name
            $this->logger->warning('Team calendar organizer lookup failed', ['reason' => get_class($e) . ': ' . $e->getMessage()]);
            return true;
        }
    }

    /**
     * Whether $calendarPath may send scheduling messages in the name of $organizerAddress.
     *
     * The organizer address comes from client supplied iCalendar data, so it is only granted
     * to a write-enabled sharee of that calendar. Members of a team calendar do organise on
     * one another's behalf, which is why any write-enabled member qualifies, but nobody may
     * invite in the name of somebody outside the calendar.
     */
    protected function mayScheduleAsOrganizer(string $organizerAddress, string $calendarPath): bool {
        $organizerPrincipal = Utils::getPrincipalByUri($organizerAddress, $this->server);
        if (!$organizerPrincipal) {
            return false;
        }

        try {
            $calendarNode = $this->server->tree->getNodeForPath($calendarPath);
        } catch (\Sabre\DAV\Exception\NotFound $e) {
            return false;
        }

        if (!method_exists($calendarNode, 'getInvites')) {
            return false;
        }

        foreach ($calendarNode->getInvites() as $sharee) {
            if ($this->normalizePrincipal($sharee->principal ?? null) === $this->normalizePrincipal($organizerPrincipal)
                && $this->isWriteEnabledAccess((int) ($sharee->access ?? 0))) {
                return true;
            }
        }

        return false;
    }

    private function isWriteEnabledAccess(int $access): bool {
        return in_array($access, [SharingPlugin::ACCESS_READWRITE, SharingPlugin::ACCESS_ADMINISTRATION], true);
    }

    private function normalizePrincipal(?string $principal): ?string {
        return $principal === null ? null : trim($principal, '/');
    }

    protected function isTeamCalendarPath(string $calendarPath): bool {
        $calendarNode = $this->server->tree->getNodeForPath($calendarPath);
        $owner = ($calendarNode !== null && method_exists($calendarNode, 'getOwner')) ? $calendarNode->getOwner() : null;

        return Utils::isTeamCalendarFromPrincipal($owner);
    }

    protected function shouldValidateAttendeeSchedulingObjectChange(string $objectPath, bool $isTeamCalendar): bool {
        return !$isTeamCalendar || !$this->canWriteCalendarObject($objectPath);
    }

    protected function extractSingleOrganizerAddress(VCalendar $vCal): ?string {
        $organizerAddresses = [];
        foreach ($vCal->select('VEVENT') as $vevent) {
            if (isset($vevent->ORGANIZER)) {
                $organizerAddresses[] = (string)CalendarObjectHelper::calendarAddress($vevent->ORGANIZER);
            }
        }

        $uniqueOrganizerAddresses = array_unique(array_map('strtolower', $organizerAddresses));
        if (count($uniqueOrganizerAddresses) !== 1) {
            return null;
        }

        return reset($organizerAddresses) ?: null;
    }

    /**
     * For resource principals, gets the email address directly from principal
     * properties to avoid issues with getAddressesForPrincipal() failing
     * (issue #195). Returns null when the owner is not a resource or the
     * lookup fails, so the caller can fall back to the standard method.
     */
    private function getResourceOwnerAddresses($owner): ?array {
        if (!$this->canResolveResourceEmail($owner)) {
            return null;
        }

        try {
            $principalInfo = $this->principalBackend->getPrincipalByPath($owner);
            $email = $principalInfo['{http://sabredav.org/ns}email-address'] ?? null;
            if (is_string($email) && !empty($email)) {
                return ['mailto:' . $email];
            }
        } catch (\Throwable $e) {
            // Log but continue to try standard method
            $this->logger->debug('Failed to get resource email from principal backend', [
                'principal' => $owner,
                'exception' => get_class($e) . ': ' . $e->getMessage()
            ]);
        }

        return null;
    }

    private function canResolveResourceEmail($owner): bool {
        return strpos($owner, 'principals/resources/') === 0
            && $this->principalBackend
            && method_exists($this->principalBackend, 'getPrincipalByPath');
    }

    private function getAddressesForPrincipalSafely($owner): array {
        try {
            $addresses = $this->getAddressesForPrincipal($owner);
            // getAddressesForPrincipal may return null, ensure we return an array
            return $addresses ?: [];
        } catch (\Sabre\DAV\Exception $e) {
            // If we can't get addresses for the principal (e.g. NotFound), log and return empty array
            $this->logger->warning('Failure getting address for principal (DAV Exception)', [
                'principal' => $owner,
                'exception' => get_class($e) . ': ' . $e->getMessage()
            ]);
            return [];
        } catch (\Throwable $e) {
            // Catch any other errors (TypeError, etc.) that might occur
            // This can happen with resources or malformed data
            $this->logger->warning('Failure getting address for principal (Throwable)', [
                'principal' => $owner,
                'exception' => get_class($e) . ': ' . $e->getMessage()
            ]);
            return [];
        }
    }
}
