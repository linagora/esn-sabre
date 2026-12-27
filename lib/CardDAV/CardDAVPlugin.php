<?php

namespace ESN\CardDAV;

use ESN\DAV\MultiGetMissingHrefs;
use ESN\Utils\SingleDocument;

/**
 * Sabre's CardDAV plugin, with an addressbook-multiget that answers 404 for an
 * href naming no card (RFC 6352 section 8.7), see {@see MultiGetMissingHrefs},
 * and refusing a card followed by something else, see {@see SingleDocument}.
 */
class CardDAVPlugin extends \Sabre\CardDAV\Plugin {

    #[\Override]
    function propFindEarly(\Sabre\DAV\PropFind $propFind, \Sabre\DAV\INode $node) {
        // Discovery visibility is independent of the client and of display-name rewriting.
        if ($node instanceof Group\GroupAddressBook && $node->isDisabled()) {
            return false;
        }

        return parent::propFindEarly($propFind, $node);
    }

    #[\Override]
    protected function validateVCard(&$data, &$modified) {
        if (is_resource($data)) {
            $data = stream_get_contents($data);
        }
        SingleDocument::assertIn($data, 'VCARD');

        parent::validateVCard($data, $modified);
    }

    /**
     * @param \Sabre\CardDAV\Xml\Request\AddressBookMultiGetReport $report
     * @return void
     */
    function addressbookMultiGetReport($report) {
        MultiGetMissingHrefs::run($this->server, $report, function () use ($report) {
            parent::addressbookMultiGetReport($report);
        });
    }
}
