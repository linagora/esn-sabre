<?php

namespace ESN\CalDAV\Schedule;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

/**
 * The scheduling inbox of a user holds the invitations they received: no other user may read it, nor learn what it
 * holds through the filters of a calendar-query.
 *
 * @medium
 */
class InboxAclTest extends \ESN\DAV\ServerMock {

    private const VICTIM = '54b64eadf6d7d8e41d263e0e';
    private const ATTACKER = '54b64eadf6d7d8e41d263e0f';

    function setUp(): void {
        parent::setUp();

        $this->caldavBackend->createSchedulingObject('principals/users/' . self::VICTIM, 'invite.ics', implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'METHOD:REQUEST',
            'BEGIN:VEVENT',
            'UID:secret-meeting',
            'DTSTAMP:20261201T100000Z',
            'DTSTART:20261210T100000Z',
            'SUMMARY:Merger with Acme',
            'END:VEVENT',
            'END:VCALENDAR',
            ''
        ]));
    }

    private function authenticateAs(string $userId): void {
        $this->authBackend->setAuthTenant(new \ESN\Utils\AuthTenant($userId, SERVER_MOCK_DOMAIN_ID));
    }

    private function querySummary(string $text) {
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'REPORT',
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'HTTP_DEPTH'        => '1',
            'REQUEST_URI'       => '/calendars/' . self::VICTIM . '/inbox/',
        ]);
        $request->setBody('<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:prop><d:getetag/></d:prop>'
            . '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
            . '<c:prop-filter name="SUMMARY"><c:text-match>' . $text . '</c:text-match></c:prop-filter>'
            . '</c:comp-filter></c:comp-filter></c:filter></c:calendar-query>');

        return $this->request($request);
    }

    function testAnotherUserCannotQueryTheInbox() {
        $this->authenticateAs(self::ATTACKER);

        $response = $this->querySummary('Merger');

        $this->assertEquals(403, $response->status);
        $this->assertStringNotContainsString('invite.ics', $response->getBodyAsString());
    }

    function testAnotherUserCannotListTheInbox() {
        $this->authenticateAs(self::ATTACKER);

        $response = $this->request([
            'REQUEST_METHOD' => 'PROPFIND',
            'HTTP_DEPTH'     => '1',
            'REQUEST_URI'    => '/calendars/' . self::VICTIM . '/inbox/',
        ]);

        $this->assertStringNotContainsString('invite.ics', $response->getBodyAsString());
    }

    function testTheOwnerQueriesTheirInbox() {
        $this->authenticateAs(self::VICTIM);

        $response = $this->querySummary('Merger');

        $this->assertEquals(207, $response->status);
        $this->assertStringContainsString('invite.ics', $response->getBodyAsString());
    }

    function testEveryoneKeepsTheRightToDeliverAndQueryFreeBusy() {
        $inbox = $this->server->tree->getNodeForPath('calendars/' . self::VICTIM . '/inbox');
        $this->assertInstanceOf(Inbox::class, $inbox);

        $aclPlugin = $this->server->getPlugin('acl');
        $this->authenticateAs(self::ATTACKER);
        $this->request(['REQUEST_METHOD' => 'OPTIONS', 'REQUEST_URI' => '/']);

        $caldavNS = '{urn:ietf:params:xml:ns:caldav}';
        $this->assertTrue($aclPlugin->checkPrivileges('calendars/' . self::VICTIM . '/inbox', $caldavNS . 'schedule-deliver', \Sabre\DAVACL\Plugin::R_PARENT, false));
        $this->assertFalse($aclPlugin->checkPrivileges('calendars/' . self::VICTIM . '/inbox', '{DAV:}read', \Sabre\DAVACL\Plugin::R_PARENT, false));
    }
}
