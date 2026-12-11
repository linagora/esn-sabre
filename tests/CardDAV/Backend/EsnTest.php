<?php

namespace ESN\CardDAV\Backend;

require_once ESN_TEST_BASE . '/DAV/MongoFindCounter.php';

/**
 * @medium
 */
#[\AllowDynamicProperties]
class EsnTest extends \PHPUnit\Framework\TestCase {
    protected function getBackend($principalBackend = null) {
        $mc = new \MongoDB\Client(ESN_MONGO_SABREURI);
        $db = $mc->{ESN_MONGO_SABREDB};
        $db->drop();
        return new Esn($db, $principalBackend ?? $this->createStub(\Sabre\DAVACL\PrincipalBackend\BackendInterface::class));
    }

    function testGetAddressBooksForUserNoAddressBooks() {
        $backend = $this->getBackend();
        $books = $backend->getAddressBooksForUser('principals/users/user2');

        $contactAddressBook = array(
            'uri'               => $backend::CONTACTS_URI,
            '{DAV:}displayname' => '',
            '{urn:ietf:params:xml:ns:carddav}addressbook-description' => ''
        );

        $collectedAddressBook = array(
            'uri'               => $backend::COLLECTED_URI,
            '{DAV:}displayname' => '',
            '{urn:ietf:params:xml:ns:carddav}addressbook-description' => ''
        );

        $this->assertIsArray($books);
        $this->assertEquals(2, count($books));

        $this->checkAddressbook($collectedAddressBook, $books[0]);
        $this->checkAddressbook($contactAddressBook, $books[1]);
    }

    function testGetAddressBooksForUserWhenOtherThanDefaultExists() {
        $backend = $this->getBackend();

        $backend->createAddressBook('principals/users/user2', 'anotheraaddressbook', []);

        $anotherAddressBook = array(
            'uri'               => 'anotheraaddressbook',
            '{DAV:}displayname' => '',
            '{urn:ietf:params:xml:ns:carddav}addressbook-description' => ''
        );

        $contactAddressBook = array(
            'uri'               => $backend::CONTACTS_URI,
            '{DAV:}displayname' => '',
            '{urn:ietf:params:xml:ns:carddav}addressbook-description' => ''
        );

        $collectedAddressBook = array(
            'uri'               => $backend::COLLECTED_URI,
            '{DAV:}displayname' => '',
            '{urn:ietf:params:xml:ns:carddav}addressbook-description' => ''
        );

        $books = $backend->getAddressBooksForUser('principals/users/user2');

        $this->assertIsArray($books);
        $this->assertEquals(3, count($books));

        $this->checkAddressbook($anotherAddressBook, $books[0]);
        $this->checkAddressbook($collectedAddressBook, $books[1]);
        $this->checkAddressbook($contactAddressBook, $books[2]);
    }

    function testTeamDefaultAddressBookUsesThePrincipalIdAndDisplayName() {
        $principalUri = 'principals/team-addressbooks/team';
        $principalBackend = $this->createMock(\Sabre\DAVACL\PrincipalBackend\BackendInterface::class);
        $principalBackend->expects($this->once())->method('getPrincipalByPath')
            ->with($principalUri)
            ->willReturn(['{DAV:}displayname' => 'Sales partners']);
        $backend = $this->getBackend($principalBackend);

        $books = $backend->getAddressBooksForUser($principalUri);

        $this->assertSame(['team'], array_column($books, 'uri'));
        $this->assertSame('Sales partners', $books[0]['{DAV:}displayname']);
        $this->assertSame('team', $books[0]['{http://open-paas.org/contacts}type']);
    }

    function testEnsuringTeamDefaultAddressBookKeepsItsExistingName() {
        $principalUri = 'principals/team-addressbooks/team';
        $principalBackend = $this->createMock(\Sabre\DAVACL\PrincipalBackend\BackendInterface::class);
        $principalBackend->expects($this->never())->method('getPrincipalByPath');
        $backend = $this->getBackend($principalBackend);
        $backend->createAddressBook($principalUri, 'team', ['{DAV:}displayname' => 'Renamed']);

        $backend->ensureDefaultAddressBooks($principalUri);
        $books = $backend->getAddressBooksForUser($principalUri);

        $this->assertSame(['team'], array_column($books, 'uri'));
        $this->assertSame('Renamed', $books[0]['{DAV:}displayname']);
    }

    function testEnsureDefaultAddressBooksCreatesTheMissingOnes() {
        $backend = $this->getBackend();
        $backend->createAddressBook('principals/users/user2', $backend::CONTACTS_URI, []);

        $backend->ensureDefaultAddressBooks('principals/users/user2');

        $this->assertSame([$backend::COLLECTED_URI, $backend::CONTACTS_URI],
            array_column($backend->getAddressBooksFor('principals/users/user2'), 'uri'));
    }

    function testEnsureDefaultAddressBooksDoesNotDuplicateExistingOnes() {
        $backend = $this->getBackend();

        $backend->ensureDefaultAddressBooks('principals/users/user2');
        $backend->ensureDefaultAddressBooks('principals/users/user2');

        $this->assertSame([$backend::COLLECTED_URI, $backend::CONTACTS_URI],
            array_column($backend->getAddressBooksFor('principals/users/user2'), 'uri'));
    }

    function testEnsureDefaultAddressBooksReadsOnceWhenTheyExist() {
        $backend = $this->getBackend();
        $backend->ensureDefaultAddressBooks('principals/users/user2');

        $queries = \ESN\DAV\MongoFindCounter::count('addressbooks', function () use ($backend) {
            $backend->ensureDefaultAddressBooks('principals/users/user2');
        });

        $this->assertSame(1, $queries);
    }

    function testCreateAddressBookIfAbsentKeepsAConcurrentlyCreatedAddressBook() {
        $backend = $this->getBackend();
        $collectedId = $backend->createAddressBook('principals/users/user2', $backend::COLLECTED_URI, []);
        $backend->createCard($collectedId, 'card1.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Card\r\nEND:VCARD\r\n");
        $syncTokenBefore = $this->collectedSyncToken($backend);

        $backend->createAddressBookIfAbsent('principals/users/user2', $backend::COLLECTED_URI);

        $this->assertSame($syncTokenBefore, $this->collectedSyncToken($backend));
        $this->assertNotEquals(1, $syncTokenBefore);
    }

    function testCreateAddressBookIfAbsentEmitsCreationOnlyOnce() {
        $backend = $this->getBackend();
        $createdEvents = 0;
        $backend->getEventEmitter()->on('sabre:addressBookCreated', function () use (&$createdEvents) {
            $createdEvents++;
        });

        $backend->createAddressBookIfAbsent('principals/users/user2', $backend::COLLECTED_URI);
        $backend->createAddressBookIfAbsent('principals/users/user2', $backend::COLLECTED_URI);

        $this->assertSame(1, $createdEvents);
    }

    private function collectedSyncToken($backend) {
        $books = array_column($backend->getAddressBooksFor('principals/users/user2'), null, 'uri');

        return $books[$backend::COLLECTED_URI]['{http://sabredav.org/ns}sync-token'];
    }

    private function checkAddressbook($expected, $item) {
        foreach ($expected as $name => $value) {
            $this->assertArrayHasKey($name, $item);
            $this->assertEquals($value, $item[$name]);
        }
    }
}
