<?php

namespace ESN\CalDAV\Backend;

use ESN\CalDAV;
use \Sabre\DAV;
use \Sabre\DAV\PropPatch;
use Sabre\DAV\Xml\Element\Sharee;

abstract class AbstractDatabaseTestBase extends \PHPUnit\Framework\TestCase {

    abstract protected function getBackend();
    abstract protected function generateId();

    /**
     * @depends testConstruct
     */
    function testGetCalendarsForUserNoCalendars() {
        $backend = $this->getBackend();
        $calendars = $backend->getCalendarsForUser('principals/user2/userID');
        $this->assertEquals(array(),$calendars);
    }

    /**
     * @depends testConstruct
     */
    function testCreateCalendarAndFetch() {
        $backend = $this->getBackend();
        $returnedId = $backend->createCalendar('principals/user2/userID','somerandomid',array(
            '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new \Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet(array('VEVENT')),
            '{DAV:}displayname' => 'Hello!',
            '{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp' => new \Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp('transparent'),
        ));
        $calendars = $backend->getCalendarsForUser('principals/user2/userID');

        $elementCheck = array(
            'uri'               => 'somerandomid',
            '{DAV:}displayname' => 'Hello!',
            '{urn:ietf:params:xml:ns:caldav}calendar-description' => '',
            '{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp' => new \Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp('transparent'),
        );

        $this->assertIsArray($calendars);
        $this->assertEquals(1,count($calendars));

        foreach($elementCheck as $name=>$value) {
            $this->assertArrayHasKey($name, $calendars[0]);
            $this->assertEquals($value,$calendars[0][$name]);
        }
    }

    /**
     * @depends testConstruct
     */
    function testUpdateCalendarAndFetch() {
        $backend = $this->getBackend();

        //Creating a new calendar
        $newId = $backend->createCalendar('principals/user2/userID','somerandomid',array());

        $propPatch = new PropPatch([
            '{DAV:}displayname' => 'myCalendar',
            '{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp' => new \Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp('transparent'),
        ]);

        // Updating the calendar
        $backend->updateCalendar($newId, $propPatch);
        $result = $propPatch->commit();

        // Verifying the result of the update
        $this->assertTrue($result);

        // Fetching all calendars from this user
        $calendars = $backend->getCalendarsForUser('principals/user2/userID');

        // Checking if all the information is still correct
        $elementCheck = array(
            'id'                => $newId,
            'uri'               => 'somerandomid',
            '{DAV:}displayname' => 'myCalendar',
            '{urn:ietf:params:xml:ns:caldav}calendar-description' => '',
            '{urn:ietf:params:xml:ns:caldav}calendar-timezone' => '',
            '{http://calendarserver.org/ns/}getctag' => 'http://sabre.io/ns/sync/2',
            '{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp' => new \Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp('transparent'),
        );

        $this->assertIsArray($calendars);
        $this->assertEquals(1,count($calendars));

        foreach($elementCheck as $name=>$value) {
            $this->assertArrayHasKey($name, $calendars[0]);
            $this->assertEquals($value,$calendars[0][$name]);
        }
    }

    function testUpdateSourceCalendarDisplayNameShouldUpdateUncustomizedSharedInstances() {
        $backend = $this->getBackend();
        $calendarId = $backend->createCalendar('principals/user1/userID', 'shared-calendar', [
            '{DAV:}displayname' => 'Initial Calendar Name',
        ]);
        $calendar = $backend->getCalendarsForUser('principals/user1/userID')[0];

        $backend->updateInvites(
            $calendar['id'],
            [
                new Sharee([
                    'href'         => 'mailto:user2@example.org',
                    'principal'    => 'principals/user2/userID',
                    'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE,
                    'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                ])
            ]
        );

        $propPatch = new PropPatch([
            '{DAV:}displayname' => 'Renamed Calendar',
        ]);

        $backend->updateCalendar($calendarId, $propPatch);
        $this->assertTrue($propPatch->commit());

        $sourceCalendar = $backend->getCalendarsForUser('principals/user1/userID')[0];
        $sharedCalendar = $backend->getCalendarsForUser('principals/user2/userID')[0];

        $this->assertEquals('Renamed Calendar', $sourceCalendar['{DAV:}displayname']);
        $this->assertEquals('Renamed Calendar', $sharedCalendar['{DAV:}displayname']);
    }

    function testUpdateSourceCalendarDisplayNameShouldNotOverwriteCustomizedSharedInstanceName() {
        $backend = $this->getBackend();
        $calendarId = $backend->createCalendar('principals/user1/userID', 'shared-calendar', [
            '{DAV:}displayname' => 'Initial Calendar Name',
        ]);
        $calendar = $backend->getCalendarsForUser('principals/user1/userID')[0];

        $backend->updateInvites(
            $calendar['id'],
            [
                new Sharee([
                    'href'         => 'mailto:user2@example.org',
                    'principal'    => 'principals/user2/userID',
                    'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE,
                    'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                ])
            ]
        );

        $sharedCalendar = $backend->getCalendarsForUser('principals/user2/userID')[0];
        $customDisplayName = new PropPatch([
            '{DAV:}displayname' => 'Custom Shared Calendar Name',
        ]);
        $backend->updateCalendar($sharedCalendar['id'], $customDisplayName);
        $this->assertTrue($customDisplayName->commit());

        $sourceDisplayName = new PropPatch([
            '{DAV:}displayname' => 'Renamed Calendar',
        ]);
        $backend->updateCalendar($calendarId, $sourceDisplayName);
        $this->assertTrue($sourceDisplayName->commit());

        $sourceCalendar = $backend->getCalendarsForUser('principals/user1/userID')[0];
        $sharedCalendar = $backend->getCalendarsForUser('principals/user2/userID')[0];

        $this->assertEquals('Renamed Calendar', $sourceCalendar['{DAV:}displayname']);
        $this->assertEquals('Custom Shared Calendar Name', $sharedCalendar['{DAV:}displayname']);
    }

    /**
     * @depends testUpdateCalendarAndFetch
     */
    function testUpdateCalendarUnknownProperty() {
        $backend = $this->getBackend();

        //Creating a new calendar
        $newId = $backend->createCalendar('principals/user2/userID','somerandomid',array());

        $propPatch = new PropPatch([
            '{DAV:}displayname' => 'myCalendar',
            '{DAV:}yourmom'     => 'wittycomment',
        ]);

        // Updating the calendar
        $backend->updateCalendar($newId, $propPatch);
        $propPatch->commit();

        // Verifying the result of the update
        $this->assertEquals([
            '{DAV:}yourmom' => 403,
            '{DAV:}displayname' => 424,
        ], $propPatch->getResult());
    }

    /**
     * @depends testCreateCalendarAndFetch
     */
    function testDeleteCalendar() {
        $backend = $this->getBackend();
        $returnedId = $backend->createCalendar('principals/user2/userID','somerandomid',array(
            '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new \Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet(array('VEVENT')),
            '{DAV:}displayname' => 'Hello!',
        ));

        $backend->deleteCalendar($returnedId);

        $calendars = $backend->getCalendarsForUser('principals/user2/userID');
        $this->assertEquals(array(),$calendars);
    }

    function testDeleteCalendarDeletesItsObjects() {
        $backend = $this->getBackend();
        $returnedId = $backend->createCalendar('principals/user2/userID','somerandomid',array(
            '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new \Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet(array('VEVENT')),
        ));
        $backend->createCalendarObject($returnedId, 'random-id', "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:random-id\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $backend->deleteCalendar($returnedId);

        $this->assertEquals([], $backend->getCalendarObjects($returnedId));
    }

    /**
     * @depends testCreateCalendarAndFetch
     */
    function testCreateCalendarIncorrectComponentSet() {
        $this->expectException(\Sabre\DAV\Exception::class);
        $backend = $this->getBackend();

        //Creating a new calendar
        $newId = $backend->createCalendar('principals/user2/userID','somerandomid',array(
            '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => 'blabla',
        ));
    }

    function testGetMultipleObjects() {
        $backend = $this->getBackend();
        $returnedId = $backend->createCalendar('principals/user2/userID','somerandomid',array());

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        $backend->createCalendarObject($returnedId, 'id-1', $object);
        $backend->createCalendarObject($returnedId, 'id-2', $object);

        $check = [
            [
                'etag' => '"' . md5($object) . '"',
                'uri' => 'id-1',
                'size' => strlen($object),
                'calendardata' => $object,
                'lastmodified' => null
            ],
            [
                'etag' => '"' . md5($object) . '"',
                'uri' => 'id-2',
                'size' => strlen($object),
                'calendardata' => $object,
                'lastmodified' => null
            ],
        ];

        $result = $backend->getMultipleCalendarObjects($returnedId, [ 'id-1', 'id-2' ]);

        foreach($check as $index => $props) {
            foreach($props as $key=>$value) {
                if ($key!=='lastmodified') {
                    $this->assertEquals($value, $result[$index][$key]);
                } else {
                    $this->assertTrue(isset($result[$index][$key]));
                }
            }
        }
    }

    function testGetCalendarObjects() {
        $backend = $this->getBackend();
        $returnedId = $backend->createCalendar('principals/user2/userID','somerandomid',array());

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $backend->createCalendarObject($returnedId, 'random-id', $object);

        $data = $backend->getCalendarObjects($returnedId,'random-id');

        $this->assertEquals(1, count($data));
        $data = $data[0];

        $this->assertEquals('random-id', $data['uri']);
        $this->assertEquals('"' . md5($object) . '"', $data['etag']);
        $this->assertEquals(strlen($object),$data['size']);
        $this->assertEquals('vevent', $data['component']);
    }

    function testGetCalendarObjectByUID() {
        $backend = $this->getBackend();
        $returnedId = $backend->createCalendar('principals/user2/userID','somerandomid',[]);

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:foo\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $backend->createCalendarObject($returnedId, 'random-id', $object);
        $backend->createCalendarObject($returnedId, 'random-id2', $object);

        $this->assertNull(
            $backend->getCalendarObjectByUID('principals/user2/userID', 'bar')
        );
        $this->assertEquals(
            'somerandomid/random-id',
            $backend->getCalendarObjectByUID('principals/user2/userID', 'foo')
        );
    }

    function testGetDuplicateCalendarObjectsWhenEventHasCopies() {
        $backend = $this->getBackend();
        $calendarId1 = $backend->createCalendar('principals/user2/userID', 'calendar1', []);
        $calendarId2 = $backend->createCalendar('principals/user2/userID', 'calendar2', []);

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:event1\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $backend->createCalendarObject($calendarId1, 'URI1.ics', $object);
        $backend->createCalendarObject($calendarId2, 'URI2.ics', $object);
        
        $result = $backend->getDuplicateCalendarObjects('principals/user2/userID', 'calendar1', 'URI1.ics');
        $this->assertEquals(['calendar2/URI2.ics'], $result);
    }


    function testGetDuplicateCalendarObjectsWhenEventDoesNotExist() {
        $backend = $this->getBackend();
        $calendarId1 = $backend->createCalendar('principals/user2/userID', 'calendar1', []);
        $calendarId2 = $backend->createCalendar('principals/user2/userID', 'calendar2', []);

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:event1\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $backend->createCalendarObject($calendarId1, 'URI1.ics', $object);
        $backend->createCalendarObject($calendarId2, 'URI2.ics', $object);

        $this->assertCount(0, $backend->getDuplicateCalendarObjects('principals/user2/userID', 'calendar1', 'URI3.ics'));
    }

    function testGetDuplicateCalendarObjectsWhenEventHasNoCopy() {
        $backend = $this->getBackend();
        $calendarId1 = $backend->createCalendar('principals/user2/userID', 'calendar1', []);
        $calendarId2 = $backend->createCalendar('principals/user2/userID', 'calendar2', []);

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:event1\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $other = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:event2\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $backend->createCalendarObject($calendarId1, 'URI1.ics', $object);
        $backend->createCalendarObject($calendarId2, 'URI1.ics', $other);

        $this->assertEquals([], $backend->getDuplicateCalendarObjects('principals/user2/userID', 'calendar1', 'URI1.ics'));
    }

    function testGetDuplicateCalendarObjectsWhenCalendarIsUnknown() {
        $backend = $this->getBackend();
        $calendarId1 = $backend->createCalendar('principals/user2/userID', 'calendar1', []);

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:event1\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $backend->createCalendarObject($calendarId1, 'URI1.ics', $object);

        $this->assertEquals([], $backend->getDuplicateCalendarObjects('principals/user2/userID', 'unknown', 'URI1.ics'));
    }

    function testUpdateCalendarObject() {
        $backend = $this->getBackend();
        $returnedId = $backend->createCalendar('principals/user2/userID','somerandomid',array());

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $object2 = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20130101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $backend->createCalendarObject($returnedId, 'random-id', $object);
        $backend->updateCalendarObject($returnedId, 'random-id', $object2);

        $data = $backend->getCalendarObject($returnedId,'random-id');

        $this->assertEquals($object2, $data['calendardata']);
        $this->assertEquals('random-id', $data['uri']);
    }

    function testDeleteCalendarObject() {
        $backend = $this->getBackend();
        $returnedId = $backend->createCalendar('principals/user2/userID','somerandomid',array());

        $object = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $backend->createCalendarObject($returnedId, 'random-id', $object);
        $backend->deleteCalendarObject($returnedId, 'random-id');

        $data = $backend->getCalendarObject($returnedId,'random-id');
        $this->assertNull($data);
    }

    function testCalendarQueryNoResult() {
        $backend  = $this->getBackend();
        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => array(
                array(
                    'name' => 'VJOURNAL',
                    'comp-filters' => array(),
                    'prop-filters' => array(),
                    'is-not-defined' => false,
                    'time-range' => null,
                ),
            ),
            'prop-filters' => array(),
            'is-not-defined' => false,
            'time-range' => null,
        );

        $this->assertEquals(array(
        ), $backend->calendarQuery([1, 1], $filters));
    }

    function testCalendarQueryTodo() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "todo", "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => array(
                array(
                    'name' => 'VTODO',
                    'comp-filters' => array(),
                    'prop-filters' => array(),
                    'is-not-defined' => false,
                    'time-range' => null,
                ),
            ),
            'prop-filters' => array(),
            'is-not-defined' => false,
            'time-range' => null,
        );

        $this->assertEquals(array(
            "todo",
        ), $backend->calendarQuery($id, $filters));
    }

    function testCalendarQueryTodoNotMatch() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "todo", "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => array(
                array(
                    'name' => 'VTODO',
                    'comp-filters' => array(),
                    'prop-filters' => array(
                        array(
                            'name' => 'summary',
                            'text-match' => null,
                            'time-range' => null,
                            'param-filters' => array(),
                            'is-not-defined' => false,
                        ),
                    ),
                    'is-not-defined' => false,
                    'time-range' => null,
                ),
            ),
            'prop-filters' => array(),
            'is-not-defined' => false,
            'time-range' => null,
        );

        $this->assertEquals(array(
        ), $backend->calendarQuery($id, $filters));
    }

    function testCalendarQueryNoFilter() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "todo", "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => array(),
            'prop-filters' => array(),
            'is-not-defined' => false,
            'time-range' => null,
        );

        $result = $backend->calendarQuery($id, $filters);
        $this->assertTrue(in_array('todo', $result));
        $this->assertTrue(in_array('event', $result));
    }

    function testCalendarQueryTimeRange() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "todo", "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "event2", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20120103\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => array(
                array(
                    'name' => 'VEVENT',
                    'comp-filters' => array(),
                    'prop-filters' => array(),
                    'is-not-defined' => false,
                    'time-range' => array(
                        'start' => new \DateTime('20120103'),
                        'end'   => new \DateTime('20120104'),
                    ),
                ),
            ),
            'prop-filters' => array(),
            'is-not-defined' => false,
            'time-range' => null,
        );

        $this->assertEquals(array(
            "event2",
        ), $backend->calendarQuery($id, $filters));
    }

    function testCalendarQueryTimeRangeNoEnd() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "todo", "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "event2", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART:20120103\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => array(
                array(
                    'name' => 'VEVENT',
                    'comp-filters' => array(),
                    'prop-filters' => array(),
                    'is-not-defined' => false,
                    'time-range' => array(
                        'start' => new \DateTime('20120102'),
                        'end' => null,
                    ),
                ),
            ),
            'prop-filters' => array(),
            'is-not-defined' => false,
            'time-range' => null,
        );

        $this->assertEquals(array(
            "event2",
        ), $backend->calendarQuery($id, $filters));
    }

    private function buildEventQueryFilters($topLevelName, array $compFilters) {
        return array(
            'name' => $topLevelName,
            'comp-filters' => array_map(function($compFilter) {
                return $compFilter + array(
                    'comp-filters' => array(),
                    'prop-filters' => array(),
                    'is-not-defined' => false,
                    'time-range' => false,
                );
            }, $compFilters),
            'prop-filters' => array(),
            'is-not-defined' => false,
            'time-range' => null,
        );
    }

    function testCalendarQueryTimeRangeStartIsExclusive() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e1\r\nDTSTART:20350101T090000Z\r\nDTEND:20350101T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $filters = $this->buildEventQueryFilters('VCALENDAR', array(
            array(
                'name' => 'VEVENT',
                'time-range' => array('start' => new \DateTime('20350101T100000Z'), 'end' => null),
            ),
        ));

        $this->assertEquals(array(), $backend->calendarQuery($id, $filters));
    }

    function testCalendarQueryComponentNameIsCaseInsensitive() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e1\r\nDTSTART:20350101T090000Z\r\nDURATION:PT1H\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "todo", "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");

        $filters = $this->buildEventQueryFilters('VCALENDAR', array(array('name' => 'vevent')));

        $this->assertEquals(array("event"), $backend->calendarQuery($id, $filters));
    }

    function testCalendarQueryLowerCaseComponentNameKeepsTimeRange() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e1\r\nDTSTART:20350101T090000Z\r\nDTEND:20350101T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "event2", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e2\r\nDTSTART:20350105T090000Z\r\nDTEND:20350105T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $filters = $this->buildEventQueryFilters('VCALENDAR', array(
            array(
                'name' => 'vevent',
                'time-range' => array('start' => new \DateTime('20350102T000000Z'), 'end' => null),
            ),
        ));

        $this->assertEquals(array("event2"), $backend->calendarQuery($id, $filters));
    }

    function testCalendarQueryRejectsUnknownTopLevelComponent() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e1\r\nDTSTART:20350101T090000Z\r\nDURATION:PT1H\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $this->assertEquals(array(), $backend->calendarQuery($id, $this->buildEventQueryFilters('VCALEARND', array(array('name' => 'VEVENT')))));
        $this->assertEquals(array(), $backend->calendarQuery($id, $this->buildEventQueryFilters('VCALEARND', array())));
    }

    function testCalendarQueryChecksSiblingComponentFilters() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e1\r\nDTSTART:20350101T090000Z\r\nDURATION:PT1H\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $filters = $this->buildEventQueryFilters('VCALENDAR', array(
            array('name' => 'VEVENT'),
            array('name' => 'VTIMEZONE'),
        ));

        $this->assertEquals(array(), $backend->calendarQuery($id, $filters));
    }

    /**
     * Test calendarQuery with boolean filter values (issue #188)
     *
     * This test ensures that calendarQuery handles filters with boolean values
     * instead of arrays without throwing "Trying to access array offset on
     * value of type bool" errors.
     *
     * When XML parsing returns false for missing filter properties, the method
     * should handle these gracefully rather than attempting to access them as arrays.
     */
    function testCalendarQueryWithBooleanFilters() {
        $id = $this->generateId();

        $backend = $this->getBackend();
        $backend->createCalendarObject($id, "event", "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART:20120101\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $backend->createCalendarObject($id, "todo", "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");

        // Test case 1: Filters with boolean false values (simulating XML parsing behavior)
        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => false,
            'prop-filters' => false,
            'is-not-defined' => false,
            'time-range' => null,
        );

        $result = $backend->calendarQuery($id, $filters);
        $this->assertTrue(is_array($result));
        $this->assertCount(2, $result);
        $this->assertTrue(in_array('event', $result));
        $this->assertTrue(in_array('todo', $result));

        // Test case 2: Filters with VEVENT comp-filter containing boolean sub-filters
        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => array(
                array(
                    'name' => 'VEVENT',
                    'comp-filters' => false,
                    'prop-filters' => false,
                    'is-not-defined' => false,
                    'time-range' => false,
                ),
            ),
            'prop-filters' => false,
            'is-not-defined' => false,
            'time-range' => null,
        );

        $result = $backend->calendarQuery($id, $filters);
        $this->assertTrue(is_array($result));
        $this->assertCount(1, $result);
        $this->assertTrue(in_array('event', $result));

        // Test case 3: Filters with empty arrays (normal case, should still work)
        $filters = array(
            'name' => 'VCALENDAR',
            'comp-filters' => array(
                array(
                    'name' => 'VEVENT',
                    'comp-filters' => array(),
                    'prop-filters' => array(),
                    'is-not-defined' => false,
                    'time-range' => array(),
                ),
            ),
            'prop-filters' => array(),
            'is-not-defined' => false,
            'time-range' => null,
        );

        $result = $backend->calendarQuery($id, $filters);
        $this->assertTrue(is_array($result));
        $this->assertCount(1, $result);
        $this->assertTrue(in_array('event', $result));
    }

    function testGetChanges() {
        $backend = $this->getBackend();
        $id = $backend->createCalendar(
            'principals/user1/userID',
            'bla',
            []
        );
        $result = $backend->getChangesForCalendar($id, null, 1);

        $this->assertEquals([
            'syncToken' => 1,
            'modified' => [],
            'deleted' => [],
            'added' => [],
        ], $result);

        $currentToken = $result['syncToken'];

        $dummyTodo = "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";

        $backend->createCalendarObject($id, "todo1.ics", $dummyTodo);
        $backend->createCalendarObject($id, "todo2.ics", $dummyTodo);
        $backend->createCalendarObject($id, "todo3.ics", $dummyTodo);
        $backend->updateCalendarObject($id, "todo1.ics", $dummyTodo);
        $backend->deleteCalendarObject($id, "todo2.ics");

        $result = $backend->getChangesForCalendar($id, $currentToken, 1);

        $this->assertEquals([
            'syncToken' => 6,
            'modified'  => ["todo1.ics"],
            'deleted'   => ["todo2.ics"],
            'added'     => ["todo3.ics"],
        ], $result);

        $result = $backend->getChangesForCalendar($id, null, 1);

        $this->assertEquals([
            'syncToken' => 6,
            'modified' => [],
            'deleted' => [],
            'added' => ["todo1.ics", "todo3.ics"],
        ], $result);

        $result = $backend->getChangesForCalendar($id, $currentToken, "1");

        $this->assertEquals([
            'syncToken' => 6,
            'modified'  => ["todo1.ics"],
            'deleted'   => ["todo2.ics"],
            'added'     => ["todo3.ics"],
        ], $result);
    }

    function testGetChangesRefusesATokenTheServerNeverIssued() {
        $backend = $this->getBackend();
        $id = $backend->createCalendar('principals/user1/userID', 'bla', []);
        $backend->createCalendarObject($id, "todo1.ics", "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");

        $currentToken = $backend->getChangesForCalendar($id, null, 1)['syncToken'];
        foreach (['abc', '1abc', '-1', -1, '1.5', 1.5, ' 1', true, [1],
                  (string) ($currentToken + 1), '999999', '99999999999999999999999'] as $syncToken) {
            $this->assertNull($backend->getChangesForCalendar($id, $syncToken, 1), var_export($syncToken, true));
        }
        $this->assertEquals([], $backend->getChangesForCalendar($id, (string) $currentToken, 1)['added']);
        // A JSON number written 1.0 is decoded as a float
        $this->assertEquals(['todo1.ics'], $backend->getChangesForCalendar($id, 1.0, 1)['added']);
        $this->assertNull($backend->getChangesForCalendar($id, (float) ($currentToken + 1), 1));
        $this->assertNull($backend->getChangesForCalendar($id, INF, 1));
        $this->assertNull($backend->getChangesForCalendar($id, 1e30, 1));

        $this->assertEquals(['todo1.ics'], $backend->getChangesForCalendar($id, '1', 1)['added']);
        $this->assertEquals(['todo1.ics'], $backend->getChangesForCalendar($id, 1, 1)['added']);
    }

    function testCreateSubscriptions() {
        $props = [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('http://example.org/cal.ics', false),
            '{DAV:}displayname' => 'cal',
            '{http://apple.com/ns/ical/}refreshrate' => 'P1W',
            '{http://apple.com/ns/ical/}calendar-color' => '#FF00FFFF',
            '{http://calendarserver.org/ns/}subscribed-strip-todos' => true,
            '{http://calendarserver.org/ns/}subscribed-strip-attachments' => true,
        ];

        $backend = $this->getBackend();
        $id = $backend->createSubscription('principals/user1/userID', 'sub1', $props);

        $subs = $backend->getSubscriptionsForUser('principals/user1/userID');

        $expected = $props;
        $expected['id'] = $id;
        $expected['uri'] = 'sub1';
        $expected['principaluri'] = 'principals/user1/userID';

        unset($expected['{http://calendarserver.org/ns/}source']);
        $expected['source'] = 'http://example.org/cal.ics';

        $this->assertEquals(1, count($subs));
        foreach($expected as $k=>$v) {
            $this->assertEquals($subs[0][$k], $expected[$k]);
        }
    }

    function testCreateSubscriptionFail() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);
        $props = [];
        $backend = $this->getBackend();
        $backend->createSubscription('principals/user1/userID', 'sub1', $props);
    }

    function testUpdateSubscriptions() {
        $props = [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('http://example.org/cal.ics', false),
            '{DAV:}displayname' => 'cal',
            '{http://apple.com/ns/ical/}refreshrate' => 'P1W',
            '{http://apple.com/ns/ical/}calendar-color' => '#FF00FFFF',
            '{http://calendarserver.org/ns/}subscribed-strip-todos' => true,
            '{http://calendarserver.org/ns/}subscribed-strip-attachments' => true,
        ];

        $backend = $this->getBackend();
        $id = $backend->createSubscription('principals/user1/userID', 'sub1', $props);

        $newProps = [
            '{DAV:}displayname' => 'new displayname',
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('http://example.org/cal2.ics', false),
        ];

        $propPatch = new DAV\PropPatch($newProps);
        $backend->updateSubscription($id, $propPatch);
        $result = $propPatch->commit();

        $this->assertTrue($result);

        $subs = $backend->getSubscriptionsForUser('principals/user1/userID');

        $expected = array_merge($props, $newProps);
        $expected['id'] = $id;
        $expected['uri'] = 'sub1';
        $expected['principaluri'] = 'principals/user1/userID';

        unset($expected['{http://calendarserver.org/ns/}source']);
        $expected['source'] = 'http://example.org/cal2.ics';

        $this->assertEquals(1, count($subs));
        foreach($expected as $k=>$v) {
            $this->assertEquals($subs[0][$k], $expected[$k]);
        }
    }

    function testUpdateSubscriptionsFail() {
        $props = [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('http://example.org/cal.ics', false),
            '{DAV:}displayname' => 'cal',
            '{http://apple.com/ns/ical/}refreshrate' => 'P1W',
            '{http://apple.com/ns/ical/}calendar-color' => '#FF00FFFF',
            '{http://calendarserver.org/ns/}subscribed-strip-todos' => true,
            '{http://calendarserver.org/ns/}subscribed-strip-attachments' => true,
        ];

        $backend = $this->getBackend();
        $backend->createSubscription('principals/user1/userID', 'sub1', $props);

        $propPatch = new DAV\PropPatch([
            '{DAV:}displayname' => 'new displayname',
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('http://example.org/cal2.ics', false),
            '{DAV:}unknown' => 'foo',
        ]);

        $backend->updateSubscription(1, $propPatch);
        $propPatch->commit();

        $this->assertEquals([
            '{DAV:}unknown' => 403,
            '{DAV:}displayname' => 424,
            '{http://calendarserver.org/ns/}source' => 424,
        ], $propPatch->getResult());
    }

    function testDeleteSubscriptions() {
        $props = [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('http://example.org/cal.ics', false),
            '{DAV:}displayname' => 'cal',
            '{http://apple.com/ns/ical/}refreshrate' => 'P1W',
            '{http://apple.com/ns/ical/}calendar-color' => '#FF00FFFF',
            '{http://calendarserver.org/ns/}subscribed-strip-todos' => true,
            '{http://calendarserver.org/ns/}subscribed-strip-attachments' => true,
        ];

        $backend = $this->getBackend();
        $id = $backend->createSubscription('principals/user1/userID', 'sub1', $props);

        $newProps = [
            '{DAV:}displayname' => 'new displayname',
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('http://example.org/cal2.ics', false),
        ];

        $backend->deleteSubscription($id);

        $subs = $backend->getSubscriptionsForUser('principals/user1/userID');
        $this->assertEquals(0, count($subs));
    }

    function testGetSubscribers() {
        $subscriptionSource = 'http://example.org/cal.ics';
        $props = [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href($subscriptionSource, false),
            '{DAV:}displayname' => 'cal',
            '{http://apple.com/ns/ical/}refreshrate' => 'P1W',
            '{http://apple.com/ns/ical/}calendar-color' => '#FF00FFFF',
            '{http://calendarserver.org/ns/}subscribed-strip-todos' => true,
            '{http://calendarserver.org/ns/}subscribed-strip-attachments' => true,
        ];
        $subscriptionUri = 'sub1';
        $subscriptionPrincipal = 'principals/user1/userID';
        $backend = $this->getBackend();
        $id = $backend->createSubscription($subscriptionPrincipal, $subscriptionUri, $props);

        $subscribers = $backend->getSubscribers($subscriptionSource);

        $this->assertEquals(1, count($subscribers));
        $this->assertEquals($subscriptionPrincipal, $subscribers[0]['principaluri']);
        $this->assertEquals($subscriptionUri, $subscribers[0]['uri']);
    }

    function testdeleteSubscribers() {
        $backend = $this->getBackend();

        $calendarId = $backend->createCalendar('principals/user1/userID', 'ancalid', []);

        $subscriptionSource = 'calendars/userID/ancalid';
        $props = [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href($subscriptionSource, false),
            '{DAV:}displayname' => 'cal',
            '{http://apple.com/ns/ical/}refreshrate' => 'P1W',
            '{http://apple.com/ns/ical/}calendar-color' => '#FF00FFFF',
            '{http://calendarserver.org/ns/}subscribed-strip-todos' => true,
            '{http://calendarserver.org/ns/}subscribed-strip-attachments' => true,
        ];
        $subscriptionUri = 'sub1';
        $subscriptionPrincipal = 'principals/user1/userID';
        $id = $backend->createSubscription($subscriptionPrincipal, $subscriptionUri, $props);

        $subscribers = $backend->getSubscribers($subscriptionSource);

        $this->assertEquals(1, count($subscribers));
        $this->assertEquals($subscriptionPrincipal, $subscribers[0]['principaluri']);
        $this->assertEquals($subscriptionUri, $subscribers[0]['uri']);

        $backend->deleteCalendar($calendarId);

        $subscribersAfterCalDeletion = $backend->getSubscribers($subscriptionSource);
        $this->assertEquals(0, count($subscribersAfterCalDeletion));
    }

    function testSchedulingMethods() {
        $backend = $this->getBackend();

        $calData = "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n";

        $backend->createSchedulingObject(
            'principals/user1/userID',
            'schedule1.ics',
            $calData
        );

        $expected = [
            'calendardata' => $calData,
            'uri' => 'schedule1.ics',
            'etag' => '"' . md5($calData) . '"',
            'size' => strlen($calData)
        ];

        $result = $backend->getSchedulingObject('principals/user1/userID', 'schedule1.ics');
        foreach($expected as $k=>$v) {
            $this->assertArrayHasKey($k, $result);
            $this->assertEquals($v, $result[$k]);
        }

        $results = $backend->getSchedulingObjects('principals/user1/userID');

        $this->assertEquals(1, count($results));
        $result = $results[0];
        foreach($expected as $k=>$v) {
            $this->assertEquals($v, $result[$k]);
        }

        $backend->deleteSchedulingObject('principals/user1/userID', 'schedule1.ics');
        $result = $backend->getSchedulingObject('principals/user1/userID', 'schedule1.ics');

        $this->assertNull($result);
    }

    function testAUserHasOneInstanceOfACalendarHoweverManyTimesItIsShared() {
        $backend = $this->getBackend();
        $backend->createCalendar('principals/user1/userID', 'somerandomid', []);
        $calendar = $backend->getCalendarsForUser('principals/user1/userID')[0];
        $sharee = fn(string $href, int $access) => new Sharee([
            'href' => $href, 'principal' => 'principals/user2/userID', 'access' => $access
        ]);
        $accesses = fn() => array_map(fn($shared) => $shared['share-access'], $backend->getCalendarsForUser('principals/user2/userID'));
        $read = \Sabre\DAV\Sharing\Plugin::ACCESS_READ;
        $write = \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE;
        $none = \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS;

        $backend->updateInvites($calendar['id'], [
            $sharee('mailto:user2@example.org', $read), $sharee('mailto:user2@example.org', $read), $sharee('mailto:alias2@example.org', $read)
        ]);
        $this->assertSame([$read], $accesses());

        // Under another address of the same user, the share they have is updated
        $backend->updateInvites($calendar['id'], [$sharee('mailto:user2@example.org', $write)]);
        $this->assertSame([$write], $accesses());
        $this->assertCount(2, $backend->getInvites($calendar['id']));

        // An address replaced by another one, in either order
        $backend->updateInvites($calendar['id'], [$sharee('mailto:user2@example.org', $read), $sharee('mailto:alias2@example.org', $none)]);
        $this->assertSame([$read], $accesses());
        $this->assertSame('mailto:user2@example.org', $backend->getInvites($calendar['id'])[1]->href);

        $backend->updateInvites($calendar['id'], [$sharee('mailto:alias2@example.org', $none)]);
        $this->assertSame([], $accesses());
    }

    function testTheSharesAUserAlreadyHasSeveralTimesAreAllUpdatedAndRemoved() {
        $backend = $this->getBackend();
        $backend->createCalendar('principals/user1/userID', 'somerandomid', []);
        $calendar = $backend->getCalendarsForUser('principals/user1/userID')[0];
        $sharee = fn(string $href, int $access) => new Sharee([
            'href' => $href, 'principal' => 'principals/user2/userID', 'access' => $access
        ]);
        // Without the one of the owner
        $accesses = fn() => array_map(fn($invite) => $invite->access, array_slice($backend->getInvites($calendar['id']), 1));
        $read = \Sabre\DAV\Sharing\Plugin::ACCESS_READ;
        $write = \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE;
        $none = \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS;

        // As stored before a user had one share only: two addresses, the first one twice
        $store = function() use ($backend, $calendar, $sharee, $write) {
            $backend->updateInvites($calendar['id'], [$sharee('mailto:user2@example.org', $write)]);
            $instances = (new \MongoDB\Client(ESN_MONGO_SABREURI))->{ESN_MONGO_SABREDB}->calendarinstances;
            $instance = $instances->findOne(['share_href' => 'mailto:user2@example.org'], ['projection' => ['_id' => 0]]);
            foreach (['mailto:user2@example.org', 'mailto:alias2@example.org'] as $i => $href) {
                $instances->insertOne(['uri' => "copy$i", 'share_href' => $href] + (array) $instance);
            }
        };

        $store();
        $this->assertSame([$write, $write, $write], $accesses());
        $backend->updateInvites($calendar['id'], [$sharee('mailto:user2@example.org', $read), $sharee('mailto:alias2@example.org', $read)]);
        $this->assertSame([$read, $read, $read], $accesses());

        $backend->updateInvites($calendar['id'], [$sharee('mailto:user2@example.org', $none)]);
        $this->assertSame([$read], $accesses());
        $backend->updateInvites($calendar['id'], [$sharee('mailto:user2@example.org', $none)]);
        $this->assertSame([], $accesses());

        $store();
        $backend->updateInvites($calendar['id'], [$sharee('mailto:other2@example.org', $none)]);
        $this->assertSame([], $accesses());
    }

    function testARefusedSelfDelegationRemovesNoShare() {
        $backend = $this->getBackend();
        $backend->createCalendar('principals/user1/userID', 'somerandomid', []);
        $calendar = $backend->getCalendarsForUser('principals/user1/userID')[0];
        $sharee = fn(int $user, int $access) => new Sharee([
            'href' => "mailto:user$user@example.org", 'principal' => "principals/user$user/userID", 'access' => $access
        ]);
        $backend->updateInvites($calendar['id'], [$sharee(2, \Sabre\DAV\Sharing\Plugin::ACCESS_READ)]);

        try {
            $backend->updateInvites($calendar['id'], [
                $sharee(1, \Sabre\DAV\Sharing\Plugin::ACCESS_READ), $sharee(2, \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS)
            ]);
            $this->fail('The owner was made a sharee');
        } catch (\Sabre\DAV\Exception\BadRequest $e) {
        }
        $this->assertCount(1, $backend->getCalendarsForUser('principals/user2/userID'));
    }

    function testGetInvites() {
        $backend = $this->getBackend();
        $backend->createCalendar('principals/user1/userID', 'somerandomid', []);
        $calendar = $backend->getCalendarsForUser('principals/user1/userID')[0];
        $backend->updateInvites(
            $calendar['id'],
            [
                new Sharee([
                    'href'         => 'mailto:user2@example.org',
                    'principal'    => null,
                    'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                    'properties'   => ['{DAV:}displayname' => 'User 2'],
                ])
            ]
        );

        $result = $backend->getInvites($calendar['id']);

        $expected = [
            new Sharee([
                'href'         => 'principals/user1/userID',
                'principal'    => 'principals/user1/userID',
                'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED
            ])
        ];
        $this->assertEquals($expected, $result);
    }

    function testUpdateInvites() {
        $backend = $this->getBackend();

        // creating a new calendar
        $backend->createCalendar('principals/user1/userID', 'somerandomid', []);
        $calendar = $backend->getCalendarsForUser('principals/user1/userID')[0];
        $ownerSharee = new Sharee([
            'href'         => 'principals/user1/userID',
            'principal'    => 'principals/user1/userID',
            'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER,
            'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
        ]);

        // Add a new invite
        $backend->updateInvites(
            $calendar['id'],
            [
                new Sharee([
                    'href'         => 'mailto:user@example.org',
                    'principal'    => 'principals/user2/userID',
                    'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                    'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                    'properties'   => ['{DAV:}displayname' => 'User 2'],
                ])
            ]
        );
        $result = $backend->getInvites($calendar['id']);
        $expected = [
            $ownerSharee,
            new Sharee([
                'href'         => 'mailto:user@example.org',
                'principal'    => 'principals/user2/userID',
                'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                'properties'   => [
                    '{DAV:}displayname' => 'User 2',
                ],
            ])
        ];
        $this->assertEquals($expected, $result);

        // Checking calendar_instances too
        $expectedCalendar = [
            'id'                                     => 'foo',
            'principaluri'                           => 'principals/user2/userID',
            '{http://calendarserver.org/ns/}getctag' => 'http://sabre.io/ns/sync/1',
            '{http://sabredav.org/ns}sync-token'     => '1',
            'share-access'                           => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
            'read-only'                              => true,
            'share-resource-uri'                     => 'bar',
        ];
        $calendars = $backend->getCalendarsForUser('principals/user2/userID');
        foreach ($expectedCalendar as $k => $v) {
            if ($k == 'id') {
                $this->assertEquals($calendars[0][$k][0], $calendar['id'][0]);
            } else if ($k == 'share-resource-uri') {
                $this->assertEquals(strpos($calendars[0][$k], '/ns/share/'), 0);
            } else {
                $this->assertEquals(
                    $v,
                    $calendars[0][$k],
                    "Key " . $k . " in calendars array did not have the expected value."
                );
            }
        }

        // Updating an invite
        $backend->updateInvites(
            $calendar['id'],
            [
                new Sharee([
                    'href'         => 'mailto:user@example.org',
                    'principal'    => 'principals/user2/userID',
                    'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE,
                    'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                ])
            ]
        );
        $backend->saveCalendarInviteStatus($calendars[0]['id'], \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED);
        $result = $backend->getInvites($calendar['id']);
        $expected = [
            $ownerSharee,
            new Sharee([
                'href'         => 'mailto:user@example.org',
                'principal'    => 'principals/user2/userID',
                'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                'properties'   => [
                    '{DAV:}displayname' => 'User 2',
                ],
            ])
        ];
        $this->assertEquals($expected, $result);

        // Removing an invite
        $backend->updateInvites(
            $calendar['id'],
            [
                new Sharee([
                    'href'         => 'mailto:user@example.org',
                    'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS,
                ])
            ]
        );
        $result = $backend->getInvites($calendar['id']);
        $expected = [
            $ownerSharee
        ];
        $this->assertEquals($expected, $result);

        // Preventing the owner share from being removed
        $backend->updateInvites(
            $calendar['id'],
            [
                new Sharee([
                    'href'         => 'principals/user2/userID',
                    'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS,
                ])
            ]
        );
        $result = $backend->getInvites($calendar['id']);
        $expected = [
            new Sharee([
                'href'         => 'principals/user1/userID',
                'principal'    => 'principals/user1/userID',
                'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            ]),
        ];
        $this->assertEquals($expected, $result);
    }

    function testUpdateInvitesShouldRefuseOwnerAccessLevels() {
        $backend = $this->getBackend();

        $backend->createCalendar('principals/user1/userID', 'somerandomid', []);
        $ownerCalendar = $backend->getCalendarsForUser('principals/user1/userID')[0];

        foreach ([\Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER, \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED, 42] as $access) {
            try {
                $backend->updateInvites(
                    $ownerCalendar['id'],
                    [
                        new Sharee([
                            'href'         => 'mailto:user3@example.org',
                            'principal'    => 'principals/user3/userID',
                            'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                        ]),
                        new Sharee([
                            'href'         => 'mailto:user2@example.org',
                            'principal'    => 'principals/user2/userID',
                            'access'       => $access,
                        ])
                    ]
                );
                $this->fail('Access ' . $access . ' should have been refused');
            } catch (\Sabre\DAV\Exception\BadRequest $e) {
                // expected
            }

            $this->assertEquals([], $backend->getCalendarsForUser('principals/user2/userID'));
            $this->assertEquals([], $backend->getCalendarsForUser('principals/user3/userID'), 'nothing is written for the valid sharee either');
            $this->assertCount(1, $backend->getInvites($ownerCalendar['id']));
        }
    }

    function testDelegatedAdminCanKeepOwnDelegationWhenUpdatingInvites() {
        $backend = $this->getBackend();

        $backend->createCalendar('principals/user1/userID', 'somerandomid', []);
        $ownerCalendar = $backend->getCalendarsForUser('principals/user1/userID')[0];

        $backend->updateInvites(
            $ownerCalendar['id'],
            [
                new Sharee([
                    'href'         => 'mailto:user2@example.org',
                    'principal'    => 'principals/user2/userID',
                    'access'       => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
                    'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                ])
            ]
        );

        $delegatedCalendar = $backend->getCalendarsForUser('principals/user2/userID')[0];

        $backend->updateInvites(
            $delegatedCalendar['id'],
            [
                new Sharee([
                    'href'         => 'mailto:user3@example.org',
                    'principal'    => 'principals/user3/userID',
                    'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                    'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                ]),
                new Sharee([
                    'href'         => 'mailto:user2@example.org',
                    'principal'    => 'principals/user2/userID',
                    'access'       => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
                    'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                ])
            ]
        );

        $result = $backend->getInvites($ownerCalendar['id']);

        $this->assertEquals([
            new Sharee([
                'href'         => 'principals/user1/userID',
                'principal'    => 'principals/user1/userID',
                'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            ]),
            new Sharee([
                'href'         => 'mailto:user2@example.org',
                'principal'    => 'principals/user2/userID',
                'access'       => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            ]),
            new Sharee([
                'href'         => 'mailto:user3@example.org',
                'principal'    => 'principals/user3/userID',
                'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            ])
        ], $result);
    }

    function testGetCalendarWithNoPublicRight() {
        $publicRight = 'my public right';
        $backend = $this->getBackend();

        $newId = $backend->createCalendar('principals/user2/userID','somerandomid',array());

        $this->assertEquals('', $backend->getCalendarPublicRight($newId));
    }

    function testSetCalendarPublicRight() {
        $publicRight = 'my public right';
        $backend = $this->getBackend();
        $calendarInfo = [];
        $calendarInfo['principaluri'] = 'principals/user2/userID';
        $calendarInfo['uri'] = 'somerandomid';

        $newId = $backend->createCalendar($calendarInfo['principaluri'] ,$calendarInfo['uri'], array());
        $backend->saveCalendarPublicRight($newId, $publicRight, $calendarInfo);

        $this->assertEquals($publicRight, $backend->getCalendarPublicRight($newId));
    }

    function testUpdateCalendarPublicRight() {
        $publicRight = 'my public right';
        $backend = $this->getBackend();
        $calendarInfo = [];
        $calendarInfo['principaluri'] = 'principals/user2/userID';
        $calendarInfo['uri'] = 'somerandomid';

        $newId = $backend->createCalendar($calendarInfo['principaluri'] ,$calendarInfo['uri'], array());
        $backend->saveCalendarPublicRight($newId, $publicRight, $calendarInfo);

        $this->assertEquals($publicRight, $backend->getCalendarPublicRight($newId));

        $newPublicRight = 'my new public right';
        $backend->saveCalendarPublicRight($newId, $newPublicRight, $calendarInfo);

        $this->assertEquals($newPublicRight, $backend->getCalendarPublicRight($newId));
    }

    function testRemoveCalendarPublicRight() {
        $publicRight = 'my public right';
        $backend = $this->getBackend();
        $calendarInfo = [];
        $calendarInfo['principaluri'] = 'principals/user2/userID';
        $calendarInfo['uri'] = 'somerandomid';

        $newId = $backend->createCalendar($calendarInfo['principaluri'] ,$calendarInfo['uri'], array());
        $backend->saveCalendarPublicRight($newId, $publicRight, $calendarInfo);

        $this->assertEquals($publicRight, $backend->getCalendarPublicRight($newId));

        $backend->saveCalendarPublicRight($newId, null, $calendarInfo);

        $this->assertEquals('', $backend->getCalendarPublicRight($newId));
    }

    function testUnpublishingDeletesSubscriptionsWhateverTheSlashesOfTheirSource() {
        $backend = $this->getBackend();
        $calendarInfo = ['principaluri' => 'principals/users/userID', 'uri' => 'published'];
        $calendarId = $backend->createCalendar($calendarInfo['principaluri'], $calendarInfo['uri'], []);
        $backend->saveCalendarPublicRight($calendarId, '{DAV:}read', $calendarInfo);
        $sources = ['calendars/userID/published', '/calendars/userID/published', 'calendars/userID/published/', '/calendars/userID/published/'];
        foreach ($sources as $index => $source) {
            $backend->createSubscription('principals/users/subscriber', 'sub' . $index, [
                '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href($source, false)
            ]);
        }
        $backend->createSubscription('principals/users/subscriber', 'other', [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('calendars/userID/published2', false)
        ]);
        $this->assertCount(4, $backend->getSubscribers('calendars/userID/published'));

        $backend->saveCalendarPublicRight($calendarId, null, $calendarInfo);

        $remaining = $backend->getSubscriptionsForUser('principals/users/subscriber');
        $this->assertEquals(['other'], array_column($remaining, 'uri'));
    }

    function testUnpublishingThroughADelegatedInstanceDeletesTheSubscriptionsToTheOwnersInstance() {
        $backend = $this->getBackend();
        $calendarId = $backend->createCalendar('principals/users/owner', 'published', []);
        $backend->updateInvites($calendarId, [
            new Sharee([
                'href'         => 'mailto:delegate@example.org',
                'principal'    => 'principals/users/delegate',
                'access'       => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            ])
        ]);
        $delegatedInstance = $backend->getCalendarsForUser('principals/users/delegate')[0];
        $backend->saveCalendarPublicRight($calendarId, '{DAV:}read', ['principaluri' => 'principals/users/owner', 'uri' => 'published']);
        $backend->createSubscription('principals/users/subscriber', 'sub', [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('calendars/owner/published', false)
        ]);

        $backend->saveCalendarPublicRight($delegatedInstance['id'], null, [
            'principaluri' => $delegatedInstance['principaluri'],
            'uri' => $delegatedInstance['uri'],
        ]);

        $this->assertEmpty($backend->getSubscriptionsForUser('principals/users/subscriber'));
    }

    function testSetCalendarPublicRightWithWrongAttribute() {
        $backend = $this->getBackend();
        try {
            $backend->saveCalendarPublicRight(null, '', []);
        } catch(\Exception $exception) {
            $this->assertTrue($exception instanceof \LogicException);
            $this->assertEquals($exception->getMessage(), 'The value passed to $calendarId is expected to be an array with a calendarId and an instanceId');
        }
    }
}
