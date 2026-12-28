<?php

namespace ESN\CalDAV\Schedule;

use ESN\CalDAV\BinaryAttachmentPlugin;
use ESN\CalDAV\VideoConferencePlugin;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\ServerPlugin;
use Sabre\VObject\Document;
use Sabre\VObject\ITip\Message;

/**
 * @medium
 */
#[\AllowDynamicProperties]
class ITipPluginTest extends \PHPUnit\Framework\TestCase
{

    use \Sabre\VObject\PHPUnitAssertions;

    protected $iTipRequestData = [
        'method' => 'REPLY',
        'uid' => 'event1',
        'sequence' => '1',
        'sender' => 'a@linagora.com',
        'recipient' => 'b@linagora.com',
        'ical' => 'BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
CREATED:30120313T142342Z
UID:event1
DTEND;TZID=Europe/Berlin:20120227T000000
TRANSP:OPAQUE
SUMMARY:Monday 0h
DTSTART;TZID=Europe/Berlin:30120227T000000
DTSTAMP:30120313T142416Z
SEQUENCE:4
ORGANIZER;CN=B:mailto:b@linagora.com
ATTENDEE:mailto:b@linagora.com
ATTENDEE:mailto:a@linagora.com
END:VEVENT
END:VCALENDAR'
    ];

    function setUp(): void
    {
        $this->iTipPlugin = new StoredOrganizerITipPlugin(['principals/users/b' => 'mailto:b@linagora.com']);
        $this->calDavPlugin = new CalDavPluginMock();
        $this->authPlugin = new AuthPluginMock('principals/users/b');
        $this->aclPlugin = new AclPluginMock([
            'mailto:a@linagora.com' => 'principals/users/a',
            'mailto:b@linagora.com' => 'principals/users/b',
            'mailto:c@linagora.com' => 'principals/users/c',
            'mailto:x@linagora.com' => 'principals/users/x',
        ]);
        $this->server = new \Sabre\DAV\Server([]);
        $this->server->addPlugin($this->authPlugin);
        $this->server->addPlugin($this->aclPlugin);
        $this->server->addPlugin($this->iTipPlugin);
        $this->server->addPlugin($this->calDavPlugin);
    }

    private function setAuthenticatedPrincipal(string $principal): void
    {
        $this->authPlugin->setCurrentPrincipal($principal);
    }

    function makeRequest($body)
    {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'ITIP',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/calendars/54b64eadf6d7d8e41d263e0f',
        ));

        $request->setBody(json_encode($body));

        return $request;
    }

    function testITipShouldReturn400IfUIDIsMissing()
    {
        $this->iTipRequestData['uid'] = null;

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'uid must be a non-empty string');
    }
    
    function testITipShouldReturn400IfRecipientIsMissing()
    {
        $this->iTipRequestData['recipient'] = null;

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'recipient must be a non-empty string');
    }

    function testITipShouldReturn400IfSenderIsMissing()
    {
        $this->iTipRequestData['sender'] = null;

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'sender must be a non-empty string');
    }

    function testITipShouldReturn400IfIcalIsMissing()
    {
        $this->iTipRequestData['ical'] = null;

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical must be a non-empty string');
    }

    private function assertRawBodyIsRejected(string $body, string $expectedMessage)
    {
        $request = $this->makeRequest([]);
        $request->setBody($body);

        try {
            $this->iTipPlugin->iTip($request);
        } catch (BadRequest $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
            return;
        }
        $this->fail('The iTIP request should have been rejected');
    }

    function testITipShouldReturn400IfSenderIsAbsent()
    {
        $this->assertRawBodyIsRejected('{"uid":"x","recipient":"b@linagora.com","ical":"X"}', 'sender must be a non-empty string');
    }

    function testITipShouldReturn400IfBodyIsNotAnObject()
    {
        $this->assertRawBodyIsRejected('"not an object"', 'A JSON object body is required');
    }

    function testITipShouldReturn400IfBodyIsNotJson()
    {
        $this->assertRawBodyIsRejected('not json', 'A JSON object body is required');
    }

    function testITipShouldReturn400IfIcalIsNotParsable()
    {
        $this->iTipRequestData['ical'] = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nEND:VEVE:T\r\nEND:VCALENDAR\r\n";

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical must be a valid iCalendar object');
    }

    function testITipShouldReturn400IfIcalIsNotICalendar()
    {
        $this->iTipRequestData['ical'] = 'not ical';

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical must be a valid iCalendar object');
    }

    function testITipShouldReturn400IfIcalIsAVCard()
    {
        $this->iTipRequestData['ical'] = "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:a\r\nEND:VCARD\r\n";

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical must be a valid iCalendar object');
    }

    function testITipShouldReturn400IfIcalHoldsNoVevent()
    {
        $this->iTipRequestData['ical'] = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REQUEST\r\nBEGIN:VTODO\r\n"
            . "UID:task-1\r\nDTSTAMP:20260202T080000Z\r\nORGANIZER:mailto:a@linagora.com\r\n"
            . "ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:b@linagora.com\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical must hold a VEVENT');
    }

    function testITipShouldReturn400IfIcalIsAnEmptyCalendar()
    {
        $this->iTipRequestData['ical'] = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REQUEST\r\nEND:VCALENDAR\r\n";

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical must hold a VEVENT');
    }

    function testITipShouldReturn400IfSenderIsNotAString()
    {
        $this->iTipRequestData['sender'] = ['a@linagora.com'];

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'sender must be a non-empty string');
    }

    function testITipShouldReturn400IfSequenceIsNotAScalar()
    {
        $this->iTipRequestData['sequence'] = new \stdClass();

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'sequence must be an integer');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['REPLY'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['REQUEST'])]
    function testITipShouldNotTakeTheReplyToAsTheSender(string $method)
    {
        $this->iTipRequestData['method'] = $method;
        $this->iTipRequestData['sender'] = 'x@linagora.com';
        $this->iTipRequestData['replyTo'] = 'a@linagora.com';

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(204, $this->server->httpResponse->getStatus());
        $this->assertSame('mailto:x@linagora.com', $this->calDavPlugin->deliveredMessage->sender);
    }

    function testITipCounterShouldReturn403WhenOnlyTheReplyToIsTheAuthenticatedUser()
    {
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->iTipRequestData['replyTo'] = 'b@linagora.com';

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(403, $this->server->httpResponse->getStatus());
    }

    function testITipShouldReturn400IfMethodIsNotAScalar()
    {
        $this->iTipRequestData['method'] = ['COUNTER'];

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'method must be one of REQUEST, REPLY, CANCEL, COUNTER');
    }

    function testITipShouldReturn400IfMethodIsNotAnITipMethodItHandles()
    {
        $this->iTipRequestData['method'] = 'ADD';

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'method must be one of REQUEST, REPLY, CANCEL, COUNTER');
    }

    function testITipShouldReturn400IfMethodIsNotUpperCase()
    {
        $this->iTipRequestData['method'] = 'request';

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'method must be one of REQUEST, REPLY, CANCEL, COUNTER');
    }

    function testITipShouldReturn400IfIcalCarriesAnotherUid()
    {
        $this->iTipRequestData['method'] = 'REQUEST';
        $this->iTipRequestData['ical'] = str_replace('END:VCALENDAR',
            "BEGIN:VEVENT\nUID:another-event\nDTSTART:30120305T090000Z\nDTSTAMP:30120313T142416Z\nEND:VEVENT\nEND:VCALENDAR",
            $this->iTipRequestData['ical']);

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'The UID of every component of ical must be the given uid');
        $this->assertNull($this->calDavPlugin->deliveredMessage);
    }

    function testITipShouldReturn400IfIcalUidDiffersFromPayloadUid()
    {
        $this->iTipRequestData['method'] = 'REQUEST';
        $this->iTipRequestData['uid'] = 'other-uid@x.com';

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'The UID of every component of ical must be the given uid');
        $this->assertNull($this->calDavPlugin->deliveredMessage);
    }

    function testITipShouldReturn400IfIcalEventHasNoUid()
    {
        $this->iTipRequestData['method'] = 'REQUEST';
        $this->iTipRequestData['ical'] = str_replace("UID:event1\n", '', $this->iTipRequestData['ical']);

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'The UID of every component of ical must be the given uid');
        $this->assertNull($this->calDavPlugin->deliveredMessage);
    }

    function testITipShouldReturn400IfIcalHasNoEvent()
    {
        $this->iTipRequestData['ical'] = "BEGIN:VCALENDAR\nVERSION:2.0\nEND:VCALENDAR";

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical must hold a VEVENT');
    }

    function testITipCounterShouldReturn400WhenDtstartIsNotParsable()
    {
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->iTipRequestData['sender'] = 'b@linagora.com';
        $this->iTipRequestData['ical'] = str_replace('DTSTART;TZID=Europe/Berlin:30120227T000000',
            'DTSTART:', $this->iTipRequestData['ical']);

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical holds an invalid DTSTART');
    }

    function testITipRequestShouldReturn204WhenAttendeeAddressDiffersFromRecipient()
    {
        // The ICS carries an arbitrary participant address (organizer b, attendees b/a) that
        // does not string-match the targeted recipient c. The routing decision (the URL /
        // recipient resolving to the authenticated principal) is authoritative, so the iTIP
        // must still be delivered onto c's calendar rather than rejected with a 400.
        $this->iTipRequestData['method'] = 'REQUEST';
        $this->iTipRequestData['recipient'] = 'c@linagora.com';
        $this->setAuthenticatedPrincipal('principals/users/c');
        $request = $this->makeRequest($this->iTipRequestData);

        $this->iTipPlugin->iTip($request);

        $response = $this->server->httpResponse;

        $this->assertEquals(204, $response->getStatus());
    }
    
    function testITipShouldReturn204IfRecipientIsConcernedByEvent()
    {
        $request = $this->makeRequest($this->iTipRequestData);

        $this->iTipPlugin->iTip($request);

        $response = $this->server->httpResponse;

        $this->assertEquals(204, $response->getStatus());
    }

    function testITipRequestFiltersUntrustedLinksBeforeLocalDelivery()
    {
        $this->server->addPlugin(new BinaryAttachmentPlugin(
            BinaryAttachmentPlugin::MODE_FILTER, 'https://{fdqn}-drive.linagora.com'));
        $this->server->addPlugin(new VideoConferencePlugin('https://meet.linagora.com'));
        $this->iTipRequestData['method'] = 'REQUEST';
        $this->iTipRequestData['ical'] = str_replace('END:VEVENT',
            "X-OPENPAAS-VIDEOCONFERENCE:https://meet.linagora.com/room\n" .
            "X-OPENPAAS-VIDEOCONFERENCE:https://meet.linagora.com.evil.test/room\n" .
            "CONFERENCE;VALUE=URI;FEATURE=VIDEO:https://meet.linagora.com.evil.test/other\n" .
            "ATTACH:https://tung-drive.linagora.com/file.pdf\n" .
            "ATTACH:https://tung-drive.linagora.com.evil.test/file.pdf\nEND:VEVENT",
            $this->iTipRequestData['ical']);

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(204, $this->server->httpResponse->getStatus());
        $delivered = $this->calDavPlugin->deliveredMessage->message->serialize();
        $this->assertStringContainsString('https://meet.linagora.com/room', $delivered);
        $this->assertStringContainsString('https://tung-drive.linagora.com/file.pdf', $delivered);
        $this->assertStringNotContainsString('meet.linagora.com.evil.test', $delivered);
        $this->assertStringNotContainsString('tung-drive.linagora.com.evil.test', $delivered);
    }
    
    function testITipRequestDropsPropertiesNamedLikeAComponentBeforeLocalDelivery()
    {
        $this->iTipRequestData['method'] = 'REQUEST';
        $this->iTipRequestData['ical'] = str_replace(
            ['BEGIN:VEVENT', 'END:VEVENT'],
            ["VEVENT:x\nBEGIN:VEVENT", "VALARM:x\nEND:VEVENT"],
            $this->iTipRequestData['ical']);

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(204, $this->server->httpResponse->getStatus());
        $delivered = $this->calDavPlugin->deliveredMessage;
        $this->assertSame('mailto:a@linagora.com', $delivered->sender);
        $this->assertStringNotContainsString('VEVENT:x', $delivered->message->serialize());
        $this->assertStringNotContainsString('VALARM:x', $delivered->message->serialize());
    }

    function testITipShouldReturn400IfTheOnlyVeventIsAProperty()
    {
        $this->iTipRequestData['ical'] = "BEGIN:VCALENDAR\nVERSION:2.0\nVEVENT:x\nEND:VCALENDAR";

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), 'ical must hold a VEVENT');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['sender'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['recipient'])]
    function testITipShouldReturn400IfAnAddressHoldsAControlCharacter(string $key)
    {
        $this->iTipRequestData[$key] = "a@example.com\nforged";

        $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), $key . ' must not hold control characters');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['ORGANIZER'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ATTENDEE'])]
    function testITipShouldReturn400IfAnAddressIsAComponent(string $name)
    {
        $uid = $this->iTipRequestData['uid'];
        $event = "BEGIN:VEVENT\nUID:$uid\nDTSTART:20260105T100000Z\n";
        $component = "BEGIN:$name\nEND:$name\n";
        $override = $event . "RECURRENCE-ID:20260106T100000Z\n";

        foreach ([$event . $component . "END:VEVENT\n", $event . "END:VEVENT\n" . $override . $component . "END:VEVENT\n"] as $events) {
            $this->iTipRequestData['ical'] = "BEGIN:VCALENDAR\nVERSION:2.0\n" . $events . 'END:VCALENDAR';
            $this->assertRawBodyIsRejected(json_encode($this->iTipRequestData), $name . ' must be a property');
        }
    }

    function testITipShouldEmitITipIfMethodeNotCounter()
    {
        $iTipCalled = false;
        $scheduleCalled = false;
        $this->server->on('iTip', function() use (&$iTipCalled) {
            $iTipCalled = true;
        });
        $this->server->on('schedule', function() use (&$scheduleCalled) {
            $scheduleCalled = true;
        });
        $request = $this->makeRequest($this->iTipRequestData);

        $this->iTipPlugin->itip($request);

        $response = $this->server->httpResponse;

        $this->assertTrue($iTipCalled);
        $this->assertFalse($scheduleCalled);
        $this->assertEquals(204, $response->getStatus());
    }
    
    function testITipShouldEmitScheduleIfMethodeCounter()
    {
        $iTipCalled = false;
        $scheduleCalled = false;
        $this->server->on('iTip', function() use (&$iTipCalled) {
            $itipCalled = true;
        });
        $this->server->on('schedule', function() use (&$scheduleCalled) {
            $scheduleCalled = true;
        });
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->iTipRequestData['sender'] = 'b@linagora.com';
        $request = $this->makeRequest($this->iTipRequestData);

        $this->iTipPlugin->iTip($request);

        $response = $this->server->httpResponse;

        $this->assertTrue($scheduleCalled);
        $this->assertFalse($iTipCalled);
        $this->assertEquals(204, $response->getStatus());
    }

    function testITipReplyWithoutOrganizerShouldReturn204WhenSenderIsAttendee()
    {
        $this->iTipRequestData['method'] = 'REPLY';
        $this->iTipRequestData['recipient'] = 'b@linagora.com';
        $this->iTipRequestData['sender'] = 'a@linagora.com';
        $this->iTipRequestData['ical'] = 'BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
CREATED:20120313T142342Z
UID:event1
DTEND;TZID=Europe/Berlin:20120227T000000
TRANSP:OPAQUE
SUMMARY:Monday 0h
DTSTART;TZID=Europe/Berlin:20120227T000000
DTSTAMP:20120313T142416Z
SEQUENCE:4
ATTENDEE:mailto:b@linagora.com
ATTENDEE:mailto:a@linagora.com
END:VEVENT
END:VCALENDAR';

        $request = $this->makeRequest($this->iTipRequestData);
        $this->iTipPlugin->iTip($request);

        $response = $this->server->httpResponse;
        $this->assertEquals(204, $response->getStatus());
    }

    function testITipReplyShouldReturn204WhenOrganizerAddressDiffersFromRecipient()
    {
        // REPLY whose ORGANIZER (b) is an arbitrary address that does not match the targeted
        // recipient c. Participant-identity string matching must not cause a rejection: the
        // request targets c's calendar, so it is delivered.
        $this->iTipRequestData['method'] = 'REPLY';
        $this->iTipRequestData['recipient'] = 'c@linagora.com';
        $this->iTipRequestData['sender'] = 'x@linagora.com';
        $this->setAuthenticatedPrincipal('principals/users/c');
        $this->iTipRequestData['ical'] = 'BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
CREATED:20120313T142342Z
UID:event1
DTEND;TZID=Europe/Berlin:20120227T000000
TRANSP:OPAQUE
SUMMARY:Monday 0h
DTSTART;TZID=Europe/Berlin:20120227T000000
DTSTAMP:20120313T142416Z
SEQUENCE:4
ORGANIZER;CN=B:mailto:b@linagora.com
ATTENDEE:mailto:b@linagora.com
ATTENDEE:mailto:a@linagora.com
END:VEVENT
END:VCALENDAR';

        $request = $this->makeRequest($this->iTipRequestData);
        $this->iTipPlugin->iTip($request);

        $response = $this->server->httpResponse;
        $this->assertEquals(204, $response->getStatus());
    }

    function testITipShouldReturn403IfMethodIsNotCounterAndAuthenticatedIsNotRecipient()
    {
        $this->setAuthenticatedPrincipal('principals/users/a');
        $request = $this->makeRequest($this->iTipRequestData);

        $this->iTipPlugin->iTip($request);

        $response = $this->server->httpResponse;
        $this->assertEquals(403, $response->getStatus());
    }

    function testITipCounterShouldReturn403WhenAuthenticatedCannotActAsSender()
    {
        $this->iTipRequestData['method'] = 'COUNTER';
        $request = $this->makeRequest($this->iTipRequestData);

        $this->iTipPlugin->iTip($request);

        $response = $this->server->httpResponse;
        $this->assertEquals(403, $response->getStatus());
    }

    function testITipCounterShouldReturn204WhenAuthenticatedHasWriteAccessToSender()
    {
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->aclPlugin->setMemberships([
            'principals/users/a/calendar-proxy-write' => ['principals/users/b'],
        ]);
        $request = $this->makeRequest($this->iTipRequestData);

        $this->iTipPlugin->iTip($request);

        $response = $this->server->httpResponse;
        $this->assertEquals(204, $response->getStatus());
    }

    function testITipCounterShouldReturn403WhenRecipientIsNotStoredOrganizer()
    {
        $scheduleCalled = false;
        $this->server->on('schedule', function() use (&$scheduleCalled) {
            $scheduleCalled = true;
        });
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->iTipRequestData['sender'] = 'b@linagora.com';
        $this->iTipRequestData['recipient'] = 'c@linagora.com';

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(403, $this->server->httpResponse->getStatus());
        $this->assertFalse($scheduleCalled);
    }

    function testITipCounterShouldReturn403WhenRecipientIsExternalAddress()
    {
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->iTipRequestData['sender'] = 'b@linagora.com';
        $this->iTipRequestData['recipient'] = 'qa-not-a-user@example.com';

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(403, $this->server->httpResponse->getStatus());
    }

    function testITipCounterShouldIgnoreOrganizerOfSubmittedIcs()
    {
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->iTipRequestData['sender'] = 'b@linagora.com';
        $this->iTipRequestData['recipient'] = 'c@linagora.com';
        $this->iTipRequestData['ical'] = str_replace('ORGANIZER;CN=B:mailto:b@linagora.com',
            'ORGANIZER:mailto:c@linagora.com', $this->iTipRequestData['ical']);

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(403, $this->server->httpResponse->getStatus());
    }

    function testITipCounterShouldReturn403WhenStoredEventIsNotFound()
    {
        $this->iTipPlugin->setStoredOrganizers([]);
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->iTipRequestData['sender'] = 'b@linagora.com';

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(403, $this->server->httpResponse->getStatus());
    }

    function testITipCounterShouldMatchStoredOrganizerCaseInsensitively()
    {
        $this->iTipPlugin->setStoredOrganizers(['principals/users/b' => 'MAILTO:B@linagora.com']);
        $this->iTipRequestData['method'] = 'COUNTER';
        $this->iTipRequestData['sender'] = 'b@linagora.com';

        $this->iTipPlugin->iTip($this->makeRequest($this->iTipRequestData));

        $this->assertEquals(204, $this->server->httpResponse->getStatus());
    }

}

#[\AllowDynamicProperties]
class StoredOrganizerITipPlugin extends ITipPlugin
{
    // Stored ORGANIZER of the event, by principal whose calendar holds a copy.
    private $storedOrganizers;
    // ORGANIZERs of the Team Calendar copies, by principal writing to these Team Calendars.
    private $teamCalendarOrganizers = [];

    function __construct(array $storedOrganizers)
    {
        $this->storedOrganizers = $storedOrganizers;
    }

    function setStoredOrganizers(array $storedOrganizers): void
    {
        $this->storedOrganizers = $storedOrganizers;
    }

    function setTeamCalendarOrganizers(array $teamCalendarOrganizers): void
    {
        $this->teamCalendarOrganizers = $teamCalendarOrganizers;
    }

    protected function findStoredOrganizer(string $principalUri, Message $message): ?string
    {
        return $this->storedOrganizers[$principalUri] ?? null;
    }

    protected function findTeamCalendarOrganizers(string $principalUri, Message $message): array
    {
        return $this->teamCalendarOrganizers[$principalUri] ?? [];
    }
}

#[\AllowDynamicProperties]
class CalDavPluginMock extends ServerPlugin
{
    public $deliveredMessage;

    function getPluginName()
    {
        return 'caldav-schedule';
    }

    function initialize(\Sabre\DAV\Server $server)
    {
        $this->server = $server;
    }

    function scheduleLocalDelivery($message)
    {
        $this->deliveredMessage = $message;
    }

}

#[\AllowDynamicProperties]
class AuthPluginMock extends ServerPlugin
{
    private $currentPrincipal;

    function __construct(string $currentPrincipal)
    {
        $this->currentPrincipal = $currentPrincipal;
    }

    function getPluginName()
    {
        return 'auth';
    }

    function initialize(\Sabre\DAV\Server $server)
    {
        $this->server = $server;
    }

    function setCurrentPrincipal(string $principal): void
    {
        $this->currentPrincipal = $principal;
    }

    function getCurrentPrincipal(): string
    {
        return $this->currentPrincipal;
    }
}

#[\AllowDynamicProperties]
class AclPluginMock extends ServerPlugin
{
    private $principalMap;
    private $writablePaths = [];
    private $memberships = [];

    function __construct(array $principalMap)
    {
        $this->principalMap = $principalMap;
    }

    function getPluginName()
    {
        return 'acl';
    }

    function initialize(\Sabre\DAV\Server $server)
    {
        $this->server = $server;
    }

    function setWritablePaths(array $paths): void
    {
        $this->writablePaths = $paths;
    }

    function setMemberships(array $memberships): void
    {
        $this->memberships = $memberships;
    }

    function getPrincipalByUri($uri)
    {
        if (!is_string($uri)) {
            return null;
        }

        $normalized = strtolower($uri);
        return $this->principalMap[$normalized] ?? null;
    }

    function principalMatchesPrincipal($candidate, $current): bool
    {
        $c = strtolower(trim((string)$candidate, '/'));
        $p = strtolower(trim((string)$current, '/'));
        if ($c === $p) return true;
        return in_array($p, $this->memberships[$c] ?? [], true);
    }

    function checkPrivileges($path, $privilege, $recursion = null, $throwExceptions = null): bool
    {
        return in_array(ltrim((string)$path, '/'), $this->writablePaths, true);
    }
}
