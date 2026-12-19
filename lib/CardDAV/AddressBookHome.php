<?php

namespace ESN\CardDAV;

use ESN\CardDAV\Subscriptions\SubscriptionSourcePath;
use ESN\DAV\SortOrder;
use ESN\DAV\UserCollectionLimit;
use ESN\DAVACL\PrincipalBackend\PrincipalDocumentLookup;
use Sabre\DAV;
use Sabre\DAV\MkCol;
use ESN\Utils\Utils;

#[\AllowDynamicProperties]
class AddressBookHome extends \Sabre\CardDAV\AddressBookHome {

    protected $principal;
    protected $sourcesOfSharedAddressBooks;

    /**
     * Reads the user owning the source of a subscription, null when none is given: no subscription then reads its
     * source.
     *
     * @var PrincipalDocumentLookup|null
     */
    private $principalDocuments;

    /**
     * Constructor
     *
     * @param Backend\BackendInterface $carddavBackend
     * @param array $principal
     * @param PrincipalDocumentLookup|null $principalDocuments
     */
    function __construct(\Sabre\CardDAV\Backend\BackendInterface $carddavBackend, $principal, ?PrincipalDocumentLookup $principalDocuments = null) {
        $this->principal = $principal;
        $this->principalDocuments = $principalDocuments;

        parent::__construct($carddavBackend, $principal['uri']);
    }

    /**
     * Returns a list of addressbooks. In contrast to the sabre version of this
     * method, the returned addressbook instance has extra methods.
     *
     * @return array
     */
    function getChildren() {
        $this->sourcesOfSharedAddressBooks = [];
        $children = [];

        $addressbooks = $this->carddavBackend->getAddressBooksForUser($this->principalUri);

        foreach($addressbooks as $addressbook) {
            $children[] = new \ESN\CardDAV\AddressBook($this->carddavBackend, $addressbook);
        }

        // If the backend supports subscriptions, we'll add those as well
        if ($this->carddavBackend instanceof Backend\SubscriptionSupport) {
            $children = $this->updateChildrenWithSubscriptionAddressBooks($children);
        }

        // If the backend supports shared address books, we'll add those as well
        if ($this->carddavBackend instanceof Backend\SharingSupport) {
            $children = $this->updateChildrenWithSharedAddressBooks($children);
        }

        // Remove children that are shared by group address books
        if (isset($this->principal['groupPrincipals'])) {
            $children = $this->removeChildrenSharedByGroupAddressBooks($children);
        }

        return $children;
    }

    /**
     * Creates a new address book.
     *
     * @param string $name
     * @param MkCol $mkCol
     * @throws DAV\Exception\InvalidResourceType
     * @return void
     */
    function createExtendedCollection($name, MkCol $mkCol) {
        $isAddressBook = false;
        $isSubscription = false;

        foreach ($mkCol->getResourceType() as $rt) {
            switch ($rt) {
                case '{DAV:}collection' :
                    // ignore
                    break;
                case '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook' :
                    $isAddressBook = true;
                    break;
                case '{http://open-paas.org/contacts}subscribed' :
                    $isSubscription = true;
                    break;
                default :
                    throw new DAV\Exception\InvalidResourceType('Unknown resourceType: ' . $rt);
            }
        }

        $properties = $mkCol->getRemainingValues();
        $mkCol->setRemainingResultCode(201);

        if ($isSubscription) {
            if (!$this->carddavBackend instanceof Backend\SubscriptionSupport) {
                throw new DAV\Exception\InvalidResourceType('This backend does not support subscriptions');
            }

            if ($this->holdsMaximumOfAddressBooks() && !$this->carddavBackend->hasHiddenSharedAddressBook($this->principalUri, $properties)) {
                throw $this->maximumOfAddressBooksExceeded();
            }

            $this->carddavBackend->createSubscription($this->principalUri, $name, $properties);

        } elseif ($isAddressBook) {

            if ($this->holdsMaximumOfAddressBooks()) {
                throw $this->maximumOfAddressBooksExceeded();
            }

            $this->carddavBackend->createAddressBook($this->principalUri, $name, $properties);

        } else {
            throw new DAV\Exception\InvalidResourceType('You can only create address book and subscriptions in this collection');
        }
    }

    private function holdsMaximumOfAddressBooks(): bool {
        return $this->carddavBackend instanceof Backend\Mongo && UserCollectionLimit::isReached(
            UserCollectionLimit::MAX_ADDRESS_BOOKS,
            $this->principalUri,
            fn() => $this->carddavBackend->countAddressBooksForUser($this->principalUri, $this->groupAddressBookIds())
        );
    }

    private function maximumOfAddressBooksExceeded(): DAV\Exception\Forbidden {
        return UserCollectionLimit::exceeded(UserCollectionLimit::MAX_ADDRESS_BOOKS, 'address books');
    }

    /**
     * Address books of the groups of the owner: the home does not list them when they are shared with the owner,
     * see removeChildrenSharedByGroupAddressBooks.
     *
     * @return string[]
     */
    private function groupAddressBookIds(): array {
        return array_merge(...array_map(
            fn($groupPrincipal) => array_column($this->carddavBackend->getAddressBooksFor($groupPrincipal['uri']), 'id'),
            array_values($this->principal['groupPrincipals'] ?? [])
        ));
    }

    /**
     * Allows authenticated users can list address books of a user
     */
    function getACL() {
        $acl = parent::getACL();
        $acl[] = [
            'privilege' => '{DAV:}read',
            'principal' => '{DAV:}authenticated',
            'protected' => true
        ];

        return $acl;
    }

    /**
     * One page of the contacts of the address books of this home, sorted by full name or email, read in one query.
     *
     * @param callable $canRead (string $path): bool, whether the current user can read an address book that is
     *                          not in this home (domain address book): access control stays with the caller
     * @param array|null $after cursor of the previous page decoded by ContactCursor::decode, null for the first page
     * @return array [ 'items' => [ [ 'path', 'etag', 'carddata' ], ... ], 'next' => cursor or null ]
     */
    function getContactsPage(ContactSources $sources, int $limit, ?array $after, callable $canRead, string $order = SortOrder::ASC, string $sort = ContactSort::FN): array {
        return ContactsPage::read($this->carddavBackend, $this->aggregatedAddressBookPaths($sources, $canRead), $limit, $after, $order, $sort);
    }

    /**
     * The contacts of the address books of getContactsPage holding the given email in any of their EMAIL properties,
     * ignoring case and a leading `mailto:`, read in one query.
     *
     * @return array [ [ 'path', 'etag', 'carddata' ], ... ]
     */
    function getContactsByEmail(ContactSources $sources, string $email, callable $canRead): array {
        $paths = $this->aggregatedAddressBookPaths($sources, $canRead);

        $items = [];
        foreach ($this->carddavBackend->getCardsOfAddressBooksByEmail(array_keys($paths), $email) as $card) {
            $items[] = [
                'path' => $paths[$card['addressbookid']] . '/' . $card['uri'],
                'etag' => $card['etag'],
                'carddata' => $card['carddata']
            ];
        }

        return $items;
    }

    /**
     * DAV paths through which the owner reads the address books listed together, keyed by address book id.
     *
     * Own address books come first, then accepted delegations, subscriptions and domain address books: an address
     * book reached several ways keeps the first one, array union keeping the left entry.
     */
    private function aggregatedAddressBookPaths(ContactSources $sources, callable $canRead): array {
        $paths = [];
        foreach ($this->carddavBackend->getAddressBooksFor($this->principalUri) as $addressBook) {
            $paths[$addressBook['id']] = $this->homePath($addressBook['uri']);
        }

        if ($sources->delegations) {
            $paths += $this->delegatedAddressBookPaths($canRead);
        }

        // Subscriptions and domain address books are only known by principaluri + uri, while cards reference
        // their address book id: they are resolved to ids with a single query.
        $toResolve = array_merge(
            $sources->subscriptions ? $this->subscribedAddressBooks() : [],
            $this->domainAddressBooks($sources, $canRead)
        );

        return $paths + $this->resolveAddressBookPaths($toResolve);
    }

    private function delegatedAddressBookPaths(callable $canRead): array {
        $paths = [];
        foreach ($this->carddavBackend->getSharedAddressBookSourcesForUser($this->principalUri) as $share) {
            // Pending or declined delegations do not give access to the contacts
            if ($share['share_invitestatus'] !== \ESN\DAV\Sharing\Plugin::INVITE_ACCEPTED) {
                continue;
            }

            // Delegated user and team address books are read through their copy in this home
            if (Utils::isUserPrincipal($share['source_principaluri']) || Utils::isTeamAddressBookPrincipal($share['source_principaluri'])) {
                $paths[$share['addressbookid']] ??= $this->homePath($share['uri']);
                continue;
            }

            // Disabled group address books are left out, as from getChildren and the domainContacts source
            if ($share['source_state'] === 'disabled') {
                continue;
            }

            // Delegated group address books are not exposed in this home (see removeChildrenSharedByGroupAddressBooks),
            // they are read directly
            $path = $this->directPath($share['source_principaluri'], $share['source_uri']);
            if ($share['source_uri'] === Backend\Esn::DOMAIN_MEMBERS_URI && !$canRead($path)) {
                continue;
            }
            $paths[$share['addressbookid']] ??= $path;
        }

        return $paths;
    }

    /**
     * Source address books of the subscriptions, as principaluri + uri + path, not resolved to ids.
     */
    private function subscribedAddressBooks(): array {
        $addressBooks = [];
        foreach ($this->carddavBackend->getSubscriptionsForUser($this->principalUri) as $subscription) {
            $source = SubscriptionSourcePath::parse($subscription['source']);
            $ownerPrincipalUri = $this->sourceOwnerPrincipalUri($source);
            if ($ownerPrincipalUri === null) {
                continue;
            }

            $addressBooks[] = [
                'principaluri' => $ownerPrincipalUri,
                'uri' => $source->uri,
                'path' => $this->homePath($subscription['uri']),
                // Unpublishing deletes the subscriptions, this also leaves out the ones it missed
                'published' => true
            ];
        }

        return $addressBooks;
    }

    /**
     * Address books of the domain of the owner listed with its contacts, as principaluri + uri + path: the domain
     * members one, and the domain address book when the current user can read it.
     */
    private function domainAddressBooks(ContactSources $sources, callable $canRead): array {
        $domainPrincipalUri = $this->getDomainPrincipalUri();
        if ($domainPrincipalUri === null) {
            return [];
        }

        $addressBooks = [];
        if ($sources->domainMembers) {
            $addressBooks[] = $this->domainAddressBook($domainPrincipalUri, Backend\Esn::DOMAIN_MEMBERS_URI);
        }

        if ($sources->domainContacts && $this->hasEnabledDomainAddressBook($domainPrincipalUri)) {
            $addressBooks[] = $this->domainAddressBook($domainPrincipalUri, Backend\Esn::DOMAIN_ADDRESS_BOOK_URI);
        }

        return array_values(array_filter($addressBooks, fn($addressBook) => $canRead($addressBook['path'])));
    }

    private function domainAddressBook($domainPrincipalUri, $uri): array {
        return [ 'principaluri' => $domainPrincipalUri, 'uri' => $uri, 'path' => $this->directPath($domainPrincipalUri, $uri) ];
    }

    private function hasEnabledDomainAddressBook($domainPrincipalUri): bool {
        foreach ($this->carddavBackend->getAddressBooksFor($domainPrincipalUri) as $addressBook) {
            if ($addressBook['uri'] === Backend\Esn::DOMAIN_ADDRESS_BOOK_URI) {
                return ($addressBook['{http://open-paas.org/contacts}state'] ?? '') !== 'disabled';
            }
        }

        return false;
    }

    /**
     * Paths of address books known by principaluri + uri, keyed by id. When several resolve to the same address
     * book the first one wins; those that no longer exist (deleted source), or are no longer published when they
     * must be ('published' => true), are left out.
     */
    private function resolveAddressBookPaths(array $addressBooks): array {
        $found = [];
        foreach ($this->carddavBackend->getAddressBooksByPrincipalAndUri($addressBooks) as $row) {
            $found[$row['principaluri'] . '/' . $row['uri']] = $row;
        }

        $paths = [];
        foreach ($addressBooks as $addressBook) {
            $row = $found[$addressBook['principaluri'] . '/' . $addressBook['uri']] ?? null;
            if ($row === null || (($addressBook['published'] ?? false) && empty($row['public_right']))) {
                continue;
            }

            $paths[$row['id']] ??= $addressBook['path'];
        }

        return $paths;
    }

    /**
     * Path of a node of this home.
     */
    private function homePath($uri): string {
        return \Sabre\CardDAV\Plugin::ADDRESSBOOK_ROOT . '/' . $this->getName() . '/' . $uri;
    }

    /**
     * Path of an address book in the home of its owner, used for address books of groups (domains) which are
     * reached directly, like in Plugin::getAddressBookDetail.
     */
    private function directPath($ownerPrincipalUri, $uri): string {
        return \Sabre\CardDAV\Plugin::ADDRESSBOOK_ROOT . '/' . basename($ownerPrincipalUri) . '/' . $uri;
    }

    /**
     * Principal uri of the domain the owner of this home belongs to, null when there is none.
     */
    function getDomainPrincipalUri() {
        foreach ($this->principal['groupPrincipals'] ?? [] as $groupPrincipal) {
            if (strpos($groupPrincipal['uri'], 'principals/domains/') === 0) {
                return $groupPrincipal['uri'];
            }
        }

        return null;
    }

    protected function updateChildrenWithSubscriptionAddressBooks($children) {
        foreach ($this->carddavBackend->getSubscriptionsForUser($this->principalUri) as $subscription) {
            $children[] = new \ESN\CardDAV\Subscriptions\Subscription(
                $this->carddavBackend,
                $subscription,
                $this->sourceOwnerPrincipalUri(SubscriptionSourcePath::parse($subscription['source']))
            );
        }

        return $children;
    }

    /**
     * Principal uri of the owner of the source of a subscription, a user or a team address book, when it belongs to
     * a domain of the owner of this home; null otherwise.
     *
     * Publishing an address book makes it readable by the users of the domain of its owner: subscribing to an address
     * book of another domain is refused, but a subscription stored before the domains were isolated, or whose source
     * owner changed domain since, must not keep reading across them.
     */
    private function sourceOwnerPrincipalUri(?SubscriptionSourcePath $source): ?string {
        if ($source === null || $this->principalDocuments === null) {
            return null;
        }

        try {
            $ownerId = new \MongoDB\BSON\ObjectId($source->ownerId);
        } catch (\MongoDB\Driver\Exception\InvalidArgumentException $e) {
            return null;
        }

        $user = $this->principalDocuments->findPrincipalDocument('users', $ownerId);
        if ($user === null) {
            $teamAddressBook = $this->principalDocuments->findPrincipalDocument('team-addressbooks', $ownerId);
            $teamDomain = isset($teamAddressBook['domainId']) ? 'principals/domains/' . (string) $teamAddressBook['domainId'] : null;

            return in_array($teamDomain, $this->ownerDomainPrincipalUris(), true) ? Utils::TEAM_ADDRESS_BOOKS_PREFIX . $ownerId : null;
        }

        $userDomains = array_map(
            fn($domain) => 'principals/domains/' . (string) $domain['domain_id'],
            array_filter((array) ($user['domains'] ?? []), fn($domain) => isset($domain['domain_id']))
        );

        return !empty(array_intersect($userDomains, $this->ownerDomainPrincipalUris())) ? SubscriptionSourcePath::USERS_PREFIX . $ownerId : null;
    }

    /**
     * @return string[]
     */
    private function ownerDomainPrincipalUris(): array {
        return array_values(array_filter(
            array_column($this->principal['groupPrincipals'] ?? [], 'uri'),
            fn($uri) => strpos($uri, 'principals/domains/') === 0
        ));
    }

    protected function updateChildrenWithSharedAddressBooks($children) {
        foreach ($this->carddavBackend->getSharedAddressBooksForUser($this->principalUri) as $sharedAddressBook) {
            $sharedAddressBookInstance = new Sharing\SharedAddressBook($this->carddavBackend, $sharedAddressBook);

            $this->sourcesOfSharedAddressBooks[(string)$sharedAddressBook['addressbookid']] = $sharedAddressBookInstance;

            $children[] = $sharedAddressBookInstance;
        }

        return $children;
    }

    protected function removeChildrenSharedByGroupAddressBooks($children) {
        foreach ($this->principal['groupPrincipals'] as $groupPrincipal) {
            foreach ($this->carddavBackend->getAddressBooksFor($groupPrincipal['uri']) as $addressBook) {
                if (isset($this->sourcesOfSharedAddressBooks[(string)$addressBook['id']])) {
                    $index = array_search($this->sourcesOfSharedAddressBooks[(string)$addressBook['id']], $children, true);

                    // Already removed when the owner holds the same group twice
                    if ($index !== false) {
                        array_splice($children, $index, 1);
                    }
                }
            }
        }

        return $children;
    }
}
