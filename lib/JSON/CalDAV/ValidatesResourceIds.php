<?php

namespace ESN\JSON\CalDAV;

use Sabre\DAV\Exception\BadRequest;

/**
 * Trait for validating resource IDs to prevent path injection attacks
 */
trait ValidatesResourceIds {
    /**
     * @param mixed $jsonData The decoded JSON object, whose id names the resource to create
     * @throws BadRequest when the id is missing or not safe to use in paths
     */
    private function assertValidResourceId($jsonData): void {
        if (!isset($jsonData->id)) {
            throw new BadRequest('Missing id property in JSON request');
        }
        if (!$this->isValidResourceId($jsonData->id)) {
            throw new BadRequest('id must be a non-empty string or a non-zero integer, without slash, backslash nor ".."');
        }
    }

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
     * @return bool True if valid, false otherwise
     */
    private function isValidResourceId($id) {
        // ID must be a non-empty string or an integer
        if (!(is_string($id) || is_int($id)) || !$id) {
            return false;
        }

        $id = (string) $id;

        // Reject path injection characters
        if (strpos($id, '/') !== false ||
            strpos($id, '\\') !== false ||
            strpos($id, '..') !== false ||
            stripos($id, '%2f') !== false ||
            stripos($id, '%5c') !== false) {
            return false;
        }

        return true;
    }
}
