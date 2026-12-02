<?php

namespace ESN\CardDAV\Plugin;

use PHPUnit\Framework\Attributes\DataProvider;

require_once ESN_TEST_BASE . '/CardDAV/PluginTestBase.php';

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
            'one address book' => ['book'],
            'all address books' => ['all']
        ];
    }

    #[DataProvider('routes')]
    function testEveryEmailOfACardIsFound(string $route) {
        $this->addCard('paul', "EMAIL;TYPE=PREF:paul@home.test\r\nEMAIL:paul@work.test\r\n");

        $this->assertSame(['paul'], $this->find($route, 'paul@home.test'));
        $this->assertSame(['paul'], $this->find($route, 'paul@work.test'));
    }

    #[DataProvider('routes')]
    function testMailtoPrefixIsIgnoredInTheCardAndInTheQuery(string $route) {
        $this->addCard('paul', "EMAIL:paul@home.test\r\nEMAIL:MailTo:paul@work.test\r\n");

        $this->assertSame(['paul'], $this->find($route, 'paul@work.test'));
        $this->assertSame(['paul'], $this->find($route, 'mailto:paul@work.test'));
        $this->assertSame(['paul'], $this->find($route, ' MAILTO:paul@work.test '));
    }

    #[DataProvider('routes')]
    function testCaseIsIgnored(string $route) {
        $this->addCard('paul', "EMAIL:paul@work.test\r\n");

        $this->assertSame(['paul'], $this->find($route, 'PAUL@WORK.TEST'));
    }

    #[DataProvider('routes')]
    function testOnlyWholeEmailsMatchAndLiterally(string $route) {
        $email = 'a+b.c(d)@work.test';
        $this->addCard('exact', "EMAIL:other@work.test\r\nEMAIL:" . $email . "\r\n");
        $this->addCard('paul', "EMAIL:paul@work.test\r\n");
        // What the email would match when read as a regular expression
        $this->addCard('pattern', "EMAIL:aabxcd@workXtest\r\n");
        $this->addCard('in-note', "EMAIL:other@work.test\r\nNOTE:" . $email . "\r\n");

        $this->assertSame([], $this->find($route, 'aul@work.test'));
        $this->assertSame([], $this->find($route, 'paul@work'));
        $this->assertSame(['exact'], $this->find($route, $email));
    }

    #[DataProvider('routes')]
    function testChangedEmailIsFoundAndTheOldOneIsNot(string $route) {
        $this->addCard('paul', "EMAIL:paul@old.test\r\nEMAIL:paul@home.test\r\n");
        $this->carddavBackend->updateCard($this->user1Book1Id, 'paul', $this->vCard('paul', "EMAIL:paul@new.test\r\nEMAIL:paul@home.test\r\n"));

        $this->assertSame([], $this->find($route, 'paul@old.test'));
        $this->assertSame(['paul'], $this->find($route, 'paul@new.test'));
        $this->assertSame(['paul'], $this->find($route, 'paul@home.test'));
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
            'array' => ['email[]=paul%40work.test'],
            'with offset' => ['email=paul%40work.test&offset=1'],
            'with limit' => ['email=paul%40work.test&limit=10'],
            'with sort' => ['email=paul%40work.test&sort=fn'],
            'with order' => ['email=paul%40work.test&order=asc'],
            'with search' => ['email=paul%40work.test&search=paul'],
            'with after' => ['email=paul%40work.test&after=abc'],
            'with modifiedBefore' => ['email=paul%40work.test&modifiedBefore=1']
        ];
    }

    function testOtherUserCannotLookUpAnAddressBookByEmail() {
        $this->carddavBackend->createCard($this->user2Book1Id, 'secret', $this->vCard('secret', "EMAIL:paul@work.test\r\n"));

        $response = $this->makeRequest('GET', '/addressbooks/' . $this->userTestId2 . '/user2book1.json?email=paul%40work.test');

        $this->assertEquals(403, $response->status, $response->getBodyAsString());
    }

    private function find(string $route, string $email): array {
        $path = $route === 'book'
            ? '/addressbooks/' . $this->userTestId1 . '/book1.json'
            : '/contacts/' . $this->userTestId1 . '.json';
        $response = $this->makeRequest('GET', $path . '?email=' . rawurlencode($email));
        $this->assertEquals(200, $response->status, $response->getBodyAsString());

        $items = json_decode($response->getBodyAsString())->{'_embedded'}->{'dav:item'};
        $names = array_map(fn($item) => basename($item->{'_links'}->self->href), $items);
        sort($names);

        return $names;
    }

    private function addCard(string $uri, string $emailLines) {
        $this->carddavBackend->createCard($this->user1Book1Id, $uri, $this->vCard($uri, $emailLines));
    }

    private function vCard(string $uri, string $emailLines): string {
        return "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:" . $uri . "\r\nFN:" . $uri . "\r\n" . $emailLines . "END:VCARD\r\n";
    }
}
