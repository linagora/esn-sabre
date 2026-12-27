<?php
namespace ESN\CardDAV;

use Sabre\DAV;
use \Sabre\VObject;
use \Sabre\DAV\Exception\BadRequest;
use \Sabre\DAV\Exception\Forbidden;
use \ESN\Utils\Utils as Utils;
use \ESN\Utils\TenantType;
use \ESN\Utils\AuthTenant;
use ESN\DAV\SortOrder;
use ESN\DAV\SubscriptionSource;

#[\AllowDynamicProperties]
class Plugin extends \ESN\JSON\BasePlugin {
    // Page sizes of the contact listings paginated with a cursor
    const DEFAULT_CONTACTS_PAGE_LIMIT = 50;
    const MAX_CONTACTS_PAGE_LIMIT = 1000;

    protected ?AuthTenant $authTenant = null;

    function initialize(\Sabre\DAV\Server $server) {
        parent::initialize($server);

        $server->on('beforeMethod:ACL', [$this, 'beforeAcl'], 19);
        $server->on('beforeUnbind', [$this, 'beforeUnbind']);
        $server->on('beforeWriteContent', [$this, 'beforeWriteContent']);
        $server->on('beforeCreateFile', [$this, 'beforeCreateFile']);
        // After the ACL check (100), before the node applies the update (200)
        $server->on('propPatch', [$this, 'propPatch'], 150);
        // Serve the virtual JSON route before plugins that resolve GET paths in the DAV tree.
        $server->on('method:GET', [$this, 'httpGetAllContacts'], 79);
        $server->on('method:GET', [$this, 'httpGet'], 80);
        $server->on('method:PROPFIND', [$this, 'httpPropfind'], 80);
        $server->on('method:PROPPATCH', [$this, 'httpProppatch'], 80);
        // Runs after the plugins serving virtual POST routes (JSON 'query',
        // FreeBusy 'calendars/freebusy', iTip 'itip'): httpPost resolves the
        // request path in the DAV tree, which 404s on those non-node paths.
        $server->on('method:POST', [$this, 'httpPost'], 85);
        $server->on('method:HEAD', [$this, 'httpHead'], 80);
        $server->on('auth:success',
                    function(AuthTenant $authTenant) {
                        $this->authTenant = $authTenant;
                    });
    }

    /**
     * Returns a plugin name.
     *
     * Using this name other plugins will be able to access other plugins
     * using DAV\Server::getPlugin
     *
     * @return string
     */
    function getPluginName() {
        return 'carddav-json';
    }

    /**
     * Returns a bunch of meta-data about the plugin.
     *
     * Providing this information is optional, and is mainly displayed by the
     * Browser plugin.
     *
     * The description key in the returned array may contain html and will not
     * be sanitized.
     *
     * @return array
     */
    function getPluginInfo() {
        return [
            'name'        => $this->getPluginName(),
            'description' => 'Adds JSON support for CardDAV',
            'link'        => 'http://sabre.io/dav/carddav/',
        ];
    }

    protected function getSupportedHeaders() {
        return array('application/json', 'application/vcard+json');
    }

    function beforeUnbind($path) {
        // Check domain-members access first (works for both cards and addressbooks)
        $this->checkDomainMembersAccess($path);

        $node = $this->server->tree->getNodeForPath($path);

        if ($node instanceof \Sabre\CardDAV\AddressBook && $this->isProtectedAddressBook($node)) {
            throw new \Sabre\DAV\Exception\Forbidden('Forbidden: You can not delete '.$node->getName().' address book');
        }
    }

    /**
     * Refuses renaming the default address books on every PROPPATCH route
     * (XML included), as the JSON one does.
     */
    function propPatch($path, DAV\PropPatch $propPatch) {
        $protectedProperties = array_intersect(
            ['{DAV:}displayname', '{urn:ietf:params:xml:ns:carddav}addressbook-description'],
            array_keys($propPatch->getMutations())
        );

        if (empty($protectedProperties) || !$this->server->tree->nodeExists($path)) {
            return;
        }

        $node = $this->server->tree->getNodeForPath($path);

        if ($node instanceof \Sabre\CardDAV\AddressBook && $this->isProtectedAddressBook($node)) {
            $propPatch->setResultCode($protectedProperties, 403);
        }
    }

    private function isProtectedAddressBook(\Sabre\CardDAV\AddressBook $node): bool {
        return in_array($node->getName(), [
            \ESN\CardDAV\Backend\Esn::CONTACTS_URI,
            \ESN\CardDAV\Backend\Esn::COLLECTED_URI
        ]);
    }

    function beforeAcl($request, $response) {
        $node = $this->server->tree->getNodeForPath($request->getPath());
        if ($node instanceof Group\GroupAddressBook && $node->getName() === Backend\Esn::DOMAIN_MEMBERS_URI
            && ($this->authTenant?->tenantType !== TenantType::Technical
                || $node->getOwner() !== 'principals/domains/' . $this->authTenant->domainId)) {
            throw new Forbidden('Only a technical token of this domain can change the domain-members ACL');
        }
    }

    function beforeWriteContent($path, DAV\IFile $node, &$data, &$modified) {
        $this->checkDomainMembersAccess($path);
    }

    function beforeCreateFile($path, &$data, DAV\ICollection $parentNode, &$modified) {
        $this->checkDomainMembersAccess($path);
    }

    private function checkDomainMembersAccess($path) {
        // Check if the path is within domain-members addressbook
        if (!$this->isDomainMembersPath($path)) {
            return;
        }

        // Only technical users can modify domain-members addressbook
        if ($this->authTenant?->tenantType !== TenantType::Technical)
            throw new Forbidden('Only technical users can modify domain-members addressbook');
    }

    private function isDomainMembersPath($path): bool {
        // Path format: addressbooks/{domainId}/domain-members/{card.vcf}
        // Empty segments ('//', or a decoded '%2F') are skipped, as the tree does when resolving the node
        $pathParts = array_values(array_filter(explode('/', $path), 'strlen'));

        return count($pathParts) >= 3
            && $pathParts[0] === 'addressbooks'
            && $pathParts[2] === \ESN\CardDAV\Backend\Esn::DOMAIN_MEMBERS_URI;
    }

    function httpHead($request, $response) {
        $path = $request->getPath();

        try {
            $node = $this->server->tree->getNodeForPath($path);
        } catch (\Sabre\DAV\Exception\NotFound $e) {
            $response->setStatus(404);
            return false;
        }

        if ($node instanceof \Sabre\CardDAV\Card) {
            $response->setHeader('Content-Type', 'text/vcard; charset=utf-8');
            $response->setStatus(200);
            return false;
        }

        return true;
    }

    function httpGet($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $path = $request->getPath();

        $node = $this->server->tree->getNodeForPath($path);

        $code = null;
        $body = null;

        if ($node instanceof \ESN\CardDAV\AddressBookRoot) {
            list($code, $body) = $this->listAddressBookHomes($node);
        } else if ($node instanceof \Sabre\CardDAV\AddressBookHome) {
            $options = $this->addressBookListOptions($request->getQueryParameters());
            list($code, $body) = $this->getAddressBooks($path, $node, $options);
        } else if ($node instanceof \Sabre\CardDAV\AddressBook || $node instanceof Subscriptions\Subscription) {
            list($code, $body) = $this->getContacts($request, $response, $path, $node);
        }

        return $this->send($code, $body);
    }

    function httpGetAllContacts($request, $response) {
        if (!$this->acceptJson() || !preg_match('#^contacts/([^/]+)$#', $request->getPath(), $matches)) {
            return true;
        }

        $homePath = 'addressbooks/' . $matches[1];
        $node = $this->server->tree->getNodeForPath($homePath);
        if (!$node instanceof AddressBookHome || !Utils::isUserPrincipal($node->getOwner())) {
            throw new DAV\Exception\NotFound('Contact list not found');
        }

        list($code, $body) = $this->getAggregatedContacts($request->getPath(), $node, $request->getQueryParameters());

        return $this->send($code, $body);
    }

    private function listAddressBookHomes($node): array {
        if ($this->authTenant?->tenantType !== TenantType::Technical)
            throw new Forbidden('Only technical users');

        $children = [];

        foreach($node->getChildren() as $child) {
            $children[] = $child->getName();
        }

        return [200, $children];
    }

    private function addressBookListOptions(array $queryParams): \stdClass {
        $options = new \stdClass();
        $options->public = Utils::getArrayValue($queryParams, 'public') === 'true';
        $options->subscribed = Utils::getArrayValue($queryParams, 'subscribed') === 'true';
        $options->personal = Utils::getArrayValue($queryParams, 'personal') === 'true';
        $options->contactsCount = Utils::getArrayValue($queryParams, 'contactsCount') === 'true';

        // TODO: these should be in sharing plugin but we still do not find a effective way to do it
        $options->shared = Utils::getArrayValue($queryParams, 'shared') === 'true';
        $options->inviteStatus = Utils::getArrayValue($queryParams, 'inviteStatus', null);
        $options->shareOwner = Utils::getArrayValue($queryParams, 'shareOwner', null);

        if ($options->inviteStatus !== null) {
            $options->inviteStatus = (int)$options->inviteStatus;
        }

        if ($options->shareOwner !== null) {
            $options->shareOwner = 'principals/users/' . $options->shareOwner;
        }

        return $options;
    }

    function httpPropfind($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $path = $request->getPath();
        $node = $this->server->tree->getNodeForPath($path);
        $code = null;
        $body = null;

        if ($node instanceof AddressBook) {
            $properties = $node->getProperties($this->requestedProperties($request));

            if (isset($properties['acl'])) {
                $properties['acl'] = $this->filterAclForCurrentPrincipal($properties['acl']);
            }

            $body = $properties;

            $code = 200;
        }

        return $this->send($code, $body);
    }

    /**
     * Reads the property names listed in the JSON PROPFIND body.
     *
     * @throws BadRequest when the body is not a JSON object with a 'properties' array of strings
     */
    private function requestedProperties($request): array {
        $jsonData = json_decode($request->getBodyAsString(), true);
        $properties = is_array($jsonData) ? ($jsonData['properties'] ?? null) : null;

        if (!is_array($properties) || !array_is_list($properties) || array_filter($properties, 'is_string') !== $properties) {
            throw new BadRequest("A JSON body with a 'properties' array of strings is required");
        }

        return $properties;
    }

    /**
     * Reads the JSON object held by a PROPPATCH or POST body.
     *
     * @throws BadRequest when the body is not a JSON object
     */
    private function decodeJsonObjectBody($request): object {
        $jsonData = json_decode($request->getBodyAsString());

        if (!is_object($jsonData)) {
            throw new BadRequest('A JSON object body is required');
        }

        return $jsonData;
    }

    /**
     * Only returns the ACEs which concern the requester, its groups or
     * authenticated users.
     */
    private function filterAclForCurrentPrincipal($aces): array {
        $aclPlugin = $this->server->getPlugin('acl');

        $acl = [];
        foreach($aces as $ace) {
            if ($ace['principal'] === '{DAV:}authenticated' || $aclPlugin->principalMatchesPrincipal($ace['principal'])) {
                $acl[] = $ace;
            }
        }

        return $acl;
    }

    function httpProppatch($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $path = $request->getPath();
        $node = $this->server->tree->getNodeForPath($path);

        $code = null;
        $body = null;

        if ($node instanceof \Sabre\CardDAV\AddressBook) {
            list($code, $body) = $this->changeAddressBookProperties(
                $path,
                $node,
                $this->decodeJsonObjectBody($request)
            );
        }

        return $this->send($code, $body);
    }

    function httpPost($request, $response) {
        if (!$this->acceptJson()) {
            return true;
        }

        $path = $request->getPath();

        // /itip is handled by ESN\CalDAV\Schedule\ITipPlugin — don't try to
        // resolve it as a CardDAV node (it lives outside the DAV tree).
        if ($path === 'itip') {
            return true;
        }

        $node = $this->server->tree->getNodeForPath($path);
        $code = null;
        $body = null;

        if ($node instanceof \Sabre\CardDAV\AddressBookHome) {
            $jsonData = $this->decodeJsonObjectBody($request);
            $this->assertTextProperties($jsonData, ['dav:name', 'carddav:description', 'type', 'state']);
            $issetdef = $this->propertyOrDefault($jsonData);

            if ($issetdef('openpaas:source')) {
                list($code, $body) = $this->createSubscriptionAddressBook($path, $node, $jsonData);
            } else {
                list($code, $body) = $this->createAddressBook($path, $jsonData);
            }
        }

        return $this->send($code, $body);
    }

    private function getAddressBooks($nodePath, $node, $options) {
        $addressBooks = $node->getChildren();
        $baseUri = $this->server->getBaseUri();
        $aclPlugin = $this->server->getPlugin('acl');

        $items = [];
        foreach ($addressBooks as $addressBook) {
            if (!$this->shouldIncludeAddressBook($addressBook, $options)) {
                continue;
            }

            $addressBookPath = $nodePath . '/' . $addressBook->getName();
            // Reading a home does not grant access to the properties or contact counts of its children.
            if (!$aclPlugin->checkPrivileges($addressBookPath, '{DAV:}read', \Sabre\DAVACL\Plugin::R_PARENT, false)) {
                continue;
            }

            $items[] = $this->getAddressBookDetail($addressBookPath, $addressBook, $options);
        }

        $requestPath = $baseUri . $nodePath . '.json';
        $result = [
            '_links' => [
                'self' => [ 'href' => $requestPath ]
            ],
            '_embedded' => [ 'dav:addressbook' => $items ]
        ];

        return [200, $result];
    }

    private function shouldIncludeAddressBook($addressBook, $options): bool {
        if ($addressBook instanceof Group\GroupAddressBook) {
            return !$addressBook->isDisabled() && $this->matchesPersonalOrPublicOptions($addressBook, $options);
        }

        if ($addressBook instanceof AddressBook) {
            return $this->matchesPersonalOrPublicOptions($addressBook, $options);
        }

        if ($addressBook instanceof Subscriptions\Subscription) {
            return (bool)$options->subscribed;
        }

        if ($addressBook instanceof Sharing\SharedAddressBook) {
            return $this->matchesTeamAddressBookOptions($addressBook, $options)
                || $this->matchesSharedOptions($addressBook, $options);
        }

        return false;
    }

    /**
     * When both filters are requested, ?public takes precedence over
     * ?personal (historical behavior).
     */
    private function matchesPersonalOrPublicOptions($addressBook, $options): bool {
        if ($options->public) {
            return $addressBook->isPublic();
        }

        return (bool)$options->personal;
    }

    /**
     * Team address books have no owner among the users: the ones a user is granted are listed with its personal
     * address books.
     */
    private function matchesTeamAddressBookOptions(Sharing\SharedAddressBook $addressBook, $options): bool {
        return !$options->public && $options->personal && $addressBook->isTeamAddressBook();
    }

    private function matchesSharedOptions($addressBook, $options): bool {
        return $options->shared
            && $this->matchesInviteStatusOption($addressBook, $options)
            && $this->matchesShareOwnerOption($addressBook, $options);
    }

    private function matchesInviteStatusOption($addressBook, $options): bool {
        return $options->inviteStatus === null || $addressBook->getInviteStatus() === $options->inviteStatus;
    }

    private function matchesShareOwnerOption($addressBook, $options): bool {
        return $options->shareOwner === null || $addressBook->getShareOwner() === $options->shareOwner;
    }

    function getAddressBookDetail($nodePath, \Sabre\DAV\Collection $addressBook, $options = null) {
        $baseUri = $this->server->getBaseUri();
        $properties = [
            '{urn:ietf:params:xml:ns:carddav}addressbook-description',
            '{DAV:}displayname',
            '{DAV:}acl',
            '{DAV:}share-access',
            '{DAV:}group',
            '{http://open-paas.org/contacts}subscription-type',
            '{http://open-paas.org/contacts}source',
            '{http://open-paas.org/contacts}type',
            '{http://open-paas.org/contacts}state',
            'acl'
        ];

        if (isset($options->contactsCount) && $options->contactsCount) {
            $properties[] = '{http://open-paas.org/contacts}numberOfContacts';
        }

        $bookProps = $addressBook->getProperties($properties);

        $addressBookHref = $baseUri . $nodePath . '.json';

        // If there is a group address book, we need to ensure address book href contains group ID
        if (!Utils::isUserPrincipal($addressBook->getOwner())) {
            $ownerPrincipalExploded = explode('/', $addressBook->getOwner());
            $nodePathExploded = explode('/', $nodePath);

            $addressBookHref = $baseUri . $nodePathExploded[0] . '/' . $ownerPrincipalExploded[2] . '/' . $nodePathExploded[2] . '.json';
        }

        $output = [
            '_links' => [
                'self' => [ 'href' => $addressBookHref ],
            ],
            'dav:name' => Utils::getArrayValue($bookProps, '{DAV:}displayname'),
            'carddav:description' => Utils::getArrayValue($bookProps, '{urn:ietf:params:xml:ns:carddav}addressbook-description'),
            'dav:acl' => Utils::getArrayValue($bookProps, '{DAV:}acl'),
            'dav:share-access' => Utils::getArrayValue($bookProps, '{DAV:}share-access'),
            'openpaas:subscription-type' => Utils::getArrayValue($bookProps, '{http://open-paas.org/contacts}subscription-type'),
            'type' => Utils::getArrayValue($bookProps, '{http://open-paas.org/contacts}type'),
            'state' => Utils::getArrayValue($bookProps, '{http://open-paas.org/contacts}state'),
            'numberOfContacts' => Utils::getArrayValue($bookProps, '{http://open-paas.org/contacts}numberOfContacts'),
            'acl' => Utils::getArrayValue($bookProps, 'acl'),
            'dav:group' => Utils::getArrayValue($bookProps, '{DAV:}group')
        ];

        if (isset($bookProps['{http://open-paas.org/contacts}source'])) {
            $sourcePath = $bookProps['{http://open-paas.org/contacts}source']->getHref();
            $output['openpaas:source'] = $baseUri . $sourcePath . '.json';
        }

        return $output;
    }

    function createAddressBook($homePath, $jsonData) {
        $this->assertValidId($jsonData);

        $issetdef = $this->propertyOrDefault($jsonData);

        $rt = ['{DAV:}collection', '{urn:ietf:params:xml:ns:carddav}addressbook'];
        $props = [
            '{DAV:}displayname' => $issetdef('dav:name'),
            '{urn:ietf:params:xml:ns:carddav}addressbook-description' => $issetdef('carddav:description'),
            '{DAV:}acl' => $issetdef('dav:acl'),
            '{http://open-paas.org/contacts}type' => $issetdef('type'),
            '{http://open-paas.org/contacts}state' => $issetdef('state')
        ];

        $this->server->createCollection($homePath . '/' . $jsonData->id, new \Sabre\DAV\MkCol($rt, $props));

        return [201, null];
    }

    function createSubscriptionAddressBook($nodePath, $node, $jsonData) {
        $issetdef = $this->propertyOrDefault($jsonData);

        $this->assertValidId($jsonData);

        $sourcePath = $this->qualifySourcePath(
            SubscriptionSource::pathOf($this->server, $this->subscriptionSourceHref($issetdef('openpaas:source')))
        );

        // Check if source addressbook exists
        if (!$this->server->tree->nodeExists($sourcePath)) {
            return [404, null];
        }

        if (!$this->isSubscribableAddressBook($sourcePath)) {
            throw new BadRequest('A subscription source must be an address book');
        }

        $privilege = $this->resolveSourcePrivileges($sourcePath);
        if ($privilege === null) {
            return [403, null];
        }

        $rt = ['{DAV:}collection', '{http://open-paas.org/contacts}subscribed'];

        $props = [
            '{DAV:}displayname' => $issetdef('dav:name'),
            '{http://open-paas.org/contacts}source' => new \Sabre\DAV\Xml\Property\Href($sourcePath, false),
            '{DAV:}acl' => $privilege
        ];

        if ($node->childExists($jsonData->id)) {
            return [409, null];
        }
        if (isset($jsonData->{'carddav:description'})) {
            $props['{urn:ietf:params:xml:ns:carddav}addressbook-description'] = $jsonData->{'carddav:description'};
        }

        // Use the server pipeline so beforeBind enforces write access to the destination home.
        $this->server->createCollection($nodePath . '/' . $jsonData->id, new \Sabre\DAV\MkCol($rt, $props));

        return [201, null];
    }

    /**
     * Only an address book of a home, addressbooks/<home>/<uri>, can be the source of a subscription: the source is
     * stored as is, then resolved from these two segments and matched exactly when the source is unpublished.
     */
    private function isSubscribableAddressBook(string $sourcePath): bool {
        $parts = explode('/', $sourcePath);
        if (count($parts) !== 3 || $parts[0] !== \Sabre\CardDAV\Plugin::ADDRESSBOOK_ROOT) {
            return false;
        }

        $sourceNode = $this->server->tree->getNodeForPath($sourcePath);

        return $sourceNode instanceof \Sabre\CardDAV\IAddressBook
            && !($sourceNode instanceof \ESN\CardDAV\Subscriptions\ISubscription);
    }

    /**
     * Determines the normalized privileges granted on the subscription source
     * (read access is required, write access is optional), or returns null
     * when the requester may not subscribe to the source.
     */
    private function resolveSourcePrivileges($sourcePath): ?array {
        // Get the source addressbook node to check its ACLs
        $sourceNode = $this->server->tree->getNodeForPath($sourcePath);
        if (!($sourceNode instanceof \Sabre\DAVACL\IACL)) {
            return null;
        }

        // Check privileges using the ACL plugin
        $aclPlugin = $this->server->getPlugin('acl');
        if (!$aclPlugin) {
            return null;
        }

        // Check for read access (required)
        try {
            $aclPlugin->checkPrivileges($sourcePath, '{DAV:}read', \Sabre\DAVACL\Plugin::R_PARENT);
        } catch (\Sabre\DAV\Exception\Forbidden $e) {
            return null;
        }

        // Check for write access (optional, determines subscription privileges)
        try {
            $aclPlugin->checkPrivileges($sourcePath, '{DAV:}write', \Sabre\DAVACL\Plugin::R_PARENT);

            return ['dav:read', 'dav:write'];
        } catch (\Sabre\DAV\Exception\Forbidden $e) {
            // read-only subscription
            return ['dav:read'];
        }
    }

    private function changeAddressBookProperties($nodePath, $node, $jsonData) {
        if ($this->isProtectedAddressBook($node)) {
            return [403, [
                'status' => 403,
                'message' => 'Forbidden: You can not update '.$node->getName().' address book'
            ]];
        }

        $propnameMap = [
            'dav:name' => '{DAV:}displayname',
            'carddav:description' => '{urn:ietf:params:xml:ns:carddav}addressbook-description'
        ];

        // state concept only apply for group address books
        if ($node instanceof \ESN\CardDAV\Group\GroupAddressBook) {
            $propnameMap['state'] = '{http://open-paas.org/contacts}state';
        }

        $this->assertTextProperties($jsonData, array_keys($propnameMap));

        $davProps = [];
        foreach ($jsonData as $jsonProp => $value) {
            if (isset($propnameMap[$jsonProp])) {
                $davProps[$propnameMap[$jsonProp]] = $value;
            }
        }

        $result = $this->server->updateProperties($nodePath, $davProps);

        return [$this->statusCodeFromUpdateResult($result), null];
    }

    /**
     * These address book properties are stored as given: any other value than a string, e.g. an array, or a string
     * holding a control character XML 1.0 forbids, would make the XML serialization of every PROPFIND listing the
     * address book fail, the sharees' included.
     *
     * @throws BadRequest when one of the given properties is set to neither such a string nor null
     */
    private function assertTextProperties($jsonData, array $names): void {
        foreach ($names as $name) {
            if (!isset($jsonData->{$name})) {
                continue;
            }
            if (!is_string($jsonData->{$name})) {
                throw new BadRequest($name . ' must be a string');
            }
            if (\ESN\Utils\XmlText::containsIllegalCharacters($jsonData->{$name})) {
                throw new BadRequest($name . ' contains characters not allowed in XML');
            }
        }
    }

    private function statusCodeFromUpdateResult($result): int {
        foreach ($result as $code) {
            if ((int)$code > 299) {
                return (int)$code;
            }
        }

        return 204;
    }

    private function getContacts($request, $response, $nodePath, $node) {
        $queryParams = $request->getQueryParameters();
        if (isset($queryParams['email'])) {
            return $this->getContactsByEmail($request, $nodePath, $node, $queryParams);
        }
        if ($this->isCursorPaginated($queryParams)) {
            return $this->getCursorPaginatedContacts($nodePath, $node, $queryParams);
        }

        $offset = $this->nonNegativeIntegerParameter($queryParams, 'offset');
        $limit = $this->nonNegativeIntegerParameter($queryParams, 'limit');
        $search = isset($queryParams['search']) ? $queryParams['search'] : null;
        // An empty sort (`sort=`) is no sort, as it always was.
        $sort = isset($queryParams['sort']) && $queryParams['sort'] !== '' ? $queryParams['sort'] : null;
        // The sort names a stored field: only the full name, email and _id ones are meant to be sorted on.
        if ($sort !== null && !in_array($sort, ContactSort::OFFSET_LISTING_SORTS, true)) {
            throw new BadRequest('sort must be fn, email or _id');
        }
        $modifiedBefore = isset($queryParams['modifiedBefore']) ? (int)$queryParams['modifiedBefore'] : 0;

        $filters = null;
        if ($modifiedBefore > 0) {
            $filters = [
                'modifiedBefore' => $modifiedBefore
            ];
        }
        if (!($search === null)) {
            if (!is_string($search) || !mb_check_encoding($search, 'UTF-8')) {
                throw new BadRequest('search must be a UTF-8 string');
            }
            if (!ContactFilters::isSearchLongEnough($search)) {
                return [200, $this->contactsResult($request, $nodePath, $node, [])];
            }
            $filters = [
                'search' => $search
            ];
        }

        $cards = $node->getChildren($offset, $limit, $sort, $filters);
        $count = $node->getChildCount();

        $result = $this->contactsResult($request, $nodePath, $node, $cards);

        if ($limit > 0 && ($offset + $limit < $count)) {
            $queryParams['offset'] = $offset + $limit;
            $href = $result['_links']['self']['href'] . '?' . http_build_query($queryParams);
            $result['_links']['next'] = [ 'href' => $href ];
        }

        return [200, $result];
    }

    /**
     * Lists all the contacts of an address book holding the given email in any of their EMAIL properties, ignoring
     * case and a leading `mailto:`. A lookup rather than a listing: it is neither paginated, sorted nor filtered
     * otherwise.
     */
    private function getContactsByEmail($request, $nodePath, $node, array $queryParams) {
        foreach (['offset', 'limit', ContactSort::PARAMETER, SortOrder::PARAMETER, 'search', 'after', 'modifiedBefore'] as $name) {
            if (isset($queryParams[$name])) {
                throw new BadRequest('email cannot be used with offset, limit, sort, order, search, after or modifiedBefore');
            }
        }

        $email = $queryParams['email'];
        if (!is_string($email) || !mb_check_encoding($email, 'UTF-8') || ContactEmails::normalize($email) === '') {
            throw new BadRequest('email must be a non-empty UTF-8 string');
        }

        $cards = $node->getChildren(0, 0, null, [ 'email' => trim($email) ]);

        return [200, $this->contactsResult($request, $nodePath, $node, $cards)];
    }

    /**
     * JSON listing of the given cards of an address book, see getContacts.
     */
    private function contactsResult($request, $nodePath, $node, array $cards): array {
        $items = [];
        $baseUri = $this->server->getBaseUri();
        foreach ($cards as $card) {
            $vobj = VObject\Reader::read($card->get());
            $cardItem = [
                '_links' => [
                  'self' => [ 'href' =>  $baseUri . \Sabre\HTTP\encodePath($nodePath . '/' . $card->getName()) ]
                ],
                'etag' => $card->getETag(),
                'data' => $vobj->jsonSerialize()
            ];
            $items[] = $cardItem;
        }

        return [
            '_links' => [
                'self' => [ 'href' => $baseUri . $request->getPath() . '.json' ]
            ],
            'dav:syncToken' => $node->getSyncToken(),
            '_embedded' => [ 'dav:item' => $items ]
        ];
    }

    /**
     * Validates an optional non-negative integer query parameter of an offset paginated contact listing, 0 when absent.
     */
    private function nonNegativeIntegerParameter(array $queryParams, string $name): int {
        $value = Utils::getArrayValue($queryParams, $name, '0');
        if (!is_string($value) || !ctype_digit($value)) {
            throw new BadRequest($name . ' must be a non-negative integer');
        }

        return (int)$value;
    }

    /**
     * Lists the contacts of all the address books of a home (own ones, delegated and subscribed ones, and
     * optionally the domain members and domain address books), sorted by full name or email and paginated with an opaque
     * 'after' cursor returned as 'next'. Selecting the address books and reading the contacts is up to the home.
     */
    private function getAggregatedContacts($nodePath, AddressBookHome $node, array $queryParams) {
        // The virtual /contacts path has no DAV node; check the real address book home.
        $this->server->getPlugin('acl')->checkPrivileges('addressbooks/' . $node->getName(), '{DAV:}read');
        if ($node->getOwner() !== $this->currentUser && $this->authTenant?->tenantType !== TenantType::Technical) {
            throw new Forbidden('Only the owner of an address book home can list its contacts');
        }

        if (isset($queryParams['email'])) {
            return $this->getAggregatedContactsByEmail($nodePath, $node, $queryParams);
        }

        $sort = $this->contactsPageSort($queryParams);
        $order = $this->contactsPageOrder($queryParams);
        $page = $node->getContactsPage(
            ContactSources::fromQueryParameters($queryParams),
            $this->contactsPageLimit($queryParams),
            $this->afterCursor($queryParams, $order, $sort),
            $this->canReadContactSource(...),
            $order,
            $sort
        );

        return [200, $this->contactsPageResult($nodePath, $page)];
    }

    /**
     * Lists the contacts of the address books of getAggregatedContacts holding the given email in any of their EMAIL
     * properties, ignoring case and a leading `mailto:`. A lookup rather than a listing: it is neither paginated nor
     * sorted.
     */
    private function getAggregatedContactsByEmail($nodePath, AddressBookHome $node, array $queryParams) {
        foreach (['limit', 'after', ContactSort::PARAMETER, SortOrder::PARAMETER] as $name) {
            if (isset($queryParams[$name])) {
                throw new BadRequest('email cannot be used with limit, after, sort or order');
            }
        }

        $email = $queryParams['email'];
        if (!is_string($email) || !mb_check_encoding($email, 'UTF-8') || ContactEmails::normalize($email) === '') {
            throw new BadRequest('email must be a non-empty UTF-8 string');
        }

        $items = $node->getContactsByEmail(ContactSources::fromQueryParameters($queryParams), trim($email), $this->canReadContactSource(...));

        return [200, $this->contactsPageResult($nodePath, [ 'items' => $items, 'next' => null ])];
    }

    private function canReadContactSource(string $path): bool {
        try {
            $book = $this->server->tree->getNodeForPath($path);
        } catch (DAV\Exception\NotFound $e) {
            return false;
        }

        $acl = $this->server->getPlugin('acl');
        if ($book instanceof Group\GroupAddressBook) {
            $user = $acl->getCurrentUserPrincipal();
            $isMember = Utils::isUserPrincipal($user) && in_array($book->getOwner(), $acl->getPrincipalMembership($user), true);
            $book = $book->forMemberPrivilegeCheck($isMember ? $user : null);
        }

        return in_array('{DAV:}read', $acl->getCurrentUserPrivilegeSet($book), true);
    }

    /**
     * Whether the contacts of an address book are listed sorted by full name or email and paginated with the opaque 'after'
     * cursor of getAggregatedContacts rather than with an offset: when an 'after' cursor is given, or for the first
     * page of a 'sort=fn|email' listing without offset nor filter.
     */
    private function isCursorPaginated(array $queryParams): bool {
        $offsetOrFilters = isset($queryParams['offset']) || isset($queryParams['search']) || isset($queryParams['modifiedBefore']);

        if (isset($queryParams['after'])) {
            if ($offsetOrFilters) {
                throw new BadRequest('after cannot be used with offset, search or modifiedBefore');
            }

            return true;
        }

        return in_array(Utils::getArrayValue($queryParams, ContactSort::PARAMETER), [ContactSort::FN, ContactSort::EMAIL], true) && !$offsetOrFilters;
    }

    /**
     * Lists the contacts of one address book (own, delegated, subscribed or domain one) sorted by full name or email, a page
     * after the 'after' cursor returned as 'next'.
     */
    private function getCursorPaginatedContacts($nodePath, IContactsPageAddressBook $node, array $queryParams) {
        $sort = $this->contactsPageSort($queryParams);

        $order = $this->contactsPageOrder($queryParams);
        $page = $node->getContactsPage($nodePath, $this->contactsPageLimit($queryParams), $this->afterCursor($queryParams, $order, $sort), $order, $sort);

        $result = $this->contactsPageResult($nodePath, $page);
        $result['dav:syncToken'] = $node->getSyncToken();

        return [200, $result];
    }

    /**
     * Validates the page size of a contact listing paginated with a cursor.
     */
    private function contactsPageLimit(array $queryParams): int {
        $limit = Utils::getArrayValue($queryParams, 'limit', (string)self::DEFAULT_CONTACTS_PAGE_LIMIT);
        if (!is_string($limit) || !ctype_digit($limit) || (int)$limit < 1 || (int)$limit > self::MAX_CONTACTS_PAGE_LIMIT) {
            throw new BadRequest('limit must be an integer between 1 and ' . self::MAX_CONTACTS_PAGE_LIMIT);
        }

        return (int)$limit;
    }

    /**
     * Validates the sort field of a contact listing paginated with a cursor.
     */
    private function contactsPageSort(array $queryParams): string {
        $sort = Utils::getArrayValue($queryParams, ContactSort::PARAMETER, ContactSort::FN);
        if (!is_string($sort) || !isset(ContactSort::FIELDS[$sort])) {
            throw new BadRequest('sort must be fn or email');
        }

        return $sort;
    }

    /**
     * Validates the sort order of a contact listing paginated with a cursor.
     */
    private function contactsPageOrder(array $queryParams): string {
        $order = Utils::getArrayValue($queryParams, SortOrder::PARAMETER, SortOrder::ASC);
        if (is_string($order)) {
            $order = strtolower($order);
        }
        if (!in_array($order, [SortOrder::ASC, SortOrder::DESC], true)) {
            throw new BadRequest('order must be asc or desc');
        }

        return $order;
    }

    /**
     * Decodes the 'after' cursor of a contact listing paginated with a cursor in the given sort and order, null for
     * the first page.
     */
    private function afterCursor(array $queryParams, string $order, string $sort): ?array {
        $after = Utils::getArrayValue($queryParams, 'after');
        if ($after !== null && !is_string($after)) {
            throw new BadRequest('Invalid after cursor');
        }

        return ContactCursor::decode($after, $order, $sort);
    }

    /**
     * JSON listing of a page of contacts, see ContactsPage.
     */
    private function contactsPageResult($selfPath, array $page): array {
        $baseUri = $this->server->getBaseUri();
        $items = [];
        foreach ($page['items'] as $item) {
            $items[] = [
                '_links' => [
                    'self' => [ 'href' => $baseUri . \Sabre\HTTP\encodePath($item['path']) ]
                ],
                'etag' => $item['etag'],
                'data' => $this->serializeContactWithSortedEmails($item['carddata'])
            ];
        }

        $result = [
            '_links' => [
                'self' => [ 'href' => $baseUri . $selfPath . '.json' ]
            ],
            '_embedded' => [ 'dav:item' => $items ]
        ];

        // The client passes it back as 'after' to get the next page
        if ($page['next'] !== null) {
            $result['next'] = $page['next'];
        }

        return $result;
    }

    private function serializeContactWithSortedEmails(string $cardData): array {
        $vcard = VObject\Reader::read($cardData);
        $emails = [];

        // The table displays the first email: use Sabre's PREF rules, as for the stored email sort key.
        while ($email = $vcard->preferred('EMAIL')) {
            $emails[] = $email;
            $vcard->remove($email);
        }
        foreach ($emails as $email) {
            $vcard->add($email);
        }

        return $vcard->jsonSerialize();
    }

    private function assertValidId($jsonData): void {
        if (!isset($jsonData->id)) {
            throw new BadRequest('Missing id property in JSON request');
        }
        if (!is_string($jsonData->id) || $jsonData->id === '') {
            throw new BadRequest('id must be a non-empty string');
        }
    }

    private function subscriptionSourceHref($source): string {
        $href = $source->_links->self->href ?? null;
        if (!is_string($href) || $href === '') {
            throw new BadRequest('openpaas:source must be an object containing a non-empty _links.self.href string');
        }

        return $href;
    }

    private function qualifySourcePath($sourcePath) {
        if (substr($sourcePath, -5) == '.json') {
            return substr($sourcePath, 0, -5);
        }

        return $sourcePath;
    }

    private function propertyOrDefault($jsonData) {
        return function($key, $default = null) use ($jsonData) {
            return isset($jsonData->{$key}) ? $jsonData->{$key} : $default;
        };
    }
}
