<?php

namespace ESN\CardDAV;

use Sabre\DAV;
use Sabre\DAV\MkCol;

/**
 * Home of a team address book principal (principals/team-addressbooks/{id}).
 *
 * It holds a single address book, the team address book, whose URI is the id
 * of the team address book: addressbooks/{id}/{id}. It is created on first
 * access, named after the principal.
 *
 * Team address books belong to a domain, not to its members: while it is
 * private, nobody but the team principal and the technical user reads the home,
 * members reach the address book through the delegations it is shared with.
 * Once published, the users of the domain read it and may subscribe to it.
 */
#[\AllowDynamicProperties]
class TeamAddressBookHome extends AddressBookHome {

    const TYPE = 'team';

    function getChildren() {
        return array_map(
            fn($addressBook) => new AddressBook($this->carddavBackend, $addressBook),
            $this->teamAddressBooks()
        );
    }

    function createExtendedCollection($name, MkCol $mkCol) {
        throw new DAV\Exception\Forbidden('A team address book home only holds its team address book');
    }

    /**
     * The owner, and the users of its domain once the team address book is published so that they can discover it
     * and subscribe to it: a team address book is private by default, domain membership alone grants no access.
     */
    function getACL() {
        $ownerAce = [
            'privilege' => '{DAV:}all',
            'principal' => '{DAV:}owner',
            'protected' => true
        ];
        $publishedAce = [
            'privilege' => '{DAV:}read',
            'principal' => '{DAV:}authenticated',
            'protected' => true
        ];

        return $this->isPublished() ? [$ownerAce, $publishedAce] : [$ownerAce];
    }

    private function isPublished(): bool {
        return !empty(array_filter(
            $this->carddavBackend->getAddressBooksByPrincipalAndUri([[ 'principaluri' => $this->principalUri, 'uri' => $this->getName() ]]),
            fn($addressBook) => !empty($addressBook['public_right'])
        ));
    }

    /**
     * The address books of the home, the team address book created first when it is missing.
     */
    private function teamAddressBooks(): array {
        $addressBooks = $this->carddavBackend->getAddressBooksFor($this->principalUri);
        if (in_array($this->getName(), array_column($addressBooks, 'uri'), true)) {
            return $addressBooks;
        }

        $this->carddavBackend->createAddressBookIfAbsent($this->principalUri, $this->getName(), [
            '{DAV:}displayname' => $this->principal['{DAV:}displayname'] ?? '',
            '{http://open-paas.org/contacts}type' => self::TYPE
        ]);

        return $this->carddavBackend->getAddressBooksFor($this->principalUri);
    }
}
