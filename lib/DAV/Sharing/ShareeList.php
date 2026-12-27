<?php

namespace ESN\DAV\Sharing;

use Sabre\DAV\Xml\Element\Sharee;

/**
 * The sharees of one share request against those a collection already has: a user has one
 * share of it, however many times and under however many addresses a request names them.
 */
final class ShareeList {

    private function __construct() {
    }

    /**
     * What a share request changes: the removals first, so that an address can be replaced by
     * another one of the same user, then the shares to update or create. The last sharee given
     * with an href, then for a principal, is the one that counts.
     *
     * A user may already have several shares under several addresses. All of them get the
     * access of the request, each under its own href: one left as it was would keep the former
     * access. An address without a share is removed through its principal, unless the request
     * also shares with that principal.
     *
     * @param Sharee[] $sharees
     * @param Sharee[] $invites the shares the collection has
     * @return Sharee[] one per href
     */
    static function resolve(array $sharees, array $invites): array {
        $byHref = [];
        foreach ($sharees as $sharee) {
            $byHref['h' . $sharee->href] = $sharee;
        }

        $removals = [];
        $shared = [];
        foreach ($byHref as $key => $sharee) {
            if ($sharee->access === Plugin::ACCESS_NOACCESS) {
                $removals[$key] = $sharee;
            } else {
                $shared[$sharee->principal === null ? $key : 'p' . $sharee->principal] = $sharee;
            }
        }

        $removed = [];
        foreach ($removals as $key => $sharee) {
            $hrefs = [$sharee->href];
            if (self::invite($sharee->href, $invites) === null && !isset($shared['p' . $sharee->principal])) {
                $hrefs = self::hrefsOf($sharee, $invites) ?: $hrefs;
            }
            foreach ($hrefs as $href) {
                $removed['h' . $href] ??= self::withHref($sharee, $href);
            }
        }

        $remaining = array_filter($invites, fn($invite) => !isset($removed['h' . $invite->href]));
        $resolved = array_values($removed);
        foreach ($shared as $sharee) {
            foreach (self::hrefsOf($sharee, $remaining) ?: [$sharee->href] as $href) {
                $resolved[] = self::withHref($sharee, $href);
            }
        }

        return $resolved;
    }

    /**
     * @param Sharee[] $invites
     */
    static function invite(?string $href, array $invites): ?Sharee {
        foreach ($invites as $invite) {
            if ($invite->href === $href) {
                return $invite;
            }
        }

        return null;
    }

    /**
     * @param Sharee[] $invites
     * @return string[] the hrefs of the shares $sharee has, without the one of the owner
     */
    private static function hrefsOf(Sharee $sharee, array $invites): array {
        $hrefs = [];
        foreach ($invites as $invite) {
            if ($invite->access !== Plugin::ACCESS_SHAREDOWNER
                && ($invite->href === $sharee->href || ($sharee->principal !== null && $invite->principal === $sharee->principal))) {
                $hrefs[$invite->href] = $invite->href;
            }
        }

        return array_values($hrefs);
    }

    private static function withHref(Sharee $sharee, ?string $href): Sharee {
        $copy = clone $sharee;
        $copy->href = $href;

        return $copy;
    }
}
