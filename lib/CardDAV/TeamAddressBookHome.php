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
 * Team address books belong to a domain, not to its members: nobody but the
 * team principal and the technical user reads the home, members reach the
 * address book through the delegations it is shared with.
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
     * Only the owner: domain membership grants no access to a team address book.
     */
    function getACL() {
        return [
            [
                'privilege' => '{DAV:}all',
                'principal' => '{DAV:}owner',
                'protected' => true
            ]
        ];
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
