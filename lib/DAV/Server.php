<?php

namespace ESN\DAV;

use Sabre\DAV\Exception\BadRequest;

/**
 * Sabre's server, with a calculateUri() that does not depend on the version of
 * sabre/uri.
 */
class Server extends \Sabre\DAV\Server {

    /**
     * Longest href accepted, in bytes: nginx refuses a longer request line, so
     * no resource can be reached by a longer one.
     */
    const MAX_HREF_LENGTH = 8192;

    /**
     * An href without a leading slash ("calendars/<home>/<uri>") is relative to
     * the root of the host. Uri\normalize() used to add that slash; it now
     * leaves the path relative, which Sabre refuses as out of the base uri.
     *
     * @param string $uri
     * @return string
     */
    public function calculateUri($uri) {
        self::assertHrefLength($uri);

        if ('' != $uri && '/' !== $uri[0] && !strpos($uri, '://')) {
            $uri = '/' . $uri;
        }

        return parent::calculateUri($uri);
    }

    /**
     * Removing the dot segments of a path takes a time quadratic in its number
     * of segments (Uri\normalize() and Uri\resolve()): several seconds for a
     * single href of 800 kB.
     *
     * @throws BadRequest
     */
    static function assertHrefLength($href): void {
        if (is_string($href) && strlen($href) > self::MAX_HREF_LENGTH) {
            throw new BadRequest('An href is limited to ' . self::MAX_HREF_LENGTH . ' bytes');
        }
    }
}
