<?php

namespace ESN\Utils;

use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Exception\BadRequest;

class SingleDocumentTest extends \PHPUnit\Framework\TestCase {

    const CALENDAR = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:a\r\nEND:VEVENT\r\nEND:VCALENDAR";

    static function singleDocuments(): array {
        return [
            'no line end' => [self::CALENDAR],
            'line end' => [self::CALENDAR . "\r\n"],
            'blank lines' => [self::CALENDAR . "\r\n\r\n \t\n\0"],
            'line feeds only' => [str_replace("\r", '', self::CALENDAR) . "\n"],
            'no end' => ["BEGIN:VCALENDAR\r\nX-A:1\r\n"],
            'the end line in a folded value' => [str_replace('UID:a', "UID:a\r\nDESCRIPTION:b\r\n END:VCALENDAR", self::CALENDAR)],
            'jCal' => ["[\n\"END:VCALENDAR\n\", 1]"],
            'line breaks and nothing else' => [str_repeat("\r", 1000000) . "\n"],
        ];
    }

    #[DataProvider('singleDocuments')]
    function testASingleDocumentIsAccepted(string $data) {
        $this->expectNotToPerformAssertions();

        SingleDocument::assertIn($data, 'VCALENDAR');
    }

    static function severalDocuments(): array {
        return [
            'another calendar' => [self::CALENDAR . "\r\n" . self::CALENDAR],
            'in lower case' => [strtolower(self::CALENDAR) . "\r\n" . self::CALENDAR],
            'the first end line is folded' => [str_replace('END:VCALENDAR', "END:VCAL\r\n ENDAR", self::CALENDAR) . "\r\n" . self::CALENDAR],
            'after a blank line' => [self::CALENDAR . "\r\n\r\n BEGIN:VCALENDAR"],
            'line feeds only' => [str_replace("\r", '', self::CALENDAR . "\n" . self::CALENDAR)],
            'a property' => [self::CALENDAR . "\r\nX-A:1\r\n"],
        ];
    }

    #[DataProvider('severalDocuments')]
    function testAnythingAfterTheFirstDocumentIsRefused(string $data) {
        $this->expectException(BadRequest::class);

        SingleDocument::assertIn($data, 'VCALENDAR');
    }
}
