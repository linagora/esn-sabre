<?php

namespace ESN\CalDAV;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

use ESN\CalDAV\Schedule\AMQPSchedulePlugin;
use ESN\CalDAV\Schedule\ITipPlugin;
use ESN\CalDAV\Validation\CalendarObjectLimits;
use ESN\Publisher\Publisher;
use ESN\Utils\Env;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * @medium
 */
class CalendarObjectLimitsTest extends \ESN\DAV\ServerMock {

    const ME = 'robertocarlos@realmadrid.com';
    const OTHER = 'johndoe@example.org';
    const HOME = '/calendars/54b64eadf6d7d8e41d263e0f/';
    const EVENT_URI = self::HOME . 'calendar1/limited.ics';

    private $scheduleStatus;

    function setUp(): void {
        Env::reset();
        parent::setUp();

        $publisher = new class implements Publisher {
            function publish($topic, $message) {
            }
        };
        $this->server->addPlugin(new AMQPSchedulePlugin($publisher, $this->principalBackend));
        $this->server->addPlugin(new ITipPlugin());
        $this->server->on('iTip', function ($message) {
            $this->scheduleStatus = $message->scheduleStatus;
        }, 200);
    }

    protected function tearDown(): void {
        Env::reset();
        parent::tearDown();
    }

    /**
     * Each limit, with its default and what its events are made of: the counted lines of every
     * VEVENT, or the number of overrides.
     */
    public static function limits(): array {
        return [
            'alarms' => [CalendarObjectLimits::MAX_ALARMS_PER_EVENT, 50, 'alarms'],
            'overrides' => [CalendarObjectLimits::MAX_OVERRIDES_PER_OBJECT, 1000, 'overrides'],
            'attendees' => [CalendarObjectLimits::MAX_ATTENDEES_PER_EVENT, 1000, 'attendees'],
        ];
    }

    #[DataProvider('limits')]
    function testResolvesItsSetting(string $setting, int $default, string $kind) {
        $resolve = function ($configured) use ($setting) {
            Env::init([$setting => $configured]);
            return CalendarObjectLimits::resolve($setting);
        };

        $this->assertSame($default, CalendarObjectLimits::resolve($setting));
        $this->assertSame(7, $resolve('7'));
        $this->assertSame(CalendarObjectLimits::UNLIMITED, $resolve(-5));
        $this->assertSame($default, $resolve(0));
        $this->assertSame($default, $resolve('lots'));
    }

    #[DataProvider('limits')]
    function testPutIsAcceptedUpToTheDefaultLimitOnly(string $setting, int $default, string $kind) {
        $this->assertSame(201, $this->put($this->eventOf(self::ME, [$kind => $default]))->getStatus());
        $this->assertSame(403, $this->put($this->eventOf(self::ME, [$kind => $default + 1]))->getStatus());
        $this->assertSame($default, $this->storedCount($kind));
    }

    #[DataProvider('limits')]
    function testCreationAboveTheLimitIsRefused(string $setting, int $default, string $kind) {
        Env::init([$setting => 3]);
        $above = $this->eventOf(self::ME, [$kind => 4]);

        $this->assertSame(403, $this->put($above)->getStatus());
        $this->assertSame(403, $this->put($above, '?import')->getStatus());
        $this->assertSame(403, $this->put(json_encode(Reader::read($above)->jsonSerialize()), '', 'application/calendar+json')->getStatus());
        $this->assertNull($this->stored());
    }

    #[DataProvider('limits')]
    function testPutThroughASubscriptionOfAnotherCalendarIsLimitedToo(string $setting, int $default, string $kind) {
        Env::init([$setting => 3]);
        $this->subscribeTo('calendars/54b64eadf6d7d8e41d263e0f/calendar1', 'mine');

        $this->assertSame(403, $this->put($this->eventOf(self::ME, [$kind => 4]), '', 'text/calendar', self::HOME . 'mine/limited.ics')->getStatus());
        $this->assertNull($this->stored());
    }

    #[DataProvider('limits')]
    function testNegativeValueDisablesTheLimit(string $setting, int $default, string $kind) {
        Env::init([$setting => -1]);

        $this->assertSame(201, $this->put($this->eventOf(self::ME, [$kind => $default + 1]))->getStatus());
    }

    #[DataProvider('limits')]
    function testEventStoredAboveTheLimitStaysUsable(string $setting, int $default, string $kind) {
        $this->store($this->eventOf(self::ME, [$kind => 6]));
        Env::init([$setting => 3]);

        $this->assertSame(200, $this->send('GET')->getStatus());
        $this->assertSame(204, $this->put($this->eventOf(self::ME, [$kind => 6], 'Renamed'))->getStatus());
        $this->assertStringContainsString('SUMMARY:Renamed', $this->stored());
        $this->assertSame(403, $this->put($this->eventOf(self::ME, [$kind => 7]))->getStatus());
        $this->assertSame(204, $this->put($this->eventOf(self::ME, [$kind => 5]))->getStatus());
        $this->assertSame(403, $this->put($this->eventOf(self::ME, [$kind => 6]))->getStatus());
        $this->assertSame(5, $this->storedCount($kind));
        $this->assertSame(204, $this->send('DELETE')->getStatus());
    }

    #[DataProvider('limits')]
    function testInvitationIsDeliveredUpToTheLimitOnly(string $setting, int $default, string $kind) {
        Env::init([$setting => 3]);

        $inboxSize = $this->inboxSize();
        $this->assertRefused('REQUEST', $this->eventOf(self::OTHER, [$kind => 4]));
        $this->assertNull($this->stored());
        $this->assertSame($inboxSize, $this->inboxSize());

        $this->assertDelivered('REQUEST', $this->eventOf(self::OTHER, [$kind => 3]));
        $this->assertSame(3, $this->storedCount($kind));
        $this->assertSame($inboxSize + 1, $this->inboxSize());
    }

    #[DataProvider('limits')]
    function testInvitationIsNotLimitedWhenDisabled(string $setting, int $default, string $kind) {
        Env::init([$setting => -1]);

        $this->assertDelivered('REQUEST', $this->eventOf(self::OTHER, [$kind => $default + 1]));
        $this->assertSame($default + 1, $this->storedCount($kind));
    }

    #[DataProvider('limits')]
    function testCopyStoredAboveTheLimitKeepsReceivingItsMessages(string $setting, int $default, string $kind) {
        $this->store($this->eventOf(self::OTHER, [$kind => 6]));
        Env::init([$setting => 3]);

        $this->assertDelivered('REQUEST', $this->eventOf(self::OTHER, [$kind => 7], 'Moved'));
        $this->assertStringContainsString('SUMMARY:Moved', $this->stored());
        $this->assertDelivered('CANCEL', $this->eventOf(self::OTHER, []));
        $this->assertStringContainsString('STATUS:CANCELLED', $this->stored());
    }

    #[DataProvider('limits')]
    function testReplyToAnEventStoredAboveTheLimitIsMerged(string $setting, int $default, string $kind) {
        $this->store($this->eventOf(self::ME, [$kind => 6]));
        Env::init([$setting => 3]);

        $this->assertDelivered('REPLY', $this->reply());
        $this->assertStringContainsString('PARTSTAT=DECLINED', $this->stored());

        // Answering one occurrence adds an override, which repeats what the master holds
        $this->assertDelivered('REPLY', $this->reply('20300120T090000Z'));
        $this->assertStringContainsString('RECURRENCE-ID:20300120T090000Z', $this->stored());
    }

    function testTooManyAttendeesViolateTheirCalDAVPrecondition() {
        Env::init([CalendarObjectLimits::MAX_ATTENDEES_PER_EVENT => 3]);

        $response = $this->put($this->eventOf(self::ME, ['attendees' => 4]));

        $this->assertSame(403, $response->getStatus());
        $this->assertStringContainsString('<cal:max-attendees-per-instance', $response->getBodyAsString());
    }

    function testTheAttendeesOfAllTheOccurrencesCountOnceEach() {
        Env::init([CalendarObjectLimits::MAX_ATTENDEES_PER_EVENT => 3]);
        $guests = fn(string ...$names) => preg_replace_callback('/^RECURRENCE-ID/m', function () use (&$names) {
            return 'ATTENDEE:' . array_shift($names) . "\r\nRECURRENCE-ID";
        }, $this->eventOf(self::ME, ['overrides' => 3]));

        $this->assertSame(403, $this->put($guests('mailto:a@example.com', 'mailto:b@example.com', 'mailto:c@example.com'))->getStatus());
        $this->assertNull($this->stored());
        $this->assertSame(201, $this->put($guests('mailto:a@example.com', 'mailto:b@example.com', 'MAILTO:A@example.com'))->getStatus());
    }

    function testCalendarsAdvertiseTheAttendeeLimit() {
        $this->assertStringContainsString('<cal:max-attendees-per-instance>1000</cal:max-attendees-per-instance>', $this->propFindAttendeeLimit());

        Env::init([CalendarObjectLimits::MAX_ATTENDEES_PER_EVENT => -1]);
        $this->assertStringContainsString('404 Not Found', $this->propFindAttendeeLimit());
    }

    private function propFindAttendeeLimit(): string {
        return $this->send('PROPFIND', '<d:propfind xmlns:d="DAV:" xmlns:cal="urn:ietf:params:xml:ns:caldav"><d:prop><cal:max-attendees-per-instance/></d:prop></d:propfind>',
            'application/xml', self::HOME . 'calendar1/')->getBodyAsString();
    }

    #[DataProvider('limits')]
    function testInvitationToAnEventItsOrganizerStoresAboveTheLimitIsDelivered(string $setting, int $default, string $kind) {
        $event = $this->eventOf(self::OTHER, [$kind => 6]);
        $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'organized.ics', $event);
        Env::init([$setting => 3]);

        $this->assertRefused('REQUEST', $this->eventOf(self::OTHER, [$kind => 7]));
        $this->assertDelivered('REQUEST', $event);
        $this->assertSame(2, $this->sabredb->calendarobjects->countDocuments(['uid' => 'limited']));
    }

    #[DataProvider('limits')]
    function testUpdateDoesNotTakeTheCopyAboveTheLimit(string $setting, int $default, string $kind) {
        Env::init([$setting => 3]);
        $this->store($this->eventOf(self::OTHER, [$kind => 3]));

        $status = $this->deliver('REQUEST', $this->eventOf(self::OTHER, [$kind => 4], 'Moved'));

        // The alarms that do not fit are left out, anything else cannot be
        $this->assertStringStartsWith($kind === 'alarms' ? '1.2;' : '5.0;', $status);
        $this->assertSame($kind === 'alarms', str_contains($this->stored(), 'SUMMARY:Moved'));
        $this->assertSame(3, $this->storedCount($kind));
    }

    function testUpdateKeepsTheAlarmsOfItsRecipientAndTakesTheRoomLeft() {
        Env::init([CalendarObjectLimits::MAX_ALARMS_PER_EVENT => 3]);
        $this->store(str_replace('UID:alarm-', 'UID:alarm-personal-', $this->eventOf(self::OTHER, ['alarms' => 2])));
        $logs = new TestHandler();
        (new \ReflectionProperty(\ESN\CalDAV\Schedule\Plugin::class, 'logger'))
            ->setValue($this->server->getPlugin('caldav-schedule'), new Logger('test', [$logs]));

        $this->assertDelivered('REQUEST', $this->eventOf(self::OTHER, ['alarms' => 1], 'Fits'));
        $this->assertSame([], $logs->getRecords());

        $this->assertDelivered('REQUEST', $this->eventOf(self::OTHER, ['alarms' => 3], 'Moved'));

        $this->assertStringContainsString('SUMMARY:Moved', $this->stored());
        $this->assertSame(3, $this->storedCount('alarms'));
        $this->assertSame(2, substr_count($this->stored(), 'UID:alarm-personal-'));
        $this->assertCount(1, $logs->getRecords());
        $this->assertTrue($logs->hasWarningRecords());
        $this->assertSame(['uid' => 'limited', 'omittedAlarms' => 2], $logs->getRecords()[0]->context);
    }

    function testReplyToAnotherOccurrenceIsMergedIntoAnEventAtTheLimit() {
        Env::init([CalendarObjectLimits::MAX_OVERRIDES_PER_OBJECT => 3]);
        $this->store($this->eventOf(self::ME, ['overrides' => 3]));

        $this->assertDelivered('REPLY', $this->reply('20300120T090000Z'));
        $this->assertSame(4, $this->storedCount('overrides'));
    }

    function testReplyTakingTheEventAboveTheLimitIsPropagatedToTheOtherAttendees() {
        Env::init([CalendarObjectLimits::MAX_OVERRIDES_PER_OBJECT => 3]);
        $event = str_replace("BEGIN:VEVENT\r\n", "BEGIN:VEVENT\r\nATTENDEE:mailto:janedoe@example.org\r\n", $this->eventOf(self::ME, ['overrides' => 3]));
        $this->store($event);
        $janeCalendar = $this->caldavBackend->createCalendar('principals/users/54b64eadf6d7d8e41d263e0c', 'events', []);
        $this->caldavBackend->createCalendarObject($janeCalendar, 'jane.ics', $event);

        $this->assertDelivered('REPLY', $this->reply('20300120T090000Z'));

        $this->assertStringContainsString('RECURRENCE-ID:20300120T090000Z', $this->caldavBackend->getCalendarObject($janeCalendar, 'jane.ics')['calendardata']);
    }

    function testUpdateOfACopyStoredAboveTheLimitKeepsItsAlarms() {
        $this->store($this->eventOf(self::OTHER, ['alarms' => 6]));
        Env::init([CalendarObjectLimits::MAX_ALARMS_PER_EVENT => 3]);

        $this->assertDelivered('REQUEST', $this->eventOf(self::OTHER, ['alarms' => 6], 'Moved'));
        $this->assertSame(6, $this->storedCount('alarms'));
    }

    function testAlarmsAnUpdateDoesNotBringDoNotCount() {
        $this->store($this->eventOf(self::OTHER, ['alarms' => 1]));
        Env::init([CalendarObjectLimits::MAX_ALARMS_PER_EVENT => 3]);

        $this->assertDelivered('REQUEST', str_replace('ACTION:EMAIL', 'ACTION:DISPLAY', $this->eventOf(self::OTHER, ['alarms' => 4], 'Moved')));
        $this->assertStringContainsString('SUMMARY:Moved', $this->stored());
    }

    function testAnInvitationHoldingAnotherCalendarIsRefused() {
        $response = $this->send('ITIP', json_encode([
            'method' => 'REQUEST', 'uid' => 'limited', 'sequence' => 1, 'sender' => self::OTHER, 'recipient' => self::ME,
            'ical' => $this->eventOf(self::OTHER, []) . $this->eventOf(self::OTHER, [], 'Hidden')
        ]), 'application/json', self::HOME . 'calendar1');

        $this->assertSame(400, $response->getStatus());
        $this->assertNull($this->stored());
    }

    private function assertDelivered(string $method, string $ical): void {
        $this->assertSame('1.2;Message delivered locally', $this->deliver($method, $ical));
    }

    private function assertRefused(string $method, string $ical): void {
        $this->assertStringStartsWith('5.0;', $this->deliver($method, $ical));
    }

    private function deliver(string $method, string $ical): string {
        $this->scheduleStatus = '';
        $response = $this->send('ITIP', json_encode([
            'method' => $method, 'uid' => 'limited', 'sequence' => 1,
            'sender' => self::OTHER, 'recipient' => self::ME, 'ical' => $ical
        ]), 'application/json', self::HOME . 'calendar1');
        $this->assertSame(204, $response->getStatus(), $response->getBodyAsString());

        return $this->scheduleStatus;
    }

    private function put(string $body, string $query = '', string $contentType = 'text/calendar', string $uri = self::EVENT_URI) {
        return $this->send('PUT', $body, $contentType, $uri . $query);
    }

    private function send(string $method, ?string $body = null, string $contentType = 'text/calendar', string $uri = self::EVENT_URI) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $method,
            'HTTP_CONTENT_TYPE' => $contentType,
            'REQUEST_URI' => $uri,
            // The iTIP messages of these writes are not what is tested: one per attendee is slow to build
            'HTTP_SCHEDULE_REPLY' => 'F',
        ]);
        $request->setBody($body);
        // Production builds a fresh tree per request
        $this->server->tree->markDirty('calendars');

        return $this->request($request);
    }

    private function subscribeTo(string $source, string $uri): void {
        $this->caldavBackend->createSubscription('principals/users/54b64eadf6d7d8e41d263e0f', $uri, [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href($source)
        ]);
    }

    private function store(string $ical): void {
        $this->caldavBackend->createCalendarObject($this->cal['id'], 'limited.ics', $ical);
    }

    private function stored(): ?string {
        $object = $this->sabredb->calendarobjects->findOne(['uid' => 'limited']);

        return $object ? $object['calendardata'] : null;
    }

    private function inboxSize(): int {
        return $this->sabredb->schedulingobjects->countDocuments();
    }

    private function storedCount(string $kind): int {
        $vevents = Reader::read($this->stored())->select('VEVENT');

        return match ($kind) {
            'alarms' => count($vevents[0]->select('VALARM')),
            'overrides' => count($vevents) - 1,
            'attendees' => count($vevents[0]->select('ATTENDEE')),
        };
    }

    /**
     * A daily series whose other participant is the organizer's only attendee, unless more are asked for.
     */
    private function eventOf(string $organizer, array $counts, string $summary = 'Limited'): string {
        $counts += ['alarms' => 0, 'overrides' => 0, 'attendees' => 1];
        $calendar = new VCalendar();
        $master = $calendar->add('VEVENT', [
            'UID' => 'limited',
            'DTSTART' => new \DateTimeImmutable('2030-01-01T09:00:00Z'),
            'DTEND' => new \DateTimeImmutable('2030-01-01T10:00:00Z'),
            'RRULE' => 'FREQ=DAILY',
            'SUMMARY' => $summary,
            'ORGANIZER' => 'mailto:' . $organizer,
            'SEQUENCE' => 1
        ]);
        $master->add('ATTENDEE', 'mailto:' . ($organizer === self::ME ? self::OTHER : self::ME), ['PARTSTAT' => 'NEEDS-ACTION']);
        for ($i = 1; $i < $counts['attendees']; $i++) {
            $master->add('ATTENDEE', "mailto:guest$i@example.com");
        }
        for ($i = 0; $i < $counts['alarms']; $i++) {
            // Of the organizer's alarms, an update only brings the EMAIL ones naming its recipient
            $master->add('VALARM', ['UID' => "alarm-$i", 'ACTION' => 'EMAIL', 'SUMMARY' => 'Reminder', 'DESCRIPTION' => 'Reminder',
                'TRIGGER' => "-PT{$i}M", 'ATTENDEE' => 'mailto:' . self::ME]);
        }
        for ($i = 1; $i <= $counts['overrides']; $i++) {
            $start = new \DateTimeImmutable("2030-02-01T09:00:00Z +$i days");
            $override = clone $master;
            unset($override->RRULE);
            $override->add('RECURRENCE-ID', $start);
            $override->DTSTART = $start;
            $override->DTEND = $start->modify('+30 minutes');
            $calendar->add($override);
        }

        return $calendar->serialize();
    }

    private function reply(?string $recurrenceId = null): string {
        return implode("\r\n", array_filter([
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//test//EN',
            'METHOD:REPLY',
            'BEGIN:VEVENT',
            'UID:limited',
            'DTSTAMP:20300101T000000Z',
            'DTSTART:' . ($recurrenceId ?? '20300101T090000Z'),
            $recurrenceId ? 'RECURRENCE-ID:' . $recurrenceId : null,
            'SEQUENCE:1',
            'ORGANIZER:mailto:' . self::ME,
            'ATTENDEE;PARTSTAT=DECLINED:mailto:' . self::OTHER,
            'END:VEVENT',
            'END:VCALENDAR',
        ])) . "\r\n";
    }
}
