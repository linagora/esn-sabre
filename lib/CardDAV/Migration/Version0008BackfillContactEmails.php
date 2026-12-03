<?php

namespace ESN\CardDAV\Migration;

use ESN\CardDAV\ContactEmails;
use ESN\Utils\Migration\Migration;
use ESN\Utils\Migration\MigrationException;
use MongoDB\Database;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\ParseException;
use Sabre\VObject\Reader;

/**
 * Stores every email of the existing contacts, so that the `email` lookup finds them by any of their emails. Also
 * repairs the emails a replica running the older code left stale by changing a contact during the rollout.
 */
class Version0008BackfillContactEmails implements Migration
{
    public const BATCH_SIZE = 500;

    public function getName(): string
    {
        return '0008_backfill_contact_emails';
    }

    public function up(Database $database, LoggerInterface $logger): void
    {
        $started = microtime(true);
        $cards = $database->selectCollection('cards');
        $context = ['migration' => $this->getName(), 'database' => $database->getDatabaseName()];
        $logger->info('Contact emails backfill starting', $context + ['batch_size' => self::BATCH_SIZE]);
        $cursor = $cards->find([], [
            'projection' => ['_id' => 1, 'carddata' => 1, ContactEmails::FIELD => 1],
            'sort' => ['_id' => 1],
            'batchSize' => self::BATCH_SIZE,
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        ]);
        $operations = [];
        $read = $updated = $skipped = $batch = 0;
        $logBatch = function () use ($logger, $context, $started, &$batch, &$read, &$updated, &$skipped) {
            $logger->info('Contact emails backfill batch completed', $context + [
                'batch' => $batch, 'contacts_read' => $read, 'contacts_updated' => $updated,
                'contacts_skipped' => $skipped,
                'elapsed_seconds' => round(microtime(true) - $started, 3),
            ]);
        };

        foreach ($cursor as $card) {
            $read++;
            try {
                $operation = $this->buildUpdateOperation($card);
            } catch (ParseException | \UnexpectedValueException $error) {
                $skipped++;
                // Parser messages can contain vCard contents; log only a safe reason and the contact ID.
                $logger->warning('Skipping contact with invalid vCard', $context + [
                    'contact_id' => (string)$card['_id'], 'batch' => $batch + 1,
                    'reason' => $error instanceof ParseException ? 'Unable to parse vCard' : $error->getMessage(),
                ]);
                continue;
            }
            if ($operation === null) {
                continue;
            }

            $operations[] = $operation;
            if (count($operations) === self::BATCH_SIZE) {
                $updated += $this->writeBatch($cards, $operations, ++$batch);
                $operations = [];
                $logBatch();
            }
        }

        if ($operations) {
            $updated += $this->writeBatch($cards, $operations, ++$batch);
            $logBatch();
        }
        $logger->info('Contact emails backfill completed', $context + [
            'batches' => $batch, 'contacts_read' => $read, 'contacts_updated' => $updated,
            'contacts_skipped' => $skipped,
            'elapsed_seconds' => round(microtime(true) - $started, 3),
        ]);
    }

    /**
     * @return array|null the update, null when the stored emails already match the vCard
     */
    private function buildUpdateOperation(array $card): ?array
    {
        if (!isset($card['carddata']) || !is_string($card['carddata'])) {
            throw new \UnexpectedValueException('Missing or non-string carddata');
        }
        $vcard = Reader::read($card['carddata']);
        if (!$vcard instanceof VCard) {
            throw new \UnexpectedValueException('Expected a vCard');
        }
        $emails = ContactEmails::of($vcard);
        if (($card[ContactEmails::FIELD] ?? null) === $emails) {
            return null;
        }
        // DAV remains writable: a card changed since it was read already has its emails, from the write.
        $filter = ['_id' => $card['_id'], 'carddata' => $card['carddata']];
        // A direct update preserves payload, ETag, modification time and CardDAV sync state.
        return ['updateOne' => [$filter, ['$set' => [ContactEmails::FIELD => $emails]]]];
    }

    private function writeBatch(\MongoDB\Collection $cards, array $operations, int $batch): int
    {
        try {
            return $cards->bulkWrite($operations)->getModifiedCount();
        } catch (\Throwable $error) {
            $message = 'Unable to write contact emails batch ' . $batch;
            if ($error instanceof \MongoDB\Driver\Exception\BulkWriteException) {
                $writeErrors = $error->getWriteResult()->getWriteErrors();
                if ($writeErrors) {
                    $operation = $operations[$writeErrors[0]->getIndex()];
                    $message .= ', contact ' . (string)$operation['updateOne'][0]['_id'];
                }
            }
            throw new MigrationException($message, 0, $error);
        }
    }
}
