# One-to-one WebRTC calls: signaling contract

All endpoints are under `/api/xn-chat/v1` (use the forum API base rather than hard-coding `/api`). They use the existing authenticated Flarum session and CSRF protection. Both users must currently have `xnChat.use`. Only a `direct` conversation with exactly two current members is eligible; groups are never callable. The request device must be an owned, registered, unrevoked chat device. The API trusts the authenticated session's supplied device identifier, not a separate device secret.

This is signaling only: no media uploads, recording, transcoding, TURN relay or TURN credentials. Browsers handle peer-to-peer media using WebRTC DTLS-SRTP. HTTPS (or localhost), browser microphone/camera permissions, and compatible networking are required. STUN-only connectivity can fail behind restrictive/symmetric NATs and firewalls; failure is an accepted limitation. No server ICE configuration/bootstrap field is added. A client selecting `stun:stun.cloudflare.com:3478` contacts an external service and must disclose that fact; deployments may choose another STUN-only endpoint. Do not present this as guaranteed connectivity or as the chat envelope E2EE protocol.

## Call endpoints

`POST /calls`

```json
{"id":"UUID","conversationId":"123","deviceId":"UUID","mode":"audio"}
```

`mode` is `audio` or `video`. Response: `{"call":call}`. Creating the same UUID with identical owner/device/conversation/mode is idempotent during its retention window. Reusing it with a different tuple is 409. Use a fresh UUID for every new attempt. Either participant already having a ringing/accepted call returns 409 with code `busy`. Busy is per **user**, across both caller/callee roles and every device and conversation. The DB shared global transaction lock serializes the busy check and insert, acceptance, device revocation, membership mutations and signaling across workers.

`GET /calls?deviceId=UUID` returns `{"calls":[call]}`:

- Incoming ringing calls are visible on **all** current callee devices.
- Caller ringing calls and accepted calls are visible only on their bound device. Acceptance atomically claims one callee device; other devices cease seeing the accepted call.
- Terminal call metadata is retained 120 seconds after ending. It is visible on the bound caller device and all current callee devices, so losing devices can dismiss their incoming UI.
- Invalid current membership, permission, conversation type or bound-device revocation hides the call, including old metadata. Clients must also tear down local media when a previously active call disappears.

`POST /calls/{id}/action`

```json
{"deviceId":"UUID","action":"accept"}
```

Returns `{"call":call}`. Actions:

- `accept`: callee only, while ringing. The first device wins under the shared lock. Repeating acceptance from the **same** winning device returns the accepted call idempotently. Another device gets 409. The API cannot distinguish tabs that share one device UUID: the client must provide a cross-tab ownership lock.
- `reject`: any active callee device while ringing. Transitions to rejected. Repeating rejection is idempotent; rejecting an accepted/otherwise terminal call returns 409.
- `end`: bound caller or bound callee device only. Caller can cancel ringing. Repeating from a bound device on a retained terminal call is idempotent.
- `heartbeat`: bound caller/callee device only; updates **only that participant's** timestamp, not the other participant's. Polling and signal traffic do not count as heartbeat. Send approximately every 20 seconds. Ringing callee devices are unclaimed and cannot heartbeat.

The exact call object (user/conversation identifiers are strings) is:

```json
{
  "id":"UUID", "conversationId":"123", "callerId":"1", "calleeId":"2",
  "callerDeviceId":"UUID", "calleeDeviceId":null,
  "mode":"audio", "state":"ringing", "reason":null,
  "createdAt":"2026-11-29T06:00:00Z", "acceptedAt":null, "endedAt":null
}
```

`calleeDeviceId` becomes a UUID on acceptance. Timestamps use UTC ISO 8601. `state` is exactly `ringing|accepted|ended|rejected|missed`. Reasons are null while active, then `cancelled`, `hangup`, `rejected`, `ring_timeout`, `heartbeat_timeout`, `max_duration`, or `unavailable`. Ringing expires at 60 seconds (`missed`). Accepted calls expire when **either** heartbeat is at least 90 seconds old, or at four hours since acceptance. Acceptance initializes both heartbeat timestamps; same-device acceptance retries do not refresh them. Poll, action and create operations expire/prune calls. Signal operations do so as well. Expiry commits even if the following action fails, so a late accept/heartbeat cannot resurrect a call. Scheduled `xn-chat:cleanup` also expires calls and prunes signal/terminal rows; install the normal Flarum scheduler.

## Signals

Only the two bound, owned, currently active devices can send/read signals, and only while the call is accepted. Every operation rechecks current conversation membership, both users' permissions and both bound devices' revocation. A newly registered device cannot retrieve old signals.

`POST /calls/{id}/signals`

```json
{"deviceId":"UUID","kind":"offer","payload":{"type":"offer","sdp":"v=0\r\n..."}}
```

Returns `{"id":"123"}` (decimal string). `offer` is caller-only; `answer` is callee-only after the offer. Exactly one of each is admitted. Retrying the same sender/kind/SDP returns the original ID (also after the plaintext signal has expired), without refreshing its TTL; different SDP returns 409. SDP payload field order is canonicalized for retry comparison. ICE retries are **not** deduplicated: avoid blind retries, tolerate duplicate candidates at the receiver, and budget for them. Renegotiation/ICE restart is not supported: start a fresh call instead.

ICE is **batched**, not an unwrapped candidate:

```json
{
  "deviceId":"UUID", "kind":"ice",
  "payload":{"candidates":[
    {"candidate":"candidate:...", "sdpMid":"0", "sdpMLineIndex":0, "usernameFragment":"optional"}
  ]}
}
```

Each candidate requires `candidate` string, `sdpMid` string or null, and `sdpMLineIndex` integer 0–65535 or null. `usernameFragment` is optional string or null. An empty candidate string is allowed for end-of-candidates; null candidate objects are not. Clients must serialize RTCIceCandidate via `toJSON()`, retaining the nullable required fields. Each batch contains 1–32 candidates and its encoded payload must also fit **16 KiB**: split by byte size, not merely by count. Each complete encoded candidate object is at most **2 KiB**. SDP strings are nonempty UTF-8 and at most **65,536 bytes**, excluding the JSON wrapper; SDP may contain CRLF. Candidate mid/username strings are at most 256 bytes. Unsupported/unknown body and nested signal fields are rejected (422); do not send media, credentials or arbitrary metadata.

`GET /calls/{id}/signals?deviceId=UUID&after=0` returns:

```json
{"signals":[{"id":"123","senderDeviceId":"UUID","kind":"ice","payload":{"candidates":[{"candidate":"candidate:...","sdpMid":"0","sdpMLineIndex":0}]}}]}
```

Only **remote** signals with ID strictly greater than `after` are returned, sorted by numeric ID. `after` defaults to `0` and is a nonnegative decimal string up to signed 64-bit maximum. Keep the highest received ID as cursor, even if processing has to wait for remote SDP. Each ICE response entry remains a batch; iterate `payload.candidates`. Do not assume contiguous IDs: IDs are global and own signals are filtered. Accepted-call responses may be empty. A nonaccepted call returns 409; an unbound or unauthorized device returns 404. Stop polling on terminal/disappearance and release local tracks. Bound-device ownership does not imply permission to replay terminal signals.

## Limits, retention and operations

- Separate per-user call buckets: **180 reads/minute and 180 writes/minute**, fixed windows, independent of chat's 60 writes/180 reads. This accommodates call and signal polling at 1.5 seconds (about 80 call reads/minute); inbox continues in its own chat bucket. Batches avoid an ICE burst exhausting write limits. Heartbeats, actions and create share the call write bucket. 429 includes `Retry-After: 60`; implement backoff, not tight retry loops.
- Maximum **512 logical signals/call total**, counting every ICE candidate plus one offer and one answer, not just the number of batches. Cumulative encoded payload limit **2 MiB/call**, with **32 MiB global live signal** cap. Expiration/deletion does not replenish a call's cumulative count/byte budget.
- Active signal plaintext has a **300-second TTL**. Terminal signals are deleted **immediately**, a stricter policy than the terminal metadata's 120-second retention. Scheduled cleanup removes expired data; without traffic or scheduler, expired rows remain physically stored until cleanup runs, although expired signals cannot be retrieved. The call tombstone holds SDP SHA-256 digests/original IDs for idempotent retries, not SDP plaintext.
- Application code never logs request bodies, SDP, ICE, query strings, or exception messages. Logging infrastructure outside the extension must also disable request/response body capture for these endpoints, including APM, reverse proxies and database query logs.
- SDP/ICE are **transient plaintext sensitive network information**, potentially including peer public/private network addresses and WebRTC fingerprints. They are not encrypted chat envelopes. Exclude `xn_chat_call_signals` from backups, exports, database replication archives and analytics; deleting rows does not erase previously captured backups/binlogs. Configure suitable backup/binlog/replica retention or use an isolated transient database policy. Do not claim deletion guarantees for operator-controlled copies. Peer connections and public STUN can expose IP addresses even after the signaling row is gone.
- Errors use `{"error":{"code":"...","message":"..."}}`; 401 authentication, 403 permission, 404 unavailable/unauthorized resource, 409 lifecycle/claim/role-sequence conflicts, 413 body size, 415 media type, 422 validation and 429 rate/quota. Successful/error responses are `Cache-Control: no-store`.

## Verification

PHPUnit behavior coverage is in `tests/CallStoreTest.php` and validation boundaries in `tests/CallValidationTest.php`; existing database tests apply migration 000004 too. Run `composer test` in a PHP 8.1+ Flarum 1.8.17 development checkout with `pdo_sqlite`. SQLite does not prove row-lock semantics: test concurrent create in both directions and acceptance by two different devices against MySQL/InnoDB before production rollout. Also test permissions removed, devices revoked, membership removed, worker restart, lost SDP POST response/retry, signal TTL, server cleanup without polling, NAT failure and two tabs sharing one device. In the implementation environment PHP was unavailable; a JavaScript PHP parser was used for syntax validation, not PHP runtime execution.
