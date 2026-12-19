<?php

namespace ESN\DAV;

use ESN\Utils\Env;
use ESN\Utils\Utils;
use Sabre\DAV\Exception\Forbidden;

/**
 * Upper bound on the number of collections listed by the home of a user.
 *
 * The collections a user creates or subscribes to are refused once the home holds as many as the
 * limit. Those received from another user count but are never refused, and neither are those the
 * server provisions: only the homes assert the limit, the backends do not.
 *
 * The homes of domains, resources, team calendars and team address books are not limited.
 */
class UserCollectionLimit {

    const MAX_CALENDARS = 'SABRE_MAX_CALENDARS_PER_USER';
    const MAX_ADDRESS_BOOKS = 'SABRE_MAX_ADDRESS_BOOKS_PER_USER';

    const DEFAULT_LIMIT = 256;

    /**
     * @param callable(): int $count the collections the home holds, only called when the limit applies
     */
    static function isReached(string $setting, string $principalUri, callable $count): bool {
        $limit = self::resolve($setting);

        return $limit !== Env::UNLIMITED && Utils::isUserPrincipal($principalUri) && $count() >= $limit;
    }

    static function exceeded(string $setting, string $collections): Forbidden {
        return new Forbidden("The user already has the maximum number of $collections (" . self::resolve($setting) . '), subscriptions and shares included');
    }

    private static function resolve(string $setting): int {
        return Env::getLimit($setting, self::DEFAULT_LIMIT);
    }
}
