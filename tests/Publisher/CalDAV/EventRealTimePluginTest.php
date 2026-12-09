<?php
namespace ESN\Publisher\CalDAV;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\ServerPlugin;

require_once ESN_TEST_BASE . '/CalDAV/MockUtils.php';
require_once ESN_TEST_BASE . '/Sabre/HTTP/ResponseMock.php';
require_once ESN_TEST_BASE . '/Sabre/HTTP/SapiMock.php';
require_once ESN_TEST_BASE . '/Sabre/DAVACL/PrincipalBackend/Mock.php';
require_once ESN_TEST_BASE . '/Sabre/CalDAV/Backend/Mock.php';
require_once ESN_TEST_BASE . '/Sabre/CardDAV/Backend/Mock.php';
require_once ESN_TEST_BASE . '/Sabre/DAVServerTestBase.php';
require_once ESN_TEST_BASE . '/Sabre/DAV/Auth/Backend/Mock.php';

#[\AllowDynamicProperties]
class EventRealTimePluginTest extends \PHPUnit\Framework\TestCase {

    const PATH = "calendars/456456/123123/uid.ics";
    const DOMAIN_ID = '54b64eadf6d7d8e41d263e7a';
    const PARENT = 'calendars/456456/123123';
    const ETAG = 'The etag';
    const SYNC_TOKEN = '42';

    protected $caldavCalendar = array(
        '{DAV:}displayname' => 'Calendar',
        '{urn:ietf:params:xml:ns:caldav}calendar-description' => 'description',
        '{http://apple.com/ns/ical/}calendar-color' => '#0190FFFF',
        '{http://apple.com/ns/ical/}calendar-order' => '2',
        'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
        'uri' => 'calendar1',
    );

    protected $caldavCalendarUser2 = array(
        '{DAV:}displayname' => 'Calendar',
        '{urn:ietf:params:xml:ns:caldav}calendar-description' => 'description',
        '{http://apple.com/ns/ical/}calendar-color' => '#0190FFFF',
        '{http://apple.com/ns/ical/}calendar-order' => '2',
        'principaluri' => 'principals/resources/54b64eadf6d7d8e41d263e0e',
        'uri' => 'calendar2',
    );

    private $icalData;

    private function prepare() {
        $mcesn = new \MongoDB\Client(ESN_MONGO_ESNURI);
        $this->esndb = $mcesn->{ESN_MONGO_ESNDB};

        $mcsabre = new \MongoDB\Client(ESN_MONGO_SABREURI);
        $this->sabredb = $mcsabre->{ESN_MONGO_SABREDB};

        $this->sabredb->drop();
        $this->esndb->drop();

        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID),
            'name' => 'example.com'
        ]);
        $this->esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId('54b64eadf6d7d8e41d263e0f'),
            'firstname' => 'Roberto',
            'lastname' => 'Carlos',
            'accounts' => [
                [
                    'type' => 'email',
                    'emails' => [
                    'robertocarlos@realmadrid.com'
                    ]
                ]
            ],
            'domains' => [['domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)]]
        ]);
        $this->esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId('54b64eadf6d7d8e41d263e0e'),
            'type' => 'calendar',
            'name' => 'cal resource',
            'domain' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)
        ]);

        $this->ical = join("\r\n", [
            'BEGIN:VCALENDAR',
            'BEGIN:VEVENT',
            'UID:daab17fe-fac4-4946-9105-0f2cdb30f5ab',
            'SUMMARY:Hello',
            'DTSTART:20150228T030000Z',
            'DTEND:20150228T040000Z',
            'END:VEVENT',
            'END:VCALENDAR',
            '']);

        $this->icalRec = join("\r\n", [
            'BEGIN:VCALENDAR',
            'BEGIN:VEVENT',
            'UID:e5f6e3cd-90e5-46fe-9c5a-f9aaa1aa1550',
            'DTSTART:20180305T120000Z',
            'DTEND:20180305T130000Z',
            'SUMMARY:Lunch',
            'RRULE:FREQ=DAILY;COUNT=8',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'UID:e5f6e3cd-90e5-46fe-9c5a-f9aaa1aa1550',
            'DTSTART:20180306T120000Z',
            'DTEND:20180306T140000Z',
            'SUMMARY:Lunch',
            'RECURRENCE-ID:20180306T120000Z',
            'END:VEVENT',
            'END:VCALENDAR',
            '']);

        $authTenant = new \ESN\Utils\AuthTenant('54b64eadf6d7d8e41d263e0f', self::DOMAIN_ID);
        $this->principalBackend = new \ESN\DAVACL\PrincipalBackend\Mongo($this->esndb, $authTenant);
        $this->caldavBackend = new \ESN\CalDAV\Backend\Mongo($this->sabredb);
        $this->carddavBackend = new \ESN\CardDAV\Backend\Mongo($this->sabredb);
        $this->tree[] = new \Sabre\DAV\SimpleCollection('principals', [
          new \Sabre\CalDAV\Principal\Collection($this->principalBackend, 'principals/users'),
          new \Sabre\CalDAV\Principal\Collection($this->principalBackend, 'principals/resources'),
          new \Sabre\CalDAV\Principal\Collection($this->principalBackend, 'principals/domains')
        ]);
        $calendarRoot = new \ESN\CalDAV\CalendarRoot(
            $this->principalBackend,
            $this->caldavBackend,
            $this->esndb
        );
        $calendarRoot->setAuthTenant($authTenant);
        $this->tree[] = $calendarRoot;

        $this->server = new \Sabre\DAV\Server($this->tree);
        $this->server->sapi = new \Sabre\HTTP\SapiMock();
        $this->server->debugExceptions = true;

        $caldavPlugin = new \ESN\CalDAV\Plugin();
        $this->server->addPlugin($caldavPlugin);

        $this->server->addPlugin(new \Sabre\DAV\Sharing\Plugin());
        $this->server->addPlugin(new \Sabre\CalDAV\SharingPlugin());

        $authBackend = new \Sabre\DAV\Auth\Backend\Mock();
        $authBackend->setPrincipal('principals/users/54b64eadf6d7d8e41d263e0f');
        $authPlugin = new \Sabre\DAV\Auth\Plugin($authBackend);
        $this->server->addPlugin($authPlugin);

        $aclPlugin = new \Sabre\DAVACL\Plugin();
        $aclPlugin->principalCollectionSet = ['principals', 'principals/users', 'principals/resources'];
        $this->server->addPlugin($aclPlugin);

        $this->caldavSchedulePlugin = new \ESN\CalDAV\Schedule\Plugin();
        $this->server->addPlugin($this->caldavSchedulePlugin);

        $this->cal = $this->caldavCalendar;
        $this->cal['id'] = $this->caldavBackend->createCalendar($this->cal['principaluri'], $this->cal['uri'], $this->cal);
        $this->caldavBackend->createCalendarObject($this->cal['id'], 'simple.ics', $this->ical);
        $this->caldavBackend->createCalendarObject($this->cal['id'], 'rec.ics', $this->icalRec);

        $this->calUser2 = $this->caldavCalendarUser2;
        $this->calUser2['id'] = $this->caldavBackend->createCalendar($this->calUser2['principaluri'], $this->calUser2['uri'], $this->calUser2);
        $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'simple.ics', $this->ical);

        $this->server->exec();
    }

    private function getPlugin($server = null) {
        $plugin = new EventRealTimePluginMock($server, new \ESN\CalDAV\CalDAVBackendMock());
        $server = $plugin->getServer();
        $this->mockTree($server);
        $this->icalData = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:a18225bc-3bfb-4e2a-a5f1-711c8d9cf531\r\nTRANSP:OPAQUE\r\nDTSTART;TZID=Europe/Berlin:20160209T113000\r\nDTEND;TZID=Europe/Berlin:20160209T140000\r\nSUMMARY:test\r\nORGANIZER;CN=admin admin:mailto:admin@open-paas.org\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        return $plugin;
    }

    private function mockTree($server) {
        $server->tree = $this->getMockBuilder('\Sabre\DAV\Tree')->disableOriginalConstructor()->getMock();
        $server->tree->expects($this->any())->method('nodeExists')
            ->with($this->logicalOr('/'.self::PATH, '/'.self::PARENT))
            ->willReturn(true);

        $nodeMock = $this->getMockBuilder('\Sabre\DAV\File')->getMock();
        $nodeMock->expects($this->any())->method('getETag')->willReturn(self::ETAG);

        $calendarMock = $this->createStub(\Sabre\CalDAV\Calendar::class);
        $calendarMock->method('getSyncToken')->willReturn(self::SYNC_TOKEN);

        $server->tree->expects($this->any())->method('getNodeForPath')
            ->willReturnCallback(fn($path) => trim($path, '/') === self::PARENT ? $calendarMock : $nodeMock);
    }

    function testCreateFileNonCalendarHome() {
        $plugin = $this->getPlugin();
        $server = $plugin->getServer();
        $client = $plugin->getClient();

        $modified = false;
        $parent = new \Sabre\DAV\SimpleCollection("root", []);

        $this->assertTrue($server->emit('beforeCreateFile', ["test", &$this->icalData, $parent, &$modified]));
        $this->assertTrue($server->emit('afterCreateFile', ["test", $parent]));
        $this->assertNull($client->message);
    }

    function testCreateFileEvent() {
        $parent = $this->sharedCalendar();
        $server = new \Sabre\DAV\Server([
            new \Sabre\DAV\SimpleCollection("calendars", [
                $parent
            ])
        ]);

        $plugin = $this->getPlugin($server);
        $client = $plugin->getClient();
        $ical = self::withAlarm($this->icalData);

        $this->assertTrue($server->emit('beforeCreateFile', ["calendars/456456/123123/uid.ics", &$ical, $parent, &$modified]));
        $this->assertTrue($server->emit('afterCreateFile', ["/calendars/456456/123123/uid.ics", $parent]));
        $this->assertSame('calendar:event:alarm:created', $client->topic);
    }

    function testCreateFileEventWithoutAlarmPublishesNoAlarmMessage() {
        $parent = $this->sharedCalendar();
        $server = new \Sabre\DAV\Server([
            new \Sabre\DAV\SimpleCollection("calendars", [
                $parent
            ])
        ]);

        $plugin = $this->getPlugin($server);
        $client = $plugin->getClient();

        $this->assertTrue($server->emit('beforeCreateFile', ["calendars/456456/123123/uid.ics", &$this->icalData, $parent, &$modified]));
        $this->assertTrue($server->emit('afterCreateFile', ["/calendars/456456/123123/uid.ics", $parent]));
        $this->assertNull($client->message);
    }

    #[DataProvider('alarmPublications')]
    function testAlarmMessageIsOnlyPublishedForObjectsThatHaveOrHadAnAlarm(string $action, string $ical, ?string $oldIcal, array $expectedTopics) {
        $plugin = $this->getPlugin();
        $oldEvent = $oldIcal === null ? null : \Sabre\VObject\Reader::read($oldIcal);

        $plugin->addSharedUsers($action, $this->sharedCalendar(), self::PATH, $ical, $oldEvent);

        $this->assertSame($expectedTopics, $this->alarmTopics($plugin));
    }

    static function alarmPublications(): array {
        $plain = self::event('alarm-uid');
        $alarm = self::withAlarm($plain);
        $overrideAlarm = self::recurringEventWithAlarmOnOverride();
        $otherUidAlarm = self::withAlarm(self::event('other-uid'));

        return [
            'created without alarm' => ['CREATED', $plain, null, []],
            'created with alarm' => ['CREATED', $alarm, null, ['calendar:event:alarm:created']],
            'created with alarm on a recurrence override' => ['CREATED', $overrideAlarm, null, ['calendar:event:alarm:created']],
            'updated without alarm before nor after' => ['UPDATED', $plain, $plain, []],
            'updated, alarm added' => ['UPDATED', $alarm, $plain, ['calendar:event:alarm:updated']],
            'updated, alarm removed' => ['UPDATED', $plain, $alarm, ['calendar:event:alarm:updated']],
            'updated, alarm removed from a recurrence override' => ['UPDATED', $plain, $overrideAlarm, ['calendar:event:alarm:updated']],
            'deleted without alarm' => ['DELETED', $plain, null, []],
            'deleted with alarm' => ['DELETED', $alarm, null, ['calendar:event:alarm:deleted']],
            'uid changed, previous without alarm' => ['UPDATED', $otherUidAlarm, $plain, ['calendar:event:alarm:updated']],
            'uid changed, previous with alarm' => ['UPDATED', self::event('other-uid'), $alarm, ['calendar:event:alarm:cancel', 'calendar:event:alarm:updated']],
        ];
    }

    private function sharedCalendar(): \ESN\CalDAV\SharedCalendar {
        $calendarInfo = [
            'uri' => 'calendars/456456/123123',
            'id' => '123123',
            'principaluri' => 'principals/users/456456'
        ];

        return new \ESN\CalDAV\SharedCalendar(new \Sabre\CalDAV\SharedCalendar(new \ESN\CalDAV\CalDAVBackendMock(), $calendarInfo));
    }

    private function alarmTopics(EventRealTimePlugin $plugin): array {
        return array_values(array_filter(
            array_column($plugin->getMessages(), 'topic'),
            fn($topic) => str_starts_with($topic, 'calendar:event:alarm:')
        ));
    }

    private static function event(string $uid): string {
        return "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTART:20160209T113000Z\r\nDTEND:20160209T140000Z\r\nSUMMARY:test\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private static function withAlarm(string $ical): string {
        return preg_replace('/END:VEVENT/', self::valarm() . 'END:VEVENT', $ical, 1);
    }

    private static function valarm(): string {
        return "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT15M\r\nDESCRIPTION:Reminder\r\nEND:VALARM\r\n";
    }

    private static function recurringEventWithAlarmOnOverride(): string {
        return join("\r\n", [
            'BEGIN:VCALENDAR',
            'BEGIN:VEVENT',
            'UID:alarm-uid',
            'DTSTART:20180305T120000Z',
            'DTEND:20180305T130000Z',
            'RRULE:FREQ=DAILY;COUNT=8',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'UID:alarm-uid',
            'RECURRENCE-ID:20180306T120000Z',
            'DTSTART:20180306T120000Z',
            'DTEND:20180306T140000Z',
            trim(self::valarm()),
            'END:VEVENT',
            'END:VCALENDAR',
            '']);
    }

    function testUnbindNonCalendarObject() {
        $data = "BEGIN:VCALENDAR";

        $parent = new \Sabre\DAV\SimpleFile("filename", "contents");
        $server = new \Sabre\DAV\Server([
            new \Sabre\DAV\SimpleCollection("calendars", [
                new \Sabre\DAV\SimpleCollection("123123", [
                    new \Sabre\DAV\SimpleFile("uid.ics", "content")
                ])
            ])
        ]);

        $plugin = $this->getPlugin($server);
        $client = $plugin->getClient();
        $this->assertTrue($server->emit('beforeUnbind', [self::PATH]));
        $this->assertTrue($server->emit('afterUnbind', [self::PATH]));
        $this->assertNull($client->message);
    }

    function testItipDoSendMessageIfScheduleFail() {
        $plugin = $this->getMockBuilder(EventRealTimePlugin::class)
            ->onlyMethods(['publishMessages'])
            ->setConstructorArgs(['', new \ESN\CalDAV\CalDAVBackendMock()])
            ->getMock();
        $plugin->expects($this->never())->method('publishMessages');

        $message = new \Sabre\VObject\ITip\Message();
        $message->scheduleStatus = EventRealTimePlugin::SCHEDSTAT_FAIL_TEMPORARY;

        $plugin->itip($message);
    }

    #[DataProvider('failedDeliveryStatuses')]
    function testItipDoesNotPublishAfterAFailedLocalDelivery(string $status) {
        $plugin = $this->getMockBuilder(EventRealTimePlugin::class)
            ->onlyMethods(['publishMessages'])
            ->setConstructorArgs(['', new \ESN\CalDAV\CalDAVBackendMock()])
            ->getMock();
        $plugin->expects($this->never())->method('publishMessages');

        $message = new \Sabre\VObject\ITip\Message();
        $message->scheduleStatus = $status;

        $plugin->itip($message);
    }

    static function failedDeliveryStatuses(): array {
        return [
            ['1.0'],
            ['5.2;Could not find local inbox'],
            ['5.2;Could not locate a calendar-home-set'],
            ['5.2;Could not find a schedule-default-calendar-URL property'],
            ["5.0;iTip message was not processed by the server, likely because we didn't understand it."],
            ['5.0;Scheduling recipient lookup failed'],
            ['5.0;Scheduling reply lookup failed'],
            ['3.7;Could not find principal.'],
            ['3.8;insufficient privileges: schedule-deliver-invite is required on the recipient schedule inbox.'],
        ];
    }

    #[DataProvider('deliveredStatuses')]
    function testSuccessfulLocalDeliveryIsNotTreatedAsPendingOrFailed(?string $status) {
        $plugin = new EventRealTimePlugin('', new \ESN\CalDAV\CalDAVBackendMock());
        $method = new \ReflectionMethod($plugin, 'hasPendingOrFailedScheduleStatus');
        $method->setAccessible(true);

        $message = new \Sabre\VObject\ITip\Message();
        $message->scheduleStatus = $status;

        $this->assertFalse($method->invoke($plugin, $message));
    }

    static function deliveredStatuses(): array {
        return [
            ['1.2;Message delivered locally'],
            [null],
        ];
    }

    #[DataProvider('deliveredEventUids')]
    function testItipPublishesTheStoredObjectPath(string $method, string $payloadUid, string $eventUid, bool $resource = false) {
        $this->prepare();
        $ical = str_replace('daab17fe-fac4-4946-9105-0f2cdb30f5ab', $eventUid, $this->ical);
        $calendar = $resource ? $this->calUser2 : $this->cal;
        $this->caldavBackend->updateCalendarObject($calendar['id'], 'simple.ics', $ical);

        $recipient = $resource ? 'mailto:54b64eadf6d7d8e41d263e0e@example.com' : 'mailto:robertocarlos@realmadrid.com';
        $messages = $this->publishItip($method, $payloadUid, $ical, false, $recipient);

        $this->assertNotEmpty($messages);
        $this->assertContains('calendar:event:' . strtolower($method), array_column($messages, 'topic'));
        if ($resource) {
            $this->assertContains('resource:calendar:event:created', array_column($messages, 'topic'));
        }
        foreach ($messages as $message) {
            $this->assertSame('/calendars/' . basename($calendar['principaluri']) . '/' . $calendar['uri'] . '/simple.ics', $message['data']['eventPath']);
            $this->assertSame($ical, $message['data']['rawEvent'] ?? $message['data']['ics']);
            if ($message['topic'] === 'resource:calendar:event:created') {
                $this->assertSame('simple.ics', $message['data']['eventId']);
            }
        }
    }

    static function deliveredEventUids(): array {
        $uid = 'daab17fe-fac4-4946-9105-0f2cdb30f5ab';
        return [
            'REQUEST with an unrelated filename' => ['REQUEST', $uid, $uid],
            'REPLY with an unrelated filename' => ['REPLY', $uid, $uid],
            'CANCEL with an unrelated filename' => ['CANCEL', $uid, $uid],
            'UID containing slashes' => ['REQUEST', '../other/evt-1', '../other/evt-1'],
            'payload UID containing slashes' => ['REQUEST', '../other/evt-1', $uid],
            'payload UID with a leading slash' => ['REQUEST', '/x', $uid],
            'payload UID with an encoded slash' => ['REQUEST', 'private%2F1', $uid],
            'another payload UID' => ['REQUEST', 'other-uid', $uid],
            'resource with another payload UID' => ['REQUEST', 'private%2F1', $uid, true],
        ];
    }

    function testItipPublishesThePathCreatedByLocalDelivery() {
        $this->prepare();
        $uid = '../other/new-event';
        $ical = str_replace('daab17fe-fac4-4946-9105-0f2cdb30f5ab', $uid, $this->ical);
        $ical = str_replace('END:VEVENT', "ORGANIZER:mailto:org@external.example\r\nATTENDEE:mailto:robertocarlos@realmadrid.com\r\nEND:VEVENT", $ical);

        $messages = $this->publishItip('REQUEST', $uid, $ical, true);

        $this->assertNotEmpty($messages);
        $paths = array_unique(array_column(array_column($messages, 'data'), 'eventPath'));
        $this->assertCount(1, $paths);
        $path = reset($paths);
        $this->assertMatchesRegularExpression('#^/calendars/54b64eadf6d7d8e41d263e0f/[^/]+/sabredav-[^/]+\.ics$#', $path);
        $stored = \Sabre\VObject\Reader::read($this->server->tree->getNodeForPath($path)->get());
        $this->assertSame($uid, (string) $stored->VEVENT->UID);
    }

    function testItipDoesNotPublishWhenTheCalendarDisappearsAfterLookup() {
        $this->prepare();
        $tree = $this->server->tree;
        $this->server->tree = $this->createMock(\Sabre\DAV\Tree::class);
        $this->server->tree->expects($this->atLeastOnce())->method('getNodeForPath')->willReturnCallback(function($path) use ($tree) {
            if ($path === 'calendars/54b64eadf6d7d8e41d263e0f/calendar1') {
                throw new \Sabre\DAV\Exception\NotFound('Calendar removed after delivery');
            }
            return $tree->getNodeForPath($path);
        });

        $this->assertSame([], $this->publishItip('REQUEST', 'daab17fe-fac4-4946-9105-0f2cdb30f5ab', $this->ical));
    }

    #[DataProvider('deliveriesWithoutStoredObjects')]
    function testItipWithoutAStoredObjectPublishesNothing(string $method, string $uid) {
        $this->prepare();
        $ical = str_replace('daab17fe-fac4-4946-9105-0f2cdb30f5ab', $uid, $this->ical);

        $this->assertSame([], $this->publishItip($method, $uid, $ical));
    }

    static function deliveriesWithoutStoredObjects(): array {
        return [
            'REQUEST did not create an object' => ['REQUEST', 'missing'],
            'REPLY to an unknown event' => ['REPLY', 'missing'],
            'CANCEL of an unknown event' => ['CANCEL', 'missing'],
            'missing UID containing slashes' => ['REQUEST', '../other/evt-1'],
        ];
    }

    private function publishItip(string $method, string $uid, string $ical, bool $deliver = false, string $recipient = 'mailto:robertocarlos@realmadrid.com'): array {
        $messages = [];
        $client = $this->createStub(\ESN\Publisher\Publisher::class);
        $client->method('publish')->willReturnCallback(function($topic, $payload) use (&$messages) {
            $messages[] = ['topic' => $topic, 'data' => json_decode($payload, true, 512, JSON_THROW_ON_ERROR)];
        });
        $plugin = new EventRealTimePlugin($client, $this->caldavBackend);
        $plugin->initialize($this->server);

        $message = new \Sabre\VObject\ITip\Message();
        $message->component = 'VEVENT';
        $message->method = $method;
        $message->uid = $uid;
        $message->sender = 'mailto:org@external.example';
        $message->recipient = $recipient;
        $message->scheduleStatus = '1.2;Message delivered locally';
        $message->significantChange = true;
        $message->message = \Sabre\VObject\Reader::read($ical);

        if ($deliver) {
            $this->caldavSchedulePlugin->scheduleLocalDelivery($message);
            $this->assertSame('1.2;Message delivered locally', $message->scheduleStatus);
        }
        $plugin->itip($message);

        return $messages;
    }

    function testItipDelegateToScheduleAndPublishMessage() {
        $plugin = $this->getMockBuilder(EventRealTimePlugin::class)
            ->onlyMethods(['schedule', 'publishMessages'])
            ->setConstructorArgs(['', new \ESN\CalDAV\CalDAVBackendMock()])
            ->getMock();
        $plugin->expects($this->once())->method('schedule')->willReturnCallback(function($message) {
            $this->assertInstanceOf(\Sabre\VObject\ITip\Message::class, $message);

            return $message;
        });
        $plugin->expects($this->once())->method('publishMessages');

        $plugin->itip(new \Sabre\VObject\ITip\Message());
    }

    function testNoResourceCreationMessageWhenNoSignificantChange() {
        $this->prepare();

        $plugin = $this->getMockBuilder(EventRealTimePluginMock::class)
            ->onlyMethods(['notifyInvites', 'createMessage'])
            ->setConstructorArgs([$this->server,  $this->caldavBackend])
            ->getMock();

        // With fix for #215, no messages should be created when sender == recipient
        // This test now verifies that createMessage is never called for self-invitations
        $plugin->expects($this->never())
            ->method('createMessage');

        $message = new \Sabre\VObject\ITip\Message();
        $message->method = 'REQUEST';
        $message->significantChange = false;
        $message->recipient = 'mailto:54b64eadf6d7d8e41d263e0e@example.com';
        $message->sender = 'mailto:54b64eadf6d7d8e41d263e0e@example.com';
        $message->uid = "daab17fe-fac4-4946-9105-0f2cdb30f5ab";

        $result = $plugin->itip($message);

        // Verify that schedule returns without processing
        $this->assertTrue(true); // Explicit assertion to avoid risky test warning
    }

    #[DataProvider('resourceReplyAttendees')]
    function testResourceReplyIsReadLeniently(string $vevent, array $expectedTopics) {
        $this->assertSame($expectedTopics, $this->resourceReplyTopics($vevent, $vevent));
    }

    #[DataProvider('forgedResourceReplies')]
    function testResourceReplyStatusComesFromTheResourcesOwnCopy(string $storedVevent, string $replyVevent, array $expectedTopics) {
        $this->assertSame($expectedTopics, $this->resourceReplyTopics($storedVevent, $replyVevent));
    }

    static function forgedResourceReplies(): array {
        $vevent = fn(string $partstat, string $extra = '') => "BEGIN:VEVENT\r\nUID:daab17fe-fac4-4946-9105-0f2cdb30f5ab\r\nDTSTAMP:20260101T090000Z\r\n$extra"
            . "ORGANIZER:mailto:robertocarlos@realmadrid.com\r\nATTENDEE;PARTSTAT=$partstat:mailto:room@example.com\r\nEND:VEVENT";
        $override = "RECURRENCE-ID:20260302T090000Z\r\n";

        return [
            'accepted while the resource has not answered' => [$vevent('NEEDS-ACTION'), $vevent('ACCEPTED'), []],
            'declined while the resource accepted' => [$vevent('ACCEPTED'), $vevent('DECLINED'), ['resource:calendar:event:accepted']],
            'occurrence the resource declined' => [
                $vevent('ACCEPTED', "RRULE:FREQ=DAILY\r\n") . "\r\n" . $vevent('DECLINED', $override),
                $vevent('ACCEPTED', $override),
                ['resource:calendar:event:declined'],
            ],
            'occurrence the resource excluded' => [
                $vevent('ACCEPTED', "RRULE:FREQ=DAILY\r\nEXDATE:20260302T090000Z\r\n"),
                $vevent('ACCEPTED', $override),
                ['resource:calendar:event:declined'],
            ],
            'occurrence without an override falls back to the master' => [
                $vevent('NEEDS-ACTION', "RRULE:FREQ=DAILY\r\n"),
                $vevent('ACCEPTED', $override),
                [],
            ],
        ];
    }

    /**
     * The vobject fork throws Error or TypeError on some unparsable data, not only ParseException:
     * no status is published for a stored copy that cannot be read.
     */
    function testResourceReplyIsNotPublishedWhenParsingTheResourcesOwnCopyThrowsAnError() {
        $vevent = "BEGIN:VEVENT\r\nUID:daab17fe-fac4-4946-9105-0f2cdb30f5ab\r\nDTSTAMP:20260101T090000Z\r\n"
            . "ORGANIZER:mailto:robertocarlos@realmadrid.com\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:room@example.com\r\nEND:VEVENT";
        $cache = $this->getMockBuilder(\ESN\Utils\VObjectCache::class)->onlyMethods(['read'])->getMock();
        $cache->method('read')->willReturnCallback(fn($data) => is_string($data) && str_contains($data, 'X-PARSER-ERROR')
            ? throw new \TypeError('parser failure')
            : (new \ESN\Utils\VObjectCache())->read($data));

        $this->assertSame([], $this->resourceReplyTopics(str_replace('END:VEVENT', "X-PARSER-ERROR:1\r\nEND:VEVENT", $vevent), $vevent, $cache));
    }

    private function resourceReplyTopics(string $storedVevent, string $replyVevent, ?\ESN\Utils\VObjectCache $cache = null): array {
        $this->prepare();
        if ($cache) {
            $this->server->addPlugin(new \ESN\DAV\VObjectCachePlugin($cache));
        }
        // The resource's own copy, which only its administrators write: it must be storable.
        if (str_contains($storedVevent, 'BEGIN:VEVENT')) {
            $storedVevent = str_replace("DTSTAMP:20260101T090000Z\r\n", "DTSTAMP:20260101T090000Z\r\nDTSTART:20260302T090000Z\r\n", $storedVevent);
            $this->caldavBackend->updateCalendarObject($this->calUser2['id'], 'simple.ics',
                "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n$storedVevent\r\nEND:VCALENDAR\r\n");
        }

        $plugin = $this->getMockBuilder(EventRealTimePluginMock::class)
            ->onlyMethods(['createMessage'])
            ->setConstructorArgs([$this->server, $this->caldavBackend])
            ->getMock();
        $publishedTopics = [];
        $plugin->method('createMessage')->willReturnCallback(function($topic) use (&$publishedTopics) {
            $publishedTopics[] = $topic;
        });

        $message = new \Sabre\VObject\ITip\Message();
        $message->method = 'REPLY';
        $message->uid = 'daab17fe-fac4-4946-9105-0f2cdb30f5ab';
        $message->sender = 'mailto:room@example.com';
        $message->recipient = 'mailto:robertocarlos@realmadrid.com';
        $message->message = \Sabre\VObject\Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REPLY\r\n$replyVevent\r\nEND:VCALENDAR\r\n");

        // Handed over by a client: every field of the REPLY is the client's
        $this->server->httpRequest = new \Sabre\HTTP\Request('POST', '/itip');
        $notifyResourceReplyStatus = new \ReflectionMethod(EventRealTimePlugin::class, 'notifyResourceReplyStatus');
        $notified = $notifyResourceReplyStatus->invoke($plugin, $message, $this->calUser2['principaluri']);

        $this->assertTrue($notified);
        return $publishedTopics;
    }

    static function resourceReplyAttendees(): array {
        $vevent = fn(string $attendee) => "BEGIN:VEVENT\r\nUID:daab17fe-fac4-4946-9105-0f2cdb30f5ab\r\nDTSTAMP:20260101T090000Z\r\n"
            . "ORGANIZER:mailto:robertocarlos@realmadrid.com\r\n$attendee\r\nEND:VEVENT";

        return [
            'no PARTSTAT' => [$vevent('ATTENDEE:mailto:room@example.com'), []],
            'lower-case PARTSTAT' => [$vevent('ATTENDEE;PARTSTAT=accepted:mailto:room@example.com'), ['resource:calendar:event:accepted']],
            'upper-case address' => [$vevent('ATTENDEE;PARTSTAT=Declined:MAILTO:ROOM@EXAMPLE.COM'), ['resource:calendar:event:declined']],
            'another attendee' => [$vevent('ATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.com'), []],
            'no ATTENDEE' => [$vevent('SUMMARY:no attendee'), []],
            'no VEVENT' => ['PRODID:no vevent', []],
        ];
    }

    function testItipWithAnUnsupportedMethodPublishesNothing() {
        $this->prepare();

        $plugin = $this->getMockBuilder(EventRealTimePluginMock::class)
            ->onlyMethods(['createMessage'])
            ->setConstructorArgs([$this->server,  $this->caldavBackend])
            ->getMock();

        $plugin->expects($this->never())
            ->method('createMessage');

        $message = new \Sabre\VObject\ITip\Message();
        $message->method = 'ADD';
        $message->uid = 'daab17fe-fac4-4946-9105-0f2cdb30f5ab';
        $message->recipient = 'mailto:54b64eadf6d7d8e41d263e0e@example.com';
        $message->sender = 'mailto:robertocarlos@realmadrid.com';
        $message->message = \Sabre\VObject\Reader::read("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:daab17fe-fac4-4946-9105-0f2cdb30f5ab\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $plugin->itip($message);
    }

    function testBuildData() {
        $plugin = $this->getPlugin();
        $data = $plugin->buildData([
            'eventPath' => '/'.self::PATH,
            'event' => 'event'
        ]);

        $this->assertEquals($data['eventPath'], '/'.self::PATH);
        $this->assertEquals($data['etag'], self::ETAG);
        $this->assertSame(42, $data['syncToken']);
        $this->assertEquals($data['event'], 'event');
    }

    function testBuildDataWithSource() {
        $path = '/path/for/calendar/event.ics';
        $plugin = $this->getPlugin();
        $data = $plugin->buildData([
            'eventPath' => $path,
            'eventSourcePath' => self::PATH,
            'event' => 'event'
        ]);

        $this->assertEquals($data['eventPath'], $path);
        $this->assertEquals($data['eventSourcePath'], self::PATH);
        $this->assertEquals($data['etag'], self::ETAG);
        $this->assertSame(42, $data['syncToken'], 'the sync token is the one of the source calendar');
        $this->assertEquals($data['event'], 'event');
    }

    function testBuildDataWithoutEventHasNoSyncToken() {
        $plugin = $this->getPlugin();
        $plugin->getServer()->tree = $this->getMockBuilder('\Sabre\DAV\Tree')->disableOriginalConstructor()->getMock();
        $plugin->getServer()->tree->method('nodeExists')->willReturn(false);

        $data = $plugin->buildData(['eventPath' => '/'.self::PATH, 'event' => 'event']);

        $this->assertArrayNotHasKey('etag', $data);
        $this->assertArrayNotHasKey('syncToken', $data);
    }

    function testRecreatingAnEventWithTheSameContentPublishesAnotherSyncToken() {
        $this->prepare();
        $messages = [];
        $client = $this->createStub(\ESN\Publisher\Publisher::class);
        $client->method('publish')->willReturnCallback(function($topic, $payload) use (&$messages) {
            $messages[] = ['topic' => $topic, 'data' => json_decode($payload, true, 512, JSON_THROW_ON_ERROR)];
        });
        $plugin = new EventRealTimePlugin($client, $this->caldavBackend);
        $plugin->initialize($this->server);

        $path = '/calendars/54b64eadf6d7d8e41d263e0f/calendar1/recreated.ics';
        // With its DTSTAMP: one added on write takes the current second,
        // and the two writes may not fall in the same one.
        $ical = str_replace("SUMMARY:Hello\r\n", "SUMMARY:Hello\r\nDTSTAMP:20150101T000000Z\r\n", $this->ical);
        $this->assertNotSame($this->ical, $ical);
        $this->request('PUT', $path, $ical, 201);
        $this->request('DELETE', $path, null, 204);
        $this->request('PUT', $path, $ical, 201);

        $created = array_values(array_filter($messages, fn($message) => $message['topic'] === 'calendar:event:created'));
        $this->assertCount(2, $created);
        $this->assertSame($created[0]['data']['etag'], $created[1]['data']['etag'], 'the etag depends on the content only');
        $this->assertIsInt($created[0]['data']['syncToken']);
        $this->assertGreaterThan($created[0]['data']['syncToken'], $created[1]['data']['syncToken']);

        $calendar = $this->server->tree->getNodeForPath('/calendars/54b64eadf6d7d8e41d263e0f/calendar1');
        $this->assertSame((int) $calendar->getSyncToken(), $created[1]['data']['syncToken'], 'the token the write gave the calendar');
    }

    private function request(string $method, string $uri, ?string $body, int $expectedStatus): void {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'HTTP_CONTENT_TYPE' => 'text/calendar',
        ]);
        if ($body !== null) {
            $request->setBody($body);
        }
        $response = new \Sabre\HTTP\ResponseMock();
        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;
        $this->server->exec();

        $this->assertSame($expectedStatus, $response->getStatus(), $response->getBodyAsString());
    }

    function testInviteeWithoutInstanceIsNotNotifiedWithAnotherCalendarPath() {
        $plugin = $this->pluginWithCalendarsForUser([
            ['principals/users/owner', [['id' => ['cal-id', 'i0'], 'uri' => 'cal']]],
            ['principals/users/inv1', []],
            ['principals/users/inv2', [['id' => ['cal-id', 'i2'], 'uri' => 'cal-inv2']]],
        ]);

        $this->notifyInvites($plugin, [
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/owner', 'access' => 1, 'inviteStatus' => 2]),
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/inv1', 'access' => 2, 'inviteStatus' => 2]),
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/inv2', 'access' => 2, 'inviteStatus' => 2]),
        ]);

        $this->assertEquals(
            ['/calendars/owner/cal/e.ics', '/calendars/inv2/cal-inv2/e.ics'],
            $this->eventPaths($plugin)
        );
    }

    function testFirstInviteeWithoutInstanceGetsNoMessage() {
        $plugin = $this->pluginWithCalendarsForUser([
            ['principals/users/inv1', []],
            ['principals/users/inv2', [['id' => ['cal-id', 'i2'], 'uri' => 'cal-inv2']]],
        ]);

        $this->notifyInvites($plugin, [
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/inv1', 'access' => 2, 'inviteStatus' => 2]),
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/inv2', 'access' => 2, 'inviteStatus' => 2]),
        ]);

        $this->assertEquals(['/calendars/inv2/cal-inv2/e.ics'], $this->eventPaths($plugin));
    }

    function testShareeWhoDeclinedTheShareIsNotNotified() {
        $plugin = $this->pluginWithCalendarsForUser([
            ['principals/users/declined', [['id' => ['cal-id', 'i1'], 'uri' => 'cal-declined']]],
            ['principals/users/accepted', [['id' => ['cal-id', 'i2'], 'uri' => 'cal-accepted']]],
        ]);

        $this->notifyInvites($plugin, [
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/declined', 'access' => 2,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_DECLINED]),
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/accepted', 'access' => 2,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED]),
        ]);

        $this->assertEquals(['/calendars/accepted/cal-accepted/e.ics'], $this->eventPaths($plugin));
    }

    function testDelegateMessageOfAPrivateEventIsReducedInEveryEventField() {
        $owner = 'principals/users/owner';
        $backend = $this->createMock(\Sabre\CalDAV\Backend\BackendInterface::class);
        $backend->method('getCalendarsForUser')->willReturnMap([
            ['principals/users/inv1', [['id' => ['cal-id', 'i1'], 'uri' => 'cal-inv1']]],
        ]);
        $server = new \Sabre\DAV\Server([]);
        $server->tree = $this->getMockBuilder('\Sabre\DAV\Tree')->disableOriginalConstructor()->getMock();
        $server->tree->method('getNodeForPath')->willReturn(new class('cal', $owner) extends \Sabre\DAV\SimpleCollection {
            function __construct($name, private string $owner) { parent::__construct($name); }
            function getOwner() { return $this->owner; }
        });
        $plugin = new EventRealTimePlugin(new ClientMock(), $backend);
        $plugin->initialize($server);

        $private = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e\r\nCLASS:PRIVATE\r\nDTSTART:20160209T113000Z\r\nSUMMARY:Secret new\r\nDESCRIPTION:Secret description\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $old = str_replace('Secret new', 'Secret old', $private);
        $dataMessage = [
            'event' => \Sabre\VObject\Reader::read($private),
            'rawEvent' => $private,
            'old_event' => \Sabre\VObject\Reader::read($old),
        ];
        $options = ['calendarid' => 'cal-id', 'objectUri' => 'e.ics', 'action' => 'UPDATED'];

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifyInvites'))->invoke($plugin, [
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/inv1', 'access' => 2, 'inviteStatus' => 2]),
        ], $dataMessage, $options);

        $messages = $plugin->getMessages();
        $this->assertCount(1, $messages);
        $data = $messages[0]['data'];
        foreach ([$data['event']->serialize(), $data['rawEvent'], $data['old_event']->serialize()] as $ics) {
            $this->assertStringNotContainsString('Secret', $ics);
        }
        $this->assertStringContainsString('UID:e', $data['rawEvent']);
        $this->assertStringContainsString('DTSTAMP:', $data['rawEvent']);
        // The owner-side message keeps the event as written
        $this->assertStringContainsString('Secret new', $dataMessage['rawEvent']);
    }

    public static function shareeAccesses(): array {
        return [
            'free/busy sharee' => [\ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY, false],
            'read sharee' => [\ESN\DAV\Sharing\Plugin::ACCESS_READ, true],
        ];
    }

    #[DataProvider('shareeAccesses')]
    function testFreeBusyShareeOnlyLearnsWhenEventsTakePlace(int $access, bool $readsDetails) {
        $backend = $this->createMock(\Sabre\CalDAV\Backend\BackendInterface::class);
        $backend->method('getCalendarsForUser')->willReturnMap([
            ['principals/users/inv1', [['id' => ['cal-id', 'i1'], 'uri' => 'cal-inv1']]],
        ]);
        $server = new \Sabre\DAV\Server([]);
        $server->tree = $this->getMockBuilder('\Sabre\DAV\Tree')->disableOriginalConstructor()->getMock();
        $server->tree->method('getNodeForPath')->willReturn(new class('cal') extends \Sabre\DAV\SimpleCollection {
            function getOwner() { return 'principals/users/owner'; }
        });
        $plugin = new EventRealTimePlugin(new ClientMock(), $backend);
        $plugin->initialize($server);

        $event = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e\r\nDTSTART:20160209T113000Z\r\nDTEND:20160209T123000Z\r\n"
            . "SUMMARY:Secret new\r\nDESCRIPTION:Secret description\r\nLOCATION:Secret room\r\n"
            . "ORGANIZER:mailto:secret-organizer@example.org\r\nATTENDEE:mailto:secret-attendee@example.org\r\n"
            . "TRANSP:TRANSPARENT\r\nSTATUS:CANCELLED\r\nEND:VEVENT\r\n"
            . "BEGIN:VTODO\r\nUID:t\r\nSUMMARY:Secret task\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
        $dataMessage = [
            'event' => \Sabre\VObject\Reader::read($event),
            'rawEvent' => $event,
            'old_event' => \Sabre\VObject\Reader::read(str_replace('Secret new', 'Secret old', $event)),
        ];
        $options = ['calendarid' => 'cal-id', 'objectUri' => 'e.ics', 'action' => 'UPDATED'];

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifyInvites'))->invoke($plugin, [
            new \Sabre\DAV\Xml\Element\Sharee(['principal' => 'principals/users/inv1', 'access' => $access, 'inviteStatus' => 2]),
        ], $dataMessage, $options);

        $messages = $plugin->getMessages();
        $this->assertCount(1, $messages);
        $data = $messages[0]['data'];
        foreach ([$data['event']->serialize(), $data['rawEvent'], $data['old_event']->serialize()] as $ics) {
            $this->assertSame($readsDetails, str_contains($ics, 'Secret'), $ics);
            $this->assertStringContainsString('DTSTART:20160209T113000Z', $ics);
            $this->assertStringContainsString('UID:e', $ics);
        }
        if (!$readsDetails) {
            $this->assertStringContainsString('DTSTAMP:', $data['rawEvent']);
            // A free-busy query leaves transparent and cancelled events out: the skeleton says so too
            $this->assertStringContainsString('TRANSP:TRANSPARENT', $data['rawEvent']);
            $this->assertStringContainsString('STATUS:CANCELLED', $data['rawEvent']);
        }
        // The message of the owner and of the other sharees keeps the event as written
        $this->assertStringContainsString('Secret new', $dataMessage['event']->serialize());
    }

    public static function publicRights(): array {
        return [
            'free/busy public calendar' => ['{urn:ietf:params:xml:ns:caldav}read-free-busy', false],
            'readable public calendar' => ['{DAV:}read', true],
        ];
    }

    #[DataProvider('publicRights')]
    function testSubscribersOfAFreeBusyPublicCalendarOnlyLearnWhenEventsTakePlace(string $publicRight, bool $readsDetails) {
        $plugin = $this->pluginWithCalendarsForUser([]);
        $calendar = new class($publicRight) {
            function __construct(private string $publicRight) {}
            function getSubscribers() { return [['principaluri' => 'principals/users/sub', 'uri' => 'sub-cal']]; }
            function getPublicRight() { return $this->publicRight; }
            function getInvites() { return []; }
        };
        $event = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e\r\nDTSTART:20160209T113000Z\r\nSUMMARY:Secret\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $dataMessage = ['event' => \Sabre\VObject\Reader::read($event), 'rawEvent' => $event];
        $options = ['objectUri' => 'e.ics', 'eventSourcePath' => 'calendars/owner/cal/e.ics', 'action' => 'CREATED'];

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))->invoke($plugin, $calendar, $dataMessage, $options);

        $messages = $plugin->getMessages();
        $this->assertCount(1, $messages);
        $this->assertSame('/calendars/sub/sub-cal/e.ics', $messages[0]['data']['eventPath']);
        $this->assertSame($readsDetails, str_contains($messages[0]['data']['event']->serialize(), 'Secret'));
        $this->assertSame($readsDetails, str_contains($messages[0]['data']['rawEvent'], 'Secret'));
    }

    public static function privateClassifications(): array {
        return ['PRIVATE' => ['PRIVATE'], 'CONFIDENTIAL' => ['CONFIDENTIAL']];
    }

    #[DataProvider('privateClassifications')]
    function testSubscribersOfAReadablePublicCalendarGetItsPrivateEventsReduced(string $class) {
        $plugin = $this->pluginWithCalendarsForUser([]);
        $calendar = new class() {
            function getSubscribers() { return [
                ['principaluri' => 'principals/users/sub1', 'uri' => 'sub-cal'],
                ['principaluri' => 'principals/users/sub2', 'uri' => 'sub-cal'],
            ]; }
            function getPublicRight() { return '{DAV:}read'; }
            function getInvites() { return []; }
            function getOwner() { return 'principals/users/owner'; }
        };
        $dataMessage = $this->privateEventMessage($class);

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))->invoke($plugin, $calendar, $dataMessage, $this->subscriberOptions());

        $messages = $plugin->getMessages();
        $this->assertCount(2, $messages);
        foreach ($messages as $message) {
            foreach ([$message['data']['event']->serialize(), $message['data']['rawEvent'], $message['data']['old_event']->serialize()] as $ics) {
                $this->assertStringNotContainsString('Secret', $ics);
                $this->assertStringContainsString('SUMMARY:Busy', $ics);
                $this->assertStringContainsString('DTSTART:20160209T113000Z', $ics);
            }
            $this->assertStringContainsString('DTSTAMP:', $message['data']['rawEvent']);
        }
        $this->assertSame(['/calendars/sub1/sub-cal/e.ics', '/calendars/sub2/sub-cal/e.ics'], $this->eventPaths($plugin));
        // The message of the owner and of the sharees keeps the event as written
        $this->assertStringContainsString('Secret new', $dataMessage['event']->serialize());
    }

    function testOwnerSubscribedToTheirOwnCalendarGetsItsPrivateEventsInFull() {
        $plugin = $this->pluginWithCalendarsForUser([]);
        $calendar = new class() {
            function getSubscribers() { return [['principaluri' => 'principals/users/owner', 'uri' => 'sub-cal']]; }
            function getPublicRight() { return '{DAV:}read'; }
            function getInvites() { return []; }
            function getOwner() { return 'principals/users/owner'; }
        };

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))
            ->invoke($plugin, $calendar, $this->privateEventMessage('PRIVATE'), $this->subscriberOptions());

        $data = $plugin->getMessages()[0]['data'];
        $this->assertStringContainsString('SUMMARY:Secret new', $data['event']->serialize());
        $this->assertStringContainsString('SUMMARY:Secret new', $data['rawEvent']);
        $this->assertStringContainsString('SUMMARY:Secret old', $data['old_event']->serialize());
    }

    function testShareeSubscribedToItsSharedInstanceGetsTheSharersPrivateEventsReduced() {
        $plugin = $this->pluginWithCalendarsForUser([]);
        // On a shared instance, the sharee's home holds the calendar but the sharer owns it
        $calendar = new class() {
            function getSubscribers() { return [['principaluri' => 'principals/users/sharee', 'uri' => 'sub-cal']]; }
            function getPublicRight() { return '{DAV:}read'; }
            function getInvites() { return []; }
            function getInstancePrincipal() { return 'principals/users/sharee'; }
            function getOwner() { return 'principals/users/owner'; }
        };

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))
            ->invoke($plugin, $calendar, $this->privateEventMessage('PRIVATE'), $this->subscriberOptions());

        $data = $plugin->getMessages()[0]['data'];
        $this->assertStringNotContainsString('Secret', $data['event']->serialize());
        $this->assertStringNotContainsString('Secret', $data['rawEvent']);
        $this->assertStringNotContainsString('Secret', $data['old_event']->serialize());
    }

    public static function revokedAccesses(): array {
        return [
            'unpublished, never shared' => [[]],
            'share removed, another sharee left' => [[self::sharee('principals/users/other', \ESN\DAV\Sharing\Plugin::ACCESS_READ)]],
            'share declined' => [[self::sharee('principals/users/sub', \ESN\DAV\Sharing\Plugin::ACCESS_READ, \Sabre\DAV\Sharing\Plugin::INVITE_DECLINED)]],
            'free/busy share declined' => [[self::sharee('principals/users/sub', \ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY, \Sabre\DAV\Sharing\Plugin::INVITE_DECLINED)]],
        ];
    }

    #[DataProvider('revokedAccesses')]
    function testSubscribersWhoMayNoLongerReadTheSourceCalendarAreNotNotified(array $sharees) {
        $plugin = $this->pluginWithCalendarsForUser([]);

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))
            ->invoke($plugin, $this->unpublishedCalendar($sharees), $this->privateEventMessage('PUBLIC'), $this->subscriberOptions());

        $this->assertSame([], $plugin->getMessages());
    }

    public static function remainingReadAccesses(): array {
        return [
            'read share' => [\ESN\DAV\Sharing\Plugin::ACCESS_READ],
            'read-write share' => [\ESN\DAV\Sharing\Plugin::ACCESS_READWRITE],
            'administration share' => [\ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION],
        ];
    }

    #[DataProvider('remainingReadAccesses')]
    function testShareeSubscribersOfAnUnpublishedCalendarStillGetItsEvents(int $access) {
        $plugin = $this->pluginWithCalendarsForUser([]);
        $calendar = $this->unpublishedCalendar([self::sharee('principals/users/sub', $access)]);

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))
            ->invoke($plugin, $calendar, $this->privateEventMessage('PUBLIC'), $this->subscriberOptions());

        $this->assertSame(['/calendars/sub/sub-cal/e.ics'], $this->eventPaths($plugin));
        $this->assertStringContainsString('SUMMARY:Secret new', $plugin->getMessages()[0]['data']['rawEvent']);
    }

    function testFreeBusyShareeSubscriberOfAnUnpublishedCalendarOnlyLearnsWhenEventsTakePlace() {
        $plugin = $this->pluginWithCalendarsForUser([]);
        $calendar = $this->unpublishedCalendar([self::sharee('principals/users/sub', \ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY)]);

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))
            ->invoke($plugin, $calendar, $this->privateEventMessage('PUBLIC'), $this->subscriberOptions());

        $data = $plugin->getMessages()[0]['data'];
        foreach ([$data['event']->serialize(), $data['rawEvent'], $data['old_event']->serialize()] as $ics) {
            $this->assertStringNotContainsString('Secret', $ics);
            $this->assertStringContainsString('DTSTART:20160209T113000Z', $ics);
        }
    }

    function testOwnerSubscribedToTheirOwnUnpublishedCalendarStillGetsItsEvents() {
        $plugin = $this->pluginWithCalendarsForUser([]);
        $calendar = $this->unpublishedCalendar([], 'principals/users/sub');

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))
            ->invoke($plugin, $calendar, $this->privateEventMessage('PRIVATE'), $this->subscriberOptions());

        $this->assertStringContainsString('SUMMARY:Secret new', $plugin->getMessages()[0]['data']['rawEvent']);
    }

    function testSubscribersOfASharedInstanceAreNotNotified() {
        $plugin = $this->pluginWithCalendarsForUser([]);
        // The read path serves no subscription to a shared instance, whatever the public right
        $calendar = new class() {
            function getSubscribers() { return [['principaluri' => 'principals/users/sub', 'uri' => 'sub-cal']]; }
            function getPublicRight() { return '{DAV:}read'; }
            function getInvites() { return []; }
            function isSharedInstance() { return true; }
            function getOwner() { return 'principals/users/owner'; }
        };

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifySubscribers'))
            ->invoke($plugin, $calendar, $this->privateEventMessage('PUBLIC'), $this->subscriberOptions());

        $this->assertSame([], $plugin->getMessages());
    }

    private function unpublishedCalendar(array $sharees, string $owner = 'principals/users/owner') {
        return new class($sharees, $owner) {
            function __construct(private array $sharees, private string $owner) {}
            function getSubscribers() { return [['principaluri' => 'principals/users/sub', 'uri' => 'sub-cal']]; }
            function getPublicRight() { return null; }
            function getInvites() { return $this->sharees; }
            function getOwner() { return $this->owner; }
        };
    }

    private static function sharee(string $principal, int $access, int $inviteStatus = \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED) {
        return new \Sabre\DAV\Xml\Element\Sharee(['principal' => $principal, 'access' => $access, 'inviteStatus' => $inviteStatus]);
    }

    private function privateEventMessage(string $class): array {
        $event = fn($summary) => "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e\r\nDTSTART:20160209T113000Z\r\n"
            . "CLASS:$class\r\nSUMMARY:$summary\r\nLOCATION:Secret place\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        return [
            'event' => \Sabre\VObject\Reader::read($event('Secret new')),
            'rawEvent' => $event('Secret new'),
            'old_event' => \Sabre\VObject\Reader::read($event('Secret old')),
        ];
    }

    private function subscriberOptions(): array {
        return ['objectUri' => 'e.ics', 'eventSourcePath' => 'calendars/owner/cal/e.ics', 'action' => 'CREATED'];
    }

    private function pluginWithCalendarsForUser(array $calendarsForUser) {
        $backend = $this->createMock(\Sabre\CalDAV\Backend\BackendInterface::class);
        $backend->method('getCalendarsForUser')->willReturnMap($calendarsForUser);

        $server = new \Sabre\DAV\Server([]);
        $server->tree = $this->getMockBuilder('\Sabre\DAV\Tree')->disableOriginalConstructor()->getMock();
        $server->tree->method('getNodeForPath')->willReturn(new \Sabre\DAV\SimpleCollection('cal'));

        $plugin = new EventRealTimePlugin(new ClientMock(), $backend);
        $plugin->initialize($server);

        return $plugin;
    }

    private function notifyInvites(EventRealTimePlugin $plugin, array $invites) {
        $event = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:e\r\nDTSTART:20160209T113000Z\r\nSUMMARY:test\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $dataMessage = ['event' => \Sabre\VObject\Reader::read($event)];
        $options = ['calendarid' => 'cal-id', 'objectUri' => 'e.ics', 'action' => 'CREATED'];

        (new \ReflectionMethod(EventRealTimePlugin::class, 'notifyInvites'))
            ->invoke($plugin, $invites, $dataMessage, $options);
    }

    private function eventPaths(EventRealTimePlugin $plugin) {
        return array_map(fn($message) => $message['data']['eventPath'], $plugin->getMessages());
    }

}

class ClientMock implements \ESN\Publisher\Publisher {
    public $topic;
    public $message;

    function publish($topic, $message) {
        $this->topic = $topic;
        $this->message = $message;
    }
}

class EventRealTimePluginMock extends EventRealTimePlugin {

    function __construct($server, $backend) {
        if (!$server) $server = new \Sabre\DAV\Server([]);
        $this->initialize($server);
        $this->client = new ClientMock();
        parent::__construct($this->client, $backend);
        $this->server = $server;
    }

    function getClient() {
        return $this->client;
    }

    function getMessage() {
        return $this->message;
    }

    function getServer() {
        return $this->server;
    }

    protected function notifyInvites($invites, $dataMessage, $options) {
        return false;
    }
}
