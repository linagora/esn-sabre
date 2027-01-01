<?php

namespace ESN\CalDAV\Subscriptions;

require_once ESN_TEST_BASE. '/DAV/ServerMock.php';

class SubscriptionTest extends \ESN\DAV\ServerMock {

    const SUBSCRIPTION_PATH = '/calendars/54b64eadf6d7d8e41d263e0f/subscription1/';

    function setUp(): void {
        parent::setUp();

        $this->server->addPlugin(new \ESN\CalDAV\PrivateEventPlugin());
        $this->server->addPlugin(new \Sabre\DAV\Sync\Plugin());
        $this->server->addPlugin(new Plugin());
    }

    function testSyncCollectionShouldListTheEventsOfTheSourceCalendar() {
        $response = $this->syncCollection('');

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString(self::SUBSCRIPTION_PATH . 'privateRecurEvent.ics', $response->getBodyAsString());
        $this->assertStringContainsString('<d:sync-token>', $response->getBodyAsString());
    }

    function testSyncCollectionShouldHidePrivateEventDetailsFromTheSubscriber() {
        $response = $this->syncCollection('');

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('75EE3C60-34AC-4A97-953D-56CC004D6706', $response->getBodyAsString());
        $this->assertStringNotContainsString('RecurringPrivate', $response->getBodyAsString());
        $this->assertStringNotContainsString('Paris', $response->getBodyAsString());
    }

    function testSyncCollectionShouldReportTheChangesOfTheSourceCalendar() {
        $syncToken = $this->server->tree->getNodeForPath(self::SUBSCRIPTION_PATH)->getSyncToken();
        $this->caldavBackend->createCalendarObject($this->publicCal['id'], 'newEvent.ics', $this->caldavCalendarObjects['event1.ics']);

        $response = $this->syncCollection('http://sabre.io/ns/sync/' . $syncToken);

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString(self::SUBSCRIPTION_PATH . 'newEvent.ics', $response->getBodyAsString());
        $this->assertStringNotContainsString('privateRecurEvent.ics', $response->getBodyAsString());
    }

    function testMkcolSubscriptionShouldStoreTheCheckedPathRatherThanDotSegments() {
        $source = 'calendars/' . $this->user2Id() . '/' . $this->calUser2['uri'] . '/../' . $this->publicCal['uri'];

        $response = $this->mkcolSubscription('newsub', $source);

        $this->assertEquals(201, $response->status);
        $this->assertEquals($this->publicCalPath(), $this->storedSource('newsub'));
        $children = $this->server->tree->getNodeForPath('calendars/54b64eadf6d7d8e41d263e0f/newsub')->getChildren();
        $this->assertEquals(['privateRecurEvent.ics'], array_map(fn($child) => $child->getName(), $children));
    }

    function testMkcolSubscriptionShouldStoreAnAbsolutePathWithoutItsLeadingSlash() {
        $response = $this->mkcolSubscription('newsub', '/' . $this->publicCalPath() . '/');

        $this->assertEquals(201, $response->status);
        $this->assertEquals($this->publicCalPath(), $this->storedSource('newsub'));
    }

    function testMkcolSubscriptionShouldRejectAPrivateSource() {
        $response = $this->mkcolSubscription('newsub', 'calendars/' . $this->user2Id() . '/' . $this->calUser2['uri']);

        $this->assertEquals(403, $response->status);
        $this->assertNull($this->storedSource('newsub'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('xmlContentTypesAcceptedBySabre')]
    function testMkcolSubscriptionShouldRejectAPrivateSourceWhateverTheXmlContentType($contentType) {
        $response = $this->mkcolSubscription('newsub', 'calendars/' . $this->user2Id() . '/' . $this->calUser2['uri'], $contentType);

        $this->assertEquals(403, $response->status);
        $this->assertNull($this->storedSource('newsub'));
    }

    static function xmlContentTypesAcceptedBySabre() {
        return [
            'space before the parameters' => ['text/xml ; charset=utf-8'],
            'suffixed media type' => ['application/xml-x'],
            'longer subtype' => ['text/xmlx'],
            'upper case' => ['Application/XML'],
        ];
    }

    function testMkcolSubscriptionShouldRejectASourceThatIsNotACalendar() {
        $response = $this->mkcolSubscription('newsub', 'calendars/' . $this->user2Id());

        $this->assertEquals(400, $response->status);
        $this->assertNull($this->storedSource('newsub'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hrefsWithoutServerPath')]
    function testMkcolSubscriptionShouldRejectASourceWithoutServerPath($source) {
        $response = $this->mkcolSubscription('newsub', $source);

        $this->assertEquals(400, $response->status);
        $this->assertNull($this->storedSource('newsub'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hrefsWithoutServerPath')]
    function testProppatchSubscriptionSourceShouldRejectASourceWithoutServerPath($source) {
        $response = $this->proppatchSubscriptionSource($source);

        $this->assertEquals(400, $response->status);
        $this->assertEquals($this->publicCalPath(), $this->storedSource('subscription1'));
    }

    static function hrefsWithoutServerPath() {
        return [
            'url without path' => ['http://example.org'],
            'scheme only' => ['V://'],
            'url whose path is a url without path' => ['http:ttp://localhost']
        ];
    }

    function testMkcolSubscriptionShouldRejectAnAddressBookSource() {
        $response = $this->mkcolSubscription('newsub', 'addressbooks/' . $this->user2Id() . '/contacts');

        $this->assertEquals(400, $response->status);
        $this->assertNull($this->storedSource('newsub'));
    }

    function testProppatchSubscriptionSourceShouldStoreTheCheckedPathRatherThanDotSegments() {
        $source = 'calendars/' . $this->user2Id() . '/' . $this->calUser2['uri'] . '/../' . $this->publicCal['uri'];

        $response = $this->proppatchSubscriptionSource($source);

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('HTTP/1.1 200', $response->getBodyAsString());
        $this->assertEquals($this->publicCalPath(), $this->storedSource('subscription1'));
    }

    function testProppatchSubscriptionSourceShouldRejectAPrivateSource() {
        $response = $this->proppatchSubscriptionSource('calendars/' . $this->user2Id() . '/' . $this->calUser2['uri']);

        $this->assertEquals(403, $response->status);
        $this->assertEquals($this->publicCalPath(), $this->storedSource('subscription1'));
    }

    function testSubscriptionShouldNotResolveAStoredSourceWithDotSegments() {
        $propPatch = new \Sabre\DAV\PropPatch([
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href(
                'calendars/' . $this->user2Id() . '/' . $this->publicCal['uri'] . '/../' . $this->calUser2['uri'], false)
        ]);
        $this->caldavBackend->updateSubscription($this->subscription['id'], $propPatch);
        $propPatch->commit();

        $this->assertEquals([], $this->server->tree->getNodeForPath(self::SUBSCRIPTION_PATH)->getChildren());
    }

    function testSubscriptionShouldServeTheEventsOfASourceInTheDomainOfTheCurrentUser() {
        $children = $this->subscriptionResolvedThroughThePrincipalBackend()->getChildren();

        $this->assertEquals(['privateRecurEvent.ics'], array_map(fn($child) => $child->getName(), $children));
    }

    function testSubscriptionShouldNotServeTheEventsOfASourceWhoseOwnerMovedToAnotherDomain() {
        $this->esndb->users->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($this->user2Id())],
            ['$set' => ['domains' => [['domain_id' => new \MongoDB\BSON\ObjectId('54b64eadf6d7d8e41d263e7b')]]]]
        );

        $subscription = $this->subscriptionResolvedThroughThePrincipalBackend();

        $this->assertEquals([], $subscription->getChildren());
        $this->assertFalse($subscription->childExists('privateRecurEvent.ics'));
    }

    function testSubscriptionShouldNotServeTheEventsOfASourceWhoseOwnerIsGone() {
        $this->esndb->users->deleteOne(['_id' => new \MongoDB\BSON\ObjectId($this->user2Id())]);

        $subscription = $this->subscriptionResolvedThroughThePrincipalBackend();

        $this->assertEquals([], $subscription->getChildren());
        $this->assertFalse($subscription->childExists('privateRecurEvent.ics'));
    }

    function testSubscriptionShouldServeAPrivateSourceSharedWithTheSubscriber() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);

        $subscription = $this->subscriptionToCalendarUser2();

        $this->assertEquals(['shared.ics'], array_map(fn($child) => $child->getName(), $subscription->getChildren()));
    }

    public static function readOnlySources() {
        return [
            'source shared, not published' => [null],
            'source published for free/busy' => ['{urn:ietf:params:xml:ns:caldav}read-free-busy'],
            'source published for reading' => ['{DAV:}read'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('readOnlySources')]
    function testMoveOutOfAReadOnlySubscriptionShouldWriteNothing($publicRight) {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE);
        $this->publishCalendarUser2($publicRight);
        $this->subscriptionToCalendarUser2();
        $this->server->tree->markDirty('calendars');
        $overwritten = $this->caldavBackend->getCalendarObject($this->cal['id'], 'event1.ics')['calendardata'];

        foreach (['moved.ics', 'event1.ics'] as $destination) {
            $response = $this->moveFromSubscription('shared.ics', $destination);
            $this->assertEquals(403, $response->status);
        }

        $this->assertNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'moved.ics'));
        $this->assertEquals($overwritten, $this->caldavBackend->getCalendarObject($this->cal['id'], 'event1.ics')['calendardata']);
        $this->assertNotNull($this->caldavBackend->getCalendarObject($this->calUser2['id'], 'shared.ics'));
    }

    function testMoveOutOfASubscriptionToASourcePublishedForWritingShouldBeAllowed() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE);
        $this->publishCalendarUser2('{DAV:}write');
        $this->subscriptionToCalendarUser2();
        $this->server->tree->markDirty('calendars');

        $response = $this->moveFromSubscription('shared.ics', 'moved.ics');

        $this->assertEquals(201, $response->status);
        $this->assertNotNull($this->caldavBackend->getCalendarObject($this->cal['id'], 'moved.ics'));
        $this->assertNull($this->caldavBackend->getCalendarObject($this->calUser2['id'], 'shared.ics'));
    }

    function testSubscriptionToASharedSourceShouldStillBeRenamedAndDeleted() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);
        $this->subscriptionToCalendarUser2();
        $this->server->tree->markDirty('calendars');

        $rename = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'PROPPATCH',
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => '/calendars/54b64eadf6d7d8e41d263e0f/sharedsub',
        ]);
        $rename->setBody('<D:propertyupdate xmlns:D="DAV:"><D:set><D:prop><D:displayname>Renamed</D:displayname></D:prop></D:set></D:propertyupdate>');
        $response = $this->request($rename);
        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('HTTP/1.1 200', $response->getBodyAsString());

        $response = $this->request(\Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => 'DELETE',
            'REQUEST_URI'    => '/calendars/54b64eadf6d7d8e41d263e0f/sharedsub',
        ]));
        $this->assertEquals(204, $response->status);
        $this->assertNull($this->storedSource('sharedsub'));
    }

    private function publishCalendarUser2($publicRight) {
        if ($publicRight) {
            $this->caldavBackend->saveCalendarPublicRight($this->calUser2['id'], $publicRight, [
                'principaluri' => $this->calUser2['principaluri'],
                'uri' => $this->calUser2['uri']
            ]);
        }
    }

    private function moveFromSubscription($name, $destination) {
        return $this->request(\Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'   => 'MOVE',
            'REQUEST_URI'      => '/calendars/54b64eadf6d7d8e41d263e0f/sharedsub/' . $name,
            'HTTP_DESTINATION' => '/calendars/54b64eadf6d7d8e41d263e0f/' . $this->cal['uri'] . '/' . $destination,
        ]));
    }

    function testSubscriptionShouldStopServingASourceWhoseShareIsRevoked() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS);

        $this->assertServesNothing($this->subscriptionToCalendarUser2());
    }

    function testSubscriptionShouldStopServingASourceWhoseShareIsDeclined() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);
        $this->caldavBackend->saveCalendarInviteStatus($this->user1InstanceOfCalendarUser2(), \Sabre\DAV\Sharing\Plugin::INVITE_DECLINED);

        $this->assertServesNothing($this->subscriptionToCalendarUser2());
    }

    function testSubscriptionShouldNotServeASourceSharedForFreeBusyOnly() {
        $this->shareCalendarUser2WithUser1(\ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY);

        $this->assertServesNothing($this->subscriptionToCalendarUser2());
    }

    function testRevokedShareShouldNotBeReadableThroughTheSubscriptionOverCalDAV() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);
        $this->subscriptionToCalendarUser2();
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS);

        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => '/calendars/54b64eadf6d7d8e41d263e0f/sharedsub/shared.ics',
        ]);
        $response = $this->request($request);

        $this->assertEquals(404, $response->status);
        $this->assertStringNotContainsString('Sprint planning', $response->getBodyAsString());
    }

    function testSubscriptionToTheOwnSharedInstanceOfTheSubscriberShouldServeNothing() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);

        $this->assertServesNothing($this->subscriptionToTheSharedInstanceOfUser1());
    }

    function testSubscriptionToTheOwnSharedInstanceOfTheSubscriberShouldNotReadItsPrivateEventOverCalDAV() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);
        $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'private.ics',
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:private-event\r\nCLASS:PRIVATE\r\nSUMMARY:Medical appointment\r\n"
            . "DTSTART:20150227T090000Z\r\nDTEND:20150227T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $this->subscriptionToTheSharedInstanceOfUser1();

        $response = $this->request(\Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => '/calendars/54b64eadf6d7d8e41d263e0f/ownsub/private.ics',
        ]));

        $this->assertEquals(404, $response->status);
        $this->assertStringNotContainsString('Medical appointment', $response->getBodyAsString());
    }

    function testSubscriptionToTheOwnSharedInstanceOfTheSubscriberShouldServeNothingOnceDowngradedToFreeBusy() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);
        $subscription = $this->subscriptionToTheSharedInstanceOfUser1();
        $this->shareCalendarUser2WithUser1(\ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY);

        $this->assertServesNothing($subscription);
    }

    function testMkcolSubscriptionShouldRejectASharedInstanceOfTheSubscriber() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);

        $response = $this->mkcolSubscription('newsub', $this->sharedInstancePathOfUser1());

        $this->assertEquals(400, $response->status);
        $this->assertNull($this->storedSource('newsub'));
    }

    function testSourceOwnerOfAnUnresolvedSourceShouldNotBeTheSubscriber() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);

        $this->assertNull($this->subscriptionToTheSharedInstanceOfUser1()->getSourceOwner());
        $this->assertEquals($this->publicCal['principaluri'],
            $this->server->tree->getNodeForPath(self::SUBSCRIPTION_PATH)->getSourceOwner());
    }

    function testMigratedSubscriptionToTheOwnSharedInstanceOfTheSubscriberShouldServeTheOwnerInstance() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);
        $this->subscriptionToTheSharedInstanceOfUser1();

        (new \ESN\CalDAV\Migration\Version0007RemapSharedInstanceSubscriptions())->up($this->sabredb, new \Psr\Log\NullLogger());
        $this->server->tree->markDirty('calendars');

        $subscription = $this->server->tree->getNodeForPath('calendars/54b64eadf6d7d8e41d263e0f/ownsub');
        $this->assertEquals('calendars/' . $this->user2Id() . '/' . $this->calUser2['uri'], $this->storedSource('ownsub'));
        $this->assertEquals($this->calUser2['principaluri'], $subscription->getSourceOwner());
        $this->assertTrue($subscription->childExists('shared.ics'));
    }

    function testMigratedSubscriptionToTheOwnSharedInstanceOfTheSubscriberShouldServeNothingOnceDowngradedToFreeBusy() {
        $this->shareCalendarUser2WithUser1(\Sabre\DAV\Sharing\Plugin::ACCESS_READ);
        $this->subscriptionToTheSharedInstanceOfUser1();
        $this->shareCalendarUser2WithUser1(\ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY);

        (new \ESN\CalDAV\Migration\Version0007RemapSharedInstanceSubscriptions())->up($this->sabredb, new \Psr\Log\NullLogger());
        $this->server->tree->markDirty('calendars');

        $this->assertServesNothing($this->server->tree->getNodeForPath('calendars/54b64eadf6d7d8e41d263e0f/ownsub'));
    }

    private function sharedInstancePathOfUser1() {
        foreach ($this->caldavBackend->getCalendarsForUser('principals/users/54b64eadf6d7d8e41d263e0f') as $calendar) {
            if ($calendar['id'][0] === $this->calUser2['id'][0]) {
                return 'calendars/54b64eadf6d7d8e41d263e0f/' . $calendar['uri'];
            }
        }

        $this->fail('No instance of the shared calendar');
    }

    private function subscriptionToTheSharedInstanceOfUser1() {
        $this->caldavBackend->createSubscription('principals/users/54b64eadf6d7d8e41d263e0f', 'ownsub', [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href($this->sharedInstancePathOfUser1())
        ]);
        $this->server->tree->markDirty('calendars');
        $subscriptionInfo = current(array_filter(
            $this->caldavBackend->getSubscriptionsForUser('principals/users/54b64eadf6d7d8e41d263e0f'),
            fn($subscription) => $subscription['uri'] === 'ownsub'
        ));

        return new Subscription($this->caldavBackend, $subscriptionInfo);
    }

    private function assertServesNothing(Subscription $subscription) {
        $this->assertEquals([], $subscription->getChildren());
        $this->assertFalse($subscription->childExists('shared.ics'));
        $this->assertEquals([], $subscription->calendarQuery(['name' => 'VCALENDAR', 'comp-filters' => [], 'prop-filters' => [],
            'is-not-defined' => false, 'time-range' => null]));
        $this->assertNull($subscription->getChanges(null, 1));
    }

    private function shareCalendarUser2WithUser1($access) {
        if (!$this->caldavBackend->getCalendarObject($this->calUser2['id'], 'shared.ics')) {
            $this->caldavBackend->createCalendarObject($this->calUser2['id'], 'shared.ics',
                "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:shared-event\r\nSUMMARY:Sprint planning\r\n"
                . "DTSTART:20150227T090000Z\r\nDTEND:20150227T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        }
        $this->caldavBackend->updateInvites($this->calUser2['id'], [
            new \Sabre\DAV\Xml\Element\Sharee([
                'href'      => 'mailto:user1@example.org',
                'principal' => 'principals/users/54b64eadf6d7d8e41d263e0f',
                'access'    => $access,
            ]),
        ]);
    }

    private function user1InstanceOfCalendarUser2() {
        foreach ($this->caldavBackend->getCalendarsForUser('principals/users/54b64eadf6d7d8e41d263e0f') as $calendar) {
            if ($calendar['id'][0] === $this->calUser2['id'][0]) {
                return $calendar['id'];
            }
        }

        $this->fail('No instance of the shared calendar');
    }

    private function subscriptionToCalendarUser2() {
        $id = $this->caldavBackend->createSubscription('principals/users/54b64eadf6d7d8e41d263e0f', 'sharedsub', [
            '{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href('calendars/' . $this->user2Id() . '/' . $this->calUser2['uri'])
        ]);
        $subscriptionInfo = current(array_filter(
            $this->caldavBackend->getSubscriptionsForUser('principals/users/54b64eadf6d7d8e41d263e0f'),
            fn($subscription) => $subscription['uri'] === 'sharedsub'
        ));

        return new Subscription($this->caldavBackend, $subscriptionInfo);
    }

    private function subscriptionResolvedThroughThePrincipalBackend() {
        $this->principalBackend->setAuthTenant(new \ESN\Utils\AuthTenant('54b64eadf6d7d8e41d263e0f', SERVER_MOCK_DOMAIN_ID));
        $backend = new \ESN\CalDAV\Backend\Esn($this->sabredb, $this->principalBackend);
        $subscriptionInfo = current(array_filter(
            $backend->getSubscriptionsForUser('principals/users/54b64eadf6d7d8e41d263e0f'),
            fn($subscription) => $subscription['uri'] === 'subscription1'
        ));

        return new Subscription($backend, $subscriptionInfo);
    }

    private function user2Id() {
        return explode('/', $this->publicCal['principaluri'])[2];
    }

    private function publicCalPath() {
        return 'calendars/' . $this->user2Id() . '/' . $this->publicCal['uri'];
    }

    private function storedSource($uri) {
        foreach ($this->caldavBackend->getSubscriptionsForUser('principals/users/54b64eadf6d7d8e41d263e0f') as $subscription) {
            if ($subscription['uri'] === $uri) {
                return $subscription['source'];
            }
        }

        return null;
    }

    /**
     * ESN parses an XML MKCOL under a calendar home before Sabre does: the body is checked before both.
     */
    function testIllFormedMkcolBodyIsRejected() {
        $this->server->addPlugin(new \ESN\DAV\ReportBodyValidationPlugin());
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'MKCOL',
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => '/calendars/54b64eadf6d7d8e41d263e0f/cal1',
        ]);
        $request->setBody(file_get_contents(__DIR__ . '/../../DAV/fixtures/mkcol-prop-loop.xml'));

        $start = microtime(true);
        $response = $this->request($request);

        $this->assertLessThan(2.0, microtime(true) - $start);
        $this->assertEquals(400, $response->getStatus());
    }

    private function mkcolSubscription($uri, $source, $contentType = 'application/xml') {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'MKCOL',
            'HTTP_CONTENT_TYPE' => $contentType,
            'REQUEST_URI'       => '/calendars/54b64eadf6d7d8e41d263e0f/' . $uri,
        ]);
        $request->setBody('<?xml version="1.0" encoding="utf-8"?>'
            . '<D:mkcol xmlns:D="DAV:" xmlns:CS="http://calendarserver.org/ns/"><D:set><D:prop>'
            . '<D:resourcetype><D:collection/><CS:subscribed/></D:resourcetype>'
            . '<D:displayname>New subscription</D:displayname>'
            . '<CS:source><D:href>' . $source . '</D:href></CS:source></D:prop></D:set></D:mkcol>');

        return $this->request($request);
    }

    private function proppatchSubscriptionSource($source) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'PROPPATCH',
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => self::SUBSCRIPTION_PATH,
        ]);
        $request->setBody('<?xml version="1.0" encoding="utf-8"?>'
            . '<D:propertyupdate xmlns:D="DAV:" xmlns:CS="http://calendarserver.org/ns/"><D:set><D:prop>'
            . '<CS:source><D:href>' . $source . '</D:href></CS:source></D:prop></D:set></D:propertyupdate>');

        return $this->request($request);
    }

    private function syncCollection($syncToken) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'REPORT',
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => self::SUBSCRIPTION_PATH,
        ]);
        $request->setBody('<d:sync-collection xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:sync-token>' . $syncToken . '</d:sync-token><d:sync-level>1</d:sync-level>'
            . '<d:prop><d:getetag/><c:calendar-data/></d:prop></d:sync-collection>');

        return $this->request($request);
    }
}
