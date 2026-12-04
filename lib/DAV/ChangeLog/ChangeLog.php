<?php

namespace ESN\DAV\ChangeLog;

/**
 * A WebDAV sync log (RFC 6578): the change rows, and the collections (calendars or address books) they belong to.
 *
 * Each collection carries its current `synctoken` and a `prunedsynctoken` watermark: the changes below it may have been
 * pruned, so a client holding an older sync token must resync from scratch.
 */
final class ChangeLog
{
    public const PRUNED_SYNC_TOKEN = 'prunedsynctoken';

    private function __construct(
        public readonly string $changesCollection,
        public readonly string $ownerField,
        public readonly string $ownersCollection
    ) {
    }

    public static function calendars(): self
    {
        return new self('calendarchanges', 'calendarid', 'calendars');
    }

    public static function addressBooks(): self
    {
        return new self('addressbookchanges', 'addressbookid', 'addressbooks');
    }

    /**
     * Whether the changes since $syncToken may have been pruned. Read it AFTER the changes: pruning raises the watermark
     * before deleting, so a watermark not above $syncToken proves that every change read was still there.
     *
     * @param array|\ArrayAccess|null $owner the calendar or address book, read with its prunedsynctoken
     */
    public static function wasPrunedSince($owner, int $syncToken): bool
    {
        return $syncToken < (int) ($owner[self::PRUNED_SYNC_TOKEN] ?? 0);
    }

    /**
     * The changes a sync-collection REPORT answers, at most $limit change rows when the client sent a DAV:limit.
     *
     * A page that leaves changes out must not carry the collection's current token: the client would never ask for
     * the changes past the page. It carries instead the token of the first change left out and is marked truncated,
     * which Sabre answers with a 507 response for the collection (RFC 6578 section 3.6). Rows sharing a token are kept
     * together, so resuming at that token skips none of them; if the first $limit rows all share it, the page is
     * answered whole instead.
     *
     * @param callable $findChanges fn(?int $limit): iterable, the change rows since the requested token, sorted by
     *                              synctoken, each with its uri, operation and synctoken
     * @param int|null $limit the DAV:limit, if any
     * @param int $currentToken the collection's current sync token
     * @return array the syncToken, added, modified and deleted keys, and result_truncated when the page left changes out
     */
    public static function readChangesSince(callable $findChanges, $limit, $currentToken): array
    {
        $limit = (int) $limit;
        $rows = $limit > 0 ? self::toList($findChanges($limit + 1)) : self::toList($findChanges(null));
        $result = [ 'syncToken' => $currentToken ];

        if ($limit > 0 && count($rows) > $limit) {
            $resumeToken = (int) $rows[$limit]['synctoken'];
            $page = array_values(array_filter($rows, fn($row) => (int) $row['synctoken'] < $resumeToken));

            if ($page) {
                $rows = $page;
                $result = [ 'syncToken' => $resumeToken, 'result_truncated' => true ];
            } else {
                $rows = self::toList($findChanges(null));
            }
        }

        return array_merge($result, self::groupByLastOperation($rows));
    }

    private static function toList(iterable $rows): array
    {
        return is_array($rows) ? array_values($rows) : iterator_to_array($rows, false);
    }

    /**
     * Only the last change on a node is relevant: later rows overwrite earlier ones.
     */
    private static function groupByLastOperation(array $rows): array
    {
        $lastOperationByUri = [];
        foreach ($rows as $row) {
            $lastOperationByUri[$row['uri']] = $row['operation'];
        }

        $keyByOperation = [ 1 => 'added', 2 => 'modified', 3 => 'deleted' ];
        $grouped = [ 'added' => [], 'modified' => [], 'deleted' => [] ];
        foreach ($lastOperationByUri as $uri => $operation) {
            if (isset($keyByOperation[$operation])) {
                $grouped[$keyByOperation[$operation]][] = $uri;
            }
        }

        return $grouped;
    }
}
