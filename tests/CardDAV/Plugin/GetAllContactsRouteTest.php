<?php

namespace ESN\CardDAV\Plugin;

use ESN\CardDAV\ContactCursor;
use ESN\Utils\AuthTenant;
use ESN\Utils\TenantType;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Exception\BadRequest;

require_once ESN_TEST_BASE . '/CardDAV/PluginTestBase.php';
require_once ESN_TEST_BASE . '/DAV/MongoFindCounter.php';

class GetAllContactsRouteTest extends \ESN\CardDAV\PluginTestBase {

    function setUp(): void {
        parent::setUp();

        // Production also runs the generic JSON GET plugin, which resolves paths in the DAV tree.
        $this->server->addPlugin(new \ESN\JSON\Plugin('json'));
    }

    function testGetAllContactsUsesDedicatedPathAndKeepsCardLinks() {
        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json?sort=fn&limit=2');

        $this->assertEquals(200, $response->status);
        $body = json_decode($response->getBodyAsString());
        $this->assertEquals('/contacts/' . $this->userTestId1 . '.json', $body->{'_links'}->self->href);
        $this->assertCount(2, $body->{'_embedded'}->{'dav:item'});
        $this->assertStringStartsWith('/addressbooks/' . $this->userTestId1 . '/', $body->{'_embedded'}->{'dav:item'}[0]->{'_links'}->self->href);
        $this->assertNotEmpty($body->next);

        $next = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json?sort=fn&limit=2&after=' . urlencode($body->next));
        $this->assertEquals(200, $next->status);
        $nextBody = json_decode($next->getBodyAsString());
        $this->assertCount(2, $nextBody->{'_embedded'}->{'dav:item'});
        $this->assertNotEquals($body->{'_embedded'}->{'dav:item'}[0]->{'_links'}->self->href, $nextBody->{'_embedded'}->{'dav:item'}[0]->{'_links'}->self->href);
    }

    function testAddressBookNamedAllContactsRemainsReachable() {
        $this->createAddressBook('principals/users/' . $this->userTestId1, 'all-contacts');

        $addressBook = $this->makeRequest('GET', '/addressbooks/' . $this->userTestId1 . '/all-contacts.json');
        $this->assertEquals(200, $addressBook->status);
        $this->assertCount(4, json_decode($addressBook->getBodyAsString())->{'_embedded'}->{'dav:item'});

        $allContacts = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json');
        $this->assertEquals(200, $allContacts->status);
        $this->assertCount(8, json_decode($allContacts->getBodyAsString())->{'_embedded'}->{'dav:item'});
    }

    function testAddressBookHomeIgnoresContactsQuery() {
        $response = $this->makeRequest('GET', '/addressbooks/' . $this->userTestId1 . '.json?contacts=true&personal=true');

        $this->assertEquals(200, $response->status);
        $body = json_decode($response->getBodyAsString());
        $this->assertCount(3, $body->{'_embedded'}->{'dav:addressbook'});
        $this->assertObjectNotHasProperty('dav:item', $body->{'_embedded'});
    }

    #[DataProvider('domainContactAccess')]
    function testDomainContactPrivilegeChecksDoNotLoadEveryMember(bool $memberRead, bool $delegated, bool $administrator) {
        $bookId = $this->carddavBackend->createAddressBook('principals/domains/' . SERVER_MOCK_DOMAIN_ID, 'dab', [
            '{DAV:}acl' => $memberRead ? ['{DAV:}read'] : [],
            '{http://open-paas.org/contacts}type' => 'group',
            '{http://open-paas.org/contacts}state' => 'enabled'
        ]);
        $this->carddavBackend->createCard($bookId, 'dab.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:dab\r\nFN:DAB Contact\r\nEND:VCARD\r\n");
        if ($delegated) {
            $this->carddavBackend->updateInvites($bookId, [new \Sabre\DAV\Xml\Element\Sharee([
                'href' => 'mailto:' . $this->userTestEmail1,
                'principal' => 'principals/users/' . $this->userTestId1,
                'access' => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
                'properties' => []
            ])]);
        }
        if ($administrator) {
            $this->esndb->domains->updateOne(['_id' => new \MongoDB\BSON\ObjectId(SERVER_MOCK_DOMAIN_ID)],
                ['$set' => ['administrators' => [['user_id' => new \MongoDB\BSON\ObjectId($this->userTestId1)]]]]);
        }
        $canRead = $memberRead || $delegated || $administrator;
        $memberScans = \ESN\DAV\MongoFindCounter::count('users', function () use ($canRead) {
            $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json?domainContacts=true');
            $this->assertEquals(200, $response->status, $response->getBodyAsString());
            $this->assertSame($canRead, str_contains($response->getBodyAsString(), 'DAB Contact'));
        }, fn($command) => isset($command->filter->domains) || isset($command->filter->{'domains.domain_id'}));
        $this->assertSame(0, $memberScans);

        $response = $this->makeRequest('GET', '/addressbooks/' . SERVER_MOCK_DOMAIN_ID . '/dab.json');
        $this->assertEquals($canRead ? 200 : 403, $response->status);
    }

    static function domainContactAccess(): array {
        return [
            'member' => [true, false, false],
            'member rights revoked' => [false, false, false],
            'delegated member' => [false, true, false],
            'administrator' => [false, false, true]
        ];
    }

    #[DataProvider('subscriptionSourceForms')]
    function testSubscriptionIsNotListedOnceItsSourceIsUnpublished(string $source) {
        $sourceBook = [ 'id' => $this->user2Book1Id, 'principaluri' => 'principals/users/' . $this->userTestId2, 'uri' => 'user2book1' ];
        $this->carddavBackend->setPublishStatus($sourceBook, '{DAV:}read');
        // Stored as is, so unpublishing does not find it
        $this->carddavBackend->createSubscription('principals/users/' . $this->userTestId1, 'sub1', [
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href(sprintf($source, $this->userTestId2), false)
        ]);
        $this->assertCount(8, $this->listContacts());

        $this->carddavBackend->setPublishStatus($sourceBook, false);

        $this->assertCount(4, $this->listContacts());
    }

    static function subscriptionSourceForms() {
        return [
            'leading slash' => ['/addressbooks/%s/user2book1'],
            'trailing slash' => ['addressbooks/%s/user2book1/'],
            'card' => ['addressbooks/%s/user2book1/user2book1Card1']
        ];
    }

    private function listContacts(): array {
        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json');
        $this->assertEquals(200, $response->status);

        return json_decode($response->getBodyAsString())->{'_embedded'}->{'dav:item'};
    }

    function testOtherUserCannotGetAllContacts() {
        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId2 . '.json');

        $this->assertEquals(403, $response->status);
    }

    function testUnknownUserHasNoContactList() {
        $response = $this->makeRequest('GET', '/contacts/aaaaaaaaaaaaaaaaaaaaaaaa.json');

        $this->assertEquals(404, $response->status);
    }

    function testDefaultOrderMatchesExplicitAscendingOrder() {
        $path = '/contacts/' . $this->userTestId1 . '.json';
        $default = $this->makeRequest('GET', $path);
        $ascending = $this->makeRequest('GET', $path . '?order=asc');

        $this->assertEquals(200, $default->status);
        $this->assertEquals(200, $ascending->status);
        $defaultBody = json_decode($default->getBodyAsString());
        $ascendingBody = json_decode($ascending->getBodyAsString());
        $this->assertEquals($defaultBody, $ascendingBody);
    }

    function testDescendingOrderResumesAfterLastCardOfPreviousPage() {
        $path = '/contacts/' . $this->userTestId1 . '.json?order=desc&limit=2';
        $first = $this->makeRequest('GET', $path);
        $this->assertEquals(200, $first->status);
        $firstBody = json_decode($first->getBodyAsString());
        // The existing fixture has FN values d, c, b, a for card1, card2, card3, card4.
        $firstPageItems = $firstBody->{'_embedded'}->{'dav:item'};
        $firstPageCards = array_map(fn($item) => basename($item->{'_links'}->self->href), $firstPageItems);
        $this->assertSame(['card1', 'card2'], $firstPageCards);
        $this->assertNotEmpty($firstBody->next);

        $last = $this->makeRequest('GET', $path . '&after=' . urlencode($firstBody->next));
        $this->assertEquals(200, $last->status);
        $lastBody = json_decode($last->getBodyAsString());
        $lastPageItems = $lastBody->{'_embedded'}->{'dav:item'};
        $lastPageCards = array_map(fn($item) => basename($item->{'_links'}->self->href), $lastPageItems);
        $this->assertSame(['card3', 'card4'], $lastPageCards);
        $this->assertObjectNotHasProperty('next', $lastBody);
    }

    #[DataProvider('invalidOrderQueries')]
    function testInvalidOrderIsRejected(string $query) {
        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json?' . $query);

        $this->assertEquals(400, $response->status);
    }

    static function invalidOrderQueries() {
        return [['order='], ['order=invalid'], ['order[]=asc']];
    }

    private const CURSOR_CARD = ['fn_sort' => 'Élodie Martin', 'id' => '6abcced236be748e3d36302b'];

    #[DataProvider('supportedOrders')]
    function testRoundTripPreservesSortKeysAndOrder(string $order) {
        $cursor = ContactCursor::encode(self::CURSOR_CARD, $order);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $cursor);
        $cursorJson = base64_decode(strtr($cursor, '-_', '+/'));
        $data = json_decode($cursorJson, true);
        $this->assertSame($order, $data['order']);
        $this->assertSame(self::CURSOR_CARD['fn_sort'], $data['fn_sort']);
        $this->assertSame(self::CURSOR_CARD['id'], $data['_id']);
        $this->assertSame(self::CURSOR_CARD, ContactCursor::decode($cursor, $order));
    }

    #[DataProvider('supportedOrders')]
    function testRoundTripPreservesMissingSortValue(string $order) {
        $card = ['fn_sort' => null, 'id' => self::CURSOR_CARD['id']];

        $this->assertSame($card, ContactCursor::decode(ContactCursor::encode($card, $order), $order));
    }

    function testDefaultOrderIsAscending() {
        $defaultCursor = ContactCursor::encode(self::CURSOR_CARD);
        $ascendingCursor = ContactCursor::encode(self::CURSOR_CARD, 'asc');
        $decodedCard = ContactCursor::decode($defaultCursor);

        $this->assertSame($ascendingCursor, $defaultCursor);
        $this->assertSame(self::CURSOR_CARD, $decodedCard);
    }

    #[DataProvider('supportedOrders')]
    function testAbsentCursorStartsListing(string $order) {
        $this->assertNull(ContactCursor::decode(null, $order));
    }

    static function supportedOrders() {
        return ['ascending' => ['asc'], 'descending' => ['desc']];
    }

    #[DataProvider('oppositeOrders')]
    function testOppositeOrderIsRejected(string $cursorOrder, string $requestedOrder) {
        $cursor = ContactCursor::encode(self::CURSOR_CARD, $cursorOrder);

        $this->expectException(BadRequest::class);
        ContactCursor::decode($cursor, $requestedOrder);
    }

    static function oppositeOrders() {
        return [
            'ascending cursor with descending request' => ['asc', 'desc'],
            'descending cursor with ascending request' => ['desc', 'asc']
        ];
    }

    function testLegacyCursorResumesAscendingListing() {
        // Legacy cursors contain the last name and id, but no order field.
        $legacyData = ['fn_sort' => self::CURSOR_CARD['fn_sort'], '_id' => self::CURSOR_CARD['id']];
        $legacyJson = json_encode($legacyData);
        $cursor = base64_encode($legacyJson);

        $this->assertSame(self::CURSOR_CARD, ContactCursor::decode($cursor));
        $this->assertSame(self::CURSOR_CARD, ContactCursor::decode($cursor, 'asc'));
    }

    function testLegacyCursorCannotResumeDescendingListing() {
        // Legacy cursors contain the last name and id, but no order field.
        $legacyData = ['fn_sort' => self::CURSOR_CARD['fn_sort'], '_id' => self::CURSOR_CARD['id']];
        $legacyJson = json_encode($legacyData);
        $cursor = base64_encode($legacyJson);

        $this->expectException(BadRequest::class);
        ContactCursor::decode($cursor, 'desc');
    }

    #[DataProvider('malformedCursors')]
    function testMalformedCursorIsRejected(string $cursor) {
        $this->expectException(BadRequest::class);
        ContactCursor::decode($cursor);
    }

    static function malformedCursors() {
        return [
            'invalid base64' => ['not-base64!'],
            'invalid JSON' => [base64_encode('{')]
        ];
    }

    #[DataProvider('invalidCursorData')]
    function testInvalidCursorDataIsRejected(array $data) {
        $cursorJson = json_encode($data);
        $cursor = base64_encode($cursorJson);

        $this->expectException(BadRequest::class);
        ContactCursor::decode($cursor);
    }

    static function invalidCursorData() {
        $validKeys = ['fn_sort' => self::CURSOR_CARD['fn_sort'], '_id' => self::CURSOR_CARD['id']];
        return [
            'missing keys' => [[]],
            'invalid name' => [array_replace($validKeys, ['fn_sort' => 1])],
            'missing name' => [['_id' => self::CURSOR_CARD['id']]],
            'invalid id' => [array_replace($validKeys, ['_id' => 'not-an-id'])],
            'unsupported order' => [$validKeys + ['order' => 'invalid']],
            'null order' => [$validKeys + ['order' => null]],
            'array order' => [$validKeys + ['order' => []]],
            'numeric order' => [$validKeys + ['order' => 1]]
        ];
    }

    #[DataProvider('emailRoutePages')]
    function testEmailSortPaginatesInRequestedOrder(string $order, array $expectedFirstPage, array $expectedLastPage) {
        // Emails deliberately differ from names; card1 has no email.
        $emails = ['card1' => null, 'card2' => 'alpha@example.org', 'card3' => 'BRAVO@example.org', 'card4' => 'zoe@example.org'];
        foreach ($emails as $uri => $email) {
            $data = $this->carddavCards[$uri];
            if ($email !== null) {
                $data = str_replace('END:VCARD', "EMAIL:" . $email . "\r\nEND:VCARD", $data);
            }
            $this->carddavBackend->updateCard($this->user1Book1Id, $uri, $data);
        }
        $path = '/contacts/' . $this->userTestId1 . '.json?sort=email&order=' . $order . '&limit=2';

        $first = $this->makeRequest('GET', $path);
        $this->assertEquals(200, $first->status);
        $firstBody = json_decode($first->getBodyAsString());
        $firstItems = $firstBody->{'_embedded'}->{'dav:item'};
        $firstCards = array_map(fn($item) => basename($item->{'_links'}->self->href), $firstItems);
        $this->assertSame($expectedFirstPage, $firstCards);
        $this->assertNotEmpty($firstBody->next);

        $last = $this->makeRequest('GET', $path . '&after=' . urlencode($firstBody->next));
        $this->assertEquals(200, $last->status);
        $lastBody = json_decode($last->getBodyAsString());
        $lastItems = $lastBody->{'_embedded'}->{'dav:item'};
        $lastCards = array_map(fn($item) => basename($item->{'_links'}->self->href), $lastItems);
        $this->assertSame($expectedLastPage, $lastCards);
        $this->assertObjectNotHasProperty('next', $lastBody);
    }

    static function emailRoutePages() {
        return [
            'ascending email' => ['asc', ['card1', 'card2'], ['card3', 'card4']],
            'descending email' => ['desc', ['card4', 'card3'], ['card2', 'card1']]
        ];
    }

    #[DataProvider('supportedOrders')]
    function testEmailCursorPreservesSortKeys(string $order) {
        $card = ['email_sort' => 'elodie@example.org', 'id' => self::CURSOR_CARD['id']];
        $cursor = ContactCursor::encode($card, $order, 'email');
        $decodedCard = ContactCursor::decode($cursor, $order, 'email');

        $this->assertSame($card, $decodedCard);
    }

    #[DataProvider('differentSortFields')]
    function testCursorCannotBeUsedWithDifferentSortField(string $cursorSort, string $requestedSort) {
        $card = self::CURSOR_CARD + ['email_sort' => 'elodie@example.org'];
        $cursor = ContactCursor::encode($card, 'asc', $cursorSort);

        $this->expectException(BadRequest::class);
        ContactCursor::decode($cursor, 'asc', $requestedSort);
    }

    static function differentSortFields() {
        return [
            'name cursor with email request' => ['fn', 'email'],
            'email cursor with name request' => ['email', 'fn']
        ];
    }

    function testArraySortIsRejected() {
        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json?sort[]=email');

        $this->assertEquals(400, $response->status);
    }

    function testEmailSortIsStoredOnCreateUpdateAndRemoval() {
        $query = ['addressbookid' => new \MongoDB\BSON\ObjectId($this->user1Book1Id), 'uri' => 'email-card'];
        $cardData = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Email Card\r\nEMAIL: zoe@example.org \r\nEMAIL:alpha@example.org\r\nEND:VCARD\r\n";

        $this->carddavBackend->createCard($this->user1Book1Id, 'email-card', $cardData);
        $created = $this->sabredb->cards->findOne($query);
        $this->assertSame('zoe@example.org', $created['email_sort']);
        $this->assertArrayNotHasKey('email_sort_missing', $created);

        $updatedData = str_replace('zoe@example.org', 'middle@example.org', $cardData);
        $this->carddavBackend->updateCard($this->user1Book1Id, 'email-card', $updatedData);
        $updated = $this->sabredb->cards->findOne($query);
        $this->assertSame('middle@example.org', $updated['email_sort']);
        $this->assertArrayNotHasKey('email_sort_missing', $updated);

        $this->carddavBackend->updateCard($this->user1Book1Id, 'email-card', "BEGIN:VCARD\r\nFN:Email Card\r\nEND:VCARD\r\n");
        $withoutEmail = $this->sabredb->cards->findOne($query);
        $this->assertSame('', $withoutEmail['email_sort']);
        $this->assertArrayNotHasKey('email_sort_missing', $withoutEmail);
    }

    #[DataProvider('preferredEmails')]
    function testEmailSortUsesPreferredEmail(string $version, string $emails, string $expectedEmail) {
        $cardData = "BEGIN:VCARD\r\nVERSION:" . $version . "\r\nFN:Email Card\r\n" . $emails . "END:VCARD\r\n";
        $this->carddavBackend->createCard($this->user1Book1Id, 'email-card', $cardData);
        $query = ['addressbookid' => new \MongoDB\BSON\ObjectId($this->user1Book1Id), 'uri' => 'email-card'];

        $created = $this->sabredb->cards->findOne($query);
        $this->assertSame($expectedEmail, $created['email_sort']);
    }

    static function preferredEmails() {
        return [
            'vCard 3 preferred type' => ['3.0', "EMAIL:zoe@example.org\r\nEMAIL;TYPE=INTERNET,PREF: alpha@example.org \r\n", 'alpha@example.org'],
            'vCard 4 lowest preference' => ['4.0', "EMAIL:zoe@example.org\r\nEMAIL;PREF=50:bravo@example.org\r\nEMAIL;PREF=2:alpha@example.org\r\n", 'alpha@example.org'],
            'vCard 4 preference 100 before unpreferred' => ['4.0', "EMAIL:zoe@example.org\r\nEMAIL;PREF=100:alpha@example.org\r\n", 'alpha@example.org'],
            'same preference keeps first' => ['4.0', "EMAIL;PREF=2:zoe@example.org\r\nEMAIL;PREF=2:alpha@example.org\r\n", 'zoe@example.org'],
            'no preference keeps first' => ['4.0', "EMAIL:zoe@example.org\r\nEMAIL:alpha@example.org\r\n", 'zoe@example.org']
        ];
    }

    #[DataProvider('emailResponseOrder')]
    function testListingOrdersEmailPropertiesByPreference(string $version, string $emailLines, array $expectedOrder) {
        $cardData = "BEGIN:VCARD\r\nVERSION:" . $version . "\r\nUID:card1\r\nFN:Email Order\r\n" . $emailLines . "TEL;TYPE=WORK:123456\r\nEND:VCARD\r\n";
        $this->carddavBackend->updateCard($this->user1Book1Id, 'card1', $cardData);
        $storedCard = $this->carddavBackend->getCard($this->user1Book1Id, 'card1');
        $original = json_decode(json_encode(\Sabre\VObject\Reader::read($cardData)), true);
        $originalEmails = array_values(array_filter($original[1], fn($property) => $property[0] === 'email'));
        $propertiesByEmail = array_column($originalEmails, null, 3);
        $expectedEmails = array_map(fn($value) => $propertiesByEmail[$value], $expectedOrder);
        $originalOtherProperties = array_values(array_filter($original[1], fn($property) => $property[0] !== 'email'));

        foreach (['', '?sort=email&order=asc', '?sort=email&order=desc'] as $query) {
            $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json' . $query);
            $this->assertEquals(200, $response->status);
            $items = json_decode($response->getBodyAsString(), true)['_embedded']['dav:item'];
            $matchingItems = array_values(array_filter($items, fn($item) => basename($item['_links']['self']['href']) === 'card1'));
            $this->assertCount(1, $matchingItems);
            $item = $matchingItems[0];
            $properties = $item['data'][1];

            // Compare complete properties so TYPE, PREF and other parameters survive the reordering.
            $emails = array_values(array_filter($properties, fn($property) => $property[0] === 'email'));
            $otherProperties = array_values(array_filter($properties, fn($property) => $property[0] !== 'email'));
            $this->assertSame($expectedEmails, $emails);
            $this->assertSame($originalOtherProperties, $otherProperties);
            $this->assertSame($storedCard['etag'], $item['etag']);
        }

        $this->assertEquals($storedCard, $this->carddavBackend->getCard($this->user1Book1Id, 'card1'));
    }

    static function emailResponseOrder() {
        return [
            'vCard 3 preferred emails first' => ['3.0',
                "EMAIL;TYPE=WORK:zoe@example.org\r\nEMAIL;TYPE=INTERNET,PREF:alpha@example.org\r\nEMAIL;TYPE=HOME,PREF:bravo@example.org\r\nEMAIL;TYPE=HOME:gamma@example.org\r\n",
                ['alpha@example.org', 'bravo@example.org', 'zoe@example.org', 'gamma@example.org']],
            'vCard 4 increasing PREF with stable ties' => ['4.0',
                "EMAIL:zoe@example.org\r\nEMAIL;PREF=50:delta@example.org\r\nEMAIL;PREF=2:alpha@example.org\r\nEMAIL;PREF=2:bravo@example.org\r\nEMAIL;PREF=100:charlie@example.org\r\n",
                ['alpha@example.org', 'bravo@example.org', 'delta@example.org', 'charlie@example.org', 'zoe@example.org']],
            'no PREF preserves original order' => ['4.0',
                "EMAIL;TYPE=HOME:zoe@example.org\r\nEMAIL;TYPE=WORK:alpha@example.org\r\n",
                ['zoe@example.org', 'alpha@example.org']],
            'single email' => ['4.0', "EMAIL;PREF=1:zoe@example.org\r\n", ['zoe@example.org']],
            'no email' => ['4.0', '', []]
        ];
    }

    function testEmailFindsCardsOfOwnDelegatedAndSubscribedBooksIgnoringCase() {
        $this->delegate($this->user2Book1Id, \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED);
        $this->subscribe($this->user3Book1Id, $this->userTestId3, 'user3book1');
        $this->addCard($this->user1Book1Id, 'own', 'Alice@Example.org');
        $this->addCard($this->user1Book1Id, 'other', 'bob@example.org');
        // Not its preferred email: any email of a card counts
        $this->addCard($this->user2Book1Id, 'delegated', 'other@example.org', "EMAIL:alice@example.org\r\n");
        $this->addCard($this->user3Book1Id, 'subscribed', 'ALICE@example.org');

        $items = $this->findByEmail('alice%40EXAMPLE.org');

        $this->assertEqualsCanonicalizing(['own', 'delegated', 'subscribed'], $this->cardNames($items));
        foreach ($items as $item) {
            // Each card keeps the path the user reads it through
            $this->assertStringStartsWith('/addressbooks/' . $this->userTestId1 . '/', $item->{'_links'}->self->href);
        }
        $subscribed = array_values(array_filter($items, fn($item) => basename($item->{'_links'}->self->href) === 'subscribed'));
        $this->assertSame('/addressbooks/' . $this->userTestId1 . '/sub1/subscribed', $subscribed[0]->{'_links'}->self->href);
    }

    function testEmailLeavesOutPendingAndDeclinedDelegationsAndDisabledGroupBooks() {
        $this->delegate($this->user2Book1Id, \Sabre\DAV\Sharing\Plugin::INVITE_NORESPONSE);
        $this->delegate($this->user3Book1Id, \Sabre\DAV\Sharing\Plugin::INVITE_DECLINED);
        $groupBookId = $this->carddavBackend->createAddressBook('principals/domains/' . SERVER_MOCK_DOMAIN_ID, 'gab', [
            '{DAV:}acl' => ['{DAV:}read'],
            '{http://open-paas.org/contacts}type' => 'group',
            '{http://open-paas.org/contacts}state' => 'disabled'
        ]);
        $this->delegate($groupBookId, \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED);
        $this->addCard($this->user2Book1Id, 'pending', 'alice@example.org');
        $this->addCard($this->user3Book1Id, 'declined', 'alice@example.org');
        $this->addCard($groupBookId, 'disabled', 'alice@example.org');

        $this->assertSame([], $this->findByEmail('alice%40example.org'));
    }

    #[DataProvider('domainBookSources')]
    function testEmailSearchesDomainBooksOnlyWhenAsked(string $flag, string $uri) {
        $bookId = $this->carddavBackend->createAddressBook('principals/domains/' . SERVER_MOCK_DOMAIN_ID, $uri, [
            '{DAV:}acl' => ['{DAV:}read'],
            '{http://open-paas.org/contacts}type' => 'group',
            '{http://open-paas.org/contacts}state' => 'enabled'
        ]);
        $this->addCard($bookId, 'domain-card', 'alice@example.org');

        $this->assertSame([], $this->findByEmail('alice%40example.org'));

        $items = $this->findByEmail('alice%40example.org&' . $flag . '=true');
        $this->assertCount(1, $items);
        $this->assertSame('/addressbooks/' . SERVER_MOCK_DOMAIN_ID . '/' . $uri . '/domain-card', $items[0]->{'_links'}->self->href);
    }

    static function domainBookSources(): array {
        return [
            'domain members' => ['domainMember', 'domain-members'],
            'domain address book' => ['domainContacts', 'dab']
        ];
    }

    function testEmailMatchesWholeEmailsLiterally() {
        $email = 'a+b.c(d)@example.org';
        $this->addCard($this->user1Book1Id, 'exact', $email);
        $this->addCard($this->user1Book1Id, 'longer', 'x' . $email);
        $this->addCard($this->user1Book1Id, 'suffixed', $email . '.uk');
        // What the email would match when read as a regular expression
        $this->addCard($this->user1Book1Id, 'pattern', 'aabxcd@exampleXorg');
        $this->addCard($this->user1Book1Id, 'in-name', 'other@example.org', 'NOTE:' . $email . "\r\n");
        $this->addCard($this->user1Book1Id, 'not-preferred', 'preferred@example.org', 'EMAIL:' . $email . "\r\n", '3.0', 'TYPE=PREF');

        $this->assertEqualsCanonicalizing(['exact', 'not-preferred'], $this->cardNames($this->findByEmail(urlencode(' ' . $email . ' '))));
    }

    function testEmailReturnsEveryCardSharingItAndNothingWhenNoneMatches() {
        $this->addCard($this->user1Book1Id, 'twin1', 'twin@example.org');
        $this->addCard($this->user1Book1Id, 'twin2', 'twin@example.org');

        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json?email=twin%40example.org');
        $this->assertEquals(200, $response->status, $response->getBodyAsString());
        $body = json_decode($response->getBodyAsString());
        $this->assertEqualsCanonicalizing(['twin1', 'twin2'], $this->cardNames($body->{'_embedded'}->{'dav:item'}));
        $this->assertSame('/contacts/' . $this->userTestId1 . '.json', $body->{'_links'}->self->href);
        $this->assertObjectNotHasProperty('next', $body);

        $this->assertSame([], $this->findByEmail('nobody%40example.org'));
    }

    function testEmailIsLookedUpInOneCardQueryWhateverTheNumberOfBooks() {
        $this->delegate($this->user2Book1Id, \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED);
        $this->subscribe($this->user3Book1Id, $this->userTestId3, 'user3book1');
        $this->createAddressBook('principals/users/' . $this->userTestId1, 'second');

        $cardQueries = \ESN\DAV\MongoFindCounter::count('cards', function () {
            $this->findByEmail('alice%40example.org');
        });

        $this->assertSame(1, $cardQueries);
    }

    #[DataProvider('invalidEmailLookups')]
    function testInvalidEmailLookupIsRejected(string $query) {
        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json?' . $query);

        $this->assertEquals(400, $response->status, $response->getBodyAsString());
    }

    static function invalidEmailLookups(): array {
        return [
            'empty' => ['email='],
            'blank' => ['email=%20%20'],
            'mailto only' => ['email=mailto%3A'],
            'not UTF-8' => ['email=%FF%40work.test'],
            'array' => ['email[]=alice%40example.org'],
            'with limit' => ['email=alice%40example.org&limit=10'],
            'with after' => ['email=alice%40example.org&after=' . ContactCursor::encode(self::CURSOR_CARD)],
            'with sort' => ['email=alice%40example.org&sort=fn'],
            'with order' => ['email=alice%40example.org&order=asc']
        ];
    }

    function testOtherUserCannotFindContactsByEmail() {
        $this->addCard($this->user2Book1Id, 'secret', 'alice@example.org');

        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId2 . '.json?email=alice%40example.org');

        $this->assertEquals(403, $response->status);
    }

    function testTechnicalUserFindsContactsByEmailOfAnyUser() {
        $this->addCard($this->user2Book1Id, 'found', 'alice@example.org');
        $this->authBackend->setAuthTenant(new AuthTenant($this->userTestId1, SERVER_MOCK_DOMAIN_ID, TenantType::Technical));
        $this->server->tree->markDirty('');

        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId2 . '.json?email=alice%40example.org');

        $this->assertEquals(200, $response->status, $response->getBodyAsString());
        $this->assertSame(['found'], $this->cardNames(json_decode($response->getBodyAsString())->{'_embedded'}->{'dav:item'}));
    }

    private function findByEmail(string $query): array {
        $response = $this->makeRequest('GET', '/contacts/' . $this->userTestId1 . '.json?email=' . $query);
        $this->assertEquals(200, $response->status, $response->getBodyAsString());

        return json_decode($response->getBodyAsString())->{'_embedded'}->{'dav:item'};
    }

    private function cardNames(array $items): array {
        return array_map(fn($item) => basename($item->{'_links'}->self->href), $items);
    }

    private function addCard($bookId, string $uri, string $email, string $extra = '', string $version = '3.0', string $emailParameters = '') {
        $emailLine = 'EMAIL' . ($emailParameters !== '' ? ';' . $emailParameters : '') . ':' . $email . "\r\n";
        $this->carddavBackend->createCard($bookId, $uri, "BEGIN:VCARD\r\nVERSION:" . $version . "\r\nUID:" . $uri . "\r\nFN:" . $uri . "\r\n" . $emailLine . $extra . "END:VCARD\r\n");
    }

    private function delegate($bookId, int $inviteStatus) {
        $this->carddavBackend->updateInvites($bookId, [new \Sabre\DAV\Xml\Element\Sharee([
            'href' => 'mailto:' . $this->userTestEmail1,
            'principal' => 'principals/users/' . $this->userTestId1,
            'access' => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
            'inviteStatus' => $inviteStatus,
            'properties' => []
        ])]);
    }

    private function subscribe($bookId, string $ownerId, string $uri) {
        $this->carddavBackend->setPublishStatus(['id' => $bookId, 'principaluri' => 'principals/users/' . $ownerId, 'uri' => $uri], '{DAV:}read');
        $this->carddavBackend->createSubscription('principals/users/' . $this->userTestId1, 'sub1', [
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href('addressbooks/' . $ownerId . '/' . $uri, false)
        ]);
    }
}
