<?php
namespace ESN\CalDAV\Schedule;

use ESN\CalDAV\TeamCalendarSchedulingRecipientPlugin;
use ESN\DAV\VObjectCachePlugin;
use ESN\Utils\Utils;
use Sabre\CalDAV\ICalendarObject;
use Sabre\CalDAV\Schedule\ISchedulingObject;
use Sabre\DAV\Exception\NotFound;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\ITip;
use Sabre\VObject\Reader;

/**
 * Async scheduling plugin — the sole scheduling plugin registered in esn.php.
 *
 * Instead of writing directly into attendee calendars and inboxes,
 * this plugin buffers all recipients and publishes a single AMQP message
 * to 'calendar:itip:localDelivery'. Twake Calendar Side Service consumes
 * that message and fans out individual ITIP calls back to Sabre.
 *
 * Extends ESN\CalDAV\Schedule\Plugin to inherit:
 *   - fetchCalendarOwnerAddresses()      [changed to protected]
 *   - processICalendarChange()
 *   - shouldSkipUnchangedOccurrence()
 *   - deliver() healthcheck overrides
 *   - Public Agenda logic
 */
class AMQPSchedulePlugin extends Plugin {

    const TOPIC_LOCAL_DELIVERY = 'calendar:itip:localDelivery';

    private $amqpPublisher;

    /**
     * The deliveries to publish once the write is stored. Their 'message' is kept as the broker built it: the copies
     * of one event share their values, which the ICS of each recipient would repeat.
     */
    private $pendingDeliveries = [];
    private $currentOldMessage = null;
    private $currentCalendarId = null;
    private $localRecipientsOnly = false;

    public function __construct($amqpPublisher, $principalBackend = null) {
        parent::__construct($principalBackend);
        $this->amqpPublisher = $amqpPublisher;
    }

    function initialize(\Sabre\DAV\Server $server) {
        parent::initialize($server);
        // Flush only after successful storage to avoid publishing on 500 errors.
        $server->on('afterCreateFile',   [$this, 'afterWrite']);
        $server->on('afterWriteContent', [$this, 'afterWrite']);
        $server->on('afterUnbind',       [$this, 'afterUnbindFlush']);
        $server->on('calendarObjectUpdatedByServer', [$this, 'scheduleServerUpdate']);
    }

    /**
     * The parse cache for the request being handled.
     */
    private function vObjectCache() {
        return VObjectCachePlugin::cacheFor($this->server);
    }

    function afterWrite() {
        $this->flushDeliveries();
    }

    function afterUnbindFlush() {
        $this->flushDeliveries();
    }

    function scheduleServerUpdate(string $oldCalendarData, string $newCalendarData, string $calendarPath,
                                  array $changeProperties = [], bool $localRecipientsOnly = false) {
        if (!$this->scheduleReply($this->server->httpRequest)) {
            return;
        }

        $oldCalendar = CalendarObjectHelper::readCalendarObject($oldCalendarData);
        $newCalendar = CalendarObjectHelper::readCalendarObject($newCalendarData);
        if (!$oldCalendar || !$newCalendar) {
            return;
        }

        $this->localRecipientsOnly = $localRecipientsOnly;
        try {
            // Server-originated changes are scheduled as the organizer, not the actor.
            $organizer = $this->extractSingleOrganizerAddress($newCalendar);
            if (!$organizer) {
                return;
            }

            $this->currentOldMessage = $oldCalendarData;
            $this->currentCalendarId = basename($calendarPath);
            $modified = false;
            $this->processICalendarChange($oldCalendar, $newCalendar, [$organizer], [], $modified, $changeProperties);
            $this->flushDeliveries();
        } finally {
            $this->localRecipientsOnly = false;
            $oldCalendar->destroy();
            $newCalendar->destroy();
        }
    }

    /**
     * Buffer recipients for AMQP publish on PUT/POST.
     *
     * Falls back to synchronous parent delivery on ITIP requests (from
     * Twake Calendar Side Service) to prevent an infinite loop:
     *   consumer → POST /itip → scheduleLocalDelivery → AMQP → consumer → ...
     *
     * ITipPlugin calls this method directly (ITipPlugin.php:73):
     *   $this->server->getPlugin('caldav-schedule')->scheduleLocalDelivery($message)
     * so the loop guard must live here, not in calendarObjectChange.
     */
    function scheduleLocalDelivery(ITip\Message $iTipMessage) {
        $req = $this->server->httpRequest;
        if (self::isItipRequest($req)) {
            $this->assertCanAccessItipRequestPath($req);

            if (strtoupper((string)$iTipMessage->method) === 'COUNTER') {
                $this->handleItipCounterLocalDelivery($iTipMessage, $req);
                return;
            }

            // ITIP call from Twake Calendar Side Service (via custom ITIP verb or
            // POST /itip) — use synchronous delivery.
            // EventRealTimePlugin will fire via the 'iTip' hook and publish real-time notifications.
            parent::scheduleLocalDelivery($iTipMessage);
            return;
        }

        if ($this->localRecipientsOnly
            && !Utils::getPrincipalByUri($iTipMessage->recipient, $this->server)) {
            $iTipMessage->scheduleStatus = '1.0';
            return;
        }

        // Key includes recipient: CANCEL (and other methods) generate a personalized ICS per
        // attendee (only that attendee in the ATTENDEE field). Grouping by method|uid only would
        // store the first attendee's ICS and discard the rest, delivering the wrong (or an
        // incomplete) ICS to every subsequent attendee.
        $key = $iTipMessage->method . '|' . $iTipMessage->uid . '|' . $iTipMessage->recipient;

        if (!isset($this->pendingDeliveries[$key])) {
            $this->pendingDeliveries[$key] = [
                'sender'     => $iTipMessage->sender,
                'method'     => $iTipMessage->method,
                'uid'        => $iTipMessage->uid,
                'message'    => $iTipMessage->message,
                'hasChange'  => $iTipMessage->hasChange,
                'recipients' => [],
            ];
        } elseif ($iTipMessage->method === 'REPLY') {
            // The broker emits one REPLY per changed occurrence. Keep them in one
            // delivery so replies for overrides are not discarded behind the master.
            // They are kept parsed, and serialized once when the deliveries are flushed.
            $this->pendingDeliveries[$key]['mergedReply'] ??= $this->readPendingReply($this->pendingDeliveries[$key]['message']->serialize());
            $this->mergeReplyOccurrences($this->pendingDeliveries[$key]['mergedReply'], $iTipMessage);
            $this->pendingDeliveries[$key]['hasChange'] = $this->pendingDeliveries[$key]['hasChange'] || $iTipMessage->hasChange;
        }

        if (!in_array($iTipMessage->recipient, $this->pendingDeliveries[$key]['recipients'], true)) {
            $this->pendingDeliveries[$key]['recipients'][] = $iTipMessage->recipient;
        }

        // '1.0' (no description text) — short-circuits EventRealTimePlugin.schedule()
        // which treats the pending status code as a delivery that did not happen yet.
        $iTipMessage->scheduleStatus = '1.0';
    }

    private static function isItipRequest(RequestInterface $request): bool {
        return $request->getMethod() === 'ITIP' || $request->getPath() === 'itip';
    }

    /**
     * Buffering a delivery for the broker looks no recipient up: resolving them together
     * beforehand only pays off when scheduleLocalDelivery() does, i.e. on synchronous
     * ITIP deliveries and when only the local recipients are kept.
     */
    protected function withRecipientPrincipalsResolved(array $messages, callable $delivery): void {
        if (!self::isItipRequest($this->server->httpRequest) && !$this->localRecipientsOnly) {
            $delivery();
            return;
        }

        parent::withRecipientPrincipalsResolved($messages, $delivery);
    }

    /**
     * The pending REPLY, with its VEVENTs indexed by the occurrence they answer for.
     */
    private function readPendingReply(string $pendingReply): array {
        $calendar = Reader::read($pendingReply);
        $occurrences = [];
        foreach ($calendar->select('VEVENT') as $event) {
            $occurrences[$this->occurrenceKey($event)][] = $event;
        }

        return ['calendar' => $calendar, 'occurrences' => $occurrences];
    }

    private function mergeReplyOccurrences(array &$reply, ITip\Message $iTipMessage): void {
        // Each broker REPLY already contains all VTIMEZONEs from the same source calendar.
        // A later REPLY for an occurrence already pending replaces it: the latest answer wins,
        // and the organizer never receives two VEVENTs for one instant.
        foreach ($iTipMessage->message->select('VEVENT') as $event) {
            $occurrence = $this->occurrenceKey($event);
            foreach ($reply['occurrences'][$occurrence] ?? [] as $pending) {
                $reply['calendar']->remove($pending);
            }
            $reply['occurrences'][$occurrence] = [$reply['calendar']->add(clone $event)];
        }
    }

    /**
     * Identifies the occurrence a VEVENT answers for: 'master' without RECURRENCE-ID,
     * otherwise its instant as a UTC timestamp, so that a floating and a UTC
     * RECURRENCE-ID for the same instant designate the same occurrence.
     */
    private function occurrenceKey(\Sabre\VObject\Component $event): string {
        $recurrenceId = $event->{'RECURRENCE-ID'};
        if (!$recurrenceId) {
            return 'master';
        }
        try {
            return (string)$recurrenceId->getDateTime(new \DateTimeZone('UTC'))->getTimestamp();
        } catch (\Throwable $e) {
            return (string)$recurrenceId;
        }
    }

    private function assertCanAccessItipRequestPath(RequestInterface $request): void {
        // Internal callback from Twake side-service uses POST /itip.
        if ($request->getPath() === 'itip') {
            return;
        }

        $requestPath = $request->getPath();
        try {
            $this->server->tree->getNodeForPath($requestPath);
        } catch (NotFound $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new NotFound('ITIP request path is not accessible');
        }
    }

    private function handleItipCounterLocalDelivery(ITip\Message $iTipMessage, RequestInterface $req): void {
        list($calendarPath,) = Utils::splitEventPath('/' . ltrim($req->getPath(), '/'));
        $calendarId = $calendarPath ? basename($calendarPath) : null;
        $oldMessage = $this->resolveCounterOldMessage($iTipMessage);

        // Keep synchronous delivery for ITIP path.
        parent::scheduleLocalDelivery($iTipMessage);

        $payload = [
            'sender' => $iTipMessage->sender,
            'method' => $iTipMessage->method,
            'uid' => $iTipMessage->uid,
            'message' => $iTipMessage->message->serialize(),
            'hasChange' => $iTipMessage->hasChange,
            'recipients' => [$iTipMessage->recipient],
        ];
        if ($calendarId !== null) {
            $payload['calendarId'] = $calendarId;
        }
        if ($oldMessage !== null) {
            $payload['oldMessage'] = $oldMessage;
        }
        $payload['connectedUser'] = $this->getConnectedUser();

        $this->publishLocalDelivery($payload);
    }

    /**
     * The previous revision is the organizer's copy when the organizer is local, in a calendar
     * they own or in a Team Calendar they organize it from, otherwise the sender's own copy:
     * the one ITipPlugin found naming the recipient as ORGANIZER. The request path is never
     * read: the ITIP verb is accepted on any path and the tree applies no ACL, so reading it
     * would mail any event of the tenant to an address the sender chooses.
     */
    private function resolveCounterOldMessage(ITip\Message $iTipMessage): ?string {
        $recipientPrincipal = Utils::getPrincipalByUri($iTipMessage->recipient, $this->server);
        $oldMessage = $recipientPrincipal
            ? $this->storedCopyOf($recipientPrincipal, $iTipMessage) ?? $this->teamCalendarCopyOf($recipientPrincipal, $iTipMessage)
            : null;
        if ($oldMessage !== null) {
            return $oldMessage;
        }

        $senderPrincipal = Utils::getPrincipalByUri($iTipMessage->sender, $this->server);
        return $senderPrincipal ? $this->storedCopyOf($senderPrincipal, $iTipMessage) : null;
    }

    // The Team Calendar copy the recipient organizes, as ITipPlugin::findTeamCalendarOrganizers() finds it.
    private function teamCalendarCopyOf(string $principalUri, ITip\Message $iTipMessage): ?string {
        $plugin = $this->server->getPlugin(TeamCalendarSchedulingRecipientPlugin::PLUGIN_NAME);
        if (!$plugin) {
            return null;
        }

        try {
            foreach ($plugin->findCalendarObjectPathsWithoutSchedulingRecipient('calendars/' . basename($principalUri), $iTipMessage->uid) as $path) {
                $data = $this->server->tree->getNodeForPath($path)->get();
                $data = is_resource($data) ? stream_get_contents($data) : $data;
                if ($this->isOrganizedBy($data, $iTipMessage->recipient)) {
                    return $data;
                }
            }
        } catch (\Throwable $e) {
            // Unreadable stored data (the vobject fork also throws Error): fall back to the sender's copy
            return null;
        }

        return null;
    }

    private function isOrganizedBy(string $calendarData, string $address): bool {
        $address = strtolower($address);
        foreach ($this->vObjectCache()->read($calendarData)->select('VEVENT') as $vevent) {
            if (isset($vevent->ORGANIZER) && strtolower((string) $vevent->ORGANIZER) === $address) {
                return true;
            }
        }

        return false;
    }

    private function storedCopyOf(string $principalUri, ITip\Message $iTipMessage): ?string {
        $result = Utils::getEventObjectFromAnotherPrincipalHome(
            $principalUri,
            $iTipMessage->uid,
            $iTipMessage->method,
            $this->server
        );

        return $result ? $result[1] : null;
    }

    /**
     * Override calendarObjectChange to capture oldMessage and flush deliveries.
     */
    function calendarObjectChange(
        RequestInterface $request,
        ResponseInterface $response,
        VCalendar $vCal,
        $calendarPath,
        &$modified,
        $isNew
    ) {
        $this->discardDeliveriesOfRefusedWrite();

        if (self::isItipRequest($request) || !$this->scheduleReply($this->server->httpRequest)) {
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

        $this->currentCalendarId = basename($calendarPath);
        $oldObj = null;
        if (!$isNew) {
            $node = $this->server->tree->getNodeForPath($request->getPath());
            $this->currentOldMessage = $node->get();
            // Shared instance, as in the parent's calendarObjectChange: the
            // checks below and the iTIP broker only read the previous revision.
            $oldObj = $this->vObjectCache()->read($this->currentOldMessage);
        }

        $isAttendeeCalendarWrite = $this->isAttendeeCalendarWrite($oldObj ?? $vCal, $isTeamCalendar, $actorAddresses);
        $this->ensureManagedEmailValarmUids($vCal, $isAttendeeCalendarWrite, $modified);

        if ($oldObj && $this->shouldValidateAttendeeSchedulingObjectChange($request->getPath(), $isTeamCalendar)) {
            $this->assertAllowedAttendeeSchedulingObjectChange($oldObj, $vCal, $actorAddresses);
        }

        $ignore = $restrictToBooker
            ? PublicAgendaScheduleUtils::recipientsExceptBooker([$oldObj, $vCal])
            : [];

        $this->processICalendarChange($oldObj, $vCal, $schedulingAddresses, $ignore, $modified);
        // flushDeliveries() is called in afterCreateFile/afterWriteContent.
    }

    /**
     * Override beforeUnbind to buffer CANCEL recipients on DELETE via AMQP.
     *
     * Without this override the parent's synchronous beforeUnbind would fire
     * and write directly into attendee calendars, bypassing AMQP entirely.
     */
    function beforeUnbind($path) {
        $this->discardDeliveriesOfRefusedWrite();

        if ($this->server->httpRequest->getMethod() === 'MOVE') return;

        $node = $this->server->tree->getNodeForPath($path);

        if (!$node instanceof ICalendarObject || $node instanceof ISchedulingObject) {
            return;
        }

        if (!$this->scheduleReply($this->server->httpRequest)) {
            return;
        }

        list($calendarPath,) = Utils::splitEventPath('/' . $path);
        if (!$calendarPath) return;

        $this->currentCalendarId = basename($calendarPath);
        $addresses = $this->fetchActorAddresses($calendarPath);
        if (empty($addresses)) return;

        $nodeIcs = $node->get();

        // The ITip Broker crashes on exception-only calendars (VEVENT with RECURRENCE-ID but no
        // master VEVENT): it tries DateTimeParser::parse("master") → InvalidDataException.
        // This happens when an attendee invited to a single occurrence deletes it — their stored
        // calendar object has no master VEVENT (RRULE stripped by sanitizeOutgoingRequestMessage).
        //
        // Fix: fetch the organizer's full calendar (which has the master VEVENT + the override
        // with this attendee) and pass it to the Broker so it can generate a proper REPLY.
        $nodeIcs = $this->resolveFullCalendarForBroker($nodeIcs) ?: $nodeIcs;
        $sourceCalendar = CalendarObjectHelper::readCalendarObject($nodeIcs, $this->vObjectCache());

        // Cancelling a booking the chair organizer never accepted still has to reach the
        // booker, who is waiting on an answer; the attendees never saw the booking.
        // $sourceCalendar is also what goes to the Broker below, so both see the
        // same recipients once resolveFullCalendarForBroker() has had its say.
        $ignore = $this->shouldRestrictSchedulingToBooker($sourceCalendar)
            ? PublicAgendaScheduleUtils::recipientsExceptBooker([$sourceCalendar])
            : [];

        $broker = new ITip\Broker();
        $broker->significantChangeProperties = array_merge(
            $broker->significantChangeProperties,
            ['SUMMARY', 'LOCATION', 'DESCRIPTION']
        );
        // Hand the broker the object rather than the ICS: given a string it parses
        // it itself, which is the same payload a third time.
        $messages = $this->messagesNotIgnored($broker->parseEvent(null, $addresses, $sourceCalendar), $ignore);

        $this->withRecipientPrincipalsResolved($messages, function () use ($messages, $sourceCalendar) {
            $sourceEvents = null;
            foreach ($messages as $message) {
                if ($sourceCalendar) {
                    $sourceEvents ??= CalendarObjectHelper::indexEventsByRecurrenceKey($sourceCalendar);
                    $this->preservePublicAgendaMetadata($message, $sourceCalendar, $sourceEvents);
                }
                $this->deliver($message);
            }
        });
        // flushDeliveries() is called in afterUnbind.
    }

    /**
     * A stored write publishes its deliveries: those still pending when another one starts belong to a write refused
     * after it was scheduled.
     */
    private function discardDeliveriesOfRefusedWrite(): void {
        $this->pendingDeliveries = [];
        $this->currentOldMessage = null;
        $this->currentCalendarId = null;
    }

    /**
     * When a calendar ICS has no master VEVENT (exception-only, e.g. an attendee invited to
     * a single occurrence), fetch the organizer's full calendar for the same UID so the ITip
     * Broker has a complete event to work with.
     *
     * Returns the organizer's ICS string on success, or null if unavailable (external organizer,
     * permission error, not found) — callers must fall back to the original ICS.
     */
    private function resolveFullCalendarForBroker(string $ics): ?string {
        // Shared instance: read only, and never destroy()ed here -- the caller
        // goes on to use this very object as $sourceCalendar.
        $vCal = $this->vObjectCache()->read($ics);

        $vevents = $vCal->select('VEVENT');
        if (!$vevents) {
            return null; // No event (a task, a journal): nothing to resolve.
        }

        $hasMaster = false;
        foreach ($vevents as $vevent) {
            if (!isset($vevent->{'RECURRENCE-ID'})) {
                $hasMaster = true;
                break;
            }
        }

        if ($hasMaster) {
            return null; // Nothing to fix — caller uses original ICS as-is.
        }

        // Pick organizer and UID from the first (only) exception VEVENT.
        $exceptionVevent = $vCal->VEVENT;
        $organizerRaw    = isset($exceptionVevent->ORGANIZER) ? (string)$exceptionVevent->ORGANIZER : null;
        $uid             = isset($exceptionVevent->UID)       ? (string)$exceptionVevent->UID       : null;

        if (!$organizerRaw || !$uid) {
            return null;
        }

        $organizerPrincipal = Utils::getPrincipalByUri($organizerRaw, $this->server);
        if (!$organizerPrincipal) {
            return null; // External organizer — can't fetch their calendar.
        }

        $result = Utils::getEventObjectFromAnotherPrincipalHome(
            $organizerPrincipal, $uid, 'REQUEST', $this->server
        );

        if (!$result) {
            return null;
        }

        list(, $organizerIcs) = $result;
        return $organizerIcs ?: null;
    }

    /**
     * Publish one AMQP message per group (method+uid+recipient) and reset the buffer. Each one is serialized, published
     * and freed before the next.
     */
    private function flushDeliveries() {
        $pendingDeliveries = $this->pendingDeliveries;
        $this->pendingDeliveries = [];

        foreach ($pendingDeliveries as $delivery) {
            $calendar = $delivery['mergedReply']['calendar'] ?? $delivery['message'];
            unset($delivery['mergedReply']);
            $delivery['message'] = $calendar->serialize();
            $calendar->destroy();

            if (!empty($this->currentOldMessage)) {
                $delivery['oldMessage'] = $this->currentOldMessage;
            }
            if ($this->currentCalendarId !== null) {
                $delivery['calendarId'] = $this->currentCalendarId;
            }
            $delivery['connectedUser'] = $this->getConnectedUser();
            $this->publishLocalDelivery($delivery);
        }
        $this->currentOldMessage  = null;
        $this->currentCalendarId  = null;
    }

    /**
     * Clients may store non-UTF-8 parameter values (Sabre only converts property
     * values), which json_encode() rejects by returning false: substitute them
     * rather than publishing an empty message, and never publish a payload that
     * could not be encoded.
     */
    private function publishLocalDelivery(array $payload): void {
        try {
            $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            error_log('Could not encode iTIP local delivery for ' . \ESN\Utils\Utils::quoted($payload['uid'] ?? '?') . ': ' . $e->getMessage());
            return;
        }

        $this->amqpPublisher->publish(self::TOPIC_LOCAL_DELIVERY, $json);
    }

    /**
     * Returns the principal URI of the currently authenticated user, i.e. who
     * actually performed the action, so consumers can audit who did what (and
     * not just deduce the resource owner). Returns null when no user is
     * authenticated.
     */
    private function getConnectedUser() {
        $authPlugin = $this->server->getPlugin('auth');

        return $authPlugin ? $authPlugin->getCurrentPrincipal() : null;
    }
}
