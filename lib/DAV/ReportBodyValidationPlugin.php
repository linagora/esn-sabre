<?php

namespace ESN\DAV;

use \Sabre\DAV\Exception;
use \Sabre\DAV\Exception\BadRequest;
use \Sabre\DAV\Exception\ReportNotSupported;
use \Sabre\DAV\Server;
use \Sabre\DAV\ServerPlugin;
use \Sabre\HTTP\RequestInterface;
use \Sabre\HTTP\ResponseInterface;
use \Sabre\VObject\InvalidDataException;
use \Sabre\Xml\ParseException;

/**
 * Guards the XML request body of every DAV method whose body Sabre (or an ESN
 * plugin) deserialises as XML, after ESN's JSON handlers have had a chance to
 * handle shared methods. MKCOL and POST are checked early when sent as XML.
 *
 * Two distinct problems are handled here, both before Sabre's handler runs:
 *
 *  1. Sabre's REPORT, ACL and CalDAV/WebDAV sharing POST handlers let deserialisation
 *     errors of the request body escape as 500, while PROPFIND/PROPPATCH
 *     already map them to 400. Besides XML parse errors (malformed document,
 *     unexpected root element, empty body), the CalDAV filter deserialisers
 *     throw on a malformed `time-range` date (InvalidDataException) and read
 *     the required `name` attribute of `comp-filter`/`prop-filter`/
 *     `param-filter` unchecked (a warning, turned into ErrorException by
 *     esn.php's error handler). Property deserialisers also throw a
 *     TypeError on ill-typed content (e.g. text inside
 *     `supported-calendar-component-set`). We handle REPORT ourselves, like
 *     Sabre's core handler does, run the ACL and sharing POST handlers ourselves, and report
 *     a body deserialisation error as 400. Errors raised while running the
 *     report itself are left untouched.
 *
 *  2. A malformed body can make Sabre's deserialiser spin forever instead of
 *     raising a parse error. `Sabre\Xml\Deserializer\keyValue()` (used for
 *     `{DAV:}prop`) advances with `XMLReader::next()`; on a mismatched end tag
 *     following an empty element, `next()` fails silently and leaves the cursor
 *     on the same element, so the loop re-parses it until `max_execution_time`.
 *     Any authenticated user could tie up one PHP worker per request (a REPORT,
 *     PROPFIND or PROPPATCH on their own collection is enough) and, with enough
 *     parallel requests, exhaust the FPM pool — a denial of service.
 *
 *     The loop lives in the vendored sabre/xml, which `XMLReader::next()`'s
 *     silent failure defeats. We instead pre-check that the body is a
 *     well-formed XML document with a plain `XMLReader::read()` sweep (which
 *     does surface the libxml error) and answer 400 before handing it to Sabre.
 *
 *  3. libxml's reader and writer disagree on what a valid element name is:
 *     `XMLReader` accepts names that `XMLWriter` refuses (e.g. one holding
 *     U+FEFF). Sabre echoes every requested property it cannot find back in
 *     the multistatus, so such a name made `XMLWriter` throw a `ValueError`
 *     (500) while the response was written. The same sweep rejects with 400 a
 *     body holding an element name that `XMLWriter` would not write.
 *
 *  4. The multiget reports resolve their hrefs while the body is deserialised,
 *     which is slow for a very long one (see ESN\DAV\Server): the length of
 *     the hrefs of a REPORT is checked beforehand.
 */
#[\AllowDynamicProperties]
class ReportBodyValidationPlugin extends ServerPlugin {
    // Right before Sabre's core, ACL and CalDAV sharing handlers (default priority 100).
    const PRIORITY = 99;

    // Early validation for XML MKCOL/POST, before other plugins parse the body.
    const BEFORE_METHOD_PRIORITY = 12;

    // Run after JSON handlers (80), before Sabre's XML handlers (100).
    // REPORT and ACL validate in their wrappers at the same priority.
    const XML_BODY_METHODS = ['PROPFIND', 'PROPPATCH', 'MKCALENDAR', 'LOCK'];

    // Methods whose body is deserialised as XML only with an XML content type
    // (MKCOL extended bodies, POST share-resource / CalDAV sharing).
    const XML_CONTENT_TYPE_METHODS = ['MKCOL', 'POST'];

    protected $server;

    function getPluginName() {
        return 'report-body-validation';
    }

    function initialize(Server $server) {
        $this->server = $server;
        $server->on('beforeMethod:*', [$this, 'beforeMethod'], self::BEFORE_METHOD_PRIORITY);
        $server->on('method:REPORT', [$this, 'httpReport'], self::PRIORITY);
        $server->on('method:ACL', [$this, 'httpAcl'], self::PRIORITY);
        $server->on('method:POST', [$this, 'httpPost'], self::PRIORITY);
        foreach (self::XML_BODY_METHODS as $method) {
            $server->on('method:' . $method, [$this, 'assertWellFormedBody'], self::PRIORITY);
        }
    }

    function beforeMethod(RequestInterface $request, ResponseInterface $response) {
        $method = strtoupper($request->getMethod());

        if (in_array($method, self::XML_CONTENT_TYPE_METHODS, true) && $this->hasXmlContentType($request)) {
            $this->assertWellFormedBody($request, $response);
        }
    }

    function httpReport(RequestInterface $request, ResponseInterface $response) {
        $this->assertWellFormedBody($request, $response);
        self::assertHrefLengths($request->getBodyAsString());

        $result = $this->parseReportBody($request, $rootElementName);
        $this->normalizeTextMatches($result);

        if ($this->server->emit('report', [$rootElementName, $result, $request->getPath()])) {
            // No plugin handled the report
            throw new ReportNotSupported();
        }

        // Interrupt the event chain: the REPORT has been handled
        return false;
    }

    /**
     * @param string $body a well-formed XML document, or an empty string
     */
    private static function assertHrefLengths(string $body): void {
        if (strlen($body) <= \ESN\DAV\Server::MAX_HREF_LENGTH) {
            return;
        }

        $reader = new \XMLReader();
        $reader->XML($body, null, LIBXML_NONET);

        // The text of an href can be split in several nodes (CDATA, comments...).
        $href = null;
        while ($reader->read()) {
            if ('href' === $reader->localName && 'DAV:' === $reader->namespaceURI) {
                $href = \XMLReader::ELEMENT === $reader->nodeType && !$reader->isEmptyElement ? '' : null;
            } else if (null !== $href && $reader->hasValue && \XMLReader::COMMENT !== $reader->nodeType) {
                $href .= $reader->value;
                \ESN\DAV\Server::assertHrefLength($href);
            }
        }
        $reader->close();
    }

    private function parseReportBody(RequestInterface $request, &$rootElementName) {
        try {
            return $this->server->xml->parse($request->getBody(), $request->getUrl(), $rootElementName);
        } catch (ParseException $e) {
            throw new BadRequest('The REPORT request body is not a valid XML document: ' . $e->getMessage());
        } catch (InvalidDataException | \ErrorException | \TypeError | \ValueError $e) {
            throw $this->invalidReportBody($e);
        } catch (Exception $e) {
            // Some deserialisers throw the base Sabre\DAV\Exception (500), e.g.
            // DAVACL\Xml\Property\Principal on an empty <D:href/>. Client errors
            // already answer the right status: only server errors are mapped.
            if ($e->getHTTPCode() < 500) {
                throw $e;
            }
            throw $this->invalidReportBody($e);
        }
    }

    /**
     * Sabre's CalDAV and CardDAV filter deserialisers copy the content of a `text-match` as is: null when it is
     * empty, an array when it holds elements. Its validators then throw a TypeError (500) on it. An empty
     * text-match is the empty substring, which every value contains (RFC 4791 9.7.5, RFC 6352 10.5.4); one holding
     * elements is not a valid body.
     */
    private function normalizeTextMatches($report): void {
        if (!($report instanceof \Sabre\CalDAV\Xml\Request\CalendarQueryReport
                || $report instanceof \Sabre\CardDAV\Xml\Request\AddressBookQueryReport)
                || !is_array($report->filters)) {
            return;
        }

        $report->filters = $this->normalizeFilterTextMatches($report->filters);
    }

    private function normalizeFilterTextMatches(array $filter): array {
        foreach ($filter as $key => $value) {
            if ($key === 'text-match' && is_array($value)) {
                $filter[$key] = $this->normalizeTextMatch($value);
            } else if ($key === 'text-matches' && is_array($value)) {
                $filter[$key] = array_map(fn($textMatch) =>
                    is_array($textMatch) ? $this->normalizeTextMatch($textMatch) : $textMatch, $value);
            } else if (is_array($value)) {
                $filter[$key] = $this->normalizeFilterTextMatches($value);
            }
        }

        return $filter;
    }

    private function normalizeTextMatch(array $textMatch): array {
        $value = $textMatch['value'] ?? null;

        if ($value === null) {
            $textMatch['value'] = '';
        } else if (!is_string($value)) {
            throw new BadRequest('The REPORT request body is invalid: a text-match must hold text only');
        }

        return $textMatch;
    }

    private function invalidReportBody(\Throwable $cause): BadRequest {
        return new BadRequest('The REPORT request body is invalid: ' . $cause->getMessage());
    }

    function httpAcl(RequestInterface $request, ResponseInterface $response) {
        $this->assertWellFormedBody($request, $response);

        return $this->delegate('acl', 'httpAcl', 'ACL', $request, $response);
    }

    /**
     * Only XML POSTs are guarded: they are the ones Sabre's CalDAV sharing
     * (`application/xml`, `text/xml`) and WebDAV sharing
     * (`application/davsharing+xml`) plugins parse. Other POSTs (JSON,
     * iCalendar, forms) are left untouched.
     */
    function httpPost(RequestInterface $request, ResponseInterface $response) {
        if (!$this->hasXmlContentType($request)) {
            return;
        }

        $this->assertWellFormedBody($request, $response);

        if (false === $this->delegate('caldav-sharing', 'httpPost', 'POST', $request, $response)) {
            return false;
        }

        return $this->delegate('sharing', 'httpPost', 'POST', $request, $response);
    }

    /**
     * Ensures the request body, when present, is a well-formed XML document.
     *
     * Returns (letting Sabre proceed) on an empty body: an empty PROPFIND means
     * `allprop`, and Sabre maps an empty REPORT/PROPPATCH/ACL body to its own
     * error.
     * Throws BadRequest on a malformed body, so Sabre never deserialises it.
     */
    function assertWellFormedBody(RequestInterface $request, ResponseInterface $response) {
        $body = $request->getBodyAsString();

        // getBodyAsString() consumes a stream body; put it back as a string so
        // the core handler can read it again.
        $request->setBody($body);

        if ('' === $body) {
            return;
        }

        if (!self::isWellFormedXml($body)) {
            throw new BadRequest('The request body is not a well-formed XML document');
        }
    }

    /**
     * Reports whether XMLWriter, which Sabre uses to write the response, would
     * accept this element name. Its name check is stricter than XMLReader's.
     */
    private static function isWritableElementName(\XMLWriter $writer, string $name): bool {
        try {
            return false !== @$writer->startElement($name);
        } catch (\ValueError $e) {
            return false;
        }
    }

    /**
     * Runs the handler of the given Sabre plugin, reporting the XML parse
     * errors it lets escape as 400. Lets the event chain go on when the plugin
     * is not registered.
     */
    private function delegate(string $pluginName, string $handler, string $method, RequestInterface $request, ResponseInterface $response) {
        $plugin = $this->server->getPlugin($pluginName);
        if (!$plugin) {
            return;
        }

        try {
            return $plugin->$handler($request, $response);
        } catch (ParseException $e) {
            throw new BadRequest('The ' . $method . ' request body is not a valid XML document: ' . $e->getMessage());
        }
    }

    /**
     * Sabre picks its XML handlers with loose substring checks on Content-Type
     * (`application/xml`, `text/xml`, `application/davsharing+xml`), so match
     * any content type mentioning xml rather than an exact list.
     */
    private function hasXmlContentType(RequestInterface $request): bool {
        return false !== stripos($request->getHeader('Content-Type') ?? '', 'xml');
    }

    /**
     * Reads the whole document with XMLReader and reports whether libxml saw a
     * fatal error. Unlike XMLReader::next() (used by Sabre's deserialiser), a
     * read() sweep surfaces a mismatched end tag instead of stalling on it.
     * Element names that XMLWriter could not write back also fail the check.
     *
     * Entities are not expanded (no LIBXML_NOENT) and the network is disabled
     * (LIBXML_NONET), so a hostile body cannot expand or fetch anything here.
     *
     * Also used by XmlBodyDeserializationPlugin, which must not hand a
     * malformed body to Sabre's deserialiser either.
     */
    static function isWellFormedXml(string $body): bool {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $reader = new \XMLReader();
        if (false === @$reader->XML($body, null, LIBXML_NONET)) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            return false;
        }

        $writer = new \XMLWriter();
        $writer->openMemory();

        $wellFormed = true;
        while ($wellFormed && false !== @$reader->read()) {
            if (\XMLReader::ELEMENT === $reader->nodeType) {
                $wellFormed = self::isWritableElementName($writer, $reader->localName);
            }
        }
        if (libxml_get_errors()) {
            $wellFormed = false;
        }

        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $wellFormed;
    }
}
