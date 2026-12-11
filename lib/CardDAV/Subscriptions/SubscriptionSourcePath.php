<?php

namespace ESN\CardDAV\Subscriptions;

use ESN\Utils\Utils;

/**
 * The source of an address book subscription, addressbooks/<owner id>/<uri>, stored as is with or without slashes.
 *
 * The owner id alone does not tell the type of the owner: a user, or a team address book whose home holds its
 * team address book.
 */
final class SubscriptionSourcePath {

    const USERS_PREFIX = 'principals/users/';
    const OWNER_PRINCIPAL_PREFIXES = [self::USERS_PREFIX, Utils::TEAM_ADDRESS_BOOKS_PREFIX];

    private function __construct(public readonly string $ownerId, public readonly string $uri) {
    }

    /**
     * @return self|null null when the source does not designate an address book of a home
     */
    static function parse($source): ?self {
        if (!is_string($source)) {
            return null;
        }

        $parts = explode('/', trim($source, '/'));
        if (count($parts) < 3 || $parts[0] !== \Sabre\CardDAV\Plugin::ADDRESSBOOK_ROOT) {
            return null;
        }

        return new self($parts[1], $parts[2]);
    }

    /**
     * The source as principaluri + uri, once for each type of owner it can have.
     */
    function candidates(): array {
        return array_map(
            fn($prefix) => [ 'principaluri' => $prefix . $this->ownerId, 'uri' => $this->uri ],
            self::OWNER_PRINCIPAL_PREFIXES
        );
    }
}
