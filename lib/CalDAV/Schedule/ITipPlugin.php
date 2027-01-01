<?php

namespace ESN\CalDAV\Schedule;

use ESN\CalDAV\SharedCalendar;
use ESN\CalDAV\TeamCalendarSchedulingRecipientPlugin;
use ESN\CalDAV\VideoConferenceDecorator;
use \Sabre\VObject;
use \Sabre\VObject\ITip\Message;
use \Sabre\DAV;
use \Sabre\DAV\Exception\BadRequest;
use ESN\DAVACL\PrincipalBackend\BatchUserPrincipalLookup;
use ESN\Utils\ComponentNamedProperties;
use ESN\Utils\SingleDocument;
use ESN\Utils\Utils;
use ESN\DAV\Sharing\Plugin as SharingPlugin;


class ITipPlugin extends \Sabre\DAV\ServerPlugin {

    // Exact case: the iTIP broker and the realtime publisher compare the method as is
    const SUPPORTED_METHODS = ['REQUEST', 'REPLY', 'CANCEL', 'COUNTER'];

    protected $server;
    private $principalBackend;

    function __construct($principalBackend = null)
    {
        $this->principalBackend = $principalBackend;
    }

    function initialize(DAV\Server $server)
    {
        $this->server = $server;
        $server->on('method:ITIP', [$this, 'iTip'], 80);
        // Also handle POST /itip — the Twake Calendar Side Service consumer
        // uses standard POST rather than the custom ITIP verb. Priority 75 so
        // this runs before the handlers that resolve the request path in the
        // DAV tree: 'itip' is a virtual route, they would 404 on it.
        $server->on('method:POST', [$this, 'handlePost'], 75);
    }

    function handlePost($request, $response)
    {
        if ($request->getPath() !== 'itip') {
            return true;
        }
        return $this->iTip($request);
    }

    function getPluginName()
    {
        return 'ITipPlugin';
    }

    /**
     * Use this method to tell the server this plugin defines additional
     * HTTP methods.
     *
     * This method is passed a uri. It should only return HTTP methods that are
     * available for the specified uri.
     *
     * @param string $path
     * @return array
     */
    function getHTTPMethods($path)
    {
        return ['ITIP'];
    }

    /**
     * This is the method called when a user receives an invitation through EMAIL.
     */
    function iTip($request)
    {
        $payload = json_decode($request->getBodyAsString());
        $this->assertWellFormedPayload($payload);
        $issetdef = $this->propertyOrDefault($payload);

        $calendar = $this->parseCalendar($payload->ical);
        if (!$this->carriesOnlyPayloadUid($calendar, $payload->uid)) {
            throw new BadRequest('The UID of every component of ical must be the given uid');
        }

        $message = new ReceivedMessage();
        $message->component = 'VEVENT';
        $message->uid = $payload->uid;
        $message->method = $issetdef('method', 'REQUEST');
        $message->sequence = (int) $issetdef('sequence', 0);
        $message->message = $calendar;
        // Never the replyTo of the payload: it is the Reply-To header of the mail, which nothing
        // authenticates, while the mail layer aligns the sender with the ical.
        $message->sender = $this->resolveSenderFromItipMessage($message, $payload->sender);
        $message->recipient = 'mailto:' . $payload->recipient;

        if ($message->method === 'COUNTER') {
            if (!$this->authenticatedCanActAsSender($message, true)) {
                return $this->send(403, null);
            }
            if (!$this->hasValidStarts($message->message)) {
                throw new BadRequest('ical holds an invalid DTSTART');
            }
            if ($this->counterProposesPastStart($message->message)) {
                throw new BadRequest('A COUNTER must not propose a start in the past');
            }
        } elseif (!$this->recipientMatchesCurrentUser($message)) {
            return $this->send(403, null);
        }

        // The target calendar is decided upstream by the mail layer: the request explicitly
        // targets the recipient's calendar, and recipientMatchesCurrentUser() above already
        // asserts the authenticated principal owns it. We deliberately do NOT re-derive
        // participation by string-matching the recipient address against the ICS
        // ORGANIZER/ATTENDEE: that address can legitimately be an alias, a group/list address
        // or any address the mail layer resolved to this user. The routing decision (the URL)
        // is authoritative, so we honor it and deliver onto the targeted calendar.

        // Local iTIP delivery writes straight to the recipient's calendar and inbox,
        // bypassing calendarObjectChange where PUT filters these links.
        $attachmentPlugin = $this->server->getPlugin('caldav-binary-attachment');
        if ($attachmentPlugin) {
            $attachmentPlugin->filterCalendar($message->message);
        }
        $videoPlugin = $this->server->getPlugin('caldav-videoconference');
        if ($videoPlugin) {
            $videoPlugin->filterCalendar($message->message);
        } else {
            // Keep video decoration for servers without the optional plugin.
            VideoConferenceDecorator::decorate($message->message);
        }
        $this->filterEmailAlarms($message);

        // Looked up last: a proposal refused for another reason must not tell who organizes the event.
        if ($message->method === 'COUNTER' && !$this->recipientIsStoredOrganizer($message)) {
            return $this->send(403, null);
        }

        if($message->method !== 'COUNTER'){
            $this->server->getPlugin('caldav-schedule')->scheduleLocalDelivery($message);
            $this->server->emit('iTip', [$message]);
        } else {
            try {
                $this->server->emit('schedule', [$message]);
            } catch (DAV\Exception\NotFound $e) {
                // The request path does not exist: answered like a recipient who does not organize the
                // event, otherwise such a path would tell who does without sending them anything.
                return $this->send(403, null);
            }
        }

        return $this->send(204, null);
    }

    function send($code, $body, $setContentType = true)
    {
        if (!isset($code)) {
            return true;
        }

        if ($body) {
            if ($setContentType) {
                $this->server->httpResponse->setHeader('Content-Type', 'application/json; charset=utf-8');
            }
            $this->server->httpResponse->setBody(\ESN\Utils\Utils::jsonEncode($body));
        }
        $this->server->httpResponse->setStatus($code);
        
        return false;
    }

    // The platform mails the ATTENDEEs of a stored EMAIL alarm from its own address: an outside organizer
    // schedules none, one of the platform only reminds the recipient. The sender is client-controlled:
    // posing as a user of the platform must not reach anyone but the recipient.
    private function filterEmailAlarms(ReceivedMessage $message): void
    {
        EmailAlarms::dropMisnamedProperties($message->message);
        if (!EmailAlarms::isIn($message->message)) {
            return;
        }

        $message->emailAlarmUids = EmailAlarms::organizerUidsIn($message->message);
        if ($this->isPlatformAddress($message->sender)) {
            EmailAlarms::keepForRecipient($message->message, $this->alarmAddressesOfRecipient($message));
            EmailAlarms::giveToOrganizer($message->message);
        } else {
            EmailAlarms::removeFrom($message->message);
        }
    }

    // The recipient, and the other addresses of the alarms resolving to the same user: they may be invited under an alias.
    private function alarmAddressesOfRecipient(Message $message): array
    {
        $principal = $this->normalizePrincipalUri(Utils::getPrincipalByUri($message->recipient, $this->server));
        if (!$principal || !$this->principalBackend instanceof BatchUserPrincipalLookup) {
            return [$message->recipient];
        }

        $addresses = array_filter(EmailAlarms::addressesIn($message->message), fn($address) => stripos($address, 'mailto:') === 0);
        $emails = array_map(fn($address) => substr($address, 7), array_values($addresses));
        $aliases = [];
        $this->principalBackend->withUserPrincipalsResolved($emails, function () use ($emails, $principal, &$aliases) {
            $aliases = array_filter($emails, fn($email) =>
                $this->normalizePrincipalUri($this->principalBackend->findByUri('mailto:' . $email, 'principals/users')) === $principal);
        });

        return array_merge([$message->recipient], array_map(fn($email) => 'mailto:' . $email, array_values($aliases)));
    }

    // Principals are looked up in the domain of the authenticated user, tenants in every domain of the platform.
    private function isPlatformAddress(string $address): bool
    {
        if (Utils::getPrincipalByUri($address, $this->server)) {
            return true;
        }

        $email = stripos($address, 'mailto:') === 0 ? substr($address, 7) : $address;
        return $this->principalBackend && $this->principalBackend->getAuthTenantByEmail($email) !== null;
    }

    // Every field is client-controlled: the ical is a mail attachment relayed verbatim.
    private function assertWellFormedPayload($payload): void
    {
        if (!is_object($payload)) {
            throw new BadRequest('A JSON object body is required');
        }

        foreach (['uid', 'sender', 'recipient', 'ical'] as $key) {
            $this->assertNonEmptyString($payload, $key);
        }
        foreach (['sender', 'recipient'] as $key) {
            if (preg_match('/[\x00-\x1F\x7F]/', $payload->{$key})) {
                throw new BadRequest($key . ' must not hold control characters');
            }
        }
        if (isset($payload->method) && !in_array($payload->method, self::SUPPORTED_METHODS, true)) {
            throw new BadRequest('method must be one of ' . implode(', ', self::SUPPORTED_METHODS));
        }
        if (isset($payload->sequence) && !is_scalar($payload->sequence)) {
            throw new BadRequest('sequence must be an integer');
        }
    }

    private function assertNonEmptyString($payload, string $key): void
    {
        $value = $payload->{$key} ?? null;
        if (!is_string($value) || $value === '') {
            throw new BadRequest($key . ' must be a non-empty string');
        }
    }

    private function parseCalendar(string $ical): VObject\Component\VCalendar
    {
        try {
            $document = VObject\Reader::read($ical);
        } catch (VObject\ParseException | VObject\InvalidDataException $e) {
            throw new BadRequest('ical must be a valid iCalendar object');
        }

        if (!$document instanceof VObject\Component\VCalendar) {
            throw new BadRequest('ical must be a valid iCalendar object');
        }
        // The mail layer checks its sender against the last calendar it holds.
        SingleDocument::assertIn($ical, 'VCALENDAR');

        // Local delivery bypasses calendarObjectChange, where PUT drops these properties.
        ComponentNamedProperties::removeFrom($document);

        // The delivery only handles VEVENT messages (component = 'VEVENT').
        if (!$document->select('VEVENT')) {
            throw new BadRequest('ical must hold a VEVENT');
        }
        $this->assertAddressesAreProperties($document);

        return $document;
    }

    // "BEGIN:ORGANIZER" is read as a component, which has no value.
    private function assertAddressesAreProperties(VObject\Component\VCalendar $vcalendar): void
    {
        foreach ($vcalendar->select('VEVENT') as $event) {
            foreach (array_merge($event->select('ORGANIZER'), $event->select('ATTENDEE')) as $address) {
                if (!$address instanceof VObject\Property) {
                    throw new BadRequest($address->name . ' must be a property');
                }
            }
        }
    }

    // The stored copy is looked up by the payload uid, while the broker merges every component
    // of the attachment into it: one with another UID, or none, would land in that resource,
    // which a PUT of the same data would refuse.
    private function carriesOnlyPayloadUid(VObject\Component\VCalendar $vcalendar, string $uid): bool
    {
        $components = array_filter($vcalendar->getComponents(), fn($component) => $component->name !== 'VTIMEZONE');
        return !array_filter($components, fn($component) => (string) $component->UID !== $uid);
    }

    private function hasValidStarts(VObject\Component\VCalendar $vcalendar): bool
    {
        $events = $vcalendar->select('VEVENT');
        return !array_filter($events, fn($event) => isset($event->DTSTART) && !$this->isParsableDateTime($event->DTSTART));
    }

    private function isParsableDateTime(VObject\Property $property): bool
    {
        return CalendarObjectHelper::dateTimeTimestamp($property) !== null;
    }

    private function propertyOrDefault($jsonData)
    {
        return function ($key, $default = null) use ($jsonData) {
            return isset($jsonData->{$key}) ? $jsonData->{$key} : $default;
        };
    }

    // Preserve the sender calendar address from the iTIP payload so REPLY matching does not break on MAILTO/mailto casing.
    private function resolveSenderFromItipMessage(Message $message, string $senderInput): string
    {
        if (!$message->message || !$message->message->VEVENT) {
            return 'mailto:' . $senderInput;
        }

        $vevent = $message->message->VEVENT;

        $organizer = (string) $vevent->ORGANIZER;
        if ($organizer !== '' && $this->matchesCalendarAddress($organizer, $senderInput)) {
            return $organizer;
        }

        if ($vevent->ATTENDEE) {
            foreach ($vevent->ATTENDEE as $attendee) {
                if ($this->matchesCalendarAddress($attendee->getValue(), $senderInput)) {
                    return $attendee->getValue();
                }
            }
        }

        return 'mailto:' . $senderInput;
    }

    private function matchesCalendarAddress(string $calendarAddress, string $emailOrAddress): bool
    {
        $calendarAddress = stripos($calendarAddress, 'mailto:') === 0 ? substr($calendarAddress, 7) : $calendarAddress;
        $emailOrAddress = stripos($emailOrAddress, 'mailto:') === 0 ? substr($emailOrAddress, 7) : $emailOrAddress;

        return strtolower($calendarAddress) === strtolower($emailOrAddress);
    }

    // A proposal for a slot already past can never be accepted by the organizer.
    // A counter on a whole series (RRULE) keeps the start of the series, which is legitimately
    // past for an ongoing series, so such a counter is not checked.
    private function counterProposesPastStart(VObject\Component\VCalendar $vcalendar): bool
    {
        $events = $vcalendar->select('VEVENT');
        if (array_filter($events, fn($event) => isset($event->RRULE))) {
            return false;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        return (bool) array_filter($events, fn($event) => $this->startsBefore($event, $now));
    }

    private function startsBefore(VObject\Component $event, \DateTimeImmutable $now): bool
    {
        if (!isset($event->DTSTART)) {
            return false;
        }

        $start = $event->DTSTART->getDateTime();
        if ($event->DTSTART->hasTime()) {
            return $start < $now;
        }

        // An all-day proposal for today is still upcoming
        return $start->format('Ymd') < $now->format('Ymd');
    }

    // A COUNTER is only ever addressed to the organizer. The ORGANIZER is never read from the
    // submitted ICS: it is client-controlled.
    // A local recipient must organize the event in a calendar they own or in a Team Calendar they
    // write to, which the sender cannot write to. An external organizer has no copy here, so the
    // sender's copy is the only one available: verifying the COUNTER is then up to the
    // organizer's own server.
    private function recipientIsStoredOrganizer(Message $message): bool
    {
        $recipientPrincipal = $this->normalizePrincipalUri(Utils::getPrincipalByUri($message->recipient, $this->server));
        if ($recipientPrincipal) {
            $organizers = array_merge(
                array_filter([$this->findStoredOrganizer($recipientPrincipal, $message)]),
                $this->findTeamCalendarOrganizers($recipientPrincipal, $message)
            );
            foreach ($organizers as $organizer) {
                if ($this->addressBelongsToPrincipal($organizer, $message->recipient, $recipientPrincipal)) {
                    return true;
                }
            }
            return false;
        }

        $senderPrincipal = Utils::getPrincipalByUri($message->sender, $this->server);
        $organizer = $senderPrincipal ? $this->findStoredOrganizer($senderPrincipal, $message) : null;
        return $organizer && $this->matchesCalendarAddress($organizer, $message->recipient);
    }

    // Matches the address itself, or any alias resolving to the same principal.
    private function addressBelongsToPrincipal(string $address, string $knownAddress, string $principal): bool
    {
        if ($this->matchesCalendarAddress($address, $knownAddress)) {
            return true;
        }

        $addressPrincipal = $this->normalizePrincipalUri(Utils::getPrincipalByUri($address, $this->server));
        return $addressPrincipal && $this->principalsMatch($this->server->getPlugin('acl'), $addressPrincipal, $principal);
    }

    protected function findStoredOrganizer(string $principalUri, Message $message): ?string
    {
        try {
            $storedEvent = Utils::getEventObjectFromAnotherPrincipalHome($principalUri, $message->uid, $message->method, $this->server);
        } catch (DAV\Exception $e) {
            return null;
        }
        if (!$storedEvent) {
            return null;
        }

        return $this->organizerOf($storedEvent[1]);
    }

    // The organizer copy of a Team Calendar event is not in a calendar the organizer owns:
    // look it up like scheduling does for a REPLY, in the Team Calendars the principal writes to.
    protected function findTeamCalendarOrganizers(string $principalUri, Message $message): array
    {
        $plugin = $this->server->getPlugin(TeamCalendarSchedulingRecipientPlugin::PLUGIN_NAME);
        if (!$plugin) {
            return [];
        }

        $organizers = [];
        try {
            $paths = $plugin->findCalendarObjectPathsWithoutSchedulingRecipient('calendars/' . basename($principalUri), $message->uid);
            foreach ($paths as $path) {
                $data = $this->server->tree->getNodeForPath($path)->get();
                $organizers[] = $this->organizerOf(is_resource($data) ? stream_get_contents($data) : $data);
            }
        } catch (DAV\Exception $e) {
            return [];
        }

        return array_values(array_filter($organizers));
    }

    private function organizerOf(string $calendarData): ?string
    {
        $vevent = VObject\Reader::read($calendarData)->VEVENT;
        return $vevent && isset($vevent->ORGANIZER) ? (string) $vevent->ORGANIZER : null;
    }

    private function authenticatedCanActAsSender(Message $message, bool $allowDelegation): bool
    {
        $authPlugin = $this->server->getPlugin('auth');
        $aclPlugin = $this->server->getPlugin('acl');
        if (!$authPlugin || !$aclPlugin) {
            return false;
        }

        $currentPrincipal = $this->normalizePrincipalUri($authPlugin->getCurrentPrincipal());
        if (!$currentPrincipal) {
            return false;
        }

        $senderPrincipal = $this->normalizePrincipalUri(Utils::getPrincipalByUri($message->sender, $this->server));
        if (!$senderPrincipal) {
            return false;
        }

        if ($this->principalsMatch($aclPlugin, $senderPrincipal, $currentPrincipal)) {
            return true;
        }

        return $allowDelegation && $this->hasDelegatedWriteAccess($aclPlugin, $senderPrincipal, $currentPrincipal);
    }

    private function hasDelegatedWriteAccess($aclPlugin, string $principalUri, string $currentPrincipal): bool
    {
        if ($this->principalsMatch($aclPlugin, $principalUri . '/calendar-proxy-write', $currentPrincipal)) {
            return true;
        }

        return $this->hasWritableSharedCalendarFromSender($principalUri, $currentPrincipal);
    }

    private function hasWritableSharedCalendarFromSender(string $senderPrincipal, string $currentPrincipal): bool
    {
        $homePath = 'calendars/' . basename($currentPrincipal);

        try {
            $homeNode = $this->server->tree->getNodeForPath($homePath);
        } catch (\Throwable $e) {
            return false;
        }

        if (!method_exists($homeNode, 'getChildren')) {
            return false;
        }

        foreach ($homeNode->getChildren() as $child) {
            if (!($child instanceof SharedCalendar) || !$child->isSharedInstance()) {
                continue;
            }

            $shareOwner = $this->normalizePrincipalUri($child->getOwner());
            if (!$shareOwner || !$this->principalsMatch($this->server->getPlugin('acl'), $shareOwner, $senderPrincipal)) {
                continue;
            }

            $shareAccess = (int) $child->getShareAccess();
            if ($shareAccess === SharingPlugin::ACCESS_READWRITE || $shareAccess === SharingPlugin::ACCESS_ADMINISTRATION) {
                return true;
            }
        }

        return false;
    }

    private function recipientMatchesCurrentUser(Message $message): bool
    {
        $authPlugin = $this->server->getPlugin('auth');
        $aclPlugin = $this->server->getPlugin('acl');
        if (!$authPlugin || !$aclPlugin) {
            return false;
        }

        $currentPrincipal = $this->normalizePrincipalUri($authPlugin->getCurrentPrincipal());
        if (!$currentPrincipal) {
            return false;
        }

        $recipientPrincipal = $this->normalizePrincipalUri(Utils::getPrincipalByUri($message->recipient, $this->server));
        return $recipientPrincipal && $this->principalsMatch($aclPlugin, $recipientPrincipal, $currentPrincipal);
    }

    private function principalsMatch($aclPlugin, string $principal, string $currentPrincipal): bool
    {
        $a = ltrim($principal, '/');
        $b = ltrim($currentPrincipal, '/');

        return $aclPlugin->principalMatchesPrincipal($a, $b)
            || $aclPlugin->principalMatchesPrincipal("/$a", $b)
            || $aclPlugin->principalMatchesPrincipal($a, "/$b")
            || $aclPlugin->principalMatchesPrincipal("/$a", "/$b");
    }

    private function normalizePrincipalUri(?string $principal): ?string
    {
        if (!$principal) {
            return null;
        }

        return ltrim($principal, '/');
    }
}
