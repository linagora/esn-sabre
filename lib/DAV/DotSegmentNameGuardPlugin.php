<?php

namespace ESN\DAV;

use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\Uri;

/**
 * Refuses to bind a resource named "." or "..".
 *
 * The href of a resource named "." is listed as ".../book/.", which a client
 * resolving URLs per WHATWG turns into ".../book/": deleting that card deletes
 * the whole address book (or calendar).
 *
 * What ".../book/%2E" designates depends on the version of sabre/uri: a resource
 * named ".", or the address book itself, which a DELETE, or a COPY or MOVE of a
 * card to that destination, would then delete. A request whose URL or
 * Destination holds a percent-encoded dot segment is refused before any handler
 * runs. Literal dot segments are still resolved by Sabre.
 *
 * beforeBind is emitted for every new binding: PUT creating a resource, MKCOL,
 * and the destination of COPY and MOVE. Names which become a dot segment once
 * percent-decoded ("%2E", "%252E", "%2e%2e"...) are refused too, as a client
 * may decode the listed href before resolving it.
 */
class DotSegmentNameGuardPlugin extends ServerPlugin {

    private const DOT_SEGMENTS = ['.', '..'];

    // After BasePlugin removed ".json" from the URL (15), which can reveal a dot
    // segment ("%2E.json"), and before the ACL checks (20).
    private const BEFORE_METHOD_PRIORITY = 16;

    function initialize(Server $server) {
        $server->on('beforeMethod:*', [$this, 'refuseEncodedDotSegments'], self::BEFORE_METHOD_PRIORITY);
        $server->on('beforeBind', [$this, 'beforeBind'], 10);
    }

    function getPluginName() {
        return 'dot-segment-name-guard';
    }

    function refuseEncodedDotSegments(RequestInterface $request) {
        foreach ([$request->getUrl(), $request->getHeader('Destination') ?? ''] as $url) {
            if (self::hasEncodedDotSegment($url)) {
                throw new BadRequest('Percent-encoded "." and ".." path segments are not allowed');
            }
        }

        return true;
    }

    private static function hasEncodedDotSegment(string $url): bool {
        foreach (explode('/', explode('?', $url, 2)[0]) as $segment) {
            if (str_contains($segment, '%') && in_array(rawurldecode($segment), self::DOT_SEGMENTS, true)) {
                return true;
            }
        }

        return false;
    }

    function beforeBind($path) {
        $name = Uri\split($path)[1] ?? '';
        if (self::isDotSegment($name)) {
            throw new BadRequest('"." and ".." are not allowed as resource names');
        }

        return true;
    }

    private static function isDotSegment(string $name): bool {
        if (in_array($name, self::DOT_SEGMENTS, true)) {
            return true;
        }

        $decoded = rawurldecode($name);
        return $decoded !== $name && self::isDotSegment($decoded);
    }
}
