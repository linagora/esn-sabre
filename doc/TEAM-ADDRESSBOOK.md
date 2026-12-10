# Team Address Books

A *team address book* is an address book owned by a dedicated principal rather
than by a user. It belongs to one domain, exists independently of the users of
that domain, and is reached by the users it is shared with, with per-user
rights. It is the CardDAV counterpart of [Team Calendars](TEAM-CALENDAR.md).

## Data model

Team address books are backed by the `team_addressbooks` MongoDB collection of
the side-service DB (the ESN DB, next to `team_calendars`):

| Field | Meaning |
|-------|---------|
| `_id` | `ObjectId`; also the principal id, the home name and the address book URI |
| `displayName` | human-readable name, used when the address book is created |
| `domainId` | owning domain `ObjectId` |

The side service owns this collection: esn-sabre only reads it.

### URIs

- **Principal:** `principals/team-addressbooks/{teamAddressBookId}`
- **Address book home:** `addressbooks/{teamAddressBookId}`
- **Team address book:** `addressbooks/{teamAddressBookId}/{teamAddressBookId}`
  — the canonical source URI, exposed as `openpaas:source` by the copies of the
  users it is shared with.

The principal collection is mounted in `esn.php` under
`principals/team-addressbooks` (`PRINCIPALS_TEAM_ADDRESSBOOKS`). It is not in
the `principalCollectionSet`: a team address book has no address, it cannot be
searched for nor shared with.

## Lifecycle

| Operation | How |
|-----------|-----|
| Create | insert the `team_addressbooks` document, then reach the home or the address book with a technical token (e.g. `GET /addressbooks/{id}.json?personal=true`): the address book is created on first access by `TeamAddressBookHome`, named after `displayName`, with `type` `team` |
| List | the `team_addressbooks` documents of the domain; `GET /addressbooks.json` with a technical token also lists their homes |
| Rename | `PROPPATCH /addressbooks/{id}/{id}.json` `{"dav:name": "..."}` with a technical token. The copies of the sharees still holding the previous name follow |
| Delete | `DELETE /addressbooks/{id}/{id}` with a technical token, then delete the `team_addressbooks` document |

A team address book home holds its team address book only: creating another
address book in it is refused (`403`).

Deleting the address book deletes its cards, its sync changes and the copies of
every sharee, and publishes `sabre:addressbook:deleted` (owner
`principals/team-addressbooks/{id}`) and one
`sabre:addressbook:subscription:deleted` per sharee copy. The document must be
deleted afterwards: as long as it exists, the next access creates an empty
address book again.

## Access control

| Who | Rights |
|-----|--------|
| Domain members | none while the team address book is private (the default); once published, read (or read-write with `{DAV:}write`) and subscribe |
| Sharee with `dav:read` (`2`) | discover the address book, read its contacts |
| Sharee with `dav:read-write` (`3`) | read, create, update and delete contacts |
| Sharee with `dav:administration` (`5`) | read-write, and grant, change and revoke access |
| Technical token of the domain | everything (`principals/technicalUser` is an ACL admin principal) |
| Anyone from another domain, technical tokens included | nothing: `403` |

- The home only grants its owner, the team principal: while the team address
  book is private, it is neither listed nor readable by the users of the
  domain. Once published, the users of the domain may read the home, so that
  `GET /addressbooks/{id}.json?public=true` lists the team address book.
- Sharees cannot rename nor delete the team address book: renaming needs
  `{DAV:}write-properties` on it, deleting `{DAV:}unbind` on the home.
- Team address books are private by default. They are published like the
  address books of users, see [Publication and subscription](#publication-and-subscription).
- Delegations are accepted on creation, as for the address books of users: a
  sharee needs no reply to reach it.

### Sharing

Sharing goes through the existing JSON route of the CardDAV sharing plugin, on
the team address book (technical token or sharing administrator) or on the copy
of a sharing administrator:

```http
POST /addressbooks/{id}/{id}.json
Content-Type: application/json

{
  "dav:share-resource": {
    "dav:sharee": [
      { "dav:href": "mailto:alice@example.org", "dav:share-access": 3 }
    ]
  }
}
```

`dav:share-access` `0` (`ACCESS_NOACCESS`) revokes the access. Sharees must
belong to the domain of the caller: `Cross-domain delegation is not allowed`
(`403`) otherwise.

### Publication and subscription

A technical token of the domain, or a sharing administrator (on the team
address book or on their copy), publishes the team address book:

```http
POST /addressbooks/{id}/{id}.json
Content-Type: application/json

{ "dav:publish-addressbook": { "privilege": "{DAV:}read" } }
```

`{DAV:}write` also lets every user of the domain write its contacts.
`{"dav:unpublish-addressbook": true}` makes it private again and deletes the
subscriptions to it. Readers and writers cannot publish (`403`).

Any user of the domain then subscribes to it, as to a published address book of
a user, by creating a subscription in their home:

```http
POST /addressbooks/{userId}.json
Content-Type: application/json

{
  "id": "{subscriptionUri}",
  "dav:name": "Sales partners",
  "openpaas:source": { "_links": { "self": { "href": "/addressbooks/{id}/{id}.json" } } }
}
```

Subscribing to a private team address book is refused (`403`), as is
subscribing to one of another domain. A subscription stored anyway (before the
domains were isolated) reads nothing. Subscriptions are listed by
`?subscribed=true`, with `openpaas:source` the canonical source URI, and their
contacts are part of `GET /contacts/{userId}.json`. The owner of the source of a
subscription, `addressbooks/{ownerId}/{uri}`, is resolved as a user first, then
as a team address book.

## Discovery

`GET /addressbooks/{userId}.json?personal=true` lists, next to the address books
of the user, the copies of the team address books shared with them. Their
`openpaas:source` is the canonical source URI
`/addressbooks/{id}/{id}.json`, their `type` is `team`. They are also listed by
`?shared=true`, as the other delegated address books, so a client asking both
lists them once per request, not once per filter. The address books delegated by
users are still left out of `?personal=true`.

The contacts of a team address book shared with a user are part of
`GET /contacts/{userId}.json` (and its `?email=` lookup) through the user's copy.

## Notifications

Contacts written through the copy of a sharee are notified as written in the
team address book: `sabre:contact:created|updated|deleted` carries the
canonical path `addressbooks/{id}/{id}/{card}` and owner
`principals/team-addressbooks/{id}`, then one message per sharee copy with its
own path and `sourcePath`. `connectedUser` holds the user who made the change.

## Authentication: differences from Team Calendar

- **No impersonation.** A team calendar has an address and can be
  impersonated (`TenantType::TeamCalendars`): it takes part in iTIP scheduling.
  A team address book schedules nothing and has no address, so no tenant type
  authenticates as `principals/team-addressbooks/{id}`. It is managed with a
  technical token of its domain, and used by the users it is shared with.
- **No dedicated technical-token code path.** Team calendars need
  `isTechnicalTeamCalendarSharingTarget` in `ESN\DAV\Sharing\Plugin`. Team
  address books do not: the technical principal is an ACL admin principal, and
  the domain is enforced when resolving the principal of the home
  (`Cross-domain team address book access is not allowed`), before any ACL
  check.

## Integration requirements for the side service

1. Own the `team_addressbooks` collection (`_id`, `displayName`, `domainId`),
   in the database esn-sabre reads as its ESN DB.
2. Create: insert the document, then `GET /addressbooks/{id}.json?personal=true`
   with a technical token of the domain to create the address book.
3. Rename: `PROPPATCH /addressbooks/{id}/{id}.json` and update `displayName`.
4. Delete: `DELETE /addressbooks/{id}/{id}`, then delete the document.
5. Members: `POST /addressbooks/{id}/{id}.json` `dav:share-resource`, with
   `dav:share-access` `2`, `3`, `5` or `0` to revoke. The current members are
   read with a JSON `PROPFIND` of `{DAV:}invite` on the team address book.
6. Auto-complete: index the contacts of a team address book under its canonical
   source URI and owner, as given by the contact messages; resolve the team
   address books a user reads from the `openpaas:source` of
   `GET /addressbooks/{userId}.json?personal=true`.

## Assumptions and open questions

- One address book per team address book. Teams owning several address books
  would need a home allowing `MKCOL`, with the same ACL.
- Sharees may rename their own copy, as for the address books delegated by
  users, without renaming the team address book.

## Reference files

- `lib/CardDAV/TeamAddressBookHome.php` — home, single address book, creation, ACL
- `lib/CardDAV/AddressBookRoot.php` — home resolution
- `lib/DAVACL/PrincipalBackend/Mongo.php` — `team-addressbooks` principals and domain isolation
- `lib/CardDAV/Plugin.php` — `?personal=true` discovery
- `lib/CardDAV/Subscriptions/SubscriptionSourcePath.php`, `lib/CardDAV/AddressBookHome.php` — subscription source owner resolution (user or team address book) and domain check
- `tests/CardDAV/TeamAddressBookTest.php` — expected behaviour
