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

    private function send(string $method, string $uid): int {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $method,
            'HTTP_CONTENT_TYPE' => 'text/calendar',
            'REQUEST_URI' => self::HOME . $uid . '.ics'
        ]);
        $request->setBody($method === 'PUT' ? implode("\r\n", [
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
