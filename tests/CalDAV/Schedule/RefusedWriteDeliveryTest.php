<?php

namespace ESN\CalDAV\Schedule;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

/**
 * @medium
 */
class RefusedWriteDeliveryTest extends \ESN\DAV\ServerMock {

    const HOME = '/calendars/54b64eadf6d7d8e41d263e0f/calendar1/';

    private $refuse = false;
    private $publisher;

    function setUp(): void {
        parent::setUp();

        $this->publisher = new class implements \ESN\Publisher\Publisher {
            public $deliveries = [];

            function publish($topic, $message) {
                $delivery = json_decode($message, true);
                $this->deliveries[] = $delivery['method'] . ' ' . $delivery['uid'];
            }
        };
        $this->server->addPlugin(new AMQPSchedulePlugin($this->publisher, $this->principalBackend));
        // After the scheduling plugin, as a storage failure
        $refuse = function () {
            if ($this->refuse) {
                throw new \Sabre\DAV\Exception\Forbidden('refused');
            }
        };
        $this->server->on('beforeCreateFile', $refuse, 1000);
        $this->server->on('beforeUnbind', $refuse, 1000);
        // As esn.php does: a PHP warning becomes an ErrorException, answered with a 500.
        set_error_handler(function ($errno, $errstr, $errfile, $errline) {
            throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
        });
    }

    function tearDown(): void {
        restore_error_handler();
        parent::tearDown();
    }

    function testRefusedCreationIsNeverPublished() {
        $this->refuse = true;
        $this->assertSame(403, $this->send('PUT', 'refused'));
        $this->refuse = false;
        $this->assertSame([], $this->publisher->deliveries);

        $this->assertSame(201, $this->send('PUT', 'stored'));
        $this->assertSame(['REQUEST stored'], $this->publisher->deliveries);
    }

    function testRefusedDeletionIsNeverPublished() {
        $this->assertSame(201, $this->send('PUT', 'kept'));
        $this->assertSame(201, $this->send('PUT', 'deleted'));
        $this->publisher->deliveries = [];

        $this->refuse = true;
        $this->assertSame(403, $this->send('DELETE', 'kept'));
        $this->refuse = false;
        $this->assertSame([], $this->publisher->deliveries);

        $this->assertSame(204, $this->send('DELETE', 'deleted'));
        $this->assertSame(['CANCEL deleted'], $this->publisher->deliveries);
    }

    function testDeletionOfATaskSucceedsAndIsNotPublished() {
        $this->assertSame(201, $this->send('PUT', 'task', $this->withoutEvent('VTODO', 'task')));

        $this->assertSame(204, $this->send('DELETE', 'task'));

        $this->assertNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'task.ics'));
        $this->assertSame([], $this->publisher->deliveries);
    }

    function testDeletionOfAJournalSucceedsAndIsNotPublished() {
        // Stored directly: the calendars of the mock do not accept a PUT of a VJOURNAL
        $this->caldavBackend->createCalendarObject($this->cal['id'], 'journal.ics', $this->withoutEvent('VJOURNAL', 'journal'));

        $this->assertSame(204, $this->send('DELETE', 'journal'));

        $this->assertNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'journal.ics'));
        $this->assertSame([], $this->publisher->deliveries);
    }

    private function withoutEvent(string $component, string $uid): string {
        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Test//Test//EN',
            "BEGIN:$component",
            "UID:$uid",
            'DTSTAMP:20300101T000000Z',
            'SUMMARY:Buy milk',
            "END:$component",
            'END:VCALENDAR',
            ''
        ]);
    }

    private function send(string $method, string $uid, ?string $ics = null): int {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $method,
            'HTTP_CONTENT_TYPE' => 'text/calendar',
            'REQUEST_URI' => self::HOME . $uid . '.ics'
        ]);
        $request->setBody($method === 'PUT' ? $ics ?? implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Test//Test//EN',
            'BEGIN:VEVENT',
            "UID:$uid",
            'DTSTAMP:20300101T000000Z',
            'DTSTART:20300101T090000Z',
            'DTEND:20300101T100000Z',
            'ORGANIZER:mailto:robertocarlos@realmadrid.com',
            'ATTENDEE:mailto:johndoe@example.org',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]) : null);

        return $this->request($request)->getStatus();
    }
}
