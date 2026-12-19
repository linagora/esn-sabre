<?php

namespace ESN\CalDAV;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

use ESN\CalDAV\Schedule\AMQPSchedulePlugin;
use ESN\CalDAV\Schedule\ITipPlugin;
use ESN\Publisher\Publisher;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\VObject\Reader;

/**
 * RFC 5545 section 3.3.10: BYWEEKNO MUST NOT be used when FREQ is not YEARLY. It is refused in a
 * DAILY rule, and accepted as before with the other frequencies.
 *
 * @medium
 */
class DailyRuleWithWeekNumbersTest extends \ESN\DAV\ServerMock {

    const ME = 'robertocarlos@realmadrid.com';
    const OTHER = 'johndoe@example.org';
    const CALENDAR = '/calendars/54b64eadf6d7d8e41d263e0f/calendar1';
    const FORBIDDEN = 'RRULE:FREQ=DAILY;BYWEEKNO=20';

    private $scheduleStatus;

    function setUp(): void {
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

    public static function forbiddenRules(): array {
        return [
            'RRULE' => [self::FORBIDDEN],
            'several weeks' => ['RRULE:FREQ=DAILY;COUNT=5;BYWEEKNO=1,-1'],
            'other order' => ['RRULE:BYWEEKNO=20;INTERVAL=2;FREQ=DAILY'],
            'lower case' => ['rrule:freq=daily;byweekno=20'],
            'EXRULE' => ["RRULE:FREQ=DAILY\r\nEXRULE:FREQ=DAILY;BYWEEKNO=20"],
        ];
    }

    #[DataProvider('forbiddenRules')]
    function testWriteIsRefused(string $rule) {
        $event = $this->event($rule);

        $response = $this->put($event);
        $this->assertSame(400, $response->getStatus());
        $this->assertStringContainsString('Validation error in iCalendar (RFC 5545: BYWEEKNO MUST NOT be used', $response->getBodyAsString());
        $this->assertSame(400, $this->put(json_encode(Reader::read($event)->jsonSerialize()), 'application/calendar+json')->getStatus());
        $this->assertNull($this->stored());
    }

    public static function acceptedRules(): array {
        return [
            'DAILY without BYWEEKNO' => ['RRULE:FREQ=DAILY;BYDAY=MO'],
            'YEARLY' => ['RRULE:FREQ=YEARLY;BYWEEKNO=20'],
            'MONTHLY' => ['RRULE:FREQ=MONTHLY;BYWEEKNO=20'],
            'WEEKLY' => ['RRULE:FREQ=WEEKLY;BYWEEKNO=20'],
            'HOURLY' => ['RRULE:FREQ=HOURLY;BYWEEKNO=20'],
        ];
    }

    #[DataProvider('acceptedRules')]
    function testOtherRulesAreStillAccepted(string $rule) {
        $this->assertSame(201, $this->put($this->event($rule))->getStatus());
        $this->assertDelivered('REQUEST', $this->event($rule, 'Moved'));
    }

    function testRuleCannotBeAddedToAStoredEvent() {
        $this->store($this->event('RRULE:FREQ=DAILY'));

        $this->assertSame(400, $this->put($this->event(self::FORBIDDEN))->getStatus());
        $this->assertStringNotContainsString('BYWEEKNO', $this->stored());
    }

    function testEventStoredWithTheRuleStaysUsable() {
        $this->store($this->event(self::FORBIDDEN, 'Mine', self::ME, self::OTHER));

        $this->assertSame(200, $this->send('GET')->getStatus());
        $this->assertSame(204, $this->put($this->event(self::FORBIDDEN, 'Renamed', self::ME, self::OTHER))->getStatus());
        $this->assertStringContainsString('SUMMARY:Renamed', $this->stored());
        $this->assertSame(204, $this->put($this->event(self::FORBIDDEN . ';COUNT=5', 'Mine', self::ME, self::OTHER))->getStatus());
        $this->assertSame(400, $this->put($this->event(self::FORBIDDEN . "\r\nEXRULE:FREQ=DAILY;BYWEEKNO=21", 'Mine', self::ME, self::OTHER))->getStatus());
        $this->assertSame(204, $this->send('DELETE')->getStatus());
    }

    #[DataProvider('forbiddenRules')]
    function testInvitationIsNotDelivered(string $rule) {
        $status = $this->deliver('REQUEST', $this->event($rule));

        $this->assertStringStartsWith('5.0;', $status);
        $this->assertStringContainsString('BYWEEKNO', $status);
        $this->assertNull($this->stored());
        $this->assertSame(0, $this->sabredb->schedulingobjects->countDocuments());
    }

    function testCopyStoredWithTheRuleKeepsReceivingItsMessages() {
        $this->store($this->event(self::FORBIDDEN));

        $this->assertDelivered('REQUEST', $this->event(self::FORBIDDEN, 'Moved'));
        $this->assertStringContainsString('SUMMARY:Moved', $this->stored());
        $this->assertDelivered('CANCEL', $this->event(self::FORBIDDEN));
        $this->assertStringContainsString('STATUS:CANCELLED', $this->stored());
    }

    function testReplyToAnEventStoredWithTheRuleIsMerged() {
        $this->store($this->event(self::FORBIDDEN, 'Mine', self::ME, self::OTHER));

        $this->assertDelivered('REPLY', $this->event(self::FORBIDDEN, 'Mine', self::ME, self::OTHER, 'DECLINED'));
        $this->assertStringContainsString('PARTSTAT=DECLINED', $this->stored());
    }

    function testInvitationToAnEventItsOrganizerStoresWithTheRuleIsDelivered() {
        $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'organized.ics', $this->event(self::FORBIDDEN));

        $this->assertDelivered('REQUEST', $this->event(self::FORBIDDEN));
    }

    private function assertDelivered(string $method, string $ical): void {
        $this->assertSame('1.2;Message delivered locally', $this->deliver($method, $ical));
    }

    private function deliver(string $method, string $ical): string {
        $this->scheduleStatus = '';
        $response = $this->send('ITIP', json_encode([
            'method' => $method, 'uid' => 'daily-weeks', 'sequence' => 1,
            'sender' => self::OTHER, 'recipient' => self::ME, 'ical' => $ical
        ]), 'application/json', self::CALENDAR);
        $this->assertSame(204, $response->getStatus(), $response->getBodyAsString());

        return $this->scheduleStatus;
    }

    private function put(string $body, string $contentType = 'text/calendar') {
        return $this->send('PUT', $body, $contentType);
    }

    private function send(string $method, ?string $body = null, string $contentType = 'text/calendar', string $uri = self::CALENDAR . '/daily.ics') {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $method,
            'HTTP_CONTENT_TYPE' => $contentType,
            'REQUEST_URI' => $uri,
        ]);
        $request->setBody($body);
        // Production builds a fresh tree per request
        $this->server->tree->markDirty('calendars');

        return $this->request($request);
    }

    private function store(string $ical): void {
        $this->caldavBackend->createCalendarObject($this->cal['id'], 'daily.ics', $ical);
    }

    private function stored(): ?string {
        $object = $this->sabredb->calendarobjects->findOne(['uid' => 'daily-weeks']);

        return $object ? $object['calendardata'] : null;
    }

    private function event(string $rule, string $summary = 'Weeks', string $organizer = self::OTHER, string $attendee = self::ME,
        string $partstat = 'NEEDS-ACTION'): string {
        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//test//EN',
            'BEGIN:VEVENT',
            'UID:daily-weeks',
            'DTSTAMP:20300101T000000Z',
            'DTSTART:20300101T090000Z',
            'DTEND:20300101T100000Z',
            $rule,
            'SUMMARY:' . $summary,
            'SEQUENCE:1',
            'ORGANIZER:mailto:' . $organizer,
            'ATTENDEE;PARTSTAT=' . $partstat . ':mailto:' . $attendee,
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);
    }
}
