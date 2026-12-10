<?php

namespace ESN\DAV\ChangeLog;

use ESN\Utils\Env;

/**
 * How long the calendar and address book changes are kept, in days; 0 keeps them forever.
 *
 * Read from SABRE_CALENDAR_CHANGES_RETENTION_IN_DAYS and SABRE_ADDRESSBOOK_CHANGES_RETENTION_IN_DAYS, then from
 * `database.calendarChangesRetentionInDays` and `database.addressBookChangesRetentionInDays` of config.json.
 */
final class ChangeLogRetention
{
    public const DEFAULT_RETENTION_IN_DAYS = 90;

    private function __construct(
        public readonly int $calendarsInDays,
        public readonly int $addressBooksInDays
    ) {
    }

    public static function fromConfig(array $dbConfig): self
    {
        return new self(
            (int) Env::getInteger('SABRE_CALENDAR_CHANGES_RETENTION_IN_DAYS',
                (int) ($dbConfig['calendarChangesRetentionInDays'] ?? self::DEFAULT_RETENTION_IN_DAYS)),
            (int) Env::getInteger('SABRE_ADDRESSBOOK_CHANGES_RETENTION_IN_DAYS',
                (int) ($dbConfig['addressBookChangesRetentionInDays'] ?? self::DEFAULT_RETENTION_IN_DAYS))
        );
    }

    public static function of(int $calendarsInDays, int $addressBooksInDays): self
    {
        return new self($calendarsInDays, $addressBooksInDays);
    }
}
