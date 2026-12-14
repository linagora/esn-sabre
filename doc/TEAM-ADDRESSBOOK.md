# Team Address Books

A team address book belongs to one domain and has its own principal, independently of any user.

## Data and paths

esn-sabre reads the `team_addressbooks` collection in the ESN database:

- `_id`: team address book `ObjectId`.
- `domainId`: owning domain `ObjectId`.
- `displayName`: initial address book name.

For a team address book with id `{id}`:

| Resource | Path |
|----------|------|
| Principal | `principals/team-addressbooks/{id}` |
| Home | `/addressbooks/{id}` |
| Address book | `/addressbooks/{id}/{id}` |

The default address book is created on first access. User homes create `contacts` and `collected`; team homes create `{id}`.

## Access

Team address books are **private by default**. Cross-domain access is forbidden, including with technical tokens.

As with team calendars, authenticated users of the same domain can read the home. Each address book enforces its own permissions; unreadable books are omitted from home listings.

| Access | Rights |
|--------|--------|
| Read (`2`) | Read contacts |
| Read-write (`3`) | Read, create, update and delete contacts |
| Administration (`5`) | Read-write and manage sharing and publication |
| Domain technical token | Manage the address book and its contacts |

Sharing uses `dav:share-resource` on the address book's JSON endpoint; access `4` revokes a delegation. Delegations are accepted automatically.

Publication uses `dav:publish-addressbook`, with privilege `{DAV:}read` or `{DAV:}write`. Users of the same domain can then discover and subscribe to the address book. `dav:unpublish-addressbook` removes subscriptions while preserving delegations.

## Lifecycle

Use a technical token of the owning domain:

- **Create:** insert the MongoDB document, then access `GET /addressbooks/{id}.json?personal=true`.
- **Rename:** `PROPPATCH /addressbooks/{id}/{id}.json` with `{"dav:name": "..."}`.
- **Delete:** `DELETE /addressbooks/{id}/{id}`, then remove the MongoDB document. Otherwise, the address book is recreated on the next access.

Deletion also removes contacts and delegated/subscribed copies.

## Discovery and notifications

- `GET /addressbooks/{userId}.json?personal=true` includes delegated team address books; `shared=true` also includes them. Use `subscribed=true` for subscriptions.
- Copies expose `openpaas:source` as `/addressbooks/{id}/{id}.json`; delegated team address books have type `team`.
- Contacts are included in `GET /contacts/{userId}.json` through the user's delegated or subscribed copies.
- Contact events use the canonical source path and owner `principals/team-addressbooks/{id}`. Messages for delegated copies also carry `sourcePath`.
