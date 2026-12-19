<?php

namespace ESN\CalDAV;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

use ESN\DAV\UserCollectionLimit;
use ESN\Utils\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Sharing\Plugin as SPlugin;
use Sabre\DAV\Xml\Element\Sharee;
use Sabre\DAV\Xml\Property\Href;

/**
 * @medium
 */
class CalendarsPerUserLimitTest extends \ESN\DAV\ServerMock {

    const USER_ID = '54b64eadf6d7d8e41d263e0f';
    const PRINCIPAL = 'principals/users/' . self::USER_ID;
    const HOME = '/calendars/' . self::USER_ID;
    const SOURCE = 'calendars/54b64eadf6d7d8e41d263e0e/publicCal1';

    function setUp(): void {
        Env::reset();
        parent::setUp();
        $this->caldavBackend->ensureIndexes();
        $this->server->addPlugin(new \ESN\JSON\Plugin('json'));
        $this->server->addPlugin(new Subscriptions\Plugin());
    }

    protected function tearDown(): void {
        Env::reset();
        parent::tearDown();
    }

    public static function additions(): array {
        return [
            'MKCALENDAR' => ['mkcalendar'],
            'extended MKCOL' => ['mkcol'],
            'JSON creation' => ['createJson'],
            'JSON subscription' => ['subscribeJson'],
            'DAV subscription' => ['subscribeDav'],
        ];
    }

    #[DataProvider('additions')]
    function testAdditionIsAcceptedUpToTheDefaultLimitOnly(string $add) {
        $this->fillTo(255);

        $this->assertSame(201, $this->$add('new1')->getStatus());
        $this->assertSame(256, $this->listed());

        $response = $this->$add('new2');
        $this->assertSame(403, $response->getStatus());
        $this->assertStringContainsString('The user already has the maximum number of calendars (256)', $response->getBodyAsString());
        $this->assertSame(256, $this->listed());
        $this->assertSame(0, $this->sabredb->calendarinstances->countDocuments(['uri' => 'new2']));
        $this->assertSame(0, $this->sabredb->calendarsubscriptions->countDocuments(['uri' => 'new2']));
    }

    #[DataProvider('additions')]
    function testUserAboveTheLimitKeepsTheirCalendars(string $add) {
        $this->fillTo(257);

        $this->assertSame(403, $this->$add('new')->getStatus());
        $this->assertSame(257, $this->listed());
        $this->assertSame(200, $this->send('GET', '/calendar1/event1.ics')->getStatus());
        $this->assertSame(207, $this->send('PROPPATCH', '/calendar1',
            '<d:propertyupdate xmlns:d="DAV:"><d:set><d:prop><d:displayname>Renamed</d:displayname></d:prop></d:set></d:propertyupdate>')->getStatus());
        $this->assertSame(204, $this->send('DELETE', '/calendar1')->getStatus());
        $this->assertSame(256, $this->listed());
    }

    #[DataProvider('additions')]
    function testNegativeValueDisablesTheLimit(string $add) {
        Env::init([UserCollectionLimit::MAX_CALENDARS => -1]);
        $this->fillTo(256);

        $this->assertSame(201, $this->$add('new')->getStatus());
    }

    function testOwnedSubscribedAndReceivedCalendarsAreAddedUp() {
        $this->subscribe('subscribed');
        $this->receiveShare('accepted', SPlugin::INVITE_ACCEPTED);
        $this->receiveShare('pending', SPlugin::INVITE_NORESPONSE);

        $this->setLimit($this->listed() + 1);
        $this->assertSame(201, $this->mkcalendar('new1')->getStatus());
        $this->assertSame(403, $this->mkcalendar('new2')->getStatus());
        $this->assertSame(403, $this->subscribeJson('new2')->getStatus());
    }

    function testReceivedShareIsNeverRefused() {
        $listed = $this->listed();
        $this->setLimit($listed);

        $this->receiveShare('shared', SPlugin::INVITE_ACCEPTED);

        $this->assertSame($listed + 1, $this->listed());
        $this->assertSame(403, $this->mkcalendar('new')->getStatus());
    }

    function testCalendarsOfTheOthersDoNotCount() {
        $this->setLimit($this->listed() + 1);
        $this->caldavBackend->createCalendar('principals/users/54b64eadf6d7d8e41d263e0d', 'other', []);

        $this->assertSame(201, $this->mkcalendar('new')->getStatus());
    }

    function testHiddenShareDoesNotCountAndIsRestoredAtTheLimit() {
        $this->receiveShare('shared', SPlugin::INVITE_ACCEPTED);
        $uri = $this->sabredb->calendarinstances->findOne(['principaluri' => self::PRINCIPAL, 'access' => SPlugin::ACCESS_READ])['uri'];
        $this->assertSame(204, $this->send('DELETE', '/' . $uri)->getStatus());
        $listed = $this->listed();

        $this->setLimit($listed + 1);
        $this->assertSame(201, $this->mkcalendar('new')->getStatus());
        $this->assertSame(403, $this->mkcalendar('refused')->getStatus());

        $source = 'calendars/54b64eadf6d7d8e41d263e0e/shared';
        $this->assertSame(201, $this->subscribeJson('restored', $source)->getStatus());
        $this->assertSame($listed + 2, $this->listed());
    }

    function testInstanceOfAMissingCalendarDoesNotCount() {
        $listed = $this->listed();
        $this->receiveShare('shared', SPlugin::INVITE_ACCEPTED);
        $this->sabredb->calendars->deleteOne(['_id' => $this->sabredb->calendarinstances->findOne(['uri' => 'shared'])['calendarid']]);
        $this->assertSame($listed, $this->listed());

        $this->setLimit($listed + 1);
        $this->assertSame(201, $this->mkcalendar('new1')->getStatus());
        $this->assertSame(403, $this->mkcalendar('new2')->getStatus());
    }

    function testExistingCalendarIsAnsweredAsBelowTheLimit() {
        $this->assertSame(405, $this->mkcalendar('calendar1')->getStatus());
        $this->setLimit(1);
        $this->assertSame(405, $this->mkcalendar('calendar1')->getStatus());
    }

    function testDefaultCalendarIsCreatedForAUserWhoReceivedSharesUpToTheLimit() {
        $id = '54b64eadf6d7d8e41d263e0d';
        $principal = 'principals/users/' . $id;
        for ($i = 0; $i < 256; $i++) {
            $this->receiveShare("shared$i", SPlugin::INVITE_ACCEPTED, $principal);
        }
        $this->assertSame(256, $this->caldavBackend->countCalendarsForUser($principal));

        $home = new CalendarHome(new Backend\Esn($this->sabredb, $this->principalBackend), ['uri' => $principal]);
        $this->assertSame($id, $home->getChild($id)->getName());
        $this->assertSame(257, $this->caldavBackend->countCalendarsForUser($principal));
    }

    function testHomesOfResourcesAndTeamsAreNotLimited() {
        Env::init([UserCollectionLimit::MAX_CALENDARS => 1]);

        foreach (['principals/resources/62b64eadf6d7d8e41d263e0c', 'principals/team-calendars/62b64eadf6d7d8e41d263e0d'] as $principal) {
            $home = new CalendarHome($this->caldavBackend, ['uri' => $principal]);
            foreach (['one', 'two'] as $uri) {
                $home->createExtendedCollection($uri, new \Sabre\DAV\MkCol(['{DAV:}collection', '{urn:ietf:params:xml:ns:caldav}calendar'], []));
            }
            $this->assertSame(2, $this->caldavBackend->countCalendarsForUser($principal));
        }
    }

    function testCountIsServedByAnIndex() {
        $this->assertSame($this->listed(), $this->caldavBackend->countCalendarsForUser(self::PRINCIPAL));

        $owned = ['principaluri' => self::PRINCIPAL];
        foreach ([
            ['distinct' => 'calendarinstances', 'key' => 'calendarid', 'query' => $owned + ['hidden' => ['$ne' => true]]],
            ['count' => 'calendars', 'query' => ['_id' => ['$in' => [new \MongoDB\BSON\ObjectId($this->cal['id'][0])]]]],
            ['count' => 'calendarsubscriptions', 'query' => $owned]
        ] as $command) {
            $plan = json_encode($this->sabredb->command(['explain' => $command])->toArray());
            $this->assertStringNotContainsString('COLLSCAN', $plan);
        }
    }

    private function setLimit(int $limit): void {
        Env::init([UserCollectionLimit::MAX_CALENDARS => $limit]);
    }

    /**
     * Half calendars, half subscriptions
     */
    private function fillTo(int $total): void {
        for ($i = $this->listed(); $i < $total; $i++) {
            $i % 2 ? $this->subscribe("filler$i") : $this->caldavBackend->createCalendar(self::PRINCIPAL, "filler$i", []);
        }
        $this->assertSame($total, $this->listed());
    }

    private function listed(): int {
        return count($this->caldavBackend->getCalendarsForUser(self::PRINCIPAL)) + count($this->caldavBackend->getSubscriptionsForUser(self::PRINCIPAL));
    }

    private function subscribe(string $uri): void {
        $this->caldavBackend->createSubscription(self::PRINCIPAL, $uri, ['{http://calendarserver.org/ns/}source' => new Href(self::SOURCE)]);
    }

    private function receiveShare(string $uri, int $status, string $sharee = self::PRINCIPAL): void {
        $id = $this->caldavBackend->createCalendar('principals/users/54b64eadf6d7d8e41d263e0e', $uri, []);
        $this->caldavBackend->updateInvites($id, [new Sharee([
            'href' => 'mailto:robertocarlos@realmadrid.com',
            'principal' => $sharee,
            'access' => SPlugin::ACCESS_READ,
            'inviteStatus' => $status
        ])]);
        $this->sabredb->calendarinstances->updateOne(['principaluri' => $sharee, 'calendarid' => new \MongoDB\BSON\ObjectId($id[0])], ['$set' => ['share_invitestatus' => $status]]);
    }

    private function mkcalendar(string $uri) {
        return $this->send('MKCALENDAR', "/$uri");
    }

    private function mkcol(string $uri) {
        return $this->send('MKCOL', "/$uri", '<d:mkcol xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:set><d:prop>'
            . '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype></d:prop></d:set></d:mkcol>');
    }

    private function subscribeDav(string $uri) {
        return $this->send('MKCOL', "/$uri", '<d:mkcol xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/"><d:set><d:prop>'
            . '<d:resourcetype><d:collection/><cs:subscribed/></d:resourcetype><cs:source><d:href>/' . self::SOURCE . '</d:href></cs:source></d:prop></d:set></d:mkcol>');
    }

    private function createJson(string $uri) {
        return $this->send('POST', '', json_encode(['id' => $uri, 'dav:name' => $uri]), 'application/json');
    }

    private function subscribeJson(string $uri, string $source = self::SOURCE) {
        return $this->send('POST', '', json_encode(['id' => $uri, 'dav:name' => $uri, 'calendarserver:source' => ['href' => "/$source.json"]]), 'application/json');
    }

    private function send(string $method, string $path, ?string $body = null, string $contentType = 'application/xml') {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $method,
            'HTTP_CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => $contentType === 'application/json' ? 'application/json' : '*/*',
            'REQUEST_URI' => self::HOME . $path,
        ]);
        $request->setBody($body);
        // Production builds a fresh tree per request
        $this->server->tree->markDirty('calendars');

        return $this->request($request);
    }
}
