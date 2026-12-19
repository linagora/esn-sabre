<?php

namespace ESN\CardDAV\Backend;

use Sabre\Event\EventEmitter;
use ESN\DAV\ChangeLog\ChangeLog;
use ESN\DAV\Sharing\Plugin as SPlugin;
use ESN\DAV\SortOrder;
use ESN\CardDAV\ContactEmails;
use ESN\CardDAV\ContactFilters;
use ESN\CardDAV\ContactSort;
use ESN\CardDAV\Subscriptions\SubscriptionSourcePath;
use ESN\Utils\Utils;

#[\AllowDynamicProperties]
class Mongo extends \Sabre\CardDAV\Backend\AbstractBackend implements
    \Sabre\CardDAV\Backend\SyncSupport,
    SubscriptionSupport,
    SharingSupport,
    GroupSupport {

    protected $db;
    protected $eventEmitter;

    public $addressBooksTableName = 'addressbooks';
    public $sharedAddressBooksTableName = 'sharedaddressbooks';
    public $cardsTableName = 'cards';
    public $addressBookChangesTableName = 'addressbookchanges';
    public $addressBookSubscriptionsTableName = 'addressbooksubscriptions';
    public $CharAPI;

    const TEXT_PROPERTIES = [
        '{DAV:}displayname',
        '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description'
    ];

    public $subscriptionPropertyMap = [
        '{DAV:}displayname' => 'displayname',
        '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' => 'description'
    ];
    public $sharedAddressBookPropertyMap = [
        '{DAV:}displayname' => 'displayname',
        '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' => 'description'
    ];

    public $PUBLIC_RIGHTS = [
        '{DAV:}all',
        '{DAV:}read',
        '{DAV:}write'
    ];

    // Maximum number of URIs per query of a multi-get, so that a request carrying thousands of hrefs does not turn
    // into a single query that could hit the database timeout
    const MULTIGET_BATCH_SIZE = 512;

    // Order of contacts sorted by full name: English, ignoring accents and case (strength 1). The cards index on
    // fn_sort is built with it and only serves queries using the very same collation.
    const CONTACT_SORT_COLLATION = [ 'locale' => 'en', 'strength' => 1 ];

    const MINIMAL_ADDRESSBOOK_FIELDS = [
        '_id' => 1,
        'principaluri' => 1,
        'uri' => 1
    ];

    const ADDRESSBOOK_FIELDS = [
        '_id' => 1,
        'uri' => 1,
        'displayname' => 1,
        'principaluri' => 1,
        'privilege' => 1,
        'acl' => 1,
        'type' => 1,
        'state' => 1,
        'description' => 1,
        'synctoken' => 1
    ];

    function __construct(\MongoDB\Database $db) {
        $this->db = $db;
        $this->eventEmitter = new EventEmitter();
        $this->CharAPI = new \ESN\Utils\CharAPI();
    }

    function getEventEmitter() {
        return $this->eventEmitter;
    }

    function getAddressBooksForUser($principalUri) {
        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $query = [ 'principaluri' => $principalUri ];
        $addressBooks = [];

        // Served by the { principaluri, uri } index
        foreach ($collection->find($query, [ 'projection' => self::ADDRESSBOOK_FIELDS, 'sort' => [ 'uri' => 1 ] ]) as $row) {
            $addressBooks[] = $this->toAddressBookInfo($row);
        }

        return $addressBooks;
    }

    /**
     * The address book of a principal with a given uri, null when it does not exist. Unlike getAddressBooksForUser
     * in ESN\CardDAV\Backend\Esn, it never provisions the default address books of the principal.
     *
     * @return array|null
     */
    function getAddressBook($principalUri, $uri) {
        $collection = $this->db->selectCollection($this->addressBooksTableName);
        // Served by the { principaluri, uri } index
        $row = $collection->findOne([ 'principaluri' => $principalUri, 'uri' => $uri ], [ 'projection' => self::ADDRESSBOOK_FIELDS ]);

        return $row ? $this->toAddressBookInfo($row) : null;
    }

    private function toAddressBookInfo($row) {
        return [
            'id'  => (string)$row['_id'],
            'uri' => $row['uri'],
            'principaluri' => $row['principaluri'],
            'acl' => $this->getValue($row, 'acl'),
            '{DAV:}displayname' => $this->getTextValue($row, 'displayname'),
            '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' => $this->getTextValue($row, 'description'),
            '{DAV:}acl' => $this->getValue($row, 'privilege', ['dav:read', 'dav:write']),
            '{http://open-paas.org/contacts}type' => $this->getValue($row, 'type', ''),
            '{http://open-paas.org/contacts}state' => $this->getValue($row, 'state', ''),
            '{http://calendarserver.org/ns/}getctag' => $row['synctoken'],
            '{http://sabredav.org/ns}sync-token' => $this->getValue($row, 'synctoken', '0'),
        ];
    }

    /**
     * The number of address books a user owns, subscribed to, or received from another user whatever the status of
     * the invite. The shares the user removed are left out, as in getSharedAddressBooksForUser.
     *
     * @param string[] $ignoredSourceIds address books whose shares are not counted
     */
    function countAddressBooksForUser(string $principalUri, array $ignoredSourceIds = []): int {
        $owned = [ 'principaluri' => $principalUri ];
        $shared = $this->visibleSharedAddressBooksQuery($principalUri);
        if ($ignoredSourceIds) {
            $shared['addressbookid'] = [ '$nin' => array_map(fn($id) => new \MongoDB\BSON\ObjectId($id), $ignoredSourceIds) ];
        }

        return $this->db->selectCollection($this->addressBooksTableName)->countDocuments($owned)
            + $this->db->selectCollection($this->addressBookSubscriptionsTableName)->countDocuments($owned)
            + $this->db->selectCollection($this->sharedAddressBooksTableName)->countDocuments($shared);
    }

    private function visibleSharedAddressBooksQuery($principalUri): array {
        return [ 'principaluri' => $principalUri, 'hidden' => [ '$ne' => true ] ];
    }

    function addressBookExists($principalUri, $uri) {
        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $projection = [
            '_id' => 1,
            'uri' => 1
        ];
        $query = [ 'principaluri' => $principalUri, 'uri' => $uri];
        $doc = $collection->findOne($query, [ 'projection' => $projection ]);

        return !empty($doc);
    }

    function updateAddressBook($addressBookId, \Sabre\DAV\PropPatch $propPatch) {
        $supportedProperties = [
            '{DAV:}displayname',
            '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description',
            '{DAV:}acl',
            '{http://open-paas.org/contacts}state'
        ];

        $propPatch->handle($supportedProperties, function($mutations) use ($addressBookId) {
            if ($invalid = $this->nonTextResultCodes($mutations)) {
                return $invalid;
            }

            $updates = [];
            foreach($mutations as $property=>$newValue) {

                switch($property) {
                    case '{DAV:}displayname' :
                        $updates['displayname'] = $newValue;
                        break;
                    case '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' :
                        $updates['description'] = $newValue;
                        break;
                    case '{DAV:}acl' :
                        $updates['privilege'] = $newValue;
                        break;
                    case '{http://open-paas.org/contacts}state' :
                        $updates['state'] = $newValue;
                        break;
                }
            }

            $collection = $this->db->selectCollection($this->addressBooksTableName);
            $updatedAddressBook = $collection->findOneAndUpdate(
                [
                    '_id'  => new \MongoDB\BSON\ObjectId($addressBookId)
                ],
                [
                    '$set' => $updates
                ],
                [
                    'projection' => [ 'principaluri' => 1, 'uri' => 1, 'displayname' => 1 ],
                    'returnDocument' => \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_BEFORE
                ]
            );

            if (array_key_exists('displayname', $updates)) {
                $this->updateSharedDisplayNamesStillMatchingSource($addressBookId, $updatedAddressBook['displayname'] ?? null, $updates['displayname']);
            }

            $this->eventEmitter->emit('sabre:addressBookUpdated', [
                [
                    'path' => $this->buildAddressBookPath($updatedAddressBook['principaluri'], $updatedAddressBook['uri'])
                ]
            ]);
            $this->addChange($addressBookId, "", 2);

            return true;
        });
    }

    private function updateSharedDisplayNamesStillMatchingSource($addressBookId, $oldDisplayName, $newDisplayName) {
        if ($oldDisplayName === $newDisplayName) {
            return;
        }

        try {
            // Delegated copies whose name differs from the source's previous name were customized by the delegate
            $this->db->selectCollection($this->sharedAddressBooksTableName)->updateMany(
                [
                    'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId),
                    'displayname' => $oldDisplayName
                ],
                [
                    '$set' => [ 'displayname' => $newDisplayName ]
                ]
            );
        } catch (\Throwable $e) {
            error_log('Failed to propagate address book displayname to shared address books for address book ' . $addressBookId . ': ' . $e->getMessage());
        }
    }

    function createAddressBook($principalUri, $uri, array $properties) {
        $modified = $this->upsertAddressBook($principalUri, $uri, [
            '$set' => $this->newAddressBookValues($principalUri, $uri, $properties)
        ], \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER);

        $this->emitAddressBookCreated($principalUri, $uri);

        return (string) $modified['_id'];
    }

    /**
     * Creates the address book unless the principal already holds one with
     * this URI, in which case it is left untouched (sync token included).
     *
     * @param string $principalUri
     * @param string $uri
     * @param array $properties of the address book when it is created
     * @return void
     */
    function createAddressBookIfAbsent($principalUri, $uri, array $properties = []) {
        $previous = $this->upsertAddressBook($principalUri, $uri, [
            '$setOnInsert' => $this->newAddressBookValues($principalUri, $uri, $properties)
        ], \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_BEFORE);

        if ($previous === null) {
            $this->emitAddressBookCreated($principalUri, $uri);
        }
    }

    private function upsertAddressBook($principalUri, $uri, array $update, $returnDocument) {
        return $this->db->selectCollection($this->addressBooksTableName)->findOneAndUpdate(
            [ 'principaluri' => $principalUri, 'uri' => $uri ],
            $update,
            [ 'projection' => [ '_id' => 1 ], 'upsert' => true, 'returnDocument' => $returnDocument ]
        );
    }

    private function newAddressBookValues($principalUri, $uri, array $properties) {
        $values = [
            'synctoken' => 1,
            'displayname' => '',
            'description' => '',
            'privilege' => ['dav:read', 'dav:write'],
            'principaluri' => $principalUri,
            'type' => '',
            'state' => '',
            'uri' => $uri,
        ];

        $this->assertTextValues($properties);

        foreach($properties as $property=>$newValue) {

            switch($property) {
                case '{DAV:}displayname' :
                    $values['displayname'] = $newValue;
                    break;
                case '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' :
                    $values['description'] = $newValue;
                    break;
                case '{DAV:}acl' :
                    $values['privilege'] = $newValue;
                    break;
                case '{http://open-paas.org/contacts}type' :
                    $values['type'] = $newValue;
                    break;
                case '{http://open-paas.org/contacts}state' :
                    $values['state'] = $newValue;
                    break;
                default :
                    throw new \Sabre\DAV\Exception\BadRequest('Unknown property: ' . $property);
            }

        }

        return $values;
    }

    private function emitAddressBookCreated($principalUri, $uri) {
        $this->eventEmitter->emit('sabre:addressBookCreated', [
            [
                'principaluri' => $principalUri,
                'path' => $this->buildAddressBookPath($principalUri, $uri)
            ]
        ]);
    }

    function deleteAddressBook($addressBookId) {
        $mongoId = new \MongoDB\BSON\ObjectId($addressBookId);

        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $query = [ '_id' => $mongoId ];
        $addressBook = $collection->findOne($query);
        $collection->deleteMany([ '_id' => $mongoId ]);

        $this->eventEmitter->emit('sabre:addressBookDeleted', [
            [
                'addressbookid' => $addressBook['_id'],
                'principaluri' => $addressBook['principaluri'],
                'path' => $this->buildAddressBookPath($addressBook['principaluri'], $addressBook['uri'])
            ]
        ]);

        $collection = $this->db->selectCollection($this->cardsTableName);
        $collection->deleteMany([ 'addressbookid' => $mongoId ]);

        $this->deleteSubscriptions($addressBook['principaluri'], $addressBook['uri']);

        $collection = $this->db->selectCollection($this->addressBookChangesTableName);
        $collection->deleteMany([ 'addressbookid' => $mongoId ]);
    }

    private function buildAddressBookPath($principalUri, $addressBookUri) {
        $uriExploded = explode('/', $principalUri);

        return 'addressbooks/' . $uriExploded[2] . '/' . $addressBookUri;
    }

    function getCards($addressBookId, $offset = 0, $limit = 0, $sort = null, $filters = null) {
        $projection = [
            '_id' => 1,
            'uri' => 1,
            'lastmodified' => 1,
            'etag' => 1,
            'size' => 1
        ];
        $query = ContactFilters::query((string)$addressBookId, $filters);
        $collection = $this->db->selectCollection($this->cardsTableName);
        $cards = [];

        $options = [
            'projection' => $projection,
            'skip' => (int) $offset
        ];
        if ($limit > 0) $options['limit'] = (int) $limit;
        // Matching an email ignores case through the collation of the emails index
        if (isset($filters['email'])) $options['collation'] = self::CONTACT_SORT_COLLATION;
        if ($sort === ContactSort::EMAIL) {
            $sort = ContactSort::FIELDS[ContactSort::EMAIL];
            $options['collation'] = self::CONTACT_SORT_COLLATION;
        }
        // Equal sort values need a unique tie-breaker for stable skip/limit pages.
        if ($sort != null) $options['sort'] = [ $sort => 1, '_id' => 1 ];

        $cardscursor = $collection->find($query, $options);

        foreach ($cardscursor as $card) {
            $card = $card->getArrayCopy();

            $card['id'] = (string)$card['_id'];
            unset($card['_id']);
            $cards[] = $card;
        }
        return $cards;
    }

    /**
     * Address books matching principaluri + uri pairs, read in one query whatever their number. Pairs matching no
     * address book are left out.
     *
     * @return array [ [ 'id', 'principaluri', 'uri' ], ... ]
     */
    function getAddressBooksByPrincipalAndUri(array $addressBooks) {
        if (!$addressBooks) {
            return [];
        }

        $or = array_map(fn($addressBook) => [ 'principaluri' => $addressBook['principaluri'], 'uri' => $addressBook['uri'] ], $addressBooks);
        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $found = [];
        // Served by the { principaluri, uri } index
        $projection = self::MINIMAL_ADDRESSBOOK_FIELDS + [ 'public_right' => 1 ];
        foreach ($collection->find([ '$or' => array_values($or) ], [ 'projection' => $projection ]) as $row) {
            $found[] = [
                'id' => (string)$row['_id'],
                'principaluri' => $row['principaluri'],
                'uri' => $row['uri'],
                'public_right' => $row['public_right'] ?? null
            ];
        }

        return $found;
    }

    /**
     * Address books shared with a principal along with their source address book, read in two queries whatever
     * their number, unlike getSharedAddressBooksForUser. Shares whose source no longer exists are left out.
     *
     * @return array [ [ 'uri', 'share_invitestatus', 'addressbookid', 'source_principaluri', 'source_uri', 'source_state' ], ... ]
     */
    function getSharedAddressBookSourcesForUser($principalUri) {
        $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);
        $projection = [ 'uri' => 1, 'addressbookid' => 1, 'share_invitestatus' => 1 ];
        $shares = $collection->find($this->visibleSharedAddressBooksQuery($principalUri), [ 'projection' => $projection ])->toArray();
        if (!$shares) {
            return [];
        }

        $sources = [];
        $ids = array_map(fn($share) => $share['addressbookid'], $shares);
        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $sourceProjection = self::MINIMAL_ADDRESSBOOK_FIELDS + [ 'state' => 1 ];
        foreach ($collection->find([ '_id' => [ '$in' => $ids ] ], [ 'projection' => $sourceProjection ]) as $row) {
            $sources[(string)$row['_id']] = $row;
        }

        $result = [];
        foreach ($shares as $share) {
            $source = $sources[(string)$share['addressbookid']] ?? null;
            if ($source === null) {
                continue;
            }
            $result[] = [
                'uri' => $share['uri'],
                'share_invitestatus' => $this->getValue($share, 'share_invitestatus', SPlugin::INVITE_INVALID),
                'addressbookid' => (string)$share['addressbookid'],
                'source_principaluri' => $source['principaluri'],
                'source_uri' => $source['uri'],
                'source_state' => $this->getValue($source, 'state', '')
            ];
        }

        return $result;
    }

    /**
     * Lists the cards of several address books in one query, sorted by full name or email then _id.
     *
     * $after holds the sort value and id of the last card of the previous page: only the cards sorted
     * after it are returned, so that a page is read from the index without skipping the previous ones.
     */
    function getCardsOfAddressBooks(array $addressBookIds, $limit = 0, $after = null, string $order = SortOrder::ASC, string $sort = ContactSort::FN) {
        if (!$addressBookIds) {
            return [];
        }

        $query = [
            'addressbookid' => [ '$in' => array_map(fn($id) => new \MongoDB\BSON\ObjectId($id), array_values($addressBookIds)) ]
        ];
        $field = ContactSort::FIELDS[$sort];
        $descending = $order === SortOrder::DESC;
        $sortKeys = [ $field => $descending ? -1 : 1, '_id' => $descending ? -1 : 1 ];
        if ($after) {
            $query += ContactKeyset::cardsSortedAfter($field, $after[$field], new \MongoDB\BSON\ObjectId($after['id']), $descending);
        }

        $options = [
            'projection' => [ '_id' => 1, 'addressbookid' => 1, 'uri' => 1, 'carddata' => 1, 'etag' => 1, $field => 1 ],
            // Served by the sort index, merging scans per book. The cursor
            // conditions above compare with the same collation, so a page resumes where the previous one stopped.
            'sort' => $sortKeys,
            'collation' => self::CONTACT_SORT_COLLATION
        ];
        if ($limit > 0) $options['limit'] = (int) $limit;

        $cards = [];
        foreach ($this->db->selectCollection($this->cardsTableName)->find($query, $options) as $card) {
            $cards[] = [
                'id' => (string)$card['_id'],
                'addressbookid' => (string)$card['addressbookid'],
                'uri' => $card['uri'],
                'carddata' => $card['carddata'],
                'etag' => $card['etag'],
                // null when the card has no sort value, which MongoDB sorts before every string
                $field => $card[$field] ?? null
            ];
        }
        return $cards;
    }

    /**
     * Cards of several address books holding the given email in any of their EMAIL properties, ignoring case and a
     * leading `mailto:`, read in one query whatever their number.
     */
    function getCardsOfAddressBooksByEmail(array $addressBookIds, string $email) {
        if (!$addressBookIds) {
            return [];
        }

        $query = [
            'addressbookid' => [ '$in' => array_map(fn($id) => new \MongoDB\BSON\ObjectId($id), array_values($addressBookIds)) ]
        ] + ContactEmails::condition($email);
        $options = [
            'projection' => [ 'addressbookid' => 1, 'uri' => 1, 'carddata' => 1, 'etag' => 1 ],
            // Served by the emails index, whose collation makes the match ignore case
            'collation' => self::CONTACT_SORT_COLLATION
        ];

        $cards = [];
        foreach ($this->db->selectCollection($this->cardsTableName)->find($query, $options) as $card) {
            $cards[] = [
                'addressbookid' => (string)$card['addressbookid'],
                'uri' => $card['uri'],
                'carddata' => $card['carddata'],
                'etag' => $card['etag']
            ];
        }
        return $cards;
    }

    function getCardCount($addressBookId) {
        $query = [ 'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId) ];
        $collection = $this->db->selectCollection($this->cardsTableName);
        return $collection->countDocuments($query);
    }

    function getCard($addressBookId, $cardUri) {
        $collection = $this->db->selectCollection($this->cardsTableName);
        $projection = [
            '_id' => 1,
            'uri' => 1,
            'lastmodified' => 1,
            'carddata' => 1,
            'etag' => 1,
            'size' => 1
        ];
        $query = [ 'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId), 'uri' => $cardUri ];
        $card = $collection->findOne($query, ['projection' => $projection]);
        if ($card) {
            $card['id'] = (string) $card['_id'];
            unset($card['_id']);
            return $card;
        } else {
            return false;
        }
    }

    function getMultipleCards($addressBookId, array $uris) {
        $collection = $this->db->selectCollection($this->cardsTableName);
        $projection = [
            '_id' => 1,
            'uri' => 1,
            'lastmodified' => 1,
            'carddata' => 1,
            'etag' => 1,
            'size' => 1];
        $cards = [];
        foreach (array_chunk($uris, self::MULTIGET_BATCH_SIZE) as $batch) {
            $query = [
                'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId),
                'uri' => [ '$in' => $batch ]
            ];
            foreach ($collection->find($query, [ 'projection' => $projection ]) as $card) {
                $card = $card->getArrayCopy();

                $card['id'] = (string)$card['_id'];
                unset($card['_id']);
                $cards[] = $card;
            }
        }
        return $cards;
    }

    function createCard($addressBookId, $cardUri, $cardData) {
        $extraData = $this->getDenormalizedData($cardData);

        $collection = $this->db->selectCollection($this->cardsTableName);
        $obj = [
            'carddata' => $cardData,
            'uri' => $cardUri,
            'lastmodified' => time(),
            'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId),
            'size' => $extraData['size'],
            'etag' => $extraData['etag'],
            'fn' => $extraData['fn'],
            'fn_sort' => $extraData['fn_sort'],
            'email_sort' => $extraData['email_sort'],
            ContactEmails::FIELD => $extraData[ContactEmails::FIELD]
        ];

        $collection->insertOne($obj);
        $this->addChange($addressBookId, $cardUri, 1);

        return $extraData['etag'];
    }

    function updateCard($addressBookId, $cardUri, $cardData) {
        $extraData = $this->getDenormalizedData($cardData);
        $collection = $this->db->selectCollection($this->cardsTableName);

        $etag = '"' . md5($cardData) . '"';
        $data = [
            'carddata' => $cardData,
            'lastmodified' => time(),
            'size' => $extraData['size'],
            'etag' => $extraData['etag'],
            'fn' => $extraData['fn'],
            'fn_sort' => $extraData['fn_sort'],
            'email_sort' => $extraData['email_sort'],
            ContactEmails::FIELD => $extraData[ContactEmails::FIELD]
        ];
        $query = [ 'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId), 'uri' => $cardUri ];

        $collection->updateMany($query, [ '$set' => $data ]);
        $this->addChange($addressBookId, $cardUri, 2);

        return $extraData['etag'];
    }

    function deleteCard($addressBookId, $cardUri) {
        $query = [ 'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId), 'uri' => $cardUri ];
        $collection = $this->db->selectCollection($this->cardsTableName);
        $res = $collection->deleteOne($query, [ 'writeConcern' => new \MongoDB\Driver\WriteConcern(1)]);
        $this->addChange($addressBookId, $cardUri, 3);
        return $res->getDeletedCount() === 1;
    }

    function getChangesForAddressBook($addressBookId, $syncToken, $syncLevel, $limit = null) {
        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $res = $collection->findOne([ '_id' => new \MongoDB\BSON\ObjectId($addressBookId) ], [ 'projection' => [ 'synctoken' => 1 ] ] );

        if (!$res || is_null($res['synctoken'])) return null;
        $currentToken = $res['synctoken'];

        if ($syncToken && !\ESN\DAV\SyncToken::isIssued($syncToken, $currentToken)) return null;

        if ($syncToken) {
            $changes = $this->getChangesSince($addressBookId, $syncToken, $currentToken, $limit);

            if ($this->wereChangesPruned($addressBookId, (int) $syncToken)) {
                // Sabre answers 403 DAV:valid-sync-token: the client resyncs from scratch (RFC 6578 section 3.2)
                return null;
            }

            return $changes;
        }

        return [
            'syncToken' => $currentToken,
            'added'     => $this->getAllCardUris($addressBookId),
            'modified'  => [],
            'deleted'   => [],
        ];
    }

    private function getChangesSince($addressBookId, $syncToken, $currentToken, $limit) {
        $collection = $this->db->selectCollection($this->addressBookChangesTableName);
        $query = [
            'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId),
            'synctoken' => [ '$gte' => (int) $syncToken, '$lte' => (int) $currentToken ]
        ];

        return ChangeLog::readChangesSince(function ($pageLimit) use ($collection, $query) {
            $options = [
                'projection' => [ 'uri' => 1, 'operation' => 1, 'synctoken' => 1 ],
                'sort' => [ 'synctoken' => 1 ]
            ];
            if ($pageLimit > 0) $options['limit'] = $pageLimit;

            return $collection->find($query, $options);
        }, $limit, $currentToken);
    }

    private function getAllCardUris($addressBookId) {
        $collection = $this->db->selectCollection($this->cardsTableName);
        $query = [ 'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId) ];

        $uris = [];
        foreach ($collection->find($query, [ 'projection' => [ 'uri' => 1 ] ]) as $row) {
            $uris[] = $row['uri'];
        }

        return $uris;
    }

    /**
     * Read after the changes, see ChangeLog::wasPrunedSince().
     */
    private function wereChangesPruned($addressBookId, int $syncToken): bool {
        $addressBook = $this->db->selectCollection($this->addressBooksTableName)->findOne(
            [ '_id' => new \MongoDB\BSON\ObjectId($addressBookId) ],
            [ 'projection' => [ ChangeLog::PRUNED_SYNC_TOKEN => 1 ] ]
        );

        return ChangeLog::wasPrunedSince($addressBook, $syncToken);
    }

    function getSubscriptionsForUser($principalUri) {
        // Making fields a comma-delimited list
        $collection = $this->db->selectCollection($this->addressBookSubscriptionsTableName);
        $projection = [
            '_id' => 1,
            'displayname' => 1,
            'description' => 1,
            'uri' => 1,
            'source' => 1,
            'principaluri' => 1,
            'lastmodified' => 1,
            'privilege' => 1
        ];
        $query = [ 'principaluri' => $principalUri ];
        $res = $collection->find($query, [ 'projection' => $projection ]);

        $subscriptions = [];
        foreach ($res as $row) {
            // Get privilege field
            $privilege = $this->getValue($row, 'privilege', ['dav:read']);

            // Convert MongoDB BSONArray to PHP array if needed
            if ($privilege instanceof \MongoDB\Model\BSONArray) {
                $privilege = $privilege->getArrayCopy();
            }

            $subscription = [
                'id'           => (string)$row['_id'],
                '{DAV:}displayname' => $this->getTextValue($row, 'displayname'),
                'uri'          => $row['uri'],
                'principaluri' => $row['principaluri'],
                '{http://open-paas.org/contacts}subscription-type' => 'public',
                '{http://open-paas.org/contacts}source' => $row['source'],
                'source'       => $row['source'],
                'lastmodified' => $row['lastmodified'],
                '{DAV:}acl'    => $privilege,
                '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' => $this->getTextValue($row, 'description')
            ];

            $subscriptions[] = $subscription;
        }

        return $subscriptions;
    }

    function createSubscription($principalUri, $uri, array $properties) {
        if (!isset($properties['{http://open-paas.org/contacts}source'])) {
            throw new \Sabre\DAV\Exception\Forbidden('The {http://open-paas.org/contacts}source property is required when creating subscriptions');
        }

        $this->assertTextValues($properties);

        // Restore an unsubscribed delegation instead of creating a public subscription with weaker rights.
        $restoredId = $this->restoreHiddenSharedAddressBook($principalUri, $uri, $properties);
        if ($restoredId !== null) {
            return $restoredId;
        }

        $obj = [
            'displayname'  => '',
            'description'  => '',
            'principaluri' => $principalUri,
            'uri'          => $uri,
            'privilege' => ['dav:read'],
            'source'       => $properties['{http://open-paas.org/contacts}source']->getHref(),
            'lastmodified' => time(),
        ];

        foreach($properties as $property=>$newValue) {
            switch($property) {
                case '{DAV:}displayname' :
                    $obj['displayname'] = $newValue;
                    break;
                case '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' :
                    $obj['description'] = $newValue;
                    break;
                case '{DAV:}acl' :
                    $obj['privilege'] = $newValue;
                    break;
            }
        }

        $collection = $this->db->selectCollection($this->addressBookSubscriptionsTableName);
        $insertResult = $collection->insertOne($obj);

        $this->eventEmitter->emit('sabre:addressBookSubscriptionCreated', [
            [
                'path' => $this->buildAddressBookPath($principalUri, $uri)
            ]
        ]);

        return (string) $insertResult->getInsertedId();
    }

    private function restoreHiddenSharedAddressBook($principalUri, $uri, array $properties): ?string {
        $query = $this->hiddenSharedAddressBookQuery($principalUri, $properties);
        if ($query === null) {
            return null;
        }

        $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);
        $addressBook = $collection->findOneAndUpdate($query, [ '$set' => $this->getSharedAddressBookRestorationValues($uri, $properties) ]);
        if (!$addressBook) {
            return null;
        }

        $this->eventEmitter->emit('sabre:addressBookSubscriptionCreated', [
            [ 'path' => $this->buildAddressBookPath($principalUri, $uri) ]
        ]);
        return (string)$addressBook['_id'];
    }

    /**
     * Whether createSubscription restores a share the user removed, instead of adding a subscription.
     */
    function hasHiddenSharedAddressBook($principalUri, array $properties): bool {
        $query = $this->hiddenSharedAddressBookQuery($principalUri, $properties);

        return $query !== null
            && $this->db->selectCollection($this->sharedAddressBooksTableName)->findOne($query, [ 'projection' => [ '_id' => 1 ] ]) !== null;
    }

    /**
     * @return array|null null when the source of the subscription is not an existing address book
     */
    private function hiddenSharedAddressBookQuery($principalUri, array $properties): ?array {
        $sourcePath = ($properties['{http://open-paas.org/contacts}source'] ?? null)?->getHref() ?? '';
        if (count(explode('/', trim($sourcePath, '/'))) !== 3) {
            return null;
        }

        $source = SubscriptionSourcePath::parse($sourcePath);
        if ($source === null) {
            return null;
        }

        $addressBooks = $this->getAddressBooksByPrincipalAndUri($source->candidates());
        if (!$addressBooks) {
            return null;
        }

        return [
            'principaluri' => $principalUri,
            'addressbookid' => new \MongoDB\BSON\ObjectId($addressBooks[0]['id']),
            'share_invitestatus' => SPlugin::INVITE_ACCEPTED,
            'hidden' => true
        ];
    }

    private function getSharedAddressBookRestorationValues($uri, array $properties): array {
        $newValues = ['hidden' => false, 'uri' => $uri, 'lastmodified' => time()];
        // Omitted properties keep the subscriber's metadata; an empty string explicitly clears it.
        foreach ($this->sharedAddressBookPropertyMap as $property => $field) {
            if (isset($properties[$property])) {
                $newValues[$field] = $properties[$property];
            }
        }
        return $newValues;
    }

    function updateSubscription($subscriptionId, \Sabre\DAV\PropPatch $propPatch) {
        $supportedProperties = array_keys($this->subscriptionPropertyMap);
        $supportedProperties[] = '{http://open-paas.org/contacts}source';

        $propPatch->handle($supportedProperties, function($mutations) use ($subscriptionId) {
            if ($invalid = $this->nonTextResultCodes($mutations)) {
                return $invalid;
            }

            $newValues = [];
            $newValues['lastmodified'] = time();

            foreach($mutations as $propertyName=>$propertyValue) {
                if ($propertyName === '{http://open-paas.org/contacts}source') {
                    $newValues['source'] = $propertyValue->getHref();
                } else {
                    $fieldName = $this->subscriptionPropertyMap[$propertyName];
                    $newValues[$fieldName] = $propertyValue;
                }
            }

            $collection = $this->db->selectCollection($this->addressBookSubscriptionsTableName);
            $updatedAddressBook = $collection->findOneAndUpdate(
                [
                    '_id'  => new \MongoDB\BSON\ObjectId($subscriptionId)
                ],
                [
                    '$set' => $newValues
                ],
                [
                    'projection' => [ 'principaluri' => 1, 'uri' => 1 ],
                    'returnDocument' => \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER
                ]
            );

            $this->eventEmitter->emit('sabre:addressBookSubscriptionUpdated', [
                [
                    'path' => $this->buildAddressBookPath($updatedAddressBook['principaluri'], $updatedAddressBook['uri'])
                ]
            ]);

            return true;
        });
    }

    function deleteSubscription($subscriptionId) {
        $collection = $this->db->selectCollection($this->addressBookSubscriptionsTableName);
        $query = [ '_id' => new \MongoDB\BSON\ObjectId($subscriptionId) ];
        $addressBook = $collection->findOne($query);
        $collection->deleteMany($query);

        $this->eventEmitter->emit('sabre:addressBookSubscriptionDeleted', [
            [
                'addressbookid' => $addressBook['_id'],
                'principaluri' => $addressBook['principaluri'],
                'path' => $this->buildAddressBookPath($addressBook['principaluri'], $addressBook['uri'])
            ]
        ]);
    }

    function deleteSubscriptions($principaluri, $uri) {
        $principalUriExploded = explode('/', $principaluri);
        $source = 'addressbooks/' . $principalUriExploded[2] . '/' . $uri;

        $subscriptions = $this->getSubscriptionsBySource($source);
        foreach($subscriptions as $subscription) {
            $this->deleteSubscription($subscription['_id']);
        }
    }

    /**
     * Subscriptions to the address book at addressbooks/<home>/<uri>, also when their source was stored with a
     * leading or trailing slash, which they are resolved the same with.
     */
    function getSubscriptionsBySource($source) {
        $collection = $this->db->selectCollection($this->addressBookSubscriptionsTableName);
        $query = [ 'source' => [ '$in' => Utils::slashVariants($source) ] ];

        $res = $collection->find($query, [ 'projection' => self::MINIMAL_ADDRESSBOOK_FIELDS ]);

        $result = [];
        foreach ($res as $row) {
            $result[] = [
                '_id' => $row['_id'],
                'principaluri' => $row['principaluri'],
                'uri' => $row['uri']
            ];
        }

        return $result;
    }

    function getAddressBookPublicRight($addressBookId) {
        $addressBookId = new \MongoDB\BSON\ObjectId($addressBookId);

        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $query = ['_id' => $addressBookId];

        $res = $collection->findOne($query, [ 'projection' => [ 'public_right' => 1 ] ]);

        return isset($res['public_right']) ? $res['public_right'] : null;
    }

    /**
     *
     * @param  string $principalUri
     * @return array
     */
    function getSharedAddressBooksForUser($principalUri) {
        $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);
        $projection = [
            '_id' => 1,
            'displayname' => 1,
            'description' => 1,
            'uri' => 1,
            'principaluri' => 1,
            'addressbookid' => 1,
            'lastmodified' => 1,
            'privilege' => 1,
            'share_access' => 1,
            'share_invitestatus' => 1,
            'share_href' => 1,
            'share_displayname' => 1
        ];
        $res = $collection->find($this->visibleSharedAddressBooksQuery($principalUri), [ 'projection' => $projection ]);

        $addressBooks = [];
        foreach ($res as $row) {
            $collection = $this->db->selectCollection($this->addressBooksTableName);
            $query = [ '_id' => new \MongoDB\BSON\ObjectId((string)$row['addressbookid'])];
            $projection = [
                'principaluri' => 1,
                'uri' => 1,
                'synctoken' => 1,
                'type' => 1,
                'state' => 1
            ];
            $addressBookInstance = $collection->findOne($query, [ 'projection' => $projection ]);

            $addressBook = [
                'id'           => (string)$row['_id'],
                '{DAV:}displayname' => $this->getTextValue($row, 'displayname'),
                'uri'          => $row['uri'],
                'principaluri' => $row['principaluri'],
                'addressbookid' => $row['addressbookid'],
                'lastmodified' => $this->getValue($row, 'lastmodified', ''),
                '{DAV:}acl'    => $this->getValue($row, 'privilege', ['dav:read', 'dav:write']),
                '{' . \Sabre\CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' => $this->getTextValue($row, 'description'),
                '{http://open-paas.org/contacts}subscription-type' => 'delegation',
                '{http://open-paas.org/contacts}type' => $this->getValue($addressBookInstance, 'type', ''),
                '{http://open-paas.org/contacts}state' => $this->getValue($addressBookInstance, 'state', ''),
                '{http://calendarserver.org/ns/}getctag' => $this->getValue($addressBookInstance, 'synctoken', '0'),
                '{http://sabredav.org/ns}sync-token' => $this->getValue($addressBookInstance, 'synctoken', '0'),
                'share_access' => $this->getValue($row, 'share_access', SPlugin::ACCESS_NOACCESS),
                'share_invitestatus' => $this->getValue($row, 'share_invitestatus', SPlugin::INVITE_INVALID),
                'share_href' => $this->getValue($row, 'share_href', \Sabre\HTTP\encodePath($row['principaluri'])),
                'share_displayname' => $this->getValue($row, 'share_displayname', ''),
                'share_owner' => $this->getValue($addressBookInstance, 'principaluri'),
                'share_resource_uri' => $this->getValue($addressBookInstance, 'uri')
            ];

            $addressBooks[] = $addressBook;
        }

        return $addressBooks;
    }

    function getSharedAddressBooksBySource($sourceAddressBookId) {
        $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);

        $query = [
            'addressbookid' => new \MongoDB\BSON\ObjectId($sourceAddressBookId),
            'share_invitestatus' => SPlugin::INVITE_ACCEPTED,
            'hidden' => [ '$ne' => true ]
        ];
        $res = $collection->find($query, [ 'projection' => self::MINIMAL_ADDRESSBOOK_FIELDS ]);

        $addressBooks = [];
        foreach ($res as $row) {
            $addressBooks[] = $row;
        }

        return $addressBooks;
    }

    function updateSharedAddressBook($addressBookId, \Sabre\DAV\PropPatch $propPatch) {
        $supportedProperties = array_keys($this->sharedAddressBookPropertyMap);

        $propPatch->handle($supportedProperties, function($mutations) use ($addressBookId) {
            if ($invalid = $this->nonTextResultCodes($mutations)) {
                return $invalid;
            }

            $newValues = [];
            $newValues['lastmodified'] = time();

            foreach($mutations as $propertyName=>$propertyValue) {
                $fieldName = $this->sharedAddressBookPropertyMap[$propertyName];
                $newValues[$fieldName] = $propertyValue;
            }

            $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);
            $updatedAddressBook = $collection->findOneAndUpdate(
                [
                    '_id'  => new \MongoDB\BSON\ObjectId($addressBookId)
                ],
                [
                    '$set' => $newValues
                ],
                [
                    'projection' => [ 'principaluri' => 1, 'uri' => 1 ],
                    'returnDocument' => \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER
                ]
            );

            $this->eventEmitter->emit('sabre:addressBookSubscriptionUpdated', [
                [
                    'path' => $this->buildAddressBookPath($updatedAddressBook['principaluri'], $updatedAddressBook['uri'])
                ]
            ]);

            return true;
        });
    }

    function deleteSharedAddressBook($addressBookId) {
        $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);
        $query = [ '_id' => new \MongoDB\BSON\ObjectId($addressBookId) ];
        $addressBook = $collection->findOne($query);
        // Keep the owner's delegation until it is explicitly revoked, as for calendars.
        $collection->updateOne($query, [ '$set' => [ 'hidden' => true ] ]);

        $this->eventEmitter->emit('sabre:addressBookSubscriptionDeleted', [
            [
                'addressbookid' => $addressBook['_id'],
                'principaluri' => $addressBook['principaluri'],
                'path' => $this->buildAddressBookPath($addressBook['principaluri'], $addressBook['uri'])
            ]
        ]);
    }

    function deleteAddressBooksSharedFrom($addressBookId, $options = null) {
        $addressBooks = $this->deleteSharedAddressBookRecords($addressBookId, $options);
        foreach ($addressBooks as $addressBook) {
            // Unsubscribing already notified clients; the old path may now belong to another book.
            if ($addressBook['hidden'] ?? false) {
                continue;
            }
            $this->eventEmitter->emit('sabre:addressBookSubscriptionDeleted', [
                [
                    'addressbookid' => $addressBook['_id'],
                    'principaluri' => $addressBook['principaluri'],
                    'path' => $this->buildAddressBookPath($addressBook['principaluri'], $addressBook['uri'])
                ]
            ]);
        }

        return count($addressBooks);
    }

    private function deleteSharedAddressBookRecords($addressBookId, $options): array {
        $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);
        $query = [ 'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId) ];

        if (isset($options->sharees)) {
            $shareeHrefs = [];
            foreach ($options->sharees as $sharee) {
                $shareeHrefs[] = $sharee->href;
            }
            $query['share_href'] = [ '$in' => $shareeHrefs ];
        }

        // Read the records before deleting them so callers can notify clients afterwards.
        $addressBooks = $collection->find($query)->toArray();
        $collection->deleteMany($query);
        return $addressBooks;
    }

    /**
     * Updates the list of shares.
     *
     * @param string $addressBookId
     * @param \Sabre\DAV\Xml\Element\Sharee[] $sharees
     * @return void
     */
    function updateInvites($addressBookId, array $sharees) {
        $currentInvites = $this->getInvites($addressBookId);
        $mongoAddressBookId = new \MongoDB\BSON\ObjectId($addressBookId);

        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $sharerAddressBook = $collection->findOne([ '_id' => $mongoAddressBookId ]);

        if (!$sharerAddressBook) {
            return;
        }

        $shareeCollection = $this->db->selectCollection($this->sharedAddressBooksTableName);

        $shareesToCreate = [];
        $shareesToUpdate = [];
        $shareesToRemove = [];

        foreach($sharees as $sharee) {
            if ($sharee->access === SPlugin::ACCESS_NOACCESS) {
                $shareesToRemove[] = $sharee;
                continue;
            }

            // restrict on available accesses
            if ($sharee->access !== SPlugin::ACCESS_READ &&
                $sharee->access !== SPlugin::ACCESS_READWRITE &&
                $sharee->access !== SPlugin::ACCESS_ADMINISTRATION) {
                continue;
            }

            // you cannot share to no one
            if (is_null($sharee->principal)) {
                continue;
            }

            // you can not share to yourself
            if ($sharee->principal === $sharerAddressBook['principaluri']) {
                continue;
            }

            $isShareeExisting = false;
            foreach($currentInvites as $oldSharee) {
                if ($oldSharee->href === $sharee->href) {
                    $isShareeExisting = true;
                    break;
                }
            }

            if ($isShareeExisting) {
                $shareesToUpdate[] = $sharee;
            } else {
                $shareesToCreate[] = $sharee;
            }
        }

        $removeShareesOptions = new \stdClass();
        $removeShareesOptions->sharees = $shareesToRemove;
        $delegationChanged = $this->deleteAddressBooksSharedFrom($mongoAddressBookId, $removeShareesOptions) > 0;

        foreach ($shareesToUpdate as $sharee) {
            $this->updateSharedAddressBookDelegation($mongoAddressBookId, $sharee);
            $delegationChanged = true;
        }

        foreach ($shareesToCreate as $sharee) {
            $newShareeAddressBook = [
                'addressbookid' => $mongoAddressBookId,
                'principaluri' => $sharee->principal,
                'uri' => \Sabre\DAV\UUIDUtil::getUUID(),
                'displayname' => $sharerAddressBook['displayname'],
                'description' => $sharerAddressBook['description'],
                'share_access' => $sharee->access,
                'share_href' => $sharee->href,
                'share_invitestatus' => $sharee->inviteStatus ?: SPlugin::INVITE_ACCEPTED,
                'share_displayname' => $this->getValue($sharee->properties, '{DAV:}displayname')
            ];
            $shareeCollection->insertOne($newShareeAddressBook);
            $delegationChanged = true;

            $this->eventEmitter->emit('sabre:addressBookSubscriptionCreated', [
                [
                    'path' => $this->buildAddressBookPath($newShareeAddressBook['principaluri'], $newShareeAddressBook['uri'])
                ]
            ]);
        }

        if ($delegationChanged) {
            $this->eventEmitter->emit('sabre:addressBookUpdated', [[
                'path' => $this->buildAddressBookPath($sharerAddressBook['principaluri'], $sharerAddressBook['uri'])
            ]]);
        }
    }

    private function updateSharedAddressBookDelegation($addressBookId, $sharee) {
        $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);
        $query = [
            'addressbookid' => $addressBookId,
            'share_href' => $sharee->href
        ];
        $collection->updateMany($query, [ '$set' => [
            'share_access' => $sharee->access,
            'share_displayname' => $sharee->properties['{DAV:}displayname'] ?? null
        ]]);

        foreach ($collection->find($query) as $addressBook) {
            // Hidden copies no longer own their old path, as for deletion notifications.
            if ($addressBook['hidden'] ?? false) {
                continue;
            }
            $this->eventEmitter->emit('sabre:addressBookSubscriptionUpdated', [[
                'path' => $this->buildAddressBookPath($addressBook['principaluri'], $addressBook['uri'])
            ]]);
        }
    }

    /**
     * Returns the list of people whom this address book is shared with.
     *
     * Every item in the returned list must be a Sharee object with at
     * least the following properties set:
     *   $href
     *   $shareAccess
     *   $inviteStatus
     *
     * and optionally:
     *   $properties
     *
     * @param mixed $addressBookId
     * @return \Sabre\DAV\Xml\Element\Sharee[]
     */
    function getInvites($addressBookId) {
        $collection = $this->db->selectCollection($this->sharedAddressBooksTableName);
        $projection = [
            'principaluri' => 1,
            'share_access' => 1,
            'share_href' => 1,
            'share_invitestatus' => 1,
            'share_displayname' => 1
        ];
        $query = [ 'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId) ];
        $res = $collection->find($query, [ 'projection' => $projection ]);

        $result = [];
        foreach ($res as $row) {
            if ($row['share_invitestatus'] === SPlugin::INVITE_INVALID) {
                continue;
            }

            $result[] = new \Sabre\DAV\Xml\Element\Sharee([
                'href' => $this->getValue($row, 'share_href', \Sabre\HTTP\encodePath($row['principaluri'])),
                'access' => (int)$row['share_access'],
                'inviteStatus' => (int)$row['share_invitestatus'],
                'properties' => !empty($row['share_displayname']) ? [ '{DAV:}displayname' => $row['share_displayname'] ] : [],
                'principal' => $row['principaluri']
            ]);
        }

        return $result;
    }

    /**
     * Set publish status on an address book
     *
     * @param mixed   $addressbookInfo  Information of the target addressbook
     * @param mixed   $value            Value of privilege on published address book
     *                                  false for unpublishing address book
     * @return void
    */
    function setPublishStatus($addressbookInfo, $value) {
        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $query = [ '_id' => new \MongoDB\BSON\ObjectId($addressbookInfo['id']) ];

        $collection->updateMany($query, ['$set' => ['public_right' => $value]]);

        if (!$value) {
            $this->deleteSubscriptions($addressbookInfo['principaluri'], $addressbookInfo['uri']);
        }
    }

    function replyInvite($addressBookId, $status, $options) {
        $collection =$this->db->selectCollection($this->sharedAddressBooksTableName);
        $query = [ '_id' => new \MongoDB\BSON\ObjectId($addressBookId) ];
        $set = [ 'share_invitestatus' => $status ];

        if ($slug = $this->getValue($options, 'dav:slug')) {
            $set['displayname'] = $slug;
        }

        if ($status === SPlugin::INVITE_ACCEPTED) {

            $updatedAddressBook = $collection->findOneAndUpdate(
                $query,
                [
                    '$set' => $set
                ],
                [
                    'projection' => [ 'principaluri' => 1, 'uri' => 1 ],
                    'returnDocument' => \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER
                ]
            );

            $this->eventEmitter->emit('sabre:addressBookSubscriptionCreated', [
                [
                    'path' => $this->buildAddressBookPath($updatedAddressBook['principaluri'], $updatedAddressBook['uri'])
                ]
            ]);
        } else {
            $collection->updateMany($query, [ '$set' => $set ]);
        }
    }

    function setMembersRight($addressBookId, $privileges) {
        $collection = $this->db->selectCollection($this->addressBooksTableName);
        $query = [ '_id' => new \MongoDB\BSON\ObjectId($addressBookId) ];

        $collection->updateOne($query, [ '$set' => [ 'privilege' => $privileges ] ]);
    }

    function setAddressBookACL($addressBookId, array $acl) {
        $this->db->selectCollection($this->addressBooksTableName)->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($addressBookId)],
            ['$set' => ['acl' => $acl]]
        );
    }

    protected function addChange($addressBookId, $objectUri, $operation) {
        $adrcollection = $this->db->selectCollection($this->addressBooksTableName);
        $query = [ '_id' => new \MongoDB\BSON\ObjectId($addressBookId) ];
        $res = $adrcollection->findOne($query, [ 'projection' => [ 'synctoken' => 1 ] ]);

        if (!$res) {
            return;
        }

        $changecollection = $this->db->selectCollection($this->addressBookChangesTableName);

        $obj = [
            'uri' => $objectUri,
            'synctoken' => $res['synctoken'],
            'addressbookid' => new \MongoDB\BSON\ObjectId($addressBookId),
            'operation' => $operation,
            'date' => new \MongoDB\BSON\UTCDateTime()
        ];
        $changecollection->insertOne($obj);

        $update = [ '$inc' => [ 'synctoken' => 1 ] ];
        $adrcollection->updateMany($query, $update);
    }

    protected function getValue($array, $key, $default=null){
        return isset($array[$key]) ? $array[$key] : $default;
    }

    /**
     * A display name or description with child elements, sent over XML, used to be
     * stored as a document that Sabre cannot serialize back: read it as empty text.
     * Other scalars (numbers the JSON routes accepted, booleans) are read as the text
     * Sabre's XML writer always rendered them as.
     */
    private function getTextValue($row, $key) {
        $value = $this->getValue($row, $key, '');

        // A row stored before XML-illegal characters were refused must not keep breaking the listings it appears in.
        return is_scalar($value) ? \ESN\Utils\XmlText::stripIllegalCharacters((string) $value) : '';
    }

    // Scalars stay accepted, as they always were and serialize fine: only arrays, objects and text holding a
    // character XML 1.0 forbids break a listing.
    private function nonTextProperties(array $properties) {
        return array_keys(array_filter(
            array_intersect_key($properties, array_flip(self::TEXT_PROPERTIES)),
            fn($value) => $value !== null && (!is_scalar($value) || \ESN\Utils\XmlText::containsIllegalCharacters($value))
        ));
    }

    /**
     * Every route (XML, JSON) ends here: refuse a display name or description that is an array, an object or
     * text with a character XML 1.0 forbids, as it would be copied to the sharees and break the listing of their
     * address book home.
     */
    private function assertTextValues(array $properties) {
        if ($this->nonTextProperties($properties)) {
            throw new \Sabre\DAV\Exception\BadRequest('The display name and the description of an address book must be text valid in XML');
        }
    }

    private function nonTextResultCodes(array $mutations) {
        $invalid = $this->nonTextProperties($mutations);
        if (!$invalid) {
            return null;
        }

        $resultCodes = array_fill_keys(array_keys($mutations), 424);
        foreach ($invalid as $property) {
            $resultCodes[$property] = 400;
        }

        return $resultCodes;
    }

    protected function getDenormalizedData($cardData) {
        $vcard = \Sabre\VObject\Reader::read($cardData);
        $fn = (string)$vcard->FN;
        $convertedFn = $this->CharAPI->getAsciiUpperCase($fn);
        $storedFn = ($convertedFn !== '' && ctype_alpha($convertedFn[0])) ? strtolower($convertedFn[0]) : '#';
        // Sabre handles TYPE=PREF (vCard 3), lowest PREF (vCard 4), then the first email.
        $email = trim((string)$vcard->preferred('EMAIL'));
        return [
            'fn'   => $storedFn,
            'fn_sort' => $this->getSortableFn($fn),
            'email_sort' => $email,
            ContactEmails::FIELD => ContactEmails::of($vcard),
            'size' => strlen($cardData),
            'etag' => '"' . md5($cardData) . '"'
        ];
    }

    /**
     * Full name as sorted: kept as is, accents and case being ignored by CONTACT_SORT_COLLATION rather than
     * stripped here, so that another language only needs another collation, not new stored values.
     */
    function getSortableFn($fn) {
        return trim((string)$fn);
    }

    /**
     * Creates the MongoDB indexes. Run once at container startup by scripts/create-indexes.php, never per request.
     */
    function ensureIndexes() {
        // create a unique compound index on 'principaluri' and 'uri' for address book collection
        $addressBookCollection = $this->db->selectCollection($this->addressBooksTableName);
        $addressBookCollection->createIndex(
            array('principaluri' => 1, 'uri' => 1),
            array('unique' => true)
        );

        // Fasten retrieval of changes in addressbooks
        $addressBookChangeCollection = $this->db->selectCollection($this->addressBookChangesTableName);
        $addressBookChangeCollection->createIndex(array('addressbookid' => 1, 'synctoken' => 1));
        // Serves the expired changes lookup of scripts/prune-change-logs.php
        $addressBookChangeCollection->createIndex(array('date' => 1));

        // Also serves the queries on 'addressbookid' alone
        $cardsCollection = $this->db->selectCollection($this->cardsTableName);
        $cardsCollection->createIndex(array('addressbookid' => 1, 'uri' => 1));
        // Supports paginated contact listings sorted by the stored first letter and unique _id.
        $cardsCollection->createIndex(array('addressbookid' => 1, 'fn' => 1, '_id' => 1));
        // Supports contact listings aggregated over several address books, sorted by full name and paginated
        // with a cursor: each address book is scanned in order and the scans are merged. Named after its collation,
        // as MongoDB refuses an index of the same name with other options.
        $cardsCollection->createIndex(
            array('addressbookid' => 1, 'fn_sort' => 1, '_id' => 1),
            array('name' => 'addressbookid_1_fn_sort_1__id_1_en_strength1', 'collation' => self::CONTACT_SORT_COLLATION)
        );
        // Supports email sorting in both scan directions.
        $cardsCollection->createIndex(
            array('addressbookid' => 1, 'email_sort' => 1, '_id' => 1),
            array('name' => 'addressbookid_1_email_sort_1__id_1_en_strength1', 'collation' => self::CONTACT_SORT_COLLATION)
        );
        // Finds the contacts holding an email, in any of their EMAIL properties, ignoring case
        $cardsCollection->createIndex(
            array('addressbookid' => 1, ContactEmails::FIELD => 1),
            array('name' => 'addressbookid_1_emails_1_en_strength1', 'collation' => self::CONTACT_SORT_COLLATION)
        );

        // Sharees of an address book (getInvites, updateInvites), and address books shared with a user
        $sharedAddressBookCollection = $this->db->selectCollection($this->sharedAddressBooksTableName);
        $sharedAddressBookCollection->createIndex(array('addressbookid' => 1, 'share_href' => 1));
        $sharedAddressBookCollection->createIndex(array('principaluri' => 1));

        $subscriptionCollection = $this->db->selectCollection($this->addressBookSubscriptionsTableName);
        $subscriptionCollection->createIndex(array('principaluri' => 1));
        $subscriptionCollection->createIndex(array('source' => 1));
    }
}
