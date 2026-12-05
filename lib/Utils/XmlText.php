<?php

namespace ESN\Utils;

/**
 * Helpers for text that ends up in XML 1.0 documents, which forbid most C0 control characters.
 */
class XmlText {

    // The C0 controls, and U+FFFE and U+FFFF as their UTF-8 bytes: matched without the u modifier, so that a
    // string that is not valid UTF-8 is still stripped rather than turned into null.
    const ILLEGAL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/';

    static function stripIllegalCharacters($text) {
        return is_string($text) ? preg_replace(self::ILLEGAL_CHARACTERS, '', $text) : $text;
    }

    static function containsIllegalCharacters($text) {
        return is_string($text) && preg_match(self::ILLEGAL_CHARACTERS, $text) === 1;
    }
}
