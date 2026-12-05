<?php

namespace ESN\CalDAV\Migration;

use ESN\CalDAV\Backend\Service\CalendarDataNormalizer;
use ESN\Utils\Migration\Migration;
use ESN\Utils\Migration\MigrationException;
use MongoDB\Database;
use Psr\Log\LoggerInterface;

/**
 * The window of a recurring event used to stop at 2038-01-01: an infinite or long series was indexed up to that
 * date, a walked one up to its first instance after it, and a series starting later as its first instant only.
 * Time-range calendar-queries past that date dropped them before the post-filter (#985). Recompute the window of
 * every recurring event whose stored window reaches it.
 */
class Version0008RecomputeRecurringWindowsPast2038 implements Migration
{
    public const BATCH_SIZE = 500;

    /** 2038-01-01T00:00:00Z, the former end of every capped window. */
    public const FORMER_CAP = 2145916800;

    public function getName(): string
    {
        return '0008_recompute_recurring_windows_past_2038';
    }

    public function up(Database $database, LoggerInterface $logger): void
    {
        $started = microtime(true);
        $objects = $database->selectCollection('calendarobjects');
        $normalizer = new CalendarDataNormalizer();
        $context = ['migration' => $this->getName(), 'database' => $database->getDatabaseName()];
        $logger->info('Recurring event window recomputation starting', $context + ['batch_size' => self::BATCH_SIZE]);
        $cursor = $objects->find([
            'componenttype' => 'VEVENT',
            'recurring' => ['$ne' => false],
            'lastoccurence' => ['$gte' => self::FORMER_CAP],
        ], [
            'projection' => ['_id' => 1, 'calendardata' => 1],
            'sort' => ['_id' => 1],
            'batchSize' => self::BATCH_SIZE,
            'typeMap' => ['root' => 'array', 'document' => 'array'],
        ]);
        $operations = [];
        $read = $updated = $skipped = $batch = 0;

        foreach ($cursor as $object) {
            $read++;
            try {
                $denormalized = $normalizer->getDenormalizedData($object['calendardata']);
            } catch (\Exception $error) {
                $skipped++;
                // Parser messages can contain event contents; log only the object ID.
                $logger->warning('Skipping calendar object with invalid data', $context + [
                    'calendar_object_id' => (string)$object['_id'], 'batch' => $batch + 1,
                ]);
                continue;
            }

            // DAV remains writable: only update the payload we actually read.
            $operations[] = ['updateOne' => [
                ['_id' => $object['_id'], 'calendardata' => $object['calendardata']],
                ['$set' => [
                    'firstoccurence' => $denormalized['firstOccurence'],
                    'lastoccurence' => $denormalized['lastOccurence'],
                ]],
            ]];
            if (count($operations) === self::BATCH_SIZE) {
                $updated += $this->writeBatch($objects, $operations, ++$batch);
                $operations = [];
            }
        }

        if ($operations) {
            $updated += $this->writeBatch($objects, $operations, ++$batch);
        }
        $logger->info('Recurring event window recomputation completed', $context + [
            'batches' => $batch, 'calendar_objects_read' => $read, 'calendar_objects_updated' => $updated,
            'calendar_objects_skipped' => $skipped,
            'elapsed_seconds' => round(microtime(true) - $started, 3),
        ]);
    }

    private function writeBatch(\MongoDB\Collection $objects, array $operations, int $batch): int
    {
        try {
            return $objects->bulkWrite($operations)->getModifiedCount();
        } catch (\Throwable $error) {
            throw new MigrationException('Unable to write recurring event window batch ' . $batch, 0, $error);
        }
    }
}
