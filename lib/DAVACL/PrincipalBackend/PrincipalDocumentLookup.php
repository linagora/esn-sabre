<?php

namespace ESN\DAVACL\PrincipalBackend;

/**
 * A principal backend that remembers, for the request, the documents it reads by _id,
 * so that the other nodes resolving the same principal do not read it again.
 */
interface PrincipalDocumentLookup {

    /**
     * The whole document of the principal of type $type ('users', 'resources',
     * 'team-calendars', 'team-addressbooks' or 'domains') whose _id is $id, or null when there is none.
     * No tenant check is made: the caller enforces its own.
     */
    function findPrincipalDocument(string $type, \MongoDB\BSON\ObjectId $id);
}
