<?php

namespace ESN\JSON\CalDAV;

use ESN\Utils\XmlText;
use Sabre\DAV\Exception\BadRequest;

/**
 * Trait for checking the JSON type of client supplied collection properties
 * before they reach the storage backend.
 */
trait ValidatesPropertyTypes {
    /**
     * Checks the type of the given JSON properties. Absent and null values are
     * accepted.
     *
     * apple:order must be an integer (or a string holding an integer), every
     * other property must be a string without the control characters XML 1.0
     * forbids: these values are written into the multistatus of every user the
     * collection is listed for, and one such character makes it unparsable.
     *
     * @param mixed $jsonData The decoded JSON object
     * @param string[] $jsonProps The JSON property names to check
     * @throws BadRequest when one of these properties holds an unexpected value
     */
    private function assertWellTypedProperties($jsonData, array $jsonProps): void {
        foreach ($jsonProps as $jsonProp) {
            if (isset($jsonData->$jsonProp)) {
                $this->assertWellTypedPropertyValue($jsonProp, $jsonData->$jsonProp);
            }
        }
    }

    private function assertWellTypedPropertyValue(string $jsonProp, $value): void {
        if ($jsonProp === 'apple:order') {
            if (!$this->isInteger($value)) {
                throw new BadRequest($jsonProp . ' must be an integer');
            }
            return;
        }

        if (!is_string($value)) {
            throw new BadRequest($jsonProp . ' must be a string');
        }
        if (XmlText::containsIllegalCharacters($value)) {
            throw new BadRequest($jsonProp . ' contains characters not allowed in XML');
        }
    }

    private function isInteger($value): bool {
        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1);
    }
}
