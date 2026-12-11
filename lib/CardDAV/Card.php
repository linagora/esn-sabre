<?php

namespace ESN\CardDAV;

/** A contact keeps the ACL assigned by its address book when loading its vCard. */
class Card extends \Sabre\CardDAV\Card {
    private ?array $acl;

    function __construct(\Sabre\CardDAV\Backend\BackendInterface $carddavBackend, array $addressBookInfo, array $cardData) {
        parent::__construct($carddavBackend, $addressBookInfo, $cardData);

        // Keep the address book's ACL separate from the card data Sabre replaces on lazy load.
        $this->acl = $cardData['acl'] ?? null;
    }

    function getACL() {
        return $this->acl ?? parent::getACL();
    }
}
