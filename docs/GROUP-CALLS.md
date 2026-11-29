# Group mesh calls

Group calls use **separate** `/api/xn-chat/v1/group-calls` routes. Existing direct-call routes and payloads are unchanged. Run migration `2026_11_29_000005_create_group_call_tables` before serving this release. Tables are InnoDB and all claims, membership/device changes, direct/group busy checks and quotas share ChatStore's FIRST global lock. No PHP media server, SFU, MCU, recording or media relay is provided: these endpoints exchange WebRTC signaling only. Browser mesh sends media separately to each peer. HTTPS, browser media support and appropriate STUN/TURN deployment remain necessary; TURN is a separate service, not this extension.

## Five endpoints

All endpoints require authentication, `xnChat.use`, an owned non-revoked device UUID, and current group-conversation membership. POST requires `application/json`, a JSON object, strict known fields and at most 400000 request bytes. No-store responses use the existing `{error:{code,message}}` format. IDs below are strings except `maxParticipants` (number).

* `POST /group-calls`: `{id,conversationId,deviceId,mode,inviteeIds}` returns `{call}`. `id` is a UUID; `mode` is `audio` or `video`. Explicit `inviteeIds` is mandatory, a list of unique positive decimal **user ID strings**, excludes creator, and includes at least one member. Video has at most 4 total participants; audio at most 6, including creator. All selected users must currently have chat permission, group membership and at least one active device. There is no implicit whole-group invitation. Creator immediately joins on the supplied device. Retrying the same UUID/creator/device/mode/conversation/selected users returns the same call; different inputs conflict. Selection order is immaterial.
* `GET /group-calls?deviceId=UUID` returns `{calls:[...]}`. Invited/unclaimed participants see the invitation on all their active devices. Joined participants see it only on their bound device, including its terminal metadata. Rejected/missed invitations that were never claimed remain visible on active devices. Unselected users see nothing. Permission or membership loss hides the call immediately on the next request.
* `POST /group-calls/{id}/action`: `{deviceId,action}` returns `{call}`. Actions: `accept`, `reject`, `leave`, `heartbeat`. First accepting device wins atomically; same-device accept is idempotent while joined. Another device conflicts. Reject applies only to pending invitations (idempotent after rejection). Leave applies to the bound device (idempotent). No participant may rejoin the same UUID after leaving; create a fresh call instead. A pending invitation is **not** media consent: clients must not prompt for/capture media until explicit user acceptance.
* `GET /group-calls/{id}/signals?deviceId=UUID&after=0` returns `{signals:[{id,senderDeviceId,fromUserId,toUserId,kind,payload}]}` in increasing signal ID order, strictly after the cursor. This is **one aggregate GET for all pairs addressed to the local user**, not a GET per peer. Only the locally joined bound device may retrieve signals. Signals sent by the local user are not returned. Keep a per-call cursor, advancing to the highest returned ID.
* `POST /group-calls/{id}/signals`: `{deviceId,toUserId,kind,payload}` returns `{id}`. `toUserId` is a user ID string. Both users must be joined and bound to active devices. No broadcast, arbitrary target or self signaling. Kinds and payloads reuse CallValidation: `offer`/`answer` with `{type,sdp}` (SDP at most 64 KiB), or `ice` with `{candidates:[...]}` (1–32 validated candidates, each at most 2 KiB and batch at most 16 KiB). Only the **numerically smaller user ID** can offer; only the larger can answer, after that pair's offer. Each unordered pair has one immutable offer and answer; identical canonical payload retry returns its original signal ID, changed SDP conflicts. ICE is not deduplicated. Pair identity survives signal expiry and no renegotiation/rejoin is supported on a call UUID.

## Call representation

```json
{
  "id": "c9a8679e-8333-4abc-9445-cf618a8e5100",
  "conversationId": "123",
  "type": "group",
  "creatorId": "1",
  "mode": "video",
  "state": "active",
  "reason": null,
  "createdAt": "2026-11-29T00:00:00Z",
  "endedAt": null,
  "maxParticipants": 4,
  "participants": [
    {"userId":"1","deviceId":"c9a8679e-8333-4abc-9445-cf618a8e0001","state":"joined","joinedAt":"2026-11-29T00:00:00Z"},
    {"userId":"2","deviceId":null,"state":"invited","joinedAt":null}
  ]
}
```

Call state is `active|ended`. Participant state is `invited|joined|left|rejected|missed`; device and joined time stay stable after claim, even after departure. Roster ordering is numeric user ID. `maxParticipants` is the mode's upper bound, not selected-roster length. Terminal `reason` is `insufficient_participants` or `max_duration`; individual expiry/removal is represented by participant state, not a per-participant reason.

## Lifecycle, busy and limits

Invitations expire 60 seconds after call creation. Joined heartbeat expires after 90 seconds; heartbeat only refreshes the actor's bound participant. Clients should heartbeat regularly, including while invitations are pending. Calls end at 4 hours from creation. The precise viability rule is: **end if joined count is zero, or joined count is one and invited count is zero**. Thus the initial creator plus pending invite is viable, creator departure is not privileged, and two remaining joined peers continue without the creator. Ending changes joined participants to left and pending invitations to missed.

Each user may occupy only one joined DIRECT or GROUP session globally. Existing direct ringing also reserves both direct participants, preserving its original behavior. Group invitations do **not** reserve busy status: an invited user may start a direct/group call elsewhere. Accepting a group invitation while direct ringing/accepted or group joined returns `409 busy` without consuming the invitation. Direct create checks both users against joined groups; direct accept also checks joined groups. All checks use the same global lock. There is no automatic invitee busy rejection at group creation.

At most 10 active pending group invitations per invitee are permitted (`429 invite_quota`). Create is additionally bounded by group write rate. Group endpoints have separate read/write buckets, each 180 requests per user per minute, separate from direct calls and messaging. A 1.5-second call-list poll plus one aggregate signals GET per active call fits; batch ICE and avoid per-peer polling. `429` responses include `Retry-After: 60` (quota recovery may require more time or a new call).

Each unordered pair has cumulative limits of 512 logical signals (each ICE candidate counts as one) and 2 MiB encoded payload; each call has cumulative 10 MiB. These counters **never reset after expiry or departure**. Queued group signals have a separate global 32 MiB cap, independent of the existing direct-call 32 MiB cap. SDP digests/IDs persist with pair metadata, so an idempotent retry after TTL returns the original ID but does not resurrect expired SDP; a fresh call is needed if negotiation was abandoned.

Signals expire after 300 seconds and are deleted immediately for every affected incoming/outgoing pair on participant departure, membership removal, bound-device revocation, or group end. Revoking an unclaimed invitee's last active device also removes that invitation; revoking one of several unclaimed devices does not. Membership/device mutation paths run pruning before returning under the global lock. Permission is revalidated on group/direct call API cleanup; revoked permission is hidden and causes departure on the next call API operation, not via an event hook. Terminal metadata (including pair counters/digests) is retained for 120 seconds after group end, then pruned. Static `GroupCallStore::prune` is called by ChatStore pruning and scheduled cleanup under lock. Cleanup is request-driven or scheduler-driven, not a real-time timer: clients must handle terminal responses and stop local media/peer connections themselves.

## Verification and deployment caveats

PHP behavior tests cover explicit invitation selection, first-device claims, no rejoin, creator departure, pair roles/order/idempotence/cursors, target isolation, direct/group cross-busy, expiry, permission/device/membership loss, quota persistence and separate rate buckets. Existing SQLite fixtures include migration 000005. SQLite behavior tests do not prove MySQL row-lock races: run two-worker InnoDB concurrent accept/direct-create/group-create tests before production. The implementation uses no foreign-key cascades; cleanup explicitly removes dependents. Run the Flarum scheduler, inspect generic server error classes without logging SDP/ICE, and monitor locked-table contention and storage growth. Signaling payloads contain sensitive network/session details and are not end-to-end encrypted by the chat message envelope; serve only over authenticated HTTPS and do not log them.
