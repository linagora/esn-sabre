<?php

namespace ESN\CalDAV\Principal;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

/**
 * Sabre's calendar-proxy groups have no ACL of their own and get the default one, which lets any authenticated
 * user write their group-member-set, and so make themselves a delegate of any user. ESN's principal backend never
 * stores a member set: this pins it.
 *
 * @medium
 */
class ProxyGroupMembershipTest extends \ESN\DAV\ServerMock {

    private const VICTIM = '54b64eadf6d7d8e41d263e0e';
    private const ATTACKER = '54b64eadf6d7d8e41d263e0f';

    function testAnotherUserCannotJoinTheCalendarProxyGroupOfAUser() {
        $this->authBackend->setAuthTenant(new \ESN\Utils\AuthTenant(self::ATTACKER, SERVER_MOCK_DOMAIN_ID));
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD'    => 'PROPPATCH',
            'HTTP_CONTENT_TYPE' => 'application/xml',
            'REQUEST_URI'       => '/principals/users/' . self::VICTIM . '/calendar-proxy-write',
        ]);
        $request->setBody('<d:propertyupdate xmlns:d="DAV:"><d:set><d:prop><d:group-member-set>'
            . '<d:href>/principals/users/' . self::ATTACKER . '</d:href>'
            . '</d:group-member-set></d:prop></d:set></d:propertyupdate>');

        $response = $this->request($request);

        $this->assertContains($response->status, [403, 404, 405]);
        $this->assertNotContains(
            'principals/users/' . self::VICTIM . '/calendar-proxy-write',
            $this->principalBackend->getGroupMembership('principals/users/' . self::ATTACKER)
        );
    }
}
