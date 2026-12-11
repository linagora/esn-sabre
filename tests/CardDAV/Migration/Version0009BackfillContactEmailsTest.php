<?php

namespace ESN\CardDAV\Migration;

use ESN\CardDAV\Backend\Mongo;
use ESN\Utils\Migration\MigrationRunner;
use MongoDB\BSON\ObjectId;
use MongoDB\Client;
use MongoDB\Database;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class Version0009BackfillContactEmailsTest extends TestCase
{
    private Database $database;
    private TestHandler $logs;
    private Logger $logger;

    protected function setUp(): void
    {
        $this->database = (new Client(ESN_MONGO_SABREURI))->selectDatabase(ESN_MONGO_SABREDB . '_emails_backfill');
        $this->database->drop();
        $this->logs = new TestHandler();
        $this->logger = new Logger('MigrationTest', [$this->logs]);
    }

    protected function tearDown(): void
    {
        $this->database->drop();
    }

    private function vCard(string $emails = ''): string
    {
        return "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Paul\r\n$emails\r\nEND:VCARD\r\n";
    }

    public function testBackfillMatchesCardWritesAndPreservesPayloadETagAndSyncState(): void
    {
        $bookId = new ObjectId();
        $this->database->addressbooks->insertOne(['_id' => $bookId, 'synctoken' => 42]);
        $backend = new Mongo($this->database);
        $backend->createCard((string)$bookId, 'paul.vcf', $this->vCard("EMAIL:paul@home.test\r\nEMAIL:mailto:paul@work.test"));
        $written = $this->database->cards->findOne(['uri' => 'paul.vcf']);
        $this->database->cards->updateOne(['_id' => $written['_id']], ['$unset' => ['emails' => '']]);
        $book = $this->database->addressbooks->findOne(['_id' => $bookId]);
        $changes = $this->database->addressbookchanges->find()->toArray();
        $this->assertSame([], $backend->getCardsOfAddressBooksByEmail([(string)$bookId], 'paul@work.test'));

        (new MigrationRunner($this->database, $this->logger))->run();

        // The same document as a card write makes: payload, ETag and modification date included
        $this->assertEquals($written, $this->database->cards->findOne(['_id' => $written['_id']]));
        $this->assertEquals($book, $this->database->addressbooks->findOne(['_id' => $bookId]));
        $this->assertEquals($changes, $this->database->addressbookchanges->find()->toArray());
        $this->assertSame(10, $this->database->db_version->findOne(['_id' => 'schema'])['version']);
        foreach (['paul@home.test', 'PAUL@WORK.TEST'] as $email) {
            $this->assertSame(['paul.vcf'], array_map(fn($card) => $card['uri'], $backend->getCardsOfAddressBooksByEmail([(string)$bookId], $email)));
        }
    }

    public function testBackfillRunsInBatchesSkipsInvalidCardsAndRepairsStaleValues(): void
    {
        $cards = [];
        for ($id = 1; $id <= Version0009BackfillContactEmails::BATCH_SIZE; $id++) {
            $cards[] = ['_id' => $id, 'carddata' => $this->vCard('EMAIL:paul' . $id . '@work.test')];
        }
        $cards[] = ['_id' => 501, 'carddata' => 'PRIVATE INVALID VCARD'];
        $cards[] = ['_id' => 502, 'carddata' => $this->vCard()];
        // Written by a new replica, then changed by an older one during the rollout
        $cards[] = ['_id' => 503, 'carddata' => $this->vCard('EMAIL:paul@work.test'), 'emails' => ['stale@work.test']];
        $cards[] = ['_id' => 504, 'carddata' => $this->vCard('EMAIL:paul@work.test'), 'emails' => ['paul@work.test']];
        $this->database->cards->insertMany($cards);

        (new Version0009BackfillContactEmails())->up($this->database, $this->logger);

        $this->assertSame(['paul7@work.test'], iterator_to_array($this->database->cards->findOne(['_id' => 7])['emails'], false));
        $this->assertSame([], iterator_to_array($this->database->cards->findOne(['_id' => 502])['emails'], false));
        $this->assertSame(['paul@work.test'], iterator_to_array($this->database->cards->findOne(['_id' => 503])['emails'], false));
        $this->assertSame(['_id' => 501, 'carddata' => 'PRIVATE INVALID VCARD'], (array)$this->database->cards->findOne(['_id' => 501]));
        $batchLogs = array_values(array_filter($this->logs->getRecords(), fn ($record) => $record['message'] === 'Contact emails backfill batch completed'));
        $this->assertCount(2, $batchLogs);
        $this->assertSame(502, $batchLogs[1]['context']['contacts_updated']);
        $this->assertSame(1, $batchLogs[1]['context']['contacts_skipped']);
        $this->assertStringNotContainsString('PRIVATE INVALID VCARD', json_encode($this->logs->getRecords()));
    }

    public function testCardChangedSinceItWasReadIsNotOverwritten(): void
    {
        $bookId = new ObjectId();
        $this->database->addressbooks->insertOne(['_id' => $bookId, 'synctoken' => 42]);
        $this->database->cards->insertMany([
            ['_id' => 1, 'addressbookid' => $bookId, 'uri' => 'paul.vcf', 'carddata' => $this->vCard('EMAIL:old@work.test')],
            ['_id' => 2, 'carddata' => 'invalid'],
        ]);
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        // The warning occurs after card 1 is read, but before its batch is written.
        $logger->expects($this->once())->method('warning')->willReturnCallback(function () use ($bookId) {
            (new Mongo($this->database))->updateCard((string)$bookId, 'paul.vcf', $this->vCard('EMAIL:new@work.test'));
        });

        (new Version0009BackfillContactEmails())->up($this->database, $logger);

        $this->assertSame(['new@work.test'], iterator_to_array($this->database->cards->findOne(['_id' => 1])['emails'], false));
    }
}
