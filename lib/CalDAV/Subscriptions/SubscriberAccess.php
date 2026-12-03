<?php

namespace ESN\CalDAV\Subscriptions;

use ESN\DAV\Sharing\Plugin as SPlugin;

/**
 * What a subscriber may still read of the source calendar of its subscription, as the source
 * calendar's own ACL grants it (see ESN\CalDAV\SharedCalendar). Read access is only checked when
 * a subscription is created, whereas a publication, a share or a delegation can be revoked since:
 * every route serving the source to a subscriber (CalDAV, JSON, real-time messages) asks it again.
 *
 * The public right and the sharees are calendar-wide: they are read once, for every subscriber.
 */
class SubscriberAccess {

    /** The subscriber may no longer read the source calendar. */
    const NONE = 0;
    /** The subscriber only learns when the events of the source calendar take place. */
    const FREE_BUSY = 1;
    /** The subscriber reads the events of the source calendar. */
    const FULL = 2;

    const READ_PUBLIC_RIGHTS = ['{DAV:}read', '{DAV:}write'];
    const FREE_BUSY_PUBLIC_RIGHT = '{' . \Sabre\CalDAV\Plugin::NS_CALDAV . '}read-free-busy';
    const READ_SHARE_ACCESSES = [SPlugin::ACCESS_READ, SPlugin::ACCESS_READWRITE, SPlugin::ACCESS_ADMINISTRATION];

    /**
     * @param string|null $publicRight the public right of the source calendar
     * @param string|null $owner the principal owning the source calendar
     * @param \Sabre\DAV\Xml\Element\Sharee[] $sharees the sharees of the source calendar
     * @param object|null $principalBackend resolves the calendar delegations, if any
     */
    function __construct(
        private $publicRight,
        private $owner,
        private array $sharees,
        private $principalBackend
    ) {}

    /**
     * @param object $caldavBackend
     * @param array $calendarInfo the owner's instance of the source calendar
     */
    static function ofCalendarInfo($caldavBackend, array $calendarInfo): self {
        return new self(
            $caldavBackend->getCalendarPublicRight($calendarInfo['id']),
            $calendarInfo['principaluri'] ?? null,
            $caldavBackend->getInvites($calendarInfo['id']),
            self::principalBackendOf($caldavBackend)
        );
    }

    static function principalBackendOf($caldavBackend) {
        return method_exists($caldavBackend, 'getPrincipalBackend') ? $caldavBackend->getPrincipalBackend() : null;
    }

    /**
     * Whether the subscriber still reads the events of the source calendar.
     *
     * @param string|null $subscriber
     */
    function mayRead($subscriber): bool {
        return $this->of($subscriber) === self::FULL;
    }

    /**
     * @param string|null $subscriber
     * @return int one of NONE, FREE_BUSY, FULL
     */
    function of($subscriber): int {
        if (!$subscriber) {
            return self::NONE;
        }
        if ($this->readsInFull($subscriber)) {
            return self::FULL;
        }

        return $this->readsFreeBusy($subscriber) ? self::FREE_BUSY : self::NONE;
    }

    private function readsInFull(string $subscriber): bool {
        return in_array($this->publicRight, self::READ_PUBLIC_RIGHTS, true)
            || $this->owner === $subscriber
            || $this->isShareeWith($subscriber, self::READ_SHARE_ACCESSES)
            || $this->isProxyOfOwner($subscriber);
    }

    private function readsFreeBusy(string $subscriber): bool {
        return $this->publicRight === self::FREE_BUSY_PUBLIC_RIGHT
            || $this->isShareeWith($subscriber, [SPlugin::ACCESS_FREEBUSY]);
    }

    private function isShareeWith(string $subscriber, array $accesses): bool {
        foreach ($this->sharees as $sharee) {
            if ($sharee->principal === $subscriber
                && in_array((int) $sharee->access, $accesses, true)
                && (int) $sharee->inviteStatus !== SPlugin::INVITE_DECLINED) {
                return true;
            }
        }

        return false;
    }

    private function isProxyOfOwner(string $subscriber): bool {
        if (!$this->owner || !$this->principalBackend) {
            return false;
        }

        $groups = $this->principalBackend->getGroupMembership($subscriber);

        return in_array($this->owner . '/calendar-proxy-read', $groups, true)
            || in_array($this->owner . '/calendar-proxy-write', $groups, true);
    }
}
