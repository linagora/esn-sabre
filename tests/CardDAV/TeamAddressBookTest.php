<?php

namespace ESN\CardDAV;

use ESN\DAV\Sharing\Plugin as SPlugin;
use ESN\Utils\AuthTenant;
use ESN\Utils\TenantType;

require_once ESN_TEST_BASE . '/CardDAV/PluginTestBase.php';

/**
 * Team address books: principals/team-addressbooks/{id}, whose default address book addressbooks/{id}/{id} is shared
 * with the members of the team.
 */
class TeamAddressBookTest extends PluginTestBase {
    const TEAM_ID = '5f1d1e2c46b72521d03f6d01';
    const FOREIGN_TEAM_ID = '5f1d1e2c46b72521d03f6d02';
    const FOREIGN_DOMAIN_ID = '54b64eadf6d7d8e41d263e7b';
    const FOREIGN_USER_ID = '54b64eadf6d7d8e41d263e01';
    const TEAM_PRINCIPAL = 'principals/team-addressbooks/' . self::TEAM_ID;
    const TEAM_BOOK_PATH = '/addressbooks/' . self::TEAM_ID . '/' . self::TEAM_ID;
    const CARD = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:partner\r\nFN:Partner\r\nEMAIL:partner@example.org\r\nEND:VCARD\r\n";

    private $publisher;

    function setUp(): void {
        parent::setUp();

        $this->esndb->domains->insertOne(['_id' => new \MongoDB\BSON\ObjectId(self::FOREIGN_DOMAIN_ID), 'name' => 'foreign.example']);
        $this->esndb->team_addressbooks->insertMany([
            [
                '_id' => new \MongoDB\BSON\ObjectId(self::TEAM_ID),
                'displayName' => 'Sales partners',
                'domainId' => new \MongoDB\BSON\ObjectId(SERVER_MOCK_DOMAIN_ID)
            ],
            [
                '_id' => new \MongoDB\BSON\ObjectId(self::FOREIGN_TEAM_ID),
                'displayName' => 'Foreign partners',
                'domainId' => new \MongoDB\BSON\ObjectId(self::FOREIGN_DOMAIN_ID)
            ]
        ]);

        $this->publisher = new RecordingPublisher();
        $this->server->addPlugin(new Sharing\Plugin());
        $this->server->addPlugin(new SPlugin($this->esndb));
        $this->server->addPlugin(new Sharing\ListenerPlugin($this->carddavBackend));
        $this->server->addPlugin(new \ESN\Publisher\CardDAV\ContactRealTimePlugin($this->publisher));
        $this->server->addPlugin(new \ESN\Publisher\CardDAV\AddressBookRealTimePlugin($this->publisher, $this->carddavBackend));
        $this->server->addPlugin(new \ESN\Publisher\CardDAV\SubscriptionRealTimePlugin($this->publisher, $this->carddavBackend));
    }

    function testTeamAddressBookIsCreatedOnFirstAccess() {
        $this->actAsTechnical();

        $books = $this->listAddressBooks(self::TEAM_ID, 'personal=true');

        $this->assertCount(1, $books);
        $this->assertEquals(self::TEAM_BOOK_PATH . '.json', $books[0]->_links->self->href);
        $this->assertEquals('Sales partners', $books[0]->{'dav:name'});
        $this->assertEquals('team', $books[0]->type);
    }

    function testDomainMembershipAloneGrantsNoAddressBookAccess() {
        $this->provisionTeamAddressBook();
        $this->actAsUser($this->userTestId2);

        $this->assertEquals(403, $this->makeRequest('GET', self::TEAM_BOOK_PATH . '.json')->status);
        $this->assertEquals(403, $this->putCard(self::TEAM_BOOK_PATH . '/partner.vcf')->status);
        $this->assertEmpty($this->listAddressBooks(self::TEAM_ID, 'personal=true'));
        $this->assertNoTeamAddressBookListed($this->userTestId2);
    }

    function testTechnicalTokenSharesTheTeamAddressBook() {
        $this->provisionTeamAddressBook();

        $response = $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        $this->assertEquals(204, $response->status, $response->getBodyAsString());

        $sharedAddressBooks = $this->carddavBackend->getSharedAddressBooksForUser('principals/users/' . $this->userTestId2);
        $this->assertCount(1, $sharedAddressBooks);
        $this->assertEquals(self::TEAM_PRINCIPAL, $sharedAddressBooks[0]['share_owner']);
        $this->assertEquals(SPlugin::INVITE_ACCEPTED, $sharedAddressBooks[0]['share_invitestatus']);
    }

    function testSharedTeamAddressBookIsListedWithPersonalAddressBooks() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        $this->actAsUser($this->userTestId2);

        $teamBooks = $this->teamAddressBooksListedFor($this->userTestId2);

        $this->assertCount(1, $teamBooks);
        $this->assertEquals('/' . trim(self::TEAM_BOOK_PATH, '/') . '.json', $teamBooks[0]->{'openpaas:source'});
        $this->assertEquals('Sales partners', $teamBooks[0]->{'dav:name'});
        $this->assertEquals('team', $teamBooks[0]->type);
        $this->assertEquals(SPlugin::ACCESS_READ, $teamBooks[0]->{'dav:share-access'});
    }

    function testPersonalListingStillLeavesOutAddressBooksDelegatedByUsers() {
        $this->carddavBackend->updateInvites($this->user3Book1Id, [new \Sabre\DAV\Xml\Element\Sharee([
            'href' => 'mailto:' . $this->userTestEmail2,
            'principal' => 'principals/users/' . $this->userTestId2,
            'access' => SPlugin::ACCESS_READ
        ])]);
        $this->actAsUser($this->userTestId2);

        $hrefs = array_map(fn($book) => $book->_links->self->href, $this->listAddressBooks($this->userTestId2, 'personal=true'));

        $this->assertEquals([
            '/addressbooks/' . $this->userTestId2 . '/collected.json',
            '/addressbooks/' . $this->userTestId2 . '/contacts.json',
            '/addressbooks/' . $this->userTestId2 . '/user2book1.json'
        ], $hrefs);
    }

    function testPublicFilterTakesPrecedenceOverPersonalForTeamDelegations() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        $this->actAsUser($this->userTestId2);

        $this->assertCount(1, $this->teamAddressBooksListedFor($this->userTestId2));
        $this->assertEmpty($this->listAddressBooks($this->userTestId2, 'public=true'));
        $this->assertEmpty($this->listAddressBooks($this->userTestId2, 'public=true&personal=true'));
    }

    function testSharedFilterStillIncludesPrivateTeamDelegationsWithPublicAndPersonal() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        $this->actAsUser($this->userTestId2);

        $books = $this->listAddressBooks($this->userTestId2, 'public=true&personal=true&shared=true');

        $this->assertEquals([self::TEAM_BOOK_PATH . '.json'], array_column($books, 'openpaas:source'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('teamBookDisplayNames')]
    function testMobileListingKeepsTheTeamAddressBookName(string $displayName) {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        if ($displayName !== 'Sales partners') {
            $this->assertEquals(204, $this->makeRequest('PROPPATCH', self::TEAM_BOOK_PATH . '.json', ['dav:name' => $displayName])->status);
        }
        $this->server->addPlugin(new MobileRequestPlugin());
        $this->server->tree->getNodeForPath('principals')->addChild(
            new \Sabre\DAVACL\PrincipalCollection($this->principalBackend, 'principals/team-addressbooks')
        );
        $this->actAsUser($this->userTestId2);

        $response = $this->request(new \Sabre\HTTP\Request('PROPFIND', $this->mirrorPathOf($this->userTestId2), [
            'Content-Type' => 'application/xml',
            'Depth' => '0',
            'User-Agent' => 'DAVdroid/1.10.1.1-ose (2/13/18; dav4android; okhttp3) Android/8.1.0'
        ], '<d:propfind xmlns:d="DAV:"><d:prop><d:displayname/><d:resourcetype/></d:prop></d:propfind>'));

        $this->assertEquals(207, $response->status, $response->getBodyAsString());
        $responses = $this->server->xml->expect('{DAV:}multistatus', $response->getBodyAsString())->getResponses();
        $this->assertCount(1, $responses);
        $this->assertSame($displayName, $responses[0]->getResponseProperties()[200]['{DAV:}displayname']);
    }

    static function teamBookDisplayNames(): array {
        return [
            'default name' => ['Sales partners'],
            'renamed source' => ['Key accounts']
        ];
    }

    function testReaderReadsContactsButCannotModifyThem() {
        $this->provisionTeamAddressBook();
        $this->givenTeamCard();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        $this->actAsUser($this->userTestId2);
        $mirrorPath = $this->mirrorPathOf($this->userTestId2);

        $this->assertEquals(200, $this->makeRequest('GET', self::TEAM_BOOK_PATH . '.json')->status);
        $this->assertEquals(200, $this->makeRequest('GET', $mirrorPath . '.json')->status);
        $this->assertEquals(200, $this->getCard(self::TEAM_BOOK_PATH . '/partner.vcf')->status);
        $this->assertEquals(403, $this->putCard(self::TEAM_BOOK_PATH . '/other.vcf')->status);
        $this->assertEquals(403, $this->putCard($mirrorPath . '/other.vcf')->status);
        $this->assertEquals(403, $this->deleteCard($mirrorPath . '/partner.vcf')->status);
    }

    function testWriterCreatesUpdatesAndDeletesContacts() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READWRITE);
        $this->actAsUser($this->userTestId2);
        $mirrorPath = $this->mirrorPathOf($this->userTestId2);

        $this->assertEquals(201, $this->putCard($mirrorPath . '/partner.vcf')->status);
        $this->assertEquals(204, $this->putCard(self::TEAM_BOOK_PATH . '/partner.vcf', str_replace('FN:Partner', 'FN:Partner 2', self::CARD))->status);
        $this->assertStringContainsString('FN:Partner 2', $this->teamCardData('partner.vcf'));
        $this->assertEquals(204, $this->deleteCard($mirrorPath . '/partner.vcf')->status);
        $this->assertNull($this->teamCardData('partner.vcf'));
    }

    function testReaderAndWriterCannotShare() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READWRITE);
        $this->actAsUser($this->userTestId2);

        $response = $this->share(self::TEAM_BOOK_PATH, $this->userTestEmail3, SPlugin::ACCESS_READ);

        $this->assertEquals(403, $response->status);
        $this->assertNoTeamAddressBookListed($this->userTestId3);
    }

    function testSharingAdministratorGrantsChangesAndRevokesAccess() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_ADMINISTRATION);
        $this->actAsUser($this->userTestId2);
        $mirrorPath = $this->mirrorPathOf($this->userTestId2);

        $this->assertEquals(204, $this->share($mirrorPath, $this->userTestEmail3, SPlugin::ACCESS_READ)->status);
        $this->assertEquals(SPlugin::ACCESS_READ, $this->shareAccessOf($this->userTestId3));

        $this->assertEquals(204, $this->share(self::TEAM_BOOK_PATH, $this->userTestEmail3, SPlugin::ACCESS_READWRITE)->status);
        $this->assertEquals(SPlugin::ACCESS_READWRITE, $this->shareAccessOf($this->userTestId3));

        $this->assertEquals(204, $this->share(self::TEAM_BOOK_PATH, $this->userTestEmail3, SPlugin::ACCESS_NOACCESS)->status);
        $this->assertNoTeamAddressBookListed($this->userTestId3);
    }

    function testRevokedUserNoLongerDiscoversNorReadsTheTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->givenTeamCard();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READWRITE);

        $this->assertEquals(204, $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_NOACCESS)->status);

        $this->actAsUser($this->userTestId2);
        $this->assertNoTeamAddressBookListed($this->userTestId2);
        $this->assertEquals(403, $this->makeRequest('GET', self::TEAM_BOOK_PATH . '.json')->status);
        $this->assertEquals(403, $this->getCard(self::TEAM_BOOK_PATH . '/partner.vcf')->status);
    }

    function testTechnicalTokenOfAnotherDomainCannotReachTheTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->authBackend->setAuthTenant(new AuthTenant('technical', self::FOREIGN_DOMAIN_ID, TenantType::Technical));
        $this->server->tree->markDirty('');

        $this->assertEquals(403, $this->share(self::TEAM_BOOK_PATH, $this->userTestEmail2, SPlugin::ACCESS_READ)->status);
        $this->assertEquals(403, $this->makeRequest('GET', self::TEAM_BOOK_PATH . '.json')->status);
        $this->assertEquals(403, $this->makeRequest('DELETE', self::TEAM_BOOK_PATH)->status);
        $this->assertNoTeamAddressBookListed($this->userTestId2);
    }

    function testTeamAddressBookOfAnotherDomainIsUnreachable() {
        $this->actAsTechnical();

        $foreignBookPath = '/addressbooks/' . self::FOREIGN_TEAM_ID . '/' . self::FOREIGN_TEAM_ID;
        $this->assertEquals(403, $this->makeRequest('GET', '/addressbooks/' . self::FOREIGN_TEAM_ID . '.json?personal=true')->status);
        $this->assertEquals(403, $this->share($foreignBookPath, $this->userTestEmail2, SPlugin::ACCESS_READ)->status);

        $this->actAsUser($this->userTestId2);
        $this->assertEquals(403, $this->makeRequest('GET', $foreignBookPath . '.json')->status);
    }

    function testSharingWithAUserOfAnotherDomainIsRejected() {
        $this->provisionTeamAddressBook();

        $response = $this->shareAsTechnical('someone@foreign.example', SPlugin::ACCESS_READ);

        $this->assertEquals(403, $response->status);
    }

    function testTeamAddressBookIsPrivateByDefault() {
        $this->provisionTeamAddressBook();
        $this->actAsUser($this->userTestId3);

        $this->assertEmpty($this->carddavBackend->getAddressBookPublicRight($this->teamAddressBookId()));
        $this->assertEmpty($this->listAddressBooks(self::TEAM_ID, 'public=true'));
        $this->assertEquals(403, $this->subscribe($this->userTestId3)->status);
        $this->assertEmpty($this->carddavBackend->getSubscriptionsForUser('principals/users/' . $this->userTestId3));
    }

    function testTechnicalTokenPublishesTheTeamAddressBook() {
        $this->provisionTeamAddressBook();

        $this->assertEquals(204, $this->publish(self::TEAM_BOOK_PATH)->status);

        $this->assertEquals('{DAV:}read', $this->carddavBackend->getAddressBookPublicRight($this->teamAddressBookId()));
    }

    function testSharingAdministratorPublishesAndUnpublishesTheTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_ADMINISTRATION);
        $this->actAsUser($this->userTestId2);
        $mirrorPath = $this->mirrorPathOf($this->userTestId2);

        $this->assertEquals(204, $this->publish($mirrorPath)->status);
        $this->assertEquals('{DAV:}read', $this->carddavBackend->getAddressBookPublicRight($this->teamAddressBookId()));

        $this->assertEquals(204, $this->makeRequest('POST', $mirrorPath . '.json', ['dav:unpublish-addressbook' => true])->status);
        $this->assertEmpty($this->carddavBackend->getAddressBookPublicRight($this->teamAddressBookId()));
    }

    function testReaderCannotPublishTheTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READWRITE);
        $this->actAsUser($this->userTestId2);

        $this->assertEquals(403, $this->publish(self::TEAM_BOOK_PATH)->status);
        $this->assertEmpty($this->carddavBackend->getAddressBookPublicRight($this->teamAddressBookId()));
    }

    function testUserDiscoversAndSubscribesToThePublishedTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->givenTeamCard();
        $this->publish(self::TEAM_BOOK_PATH);
        $this->actAsUser($this->userTestId3);

        $publicBooks = $this->listAddressBooks(self::TEAM_ID, 'public=true');
        $this->assertEquals([self::TEAM_BOOK_PATH . '.json'], array_map(fn($book) => $book->_links->self->href, $publicBooks));

        $this->assertEquals(201, $this->subscribe($this->userTestId3)->status);
        $subscriptionPath = '/addressbooks/' . $this->userTestId3 . '/team-sub';
        $card = $this->getCard($subscriptionPath . '/partner.vcf');
        $this->assertEquals(200, $card->status);
        $this->assertStringContainsString('FN:Partner', $card->getBodyAsString());
        $this->assertEquals(403, $this->putCard($subscriptionPath . '/other.vcf')->status);

        $subscribed = $this->listAddressBooks($this->userTestId3, 'subscribed=true');
        $this->assertEquals('/' . trim(self::TEAM_BOOK_PATH, '/') . '.json', $subscribed[0]->{'openpaas:source'});

        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId3 . '.json?email=partner@example.org');
        $items = json_decode($response->getBodyAsString())->_embedded->{'dav:item'};
        $this->assertEquals([$subscriptionPath . '/partner.vcf'], array_map(fn($item) => $item->_links->self->href, $items));
    }

    function testReadingThroughASubscriptionCreatesNoAddressBookForTheTeam() {
        $this->provisionTeamAddressBook();
        $this->givenTeamCard();
        $this->publish(self::TEAM_BOOK_PATH);
        $this->actAsUser($this->userTestId3);
        $this->subscribe($this->userTestId3);

        $this->assertEquals(200, $this->getCard('/addressbooks/' . $this->userTestId3 . '/team-sub/partner.vcf')->status);

        $teamBookUris = array_column($this->sabredb->addressbooks->find(['principaluri' => self::TEAM_PRINCIPAL])->toArray(), 'uri');
        $this->assertEquals([self::TEAM_ID], $teamBookUris);
    }

    function testUnpublishingTheTeamAddressBookDeletesItsSubscriptions() {
        $this->provisionTeamAddressBook();
        $this->publish(self::TEAM_BOOK_PATH);
        $this->actAsUser($this->userTestId3);
        $this->subscribe($this->userTestId3);

        $this->actAsTechnical();
        $this->assertEquals(204, $this->makeRequest('POST', self::TEAM_BOOK_PATH . '.json', ['dav:unpublish-addressbook' => true])->status);

        $this->assertEmpty($this->carddavBackend->getSubscriptionsForUser('principals/users/' . $this->userTestId3));
        $this->actAsUser($this->userTestId3);
        $this->assertEmpty($this->listAddressBooks(self::TEAM_ID, 'public=true'));
    }

    function testUserOfAnotherDomainCannotSubscribeToThePublishedTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->givenTeamCard();
        $this->publish(self::TEAM_BOOK_PATH);
        $this->esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::FOREIGN_USER_ID),
            'firstname' => 'Foreign',
            'lastname' => 'User',
            'accounts' => [['type' => 'email', 'emails' => ['someone@foreign.example']]],
            'domains' => [['domain_id' => new \MongoDB\BSON\ObjectId(self::FOREIGN_DOMAIN_ID)]]
        ]);
        $this->authBackend->setAuthTenant(new AuthTenant(self::FOREIGN_USER_ID, self::FOREIGN_DOMAIN_ID));
        $this->server->tree->markDirty('');

        $this->assertEquals(403, $this->subscribe(self::FOREIGN_USER_ID)->status);
        $this->assertEmpty($this->carddavBackend->getSubscriptionsForUser('principals/users/' . self::FOREIGN_USER_ID));

        // A subscription stored anyway reads nothing across domains
        $this->carddavBackend->createSubscription('principals/users/' . self::FOREIGN_USER_ID, 'team-sub', [
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href(trim(self::TEAM_BOOK_PATH, '/'), false)
        ]);
        $this->assertNotEquals(200, $this->getCard('/addressbooks/' . self::FOREIGN_USER_ID . '/team-sub/partner.vcf')->status);
    }

    function testTechnicalTokenRenamesTheTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        $this->actAsTechnical();

        $response = $this->makeRequest('PROPPATCH', self::TEAM_BOOK_PATH . '.json', ['dav:name' => 'Key accounts']);

        $this->assertEquals(204, $response->status);
        $this->assertEquals('Key accounts', $this->listAddressBooks(self::TEAM_ID, 'personal=true')[0]->{'dav:name'});
        $this->actAsUser($this->userTestId2);
        $this->assertEquals('Key accounts', $this->teamAddressBooksListedFor($this->userTestId2)[0]->{'dav:name'});
    }

    function testMembersCannotRenameNorDeleteTheTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_ADMINISTRATION);
        $this->actAsUser($this->userTestId2);

        $this->assertEquals(403, $this->makeRequest('PROPPATCH', self::TEAM_BOOK_PATH . '.json', ['dav:name' => 'Mine'])->status);
        $this->assertEquals(403, $this->makeRequest('DELETE', self::TEAM_BOOK_PATH)->status);
        $this->assertNotNull($this->teamAddressBookId());
    }

    function testDeletingTheTeamAddressBookRemovesItsSharesAndNotifies() {
        $this->provisionTeamAddressBook();
        $this->givenTeamCard();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        $mirrorPath = $this->mirrorPathOf($this->userTestId2);
        $this->actAsTechnical();
        $this->publisher->messages = [];

        $this->assertEquals(204, $this->makeRequest('DELETE', self::TEAM_BOOK_PATH)->status);

        $this->assertEmpty($this->carddavBackend->getSharedAddressBooksForUser('principals/users/' . $this->userTestId2));
        $this->assertEquals(0, $this->sabredb->cards->countDocuments(['carddata' => self::CARD]));
        $this->assertContainsEquals(['sabre:addressbook:deleted', [
            'path' => trim(self::TEAM_BOOK_PATH, '/'),
            'owner' => self::TEAM_PRINCIPAL
        ]], $this->publishedWithoutConnectedUser());
        $this->assertContainsEquals('sabre:addressbook:subscription:deleted', array_column($this->publisher->messages, 0));
        $this->assertContainsEquals(trim($mirrorPath, '/'), array_column(array_column($this->publisher->messages, 1), 'path'));
    }

    function testContactChangeThroughDelegationIdentifiesTheTeamAddressBook() {
        $this->provisionTeamAddressBook();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READWRITE);
        $this->actAsUser($this->userTestId2);
        $mirrorPath = $this->mirrorPathOf($this->userTestId2);
        $this->publisher->messages = [];

        $this->putCard($mirrorPath . '/partner.vcf');

        $created = array_values(array_filter($this->publisher->messages, fn($message) => $message[0] === 'sabre:contact:created'));
        $this->assertEquals(trim(self::TEAM_BOOK_PATH, '/') . '/partner.vcf', $created[0][1]['path']);
        $this->assertEquals(self::TEAM_PRINCIPAL, $created[0][1]['owner']);
        $this->assertEquals('principals/users/' . $this->userTestId2, $created[0][1]['connectedUser']);
        $this->assertEquals(trim($mirrorPath, '/') . '/partner.vcf', $created[1][1]['path']);
        $this->assertEquals(trim(self::TEAM_BOOK_PATH, '/') . '/partner.vcf', $created[1][1]['sourcePath']);
    }

    function testTeamAddressBookContactsAreAggregatedForItsMembers() {
        $this->provisionTeamAddressBook();
        $this->givenTeamCard();
        $this->shareAsTechnical($this->userTestEmail2, SPlugin::ACCESS_READ);
        $this->actAsUser($this->userTestId2);

        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId2 . '.json?email=partner@example.org');

        $this->assertEquals(200, $response->status, $response->getBodyAsString());
        $items = json_decode($response->getBodyAsString())->_embedded->{'dav:item'};
        $this->assertEquals([$this->mirrorPathOf($this->userTestId2) . '/partner.vcf'], array_map(fn($item) => $item->_links->self->href, $items));
    }

    function testTeamAddressBookHomeHasNoAggregatedContacts() {
        $this->actAsTechnical();

        $this->assertEquals(404, $this->makeRequest('GET', '/contacts/' . self::TEAM_ID . '.json')->status);
    }

    private function actAsUser(string $userId): void {
        $this->authBackend->setAuthTenant(new AuthTenant($userId, SERVER_MOCK_DOMAIN_ID));
        $this->server->tree->markDirty('');
    }

    private function actAsTechnical(): void {
        $this->authBackend->setAuthTenant(new AuthTenant('technical', SERVER_MOCK_DOMAIN_ID, TenantType::Technical));
        $this->server->tree->markDirty('');
    }

    private function provisionTeamAddressBook(): void {
        $this->actAsTechnical();
        $this->listAddressBooks(self::TEAM_ID, 'personal=true');
    }

    private function teamAddressBookId(): ?string {
        $book = $this->sabredb->addressbooks->findOne(['principaluri' => self::TEAM_PRINCIPAL, 'uri' => self::TEAM_ID]);

        return $book ? (string) $book['_id'] : null;
    }

    private function givenTeamCard(): void {
        $this->carddavBackend->createCard($this->teamAddressBookId(), 'partner.vcf', self::CARD);
    }

    private function teamCardData(string $uri): ?string {
        $card = $this->carddavBackend->getCard($this->teamAddressBookId(), $uri);

        return $card ? $card['carddata'] : null;
    }

    private function listAddressBooks(string $homeId, string $query): array {
        $response = $this->makeRequest('GET', '/addressbooks/' . $homeId . '.json?' . $query);
        $this->assertEquals(200, $response->status, $response->getBodyAsString());

        return json_decode($response->getBodyAsString())->_embedded->{'dav:addressbook'};
    }

    private function teamAddressBooksListedFor(string $userId): array {
        return array_values(array_filter(
            $this->listAddressBooks($userId, 'personal=true'),
            fn($book) => isset($book->{'openpaas:source'})
        ));
    }

    private function assertNoTeamAddressBookListed(string $userId): void {
        $this->actAsUser($userId);
        $this->assertEmpty($this->teamAddressBooksListedFor($userId));
    }

    private function mirrorPathOf(string $userId): string {
        $sharedAddressBooks = $this->carddavBackend->getSharedAddressBooksForUser('principals/users/' . $userId);

        return '/addressbooks/' . $userId . '/' . $sharedAddressBooks[0]['uri'];
    }

    private function shareAccessOf(string $userId): int {
        return $this->carddavBackend->getSharedAddressBooksForUser('principals/users/' . $userId)[0]['share_access'];
    }

    private function shareAsTechnical(string $email, int $access) {
        $this->actAsTechnical();

        return $this->share(self::TEAM_BOOK_PATH, $email, $access);
    }

    private function share(string $bookPath, string $email, int $access) {
        return $this->makeRequest('POST', $bookPath . '.json', ['dav:share-resource' => ['dav:sharee' => [
            ['dav:href' => 'mailto:' . $email, 'dav:share-access' => $access]
        ]]]);
    }

    private function publish(string $bookPath) {
        return $this->makeRequest('POST', $bookPath . '.json', ['dav:publish-addressbook' => ['privilege' => '{DAV:}read']]);
    }

    private function subscribe(string $userId) {
        return $this->makeRequest('POST', '/addressbooks/' . $userId . '.json', [
            'id' => 'team-sub',
            'dav:name' => 'Sales partners',
            'openpaas:source' => ['_links' => ['self' => ['href' => self::TEAM_BOOK_PATH . '.json']]]
        ]);
    }

    private function putCard(string $path, string $card = self::CARD) {
        return $this->request(new \Sabre\HTTP\Request('PUT', $path, ['Content-Type' => 'text/vcard'], $card));
    }

    private function getCard(string $path) {
        return $this->request(new \Sabre\HTTP\Request('GET', $path));
    }

    private function deleteCard(string $path) {
        return $this->request(new \Sabre\HTTP\Request('DELETE', $path));
    }

    private function publishedWithoutConnectedUser(): array {
        return array_map(function($message) {
            unset($message[1]['connectedUser']);
            return $message;
        }, $this->publisher->messages);
    }
}

class RecordingPublisher implements \ESN\Publisher\Publisher {
    public $messages = [];

    public function publish($topic, $message) {
        $this->messages[] = [$topic, json_decode($message, true)];
    }
}
