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
     * Refuses the request when one of the given JSON properties holds a value
     * of an unexpected type. Absent and null values are accepted.
     *
     * apple:order must be an integer (or a string holding an integer), every
     * other property must be a string without the control characters XML 1.0
     * forbids: these values are written into the multistatus of every user the
     * collection is listed for, and one such character makes it unparsable.
     *
     * @param mixed $jsonData The decoded JSON object
     * @param string[] $jsonProps The JSON property names to check
     * @throws BadRequest naming the first ill-typed property
     */
    private function assertWellTypedProperties($jsonData, array $jsonProps): void {
        foreach ($jsonProps as $jsonProp) {
            $this->assertWellTypedPropertyValue($jsonProp, $jsonData->$jsonProp ?? null);
        }
    }

    private function assertWellTypedPropertyValue(string $jsonProp, $value): void {
        if ($value === null) {
            return;
        }

        if ($jsonProp === 'apple:order') {
            if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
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
}
