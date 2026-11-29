# XN Chat v1 backend API

## Transport and authentication

Base URL: **Flarum's configured API URL + `/xn-chat/v1`** (normally `/api/xn-chat/v1`). These are custom PSR-15 handlers registered with `Extend\Routes('api')`, not Flarum Resource/JSON:API endpoints. Send ordinary JSON, never a `data.attributes` wrapper. Mutations require `Content-Type: application/json`. Success status is 200 with a JSON object; no response is double-JSON-encoded. All responses have `Cache-Control: no-store`.

Every endpoint requires a signed-in actor from `RequestUtil::getActor` and `actor->assertCan('xnChat.use')`. Installation migration grants `xnChat.use` to Flarum's Member group. Administrators can change the permission with the extension's admin frontend. User search is not a guest/public directory and uses Flarum user visibility scoping. Account suspension/permission extensions still participate in permission checks.

Flarum's native authentication middleware handles session cookies, CSRF, and bearer API/access tokens; this extension does not invent its own tokens or bypass CSRF. Cookie mutations need Flarum's normal CSRF header. Middleware failures before these handlers (e.g. CSRF, malformed JSON, expired authentication) may use Flarum's own error shape, not the shape below.

IDs for users, conversations, and deliveries are JSON **strings**, to avoid JavaScript integer precision loss. Device/message IDs are canonical lowercase RFC UUIDs (versions 1–8 with RFC variant); clients should generate random v4 UUIDs. Date values use UTC ISO-8601 `YYYY-MM-DDTHH:mm:ssZ`. `avatarUrl` can be null.

## Error responses

Handler errors are `{ "error": { "code": "invalid_request", "message": "Human-readable explanation." } }` with an HTTP status:

| HTTP | code | Meaning |
| --- | --- | --- |
| 401 | `unauthenticated` | No logged-in actor |
| 403 | `forbidden` | Permission denied or not the group owner |
| 404 | `not_found` | Route/resource missing, not owned, or not a conversation member |
| 409 | `conflict` | UUID already bound to different owner/key/message payload |
| 409 | `device_set_changed` | Refresh devices and re-encrypt an exact complete envelope set |
| 409 | `recipient_unavailable` | Another member has no active device; ask them to register one |
| 413 | `request_too_large`, `message_too_large` | Request/batch too large |
| 415 | `unsupported_media_type` | Mutation did not use application/json |
| 422 | `invalid_request`, `device_limit`, `conversation_limit` | Validation/limit failure |
| 429 | `rate_limited`, `queue_quota`, `attachment_quota` | Wait or free queued ciphertext; Retry-After: 60 |
| 500 | `internal_error` | Internal failure; details are not exposed |

Errors do not expose another user's message/device contents. Do not automatically regenerate a message ID after an ambiguous network failure: retry the identical request first. Never overwrite an existing message UUID with different ciphertext.

## Endpoints

### GET `/bootstrap`

Returns `{userId,limits:{messageTtlHours,maxMessageBytes,maxGroupMembers,maxPreviewBytes:1048576,maxOriginalBytes:10485760,attachmentTtlHours:72},devices:[device,...]}`. Image limits are plaintext byte maxima; the server accepts decoded attachment ciphertext up to the corresponding maximum **plus the 16-byte GCM tag**. Devices are the current user's **active** devices. `device` is `{id,userId,publicKey,label}`. TTL is 168 hours (7 days). `maxMessageBytes` is 65,536 decoded bytes per envelope ciphertext, **including the 16-byte GCM authentication tag**, excluding the 12-byte IV. Encrypting a JSON plaintext adds UTF-8 serialization overhead and the tag; enforce this bound after encryption.

### POST `/devices`

Body `{id:"UUID",label:"Browser name",publicKey:{kty:"EC",crv:"P-256",x:"base64url",y:"base64url",ext:true}}`. Returns the device object **directly**, without a wrapper. Labels are nonempty UTF-8, max100 bytes. Coordinates must be canonical unpadded base64url, exactly32 bytes each, and a valid P-256 public point accepted by OpenSSL. Private `d` is forbidden. Server stores a normalized public-only JWK; optional WebCrypto fields such as `key_ops` are not retained.

At most10 active devices per user. UUIDs are globally unique and never transferable or reusable after revocation. Registering the same UUID/key under the same owner updates the label idempotently; changing its key is a 409. Key rotation requires a **fresh** UUID. Store private keys on the client only.

### DELETE `/devices/{id}`

Revokes the current user's device, deletes all pending envelopes and attachment grants addressed to it, garbage collects bound assets that have no remaining grants, and returns `{ok:true}`. Pending uploads (no message binding yet) are not collected just because they have no grants; they expire within one hour. Repeating revocation is allowed. A revoked UUID cannot be registered again. It does not revoke the user's Flarum cookie/token or erase already decrypted client history. Sender-key snapshots in other users' pending envelopes remain intact.

### GET `/users?q=alice`

Returns `{users:[{id,displayName,avatarUrl}]}`. Searches username substring (literal `%` and `_`, no wildcard injection), max100 query bytes, up to20 users, excludes accounts without chat permission. Empty query returns an empty list. Search does not use email addresses and does not promise custom display-name search.

### GET `/conversations`

Returns `{conversations:[{id,type:"direct"|"group",title,members:[{id,displayName,avatarUrl}],ownerId}]}` for current memberships, newest first. Conversation/member metadata persists beyond message TTL. Deleted Flarum users may no longer appear in serialized members.

### POST `/conversations`

Body `{type:"direct"|"group",title:"Optional title",memberIds:["2","3"]}`; current actor is always included. `title` defaults to empty string, max200 UTF-8 bytes. All members must exist and currently have chat permission. Returns `{conversation}`.

Direct conversations have exactly2 distinct users, and creating the same pair returns the existing conversation. Groups have2–100 distinct users. A user may belong to at most100 conversations. Membership is explicit, never inferred from a Flarum group or discussion. No invitation consent/blocklist implementation exists yet: a permitted member can add another permitted member subject to these limits.

### GET `/conversations/{id}/devices`

Returns `{devices:[{id,userId,publicKey,label}]}` for **all active devices of all current members, including every own device and the sending device**. Client excludes only the actual sending device when creating envelopes. Requires membership. Client should fetch immediately before encryption; a later change can still produce `device_set_changed`.

### PATCH `/conversations/{id}`

Body `{title?,addMemberIds?:[],removeMemberIds?:[]}`; returns `{conversation}`. Group owner only. Direct conversations are immutable. Owner cannot remove themselves; owner transfer and group dissolution are not implemented. Result must still have2–100 members. Add/remove overlap is invalid. Existing adds/missing removals are harmless. New members do not receive historical messages or attachment grants. Removed members' pending delivery rows and attachment grants in this conversation are immediately deleted. Newly registered devices also never receive grants for existing attachments; re-adding a removed member does not restore revoked grants. Already downloaded/decrypted data cannot be recalled.

### POST `/messages`

Body `{id:"UUID",conversationId:"1",senderDeviceId:"UUID",envelopes:[{deviceId:"UUID",iv:"standard base64",ciphertext:"standard base64"}],attachmentIds?:["UUID"],sendOriginal?:false}`. Text-only requests default to `attachmentIds:[]` and `sendOriginal:false`. `sendOriginal` must be a JSON boolean. Image sends require exactly one uploaded `preview`, and exactly one additional `original` **if and only if** `sendOriginal:true`; an original is forbidden when false. At most two distinct attachment UUIDs, normalized/sorted for idempotency. Both assets must be unexpired and owned by the actor, uploaded from this sending device for this conversation, and not bound to another message. Their variants must be exactly the required set; references cannot select two previews, an original alone, another user's upload, another sending device or another conversation. Returns `{messageId:"UUID",accepted:true}`.

Sender device must be active and owned by the actor. Actor must be a conversation member; all current members must retain chat permission. Exactly **one envelope per active device of every current member except the sending device** is mandatory, including sender's other devices. No duplicates, missing devices, extra devices, or revoked devices. Standard padded canonical base64 is required, not base64url. IV decodes to12 bytes; ciphertext decodes to16–65,536 bytes. No plaintext text, MIME, key, image descriptor, or `attachments` field is accepted/interpreted in the request; only the explicit `attachmentIds` references and `sendOriginal` flag accompany encrypted envelopes. The server cannot prove a ciphertext is authentic or encrypts the same plaintext to every recipient: GCM authentication happens on recipients.

A transaction under the global quota row lock checks the current membership/device set, verifies quotas, inserts the message UUID/digest tombstone, and inserts one delivery row per envelope. In that **same transaction**, attachment IDs and `sendOriginal` contribute to the message digest, selected uploads bind to this message UUID, expiry becomes acceptance time +72h, and grants snapshot exactly the target device set (including sender's other devices, excluding the sending device). The blob is stored only once, never duplicated per target. Identical message retries do not rebind, recreate ACKed grants/assets, or extend asset expiry; UUID retries remain accepted even after asset ACK/expiry while the message tombstone exists. Current recipient checks apply to first acceptance; successful identical retries preserve the existing message behavior even after recipient changes. Membership changes, device registration/revocation, ack, cleanup and send take this same first lock; all relevant writers are serialized. This prevents time-of-check/time-of-use races among these API operations. The stored sender public key is a **snapshot** in each delivery, not a join against a mutable/revoked device registry.

Identical retries from the same sender are idempotent for **168-hour TTL + 24-hour retry grace = 192 hours after original acceptance**, even after ack/device changes. Envelopes and attachment IDs can arrive in a different order. Pre-attachment text-only digest tombstones remain retry-compatible after upgrade: the server also recognizes the legacy digest only for `attachmentIds:[]` and `sendOriginal:false`; new messages always store the extended digest. While the tombstone exists, same UUID with different normalized payload, or another owner, is409 and cannot overwrite anything. Original `createdAt`/expiry is never extended. After 192 hours the tombstone is pruned and the server cannot recognize an old UUID: **clients must never retry expired messages or reuse UUIDs**. UUIDs are not a permanent anti-replay ledger. An accepted message is not proof of receipt/read. Every other conversation member must have at least one active registered device, otherwise409 `recipient_unavailable`; zero-recipient silent loss is rejected. There is no server history or later fan-out.

### GET `/inbox?deviceId=UUID`

Returns `{messages:[{id,messageId,conversationId,senderId,senderDeviceId,senderPublicKey,iv,ciphertext,createdAt,expiresAt}]}`. `id` is the **delivery database ID**, distinct from `messageId`. Only current actor's active device, its owned rows, unexpired rows, and current conversation memberships are returned. Ascending delivery-ID order, max100 per call. No cursor is needed: decrypt, persist locally if desired, ack and repeat until empty. Unacked rows repeat; deduplicate locally by message UUID and device ID. Do not ack undecryptable data automatically: surface a recovery/error choice instead of silently losing it.

### POST `/ack`

Body `{deviceId:"UUID",deliveryIds:["1","2"]}`. Up to500 positive decimal delivery IDs. Returns `{ok:true,deleted:2}`. Deletes **only** rows belonging to the current actor AND the requested active device. Other users' or other devices' IDs are ignored. Repeated acknowledgement is idempotent. This is server-queue deletion, not a read receipt to sender. **Message ACK never deletes attachment ciphertext or attachment grants.** Persist/download blobs independently, then use each asset's ACK endpoint.

### POST `/attachments`

Upload JSON `{id:"UUID",conversationId:"1",senderDeviceId:"UUID",variant:"preview"|"original",iv:"standard base64",ciphertext:"standard base64"}`. No multipart, plaintext, filename, MIME, key, URL, width or height. Conversation ID is a decimal **string**. Sending device must be owned and active and actor must currently belong to the conversation. IV is canonical standard padded base64 of12 bytes. Ciphertext is canonical standard padded base64 of AES-GCM ciphertext with appended16-byte tag: preview16–1,048,592 decoded bytes; original16–10,485,776 decoded bytes. Server validates format/bounds, not GCM authenticity or image content.

Returns metadata only `{attachment:{id,variant,expiresAt}}` (does not echo ciphertext; download returns the full blob). Upload is **pending** until message acceptance: expires upload time +1h, no grants and no recipient access. Identical upload retries are idempotent while present and do not extend expiry (even if already bound); different payload/owner/device/conversation/variant under that UUID is409. Expired/deleted assets have no permanent UUID tombstone; clients must never reuse UUIDs or retry an expired upload/message. Only a successful first message bind finalizes expiry to now +72h. Upload and send are separate requests: discard abandoned encrypted uploads locally and allow them to expire; there is no deletion API.

### GET `/attachments/{id}?deviceId=UUID`

Returns `{attachment:{id,variant,iv,ciphertext,expiresAt}}`. Requires current actor's **active owned device**, unexpired asset, and current conversation membership. A recipient also requires a grant snapshotted at first message acceptance and a bound asset. The uploader may retrieve their own pending or bound asset **only from the actual sending device** while it still exists. No access for new devices/members, even if the same user has another granted device. No public URLs or Flarum upload storage are used. Return404 for unavailable/foreign/ungranted assets. No download automatically acknowledges an asset.

### POST `/attachments/{id}/ack`

Body `{deviceId:"UUID"}`; returns `{ok:true,deleted:0|1}`. Only call **after successful download, authenticated decryption, and durable local persistence of the image bytes/descriptor**. The server cannot prove client persistence; this is a client obligation. Deletes only the grant belonging to the actor and that active device, never another device's grant. Missing/expired/already-ACKed/ungranted assets are idempotent `deleted:0`. Pending assets are not affected. Last grant ACK (or grant revocation on device/member removal) deletes the single bound blob and asset row. In groups it remains until **all snapshotted target devices** ACK, grants are revoked, or72h expiry; sender is expected to store their own image locally and has no grant. Message ACK is independent and never deletes assets.

## Cryptographic wire convention (client implementation)

Backend stores opaque bytes; interoperating clients use:

1. Registered static device ECDH key pair on P-256; derive shared secret with sender private/recipient public (recipient uses its private/sender snapshot public).
2. HKDF-SHA256, salt = UTF-8 message UUID, info = UTF-8 `xn-chat/v1:<senderDeviceId>:<recipientDeviceId>`, output256 bits.
3. AES-256-GCM, independent cryptographically random12-byte IV per envelope,128-bit tag appended to ciphertext as WebCrypto returns it.
4. Additional authenticated data = UTF-8 JSON serialization without whitespace of `[1,messageId,String(conversationId),String(senderId),senderDeviceId,recipientDeviceId]`.
5. Plaintext UTF-8 JSON `{version:1,text,createdAt}` for text. Images use exactly `{version:1,type:"image",text:"",createdAt:"ISO timestamp",image:{sendOriginal:false,preview:{id,key:"STANDARD_BASE64_RAW_32_BYTE_KEY",mime:"image/jpeg",size:123456,width:800,height:600},original:null}}`. With originals selected, `image.sendOriginal:true` and `image.original` is a second `{id,key,mime,size,width,height}` descriptor; preview is **always** uploaded and included. Descriptor keys are canonical standard padded base64 of32 raw bytes. Descriptors, keys, MIME, dimensions and plaintext sizes are **inside each encrypted message payload**, never top-level server fields. Public message request includes only `attachmentIds` and `sendOriginal` alongside envelopes. Validate descriptors and apply bounded image decoding locally; server does not inspect the encrypted shape.
6. For each attachment variant independently generate a cryptographically random32-byte AES-256-GCM key and fresh random12-byte IV (never reuse a key/IV pair). Encrypt image bytes with128-bit tag appended as WebCrypto returns it. Blob AAD is UTF-8 **`JSON.stringify(['xn-chat-attachment/v1',id,String(conversationId),variant])`** (no whitespace, lowercase UUIDs). Standard padded base64 key appears only in encrypted message descriptor; standard padded base64 IV/ciphertext go in the upload. Preview plaintext maximum1MiB, original10MiB; ensure ciphertext includes exactly16 extra tag bytes. Generate/upload original only when requested; API rejects attaching an original when `sendOriginal:false`. A malicious server cannot forge valid blob bytes without the descriptor key; descriptor ID/conversation/variant must match AAD. Do not log keys or descriptors. Download and persist needed image variants before their72h expiry, independently of seven-day message expiry.

Canonical UUID casing matters to salt/info/AAD: use lowercase as returned by the API. Peer-key TOFU pins can detect a changed key under an existing device UUID, but **new device enrollment is only authenticated by the server's directory/account session**, not an independent verified identity channel.

## Limits, locking and storage operations

Defaults are code constants in `ChatStore`, not exposed mutable settings:

- TTL168h; group100; active devices10/user; memberships100/user.
- Queued bytes:32MiB per sender,512MiB globally. Count **decoded ciphertext + IV**, not plaintext bytes, base64/database/index overhead, snapshots, tombstones, or client storage. Full recipient fan-out counts against sender quota. Physical storage needs additional headroom.
- Attachments have a **separate** decoded-ciphertext-only quota (GCM tag included, IV excluded):32MiB per uploading sender and512MiB globally. Count each blob once regardless of device grants, including pending uploads; message delivery queue quota is independent. All quota SUM/check/insert, binding, grant revocation, ACK and cleanup operations serialize under the existing global row lock. Pending uploads expire within1h; accepted assets expire72h after first bind. Existing actor mutation rate (including uploads), bounded blob size, quota and orphan TTL prevent unbounded abandoned upload growth; DB/base64 overhead still requires capacity planning.
- Rate limit fixed DB minute windows:60 mutation requests and180 GET requests per actor/minute, shared across workers. Rejected handler requests after authentication also consume a slot; failed DB transaction does not. Boundary bursts are possible. Rate-limit DB lock is committed separately before action, so failure rollback does not reset the counter. Unauthenticated abuse still needs proxy/Flarum limits.
- Request handler rejects known body sizes >48,000,000 bytes. **Also enforce a web-server/proxy request body limit**, because Flarum may parse the request before this handler and chunked/unknown stream lengths are not a memory-safety boundary.

Supported production databases are transactional **InnoDB MySQL/MariaDB** only (`ext-pdo_mysql` is a Composer platform requirement); SQLite is test-only and PostgreSQL is not supported. Every table explicitly selects InnoDB on MySQL; the server must support and honor that engine selection. A single permanent `xn_chat_locks` row (`id=global`) is the first `SELECT FOR UPDATE` lock for all mutations and sensitive membership snapshots. Lock scopes include global/sender queue SUMs plus inserts, so concurrent sends cannot oversubscribe quotas. This is deliberately low-throughput and requires load testing; it is not a high-scale chat broker. Only modify these tables through this code. Direct administrator SQL and core user deletion/permission changes are not serialized by this lock. SQLite tests do not validate row-lock concurrency and are not deployment assurance.

Run migrations normally (`php flarum migrate`). Register forum cron to invoke `php flarum schedule:run` every minute (Flarum's scheduler then invokes `xn-chat:cleanup` every5 minutes), or invoke `php flarum xn-chat:cleanup` from an independent cron. Cleanup takes the same DB lock, removes expired ciphertext, expired TTL+24h message tombstones, and >1-day-old rate buckets. Expired attachment rows and their grants are removed atomically in the same cleanup transaction. New sends and uploads also prune these rows before UUID/quota checks so a stopped scheduler does not permanently block queue capacity. Inbox TTL filtering is immediate even if deletion is delayed. Physical erasure can lag up to scheduler cadence or longer on outage.

Message UUID/digest tombstones store **metadata/digest, not ciphertext** and expire 24 hours after the original seven-day ciphertext expiry, regardless of earlier ack. Scheduled cleanup and opportunistic send pruning remove them, bounding the retry ledger to an eight-day traffic window when cleanup is healthy. There is no permanent replay/UUID-ownership protection after that window: a sufficiently old request can be accepted again under current membership/device checks. Clients must generate fresh random UUIDs and discard expired retries. Device tombstones remain retained to prevent device-key identity reuse, so heavy device rotation still needs an operator capacity/privacy policy. Conversation/user metadata is not ephemeral (membership caps bound conversations per user). There are no foreign keys to core user rows; after core account deletion stale metadata needs an operator retention/purge policy, and sends involving missing users are rejected.

## Mandatory backup and logging policy

**EXCLUDE BOTH `xn_chat_deliveries` AND `xn_chat_attachments` (with your configured DB table prefix) from every backup/export/snapshot that claims ephemeral ciphertext retention.** Deliveries contain message ciphertext/IV and public-key snapshots; attachments contain the single image ciphertext/IV. Attachment grants are recipient metadata and must follow the site's metadata policy. Do not put request/response bodies in application, reverse-proxy, APM, crash-report or access logs. Do not record inbox responses. Metadata tables can be backed up only under the site's disclosed privacy policy.

Table exclusion is not enough for physical database snapshots, VM backups, storage replication, transaction/binlogs/WAL, point-in-time archives, delayed replicas and forensic recovery. Those may retain deleted ciphertext. Configure exclusions/short retention or isolate the queue database/storage at infrastructure level as needed; the extension cannot enforce this automatically. Restoring metadata without the delivery table requires recreating its schema before enabling traffic. Backups of client browser profiles can also retain keys/history. Deleting SQL rows is not guaranteed secure erasure on underlying disks.

## Security scope and exclusions

This is **not an audited secure messenger**, has no Double Ratchet, no forward secrecy/post-compromise security, no independently authenticated multi-device identity protocol, no key transparency, no out-of-band safety-number verification UI, no encrypted metadata, and no read receipts. Static device-key compromise can expose recorded envelopes. HTTPS is mandatory. A malicious/compromised forum server, injected JavaScript or XSS can replace delivered client code, substitute directory keys, enroll devices or steal keys/plaintext. Browser storage is not a hardware keystore. Server sees actor IDs, membership, titles, device names/keys, traffic, message times, sizes and delivery status. Owner-controlled membership does not retroactively revoke content.

**Push notifications, websocket delivery, message editing, remote history sync/backfill, and plaintext server search are not implemented in v1.** Images use only opaque encrypted JSON uploads under the protocol above, never public filesystem URLs. Server observes image variant, reference IDs, sizes and `sendOriginal`; MIME, dimensions and keys stay encrypted. Do not upload plaintext images through this API or another Flarum endpoint as a workaround.

## Backend tests and deployment gate

PHP/Composer are unavailable in the authoring workspace; **PHP tests/lint were not executed here**. Committed PHPUnit tests cover UUID/base64/JWK/ID and attachment-list validation, transaction rollback, rate quota, cleanup pruning old tombstones while retaining the24-hour retry grace, live ciphertext preservation, opaque upload boundaries/ownership/idempotency, pending TTL, grant-only device access, independent message ACK, last-grant collection, orphan preservation, attachment quota, expiry/grant pruning, and original flag count validation. Attachment tests invoke private methods through reflection to isolate storage behavior without a complete Flarum HTTP boot; this is not route/auth or successful send integration coverage. Run against a Flarum1.8.17 PHP8.1+ installation with PHPUnit and `pdo_sqlite` available: `vendor/bin/phpunit --bootstrap vendor/autoload.php extensions/xn-chat/tests` (adjust extension path). Run `php -l` on every PHP source as well. PHPUnit is deliberately not a production dependency.

Before production, integration-test real Flarum routing/auth/CSRF/bearer handling and real InnoDB concurrency with at least these cases: another device/user's inbox and ack isolation; group nonowner mutation; revoked/missing/new device fan-out409; own-other-device delivery; UUID replay after ack/expiry; other-owner UUID collision; sender snapshot after revocation; concurrent near-capacity global and sender sends; concurrent remove/send and revoke/send; expiry cleanup/inbox exclusion; Member permission migration and permission revocation; malicious private/off-curve JWK; max encrypted-byte and aggregate quota boundary; no ciphertext in logs/backups. Static review alone does not establish these runtime properties.
