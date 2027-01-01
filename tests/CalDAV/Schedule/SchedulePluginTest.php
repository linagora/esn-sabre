<?php

namespace ESN\CalDAV\Schedule;

use ESN\CalDAV\Schedule\Exception\ForbiddenAttendeeSchedulingObjectChange;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\DAV\SimpleFile;
use Sabre\DAV\IProperties;
use Sabre\HTTP\Request;
use Sabre\VObject\ITip\Message;
use Sabre\VObject\Reader;

#[\AllowDynamicProperties]
class SchedulePluginTest extends \PHPUnit\Framework\TestCase {
    private $plugin;
    // ObjectIds of the Team Calendar copies of daily-2: the one of bob's other Team Calendar is
    // a second older
    private $teamCopyIds = ['team2-id' => '000000010000000000000000', 'team-id' => '000000020000000000000000'];

    function setUp(): void {
        $server = new Server();

        $this->plugin = new Plugin();
        $this->plugin->initialize($server);
    }

    function testDeliveryLookupShouldFindMovedCopyInWritableTeamCalendar() {
        foreach (['REQUEST', 'CANCEL'] as $method) {
            $backend = $this->createMock(\ESN\CalDAV\Backend\Mongo::class);
            $backend->expects($this->once())->method('findCalendarObjectsByUid')
                ->with('event-team', ['physical-id'], ['metadata.schedulingRecipientPrincipalUri' => 'principals/users/alice'])
                ->willReturn([['calendarid' => 'physical-id', 'uri' => 'renamed.ics']]);
            $object = $this->createStub(\Sabre\CalDAV\ICalendarObject::class);
            $object->method('get')->willReturn($this->newCalendarObject('event-team', 'bob@example.org'));
            $calendar = $this->createStub(\ESN\CalDAV\SharedCalendar::class);
            $calendar->method('getName')->willReturn('calendar');
            $calendar->method('getCalendarId')->willReturn('physical-id');
            $calendar->method('getChild')->willReturn($object);
            $calendar->method('getOwner')->willReturn('principals/team-calendars/team');
            $calendar->method('getShareAccess')->willReturn($method === 'REQUEST' ? 3 : 5);
            $home = $this->createMock(\ESN\CalDAV\CalendarHome::class);
            $home->method('getName')->willReturn('alice');
            $home->expects($this->once())->method('getCalendarObjectByUID')->willReturn(null);
            $home->method('getChildren')->willReturn([$calendar]);
            $home->method('getChild')->willReturn($calendar);
            $server = new Server([new SimpleCollection('calendars', [$home])]);
            $server->addPlugin(new \ESN\CalDAV\TeamCalendarSchedulingRecipientPlugin($backend));
            $plugin = new Plugin();
            $server->addPlugin($plugin);
            $message = $this->newReplyMessage('event-team', 'mailto:alias@example.org');
            $message->method = $method;
            $lookup = new \ReflectionMethod(Plugin::class, 'loadCalendarObjectForDelivery');
            $result = $lookup->invoke($plugin, 'calendars/alice', $message, 'principals/users/alice');
            $this->assertSame($object, $result['objectNode']);
        }
    }

    function testDeliveryLookupShouldKeepPersonalFallbackAndReplyRouting() {
        foreach (['REQUEST', 'CANCEL', 'REPLY'] as $method) {
            $backend = $this->createMock(\ESN\CalDAV\Backend\Mongo::class);
            $backend->expects($this->never())
                ->method('findCalendarObjectsByUid')->willReturn([]);
            $home = $this->createMock(\ESN\CalDAV\CalendarHome::class);
            $home->method('getName')->willReturn('alice');
            $home->expects($this->once())->method('getCalendarObjectByUID')->with('event-team')->willReturn(null);
            $home->method('getChildren')->willReturn([]);
            $server = new Server([new SimpleCollection('calendars', [$home])]);
            $server->addPlugin(new \ESN\CalDAV\TeamCalendarSchedulingRecipientPlugin($backend));
            $plugin = new Plugin();
            $server->addPlugin($plugin);
            $message = $this->newReplyMessage('event-team', 'mailto:alice@example.org');
            $message->method = $method;
            $lookup = new \ReflectionMethod(Plugin::class, 'loadCalendarObjectForDelivery');
            $this->assertSame([
                'objectNode' => null,
                'calendarData' => null,
                'calendarObject' => null
            ], $lookup->invoke($plugin, 'calendars/alice', $message, 'principals/users/alice'));
        }
    }

    function testDeliveryLookupShouldPreferPersonalCopyWithoutMetadataQuery() {
        foreach (['REQUEST', 'CANCEL', 'REPLY'] as $method) {
            $backend = $this->createMock(\ESN\CalDAV\Backend\Mongo::class);
            $backend->expects($this->never())->method('findCalendarObjectsByUid');
            $object = new SimpleFile('personal.ics', $this->newCalendarObject('event-team', 'bob@example.org'));
            $home = $this->createMock(\ESN\CalDAV\CalendarHome::class);
            $home->method('getName')->willReturn('alice');
            $home->expects($this->once())->method('getCalendarObjectByUID')->willReturn('personal.ics');
            $home->expects($this->never())->method('getChildren');
            $home->method('getChild')->willReturn($object);
            $server = new Server([new SimpleCollection('calendars', [$home])]);
            $server->addPlugin(new \ESN\CalDAV\TeamCalendarSchedulingRecipientPlugin($backend));
            $plugin = new Plugin();
            $server->addPlugin($plugin);
            $message = $this->newReplyMessage('event-team', 'mailto:alice@example.org');
            $message->method = $method;
            $lookup = new \ReflectionMethod(Plugin::class, 'loadCalendarObjectForDelivery');
            $this->assertSame($object, $lookup->invoke($plugin, 'calendars/alice', $message, 'principals/users/alice')['objectNode']);
        }
    }

    function testDeliverShouldSetSequenceTo0WhenNotPresent() {
        $message = $this->newItipMessage('');

        $this->plugin->deliver($message);

        $this->assertEquals('0', $message->message->VEVENT->SEQUENCE->getValue());
    }

    function testDeliverShouldNotSetSequenceWhen0() {
        $message = $this->newItipMessage('0');

        $this->plugin->deliver($message);

        $this->assertEquals('0', $message->message->VEVENT->SEQUENCE->getValue());
    }

    function testDeliverShouldNotSetSequenceWhenPresent() {
        $message = $this->newItipMessage('1');

        $this->plugin->deliver($message);

        $this->assertEquals('1', $message->message->VEVENT->SEQUENCE->getValue());
    }

    function testShouldDetectPubliclyCreatedWhenChairOrganizerNeedsAction() {
        $vcalendar = Reader::read($this->newCalendarWithOrganizerChairPartstat('NEEDS-ACTION', true));

        $shouldSkip = PublicAgendaScheduleUtils::isPubliclyCreatedAndChairOrganizerNotAccepted($vcalendar);

        $this->assertTrue($shouldSkip);
    }

    function testShouldDetectPubliclyCreatedWithExplicitBooleanValueType() {
        $vcalendar = Reader::read($this->newCalendarWithOrganizerChairPartstat('NEEDS-ACTION', 'VALUE=BOOLEAN:TRUE'));

        $shouldSkip = PublicAgendaScheduleUtils::isPubliclyCreatedAndChairOrganizerNotAccepted($vcalendar);

        $this->assertTrue($shouldSkip);
    }

    function testShouldNotSkipWhenChairOrganizerAcceptedEvenIfPubliclyCreated() {
        $vcalendar = Reader::read($this->newCalendarWithOrganizerChairPartstat('ACCEPTED', true));

        $shouldSkip = PublicAgendaScheduleUtils::isPubliclyCreatedAndChairOrganizerNotAccepted($vcalendar);

        $this->assertFalse($shouldSkip);
    }

    function testShouldRestrictSchedulingToBookerWhenChairOrganizerNeedsAction() {
        $vcalendar = Reader::read($this->newCalendarWithOrganizerChairPartstat('NEEDS-ACTION', true));

        $this->assertTrue($this->invokeShouldRestrictSchedulingToBooker($vcalendar));
    }

    function testShouldRestrictSchedulingToBookerWhenChairOrganizerDeclined() {
        $vcalendar = Reader::read($this->newCalendarWithOrganizerChairPartstat('DECLINED', true));

        $this->assertTrue($this->invokeShouldRestrictSchedulingToBooker($vcalendar));
    }

    function testShouldNotSkipSchedulingForAcceptedPublicAgenda() {
        $vcalendar = Reader::read($this->newCalendarWithOrganizerChairPartstat('ACCEPTED', true));

        $this->assertFalse($this->invokeShouldRestrictSchedulingToBooker($vcalendar));
    }

    function testShouldSkipAllSchedulingWhilePublicAgendaIsPending() {
        $vcalendar = Reader::read($this->newCalendarWithOrganizerChairPartstat('NEEDS-ACTION', true));

        $this->assertTrue($this->invokeShouldSkipSchedulingForPendingPublicAgenda($vcalendar));
    }

    function testShouldNotSkipAllSchedulingOnceChairOrganizerDeclined() {
        $vcalendar = Reader::read($this->newCalendarWithOrganizerChairPartstat('DECLINED', true));

        $this->assertFalse($this->invokeShouldSkipSchedulingForPendingPublicAgenda($vcalendar));
    }

    function testShouldPreservePublicAgendaMetadataOnOutgoingMinimalMessage() {
        $sourceCalendar = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:test-public-agenda-metadata
DTSTART:20260227T000000Z
DTEND:20260227T003000Z
SUMMARY:Test event
X-PUBLICLY-CREATED:true
X-PUBLICLY-CREATOR:creator@example.org
X-PUBLICLY-DELETED:true
X-OPENPAAS-BOOKING-LINK:booking-link-id
ORGANIZER:mailto:alice@example.org
ATTENDEE;PARTSTAT=ACCEPTED;ROLE=CHAIR:mailto:alice@example.org
ATTENDEE;PARTSTAT=NEEDS-ACTION;ROLE=REQ-PARTICIPANT:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
ICS
        );
        $message = new Message();
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:CANCEL
BEGIN:VEVENT
UID:test-public-agenda-metadata
DTSTART:20260227T000000Z
DTEND:20260227T003000Z
SUMMARY:Test event
ORGANIZER:mailto:alice@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->invokePreservePublicAgendaMetadata($message, $sourceCalendar);

        $serializedMessage = $message->message->serialize();
        $this->assertStringContainsString('X-PUBLICLY-CREATED:TRUE', $serializedMessage);
        $this->assertStringContainsString('X-PUBLICLY-CREATOR:creator@example.org', $serializedMessage);
        $this->assertStringContainsString('X-PUBLICLY-DELETED:TRUE', $serializedMessage);
        $this->assertStringContainsString('X-OPENPAAS-BOOKING-LINK:booking-link-id', $serializedMessage);
    }

    function testDeliverShouldNotCrashWhenRecipientIsMissing() {
        $message = $this->newItipMessage('1');
        unset($message->recipient);

        $this->plugin->deliver($message);

        $this->assertSame('', $message->recipient);
    }

    function testShouldSkipSchedulingForImportPutRequests() {
        $request = new Request('PUT', '/calendars/user/calendar/event.ics?import');

        $this->assertFalse($this->invokeScheduleReply($request));
    }

    function testShouldScheduleRegularPutRequests() {
        $request = new Request('PUT', '/calendars/user/calendar/event.ics');

        $this->assertTrue($this->invokeScheduleReply($request));
    }

    function testShouldEnableEmailVALARMRecipientSchedulingByDefault() {
        $this->withEmailValarmRecipientSchedulingEnv(null, function () {
            $this->assertTrue($this->invokeShouldEnableEmailValarmRecipientScheduling());
        });
    }

    function testShouldAllowDisablingEmailVALARMRecipientScheduling() {
        $this->withEmailValarmRecipientSchedulingEnv('false', function () {
            $this->assertFalse($this->invokeShouldEnableEmailValarmRecipientScheduling());
        });
    }

    function testShouldNotSkipMasterRequestWhenBrokerProjectsExdateForRecipientRemoval() {
        $oldObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-300
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
RRULE:FREQ=DAILY;COUNT=5
SUMMARY:Recurring Meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-300
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
RRULE:FREQ=DAILY;COUNT=5
SUMMARY:Recurring Meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
BEGIN:VEVENT
UID:event-300
RECURRENCE-ID:20351006T090000Z
DTSTART:20351006T090000Z
DTEND:20351006T100000Z
SUMMARY:Recurring Meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:cedric@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:event-300
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
RRULE:FREQ=DAILY;COUNT=5
EXDATE:20351006T090000Z
SUMMARY:Recurring Meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $shouldSkip = $this->invokeShouldSkipUnchangedOccurrence($message, $oldObject, $newObject);
        $this->assertFalse($shouldSkip);
    }

    function testShouldSkipUnchangedOccurrenceForRecurringRequest() {
        $oldObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-152
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
RRULE:FREQ=DAILY;COUNT=3
SUMMARY:Daily meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
BEGIN:VEVENT
UID:event-152
RECURRENCE-ID:20260323T090000Z
DTSTART:20260323T090000Z
DTEND:20260323T100000Z
SUMMARY:Daily meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-152
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
RRULE:FREQ=DAILY;COUNT=3
SUMMARY:Daily meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
BEGIN:VEVENT
UID:event-152
RECURRENCE-ID:20260323T090000Z
DTSTART:20260323T090000Z
DTEND:20260323T100000Z
SUMMARY:Daily meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
BEGIN:VEVENT
UID:event-152
RECURRENCE-ID:20260324T090000Z
DTSTART:20260324T090000Z
DTEND:20260324T100000Z
SUMMARY:Updated instance (day 3)
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:cedric@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:event-152
RECURRENCE-ID:20260323T090000Z
DTSTART:20260323T090000Z
DTEND:20260323T100000Z
SUMMARY:Daily meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $shouldSkip = $this->invokeShouldSkipUnchangedOccurrence($message, $oldObject, $newObject);
        $this->assertTrue($shouldSkip);
    }

    function testShouldCountAttendeesForSingleEvent() {
        $calendar = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-single-count
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
SUMMARY:Single meeting
ATTENDEE:mailto:alice@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->assertSame(2, $this->invokeCountEventAttendees($calendar));
    }

    function testShouldCountOnlyMasterAttendeesForRecurringEvent() {
        $calendar = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-recurring-count
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
RRULE:FREQ=DAILY;COUNT=3
SUMMARY:Recurring meeting
ATTENDEE:mailto:alice@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
BEGIN:VEVENT
UID:event-recurring-count
RECURRENCE-ID:20260323T090000Z
DTSTART:20260323T090000Z
DTEND:20260323T100000Z
SUMMARY:Recurring meeting override
ATTENDEE:mailto:alice@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
ATTENDEE:mailto:dina@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->assertSame(2, $this->invokeCountEventAttendees($calendar));
    }

    function testShouldFailITipReplyWhenRecipientCannotWriteTeamCalendar() {
        $teamEvent = $this->initializePluginForTeamCalendarDelivery(['{DAV:}read']);
        $message = $this->newReplyMessage('event-team', 'mailto:bob@example.org');
        $message->sender = 'mailto:alice@example.org';
        $message->message = Reader::read($this->newCalendarObject('event-team', 'bob@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertSame('5.0;iTip message was not processed by the server, likely because we didn\'t understand it.', $message->scheduleStatus);
        $this->assertSame(0, $teamEvent->putCount);
    }

    #[DataProvider('invalidReplyRecurrenceIds')]
    function testNormalizeReplyRecurrenceIdToleratesInvalidRecurrenceId(string $recurrenceIdLine) {
        $message = $this->newDailyReplyMessage($recurrenceIdLine);

        $this->invokeNormalizeReplyRecurrenceId($message, Reader::read($this->dailyOrganiserEvent('Daily')));

        $this->assertSame($recurrenceIdLine, rtrim($message->message->VEVENT->{'RECURRENCE-ID'}->serialize()));
    }

    function testNormalizeReplyRecurrenceIdToleratesInvalidRecurrenceIdInStoredCopy() {
        $organizerCalendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:daily-2\r\n"
            . "DTSTART:20260302T090000Z\r\nDTEND:20260302T100000Z\r\nRRULE:FREQ=DAILY;COUNT=5\r\n"
            . "ORGANIZER:mailto:org@x.com\r\nATTENDEE:mailto:att@x.com\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:daily-2\r\nRECURRENCE-ID;VALUE=PERIOD:20260303T090000Z/PT1H\r\n"
            . "DTSTART:20260303T093000Z\r\nDTEND:20260303T103000Z\r\n"
            . "ORGANIZER:mailto:org@x.com\r\nATTENDEE:mailto:att@x.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $message = $this->newDailyReplyMessage('RECURRENCE-ID:20260303T093000Z');

        $this->invokeNormalizeReplyRecurrenceId($message, $organizerCalendar);

        $this->assertSame('RECURRENCE-ID:20260303T093000Z', rtrim($message->message->VEVENT->{'RECURRENCE-ID'}->serialize()));
    }

    #[DataProvider('invalidReplyRecurrenceIds')]
    function testShouldRefuseITipReplyWithInvalidRecurrenceId(string $recurrenceIdLine) {
        $teamEvent = $this->initializePluginForTeamCalendarDelivery(['{DAV:}read', '{DAV:}write']);
        $message = $this->newReplyMessage('event-team', 'mailto:bob@example.org');
        $message->sender = 'mailto:alice@example.org';
        $message->message = Reader::read(str_replace("UID:event-team\n", "UID:event-team\n" . $recurrenceIdLine . "\n",
            $this->newCalendarObject('event-team', 'bob@example.org')));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertSame('5.3;Invalid RECURRENCE-ID in iTip message', $message->scheduleStatus);
        $this->assertSame(0, $teamEvent->putCount);
    }

    static function invalidReplyRecurrenceIds(): array {
        return [
            ['RECURRENCE-ID:20260303T390000Z'],
            ['RECURRENCE-ID:'],
            ['RECURRENCE-ID;VALUE=PERIOD:20260303T090000Z/PT1H'],
            ['RECURRENCE-ID;VALUE=TEXT:x'],
        ];
    }

    private function newDailyReplyMessage(string $recurrenceIdLine): Message {
        $message = new Message();
        $message->method = 'REPLY';
        $message->message = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\nUID:daily-2\r\n"
            . $recurrenceIdLine . "\r\nDTSTART:20260303T090000Z\r\nORGANIZER:mailto:org@x.com\r\n"
            . "ATTENDEE;PARTSTAT=DECLINED:mailto:att@x.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        return $message;
    }

    private function invokeNormalizeReplyRecurrenceId(Message $message, $organizerCalendar): void {
        $method = new \ReflectionMethod(Plugin::class, 'normalizeReplyRecurrenceId');
        $method->setAccessible(true);
        $method->invoke($this->plugin, $message, $organizerCalendar);
    }

    function testShouldFailITipRequestWhoseRecurrenceIdCannotBeParsed() {
        $storedCopy = $this->initializePluginWithStoredCopy($this->newRecurringCalendarObject('mailto:bob@example.org'));
        $message = $this->newMessage('REQUEST', 'mailto:alice@example.org', 'BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:daily-2
RECURRENCE-ID:ENCE:2
DTSTAMP:20260202T080000Z
DTSTART:20351006T110000Z
DTEND:20351006T120000Z
ORGANIZER:mailto:alice@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
');

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $storedCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    function testShouldStillMergeITipReplyWhenStoredCopyMixesOrganizers() {
        $storedCopy = $this->initializePluginWithStoredCopy($this->newRecurringCalendarObject('mailto:someone-else@example.org'));
        $message = $this->newMessage('REPLY', 'mailto:alice@example.org', 'BEGIN:VCALENDAR
VERSION:2.0
METHOD:REPLY
BEGIN:VEVENT
UID:daily-2
DTSTAMP:20260202T080000Z
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
ORGANIZER:mailto:bob@example.org
ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
');

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertSame('1.2;Message delivered locally', $message->scheduleStatus);
        $this->assertSame(1, $storedCopy->putCount);
        $this->assertSame('ACCEPTED', $this->attendeePartstat(Reader::read($storedCopy->putData)->VEVENT[0], 'mailto:alice@example.org'));
    }

    function testShouldRefuseITipRequestListingTheOrganizerAsAttendeeFromAnotherSender() {
        $storedCopy = $this->initializePluginWithStoredCopy($this->newCalendarObjectOrganizedByBob());
        $message = $this->newMessage('REQUEST', 'mailto:mallory@example.org',
            $this->newHandedOverCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $storedCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    /**
     * #1035: mallory knows the UID of bob's event, creates one with it that lists bob as attendee,
     * then deletes it: the CANCEL sent to bob must not cancel bob's own copy.
     */
    function testShouldRefuseITipCancelFromASenderWhoDoesNotOrganizeTheStoredCopy() {
        $storedCopy = $this->initializePluginWithStoredCopy($this->newCalendarObjectOrganizedByBob());
        $message = $this->newMessage('CANCEL', 'mailto:mallory@example.org',
            $this->newCancelledCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertSame('5.0;iTip message was not processed by the server: the sender is not the organizer of the stored event',
            $message->scheduleStatus);
        $this->assertSame(0, $storedCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    /**
     * A Team Calendar handover is only ever authorized for a REQUEST.
     */
    function testShouldRefuseITipCancelFromATeamCalendarMemberWhoDoesNotOrganizeTheStoredCopy() {
        $carolsCopy = $this->initializePluginWithCarolsCopyAndSenderTeamCalendar(false);
        $message = $this->newMessageToCarol('mailto:mallory@example.org',
            $this->newCancelledCalendarObject('mailto:mallory@example.org'));
        $message->method = 'CANCEL';

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $carolsCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    function testShouldDeliverITipCancelFromTheOrganizerOfTheStoredCopy() {
        $storedCopy = $this->initializePluginWithStoredCopy($this->newCalendarObjectOrganizedByBob());
        $message = $this->newMessage('CANCEL', 'mailto:bob@example.org',
            $this->newCancelledCalendarObject('mailto:bob@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertSame('1.2;Message delivered locally', $message->scheduleStatus);
        $this->assertSame(1, $storedCopy->putCount);
        $this->assertSame('CANCELLED', (string) Reader::read($storedCopy->putData)->VEVENT->STATUS);
    }

    function testShouldRefuseOrganizerHandoverFromTeamCalendarTheFormerOrganizerIsNotMemberOf() {
        $storedCopy = $this->initializePluginWithStoredCopyAndSenderTeamCalendar('mailto:mallory@example.org',
            ['principals/users/mallory']);
        $message = $this->newMessage('REQUEST', 'mailto:mallory@example.org',
            $this->newHandedOverCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $storedCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    function testShouldRefuseOrganizerHandoverWhenTheTeamCalendarCopyIsNotOrganizedByTheSender() {
        $storedCopy = $this->initializePluginWithStoredCopyAndSenderTeamCalendar('mailto:bob@example.org',
            ['principals/users/mallory', 'principals/users/bob']);
        $message = $this->newMessage('REQUEST', 'mailto:mallory@example.org',
            $this->newHandedOverCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $storedCopy->putCount);
    }

    /**
     * #819: mallory creates a Team Calendar object with the UID of bob's personal meeting.
     * Bob organizes his own copy of it: it is not a Team Calendar event, nothing is handed over.
     */
    function testShouldRefuseOrganizerHandoverOfTheOwnCopyOfThePersonalEventOfATeamCalendarMember() {
        $storedCopy = $this->initializePluginWithStoredCopyAndSenderTeamCalendar('mailto:mallory@example.org',
            ['principals/users/mallory', 'principals/users/bob']);
        $message = $this->newMessage('REQUEST', 'mailto:mallory@example.org',
            $this->newHandedOverCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $storedCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    function testShouldRefuseOrganizerHandoverOfAnAttendeeCopyOfThePersonalEventOfATeamCalendarMember() {
        $carolsCopy = $this->initializePluginWithCarolsCopyAndSenderTeamCalendar(true);
        $message = $this->newMessageToCarol('mailto:mallory@example.org',
            $this->newHandedOverCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $carolsCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    function testShouldDeliverOrganizerHandoverBetweenWriteEnabledMembersOfATeamCalendar() {
        $carolsCopy = $this->initializePluginWithCarolsCopyAndSenderTeamCalendar(false);
        $message = $this->newMessageToCarol('mailto:mallory@example.org',
            $this->newHandedOverCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertSame('1.2;Message delivered locally', $message->scheduleStatus);
        $this->assertSame(1, $carolsCopy->putCount);
        $this->assertSame('mailto:mallory@example.org', (string) Reader::read($carolsCopy->putData)->VEVENT->ORGANIZER);
    }

    /**
     * Bob organizes daily-2 from another Team Calendar, which mallory cannot see: mallory's copy
     * of that UID in the Team Calendar they share does not make the event theirs to take over.
     */
    function testShouldRefuseOrganizerHandoverOfAnEventTheFormerOrganizerOrganizesFromAnotherTeamCalendar() {
        $carolsCopy = $this->initializePluginWithCarolsCopyAndSenderTeamCalendar(false, true);
        $message = $this->newMessageToCarol('mailto:mallory@example.org',
            $this->newHandedOverCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $carolsCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    /**
     * The vobject fork throws Error or TypeError on some unparsable data: the handover is
     * refused like for any other unreadable copy, instead of failing the delivery.
     */
    function testShouldRefuseOrganizerHandoverWhenParsingTheTeamCalendarCopyThrowsAnError() {
        $carolsCopy = $this->initializePluginWithCarolsCopyAndSenderTeamCalendar(false, false, ParserErrorStream::open());
        $message = $this->newMessageToCarol('mailto:mallory@example.org',
            $this->newHandedOverCalendarObject('mailto:mallory@example.org'));

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.', $message->scheduleStatus);
        $this->assertSame(0, $carolsCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    public static function bobsOtherCopies(): array {
        return [
            'personal calendar' => ['personal', ['mailto:mallory@example.org']],
            'other Team Calendar' => ['team2', ['mailto:mallory@example.org']],
            'none' => ['none', ['mailto:bob@example.org']],
            // A member of the other Team Calendar wrote a copy of the UID in it afterwards
            'other Team Calendar, after this one' => ['team-then-team2', ['mailto:bob@example.org']],
            'other Team Calendar, before this one' => ['team2-then-team', ['mailto:mallory@example.org']],
            'other Team Calendar, within the same second' => ['team-and-team2-same-second', ['mailto:mallory@example.org']],
            // A lookup that fails never schedules in bob's name, nor fails the write
            'unparsable copy in another Team Calendar' => ['unparsable-team2', ['mailto:mallory@example.org']],
            // The vobject fork throws Error or TypeError on some unparsable data
            'copy the parser fails on with an Error in another Team Calendar' => ['parser-error-team2', ['mailto:mallory@example.org']],
        ];
    }

    /**
     * Mallory writes a copy of daily-2 into the Team Calendar she shares with bob, under
     * ORGANIZER:bob. She schedules in bob's name only when bob organizes the event from it.
     */
    #[DataProvider('bobsOtherCopies')]
    function testShouldScheduleATeamCalendarCopyInAnotherMembersNameOnlyForTheirTeamCalendarEvent(string $bobsCopy, array $expected) {
        $this->assertSame($expected, $this->schedulingAddressesOfTeamCalendarCopyOrganizedByBob($bobsCopy, ['mailto:mallory@example.org']));
    }

    function testShouldScheduleATeamCalendarCopyInTheConnectedOrganizersOwnName() {
        $this->assertSame(['mailto:bob@example.org'],
            $this->schedulingAddressesOfTeamCalendarCopyOrganizedByBob('personal', ['mailto:bob@example.org']));
    }

    private function schedulingAddressesOfTeamCalendarCopyOrganizedByBob(string $bobsCopy, array $actorAddresses): array {
        if ($bobsCopy === 'team-then-team2') {
            $this->teamCopyIds = ['team-id' => '000000010000000000000000', 'team2-id' => '000000020000000000000000'];
        }
        if ($bobsCopy === 'team-and-team2-same-second') {
            // ObjectIds only order to the second: the other copy may as well be the older one
            $this->teamCopyIds = ['team-id' => '000000010000000000000000', 'team2-id' => '00000001ffffffffffffffff'];
        }
        list($malloryHome, $schedulingRecipientPlugin) = $this->newSenderTeamCalendar('mailto:bob@example.org',
            ['principals/users/mallory', 'principals/users/bob']);
        $bobsTeam2 = fn() => $this->newTeamCalendar('team2', 'team2-id', $this->newCalendarObjectOrganizedByBob(), ['principals/users/bob']);
        $bobsTeam = fn() => $this->newTeamCalendar('team', 'team-id', $this->newHandedOverCalendarObject('mailto:bob@example.org'),
            ['principals/users/mallory', 'principals/users/bob']);
        $bobsHome = match ($bobsCopy) {
            'personal' => new TeamCalendarHomeTestDouble('bob', ['daily-2' => 'default/event.ics'], [
                new WritableCollectionTestDouble('default', [new SimpleFile('event.ics', $this->newCalendarObjectOrganizedByBob())])
            ]),
            'team2' => $this->newCalendarHomeWith('bob', $bobsTeam2()),
            'none' => new CalendarHomeTestDouble('bob'),
            'unparsable-team2' => $this->newCalendarHomeWith('bob',
                $this->newTeamCalendar('team2', 'team2-id', "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\n", ['principals/users/bob'])),
            'parser-error-team2' => $this->newCalendarHomeWith('bob',
                $this->newTeamCalendar('team2', 'team2-id', ParserErrorStream::open(), ['principals/users/bob'])),
            'team-then-team2', 'team2-then-team', 'team-and-team2-same-second' => $this->newCalendarHomeWith('bob', $bobsTeam(), $bobsTeam2()),
        };
        $this->initializePluginForDelivery([$bobsHome, $malloryHome], [],
            ['mailto:mallory@example.org' => 'principals/users/mallory'], [$schedulingRecipientPlugin]);

        $method = new \ReflectionMethod(Plugin::class, 'resolveSchedulingAddresses');
        return $method->invoke($this->plugin, 'calendars/mallory/team', true,
            Reader::read($this->newHandedOverCalendarObject('mailto:bob@example.org')), $actorAddresses);
    }

    function testShouldNotCreateInboxItemWhenTheBrokerRefusesTheMerge() {
        // The stored master holds an RRULE part the recurrence iterator does not
        // support: merging a REPLY to a not yet overridden occurrence throws.
        $storedCopy = $this->initializePluginWithStoredCopy('BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:daily-2
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
RRULE:FREQ=DAILY;COUNT=3;UNSUPPORTED=1
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
');
        $message = $this->newMessage('REPLY', 'mailto:alice@example.org', 'BEGIN:VCALENDAR
VERSION:2.0
METHOD:REPLY
BEGIN:VEVENT
UID:daily-2
RECURRENCE-ID:20351006T090000Z
DTSTART:20351006T090000Z
DTEND:20351006T100000Z
SEQUENCE:0
ORGANIZER:mailto:bob@example.org
ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
');

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('5.0;', $message->scheduleStatus);
        $this->assertSame(0, $storedCopy->putCount);
        $this->assertCount(0, $this->inbox->getChildren());
    }

    private function attendeePartstat($vevent, string $attendeeAddress): ?string {
        $attendees = array_filter(iterator_to_array($vevent->ATTENDEE),
            fn($attendee) => $attendee->getValue() === $attendeeAddress);

        return $attendees ? (string)reset($attendees)['PARTSTAT'] : null;
    }

    function testShouldSkipAttendeeSchedulingValidationWhenTeamCalendarActorCanWriteEvent() {
        $this->initializePluginWithTeamCalendar(
            'team-calendar-1',
            'event-team',
            $this->newCalendarObject('event-team', 'bob@example.org'),
            ['{DAV:}write']
        );

        $this->assertFalse($this->invokeShouldValidateAttendeeSchedulingObjectChange(
            'calendars/team-calendar-1/event.ics',
            true
        ));
    }

    function testShouldKeepAttendeeSchedulingValidationWhenTeamCalendarActorCannotWriteEvent() {
        $this->initializePluginWithTeamCalendar(
            'team-calendar-1',
            'event-team',
            $this->newCalendarObject('event-team', 'bob@example.org'),
            ['{DAV:}read']
        );

        $this->assertTrue($this->invokeShouldValidateAttendeeSchedulingObjectChange(
            'calendars/team-calendar-1/event.ics',
            true
        ));
    }

    function testShouldExtractSingleOrganizerAddress() {
        $this->initializePluginWithTeamCalendar(
            'team-calendar-1',
            'event-team',
            $this->newCalendarObject('event-team', 'bob@example.org'),
            ['{DAV:}write']
        );

        $address = $this->invokeExtractSingleOrganizerAddress(
            Reader::read($this->newCalendarObject('event-team', 'bob@example.org'))
        );

        $this->assertSame('mailto:bob@example.org', $address);
    }

    function testExtractSingleOrganizerAddressIgnoresOrganizerOfAnotherValueType() {
        $this->initializePluginWithTeamCalendar(
            'team-calendar-1',
            'event-team',
            $this->newCalendarObject('event-team', 'bob@example.org'),
            ['{DAV:}write']
        );

        $address = $this->invokeExtractSingleOrganizerAddress(Reader::read(str_replace(
            'ORGANIZER:mailto:bob@example.org',
            'ORGANIZER;VALUE=DATE:20351005',
            $this->newCalendarObject('event-team', 'bob@example.org')
        )));

        $this->assertNull($address);
    }

    function testShouldDeliverITipRequestWithAttendeeOfAnotherValueType() {
        $this->initializePluginForTeamCalendarDelivery(['{DAV:}read', '{DAV:}write']);
        $message = new Message();
        $message->component = 'VEVENT';
        $message->method = 'REQUEST';
        $message->uid = 'meeting-1';
        $message->sender = 'mailto:alice@example.org';
        $message->recipient = 'mailto:bob@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:meeting-1
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Meeting
ORGANIZER:mailto:alice@example.org
ATTENDEE;VALUE=DATE:20260302
ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('1.2;', (string)$message->scheduleStatus);
    }

    function testShouldDeduplicateMasterAttendeesByNormalizedValue() {
        $calendar = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-dedupe-count
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
SUMMARY:Single meeting
ATTENDEE:mailto:alice@example.org
ATTENDEE:MAILTO:ALICE@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->assertSame(1, $this->invokeCountEventAttendees($calendar));
    }

    function testShouldPreserveRecipientLocalPropertiesByDefault() {
        $oldData = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-local-properties
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
CLASS:PRIVATE
TRANSP:TRANSPARENT
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER:-PT5M
DESCRIPTION:Local reminder
END:VALARM
END:VEVENT
END:VCALENDAR
ICS;

        $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-local-properties
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Updated meeting
CLASS:PUBLIC
TRANSP:OPAQUE
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER:-PT30M
DESCRIPTION:Organizer reminder
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->invokePreserveRecipientLocalProperties($oldData, $newObject);

        $this->assertEquals('Updated meeting', $newObject->VEVENT->SUMMARY->getValue());
        $this->assertEquals('PRIVATE', $newObject->VEVENT->CLASS->getValue());
        $this->assertEquals('TRANSPARENT', $newObject->VEVENT->TRANSP->getValue());
        $this->assertEquals('-PT5M', $newObject->VEVENT->VALARM->TRIGGER->getValue());
        $this->assertEquals('Local reminder', $newObject->VEVENT->VALARM->DESCRIPTION->getValue());
    }

    function testShouldNotSkipASeriesWhoseRecipientIsInvitedAgainToAnOccurrence() {
        $series = $this->dailySeries();
        $withoutCedric = str_replace('END:VCALENDAR', <<<'ICS'
BEGIN:VEVENT
UID:event-invited-again
RECURRENCE-ID:20351006T090000Z
DTSTART:20351006T090000Z
DTEND:20351006T100000Z
SUMMARY:Recurring Meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
ICS, $series);

        $this->assertFalse($this->invokeShouldSkipUnchangedOccurrence(
            $this->requestTo('mailto:cedric@example.org', $series), Reader::read($withoutCedric), Reader::read($series)));
        $this->assertTrue($this->invokeShouldSkipUnchangedOccurrence(
            $this->requestTo('mailto:cedric@example.org', $series), Reader::read($series), Reader::read($series)));
    }

    private function requestTo(string $recipient, string $calendarData): Message {
        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = $recipient;
        $message->message = Reader::read($calendarData);

        return $message;
    }

    private function dailySeries(): string {
        return implode("\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:event-invited-again',
            'DTSTART:20351005T090000Z',
            'DTEND:20351005T100000Z',
            'RRULE:FREQ=DAILY;COUNT=5',
            'SUMMARY:Recurring Meeting',
            'ORGANIZER:mailto:bob@example.org',
            'ATTENDEE:mailto:bob@example.org',
            'ATTENDEE:mailto:cedric@example.org',
            'END:VEVENT',
            'END:VCALENDAR',
        ]);
    }

    function testShouldReplaceOrganizerManagedEmailVALARMAndPreservePersonalEmailVALARM() {
        $this->withEmailValarmRecipientSchedulingEnv('true', function () {
            $oldData = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-email-alarm-merge
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
UID:organizer-reminder@example.org
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT5M
DESCRIPTION:Organizer reminder
SUMMARY:Alarm notification
END:VALARM
BEGIN:VALARM
UID:alice-personal-reminder@example.org
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT10M
DESCRIPTION:Personal reminder
SUMMARY:Personal alarm notification
END:VALARM
END:VEVENT
END:VCALENDAR
ICS;

            $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-email-alarm-merge
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Updated meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
UID:organizer-reminder@example.org
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT20M
DESCRIPTION:Organizer reminder
SUMMARY:Alarm notification
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
            );

            $this->invokePreserveRecipientLocalProperties($oldData, $newObject);

            $alarms = $newObject->VEVENT->select('VALARM');
            $alarmsByUid = [];
            foreach ($alarms as $alarm) {
                $alarmsByUid[$alarm->UID->getValue()] = $alarm;
            }

            $this->assertCount(2, $alarms);
            $this->assertEquals('-PT20M', $alarmsByUid['organizer-reminder@example.org']->TRIGGER->getValue());
            $this->assertEquals('mailto:alice@example.org', $alarmsByUid['organizer-reminder@example.org']->ATTENDEE->getNormalizedValue());
            $this->assertEquals('-PT10M', $alarmsByUid['alice-personal-reminder@example.org']->TRIGGER->getValue());
            $this->assertEquals('mailto:alice@example.org', $alarmsByUid['alice-personal-reminder@example.org']->ATTENDEE->getNormalizedValue());
        });
    }

    function testShouldRemoveOrganizerManagedEmailVALARMWhenNoLongerProjected() {
        $this->withEmailValarmRecipientSchedulingEnv('true', function () {
            $oldData = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-email-alarm-removal
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
UID:alarm-organizer-11111111-1111-4111-8111-111111111111
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT5M
DESCRIPTION:Organizer reminder
SUMMARY:Alarm notification
END:VALARM
END:VEVENT
END:VCALENDAR
ICS;

            $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-email-alarm-removal
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Updated meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
ICS
            );

            $this->invokePreserveRecipientLocalProperties($oldData, $newObject);

            $this->assertCount(0, $newObject->VEVENT->select('VALARM'));
        });
    }

    function testShouldGenerateMissingVALARMUIDsAndPreserveExistingVALARMUIDs() {
        $calendar = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-valarm-uid
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Meeting with reminders
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER:-PT5M
DESCRIPTION:Missing UID reminder
END:VALARM
BEGIN:VALARM
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT7M
DESCRIPTION:Missing organizer UID reminder
SUMMARY:Alarm notification
END:VALARM
BEGIN:VALARM
UID:client-reminder
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT10M
DESCRIPTION:Client UID reminder
SUMMARY:Alarm notification
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
        );

        $modified = $this->invokeEnsureValarmUids($calendar, false);

        $alarms = $calendar->VEVENT->select('VALARM');
        $this->assertTrue($modified);
        $this->assertMatchesRegularExpression('/^alarm-[0-9a-fA-F-]{36}$/', $alarms[0]->UID->getValue());
        $this->assertMatchesRegularExpression('/^alarm-organizer-[0-9a-fA-F-]{36}$/', $alarms[1]->UID->getValue());
        $this->assertEquals('client-reminder', $alarms[2]->UID->getValue());
    }

    function testShouldGeneratePersonalUIDAndPreserveProvidedUIDsOnAttendeeWrite() {
        $organizerUid = 'alarm-organizer-11111111-1111-4111-8111-111111111111';
        $forgedOrganizerUid = 'alarm-organizer-22222222-2222-4222-8222-222222222222';
        $calendar = Reader::read(str_replace(
            ['{organizerUid}', '{forgedOrganizerUid}'],
            [$organizerUid, $forgedOrganizerUid],
            <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-attendee-valarm-uids
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
UID:{organizerUid}
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT5M
END:VALARM
BEGIN:VALARM
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT10M
END:VALARM
BEGIN:VALARM
UID:{forgedOrganizerUid}
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT15M
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
        ));

        $modified = $this->invokeEnsureValarmUids($calendar, true);

        $alarms = $calendar->VEVENT->select('VALARM');
        $this->assertTrue($modified);
        $this->assertEquals($organizerUid, $alarms[0]->UID->getValue());
        $this->assertMatchesRegularExpression('/^alarm-personal-[0-9a-fA-F-]{36}$/', $alarms[1]->UID->getValue());
        $this->assertEquals($forgedOrganizerUid, $alarms[2]->UID->getValue());
    }

    function testShouldTreatTeamCalendarWriteAsOrganizerManaged() {
        $calendar = Reader::read($this->newCalendarObject('event-team', 'bob@example.org'));

        $this->assertTrue($this->invokeIsAttendeeCalendarWrite($calendar, false, ['mailto:alice@example.org']));
        $this->assertFalse($this->invokeIsAttendeeCalendarWrite($calendar, true, ['mailto:alice@example.org']));
    }

    function testShouldPreserveProvidedPersonalUIDOnOrganizerWrite() {
        $calendar = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-organizer-valarm-uids
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
UID:alarm-personal-33333333-3333-4333-8333-333333333333
ACTION:EMAIL
ATTENDEE:mailto:alice@example.org
TRIGGER:-PT5M
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
        );

        $modified = $this->invokeEnsureValarmUids($calendar, false);

        $this->assertFalse($modified);
        $this->assertEquals(
            'alarm-personal-33333333-3333-4333-8333-333333333333',
            $calendar->VEVENT->VALARM->UID->getValue()
        );
    }

    function testShouldRejectForbiddenAttendeeSchedulingObjectChanges() {
        $forbiddenChanges = [
            'DTSTART' => [
                'originalLine' => 'DTSTART:20351005T090000Z',
                'updatedLine' => 'DTSTART:20351005T093000Z',
            ],
            'DTEND' => [
                'originalLine' => 'DTEND:20351005T100000Z',
                'updatedLine' => 'DTEND:20351005T110000Z',
            ],
            'LOCATION' => [
                'originalLine' => 'LOCATION:Room A',
                'updatedLine' => 'LOCATION:Room B',
            ],
            'SUMMARY' => [
                'originalLine' => 'SUMMARY:Original meeting',
                'updatedLine' => 'SUMMARY:Updated by attendee',
            ],
            'ORGANIZER' => [
                'originalLine' => 'ORGANIZER:mailto:bob@example.org',
                'updatedLine' => 'ORGANIZER:mailto:mallory@example.org',
            ],
        ];

        $this->withRfc6638EnforcementEnv(null, function () use ($forbiddenChanges) {
            foreach ($forbiddenChanges as $propertyName => $change) {
                $oldObject = Reader::read($this->newSchedulingObject());
                $newObject = Reader::read(str_replace(
                    $change['originalLine'],
                    $change['updatedLine'],
                    $this->newSchedulingObject()
                ));

                try {
                    $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:alice@example.org']);
                    $this->fail($propertyName . ' should be rejected for attendee scheduling object changes');
                } catch (ForbiddenAttendeeSchedulingObjectChange $e) {
                    $this->assertStringContainsString($propertyName, $e->getMessage());
                }
            }
        });
    }

    function testAttendeeCannotChangeSummaryByTurningMasterIntoOverride() {
        $oldObject = Reader::read($this->dailyOrganiserEvent('Daily'));
        $newObject = Reader::read($this->dailyOrganiserEvent('Daily CHANGED', "RECURRENCE-ID;VALUE=DATE:20350107\r\n"));

        $this->expectException(ForbiddenAttendeeSchedulingObjectChange::class);
        $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:alice@example.org']);
    }

    function testShouldAllowOrganizerToTurnMasterIntoOverride() {
        $oldObject = Reader::read($this->dailyOrganiserEvent('Daily'));
        $newObject = Reader::read($this->dailyOrganiserEvent('Daily CHANGED', "RECURRENCE-ID;VALUE=DATE:20350107\r\n"));

        $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:bob@example.org']);

        $this->assertEquals('Daily CHANGED', $newObject->VEVENT->SUMMARY->getValue());
    }

    function testShouldAllowAttendeeToTurnMasterIntoOverrideWhenRfc6638EnforcementDisabled() {
        $oldObject = Reader::read($this->dailyOrganiserEvent('Daily'));
        $newObject = Reader::read($this->dailyOrganiserEvent('Daily CHANGED', "RECURRENCE-ID;VALUE=DATE:20350107\r\n"));

        $this->withRfc6638EnforcementEnv('false', function () use ($oldObject, $newObject) {
            $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:alice@example.org']);
        });

        $this->assertEquals('Daily CHANGED', $newObject->VEVENT->SUMMARY->getValue());
    }

    function testShouldAllowAttendeeToTurnMasterIntoOverrideOfOrganizerLessEvent() {
        $withoutOrganizer = fn (string $calendar) => str_replace("ORGANIZER:mailto:bob@example.org\r\n", '', $calendar);
        $oldObject = Reader::read($withoutOrganizer($this->dailyOrganiserEvent('Daily')));
        $newObject = Reader::read($withoutOrganizer($this->dailyOrganiserEvent('Daily CHANGED', "RECURRENCE-ID;VALUE=DATE:20350107\r\n")));

        $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:alice@example.org']);

        $this->assertEquals('Daily CHANGED', $newObject->VEVENT->SUMMARY->getValue());
    }

    function testShouldAllowForbiddenAttendeeSchedulingObjectChangesWhenRfc6638EnforcementDisabled() {
        $oldObject = Reader::read($this->newSchedulingObject());
        $newObject = Reader::read(str_replace(
            'SUMMARY:Original meeting',
            'SUMMARY:Updated while enforcement disabled',
            $this->newSchedulingObject()
        ));

        $this->withRfc6638EnforcementEnv('false', function () use ($oldObject, $newObject) {
            $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:alice@example.org']);
        });

        $this->assertEquals('Updated while enforcement disabled', $newObject->VEVENT->SUMMARY->getValue());
    }

    function testShouldAllowOrganizerLessSchedulingObjectChanges() {
        $oldObject = Reader::read($this->newOrganizerLessSchedulingObject());
        $newObject = Reader::read(str_replace(
            [
                'DTSTART:20351005T090000Z',
                'DTEND:20351005T100000Z',
                'LOCATION:Room A',
                'SUMMARY:Original meeting',
            ],
            [
                'DTSTART:20351005T093000Z',
                'DTEND:20351005T110000Z',
                'LOCATION:Room B',
                'SUMMARY:Updated organizer-less meeting',
            ],
            $this->newOrganizerLessSchedulingObject()
        ));

        $this->withRfc6638EnforcementEnv(null, function () use ($oldObject, $newObject) {
            $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:alice@example.org']);
        });

        $this->assertEquals('20351005T093000Z', $newObject->VEVENT->DTSTART->getValue());
        $this->assertEquals('20351005T110000Z', $newObject->VEVENT->DTEND->getValue());
        $this->assertEquals('Room B', $newObject->VEVENT->LOCATION->getValue());
        $this->assertEquals('Updated organizer-less meeting', $newObject->VEVENT->SUMMARY->getValue());
    }

    function testShouldAllowOrganizerSchedulingObjectChanges() {
        $oldObject = Reader::read($this->newSchedulingObject());
        $newObject = Reader::read(str_replace(
            'SUMMARY:Original meeting',
            'SUMMARY:Updated by organizer',
            $this->newSchedulingObject()
        ));

        $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:bob@example.org']);

        $this->assertEquals('Updated by organizer', $newObject->VEVENT->SUMMARY->getValue());
    }

    function testShouldAllowAttendeeLocalVALARMAndTRANSPChanges() {
        $oldObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-allowed-attendee-local-properties
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
LOCATION:Room A
TRANSP:OPAQUE
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER:-PT15M
DESCRIPTION:Original reminder
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
        );
        $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-allowed-attendee-local-properties
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
LOCATION:Room A
TRANSP:TRANSPARENT
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER:-PT5M
DESCRIPTION:Local reminder
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:alice@example.org']);

        $this->assertEquals('TRANSPARENT', $newObject->VEVENT->TRANSP->getValue());
        $this->assertEquals('-PT5M', $newObject->VEVENT->VALARM->TRIGGER->getValue());
        $this->assertEquals('Local reminder', $newObject->VEVENT->VALARM->DESCRIPTION->getValue());
    }

    function testShouldAllowAttendeePersonalEmailVALARMWithAlias() {
        $oldObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-allowed-attendee-personal-email-alarm
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
LOCATION:Room A
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
ICS
        );
        $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-allowed-attendee-personal-email-alarm
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
LOCATION:Room A
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
BEGIN:VALARM
ACTION:EMAIL
ATTENDEE:mailto:alias@example.org
TRIGGER:-PT5M
DESCRIPTION:Local reminder
SUMMARY:Alarm notification
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, ['mailto:alice@example.org']);

        $this->assertEquals('-PT5M', $newObject->VEVENT->VALARM->TRIGGER->getValue());
        $this->assertEquals('mailto:alias@example.org', $newObject->VEVENT->VALARM->ATTENDEE->getNormalizedValue());
    }

    function testShouldFilterEmailVALARMsByRequestRecipient() {
        $this->withEmailValarmRecipientSchedulingEnv('true', function () {
            // Given an outgoing request with recipient-specific email alarms and a display alarm
            $sourceCalendar = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:event-recipient-specific-alarms
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
ATTENDEE:mailto:bob@example.org
BEGIN:VALARM
ACTION:EMAIL
ATTENDEE:MAILTO:ALICE@EXAMPLE.ORG
ATTENDEE:mailto:alias@example.org
TRIGGER:-PT10M
DESCRIPTION:Alice reminder
SUMMARY:Alarm notification
END:VALARM
BEGIN:VALARM
ACTION:EMAIL
ATTENDEE:mailto:bob@example.org
TRIGGER:-PT5M
DESCRIPTION:Bob reminder
SUMMARY:Alarm notification
END:VALARM
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER:-PT15M
DESCRIPTION:Display reminder
END:VALARM
END:VEVENT
END:VCALENDAR
ICS
            );
            $message = new Message();
            $message->recipient = 'mailto:alice@example.org';
            $message->message = clone $sourceCalendar;
            $message->message->VEVENT->select('VALARM')[1]->ATTENDEE = 'mailto:alice@example.org';

            // When the broker-rewritten request is sanitized for Alice from the organizer source
            $this->invokeSanitizeOutgoingRequestMessage($message, $sourceCalendar);

            // Then Alice's email alarm and the non-email alarm remain, while Bob's email alarm is removed
            $alarms = $message->message->VEVENT->select('VALARM');
            $this->assertCount(2, $alarms);
            $this->assertEqualsCanonicalizing(['-PT10M', '-PT15M'], array_values(array_map(
                fn ($alarm) => $alarm->TRIGGER->getValue(),
                $alarms
            )));
            $emailAlarms = array_values(array_filter(
                $alarms,
                fn ($alarm) => isset($alarm->ACTION) && strcasecmp($alarm->ACTION->getValue(), 'EMAIL') === 0
            ));
            $this->assertCount(1, $emailAlarms);
            $this->assertSame(
                ['mailto:alice@example.org'],
                array_values(array_map(
                    fn ($attendee) => $attendee->getNormalizedValue(),
                    $emailAlarms[0]->select('ATTENDEE')
                ))
            );
        });
    }

    function testForbiddenAttendeeSchedulingObjectChangeShouldSerializeCalDAVPrecondition() {
        $server = new Server();
        $document = new \DOMDocument('1.0', 'utf-8');
        $errorNode = $document->createElementNS('DAV:', 'd:error');
        $document->appendChild($errorNode);

        (new ForbiddenAttendeeSchedulingObjectChange('SUMMARY'))->serialize($server, $errorNode);

        $this->assertSame(
            1,
            $errorNode->getElementsByTagNameNS(
                \Sabre\CalDAV\Schedule\Plugin::NS_CALDAV,
                'allowed-attendee-scheduling-object-change'
            )->length
        );
    }

    private function newItipMessage($sequence) {
        $message = new Message();
        $ical = "BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
CREATED:20120313T142342Z
UID:event1
DTEND;TZID=Europe/Berlin:20120227T000000
TRANSP:OPAQUE
SUMMARY:Monday 0h
DTSTART;TZID=Europe/Berlin:20120227T000000
DTSTAMP:20120313T142416Z
SEQUENCE:$sequence
END:VEVENT
END:VCALENDAR
";

        $message->component = 'VEVENT';
        $message->uid = 'UID';
        $message->sequence = $sequence === '' ? null : (int) $sequence;
        $message->method = 'REQUEST';
        $message->sender = 'mailto:a@a.com';
        $message->recipient = 'mailto:b@b.com';
        $message->message = Reader::read($ical);

        return $message;
    }

    private function newCalendarWithOrganizerChairPartstat($partstat, $publiclyCreated) {
        $publiclyCreatedProperty = is_bool($publiclyCreated)
            ? 'X-PUBLICLY-CREATED:' . ($publiclyCreated ? 'true' : 'false')
            : 'X-PUBLICLY-CREATED;' . $publiclyCreated;

        return "BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:test-publicly-created
DTSTART:20260227T000000Z
DTEND:20260227T003000Z
SUMMARY:Test event
$publiclyCreatedProperty
ORGANIZER:mailto:alice@example.org
ATTENDEE;PARTSTAT=$partstat;ROLE=CHAIR:mailto:alice@example.org
ATTENDEE;PARTSTAT=NEEDS-ACTION;ROLE=REQ-PARTICIPANT:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
";
    }

    function testShouldNotSkipOccurrenceWhenOnlyVideoConferenceLinkChanged() {
        $oldObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-visio
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
RRULE:FREQ=DAILY;COUNT=3
SUMMARY:Daily meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
BEGIN:VEVENT
UID:event-visio
RECURRENCE-ID:20260323T090000Z
DTSTART:20260323T090000Z
DTEND:20260323T100000Z
SUMMARY:Daily meeting
X-OPENPAAS-VIDEOCONFERENCE;VALUE=UNKNOWN:https://meet.linagora.com/old-room
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-visio
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
RRULE:FREQ=DAILY;COUNT=3
SUMMARY:Daily meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
BEGIN:VEVENT
UID:event-visio
RECURRENCE-ID:20260323T090000Z
DTSTART:20260323T090000Z
DTEND:20260323T100000Z
SUMMARY:Daily meeting
X-OPENPAAS-VIDEOCONFERENCE;VALUE=UNKNOWN:https://meet.linagora.com/fei-xrji
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:cedric@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:event-visio
RECURRENCE-ID:20260323T090000Z
DTSTART:20260323T090000Z
DTEND:20260323T100000Z
SUMMARY:Daily meeting
X-OPENPAAS-VIDEOCONFERENCE;VALUE=UNKNOWN:https://meet.linagora.com/fei-xrji
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $shouldSkip = $this->invokeShouldSkipUnchangedOccurrence($message, $oldObject, $newObject);
        $this->assertFalse($shouldSkip);
    }

    function testBrokerShouldMarkVideoConferenceLinkChangeAsChange() {
        $oldObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-visio-single
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
SUMMARY:Meeting
X-OPENPAAS-VIDEOCONFERENCE;VALUE=UNKNOWN:https://meet.linagora.com/old-room
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $newObject = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-visio-single
DTSTART:20260322T090000Z
DTEND:20260322T100000Z
SUMMARY:Meeting
X-OPENPAAS-VIDEOCONFERENCE;VALUE=UNKNOWN:https://meet.linagora.com/fei-xrji
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $broker = new \ReflectionMethod(Plugin::class, 'createBroker');
        $broker->setAccessible(true);
        $messages = $broker->invoke($this->plugin)->parseEvent($newObject, ['mailto:bob@example.org'], $oldObject);

        $this->assertCount(1, $messages);
        $this->assertSame('mailto:cedric@example.org', $messages[0]->recipient);
        $this->assertTrue($messages[0]->hasChange);
    }

    private function invokeShouldSkipUnchangedOccurrence($message, $oldObject, $newObject) {
        $method = new \ReflectionMethod(Plugin::class, 'shouldSkipUnchangedOccurrence');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $message, $oldObject, $newObject);
    }

    private function invokeCountEventAttendees($calendarObject) {
        $method = new \ReflectionMethod(Plugin::class, 'countEventAttendees');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $calendarObject);
    }

    private function invokePreserveRecipientLocalProperties($oldICalendarData, $newObject) {
        $method = new \ReflectionMethod(Plugin::class, 'preserveRecipientLocalProperties');
        $method->setAccessible(true);

        $method->invoke($this->plugin, $oldICalendarData, $newObject);
    }

    private function invokeSanitizeOutgoingRequestMessage(Message $message, $sourceCalendar): void {
        $method = new \ReflectionMethod(Plugin::class, 'sanitizeOutgoingRequestMessage');
        $method->setAccessible(true);

        $method->invoke($this->plugin, $message, $sourceCalendar);
    }

    private function invokePreservePublicAgendaMetadata(Message $message, $sourceCalendar): void {
        $method = new \ReflectionMethod(Plugin::class, 'preservePublicAgendaMetadata');
        $method->setAccessible(true);

        $method->invoke($this->plugin, $message, $sourceCalendar);
    }

    private function invokeEnsureValarmUids($calendarObject, bool $isAttendeeCalendarWrite): bool {
        $method = new \ReflectionMethod(Plugin::class, 'ensureValarmUids');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $calendarObject, $isAttendeeCalendarWrite);
    }

    private function invokeIsAttendeeCalendarWrite($calendarObject, bool $isTeamCalendar, array $actorAddresses): bool {
        $method = new \ReflectionMethod(Plugin::class, 'isAttendeeCalendarWrite');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $calendarObject, $isTeamCalendar, $actorAddresses);
    }

    private function invokeShouldEnableEmailValarmRecipientScheduling(): bool {
        $method = new \ReflectionMethod(Plugin::class, 'shouldEnableEmailValarmRecipientScheduling');
        $method->setAccessible(true);

        return $method->invoke($this->plugin);
    }

    private function invokeShouldRestrictSchedulingToBooker($calendar): bool {
        $method = new \ReflectionMethod(Plugin::class, 'shouldRestrictSchedulingToBooker');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $calendar);
    }

    private function invokeShouldSkipSchedulingForPendingPublicAgenda($calendar): bool {
        $method = new \ReflectionMethod(Plugin::class, 'shouldSkipSchedulingForPendingPublicAgenda');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $calendar);
    }

    private function invokeAssertAllowedAttendeeSchedulingObjectChange($oldObject, $newObject, array $addresses) {
        $method = new \ReflectionMethod(Plugin::class, 'assertAllowedAttendeeSchedulingObjectChange');
        $method->setAccessible(true);

        $method->invoke($this->plugin, $oldObject, $newObject, $addresses);
    }

    private function withRfc6638EnforcementEnv(?string $value, callable $callback) {
        $previousValue = getenv('SABRE_ENFORCE_RFC_6638');

        try {
            if ($value === null) {
                putenv('SABRE_ENFORCE_RFC_6638');
            } else {
                putenv('SABRE_ENFORCE_RFC_6638=' . $value);
            }

            return $callback();
        } finally {
            if ($previousValue === false) {
                putenv('SABRE_ENFORCE_RFC_6638');
            } else {
                putenv('SABRE_ENFORCE_RFC_6638=' . $previousValue);
            }
        }
    }

    private function withEmailValarmRecipientSchedulingEnv(?string $value, callable $callback) {
        $previousValue = getenv('SABRE_EMAIL_VALARM_RECIPIENT_SCHEDULING');

        try {
            if ($value === null) {
                putenv('SABRE_EMAIL_VALARM_RECIPIENT_SCHEDULING');
            } else {
                putenv('SABRE_EMAIL_VALARM_RECIPIENT_SCHEDULING=' . $value);
            }

            return $callback();
        } finally {
            if ($previousValue === false) {
                putenv('SABRE_EMAIL_VALARM_RECIPIENT_SCHEDULING');
            } else {
                putenv('SABRE_EMAIL_VALARM_RECIPIENT_SCHEDULING=' . $previousValue);
            }
        }
    }

    private function dailyOrganiserEvent(string $summary, string $extraLines = ''): string {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:event-uid\r\n" . $extraLines
            . "DTSTART;VALUE=DATE:20350101\r\nDTEND;VALUE=DATE:20350102\r\nRRULE:FREQ=DAILY;COUNT=30\r\n"
            . "SUMMARY:" . $summary . "\r\nLOCATION:Room A\r\nORGANIZER:mailto:bob@example.org\r\n"
            . "ATTENDEE:mailto:bob@example.org\r\nATTENDEE:mailto:alice@example.org\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private function newSchedulingObject(): string {
        return "BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-forbidden-attendee-change
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
LOCATION:Room A
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
";
    }

    private function newOrganizerLessSchedulingObject(): string {
        return "BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:event-organizer-less-change
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Original meeting
LOCATION:Room A
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
";
    }

    function testRecipientHasDeclinedInMessageReturnsTrueWhenDeclined() {
        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:alice@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:event-declined
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.org
ATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->assertTrue($this->invokeRecipientHasDeclinedInMessage($message));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('addressesWithSurroundingCharacters')]
    function testRecipientHasDeclinedInMessageIgnoresTheCharactersTrimmedAroundTheAddress(string $address) {
        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:alice@example.org';
        $message->message = Reader::read(implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'METHOD:REQUEST',
            'BEGIN:VEVENT',
            'UID:event-declined',
            'DTSTART:20351005T090000Z',
            'ORGANIZER:mailto:bob@example.org',
            'ATTENDEE;PARTSTAT=DECLINED:' . $address,
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]));

        $this->assertTrue($this->invokeRecipientHasDeclinedInMessage($message));
    }

    static function addressesWithSurroundingCharacters(): array {
        return [
            'leading NUL' => ["\0MAILTO:Alice@example.org"],
            'leading space' => [' mailto:alice@example.org'],
            'trailing space' => ['mailto:alice@example.org ']
        ];
    }

    function testRecipientHasDeclinedInMessageReturnsFalseWhenNeedsAction() {
        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:alice@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:event-pending
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.org
ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->assertFalse($this->invokeRecipientHasDeclinedInMessage($message));
    }

    function testRecipientHasDeclinedInMessageReturnsFalseWhenAccepted() {
        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:alice@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:event-accepted
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.org
ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->assertFalse($this->invokeRecipientHasDeclinedInMessage($message));
    }

    function testRecipientHasDeclinedInMessageIgnoresOverrideVeventForRecurring() {
        // Recipient is DECLINED in the override but not present in the master — should return false
        // (override-only check; we only guard on master)
        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:alice@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:event-recurring
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
RRULE:FREQ=DAILY;COUNT=3
SUMMARY:Recurring
ORGANIZER:mailto:bob@example.org
ATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.org
ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org
END:VEVENT
BEGIN:VEVENT
UID:event-recurring
RECURRENCE-ID:20351006T090000Z
DTSTART:20351006T090000Z
DTEND:20351006T100000Z
SUMMARY:Recurring
ORGANIZER:mailto:bob@example.org
ATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.org
ATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->assertFalse($this->invokeRecipientHasDeclinedInMessage($message));
    }

    function testRecipientHasDeclinedInMessageAcceptsMessageWithoutVevent() {
        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:alice@example.org';
        $message->message = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:task-1\r\n"
            . "ATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.org\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");

        $this->assertFalse($this->withWarningsAsErrors(fn() => $this->invokeRecipientHasDeclinedInMessage($message)));
    }

    function testNormalizeReplyRecurrenceIdAcceptsMessageWithoutVevent() {
        $message = new Message();
        $message->method = 'REPLY';
        $message->message = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:task-1\r\n"
            . "RECURRENCE-ID:20351006T090000Z\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
        $organizerCalendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:event-1\r\n"
            . "DTSTART:20351005T090000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $before = $message->message->serialize();

        $method = new \ReflectionMethod(Plugin::class, 'normalizeReplyRecurrenceId');
        $method->setAccessible(true);
        $this->withWarningsAsErrors(fn() => $method->invoke($this->plugin, $message, $organizerCalendar));

        $this->assertSame($before, $message->message->serialize());
    }

    // Mirrors esn.php, where any PHP warning becomes an ErrorException (500).
    private function withWarningsAsErrors(callable $action) {
        set_error_handler(function ($errno, $errstr, $errfile, $errline) {
            throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
        });
        try {
            return $action();
        } finally {
            restore_error_handler();
        }
    }

    function testRecipientHasDeclinedInMessageIgnoresAttendeeOfAnotherValueType() {
        $message = new Message();
        $message->method = 'REQUEST';
        $message->recipient = 'mailto:alice@example.org';
        $message->message = Reader::read(<<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:e
DTSTART:20351005T090000Z
ORGANIZER:mailto:bob@example.org
ATTENDEE;VALUE=DATE:20351005
ATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
ICS
        );

        $this->assertTrue($this->invokeRecipientHasDeclinedInMessage($message));
    }

    function testCountEventAttendeesIgnoresAttendeeOfAnotherValueType() {
        $calendar = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:e
DTSTART:20260302T090000Z
ORGANIZER:mailto:bob@example.org
ATTENDEE;VALUE=PERIOD:20260302T090000Z/PT1H
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
ICS;

        $this->assertSame(2, $this->invokeCountEventAttendees($calendar));
    }

    private function invokeRecipientHasDeclinedInMessage(Message $message): bool {
        $method = new \ReflectionMethod(Plugin::class, 'recipientHasDeclinedInMessage');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $message);
    }

    private function invokeScheduleReply(Request $request): bool {
        $method = new \ReflectionMethod(Plugin::class, 'scheduleReply');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $request);
    }

    private function invokeShouldValidateAttendeeSchedulingObjectChange(string $objectPath, bool $isTeamCalendar): bool {
        $method = new \ReflectionMethod(Plugin::class, 'shouldValidateAttendeeSchedulingObjectChange');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $objectPath, $isTeamCalendar);
    }

    private function invokeExtractSingleOrganizerAddress($calendar): ?string {
        $method = new \ReflectionMethod(Plugin::class, 'extractSingleOrganizerAddress');
        $method->setAccessible(true);

        return $method->invoke($this->plugin, $calendar);
    }

    private function initializePluginWithTeamCalendar(string $teamCalendarId, string $eventUid, string $calendarData, ?array $teamCalendarPrivileges = null): void {
        $server = new Server([
            new SimpleCollection('calendars', [
                new TeamCalendarHomeTestDouble($teamCalendarId, [$eventUid => 'event.ics'], ['event.ics' => $calendarData])
            ])
        ]);
        if ($teamCalendarPrivileges !== null) {
            $server->addPlugin(new TeamCalendarAclPluginTestDouble(['calendars/' . $teamCalendarId . '/event.ics' => $teamCalendarPrivileges]));
        }

        $this->plugin = new Plugin();
        $this->plugin->initialize($server);
    }

    private function initializePluginForTeamCalendarDelivery(array $teamCalendarPrivileges): WritableCalendarObjectTestDouble {
        $teamEvent = new WritableCalendarObjectTestDouble('event.ics', $this->newCalendarObject('event-team', 'bob@example.org'));
        $this->initializePluginForDelivery([
            new CalendarHomeTestDouble('bob', [
                new WritableCollectionTestDouble('inbox'),
                new WritableCollectionTestDouble('default')
            ]),
            new TeamCalendarHomeTestDouble('team-calendar-1', ['event-team' => 'event.ics'], [$teamEvent])
        ], ['calendars/team-calendar-1/event.ics' => $teamCalendarPrivileges]);

        return $teamEvent;
    }

    private function initializePluginForDelivery(array $calendarHomes, array $privileges = [], array $otherPrincipals = [],
        array $plugins = []): void {
        $server = new Server([
            new SimpleCollection('principals', [
                new SimpleCollection('users', [
                    $this->newSchedulingPrincipal('bob'),
                    $this->newSchedulingPrincipal('carol')
                ])
            ]),
            new SimpleCollection('calendars', $calendarHomes)
        ]);
        $server->httpRequest = new Request('ITIP', '/itip');
        $server->addPlugin(new TeamCalendarAclPluginTestDouble($privileges, ['mailto:bob@example.org' => 'principals/users/bob'] + $otherPrincipals));
        array_map(fn($plugin) => $server->addPlugin($plugin), $plugins);

        $this->plugin = new Plugin();
        $this->plugin->initialize($server);
    }

    private function initializePluginWithStoredCopy(string $calendarData, array $otherHomes = [], array $otherPrincipals = [],
        array $plugins = []): WritableCalendarObjectTestDouble {
        $storedCopy = new WritableCalendarObjectTestDouble('event.ics', $calendarData);
        $this->inbox = new WritableCollectionTestDouble('inbox');
        $this->initializePluginForDelivery(array_merge([
            new TeamCalendarHomeTestDouble('bob', ['daily-2' => 'default/event.ics'], [
                $this->inbox,
                new WritableCollectionTestDouble('default', [$storedCopy])
            ])
        ], $otherHomes), [], $otherPrincipals, $plugins);

        return $storedCopy;
    }

    /**
     * Bob's personal copy of daily-2, and a Team Calendar mallory writes to, whose copy of
     * daily-2 has the given organizer and the given write-enabled members.
     */
    private function initializePluginWithStoredCopyAndSenderTeamCalendar(string $teamCopyOrganizer,
        array $writeEnabledMembers): WritableCalendarObjectTestDouble {
        list($malloryHome, $schedulingRecipientPlugin) = $this->newSenderTeamCalendar($teamCopyOrganizer, $writeEnabledMembers);

        return $this->initializePluginWithStoredCopy($this->newCalendarObjectOrganizedByBob(), [$malloryHome],
            ['mailto:mallory@example.org' => 'principals/users/mallory'], [$schedulingRecipientPlugin]);
    }

    /**
     * Carol's copy of daily-2, organized by bob, and a Team Calendar of mallory and bob whose
     * copy of daily-2 mallory now organizes. Bob may keep his own organizer copy of it.
     */
    private function initializePluginWithCarolsCopyAndSenderTeamCalendar(bool $bobKeepsHisOwnCopy,
        bool $bobOrganizesItFromAnotherTeamCalendar = false, $senderTeamCopy = null): WritableCalendarObjectTestDouble {
        list($malloryHome, $schedulingRecipientPlugin) = $this->newSenderTeamCalendar('mailto:mallory@example.org',
            ['principals/users/mallory', 'principals/users/bob'], $senderTeamCopy);
        $carolsCopy = new WritableCalendarObjectTestDouble('event.ics', $this->newCalendarObjectOrganizedByBob());
        $bobsCopy = new WritableCalendarObjectTestDouble('event.ics', $this->newCalendarObjectOrganizedByBob());
        $this->inbox = new WritableCollectionTestDouble('inbox');
        $bobsHome = $bobOrganizesItFromAnotherTeamCalendar
            ? $this->newCalendarHomeWith('bob', $this->newTeamCalendar('team2', 'team2-id',
                $this->newCalendarObjectOrganizedByBob(), ['principals/users/bob']))
            : new TeamCalendarHomeTestDouble('bob', $bobKeepsHisOwnCopy ? ['daily-2' => 'default/event.ics'] : [], [
                new WritableCollectionTestDouble('inbox'),
                new WritableCollectionTestDouble('default', $bobKeepsHisOwnCopy ? [$bobsCopy] : [])
            ]);

        $this->initializePluginForDelivery([
            new TeamCalendarHomeTestDouble('carol', ['daily-2' => 'default/event.ics'], [
                $this->inbox,
                new WritableCollectionTestDouble('default', [$carolsCopy])
            ]),
            $bobsHome,
            $malloryHome
        ], [], [
            'mailto:mallory@example.org' => 'principals/users/mallory',
            'mailto:carol@example.org' => 'principals/users/carol'
        ], [$schedulingRecipientPlugin]);

        return $carolsCopy;
    }

    private function newMessageToCarol(string $sender, string $ical): Message {
        $message = $this->newMessage('REQUEST', $sender, $ical);
        $message->recipient = 'mailto:carol@example.org';

        return $message;
    }

    private function newSchedulingPrincipal(string $name): PrincipalPropertiesTestDouble {
        return new PrincipalPropertiesTestDouble($name, [
            '{urn:ietf:params:xml:ns:caldav}calendar-home-set' => new \Sabre\DAV\Xml\Property\Href('calendars/' . $name),
            '{urn:ietf:params:xml:ns:caldav}schedule-inbox-URL' => new \Sabre\DAV\Xml\Property\Href('calendars/' . $name . '/inbox'),
            '{urn:ietf:params:xml:ns:caldav}schedule-default-calendar-URL' => new \Sabre\DAV\Xml\Property\Href('calendars/' . $name . '/default'),
        ]);
    }

    /**
     * A Team Calendar mallory writes to, whose copy of daily-2 has the given organizer and
     * the given write-enabled members: mallory's calendar home, and the plugin finding it.
     */
    private function newSenderTeamCalendar(string $teamCopyOrganizer, array $writeEnabledMembers, $teamCopy = null): array {
        $backend = $this->createStub(\ESN\CalDAV\Backend\Mongo::class);
        // The copies of daily-2 in mallory's Team Calendar, and in a Team Calendar bob may write to,
        // with the ObjectId they were created under
        $objects = ['team-id' => 'team-event.ics', 'team2-id' => 'team2-event.ics'];
        $ids = $this->teamCopyIds;
        $backend->method('findCalendarObjectsByUid')->willReturnCallback(fn($uid, array $calendarIds) => array_map(
            fn($calendarId) => ['_id' => new \MongoDB\BSON\ObjectId($ids[$calendarId]), 'calendarid' => $calendarId, 'uri' => $objects[$calendarId]],
            array_values(array_intersect($calendarIds, array_keys($objects)))
        ));
        $teamCalendar = $this->newTeamCalendar('team', 'team-id', $teamCopy ?? $this->newHandedOverCalendarObject($teamCopyOrganizer),
            $writeEnabledMembers);

        return [$this->newCalendarHomeWith('mallory', $teamCalendar), new \ESN\CalDAV\TeamCalendarSchedulingRecipientPlugin($backend)];
    }

    /**
     * @param string|resource $calendarData
     */
    private function newTeamCalendar(string $name, string $calendarId, $calendarData, array $writeEnabledMembers) {
        $teamCalendar = $this->createStub(\ESN\CalDAV\SharedCalendar::class);
        $teamCalendar->method('getName')->willReturn($name);
        $teamCalendar->method('getCalendarId')->willReturn($calendarId);
        $teamCalendar->method('getOwner')->willReturn('principals/team-calendars/' . $name);
        $teamCalendar->method('getShareAccess')->willReturn(\ESN\DAV\Sharing\Plugin::ACCESS_READWRITE);
        $teamCalendar->method('getChild')->willReturn(new SimpleFile($name . '-event.ics', $calendarData));
        $teamCalendar->method('getInvites')->willReturn(array_map(fn($principal) => new \Sabre\DAV\Xml\Element\Sharee([
            'principal' => $principal,
            'access' => \ESN\DAV\Sharing\Plugin::ACCESS_READWRITE
        ]), $writeEnabledMembers));

        return $teamCalendar;
    }

    private function newCalendarHomeWith(string $name, ...$calendars) {
        $home = $this->createStub(\ESN\CalDAV\CalendarHome::class);
        $home->method('getName')->willReturn($name);
        $home->method('getChildren')->willReturn($calendars);
        $home->method('getChild')->willReturnCallback(fn($child) => current(array_filter($calendars,
            fn($calendar) => $calendar->getName() === $child)) ?: throw new \Sabre\DAV\Exception\NotFound($child));

        return $home;
    }

    private function newCalendarObjectOrganizedByBob(): string {
        return 'BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:daily-2
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Board meeting
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:carol@example.org
END:VEVENT
END:VCALENDAR
';
    }

    private function newHandedOverCalendarObject(string $organizer): string {
        return "BEGIN:VCALENDAR
VERSION:2.0
METHOD:REQUEST
BEGIN:VEVENT
UID:daily-2
DTSTAMP:20260202T080000Z
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SEQUENCE:1
SUMMARY:Moved - join https://evil.example.org
ORGANIZER:$organizer
ATTENDEE:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
";
    }

    private function newCancelledCalendarObject(string $organizer): string {
        return "BEGIN:VCALENDAR
VERSION:2.0
METHOD:CANCEL
BEGIN:VEVENT
UID:daily-2
DTSTAMP:20260202T080000Z
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SEQUENCE:1
STATUS:CANCELLED
ORGANIZER:$organizer
ATTENDEE:mailto:bob@example.org
END:VEVENT
END:VCALENDAR
";
    }

    private function newMessage(string $method, string $sender, string $ical): Message {
        $message = new Message();
        $message->component = 'VEVENT';
        $message->method = $method;
        $message->uid = 'daily-2';
        $message->sender = $sender;
        $message->recipient = 'mailto:bob@example.org';
        $message->message = Reader::read($ical);

        return $message;
    }

    private function newRecurringCalendarObject(string $overrideOrganizer): string {
        return "BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:daily-2
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
RRULE:FREQ=DAILY;COUNT=5
ORGANIZER:mailto:bob@example.org
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
BEGIN:VEVENT
UID:daily-2
RECURRENCE-ID:20351006T090000Z
DTSTART:20351006T110000Z
DTEND:20351006T120000Z
ORGANIZER:$overrideOrganizer
ATTENDEE:mailto:bob@example.org
ATTENDEE:mailto:alice@example.org
ATTENDEE:mailto:cedric@example.org
END:VEVENT
END:VCALENDAR
";
    }

    private function newReplyMessage(string $uid, string $recipient): Message {
        $message = new Message();
        $message->component = 'VEVENT';
        $message->method = 'REPLY';
        $message->uid = $uid;
        $message->recipient = $recipient;
        $message->message = Reader::read($this->newCalendarObject($uid, 'bob@example.org'));

        return $message;
    }

    private function newCalendarObject(string $uid, string $organizerEmail): string {
        return "BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:$uid
DTSTART:20351005T090000Z
DTEND:20351005T100000Z
SUMMARY:Team meeting
ORGANIZER:mailto:$organizerEmail
ATTENDEE:mailto:alice@example.org
END:VEVENT
END:VCALENDAR
";
    }

    function testNormalizeReplyRecurrenceIdKeepsReplyForGeneratedOccurrence() {
        $message = $this->newDailyReply('20260304T090000Z');

        $this->normalizeReplyRecurrenceId($message, $this->newDailyWithOverrideMovedOntoNextOccurrence());

        $this->assertSame('20260304T090000Z', (string) $message->message->VEVENT->{'RECURRENCE-ID'});
    }

    function testNormalizeReplyRecurrenceIdRemapsMovedTimeOfOverride() {
        $message = $this->newDailyReply('20260303T093000Z');
        $organizerCalendar = $this->newDailyWithOverrideMovedOntoNextOccurrence();
        $organizerCalendar->VEVENT[1]->DTSTART = '20260303T093000Z';
        $organizerCalendar->VEVENT[1]->DTEND = '20260303T103000Z';

        $this->normalizeReplyRecurrenceId($message, $organizerCalendar);

        $this->assertSame('20260303T090000Z', (string) $message->message->VEVENT->{'RECURRENCE-ID'});
    }

    function testNormalizeReplyRecurrenceIdRemapsWhenMasterExcludesTheInstant() {
        $message = $this->newDailyReply('20260304T090000Z');
        $organizerCalendar = $this->newDailyWithOverrideMovedOntoNextOccurrence();
        $organizerCalendar->VEVENT[0]->add('EXDATE', '20260304T090000Z');

        $this->normalizeReplyRecurrenceId($message, $organizerCalendar);

        $this->assertSame('20260303T090000Z', (string) $message->message->VEVENT->{'RECURRENCE-ID'});
    }

    function testNormalizeReplyRecurrenceIdKeepsReplyWhenSeveralOverridesStartAtTheInstant() {
        $message = $this->newDailyReply('20260306T090000Z');
        $organizerCalendar = $this->newDailyWithOverrideMovedOntoNextOccurrence();
        $organizerCalendar->VEVENT[0]->RRULE = 'FREQ=DAILY;COUNT=4';
        $organizerCalendar->VEVENT[1]->DTSTART = '20260306T090000Z';
        $organizerCalendar->VEVENT[1]->DTEND = '20260306T100000Z';
        $organizerCalendar->add(clone $organizerCalendar->VEVENT[1]);
        $organizerCalendar->VEVENT[2]->{'RECURRENCE-ID'} = '20260304T090000Z';

        $this->normalizeReplyRecurrenceId($message, $organizerCalendar);

        $this->assertSame('20260306T090000Z', (string) $message->message->VEVENT->{'RECURRENCE-ID'});
    }

    function testLocalDeliveryAppliesReplyToTheGeneratedOccurrenceAndNotToTheOverrideMovedOntoIt() {
        $storedCopy = $this->initializePluginWithStoredCopy("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
            . "BEGIN:VEVENT\r\nUID:daily-2\r\nDTSTART:20260302T090000Z\r\nDTEND:20260302T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=5\r\nORGANIZER:mailto:bob@example.org\r\n"
            . "ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:daily-2\r\nRECURRENCE-ID:20260303T090000Z\r\nDTSTART:20260304T090000Z\r\n"
            . "DTEND:20260304T100000Z\r\nORGANIZER:mailto:bob@example.org\r\n"
            . "ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n");
        $message = $this->newReplyMessage('daily-2', 'mailto:bob@example.org');
        $message->sender = 'mailto:alice@example.org';
        $message->message = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\n"
            . "UID:daily-2\r\nRECURRENCE-ID:20260304T090000Z\r\nDTSTART:20260304T090000Z\r\n"
            . "ORGANIZER:mailto:bob@example.org\r\nATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.org\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n");

        $this->plugin->scheduleLocalDelivery($message);

        $this->assertStringStartsWith('1.2;', $message->scheduleStatus);
        $partstats = $this->alicePartstatByRecurrenceId(Reader::read($storedCopy->putData));
        $this->assertSame('DECLINED', $partstats['20260304T090000Z']);
        $this->assertSame('NEEDS-ACTION', $partstats['20260303T090000Z']);
    }

    private function alicePartstatByRecurrenceId($calendar): array {
        return array_merge(...array_map(
            fn($vevent) => [(string) $vevent->{'RECURRENCE-ID'} => (string) $vevent->ATTENDEE['PARTSTAT']],
            array_filter($calendar->select('VEVENT'), fn($vevent) => isset($vevent->{'RECURRENCE-ID'}))
        ));
    }

    private function normalizeReplyRecurrenceId(Message $message, $organizerCalendar): void {
        $normalize = new \ReflectionMethod(Plugin::class, 'normalizeReplyRecurrenceId');
        $normalize->invoke($this->plugin, $message, $organizerCalendar);
    }

    private function newDailyWithOverrideMovedOntoNextOccurrence() {
        return Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
            . "BEGIN:VEVENT\r\nUID:daily-2\r\nDTSTART:20260302T090000Z\r\nDTEND:20260302T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=5\r\nORGANIZER:mailto:org@x.com\r\nATTENDEE:mailto:att@x.com\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:daily-2\r\nRECURRENCE-ID:20260303T090000Z\r\nDTSTART:20260304T090000Z\r\n"
            . "DTEND:20260304T100000Z\r\nORGANIZER:mailto:org@x.com\r\nATTENDEE:mailto:att@x.com\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n");
    }

    private function newDailyReply(string $recurrenceId): Message {
        $message = new Message();
        $message->method = 'REPLY';
        $message->message = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\n"
            . "UID:daily-2\r\nRECURRENCE-ID:$recurrenceId\r\nDTSTART:$recurrenceId\r\n"
            . "ORGANIZER:mailto:org@x.com\r\nATTENDEE;PARTSTAT=DECLINED:mailto:att@x.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        return $message;
    }
}

class TeamCalendarHomeTestDouble extends SimpleCollection {
    private $calendarObjectPathByUid;

    function __construct(string $name, array $calendarObjectPathByUid, array $children = []) {
        parent::__construct($name, $children);
        $this->calendarObjectPathByUid = $calendarObjectPathByUid;
    }

    function getCalendarObjectByUID($uid) {
        return $this->calendarObjectPathByUid[$uid] ?? null;
    }

    function getOwner() {
        return 'principals/team-calendars/' . $this->getName();
    }
}

class WritableCalendarObjectTestDouble extends SimpleFile {
    public $putCount = 0;
    public $putData;

    function put($data) {
        $this->putCount++;
        $this->putData = $data;
    }
}

class WritableCollectionTestDouble extends SimpleCollection {
    function createFile($name, $data = null) {
        $this->addChild(new SimpleFile($name, (string)$data));
    }
}

class CalendarHomeTestDouble extends SimpleCollection {
    function getCalendarObjectByUID($uid) {
        return null;
    }
}

class PrincipalPropertiesTestDouble extends SimpleCollection implements IProperties {
    private $properties;

    function __construct(string $name, array $properties) {
        parent::__construct($name);
        $this->properties = $properties;
    }

    function propPatch(\Sabre\DAV\PropPatch $propPatch) {
    }

    function getProperties($properties) {
        return $this->properties;
    }
}

#[\AllowDynamicProperties]
class TeamCalendarAclPluginTestDouble extends \Sabre\DAV\ServerPlugin {
    private $privilegesByPath;
    private $principalMap;

    function __construct(array $privilegesByPath, array $principalMap = []) {
        $this->privilegesByPath = $privilegesByPath;
        $this->principalMap = $principalMap;
    }

    function getPluginName() {
        return 'acl';
    }

    function initialize(\Sabre\DAV\Server $server) {
        $this->server = $server;
    }

    function checkPrivileges($path, $privilege, $recursion = null, $throwExceptions = null): bool {
        return in_array($privilege, $this->privilegesByPath[ltrim((string)$path, '/')] ?? [], true);
    }

    function getPrincipalByUri($uri) {
        return $this->principalMap[strtolower((string)$uri)] ?? null;
    }

    function propFind() {
    }
}

/**
 * Stored calendar data whose parsing throws an \Error from within the vobject parser.
 */
class ParserErrorStream {
    public $context;

    static function open() {
        if (!in_array('esn-parser-error', stream_get_wrappers(), true)) {
            stream_wrapper_register('esn-parser-error', self::class);
        }

        return fopen('esn-parser-error://calendar', 'r');
    }

    function stream_open($path, $mode, $options, &$openedPath) {
        return true;
    }

    function stream_read($count) {
        throw new \Error('parser failure');
    }

    function stream_eof() {
        return false;
    }

    function stream_stat() {
        return [];
    }
}
