<?php

namespace ESN\CardDAV;

use \Sabre\DAV\Sharing\Plugin as SPlugin;

require_once ESN_TEST_BASE . '/DAV/MongoFindCounter.php';

/**
 * @medium
 */
#[\AllowDynamicProperties]
class AddressBookHomeTest extends \PHPUnit\Framework\TestCase {
    protected $sabredb;
    protected $carddavBackend;

    const USER_ID = '54313fcc398fef406b0041b6';
    const ADMINISTRATOR_ID = '54313fcc398fef406b0041b7';
    const DOMAIN_ID = '54313fcc398fef406b0041b8';

    function setUp(): void {
        $mcsabre = new \MongoDB\Client(ESN_MONGO_SABREURI);
        $this->sabredb = $mcsabre->{ESN_MONGO_SABREDB};

        $this->sabredb->drop();

        $this->domainPrincipal = 'principals/domains/' . self::DOMAIN_ID;

        $this->principal = [
            'uri' => 'principals/users/' . self::USER_ID,
            'groupPrincipals' => [
                [
                    'uri' => $this->domainPrincipal,
                    'administrators' => [ 'principals/users/' . self::ADMINISTRATOR_ID ],
                    'members' => [
                        'principals/users/' . self::ADMINISTRATOR_ID,
                        'principals/users/' . self::USER_ID
                    ]
                ]
            ]
        ];
        $this->carddavBackend = new \ESN\CardDAV\Backend\Esn($this->sabredb, $this->createStub(\Sabre\DAVACL\PrincipalBackend\BackendInterface::class));

        $this->books = new AddressBookHome($this->carddavBackend, $this->principal);
    }

    function testTeamHomeGrantsReadToAuthenticatedUsersWithoutDatabaseQueries() {
        $home = new AddressBookHome($this->carddavBackend, ['uri' => 'principals/team-addressbooks/team']);

        $addressBookQueries = \ESN\DAV\MongoFindCounter::count('addressbooks', function () use ($home, &$shareQueries, &$acl) {
            $shareQueries = \ESN\DAV\MongoFindCounter::count('sharedaddressbooks', function () use ($home, &$acl) {
                $acl = $home->getACL();
            });
        });

        $this->assertSame([
            ['privilege' => '{DAV:}all', 'principal' => '{DAV:}owner', 'protected' => true],
            ['privilege' => '{DAV:}read', 'principal' => '{DAV:}authenticated', 'protected' => true]
        ], $acl);
        $this->assertSame(0, $addressBookQueries);
        $this->assertSame(0, $shareQueries);
    }

    function testReadingTeamHomeACLDoesNotCreateItsDefaultAddressBook() {
        $teamPrincipal = 'principals/team-addressbooks/team';
        $home = new AddressBookHome($this->carddavBackend, ['uri' => $teamPrincipal]);

        $home->getACL();

        $this->assertSame([], $this->carddavBackend->getAddressBooksFor($teamPrincipal));
    }

    function testCreateExtendedCollectionWithoutAddressBookTypeThrowsInvalidResourceType() {
        $this->expectException(\Sabre\DAV\Exception\InvalidResourceType::class);
        $this->books->createExtendedCollection('newbook', new \Sabre\DAV\MkCol(['{DAV:}collection'], []));
    }

    function testCreateExtendedCollectionWithUnknownResourceTypeThrowsInvalidResourceType() {
        $this->expectException(\Sabre\DAV\Exception\InvalidResourceType::class);
        $this->books->createExtendedCollection('newbook', new \Sabre\DAV\MkCol(
            ['{DAV:}collection', '{urn:ietf:params:xml:ns:caldav}calendar'], []
        ));
    }

    function testGetChildren() {
        $this->carddavBackend->createAddressBook($this->domainPrincipal, 'GAB', [ '{DAV:}acl' => [ '{DAV:}read' ] ]);

        $children = $this->books->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf('\ESN\CardDAV\AddressBook', $children[0]);
        $this->assertInstanceOf('\ESN\CardDAV\AddressBook', $children[1]);

        $childrenNames = [];
        foreach ($children as $child) {
            $childrenNames[] = $child->getName();
        }

        // Default address books
        $this->assertContains('collected', $childrenNames);
        $this->assertContains('contacts', $childrenNames);

        // Check ACL of GAB
        $expectACL = [
            [
                'privilege' => '{DAV:}read',
                'principal' => 'principals/users/' . self::USER_ID,
                'protected' => true
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => 'principals/users/' . self::ADMINISTRATOR_ID,
                'protected' => true
            ],
            [
                'privilege' => '{DAV:}write',
                'principal' => 'principals/users/' . self::ADMINISTRATOR_ID,
                'protected' => true
            ],
            [
                'privilege' => '{DAV:}share',
                'principal' => 'principals/users/' . self::ADMINISTRATOR_ID,
                'protected' => true
            ]
        ];
    }

    function testGetChildrenExceptSharedByGroupAdressBook() {
        $createGroupAddressBookId = $this->carddavBackend->createAddressBook($this->domainPrincipal, 'GAB', [ '{DAV:}acl' => [ '{DAV:}read' ] ]);
        $delegatedAddressBookName = 'DelegatedGAB';

        // Share GAB for user
        $this->carddavBackend->updateInvites(
            $createGroupAddressBookId,
            [
                new \Sabre\DAV\Xml\Element\Sharee([
                    'href' => self::USER_ID,
                    'access' => SPlugin::ACCESS_READWRITE,
                    'inviteStatus' => SPlugin::INVITE_ACCEPTED,
                    'properties' => [ '{DAV:}displayname' => $delegatedAddressBookName ],
                    'principal' => 'principals/users/' . self::USER_ID
                ])
            ]
        );

        $children = $this->books->getChildren();
        $this->assertCount(2, $children);

        $childrenNames = [];

        foreach ($children as $child) {
            $childrenNames[] = $child->getName();
        }

        // Default address books
        $this->assertContains('collected', $childrenNames);
        $this->assertContains('contacts', $childrenNames);
    }

    function testGetChildrenKeepsOwnAddressBooksWhenTheSameGroupIsListedTwice() {
        $groupAddressBookId = $this->carddavBackend->createAddressBook($this->domainPrincipal, 'GAB', [ '{DAV:}acl' => [ '{DAV:}read' ] ]);
        $this->carddavBackend->updateInvites(
            $groupAddressBookId,
            [
                new \Sabre\DAV\Xml\Element\Sharee([
                    'href' => self::USER_ID,
                    'access' => SPlugin::ACCESS_READWRITE,
                    'inviteStatus' => SPlugin::INVITE_ACCEPTED,
                    'properties' => [ '{DAV:}displayname' => 'DelegatedGAB' ],
                    'principal' => 'principals/users/' . self::USER_ID
                ])
            ]
        );
        $principal = $this->principal;
        $principal['groupPrincipals'][] = $principal['groupPrincipals'][0];

        $children = (new AddressBookHome($this->carddavBackend, $principal))->getChildren();

        $this->assertEqualsCanonicalizing(['collected', 'contacts'], array_map(fn($child) => $child->getName(), $children));
    }

    function testGetChildrenWithDisabledGroupAdressBook() {
        $createGroupAddressBookId = $this->carddavBackend->createAddressBook(
            $this->domainPrincipal,
            'GAB',
            [
                '{DAV:}acl' => [ '{DAV:}read' ],
                '{http://open-paas.org/contacts}state' => 'disabled'
            ]
        );

        $children = $this->books->getChildren();
        $this->assertCount(2, $children);

        $childrenNames = [];

        foreach ($children as $child) {
            $childrenNames[] = $child->getName();
        }

        // Default address books
        $this->assertContains('collected', $childrenNames);
        $this->assertContains('contacts', $childrenNames);
    }

    function testGetChildrenWithSharedDisabledGroupAddressBook() {
        $createGroupAddressBookId = $this->carddavBackend->createAddressBook($this->domainPrincipal, 'GAB', [
            '{DAV:}acl' => [ '{DAV:}read' ],
            '{http://open-paas.org/contacts}state' => 'disabled'
        ]);
        $delegatedAddressBookName = 'DelegatedGAB';

        // Share GAB for user
        $this->carddavBackend->updateInvites(
            $createGroupAddressBookId,
            [
                new \Sabre\DAV\Xml\Element\Sharee([
                    'href' => self::USER_ID,
                    'access' => SPlugin::ACCESS_READWRITE,
                    'inviteStatus' => SPlugin::INVITE_ACCEPTED,
                    'properties' => [ '{DAV:}displayname' => $delegatedAddressBookName ],
                    'principal' => 'principals/users/' . self::USER_ID
                ])
            ]
        );

        $children = $this->books->getChildren();
        $this->assertCount(2, $children);

        $childrenNames = [];
        $delegatedAddressBooks = [];

        foreach ($children as $child) {
            $childrenNames[] = $child->getName();

            if ($child instanceof \ESN\CardDAV\Sharing\SharedAddressBook) {
                $delegatedAddressBooks[] = $child;
            }
        }

        // Default address books
        $this->assertContains('collected', $childrenNames);
        $this->assertContains('contacts', $childrenNames);
    }

    function testContactsPageLeavesOutSharedDisabledGroupAddressBook() {
        $groupAddressBookId = $this->carddavBackend->createAddressBook($this->domainPrincipal, 'GAB', [
            '{DAV:}acl' => [ '{DAV:}read' ],
            '{http://open-paas.org/contacts}state' => 'disabled'
        ]);
        $this->carddavBackend->createCard($groupAddressBookId, 'gabcard', "BEGIN:VCARD\r\nFN:gab\r\nEND:VCARD\r\n");
        $this->shareWithUser($groupAddressBookId);

        $page = $this->books->getContactsPage(new ContactSources(), 50, null, fn($path) => true);

        $this->assertNotEmpty($this->carddavBackend->getSharedAddressBookSourcesForUser('principals/users/' . self::USER_ID));
        foreach ($page['items'] as $item) {
            $this->assertStringStartsNotWith('addressbooks/' . self::DOMAIN_ID . '/GAB/', $item['path']);
        }
    }

    function testContactsPageListsSharedEnabledGroupAddressBook() {
        $groupAddressBookId = $this->carddavBackend->createAddressBook($this->domainPrincipal, 'GAB', [
            '{DAV:}acl' => [ '{DAV:}read' ]
        ]);
        $this->carddavBackend->createCard($groupAddressBookId, 'gabcard', "BEGIN:VCARD\r\nFN:gab\r\nEND:VCARD\r\n");
        $this->shareWithUser($groupAddressBookId);

        $page = $this->books->getContactsPage(new ContactSources(), 50, null, fn($path) => true);

        $paths = array_map(fn($item) => $item['path'], $page['items']);
        $this->assertContains('addressbooks/' . self::DOMAIN_ID . '/GAB/gabcard', $paths);
    }

    private function shareWithUser($addressBookId) {
        $this->carddavBackend->updateInvites($addressBookId, [
            new \Sabre\DAV\Xml\Element\Sharee([
                'href' => self::USER_ID,
                'access' => SPlugin::ACCESS_READ,
                'inviteStatus' => SPlugin::INVITE_ACCEPTED,
                'properties' => [ '{DAV:}displayname' => 'DelegatedGAB' ],
                'principal' => 'principals/users/' . self::USER_ID
            ])
        ]);
    }
}
