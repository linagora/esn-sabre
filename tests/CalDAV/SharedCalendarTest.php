<?php

namespace ESN\CalDAV;

use PHPUnit\Framework\Attributes\DataProvider;

require_once ESN_TEST_BASE . '/Sabre/CalDAV/Backend/Mock.php';
require_once ESN_TEST_BASE . '/Sabre/CalDAV/Backend/MockSharing.php';

/**
 * @medium
 */
#[\AllowDynamicProperties]
class SharedCalendarTest extends \PHPUnit\Framework\TestCase {

    protected function getBackend() {
        $mc = new \MongoDB\Client(ESN_MONGO_SABREURI);
        $db = $mc->{ESN_MONGO_SABREDB};
        $db->drop();

        $principalBackendMock = $this->createMock(\Sabre\DAVACL\PrincipalBackend\BackendInterface::class);

        return new \ESN\CalDAV\Backend\Esn($db, $principalBackendMock);
    }

    protected $calendarId = '54b64eadf6d7d8e41d263e0f';

    function testGetACLIfNoPublicRight() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $calendarSabre = new \Sabre\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);

        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);
        $sharedCalendarSabre =  $calendarSabre->getChild($this->calendarId);

        $this->assertTrue($sharedCalendarESN->getACL() == $sharedCalendarSabre->getACL());
    }


    function testGetACLAdministrationShareAccess() {
        $props = [
            'id'                                        => 1,
            '{http://calendarserver.org/ns/}shared-url' => 'calendars/owner/original',
            '{http://sabredav.org/ns}owner-principal'   => 'principals/owner/54b64eadf6d7d8e41d263e0f',
            '{http://sabredav.org/ns}read-only'         => false,
            'share-access'                              => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
            'principaluri'                              => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
        ];

        $backend = new SimpleBackendMock([$props], [], []);

        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $expected = [
            [
                'privilege' => '{DAV:}read',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e' . '/calendar-proxy-read',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e' . '/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}write',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}write',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e' . '/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}write-properties',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}write-properties',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e' . '/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read-acl',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read-acl',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e' . '/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}share',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}share',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e' . '/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{' . Plugin::NS_CALDAV . '}read-free-busy',
                'principal' => '{DAV:}authenticated',
                'protected' => true,
            ]
        ];

        $this->assertEquals($sharedCalendar->getACL(), $expected);
    }

    function testGetACLFreeBusyShareAccess() {
        $props = [
            'id'                                        => 1,
            '{http://calendarserver.org/ns/}shared-url' => 'calendars/owner/original',
            '{http://sabredav.org/ns}owner-principal'   => 'principals/owner/54b64eadf6d7d8e41d263e0f',
            '{http://sabredav.org/ns}read-only'         => false,
            'share-access'                              => \ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY          ,
            'principaluri'                              => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
        ];

        $backend = new SimpleBackendMock([$props], [], []);

        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $expected = [
            [
                'privilege' => '{' . Plugin::NS_CALDAV . '}read-free-busy',
                'principal' => '{DAV:}authenticated',
                'protected' => true,
            ]
        ];

        $this->assertEquals($sharedCalendar->getACL(), $expected);
    }

    function testTeamCalendarSourceACLAllowsMemberReadAccess() {
        $props = [
            'id'                                        => 1,
            'share-access'                              => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED,
            'principaluri'                              => 'principals/team-calendars/64b64eadf6d7d8e41d263e0f',
        ];
        $backend = new SimpleBackendMock([$props], [], []);
        $backend->updateInvites(1, [
            new \Sabre\DAV\Xml\Element\Sharee([
                'href'       => 'mailto:bob@example.org',
                'principal'  => 'principals/users/bob',
                'access'     => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
            ]),
        ]);

        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $expectedReadAce = [
            'privilege' => '{DAV:}read',
            'principal' => 'principals/users/bob',
            'protected' => true,
        ];
        $this->assertContains($expectedReadAce, $sharedCalendar->getACL());
        $this->assertContains($expectedReadAce, $sharedCalendar->getChildACL());
    }

    function testResourceSourceChildACLAllowsWriteEnabledDelegates() {
        foreach ([\Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE, \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION] as $access) {
            $props = [
                'id'           => $access,
                'principaluri' => 'principals/resources/64b64eadf6d7d8e41d263e0f',
            ];
            $backend = new SimpleBackendMock([$props], [], []);
            $backend->updateInvites($access, [
                new \Sabre\DAV\Xml\Element\Sharee([
                    'href'      => 'mailto:admin@example.org',
                    'principal' => 'principals/users/admin',
                    'access'    => $access,
                ]),
            ]);

            $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

            $this->assertContains(
                [
                    'privilege' => '{DAV:}write',
                    'principal' => 'principals/users/admin',
                    'protected' => true,
                ],
                $sharedCalendar->getChildACL()
            );
        }
    }

    function testResourceSourceChildACLRejectsReadOnlyDelegates() {
        $props = [
            'id'           => 1,
            'principaluri' => 'principals/resources/64b64eadf6d7d8e41d263e0f',
        ];
        $backend = new SimpleBackendMock([$props], [], []);
        $backend->updateInvites(1, [
            new \Sabre\DAV\Xml\Element\Sharee([
                'href'      => 'mailto:reader@example.org',
                'principal' => 'principals/users/reader',
                'access'    => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
            ]),
        ]);

        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $this->assertNotContains(
            [
                'privilege' => '{DAV:}write',
                'principal' => 'principals/users/reader',
                'protected' => true,
            ],
            $sharedCalendar->getChildACL()
        );
    }


    function testUserSourceChildACLRejectsWriteEnabledDelegates() {
        $props = [
            'id'           => 1,
            'principaluri' => 'principals/users/64b64eadf6d7d8e41d263e0f',
        ];
        $backend = new SimpleBackendMock([$props], [], []);
        $backend->updateInvites(1, [
            new \Sabre\DAV\Xml\Element\Sharee([
                'href'      => 'mailto:admin@example.org',
                'principal' => 'principals/users/admin',
                'access'    => \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE,
            ]),
        ]);

        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        // A delegate of a user calendar writes through their own mirror, never through the
        // canonical URL: only resource and team calendars grant write on the source itself.
        $this->assertNotContains(
            [
                'privilege' => '{DAV:}write',
                'principal' => 'principals/users/admin',
                'protected' => true,
            ],
            $sharedCalendar->getChildACL()
        );
    }


    public static function shareeReadAccessCases(): array {
        $cases = [];
        // The owner's instance is NOTSHARED as read from Mongo, SHAREDOWNER in Sabre
        foreach (['not shared' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED, 'share owner' => \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER] as $ownerName => $ownerAccess) {
            $cases[$ownerName . ', read'] = [\Sabre\DAV\Sharing\Plugin::ACCESS_READ, $ownerAccess];
            $cases[$ownerName . ', read-write'] = [\Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE, $ownerAccess];
            $cases[$ownerName . ', administration'] = [\ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION, $ownerAccess];
        }

        return $cases;
    }

    #[DataProvider('shareeReadAccessCases')]
    function testOwnerCalendarGrantsReadToSharees($access, $ownerAccess) {
        $sharedCalendar = $this->ownerCalendarSharedWith([$this->sharee('principals/users/bob', $access)], null, $ownerAccess);

        $readAce = ['privilege' => '{DAV:}read', 'principal' => 'principals/users/bob', 'protected' => true];
        $this->assertContains($readAce, $sharedCalendar->getACL());
        $this->assertContains($readAce, $sharedCalendar->getChildACL());
    }

    #[DataProvider('shareeReadAccessCases')]
    function testOwnerCalendarNeverGrantsMoreThanReadToSharees($access, $ownerAccess) {
        $sharedCalendar = $this->ownerCalendarSharedWith([$this->sharee('principals/users/bob', $access)], null, $ownerAccess);

        $this->assertEquals(['{DAV:}read'], $this->privilegesOf('principals/users/bob', $sharedCalendar->getACL()));
        $this->assertEquals(['{DAV:}read'], $this->privilegesOf('principals/users/bob', $sharedCalendar->getChildACL()));
    }

    public static function shareeWithoutReadCases(): array {
        return [
            'free-busy' => [\ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY, \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED, 'principals/users/bob'],
            'declined' => [\Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE, \Sabre\DAV\Sharing\Plugin::INVITE_DECLINED, 'principals/users/bob'],
            'no access' => [\Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS, \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED, 'principals/users/bob'],
            'external sharee' => [\Sabre\DAV\Sharing\Plugin::ACCESS_READ, \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED, null],
        ];
    }

    #[DataProvider('shareeWithoutReadCases')]
    function testOwnerCalendarDoesNotGrantReadToShareesWithoutReadAccess($access, $inviteStatus, $principal) {
        $sharedCalendar = $this->ownerCalendarSharedWith([$this->sharee($principal, $access, $inviteStatus)]);

        $this->assertEquals($this->ownerCalendarSharedWith([])->getACL(), $sharedCalendar->getACL());
        $this->assertEquals($this->ownerCalendarSharedWith([])->getChildACL(), $sharedCalendar->getChildACL());
    }

    public static function delegatedSourceOwners(): array {
        return [
            'resource' => ['principals/resources/o'],
            'team calendar' => ['principals/team-calendars/o'],
        ];
    }

    #[DataProvider('delegatedSourceOwners')]
    function testSourceCalendarGrantsNothingToADeclinedWriteSharee($owner) {
        $props = ['id' => 1, 'principaluri' => $owner, 'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED];
        $backend = new FixedInvitesBackendMock([$props], [], []);
        $backend->invites = [
            new \Sabre\DAV\Xml\Element\Sharee(['href' => 'mailto:o@example.org', 'principal' => $owner,
                'access' => \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER, 'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED]),
            $this->sharee('principals/users/bob', \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE, \Sabre\DAV\Sharing\Plugin::INVITE_DECLINED),
        ];
        $calendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $this->assertEquals([], $this->privilegesOf('principals/users/bob', $calendar->getACL()));
        $this->assertEquals([], $this->privilegesOf('principals/users/bob', $calendar->getChildACL()));
    }

    function testOwnerCalendarNoLongerGrantsReadOnceTheShareIsRevoked() {
        $props = [
            'id'           => 1,
            'principaluri' => 'principals/users/alice',
        ];
        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar(new SimpleBackendMock([$props], [], []), $props));
        $sharedCalendar->updateInvites([$this->sharee('principals/users/bob', \Sabre\DAV\Sharing\Plugin::ACCESS_READ)]);
        $this->assertContains('{DAV:}read', $this->privilegesOf('principals/users/bob', $sharedCalendar->getChildACL()));

        $sharedCalendar->updateInvites([$this->sharee('principals/users/bob', \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS)]);

        $this->assertEquals([], $this->privilegesOf('principals/users/bob', $sharedCalendar->getACL()));
        $this->assertEquals([], $this->privilegesOf('principals/users/bob', $sharedCalendar->getChildACL()));
    }

    function testShareeInstanceDoesNotGrantReadToTheOtherSharees() {
        $props = [
            'id'           => 1,
            'principaluri' => 'principals/users/bob',
            'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
        ];
        $backend = new FixedInvitesBackendMock([$props], [], []);
        $backend->invites = [$this->sharee('principals/users/charlie', \Sabre\DAV\Sharing\Plugin::ACCESS_READ)];
        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $this->assertEquals([], $this->privilegesOf('principals/users/charlie', $sharedCalendar->getACL()));
        $this->assertEquals([], $this->privilegesOf('principals/users/charlie', $sharedCalendar->getChildACL()));
    }

    function testReportedACLOfAUserCalendarDoesNotListTheSharees() {
        $sharedCalendar = $this->ownerCalendarSharedWith(
            [$this->sharee('principals/users/bob', \Sabre\DAV\Sharing\Plugin::ACCESS_READ)],
            '{DAV:}read'
        );

        $this->assertEquals($this->ownerCalendarSharedWith([], '{DAV:}read')->getACL(), $sharedCalendar->getReportedACL());
    }

    function testReportedACLOfATeamCalendarListsTheMembers() {
        $props = [
            'id'           => 1,
            'principaluri' => 'principals/team-calendars/64b64eadf6d7d8e41d263e0f',
        ];
        $backend = new FixedInvitesBackendMock([$props], [], []);
        $backend->invites = [$this->sharee('principals/users/bob', \Sabre\DAV\Sharing\Plugin::ACCESS_READ)];
        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $this->assertEquals($sharedCalendar->getACL(), $sharedCalendar->getReportedACL());
        $this->assertEquals(['{DAV:}read'], $this->privilegesOf('principals/users/bob', $sharedCalendar->getReportedACL()));
    }

    function testOwnerCalendarKeepsThePublicRightWhenShared() {
        $sharedCalendar = $this->ownerCalendarSharedWith(
            [$this->sharee('principals/users/bob', \Sabre\DAV\Sharing\Plugin::ACCESS_READ)],
            '{DAV:}read'
        );

        $this->assertEquals(['{DAV:}read'], $this->privilegesOf('{DAV:}authenticated', $sharedCalendar->getACL()));
        $this->assertEquals(['{DAV:}read'], $this->privilegesOf('{DAV:}authenticated', $sharedCalendar->getChildACL()));
    }

    function testPublicRightAppliesWhenTheAuthenticatedAceComesFirst() {
        // A free-busy instance has no other ACE: the {DAV:}authenticated one is at index 0
        $props = [
            'id'           => 1,
            'principaluri' => 'principals/users/bob',
            'share-access' => \ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY,
        ];
        $backend = new FixedInvitesBackendMock([$props], [], []);
        $backend->publicRight = '{DAV:}read';
        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $this->assertEquals(['{DAV:}read'], $this->privilegesOf('{DAV:}authenticated', $sharedCalendar->getACL()));
    }

    function testAclOfASharedOwnerCalendarReadsTheInvitesOnce() {
        $props = [
            'id'           => 1,
            'uri'          => 'calendar',
            'principaluri' => 'principals/users/alice',
        ];
        $objects = [];
        for ($i = 0; $i < 20; $i++) {
            $objects['event' . $i . '.ics'] = ['calendardata' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n"];
        }
        $backend = new FixedInvitesBackendMock([$props], [1 => $objects], []);
        $backend->invites = [$this->sharee('principals/users/bob', \Sabre\DAV\Sharing\Plugin::ACCESS_READ)];
        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $sharedCalendar->getACL();
        $sharedCalendar->getChildACL();
        $sharedCalendar->getOwner();
        $this->assertCount(20, $sharedCalendar->getChildren());

        $this->assertEquals(1, $backend->getInvitesCalls);
    }

    private function ownerCalendarSharedWith(array $sharees, $publicRight = null, $ownerAccess = \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED) {
        $props = [
            'id'           => 1,
            'principaluri' => 'principals/users/alice',
            'share-access' => $ownerAccess,
        ];
        $backend = new FixedInvitesBackendMock([$props], [], []);
        $backend->publicRight = $publicRight;
        $backend->invites = array_merge([
            new \Sabre\DAV\Xml\Element\Sharee([
                'href'         => 'mailto:alice@example.org',
                'principal'    => 'principals/users/alice',
                'access'       => \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER,
                'inviteStatus' => \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED,
            ]),
        ], $sharees);

        return new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));
    }

    private function sharee($principal, $access, $inviteStatus = \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED) {
        return new \Sabre\DAV\Xml\Element\Sharee([
            'href'         => 'mailto:bob@example.org',
            'principal'    => $principal,
            'access'       => $access,
            'inviteStatus' => $inviteStatus,
        ]);
    }

    private function privilegesOf($principal, array $acl) {
        $privileges = [];
        foreach ($acl as $ace) {
            if ($ace['principal'] === $principal) {
                $privileges[] = $ace['privilege'];
            }
        }

        return $privileges;
    }

    function testGetChildACLAdministrationShareAccess() {
        $props = [
            'id'                                        => 1,
            '{http://calendarserver.org/ns/}shared-url' => 'calendars/owner/original',
            '{http://sabredav.org/ns}owner-principal'   => 'principals/owner/54b64eadf6d7d8e41d263e0f',
            '{http://sabredav.org/ns}read-only'         => false,
            'share-access'                              => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
            'principaluri'                              => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
        ];

        $backend = new SimpleBackendMock([$props], [], []);

        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $expected = [
            [
                'privilege' => '{DAV:}write',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}write',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e/calendar-proxy-write',
                'protected' => true,
            ],
            [
                'privilege' => '{DAV:}read',
                'principal' => 'principals/sharee/54b64eadf6d7d8e41d263e0e/calendar-proxy-read',
                'protected' => true,
            ],
            [
                'privilege' => '{' . Plugin::NS_CALDAV . '}read-free-busy',
                'principal' => '{DAV:}authenticated',
                'protected' => true,
            ]
        ];

        $this->assertEquals($sharedCalendar->getChildACL(), $expected);
    }

    function getAuthentificated($calendar) {
        $acl = $calendar->getACL();

        $authenticatedACE = null;
        foreach ($acl as &$ace) {
            if (strcmp($ace['principal'], '{DAV:}authenticated') === 0) {
                $authenticatedACE = $ace;
            }
        }

        return $authenticatedACE;
    }

    function testGetACLCalendarWithPublicRight() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $calendarSabre = new \Sabre\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);

        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);
        $sharedCalendarSabre =  $calendarSabre->getChild($this->calendarId);

        $childACLOrig = $sharedCalendarSabre->getChildACL();
        array_push($childACLOrig, $this->getAuthentificated($sharedCalendarESN));

        $this->assertTrue($childACLOrig == $sharedCalendarESN->getChildACL());
    }

    function updatePublicWriteAcl($acl) {
        $index = array_search('{DAV:}authenticated', array_column($acl, 'principal'));
        if ($index) {
            $acl[$index]['privilege'] = '{DAV:}write';
            $acl[] = [
                'privilege' => '{DAV:}read',
                'principal' => '{DAV:}authenticated',
                'protected' => true,
            ];
        }

        return $acl;
    }

    function testGetACLCalendarWithWritePublicRight() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $childACLOrig = $sharedCalendarESN->getChildACL();
        $sharedCalendarESN->savePublicRight('{DAV:}write');

        $this->assertTrue($this->updatePublicWriteAcl($childACLOrig) == $sharedCalendarESN->getChildACL());
    }

    function testSavePublicRight() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $privilege = 'privilege';
        $sharedCalendarESN->savePublicRight($privilege);

        $acl = $sharedCalendarESN->getACL();
        $isPresent = true;
        foreach ($acl as &$ace) {
            if (strcmp($ace['privilege'], $privilege) === 0) {
                $isPresent = true;
            }
        }

        $this->assertTrue($isPresent);
    }

    function testGetPublicRight() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $privilege = 'privilege';
        $sharedCalendarESN->savePublicRight($privilege);

        $this->assertEquals($sharedCalendarESN->getPublicRight(), $privilege);
    }

    function testIsPublic() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $privilege = '{DAV:}read';
        $sharedCalendarESN->savePublicRight($privilege);

        $this->assertTrue($sharedCalendarESN->isPublic());
    }

    function testNotIsPublic() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $this->assertFalse($sharedCalendarESN->isPublic());
    }

    function testNotIsPublicPrivateRight() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $privilege = '';
        $sharedCalendarESN->savePublicRight($privilege);

        $this->assertFalse($sharedCalendarESN->isPublic());
    }

    function testNotIsPublicUnknownRight() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $privilege = 'privilege';
        $sharedCalendarESN->savePublicRight($privilege);

        $this->assertFalse($sharedCalendarESN->isPublic());
    }

    public static function storedUnsupportedPublicRights(): array {
        return [
            'share' => ['{DAV:}share'],
            'all' => ['{DAV:}all'],
            'write-acl' => ['{DAV:}write-acl'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storedUnsupportedPublicRights')]
    function testStoredUnsupportedPublicRightIsNotGrantedToAuthenticatedUsers($privilege) {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);
        $aclOrig = $sharedCalendarESN->getACL();

        $sharedCalendarESN->savePublicRight($privilege);

        $this->assertFalse($sharedCalendarESN->isPublic());
        $this->assertEquals($aclOrig, $sharedCalendarESN->getACL());
    }

    function testGetSubscribers() {
        $props = [
            'id'                                        => 1,
            '{http://calendarserver.org/ns/}shared-url' => 'calendars/owner/original',
            '{http://sabredav.org/ns}owner-principal'   => 'principals/owner/54b64eadf6d7d8e41d263e0f',
            '{http://sabredav.org/ns}read-only'         => false,
            'share-access'                              => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
            'principaluri'                              => 'principals/owner/54b64eadf6d7d8e41d263e0f',
            'uri'                                       => 'publicCal1',
        ];

        $backend = new SimpleBackendMock([$props], [], []);
        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $subscribers = $sharedCalendar->getSubscribers();

        $this->assertEquals(count($subscribers), 2);

    }

    function testGetInviteStatus() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $inviteStatus = 2;
        $this->assertEquals($sharedCalendarESN->getInviteStatus(), $inviteStatus);
    }

    function testUpdateInviteStatus() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $status = 5;
        $sharedCalendarESN->updateInviteStatus($status);

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $this->assertEquals($status, $sharedCalendarESN->getInviteStatus());
    }

    function testDefaultIsNotSharedInstance() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $this->assertFalse($sharedCalendarESN->isSharedInstance());
    }

    function testOwnerIsNotSharedInstance() {
        $props = [
            'id'                                        => 1,
            'share-access'                              => \ESN\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER,
        ];

        $backend = new SimpleBackendMock([$props], [], []);

        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $this->assertFalse($sharedCalendar->isSharedInstance());
    }

    function testReaderIsSharedInstance() {
        $props = [
            'id'                                        => 1,
            'share-access'                              => \ESN\DAV\Sharing\Plugin::ACCESS_READ,
        ];

        $backend = new SimpleBackendMock([$props], [], []);

        $sharedCalendar = new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props));

        $this->assertTrue($sharedCalendar->isSharedInstance());
    }

    function testGetOwner() {
        $backend = $this->getBackend();

        $calendarESN = new \ESN\CalDAV\CalendarHome($backend, ['uri' => 'principals/user/' . $this->calendarId]);
        $sharedCalendarESN =  $calendarESN->getChild($this->calendarId);

        $this->assertEquals($sharedCalendarESN->getOwner(), 'principals/user/54b64eadf6d7d8e41d263e0f');
    }

    function testPrivateEventsOfAPublicTeamCalendarStayHiddenFromOthersReadingAMemberInstance() {
        $member = 'principals/users/54b64eadf6d7d8e41d263e0e';
        $other = 'principals/users/54b64eadf6d7d8e41d263e0d';
        list($instance) = $this->sharedCalendarWithObjects([
            'principaluri' => $member,
            'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
        ], [
            new \Sabre\DAV\Xml\Element\Sharee([
                'href'      => 'principals/team-calendars/64b64eadf6d7d8e41d263e0f',
                'principal' => 'principals/team-calendars/64b64eadf6d7d8e41d263e0f',
                'access'    => \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER,
            ]),
            new \Sabre\DAV\Xml\Element\Sharee([
                'href'      => 'mailto:member@example.org',
                'principal' => $member,
                'access'    => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
            ]),
        ], '{DAV:}read', 0);

        // Every authenticated user reads the member's instance of a public team calendar
        $this->assertContains(
            ['privilege' => '{DAV:}read', 'principal' => '{DAV:}authenticated', 'protected' => true],
            $instance->getACL()
        );
        $this->assertEquals($member, $instance->getInstancePrincipal());
        $this->assertFalse(\ESN\Utils\Utils::hidesPrivateEventsFrom($instance, $member));
        $this->assertTrue(\ESN\Utils\Utils::hidesPrivateEventsFrom($instance, $other));
    }

    public static function childListingCases(): array {
        $teamMember = new \Sabre\DAV\Xml\Element\Sharee([
            'href'      => 'mailto:bob@example.org',
            'principal' => 'principals/users/bob',
            'access'    => \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
        ]);
        $resourceDelegate = new \Sabre\DAV\Xml\Element\Sharee([
            'href'      => 'mailto:admin@example.org',
            'principal' => 'principals/users/admin',
            'access'    => \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE,
        ]);

        return [
            'user calendar' => [[
                'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
                'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED,
            ], [], null],
            'administration share' => [[
                'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0e',
                'share-access' => \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
            ], [], null],
            'team calendar with members' => [[
                'principaluri' => 'principals/team-calendars/64b64eadf6d7d8e41d263e0f',
                'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED,
            ], [$teamMember], null],
            'resource calendar with write-enabled delegates' => [[
                'principaluri' => 'principals/resources/64b64eadf6d7d8e41d263e0f',
                'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED,
            ], [$resourceDelegate], null],
            'public calendar' => [[
                'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
                'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED,
            ], [], '{DAV:}read'],
        ];
    }

    private function sharedCalendarWithObjects(array $props, array $sharees, $publicRight, int $objectCount) {
        $props['id'] = 1;
        $props['uri'] = 'calendar';
        $objects = [];
        for ($i = 0; $i < $objectCount; $i++) {
            $objects['event' . $i . '.ics'] = ['calendardata' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n"];
        }

        $backend = new CountingBackendMock([$props], [1 => $objects], []);
        $backend->publicRight = $publicRight;
        if (!empty($sharees)) {
            $backend->updateInvites(1, $sharees);
        }

        return [new SharedCalendar(new \Sabre\CalDAV\SharedCalendar($backend, $props)), $backend];
    }

    private function assertChildrenCarry(array $expectedACL, array $expectedUris, array $children) {
        $this->assertCount(count($expectedUris), $children);
        foreach ($children as $i => $child) {
            $this->assertInstanceOf(\Sabre\CalDAV\CalendarObject::class, $child);
            $this->assertEquals($expectedUris[$i], $child->getName());
            $this->assertEquals($expectedACL, $child->getACL());
        }
    }

    #[DataProvider('childListingCases')]
    function testGetChildrenSharesTheChildACL(array $props, array $sharees, $publicRight) {
        list($sharedCalendar, $backend) = $this->sharedCalendarWithObjects($props, $sharees, $publicRight, 3);

        $this->assertChildrenCarry(
            $sharedCalendar->getChildACL(),
            ['event0.ics', 'event1.ics', 'event2.ics'],
            $sharedCalendar->getChildren()
        );
    }

    #[DataProvider('childListingCases')]
    function testGetMultipleChildrenSharesTheChildACL(array $props, array $sharees, $publicRight) {
        list($sharedCalendar, $backend) = $this->sharedCalendarWithObjects($props, $sharees, $publicRight, 3);

        $this->assertChildrenCarry(
            $sharedCalendar->getChildACL(),
            ['event0.ics', 'event2.ics'],
            $sharedCalendar->getMultipleChildren(['event0.ics', 'event2.ics', 'missing.ics'])
        );
    }

    #[DataProvider('childListingCases')]
    function testListingChildrenReadsTheSharingStateOnce(array $props, array $sharees, $publicRight) {
        // Each measure uses a fresh node: the invites are then read once per node
        list($sharedCalendar, $backend) = $this->sharedCalendarWithObjects($props, $sharees, $publicRight, 50);
        $backend->resetCounters();
        $sharedCalendar->getChildACL();
        $perChildACL = [$backend->getInvitesCalls, $backend->getCalendarPublicRightCalls];

        list($sharedCalendar, $backend) = $this->sharedCalendarWithObjects($props, $sharees, $publicRight, 50);
        $backend->resetCounters();
        $this->assertCount(50, $sharedCalendar->getChildren());
        $this->assertEquals($perChildACL, [$backend->getInvitesCalls, $backend->getCalendarPublicRightCalls]);

        list($sharedCalendar, $backend) = $this->sharedCalendarWithObjects($props, $sharees, $publicRight, 50);
        $backend->resetCounters();
        $this->assertCount(2, $sharedCalendar->getMultipleChildren(['event0.ics', 'event49.ics']));
        $this->assertEquals($perChildACL, [$backend->getInvitesCalls, $backend->getCalendarPublicRightCalls]);
    }

    public static function publicRights(): array {
        return ['not public' => [null], 'read' => ['{DAV:}read'], 'write' => ['{DAV:}write']];
    }

    #[DataProvider('publicRights')]
    function testThePublicRightIsReadOncePerNode($publicRight) {
        list($sharedCalendar, $backend) = $this->sharedCalendarWithObjects([
            'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
            'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED,
        ], [], $publicRight, 0);
        $backend->resetCounters();

        $acl = $sharedCalendar->getACL();
        $this->assertEquals($acl, $sharedCalendar->getACL());
        $sharedCalendar->getChildACL();
        $this->assertSame($publicRight, $sharedCalendar->getPublicRight());
        $this->assertSame($publicRight !== null, $sharedCalendar->isPublic());

        $this->assertEquals(1, $backend->getCalendarPublicRightCalls);
    }

    function testTheSavedPublicRightIsReadAgain() {
        list($sharedCalendar, $backend) = $this->sharedCalendarWithObjects([
            'principaluri' => 'principals/users/54b64eadf6d7d8e41d263e0f',
            'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED,
        ], [], null, 0);
        $before = array_column($sharedCalendar->getACL(), 'privilege', 'principal');
        $this->assertArrayNotHasKey('{DAV:}authenticated', array_filter($before, fn($p) => $p === '{DAV:}write'));

        $sharedCalendar->savePublicRight('{DAV:}write');

        $this->assertSame('{DAV:}write', $sharedCalendar->getPublicRight());
        $this->assertContains([
            'privilege' => '{DAV:}write',
            'principal' => '{DAV:}authenticated',
            'protected' => true,
        ], $sharedCalendar->getACL());

        $sharedCalendar->savePublicRight('');
        $this->assertFalse($sharedCalendar->isPublic());
        $this->assertNotContains([
            'privilege' => '{DAV:}write',
            'principal' => '{DAV:}authenticated',
            'protected' => true,
        ], $sharedCalendar->getACL());
    }

    function testListingAnEmptyCalendarDoesNotComputeTheChildACL() {
        list($sharedCalendar, $backend) = $this->sharedCalendarWithObjects([
            'principaluri' => 'principals/team-calendars/64b64eadf6d7d8e41d263e0f',
            'share-access' => \Sabre\DAV\Sharing\Plugin::ACCESS_NOTSHARED,
        ], [], '{DAV:}read', 0);

        $backend->resetCounters();
        $this->assertSame([], $sharedCalendar->getChildren());
        $this->assertSame([], $sharedCalendar->getMultipleChildren(['missing.ics']));
        $this->assertEquals(0, $backend->getInvitesCalls);
        $this->assertEquals(0, $backend->getCalendarPublicRightCalls);
    }

}

class SimpleBackendMock extends \Sabre\CalDAV\Backend\MockSharing {
    function getCalendarPublicRight() {
        return null;
    }

    function getSubscribers($source) {
        $subscribers = [];
        $subscribers[] = [
            'principaluri' => 'principals/subscriber/56664eadf6d7d8e41d263esz',
            'uri'          => 'subscription',
            'source'       => 'calendars/54b64eadf6d7d8e41d263e0f/publicCal1'
        ];
        $subscribers[] = [
            'principaluri' => 'principals/subscriber/5sdf64eadf6d7d8e41d23e54',
            'uri'          => 'subscription2',
            'source'       => 'calendars/54b64eadf6d7d8e41d263e0f/publicCal1'
        ];

        $match = array_keys(array_column($subscribers, 'source'), $source);
          return $match;
    }
}

class CountingBackendMock extends SimpleBackendMock {
    public $publicRight = null;
    public $getInvitesCalls = 0;
    public $getCalendarPublicRightCalls = 0;

    function resetCounters() {
        $this->getInvitesCalls = 0;
        $this->getCalendarPublicRightCalls = 0;
    }

    function getInvites($calendarId) {
        $this->getInvitesCalls++;

        return parent::getInvites($calendarId);
    }

    // Like the Mongo backend, only return the objects that exist
    function getMultipleCalendarObjects($calendarId, array $uris) {
        return array_values(array_filter(parent::getMultipleCalendarObjects($calendarId, $uris)));
    }

    function getCalendarPublicRight() {
        $this->getCalendarPublicRightCalls++;

        return $this->publicRight;
    }

    function saveCalendarPublicRight($calendarId, $privilege, $calendarInfo) {
        $this->publicRight = $privilege;
    }
}

class FixedInvitesBackendMock extends CountingBackendMock {
    public $invites = [];

    function getInvites($calendarId) {
        $this->getInvitesCalls++;

        return $this->invites;
    }
}
