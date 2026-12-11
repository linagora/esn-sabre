<?php

namespace ESN\CalDAV;

use PHPUnit\Framework\Attributes\DataProvider;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

/**
 * A property named like a component (VEVENT:x, VALARM:x) is dropped on write instead of being
 * used as an event or an alarm (issue #1008).
 *
 * @medium
 */
class ComponentNamedPropertyPutTest extends \ESN\DAV\ServerMock {

    const OBJECT_URI = 'component-named-property.ics';

    function setUp(): void {
        parent::setUp();

        $this->server->addPlugin(new VideoConferencePlugin());
        $this->server->addPlugin(new ParticipationPlugin());
        $this->server->addPlugin(new Schedule\AMQPSchedulePlugin(
            $this->createStub(\ESN\Publisher\AMQPPublisher::class), $this->principalBackend));
        $this->server->addPlugin(new ImportPlugin());

        set_error_handler(function ($no, $str, $file, $line) {
            throw new \ErrorException($str, 0, $no, $file, $line); // as esn.php does
        });
    }

    function tearDown(): void {
        restore_error_handler();
        parent::tearDown();
    }

    static function componentNamedProperties(): array {
        return [
            'VEVENT before the event' => ['BEGIN:VEVENT', "VEVENT:x\r\nBEGIN:VEVENT", 'VEVENT:x'],
            'VEVENT after the event' => ['END:VEVENT', "END:VEVENT\r\nVEVENT:x", 'VEVENT:x'],
            'lower case VEVENT' => ['BEGIN:VEVENT', "vevent:x\r\nBEGIN:VEVENT", 'VEVENT:x'],
            'VEVENT once its name is repaired' => ['BEGIN:VEVENT', "..VEVENT:x\r\nBEGIN:VEVENT", 'VEVENT:x'],
            'VALARM in the event' => ['SUMMARY:Odd', "SUMMARY:Odd\r\nVALARM:x", 'VALARM:x'],
        ];
    }

    #[DataProvider('componentNamedProperties')]
    function testPutStoresTheEventWithoutTheProperty(string $line, string $replacement, string $property) {
        $this->assertStoredWithout($property, $this->put(str_replace($line, $replacement, $this->event())));
    }

    #[DataProvider('componentNamedProperties')]
    function testImportStoresTheEventWithoutTheProperty(string $line, string $replacement, string $property) {
        $this->assertStoredWithout($property, $this->put(str_replace($line, $replacement, $this->event()), '?import'));
    }

    #[DataProvider('componentNamedProperties')]
    function testPutOfAMeetingStoresItWithoutTheProperty(string $line, string $replacement, string $property) {
        $meeting = str_replace('SUMMARY:Odd', "SUMMARY:Odd\r\nORGANIZER:mailto:robertocarlos@realmadrid.com\r\n"
            . 'ATTENDEE:mailto:johndoe@example.org', $this->event());

        $this->assertStoredWithout($property, $this->put(str_replace($line, $replacement, $meeting)));
    }

    private function assertStoredWithout(string $property, $response): void {
        $this->assertEquals(201, $response->getStatus(), $response->getBodyAsString());

        $stored = $this->caldavBackend->getCalendarObject($this->cal['id'], self::OBJECT_URI)['calendardata'];
        $this->assertStringNotContainsStringIgnoringCase($property, $stored);
        $this->assertStringContainsString('SUMMARY:Odd', $stored);
        $this->assertSame(1, substr_count($stored, 'BEGIN:VEVENT'));
        $this->assertSame(1, substr_count($stored, 'BEGIN:VALARM'));
    }

    private function put(string $body, string $query = '') {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'PUT',
            'HTTP_CONTENT_TYPE' => 'text/calendar',
            'REQUEST_URI'       => '/calendars/54b64eadf6d7d8e41d263e0f/calendar1/' . self::OBJECT_URI . $query,
        ]);
        $request->setBody($body);

        return $this->request($request);
    }

    private function event(): string {
        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:qa',
            'BEGIN:VEVENT',
            'UID:component-named-property',
            'DTSTAMP:20261211T000000Z',
            'DTSTART:20270104T100000Z',
            'SUMMARY:Odd',
            'BEGIN:VALARM',
            'ACTION:DISPLAY',
            'DESCRIPTION:Reminder',
            'TRIGGER:-PT10M',
            'END:VALARM',
            'END:VEVENT',
            'END:VCALENDAR',
        ]) . "\r\n";
    }
}
