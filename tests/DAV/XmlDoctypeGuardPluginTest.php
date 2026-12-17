<?php

namespace ESN\DAV;

#[\AllowDynamicProperties]
class XmlDoctypeGuardPluginTest extends \PHPUnit\Framework\TestCase {

    const DOCTYPE_REJECTED = 'Document type declarations are not allowed in the request body';
    const ENCODING_REJECTED = 'The request body must be encoded in UTF-8';

    // The shape of the libxml2 CVE-2026-6653 reproducer: parameter entities referenced
    // from the internal subset.
    const INTERNAL_SUBSET = '<!DOCTYPE d:propfind [<!ENTITY % a "<!ENTITY b \'c\'>"> %a;]>';

    const PROPFIND = '<d:propfind xmlns:d="DAV:"><d:prop><d:displayname/></d:prop></d:propfind>';

    private $authenticated = true;

    private function prepareServer() {
        // A root the authenticated user may change the ACL of, so that ACL
        // requests reach the body parsing.
        $root = new class('root') extends \Sabre\DAV\SimpleCollection implements \Sabre\DAVACL\IACL {
            use \Sabre\DAVACL\ACLTrait;

            function getACL() {
                return [['principal' => '{DAV:}authenticated', 'privilege' => '{DAV:}all', 'protected' => true]];
            }
        };
        $server = new \Sabre\DAV\Server($root);
        $server->sapi = new \Sabre\HTTP\SapiMock();
        $authenticated = $this->authenticated;
        $authPlugin = new \Sabre\DAV\Auth\Plugin(new class($authenticated) implements \Sabre\DAV\Auth\Backend\BackendInterface {
            function __construct(private bool $authenticated) {
            }

            function check(\Sabre\HTTP\RequestInterface $request, \Sabre\HTTP\ResponseInterface $response) {
                return $this->authenticated ? [true, 'principals/user1'] : [false, 'no credentials'];
            }

            function challenge(\Sabre\HTTP\RequestInterface $request, \Sabre\HTTP\ResponseInterface $response) {
            }
        });
        $server->addPlugin($authPlugin);
        // As esn.php: Sabre's ACL plugin otherwise lets anonymous requests through.
        $aclPlugin = new \Sabre\DAVACL\Plugin();
        $aclPlugin->allowUnauthenticatedAccess = false;
        $server->addPlugin($aclPlugin);
        $authPlugin->autoRequireLogin = true;
        $server->addPlugin(new \Sabre\DAV\Sharing\Plugin());
        $server->addPlugin(new \Sabre\CalDAV\SharingPlugin());
        // The parsers the guard must run before, as esn.php registers them.
        $server->addPlugin(new ReportBodyValidationPlugin());
        $server->addPlugin(new XmlBodyDeserializationPlugin());
        $server->addPlugin(new XmlDoctypeGuardPlugin());

        return $server;
    }

    private function request($method, $body, array $headers = ['Content-Type' => 'application/xml']) {
        $server = $this->prepareServer();
        $server->addPlugin(new XHttpMethodOverridePlugin());
        $server->httpRequest = new \Sabre\HTTP\Request($method, '/', $headers, $body);
        $server->exec();

        return $server->httpResponse;
    }

    private function assertRejected($response, string $message) {
        $this->assertEquals(400, $response->getStatus());
        $this->assertStringContainsString($message, $response->getBodyAsString());
    }

    static function xmlRequests(): array {
        $propertyUpdate = '<d:propertyupdate xmlns:d="DAV:"><d:set><d:prop><d:displayname>x</d:displayname></d:prop></d:set></d:propertyupdate>';
        $share = '<d:share-resource xmlns:d="DAV:"/>';

        return [
            'PROPFIND' => ['PROPFIND', self::PROPFIND, []],
            'PROPFIND sent as text' => ['PROPFIND', self::PROPFIND, ['Content-Type' => 'text/plain']],
            'PROPPATCH' => ['PROPPATCH', $propertyUpdate, []],
            'REPORT' => ['REPORT', '<d:sync-collection xmlns:d="DAV:"/>', []],
            'REPORT sent as JSON' => ['REPORT', '<d:sync-collection xmlns:d="DAV:"/>', ['Content-Type' => 'application/json']],
            'MKCOL' => ['MKCOL', '<d:mkcol xmlns:d="DAV:"/>', []],
            'MKCALENDAR' => ['MKCALENDAR', '<c:mkcalendar xmlns:c="urn:ietf:params:xml:ns:caldav"/>', []],
            'ACL' => ['ACL', '<d:acl xmlns:d="DAV:"/>', []],
            'LOCK' => ['LOCK', '<d:lockinfo xmlns:d="DAV:"/>', []],
            'POST share-resource' => ['POST', $share, ['Content-Type' => 'application/davsharing+xml']],
            'POST CalDAV sharing' => ['POST', '<cs:share xmlns:cs="http://calendarserver.org/ns/"/>', ['Content-Type' => 'text/xml']],
            'PUT sent as XML' => ['PUT', '<icalendar xmlns="urn:ietf:params:xml:ns:icalendar-2.0"/>', ['Content-Type' => 'application/calendar+xml']],
            'REPORT through method override' => ['POST', '<d:sync-collection xmlns:d="DAV:"/>', ['Content-Type' => 'text/plain', 'X-Http-Method-Override' => 'REPORT']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('xmlRequests')]
    function testInternalSubsetIsRejected($method, $root, array $headers) {
        $response = $this->request($method, '<?xml version="1.0"?>' . self::INTERNAL_SUBSET . $root,
            $headers + ['Content-Type' => 'application/xml']);

        $this->assertRejected($response, self::DOCTYPE_REJECTED);
    }

    static function doctypes(): array {
        return [
            'internal subset' => [self::INTERNAL_SUBSET],
            'external DTD' => ['<!DOCTYPE d:propfind SYSTEM "file:///etc/passwd">'],
            'bare' => ['<!DOCTYPE d:propfind>'],
            'after a comment' => ['<!-- x --><!DOCTYPE d:propfind>'],
            'after white space' => ["\n\t <!DOCTYPE d:propfind>"],
            'lower case' => ['<!doctype d:propfind>'],
            'after a UTF-8 byte order mark' => [XmlDoctypeGuardPlugin::UTF8_BOM . '<!DOCTYPE d:propfind>'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('doctypes')]
    function testDocumentTypeDeclarationIsRejected($doctype) {
        $this->assertRejected($this->request('PROPFIND', $doctype . self::PROPFIND), self::DOCTYPE_REJECTED);
    }

    function testDoctypeIsRejectedBeforeAnyParserReadsTheBody() {
        // Ill-formed as well: ReportBodyValidationPlugin (priority 12) would
        // answer its own 400 had it parsed the body first.
        $response = $this->request('PROPPATCH', self::INTERNAL_SUBSET . '<d:propertyupdate xmlns:d="DAV:"><x');

        $this->assertRejected($response, self::DOCTYPE_REJECTED);
    }

    function testUnauthenticatedRequestIsRefusedBeforeTheBodyIsRead() {
        $this->authenticated = false;

        $response = $this->request('PROPFIND', self::INTERNAL_SUBSET . self::PROPFIND);

        $this->assertEquals(401, $response->getStatus(), $response->getBodyAsString());
    }

    static function otherEncodings(): array {
        $document = '<?xml version="1.0"?>' . self::INTERNAL_SUBSET . self::PROPFIND;

        return [
            'UTF-16LE with byte order mark' => ["\xFF\xFE" . mb_convert_encoding($document, 'UTF-16LE', 'UTF-8')],
            'UTF-16BE without byte order mark' => [mb_convert_encoding($document, 'UTF-16BE', 'UTF-8')],
            'UTF-32LE' => [mb_convert_encoding($document, 'UTF-32LE', 'UTF-8')],
            'EBCDIC' => ["\x4C\x6F\xA7\x94\x93\x40"],
            'declared UTF-7' => ['<?xml version="1.0" encoding="UTF-7"?>+ADw-!DOCTYPE d:propfind+AD4-' . self::PROPFIND],
            'declared UTF-7, single quotes' => ["<?xml version='1.0' encoding = 'utf-7'?>" . self::PROPFIND],
            'declared twice' => ['<?xml version="1.0" encoding="UTF-7" encoding="UTF-8"?>' . self::PROPFIND],
            'declared ISO-8859-1' => ['<?xml version="1.0" encoding="ISO-8859-1"?>' . self::PROPFIND],
            'invalid UTF-8' => ["<d:propfind xmlns:d=\"DAV:\">\xC3\x28</d:propfind>"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherEncodings')]
    function testBodyNotEncodedInUtf8IsRejected($body) {
        $this->assertRejected($this->request('PROPFIND', $body), self::ENCODING_REJECTED);
    }

    static function acceptedBodies(): array {
        return [
            'no declaration' => [self::PROPFIND],
            'declared UTF-8' => ['<?xml version="1.0" encoding="UTF-8"?>' . self::PROPFIND],
            'declared utf-8, single quotes' => ["<?xml version='1.0' encoding = 'utf-8' standalone='yes'?>" . self::PROPFIND],
            'declared US-ASCII' => ['<?xml version="1.0" encoding="US-ASCII"?>' . self::PROPFIND],
            'UTF-8 byte order mark' => [XmlDoctypeGuardPlugin::UTF8_BOM . self::PROPFIND],
            'escaped doctype in text' => ['<d:propfind xmlns:d="DAV:"><!-- &lt;!DOCTYPE --><d:prop><d:displayname/></d:prop></d:propfind>'],
            'empty' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('acceptedBodies')]
    function testUtf8BodyWithoutDoctypeIsHandled($body) {
        $this->assertEquals(207, $this->request('PROPFIND', $body)->getStatus());
    }

    function testJsonBodyMayHoldTheDoctypeText() {
        // Not XML: libxml2 gives up on the first character, before any DTD.
        XmlDoctypeGuardPlugin::assertNoDocumentTypeDeclaration('{"text":"<!DOCTYPE html>"}');

        $this->addToAssertionCount(1);
    }

    static function bodiesLeftUnchecked(): array {
        return [
            'iCalendar PUT' => ['PUT', 'text/calendar'],
            'JSON POST' => ['POST', 'application/json'],
            'iCalendar POST' => ['POST', 'text/calendar'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bodiesLeftUnchecked')]
    function testNonXmlBodiesOfOtherMethodsAreNotChecked($method, $contentType) {
        // An HTML description may legitimately start with a doctype.
        $response = $this->request($method, '<!DOCTYPE html><p>x</p>', ['Content-Type' => $contentType]);

        $this->assertNotEquals(400, $response->getStatus());
    }
}
