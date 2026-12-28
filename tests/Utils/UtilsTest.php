<?php

namespace ESN\Utils;

use ESN\Utils\Utils;

require_once ESN_TEST_BASE. '/DAV/ServerMock.php';

class UtilsTest extends \ESN\DAV\ServerMock {

    protected static $responseDetails = [
        'fileProperties' => [
            [
                200 => [
                    '{urn:ietf:params:xml:ns:caldav}calendar-data' =>
                        'BEGIN:VCALENDAR
                VERSION:2.0
                PRODID:-//Sabre//Sabre VObject 4.1.3//EN
                BEGIN:VTIMEZONE
                TZID:Asia/Jakarta
                BEGIN:STANDARD
                TZOFFSETFROM:+0700
                TZOFFSETTO:+0700
                TZNAME:WIB
                DTSTART:19700101T000000
                END:STANDARD
                END:VTIMEZONE
                BEGIN:VEVENT
                UID:237512e8-7410-4d52-8abf-d4827d171c30
                TRANSP:OPAQUE
                DTSTART;TZID=Asia/Jakarta:20190917T133000
                DTEND;TZID=Asia/Jakarta:20190917T143000
                CLASS:PUBLIC
                SUMMARY:Daily event 01
                RRULE:FREQ=DAILY;COUNT=3
                ORGANIZER;CN=John0 Doe0:mailto:user0@open-paas.org
                DTSTAMP:20190917T062518Z
                SEQUENCE:2
                ATTENDEE;PARTSTAT=ACCEPTED;RSVP=FALSE;ROLE=CHAIR;CUTYPE=INDIVIDUAL;CN=John0
                  Doe0:mailto:user0@open-paas.org
                END:VEVENT
                END:VCALENDAR',
                    '{DAV:}getetag' => 'abd4ece606f93d7e7399b07d36fb0f22'
                ],
                404 => [],
                'href' => 'calendars/5d11c3e0ce1f61631c82b595/5d11c3e0ce1f61631c82b595/237512e8-7410-4d52-8abf-d4827d171c30.ics'
            ],
            [
                200 => [],
                404 => ['notfoundevent.ics'],
                'href' => 'calendars/5d11c3e0ce1f61631c82b595/5d11c3e0ce1f61631c82b595/notfoundevent.ics'
            ]
        ],
        'dataKey' => '{urn:ietf:params:xml:ns:caldav}calendar-data',
        'baseUri' => 'baseUri/'
    ];

    private function assertJSONMultiStatusResult($fileProperty, $result, $is404Item) {
        $this->assertEquals(self::$responseDetails['baseUri'] . $fileProperty['href'], $result['_links']['self']['href']);
        $this->assertEquals($is404Item ? 404 : 200, $result['status']);

        if ($is404Item) return;

        $this->assertEquals($fileProperty['200']['{DAV:}getetag'], $result['etag']);
        $this->assertEquals($fileProperty['200'][self::$responseDetails['dataKey']], $result['data']);
    }

    function testGenerateJSONMultiStatusOnly200() {
        $responseDetails = array_replace([], self::$responseDetails);
        $responseDetails['fileProperties'] = [self::$responseDetails['fileProperties'][0]];
        $results = Utils::generateJSONMultiStatus($responseDetails);

        $this->assertCount(1, $results);
        $this->assertJSONMultiStatusResult(self::$responseDetails['fileProperties'][0], $results[0], false);
    }

    function testGenerateJSONMultiStatus200and404() {
        $results = Utils::generateJSONMultiStatus(self::$responseDetails);

        $this->assertCount(2, $results);

        $this->assertJSONMultiStatusResult(self::$responseDetails['fileProperties'][0], $results[0], false);
        $this->assertJSONMultiStatusResult(self::$responseDetails['fileProperties'][1], $results[1], true);
    }

    function testGenerateJSONMultiStatusStrips404() {
        $responseDetails = array_replace([], self::$responseDetails);
        $responseDetails['strip404s'] = true;
        $results = Utils::generateJSONMultiStatus($responseDetails);

        $this->assertCount(1, $results);
        $this->assertJSONMultiStatusResult(self::$responseDetails['fileProperties'][0], $results[0], false);
    }

    function testSplitEventPathShouldReturnCalendarPathAndEventUriWhenEventPathIsValid() {
        list($calendarPath, $eventUri) = Utils::splitEventPath('/calendars/calendarHomeId-1/calendarId-1/eventUid-1.ics');

        $this->assertEquals('calendars/calendarHomeId-1/calendarId-1', $calendarPath);
        $this->assertEquals('eventUid-1.ics', $eventUri);
    }

    function testSplitEventPathShouldReturnAPairOfNullsWhenEventPathIsInvalid() {
        $invalidEventPaths = [
            'calendars/calendarHomeId/calendarId/eventUid.ics',
            '/calendars/calendarHomeId/calendarId/eventUid',
            'calendar/calendarHomeId/calendarId/eventUid.ics',
            '/calendarHomeId/calendarId/eventUid.ics',
            '/calendars/calendarId/eventUid.ics',
        ];

        foreach ($invalidEventPaths as $invalidEventPath) {
            list($calendarPath, $eventUri) = Utils::splitEventPath($invalidEventPath);
            $this->assertEquals(null, $calendarPath);
            $this->assertEquals(null, $eventUri);
        }
    }

    function testGetCalendarHomePathFromEventPath() {
        $eventPath = 'calendars/599aefa0a310ed32d28d52e6/events/sabredav-63884fc4-e0ea-456f-97f6-36e0e274f703.ics';
        $result = Utils::getCalendarHomePathFromEventPath($eventPath);

        $this->assertEquals($result, 'calendars/599aefa0a310ed32d28d52e6');
    }

    function testGetEventUriFromPath() {
        $eventPath = 'calendars/599aefa0a310ed32d28d52e6/events/sabredav-63884fc4-e0ea-456f-97f6-36e0e274f703.ics';
        $result = Utils::getEventUriFromPath($eventPath);

        $this->assertEquals($result, 'sabredav-63884fc4-e0ea-456f-97f6-36e0e274f703.ics');
    }

    function testHasPrincipalDeclinedEvent() {
        $event = <<<ICS
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:foobar
RECURRENCE-ID:20140718T120000Z
ORGANIZER;CN=Strunk:mailto:strunk@example.org
ATTENDEE;CN=White;PARTSTAT=NEEDS-ACTION:mailto:user1@example.com
ATTENDEE;CN=White;PARTSTAT=ACCEPTED:mailto:user2@example.com
ATTENDEE;CN=White;PARTSTAT=DECLINED:mailto:user3@example.com
ATTENDEE;CN=White:mailto:user4@example.com
DTSTART:20140718T120000Z
DURATION:PT1H
END:VEVENT
END:VCALENDAR
ICS;

        $eventNode = \Sabre\VObject\Reader::read($event);
        $vevent = $eventNode->VEVENT;

        // Only an explicit refusal counts as declined.
        $this->assertFalse(Utils::hasPrincipalDeclinedEvent($vevent, 'mailto:user1@example.com'));
        $this->assertFalse(Utils::hasPrincipalDeclinedEvent($vevent, 'mailto:user2@example.com'));
        $this->assertTrue(Utils::hasPrincipalDeclinedEvent($vevent, 'mailto:user3@example.com'));

        // An attendee without a PARTSTAT has not declined.
        $this->assertFalse(Utils::hasPrincipalDeclinedEvent($vevent, 'mailto:user4@example.com'));

        // Neither has someone the event does not even list as an attendee.
        $this->assertFalse(Utils::hasPrincipalDeclinedEvent($vevent, 'mailto:stranger@example.com'));

        // Nor an unknown principal.
        $this->assertFalse(Utils::hasPrincipalDeclinedEvent($vevent, ''));
    }

    function testGetPrincipalEmail() {
        $principal = 'principals/users/54b64eadf6d7d8e41d263e0f';

        $result = Utils::getPrincipalEmail($principal, $this->server);

        $this->assertEquals($result, 'mailto:robertocarlos@realmadrid.com');
    }

    /**
     * Test for issue #242 - Handle null URI in getPrincipalByUri
     *
     * When deleting a calendar event, if the iTipMessage recipient is null,
     * getPrincipalByUri should handle it gracefully instead of causing a
     * TypeError in substr().
     */
    function testGetPrincipalByUriWithNullUri() {
        // This should not throw a TypeError
        $result = Utils::getPrincipalByUri(null, $this->server);

        // Should return null when URI is null
        $this->assertNull($result);
    }

    /**
     * Test for issue #242 - Handle empty string URI in getPrincipalByUri
     */
    function testGetPrincipalByUriWithEmptyUri() {
        // This should not throw a TypeError
        $result = Utils::getPrincipalByUri('', $this->server);

        // Should return null when URI is empty
        $this->assertNull($result);
    }

    private function logOf(callable $call): string {
        $log = tempnam(sys_get_temp_dir(), 'esn');
        $previousLog = ini_set('error_log', $log);
        try {
            $call();
            return file_get_contents($log);
        } finally {
            ini_set('error_log', $previousLog);
            unlink($log);
        }
    }

    function testAnAddressWithoutPrincipalIsLoggedOnOneLine() {
        $log = $this->logOf(fn() => $this->assertNull(Utils::getPrincipalByUri("mailto:a\r\nforged@example.com", $this->server)));

        $this->assertSame(1, substr_count($log, "\n"));
        $this->assertStringContainsString('3.7;Could not find principal for "mailto:a\r\nforged@example.com".', $log);
    }

    function testAnEventThatIsNotFoundIsLoggedOnOneLine() {
        $log = $this->logOf(fn() => $this->assertNull(Utils::getEventObjectFromAnotherPrincipalHome(
            'principals/users/54b64eadf6d7d8e41d263e0f', "a\nforged", 'REQUEST', $this->server)));

        $this->assertSame(1, substr_count($log, "\n"));
        $this->assertStringContainsString('5.0;Event "a\nforged" not found in home ', $log);
    }

    /**
     * Test for issue #43 - Non-standard timezone IDs from Microsoft Exchange
     *
     * This test verifies that calendar events with non-standard timezone identifiers
     * like "(UTC+05:30) Chennai, Kolkata, Mumbai, New Delhi" can be parsed correctly.
     *
     * According to chibenwa's comment, sabre-vobject 4.1.2+ should handle this
     * automatically thanks to commit c8ad40c1d8571aff9b7b62d33d91a29e779b2c2f
     */
    function testMicrosoftExchangeTimezoneHandling() {
        $icsPath = ESN_TEST_BASE . '/fixtures/bug2.ics';
        $this->assertTrue(file_exists($icsPath), 'Test fixture bug2.ics not found');

        $icsContent = file_get_contents($icsPath);

        // Parse the ICS file
        $vcalendar = \Sabre\VObject\Reader::read($icsContent);
        $this->assertNotNull($vcalendar, 'Failed to parse bug2.ics');

        $vevent = $vcalendar->VEVENT;
        $this->assertNotNull($vevent, 'No VEVENT found in calendar');

        // Verify event properties
        $this->assertEquals('James Support - Linagora', (string)$vevent->SUMMARY);

        // The key test: can we convert DTSTART/DTEND to DateTime objects?
        // If timezone handling is broken, this will throw an exception
        try {
            $dtstart = $vevent->DTSTART->getDateTime();
            $dtend = $vevent->DTEND->getDateTime();

            // Verify the datetime values
            $this->assertEquals('2025-09-10', $dtstart->format('Y-m-d'));
            $this->assertEquals('14:00:00', $dtstart->format('H:i:s'));
            $this->assertEquals('15:00:00', $dtend->format('H:i:s'));

            // Verify timezone was properly handled
            $tz = $dtstart->getTimezone();
            $tzName = $tz->getName();

            // The timezone should be normalized to a valid IANA timezone
            // It should NOT be the raw Microsoft format
            $this->assertStringNotContainsString('Chennai', $tzName, 'Timezone was not normalized from Microsoft format');
            $this->assertStringNotContainsString('UTC+05:30', $tzName, 'Timezone was not normalized from Microsoft format');

        } catch (\Exception $e) {
            $this->fail('Failed to convert DTSTART/DTEND to DateTime: ' . $e->getMessage());
        }
    }

    /**
     * Test that PRIVATE events are identified as hidden for non-owners
     */
    function testIsHiddenPrivateEventForNonOwner() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:private-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Secret Meeting',
            'CLASS:PRIVATE',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);
        $vevent = $vcalendar->VEVENT;

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/other';

        $this->assertTrue(Utils::isHiddenPrivateEvent($vevent, $node, $userPrincipal));
    }

    /**
     * Test that PRIVATE events are not hidden for owners
     */
    function testIsHiddenPrivateEventForOwner() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:private-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Secret Meeting',
            'CLASS:PRIVATE',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);
        $vevent = $vcalendar->VEVENT;

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/owner';

        $this->assertFalse(Utils::isHiddenPrivateEvent($vevent, $node, $userPrincipal));
    }

    function testIsHiddenPrivateEventForTeamCalendarMember() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:private-team-calendar-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Secret Team Meeting',
            'CLASS:PRIVATE',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);
        $vevent = $vcalendar->VEVENT;

        $node = new class('principals/team-calendars/team-calendar-id') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
            public function isSharedInstance() { return true; }
            public function getInstancePrincipal() { return 'principals/users/member'; }
        };

        $userPrincipal = 'principals/users/member';

        $this->assertFalse(Utils::isHiddenPrivateEvent($vevent, $node, $userPrincipal));
    }

    /**
     * Test that CONFIDENTIAL events are identified as hidden for non-owners
     */
    function testIsHiddenConfidentialEventForNonOwner() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:confidential-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Confidential Meeting',
            'CLASS:CONFIDENTIAL',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);
        $vevent = $vcalendar->VEVENT;

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/other';

        $this->assertTrue(Utils::isHiddenPrivateEvent($vevent, $node, $userPrincipal));
    }

    /**
     * Test that CONFIDENTIAL events are not hidden for owners
     */
    function testIsHiddenConfidentialEventForOwner() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:confidential-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Confidential Meeting',
            'CLASS:CONFIDENTIAL',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);
        $vevent = $vcalendar->VEVENT;

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/owner';

        $this->assertFalse(Utils::isHiddenPrivateEvent($vevent, $node, $userPrincipal));
    }

    /**
     * Test that PUBLIC events are not hidden for anyone
     */
    function testIsHiddenPublicEventForNonOwner() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:public-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Public Meeting',
            'CLASS:PUBLIC',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);
        $vevent = $vcalendar->VEVENT;

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/other';

        $this->assertFalse(Utils::isHiddenPrivateEvent($vevent, $node, $userPrincipal));
    }

    function testIsHiddenPrivateEventForTeamMemberReadingTheTeamCalendar() {
        $node = $this->teamCalendarWithSharees(['principals/users/member']);

        $this->assertFalse(Utils::isHiddenPrivateEvent($this->privateEvent(), $node, 'principals/users/member'));
    }

    function testIsHiddenPrivateEventForNonMemberReadingTheTeamCalendar() {
        $node = $this->teamCalendarWithSharees(['principals/users/member']);

        $this->assertTrue(Utils::isHiddenPrivateEvent($this->privateEvent(), $node, 'principals/users/other'));
    }

    function testIsHiddenPrivateEventForOtherUserReadingAMemberInstanceOfTheTeamCalendar() {
        $node = $this->teamCalendarMemberInstance('principals/users/member');

        $this->assertTrue(Utils::isHiddenPrivateEvent($this->privateEvent(), $node, 'principals/users/other'));
    }

    function testIsHiddenPrivateEventForMemberReadingItsOwnInstanceOfTheTeamCalendar() {
        $node = $this->teamCalendarMemberInstance('principals/users/member');

        $this->assertFalse(Utils::isHiddenPrivateEvent($this->privateEvent(), $node, 'principals/users/member'));
    }

    function testIsHiddenPrivateEventForTeamCalendarInstanceWithoutInstancePrincipal() {
        $node = new class() {
            public function getOwner() { return 'principals/team-calendars/team'; }
            public function isSharedInstance() { return true; }
        };

        $this->assertTrue(Utils::isHiddenPrivateEvent($this->privateEvent(), $node, 'principals/users/member'));
    }

    function testIsHiddenPrivateEventForSubscriberOfTheTeamCalendar() {
        $node = new class() {
            public function getOwner() { return 'principals/users/subscriber'; }
            public function getSourceOwner() { return 'principals/team-calendars/team'; }
        };

        $this->assertTrue(Utils::isHiddenPrivateEvent($this->privateEvent(), $node, 'principals/users/subscriber'));
    }

    function testIsHiddenPrivateEventForTechnicalUser() {
        $node = new class() {
            public function getOwner() { return 'principals/resources/resource'; }
        };

        $this->assertFalse(Utils::isHiddenPrivateEvent($this->privateEvent(), $node, 'principals/technicalUser'));
    }

    function testIsHiddenPrivateEventForTechnicalUserReadingASubscription() {
        $node = new class() {
            public function getOwner() { return 'principals/users/subscriber'; }
            public function getSourceOwner() { return 'principals/users/owner'; }
        };

        $this->assertFalse(Utils::isHiddenPrivateEvent($this->privateEvent(), $node, 'principals/technicalUser'));
    }

    private function privateEvent() {
        return \Sabre\VObject\Reader::read(join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:team-private-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Private Meeting',
            'CLASS:PRIVATE',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]))->VEVENT;
    }

    private function teamCalendarMemberInstance($member) {
        return new class($member) {
            private $member;
            public function __construct($member) { $this->member = $member; }
            public function getOwner() { return 'principals/team-calendars/team'; }
            public function isSharedInstance() { return true; }
            public function getInstancePrincipal() { return $this->member; }
            public function isReadEnabledSharee($principal) { return false; }
        };
    }

    private function teamCalendarWithSharees(array $sharees) {
        return new class($sharees) {
            private $sharees;
            public function __construct($sharees) { $this->sharees = $sharees; }
            public function getOwner() { return 'principals/team-calendars/team'; }
            public function isSharedInstance() { return false; }
            public function isReadEnabledSharee($principal) { return in_array($principal, $this->sharees, true); }
        };
    }

    /**
     * Test that hidePrivateEventInfoForUser masks PRIVATE event details
     */
    function testHidePrivateEventInfoForUserMasksPrivateEvents() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:private-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Secret Meeting',
            'DESCRIPTION:Very secret details',
            'LOCATION:Secret Location',
            'CLASS:PRIVATE',
            'ORGANIZER:mailto:boss@example.com',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/other';

        $result = Utils::hidePrivateEventInfoForUser($vcalendar, $node, $userPrincipal);

        $this->assertEquals('Busy', $result->VEVENT->SUMMARY->getValue());
        $this->assertEquals('PRIVATE', $result->VEVENT->CLASS->getValue());
        $this->assertEquals('private-event-test', $result->VEVENT->UID->getValue());
        $this->assertEquals('mailto:boss@example.com', $result->VEVENT->ORGANIZER->getValue());
        $this->assertFalse(isset($result->VEVENT->DESCRIPTION));
        $this->assertFalse(isset($result->VEVENT->LOCATION));
    }

    function testIsPrivateClassificationIgnoresCaseAndSurroundingWhitespace() {
        $this->assertTrue(Utils::isPrivateClassification(' PRIVATE '));
        $this->assertTrue(Utils::isPrivateClassification("\tconfidential "));
        $this->assertFalse(Utils::isPrivateClassification(' PUBLIC '));
        $this->assertFalse(Utils::isPrivateClassification(null));
    }

    function testIsPrivateClassificationTreatsAnUnrecognisedValueAsPrivate() {
        $this->assertTrue(Utils::isPrivateClassification('X-PERSONAL'));
        $this->assertTrue(Utils::isPrivateClassification('restricted'));
        $this->assertFalse(Utils::isPrivateClassification('public'));
        $this->assertFalse(Utils::isPrivateClassification(''));
        $this->assertFalse(Utils::isPrivateClassification('  '));
    }

    function testHidePrivateEventInfoForUserMasksPrivateClassSurroundedByWhitespace() {
        $vcalendar = \Sabre\VObject\Reader::read(join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:e',
            'DTSTART:20350105T090000Z',
            'RRULE:FREQ=WEEKLY',
            'CLASS:PRIVATE',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'UID:e',
            'RECURRENCE-ID:20350112T090000Z',
            'DTSTART:20350112T120000Z',
            'CLASS: PRIVATE ',
            'SUMMARY:S3CR3T stand-up',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]));
        $node = new class {
            public function getOwner() { return 'principals/users/owner'; }
        };

        $served = Utils::hidePrivateEventInfoForUser($vcalendar, $node, 'principals/users/other')->serialize();

        $this->assertStringNotContainsString('S3CR3T', $served);
        $this->assertSame(2, substr_count($served, 'SUMMARY:Busy'));
    }

    function testHidePrivateEventInfoForUserRemovesNestedComponents() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//ESN Sabre//Security Regression Test//EN',
            'BEGIN:VEVENT',
            'UID:private-event-with-alarm',
            'DTSTAMP:20260101T000000Z',
            'DTSTART;TZID=Europe/Paris;X-SECRET=secret-start-param:20260110T100000',
            'DTEND;TZID=Europe/Paris:20260110T110000',
            'SUMMARY:Secret Meeting',
            'CLASS:private',
            'ORGANIZER;CN=Secret Organizer:mailto:boss@example.com',
            'BEGIN:VALARM',
            'ACTION:EMAIL',
            'TRIGGER:-PT15M',
            'DESCRIPTION:Secret alarm text',
            'SUMMARY:Secret alarm subject',
            'ATTENDEE:mailto:secret-attendee@example.com',
            'END:VALARM',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $result = Utils::hidePrivateEventInfoForUser($vcalendar, $node, 'principals/users/other');
        $serialized = $result->serialize();

        $this->assertCount(0, $result->VEVENT->select('VALARM'));
        $this->assertStringNotContainsString('Secret alarm text', $serialized);
        $this->assertStringNotContainsString('Secret alarm subject', $serialized);
        $this->assertStringNotContainsString('secret-attendee@example.com', $serialized);
        $this->assertStringNotContainsString('secret-start-param', $serialized);
        $this->assertStringNotContainsString('Secret Organizer', $serialized);
        $this->assertEquals('Europe/Paris', $result->VEVENT->DTSTART['TZID']->getValue());
        $this->assertEquals('20260101T000000Z', $result->VEVENT->DTSTAMP->getValue());
        $this->assertEquals('mailto:boss@example.com', $result->VEVENT->ORGANIZER->getValue());
        $this->assertEmpty($result->validate(\Sabre\VObject\Node::PROFILE_CALDAV));
    }

    /**
     * Test that hidePrivateEventInfoForUser masks CONFIDENTIAL event details
     */
    function testHidePrivateEventInfoForUserMasksConfidentialEvents() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:confidential-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Confidential Meeting',
            'DESCRIPTION:Very confidential details',
            'LOCATION:Confidential Location',
            'CLASS:CONFIDENTIAL',
            'ORGANIZER:mailto:boss@example.com',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/other';

        $result = Utils::hidePrivateEventInfoForUser($vcalendar, $node, $userPrincipal);

        $this->assertEquals('Busy', $result->VEVENT->SUMMARY->getValue());
        $this->assertEquals('PRIVATE', $result->VEVENT->CLASS->getValue());
        $this->assertEquals('confidential-event-test', $result->VEVENT->UID->getValue());
        $this->assertEquals('mailto:boss@example.com', $result->VEVENT->ORGANIZER->getValue());
        $this->assertFalse(isset($result->VEVENT->DESCRIPTION));
        $this->assertFalse(isset($result->VEVENT->LOCATION));
    }

    /**
     * Test that hidePrivateEventInfoForUser preserves recurrence timing while masking private details
     */
    function testHidePrivateEventInfoForUserPreservesPrivateRecurringTiming() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:private-recurring-event-test',
            'DTSTART:20300601T090000Z',
            'DTEND:20300601T100000Z',
            'SUMMARY:Secret recurring meeting',
            'DESCRIPTION:Very secret recurring details',
            'LOCATION:Secret recurring location',
            'CLASS:PRIVATE',
            'ORGANIZER:mailto:boss@example.com',
            'RRULE:FREQ=DAILY;COUNT=3',
            'EXDATE:20300602T090000Z',
            'RDATE:20300605T090000Z',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'UID:private-recurring-event-test',
            'RECURRENCE-ID:20300603T090000Z',
            'DTSTART:20300603T110000Z',
            'DTEND:20300603T120000Z',
            'SUMMARY:Secret moved occurrence',
            'DESCRIPTION:Very secret moved occurrence details',
            'LOCATION:Secret moved occurrence location',
            'CLASS:PRIVATE',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/other';

        $result = Utils::hidePrivateEventInfoForUser($vcalendar, $node, $userPrincipal);
        $vevents = $result->select('VEVENT');

        $this->assertCount(2, $vevents);

        $master = $vevents[0];
        $this->assertEquals('Busy', $master->SUMMARY->getValue());
        $this->assertEquals('PRIVATE', $master->CLASS->getValue());
        $this->assertEquals('FREQ=DAILY;COUNT=3', $master->RRULE->getValue());
        $this->assertEquals('20300602T090000Z', $master->EXDATE->getValue());
        $this->assertEquals('20300605T090000Z', $master->RDATE->getValue());
        $this->assertFalse(isset($master->DESCRIPTION));
        $this->assertFalse(isset($master->LOCATION));

        $override = $vevents[1];
        $this->assertEquals('Busy', $override->SUMMARY->getValue());
        $this->assertEquals('PRIVATE', $override->CLASS->getValue());
        $this->assertEquals('20300603T090000Z', $override->{'RECURRENCE-ID'}->getValue());
        $this->assertEquals('20300603T110000Z', $override->DTSTART->getValue());
        $this->assertEquals('20300603T120000Z', $override->DTEND->getValue());
        $this->assertFalse(isset($override->DESCRIPTION));
        $this->assertFalse(isset($override->LOCATION));
    }

    /**
     * Test that hidePrivateEventInfoForUser does not mask events for owners
     */
    function testHidePrivateEventInfoForUserDoesNotMaskForOwner() {
        $icalData = join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:private-event-test',
            'DTSTART:20260110T100000Z',
            'DTEND:20260110T110000Z',
            'SUMMARY:Secret Meeting',
            'DESCRIPTION:Very secret details',
            'LOCATION:Secret Location',
            'CLASS:PRIVATE',
            'ORGANIZER:mailto:boss@example.com',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]);

        $vcalendar = \Sabre\VObject\Reader::read($icalData);

        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $userPrincipal = 'principals/users/owner';

        $result = Utils::hidePrivateEventInfoForUser($vcalendar, $node, $userPrincipal);

        // Event should remain unchanged for owner
        $this->assertEquals('Secret Meeting', $result->VEVENT->SUMMARY->getValue());
        $this->assertEquals('PRIVATE', $result->VEVENT->CLASS->getValue());
        $this->assertTrue(isset($result->VEVENT->DESCRIPTION));
        $this->assertTrue(isset($result->VEVENT->LOCATION));
    }

    function testJsonEncodeSubstitutesNonUtf8ParameterValues() {
        // Issue #701: a non-UTF-8 parameter value must not turn the JSON body into an empty one
        $vcalendar = \Sabre\VObject\Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:latin1\r\n"
            . "DTSTART:20350110T100000Z\r\nORGANIZER;CN=Ren\xE9:mailto:a@x\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $json = Utils::jsonEncode($vcalendar->jsonSerialize());

        $organizer = json_decode($json, true)[2][0][1][2];
        $this->assertSame("Ren\u{FFFD}", $organizer[1]['cn']);
    }

    function testJsonEncodeThrowsRatherThanAnsweringAnEmptyBody() {
        $this->expectException(\JsonException::class);

        Utils::jsonEncode(['value' => INF]);
    }

    function testHidePrivateEventInfoForUserKeepsTheValueTypeOfAllowedProperties() {
        $vcalendar = \Sabre\VObject\Reader::read(join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:private-event',
            'DTSTAMP:20350101T000000Z',
            'DTSTART:20350105T100000Z',
            'RRULE;VALUE=PERIOD:weekly',
            'SUMMARY:Secret Meeting',
            'CLASS:PRIVATE',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]));
        $node = new class('principals/users/owner') {
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { return $this->owner; }
        };

        $result = Utils::hidePrivateEventInfoForUser($vcalendar, $node, 'principals/users/other');
        $reparsed = \Sabre\VObject\Reader::read($result->serialize());

        $this->assertSame('Busy', (string) $reparsed->VEVENT->SUMMARY);
        $this->assertSame('PERIOD', (string) $reparsed->VEVENT->RRULE['VALUE']);
    }

    private function countingOwnerNode($owner) {
        return new class($owner) {
            public $calls = 0;
            private $owner;
            public function __construct($owner) { $this->owner = $owner; }
            public function getOwner() { $this->calls++; return $this->owner; }
        };
    }

    private function ownerLookupsOfOneHidesCheck($userPrincipal) {
        $node = $this->countingOwnerNode('principals/users/owner');
        Utils::hidesPrivateEventsFrom($node, $userPrincipal);

        return $node->calls;
    }

    private function calendarWithTwoPrivateEventsAndAPublicOne() {
        return \Sabre\VObject\Reader::read(join("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Test//EN',
            'BEGIN:VEVENT',
            'UID:series',
            'DTSTART;TZID=Europe/Paris:20350105T100000',
            'RRULE:FREQ=WEEKLY',
            'SUMMARY:Secret series',
            'DESCRIPTION:Secret details',
            'CLASS:PRIVATE',
            'BEGIN:VALARM',
            'ACTION:DISPLAY',
            'TRIGGER:-PT5M',
            'DESCRIPTION:Secret alarm',
            'END:VALARM',
            'END:VEVENT',
            'BEGIN:VTIMEZONE',
            'TZID:Europe/Paris',
            'BEGIN:STANDARD',
            'DTSTART:19701025T030000',
            'TZOFFSETFROM:+0200',
            'TZOFFSETTO:+0100',
            'END:STANDARD',
            'END:VTIMEZONE',
            'BEGIN:VEVENT',
            'UID:series',
            'RECURRENCE-ID;TZID=Europe/Paris:20350112T100000',
            'DTSTART;TZID=Europe/Paris:20350112T110000',
            'SUMMARY:Secret override',
            'CLASS:CONFIDENTIAL',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'UID:public',
            'DTSTART:20350106T100000Z',
            'SUMMARY:Public meeting',
            'END:VEVENT',
            'BEGIN:VTODO',
            'UID:todo',
            'SUMMARY:A task',
            'END:VTODO',
            'END:VCALENDAR',
            ''
        ]));
    }

    function testHidePrivateEventInfoForUserReturnsTheInputWhenNothingIsHidden() {
        $vcalendar = $this->calendarWithTwoPrivateEventsAndAPublicOne();
        $before = $vcalendar->serialize();
        $node = $this->countingOwnerNode('principals/users/owner');

        $result = Utils::hidePrivateEventInfoForUser($vcalendar, $node, 'principals/users/owner');

        $this->assertSame($vcalendar, $result);
        $this->assertSame($before, $vcalendar->serialize());
        $this->assertSame($this->ownerLookupsOfOneHidesCheck('principals/users/owner'), $node->calls,
            'whether the calendar hides its private events is asked once');
    }

    function testHidePrivateEventInfoForUserDoesNotAskTheNodeWithoutAPrivateEvent() {
        $vcalendar = \Sabre\VObject\Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:a\r\n"
            . "DTSTART:20350106T100000Z\r\nSUMMARY:Public\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $node = $this->countingOwnerNode('principals/users/owner');

        $this->assertSame($vcalendar, Utils::hidePrivateEventInfoForUser($vcalendar, $node, 'principals/users/other'));
        $this->assertSame(0, $node->calls);
    }

    function testHidePrivateEventInfoForUserBuildsASeparateCalendarAndKeepsTheInputWhenHiding() {
        $vcalendar = $this->calendarWithTwoPrivateEventsAndAPublicOne();
        $before = $vcalendar->serialize();
        $node = $this->countingOwnerNode('principals/users/owner');

        $result = Utils::hidePrivateEventInfoForUser($vcalendar, $node, 'principals/users/other');

        $this->assertNotSame($vcalendar, $result);
        $this->assertSame($before, $vcalendar->serialize(), 'the input is never modified');
        $this->assertSame($this->ownerLookupsOfOneHidesCheck('principals/users/other'), $node->calls);

        // The other children first, then the events and tasks (privacyComponents()), each in its original order
        $this->assertSame(['VERSION', 'PRODID', 'VTIMEZONE', 'VEVENT', 'VEVENT', 'VEVENT', 'VTODO'],
            array_map(function ($child) { return $child->name; }, $result->children()));

        $events = $result->select('VEVENT');
        $this->assertSame('Busy', (string) $events[0]->SUMMARY);
        $this->assertFalse(isset($events[0]->DESCRIPTION));
        $this->assertFalse(isset($events[0]->VALARM));
        $this->assertSame('FREQ=WEEKLY', (string) $events[0]->RRULE);
        $this->assertSame('Busy', (string) $events[1]->SUMMARY);
        $this->assertSame('PRIVATE', (string) $events[1]->CLASS);
        $this->assertSame('20350112T100000', (string) $events[1]->{'RECURRENCE-ID'});
        $this->assertSame('Public meeting', (string) $events[2]->SUMMARY);
        $this->assertSame('A task', (string) $result->VTODO->SUMMARY);

        // Every node of the result belongs to it, none to the input
        foreach ($result->children() as $child) {
            $this->assertSame($result, $child->parent);
            $this->assertNotContains($child, $vcalendar->children());
        }
        $this->assertSame('Europe/Paris', $events[0]->DTSTART->getDateTime()->getTimezone()->getName());

        // Destroying the input leaves the result whole
        $vcalendar->destroy();
        $this->assertStringContainsString('SUMMARY:Public meeting', $result->serialize());
        $this->assertStringContainsString('TZID:Europe/Paris', $result->serialize());
    }
}
