<?php

namespace ESN\JSON\CalDAV;

use Sabre\DAV\Exception\BadRequest;

/**
 * Trait for validating resource IDs to prevent path injection attacks
 */
trait ValidatesResourceIds {
    /**
     * Validates that a resource ID is safe to use in paths
     *
     * Rejects IDs containing:
     * - Forward slashes (/)
     * - Backslashes (\)
     * - Dot-segments (..)
     * - Percent-encoded slashes (%2F, %2f, %5C, %5c)
     *
     * @param mixed $id The ID to validate
     * @throws BadRequest if the ID is missing or not safe to use
     */
    private function assertValidResourceId($id): void {
        // ID must be a non-empty string or an integer
        if (!(is_string($id) || is_int($id)) || !$id) {
            throw new BadRequest('id must be a non-empty string');
        }

        $id = (string) $id;

        // Reject path injection characters
        if (strpos($id, '/') !== false ||
            strpos($id, '\\') !== false ||
            strpos($id, '..') !== false ||
            stripos($id, '%2f') !== false ||
            stripos($id, '%5c') !== false) {
            throw new BadRequest('id must not contain "..", a slash or a backslash, even percent-encoded');
        }
    }
}
