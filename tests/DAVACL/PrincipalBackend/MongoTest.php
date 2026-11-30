<?php

namespace ESN\DAVACL\PrincipalBackend;

use \ESN\Utils\AuthTenant as AuthTenant;

require_once ESN_TEST_BASE. '/DAV/MongoFindCounter.php';

#[\AllowDynamicProperties]
class MongoTest extends \PHPUnit\Framework\TestCase {
    protected static $esndb;
    protected static $tenant;
    protected static $domainMembers;

    const USER_ID = '54313fcc398fef406b0041b6';
    const USER_WITH_TWO_ACCOUNTS_ID = '54313fcc398fef406b0041b7';
    const USER_WITH_ACCOUNT_ID = '54313fcc398fef406b0041b8';
    const USER_WITH_NO_EMAIL_ID = '54313fcc398fef406b0041b9';
    const USER_WITH_NO_EMAIL_ACCOUNT_ID = '54313fcc398fef406b0041c0';
    const USER_WITH_NO_FIRSTNAME = '54313fcc398fef406b0041c1';
    const USER_WITH_NO_LASTNAME = '54313fcc398fef406b0041c2';
    const USER_DOMAIN_ADMIN_ID = '54313fcc398fef406b0041c3';
    const PROJECT_ID = '54b64eadf6d7d8e41d263e0f';
    const RESOURCE_ID = '82113fcc398fef406b0041b7';
    const OTHER_RESOURCE_ID = '82113fcc398fef406b0041ba';
    const TEAM_CALENDAR_ID = '82113fcc398fef406b0041b8';
    const OTHER_TEAM_CALENDAR_ID = '82113fcc398fef406b0041b9';
    const USER_WITHOUT_DOMAINS_ID = '54313fcc398fef406b0041c4';
    const USER_FROM_OTHER_DOMAIN_ID = '54313fcc398fef406b0041c5';
    const RESOURCE_WITHOUT_DOMAIN_ID = '82113fcc398fef406b0041bb';
    const DOMAIN_ID = '5a095e2c46b72521d03f6d75';
    const OTHER_DOMAIN_ID = '5a095e2c46b72521d03f6d76';

    static function setUpBeforeClass(): void {
        $mc = new \MongoDB\Client(ESN_MONGO_ESNURI);
        self::$esndb = $mc->{ESN_MONGO_ESNDB};
        self::$esndb->drop();

        self::$tenant = new AuthTenant(self::USER_ID, self::DOMAIN_ID);

        self::$domainMembers = [
            'principals/users/' . self::USER_ID,
            'principals/users/' . self::USER_WITH_NO_LASTNAME,
            'principals/users/' . self::USER_WITH_NO_FIRSTNAME,
            'principals/users/' . self::USER_WITH_ACCOUNT_ID,
            'principals/users/' . self::USER_WITH_TWO_ACCOUNTS_ID,
            'principals/users/' . self::USER_WITH_NO_EMAIL_ID,
            'principals/users/' . self::USER_WITH_NO_EMAIL_ACCOUNT_ID,
            'principals/users/' . self::USER_DOMAIN_ADMIN_ID
        ];

        self::$esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID),
            'name' => 'example.com',
            'administrators' => [
                [
                    'user_id' => self::USER_DOMAIN_ADMIN_ID
                ]
            ]
        ]);
        self::$esndb->domains->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID),
            'name' => 'other.test',
            'administrators' => []
        ]);
        self::$esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_ID),
            'firstname' => 'first',
            'lastname' => 'last',
            'accounts' => [
                [ 'type' => 'email', 'emails' => [ 'user@example.com' ] ]
            ],
            'domains' => [
                [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]
            ]
        ]);
        self::$esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_WITH_NO_LASTNAME),
            'firstname' => 'Originalname',
            'accounts' => [
                [ 'type' => 'email', 'emails' => [ 'userNoLast@example.com' ] ]
            ],
            'domains' => [
                [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]
            ]
        ]);
        self::$esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_WITH_NO_FIRSTNAME),
            'lastname' => 'lastname',
            'accounts' => [
                [ 'type' => 'email', 'emails' => [ 'userNoFirst@example.com' ] ]
            ],
            'domains' => [
                [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]
            ]
        ]);
        self::$esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_WITH_ACCOUNT_ID),
            'firstname' => 'withAccount',
            'lastname' => 'last',
            'accounts' => [
                [ 'type' => 'email', 'emails' => [ 'userWithAccount@example.com' ] ]
            ],
            'domains' => [
                [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]
            ]
        ]);
        self::$esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_WITH_TWO_ACCOUNTS_ID),
            'firstname' => 'withTwoAccounts',
            'lastname' => 'last',
            'accounts' => [
                [ 'type' => 'twitter' ],
                [ 'type' => 'email', 'emails' => [ 'userWithTwoAccounts@example.com' ] ]
            ],
            'domains' => [
                [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]
            ]
        ]);
        self::$esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_WITH_NO_EMAIL_ID),
            'firstname' => 'withNoEmail',
            'lastname' => 'last',
            'domains' => [
                [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]
            ]
        ]);
        self::$esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_WITH_NO_EMAIL_ACCOUNT_ID),
            'firstname' => 'withNoEmailAccount',
            'lastname' => 'last',
            'accounts' => [
                [ 'type' => 'twitter' ]
            ],
            'domains' => [
                [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]
            ]
        ]);
        self::$esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_DOMAIN_ADMIN_ID),
            'firstname' => 'admin',
            'lastname' => 'admin',
            'accounts' => [
                [ 'type' => 'email', 'emails' => [ 'admin@example.com' ] ]
            ],
            'domains' => [
                [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]
            ]
        ]);

        self::$esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::RESOURCE_ID),
            'name' => 'resource',
            'domain' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)
        ]);
        self::$esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_RESOURCE_ID),
            'name' => 'other resource',
            'domain' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID)
        ]);
        self::$esndb->team_calendars->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::TEAM_CALENDAR_ID),
            'domainId' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID),
            'domainName' => 'example.com',
            'name' => 'sales',
            'displayName' => 'Sales Team'
        ]);
        self::$esndb->team_calendars->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_TEAM_CALENDAR_ID),
            'domainId' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID),
            'domainName' => 'other.test',
            'name' => 'sales',
            'displayName' => 'Other Sales Team'
        ]);
    }

    static function tearDownAfterClass(): void {
        self::$esndb->drop();
        self::$esndb = null;
    }

    function testInvalidPrincipal() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $principals = $backend->getPrincipalsByPrefix('unknown');
        $this->assertEquals(count($principals), 0);

        $principals = $backend->getPrincipalsByPrefix('principals/unknown');
        $this->assertEquals(count($principals), 0);

        $principals = $backend->getPrincipalsByPrefix('principals/users/unknown');
        $this->assertEquals(count($principals), 0);

        $principal = $backend->getPrincipalByPath('principals/users/54315d8c398fef1c6d0041a7');
        $this->assertNull($principal);

        $principal = $backend->getPrincipalByPath('principals/users');
        $this->assertNull($principal);
    }

    function testUserPrincipals() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $principals = $backend->getPrincipalsByPrefix('principals/users');
        $principal = $backend->getPrincipalByPath('principals/users/' . self::USER_ID);
        $principalWithAccount = $backend->getPrincipalByPath('principals/users/' . self::USER_WITH_ACCOUNT_ID);
        $principalWithTwoAccounts = $backend->getPrincipalByPath('principals/users/' . self::USER_WITH_TWO_ACCOUNTS_ID);
        $principalWithNoEmail = $backend->getPrincipalByPath('principals/users/' . self::USER_WITH_NO_EMAIL_ID);
        $principalWithNoEmailAccount = $backend->getPrincipalByPath('principals/users/' . self::USER_WITH_NO_EMAIL_ACCOUNT_ID);
        $principalWithNoFirstname = $backend->getPrincipalByPath('principals/users/' . self::USER_WITH_NO_FIRSTNAME);
        $principalWithNoLastname = $backend->getPrincipalByPath('principals/users/' . self::USER_WITH_NO_LASTNAME);
        $principalAdmin = $backend->getPrincipalByPath('principals/users/' . self::USER_DOMAIN_ADMIN_ID);
        $this->assertEquals(count($principals), 8);

        $expected = [
            'uri' => 'principals/users/' . self::USER_ID,
            'id' => self::USER_ID,
            '{DAV:}displayname' => 'first last',
            '{http://sabredav.org/ns}email-address' => 'user@example.com',
            'groupPrincipals' => [
                [
                    'uri' => 'principals/domains/' . self::DOMAIN_ID,
                    'administrators' => ['principals/users/' . self::USER_DOMAIN_ADMIN_ID]
                ]
            ]
        ];
        $expectedWithNoEmail = [
            'uri' => 'principals/users/' . self::USER_WITH_NO_EMAIL_ID,
            'id' => self::USER_WITH_NO_EMAIL_ID,
            '{DAV:}displayname' => 'withNoEmail last',
            '{http://sabredav.org/ns}email-address' => null,
            'groupPrincipals' => [
                [
                    'uri' => 'principals/domains/' . self::DOMAIN_ID,
                    'administrators' => ['principals/users/' . self::USER_DOMAIN_ADMIN_ID]
                ]
            ]
        ];
        $expectedWithNoEmailAccount = [
            'uri' => 'principals/users/' . self::USER_WITH_NO_EMAIL_ACCOUNT_ID,
            'id' => self::USER_WITH_NO_EMAIL_ACCOUNT_ID,
            '{DAV:}displayname' => 'withNoEmailAccount last',
            '{http://sabredav.org/ns}email-address' => null,
            'groupPrincipals' => [
                [
                    'uri' => 'principals/domains/' . self::DOMAIN_ID,
                    'administrators' => ['principals/users/' . self::USER_DOMAIN_ADMIN_ID]
                ]
            ]
        ];
        $expectedWithNoLastname = [
            'uri' => 'principals/users/' . self::USER_WITH_NO_LASTNAME,
            'id' => self::USER_WITH_NO_LASTNAME,
            '{DAV:}displayname' => 'Originalname',
            '{http://sabredav.org/ns}email-address' => 'userNoLast@example.com',
            'groupPrincipals' => [
                [
                    'uri' => 'principals/domains/' . self::DOMAIN_ID,
                    'administrators' => ['principals/users/' . self::USER_DOMAIN_ADMIN_ID]
                ]
            ]
        ];
        $expectedWithNoFirstname = [
            'uri' => 'principals/users/' . self::USER_WITH_NO_FIRSTNAME,
            'id' => self::USER_WITH_NO_FIRSTNAME,
            '{DAV:}displayname' => ' lastname',
            '{http://sabredav.org/ns}email-address' => 'userNoFirst@example.com',
            'groupPrincipals' => [
                [
                    'uri' => 'principals/domains/' . self::DOMAIN_ID,
                    'administrators' => ['principals/users/' . self::USER_DOMAIN_ADMIN_ID]
                ]
            ]
        ];
        $expectedWithAccount = [
            'uri' => 'principals/users/' . self::USER_WITH_ACCOUNT_ID,
            'id' => self::USER_WITH_ACCOUNT_ID,
            '{DAV:}displayname' => 'withAccount last',
            '{http://sabredav.org/ns}email-address' => 'userWithAccount@example.com',
            'groupPrincipals' => [
                [
                    'uri' => 'principals/domains/' . self::DOMAIN_ID,
                    'administrators' => ['principals/users/' . self::USER_DOMAIN_ADMIN_ID]
                ]
            ]
        ];
        $expectedWithTwoAccounts = [
            'uri' => 'principals/users/' . self::USER_WITH_TWO_ACCOUNTS_ID,
            'id' => self::USER_WITH_TWO_ACCOUNTS_ID,
            '{DAV:}displayname' => 'withTwoAccounts last',
            '{http://sabredav.org/ns}email-address' => 'userWithTwoAccounts@example.com',
            'groupPrincipals' => [
                [
                    'uri' => 'principals/domains/' . self::DOMAIN_ID,
                    'administrators' => ['principals/users/' . self::USER_DOMAIN_ADMIN_ID]
                ]
            ]
        ];
        $expectedAdmin = [
            'uri' => 'principals/users/' . self::USER_DOMAIN_ADMIN_ID,
            'id' => self::USER_DOMAIN_ADMIN_ID,
            '{DAV:}displayname' => 'admin admin',
            '{http://sabredav.org/ns}email-address' => 'admin@example.com',
            'groupPrincipals' => [
                [
                    'uri' => 'principals/domains/' . self::DOMAIN_ID,
                    'administrators' => ['principals/users/' . self::USER_DOMAIN_ADMIN_ID]
                ]
            ],
            'adminForDomains' => [ self::DOMAIN_ID ]
        ];

        $this->assertEquals($expected, $principals[0]);
        $this->assertEquals($expected, $principal);
        $this->assertEquals($expectedWithNoEmail, $principalWithNoEmail);
        $this->assertEquals($expectedWithNoEmailAccount, $principalWithNoEmailAccount);
        $this->assertEquals($expectedWithNoFirstname, $principalWithNoFirstname);
        $this->assertEquals($expectedWithNoLastname, $principalWithNoLastname);
        $this->assertEquals($expectedWithAccount, $principalWithAccount);
        $this->assertEquals($expectedWithTwoAccounts, $principalWithTwoAccounts);
        $this->assertEquals($expectedAdmin, $principalAdmin);

        // Extra check to make sure no mongo ids are used
        $this->assertSame($expected['id'], $principals[0]['id']);
        $this->assertSame($expected['id'], $principal['id']);
    }

    function testUserPrincipalsByPrefixShouldNotListTheDomainMembers() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend, &$principals) {
            $principals = $backend->getPrincipalsByPrefix('principals/users');
        });

        $this->assertCount(8, $principals);
        foreach ($principals as $principal) {
            $this->assertArrayNotHasKey('members', $principal['groupPrincipals'][0]);
        }
        // The users only: their domains come from the documents listed, and the
        // members of the domain are never read
        $this->assertEquals(1, $queries);
    }

    function testUserPrincipalByPathShouldNotReadTheDomainMembers() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend) {
            $backend->getPrincipalByPath('principals/users/' . self::USER_ID);
        });

        // The user only: its domains come from its document, and the users of the
        // domain are not read
        $this->assertEquals(1, $queries);
    }

    function testResolvingTheCurrentUserShouldReadItsUserDocumentOnce() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $queries = \ESN\DAV\MongoFindCounter::count('users', fn() => $this->resolveCurrentUser($backend));

        $this->assertEquals(1, $queries);
    }

    function testResolvingTheCurrentUserShouldReadItsDomainDocumentOnce() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $queries = \ESN\DAV\MongoFindCounter::count('domains', fn() => $this->resolveCurrentUser($backend));

        $this->assertEquals(1, $queries);
    }

    function testResolvingTheCurrentUserTwiceShouldGiveTheSamePrincipals() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertEquals($this->resolveCurrentUser($backend), $this->resolveCurrentUser($backend));
        $this->assertEquals(
            $this->resolveCurrentUser(new Mongo(self::$esndb, self::$tenant)),
            $this->resolveCurrentUser($backend)
        );
    }

    function testDomainPrincipalShouldListItsAdministratorsFromTheMemoizedDocument() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $backend->getPrincipalByPath('principals/users/' . self::USER_ID);

        $queries = \ESN\DAV\MongoFindCounter::count('domains', function () use ($backend, &$principal) {
            $principal = $backend->getPrincipalByPath('principals/domains/' . self::DOMAIN_ID);
        });

        $this->assertEquals(0, $queries);
        $this->assertEquals(['principals/users/' . self::USER_DOMAIN_ADMIN_ID], $principal['administrators']);
    }

    /**
     * What sabre resolves for the current user on every request: its principal, its
     * group membership, then the principal of each of its groups.
     */
    private function resolveCurrentUser(Mongo $backend): array {
        $userPrincipal = $backend->getPrincipalByPath('principals/users/' . self::USER_ID);
        $groups = $backend->getGroupMembership('principals/users/' . self::USER_ID);

        return [$userPrincipal, $groups, array_map(fn($group) => $backend->getPrincipalByPath($group), $groups)];
    }

    function testDomainPrincipalByPathShouldNotReadTheDomainMembers() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend) {
            $principal = $backend->getPrincipalByPath('principals/domains/' . self::DOMAIN_ID);
            $this->assertArrayNotHasKey('members', $principal);
        });

        // The ACL plugin resolves the domains of the caller on every request:
        // listing every user of the domain is left to the group address books.
        $this->assertEquals(0, $queries);
        $this->assertEqualsCanonicalizing(self::$domainMembers,
            $backend->getGroupMemberSet('principals/domains/' . self::DOMAIN_ID));
    }

    function testDomainPrincipalsByPrefix() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $principals = $backend->getPrincipalsByPrefix('principals/domains');
        $principal = $backend->getPrincipalByPath('principals/domains/' . self::DOMAIN_ID);
        $this->assertEquals(count($principals), 1);

        $expected = [
            'uri' => 'principals/domains/' . self::DOMAIN_ID,
            'id' => self::DOMAIN_ID,
            '{DAV:}displayname' => 'example.com',
            'groupPrincipals' => [],
            'administrators' => [
                'principals/users/' . self::USER_DOMAIN_ADMIN_ID
            ]
        ];

        $this->assertEquals($expected, $principals[0]);
        $this->assertEquals($expected, $principal);

        // Extra check to make sure no mongo ids are used
        $this->assertSame($expected['id'], $principals[0]['id']);
        $this->assertSame($expected['id'], $principal['id']);
    }

    function testResourcesPrincipalsByPrefix() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $principals = $backend->getPrincipalsByPrefix('principals/resources');
        $principal = $backend->getPrincipalByPath('principals/resources/' . self::RESOURCE_ID);
        $this->assertEquals(count($principals), 1);

        $expected = [
            'uri' => 'principals/resources/' . self::RESOURCE_ID,
            'id' => self::RESOURCE_ID,
            '{DAV:}displayname' => 'resource',
            '{http://sabredav.org/ns}email-address' => self::RESOURCE_ID . '@example.com',
            'groupPrincipals' => []
        ];

        $expectedFromPrefix = [
            'uri' => 'principals/resources/' . self::RESOURCE_ID,
            'id' => self::RESOURCE_ID,
            '{DAV:}displayname' => 'resource',
            'groupPrincipals' => []
        ];

        $this->assertEquals($expectedFromPrefix, $principals[0]);
        $this->assertEquals($expected, $principal);

        // Extra check to make sure no mongo ids are used
        $this->assertSame($expectedFromPrefix['id'], $principals[0]['id']);
        $this->assertSame($expected['id'], $principal['id']);
    }

    function testResourcePrincipalShouldHoldItsCustomAddress() {
        $resourceId = '68fef2e630c9f300553cf04b';
        self::$esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId($resourceId),
            'name' => 'room',
            'emailAddress' => 'Room-A@example.com',
            'domain' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)
        ]);
        $backend = new Mongo(self::$esndb, self::$tenant);

        try {
            $principal = $backend->getPrincipalByPath('principals/resources/' . $resourceId);
        } finally {
            self::$esndb->resources->deleteOne(['_id' => new \MongoDB\BSON\ObjectId($resourceId)]);
        }

        $this->assertSame('room-a@example.com', $principal[\ESN\CalDAV\Principal\PrincipalResource::CUSTOM_EMAIL_ADDRESS]);
        $this->assertSame(['mailto:' . $resourceId . '@example.com', 'mailto:room-a@example.com'],
            (new \ESN\CalDAV\Principal\PrincipalResource($backend, $principal))->getCalendarAddresses());
        // Its calendar address stays the <id>@<domain> one
        $this->assertSame($resourceId . '@example.com', $principal['{http://sabredav.org/ns}email-address']);
    }

    function testResourcePrincipalShouldRejectCrossDomainAccess() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);

        $backend = new Mongo(self::$esndb, self::$tenant);
        $backend->getPrincipalByPath('principals/resources/' . self::OTHER_RESOURCE_ID);
    }

    function testResourcePrincipalShouldRejectResourceWithoutDomain() {
        $this->assertPrincipalForbidden(
            'resources',
            [ '_id' => new \MongoDB\BSON\ObjectId(self::RESOURCE_WITHOUT_DOMAIN_ID), 'name' => 'no domain' ],
            'principals/resources/' . self::RESOURCE_WITHOUT_DOMAIN_ID
        );
    }

    function testUserPrincipalShouldRejectUserWithoutDomains() {
        $this->assertPrincipalForbidden(
            'users',
            [ '_id' => new \MongoDB\BSON\ObjectId(self::USER_WITHOUT_DOMAINS_ID), 'firstname' => 'no domain' ],
            'principals/users/' . self::USER_WITHOUT_DOMAINS_ID
        );
    }

    function testUserPrincipalShouldRejectUserWithEmptyDomains() {
        $this->assertPrincipalForbidden(
            'users',
            [ '_id' => new \MongoDB\BSON\ObjectId(self::USER_WITHOUT_DOMAINS_ID), 'domains' => [] ],
            'principals/users/' . self::USER_WITHOUT_DOMAINS_ID
        );
    }

    function testUserPrincipalShouldRejectCrossDomainAccess() {
        $this->assertPrincipalForbidden(
            'users',
            [
                '_id' => new \MongoDB\BSON\ObjectId(self::USER_FROM_OTHER_DOMAIN_ID),
                'domains' => [ [ 'domain_id' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID) ] ]
            ],
            'principals/users/' . self::USER_FROM_OTHER_DOMAIN_ID
        );
    }

    private function assertPrincipalForbidden(string $collection, array $document, string $path): void {
        self::$esndb->{$collection}->insertOne($document);
        try {
            $backend = new Mongo(self::$esndb, self::$tenant);
            $this->expectException(\Sabre\DAV\Exception\Forbidden::class);
            $backend->getPrincipalByPath($path);
        } finally {
            self::$esndb->{$collection}->deleteOne([ '_id' => $document['_id'] ]);
        }
    }

    function testTeamCalendarPrincipalsByPrefix() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $principals = $backend->getPrincipalsByPrefix('principals/team-calendars');
        $principal = $backend->getPrincipalByPath('principals/team-calendars/' . self::TEAM_CALENDAR_ID);
        $this->assertEquals(count($principals), 1);

        $expected = [
            'uri' => 'principals/team-calendars/' . self::TEAM_CALENDAR_ID,
            'id' => self::TEAM_CALENDAR_ID,
            '{DAV:}displayname' => 'Sales Team',
            '{http://sabredav.org/ns}email-address' => self::TEAM_CALENDAR_ID . '@example.com',
            'groupPrincipals' => []
        ];

        $this->assertEquals($expected, $principals[0]);
        $this->assertEquals($expected, $principal);

        $this->assertSame($expected['id'], $principals[0]['id']);
        $this->assertSame($expected['id'], $principal['id']);
    }

    function testTeamCalendarPrincipalShouldRejectCrossDomainAccess() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);

        $backend = new Mongo(self::$esndb, self::$tenant);
        $backend->getPrincipalByPath('principals/team-calendars/' . self::OTHER_TEAM_CALENDAR_ID);
    }

    function testTeamCalendarCustomAddressResolves() {
        $customId = '82113fcc398fef406b0041c0';
        $otherDomainCustomId = '82113fcc398fef406b0041c1';
        self::$esndb->team_calendars->insertMany([
            [
                '_id' => new \MongoDB\BSON\ObjectId($customId),
                'domainId' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID),
                'domainName' => 'example.com',
                'name' => 'team',
                'emailAddress' => 'team@example.com'
            ],
            [
                '_id' => new \MongoDB\BSON\ObjectId($otherDomainCustomId),
                'domainId' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID),
                'domainName' => 'other.test',
                'name' => 'team',
                'emailAddress' => 'other-team@other.test'
            ]
        ]);

        try {
            $backend = new Mongo(self::$esndb, self::$tenant);

            $this->assertSame("principals/team-calendars/$customId",
                $backend->findByUri('mailto:team@example.com', 'principals/team-calendars'));
            $this->assertSame("principals/team-calendars/$customId",
                $backend->findByUri('mailto:Team@EXAMPLE.com', 'principals/team-calendars'));
            $this->assertSame("principals/team-calendars/$customId",
                $backend->findByUri("mailto:$customId@example.com", 'principals/team-calendars'));
            $this->assertNull($backend->findByUri('mailto:other-team@other.test', 'principals/team-calendars'));
            $this->assertNull($backend->findByUri('mailto:xteam@example.com', 'principals/team-calendars'));
        } finally {
            self::$esndb->team_calendars->deleteMany(['_id' => ['$in' => [
                new \MongoDB\BSON\ObjectId($customId),
                new \MongoDB\BSON\ObjectId($otherDomainCustomId)
            ]]]);
        }
    }

    function testGetGroupMemberSet() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $expected = array('principals/users/' . self::USER_ID);

        $expectedFromDomain = [
            'principals/users/' . self::USER_ID,
            'principals/users/' . self::USER_WITH_NO_LASTNAME,
            'principals/users/' . self::USER_WITH_NO_FIRSTNAME,
            'principals/users/' . self::USER_WITH_ACCOUNT_ID,
            'principals/users/' . self::USER_WITH_TWO_ACCOUNTS_ID,
            'principals/users/' . self::USER_WITH_NO_EMAIL_ID,
            'principals/users/' . self::USER_WITH_NO_EMAIL_ACCOUNT_ID,
            'principals/users/' . self::USER_DOMAIN_ADMIN_ID

        ];

        $this->assertEquals($expectedFromDomain,$backend->getGroupMemberSet('principals/domains/' . self::DOMAIN_ID));
    }

    function testGetGroupMembership() {
        $backend  = new Mongo(self::$esndb, self::$tenant);

        $expected = array(
            'principals/domains/' . self::DOMAIN_ID
        );
        $this->assertEquals($expected,$backend->getGroupMembership('principals/users/' . self::USER_ID));
    }

    function testSetGroupMemberSetPRoject() {
        $this->expectException(\Sabre\DAV\Exception\MethodNotAllowed::class);
        $backend = new Mongo(self::$esndb, self::$tenant);
        $backend->setGroupMemberSet('principals/' . self::PROJECT_ID, array());
    }

    function testSearchPrincipals() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $result = $backend->searchPrincipals('principals/users', array('{DAV:}blabla' => 'foo'));
        $this->assertEquals(array(), $result);

        $result = $backend->searchPrincipals('principals/users', array('{DAV:}displayname' => 'FIrST', '{http://sabredav.org/ns}email-address' => 'USER@EXAMPLE.CoM'));
        $this->assertEquals(array('principals/users/' . self::USER_ID), $result);

        $result = $backend->searchPrincipals('mom', array('{DAV:}displayname' => 'FIrST', '{http://sabredav.org/ns}email-address' => 'USER@EXAMPLE.CoM'));
        $this->assertEquals(array(), $result);

        $result = $backend->searchPrincipals('principals/users', array('{DAV:}displayname' => 'FIrST', '{http://sabredav.org/ns}email-address' => 'NOTFOUND'), 'anyof');
        $this->assertEquals(array('principals/users/' . self::USER_ID), $result);

        $result = $backend->searchPrincipals('principals/resources', array('{http://sabredav.org/ns}email-address' => self::RESOURCE_ID . '@EXAMPLE.CoM'));
        $this->assertEquals(array('principals/resources/' . self::RESOURCE_ID), $result);

        $result = $backend->searchPrincipals('principals/resources', array('{http://sabredav.org/ns}email-address' => self::OTHER_RESOURCE_ID . '@other.test'));
        $this->assertEquals([], $result);

        $result = $backend->searchPrincipals('principals/resources', array('{http://sabredav.org/ns}email-address' => 'resource@EXAMPLE.CoM'));
        $this->assertEquals([], $result);

        $result = $backend->searchPrincipals('principals/domains', array('{DAV:}displayname' => 'example.com'));
        $this->assertEquals(array('principals/domains/' . self::DOMAIN_ID), $result);

        $result = $backend->searchPrincipals('principals/domains', array('{DAV:}displayname' => 'notexist'));
        $this->assertEquals([], $result);

        $result = $backend->searchPrincipals('principals/domains', array('{DAV:}displayname' => 'other.test'));
        $this->assertEquals([], $result, 'the name of another tenant must not be searchable');

        $result = $backend->searchPrincipals('principals/domains', array('{DAV:}displayname' => '.'), 'anyof');
        $this->assertEquals(array('principals/domains/' . self::DOMAIN_ID), $result);

        $result = $backend->searchPrincipals('principals/team-calendars', array('{DAV:}displayname' => 'sales'));
        $this->assertEquals([], $result);

        $result = $backend->searchPrincipals('principals/team-calendars', array('{http://sabredav.org/ns}email-address' => self::TEAM_CALENDAR_ID . '@EXAMPLE.CoM'));
        $this->assertEquals(array('principals/team-calendars/' . self::TEAM_CALENDAR_ID), $result);

        $result = $backend->searchPrincipals('principals/team-calendars', array('{http://sabredav.org/ns}email-address' => self::TEAM_CALENDAR_ID . '@other.test'));
        $this->assertEquals([], $result);

        $result = $backend->searchPrincipals('principals/team-calendars', array('{DAV:}displayname' => 'other sales'));
        $this->assertEquals([], $result);
    }

    function testFindByUriResourceAddressMustMatchItsDomain() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->findByUri('mailto:' . self::RESOURCE_ID, 'principals/resources'));
        $this->assertNull($backend->findByUri('mailto:' . self::RESOURCE_ID . '@external.example', 'principals/resources'));
        $this->assertSame('principals/resources/' . self::RESOURCE_ID,
            $backend->findByUri('mailto:' . self::RESOURCE_ID . '@example.com', 'principals/resources'));
    }

    function testFindByUriUserAddressIgnoresAsciiCaseOnly() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertSame('principals/users/' . self::USER_ID,
            $backend->findByUri('mailto:USER@Example.COM', 'principals/users'));
        $this->assertSame('principals/users/' . self::USER_WITH_NO_LASTNAME,
            $backend->findByUri('mailto:usernolast@example.com', 'principals/users'));
        // U+017F LATIN SMALL LETTER LONG S folds to 's' in Unicode
        $this->assertNull($backend->findByUri("mailto:u\u{017F}er@example.com", 'principals/users'));
        $this->assertNull($backend->findByUri("mailto:admin@example.com\n", 'principals/users'));
        $this->assertNull($backend->findByUri('mailto:user@example.co', 'principals/users'));
    }

    /**
     * No mailbox is longer than 254 characters (RFC 5321 section 4.5.3.1.3): such an
     * address is unknown, it must not be turned into a regex longer than MongoDB accepts.
     */
    function testFindByUriUserAddressLongerThanAnyMailboxIsUnknown() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->findByUri('mailto:' . self::overlongAddress(), 'principals/users'));
    }

    function testSearchUserPrincipalsWithAnAddressLongerThanAnyMailboxFindsNoAddressMatch() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertSame([], $backend->searchPrincipals('principals/users', [
            '{http://sabredav.org/ns}email-address' => self::overlongAddress()
        ]));
        $this->assertSame(['principals/users/' . self::USER_ID], $backend->searchPrincipals('principals/users', [
            '{DAV:}displayname' => 'first',
            '{http://sabredav.org/ns}email-address' => self::overlongAddress()
        ], 'anyof'));
    }

    function testResolvedUserPrincipalsShouldTreatAddressesLongerThanAnyMailboxAsUnknown() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $addresses = [self::overlongAddress(), 'usernolast@example.com'];

        $principals = $backend->withUserPrincipalsResolved($addresses, fn() => array_map(
            fn($address) => $backend->findByUri('mailto:' . $address, 'principals/users'),
            $addresses
        ));

        $this->assertSame([null, 'principals/users/' . self::USER_WITH_NO_LASTNAME], $principals);
    }

    private static function overlongAddress(): string {
        return str_repeat('a', 10000) . '@example.com';
    }

    function testSearchUserPrincipalsAnyofKeepsAddressesStoredInAnotherCase() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $result = $backend->searchPrincipals('principals/users', [
            '{DAV:}displayname' => 'first',
            '{http://sabredav.org/ns}email-address' => 'usernolast@example.com'
        ], 'anyof');

        sort($result);
        $expected = [
            'principals/users/' . self::USER_ID,
            'principals/users/' . self::USER_WITH_NO_LASTNAME
        ];
        sort($expected);
        $this->assertEquals($expected, $result);
    }

    function testResolvedUserPrincipalsShouldBeLookedUpInASingleQuery() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $addresses = [
            'user@example.com',
            'userNoLast@example.com',
            'userNoFirst@example.com',
            'userWithAccount@example.com',
            'userWithTwoAccounts@example.com'
        ];

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend, $addresses, &$principals) {
            $principals = $backend->withUserPrincipalsResolved($addresses, fn() => array_map(
                fn($address) => $backend->findByUri('mailto:' . $address, 'principals/users'),
                $addresses
            ));
        });

        $this->assertSame([
            'principals/users/' . self::USER_ID,
            'principals/users/' . self::USER_WITH_NO_LASTNAME,
            'principals/users/' . self::USER_WITH_NO_FIRSTNAME,
            'principals/users/' . self::USER_WITH_ACCOUNT_ID,
            'principals/users/' . self::USER_WITH_TWO_ACCOUNTS_ID
        ], $principals);
        $this->assertEquals(1, $queries);
    }

    function testResolvedUserPrincipalsShouldFallBackOnlyForUnresolvedAddresses() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend, &$principals) {
            $principals = $backend->withUserPrincipalsResolved(['user@example.com', 'usernolast@example.com'], fn() => [
                $backend->findByUri('mailto:user@example.com', 'principals/users'),
                $backend->findByUri('mailto:usernolast@example.com', 'principals/users')
            ]);
        });

        // The exact lookup finds the first address only: it must not hide the second one
        $this->assertSame([
            'principals/users/' . self::USER_ID,
            'principals/users/' . self::USER_WITH_NO_LASTNAME
        ], $principals);
        $this->assertEquals(2, $queries);
    }

    function testResolvedUserPrincipalsShouldIgnoreAsciiCaseOnly() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $addresses = ['USER@Example.COM', "u\u{017F}er@example.com", "admin@example.com\n", 'user@example.co'];

        $principals = $backend->withUserPrincipalsResolved($addresses, fn() => array_map(
            fn($address) => $backend->findByUri('mailto:' . $address, 'principals/users'),
            $addresses
        ));

        $this->assertSame(['principals/users/' . self::USER_ID, null, null, null], $principals);
    }

    function testResolvedUserPrincipalsShouldBeReusedHitsAndMissesAlike() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend, &$principals) {
            $principals = $backend->withUserPrincipalsResolved(['user@example.com', 'external@example.com'], fn() => [
                $backend->findByUri('mailto:user@example.com', 'principals/users'),
                $backend->findByUri('mailto:external@example.com', 'principals/users'),
                $backend->findByUri('mailto:user@example.com', 'principals/users'),
                $backend->findByUri('mailto:external@example.com', 'principals/users')
            ]);
        });

        $this->assertSame(['principals/users/' . self::USER_ID, null, 'principals/users/' . self::USER_ID, null], $principals);
        // The exact lookup, then the case-folded one for the external address
        $this->assertEquals(2, $queries);
    }

    function testUserPrincipalsResolvedLaterInTheOperationShouldBeLookedUpOnce() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend, &$principals) {
            $principals = $backend->withUserPrincipalsResolved([], fn() => [
                $backend->findByUri('mailto:admin@example.com', 'principals/users'),
                $backend->findByUri('mailto:admin@example.com', 'principals/users')
            ]);
        });

        $this->assertSame(['principals/users/' . self::USER_DOMAIN_ADMIN_ID, 'principals/users/' . self::USER_DOMAIN_ADMIN_ID], $principals);
        $this->assertEquals(1, $queries);
    }

    function testResolvedUserPrincipalsShouldBeForgottenAfterTheOperation() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $backend->withUserPrincipalsResolved(['user@example.com'], fn() => null);

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend) {
            $backend->findByUri('mailto:user@example.com', 'principals/users');
        });

        $this->assertEquals(1, $queries);
    }

    function testResolvedUserPrincipalsShouldBeScopedToTheTenant() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $principals = $backend->withUserPrincipalsResolved(['user@example.com'], function () use ($backend) {
            $backend->setAuthTenant(new AuthTenant(self::USER_ID, self::OTHER_DOMAIN_ID));
            try {
                return $backend->findByUri('mailto:user@example.com', 'principals/users');
            } finally {
                $backend->setAuthTenant(self::$tenant);
            }
        });

        $this->assertNull($principals);
    }

    function testResolvedUserPrincipalsShouldOnlyAnswerUserLookups() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $resourceAddress = 'mailto:' . self::RESOURCE_ID . '@example.com';

        $principals = $backend->withUserPrincipalsResolved([self::RESOURCE_ID . '@example.com'], fn() => [
            $backend->findByUri($resourceAddress, 'principals/users'),
            $backend->findByUri($resourceAddress, 'principals/resources')
        ]);

        $this->assertSame([null, 'principals/resources/' . self::RESOURCE_ID], $principals);
    }

    function testResolvedUserPrincipalsShouldSplitLargeAddressListsIntoBatches() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $addresses = array_map(fn($index) => "external$index@example.com", range(1, 51));
        $addresses[] = 'user@example.com';

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () use ($backend, $addresses, &$principal) {
            $principal = $backend->withUserPrincipalsResolved($addresses,
                fn() => $backend->findByUri('mailto:user@example.com', 'principals/users'));
        });

        $this->assertSame('principals/users/' . self::USER_ID, $principal);
        // Two batches, each with its exact lookup then its case-folded one
        $this->assertEquals(4, $queries);
    }

    function testResolvedUserPrincipalsShouldPreferTheAddressInTheCaseGiven() {
        $lowerCaseOwnerId = new \MongoDB\BSON\ObjectId();
        $exactCaseOwnerId = new \MongoDB\BSON\ObjectId();
        self::$esndb->users->insertMany([
            $this->userWithEmails($lowerCaseOwnerId, ['aaron@example.com', 'alice@example.com']),
            $this->userWithEmails($exactCaseOwnerId, ['Alice@example.com'])
        ]);

        try {
            $backend = new Mongo(self::$esndb, self::$tenant);
            $principals = $backend->withUserPrincipalsResolved(['aaron@example.com', 'Alice@example.com', 'alice@example.com'], fn() => [
                $backend->findByUri('mailto:Alice@example.com', 'principals/users'),
                $backend->findByUri('mailto:alice@example.com', 'principals/users')
            ]);

            $this->assertSame([
                'principals/users/' . $exactCaseOwnerId,
                'principals/users/' . $lowerCaseOwnerId
            ], $principals);
        } finally {
            self::$esndb->users->deleteMany(['_id' => ['$in' => [$lowerCaseOwnerId, $exactCaseOwnerId]]]);
        }
    }

    private function userWithEmails(\MongoDB\BSON\ObjectId $id, array $emails): array {
        return [
            '_id' => $id,
            'accounts' => [[ 'type' => 'email', 'emails' => $emails ]],
            'domains' => [[ 'domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID) ]]
        ];
    }

    function testUpdatePrincipal() {
        $this->expectException(\Sabre\DAV\Exception\MethodNotAllowed::class);
        $backend = new Mongo(self::$esndb, self::$tenant);
        $propPatch = new \Sabre\DAV\PropPatch([
            '{DAV:}displayname' => 'pietje',
            '{http://sabredav.org/ns}vcard-url' => 'blabla',
        ]);
        $backend->updatePrincipal('principals/users/' . self::USER_ID, $propPatch);
    }

    function testAuthTenantByEmailWhenUserExists() {
        $backend  = new Mongo(self::$esndb, self::$tenant);

        $this->assertEquals(self::USER_ID, $backend->getAuthTenantByEmail('user@example.com')->userId);
    }

    function testGetAuthTenantByEmailIgnoresCase() {
        $backend  = new Mongo(self::$esndb, self::$tenant);

        $this->assertEquals(self::USER_ID, $backend->getAuthTenantByEmail('User@Example.COM')->userId);
    }

    function testGetAuthTenantWhenUserDoesNotExist() {
        $backend  = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->getAuthTenantByEmail('drogba@nouri.com'));
    }

    function tesGetAUthTenantByEmailWhenEmailIsNotValid() {
        $backend  = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->getAuthTenantByEmail('drogba'));
    }

    function testGetAuthTenantByResourceEmailWhenResourceExists() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $resourceEmail = self::RESOURCE_ID . '@example.com';

        $result = $backend->getAuthTenantByResourceEmail($resourceEmail);

        $this->assertEquals(self::RESOURCE_ID, (string)$result->userId);
    }

    function testGetAuthTenantByResourceEmailIgnoresDomainCase() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $result = $backend->getAuthTenantByResourceEmail(self::RESOURCE_ID . '@Example.COM');

        $this->assertEquals(self::RESOURCE_ID, (string)$result->userId);
    }

    function testGetAuthTenantByResourceEmailWhenResourceDoesNotExist() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $nonExistentEmail = '000000000000000000000000@test.com';

        $this->assertNull($backend->getAuthTenantByResourceEmail($nonExistentEmail));
    }

    function testAuthTenantByResourceEmailWhenLocalpartIsNotObjectId() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->getAuthTenantByResourceEmail('notanobjectid@test.com'));
    }

    function testAuthTenantByResourceEmailWhenEmailIsNotValid() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->getAuthTenantByResourceEmail('notanemail'));
    }

    function testGetAuthTenantByTeamCalendarEmailWhenTeamCalendarExists() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $teamCalendarEmail = self::TEAM_CALENDAR_ID . '@example.com';

        $result = $backend->getAuthTenantByTeamCalendarEmail($teamCalendarEmail);

        $this->assertEquals(self::TEAM_CALENDAR_ID, (string)$result->userId);
        $this->assertEquals(\ESN\Utils\TenantType::TeamCalendars, $result->tenantType);
    }

    function testGetAuthTenantByTeamCalendarEmailWhenTeamCalendarDoesNotExist() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->getAuthTenantByTeamCalendarEmail('000000000000000000000000@example.com'));
    }

    function testGetAuthTenantByTeamCalendarEmailWhenLocalpartIsNotObjectId() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->getAuthTenantByTeamCalendarEmail('notanobjectid@example.com'));
    }

    function testGetAuthTenantByTeamCalendarEmailWhenEmailIsNotValid() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->getAuthTenantByTeamCalendarEmail('notanemail'));
    }

    function testProvisionUserCreatesUserAndReturnsTenant() {
        $backend = new Mongo(self::$esndb, self::$tenant);
        $email = 'provisioned@example.com';

        $tenant = $backend->provisionUser($email, 'Jane', 'Provisioned');

        $this->assertNotNull($tenant);
        $this->assertEquals(self::DOMAIN_ID, (string) $tenant->domainId);
        $this->assertEquals(\ESN\Utils\TenantType::User, $tenant->tenantType);

        $created = self::$esndb->users->findOne([ 'accounts.emails' => $email ]);
        $this->assertNotNull($created);
        $this->assertEquals($email, $created['email']);
        $this->assertEquals(self::DOMAIN_ID, (string) $created['domains'][0]['domain_id']);
        $this->assertEquals('email', $created['accounts'][0]['type']);
        $this->assertEquals((string) $created['_id'], (string) $tenant->userId);
        // firstname/lastname are stored as provided (backed by the LDAP entry).
        $this->assertEquals('Jane', $created['firstname']);
        $this->assertEquals('Provisioned', $created['lastname']);

        // The freshly provisioned user is now resolvable like any other user.
        $resolved = $backend->getAuthTenantByEmail($email);
        $this->assertNotNull($resolved);
        $this->assertEquals((string) $created['_id'], (string) $resolved->userId);

        self::$esndb->users->deleteOne([ '_id' => $created['_id'] ]);
    }

    function testProvisionUserLowercasesEmail() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $tenant = $backend->provisionUser('MixedCase@Example.com');

        $this->assertNotNull($tenant);
        $created = self::$esndb->users->findOne([ 'accounts.emails' => 'mixedcase@example.com' ]);
        $this->assertNotNull($created);

        self::$esndb->users->deleteOne([ '_id' => $created['_id'] ]);
    }

    function testProvisionUserReturnsNullWhenDomainMissing() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->provisionUser('someone@unknown-domain.test'));
        $this->assertNull(self::$esndb->users->findOne([ 'accounts.emails' => 'someone@unknown-domain.test' ]));
    }

    function testProvisionUserReturnsNullWhenEmailIsNotValid() {
        $backend = new Mongo(self::$esndb, self::$tenant);

        $this->assertNull($backend->provisionUser('notanemail'));
    }
}
