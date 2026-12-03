<?php

namespace ESN\CardDAV\Plugin;

use ESN\CardDAV\ContactCursor;
use ESN\CardDAV\ContactEmails;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;

require_once ESN_TEST_BASE . '/CardDAV/PluginTestBase.php';

enum ContactRoute {
    case OneAddressBook;
    case AllAddressBooks;
}

/**
 * `email` lookup on both contact routes: one address book, and all the address books of a user.
 */
class ContactsByEmailRouteTest extends \ESN\CardDAV\PluginTestBase {

    function setUp(): void {
        parent::setUp();

        // Production also runs the generic JSON GET plugin, which resolves paths in the DAV tree.
        $this->server->addPlugin(new \ESN\JSON\Plugin('json'));
    }

    static function routes(): array {
        return [
            'one address book' => [ContactRoute::OneAddressBook],
            'all address books' => [ContactRoute::AllAddressBooks]
        ];
    }

    #[DataProvider('routes')]
    function testEveryEmailOfACardIsFound(ContactRoute $route) {
        $this->addCard($this->vCard("UID:paul\r\nEMAIL;TYPE=PREF:paul@home.test\r\nEMAIL:paul@work.test\r\n"));

        $this->assertSame(['paul'], $this->find($route, 'paul@home.test'));
        $this->assertSame(['paul'], $this->find($route, 'paul@work.test'));
    }

    #[DataProvider('routes')]
    function testMailtoPrefixIsIgnoredInTheCardAndInTheQuery(ContactRoute $route) {
        $this->addCard($this->vCard("UID:paul\r\nEMAIL:paul@home.test\r\nEMAIL:MailTo:paul@work.test\r\n"));

        $this->assertSame(['paul'], $this->find($route, 'paul@work.test'));
        $this->assertSame(['paul'], $this->find($route, 'mailto:paul@work.test'));
        $this->assertSame(['paul'], $this->find($route, ' MAILTO:paul@work.test '));
    }

    #[DataProvider('routes')]
    function testCaseIsIgnored(ContactRoute $route) {
        $this->addCard($this->vCard("UID:paul\r\nEMAIL:paul@work.test\r\n"));

        $this->assertSame(['paul'], $this->find($route, 'PAUL@WORK.TEST'));
    }

    #[DataProvider('routes')]
    function testOnlyWholeEmailsMatchAndLiterally(ContactRoute $route) {
        $email = 'a+b.c(d)@work.test';
        $this->addCard($this->vCard("UID:exact\r\nEMAIL:other@work.test\r\nEMAIL:" . $email . "\r\n"));
        $this->addCard($this->vCard("UID:paul\r\nEMAIL:paul@work.test\r\n"));
        // What the email would match when read as a regular expression
        $this->addCard($this->vCard("UID:pattern\r\nEMAIL:aabxcd@workXtest\r\n"));
        $this->addCard($this->vCard("UID:in-note\r\nEMAIL:other@work.test\r\nNOTE:" . $email . "\r\n"));

        $this->assertSame([], $this->find($route, 'aul@work.test'));
        $this->assertSame([], $this->find($route, 'paul@work'));
        $this->assertSame(['exact'], $this->find($route, $email));
    }

    #[DataProvider('routes')]
    function testChangedEmailIsFoundAndTheOldOneIsNot(ContactRoute $route) {
        $this->addCard($this->vCard("UID:paul\r\nEMAIL:paul@old.test\r\nEMAIL:paul@home.test\r\n"));
        $this->carddavBackend->updateCard($this->user1Book1Id, 'paul', $this->vCard("UID:paul\r\nEMAIL:paul@new.test\r\nEMAIL:paul@home.test\r\n")->serialize());

        $this->assertSame([], $this->find($route, 'paul@old.test'));
        $this->assertSame(['paul'], $this->find($route, 'paul@new.test'));
        $this->assertSame(['paul'], $this->find($route, 'paul@home.test'));
    }

    #[DataProvider('routes')]
    function testContactWithoutStoredEmailsIsFoundByItsPreferredEmail(ContactRoute $route) {
        // As stored before migration 9, or by a replica still running the older code
        $this->addCard($this->vCard("UID:paul\r\nEMAIL:paul@home.test\r\nEMAIL;TYPE=PREF:paul@work.test\r\n"));
        $this->addCard($this->vCard("UID:anna\r\nEMAIL;TYPE=PREF:MAILTO:anna@work.test\r\n"));
        $this->sabredb->cards->updateMany([], ['$unset' => [ContactEmails::FIELD => '']]);

        $this->assertSame(['paul'], $this->find($route, 'PAUL@work.test'));
        $this->assertSame([], $this->find($route, 'paul@home.test'));
        $this->assertSame(['anna'], $this->find($route, 'anna@work.test'));
        $this->assertSame(['anna'], $this->find($route, 'mailto:anna@work.test'));
    }

    #[DataProvider('invalidBookLookups')]
    function testInvalidLookupOnOneAddressBookIsRejected(string $query) {
        $response = $this->makeRequest('GET', '/addressbooks/' . $this->userTestId1 . '/book1.json?' . $query);

        $this->assertEquals(400, $response->status, $response->getBodyAsString());
    }

    static function invalidBookLookups(): array {
        return [
            'empty' => ['email='],
            'blank' => ['email=%20%20'],
            'mailto only' => ['email=mailto%3A'],
            'not UTF-8' => ['email=%FF%40work.test'],
            'array' => ['email[]=paul%40work.test'],
            'with offset' => ['email=paul%40work.test&offset=1'],
            'with limit' => ['email=paul%40work.test&limit=10'],
            'with sort' => ['email=paul%40work.test&sort=fn'],
            'with order' => ['email=paul%40work.test&order=asc'],
            'with search' => ['email=paul%40work.test&search=paul'],
            'with after' => ['email=paul%40work.test&after=' . ContactCursor::encode(['fn_sort' => 'Paul', 'id' => '6abcced236be748e3d36302b'])],
            'with modifiedBefore' => ['email=paul%40work.test&modifiedBefore=1']
        ];
    }

    function testOtherUserCannotLookUpAnAddressBookByEmail() {
        $this->carddavBackend->createCard($this->user2Book1Id, 'secret', $this->vCard("UID:secret\r\nEMAIL:paul@work.test\r\n")->serialize());

        $response = $this->makeRequest('GET', '/addressbooks/' . $this->userTestId2 . '/user2book1.json?email=paul%40work.test');

        $this->assertEquals(403, $response->status, $response->getBodyAsString());
    }

    private function find(ContactRoute $route, string $email): array {
        $path = match ($route) {
            ContactRoute::OneAddressBook => '/addressbooks/' . $this->userTestId1 . '/book1.json',
            ContactRoute::AllAddressBooks => '/contacts/' . $this->userTestId1 . '.json'
        };
        $response = $this->makeRequest('GET', $path . '?email=' . rawurlencode($email));
        $this->assertEquals(200, $response->status, $response->getBodyAsString());

        $items = json_decode($response->getBodyAsString())->{'_embedded'}->{'dav:item'};
        $names = array_map(fn($item) => basename($item->{'_links'}->self->href), $items);
        sort($names);

        return $names;
    }

    private function addCard(VCard $card) {
        $this->carddavBackend->createCard($this->user1Book1Id, (string) $card->UID, $card->serialize());
    }

    private function vCard(string $properties): VCard {
        $card = Reader::read("BEGIN:VCARD\r\nVERSION:3.0\r\n" . $properties . "END:VCARD\r\n");
        $card->FN = (string) $card->UID;

        return $card;
    }
}
