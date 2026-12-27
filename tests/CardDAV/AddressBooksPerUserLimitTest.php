<?php

namespace ESN\CardDAV;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

use ESN\DAV\UserCollectionLimit;
use ESN\Utils\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\MkCol;
use Sabre\DAV\Sharing\Plugin as SPlugin;
use Sabre\DAV\Xml\Element\Sharee;
use Sabre\DAV\Xml\Property\Href;

/**
 * @medium
 */
class AddressBooksPerUserLimitTest extends \ESN\DAV\ServerMock {

    const USER_ID = '54b64eadf6d7d8e41d263e0f';
    const OTHER_ID = '54b64eadf6d7d8e41d263e0e';
    const PRINCIPAL = 'principals/users/' . self::USER_ID;
    const OTHER_PRINCIPAL = 'principals/users/' . self::OTHER_ID;
    const DOMAIN_PRINCIPAL = 'principals/domains/' . SERVER_MOCK_DOMAIN_ID;
    const SOURCE = 'addressbooks/' . self::OTHER_ID . '/source';

    function setUp(): void {
        Env::reset();
        parent::setUp();
        $this->carddavBackend->ensureIndexes();
        $this->server->addPlugin(new \ESN\JSON\Plugin('json'));

        $id = $this->carddavBackend->createAddressBook(self::OTHER_PRINCIPAL, 'source', []);
        $this->carddavBackend->setPublishStatus(['id' => $id, 'principaluri' => self::OTHER_PRINCIPAL, 'uri' => 'source'], '{DAV:}read');
    }

    protected function tearDown(): void {
        Env::reset();
        parent::tearDown();
    }

    public static function additions(): array {
        return [
            'extended MKCOL' => ['mkcol'],
            'JSON creation' => ['createJson'],
            'JSON subscription' => ['subscribeJson'],
        ];
    }

    #[DataProvider('additions')]
    function testAdditionIsAcceptedUpToTheDefaultLimitOnly(string $add) {
        $this->fillTo(255);

        $this->assertSame(201, $this->$add('new1')->getStatus());
        $this->assertSame(256, $this->listed());

        $response = $this->$add('new2');
        $this->assertSame(403, $response->getStatus());
        $this->assertStringContainsString('The user already has the maximum number of address books (256)', $response->getBodyAsString());
        $this->assertSame(256, $this->listed());
        $this->assertSame(0, $this->sabredb->addressbooks->countDocuments(['uri' => 'new2']));
        $this->assertSame(0, $this->sabredb->addressbooksubscriptions->countDocuments(['uri' => 'new2']));
    }

    #[DataProvider('additions')]
    function testUserAboveTheLimitKeepsTheirAddressBooks(string $add) {
        $this->fillTo(257);

        $this->assertSame(403, $this->$add('new')->getStatus());
        $this->assertSame(257, $this->listed());
        $this->assertSame(201, $this->send('PUT', '/book1/new.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:new\r\nFN:New\r\nEND:VCARD\r\n", 'text/vcard')->getStatus());
        $this->assertSame(200, $this->send('GET', '/book1/new.vcf')->getStatus());
        $this->assertSame(207, $this->send('PROPPATCH', '/book1',
            '<d:propertyupdate xmlns:d="DAV:"><d:set><d:prop><d:displayname>Renamed</d:displayname></d:prop></d:set></d:propertyupdate>')->getStatus());
        $this->assertSame(204, $this->send('DELETE', '/book1')->getStatus());
        $this->assertSame(256, $this->listed());
    }

    #[DataProvider('additions')]
    function testNegativeValueDisablesTheLimit(string $add) {
        Env::init([UserCollectionLimit::MAX_ADDRESS_BOOKS => -1]);
        $this->fillTo(256);

        $this->assertSame(201, $this->$add('new')->getStatus());
    }

    function testOwnedSubscribedAndReceivedAddressBooksAreAddedUp() {
        $listed = $this->listed();
        $this->subscribe('subscribed');
        $this->receiveShare('accepted', SPlugin::INVITE_ACCEPTED);
        $this->receiveShare('pending', SPlugin::INVITE_NORESPONSE);
        $this->assertSame($listed + 3, $this->listed());

        $this->setLimit($listed + 4);
        $this->assertSame(201, $this->mkcol('new1')->getStatus());
        $this->assertSame(403, $this->mkcol('new2')->getStatus());
        $this->assertSame(403, $this->subscribeJson('new2')->getStatus());
    }

    function testReceivedShareIsNeverRefused() {
        $listed = $this->listed();
        $this->setLimit($listed);

        $this->receiveShare('shared', SPlugin::INVITE_ACCEPTED);

        $this->assertSame($listed + 1, $this->listed());
        $this->assertSame(403, $this->mkcol('new')->getStatus());
    }

    function testDomainAddressBookSharedWithTheUserCountsAsTheHomeListsIt() {
        $listed = $this->listed();
        $this->receiveShare('dab', SPlugin::INVITE_ACCEPTED, self::DOMAIN_PRINCIPAL);
        $this->assertSame($listed, $this->listed());

        $this->setLimit($listed + 1);
        $this->assertSame(201, $this->mkcol('new1')->getStatus());
        $this->assertSame(403, $this->mkcol('new2')->getStatus());
    }

    function testHiddenShareDoesNotCountAndIsRestoredAtTheLimit() {
        $this->receiveShare('shared', SPlugin::INVITE_ACCEPTED);
        $uri = $this->sabredb->sharedaddressbooks->findOne(['principaluri' => self::PRINCIPAL])['uri'];
        $this->assertSame(204, $this->send('DELETE', '/' . $uri)->getStatus());
        $listed = $this->listed();

        $this->setLimit($listed + 1);
        $this->assertSame(201, $this->mkcol('new')->getStatus());
        $this->assertSame(403, $this->mkcol('refused')->getStatus());
        $this->assertSame(403, $this->subscribeJson('refused')->getStatus());

        $this->home()->createExtendedCollection('restored', new MkCol(
            ['{DAV:}collection', '{http://open-paas.org/contacts}subscribed'],
            ['{http://open-paas.org/contacts}source' => new Href('addressbooks/' . self::OTHER_ID . '/shared')]
        ));
        $this->assertSame($listed + 2, $this->listed());
        $this->assertSame(0, $this->sabredb->addressbooksubscriptions->countDocuments());
    }

    function testExistingAddressBookIsAnsweredAsBelowTheLimit() {
        $this->assertSame(405, $this->mkcol('book1')->getStatus());
        $this->setLimit(1);
        $this->assertSame(405, $this->mkcol('book1')->getStatus());
    }

    function testDefaultAddressBooksAreCreatedForAUserWhoReceivedSharesUpToTheLimit() {
        $principal = 'principals/users/54b64eadf6d7d8e41d263e0c';
        for ($i = 0; $i < 256; $i++) {
            $this->receiveShare("shared$i", SPlugin::INVITE_ACCEPTED, self::OTHER_PRINCIPAL, $principal);
        }
        $this->assertSame(256, $this->carddavBackend->countAddressBooksForUser($principal));

        $home = new AddressBookHome($this->carddavBackend, ['uri' => $principal]);
        $this->assertTrue($home->childExists('contacts'));
        $this->assertTrue($home->childExists('collected'));
        $this->assertSame(258, $this->carddavBackend->countAddressBooksForUser($principal));
    }

    function testHomesOfDomainsAndTeamsAreNotLimited() {
        $this->setLimit(1);
        $homes = [
            new GroupAddressBookHome($this->carddavBackend, ['uri' => self::DOMAIN_PRINCIPAL, 'administrators' => [], 'members' => []]),
            new AddressBookHome($this->carddavBackend, ['uri' => 'principals/team-addressbooks/62b64eadf6d7d8e41d263e0d'])
        ];

        foreach ($homes as $home) {
            foreach (['one', 'two'] as $uri) {
                $home->createExtendedCollection($uri, new MkCol(['{DAV:}collection', '{urn:ietf:params:xml:ns:carddav}addressbook'], []));
            }
            $this->assertSame(2, $this->carddavBackend->countAddressBooksForUser($home->getOwner()));
        }
    }

    function testCountIsServedByAnIndex() {
        $owned = ['principaluri' => self::PRINCIPAL];
        $queries = [
            'addressbooks' => $owned,
            'addressbooksubscriptions' => $owned,
            'sharedaddressbooks' => $owned + ['hidden' => ['$ne' => true]]
        ];

        foreach ($queries as $collection => $query) {
            $plan = $this->sabredb->command(['explain' => ['count' => $collection, 'query' => $query]])->toArray();
            $this->assertStringNotContainsString('COLLSCAN', json_encode($plan));
        }
    }

    private function setLimit(int $limit): void {
        Env::init([UserCollectionLimit::MAX_ADDRESS_BOOKS => $limit]);
    }

    /**
     * Half address books, half subscriptions
     */
    private function fillTo(int $total): void {
        for ($i = $this->listed(); $i < $total; $i++) {
            $i % 2 ? $this->subscribe("filler$i") : $this->carddavBackend->createAddressBook(self::PRINCIPAL, "filler$i", []);
        }
        $this->assertSame($total, $this->listed());
    }

    private function home(): AddressBookHome {
        $this->server->tree->markDirty('addressbooks');

        return $this->server->tree->getNodeForPath('addressbooks/' . self::USER_ID);
    }

    private function listed(): int {
        return count($this->home()->getChildren());
    }

    private function subscribe(string $uri): void {
        $this->carddavBackend->createSubscription(self::PRINCIPAL, $uri, ['{http://open-paas.org/contacts}source' => new Href(self::SOURCE)]);
    }

    private function receiveShare(string $uri, int $status, string $owner = self::OTHER_PRINCIPAL, string $sharee = self::PRINCIPAL): void {
        $id = $this->carddavBackend->createAddressBook($owner, $uri, []);
        $this->carddavBackend->updateInvites($id, [new Sharee([
            'href' => 'mailto:robertocarlos@realmadrid.com',
            'principal' => $sharee,
            'access' => SPlugin::ACCESS_READ,
            'inviteStatus' => $status
        ])]);
    }

    private function mkcol(string $uri) {
        return $this->send('MKCOL', "/$uri", '<d:mkcol xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav"><d:set><d:prop>'
            . '<d:resourcetype><d:collection/><c:addressbook/></d:resourcetype></d:prop></d:set></d:mkcol>');
    }

    private function createJson(string $uri) {
        return $this->send('POST', '', json_encode(['id' => $uri, 'dav:name' => $uri]), 'application/json');
    }

    private function subscribeJson(string $uri) {
        return $this->send('POST', '', json_encode([
            'id' => $uri,
            'dav:name' => $uri,
            'openpaas:source' => ['_links' => ['self' => ['href' => '/' . self::SOURCE . '.json']]]
        ]), 'application/json');
    }

    function testPutOfTwoCardsIsRejected() {
        $card = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:new\r\nFN:New\r\nEND:VCARD\r\n";

        $this->assertSame(400, $this->send('PUT', '/book1/two.vcf', $card . $card, 'text/vcard')->getStatus());
        $this->assertSame(404, $this->send('GET', '/book1/two.vcf')->getStatus());
    }

    private function send(string $method, string $path, ?string $body = null, string $contentType = 'application/xml') {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $method,
            'HTTP_CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => $contentType === 'application/json' ? 'application/json' : '*/*',
            'REQUEST_URI' => '/addressbooks/' . self::USER_ID . $path,
        ]);
        $request->setBody($body);
        // Production builds a fresh tree per request
        $this->server->tree->markDirty('addressbooks');

        return $this->request($request);
    }
}
