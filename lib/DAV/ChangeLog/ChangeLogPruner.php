<?php

namespace ESN\DAV\ChangeLog;

use MongoDB\BSON\UTCDateTime;
use MongoDB\Database;
use Psr\Log\LoggerInterface;

/**
 * Deletes the changes older than the retention, by sync token and never by date alone.
 *
 * Sync tokens are not ordered like dates: a writer reads the token, then logs its change, then increments, so a stalled
 * writer can date its change after a higher token. Pruning therefore removes, per collection, every change below
 * `1 + max(synctoken)` of its expired changes, and raises the `prunedsynctoken` watermark to that value BEFORE deleting.
 * A change logged late below the watermark is removed at the next run.
 */
class ChangeLogPruner
{
    private const SECONDS_PER_DAY = 86400;

    public function __construct(
        private readonly Database $database,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Deletes the changes older than the retention, of every collection.
     *
     * @return int the number of changes deleted
     */
    public function prune(ChangeLog $changeLog, int $retentionInDays): int
    {
        $context = ['collection' => $changeLog->changesCollection, 'retention_days' => $retentionInDays];
        if ($retentionInDays <= 0) {
            $this->logger->info('Change log pruning disabled', $context);
            return 0;
        }

        return $this->deleteBelowWatermarks($changeLog, [
            'date' => ['$lt' => $this->cutoff($retentionInDays)],
            'synctoken' => ['$type' => 'number'],
        ], $context);
    }

    /**
     * Deletes every change of the given collections, dated or not: their clients resync in full.
     *
     * @param array $ownerIds the ids of the calendars or address books
     * @return int the number of changes deleted
     */
    public function clearOwners(ChangeLog $changeLog, array $ownerIds): int
    {
        if (empty($ownerIds)) {
            return 0;
        }
        return $this->deleteBelowWatermarks($changeLog, [
            $changeLog->ownerField => ['$in' => array_values($ownerIds)],
            'synctoken' => ['$type' => 'number'],
        ], ['collection' => $changeLog->changesCollection, 'owners' => count($ownerIds), 'operation' => 'clear']);
    }

    private function deleteBelowWatermarks(ChangeLog $changeLog, array $match, array $context): int
    {
        $started = microtime(true);
        $deleted = 0;
        foreach ($this->findWatermarks($changeLog, $match) as $watermark) {
            $deleted += $this->pruneOwner($changeLog, $watermark['_id'], $watermark['watermark']);
        }

        $this->logger->info('Change log pruning completed', $context + [
            'changes_deleted' => $deleted,
            'elapsed_seconds' => round(microtime(true) - $started, 3),
        ]);
        return $deleted;
    }

    private function cutoff(int $retentionInDays): UTCDateTime
    {
        return new UTCDateTime((time() - $retentionInDays * self::SECONDS_PER_DAY) * 1000);
    }

    /**
     * One scan of the matching changes: the new watermark of every collection having some.
     */
    private function findWatermarks(ChangeLog $changeLog, array $match): iterable
    {
        return $this->database->selectCollection($changeLog->changesCollection)->aggregate([
            ['$match' => $match],
            ['$group' => ['_id' => '$' . $changeLog->ownerField, 'maxSyncToken' => ['$max' => '$synctoken']]],
            ['$project' => ['watermark' => ['$add' => ['$maxSyncToken', 1]]]],
        ], ['allowDiskUse' => true, 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }

    private function pruneOwner(ChangeLog $changeLog, $ownerId, int $watermark): int
    {
        // Raised first: a sync reading the changes while they are deleted then sees the watermark and refuses its token
        $this->database->selectCollection($changeLog->ownersCollection)->updateOne(
            ['_id' => $ownerId],
            ['$max' => [ChangeLog::PRUNED_SYNC_TOKEN => $watermark]]
        );

        return $this->database->selectCollection($changeLog->changesCollection)->deleteMany([
            $changeLog->ownerField => $ownerId,
            'synctoken' => ['$lt' => $watermark],
        ])->getDeletedCount();
    }
}
