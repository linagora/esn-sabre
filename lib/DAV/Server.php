<?php

namespace ESN\DAV;

/**
 * Sabre's server, with a calculateUri() that does not depend on the version of
 * sabre/uri.
 */
class Server extends \Sabre\DAV\Server {

    /**
     * An href without a leading slash ("calendars/<home>/<uri>") is relative to
     * the root of the host. Uri\normalize() used to add that slash; it now
     * leaves the path relative, which Sabre refuses as out of the base uri.
     *
     * @param string $uri
     * @return string
     */
    public function calculateUri($uri) {
        if ('' != $uri && '/' !== $uri[0] && !strpos($uri, '://')) {
            $uri = '/' . $uri;
        }

        return parent::calculateUri($uri);
    }
}
