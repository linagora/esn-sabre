<?php

namespace ESN\DAV;

use \Sabre\DAV\Exception\BadRequest;
use \Sabre\DAV\Server;
use \Sabre\DAV\ServerPlugin;
use \Sabre\HTTP\RequestInterface;
use \Sabre\HTTP\ResponseInterface;

/**
 * Refuses, with a 400, a request body that libxml2 could parse as an XML
 * document carrying a document type declaration (`<!DOCTYPE ...>`).
 *
 * No CalDAV, CardDAV or WebDAV client sends a DTD, and libxml2 is where the
 * XML parsers of the server live (Sabre's deserialiser, XMLReader and
 * DOMDocument in ESN's plugins). Its DTD handling is a recurring source of
 * vulnerabilities: entity expansion, external entities and, in the 2.9.14
 * code that Debian trixie ships, the use after free of libxml2 CVE-2026-6653
 * in xmlParseInternalSubset. That one has no fixed Debian package: refusing
 * the DTD keeps every body away from the internal subset parser.
 * https://security-tracker.debian.org/tracker/CVE-2026-6653
 *
 * libxml2 only reads a DTD before the root element, and decodes the body with
 * the encoding it detects from the first bytes or reads in the XML
 * declaration. In UTF-16, UTF-32, EBCDIC or UTF-7, `<!DOCTYPE` is not the
 * ASCII text this guard looks for, so bodies whose encoding is not UTF-8 (or
 * its US-ASCII subset) are refused as well. DAV clients send UTF-8.
 *
 * Runs right after authentication (priority 10), before every plugin that
 * parses a body: ReportBodyValidationPlugin at 12, XmlBodyDeserializationPlugin
 * and the method handlers later. A method overridden through
 * X-HTTP-Method-Override is checked again on its sub-request.
 */
#[\AllowDynamicProperties]
class XmlDoctypeGuardPlugin extends ServerPlugin {
    const PRIORITY = 11;

    // Methods whose body Sabre or an ESN plugin parses as XML whatever its
    // Content-Type. Other methods are checked when their Content-Type
    // mentions xml, as Sabre's own (substring) checks do.
    const XML_BODY_METHODS = ['PROPFIND', 'PROPPATCH', 'REPORT', 'MKCALENDAR', 'MKCOL', 'ACL', 'LOCK'];

    const UTF8_BOM = "\xEF\xBB\xBF";

    function getPluginName() {
        return 'xml-doctype-guard';
    }

    function initialize(Server $server) {
        $server->on('beforeMethod:*', [$this, 'beforeMethod'], self::PRIORITY);
    }

    function beforeMethod(RequestInterface $request, ResponseInterface $response) {
        if (!$this->mayBeParsedAsXml($request)) {
            return;
        }

        $body = $request->getBodyAsString();
        // getBodyAsString() consumes a stream body: put it back for the handlers.
        $request->setBody($body);

        self::assertNoDocumentTypeDeclaration($body);
    }

    private function mayBeParsedAsXml(RequestInterface $request): bool {
        return in_array(strtoupper($request->getMethod()), self::XML_BODY_METHODS, true)
            || false !== stripos($request->getHeader('Content-Type') ?? '', 'xml');
    }

    /**
     * @throws BadRequest when libxml2 could read a DTD in this body, or could
     *                    decode it otherwise than as UTF-8.
     */
    static function assertNoDocumentTypeDeclaration(string $body): void {
        $body = self::withoutUtf8Bom($body);
        if ('' === $body) {
            return;
        }

        self::assertUtf8Encoded($body);
        if (!self::startsWithMarkup($body)) {
            return;
        }

        self::assertUtf8Declaration($body);
        if (false !== stripos($body, '<!DOCTYPE')) {
            throw new BadRequest('Document type declarations are not allowed in the request body');
        }
    }

    private static function withoutUtf8Bom(string $body): string {
        return str_starts_with($body, self::UTF8_BOM)
            ? substr($body, strlen(self::UTF8_BOM))
            : $body;
    }

    /**
     * Rules out what libxml2 would detect as UTF-16 or UTF-32 (with or
     * without a byte order mark) and EBCDIC: they hold NUL bytes or invalid
     * UTF-8 sequences. NUL is not allowed in XML anyway.
     */
    private static function assertUtf8Encoded(string $body): void {
        if (str_contains($body, "\0") || !mb_check_encoding($body, 'UTF-8')) {
            throw new BadRequest('The request body must be encoded in UTF-8');
        }
    }

    /**
     * In UTF-8, libxml2 stops at the first character that is neither markup
     * nor white space before any DTD: such a body (JSON, text) is not XML and
     * may hold the text "<!DOCTYPE".
     */
    private static function startsWithMarkup(string $body): bool {
        return str_starts_with(ltrim($body, " \t\r\n"), '<');
    }

    /**
     * The XML declaration may switch libxml2 to another encoding: only UTF-8
     * and US-ASCII, which read "<!DOCTYPE" as these very bytes, are allowed.
     */
    private static function assertUtf8Declaration(string $body): void {
        if (!preg_match('/^<\?xml\s(.*?)\?>/s', $body, $match)) {
            return;
        }

        $declaration = $match[1];
        $mentions = preg_match_all('/encoding/i', $declaration);
        if (0 === $mentions) {
            return;
        }

        if (1 !== $mentions
            || !preg_match('/(?:^|\s)encoding\s*=\s*(["\'])(?:utf-8|us-ascii)\1/i', $declaration)) {
            throw new BadRequest('The request body must be encoded in UTF-8');
        }
    }
}
