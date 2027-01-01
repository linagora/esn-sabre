# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/)

## [Unreleased]

### Added

 - `SABRE_MAX_ALARMS_PER_EVENT` (default `50`, negative disables it) limits the `VALARM` components of each `VEVENT`. A `PUT` above it is answered `403`, and an iTIP `REQUEST` that would take the recipient's copy above it gets the schedule status `5.0`. `REPLY` and `CANCEL` are not limited. An event already stored above the limit can still be read, deleted and modified as long as the count does not grow
 - `SABRE_MAX_OVERRIDES_PER_OBJECT` (default `1000`, negative disables it) limits the modified occurrences (`VEVENT` with a `RECURRENCE-ID`) of a calendar object, under the same rules as `SABRE_MAX_ALARMS_PER_EVENT`. A `REPLY` can still add the occurrence it answers to the organizer's event
 - `SABRE_MAX_ATTENDEES_PER_EVENT` (default `1000`, negative disables it) limits the `ATTENDEE` properties of each `VEVENT`, under the same rules. The `403` carries the `CALDAV:max-attendees-per-instance` precondition, and calendars expose the limit as the property of the same name (RFC 4791)
 - `SABRE_MAX_CALENDARS_PER_USER` (default `256`, negative disables it) limits the calendars listed in a user's home (owned, subscribed and shared with them). Once reached, creating a calendar or subscribing to one is answered `403`. Shares are never refused, and the calendars provisioned by the server, resources and team calendars are not limited
 - `SABRE_MAX_ADDRESS_BOOKS_PER_USER` (default `256`, negative disables it) limits the address books listed in a user's home, under the same rules. The address books of a domain shared with the user are not counted, and the homes of domains and team address books are not limited

### Changed

 - A `BYWEEKNO` in a `DAILY` recurrence rule (`RRULE` or `EXRULE`), which RFC 5545 only allows in a `YEARLY` rule and which was ignored so that the event recurred every day, is now refused: a `PUT` is answered `400` and an iTIP `REQUEST` gets the schedule status `5.0`. An event already stored with such a rule can still be read, deleted and modified as long as the write does not add one
 - An href longer than 8192 bytes is now answered `400`

### Performance

 - ISSUE-946 The RabbitMQ messages can be published through the Twake Calendar side service publish API (`SIDE_SERVICE_PUBLISH_URL`, `SIDE_SERVICE_PUBLISH_SECRET`), which keeps its RabbitMQ connection and channels open, instead of opening an AMQP connection on every `PUT`, `DELETE` and iTIP request (about 4 ms of a 30 ms write). The messages of a request are sent in one call at its end, whatever their count and exchanges. Unset, Sabre publishes over AMQP as before. See [doc/CONFIGURE.md](doc/CONFIGURE.md#runtime-settings) (#946)
 - A `REPLY` answering several occurrences of a recurring event is processed faster: the organizer's series is expanded once, and the merged `REPLY` is parsed and serialized once instead of once per occurrence
 - A `VALARM` time-range `calendar-query` evaluates a recurring event once for all its alarms instead of once per alarm
 - The pending iTIP deliveries of a write are serialized and published one at a time, which lowers the memory used by writes on events with many recipients, and the `VEVENT`s of a scheduled event are indexed once for all its messages
 - The properties of a `PROPPATCH`, `MKCOL` or `MKCALENDAR` body are added in place instead of being copied for each `{DAV:}set`

### Fixed

 - Removing the address books shared by a group no longer takes the user's first own address book when the shared one was already removed, which listed the user's own address books twice in the same group
 - A guest invited again to an occurrence of a recurring event they had been left out of now receives it when the client does not raise the `SEQUENCE`
 - A `COPY` of a missing event over an existing one is still answered `404`, but no longer deletes the existing one
 - A `MOVE` out of a subscription which does not allow writing is now refused before anything is written: it was answered `403` but left a copy in the destination calendar
 - An event declined by an attendee whose address is surrounded by trimmed characters is no longer created again by the next `REQUEST`

### Security

 - A `DELETE` of `.../book/%2E`, or a `COPY` or `MOVE` of a card to such a destination, no longer deletes the whole address book: percent-encoded dot segments in the URL or `Destination` of a request are refused
 - An `ORGANIZER` whose name Sabre repaired can no longer slip an outsider into a team calendar past the organizer check
 - `ATTACH` of a script link (`javascript:`, `vbscript:`, `data:`), including `ATTACH;ENCODING=BASE64`, is no longer stored or forwarded to attendees, whether or not `TRUSTED_ATTACH_URL_BASE` is set (#1033, #1037)
 - The `EMAIL` alarms of iTIP messages received through `POST /itip` or the `ITIP` verb are now filtered like those of a `PUT`, so that an invitation can no longer plant reminders mailed to anyone with a text of its choice (#1026)
 - A `COUNTER` which is not sent no longer tells who organizes the event: one on a path which does not exist is answered `403` instead of `404`, an invalid proposal is refused before the organizer is looked up, and `?import` is ignored outside of a `PUT`
 - A `CANCEL` from a sender who is not the `ORGANIZER` of the stored copy is refused, and is never treated as a team calendar handover (#1035, #1036)
 - Events, tasks and journals whose `CLASS` is not a standard value (`CLASS:X-PERSONAL`) are now treated as `PRIVATE`, as RFC 5545 requires and as Twake Calendar displays them, instead of being served in full to delegates, sharees, public readers and subscribers. A `PUBLIC` series already stored with such a value on one of its occurrences only is covered once it is next written

## [2.7.0] - 2026-12-17

### Security

 - Request bodies carrying a DTD (`<!DOCTYPE ...>`) are now refused with a `400` before any XML parsing, which protects against libxml2 CVE-2026-6653 (a use after free in the parsing of a DOCTYPE internal subset), for which Debian trixie will not ship a fixed package (#1017)

## [2.7.0-rc1] - 2026-12-16

### Security

 - PROPFIND `/calendars/` no longer lists the calendar homes of the tenant (users, resources and team calendars) to users when `PRINCIPAL_PRIVACY` is enabled: any user could enumerate the directory of the tenant, then resolve each id to a name and an email address. A caller other than the technical user now gets only their own calendar home (#1015)

## [2.6.4] - 2026-12-14

### Added

 - ISSUE-993 Team address books: an address book owned by a `principals/team-addressbooks/{id}` principal (`team_addressbooks` collection, managed by the side service) rather than by a user, reachable only by the users it is shared with (read, read-write or administration). Technical tokens of its domain create, rename, delete and share it; cross-domain access is rejected. Team address books are private by default; once published by a technical token or a sharing administrator, any user of the domain can subscribe to them. Users discover the team address books shared with them through `GET /addressbooks/{userId}.json?personal=true`, with the canonical source in `openpaas:source`, and contact messages identify the team address book even for changes made through a delegation. See [doc/TEAM-ADDRESSBOOK.md](doc/TEAM-ADDRESSBOOK.md) (#993)

### Fixed

 - ISSUE-1003 Writing, deleting or moving a card no longer fails with an error, after the card was already written and without any `sabre:contact:*` message published, when a subscriber of the address book no longer exists (removed user, legacy principal id): such a subscriber is now skipped (#1003)

### Security

 - Request bodies that libxml2 could read as an XML document with a document type declaration (`<!DOCTYPE ...>`) are refused with a `400`, right after authentication and before any XML parsing; so are XML bodies not encoded in UTF-8 (or US-ASCII), in which the declaration could be hidden. This keeps every request body away from the DTD parser of libxml2, and from libxml2 CVE-2026-6653 (use after free in `xmlParseInternalSubset`) that the Debian trixie package (2.9.14 based) still carries without a fix. No CalDAV, CardDAV or WebDAV client sends a DTD.
 - Fix events, tasks and journals whose `CLASS` is `PRIVATE` or `CONFIDENTIAL` surrounded by whitespace (`CLASS: PRIVATE `) being served in full to delegates, sharees, public readers and subscribers. Migration 10 recomputes the stored classification of existing objects (#1004)

### Kept from before

 - `POST /changelogs?action=prune`, with the admin credentials only (`SABRE_ADMIN_LOGIN`, `SABRE_ADMIN_PASSWORD`, no impersonation), deletes the sync changes older than their retention of every calendar and address book, so that a scheduler (the Twake Calendar side service) can prune them periodically. `DELETE /changelogs/{userId}` deletes all the changes of the calendars and address books a user owns; only the user (typically impersonated by the side service) can call it. The retention can now be set with `SABRE_CALENDAR_CHANGES_RETENTION_IN_DAYS` and `SABRE_ADDRESSBOOK_CHANGES_RETENTION_IN_DAYS` (default 90 days). See [doc/JSON-API.md](doc/JSON-API.md#post-changelogsactionprune)
 - The event messages (`calendar:event:created`, `calendar:event:updated`, ...) carry the `syncToken` of the calendar holding the event, next to its `etag`, as the contact messages already do. The etag depends on the content only: the sync token lets a consumer tell an event deleted then recreated with the same content from a redelivered message. See [doc/storage/RABBITMQ.md](doc/storage/RABBITMQ.md#caldav--calendar-events)
 - ISSUE-931 Technical tokens can replace the `domain-members` ACL through the standard WebDAV `ACL` method, without deleting cards. An empty ACL removes ordinary member access while domain administrators retain access and backend synchronization continues. See [the API documentation](doc/DOMAIN-MEMBERS.md#acl-addressbooksdomainiddomain-members) (#931)
 - ISSUE-844 The PHP-FPM pool logs slow requests to the container log (`executing too slow`, by default after `PHP_FPM_SLOWLOG_TIMEOUT=5s`; `off` disables it). The backtrace and the `slow requests` counter need the `SYS_PTRACE` capability. A dedicated pool serves the FPM `/status` and `/ping` pages, so they still answer when every worker is busy. Nginx serves them on `PHP_FPM_STATUS_LISTEN` (default `127.0.0.1:8081`, never port 80). See [doc/CONFIGURE.md](doc/CONFIGURE.md#php-fpm-slow-log-and-status-page) (#844)
 - ISSUE-437 Expose video conference links through the standard RFC 7986 `CONFERENCE` property — events carrying `X-OPENPAAS-VIDEOCONFERENCE` are decorated upon `PUT` (and upon iTIP delivery) so that external clients (Apple Calendar, iOS, Outlook, ...) display a join button. `X-OPENPAAS-VIDEOCONFERENCE` is kept for Twake clients, and is conversely derived from the `CONFERENCE` property of events created by external clients (#437)
 - Every runtime setting can now be configured from `config.json` instead of the process environment. The `environment` section of `config.json` takes precedence, the process environment is still honoured as a fallback, and the built-in default applies last, so existing deployments keep working untouched. `scripts/generate_config.sh` materializes the whole section, `config.json.default` lists every key with its default value, and [doc/CONFIGURE.md](doc/CONFIGURE.md) documents all of them.
 - Nginx rate limiting: `X-Forwarded-For` is trusted by default to key the limit on the client IP; `NGINX_TRUSTED_PROXIES` can restrict which peers may supply it, `NGINX_TRUSTED_CLIENTS_CIDR` exempts trusted clients such as the Twake Calendar side service, `NGINX_RATE_LIMIT=off` disables rate limiting, and `NGINX_RATE_LIMIT_STATUS` sets the rejection status. Invalid values stop the container at startup. See [doc/CONFIGURE.md](doc/CONFIGURE.md#nginx-rate-limiting)
 - ISSUE-536 The recurrence expansion limit is configurable through `SABRE_MAX_RECURRENCES` (default `3500`, negative disables it), so that long-running recurring series still return their occurrences in recent time ranges. See [doc/CONFIGURE.md](doc/CONFIGURE.md#recurrence-expansion) (#536)
 - ISSUE-425 Auto-provision users upon a DAV request — when an LDAP or impersonated user authenticates successfully but has no entry in the `users` collection yet, the entry is created on the fly (following the twake-calendar-side-service document format) instead of returning a `401`. Gated by the `AUTO_PROVISION` env var (default `true`). Needed upon migrations (#425)
 - ISSUE-869 The scheduling inbox items (`schedulingobjects`, a full copy of the event per invitation and meeting update received) now expire after 7 days instead of 56 by default (`database.schedulingObjectTTLInDays`), an estimated 10% of the MongoDB data. Startup applies a changed TTL to the existing index with `collMod`, instead of failing on `IndexOptionsConflict`. Add the missing `schedulingobjects { principaluri, uri }` index: the inbox item lookups and deletions were collection scans (#869)
 - ISSUE-868 The `calendarchanges` and `addressbookchanges` sync logs no longer grow forever: their rows are dated and `scripts/prune-change-logs.php` deletes the ones older than `calendarChangesRetentionInDays` / `addressBookChangesRetentionInDays` days (`database` section of `config.json`, default `90`, `0` disables pruning). It runs in the background at startup (`SABRE_PRUNE_CHANGES_ON_STARTUP`, default `true`) and can be run periodically. Pruning goes by sync token and raises a `prunedsynctoken` watermark on the calendar / address book before deleting: a client whose sync token is below it gets a `403` `DAV:valid-sync-token` and resyncs from scratch (RFC 6578 section 3.2). Migration 4 dates the existing rows from their `_id`. Deleting an address book now also deletes its changes. See [doc/storage/MONGO.md](doc/storage/MONGO.md#calendarchanges) (#868)
 - ISSUE-842 A request on one event no longer reads it from MongoDB once per `nodeExists` check (ACL check, `PUT` create-or-update choice, every realtime message): the existence check now resolves the node through the tree cache. A `GET` of an event goes from 2 `calendarobjects` reads down to 1, a `PUT` update from 4 down to 1 (#842)
 - Listing a calendar (PROPFIND `Depth: 1`, `sync-collection`, `calendar-multiget`) no longer reads the calendar sharing state from MongoDB once per event: the child ACL is computed once per listing. On a 3000 event calendar, a PROPFIND `Depth: 1` goes from 21014 MongoDB commands (~5 s) down to 21 (~50 ms).
 - Same for address books: listing the cards of an address book no longer reads its public right and sharees once per card, and checking that a card exists no longer computes its ACL. On a 3000 card address book, a PROPFIND `Depth: 1` goes from 6018 MongoDB commands down to 20, an `addressbook-multiget` of 500 cards from 2508 down to 510.
 - The read access check of `calendar-multiget` and `addressbook-multiget` REPORTs looks up the requested hrefs in one query per collection instead of one query per href. A `calendar-multiget` of 500 events goes from 4004 MongoDB commands (~1 s) down to 20 (~60 ms), an `addressbook-multiget` of 500 cards down to 14.
 - Multi-get lookups of calendar objects and cards query at most 512 URIs at a time, so that a request carrying thousands of hrefs does not turn into a single query that could hit the database timeout.
 - MongoDB indexes are created once when the container starts (`scripts/create-indexes.php`) instead of on every HTTP request, which sent 14 `createIndexes` commands per request. The `SHOULD_CREATE_INDEX` setting is removed.
 - Add the missing MongoDB indexes: `calendarinstances { calendarid, share_href }` (the sharees and public right lookups of a calendar were collection scans), `sharedaddressbooks { addressbookid, share_href }` and `{ principaluri }`, `addressbooksubscriptions { principaluri }` and `{ source }`. Drop the redundant `calendarobjects { calendarid }` and `cards { addressbookid }`, covered by the `{ calendarid, uri }` and `{ addressbookid, uri }` indexes.
 - Real-time notifications convert each shared event to jCal once per write instead of once per message, which speeds up writes on events with many attendees or subscribers (#860)
 - A VALARM time-range `calendar-query` no longer evaluates every past instance of a long-running recurring event, only those whose reminders can fall in the range (#861)
 - Saving a recurring event bounded by an `UNTIL` no longer walks all its instances to store its time window, which for a long series also hit the recurrence limit and logged an error (#862, #863)
 - The calendar ICS export resolves a time zone definition only when its text has not been seen yet in the export, which speeds up the export of large calendars (#864)
 - **Behaviour change**: MongoDB index creation at container startup is retried (`MONGO_INDEX_CREATION_ATTEMPTS`, default `30`, every `MONGO_INDEX_CREATION_RETRY_DELAY` seconds, default `2`) and the container refuses to start when it still fails, instead of starting silently without any index, where every query is a collection scan. Set `MONGO_INDEX_CREATION_REQUIRED=false` to start anyway (with an `ERROR` log). See [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation) (#834)
 - **Behaviour change**: an LDAP infrastructure failure during Basic authentication (server down or unreachable, timeout, server busy/unavailable, service account bind failure, failing search) is now answered `503 Service Unavailable` instead of `401`, so that an outage is no longer mistaken for bad credentials. Only an answer of the directory about the credentials keeps returning `401`. LDAP operations now time out after `LDAP_TIMEOUT` seconds (default `5`) instead of hanging
 - **Behaviour change**: requests rejected by the Nginx rate limit are now answered `429 Too Many Requests` with `Retry-After: 1` and the CORS headers, instead of `503 Service Unavailable`. Clients and monitoring that treat 503 as a rate-limit signal must be updated, or set `NGINX_RATE_LIMIT_STATUS=503` to keep the previous status
 - The bulk free/busy route (`POST /calendars/freebusy`) accepts an optional `timezone` (IANA identifier, `400` when unknown) in which floating dates and times are read. All-day events used to be reported busy from UTC midnight to UTC midnight, so that a booking page offered the first hours of a Paris owner's day off (linagora/twake-calendar-side-service#1200). Without `timezone`, UTC is used as before
 - Sharees (read, read-write, administration) can read the owner's calendar again (`calendarserver:delegatedsource`, e.g. `REPORT /calendars/{ownerId}/{calendarId}.json`): since #411 enforces `{DAV:}read` on JSON REPORTs, they got `403`. The owner's calendar and its events now grant `{DAV:}read`, and only read, to these sharees. PRIVATE / CONFIDENTIAL events stay anonymized for them. Free-busy sharees, declined and revoked shares and other users still get `403`
 - Deleting a calendar now deletes its events. They were left behind in `calendarobjects` because the deletion filtered on an `ObjectId` while the calendar id is stored as a string there. Existing orphans can be listed with `db.calendarobjects.aggregate([{ $lookup: { from: "calendars", let: { id: "$calendarid" }, pipeline: [{ $match: { $expr: { $eq: [{ $toString: "$_id" }, "$$id"] } } }], as: "c" } }, { $match: { c: [] } }, { $count: "orphans" }])`.
 - ISSUE-699 Expanding a single event over a time range (`REPORT` with `match.start` / `match.end` on an event) is answered `422` instead of `500` when the series generates more occurrences than `SABRE_MAX_RECURRENCES` before reaching the range, e.g. an open-ended daily event that started more than ten years before (#699)
 - ISSUE-404 Fix duplicated `DAV`/`X-Sabre-Version` headers in DAV responses — the nginx capability headers are now only emitted for the OPTIONS short-circuit, letting Sabre emit them once (with consistent casing) for proxied responses (#404)
 - ISSUE-800 ACL, MKCOL, MKCALENDAR and XML POST requests whose body holds a `<D:principal>` with an empty or blank `<D:href>` are answered `400` instead of `500` (#803)
 - ISSUE-801 Tighten the attendee-change guard on scheduling: an attendee can no longer move every occurrence of an event by rewriting only the `VTIMEZONE` definition (`X-LIC-LOCATION` or its observances) behind a `TZID`; the resolved start and end instants are now compared (#802)
 - ISSUE-799 A new answer of a participant whose stored e-mail address contains upper-case letters is now propagated to the future overrides of the series (#804)
 - ISSUE-807 Updating a calendar object without any `VEVENT` (e.g. a task) no longer fails with a `500` (#808)
 - A JSON calendar ACL request whose `public_right` is not a string (e.g. `[]` or `{}`) is answered `400` instead of `500` (#816)
 - A team calendar event with a blank or falsy `ORGANIZER` (empty, `0`) is now refused when it has attendees, instead of being accepted and sending invitations with an empty organizer (#817)
 - An ACL request whose ACE principal `<D:href>` is falsy (e.g. `0`) is answered `400` instead of `500` (#818)
 - The single event JSON REPORT answers `422` with the parser message instead of `500` when a stored recurrence rule cannot be expanded, e.g. an RRULE with `WKST=2` delivered through iTIP (#873)
 - A browser or proxy cache no longer serves the vCard or iCalendar text for a jCard or jCal request on the same card or event: responses now `Vary` on `Accept`, jCard and jCal carry their own `ETag`, and `If-None-Match` is evaluated against it (#854)
 - Saving a recurring event bounded by a `COUNT` no longer holds the request for tens of seconds or more when `SABRE_MAX_RECURRENCES` is negative: the computation of its stored time window is now bounded
 - ISSUE-920 Subscriptions stored with a shared instance of a calendar as their source (`calendars/<sharee>/<instanceUri>`), refused since GHSA-g357-w92v-552m, no longer serve nothing silently: migration 7 points them to the owner's instance of the calendar, whose access rules then apply. See [doc/storage/MIGRATIONS.md](doc/storage/MIGRATIONS.md#version-7--remap-the-subscriptions-to-a-shared-instance-of-a-calendar) (#920)
 - A resource listed under both of its addresses (`<id>@<domain>` and its custom address) in an event no longer gets the answer of one line stored on the other and then read back as the administrators' decision: the resource participation guard now follows the resource principal rather than the exact address of the delivery
 - A reply from an attendee listed under two addresses of an event (e.g. a resource with its custom address, or a user with several e-mails) is no longer propagated back to the replier's other address, which could deliver a request into the replier's own copy while its `PUT` was still in progress (#922)
 - A `config.json` mounted read-only no longer prevents the container from starting: it is kept as is, the temporary `config.json` is removed when a start fails, and the whole file is read from `SABRE_CONFIG`. The generated `config.json` is now readable by root and `www-data` only (#934)
 - A `sync-collection` with a `DAV:limit` no longer makes the client silently miss the changes past the page: a truncated page now carries the sync token of the first change left out and the collection is answered `507`, so the client asks for the next page (RFC 6578 section 3.6) (#968)
 - A REPORT whose body holds a `<D:principal>` with an empty `<D:href/>` is answered `400` instead of `500` (#970, #971)
 - The ICS export of a calendar keeps the time zone each event is read in when an object defines a `TZID` several times, uses a `TZID` renamed by the export, or uses one without a `VTIMEZONE` of its own, instead of reading those events at another time (#974, #975, #976)
 - Expanding a single event whose calendar holds a calendar-level property named `VEVENT` is no longer answered `500` (#973, #977)
 - A `PUT`, an import or an iTIP delivery of an event holding a property named like a component (`VEVENT:x`, `VALARM:x`) is no longer answered `500`: the event is stored without that property (#1008)
 - A control character (or U+FFFE / U+FFFF) in the name or description of an address book, in the name or color of a CalDAV or CardDAV subscription, or in the common name or summary of a calendar sharee is now refused, instead of making the PROPFIND of the sharees unparsable. Values already stored are cleaned when read
 - A `calendar-query` or `addressbook-query` with an empty `text-match` matches every value instead of being answered `500`; a `text-match` holding elements is answered `400` (#984)
 - Recurring events starting or running past 2038 are found again by `calendar-query` time ranges: their indexed time window was cut at 2038-01-01, and now ends at the actual end of the series, or at 9999-12-31 when it has none. Migration 8 recomputes the windows of the stored events (#985)
 - ISSUE-1009 `POST /itip`, the JSON creation and update of calendars, address books and subscriptions, and the JSON sync token `REPORT` now tell what is wrong when they answer `400`, instead of an empty body (#1009)
 - Fix users enumerating the event UIDs stored in someone else's calendars through the JSON REPORT on a calendar home: the `uid` must now be a non-empty string (`400` otherwise), and an event the user cannot read answers `404` like a missing one (#821)
 - Fix a team calendar member taking over another member's personal event: an organizer handover is no longer accepted from a copy of the event in a team calendar that reuses its UID (#819)
 - Fix a team calendar member taking over another member's event by rewriting the UID of an older object of the team calendar: a `PUT` that changes the UID of a team calendar object is now refused, and the team calendar UID guards also apply to tasks (`VTODO`) and journals (`VJOURNAL`), which could change their UID or reuse one already held in the calendar (#919, #924)
 - Fix a sharee subscribing to their own shared instance of a calendar (`calendars/<sharee>/<instanceUri>`) and reading the owner's PRIVATE and CONFIDENTIAL events in full through the subscription, even after their share was downgraded to free-busy: such a subscription is now refused (GHSA-g357-w92v-552m)
 - Stop serving the source of a calendar subscription to a subscriber who can no longer read it: a sharee whose share was revoked or declined, or a former team calendar member, no longer reads the source through an existing subscription (GET, calendar-query, multiget, sync-collection, JSON REPORT) (#820, #824, #825)
 - Stop sending the real-time event messages (`calendar:event:*`) of a calendar to a subscriber who can no longer read it, as the read path of the subscription already does: nothing once the calendar is unpublished, the share is removed or declined, the free/busy skeleton when only a free/busy share is left. Unpublishing a calendar through a delegated instance now deletes the subscriptions to the owner's instance, as unpublishing it through the owner's instance does (#963)
 - Fix a small well-formed XML body with an empty `<D:prop></D:prop>` (PROPPATCH, MKCOL, ...) holding a PHP worker forever
 - Only the owner and their delegates can read a scheduling inbox: any authenticated user could run a `calendar-query` REPORT on another user's inbox and learn what the invitations it holds contain, one filter at a time. Delivering invitations and free/busy lookups are unchanged
 - Kerberos: principals that the SPNEGO module would hand on altered to the application (cut at a `:`, ending in a newline, or with a realm that only starts with the configured one) are refused, and nginx refuses to start without `auth_gss_format_full` on, or with a configuration that reads `$remote_user` before the SPNEGO module runs
 - Fix events, tasks and journals whose `CLASS` is `PRIVATE` or `CONFIDENTIAL` surrounded by whitespace (`CLASS: PRIVATE `) being served in full to delegates, sharees, public readers and subscribers (#1004)

## [2.6.3] - 2026-12-10

### Added

 - `POST /changelogs?action=prune` deletes the changes older than their retention of every calendar and address book, as `scripts/prune-change-logs.php` does, so that an external scheduler such as the Twake Calendar side service can run the pruning periodically instead of the container pruning on a timer. Only the admin credentials (`SABRE_ADMIN_LOGIN`, `SABRE_ADMIN_PASSWORD`, without impersonation) are accepted (#1000)

### Performance

 - The `calendar:event:alarm:*` real-time messages are only published for calendar objects that have or had a `VALARM`, instead of on every write or delete, which spares the alarm consumer a lookup, a parse and a no-op deletion each time (#992, #995)

### Security

 - A subscription to an address book of another domain no longer reads anything: its cards, the aggregated contacts listing and the real-time messages of card changes are no longer served through subscriptions stored before cross-domain access was refused, or whose source owner has since changed domain (#996)

## [2.6.2] - 2026-12-08

### New Features

 - `POST /changelogs?action=prune`, with the admin credentials only (`SABRE_ADMIN_LOGIN`, `SABRE_ADMIN_PASSWORD`, no impersonation), deletes the sync changes older than their retention of every calendar and address book, so that a scheduler (the Twake Calendar side service) can prune them periodically. `DELETE /changelogs/{userId}` deletes all the changes of the calendars and address books a user owns; only the user (typically impersonated by the side service) can call it. The retention can now be set with `SABRE_CALENDAR_CHANGES_RETENTION_IN_DAYS` and `SABRE_ADDRESSBOOK_CHANGES_RETENTION_IN_DAYS` (default 90 days). See [doc/JSON-API.md](doc/JSON-API.md#post-changelogsactionprune)
 - The event messages (`calendar:event:created`, `calendar:event:updated`, ...) carry the `syncToken` of the calendar holding the event, next to its `etag`, as the contact messages already do. The etag depends on the content only: the sync token lets a consumer tell an event deleted then recreated with the same content from a redelivered message. See [doc/storage/RABBITMQ.md](doc/storage/RABBITMQ.md#caldav--calendar-events)
 - ISSUE-931 Technical tokens can replace the `domain-members` ACL through the standard WebDAV `ACL` method, without deleting cards. An empty ACL removes ordinary member access while domain administrators retain access and backend synchronization continues. See [the API documentation](doc/DOMAIN-MEMBERS.md#acl-addressbooksdomainiddomain-members) (#931)
 - ISSUE-844 The PHP-FPM pool logs slow requests to the container log (`executing too slow`, by default after `PHP_FPM_SLOWLOG_TIMEOUT=5s`; `off` disables it). The backtrace and the `slow requests` counter need the `SYS_PTRACE` capability. A dedicated pool serves the FPM `/status` and `/ping` pages, so they still answer when every worker is busy. Nginx serves them on `PHP_FPM_STATUS_LISTEN` (default `127.0.0.1:8081`, never port 80). See [doc/CONFIGURE.md](doc/CONFIGURE.md#php-fpm-slow-log-and-status-page) (#844)
 - ISSUE-437 Expose video conference links through the standard RFC 7986 `CONFERENCE` property — events carrying `X-OPENPAAS-VIDEOCONFERENCE` are decorated upon `PUT` (and upon iTIP delivery) so that external clients (Apple Calendar, iOS, Outlook, ...) display a join button. `X-OPENPAAS-VIDEOCONFERENCE` is kept for Twake clients, and is conversely derived from the `CONFERENCE` property of events created by external clients (#437)
 - Every runtime setting can now be configured from `config.json` instead of the process environment. The `environment` section of `config.json` takes precedence, the process environment is still honoured as a fallback, and the built-in default applies last, so existing deployments keep working untouched. `scripts/generate_config.sh` materializes the whole section, `config.json.default` lists every key with its default value, and [doc/CONFIGURE.md](doc/CONFIGURE.md) documents all of them.
 - Nginx rate limiting: `X-Forwarded-For` is trusted by default to key the limit on the client IP; `NGINX_TRUSTED_PROXIES` can restrict which peers may supply it, `NGINX_TRUSTED_CLIENTS_CIDR` exempts trusted clients such as the Twake Calendar side service, `NGINX_RATE_LIMIT=off` disables rate limiting, and `NGINX_RATE_LIMIT_STATUS` sets the rejection status. Invalid values stop the container at startup. See [doc/CONFIGURE.md](doc/CONFIGURE.md#nginx-rate-limiting)
 - ISSUE-536 The recurrence expansion limit is configurable through `SABRE_MAX_RECURRENCES` (default `3500`, negative disables it), so that long-running recurring series still return their occurrences in recent time ranges. See [doc/CONFIGURE.md](doc/CONFIGURE.md#recurrence-expansion) (#536)
 - ISSUE-425 Auto-provision users upon a DAV request — when an LDAP or impersonated user authenticates successfully but has no entry in the `users` collection yet, the entry is created on the fly (following the twake-calendar-side-service document format) instead of returning a `401`. Gated by the `AUTO_PROVISION` env var (default `true`). Needed upon migrations (#425)
 - ISSUE-958 Contacts can be found by any of their email addresses across address books (#958)

### Performance

 - ISSUE-869 The scheduling inbox items (`schedulingobjects`, a full copy of the event per invitation and meeting update received) now expire after 7 days instead of 56 by default (`database.schedulingObjectTTLInDays`), an estimated 10% of the MongoDB data. Startup applies a changed TTL to the existing index with `collMod`, instead of failing on `IndexOptionsConflict`. Add the missing `schedulingobjects { principaluri, uri }` index: the inbox item lookups and deletions were collection scans (#869)
 - ISSUE-868 The `calendarchanges` and `addressbookchanges` sync logs no longer grow forever: their rows are dated and `scripts/prune-change-logs.php` deletes the ones older than `calendarChangesRetentionInDays` / `addressBookChangesRetentionInDays` days (`database` section of `config.json`, default `90`, `0` disables pruning). It runs in the background at startup (`SABRE_PRUNE_CHANGES_ON_STARTUP`, default `true`) and can be run periodically. Pruning goes by sync token and raises a `prunedsynctoken` watermark on the calendar / address book before deleting: a client whose sync token is below it gets a `403` `DAV:valid-sync-token` and resyncs from scratch (RFC 6578 section 3.2). Migration 4 dates the existing rows from their `_id`. Deleting an address book now also deletes its changes. See [doc/storage/MONGO.md](doc/storage/MONGO.md#calendarchanges) (#868)
 - ISSUE-842 A request on one event no longer reads it from MongoDB once per `nodeExists` check (ACL check, `PUT` create-or-update choice, every realtime message): the existence check now resolves the node through the tree cache. A `GET` of an event goes from 2 `calendarobjects` reads down to 1, a `PUT` update from 4 down to 1 (#842)
 - Listing a calendar (PROPFIND `Depth: 1`, `sync-collection`, `calendar-multiget`) no longer reads the calendar sharing state from MongoDB once per event: the child ACL is computed once per listing. On a 3000 event calendar, a PROPFIND `Depth: 1` goes from 21014 MongoDB commands (~5 s) down to 21 (~50 ms).
 - Same for address books: listing the cards of an address book no longer reads its public right and sharees once per card, and checking that a card exists no longer computes its ACL. On a 3000 card address book, a PROPFIND `Depth: 1` goes from 6018 MongoDB commands down to 20, an `addressbook-multiget` of 500 cards from 2508 down to 510.
 - The read access check of `calendar-multiget` and `addressbook-multiget` REPORTs looks up the requested hrefs in one query per collection instead of one query per href. A `calendar-multiget` of 500 events goes from 4004 MongoDB commands (~1 s) down to 20 (~60 ms), an `addressbook-multiget` of 500 cards down to 14.
 - Multi-get lookups of calendar objects and cards query at most 512 URIs at a time, so that a request carrying thousands of hrefs does not turn into a single query that could hit the database timeout.
 - MongoDB indexes are created once when the container starts (`scripts/create-indexes.php`) instead of on every HTTP request, which sent 14 `createIndexes` commands per request. The `SHOULD_CREATE_INDEX` setting is removed.
 - Add the missing MongoDB indexes: `calendarinstances { calendarid, share_href }` (the sharees and public right lookups of a calendar were collection scans), `sharedaddressbooks { addressbookid, share_href }` and `{ principaluri }`, `addressbooksubscriptions { principaluri }` and `{ source }`. Drop the redundant `calendarobjects { calendarid }` and `cards { addressbookid }`, covered by the `{ calendarid, uri }` and `{ addressbookid, uri }` indexes.

   Upgrade: the new indexes are created at startup. To drop the redundant ones, or if index creation fails at startup, run the `mongosh` script from [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation).
 - Real-time notifications convert each shared event to jCal once per write instead of once per message, which speeds up writes on events with many attendees or subscribers (#860)
 - A VALARM time-range `calendar-query` no longer evaluates every past instance of a long-running recurring event, only those whose reminders can fall in the range (#861)
 - Saving a recurring event bounded by an `UNTIL` no longer walks all its instances to store its time window, which for a long series also hit the recurrence limit and logged an error (#862, #863)
 - The calendar ICS export resolves a time zone definition only when its text has not been seen yet in the export, which speeds up the export of large calendars (#864)

### Changes

 - **Behaviour change**: MongoDB index creation at container startup is retried (`MONGO_INDEX_CREATION_ATTEMPTS`, default `30`, every `MONGO_INDEX_CREATION_RETRY_DELAY` seconds, default `2`) and the container refuses to start when it still fails, instead of starting silently without any index, where every query is a collection scan. Set `MONGO_INDEX_CREATION_REQUIRED=false` to start anyway (with an `ERROR` log). See [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation) (#834)
 - **Behaviour change**: an LDAP infrastructure failure during Basic authentication (server down or unreachable, timeout, server busy/unavailable, service account bind failure, failing search) is now answered `503 Service Unavailable` instead of `401`, so that an outage is no longer mistaken for bad credentials. Only an answer of the directory about the credentials keeps returning `401`. LDAP operations now time out after `LDAP_TIMEOUT` seconds (default `5`) instead of hanging
 - **Behaviour change**: requests rejected by the Nginx rate limit are now answered `429 Too Many Requests` with `Retry-After: 1` and the CORS headers, instead of `503 Service Unavailable`. Clients and monitoring that treat 503 as a rate-limit signal must be updated, or set `NGINX_RATE_LIMIT_STATUS=503` to keep the previous status

### Bug Fixes

 - The bulk free/busy route (`POST /calendars/freebusy`) accepts an optional `timezone` (IANA identifier, `400` when unknown) in which floating dates and times are read. All-day events used to be reported busy from UTC midnight to UTC midnight, so that a booking page offered the first hours of a Paris owner's day off (linagora/twake-calendar-side-service#1200). Without `timezone`, UTC is used as before
 - Sharees (read, read-write, administration) can read the owner's calendar again (`calendarserver:delegatedsource`, e.g. `REPORT /calendars/{ownerId}/{calendarId}.json`): since #411 enforces `{DAV:}read` on JSON REPORTs, they got `403`. The owner's calendar and its events now grant `{DAV:}read`, and only read, to these sharees. PRIVATE / CONFIDENTIAL events stay anonymized for them. Free-busy sharees, declined and revoked shares and other users still get `403`
 - Deleting a calendar now deletes its events. They were left behind in `calendarobjects` because the deletion filtered on an `ObjectId` while the calendar id is stored as a string there. Existing orphans can be listed with `db.calendarobjects.aggregate([{ $lookup: { from: "calendars", let: { id: "$calendarid" }, pipeline: [{ $match: { $expr: { $eq: [{ $toString: "$_id" }, "$$id"] } } }], as: "c" } }, { $match: { c: [] } }, { $count: "orphans" }])`.
 - ISSUE-699 Expanding a single event over a time range (`REPORT` with `match.start` / `match.end` on an event) is answered `422` instead of `500` when the series generates more occurrences than `SABRE_MAX_RECURRENCES` before reaching the range, e.g. an open-ended daily event that started more than ten years before (#699)
 - ISSUE-404 Fix duplicated `DAV`/`X-Sabre-Version` headers in DAV responses — the nginx capability headers are now only emitted for the OPTIONS short-circuit, letting Sabre emit them once (with consistent casing) for proxied responses (#404)
 - ISSUE-800 ACL, MKCOL, MKCALENDAR and XML POST requests whose body holds a `<D:principal>` with an empty or blank `<D:href>` are answered `400` instead of `500` (#803)
 - ISSUE-801 Tighten the attendee-change guard on scheduling: an attendee can no longer move every occurrence of an event by rewriting only the `VTIMEZONE` definition (`X-LIC-LOCATION` or its observances) behind a `TZID`; the resolved start and end instants are now compared (#802)
 - ISSUE-799 A new answer of a participant whose stored e-mail address contains upper-case letters is now propagated to the future overrides of the series (#804)
 - ISSUE-807 Updating a calendar object without any `VEVENT` (e.g. a task) no longer fails with a `500` (#808)
 - A JSON calendar ACL request whose `public_right` is not a string (e.g. `[]` or `{}`) is answered `400` instead of `500` (#816)
 - A team calendar event with a blank or falsy `ORGANIZER` (empty, `0`) is now refused when it has attendees, instead of being accepted and sending invitations with an empty organizer (#817)
 - An ACL request whose ACE principal `<D:href>` is falsy (e.g. `0`) is answered `400` instead of `500` (#818)
 - The single event JSON REPORT answers `422` with the parser message instead of `500` when a stored recurrence rule cannot be expanded, e.g. an RRULE with `WKST=2` delivered through iTIP (#873)
 - A browser or proxy cache no longer serves the vCard or iCalendar text for a jCard or jCal request on the same card or event: responses now `Vary` on `Accept`, jCard and jCal carry their own `ETag`, and `If-None-Match` is evaluated against it (#854)
 - Saving a recurring event bounded by a `COUNT` no longer holds the request for tens of seconds or more when `SABRE_MAX_RECURRENCES` is negative: the computation of its stored time window is now bounded
 - ISSUE-920 Subscriptions stored with a shared instance of a calendar as their source (`calendars/<sharee>/<instanceUri>`), refused since GHSA-g357-w92v-552m, no longer serve nothing silently: migration 7 points them to the owner's instance of the calendar, whose access rules then apply. See [doc/storage/MIGRATIONS.md](doc/storage/MIGRATIONS.md#version-7--remap-the-subscriptions-to-a-shared-instance-of-a-calendar) (#920)
 - A resource listed under both of its addresses (`<id>@<domain>` and its custom address) in an event no longer gets the answer of one line stored on the other and then read back as the administrators' decision: the resource participation guard now follows the resource principal rather than the exact address of the delivery
 - A reply from an attendee listed under two addresses of an event (e.g. a resource with its custom address, or a user with several e-mails) is no longer propagated back to the replier's other address, which could deliver a request into the replier's own copy while its `PUT` was still in progress (#922)
 - A `config.json` mounted read-only no longer prevents the container from starting: it is kept as is, the temporary `config.json` is removed when a start fails, and the whole file is read from `SABRE_CONFIG`. The generated `config.json` is now readable by root and `www-data` only (#934)
 - A `sync-collection` with a `DAV:limit` no longer makes the client silently miss the changes past the page: a truncated page now carries the sync token of the first change left out and the collection is answered `507`, so the client asks for the next page (RFC 6578 section 3.6) (#968)
 - A REPORT whose body holds a `<D:principal>` with an empty `<D:href/>` is answered `400` instead of `500` (#970, #971)
 - The ICS export of a calendar keeps the time zone each event is read in when an object defines a `TZID` several times, uses a `TZID` renamed by the export, or uses one without a `VTIMEZONE` of its own, instead of reading those events at another time (#974, #975, #976)
 - Expanding a single event whose calendar holds a calendar-level property named `VEVENT` is no longer answered `500` (#973, #977)
 - A `PUT`, an import or an iTIP delivery of an event holding a property named like a component (`VEVENT:x`, `VALARM:x`) is no longer answered `500`: the event is stored without that property (#1008)
 - A control character (or U+FFFE / U+FFFF) in the name or description of an address book, in the name or color of a CalDAV or CardDAV subscription, or in the common name or summary of a calendar sharee is now refused, instead of making the PROPFIND of the sharees unparsable. Values already stored are cleaned when read
 - A `calendar-query` or `addressbook-query` with an empty `text-match` matches every value instead of being answered `500`; a `text-match` holding elements is answered `400` (#984)
 - Recurring events starting or running past 2038 are found again by `calendar-query` time ranges: their indexed time window was cut at 2038-01-01, and now ends at the actual end of the series, or at 9999-12-31 when it has none. Migration 8 recomputes the windows of the stored events (#985)
 - ISSUE-1009 `POST /itip`, the JSON creation and update of calendars, address books and subscriptions, and the JSON sync token `REPORT` now tell what is wrong when they answer `400`, instead of an empty body (#1009)
 - A request on a calendar home whose id is not a valid identifier is answered `404` instead of `500` (#990, #991)

### Security

 - Fix events, tasks and journals whose `CLASS` is `PRIVATE` or `CONFIDENTIAL` surrounded by whitespace (`CLASS: PRIVATE `) being served in full to delegates, sharees, public readers and subscribers (#1004)
 - Fix users enumerating the event UIDs stored in someone else's calendars through the JSON REPORT on a calendar home: the `uid` must now be a non-empty string (`400` otherwise), and an event the user cannot read answers `404` like a missing one (#821)
 - Fix a team calendar member taking over another member's personal event: an organizer handover is no longer accepted from a copy of the event in a team calendar that reuses its UID (#819)
 - Fix a team calendar member taking over another member's event by rewriting the UID of an older object of the team calendar: a `PUT` that changes the UID of a team calendar object is now refused, and the team calendar UID guards also apply to tasks (`VTODO`) and journals (`VJOURNAL`), which could change their UID or reuse one already held in the calendar (#919, #924)
 - Fix a sharee subscribing to their own shared instance of a calendar (`calendars/<sharee>/<instanceUri>`) and reading the owner's PRIVATE and CONFIDENTIAL events in full through the subscription, even after their share was downgraded to free-busy: such a subscription is now refused (GHSA-g357-w92v-552m)
 - Stop serving the source of a calendar subscription to a subscriber who can no longer read it: a sharee whose share was revoked or declined, or a former team calendar member, no longer reads the source through an existing subscription (GET, calendar-query, multiget, sync-collection, JSON REPORT) (#820, #824, #825)
 - Stop sending the real-time event messages (`calendar:event:*`) of a calendar to a subscriber who can no longer read it, as the read path of the subscription already does: nothing once the calendar is unpublished, the share is removed or declined, the free/busy skeleton when only a free/busy share is left. Unpublishing a calendar through a delegated instance now deletes the subscriptions to the owner's instance, as unpublishing it through the owner's instance does (#963)
 - Fix a small well-formed XML body with an empty `<D:prop></D:prop>` (PROPPATCH, MKCOL, ...) holding a PHP worker forever
 - Only the owner and their delegates can read a scheduling inbox: any authenticated user could run a `calendar-query` REPORT on another user's inbox and learn what the invitations it holds contain, one filter at a time. Delivering invitations and free/busy lookups are unchanged
 - Kerberos: principals that the SPNEGO module would hand on altered to the application (cut at a `:`, ending in a newline, or with a realm that only starts with the configured one) are refused, and nginx refuses to start without `auth_gss_format_full` on, or with a configuration that reads `$remote_user` before the SPNEGO module runs

## [2.6.1] - 2026-12-04

### Changed

 - **Behaviour change**: the scheduling inbox items (`schedulingobjects`) expire after 56 days again by default, instead of the 7 days introduced in 2.5.0.7, when `database.schedulingObjectTTLInDays` is absent or null. A deployment that went through 2.5.0.7 with the default has its TTL index set back to 56 days at startup. Set `database.schedulingObjectTTLInDays` explicitly to keep a shorter retention (e.g. `7`)

## [2.6.0] - 2026-12-03

### Performance

 - Saving a recurring event bounded by a simple `COUNT` (e.g. daily or weekly without `BY` parts) no longer walks all its instances to store its time window (#965, #966)

### Bug Fixes

 - One stored object that no longer parses (components nested 16 levels or more deep) no longer makes the time-range REPORTs, the jCal REPORT, the JSON listing and the ICS and text exports of its whole calendar fail: the object is skipped instead (#962)

### Security

 - A subscriber who may no longer read the source calendar (unpublished through a delegate's instance, share removed or declined, or lowered to free/busy) no longer receives the full events of the source in real-time notifications (#964)

## [2.6.0-rc1] - 2026-12-02

### Upgrade instructions

 - The production and test images now load their opcache configuration after Debian's (`15-opcache.ini`), so the tracing JIT (`opcache.jit=1255`) is actually enabled; it was silently off before. Deployments that mount their own opcache configuration should check that it still applies (#950)

### Changed

 - Event messages published for real-time consumers now carry the `syncToken` of the calendar holding the event, so that an event deleted then recreated at the same path with the same content is no longer mistaken for a redelivery of the first one (#944)

### Performance

 - A time-range JSON REPORT no longer expands non-recurring events, which are normalized in place, and parses their `DTSTART` and `DTEND` only once (#952, #957)
 - The user and the domain of the current principal are read once per request instead of up to four times (#953)

### Fixed

 - The JIT of PHP is now enabled in the production and test images: Debian's `opcache.jit=off` no longer overrides the setting (#950)

### Security

 - PRIVATE and CONFIDENTIAL events of a team calendar are no longer served in full to other users reading a member's instance of a public team calendar (GET, PROPFIND, REPORT, JSON listing, export), nor overwritable by them when the public right is write
 - PRIVATE and CONFIDENTIAL events are reduced in the real-time messages (`event`, `rawEvent`, `old_event`) sent to subscribers of a calendar readable through its public right

## [2.5.0.10] - 2026-11-30

### New Features

 - The event messages (`calendar:event:created`, `calendar:event:updated`, ...) carry the `syncToken` of the calendar holding the event, next to its `etag`, as the contact messages already do. The etag depends on the content only: the sync token lets a consumer tell an event deleted then recreated with the same content from a redelivered message. See [doc/storage/RABBITMQ.md](doc/storage/RABBITMQ.md#caldav--calendar-events)
 - ISSUE-931 Technical tokens can replace the `domain-members` ACL through the standard WebDAV `ACL` method, without deleting cards. An empty ACL removes ordinary member access while domain administrators retain access and backend synchronization continues. See [the API documentation](doc/DOMAIN-MEMBERS.md#acl-addressbooksdomainiddomain-members) (#931)
 - ISSUE-844 The PHP-FPM pool logs slow requests to the container log (`executing too slow`, by default after `PHP_FPM_SLOWLOG_TIMEOUT=5s`; `off` disables it). The backtrace and the `slow requests` counter need the `SYS_PTRACE` capability. A dedicated pool serves the FPM `/status` and `/ping` pages, so they still answer when every worker is busy. Nginx serves them on `PHP_FPM_STATUS_LISTEN` (default `127.0.0.1:8081`, never port 80). See [doc/CONFIGURE.md](doc/CONFIGURE.md#php-fpm-slow-log-and-status-page) (#844)
 - ISSUE-437 Expose video conference links through the standard RFC 7986 `CONFERENCE` property — events carrying `X-OPENPAAS-VIDEOCONFERENCE` are decorated upon `PUT` (and upon iTIP delivery) so that external clients (Apple Calendar, iOS, Outlook, ...) display a join button. `X-OPENPAAS-VIDEOCONFERENCE` is kept for Twake clients, and is conversely derived from the `CONFERENCE` property of events created by external clients (#437)
 - Every runtime setting can now be configured from `config.json` instead of the process environment. The `environment` section of `config.json` takes precedence, the process environment is still honoured as a fallback, and the built-in default applies last, so existing deployments keep working untouched. `scripts/generate_config.sh` materializes the whole section, `config.json.default` lists every key with its default value, and [doc/CONFIGURE.md](doc/CONFIGURE.md) documents all of them.
 - Nginx rate limiting: `X-Forwarded-For` is trusted by default to key the limit on the client IP; `NGINX_TRUSTED_PROXIES` can restrict which peers may supply it, `NGINX_TRUSTED_CLIENTS_CIDR` exempts trusted clients such as the Twake Calendar side service, `NGINX_RATE_LIMIT=off` disables rate limiting, and `NGINX_RATE_LIMIT_STATUS` sets the rejection status. Invalid values stop the container at startup. See [doc/CONFIGURE.md](doc/CONFIGURE.md#nginx-rate-limiting)
 - ISSUE-536 The recurrence expansion limit is configurable through `SABRE_MAX_RECURRENCES` (default `3500`, negative disables it), so that long-running recurring series still return their occurrences in recent time ranges. See [doc/CONFIGURE.md](doc/CONFIGURE.md#recurrence-expansion) (#536)
 - ISSUE-425 Auto-provision users upon a DAV request — when an LDAP or impersonated user authenticates successfully but has no entry in the `users` collection yet, the entry is created on the fly (following the twake-calendar-side-service document format) instead of returning a `401`. Gated by the `AUTO_PROVISION` env var (default `true`). Needed upon migrations (#425)

### Performance

 - ISSUE-869 The scheduling inbox items (`schedulingobjects`, a full copy of the event per invitation and meeting update received) now expire after 7 days instead of 56 by default (`database.schedulingObjectTTLInDays`), an estimated 10% of the MongoDB data. Startup applies a changed TTL to the existing index with `collMod`, instead of failing on `IndexOptionsConflict`. Add the missing `schedulingobjects { principaluri, uri }` index: the inbox item lookups and deletions were collection scans (#869)
 - ISSUE-868 The `calendarchanges` and `addressbookchanges` sync logs no longer grow forever: their rows are dated and `scripts/prune-change-logs.php` deletes the ones older than `calendarChangesRetentionInDays` / `addressBookChangesRetentionInDays` days (`database` section of `config.json`, default `90`, `0` disables pruning). It runs in the background at startup (`SABRE_PRUNE_CHANGES_ON_STARTUP`, default `true`) and can be run periodically. Pruning goes by sync token and raises a `prunedsynctoken` watermark on the calendar / address book before deleting: a client whose sync token is below it gets a `403` `DAV:valid-sync-token` and resyncs from scratch (RFC 6578 section 3.2). Migration 4 dates the existing rows from their `_id`. Deleting an address book now also deletes its changes. See [doc/storage/MONGO.md](doc/storage/MONGO.md#calendarchanges) (#868)
 - ISSUE-842 A request on one event no longer reads it from MongoDB once per `nodeExists` check (ACL check, `PUT` create-or-update choice, every realtime message): the existence check now resolves the node through the tree cache. A `GET` of an event goes from 2 `calendarobjects` reads down to 1, a `PUT` update from 4 down to 1 (#842)
 - Listing a calendar (PROPFIND `Depth: 1`, `sync-collection`, `calendar-multiget`) no longer reads the calendar sharing state from MongoDB once per event: the child ACL is computed once per listing. On a 3000 event calendar, a PROPFIND `Depth: 1` goes from 21014 MongoDB commands (~5 s) down to 21 (~50 ms).
 - Same for address books: listing the cards of an address book no longer reads its public right and sharees once per card, and checking that a card exists no longer computes its ACL. On a 3000 card address book, a PROPFIND `Depth: 1` goes from 6018 MongoDB commands down to 20, an `addressbook-multiget` of 500 cards from 2508 down to 510.
 - The read access check of `calendar-multiget` and `addressbook-multiget` REPORTs looks up the requested hrefs in one query per collection instead of one query per href. A `calendar-multiget` of 500 events goes from 4004 MongoDB commands (~1 s) down to 20 (~60 ms), an `addressbook-multiget` of 500 cards down to 14.
 - Multi-get lookups of calendar objects and cards query at most 512 URIs at a time, so that a request carrying thousands of hrefs does not turn into a single query that could hit the database timeout.
 - MongoDB indexes are created once when the container starts (`scripts/create-indexes.php`) instead of on every HTTP request, which sent 14 `createIndexes` commands per request. The `SHOULD_CREATE_INDEX` setting is removed.
 - Add the missing MongoDB indexes: `calendarinstances { calendarid, share_href }` (the sharees and public right lookups of a calendar were collection scans), `sharedaddressbooks { addressbookid, share_href }` and `{ principaluri }`, `addressbooksubscriptions { principaluri }` and `{ source }`. Drop the redundant `calendarobjects { calendarid }` and `cards { addressbookid }`, covered by the `{ calendarid, uri }` and `{ addressbookid, uri }` indexes.

   Upgrade: the new indexes are created at startup. To drop the redundant ones, or if index creation fails at startup, run the `mongosh` script from [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation).
 - Real-time notifications convert each shared event to jCal once per write instead of once per message, which speeds up writes on events with many attendees or subscribers (#860)
 - A VALARM time-range `calendar-query` no longer evaluates every past instance of a long-running recurring event, only those whose reminders can fall in the range (#861)
 - Saving a recurring event bounded by an `UNTIL` no longer walks all its instances to store its time window, which for a long series also hit the recurrence limit and logged an error (#862, #863)
 - The calendar ICS export resolves a time zone definition only when its text has not been seen yet in the export, which speeds up the export of large calendars (#864)

### Changes

 - **Behaviour change**: MongoDB index creation at container startup is retried (`MONGO_INDEX_CREATION_ATTEMPTS`, default `30`, every `MONGO_INDEX_CREATION_RETRY_DELAY` seconds, default `2`) and the container refuses to start when it still fails, instead of starting silently without any index, where every query is a collection scan. Set `MONGO_INDEX_CREATION_REQUIRED=false` to start anyway (with an `ERROR` log). See [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation) (#834)
 - **Behaviour change**: an LDAP infrastructure failure during Basic authentication (server down or unreachable, timeout, server busy/unavailable, service account bind failure, failing search) is now answered `503 Service Unavailable` instead of `401`, so that an outage is no longer mistaken for bad credentials. Only an answer of the directory about the credentials keeps returning `401`. LDAP operations now time out after `LDAP_TIMEOUT` seconds (default `5`) instead of hanging
 - **Behaviour change**: requests rejected by the Nginx rate limit are now answered `429 Too Many Requests` with `Retry-After: 1` and the CORS headers, instead of `503 Service Unavailable`. Clients and monitoring that treat 503 as a rate-limit signal must be updated, or set `NGINX_RATE_LIMIT_STATUS=503` to keep the previous status

### Bug Fixes

 - The bulk free/busy route (`POST /calendars/freebusy`) accepts an optional `timezone` (IANA identifier, `400` when unknown) in which floating dates and times are read. All-day events used to be reported busy from UTC midnight to UTC midnight, so that a booking page offered the first hours of a Paris owner's day off (linagora/twake-calendar-side-service#1200). Without `timezone`, UTC is used as before
 - Sharees (read, read-write, administration) can read the owner's calendar again (`calendarserver:delegatedsource`, e.g. `REPORT /calendars/{ownerId}/{calendarId}.json`): since #411 enforces `{DAV:}read` on JSON REPORTs, they got `403`. The owner's calendar and its events now grant `{DAV:}read`, and only read, to these sharees. PRIVATE / CONFIDENTIAL events stay anonymized for them. Free-busy sharees, declined and revoked shares and other users still get `403`
 - Deleting a calendar now deletes its events. They were left behind in `calendarobjects` because the deletion filtered on an `ObjectId` while the calendar id is stored as a string there. Existing orphans can be listed with `db.calendarobjects.aggregate([{ $lookup: { from: "calendars", let: { id: "$calendarid" }, pipeline: [{ $match: { $expr: { $eq: [{ $toString: "$_id" }, "$$id"] } } }], as: "c" } }, { $match: { c: [] } }, { $count: "orphans" }])`.
 - ISSUE-699 Expanding a single event over a time range (`REPORT` with `match.start` / `match.end` on an event) is answered `422` instead of `500` when the series generates more occurrences than `SABRE_MAX_RECURRENCES` before reaching the range, e.g. an open-ended daily event that started more than ten years before (#699)
 - ISSUE-404 Fix duplicated `DAV`/`X-Sabre-Version` headers in DAV responses — the nginx capability headers are now only emitted for the OPTIONS short-circuit, letting Sabre emit them once (with consistent casing) for proxied responses (#404)
 - ISSUE-800 ACL, MKCOL, MKCALENDAR and XML POST requests whose body holds a `<D:principal>` with an empty or blank `<D:href>` are answered `400` instead of `500` (#803)
 - ISSUE-801 Tighten the attendee-change guard on scheduling: an attendee can no longer move every occurrence of an event by rewriting only the `VTIMEZONE` definition (`X-LIC-LOCATION` or its observances) behind a `TZID`; the resolved start and end instants are now compared (#802)
 - ISSUE-799 A new answer of a participant whose stored e-mail address contains upper-case letters is now propagated to the future overrides of the series (#804)
 - ISSUE-807 Updating a calendar object without any `VEVENT` (e.g. a task) no longer fails with a `500` (#808)
 - A JSON calendar ACL request whose `public_right` is not a string (e.g. `[]` or `{}`) is answered `400` instead of `500` (#816)
 - A team calendar event with a blank or falsy `ORGANIZER` (empty, `0`) is now refused when it has attendees, instead of being accepted and sending invitations with an empty organizer (#817)
 - An ACL request whose ACE principal `<D:href>` is falsy (e.g. `0`) is answered `400` instead of `500` (#818)
 - The single event JSON REPORT answers `422` with the parser message instead of `500` when a stored recurrence rule cannot be expanded, e.g. an RRULE with `WKST=2` delivered through iTIP (#873)
 - A browser or proxy cache no longer serves the vCard or iCalendar text for a jCard or jCal request on the same card or event: responses now `Vary` on `Accept`, jCard and jCal carry their own `ETag`, and `If-None-Match` is evaluated against it (#854)
 - Saving a recurring event bounded by a `COUNT` no longer holds the request for tens of seconds or more when `SABRE_MAX_RECURRENCES` is negative: the computation of its stored time window is now bounded
 - ISSUE-920 Subscriptions stored with a shared instance of a calendar as their source (`calendars/<sharee>/<instanceUri>`), refused since GHSA-g357-w92v-552m, no longer serve nothing silently: migration 7 points them to the owner's instance of the calendar, whose access rules then apply. See [doc/storage/MIGRATIONS.md](doc/storage/MIGRATIONS.md#version-7--remap-the-subscriptions-to-a-shared-instance-of-a-calendar) (#920)
 - A resource listed under both of its addresses (`<id>@<domain>` and its custom address) in an event no longer gets the answer of one line stored on the other and then read back as the administrators' decision: the resource participation guard now follows the resource principal rather than the exact address of the delivery
 - A reply from an attendee listed under two addresses of an event (e.g. a resource with its custom address, or a user with several e-mails) is no longer propagated back to the replier's other address, which could deliver a request into the replier's own copy while its `PUT` was still in progress (#922)
 - A `config.json` mounted read-only no longer prevents the container from starting: it is kept as is, the temporary `config.json` is removed when a start fails, and the whole file is read from `SABRE_CONFIG`. The generated `config.json` is now readable by root and `www-data` only (#934)

### Security

 - Fix users enumerating the event UIDs stored in someone else's calendars through the JSON REPORT on a calendar home: the `uid` must now be a non-empty string (`400` otherwise), and an event the user cannot read answers `404` like a missing one (#821)
 - Fix a team calendar member taking over another member's personal event: an organizer handover is no longer accepted from a copy of the event in a team calendar that reuses its UID (#819)
 - Fix a team calendar member taking over another member's event by rewriting the UID of an older object of the team calendar: a `PUT` that changes the UID of a team calendar object is now refused, and the team calendar UID guards also apply to tasks (`VTODO`) and journals (`VJOURNAL`), which could change their UID or reuse one already held in the calendar (#919, #924)
 - Fix a sharee subscribing to their own shared instance of a calendar (`calendars/<sharee>/<instanceUri>`) and reading the owner's PRIVATE and CONFIDENTIAL events in full through the subscription, even after their share was downgraded to free-busy: such a subscription is now refused (GHSA-g357-w92v-552m)
 - Stop serving the source of a calendar subscription to a subscriber who can no longer read it: a sharee whose share was revoked or declined, or a former team calendar member, no longer reads the source through an existing subscription (GET, calendar-query, multiget, sync-collection, JSON REPORT) (#820, #824, #825)
 - Stop sending the real-time event messages (`calendar:event:*`) of a calendar to a subscriber who can no longer read it, as the read path of the subscription already does: nothing once the calendar is unpublished, the share is removed or declined, the free/busy skeleton when only a free/busy share is left. Unpublishing a calendar through a delegated instance now deletes the subscriptions to the owner's instance, as unpublishing it through the owner's instance does (#963)
 - Fix a small well-formed XML body with an empty `<D:prop></D:prop>` (PROPPATCH, MKCOL, ...) holding a PHP worker forever

## [2.5.0.9] - 2026-11-24

### Performance

 - Sanitising a calendar for a reader no longer copies it when nothing has to be hidden (owner, team member, technical user, or a calendar without a PRIVATE/CONFIDENTIAL event)
 - Exporting calendars whose objects define the same `TZID` many times differently no longer costs a quadratic number of comparisons
 - Resolving the principals of a user no longer lists every member of the user's domains on each request
 - A time-range query on events starts its index scan at the start of the range instead of scanning the whole past of the calendar
 - The JSON REPORT of a period matches each recurring event against the period once, by its expansion, instead of parsing the series twice
 - The public right of a calendar is read once per node instead of on every ACL build

### Bug Fixes

 - An `addressbook-multiget` or `calendar-multiget` naming an unknown card or event, or one of a collection that does not exist (e.g. a deleted calendar), now gets a `404` response for that href instead of no response or a failure of the whole report
 - A `calendar-multiget` with `<c:expand>` keeps answering the other objects when one series cannot be expanded, instead of answering `500`
 - A `sync-collection` with a sync token that is not numeric, or above the current one, is refused instead of listing every change or answering "nothing changed", on calendars and address books
 - A login with an `&` in the local part of the address (e.g. `r&d@example.com`) can sign in again; only the impersonation syntax is refused
 - A contact listing with an empty `sort=` ignores it again instead of answering `400`
 - An address book whose display name or description holds XML child elements is refused, and stored ones are read as text, instead of making every PROPFIND of the address book home answer `500`

### Security

 - Kerberos requests made by web pages of untrusted origins are refused, including CORS-simple `POST`s that the browser would otherwise send with the visitor's Kerberos ticket
 - A sharee who declined a shared calendar no longer receives the full events of its writes in real-time notifications
 - The repair of the stored classification of objects holding a private component is rerun (migration 5), so private overrides written by older replicas during a rolling upgrade are no longer served unsanitised
 - PRIVATE and CONFIDENTIAL tasks and journals are sanitised for readers like private events
 - Updating the sharees of a calendar can no longer set an owner access level (`shared-owner`, `not-shared`), which let a delegated administrator delete the owner's whole calendar
 - A subscription created through `MKCOL` has its source checked whatever XML content type is used
 - A PROPFIND `Depth: 1` on another user's address book home no longer lists the hrefs of their private address books
 - With `PRINCIPAL_PRIVACY`, the members of a domain principal are no longer listed to every user of the tenant, and domain principal searches only match the domains of the caller's tenant
 - The startup scripts no longer print the MongoDB connection URI, password included, when it cannot be parsed
 - `esn.apiRoot` and `esn.calendarRoot` can be set to an HTTPS URL, so that technical tokens and introspection answers no longer have to cross the network unencrypted
 - The production image keeps apt's replay protection (`Check-Valid-Until`) and pins the MongoDB driver and composer
 - An iTIP `COUNTER` no longer reads the calendar object at the request path to mail it as the old event to an address of the sender's choosing
 - A forged `POST /itip` `REPLY` in a resource's name no longer publishes the resource accepted or declined notifications: the status is taken from the resource's own stored copy
 - Scheduling from a team calendar only reaches the attendee copies of the team calendar's own event, so a member can no longer rewrite or cancel the copies of another member's event that reuses its UID (follow-up of #819)
 - Video conference, attachment and photo links are refused when a browser would read them outside the trusted base URL (dot segments, `\`, `%2e` forms)
 - Tighten the attendee-change guard: an attendee can no longer append or keep a rewritten master, drop only some of the organizer's masters, or give overrides a recurrence the organizer did not schedule
 - The read privilege of the hrefs of a multiget is checked as the report reads them, so percent-encoded hrefs, or a base URI other than `/`, no longer skip the check

## [2.5.0.8] - 2026-11-24

### Upgrade instructions

 - The default JWT trust key (`config/esn.key.pub`, the public test key of Apache James) is no longer shipped in the image, so Bearer JWT authentication is no longer enabled by default. Deployments that rely on Bearer tokens must mount their own public key; without one, Bearer tokens are refused (#908)
 - The calendar and address book change logs (`calendarchanges`, `addressbookchanges`) now expire through a TTL index on their date, after `calendarChangesTTLInDays` / `addressBookChangesTTLInDays` (default 90, `0` disables it). A client whose sync token is older than the oldest kept change now gets a `403` on its `sync-collection` and must resynchronize from scratch (#868)

### Changed

 - **Behaviour change**: the calendar and address book change logs expire after 90 days by default (`calendarChangesTTLInDays` / `addressBookChangesTTLInDays`, `0` disables it), instead of growing forever. A `sync-collection` with a sync token older than the oldest kept change is answered `403` (valid-sync-token), so the client resynchronizes from scratch (#871)
 - **Behaviour change**: a resource's participation status (`PARTSTAT`) is no longer taken from the organizer's invitation: the organizer can no longer book a resource without its administrators' approval, nor turn a decline back into an acceptance by editing the event (#913)

### Security

 - Fix real-time messages sent to a delegate still carrying the PRIVATE / CONFIDENTIAL event in `rawEvent` and `old_event`: every copy is now reduced (#871)
 - The technical-token introspection request no longer follows HTTP redirects, which could forward its headers to another origin (#871)
 - Fix any web page being able to read and write the calendars and contacts of a visitor once Kerberos is enabled: `Access-Control-Allow-Credentials` is no longer sent for any origin reflected from the request (#906)
 - Fix free/busy sharees and subscribers of a calendar with the free/busy public right receiving the full event (title, description, attendees, location) in real-time messages: every copy of the event is now reduced to its free/busy skeleton (#905)
 - Stop shipping a default JWT trust key in the image: its signed, never-expiring tokens are public, so Bearer JWT authentication was enabled on every deployment that did not mount its own key (#909)
 - Fix an organizer being able to set the `PARTSTAT` of a resource to `ACCEPTED` and book it without the approval of its administrators (#913)

## [2.5.0.7] - 2026-11-23

### New Features

 - ISSUE-844 The PHP-FPM pool logs slow requests to the container log (`executing too slow`, by default after `PHP_FPM_SLOWLOG_TIMEOUT=5s`; `off` disables it). The backtrace and the `slow requests` counter need the `SYS_PTRACE` capability. A dedicated pool serves the FPM `/status` and `/ping` pages, so they still answer when every worker is busy. Nginx serves them on `PHP_FPM_STATUS_LISTEN` (default `127.0.0.1:8081`, never port 80). See [doc/CONFIGURE.md](doc/CONFIGURE.md#php-fpm-slow-log-and-status-page) (#844)
 - ISSUE-437 Expose video conference links through the standard RFC 7986 `CONFERENCE` property — events carrying `X-OPENPAAS-VIDEOCONFERENCE` are decorated upon `PUT` (and upon iTIP delivery) so that external clients (Apple Calendar, iOS, Outlook, ...) display a join button. `X-OPENPAAS-VIDEOCONFERENCE` is kept for Twake clients, and is conversely derived from the `CONFERENCE` property of events created by external clients (#437)
 - Every runtime setting can now be configured from `config.json` instead of the process environment. The `environment` section of `config.json` takes precedence, the process environment is still honoured as a fallback, and the built-in default applies last, so existing deployments keep working untouched. `scripts/generate_config.sh` materializes the whole section, `config.json.default` lists every key with its default value, and [doc/CONFIGURE.md](doc/CONFIGURE.md) documents all of them.
 - Nginx rate limiting: `X-Forwarded-For` is trusted by default to key the limit on the client IP; `NGINX_TRUSTED_PROXIES` can restrict which peers may supply it, `NGINX_TRUSTED_CLIENTS_CIDR` exempts trusted clients such as the Twake Calendar side service, `NGINX_RATE_LIMIT=off` disables rate limiting, and `NGINX_RATE_LIMIT_STATUS` sets the rejection status. Invalid values stop the container at startup. See [doc/CONFIGURE.md](doc/CONFIGURE.md#nginx-rate-limiting)
 - ISSUE-536 The recurrence expansion limit is configurable through `SABRE_MAX_RECURRENCES` (default `3500`, negative disables it), so that long-running recurring series still return their occurrences in recent time ranges. See [doc/CONFIGURE.md](doc/CONFIGURE.md#recurrence-expansion) (#536)
 - ISSUE-425 Auto-provision users upon a DAV request — when an LDAP or impersonated user authenticates successfully but has no entry in the `users` collection yet, the entry is created on the fly (following the twake-calendar-side-service document format) instead of returning a `401`. Gated by the `AUTO_PROVISION` env var (default `true`). Needed upon migrations (#425)

### Performance

 - ISSUE-869 The scheduling inbox items (`schedulingobjects`, a full copy of the event per invitation and meeting update received) now expire after 7 days instead of 56 by default (`database.schedulingObjectTTLInDays`), an estimated 10% of the MongoDB data. Startup applies a changed TTL to the existing index with `collMod`, instead of failing on `IndexOptionsConflict`. Add the missing `schedulingobjects { principaluri, uri }` index: the inbox item lookups and deletions were collection scans (#869)
 - ISSUE-868 The `calendarchanges` and `addressbookchanges` sync logs no longer grow forever: their rows are dated and `scripts/prune-change-logs.php` deletes the ones older than `calendarChangesRetentionInDays` / `addressBookChangesRetentionInDays` days (`database` section of `config.json`, default `90`, `0` disables pruning). It runs in the background at startup (`SABRE_PRUNE_CHANGES_ON_STARTUP`, default `true`) and can be run periodically. Pruning goes by sync token and raises a `prunedsynctoken` watermark on the calendar / address book before deleting: a client whose sync token is below it gets a `403` `DAV:valid-sync-token` and resyncs from scratch (RFC 6578 section 3.2). Migration 4 dates the existing rows from their `_id`. Deleting an address book now also deletes its changes. See [doc/storage/MONGO.md](doc/storage/MONGO.md#calendarchanges) (#868)
 - ISSUE-842 A request on one event no longer reads it from MongoDB once per `nodeExists` check (ACL check, `PUT` create-or-update choice, every realtime message): the existence check now resolves the node through the tree cache. A `GET` of an event goes from 2 `calendarobjects` reads down to 1, a `PUT` update from 4 down to 1 (#842)
 - Listing a calendar (PROPFIND `Depth: 1`, `sync-collection`, `calendar-multiget`) no longer reads the calendar sharing state from MongoDB once per event: the child ACL is computed once per listing. On a 3000 event calendar, a PROPFIND `Depth: 1` goes from 21014 MongoDB commands (~5 s) down to 21 (~50 ms).
 - Same for address books: listing the cards of an address book no longer reads its public right and sharees once per card, and checking that a card exists no longer computes its ACL. On a 3000 card address book, a PROPFIND `Depth: 1` goes from 6018 MongoDB commands down to 20, an `addressbook-multiget` of 500 cards from 2508 down to 510.
 - The read access check of `calendar-multiget` and `addressbook-multiget` REPORTs looks up the requested hrefs in one query per collection instead of one query per href. A `calendar-multiget` of 500 events goes from 4004 MongoDB commands (~1 s) down to 20 (~60 ms), an `addressbook-multiget` of 500 cards down to 14.
 - Multi-get lookups of calendar objects and cards query at most 512 URIs at a time, so that a request carrying thousands of hrefs does not turn into a single query that could hit the database timeout.
 - MongoDB indexes are created once when the container starts (`scripts/create-indexes.php`) instead of on every HTTP request, which sent 14 `createIndexes` commands per request. The `SHOULD_CREATE_INDEX` setting is removed.
 - Add the missing MongoDB indexes: `calendarinstances { calendarid, share_href }` (the sharees and public right lookups of a calendar were collection scans), `sharedaddressbooks { addressbookid, share_href }` and `{ principaluri }`, `addressbooksubscriptions { principaluri }` and `{ source }`. Drop the redundant `calendarobjects { calendarid }` and `cards { addressbookid }`, covered by the `{ calendarid, uri }` and `{ addressbookid, uri }` indexes.

   Upgrade: the new indexes are created at startup. To drop the redundant ones, or if index creation fails at startup, run the `mongosh` script from [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation).
 - Real-time notifications convert each shared event to jCal once per write instead of once per message, which speeds up writes on events with many attendees or subscribers (#860)
 - A VALARM time-range `calendar-query` no longer evaluates every past instance of a long-running recurring event, only those whose reminders can fall in the range (#861)
 - Saving a recurring event bounded by an `UNTIL` no longer walks all its instances to store its time window, which for a long series also hit the recurrence limit and logged an error (#862, #863)
 - The calendar ICS export resolves a time zone definition only when its text has not been seen yet in the export, which speeds up the export of large calendars (#864)

### Changes

 - **Behaviour change**: MongoDB index creation at container startup is retried (`MONGO_INDEX_CREATION_ATTEMPTS`, default `30`, every `MONGO_INDEX_CREATION_RETRY_DELAY` seconds, default `2`) and the container refuses to start when it still fails, instead of starting silently without any index, where every query is a collection scan. Set `MONGO_INDEX_CREATION_REQUIRED=false` to start anyway (with an `ERROR` log). See [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation) (#834)
 - **Behaviour change**: an LDAP infrastructure failure during Basic authentication (server down or unreachable, timeout, server busy/unavailable, service account bind failure, failing search) is now answered `503 Service Unavailable` instead of `401`, so that an outage is no longer mistaken for bad credentials. Only an answer of the directory about the credentials keeps returning `401`. LDAP operations now time out after `LDAP_TIMEOUT` seconds (default `5`) instead of hanging
 - **Behaviour change**: requests rejected by the Nginx rate limit are now answered `429 Too Many Requests` with `Retry-After: 1` and the CORS headers, instead of `503 Service Unavailable`. Clients and monitoring that treat 503 as a rate-limit signal must be updated, or set `NGINX_RATE_LIMIT_STATUS=503` to keep the previous status
 - **Behaviour change**: the listing of the contacts of an address book that is not cursor paginated answers `400` for a `sort` other than `fn` or `email`, instead of silently listing the cards in an arbitrary order

### Bug Fixes

 - The bulk free/busy route (`POST /calendars/freebusy`) accepts an optional `timezone` (IANA identifier, `400` when unknown) in which floating dates and times are read. All-day events used to be reported busy from UTC midnight to UTC midnight, so that a booking page offered the first hours of a Paris owner's day off (linagora/twake-calendar-side-service#1200). Without `timezone`, UTC is used as before
 - Sharees (read, read-write, administration) can read the owner's calendar again (`calendarserver:delegatedsource`, e.g. `REPORT /calendars/{ownerId}/{calendarId}.json`): since #411 enforces `{DAV:}read` on JSON REPORTs, they got `403`. The owner's calendar and its events now grant `{DAV:}read`, and only read, to these sharees. PRIVATE / CONFIDENTIAL events stay anonymized for them. Free-busy sharees, declined and revoked shares and other users still get `403`
 - Deleting a calendar now deletes its events. They were left behind in `calendarobjects` because the deletion filtered on an `ObjectId` while the calendar id is stored as a string there. Existing orphans can be listed with `db.calendarobjects.aggregate([{ $lookup: { from: "calendars", let: { id: "$calendarid" }, pipeline: [{ $match: { $expr: { $eq: [{ $toString: "$_id" }, "$$id"] } } }], as: "c" } }, { $match: { c: [] } }, { $count: "orphans" }])`.
 - ISSUE-699 Expanding a single event over a time range (`REPORT` with `match.start` / `match.end` on an event) is answered `422` instead of `500` when the series generates more occurrences than `SABRE_MAX_RECURRENCES` before reaching the range, e.g. an open-ended daily event that started more than ten years before (#699)
 - ISSUE-404 Fix duplicated `DAV`/`X-Sabre-Version` headers in DAV responses — the nginx capability headers are now only emitted for the OPTIONS short-circuit, letting Sabre emit them once (with consistent casing) for proxied responses (#404)
 - ISSUE-800 ACL, MKCOL, MKCALENDAR and XML POST requests whose body holds a `<D:principal>` with an empty or blank `<D:href>` are answered `400` instead of `500` (#803)
 - ISSUE-801 Tighten the attendee-change guard on scheduling: an attendee can no longer move every occurrence of an event by rewriting only the `VTIMEZONE` definition (`X-LIC-LOCATION` or its observances) behind a `TZID`; the resolved start and end instants are now compared (#802)
 - ISSUE-799 A new answer of a participant whose stored e-mail address contains upper-case letters is now propagated to the future overrides of the series (#804)
 - ISSUE-807 Updating a calendar object without any `VEVENT` (e.g. a task) no longer fails with a `500` (#808)
 - A JSON calendar ACL request whose `public_right` is not a string (e.g. `[]` or `{}`) is answered `400` instead of `500` (#816)
 - A team calendar event with a blank or falsy `ORGANIZER` (empty, `0`) is now refused when it has attendees, instead of being accepted and sending invitations with an empty organizer (#817)
 - An ACL request whose ACE principal `<D:href>` is falsy (e.g. `0`) is answered `400` instead of `500` (#818)
 - The single event JSON REPORT answers `422` with the parser message instead of `500` when a stored recurrence rule cannot be expanded, e.g. an RRULE with `WKST=2` delivered through iTIP (#873)
 - A browser or proxy cache no longer serves the vCard or iCalendar text for a jCard or jCal request on the same card or event: responses now `Vary` on `Accept`, jCard and jCal carry their own `ETag`, and `If-None-Match` is evaluated against it (#854)
 - Saving a recurring event bounded by a `COUNT` no longer holds the request for tens of seconds or more when `SABRE_MAX_RECURRENCES` is negative: the computation of its stored time window is now bounded
 - ISSUE-920 Subscriptions stored with a shared instance of a calendar as their source (`calendars/<sharee>/<instanceUri>`), refused since GHSA-g357-w92v-552m, no longer serve nothing silently: migration 7 points them to the owner's instance of the calendar, whose access rules then apply. See [doc/storage/MIGRATIONS.md](doc/storage/MIGRATIONS.md#version-7--remap-the-subscriptions-to-a-shared-instance-of-a-calendar) (#920)
 - A non-string address book name or description in the JSON API is now refused instead of being stored, which made every PROPFIND asking its display name, including the listing of the whole address book home, fail with a `500` and hid all the user's address books
 - A vCard 3.0 `PHOTO` given as a `data:` URI without `VALUE=URI` is now filtered like other inline photos instead of being stored
 - A `calendar-query` REPORT with `<c:expand>` skips an object that cannot be expanded (e.g. an unbounded `FREQ=SECONDLY` rule exceeding the recurrence limit) instead of answering `500` for the whole calendar
 - An attendee's reply is no longer refused with "Attendees are not allowed to change ORGANIZER" when their client does not echo the `SCHEDULE-STATUS` parameter the server stored on the `ORGANIZER` of their copy
 - An e-mail address of several thousand characters (e.g. the sender or a recipient of a `POST /itip`) no longer makes the user lookup fail with a `500`
 - A `calendar-multiget` naming an object that does not exist now answers a `404` response for that href, as RFC 4791 section 7.9 requires, so that a syncing client can tell a deleted object from a dropped answer
 - A `GET` of a calendar with `Accept: text/calendar` keeps the `VTIMEZONE` of every object, so that no `TZID` is left undefined and two objects defining a `TZID` differently are no longer served as sharing one zone
 - A sync token that is not a non-negative integer is refused, so that the client resyncs, instead of being answered every change since the start with a fresh token
 - One unknown user among those requested no longer makes `POST /calendars/freebusy` answer `404` for everybody: the unknown user is left out of the answer

### Security

 - Fix users enumerating the event UIDs stored in someone else's calendars through the JSON REPORT on a calendar home: the `uid` must now be a non-empty string (`400` otherwise), and an event the user cannot read answers `404` like a missing one (#821)
 - Fix a team calendar member taking over another member's personal event: an organizer handover is no longer accepted from a copy of the event in a team calendar that reuses its UID (#819)
 - Stop serving the source of a calendar subscription to a subscriber who can no longer read it: a sharee whose share was revoked or declined, or a former team calendar member, no longer reads the source through an existing subscription (GET, calendar-query, multiget, sync-collection, JSON REPORT) (#820, #824, #825)
 - Fix a small well-formed XML body with an empty `<D:prop></D:prop>` (PROPPATCH, MKCOL, ...) holding a PHP worker forever
 - A `javascript:` or other script link is no longer stored or mirrored as a video conference (`CONFERENCE`, `X-OPENPAAS-VIDEOCONFERENCE`) and sent to attendees, whether or not `TRUSTED_VIDEO_URL_BASE` is set
 - The `403` of `GET /addressbooks.json` and of the domain members write guard no longer carries the caller's authentication context (tenant type, user and domain ids) in its message
 - Fix a Basic login carrying the impersonation separator `&` that is not an administrator impersonation (e.g. `alice@x&bob@x`) being authenticated as the part before it: it is now refused with Bad credentials
 - A `PROPFIND` `Depth: 1` on another user's calendar home no longer lists the hrefs, hence the names, of the calendars the caller cannot read
 - A calendar home, user principal or resource whose record carries no domain is no longer served to every tenant (#874, #875)
 - Fix a Kerberos principal signing in as the user who holds the address made of its name, even as an alias or a secondary address: with `LDAP_SERVER` set, the principal is now resolved through the directory like Basic authentication, and `LDAP_FILTER` is honoured (#859, #866)

## [2.5.0.6] - 2026-11-19

### New Features

 - ISSUE-483 Authenticate with Kerberos (#829)

### Performance

 - Scheduling resolves the e-mail addresses of all the recipients of an operation together instead of one lookup per address (#851)

### Bug Fixes

 - The technical user used by the side service (resource participation, auto-accept, exports, reindexing) now reads PRIVATE and CONFIDENTIAL events in full instead of sanitized "Busy" events, so resource attendees are no longer missing and exports and the search index hold the real events (#853)
 - Answer 400 instead of 500 to a JSON PROPFIND or PROPPATCH on an address book with a missing or invalid body (#855)

### Security

 - The PHP-FPM status page (`/status`, `/ping`) is now only enabled in development by default, so it is no longer answered anonymously on the public port 80, where it exposed the URI and user of every request under way across tenants (#856)

## [2.5.0.5] - 2026-11-18

### New Features

 - ISSUE-844 The PHP-FPM pool logs slow requests to the container log (`executing too slow`, by default after `PHP_FPM_SLOWLOG_TIMEOUT=5s`; `off` disables it). The backtrace and the `slow requests` counter need the `SYS_PTRACE` capability. A dedicated pool serves the FPM `/status` and `/ping` pages, so they still answer when every worker is busy. Nginx serves them on `PHP_FPM_STATUS_LISTEN` (default `127.0.0.1:8081`, never port 80). See [doc/CONFIGURE.md](doc/CONFIGURE.md#php-fpm-slow-log-and-status-page) (#844)
 - ISSUE-437 Expose video conference links through the standard RFC 7986 `CONFERENCE` property — events carrying `X-OPENPAAS-VIDEOCONFERENCE` are decorated upon `PUT` (and upon iTIP delivery) so that external clients (Apple Calendar, iOS, Outlook, ...) display a join button. `X-OPENPAAS-VIDEOCONFERENCE` is kept for Twake clients, and is conversely derived from the `CONFERENCE` property of events created by external clients (#437)
 - Every runtime setting can now be configured from `config.json` instead of the process environment. The `environment` section of `config.json` takes precedence, the process environment is still honoured as a fallback, and the built-in default applies last, so existing deployments keep working untouched. `scripts/generate_config.sh` materializes the whole section, `config.json.default` lists every key with its default value, and [doc/CONFIGURE.md](doc/CONFIGURE.md) documents all of them.
 - Nginx rate limiting: `X-Forwarded-For` is trusted by default to key the limit on the client IP; `NGINX_TRUSTED_PROXIES` can restrict which peers may supply it, `NGINX_TRUSTED_CLIENTS_CIDR` exempts trusted clients such as the Twake Calendar side service, `NGINX_RATE_LIMIT=off` disables rate limiting, and `NGINX_RATE_LIMIT_STATUS` sets the rejection status. Invalid values stop the container at startup. See [doc/CONFIGURE.md](doc/CONFIGURE.md#nginx-rate-limiting)
 - ISSUE-536 The recurrence expansion limit is configurable through `SABRE_MAX_RECURRENCES` (default `3500`, negative disables it), so that long-running recurring series still return their occurrences in recent time ranges. See [doc/CONFIGURE.md](doc/CONFIGURE.md#recurrence-expansion) (#536)
 - ISSUE-425 Auto-provision users upon a DAV request — when an LDAP or impersonated user authenticates successfully but has no entry in the `users` collection yet, the entry is created on the fly (following the twake-calendar-side-service document format) instead of returning a `401`. Gated by the `AUTO_PROVISION` env var (default `true`). Needed upon migrations (#425)

### Performance

 - ISSUE-869 The scheduling inbox items (`schedulingobjects`, a full copy of the event per invitation and meeting update received) now expire after 7 days instead of 56 by default (`database.schedulingObjectTTLInDays`), an estimated 10% of the MongoDB data. Startup applies a changed TTL to the existing index with `collMod`, instead of failing on `IndexOptionsConflict`. Add the missing `schedulingobjects { principaluri, uri }` index: the inbox item lookups and deletions were collection scans (#869)
 - ISSUE-842 A request on one event no longer reads it from MongoDB once per `nodeExists` check (ACL check, `PUT` create-or-update choice, every realtime message): the existence check now resolves the node through the tree cache. A `GET` of an event goes from 2 `calendarobjects` reads down to 1, a `PUT` update from 4 down to 1 (#842)
 - Listing a calendar (PROPFIND `Depth: 1`, `sync-collection`, `calendar-multiget`) no longer reads the calendar sharing state from MongoDB once per event: the child ACL is computed once per listing. On a 3000 event calendar, a PROPFIND `Depth: 1` goes from 21014 MongoDB commands (~5 s) down to 21 (~50 ms).
 - Same for address books: listing the cards of an address book no longer reads its public right and sharees once per card, and checking that a card exists no longer computes its ACL. On a 3000 card address book, a PROPFIND `Depth: 1` goes from 6018 MongoDB commands down to 20, an `addressbook-multiget` of 500 cards from 2508 down to 510.
 - The read access check of `calendar-multiget` and `addressbook-multiget` REPORTs looks up the requested hrefs in one query per collection instead of one query per href. A `calendar-multiget` of 500 events goes from 4004 MongoDB commands (~1 s) down to 20 (~60 ms), an `addressbook-multiget` of 500 cards down to 14.
 - Multi-get lookups of calendar objects and cards query at most 512 URIs at a time, so that a request carrying thousands of hrefs does not turn into a single query that could hit the database timeout.
 - MongoDB indexes are created once when the container starts (`scripts/create-indexes.php`) instead of on every HTTP request, which sent 14 `createIndexes` commands per request. The `SHOULD_CREATE_INDEX` setting is removed.
 - Add the missing MongoDB indexes: `calendarinstances { calendarid, share_href }` (the sharees and public right lookups of a calendar were collection scans), `sharedaddressbooks { addressbookid, share_href }` and `{ principaluri }`, `addressbooksubscriptions { principaluri }` and `{ source }`. Drop the redundant `calendarobjects { calendarid }` and `cards { addressbookid }`, covered by the `{ calendarid, uri }` and `{ addressbookid, uri }` indexes.

   Upgrade: the new indexes are created at startup. To drop the redundant ones, or if index creation fails at startup, run the `mongosh` script from [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation).
 - Resolving a user principal no longer reads every user of the domain to list the members of its group principals, which nothing used (#836)
 - ISSUE-837 A time-range `calendar-query` with a start and an end no longer parses every row: single events (no `RRULE` nor `RDATE`) are answered from the stored occurrence window, and only recurring events are filtered further (#840)
 - ISSUE-835 The default address books and calendar of a user are provisioned once per principal (remembered for an hour in APCu) instead of listing the user's address books and calendars on every authenticated request (#841)
 - ISSUE-843 A free-busy query (`REPORT free-busy-query`) reads the events of the calendar with the time-range query instead of one MongoDB read per busy event (#846)
 - Looking up users by e-mail address uses the `accounts.emails` index, falling back to the case-insensitive search only when nothing matches exactly (#848)

### Changes

 - **Behaviour change**: MongoDB index creation at container startup is retried (`MONGO_INDEX_CREATION_ATTEMPTS`, default `30`, every `MONGO_INDEX_CREATION_RETRY_DELAY` seconds, default `2`) and the container refuses to start when it still fails, instead of starting silently without any index, where every query is a collection scan. Set `MONGO_INDEX_CREATION_REQUIRED=false` to start anyway (with an `ERROR` log). See [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation) (#834)
 - **Behaviour change**: an LDAP infrastructure failure during Basic authentication (server down or unreachable, timeout, server busy/unavailable, service account bind failure, failing search) is now answered `503 Service Unavailable` instead of `401`, so that an outage is no longer mistaken for bad credentials. Only an answer of the directory about the credentials keeps returning `401`. LDAP operations now time out after `LDAP_TIMEOUT` seconds (default `5`) instead of hanging
 - **Behaviour change**: requests rejected by the Nginx rate limit are now answered `429 Too Many Requests` with `Retry-After: 1` and the CORS headers, instead of `503 Service Unavailable`. Clients and monitoring that treat 503 as a rate-limit signal must be updated, or set `NGINX_RATE_LIMIT_STATUS=503` to keep the previous status

### Bug Fixes

 - The bulk free/busy route (`POST /calendars/freebusy`) accepts an optional `timezone` (IANA identifier, `400` when unknown) in which floating dates and times are read. All-day events used to be reported busy from UTC midnight to UTC midnight, so that a booking page offered the first hours of a Paris owner's day off (linagora/twake-calendar-side-service#1200). Without `timezone`, UTC is used as before
 - Sharees (read, read-write, administration) can read the owner's calendar again (`calendarserver:delegatedsource`, e.g. `REPORT /calendars/{ownerId}/{calendarId}.json`): since #411 enforces `{DAV:}read` on JSON REPORTs, they got `403`. The owner's calendar and its events now grant `{DAV:}read`, and only read, to these sharees. PRIVATE / CONFIDENTIAL events stay anonymized for them. Free-busy sharees, declined and revoked shares and other users still get `403`
 - Deleting a calendar now deletes its events. They were left behind in `calendarobjects` because the deletion filtered on an `ObjectId` while the calendar id is stored as a string there. Existing orphans can be listed with `db.calendarobjects.aggregate([{ $lookup: { from: "calendars", let: { id: "$calendarid" }, pipeline: [{ $match: { $expr: { $eq: [{ $toString: "$_id" }, "$$id"] } } }], as: "c" } }, { $match: { c: [] } }, { $count: "orphans" }])`.
 - ISSUE-699 Expanding a single event over a time range (`REPORT` with `match.start` / `match.end` on an event) is answered `422` instead of `500` when the series generates more occurrences than `SABRE_MAX_RECURRENCES` before reaching the range, e.g. an open-ended daily event that started more than ten years before (#699)
 - ISSUE-404 Fix duplicated `DAV`/`X-Sabre-Version` headers in DAV responses — the nginx capability headers are now only emitted for the OPTIONS short-circuit, letting Sabre emit them once (with consistent casing) for proxied responses (#404)
 - ISSUE-800 ACL, MKCOL, MKCALENDAR and XML POST requests whose body holds a `<D:principal>` with an empty or blank `<D:href>` are answered `400` instead of `500` (#803)
 - ISSUE-801 Tighten the attendee-change guard on scheduling: an attendee can no longer move every occurrence of an event by rewriting only the `VTIMEZONE` definition (`X-LIC-LOCATION` or its observances) behind a `TZID`; the resolved start and end instants are now compared (#802)
 - ISSUE-799 A new answer of a participant whose stored e-mail address contains upper-case letters is now propagated to the future overrides of the series (#804)
 - ISSUE-807 Updating a calendar object without any `VEVENT` (e.g. a task) no longer fails with a `500` (#808)
 - A JSON calendar ACL request whose `public_right` is not a string (e.g. `[]` or `{}`) is answered `400` instead of `500` (#816)
 - A team calendar event with a blank or falsy `ORGANIZER` (empty, `0`) is now refused when it has attendees, instead of being accepted and sending invitations with an empty organizer (#817)
 - An ACL request whose ACE principal `<D:href>` is falsy (e.g. `0`) is answered `400` instead of `500` (#818)
 - ISSUE-763 PROPFIND and PROPPATCH requests whose well-formed XML body misses an element or attribute (empty `propertyupdate`, `comp-filter` without name, `CS:share` without `href`, text `supported-calendar-component-set`) are answered `400` instead of `500` (#832)
 - ISSUE-831 A resource named `.` or `..` (once percent-decoded, e.g. `PUT .../book/%2E`) is refused: such a card was listed back as `.../book/.`, which clients resolve to the address book itself, so deleting it deleted the whole address book (#833)

### Security

 - Fix a Kerberos principal signing in as the user who holds the address made of its name, even as an alias or a secondary address: with an LDAP directory, the principal is now resolved to the `mail` of its single directory entry (`KERBEROS_LDAP_PRINCIPAL_FILTER`, default `(uid={user})`, ANDed with `LDAP_FILTER`); without one, the address must be the primary address of exactly one user. As in James, a principal whose name is not lower case, and a `KERBEROS_REALM_DOMAINS` that maps two realms onto the same domain, are now refused. See [doc/CONFIGURE.md](doc/CONFIGURE.md#kerberos-authentication) (#859)
 - Fix users enumerating the event UIDs stored in someone else's calendars through the JSON REPORT on a calendar home: the `uid` must now be a non-empty string (`400` otherwise), and an event the user cannot read answers `404` like a missing one (#821)
 - Fix a team calendar member taking over another member's personal event: an organizer handover is no longer accepted from a copy of the event in a team calendar that reuses its UID (#819)
 - Stop serving the source of a calendar subscription to a subscriber who can no longer read it: a sharee whose share was revoked or declined, or a former team calendar member, no longer reads the source through an existing subscription (GET, calendar-query, multiget, sync-collection, JSON REPORT) (#820, #824, #825)

## [2.5.0.3] - 2026-11-13

### Security

 - Fix any user knowing the UID of an event being able to rewrite another user's copy of it (time, location, ORGANIZER...) with an iTIP REQUEST that lists the stored organizer as an attendee: a REQUEST from someone other than the organizer is now refused unless it hands over a team calendar event (#812)

## [2.5.0.2] - 2026-11-12

### New Features

 - ISSUE-437 Expose video conference links through the standard RFC 7986 `CONFERENCE` property — events carrying `X-OPENPAAS-VIDEOCONFERENCE` are decorated upon `PUT` (and upon iTIP delivery) so that external clients (Apple Calendar, iOS, Outlook, ...) display a join button. `X-OPENPAAS-VIDEOCONFERENCE` is kept for Twake clients, and is conversely derived from the `CONFERENCE` property of events created by external clients (#437)
 - Every runtime setting can now be configured from `config.json` instead of the process environment. The `environment` section of `config.json` takes precedence, the process environment is still honoured as a fallback, and the built-in default applies last, so existing deployments keep working untouched. `scripts/generate_config.sh` materializes the whole section, `config.json.default` lists every key with its default value, and [doc/CONFIGURE.md](doc/CONFIGURE.md) documents all of them.
 - Nginx rate limiting: `X-Forwarded-For` is trusted by default to key the limit on the client IP; `NGINX_TRUSTED_PROXIES` can restrict which peers may supply it, `NGINX_TRUSTED_CLIENTS_CIDR` exempts trusted clients such as the Twake Calendar side service, `NGINX_RATE_LIMIT=off` disables rate limiting, and `NGINX_RATE_LIMIT_STATUS` sets the rejection status. Invalid values stop the container at startup. See [doc/CONFIGURE.md](doc/CONFIGURE.md#nginx-rate-limiting)
 - ISSUE-536 The recurrence expansion limit is configurable through `SABRE_MAX_RECURRENCES` (default `3500`, negative disables it), so that long-running recurring series still return their occurrences in recent time ranges. See [doc/CONFIGURE.md](doc/CONFIGURE.md#recurrence-expansion) (#536)
 - ISSUE-425 Auto-provision users upon a DAV request — when an LDAP or impersonated user authenticates successfully but has no entry in the `users` collection yet, the entry is created on the fly (following the twake-calendar-side-service document format) instead of returning a `401`. Gated by the `AUTO_PROVISION` env var (default `true`). Needed upon migrations (#425)
 - The `sabre:contact:updated` real-time notification now also carries the card as it was before the update (`oldcarddata`), so consumers that keep data derived from a card, such as TMail's auto-complete index of domain members, can tell which email addresses the update removed. The field is optional and only added: existing consumers ignore it

### Performance

 - Listing a calendar (PROPFIND `Depth: 1`, `sync-collection`, `calendar-multiget`) no longer reads the calendar sharing state from MongoDB once per event: the child ACL is computed once per listing. On a 3000 event calendar, a PROPFIND `Depth: 1` goes from 21014 MongoDB commands (~5 s) down to 21 (~50 ms).
 - Same for address books: listing the cards of an address book no longer reads its public right and sharees once per card, and checking that a card exists no longer computes its ACL. On a 3000 card address book, a PROPFIND `Depth: 1` goes from 6018 MongoDB commands down to 20, an `addressbook-multiget` of 500 cards from 2508 down to 510.
 - The read access check of `calendar-multiget` and `addressbook-multiget` REPORTs looks up the requested hrefs in one query per collection instead of one query per href. A `calendar-multiget` of 500 events goes from 4004 MongoDB commands (~1 s) down to 20 (~60 ms), an `addressbook-multiget` of 500 cards down to 14.
 - Multi-get lookups of calendar objects and cards query at most 512 URIs at a time, so that a request carrying thousands of hrefs does not turn into a single query that could hit the database timeout.
 - MongoDB indexes are created once when the container starts (`scripts/create-indexes.php`) instead of on every HTTP request, which sent 14 `createIndexes` commands per request. The `SHOULD_CREATE_INDEX` setting is removed.
 - Add the missing MongoDB indexes: `calendarinstances { calendarid, share_href }` (the sharees and public right lookups of a calendar were collection scans), `sharedaddressbooks { addressbookid, share_href }` and `{ principaluri }`, `addressbooksubscriptions { principaluri }` and `{ source }`. Drop the redundant `calendarobjects { calendarid }` and `cards { addressbookid }`, covered by the `{ calendarid, uri }` and `{ addressbookid, uri }` indexes.

   Upgrade: the new indexes are created at startup. To drop the redundant ones, or if index creation fails at startup, run the `mongosh` script from [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation).

### Changes

 - **Behaviour change**: an LDAP infrastructure failure during Basic authentication (server down or unreachable, timeout, server busy/unavailable, service account bind failure, failing search) is now answered `503 Service Unavailable` instead of `401`, so that an outage is no longer mistaken for bad credentials. Only an answer of the directory about the credentials keeps returning `401`. LDAP operations now time out after `LDAP_TIMEOUT` seconds (default `5`) instead of hanging
 - **Behaviour change**: requests rejected by the Nginx rate limit are now answered `429 Too Many Requests` with `Retry-After: 1` and the CORS headers, instead of `503 Service Unavailable`. Clients and monitoring that treat 503 as a rate-limit signal must be updated, or set `NGINX_RATE_LIMIT_STATUS=503` to keep the previous status

### Bug Fixes

 - The bulk free/busy route (`POST /calendars/freebusy`) accepts an optional `timezone` (IANA identifier, `400` when unknown) in which floating dates and times are read. All-day events used to be reported busy from UTC midnight to UTC midnight, so that a booking page offered the first hours of a Paris owner's day off (linagora/twake-calendar-side-service#1200). Without `timezone`, UTC is used as before
 - Sharees (read, read-write, administration) can read the owner's calendar again (`calendarserver:delegatedsource`, e.g. `REPORT /calendars/{ownerId}/{calendarId}.json`): since #411 enforces `{DAV:}read` on JSON REPORTs, they got `403`. The owner's calendar and its events now grant `{DAV:}read`, and only read, to these sharees. PRIVATE / CONFIDENTIAL events stay anonymized for them. Free-busy sharees, declined and revoked shares and other users still get `403`
 - Deleting a calendar now deletes its events. They were left behind in `calendarobjects` because the deletion filtered on an `ObjectId` while the calendar id is stored as a string there. Existing orphans can be listed with `db.calendarobjects.aggregate([{ $lookup: { from: "calendars", let: { id: "$calendarid" }, pipeline: [{ $match: { $expr: { $eq: [{ $toString: "$_id" }, "$$id"] } } }], as: "c" } }, { $match: { c: [] } }, { $count: "orphans" }])`.
 - ISSUE-699 Expanding a single event over a time range (`REPORT` with `match.start` / `match.end` on an event) is answered `422` instead of `500` when the series generates more occurrences than `SABRE_MAX_RECURRENCES` before reaching the range, e.g. an open-ended daily event that started more than ten years before (#699)
 - ISSUE-404 Fix duplicated `DAV`/`X-Sabre-Version` headers in DAV responses — the nginx capability headers are now only emitted for the OPTIONS short-circuit, letting Sabre emit them once (with consistent casing) for proxied responses (#404)
 - ISSUE-800 ACL, MKCOL, MKCALENDAR and XML POST requests whose body holds a `<D:principal>` with an empty or blank `<D:href>` are answered `400` instead of `500` (#803)
 - ISSUE-801 Tighten the attendee-change guard on scheduling: an attendee can no longer move every occurrence of an event by rewriting only the `VTIMEZONE` definition (`X-LIC-LOCATION` or its observances) behind a `TZID`; the resolved start and end instants are now compared (#802)
 - ISSUE-799 A new answer of a participant whose stored e-mail address contains upper-case letters is now propagated to the future overrides of the series (#804)
 - ISSUE-807 Updating a calendar object without any `VEVENT` (e.g. a task) no longer fails with a `500` (#808)

## [2.5.0.1] - 2026-11-11

### New Features

 - ISSUE-380 Add an offload mode for binary attachments: inline attachments uploaded with an event PUT can be sent to TDrive
 - Configurable Nginx request body limit (default stays at 1 MiB), so deployments can raise it to accept Base64 calendar attachments

### Bug Fixes

 - Tighten the RFC 6638 attendee-change guard: an attendee can no longer change the master's recurrence rule (RRULE, RDATE, EXDATE) to give their copy occurrences the organizer never scheduled (#795)
 - Fix occurrences shifted to a different time for readers expanding in UTC when an attendee's override swapped a zoned DTSTART / DTEND for a floating one (#794)

## [2.5.0] - 2026-11-07

### Security

 - Fix private occurrences of a public recurring event being stored as public and served unsanitised to delegates, sharees, public readers and subscribers: an object is now classified private when any of its components is
 - Refuse writes and deletions by a delegate with write access on an object holding a private occurrence of a public series: every VEVENT is now checked, not only the first

### Fixed

 - Fix a VALARM time-range calendar-query hiding the later reminders of a recurring event when an override has no VALARM, as many clients write it when moving one occurrence
 - Fix the calendar ICS export answering 500 (or including bogus entries) when a stored object contains a property named VTIMEZONE, VEVENT, VTODO or VJOURNAL: only components are now merged
 - Fix the calendar ICS export giving the wrong time to events of an object whose TZID is defined with different rules than an earlier exported object: every distinct definition of a TZID is now kept

## [2.4.7.15] - 2026-11-06

### Bug Fixes

 - ISSUE-749 Fix `sabre:contact:*` notifications for writes made through an address book subscription, and clean up the deleted messages (#780)

## [2.4.7.14] - 2026-11-05

### New Features

 - ISSUE-732 Add the address book sync token and card etag to `sabre:contact:*` real-time notifications (#734)

### Bug Fixes

 - Publish the stored event paths in real-time notifications after iTIP delivery (#711, #746)
 - Answer 400 instead of 500 on an invalid `match.start` / `match.end` time range in the JSON calendar REPORT, event expansion and free-busy-query (#751)
 - Answer 400 instead of 500 on a subscription source href whose path is not absolute (#762)
 - Answer 400 instead of 500 on REPORT bodies with ill-typed content (#760)
 - Answer 400 instead of 500 on an empty WebDAV share-resource POST body (#764)
 - Fix a DECLINED sharee of a resource or team calendar still getting read and write access on the owner's calendar (#759)
 - Refuse in strict mode RRULEs that cannot be expanded (`COUNT=0`, `INTERVAL=0`, unknown part, out of range `BY*` value) with a 400 instead of storing events that fail on every expansion (#761)
 - ISSUE-755 Fix JSON expansion dropping `DURATION` events that start before the beginning of the range; an all-day event without `DTEND` nor `DURATION` now lasts one day (#755)
 - Fix calendar-query REPORTs missing recurring events whose `RDATE` is earlier than `DTSTART`
 - Fix untrusted `CONFERENCE` video links being stored and `ATTACH` properties answering 500 when the property name is malformed (`..CONFERENCE`, `..ATTACH`)
 - Refuse a PUT update that takes the UID of another object of a team calendar (#757)

### Security

 - Fix an attendee bypassing the change guard by sending duplicate overrides for the same `RECURRENCE-ID`, allowing renaming, moving or relocating an instance (GHSA-h96c-v97v-h9mc)
 - Never deserialise a malformed MKCALENDAR or ACL body before it is validated, which could hold a PHP worker forever (GHSA-jcjh)

## [2.4.7.13] - 2026-11-03

### Bug Fixes

 - POST /itip now answers 400 for an iTIP method the server does not handle (only REQUEST, REPLY, CANCEL and COUNTER are accepted) instead of delivering it and ending in a 500 (#714)
 - Do not publish real-time event, alarm and search-indexing messages after a failed local iTIP delivery (#712)
 - Do not fail the home PROPFIND with a 500 for Thunderbird, DAVx5 and JSON clients when a shared calendar or address book has a display name that is not a plain string (#710)
 - Tolerate an iTIP REPLY whose RECURRENCE-ID is not a valid date-time instead of failing with a 500; the delivery is refused with a 5.3 schedule status (#721)
 - Bulk free/busy requests no longer fail with a 500 for every requested user when one event exceeds the recurrence limit; that event is skipped (#703)
 - Answer 400 instead of 500 for an event whose DTSTART or DTEND has an invalid value type when the other is missing (#700)
 - JSON listings and REPORTs no longer answer 200 with an empty body when a contact or event holds non-UTF-8 bytes in a parameter value; invalid bytes are substituted (#701, #730)
 - Validate the sharee `dav:href` on the JSON calendar sharing API: it must be a valid `mailto:` URI (#635, #649)
 - Address book subscriptions are only listed while their source address book is still published
 - Address book subscription rights are bounded by the current publication of the source: a subscription no longer keeps write access after the owner republishes read-only, nor reads contacts after unpublishing
 - Ill-formed XML bodies on MKCOL, MKCALENDAR, ACL and POST requests are now rejected instead of making the request hang
 - Contacts without `fn_sort` / `email_sort` are no longer skipped or listed twice in paginated contact listings (#702)
 - Reject attendee changes of the RECURRENCE-ID timezone form, and handle ORGANIZER properties with VALUE=TEXT when comparing attendee changes
 - Unprocessable local iTIP deliveries are reported as scheduling failures (status 5.0) instead of 500 errors (#705, #725)
 - The delegated source of an address book is only exposed in JSON to authorized readers
 - Preserve property value types when sanitizing private events
 - Validate event UIDs and supported recurrence frequencies in strict validation mode
 - Preserve alternative conference links across repeated writes
 - Reject malformed photo names when filtering contacts
 - An iTIP REPLY keeps its RECURRENCE-ID when the master generates that occurrence, and is only remapped onto a single moved override (#722, #709, #740, #741)
 - Answer 422 instead of 500 when expanding an event exceeds the recurrence limit (#699, #731)
 - Index the instances of an override's own RRULE so the last occurrence covers its later instances (#697)
 - POST /itip no longer answers 500 for ATTENDEE or ORGANIZER properties that are not calendar addresses (#707, #723, #739, #742)

## [2.4.7.12] - 2026-11-03

### Bug Fixes

 - Publish iTIP and real-time messages as JSON even when parameters such as an ATTENDEE CN are not UTF-8, instead of publishing an empty message that lost the invitation or event notification (#598, #612, #616)
 - Do not fail on a vCard with an empty FN when saving a contact (#604)
 - Do not percent-encode hrefs twice in the Thunderbird / DAVx5 / JSON rewrite of PROPFIND responses (#610)
 - Keep the PROPFIND rewrite for mobile clients working when a display name holds XML-illegal characters, when one href cannot be resolved, or when the body holds a subscription source (#608, #611, #617, #618, #619)
 - ISSUE-603 Reject DTSTART/DTEND/RECURRENCE-ID/EXDATE that are not date-times with a 400 instead of a 500
 - Reject VEVENTs whose DTSTART, DTEND or DURATION cannot be read with a 400 instead of a 500 (#600, #627)
 - Make calendar-query results match Sabre's filter semantics exactly: an event ending at the start of the range is no longer returned, and component names are matched case-insensitively (#602)
 - Fix the stored occurrence window for events with a negative DURATION and for RDATE-only recurring events (#601, #626)
 - Answer 400 instead of 500 to malformed `POST /calendars/freebusy` requests (#622)
 - Answer 400 instead of 500 to malformed `POST /itip` payloads, to iTIP messages holding no VEVENT, and to attachments whose components carry another UID than the payload (#606, #620, #704, #706)
 - Read resource replies leniently: a missing or lower-case PARTSTAT, a sender differing only by case, or a reply without VEVENT no longer breaks `POST /itip` or is ignored (#713)
 - Do not notify invitees without an instance of the shared calendar on another calendar's path, nor fail the owner's write (#640, #643)
 - Keep one VEVENT per occurrence when merging several REPLYs for the same recurrence (#633, #650)
 - Leave disabled delegated group address books out of the contacts listing (#652, #659)
 - Resolve user, group, resource and team calendar addresses only on an exact match (resource addresses with another domain, and non-ASCII characters folded to ASCII letters, no longer match) (#639, #644)
 - Match team calendars by their custom emailAddress, so invitations sent to it are no longer handled as external (#613)
 - Compare e-mail domains case-insensitively when resolving the tenant at authentication (#628)
 - Answer 401 instead of 500 on malformed introspection, JWT or LDAP payloads, and no longer leak internal error messages (#634, #648)
 - Answer 400 instead of 500 to REPORT, PROPFIND, PROPPATCH, MKCOL, MKCALENDAR, ACL, LOCK and sharing POST requests whose XML body is malformed, has invalid filter attributes or element names that cannot be written (#597, #636, #646, #653, #654, #655, #656, #657, #658)
 - Answer 400 instead of 500 to JSON management requests with ill-typed bodies, calendar, subscription or sharee properties, an unknown sharedDelegationStatus, or subscription source hrefs without a valid server path (#637, #638, #641, #642, #645, #647, #676)
 - Parse subscription sources with one shared parser so the listing and the subscription read the same source calendar (#677, #680)
 - Hide subscriptions whose source is gone or in another domain instead of failing the whole listing with 403, and keep the listing working when a share owner's home is unreachable (#674, #675, #682)
 - Answer the JSON sync-token REPORT on subscriptions with the changes of the source calendar instead of a 500 (#663, #692)
 - Do not drop recurring events whose only occurrence in range was moved by an override from JSON REPORT results, and guard JSON expansion against events without VEVENT or DTSTART (#607, #621, #631, #632)
 - Only accept read-free-busy, read and write as calendar public rights; other values are refused with a 412 (#651, #660)
 - Refuse deleting or overwriting a calendar home (deleting one is reserved to technical users) (#662, #693)
 - Fix DELETE of a calendar by the technical user answering 500 (#665, #689)
 - Only rewrite the legacy `events` calendar URI when that calendar is missing (#666, #690)
 - Enforce team calendar UID and ORGANIZER rules on COPY, MOVE and PUT (#664, #691)
 - Run the card write guards (vCard validation, inline photo policy, domain-members technical-user guard) on COPY and MOVE (#667, #678)
 - Guard the domain-members address book whatever the spelling of its path, and refuse XML share-resource on it (#668, #669)
 - Refuse XML PROPPATCH renaming the default contacts and collected address books (#673, #679)
 - Answer 405 to `dav:group-addressbook` on non-group address books, and 403 to unsupported MKCOL in an address book home, instead of 500 (#671, #672, #685)
 - Security: do not disclose hidden fields of PRIVATE / CONFIDENTIAL events through the content length in PROPFIND, calendar-query filters, or COPY / MOVE out of the calendar (#670)
 - Security: with `withFreeBusy=true` or `sharedPublic=true`, only give the link of calendars the user may only read the free/busy of, instead of their name, description, color, sharees and ACL
 - Security: render a subscription source with only what the subscriber may still read of it

## [2.4.7.11] - 2026-10-29

### Upgrade instructions

No specific upgrade instructions.

### New Features

 - Contact search now enforces a minimum size for the query string (#591)
 - Explicitly reject LDAP binds with empty credentials (#595)

### Bug Fixes

 - An LDAP outage during Basic authentication now answers 503 instead of a misleading 401, so clients can tell an outage from bad credentials (#589)
 - Reject malformed XML bodies in REPORT, PROPFIND and PROPPATCH requests, which could make a PHP worker spin until `max_execution_time` (#592)
 - Account for repairs when validating PHOTO properties (#593)
 - Harden attendee change detection in the Schedule plugin (#594)

## [2.4.7.10] - 2026-10-27

### New Features

 - ISSUE-578 Find contacts of an address book by email (#580)

### Bug Fixes

 - ISSUE-579 Expose `numberOfContacts` on delegated address books, so listing address books with `contactsCount=true` no longer returns null for delegated copies (#581)

## [2.4.7.9] - 2026-10-21

### Bug Fixes

 - ISSUE-568 Reject all-day events whose DTEND precedes DTSTART instead of accepting them (#573)

## [2.4.7.8] - 2026-10-21

### Fixed

 - Create a missing default calendar after delegation, even when delegated or other calendars already exist (#570)
 - Preserve read and write-properties privileges on subscription metadata without granting event write privileges (#571)
 - ISSUE-567 Return a JSON response instead of an empty text/html one when the calendar list is empty (#572)

## [2.4.7.7] - 2026-10-20

### Bug Fixes

 - Fix the bulk free/busy route reading all-day events in UTC: it now accepts an optional `timezone` (IANA identifier) in which floating dates and times are read, so a day off no longer starts at the wrong hour on booking pages (#569)
 - ISSUE-554 Return 400 Bad Request instead of 500 on a malformed CalDAV REPORT XML body (#556)
 - ISSUE-550 Restrict the iTIP COUNTER recipient to the stored event organizer (#560)

## [2.4.7.6] - 2026-10-20

### Security

 - Enforce ACL checks on the source when creating or changing CalDAV subscriptions through XML requests (#562)
 - Enforce deletion rights when cleaning up duplicates during a CalDAV import (#563)
 - Enforce ACL before changing the status of a calendar invitation (#564)
 - Check ACL before changing the settings of a shared address book in CardDAV (#565)
 - Enforce ACL on the destination when creating CardDAV subscriptions (#566)

## [2.4.7.5] - 2026-10-17

### Bug Fixes

 - ISSUE-552 Mark DAV responses as private to forbid a browser from serving one user's cached calendar object to a request made with another user's credentials (#559)
 - ISSUE-551 Check the unbind privilege on the calendar home before deleting it: a DELETE on another user's calendar home by any authenticated user was answered 204 (#561)

## [2.4.7.4] - 2026-10-16

### Upgrade instructions

 - A new optional setting `SABRE_MAX_RECURRENCES` sets the maximum number of occurrences expanded for a recurring event (default `3500`, a negative value disables the limit)

### New Features

 - ISSUE-536 Recurrence expansion limit is now configurable with `SABRE_MAX_RECURRENCES`, so long-running recurring series can be reached in recent time ranges (#537)

### Bug Fixes

 - ISSUE-539 Creating an address book with an invalid payload (such as a malformed `openpaas:source` or a non-string address book id) now returns 400 Bad Request with an explicit message instead of a 500 error (#540)
 - ISSUE-530 Address book delegation notifications are now published (#541)
 - ISSUE-542 Listing contacts with an invalid `offset` or `limit` now returns 400 Bad Request (#542)
 - Enforce read ACL on address book listings (#548)
 - ISSUE-531 Renaming an address book is now propagated to its delegated copies (#546)
 - ISSUE-543 Sharing an address book with an invalid payload now returns 400 Bad Request (#545)

## [2.4.7.3] - 2026-10-15

### Bug Fixes

 - ISSUE-533 Counter: refuse proposed dates in the past (#534)

## [2.4.7.2] - 2026-10-13

### New Features

 - ISSUE-526 Support querying CalDAV events across selected calendar sources

### Bug Fixes

 - Preserve delegation rights when unsubscribing from a CardDAV address book (#529)

## [2.4.7] - 2026-10-08

### Upgrade instructions

 - ISSUE-522 Versioned database migrations now run in the background when the server starts; no manual step is required, but expect them to be in progress shortly after startup

### New Features

 - ISSUE-511 Contacts can be sorted by email, and vCard emails are returned in preference order in the contacts response
 - ISSUE-518 Contact listing of a single address book is faster and supports sorting by email (#521, #525)

## [2.4.6.10] - 2026-10-06

### New Features

 - ISSUE-511 CardDAV contacts can be sorted ascending or descending on their name (`FN`) (#519)

## [2.4.6.9] - 2026-10-02

### New Features

 - ISSUE-512 Add `GET /dav/addressbooks/{userId}.json` support for listing contacts with `contacts=true`, with `sort` and `limit` parameters (#514)

## [2.4.6.8] - 2026-10-01

### Security

 - ISSUES-502 Filter untrusted video, attachment, and photo URLs (#513)

## [2.4.6.7] - 2026-09-29

### Bug Fixes

 - ISSUE-509 Fix the order of contacts when paging through a sorted CardDAV address book: contacts with the same name no longer repeat or go missing between pages, and an index speeds up the sorting

## [2.4.6.6] - 2026-09-28

### New Features

 - Team members see the full PRIVATE / CONFIDENTIAL events of a team calendar over raw CalDAV (GET, PROPFIND, REPORT, export), through their delegated instance and through the team calendar itself; public readers and subscribers only see a reduced event
 - Calendar subscriptions now support `sync-collection`, reporting the sync token and the changes of the source calendar, like address book subscriptions do (previously answered 415)

### Bug Fixes

 - Fix PROPFIND `/addressbooks` exhausting the memory limit on domains with a few thousand users, by building the domain members once per request

## [2.4.6.5] - 2026-09-28

### Security

 - Delegates can no longer modify or delete the owner's PRIVATE / CONFIDENTIAL events through a delegated calendar, whether the body is ics or JSON (#504)

## [2.4.6.4] - 2026-09-25

### Upgrade instructions

 - nginx now trusts `X-Forwarded-For` from all peers by default (#498). If the server is directly reachable from untrusted clients, restrict the trusted proxies in your nginx configuration.

### New Features

 - Performance: add a cache of parsed VObject documents, and move the write plugins onto `calendarObjectChange`, to speed up calendar writes
 - Performance: AMQPSchedulePlugin limits its parsing, and iTIP processing is improved

### Bug Fixes

 - CALDAV: sharees can read the owner's calendar shared with them (REPORT on `/calendars/<ownerId>/<calendarId>.json` no longer returns 403)
 - Fix events in a custom timezone falling back to UTC when their VTIMEZONE was only available in a cloned document (sabre-vobject upgrade)

### Dependency upgrades

 - Upgrade sabre-vobject so that a cloned document is the root of its own nodes

## [2.4.6.3] - 2026-09-25

### Bug Fixes

 - ISSUE-1092 Fix missing AMQP message for the source calendar when a delegated user grants delegation via clone (#499)

## [2.4.6.2] - 2026-09-24

### Upgrade instructions

 - The `SHOULD_CREATE_INDEX` setting is removed: MongoDB indexes are now always created once at startup, including the ones that were missing (`calendarinstances`, `sharedaddressbooks`, `addressbooksubscriptions`), and the redundant `calendarobjects { calendarid }` and `cards { addressbookid }` indexes are no longer needed. See `doc/storage/MONGO.md` for the list of indexes.
 - Nginx rate limiting is now configured from environment variables read by `scripts/start.sh` at boot time, and it can be turned off. Rejected requests are now answered `429` instead of `503`, the client is identified through `X-Forwarded-For` (instead of the TCP peer), and trusted clients can be exempted from the limit. Review your rate limiting settings when upgrading.

### New Features

 - Nginx rate limiting: rejections are answered `429` instead of `503`, limits apply per client behind an ingress (`X-Forwarded-For`), trusted clients such as the Twake Calendar side service can be exempted, and rate limiting can be disabled

### Bug Fixes

 - Deleting a calendar now also deletes its events
 - Performance: calendar listing (PROPFIND Depth 1 and initial sync-collection) is much faster on large calendars, e.g. 3000 events from ~5 s to ~50 ms
 - Performance: address book listing (PROPFIND Depth 1) is much faster on large address books, e.g. 3000 cards from ~1.3 s to ~65 ms
 - Performance: calendar-multiget and addressbook-multiget REPORTs are much faster, e.g. 500 events from ~1 s to ~60 ms
 - Performance: multiget REPORTs carrying thousands of hrefs are split into batches of 512 URIs, avoiding database timeouts
 - Performance: MongoDB indexes are created once at startup and missing ones added, reducing query times

## [2.4.5.13] - 2026-09-22

### Changed

 - ISSUE-482 CardDAV: inlined base64 `PHOTO` values are no longer accepted in contacts (#491)

## [2.4.6] - 2026-09-22

### New Features

 - ISSUE-473 Allow invitations from non-member organizers to be moved to team calendars (#489)

### Bug Fixes

 - Fix `PUT ?import` deleting the event it updates and then failing with a 412 error
 - Upgrade sabre-vobject with recurrence fixes (#492)

## [2.4.5.12] - 2026-09-17

### Bug Fixes

 - ISSUE-486 Fix users with admin right being unable to administrate a copied address book (#487)

## [2.4.5.11] - 2026-09-16

### Bug Fixes

 - ISSUE-484 Fix JSON card (jCard) upload failing on a shared address book (clone) (#485)

## [2.4.5.10] - 2026-09-11

### Bug Fixes

 - ISSUE-473 Reject moving a personal event into a Team Calendar that already contains an event with the same UID, so the existing event is no longer overwritten
 - ISSUE-473 Deliver organizer updates and cancellations to an invitation copy that an attendee moved into a Team Calendar, instead of creating another event in their personal calendar; replies from that copy reach the organizer, and moving the copy no longer sends a needless update to the organizer

## [2.4.5.9] - 2026-09-09

### Bug Fixes

 - ISSUE-477 Fix CalDAV REPORT missing an occurrence when an attendee is invited only to selected instances of a recurring event (#478)
 - ISSUE-472 Enforce ORGANIZER validation and authorization at scheduling time (#479)

## [2.4.5.8] - 2026-09-09

### Bug Fixes

 - ISSUE-475 Preserve attendee responses on past occurrences of a recurring event (#476)

## [2.4.5.7] - 2026-09-07

### Bug Fixes

 - ISSUE-409 Fix VALARM scheduling merge logic (#471)

## [2.4.5.6] - 2026-09-03

### Dependency upgrades

 - Upgrade sabre/vobject to the 5.0 development branch (#469)

## [2.4.5.5] - 2026-08-29

### Bug Fixes

 - Bulk free/busy endpoint (`POST /calendars/freebusy`) now expands recurring events and reports the busy period of each occurrence in the requested window, instead of the first occurrence's period
 - Bulk free/busy endpoint no longer reports transparent (`TRANSP:TRANSPARENT`) events, cancelled events, or cancelled single occurrences of a recurring event as busy
 - Bulk free/busy endpoint: an event now occupies the calendar unless the user explicitly declined it. Events with no known email for the user, no matching attendee, or a pending (`NEEDS-ACTION`) participation status were wrongly treated as free

### Dependency upgrades

 - Upgrade sabre/dav to 4.7.1 (#468)

## [2.4.5.2] - 2026-08-24

### Bug Fixes

 - Fix members of a team calendar being unable to update the canonical events of that calendar

## [2.4.5.1] - 2026-08-20

### New Features

 - ISSUE-436 Perform scheduling only for the booker when an unaccepted booking event is created (PUT) or deleted (DELETE)

### Changed

 - Systematize the use of `config.json` (#461)

## [2.4.4.7] - 2026-08-19

### Bug Fixes

 - ISSUE-457 Validate the organizer before a MOVE to a team calendar, so a refused move no longer deletes the source event
 - ISSUE-457 Set the team calendar marker from the destination calendar owner after a MOVE, and send it to attendees' copies of the event

## [2.4.4.5] - 2026-08-14

### Security

 - ISSUE-453 Prevent disclosure of private event details

## [2.4.4.4] - 2026-07-31

### Security

 - Remove the legacy JSON query endpoint
 - ISSUE-448 Restrict resources by domain in DAV ACL (#449)

### Bug Fixes

 - ISSUE-445 Remove the unsupported `allEvents` calendar JSON shortcut

## [2.4.4.3] - 2026-07-29

### Bug Fixes

 - Fix admin delegates not being able to write to source calendars (#443)

## [2.4.4.2] - 2026-07-24

### New Features

 - ISSUE-437 Expose video conference links as RFC 7986 `CONFERENCE` properties (#440)
 - ISSUE-438 Propagate calendar renames to delegated instances (#439)

### Documentation

 - Better document team calendars

## [2.4.4.1] - 2026-07-22

### Bug Fixes

 - ISSUE-434 Fix a team calendar member being unable to REPORT the canonical team calendar URL (#435)

## [2.4.3.9] - 2026-07-21

### Bug Fixes

 - Skip scheduling for public agendas that have not been accepted (#431)

## [2.4.3.8] - 2026-07-18

### New Features

 - ISSUE-400 Allow an organizer transfer to write members of a calendar (#429)
 - Preserve public cancellation metadata (`X-PUBLICLY-CANCELLED-BY`) on events

## [2.4.3.7] - 2026-07-17

### New Features

 - ISSUE-394 Support team calendar scheduling (#424)

## [2.4.3.6] - 2026-07-16

### Bug Fixes

 - Fix public agenda metadata being lost when scheduling events (#427)

## [2.4.3.5] - 2026-07-16

### Upgrade instructions

 - Users who authenticate successfully through LDAP (or are impersonated) are now created automatically in the `users` collection on their first DAV request. This is controlled by the new `AUTO_PROVISION` environment variable, which defaults to `true`. Set `AUTO_PROVISION=false` to keep the previous behaviour (a 401 for users with no entry).

### New Features

 - ISSUE-425 Auto-provision users upon DAV request: an LDAP or impersonated user with no entry in the `users` collection is created on the fly instead of getting a 401, using the same document format as twake-calendar-side-service (#426)

## [2.4.3.4] - 2026-07-10

### New Features

 - ISSUE-417 Add a `connectedUser` field to every AMQP/real-time payload so consumers can audit who performed an action, including in delegation, admin impersonation or technical-token scenarios (#418)

## [2.4.3.3] - 2026-07-09

### Bug Fixes

 - Allow `PUT ?import` to bypass ORGANIZER restrictions, as no scheduling occurs during an import (migration)

## [2.4.3.2] - 2026-07-07

### Bug Fixes

 - TCALENDAR-925 Fix the event counter being broken on imap.linagora.com (#420)

## [2.4.3.1] - 2026-07-07

### Bug Fixes

 - Fix events of a private team calendar not being visible to its members

## [2.4.3] - 2026-07-03

### New Features

 - ISSUE-391 Team calendars: team-calendar principals, principal collection and calendar homes are now supported, including admin impersonation

### Bug Fixes

 - ISSUE-392 Allow the technical token to share team calendars
 - Fix calendar-query REPORT timing out on calendars with a very large number of events (e.g. the reindex request): data is now retrieved in batches, and a REPORT without filter is served from a single query (#403)

### Security

 - Enforce read ACL checks on REPORT requests for CalDAV and CardDAV

## [2.4.2.1] - 2026-07-02

### Bug Fixes

 - ISSUE-408 Fix 403 error when an attendee updates their PARTSTAT (#410)

## [2.4.2] - 2026-07-02

### Bug Fixes

 - ISSUE-404 Fix duplicated DAV/X-Sabre-Version headers in DAV responses (#405)
 - Enforce read ACL on PROPFIND and JSON reports: unreadable resources are no longer listed in PROPFIND responses, and JSON REPORT requests no longer return calendar data the user cannot read (#411)

### Security

 - Enforce read ACL on PROPFIND and JSON reports: unreadable resources are no longer listed in PROPFIND responses, and JSON REPORT requests no longer return calendar data the user cannot read (#411)

## [2.4.1] - 2026-06-30

### Bug Fixes

 - Register custom VObject property types in CalDAV so they are handled properly (#402)

## [2.3.4] - 2026-06-26

### New Features

 - Add an optional `OrganizerValidationPlugin` that restricts the ORGANIZER field on PUT: requests with ATTENDEE but no ORGANIZER, or with differing ORGANIZER across the VEVENTs, are rejected (#395)

### Bug Fixes

 - Reject a VEVENT carrying RRULE or EXDATE without DTSTART explicitly, instead of silently skipping it (#399)

## [2.3.3] - 2026-06-22

### New Features

 - Recipient-specific email VALARM scheduling (#390)

### Bug Fixes

 - Install legacy timezones (#388)

## [2.3.2] - 2026-06-16

### Upgrade instructions

 - ISSUE-377 Scheduling is now only asynchronous, through the AMQP schedule plugin: make sure RabbitMQ is configured before upgrading, as synchronous scheduling is no longer available

### Removed

 - ISSUE-377 Drop synchronous scheduling

## [2.3.1.1] - 2026-06-11

### New Features

 - Reject or sanitize binary attachments (#378)

### Bug Fixes

 - SABRE-381 ITIP: remove the concerns user guard (#382)

## [2.3.1] - 2026-06-08

### Bug Fixes

 - SABRE-374 Lenient date expansion (#379)

## [2.2.4] - 2026-06-05

### Bug Fixes

 - ISSUE-369 Fix private recurring events losing their recurrence rule, exception dates and overridden occurrences, so their timing is preserved

## [2.2.3] - 2026-06-02

### Bug Fixes

 - ISSUE-368 Reject attendee edits to organizer-owned fields in scheduling, as required by RFC-6638 (#370)

## [2.2.1] - 2026-05-28

### New Features

 - ISSUE-358 Restrict principal discovery to what the current user is allowed to see (#364)
 - ISSUE-344 Stricter validation of recurring events in strict mode, with a bad request response on iCalendar validation errors

### Bug Fixes

 - Return forbidden when the authenticated tenant is not set (#365)
 - Set the authenticated tenant on the calendar root before the other auth listeners run, so they get the full tenant context (#367)

## [2.2.0] - 2026-05-26

### New Features

 - ISSUE-437 Expose video conference links through the standard RFC 7986 `CONFERENCE` property — events carrying `X-OPENPAAS-VIDEOCONFERENCE` are decorated upon `PUT` (and upon iTIP delivery) so that external clients (Apple Calendar, iOS, Outlook, ...) display a join button. `X-OPENPAAS-VIDEOCONFERENCE` is kept for Twake clients, and is conversely derived from the `CONFERENCE` property of events created by external clients (#437)
 - Every runtime setting can now be configured from `config.json` instead of the process environment. The `environment` section of `config.json` takes precedence, the process environment is still honoured as a fallback, and the built-in default applies last, so existing deployments keep working untouched. `scripts/generate_config.sh` materializes the whole section, `config.json.default` lists every key with its default value, and [doc/CONFIGURE.md](doc/CONFIGURE.md) documents all of them.
 - Nginx rate limiting: `X-Forwarded-For` is trusted by default to key the limit on the client IP; `NGINX_TRUSTED_PROXIES` can restrict which peers may supply it, `NGINX_TRUSTED_CLIENTS_CIDR` exempts trusted clients such as the Twake Calendar side service, `NGINX_RATE_LIMIT=off` disables rate limiting, and `NGINX_RATE_LIMIT_STATUS` sets the rejection status. Invalid values stop the container at startup. See [doc/CONFIGURE.md](doc/CONFIGURE.md#nginx-rate-limiting)
 - ISSUE-536 The recurrence expansion limit is configurable through `SABRE_MAX_RECURRENCES` (default `3500`, negative disables it), so that long-running recurring series still return their occurrences in recent time ranges. See [doc/CONFIGURE.md](doc/CONFIGURE.md#recurrence-expansion) (#536)
 - ISSUE-425 Auto-provision users upon a DAV request — when an LDAP or impersonated user authenticates successfully but has no entry in the `users` collection yet, the entry is created on the fly (following the twake-calendar-side-service document format) instead of returning a `401`. Gated by the `AUTO_PROVISION` env var (default `true`). Needed upon migrations (#425)
 - ISSUE-343 Thunderbird compatibility in CalDAV discovery: subscribed calendars, subscribed resource calendars and delegated calendars are now discovered by Thunderbird (#355)

### Performance

 - Listing a calendar (PROPFIND `Depth: 1`, `sync-collection`, `calendar-multiget`) no longer reads the calendar sharing state from MongoDB once per event: the child ACL is computed once per listing. On a 3000 event calendar, a PROPFIND `Depth: 1` goes from 21014 MongoDB commands (~5 s) down to 21 (~50 ms).
 - Same for address books: listing the cards of an address book no longer reads its public right and sharees once per card, and checking that a card exists no longer computes its ACL. On a 3000 card address book, a PROPFIND `Depth: 1` goes from 6018 MongoDB commands down to 20, an `addressbook-multiget` of 500 cards from 2508 down to 510.
 - The read access check of `calendar-multiget` and `addressbook-multiget` REPORTs looks up the requested hrefs in one query per collection instead of one query per href. A `calendar-multiget` of 500 events goes from 4004 MongoDB commands (~1 s) down to 20 (~60 ms), an `addressbook-multiget` of 500 cards down to 14.
 - Multi-get lookups of calendar objects and cards query at most 512 URIs at a time, so that a request carrying thousands of hrefs does not turn into a single query that could hit the database timeout.
 - MongoDB indexes are created once when the container starts (`scripts/create-indexes.php`) instead of on every HTTP request, which sent 14 `createIndexes` commands per request. The `SHOULD_CREATE_INDEX` setting is removed.
 - Add the missing MongoDB indexes: `calendarinstances { calendarid, share_href }` (the sharees and public right lookups of a calendar were collection scans), `sharedaddressbooks { addressbookid, share_href }` and `{ principaluri }`, `addressbooksubscriptions { principaluri }` and `{ source }`. Drop the redundant `calendarobjects { calendarid }` and `cards { addressbookid }`, covered by the `{ calendarid, uri }` and `{ addressbookid, uri }` indexes.

   Upgrade: the new indexes are created at startup. To drop the redundant ones, or if index creation fails at startup, run the `mongosh` script from [doc/storage/MONGO.md](doc/storage/MONGO.md#index-creation).

### Changes

 - **Behaviour change**: an LDAP infrastructure failure during Basic authentication (server down or unreachable, timeout, server busy/unavailable, service account bind failure, failing search) is now answered `503 Service Unavailable` instead of `401`, so that an outage is no longer mistaken for bad credentials. Only an answer of the directory about the credentials keeps returning `401`. LDAP operations now time out after `LDAP_TIMEOUT` seconds (default `5`) instead of hanging
 - **Behaviour change**: requests rejected by the Nginx rate limit are now answered `429 Too Many Requests` with `Retry-After: 1` and the CORS headers, instead of `503 Service Unavailable`. Clients and monitoring that treat 503 as a rate-limit signal must be updated, or set `NGINX_RATE_LIMIT_STATUS=503` to keep the previous status
 - **Behaviour change**: multi-tenant checks — the domain of the authenticated user is now verified on authentication, for principals, resources and CalDAV access. JWT tokens must carry the user's `mail` and technical tokens must carry a `domainId`; the mail returned by LDAP is validated. Tokens issued without them are rejected
 - ISSUE-353 Delegating a calendar or an address book to its own owner is rejected (#354)

### Bug Fixes

 - The bulk free/busy route (`POST /calendars/freebusy`) accepts an optional `timezone` (IANA identifier, `400` when unknown) in which floating dates and times are read. All-day events used to be reported busy from UTC midnight to UTC midnight, so that a booking page offered the first hours of a Paris owner's day off (linagora/twake-calendar-side-service#1200). Without `timezone`, UTC is used as before
 - Sharees (read, read-write, administration) can read the owner's calendar again (`calendarserver:delegatedsource`, e.g. `REPORT /calendars/{ownerId}/{calendarId}.json`): since #411 enforces `{DAV:}read` on JSON REPORTs, they got `403`. The owner's calendar and its events now grant `{DAV:}read`, and only read, to these sharees. PRIVATE / CONFIDENTIAL events stay anonymized for them. Free-busy sharees, declined and revoked shares and other users still get `403`
 - Deleting a calendar now deletes its events. They were left behind in `calendarobjects` because the deletion filtered on an `ObjectId` while the calendar id is stored as a string there. Existing orphans can be listed with `db.calendarobjects.aggregate([{ $lookup: { from: "calendars", let: { id: "$calendarid" }, pipeline: [{ $match: { $expr: { $eq: [{ $toString: "$_id" }, "$$id"] } } }], as: "c" } }, { $match: { c: [] } }, { $count: "orphans" }])`.
 - ISSUE-699 Expanding a single event over a time range (`REPORT` with `match.start` / `match.end` on an event) is answered `422` instead of `500` when the series generates more occurrences than `SABRE_MAX_RECURRENCES` before reaching the range, e.g. an open-ended daily event that started more than ten years before (#699)
 - ISSUE-404 Fix duplicated `DAV`/`X-Sabre-Version` headers in DAV responses — the nginx capability headers are now only emitted for the OPTIONS short-circuit, letting Sabre emit them once (with consistent casing) for proxied responses (#404)
 - ISSUE-320 Attendees keep their own local event properties (`VALARM`, `TRANSP`, `CLASS`) when the organizer updates the event (#341)
 - ISSUE-347 Scheduling no longer makes events deleted by an attendee re-appear (#350)
 - ISSUE-304 Delegation is restored when subscribing to a calendar (#345)
 - ISSUE-348 Moving an event to a path that is not a calendar no longer triggers a real-time event error (#349)

### Security

 - ISSUE-347 Writes to a calendar subscription are rejected when the user has no access to the source calendar (#351)
 - Simplified JWT token handling, removing a ReDoS in token parsing

## [2.1.0] - 2026-05-07

This release focusses on hardening asynchronous scheduling and various bug fixes.

No specific upgrade instructions.

### New Features

 - ISSUE-310 Domain admin can update public right and delegate domain address book (#315)
 - ISSUE-339 Add nginx `.well-known` route for CalDAV/CardDAV autodiscovery
 - SABRE-328 Emit real-time alarm events when event UID changes
 - SABRE-328 Harden real-time alarm propagation for recurring events
 - ISSUE-665 Performance: skip reply PARTSTAT propagation on large events above a configurable threshold (#336)
 - Nginx rate limiting support — configurable per-IP and global request rate limits

### Bug Fixes

 - ISSUE-300 Fix attendee removal from an overridden recurring occurrence not propagating to the organizer's copy (#331)
 - ISSUE-1208 Tighten iTIP sender/recipient authorization — reject scheduling messages where the sender does not match the organizer or an attendee (#326)
 - Prevent data race upon concurrent calendar creation
 - Correct LDAP connection lifetime to prevent connection leaks (Correct ldapcon lifetime)
 - AMQPSchedulePlugin: only flush AMQP messages upon successful schedule processing, preventing message loss on failure

### Dependency upgrades

 - Upgrade MongoDB driver to 2.2.1

### Documentation

 - Improve LDAP and MongoDB configuration documentation
 - Document RabbitMQ message format used by the AMQP schedule plugin

### Build

 - Publish pull request Docker images automatically to ease integration testing
 - Remove outdated packaging folder
