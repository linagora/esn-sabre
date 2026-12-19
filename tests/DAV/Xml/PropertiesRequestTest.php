<?php

namespace ESN\DAV\Xml;

/**
 * The properties read from the `{DAV:}set` and `{DAV:}remove` of a PROPPATCH,
 * MKCOL or MKCALENDAR body, in the order of the body.
 */
class PropertiesRequestTest extends \PHPUnit\Framework\TestCase {

    private function properties(string $root, string $body): array {
        $service = new \Sabre\DAV\Xml\Service();
        $service->elementMap['{DAV:}propertyupdate'] = Request\PropPatch::class;
        $service->elementMap['{DAV:}mkcol'] = Request\MkCol::class;
        $service->elementMap['{urn:ietf:params:xml:ns:caldav}mkcalendar'] = \ESN\CalDAV\Xml\Request\MkCalendar::class;

        $request = $service->parse(
            '<' . $root . ' xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:x="x:">' . $body . '</' . $root . '>'
        );

        return $request instanceof Request\MkCol ? $request->getProperties() : $request->properties;
    }

    private static function set(string $properties): string {
        return '<D:set><D:prop>' . $properties . '</D:prop></D:set>';
    }

    private static function remove(string $properties): string {
        return '<D:remove><D:prop>' . $properties . '</D:prop></D:remove>';
    }

    static function roots(): array {
        return [
            'PROPPATCH' => ['D:propertyupdate'],
            'MKCOL' => ['D:mkcol'],
            'MKCALENDAR' => ['C:mkcalendar'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roots')]
    function testPropertiesOfEverySetAreKept($root) {
        $this->assertSame(
            ['{x:}a' => '1', '{x:}b' => '2', '{DAV:}displayname' => 'name', '{}c' => '3'],
            $this->properties($root, self::set('<x:a>1</x:a><x:b>2</x:b>') . self::set('') . self::set('<D:displayname>name</D:displayname>') . self::set('<c>3</c>'))
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roots')]
    function testTheLastValueOfARepeatedPropertyWinsAtItsFirstPosition($root) {
        $this->assertSame(
            ['{x:}a' => '3', '{x:}b' => '2'],
            $this->properties($root, self::set('<x:a>1</x:a>') . self::set('<x:b>2</x:b>') . self::set('<x:a>3</x:a>'))
        );
    }

    function testSetAndRemoveApplyInTheOrderOfTheBody() {
        $this->assertSame(
            ['{x:}a' => null, '{x:}b' => '2'],
            $this->properties('D:propertyupdate',
                self::remove('<x:a/><x:b/>') . self::set('<x:a>1</x:a><x:b>2</x:b>') . self::remove('<x:a/>'))
        );
    }
}
