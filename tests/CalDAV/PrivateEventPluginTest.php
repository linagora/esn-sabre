<?php

namespace ESN\CalDAV;

use ESN\Utils\AuthTenant;
use ESN\Utils\TenantType;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

/**
 * The current user 54b64eadf6d7d8e41d263e0f reads the public calendar of 54b64eadf6d7d8e41d263e0e,
 * which hides its private events from them.
 *
 * @medium
 */
class PrivateEventPluginTest extends \ESN\DAV\ServerMock {

    const PUBLIC_CAL = '/calendars/54b64eadf6d7d8e41d263e0e/publicCal1';
    const OWN_CAL = '/calendars/54b64eadf6d7d8e41d263e0f/calendar1';

    const CALDAV_NS = 'urn:ietf:params:xml:ns:caldav';
    const PUBLIC_CALENDAR_PATH = '/calendars/54b64eadf6d7d8e41d263e0e/publicCal1/';
    const SUBSCRIPTION_PATH = '/calendars/54b64eadf6d7d8e41d263e0f/subscription1/';
    const HIDDEN_LOCATION = 'Hospital, a much longer hidden location';
    const USER2_CALENDAR_PATH = '/calendars/54b64eadf6d7d8e41d263e0e/calendar2/';

    function setUp(): void {
        parent::setUp();

        $this->server->addPlugin(new PrivateEventPlugin());
        $this->server->addPlugin(new Subscriptions\Plugin());
    }

    function testContentLengthOfHiddenPrivateEventIsTheSanitisedOne() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->privateEvent(self::HIDDEN_LOCATION));

        $properties = $this->propFind(self::PUBLIC_CALENDAR_PATH . 'secret.ics', '0', '<c:calendar-data/><d:getcontentlength/>');

        $this->assertStringNotContainsString('Hospital', $properties['calendar-data']);
        $this->assertSame(strlen($properties['calendar-data']), $properties['getcontentlength']);
    }

    function testContentLengthOfHiddenPrivateEventIsTheSanitisedOneWithoutCalendarData() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->privateEvent(self::HIDDEN_LOCATION));

        $properties = $this->propFind(self::PUBLIC_CALENDAR_PATH . 'secret.ics', '0', '<d:getcontentlength/>');

        $this->assertSame(strlen($this->getBody(self::PUBLIC_CALENDAR_PATH . 'secret.ics')), $properties['getcontentlength']);
    }

    function testContentLengthOfHiddenPrivateEventDoesNotDependOnTheHiddenFields() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->privateEvent(self::HIDDEN_LOCATION));

        $longLength = $this->propFind(self::SUBSCRIPTION_PATH . 'secret.ics', '0', '<d:getcontentlength/>')['getcontentlength'];

        $this->caldavBackend->updateCalendarObject($this->publicCal['id'], 'secret.ics', $this->privateEvent('Home'));
        $shortLength = $this->propFind(self::SUBSCRIPTION_PATH . 'secret.ics', '0', '<d:getcontentlength/>')['getcontentlength'];

        $this->assertSame($longLength, $shortLength);
    }

    function testContentLengthOfHiddenPrivateEventIsTheSanitisedOneOnDepthOneOfASubscription() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->privateEvent(self::HIDDEN_LOCATION));

        $response = $this->propFindRequest(self::SUBSCRIPTION_PATH, '1', '<c:calendar-data/><d:getcontentlength/>');

        $this->assertStringNotContainsString('Hospital', $response);
        $properties = $this->propertiesOf($response, self::SUBSCRIPTION_PATH . 'secret.ics');
        $this->assertSame(strlen($properties['calendar-data']), $properties['getcontentlength']);
    }

    public static function privateOverrideOrders() {
        return [
            'private override after public master' => [false],
            'private override before public master' => [true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateOverrideOrders')]
    function testGetHidesPrivateOverrideOfPublicSeries($overrideFirst) {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'series.ics', $this->seriesWithPrivateOverride($overrideFirst));

        $body = $this->getBody(self::PUBLIC_CALENDAR_PATH . 'series.ics');

        $this->assertStringContainsString('Weekly sync', $body);
        $this->assertStringNotContainsString('Hospital', $body);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateOverrideOrders')]
    function testPropFindHidesPrivateOverrideOfPublicSeries($overrideFirst) {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'series.ics', $this->seriesWithPrivateOverride($overrideFirst));

        $properties = $this->propFind(self::PUBLIC_CALENDAR_PATH . 'series.ics', '0', '<c:calendar-data/><d:getcontentlength/>');

        $this->assertStringNotContainsString('Hospital', $properties['calendar-data']);
        $this->assertSame(strlen($properties['calendar-data']), $properties['getcontentlength']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateOverrideOrders')]
    function testCopyOfPublicSeriesWithPrivateOverrideIsForbidden($overrideFirst) {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'series.ics', $this->seriesWithPrivateOverride($overrideFirst));

        $response = $this->copyOrMove('COPY', self::PUBLIC_CAL . '/series.ics', self::OWN_CAL . '/copy.ics');

        $this->assertEquals(403, $response->status);
        $this->assertNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'copy.ics'));
    }

    public static function privateTasksAndJournals() {
        return [
            'private task' => ['VTODO', 'PRIVATE'],
            'confidential task' => ['VTODO', 'CONFIDENTIAL'],
            'private journal' => ['VJOURNAL', 'PRIVATE'],
            'confidential journal' => ['VJOURNAL', 'CONFIDENTIAL'],
            'task with an unrecognised class' => ['VTODO', 'X-PERSONAL'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateTasksAndJournals')]
    function testGetHidesPrivateTasksAndJournals($component, $class) {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'task.ics', $this->component($component, $class));

        $this->assertReducedComponent($this->getBody(self::PUBLIC_CALENDAR_PATH . 'task.ics'), $component);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateTasksAndJournals')]
    function testPropFindHidesPrivateTasksAndJournals($component, $class) {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'task.ics', $this->component($component, $class));

        $properties = $this->propFind(self::PUBLIC_CALENDAR_PATH . 'task.ics', '0', '<c:calendar-data/><d:getcontentlength/>');

        $this->assertReducedComponent($properties['calendar-data'], $component);
        $this->assertSame(strlen($properties['calendar-data']), $properties['getcontentlength']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateTasksAndJournals')]
    function testCalendarQueryHidesPrivateTasksAndJournals($component, $class) {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'task.ics', $this->component($component, $class));

        $response = $this->calendarQuery(self::PUBLIC_CALENDAR_PATH,
            '<c:comp-filter name="VCALENDAR"><c:comp-filter name="' . $component . '"/></c:comp-filter>');
        $this->assertReducedComponent($this->propertiesOf($response, self::PUBLIC_CALENDAR_PATH . 'task.ics')['calendar-data'], $component);

        // The hidden fields cannot be probed through a filter either
        $response = $this->calendarQuery(self::PUBLIC_CALENDAR_PATH,
            '<c:comp-filter name="VCALENDAR"><c:comp-filter name="' . $component . '">'
            . '<c:prop-filter name="DESCRIPTION"><c:text-match>Diagnosis</c:text-match></c:prop-filter>'
            . '</c:comp-filter></c:comp-filter>');
        $this->assertStringNotContainsString('task.ics', $response);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateTasksAndJournals')]
    function testOwnerGetsTheirPrivateTasksAndJournalsInFull($component, $class) {
        $this->caldavBackend->createCalendarObject($this->cal['id'], 'task.ics', $this->component($component, $class));

        $body = $this->getBody(self::OWN_CAL . '/task.ics');

        $this->assertStringContainsString('DESCRIPTION:Diagnosis', $body);
        $this->assertStringContainsString('LOCATION:Hospital', $body);
    }

    private function component($component, $class) {
        return implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//test//EN',
            'BEGIN:' . $component, 'UID:task', 'DTSTAMP:20260101T000000Z', 'DTSTART:20260101T090000Z',
            ...($component === 'VTODO' ? ['DUE:20260108T090000Z'] : []),
            'CLASS:' . $class, 'SUMMARY:Doctor', 'DESCRIPTION:Diagnosis', 'LOCATION:Hospital',
            ...($component === 'VTODO' ? ['BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:Hospital', 'TRIGGER:-PT15M', 'END:VALARM'] : []),
            'END:' . $component, 'END:VCALENDAR', '']);
    }

    private function assertReducedComponent($calendarData, $component) {
        $this->assertStringContainsString('BEGIN:' . $component, $calendarData);
        $this->assertStringContainsString('UID:task', $calendarData);
        $this->assertStringContainsString('SUMMARY:Busy', $calendarData);
        $this->assertStringContainsString('CLASS:PRIVATE', $calendarData);
        $this->assertStringNotContainsString('Doctor', $calendarData);
        $this->assertStringNotContainsString('Diagnosis', $calendarData);
        $this->assertStringNotContainsString('Hospital', $calendarData);
        if ($component === 'VTODO') {
            $this->assertStringContainsString('DUE:20260108T090000Z', $calendarData);
        }
    }

    public static function privateClasses() {
        return [
            'PRIVATE' => ['PRIVATE'],
            'CONFIDENTIAL' => ['CONFIDENTIAL'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateClasses')]
    function testTechnicalUserGetsPrivateEventInFull($class) {
        $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'secret.ics', $this->event('secret', $class));
        $this->authenticateAsTechnicalUser();

        $this->assertEventInFull($this->getBody(self::USER2_CALENDAR_PATH . 'secret.ics'), $class);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateClasses')]
    function testTechnicalUserPropFindsPrivateEventInFull($class) {
        $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'secret.ics', $this->event('secret', $class));
        $this->authenticateAsTechnicalUser();

        $properties = $this->propFind(self::USER2_CALENDAR_PATH . 'secret.ics', '0', '<c:calendar-data/>');

        $this->assertEventInFull($properties['calendar-data'], $class);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateClasses')]
    function testTechnicalUserQueriesPrivateEventInFull($class) {
        $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'secret.ics', $this->event('secret', $class));
        $this->authenticateAsTechnicalUser();

        $response = $this->calendarQuery(self::USER2_CALENDAR_PATH,
            '<c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
            . '<c:prop-filter name="LOCATION"><c:text-match>Hospital</c:text-match></c:prop-filter>'
            . '</c:comp-filter></c:comp-filter>');

        $this->assertEventInFull($this->propertiesOf($response, self::USER2_CALENDAR_PATH . 'secret.ics')['calendar-data'], $class);
    }

    function testUserStillGetsPrivateEventOfAnotherUserSanitized() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->event('secret', 'CONFIDENTIAL'));

        $body = $this->getBody(self::PUBLIC_CALENDAR_PATH . 'secret.ics');

        $this->assertStringContainsString('SUMMARY:Busy', $body);
        $this->assertStringNotContainsString('Hospital', $body);
    }

    function testEventWithAnUnrecognisedClassIsHiddenFromAPublicReader() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->event('secret', 'X-PERSONAL'));
        $path = self::PUBLIC_CALENDAR_PATH . 'secret.ics';
        $events = '<c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">%s</c:comp-filter></c:comp-filter>';

        $reads = [
            'GET' => $this->getBody($path),
            'PROPFIND' => $this->propFind($path, '0', '<c:calendar-data/>')['calendar-data'],
            'REPORT' => $this->propertiesOf(
                $this->calendarQuery(self::PUBLIC_CALENDAR_PATH, sprintf($events, '')), $path)['calendar-data'],
        ];
        foreach ($reads as $method => $calendarData) {
            $this->assertStringContainsString('SUMMARY:Busy', $calendarData, $method);
            $this->assertStringNotContainsString('Doctor', $calendarData, $method);
            $this->assertStringNotContainsString('Hospital', $calendarData, $method);
        }

        // Matched on its reduced form: the hidden fields cannot be probed, and "Busy" is found
        $summary = '<c:prop-filter name="SUMMARY"><c:text-match>%s</c:text-match></c:prop-filter>';
        $this->assertStringNotContainsString('secret.ics',
            $this->calendarQuery(self::PUBLIC_CALENDAR_PATH, sprintf($events, sprintf($summary, 'Doctor'))));
        $this->assertStringContainsString('secret.ics',
            $this->calendarQuery(self::PUBLIC_CALENDAR_PATH, sprintf($events, sprintf($summary, 'Busy'))));
    }

    private function authenticateAsTechnicalUser() {
        $this->authBackend->setAuthTenant(new AuthTenant('technicalUser', SERVER_MOCK_DOMAIN_ID, TenantType::Technical));
    }

    private function assertEventInFull($calendarData, $class) {
        $this->assertStringContainsString('SUMMARY:Doctor', $calendarData);
        $this->assertStringContainsString('LOCATION:Hospital', $calendarData);
        $this->assertStringContainsString('CLASS:' . $class, $calendarData);
    }

    private function calendarQuery($uri, $filter) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'REPORT',
            'HTTP_DEPTH'        => '1',
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => $uri,
        ]);
        $request->setBody('<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="' . self::CALDAV_NS . '">'
            . '<d:prop><c:calendar-data/></d:prop><c:filter>' . $filter . '</c:filter></c:calendar-query>');

        $response = $this->request($request);
        $this->assertEquals(207, $response->status);

        return $response->getBodyAsString();
    }

    private function seriesWithPrivateOverride($overrideFirst) {
        $master = ['BEGIN:VEVENT', 'UID:series', 'DTSTAMP:20260101T000000Z',
            'DTSTART:20260101T090000Z', 'DTEND:20260101T100000Z', 'RRULE:FREQ=WEEKLY;COUNT=3',
            'CLASS:PUBLIC', 'SUMMARY:Weekly sync', 'END:VEVENT'];
        $override = ['BEGIN:VEVENT', 'UID:series', 'DTSTAMP:20260101T000000Z',
            'RECURRENCE-ID:20260108T090000Z', 'DTSTART:20260108T090000Z', 'DTEND:20260108T100000Z',
            'CLASS:PRIVATE', 'SUMMARY:Doctor', 'LOCATION:Hospital', 'END:VEVENT'];

        return implode("\r\n", array_merge(
            ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//test//EN'],
            $overrideFirst ? array_merge($override, $master) : array_merge($master, $override),
            ['END:VCALENDAR', '']));
    }

    private function privateEvent($location) {
        return implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//test//EN',
            'BEGIN:VEVENT', 'UID:secret', 'DTSTAMP:20260101T000000Z',
            'DTSTART:20260101T090000Z', 'DTEND:20260101T100000Z',
            'CLASS:PRIVATE', 'LOCATION:' . $location,
            'END:VEVENT', 'END:VCALENDAR', '']);
    }

    private function getBody($uri) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => $uri,
        ]);

        return $this->request($request)->getBodyAsString();
    }

    private function propFind($uri, $depth, $props) {
        return $this->propertiesOf($this->propFindRequest($uri, $depth, $props), $uri);
    }

    private function propFindRequest($uri, $depth, $props) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'PROPFIND',
            'HTTP_DEPTH'        => $depth,
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => $uri,
        ]);
        $request->setBody('<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:c="' . self::CALDAV_NS . '">'
            . '<d:prop>' . $props . '</d:prop></d:propfind>');

        $response = $this->request($request);
        $this->assertEquals(207, $response->status);

        return $response->getBodyAsString();
    }

    private function propertiesOf($body, $href) {
        $xml = simplexml_load_string($body);
        $xml->registerXPathNamespace('d', 'DAV:');
        $xml->registerXPathNamespace('c', self::CALDAV_NS);
        $response = '//d:response[d:href="' . $href . '"]';
        $calendarData = $xml->xpath($response . '//c:calendar-data');
        $contentLength = $xml->xpath($response . '//d:getcontentlength');

        return [
            'calendar-data'    => $calendarData ? (string) $calendarData[0] : null,
            'getcontentlength' => $contentLength ? (int) (string) $contentLength[0] : null,
        ];
    }

    private function event($uid, $class) {
        return implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//test//EN',
            'BEGIN:VEVENT', 'UID:' . $uid, 'DTSTAMP:20260101T000000Z',
            'DTSTART:20260101T090000Z', 'DTEND:20260101T100000Z',
            'CLASS:' . $class, 'SUMMARY:Doctor', 'LOCATION:Hospital',
            'END:VEVENT', 'END:VCALENDAR', '']);
    }

    private function copyOrMove($method, $source, $destination) {
        return $this->request([
            'REQUEST_METHOD'   => $method,
            'REQUEST_URI'      => $source,
            'HTTP_DESTINATION' => $destination,
        ]);
    }

    private function get($uri) {
        return $this->request([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => $uri,
        ]);
    }

    function testCopyOfHiddenPrivateEventIsForbidden() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->event('secret', 'PRIVATE'));

        $response = $this->copyOrMove('COPY', self::PUBLIC_CAL . '/secret.ics', self::OWN_CAL . '/copy.ics');

        $this->assertEquals(403, $response->status);
        $this->assertNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'copy.ics'));
    }

    function testCopyOfHiddenConfidentialEventIsForbidden() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->event('secret', 'CONFIDENTIAL'));

        $response = $this->copyOrMove('COPY', self::PUBLIC_CAL . '/secret.ics', self::OWN_CAL . '/copy.ics');

        $this->assertEquals(403, $response->status);
        $this->assertNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'copy.ics'));
    }

    function testCopyOfHiddenPrivateEventThroughSubscriptionIsForbidden() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'secret.ics', $this->event('secret', 'PRIVATE'));

        $response = $this->copyOrMove(
            'COPY',
            '/calendars/54b64eadf6d7d8e41d263e0f/subscription1/secret.ics',
            self::OWN_CAL . '/copy.ics'
        );

        $this->assertEquals(403, $response->status);
        $this->assertNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'copy.ics'));
    }

    public static function missingSources() {
        return [
            'COPY within the calendar' => ['COPY', self::OWN_CAL],
            'COPY from another calendar' => ['COPY', self::PUBLIC_CAL],
            'MOVE within the calendar' => ['MOVE', self::OWN_CAL],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('missingSources')]
    function testCopyOrMoveOfAMissingEventKeepsTheDestination($method, $sourceCalendar) {
        $this->caldavBackend->createCalendarObject($this->cal['id'], 'kept.ics', $this->event('kept', 'PUBLIC'));

        $response = $this->copyOrMove($method, $sourceCalendar . '/missing.ics', self::OWN_CAL . '/kept.ics');

        $this->assertEquals(404, $response->status);
        $this->assertNotNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'kept.ics'));
    }

    function testCopyOfPublicEventIsAllowed() {
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'meeting.ics', $this->event('meeting', 'PUBLIC'));

        $response = $this->copyOrMove('COPY', self::PUBLIC_CAL . '/meeting.ics', self::OWN_CAL . '/copy.ics');

        $this->assertEquals(201, $response->status);
        $this->assertStringContainsString('Hospital', $this->get(self::OWN_CAL . '/copy.ics')->getBodyAsString());
    }

    function testOwnerCanCopyTheirPrivateEvent() {
        $this->caldavBackend->createCalendarObject($this->cal['id'], 'secret.ics', $this->event('secret', 'PRIVATE'));

        $response = $this->copyOrMove(
            'COPY',
            self::OWN_CAL . '/secret.ics',
            '/calendars/54b64eadf6d7d8e41d263e0f/user1Calendar2/copy.ics'
        );

        $this->assertEquals(201, $response->status);
        $this->assertStringContainsString(
            'Hospital',
            $this->get('/calendars/54b64eadf6d7d8e41d263e0f/user1Calendar2/copy.ics')->getBodyAsString()
        );
    }

    function testMoveOfHiddenPrivateEventOutOfItsCalendarIsForbidden() {
        $this->caldavBackend->saveCalendarPublicRight($this->calUser2['id'], '{DAV:}write', [
            'principaluri' => $this->calUser2['principaluri'],
            'uri' => $this->calUser2['uri']
        ]);
        $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'secret.ics', $this->event('secret', 'PRIVATE'));

        $response = $this->copyOrMove(
            'MOVE',
            '/calendars/54b64eadf6d7d8e41d263e0e/calendar2/secret.ics',
            self::OWN_CAL . '/moved.ics'
        );

        $this->assertEquals(403, $response->status);
        $this->assertNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'moved.ics'));
        $this->assertNotNull($this->caldavBackend->getCalendarObject($this->calUser2['id'], 'secret.ics'));
    }
}
