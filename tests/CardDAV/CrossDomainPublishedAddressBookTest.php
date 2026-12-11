<?php

namespace ESN\CardDAV;

use ESN\Utils\AuthTenant;
use PHPUnit\Framework\Attributes\DataProvider;

require_once ESN_TEST_BASE. '/CardDAV/PluginTestBase.php';

/**
 * Publishing an address book makes it readable by the users of the owner's domain, never by
 * the users of another domain hosted on the same server.
 */
class CrossDomainPublishedAddressBookTest extends PluginTestBase {

    const OTHER_DOMAIN_ID = '54b64eadf6d7d8e41d263f7b';
    const OTHER_USER_ID = '54b64eadf6d7d8e41d263f01';
    const REMOVED_USER_ID = '54b64eadf6d7d8e41d263fff';

    const CARD = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:card\r\nFN:Published card\r\nEND:VCARD\r\n";

    function setUp(): void {
        parent::setUp();

        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID),
            'name' => 'other.org',
            'administrators' => []
        ]);
        $this->esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_USER_ID),
            'firstname' => 'Other',
            'lastname' => 'Tenant',
            'accounts' => [[ 'type' => 'email', 'emails' => [ 'other@other.org' ] ]],
            'domains' => [[ 'domain_id' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID) ]]
        ]);

        $this->carddavBackend->setPublishStatus($this->carddavAddressBook, '{DAV:}read');
        $this->carddavBackend->createCard($this->carddavAddressBook['id'], 'card.vcf', self::CARD);
    }

    function testAUserOfTheOwnerDomainReadsThePublishedAddressBook() {
        $this->authenticateAs($this->userTestId2, SERVER_MOCK_DOMAIN_ID);

        $this->assertEquals(200, $this->makeRequest('GET', $this->bookPath() . '.json')->status);
        $this->assertEquals(200, $this->request($this->rawRequest('GET', $this->bookPath() . '/card.vcf'))->status);
    }

    function testAUserOfAnotherDomainCannotReadThePublishedAddressBook() {
        $this->authenticateAs(self::OTHER_USER_ID, self::OTHER_DOMAIN_ID);

        $this->assertEquals(403, $this->makeRequest('GET', $this->bookPath() . '.json')->status);
        $this->assertEquals(403, $this->request($this->rawRequest('GET', $this->bookPath() . '/card.vcf'))->status);
        $this->assertEquals(403, $this->request($this->rawRequest('PROPFIND', $this->bookPath(), 'application/xml'))->status);
    }

    function testAUserOfAnotherDomainCannotListTheAddressBooksOfTheOwner() {
        $this->authenticateAs(self::OTHER_USER_ID, self::OTHER_DOMAIN_ID);

        $this->assertEquals(403, $this->makeRequest('GET', '/addressbooks/' . $this->userTestId1 . '.json')->status);
        $this->assertEquals(403, $this->request($this->rawRequest('PROPFIND', '/addressbooks/' . $this->userTestId1, 'application/xml'))->status);
    }

    function testAUserOfAnotherDomainCannotSubscribeToThePublishedAddressBook() {
        $this->authenticateAs(self::OTHER_USER_ID, self::OTHER_DOMAIN_ID);

        $response = $this->makeRequest('POST', '/addressbooks/' . self::OTHER_USER_ID . '.json', [
            'id' => 'sub',
            'dav:name' => 'stolen',
            'openpaas:source' => ['_links' => ['self' => ['href' => $this->bookPath() . '.json']]]
        ]);

        $this->assertEquals(403, $response->status);
        $this->assertSame([], $this->carddavBackend->getSubscriptionsForUser('principals/users/' . self::OTHER_USER_ID));
    }

    /**
     * A subscription stored before the domains were isolated, or whose owner changed domain since,
     * points to a book of another domain: it must not keep reading it.
     */
    function testASubscriptionToAnAddressBookOfAnotherDomainGivesNoAccessToItsContacts() {
        $this->carddavBackend->createSubscription('principals/users/' . self::OTHER_USER_ID, 'sub', [
            '{DAV:}displayname' => 'stored before isolation',
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href(ltrim($this->bookPath(), '/'), false)
        ]);
        $this->authenticateAs(self::OTHER_USER_ID, self::OTHER_DOMAIN_ID);
        $subscription = '/addressbooks/' . self::OTHER_USER_ID . '/sub';

        $this->assertNotEquals(200, $this->request($this->rawRequest('GET', $subscription . '/card.vcf'))->status);
        $this->assertStringNotContainsString('Published card', $this->makeRequest('GET', $subscription . '.json')->getBodyAsString());
        $this->assertStringNotContainsString('Published card', $this->request($this->rawRequest('PROPFIND', $subscription, 'application/xml'))->getBodyAsString());
        $this->assertStringNotContainsString('Published card', $this->makeRequest('GET', '/contacts/' . self::OTHER_USER_ID . '.json')->getBodyAsString());
        $this->assertStringNotContainsString('Published card', $this->makeRequest('GET', '/addressbooks/' . self::OTHER_USER_ID . '.json?contacts=true&subscribed=true')->getBodyAsString());
    }

    function testASubscriptionOfTheOwnerDomainStillReadsTheContacts() {
        $this->carddavBackend->createSubscription('principals/users/' . $this->userTestId2, 'sub', [
            '{DAV:}displayname' => 'same domain',
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href(ltrim($this->bookPath(), '/'), false)
        ]);
        $this->authenticateAs($this->userTestId2, SERVER_MOCK_DOMAIN_ID);

        $response = $this->request($this->rawRequest('GET', '/addressbooks/' . $this->userTestId2 . '/sub/card.vcf'));

        $this->assertEquals(200, $response->status);
        $this->assertStringContainsString('Published card', $response->getBodyAsString());
        $this->assertStringContainsString('Published card', $this->makeRequest('GET', '/contacts/' . $this->userTestId2 . '.json')->getBodyAsString());
    }

    function testACardChangeIsNotPublishedToASubscriberOfAnotherDomain() {
        $this->subscribe(self::OTHER_USER_ID);
        $this->subscribe($this->userTestId2);
        $published = $this->recordPublishedMessages();
        $this->authenticateAs($this->userTestId1, SERVER_MOCK_DOMAIN_ID);

        $this->assertEquals(204, $this->updateCard()->status);

        $owners = array_column($published->getArrayCopy(), 'owner');
        $this->assertContains('principals/users/' . $this->userTestId1, $owners);
        $this->assertContains('principals/users/' . $this->userTestId2, $owners);
        $this->assertNotContains('principals/users/' . self::OTHER_USER_ID, $owners);
    }

    static function unresolvableSubscribers(): array {
        return [
            'user removed' => ['principals/users/' . self::REMOVED_USER_ID],
            'id which is not an ObjectId' => ['principals/users/legacy'],
            'principal without id' => ['principals/users']
        ];
    }

    #[DataProvider('unresolvableSubscribers')]
    function testACardChangeIsPublishedDespiteASubscriberWhichDoesNotResolve(string $principalUri) {
        $this->subscribe(self::REMOVED_USER_ID);
        $this->sabredb->addressbooksubscriptions->updateOne(
            ['principaluri' => 'principals/users/' . self::REMOVED_USER_ID],
            ['$set' => ['principaluri' => $principalUri]]
        );
        $this->subscribe($this->userTestId2);
        $published = $this->recordPublishedMessages();
        $this->authenticateAs($this->userTestId1, SERVER_MOCK_DOMAIN_ID);
        $reachableOwners = ['principals/users/' . $this->userTestId1, 'principals/users/' . $this->userTestId2];

        $this->assertEquals(204, $this->updateCard()->status);
        $this->assertEquals($reachableOwners, array_column($published->getArrayCopy(), 'owner'));

        $published->exchangeArray([]);
        $this->assertEquals(204, $this->request($this->rawRequest('DELETE', $this->bookPath() . '/card.vcf'))->status);
        $this->assertEquals($reachableOwners, array_column($published->getArrayCopy(), 'owner'));
    }

    private function subscribe(string $userId) {
        $this->carddavBackend->createSubscription('principals/users/' . $userId, 'sub', [
            '{DAV:}displayname' => 'subscription',
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href(ltrim($this->bookPath(), '/'), false)
        ]);
    }

    private function recordPublishedMessages(): \ArrayObject {
        $published = new \ArrayObject();
        $publisher = $this->createMock(\ESN\Publisher\Publisher::class);
        $publisher->method('publish')->willReturnCallback(function ($topic, $message) use ($published) {
            $published[] = json_decode($message, true);
        });
        $this->server->addPlugin(new \ESN\Publisher\CardDAV\ContactRealTimePlugin($publisher));

        return $published;
    }

    private function updateCard() {
        $request = $this->rawRequest('PUT', $this->bookPath() . '/card.vcf');
        $request->setBody(str_replace('Published card', 'Updated card', self::CARD));

        return $this->request($request);
    }

    private function bookPath(): string {
        return '/addressbooks/' . $this->userTestId1 . '/book1';
    }

    private function authenticateAs(string $userId, string $domainId) {
        $this->authBackend->setAuthTenant(new AuthTenant($userId, $domainId));
    }

    private function rawRequest(string $method, string $uri, string $contentType = 'text/vcard') {
        return \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $method,
            'HTTP_CONTENT_TYPE' => $contentType,
            'HTTP_DEPTH' => '1',
            'REQUEST_URI' => $uri
        ]);
    }
}
