<?php

namespace ESN\CardDAV\Backend;

use \Sabre\DAV\Sharing\Plugin as SPlugin;
use ESN\CardDAV\ContactCursor;
use ESN\CardDAV\ContactSort;
use ESN\CardDAV\ContactsPage;
use ESN\DAV\ChangeLog\ChangeLog;
use ESN\DAV\ChangeLog\ChangeLogPruner;
use ESN\DAV\SortOrder;
use PHPUnit\Framework\Attributes\DataProvider;

require_once 'AbstractDatabaseTestBase.php';
require_once ESN_TEST_BASE . '/DAV/MongoFindCounter.php';

/**
 * @medium
 */
#[\AllowDynamicProperties]
class MongoTest extends AbstractDatabaseTestBase {

    function setUp(): void {
        parent::setUp();

        $book = [
            'principaluri' => 'principals/users/user1',
            'displayname' => 'book1',
            'uri' => 'book1',
            'description' => 'addressbook 1',
            'privilege' => ['dav:read', 'dav:write'],
            'synctoken' => 1
        ];
        $this->book = $book;

        $book1 = [
            'principaluri' => 'principals/users/user2',
            'displayname' => null,
            'uri' => 'book2',
            'description' => null,
            'type' => 'social',
            'synctoken' => 1
        ];

        $insertResultBook =  $this->db->addressbooks->insertOne($book);
        $insertResultBook1 = $this->db->addressbooks->insertOne($book1);

        $this->bookId = (string) $insertResultBook->getInsertedId();
        $this->missingPropertiesBookId = (string) $insertResultBook1->getInsertedId();

        $card = [
            'addressbookid' => new \MongoDB\BSON\ObjectId($this->bookId),
            'carddata' => 'card1',
            'uri' => 'card1',
            'lastmodified' => 0,
            'etag' => '"' . md5('card1') . '"',
            'size' => 5
        ];
        $insertResultCard = $this->db->cards->insertOne($card);
        $this->cardId = (string) $insertResultCard->getInsertedId();

        $card = [
            'addressbookid' => new \MongoDB\BSON\ObjectId($this->bookId),
            'carddata' => 'card2',
            'uri' => 'card2',
            'lastmodified' => 0,
            'etag' => '"' . md5('card2') . '"',
            'size' => 5
        ];
        $insertResultCard2 = $this->db->cards->insertOne($card);

        $this->cardId2 = (string) $insertResultCard2->getInsertedId();
    }

    protected function generateId() {
        return (string) new \MongoDB\BSON\ObjectId();
    }

    protected function getBackend() {
        $mcsabre = new \MongoDB\Client(ESN_MONGO_SABREURI);
        $this->db = $mcsabre->{ESN_MONGO_SABREDB};
        $this->db->drop();
        return new Mongo($this->db);
    }

    function testChangesAreDatedForTheirPruning() {
        $this->backend->createCard($this->bookId, 'new.vcf', $this->dummyCard);

        $change = $this->db->addressbookchanges->findOne(['uri' => 'new.vcf']);

        $this->assertInstanceOf(\MongoDB\BSON\UTCDateTime::class, $change['date']);
        $this->assertEqualsWithDelta(time(), $change['date']->toDateTime()->getTimestamp(), 60);
    }

    function testChangesAreIndexedByDateWithoutExpiry() {
        $this->backend->ensureIndexes();

        $dateIndexes = array_values(array_filter(
            iterator_to_array($this->db->addressbookchanges->listIndexes()),
            fn ($index) => $index->getKey() === ['date' => 1]
        ));
        $this->assertCount(1, $dateIndexes);
        $this->assertFalse($dateIndexes[0]->isTtl());
    }

    function testSyncTokenBelowThePrunedSyncTokenIsInvalid() {
        $this->writeCards(['c1.vcf', 'c2.vcf', 'c3.vcf']);

        $this->db->addressbooks->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($this->bookId)],
            ['$set' => [ChangeLog::PRUNED_SYNC_TOKEN => 3]]
        );

        $this->assertNull($this->backend->getChangesForAddressBook($this->bookId, 1, 1));
        $this->assertNull($this->backend->getChangesForAddressBook($this->bookId, 2, 1));
        $this->assertEquals(
            ['syncToken' => 4, 'added' => ['c3.vcf'], 'modified' => [], 'deleted' => []],
            $this->backend->getChangesForAddressBook($this->bookId, 3, 1)
        );
    }

    function testPruningInvalidatesTheSyncTokensOfThePrunedChangesOnly() {
        $this->writeCards(['c1.vcf', 'c2.vcf', 'c3.vcf']);
        $this->db->addressbookchanges->updateMany(
            ['uri' => ['$in' => ['c1.vcf', 'c2.vcf']]],
            ['$set' => ['date' => new \MongoDB\BSON\UTCDateTime((time() - 100 * 86400) * 1000)]]
        );

        (new ChangeLogPruner($this->db, new \Psr\Log\NullLogger()))->prune(ChangeLog::addressBooks(), 90);

        $this->assertNull($this->backend->getChangesForAddressBook($this->bookId, 2, 1));
        $this->assertEquals(
            ['syncToken' => 4, 'added' => ['c3.vcf'], 'modified' => [], 'deleted' => []],
            $this->backend->getChangesForAddressBook($this->bookId, 3, 1)
        );
    }

    function testLimitedSyncPagesConvergeOnEveryChange() {
        $this->writeCards(['c1.vcf', 'c2.vcf', 'c3.vcf']);
        $this->backend->deleteCard($this->bookId, 'c1.vcf');
        $this->backend->createCard($this->bookId, 'c4.vcf', $this->dummyCard);

        $first = $this->backend->getChangesForAddressBook($this->bookId, 1, 1, 2);
        $this->assertEquals(
            ['syncToken' => 3, 'result_truncated' => true, 'added' => ['c1.vcf', 'c2.vcf'], 'modified' => [], 'deleted' => []],
            $first
        );

        $second = $this->backend->getChangesForAddressBook($this->bookId, $first['syncToken'], 1, 2);
        $this->assertEquals(
            ['syncToken' => 5, 'result_truncated' => true, 'added' => ['c3.vcf'], 'modified' => [], 'deleted' => ['c1.vcf']],
            $second
        );

        $this->assertEquals(
            ['syncToken' => 6, 'added' => ['c4.vcf'], 'modified' => [], 'deleted' => []],
            $this->backend->getChangesForAddressBook($this->bookId, $second['syncToken'], 1, 2)
        );
    }

    function testDeleteAddressBookDeletesItsChanges() {
        $this->writeCards(['c1.vcf']);

        $this->backend->deleteAddressBook($this->bookId);

        $this->assertSame(0, $this->db->addressbookchanges->countDocuments(['addressbookid' => new \MongoDB\BSON\ObjectId($this->bookId)]));
    }

    private function writeCards(array $uris) {
        array_map(fn ($uri) => $this->backend->createCard($this->bookId, $uri, $this->dummyCard), $uris);
    }

    function testGetMultipleCardsQueriesByBatches() {
        $backend = $this->getBackend();
        // Just over one batch
        $count = Mongo::MULTIGET_BATCH_SIZE + 10;
        $uris = [];
        for ($i = 0; $i < $count; $i++) {
            $uris[] = 'card' . $i . '.vcf';
            $backend->createCard($this->bookId, 'card' . $i . '.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Card " . $i . "\r\nEND:VCARD\r\n");
        }
        $uris[] = 'missing.vcf';

        $queries = \ESN\DAV\MongoFindCounter::count('cards', function () use ($backend, $uris, &$cards) {
            $cards = $backend->getMultipleCards($this->bookId, $uris);
        });

        $this->assertEquals(2, $queries);
        $this->assertEqualsCanonicalizing(array_slice($uris, 0, $count), array_column($cards, 'uri'));
    }

    function testUnpublishingDeletesSubscriptionsWhateverTheSlashesOfTheirSource() {
        $bookInfo = ['id' => $this->bookId, 'principaluri' => 'principals/users/user1', 'uri' => 'book1'];
        $this->backend->setPublishStatus($bookInfo, '{DAV:}read');
        $sources = ['addressbooks/user1/book1', '/addressbooks/user1/book1', 'addressbooks/user1/book1/', '/addressbooks/user1/book1/'];
        foreach ($sources as $index => $source) {
            $this->backend->createSubscription('principals/users/user2', 'sub' . $index, [
                '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href($source, false)
            ]);
        }
        $this->backend->createSubscription('principals/users/user2', 'other', [
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href('addressbooks/user1/book10', false)
        ]);
        $this->assertCount(4, $this->backend->getSubscriptionsBySource('addressbooks/user1/book1'));

        $this->backend->setPublishStatus($bookInfo, false);

        $remaining = $this->backend->getSubscriptionsForUser('principals/users/user2');
        $this->assertEquals(['other'], array_column($remaining, 'uri'));
    }

    function testResubscriptionWithAnExtraPathSegmentDoesNotRestoreHiddenDelegation() {
        $principal = 'principals/users/user2';
        $this->backend->updateInvites($this->bookId, [new \Sabre\DAV\Xml\Element\Sharee([
            'href' => 'mailto:user2@example.org',
            'principal' => $principal,
            'access' => SPlugin::ACCESS_READWRITE,
            'inviteStatus' => SPlugin::INVITE_ACCEPTED
        ])]);
        $shared = $this->backend->getSharedAddressBooksForUser($principal)[0];
        $this->backend->deleteSharedAddressBook($shared['id']);

        $this->backend->createSubscription($principal, 'resubscribed', [
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href('addressbooks/user1/book1/extra'),
            '{DAV:}acl' => ['dav:read']
        ]);

        $this->assertCount(0, $this->backend->getSharedAddressBooksForUser($principal));
        $subscriptions = $this->backend->getSubscriptionsForUser($principal);
        $this->assertCount(1, $subscriptions);
        $this->assertEquals('public', $subscriptions[0]['{http://open-paas.org/contacts}subscription-type']);
    }

    function testResubscriptionDoesNotRestoreRevokedDelegation() {
        $principal = 'principals/users/user2';
        $sharee = new \Sabre\DAV\Xml\Element\Sharee([
            'href' => 'mailto:user2@example.org',
            'principal' => $principal,
            'access' => SPlugin::ACCESS_READWRITE,
            'inviteStatus' => SPlugin::INVITE_ACCEPTED
        ]);
        $this->backend->updateInvites($this->bookId, [$sharee]);
        $shared = $this->backend->getSharedAddressBooksForUser($principal)[0];
        $this->backend->deleteSharedAddressBook($shared['id']);
        $sharee->access = SPlugin::ACCESS_NOACCESS;
        $this->backend->updateInvites($this->bookId, [$sharee]);

        $this->backend->createSubscription($principal, 'resubscribed', [
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href('addressbooks/user1/book1'),
            '{DAV:}acl' => ['dav:read']
        ]);

        $this->assertCount(0, $this->backend->getSharedAddressBooksForUser($principal));
        $this->assertCount(0, $this->backend->getInvites($this->bookId));
        $subscriptions = $this->backend->getSubscriptionsForUser($principal);
        $this->assertCount(1, $subscriptions);
        $this->assertEquals('public', $subscriptions[0]['{http://open-paas.org/contacts}subscription-type']);
        $this->assertEquals(['dav:read'], $subscriptions[0]['{DAV:}acl']);
    }

    #[DataProvider('delegationRemovalStates')]
    function testRemovingDelegationOnlyNotifiesVisibleBooks($hidden, $deleteSource) {
        $principal = 'principals/users/user2';
        $sharee = new \Sabre\DAV\Xml\Element\Sharee([
            'href' => 'mailto:user2@example.org',
            'principal' => $principal,
            'access' => SPlugin::ACCESS_READ,
            'inviteStatus' => SPlugin::INVITE_ACCEPTED
        ]);
        $this->backend->updateInvites($this->bookId, [$sharee]);
        $shared = $this->backend->getSharedAddressBooksForUser($principal)[0];
        if ($hidden) {
            $this->backend->deleteSharedAddressBook($shared['id']);
        }
        $events = [];
        $this->backend->getEventEmitter()->on('sabre:addressBookSubscriptionDeleted', function ($event) use (&$events) {
            $events[] = $event;
        });

        if ($deleteSource) {
            $listener = new \ESN\CardDAV\Sharing\ListenerPlugin($this->backend);
            $listener->initialize(new \Sabre\DAV\Server());
            $this->backend->deleteAddressBook($this->bookId);
        } else {
            $sharee->access = SPlugin::ACCESS_NOACCESS;
            $this->backend->updateInvites($this->bookId, [$sharee]);
        }

        $this->assertCount(0, $this->backend->getInvites($this->bookId));
        $this->assertCount(0, $this->backend->getSharedAddressBooksForUser($principal));
        $this->assertCount($hidden ? 0 : 1, $events);
        if (!$hidden) {
            $this->assertEquals('addressbooks/user2/' . $shared['uri'], $events[0]['path']);
        }
    }

    static function delegationRemovalStates() {
        return [[false, false], [true, false], [false, true], [true, true]];
    }

    #[DataProvider('delegationNotificationChanges')]
    function testDelegationNotifications($access, $hidden) {
        $sharee = new \Sabre\DAV\Xml\Element\Sharee([
            'href' => 'mailto:user2@example.org',
            'principal' => 'principals/users/user2',
            'access' => SPlugin::ACCESS_READ,
            'inviteStatus' => SPlugin::INVITE_ACCEPTED
        ]);
        $this->backend->updateInvites($this->bookId, [$sharee]);
        $shared = $this->backend->getSharedAddressBooksForUser($sharee->principal)[0];
        if ($hidden) {
            $this->backend->deleteSharedAddressBook($shared['id']);
        }

        $events = [];
        foreach (['sabre:addressBookUpdated', 'sabre:addressBookSubscriptionUpdated', 'sabre:addressBookSubscriptionDeleted'] as $name) {
            $this->backend->getEventEmitter()->on($name, function ($event) use (&$events, $name) {
                $events[$name][] = $event;
            });
        }

        $sharee->access = $access;
        $this->backend->updateInvites($this->bookId, [$sharee]);

        $this->assertEquals([['path' => 'addressbooks/user1/book1']], $events['sabre:addressBookUpdated']);
        $copyEvent = $access === SPlugin::ACCESS_NOACCESS
            ? 'sabre:addressBookSubscriptionDeleted'
            : 'sabre:addressBookSubscriptionUpdated';
        $this->assertCount($hidden ? 1 : 2, $events);
        $this->assertCount($hidden ? 0 : 1, $events[$copyEvent] ?? []);
        if (!$hidden) {
            $this->assertEquals('addressbooks/user2/' . $shared['uri'], $events[$copyEvent][0]['path']);
        }
        $invites = $this->backend->getInvites($this->bookId);
        if ($access === SPlugin::ACCESS_NOACCESS) {
            $this->assertCount(0, $invites);
        } else {
            $this->assertEquals($access, $invites[0]->access);
        }
    }

    static function delegationNotificationChanges() {
        return [
            'same rights' => [SPlugin::ACCESS_READ, false],
            'changed rights' => [SPlugin::ACCESS_READWRITE, false],
            'revoke' => [SPlugin::ACCESS_NOACCESS, false],
            'hidden update' => [SPlugin::ACCESS_READWRITE, true],
            'hidden revoke' => [SPlugin::ACCESS_NOACCESS, true]
        ];
    }

    function testAUserHasOneShareOfAnAddressBookHoweverManyTimesItIsShared() {
        $sharee = fn(string $href, int $access) => new \Sabre\DAV\Xml\Element\Sharee([
            'href' => $href, 'principal' => 'principals/users/user2', 'access' => $access
        ]);
        $invites = fn() => array_map(fn($invite) => [$invite->href, $invite->access], $this->backend->getInvites($this->bookId));

        $this->backend->updateInvites($this->bookId, [
            $sharee('mailto:user2@example.org', SPlugin::ACCESS_READ), $sharee('mailto:user2@example.org', SPlugin::ACCESS_READ),
            $sharee('mailto:alias2@example.org', SPlugin::ACCESS_READ)
        ]);
        $this->assertSame([['mailto:alias2@example.org', SPlugin::ACCESS_READ]], $invites());

        $this->backend->updateInvites($this->bookId, [$sharee('mailto:user2@example.org', SPlugin::ACCESS_READWRITE)]);
        $this->assertSame([['mailto:alias2@example.org', SPlugin::ACCESS_READWRITE]], $invites());

        $this->backend->updateInvites($this->bookId, [
            $sharee('mailto:user2@example.org', SPlugin::ACCESS_READ), $sharee('mailto:alias2@example.org', SPlugin::ACCESS_NOACCESS)
        ]);
        $this->assertSame([['mailto:user2@example.org', SPlugin::ACCESS_READ]], $invites());

        // A sharee that is ignored does not hide the removal
        $this->backend->updateInvites($this->bookId, [
            $sharee('mailto:alias2@example.org', SPlugin::ACCESS_NOACCESS), $sharee('mailto:other2@example.org', SPlugin::ACCESS_SHAREDOWNER)
        ]);
        $this->assertSame([], $invites());
    }

    function testTheSharesAUserAlreadyHasSeveralTimesAreAllUpdatedAndRemoved() {
        $sharee = fn(string $href, int $access) => new \Sabre\DAV\Xml\Element\Sharee([
            'href' => $href, 'principal' => 'principals/users/user2', 'access' => $access
        ]);
        $accesses = fn() => array_map(fn($invite) => $invite->access, $this->backend->getInvites($this->bookId));
        $this->backend->updateInvites($this->bookId, [$sharee('mailto:user2@example.org', SPlugin::ACCESS_READWRITE)]);
        $shares = $this->db->selectCollection('sharedaddressbooks');
        $share = (array) $shares->findOne(['share_href' => 'mailto:user2@example.org'], ['projection' => ['_id' => 0]]);
        $shares->insertOne(['uri' => 'copy', 'share_href' => 'mailto:alias2@example.org'] + $share);
        $this->assertSame([SPlugin::ACCESS_READWRITE, SPlugin::ACCESS_READWRITE], $accesses());

        $this->backend->updateInvites($this->bookId, [$sharee('mailto:alias2@example.org', SPlugin::ACCESS_READ)]);
        $this->assertSame([SPlugin::ACCESS_READ, SPlugin::ACCESS_READ], $accesses());

        $this->backend->updateInvites($this->bookId, [$sharee('mailto:other2@example.org', SPlugin::ACCESS_NOACCESS)]);
        $this->assertSame([], $accesses());
    }

    function testCreatingMultipleDelegationsNotifiesSourceOnce() {
        $sourceEvents = [];
        $copyEvents = [];
        $this->backend->getEventEmitter()->on('sabre:addressBookUpdated', function ($event) use (&$sourceEvents) {
            $sourceEvents[] = $event;
        });
        $this->backend->getEventEmitter()->on('sabre:addressBookSubscriptionCreated', function ($event) use (&$copyEvents) {
            $copyEvents[] = $event;
        });
        $sharees = [];
        foreach (['user2', 'user3'] as $user) {
            $sharees[] = new \Sabre\DAV\Xml\Element\Sharee([
                'href' => 'mailto:' . $user . '@example.org',
                'principal' => 'principals/users/' . $user,
                'access' => SPlugin::ACCESS_READ
            ]);
        }

        $this->backend->updateInvites($this->bookId, $sharees);

        $this->assertEquals([['path' => 'addressbooks/user1/book1']], $sourceEvents);
        $this->assertCount(2, $copyEvents);
        foreach ($sharees as $index => $sharee) {
            $copy = $this->backend->getSharedAddressBooksForUser($sharee->principal)[0];
            $this->assertEquals('addressbooks/user' . ($index + 2) . '/' . $copy['uri'], $copyEvents[$index]['path']);
        }
    }

    function testIgnoredDelegationsDoNotNotifySource() {
        $events = [];
        $this->backend->getEventEmitter()->on('sabre:addressBookUpdated', function ($event) use (&$events) {
            $events[] = $event;
        });
        $this->backend->updateInvites($this->bookId, []);
        foreach ([
            [SPlugin::ACCESS_NOACCESS, 'principals/users/missing'],
            [SPlugin::ACCESS_READ, null],
            [SPlugin::ACCESS_READ, 'principals/users/user1'],
            [SPlugin::ACCESS_SHAREDOWNER, 'principals/users/user2']
        ] as [$access, $principal]) {
            $this->backend->updateInvites($this->bookId, [new \Sabre\DAV\Xml\Element\Sharee([
                'href' => 'mailto:missing@example.org',
                'principal' => $principal,
                'access' => $access
            ])]);
        }
        $this->assertSame([], $events);
    }

    function testConstruct() {
        $backend = $this->getBackend();
        $this->assertTrue($backend instanceof Mongo);
    }

    function testAddressBookExists() {
        $book = [
            'principaluri' => 'principals/users/user2',
            'displayname' => null,
            'uri' => 'thisoneexists',
            'description' => null,
            'synctoken' => 1
        ];

        $this->db->addressbooks->insertOne($book);

        $this->assertTrue($this->backend->addressBookExists('principals/users/user2', 'thisoneexists'));
        $this->assertFalse($this->backend->addressBookExists('principals/users/user2', 'thisonedoesnotexistsatall'));
    }

    function testGetCards() {
        $result = $this->backend->getCards($this->bookId);

        $expected = array(
            array(
                'id' => $this->cardId,
                'uri' => 'card1',
                'lastmodified' => 0,
                'etag' => '"' . md5('card1') . '"',
                'size' => 5
            ),
            array(
                'id' => $this->cardId2,
                'uri' => 'card2',
                'lastmodified' => 0,
                'etag' => '"' . md5('card2') . '"',
                'size' => 5
            )
        );

        $this->assertEquals($expected, $result);
    }

    function testGetCardsSortLimitOffset() {
        $result = $this->backend->getCards($this->bookId, 1, 1, 'fn');

        $expected = array(
            array(
                'id' => $this->cardId2,
                'uri' => 'card2',
                'lastmodified' => 0,
                'etag' => '"' . md5('card2') . '"',
                'size' => 5
            )
        );

        $this->assertEquals($expected, $result);
    }

    function testGetCardsFilters() {
        $backend = $this->getBackend();
        $cardUpToDate = [
            'addressbookid' => new \MongoDB\BSON\ObjectId($this->bookId),
            'carddata' => 'cardUpToDate',
            'uri' => 'cardUpToDate',
            'lastmodified' => 100,
            'etag' => '"' . md5('cardUpToDate') . '"',
            'size' => 5
        ];
        $this->db->cards->insertOne($cardUpToDate);

        $cardOutdated1 = [
            'addressbookid' => new \MongoDB\BSON\ObjectId($this->bookId),
            'carddata' => 'cardOutdated1',
            'uri' => 'cardOutdated1',
            'lastmodified' => 99,
            'etag' => '"' . md5('cardOutdated1') . '"',
            'size' => 5
        ];
        $insertResultCard1 = $this->db->cards->insertOne($cardOutdated1);

        $cardOutdated2 = [
            'addressbookid' => new \MongoDB\BSON\ObjectId($this->bookId),
            'carddata' => 'cardOutdated2',
            'uri' => 'cardOutdated2',
            'lastmodified' => 99,
            'etag' => '"' . md5('cardOutdated2') . '"',
            'size' => 5
        ];
        $insertResultCard2 = $this->db->cards->insertOne($cardOutdated2);
        $filters = [
            'modifiedBefore' => 100
        ];
        $result = $backend->getCards($this->bookId, 0, 0, null, $filters);

        $expected = array(
            array(
                'id' => (string) $insertResultCard1->getInsertedId(),
                'uri' => 'cardOutdated1',
                'lastmodified' => 99,
                'etag' => '"' . md5('cardOutdated1') . '"',
                'size' => 5
            ),
            array(
                'id' => (string) $insertResultCard2->getInsertedId(),
                'uri' => 'cardOutdated2',
                'lastmodified' => 99,
                'etag' => '"' . md5('cardOutdated2') . '"',
                'size' => 5
            )
        );

        $this->assertEquals($expected, $result);
    }

    function testGetSharedAddressBooksBySource() {
        $backend = $this->getBackend();

        $addressBookId = $backend->createAddressBook('principals/users/user1', 'addressbook1', []);
        $backend->updateInvites($addressBookId, [
            new \Sabre\DAV\Xml\Element\Sharee([
                'principal' => 'principals/users/user2',
                'href' => 'mailto:user1@op.co',
                'access' => SPlugin::ACCESS_READ,
                'inviteStatus' => SPlugin::INVITE_ACCEPTED,
                'properties' => []
            ])
        ]);
        $sharedAddressBooks = $backend->getSharedAddressBooksBySource($addressBookId);

        $this->assertEquals(1, count($sharedAddressBooks));
        $this->assertEquals('principals/users/user2', $sharedAddressBooks[0]['principaluri']);
    }

    #[DataProvider('sortsAndOrders')]
    function testKeysetWalkListsCardsWithoutSortFieldExactlyOnce(string $sort, string $order) {
        $this->db->cards->deleteMany([]);
        $this->insertSortCard('empty', $sort, '');
        $this->insertSortCard('legacy1', $sort, null);
        $this->insertSortCard('legacy2', $sort, null);
        $this->insertSortCard('named', $sort, 'ss');

        $uris = $this->walkContactPages($sort, $order);

        $expected = ['legacy1', 'legacy2', 'empty', 'named'];
        $this->assertSame($order === SortOrder::ASC ? $expected : array_reverse($expected), $uris);
    }

    static function sortsAndOrders() {
        return [
            'fn ascending' => [ContactSort::FN, SortOrder::ASC],
            'fn descending' => [ContactSort::FN, SortOrder::DESC],
            'email ascending' => [ContactSort::EMAIL, SortOrder::ASC],
            'email descending' => [ContactSort::EMAIL, SortOrder::DESC]
        ];
    }

    /**
     * @param string|null $value sort value, null for a card stored without it (before the backfill or skipped by it)
     */
    private function insertSortCard(string $uri, string $sort, ?string $value): void {
        $card = [
            'addressbookid' => new \MongoDB\BSON\ObjectId($this->bookId),
            'carddata' => $uri,
            'uri' => $uri,
            'lastmodified' => 0,
            'etag' => '"' . md5($uri) . '"',
            'size' => 5
        ];
        if ($value !== null) {
            $card[ContactSort::FIELDS[$sort]] = $value;
        }
        $this->db->cards->insertOne($card);
    }

    private function walkContactPages(string $sort, string $order): array {
        $uris = [];
        $after = null;
        for ($page = 0; $page < 20; $page++) {
            $result = ContactsPage::read($this->backend,[$this->bookId => 'addressbooks/user1/book1'], 1, $after, $order, $sort);
            $uris = array_merge($uris, array_map(fn($item) => basename($item['path']), $result['items']));
            if ($result['next'] === null) {
                return $uris;
            }
            $after = ContactCursor::decode($result['next'], $order, $sort);
        }
        $this->fail('The listing does not end');
    }

    function testCardsOfAddressBooksByEmailAreReadFromTheEmailsIndex() {
        $this->backend->ensureIndexes();
        $otherBookId = $this->generateId();
        $vcard = fn($email) => "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:x\r\nEMAIL:first@example.org\r\nEMAIL:" . $email . "\r\nEND:VCARD\r\n";
        $this->backend->createCard($this->bookId, 'alice1.vcf', $vcard('Alice@Example.org'));
        $this->backend->createCard($otherBookId, 'alice2.vcf', $vcard('mailto:alice@example.org'));
        $this->backend->createCard($this->bookId, 'bob.vcf', $vcard('bob@example.org'));
        // Enough other contacts that reading the whole address book is not as cheap as the emails index
        for ($i = 0; $i < 50; $i++) {
            $this->backend->createCard($this->bookId, 'other' . $i . '.vcf', $vcard('other' . $i . '@example.org'));
        }

        $command = null;
        \ESN\DAV\MongoFindCounter::count('cards', function () use ($otherBookId, &$cards) {
            $cards = $this->backend->getCardsOfAddressBooksByEmail([$this->bookId, $otherBookId], 'ALICE@example.org');
        }, function ($find) use (&$command) {
            $command = $find;
            return true;
        });

        $this->assertEqualsCanonicalizing(['alice1.vcf', 'alice2.vcf'], array_map(fn($card) => $card['uri'], $cards));
        $explain = $this->db->command(['explain' => ['find' => 'cards', 'filter' => $command->filter, 'collation' => $command->collation],
            'verbosity' => 'queryPlanner'], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray()[0];
        $this->assertContains('addressbookid_1_emails_1_en_strength1', $this->indexNames($explain['queryPlanner']['winningPlan']));
    }

    function testEveryEmailOfACardIsStoredTrimmedWithoutMailto() {
        $vcard = fn($emails) => "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:x\r\n" . $emails . "END:VCARD\r\n";
        $this->backend->createCard($this->bookId, 'paul.vcf', $vcard(
            "EMAIL:paul@home.test\r\nEMAIL;TYPE=PREF: MAILTO:Paul@Work.test \r\nEMAIL:mailto:\r\nEMAIL:paul@home.test\r\nEMAIL:not-mailto:x@y.test\r\n"
        ));

        $card = $this->db->cards->findOne(['uri' => 'paul.vcf']);
        $this->assertSame(['paul@home.test', 'Paul@Work.test', 'not-mailto:x@y.test'], iterator_to_array($card['emails'] ?? [], false));
        // The preferred email used for sorting stays as written
        $this->assertSame('MAILTO:Paul@Work.test', $card['email_sort']);

        $this->backend->updateCard($this->bookId, 'paul.vcf', $vcard("EMAIL:paul@new.test\r\n"));
        $this->assertSame(['paul@new.test'], iterator_to_array($this->db->cards->findOne(['uri' => 'paul.vcf'])['emails'] ?? [], false));

        $this->backend->updateCard($this->bookId, 'paul.vcf', $vcard(''));
        $this->assertSame([], iterator_to_array($this->db->cards->findOne(['uri' => 'paul.vcf'])['emails'] ?? [], false));
    }

    private function indexNames(array $plan): array {
        $names = isset($plan['indexName']) ? [$plan['indexName']] : [];
        foreach ($plan as $value) {
            if (is_array($value)) {
                $names = array_merge($names, $this->indexNames($value));
            }
        }

        return $names;
    }
}
