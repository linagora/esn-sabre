<?php

namespace ESN\CalDAV;

use \ESN\Utils\AuthTenant;

require_once ESN_TEST_BASE. '/DAV/MongoFindCounter.php';

/**
 * @medium
 */
#[\AllowDynamicProperties]
class CalendarRootTest extends \PHPUnit\Framework\TestCase {
    protected $esndb;
    protected $sabredb;
    protected $principalBackend;
    protected $caldavBackend;

    const DOMAIN_ID = '5a095e2c46b72521d03f6d75';
    const OTHER_DOMAIN_ID = '5a095e2c46b72521d03f6d76';
    const USER_ID = '54313fcc398fef406b0041b6';
    const OTHER_USER_ID = '54313fcc398fef406b0041b9';
    const UNKNOWN_USER_ID = '54313fcc398fef406b0041ba';
    const RESOURCE_ID = '82113fcc398fef406b0041b7';
    const OTHER_RESOURCE_ID = '82113fcc398fef406b0041b8';
    const TEAM_CALENDAR_ID = '64313fcc398fef406b0041b6';
    const OTHER_TEAM_CALENDAR_ID = '64313fcc398fef406b0041b7';

    function setUp(): void {
        $mcesn = new \MongoDB\Client(ESN_MONGO_ESNURI);
        $this->esndb = $mcesn->{ESN_MONGO_ESNDB};

        $mcsabre = new \MongoDB\Client(ESN_MONGO_SABREURI);
        $this->sabredb = $mcsabre->{ESN_MONGO_SABREDB};

        $this->esndb->drop();
        $this->sabredb->drop();

        $this->principalBackend = new \ESN\DAVACL\PrincipalBackend\Mongo($this->esndb);
        $this->caldavBackend = new \ESN\CalDAV\Backend\Mongo($this->sabredb);

        $this->root = new CalendarRoot($this->principalBackend,
                                       $this->caldavBackend, $this->esndb);
        $this->root->setAuthTenant(new AuthTenant(self::USER_ID, self::DOMAIN_ID));
    }

    function testConstruct() {
        $this->assertTrue($this->root instanceof CalendarRoot);
        $this->assertTrue($this->root instanceof \Sabre\DAV\Collection);
        $this->assertEquals('calendars', $this->root->getName());
    }

    function testChildren() {
        $this->esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId('54313fcc398fef406b0041b6'),
            'domains' => [['domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)]]
        ]);
        $this->esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::RESOURCE_ID),
            'domain' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)
        ]);
        $this->esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_RESOURCE_ID),
            'domain' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID)
        ]);
        $this->esndb->team_calendars->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::TEAM_CALENDAR_ID),
            'domainId' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID),
            'domainName' => 'example.com',
            'name' => 'sales',
            'displayName' => 'Sales Team'
        ]);
        $this->esndb->team_calendars->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_TEAM_CALENDAR_ID),
            'domainId' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID),
            'domainName' => 'other.example.com',
            'name' => 'sales',
            'displayName' => 'Other Sales Team'
        ]);

        $children = $this->root->getChildren();
        $this->assertEquals(3, count($children));

        $user = $children[0];
        $resource = $children[1];
        $teamCalendar = $children[2];

        $this->assertTrue($user instanceof \ESN\CalDAV\CalendarHome);
        $this->assertEquals($user->getName(), '54313fcc398fef406b0041b6');
        $this->assertEquals($user->getOwner(), 'principals/users/54313fcc398fef406b0041b6');

        $this->assertTrue($resource instanceof \ESN\CalDAV\CalendarHome);
        $this->assertEquals($resource->getName(), self::RESOURCE_ID);
        $this->assertEquals($resource->getOwner(), 'principals/resources/' . self::RESOURCE_ID);

        $this->assertTrue($teamCalendar instanceof \ESN\CalDAV\CalendarHome);
        $this->assertEquals($teamCalendar->getName(), self::TEAM_CALENDAR_ID);
        $this->assertEquals($teamCalendar->getOwner(), 'principals/team-calendars/' . self::TEAM_CALENDAR_ID);
    }

    private function insertTenantDirectory() {
        foreach ([self::USER_ID, self::OTHER_USER_ID] as $userId) {
            $this->esndb->users->insertOne([
                '_id' => new \MongoDB\BSON\ObjectId($userId),
                'domains' => [['domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)]]
            ]);
        }
        $this->esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::RESOURCE_ID),
            'domain' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)
        ]);
        $this->esndb->team_calendars->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::TEAM_CALENDAR_ID),
            'domainId' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID),
            'domainName' => 'example.com',
            'name' => 'sales',
            'displayName' => 'Sales Team'
        ]);
    }

    private function privateRoot(AuthTenant $authTenant, string $currentPrincipal) {
        $privateBackend = new \ESN\DAVACL\PrincipalBackend\PrivatePrincipalBackend(
            $this->principalBackend,
            fn() => $currentPrincipal
        );
        $root = new CalendarRoot($privateBackend, $this->caldavBackend, $this->esndb);
        $root->setAuthTenant($authTenant);

        return $root;
    }

    private function ownersOf(array $homes): array {
        return array_map(fn($home) => $home->getOwner(), $homes);
    }

    function testChildrenWithPrincipalPrivacyShouldListOnlyTheCallerHome() {
        $this->insertTenantDirectory();

        $root = $this->privateRoot(
            new AuthTenant(self::USER_ID, self::DOMAIN_ID),
            'principals/users/' . self::USER_ID
        );

        $this->assertEquals(['principals/users/' . self::USER_ID], $this->ownersOf($root->getChildren()));
    }

    function testChildrenWithPrincipalPrivacyShouldListOnlyTheResourceHomeForAResource() {
        $this->insertTenantDirectory();

        $root = $this->privateRoot(
            new AuthTenant(self::RESOURCE_ID, self::DOMAIN_ID, \ESN\Utils\TenantType::Resources),
            'principals/resources/' . self::RESOURCE_ID
        );

        $this->assertEquals(['principals/resources/' . self::RESOURCE_ID], $this->ownersOf($root->getChildren()));
    }

    function testChildrenWithPrincipalPrivacyShouldListNothingForACallerWithoutHome() {
        $this->insertTenantDirectory();

        $root = $this->privateRoot(
            new AuthTenant(self::UNKNOWN_USER_ID, self::DOMAIN_ID),
            'principals/users/' . self::UNKNOWN_USER_ID
        );

        $this->assertEquals([], $root->getChildren());
    }

    function testChildrenWithPrincipalPrivacyShouldKeepOtherHomesReachableByName() {
        $this->insertTenantDirectory();

        $root = $this->privateRoot(
            new AuthTenant(self::USER_ID, self::DOMAIN_ID),
            'principals/users/' . self::USER_ID
        );

        $this->assertEquals('principals/users/' . self::OTHER_USER_ID, $root->getChild(self::OTHER_USER_ID)->getOwner());
        $this->assertEquals('principals/team-calendars/' . self::TEAM_CALENDAR_ID, $root->getChild(self::TEAM_CALENDAR_ID)->getOwner());
    }

    function testChildrenWithPrincipalPrivacyShouldListTheTenantForTheTechnicalUser() {
        $this->insertTenantDirectory();

        $root = $this->privateRoot(
            new AuthTenant(self::USER_ID, self::DOMAIN_ID, \ESN\Utils\TenantType::Technical),
            'principals/technicalUser'
        );

        $this->assertEquals([
            'principals/users/' . self::USER_ID,
            'principals/users/' . self::OTHER_USER_ID,
            'principals/resources/' . self::RESOURCE_ID,
            'principals/team-calendars/' . self::TEAM_CALENDAR_ID,
        ], $this->ownersOf($root->getChildren()));
    }

    function testGetChild() {
        $this->esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId('54313fcc398fef406b0041b6'),
            'domains' => [['domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)]]
        ]);
        $this->esndb->team_calendars->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::TEAM_CALENDAR_ID),
            'domainId' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID),
            'domainName' => 'example.com',
            'name' => 'sales',
            'displayName' => 'Sales Team'
        ]);

        $user = $this->root->getChild('54313fcc398fef406b0041b6');
        $this->assertTrue($user instanceof \ESN\CalDAV\CalendarHome);
        $this->assertEquals($user->getName(), '54313fcc398fef406b0041b6');
        $this->assertEquals($user->getOwner(), 'principals/users/54313fcc398fef406b0041b6');

        $teamCalendar = $this->root->getChild(self::TEAM_CALENDAR_ID);
        $this->assertTrue($teamCalendar instanceof \ESN\CalDAV\CalendarHome);
        $this->assertEquals($teamCalendar->getName(), self::TEAM_CALENDAR_ID);
        $this->assertEquals($teamCalendar->getOwner(), 'principals/team-calendars/' . self::TEAM_CALENDAR_ID);
    }

    function testGetChildShouldShareTheUserDocumentWithThePrincipalBackend() {
        $this->esndb->domains->insertOne(['_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID), 'name' => 'example.com']);
        $this->esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_ID),
            'domains' => [['domain_id' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)]]
        ]);
        $this->principalBackend->setAuthTenant(new AuthTenant(self::USER_ID, self::DOMAIN_ID));

        $queries = \ESN\DAV\MongoFindCounter::count('users', function () {
            $this->root->getChild(self::USER_ID);
            $this->principalBackend->getPrincipalByPath('principals/users/' . self::USER_ID);
            $this->principalBackend->getGroupMembership('principals/users/' . self::USER_ID);
        });

        $this->assertEquals(1, $queries);
    }

    function testGetChildShouldRejectTeamCalendarFromAnotherDomain() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);

        $this->esndb->team_calendars->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_TEAM_CALENDAR_ID),
            'domainId' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID),
            'domainName' => 'other.example.com',
            'name' => 'sales',
            'displayName' => 'Other Sales Team'
        ]);

        $this->root->getChild(self::OTHER_TEAM_CALENDAR_ID);
    }

    function testGetChildShouldRejectUserWithoutDomains() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);

        $this->esndb->users->insertOne([ '_id' => new \MongoDB\BSON\ObjectId(self::USER_ID) ]);

        $this->root->getChild(self::USER_ID);
    }

    function testGetChildShouldRejectUserWithEmptyDomains() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);

        $this->esndb->users->insertOne([ '_id' => new \MongoDB\BSON\ObjectId(self::USER_ID), 'domains' => [] ]);

        $this->root->getChild(self::USER_ID);
    }

    function testGetChildShouldRejectUserFromAnotherDomain() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);

        $this->esndb->users->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::USER_ID),
            'domains' => [['domain_id' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID)]]
        ]);

        $this->root->getChild(self::USER_ID);
    }

    function testGetChildShouldReturnResourceOfSameDomain() {
        $this->esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::RESOURCE_ID),
            'domain' => new \MongoDB\BSON\ObjectId(self::DOMAIN_ID)
        ]);

        $resource = $this->root->getChild(self::RESOURCE_ID);

        $this->assertEquals('principals/resources/' . self::RESOURCE_ID, $resource->getOwner());
    }

    function testGetChildShouldRejectResourceWithoutDomain() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);

        $this->esndb->resources->insertOne([ '_id' => new \MongoDB\BSON\ObjectId(self::RESOURCE_ID) ]);

        $this->root->getChild(self::RESOURCE_ID);
    }

    function testGetChildShouldRejectResourceFromAnotherDomain() {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);

        $this->esndb->resources->insertOne([
            '_id' => new \MongoDB\BSON\ObjectId(self::OTHER_RESOURCE_ID),
            'domain' => new \MongoDB\BSON\ObjectId(self::OTHER_DOMAIN_ID)
        ]);

        $this->root->getChild(self::OTHER_RESOURCE_ID);
    }

    function testGetChildNotFound() {
        $this->expectException(\Sabre\DAV\Exception\NotFound::class);
        $this->root->getChild('54313fcc398fef406b0041b2');
    }

    function testGetChildShouldReportNotFoundForANameThatIsNotAnObjectId() {
        $this->expectException(\Sabre\DAV\Exception\NotFound::class);
        $this->root->getChild('b2bf7171-4b00-3b02-a23f-f6295f346167');
    }
}
