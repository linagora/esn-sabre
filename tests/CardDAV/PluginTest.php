<?php

namespace ESN\CardDAV;

use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\ServerPlugin;
use Sabre\VObject\Document;
use Sabre\VObject\ITip\Message;
use \ESN\Utils\TenantType;
use \ESN\Utils\AuthTenant;

require_once ESN_TEST_BASE. '/CardDAV/PluginTestBase.php';

class PluginTest extends PluginTestBase {

    function setUp(): void {
        parent::setUp();

        // TODO: the plugin is added in tests/DAV/ServerMock.php hence we do not
        // add it again in this file. We will need to move those mocks and test cases to this file
        // and uncomment 2 lines below
        //$plugin = new Plugin();
        //$this->server->addPlugin($plugin);
    }

    static function malformedPhotoJCardProvider() {
        foreach (['pho@to', 'pho to', 'phoéto'] as $name) {
            foreach (['filter', 'reject', 'trusted-base'] as $policy) {
                foreach ([false, true] as $existing) {
                    yield $name . ' ' . $policy . ($existing ? ' update' : ' create') => [$name, $policy, $existing];
                }
            }
        }
    }

    #[DataProvider('malformedPhotoJCardProvider')]
    function testMalformedPhotoJCardShouldFailWithoutChangingStoredCard($name, $policy, $existing) {
        $this->server->addPlugin($policy === 'trusted-base'
            ? new InlinePhotoPlugin(InlinePhotoPlugin::MODE_ALLOW, 'https://{fdqn}-drive.linagora.com')
            : new InlinePhotoPlugin($policy));
        $uri = 'malformed-photo.vcf';
        $original = "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:malformed-photo\r\nFN:Original\r\nEND:VCARD\r\n";
        if ($existing) {
            $this->carddavBackend->createCard($this->user1Book1Id, $uri, $original);
        }

        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => 'PUT',
            'HTTP_CONTENT_TYPE' => 'application/vcard+json',
            'REQUEST_URI' => '/addressbooks/' . $this->userTestId1 . '/book1/' . $uri,
        ]);
        $request->setBody(json_encode([
            'vcard',
            [
                ['version', new \stdClass(), 'text', '4.0'],
                ['uid', new \stdClass(), 'text', 'malformed-photo'],
                ['fn', new \stdClass(), 'text', 'Changed'],
                [$name, new \stdClass(), 'uri', $policy === 'trusted-base'
                    ? 'https://evil.test/avatar.jpg' : 'data:image/png;base64,iVBORw0KGgo='],
            ]
        ]));

        $response = $this->request($request);

        $this->assertEquals(415, $response->status);
        $stored = $this->carddavBackend->getCard($this->user1Book1Id, $uri);
        if ($existing) {
            $this->assertSame($original, $stored['carddata']);
        } else {
            $this->assertFalse($stored);
        }
    }

    function testGETAddressBookHomesWithoutTechnicalUser() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'GET',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks',
        ));

        $response = $this->request($request);

        $this->assertEquals(403, $response->status);
        $this->assertStringContainsString('<s:message>Only technical users</s:message>', $response->getBodyAsString());
    }

    function testGETAddressBookHomesWithTechnicalUser() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';
        $this->esndb->users->updateMany(
            [],
            [ '$set' => [ 'domains' => [ [ 'domain_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID) ] ] ] ]
        );
        $this->authBackend->setAuthTenant(new AuthTenant('54b64eadf6d7d8e41d263e0f', $DOMAIN_ID, TenantType::Technical));

        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'GET',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks',
        ));

        $response = $this->request($request);
        $jsonResponse = json_decode($response->getBodyAsString(), true);

        $this->assertEquals(200, $response->status);
        $this->assertEquals([
            '54b64eadf6d7d8e41d263e0f',
            '54b64eadf6d7d8e41d263e0e',
            '54b64eadf6d7d8e41d263e0d',
            '54b64eadf6d7d8e41d263e0c'
        ], $jsonResponse);
    }

    function testPropFindRequestAddressBook() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PROPFIND',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json',
        ));

        $body = '{"properties": ["{DAV:}acl","uri"]}';
        $request->setBody($body);
        $response = $this->request($request);
        $jsonResponse = json_decode($response->getBodyAsString(), true);

        $this->assertEquals(200, $response->status);
        $this->assertEquals(['dav:read', 'dav:write'], $jsonResponse['{DAV:}acl']);
        $this->assertEquals('book1', $jsonResponse['uri']);
    }

    #[DataProvider('invalidPropFindBodies')]
    function testJsonPropFindOnAddressBookWithInvalidBodyIsBadRequest(string $body) {
        $response = $this->jsonRequestOnBook1('PROPFIND', $body);

        $this->assertEquals(400, $response->status);
    }

    static function invalidPropFindBodies(): array {
        return [
            'no body' => [''],
            'malformed JSON' => ['{x'],
            'JSON scalar' => ['42'],
            'missing properties' => ['{}'],
            'properties not an array' => ['{"properties": "uri"}'],
            'properties not a list' => ['{"properties": {"a": "uri"}}'],
            'non string property' => ['{"properties": ["uri", 1]}'],
        ];
    }

    #[DataProvider('invalidPropPatchBodies')]
    function testJsonPropPatchOnAddressBookWithInvalidBodyIsBadRequest(string $body) {
        $response = $this->jsonRequestOnBook1('PROPPATCH', $body);

        $this->assertEquals(400, $response->status);
    }

    static function invalidPropPatchBodies(): array {
        return [
            'no body' => [''],
            'malformed JSON' => ['{x'],
            'JSON array' => ['["dav:name"]'],
            'array name' => ['{"dav:name":["x"]}'],
            'object description' => ['{"carddav:description":{"a":1}}'],
            'numeric name' => ['{"dav:name":1}'],
            'name with an XML-illegal character' => ['{"dav:name":"Team\\u0001"}'],
            'description with an XML-illegal character' => ['{"carddav:description":"\\u001f"}'],
            'name with a U+FFFE noncharacter' => ['{"dav:name":"Team\\ufffe"}'],
        ];
    }

    function testJsonPropPatchWithArrayNameDoesNotStoreIt() {
        $displayName = $this->getAddressBookByUri('book1')['{DAV:}displayname'];

        $this->jsonRequestOnBook1('PROPPATCH', '{"dav:name":["x"]}');

        $this->assertSame($displayName, $this->getAddressBookByUri('book1')['{DAV:}displayname']);
    }

    private function jsonRequestOnBook1(string $method, string $body) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => $method,
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json',
        ));
        $request->setBody($body);

        return $this->request($request);
    }

    function testPropFindAclOfAddressBook() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PROPFIND',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json',
        ));

        $body = '{"properties": ["acl"]}';
        $request->setBody($body);
        $response = $this->request($request);
        $jsonResponse = json_decode($response->getBodyAsString(), true);

        $this->assertEquals(200, $response->status);
        $this->assertEquals([
            [
                'privilege' => '{DAV:}all',
                'principal' => 'principals/users/54b64eadf6d7d8e41d263e0f',
                'protected' => true
            ]
        ], $jsonResponse['acl']);
    }

    function testPropFindAclOfPublishedAddressBook() {
        $this->carddavBackend->setPublishStatus($this->carddavAddressBook, '{DAV:}read');

        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PROPFIND',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json',
        ));

        $body = '{"properties": ["acl"]}';
        $request->setBody($body);
        $response = $this->request($request);
        $jsonResponse = json_decode($response->getBodyAsString(), true);

        $this->assertEquals(200, $response->status);
        $this->assertEquals([
            [
                'privilege' => '{DAV:}all',
                'principal' => 'principals/users/54b64eadf6d7d8e41d263e0f',
                'protected' => true
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => '{DAV:}authenticated'
            ]
        ], $jsonResponse['acl']);
    }

    function testProppatchDefaultAddressBook() {
        $contactsAddressBook = array(
            'uri' => 'contacts',
            'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
        );

        $this->carddavBackend->createAddressBook($contactsAddressBook['principaluri'],
            $contactsAddressBook['uri'],
            [
                '{DAV:}displayname' => 'contacts',
                '{urn:ietf:params:xml:ns:carddav}addressbook-description' => 'Contacts description'
            ]);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);

        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PROPPATCH',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/contacts.json',
        ));

        $data = [ 'dav:name' => 'Patched name' ];
        $request->setBody(json_encode($data));

        $response = $this->request($request);
        $this->assertEquals(403, $response->status);
    }

    function testProppatchCollectedAddressBook() {
        $collectedAddressBook = array(
            'uri' => 'collected',
            'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
        );

        $returnValue =  $this->carddavBackend->createAddressBook($collectedAddressBook['principaluri'],
            $collectedAddressBook['uri'],
            [
                '{DAV:}displayname' => 'collected',
                '{urn:ietf:params:xml:ns:carddav}addressbook-description' => 'Collected description'
            ]);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);

        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PROPPATCH',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/collected.json',
        ));

        $data = [ 'dav:name' => 'Patched name' ];
        $request->setBody(json_encode($data));

        $response = $this->request($request);
        $this->assertEquals(403, $response->status);
    }

    function testXmlProppatchSetDisplaynameOnContactsAddressBookIsRefused() {
        $this->createDefaultAddressBook('contacts');

        $response = $this->xmlProppatch('contacts',
            '<d:set><d:prop><d:displayname>Renamed</d:displayname></d:prop></d:set>');

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('403 Forbidden', $response->getBodyAsString());
        $this->assertEquals('contacts', $this->getAddressBookByUri('contacts')['{DAV:}displayname']);
    }

    function testXmlProppatchSetDescriptionOnCollectedAddressBookIsRefused() {
        $this->createDefaultAddressBook('collected');

        $response = $this->xmlProppatch('collected',
            '<d:set><d:prop><card:addressbook-description>Changed</card:addressbook-description></d:prop></d:set>');

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('403 Forbidden', $response->getBodyAsString());
        $this->assertEquals('collected description',
            $this->getAddressBookByUri('collected')['{urn:ietf:params:xml:ns:carddav}addressbook-description']);
    }

    function testXmlProppatchRemoveDisplaynameOnCollectedAddressBookIsRefused() {
        $this->createDefaultAddressBook('collected');

        $response = $this->xmlProppatch('collected',
            '<d:remove><d:prop><d:displayname/></d:prop></d:remove>');

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('403 Forbidden', $response->getBodyAsString());
        $this->assertEquals('collected', $this->getAddressBookByUri('collected')['{DAV:}displayname']);
    }

    function testXmlProppatchSetDisplaynameOnOtherAddressBookIsAllowed() {
        $response = $this->xmlProppatch('book1',
            '<d:set><d:prop><d:displayname>Renamed</d:displayname></d:prop></d:set>');

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('200 OK', $response->getBodyAsString());
        $this->assertEquals('Renamed', $this->getAddressBookByUri('book1')['{DAV:}displayname']);
    }

    private function createDefaultAddressBook(string $uri) {
        $this->carddavBackend->createAddressBook($this->carddavAddressBook['principaluri'], $uri, [
            '{DAV:}displayname' => $uri,
            '{urn:ietf:params:xml:ns:carddav}addressbook-description' => $uri . ' description'
        ]);
    }

    private function xmlProppatch(string $addressBookUri, string $update) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'PROPPATCH',
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/' . $addressBookUri,
        ]);
        $request->setBody('<?xml version="1.0"?>'
            . '<d:propertyupdate xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav">'
            . $update . '</d:propertyupdate>');

        return $this->request($request);
    }

    private function getAddressBookByUri(string $uri): array {
        $addressBooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);

        return array_values(array_filter($addressBooks, fn($addressBook) => $addressBook['uri'] === $uri))[0];
    }

    function testProppatchAddressBook() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PROPPATCH',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json',
        ));

        $patchedName = 'Patched name';
        $patchedDescription = 'Patched description';
        $data = [
            'dav:name' => $patchedName,
            'carddav:description' => $patchedDescription
        ];
        $request->setBody(json_encode($data));

        $response = $this->request($request);
        $this->assertEquals(204, $response->status);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);

        $patchedAddressBook;

        foreach ($addressbooks as $addressbook) {
            if ($addressbook['uri'] === 'book1') {
                $patchedAddressBook = $addressbook;
                break;
            }
        }

        $this->assertEquals($patchedName, $patchedAddressBook['{DAV:}displayname']);
        $this->assertEquals($patchedDescription, $patchedAddressBook['{urn:ietf:params:xml:ns:carddav}addressbook-description']);
    }

    function testProppatchGroupAddressBook() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';

        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID),
            'administrators' => [
                [
                    'user_id' => $this->userTestId1
                ]
            ]
        ]);

        $this->esndb->users->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($this->userTestId1)],
            ['$set' => ['domains' => [['domain_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID)]]]]
        );
        $this->authBackend->setAuthTenant(new AuthTenant($this->userTestId1, $DOMAIN_ID));

        $domainBook1Id = $this->createAddressBook('principals/domains/' . $DOMAIN_ID, 'domainAB');

        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PROPPATCH',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domainAB.json',
        ));

        $patchedName = 'Patched name';
        $patchedDescription = 'Patched description';
        $patchedState = 'disabled';
        $data = [
            'dav:name' => $patchedName,
            'carddav:description' => $patchedDescription,
            'state' => $patchedState
        ];
        $request->setBody(json_encode($data));

        $response = $this->request($request);
        $this->assertEquals(204, $response->status);

        $addressbooks = $this->carddavBackend->getAddressBooksFor('principals/domains/' . $DOMAIN_ID);
        $this->assertCount(1, $addressbooks);

        $this->assertEquals($patchedName, $addressbooks[0]['{DAV:}displayname']);
        $this->assertEquals($patchedDescription, $addressbooks[0]['{urn:ietf:params:xml:ns:carddav}addressbook-description']);
        $this->assertEquals($patchedState, $addressbooks[0]['{http://open-paas.org/contacts}state']);
    }

    function testDeleteDefaultAddressBook() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'DELETE',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/contacts.json',
        ));

        $contactsAddressBook = array(
            'uri' => 'contacts',
            'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
        );

        $this->carddavBackend->createAddressBook($contactsAddressBook['principaluri'],
            $contactsAddressBook['uri'],
            [
                '{DAV:}displayname' => 'contacts',
                '{urn:ietf:params:xml:ns:carddav}addressbook-description' => 'Contacts description'
            ]);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);

        $response = $this->request($request);
        $this->assertEquals(403, $response->status);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);
    }

    function testDeleteCollectedAddressBook() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'DELETE',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/collected.json',
        ));

        $collectedAddressBook = array(
            'uri' => 'collected',
            'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
        );

        $this->carddavBackend->createAddressBook($collectedAddressBook['principaluri'],
            $collectedAddressBook['uri'],
            [
                '{DAV:}displayname' => 'collected',
                '{urn:ietf:params:xml:ns:carddav}addressbook-description' => 'Collected description'
            ]);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);

        $response = $this->request($request);
        $this->assertEquals(403, $response->status);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);
    }

    function testDeleteAddressBook() {
        $this->carddavBackend->createSubscription(
            'principals/users/' . $this->userTestId2,
            'book2',
            [
                '{DAV:}displayname' => 'Book 1',
                '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href('addressbooks/54b64eadf6d7d8e41d263e0f/book1', false)
            ]
        );

        $subscriptions = $this->carddavBackend->getSubscriptionsForUser('principals/users/'. $this->userTestId2);
        $this->assertCount(1, $subscriptions);

        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'DELETE',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json',
        ));

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);

        $response = $this->request($request);
        $this->assertEquals(204, $response->status);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(2, $addressbooks);

        $subscriptions = $this->carddavBackend->getSubscriptionsForUser('principals/users/'. $this->userTestId2);
        $this->assertCount(0, $subscriptions);
    }

    function testGetContacts() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'GET',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json?limit=3',
        ));

        $response = $this->request($request);
        $jsonResponse = json_decode($response->getBodyAsString(), true);

        $this->assertEquals(200, $response->status);
        $this->assertCount(3, $jsonResponse['_embedded']['dav:item']);
    }

    function testGetContactsUnknownAddressBook() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'GET',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.jaysun'
        ));

        $request->setBody(json_encode($this->timeRangeData));
        $response = $this->request($request);
        $this->assertEquals($response->status, 404);
    }

    function testGetContactsWrongCollection() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'GET',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/calendars/54b64eadf6d7d8e41d263e0f/calendar2.json'
        ));

        $request->setBody(json_encode($this->timeRangeData));
        $response = $this->request($request);
        $this->assertEquals($response->status, 404);
    }

    function testGetAllContacts() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'GET',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json',
        ));

        $response = $this->request($request);
        $jsonResponse = json_decode($response->getBodyAsString());
        $this->assertEquals($response->status, 200);
        $this->assertEquals($jsonResponse->{'_links'}->self->href, '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json');
        $cards = $jsonResponse->{'_embedded'}->{'dav:item'};
        $this->assertEquals(count($cards), 4);
        $this->assertEquals($cards[0]->{'_links'}->self->href, '/addressbooks/54b64eadf6d7d8e41d263e0f/book1/card1');
        $this->assertEquals($cards[0]->data[0], 'vcard');
        $this->assertEquals($cards[0]->data[1][0][3], 'd');
    }

    function testGetContactsOffset() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'GET',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json?limit=1&offset=1&sort=fn'
        ));

        $response = $this->request($request);
        $jsonResponse = json_decode($response->getBodyAsString());
        $this->assertEquals($response->status, 200);
        $this->assertEquals($jsonResponse->{'_links'}->self->href, '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json');
        $cards = $jsonResponse->{'_embedded'}->{'dav:item'};
        $this->assertCount(1, $cards);
        $this->assertEquals($cards[0]->{'_links'}->self->href, '/addressbooks/54b64eadf6d7d8e41d263e0f/book1/card3');
        $this->assertEquals($cards[0]->data[0], 'vcard');
        $this->assertEquals($cards[0]->data[1][0][3], 'b');
    }

    function testGetContactsOffsetAcceptsIdSort() {
        $response = $this->makeRequest('GET', '/addressbooks/' . $this->userTestId1 . '/book1.json?limit=2&offset=1&sort=_id');

        $this->assertSame(200, $response->status);
        $this->assertCount(2, json_decode($response->getBodyAsString())->{'_embedded'}->{'dav:item'});
    }

    function testGetContactsTreatsAnEmptySortAsNoSort() {
        $path = '/addressbooks/' . $this->userTestId1 . '/book1.json';
        $hrefs = function ($response) {
            $this->assertSame(200, $response->status);

            return array_map(fn($item) => basename($item->{'_links'}->self->href),
                json_decode($response->getBodyAsString())->{'_embedded'}->{'dav:item'});
        };

        $this->assertSame($hrefs($this->makeRequest('GET', $path . '?limit=2&offset=0')),
            $hrefs($this->makeRequest('GET', $path . '?limit=2&offset=0&sort=')));
        $this->assertSame($hrefs($this->makeRequest('GET', $path)), $hrefs($this->makeRequest('GET', $path . '?sort=')));
    }

    #[DataProvider('invalidOffsetPaginationParameters')]
    function testGetContactsRejectsInvalidOffsetPaginationParameters(string $query, string $expectedMessage) {
        $response = $this->makeRequest('GET', '/addressbooks/' . $this->userTestId1 . '/book1.json?' . $query);

        $this->assertSame(400, $response->status);
        $this->assertStringContainsString($expectedMessage, $response->getBodyAsString());
    }

    static function invalidOffsetPaginationParameters() {
        return [
            'negative offset' => ['limit=5&offset=-1', 'offset must be a non-negative integer'],
            'non-numeric offset' => ['limit=5&offset=abc', 'offset must be a non-negative integer'],
            'non-numeric limit' => ['limit=abc&offset=0', 'limit must be a non-negative integer'],
            'negative limit' => ['limit=-5&offset=0', 'limit must be a non-negative integer'],
            'offset array' => ['limit=5&offset[]=1', 'offset must be a non-negative integer'],
            'unknown sort' => ['limit=5&offset=0&sort=tel', 'sort must be fn, email or _id'],
            'unknown sort without offset' => ['sort=carddata', 'sort must be fn, email or _id'],
            'sort array' => ['limit=5&offset=0&sort[]=fn', 'sort must be fn, email or _id']
        ];
    }

    #[DataProvider('sortedCards')]
    function testCursorPagesUseRequestedSortAndOrder(string $sort, string $order, array $expected) {
        $this->addEmailsToContacts();

        $path = '/addressbooks/' . $this->userTestId1 . '/book1.json?sort=' . $sort . '&order=' . $order . '&limit=2';
        $first = $this->makeRequest('GET', $path);
        $this->assertSame(200, $first->status);
        $firstBody = json_decode($first->getBodyAsString());
        $this->assertSame('/addressbooks/' . $this->userTestId1 . '/book1.json', $firstBody->{'_links'}->self->href);
        $this->assertObjectHasProperty('dav:syncToken', $firstBody);
        $this->assertNotEmpty($firstBody->next);
        $this->assertObjectNotHasProperty('next', $firstBody->{'_links'});

        $last = $this->makeRequest('GET', $path . '&after=' . urlencode($firstBody->next));
        $this->assertSame(200, $last->status);
        $lastBody = json_decode($last->getBodyAsString());
        $items = array_merge($firstBody->{'_embedded'}->{'dav:item'}, $lastBody->{'_embedded'}->{'dav:item'});
        $this->assertSame($expected, array_map(fn($item) => basename($item->{'_links'}->self->href), $items));
        $this->assertObjectNotHasProperty('next', $lastBody);
        $preferred = array_values(array_filter($items, fn($item) => basename($item->{'_links'}->self->href) === 'card4'))[0];
        $emails = array_values(array_filter($preferred->data[1], fn($property) => $property[0] === 'email'));
        $this->assertSame('zoe@example.org', $emails[0][3]);
    }

    static function sortedCards() {
        return [
            'name ascending' => ['fn', 'asc', ['card4', 'card3', 'card2', 'card1']],
            'name descending' => ['fn', 'desc', ['card1', 'card2', 'card3', 'card4']],
            'email ascending' => ['email', 'asc', ['card1', 'card2', 'card3', 'card4']],
            'email descending' => ['email', 'desc', ['card4', 'card3', 'card2', 'card1']]
        ];
    }

    #[DataProvider('differentSortFields')]
    function testCursorCannotChangeSort(string $cursorSort, string $requestedSort) {
        $this->addEmailsToContacts();

        $path = '/addressbooks/' . $this->userTestId1 . '/book1.json';
        $first = $this->makeRequest('GET', $path . '?sort=' . $cursorSort . '&limit=1');
        $this->assertSame(200, $first->status);
        $cursor = urlencode(json_decode($first->getBodyAsString())->next);

        $response = $this->makeRequest('GET', $path . '?sort=' . $requestedSort . '&after=' . $cursor);
        $this->assertSame(400, $response->status);
    }

    static function differentSortFields() {
        return [['fn', 'email'], ['email', 'fn']];
    }

    function testEmailSortWithOffsetKeepsAscendingOffsetPagination() {
        $this->addEmailsToContacts();

        $path = '/addressbooks/' . $this->userTestId1 . '/book1.json?sort=email&order=desc&limit=2&offset=0';
        $first = $this->makeRequest('GET', $path);
        $this->assertSame(200, $first->status);
        $firstBody = json_decode($first->getBodyAsString());
        $firstCards = array_map(fn($item) => basename($item->{'_links'}->self->href), $firstBody->{'_embedded'}->{'dav:item'});
        $this->assertSame(['card1', 'card2'], $firstCards);
        $this->assertObjectNotHasProperty('next', $firstBody);
        $this->assertStringContainsString('offset=2', $firstBody->{'_links'}->next->href);

        $last = $this->makeRequest('GET', $firstBody->{'_links'}->next->href);
        $this->assertSame(200, $last->status);
        $lastBody = json_decode($last->getBodyAsString());
        $lastCards = array_map(fn($item) => basename($item->{'_links'}->self->href), $lastBody->{'_embedded'}->{'dav:item'});
        $this->assertSame(['card3', 'card4'], $lastCards);
        $this->assertObjectNotHasProperty('next', $lastBody->{'_links'});
    }

    function testEmailSortWithSearchUsesAscendingFilteredListing() {
        $this->addEmailsToContacts();

        $response = $this->makeRequest('GET', '/addressbooks/' . $this->userTestId1 . '/book1.json?sort=email&search=example.org');
        $this->assertSame(200, $response->status);
        $body = json_decode($response->getBodyAsString());
        $cards = array_map(fn($item) => basename($item->{'_links'}->self->href), $body->{'_embedded'}->{'dav:item'});
        $this->assertSame(['card2', 'card3', 'card4'], $cards);
        $this->assertObjectNotHasProperty('next', $body);
    }

    private function searchContacts(string $query) {
        return $this->makeRequest('GET', '/addressbooks/' . $this->userTestId1 . '/book1.json?' . $query);
    }

    private function searchedCards($response): array {
        $body = json_decode($response->getBodyAsString());
        return array_map(fn($item) => basename($item->{'_links'}->self->href), $body->{'_embedded'}->{'dav:item'});
    }

    function testSearchIsALiteralSubstringMatch() {
        $this->addEmailsToContacts();

        $response = $this->searchContacts('search=' . urlencode('ALPHA@EXAMPLE.ORG'));
        $this->assertSame(200, $response->status);
        $this->assertSame(['card2'], $this->searchedCards($response));

        // "." is not a wildcard
        $response = $this->searchContacts('search=' . urlencode('alpha@example.or.'));
        $this->assertSame(200, $response->status);
        $this->assertSame([], $this->searchedCards($response));
    }

    function testSearchWithRegexMetacharactersIsNotAnError() {
        foreach (['(p', '[abc', '\\', '*abc', '(a+)+$'] as $search) {
            $response = $this->searchContacts('search=' . urlencode($search));
            $this->assertSame(200, $response->status, $search);
            $this->assertSame([], $this->searchedCards($response), $search);
        }
    }

    function testSearchShorterThanTheMinimumReturnsNoContact() {
        $this->addEmailsToContacts();

        $response = $this->searchContacts('search=al&limit=1');
        $this->assertSame(200, $response->status);
        $this->assertSame([], $this->searchedCards($response));
        $this->assertObjectNotHasProperty('next', json_decode($response->getBodyAsString())->{'_links'});
    }

    function testSearchMinimumLengthIsConfigurable() {
        $this->addEmailsToContacts();
        \ESN\Utils\Env::init([ContactFilters::SEARCH_MIN_LENGTH_SETTING => 0]);
        try {
            $response = $this->searchContacts('search=zo');
            $this->assertSame(200, $response->status);
            $this->assertSame(['card4'], $this->searchedCards($response));
        } finally {
            \ESN\Utils\Env::reset();
        }
    }

    function testSearchAsAnArrayIsABadRequest() {
        $response = $this->searchContacts('search[]=alpha&search[]=bravo');
        $this->assertSame(400, $response->status);
    }

    function testSearchNotInUtf8IsABadRequest() {
        $response = $this->searchContacts('search=%FF%FE%FD');
        $this->assertSame(400, $response->status);
    }

    function testEquivalentEmailsPaginateInOppositeOrdersWithoutDuplicates() {
        $this->addEmailsToContacts();

        $this->carddavBackend->updateCard($this->user1Book1Id, 'card3', "BEGIN:VCARD\r\nFN:b\r\nEMAIL:ALPHA@example.org\r\nEND:VCARD\r\n");
        $seen = [];
        foreach (['asc', 'desc'] as $order) {
            $path = '/addressbooks/' . $this->userTestId1 . '/book1.json?sort=email&order=' . $order . '&limit=1';
            $next = null;
            $seen[$order] = [];
            do {
                $response = $this->makeRequest('GET', $path . ($next === null ? '' : '&after=' . urlencode($next)));
                $this->assertSame(200, $response->status);
                $body = json_decode($response->getBodyAsString());
                $seen[$order][] = basename($body->{'_embedded'}->{'dav:item'}[0]->{'_links'}->self->href);
                $this->assertLessThanOrEqual(4, count($seen[$order]));
                $next = $body->next ?? null;
            } while ($next !== null);
        }
        $this->assertEqualsCanonicalizing(['card1', 'card2', 'card3', 'card4'], $seen['asc']);
        $this->assertSame(array_reverse($seen['asc']), $seen['desc']);
    }

    private function addEmailsToContacts() {
        // Email and name orders differ; the preferred email of card4 is deliberately not its first one.
        $emailLines = [
            'card1' => '',
            'card2' => "EMAIL:alpha@example.org\r\n",
            'card3' => "EMAIL:BRAVO@example.org\r\n",
            'card4' => "EMAIL:aardvark@example.org\r\nEMAIL;TYPE=PREF:zoe@example.org\r\n"
        ];
        foreach ($emailLines as $uri => $lines) {
            $data = str_replace('END:VCARD', $lines . 'END:VCARD', $this->carddavCards[$uri]);
            $this->carddavBackend->updateCard($this->user1Book1Id, $uri, $data);
        }
    }

    function testCreateAddressBook() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'POST',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f.json',
        ));

        $addressbook = [
            'id' => 'ID',
            'dav:name' => 'NAME',
            'carddav:description' => 'DESCRIPTION',
            'dav:acl' => ['dav:read'],
            'type' => 'social',
            'state' => 'enabled'
        ];

        $request->setBody(json_encode($addressbook));
        $response = $this->request($request);

        $jsonResponse = json_decode($response->getBodyAsString());
        $this->assertEquals(201, $response->status);

        $addressBooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(4, $addressBooks);

        $createdAddressBook;

        foreach ($addressBooks as $addressBook) {
            if ($addressBook['uri'] === $addressbook['id']) {
                $createdAddressBook = $addressBook;
            }
        }

        $this->assertEquals('NAME', $createdAddressBook['{DAV:}displayname']);
        $this->assertEquals('DESCRIPTION', $createdAddressBook['{urn:ietf:params:xml:ns:carddav}addressbook-description']);
        $this->assertEquals(new \MongoDB\Model\BSONArray(['dav:read']), $createdAddressBook['{DAV:}acl']);
        $this->assertEquals('social', $createdAddressBook['{http://open-paas.org/contacts}type']);
        $this->assertEquals('enabled', $createdAddressBook['{http://open-paas.org/contacts}state']);
    }

    #[DataProvider('nonStringAddressBookProperties')]
    function testCreateAddressBookWithNonStringPropertyIsBadRequest(array $properties) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'POST',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f.json',
        ));

        $request->setBody(json_encode(['id' => 'ID'] + $properties));
        $response = $this->request($request);

        $this->assertEquals(400, $response->status);
        $this->assertCount(3, $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']));
    }

    static function nonStringAddressBookProperties(): array {
        return [
            'array name' => [['dav:name' => ['x']]],
            'object description' => [['carddav:description' => ['a' => 1]]],
            'array type' => [['type' => ['user']]],
            'numeric state' => [['state' => 1]],
            'name with an XML-illegal character' => [['dav:name' => "Team\x01"]],
            'description with an XML-illegal character' => [['carddav:description' => "\x1f"]],
            'type with an XML-illegal character' => [['type' => "user\x0b"]],
        ];
    }

    #[DataProvider('rejectedAddressBookCreations')]
    function testRejectedAddressBookCreationAnswersTheReason(string $body, string $expectedMessage) {
        $request = new \Sabre\HTTP\Request('POST', '/addressbooks/54b64eadf6d7d8e41d263e0f.json',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $body);

        $response = $this->request($request);

        $this->assertEquals(400, $response->status);
        $this->assertStringContainsString($expectedMessage, $response->getBodyAsString());
    }

    static function rejectedAddressBookCreations(): array {
        return [
            'missing id' => ['{"dav:name":"no id"}', 'id must be a non-empty string'],
            'body not an object' => ['[]', 'A JSON object body is required'],
            'empty body' => ['', 'A JSON object body is required'],
            'subscription without id' => ['{"openpaas:source":{"_links":{"self":{"href":"/addressbooks/a/b.json"}}}}',
                'id must be a non-empty string'],
            'subscription to an address book home' => [
                '{"id":"a","openpaas:source":{"_links":{"self":{"href":"/addressbooks/54b64eadf6d7d8e41d263e0f.json"}}}}',
                'A subscription source must be an address book'],
        ];
    }

    function testCreateAddressBookMissingId() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'POST',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f.json',
        ));

        $addressbook = [
            'id' => ''
        ];

        $request->setBody(json_encode($addressbook));
        $response = $this->request($request);

        $jsonResponse = json_decode($response->getBodyAsString());
        $this->assertEquals(400, $response->status);

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->carddavAddressBook['principaluri']);
        $this->assertCount(3, $addressbooks);
    }

    function testTimeRangeWrongNode() {
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'POST',
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/54b64eadf6d7d8e41d263e0f/book1.json',
        ));

        $request->setBody(json_encode($this->timeRangeData));
        $response = $this->request($request);
        $this->assertEquals($response->status, 501);
    }

    function testCreateCardInDomainMembersAsAdminShouldFail() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';

        // Create domain with admin user
        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID),
            'administrators' => [
                [
                    'user_id' => $this->userTestId1
                ]
            ]
        ]);

        // Create domain-members addressbook
        $this->createAddressBook('principals/domains/' . $DOMAIN_ID, 'domain-members');

        // Try to create a card as admin user (should fail)
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PUT',
            'HTTP_CONTENT_TYPE' => 'text/vcard',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domain-members/test.vcf',
        ));

        $vcard = "BEGIN:VCARD\r\n" .
                 "VERSION:4.0\r\n" .
                 "FN:Test User\r\n" .
                 "END:VCARD\r\n";

        $request->setBody($vcard);
        $response = $this->request($request);

        $this->assertEquals(403, $response->status);
    }

    #[DataProvider('domainMembersPathVariants')]
    function testCreateCardInDomainMembersAsAdminThroughPathVariantShouldFail(string $prefix) {
        $this->createDomainMembersAddressBookAdministeredByUser1();

        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'PUT',
            'HTTP_CONTENT_TYPE' => 'text/vcard',
            'REQUEST_URI'       => '/addressbooks/' . SERVER_MOCK_DOMAIN_ID . $prefix . 'domain-members/test.vcf',
        ]);
        $request->setBody("BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Test User\r\nEND:VCARD\r\n");
        $response = $this->request($request);

        $this->assertDomainMembersGuardRefused($response);
    }

    #[DataProvider('domainMembersPathVariants')]
    function testDeleteCardInDomainMembersAsAdminThroughPathVariantShouldFail(string $prefix) {
        $addressBookId = $this->createDomainMembersAddressBookAdministeredByUser1();

        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'DELETE',
            'REQUEST_URI'       => '/addressbooks/' . SERVER_MOCK_DOMAIN_ID . $prefix . 'domain-members/domain-membersCard1',
        ]);
        $response = $this->request($request);

        $this->assertDomainMembersGuardRefused($response);
        $this->assertNotNull($this->carddavBackend->getCard($addressBookId, 'domain-membersCard1'));
    }

    #[DataProvider('domainMembersPathVariants')]
    function testDeleteDomainMembersAsAdminThroughPathVariantShouldFail(string $prefix) {
        $this->createDomainMembersAddressBookAdministeredByUser1();

        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'DELETE',
            'REQUEST_URI'       => '/addressbooks/' . SERVER_MOCK_DOMAIN_ID . $prefix . 'domain-members',
        ]);
        $response = $this->request($request);

        $this->assertDomainMembersGuardRefused($response);
        $this->assertTrue($this->carddavBackend->addressBookExists('principals/domains/' . SERVER_MOCK_DOMAIN_ID, 'domain-members'));
    }

    private function createDomainMembersAddressBookAdministeredByUser1() {
        $this->esndb->domains->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId(SERVER_MOCK_DOMAIN_ID)],
            ['$set' => ['administrators' => [['user_id' => new \MongoDB\BSON\ObjectId($this->userTestId1)]]]]
        );
        $this->authBackend->setAuthTenant(new AuthTenant($this->userTestId1, SERVER_MOCK_DOMAIN_ID));

        return $this->createAddressBook('principals/domains/' . SERVER_MOCK_DOMAIN_ID, 'domain-members');
    }

    private function assertDomainMembersGuardRefused($response) {
        $this->assertEquals(403, $response->status);
        $this->assertStringContainsString('<s:message>Only technical users can modify domain-members addressbook</s:message>', $response->getBodyAsString());
    }

    static function domainMembersPathVariants() {
        return [
            'encoded slash' => ['/%2F'],
            'repeated slashes' => ['///'],
        ];
    }

    function testCreateCardInDomainMembersAsTechnicalUserShouldSucceed() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';
        $this->authBackend->setAuthTenant(new AuthTenant('54b64eadf6d7d8e41d263e0f', $DOMAIN_ID, TenantType::Technical));

        // Create domain
        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID),
            'administrators' => []
        ]);

        // Create domain-members addressbook
        $this->createAddressBook('principals/domains/' . $DOMAIN_ID, 'domain-members');

        // Set principal to technical user

        // Try to create a card as technical user (should succeed)
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PUT',
            'HTTP_CONTENT_TYPE' => 'text/vcard',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domain-members/test.vcf',
        ));

        $vcard = "BEGIN:VCARD\r\n" .
                 "VERSION:4.0\r\n" .
                 "FN:Test User\r\n" .
                 "END:VCARD\r\n";

        $request->setBody($vcard);
        $response = $this->request($request);

	if($response->status != 201)
	    throw new \Exception(json_encode($response->body));
        $this->assertEquals(201, $response->status);
    }

    function testUpdateCardInDomainMembersAsAdminShouldFail() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';

        // Create domain with admin user
        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID),
            'administrators' => [
                [
                    'user_id' => $this->userTestId1
                ]
            ]
        ]);

        // Create domain-members addressbook
        $this->createAddressBook('principals/domains/' . $DOMAIN_ID, 'domain-members');

        // Create a card as technical user first
        $this->authBackend->setPrincipal('principals/technicalUser');

        $vcard = "BEGIN:VCARD\r\n" .
                 "VERSION:4.0\r\n" .
                 "FN:Test User\r\n" .
                 "END:VCARD\r\n";

        $createRequest = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PUT',
            'HTTP_CONTENT_TYPE' => 'text/vcard',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domain-members/test.vcf',
        ));
        $createRequest->setBody($vcard);
        $this->request($createRequest);

        // Switch back to admin user
        $this->authBackend->setPrincipal('principals/users/' . $this->userTestId1);

        // Try to update the card as admin user (should fail)
        $updatedVcard = "BEGIN:VCARD\r\n" .
                        "VERSION:4.0\r\n" .
                        "FN:Updated User\r\n" .
                        "END:VCARD\r\n";

        $updateRequest = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PUT',
            'HTTP_CONTENT_TYPE' => 'text/vcard',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domain-members/test.vcf',
        ));
        $updateRequest->setBody($updatedVcard);
        $response = $this->request($updateRequest);

        $this->assertEquals(403, $response->status);
    }

    function testDeleteCardInDomainMembersAsAdminShouldFail() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';

        // Create domain with admin user
        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID),
            'administrators' => [
                [
                    'user_id' => $this->userTestId1
                ]
            ]
        ]);

        // Create domain-members addressbook
        $addressBookId = $this->createAddressBook('principals/domains/' . $DOMAIN_ID, 'domain-members');

        // Create a card directly in backend (bypass access control for setup)
        $vcard = "BEGIN:VCARD\r\n" .
                 "VERSION:4.0\r\n" .
                 "FN:Test User\r\n" .
                 "END:VCARD\r\n";

        $this->carddavBackend->createCard($addressBookId, 'test.vcf', $vcard);

        // Try to delete the card as admin user (should fail)
        $deleteRequest = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'DELETE',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domain-members/test.vcf',
        ));
        $response = $this->request($deleteRequest);

        $this->assertEquals(403, $response->status);
    }

    function testCreateCardInDomainMembersAsAdminViaJsonApiShouldFail() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';

        // Create domain with admin user
        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID),
            'administrators' => [
                [
                    'user_id' => $this->userTestId1
                ]
            ]
        ]);

        // Create domain-members addressbook
        $this->createAddressBook('principals/domains/' . $DOMAIN_ID, 'domain-members');

        // Try to create a card as admin user via JSON API (should fail)
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PUT',
            'HTTP_CONTENT_TYPE' => 'application/vcard+json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domain-members/test.vcf',
        ));

        $vcard = "BEGIN:VCARD\r\n" .
                 "VERSION:4.0\r\n" .
                 "FN:Test User\r\n" .
                 "END:VCARD\r\n";

        $request->setBody($vcard);
        $response = $this->request($request);

        $this->assertEquals(403, $response->status);
    }

    function testUpdateCardInDomainMembersAsAdminViaJsonApiShouldFail() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';

        // Create domain with admin user
        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID),
            'administrators' => [
                [
                    'user_id' => $this->userTestId1
                ]
            ]
        ]);

        // Create domain-members addressbook
        $addressBookId = $this->createAddressBook('principals/domains/' . $DOMAIN_ID, 'domain-members');

        // Create a card directly in backend
        $vcard = "BEGIN:VCARD\r\n" .
                 "VERSION:4.0\r\n" .
                 "FN:Test User\r\n" .
                 "END:VCARD\r\n";

        $this->carddavBackend->createCard($addressBookId, 'test.vcf', $vcard);

        // Try to update the card as admin user via JSON API (should fail)
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'PUT',
            'HTTP_CONTENT_TYPE' => 'application/vcard+json',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domain-members/test.vcf',
        ));

        $updatedVcard = "BEGIN:VCARD\r\n" .
                        "VERSION:4.0\r\n" .
                        "FN:Updated User\r\n" .
                        "END:VCARD\r\n";

        $request->setBody($updatedVcard);
        $response = $this->request($request);

        $this->assertEquals(403, $response->status);
    }

    function testDeleteCardInDomainMembersAsAdminViaJsonApiShouldFail() {
        $DOMAIN_ID = '54b64eadf6d7d8e41d263e7e';

        // Create domain with admin user
        $this->esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($DOMAIN_ID),
            'administrators' => [
                [
                    'user_id' => $this->userTestId1
                ]
            ]
        ]);

        // Create domain-members addressbook
        $addressBookId = $this->createAddressBook('principals/domains/' . $DOMAIN_ID, 'domain-members');

        // Create a card directly in backend
        $vcard = "BEGIN:VCARD\r\n" .
                 "VERSION:4.0\r\n" .
                 "FN:Test User\r\n" .
                 "END:VCARD\r\n";

        $this->carddavBackend->createCard($addressBookId, 'test.vcf', $vcard);

        // Try to delete the card as admin user via JSON API (should fail)
        $request = \Sabre\HTTP\Sapi::createFromServerArray(array(
            'REQUEST_METHOD'    => 'DELETE',
            'HTTP_ACCEPT'       => 'application/json',
            'REQUEST_URI'       => '/addressbooks/' . $DOMAIN_ID . '/domain-members/test.vcf',
        ));
        $response = $this->request($request);

        $this->assertEquals(403, $response->status);
    }
    const COMPLEX_DISPLAYNAME = '<D:displayname><x:y xmlns:x="urn:x"/></D:displayname>';

    private function xmlRequest($method, $uri, $body, $depth = null) {
        $server = [
            'REQUEST_METHOD'    => $method,
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => $uri,
        ];
        if ($depth !== null) {
            $server['HTTP_DEPTH'] = $depth;
        }
        $request = \Sabre\HTTP\Sapi::createFromServerArray($server);
        $request->setBody($body);

        return $this->request($request);
    }

    function testXmlMkcolWithAComplexDisplayNameIsRejected() {
        $response = $this->xmlRequest('MKCOL', '/addressbooks/' . $this->userTestId1 . '/complexbook',
            '<D:mkcol xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:carddav"><D:set><D:prop>'
            . '<D:resourcetype><D:collection/><C:addressbook/></D:resourcetype>'
            . self::COMPLEX_DISPLAYNAME
            . '</D:prop></D:set></D:mkcol>');

        $this->assertEquals(400, $response->status);
        $this->assertFalse($this->carddavBackend->addressBookExists('principals/users/' . $this->userTestId1, 'complexbook'));
    }

    function testXmlProppatchWithAComplexDisplayNameOrDescriptionIsRejected() {
        foreach ([self::COMPLEX_DISPLAYNAME, '<C:addressbook-description><x:y xmlns:x="urn:x"/></C:addressbook-description>'] as $prop) {
            $response = $this->xmlRequest('PROPPATCH', '/addressbooks/' . $this->userTestId1 . '/book1/',
                '<D:propertyupdate xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:carddav"><D:set><D:prop>'
                . $prop
                . '</D:prop></D:set></D:propertyupdate>');

            $this->assertEquals(207, $response->status);
            $this->assertStringContainsString('HTTP/1.1 400', $response->getBodyAsString());
        }

        $books = $this->carddavBackend->getAddressBooksForUser('principals/users/' . $this->userTestId1);
        $book1 = array_values(array_filter($books, fn($book) => $book['uri'] === 'book1'))[0];
        $this->assertSame('Book 1', $book1['{DAV:}displayname']);
        $this->assertSame('Book 1 description', $book1['{urn:ietf:params:xml:ns:carddav}addressbook-description']);
    }

    function testSharingABookWithAStoredDocumentDisplayNameKeepsTheShareeHomeListable() {
        // As stored before display names were checked: a Complex value is saved as an empty document.
        $this->sabredb->addressbooks->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($this->carddavAddressBook['id'])],
            ['$set' => ['displayname' => new \stdClass(), 'description' => ['x' => 'y']]]
        );
        $this->carddavBackend->updateInvites($this->carddavAddressBook['id'], [
            new \Sabre\DAV\Xml\Element\Sharee([
                'href' => 'principals/users/' . $this->userTestId2,
                'principal' => 'principals/users/' . $this->userTestId2,
                'access' => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            ])
        ]);
        $this->server->tree->markDirty('addressbooks');
        $this->authBackend->setAuthTenant(new AuthTenant($this->userTestId2, SERVER_MOCK_DOMAIN_ID));

        $response = $this->xmlRequest('PROPFIND', '/addressbooks/' . $this->userTestId2 . '/',
            '<D:propfind xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:carddav"><D:prop>'
            . '<D:displayname/><C:addressbook-description/></D:prop></D:propfind>', '1');

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('/addressbooks/' . $this->userTestId2 . '/user2book1/', $response->getBodyAsString());

        $shared = $this->carddavBackend->getSharedAddressBooksForUser('principals/users/' . $this->userTestId2);
        $this->assertSame('', $shared[0]['{DAV:}displayname']);
        $this->assertSame('', $shared[0]['{urn:ietf:params:xml:ns:carddav}addressbook-description']);
    }
    function testSharingABookWithAStoredXmlIllegalDisplayNameKeepsTheShareeHomeParsable() {
        // As stored before XML-illegal characters were refused by the JSON API.
        $this->sabredb->addressbooks->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($this->carddavAddressBook['id'])],
            ['$set' => ['displayname' => "Team\x01", 'description' => "Desc\x1f"]]
        );
        $this->carddavBackend->updateInvites($this->carddavAddressBook['id'], [
            new \Sabre\DAV\Xml\Element\Sharee([
                'href' => 'principals/users/' . $this->userTestId2,
                'principal' => 'principals/users/' . $this->userTestId2,
                'access' => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            ])
        ]);
        $this->server->tree->markDirty('addressbooks');
        $this->authBackend->setAuthTenant(new AuthTenant($this->userTestId2, SERVER_MOCK_DOMAIN_ID));

        $response = $this->xmlRequest('PROPFIND', '/addressbooks/' . $this->userTestId2 . '/',
            '<D:propfind xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:carddav"><D:prop>'
            . '<D:displayname/><C:addressbook-description/></D:prop></D:propfind>', '1');

        $this->assertEquals(207, $response->status);
        $multistatus = $this->server->xml->expect('{DAV:}multistatus', $response->getBodyAsString());
        $this->assertNotEmpty($multistatus);
        $this->assertStringContainsString('<d:displayname>Team</d:displayname>', $response->getBodyAsString());
    }

    function testRenamingASharedBookWithAnXmlIllegalCharacterIsRefusedByTheBackend() {
        $propPatch = new \Sabre\DAV\PropPatch(['{DAV:}displayname' => "Team\x01"]);
        $this->carddavBackend->updateAddressBook($this->carddavAddressBook['id'], $propPatch);

        $this->assertFalse($propPatch->commit());
        $this->assertSame(400, $propPatch->getResult()['{DAV:}displayname']);
    }

    function testStoredScalarDisplayNamesAreReadAsTheirText() {
        $principal = 'principals/users/' . $this->userTestId1;
        $this->sabredb->addressbooks->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($this->carddavAddressBook['id'])],
            ['$set' => ['displayname' => 2024, 'description' => 1.5]]
        );

        $books = $this->carddavBackend->getAddressBooksForUser($principal);
        $book1 = array_values(array_filter($books, fn($book) => $book['uri'] === 'book1'))[0];

        $this->assertSame('2024', $book1['{DAV:}displayname']);
        $this->assertSame('1.5', $book1['{urn:ietf:params:xml:ns:carddav}addressbook-description']);
    }

    function testNumericDisplayNameIsStillAcceptedByTheBackend() {
        $propPatch = new \Sabre\DAV\PropPatch(['{DAV:}displayname' => 2024]);
        $this->carddavBackend->updateAddressBook($this->carddavAddressBook['id'], $propPatch);

        $this->assertTrue($propPatch->commit());
        $books = $this->carddavBackend->getAddressBooksForUser('principals/users/' . $this->userTestId1);
        $book1 = array_values(array_filter($books, fn($book) => $book['uri'] === 'book1'))[0];
        $this->assertSame('2024', $book1['{DAV:}displayname']);
    }
}
