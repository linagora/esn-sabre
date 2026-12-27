<?php

namespace ESN\Utils;

use Sabre\DAV\Exception\BadRequest;

/**
 * An iCalendar or vCard body holding one document only.
 *
 * vobject reads the first document and ignores what follows, so nothing checks it here, while
 * other readers of the stored or published bytes (ical4j) use the last one.
 */
final class SingleDocument {

    private function __construct() {
    }

    /**
     * @param string $data the body, left to the parser when it is JSON
     * @param string $name VCALENDAR or VCARD
     * @throws BadRequest when something follows the first document
     */
    static function assertIn(string $data, string $name): void {
        if (self::first($data, $name) !== $data) {
            throw new BadRequest('Only one ' . $name . ' is allowed, nothing may follow its END:' . $name);
        }
    }

    /**
     * The first document of $data, as the parser reads it; $data itself when nothing follows it.
     */
    static function first(string $data, string $name): string {
        if (str_starts_with($data, '[')) {
            return $data;
        }

        // The parser joins the folded lines first: the END line may be folded as well.
        $lines = preg_replace('/(?<!\r)\r*+\n[ \t]/', '', $data) ?? $data;
        if (!preg_match('/^END:' . $name . '\r*+$/mi', $lines, $match, PREG_OFFSET_CAPTURE)) {
            return $data;
        }
        $end = $match[0][1] + strlen($match[0][0]);

        return trim(substr($lines, $end)) === '' ? $data : substr($lines, 0, $end) . "\n";
    }
}
