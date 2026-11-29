# Friend relationships and shareable QR codes (v1)

All paths below are relative to Flarum's canonical API base plus `/xn-chat/v1`.
Every endpoint requires an authenticated Flarum actor with `xnChat.use`, through
normal Flarum session/CSRF or supported API authentication. The same endpoints
are reusable by WEB and APP. WEB supports user search, sending and reviewing
requests, explicit accept/reject/cancel, friend listing/removal and displaying
shareable QR codes. Only the QR **scanning UI** is absent from WEB; scanning can
be implemented by APP. This is not a browser authentication restriction, and
there is no user-agent-based security boundary.

Friendship is a separate address-book relationship. Existing chat creation,
message delivery and calls remain unrestricted by friendship: adding a friend
is NOT required for existing chats. Removing a friend does not remove chat
membership, delete messages or block the other user.

## Public user and request objects

`User = {id: string, displayName: string, avatarUrl: string|null}`. No email,
permissions, username or other private profile fields are exposed here.

`Request = {id: UUID, fromUser: User, toUser: User, createdAt: ISO8601 UTC}`.
User IDs in request bodies must be positive decimal **strings** (Flarum unsigned
32-bit range). All successful responses below use HTTP 200 and `no-store`.

## Exact HTTP contract

| Method and path | Body | Response |
| --- | --- | --- |
| `GET /users?q=search` (existing search) | none | `{users: User[]}` (at most 20) |
| `GET /users/{id}/friend-code` | none | `{code: {payload: string, user: User, expiresAt: ISO8601}}` |
| `POST /friend-codes/resolve` | `{token: string}` | `{user: User, expiresAt: ISO8601}` |
| `GET /friends` | none | `{friends: User[]}` (at most 1000) |
| `GET /friend-requests` | none | `{incoming: Request[], outgoing: Request[]}` |
| `POST /friend-requests` | `{userId: string}` | `{request: Request, status: 'pending'|'friends'}` |
| `POST /friend-requests/{id}/action` | `{action: 'accept'|'reject'|'cancel'}` | `{ok: true, status: 'friends'|'rejected'|'cancelled'}` |
| `DELETE /friends/{userId}` | none | `{ok: true}` |

POST requires `Content-Type: application/json`, a JSON object and at most 2048
bytes. Unknown fields and malformed IDs/tokens/actions are rejected (422).
The QR payload is a **JSON string**, not a URL or a login token:

```json
{"type":"xn-chat/friend","version":1,"server":"https://forum.example/api","token":"<43-character base64url token>"}
```

`server` comes from injected `Flarum\Http\UrlGenerator->to('api')->base()`, not
request Host headers. It includes the deployment's configured API base/subpath.
A scanner must validate type/version/server, ask before switching to another
server, and never transmit session credentials to arbitrary scanned origins.
It then posts only `token` to that server's resolve API using appropriate
local authentication. Resolving only identifies a visible permitted user; it
**does not send a request or establish friendship**. Show the resolved profile
and require a separate explicit `POST /friend-requests` confirmation.

The token contains 32 cryptographically random bytes encoded unpadded base64url.
There is one current code per target, expiring 24 hours after issuance; repeated
GETs reuse it, including GETs by other actors, so opening a modal cannot revoke
someone else's shared code. Once expired, the next GET issues a new token.
It is intentionally stored raw in the dedicated code table so an unchanged QR
can be reproduced. It is public discovery data, **not an auth credential** and
never grants access, identity impersonation, a session, or friendship. Do not
log payloads/tokens. No private login QR or login credentials are used.

## Authorization, lifecycle and limits

* Code issuance, resolution, add/remove and actions look up the other user with
  `User::whereVisibleTo(actor)` AND require that user to have `xnChat.use`.
  Hidden, deleted or unavailable targets yield 404. Lists filter unavailable
  users and requests containing them rather than leaking private fields.
* Adding self yields 422. An existing outgoing pending request is idempotent;
  an existing accepted relationship returns `status: 'friends'`. A crossed
  request returns 409 `incoming_exists`: it NEVER silently accepts. Only the
  recipient can accept/reject; only the sender can cancel (wrong role: 403).
  Unrelated request IDs return 404.
* Pending requests expire after seven days. Each actor may have at most 100
  pending incoming and 100 pending outgoing requests. Each user may have at
  most 1000 friends; capacity is checked again when accepting.
* Reject/cancel retain a pair tombstone for one hour. Removal also leaves a
  one-hour pair cooldown. Repeated identical actions are idempotent while their
  state is retained. New requests in either direction during the cooldown
  return 409 `request_cooldown`. Removal of an already absent relationship is
  idempotent and does not reset a cooldown. A stale non-pending action returns
  409 `conflict`; expired/deleted IDs return 404. Accepted request UUIDs remain
  as the stable relationship ID until removal and eventual cleanup.
* Separate fixed-minute per-actor friend buckets: writes and code issuance
  20/minute; reads/search 60/minute. Resolve counts as write because it is POST.
  Search also keeps its existing general chat read limit. 429 includes
  `Retry-After: 60`. Invalid attempts count after actor authorization.
* All operations share the existing first global InnoDB lock via
  `ChatStore::atomic()`. The normalized unordered user pair has a unique DB
  constraint, preventing duplicate/crossed relation races. Both endpoint lazy
  pruning and scheduled `xn-chat:cleanup` delete expired codes, pending requests
  and cooldown tombstones; accepted friends are never pruned by age.
* Errors follow `{error: {code: string, message: string}}`: 401 guest, 403 missing
  permission/wrong action role, 404 unavailable resources, 409 state conflicts,
  415 wrong media type, 413 oversized POST, 422 validation/capacity, 429 rate.
  Unexpected exceptions log only their class, not request bodies or codes.

## Deployment and verification

Run Flarum migrations including `2026_11_29_000006_create_friend_tables.php` before
serving the new backend. Rollback drops only the friend tables. All existing
SQLite test fixtures that call global cleanup now include migration 000006.

`composer test` includes FriendStore behavior coverage: same-direction retries,
crossed requests, self rejection, role/ownership checks, explicit acceptance,
rejection/cancellation/removal cooldowns, code reuse/expiry, pending caps,
friend cap recheck, independent rate buckets and preservation of accepted
friends while pruning expired requests. SQLite does not prove InnoDB lock
semantics. On a provisioned Flarum 1.8.17 deployment additionally verify actual
HTTP authentication/CSRF, hidden-user scopes, configured subdirectory API base,
expired codes, malformed JSON, request-size limits, and simultaneous
cross-worker create/accept/remove/cleanup races. A friend QR must never log in
a scanner or auto-accept its owner.
