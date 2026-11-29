<?php

namespace XN\Chat;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use XN\Chat\Api\ApiError;

/** Mesh signaling only. Every mutation/claim/quota check shares ChatStore's FIRST global lock. */
final class GroupCallStore
{
    // Keep the optional test hook null in Flarum's Illuminate 8 container.
    // Container::resolveClass uses the default for non-instantiable Closure.
    public function __construct(private ChatStore $store, private ?\Closure $permission = null) {}
    private function db(): ConnectionInterface { return $this->store->db; }
    private function missing(): never { throw new ApiError(404, 'not_found', 'Group call or device unavailable.'); }
    private function conflict(string $message): never { throw new ApiError(409, 'conflict', $message); }
    private function permitted(int $uid): bool
    {
        if ($this->permission) return (bool) ($this->permission)($uid);
        $u = User::find($uid);
        return $u && $u->can('xnChat.use');
    }
    private function deviceValid(int $uid, ?string $device = null): bool
    {
        $q = $this->db()->table('xn_chat_devices')->where('user_id', $uid)->whereNull('revoked_at');
        if ($device !== null) $q->where('id', $device);
        return $q->exists();
    }
    private function owned(int $uid, string $device): void
    {
        if (!$this->permitted($uid) || !$this->deviceValid($uid, $device)) $this->missing();
    }
    private function memberValid(object $r, int $uid): bool
    {
        return $this->permitted($uid) && $this->db()->table('xn_chat_conversations')->where('id', $r->conversation_id)->where('type', 'group')->exists()
            && $this->db()->table('xn_chat_members')->where('conversation_id', $r->conversation_id)->where('user_id', $uid)->exists();
    }
    public function rate(int $uid, bool $write): void
    {
        $this->store->atomic(function () use ($uid, $write) {
            $id = $uid.':group-call:'.($write ? 'write' : 'read');
            $window = intdiv(time(), 60);
            $r = $this->db()->table('xn_chat_rates')->where('id', $id)->first();
            $hits = $r && (int) $r->window === $window ? (int) $r->hits : 0;
            if ($hits >= 180) throw new ApiError(429, 'rate_limited', 'Group call request limit reached; retry next minute.');
            $this->db()->table('xn_chat_rates')->updateOrInsert(['id' => $id], ['window' => $window, 'hits' => $hits + 1]);
        });
    }
    /** Direct ringing reserves both users, as before; group invitations never reserve a user. Under global lock. */
    public static function busy(ConnectionInterface $db, int $uid): bool
    {
        return $db->table('xn_chat_calls')->whereIn('state', ['ringing', 'accepted'])->where(function ($q) use ($uid) { $q->where('caller_id', $uid)->orWhere('callee_id', $uid); })->exists()
            || $db->table('xn_chat_group_call_members')->where('user_id', $uid)->where('state', 'joined')->whereIn('call_id', $db->table('xn_chat_group_calls')->where('state', 'active')->select('id'))->exists();
    }
    public static function depart(ConnectionInterface $db, string $id, int $uid, string $state = 'left'): void
    {
        $db->table('xn_chat_group_call_members')->where('call_id', $id)->where('user_id', $uid)->update(['state' => $state]);
        $db->table('xn_chat_group_call_signals')->where('call_id', $id)->where(function ($q) use ($uid) { $q->where('from_user_id', $uid)->orWhere('to_user_id', $uid); })->delete();
    }
    private static function finish(ConnectionInterface $db, string $id, string $reason): void
    {
        $db->table('xn_chat_group_calls')->where('id', $id)->update(['state' => 'ended', 'reason' => $reason, 'ended_at' => ChatStore::now()]);
        $db->table('xn_chat_group_call_members')->where('call_id', $id)->where('state', 'joined')->update(['state' => 'left']);
        $db->table('xn_chat_group_call_members')->where('call_id', $id)->where('state', 'invited')->update(['state' => 'missed']);
        $db->table('xn_chat_group_call_signals')->where('call_id', $id)->delete();
    }
    public static function settle(ConnectionInterface $db, string $id): void
    {
        if (!$db->table('xn_chat_group_calls')->where('id', $id)->where('state', 'active')->exists()) return;
        $q = $db->table('xn_chat_group_call_members')->where('call_id', $id);
        $joined = (clone $q)->where('state', 'joined')->count();
        $invited = (clone $q)->where('state', 'invited')->count();
        if ($joined === 0 || ($joined === 1 && $invited === 0)) self::finish($db, $id, 'insufficient_participants');
    }
    /** Safe inside ChatStore global lock; permission revalidation is additionally done by cleanup(). */
    public static function prune(ConnectionInterface $db): int
    {
        $now = time();
        foreach ($db->table('xn_chat_group_calls')->where('state', 'active')->get() as $r) {
            if (strtotime($r->created_at.' UTC') <= $now - 14400) { self::finish($db, $r->id, 'max_duration'); continue; }
            foreach ($db->table('xn_chat_group_call_members')->where('call_id', $r->id)->whereIn('state', ['joined', 'invited'])->get() as $m) {
                $member = $db->table('xn_chat_members')->where('conversation_id', $r->conversation_id)->where('user_id', $m->user_id)->exists();
                $devices = $db->table('xn_chat_devices')->where('user_id', $m->user_id)->whereNull('revoked_at');
                if ($m->device_id !== null) $devices->where('id', $m->device_id);
                if (!$member || !$devices->exists()) self::depart($db, $r->id, (int) $m->user_id);
                elseif ($m->state === 'invited' && strtotime($r->created_at.' UTC') <= $now - 60) self::depart($db, $r->id, (int) $m->user_id, 'missed');
                elseif ($m->state === 'joined' && strtotime($m->heartbeat_at.' UTC') <= $now - 90) self::depart($db, $r->id, (int) $m->user_id);
            }
            self::settle($db, $r->id);
        }
        $n = $db->table('xn_chat_group_call_signals')->where('expires_at', '<=', ChatStore::now())->delete();
        $ids = $db->table('xn_chat_group_calls')->whereNotNull('ended_at')->where('ended_at', '<=', gmdate('Y-m-d H:i:s', $now - 120))->pluck('id')->all();
        foreach (['signals', 'pairs', 'members'] as $suffix) $db->table('xn_chat_group_call_'.$suffix)->whereIn('call_id', $ids)->delete();
        return $n + $db->table('xn_chat_group_calls')->whereIn('id', $ids)->delete();
    }
    public function cleanup(): void
    {
        $this->store->atomic(function () {
            self::prune($this->db());
            CallStore::prune($this->db());
            foreach ($this->db()->table('xn_chat_group_calls')->where('state', 'active')->get() as $r) {
                foreach ($this->db()->table('xn_chat_group_call_members')->where('call_id', $r->id)->whereIn('state', ['invited', 'joined'])->get() as $m) {
                    if (!$this->memberValid($r, (int) $m->user_id)) self::depart($this->db(), $r->id, (int) $m->user_id);
                }
                self::settle($this->db(), $r->id);
            }
        });
    }
    private function run(callable $fn): array { $this->cleanup(); return $this->store->atomic($fn); }
    private function row(int $uid, string $id): object
    {
        $r = $this->db()->table('xn_chat_group_calls')->where('id', $id)->first();
        if (!$r || !$this->memberValid($r, $uid) || !$this->db()->table('xn_chat_group_call_members')->where('call_id', $id)->where('user_id', $uid)->exists()) $this->missing();
        return $r;
    }
    private function participant(string $id, int $uid): ?object { return $this->db()->table('xn_chat_group_call_members')->where('call_id', $id)->where('user_id', $uid)->first(); }
    private function json(object $r): array
    {
        return ['id' => $r->id, 'conversationId' => (string) $r->conversation_id, 'type' => 'group', 'creatorId' => (string) $r->creator_id,
            'mode' => $r->mode, 'state' => $r->state, 'reason' => $r->reason, 'createdAt' => ChatStore::iso($r->created_at), 'endedAt' => $r->ended_at === null ? null : ChatStore::iso($r->ended_at), 'maxParticipants' => (int) $r->max_participants,
            'participants' => $this->db()->table('xn_chat_group_call_members')->where('call_id', $r->id)->orderBy('user_id')->get()->map(fn ($m) => ['userId' => (string) $m->user_id, 'deviceId' => $m->device_id, 'state' => $m->state, 'joinedAt' => $m->joined_at === null ? null : ChatStore::iso($m->joined_at)])->all()];
    }
    public function create(int $uid, string $id, string $cid, string $device, string $mode, array $invitees): array
    {
        if (!in_array($mode, ['audio', 'video'], true)) Validation::fail('Invalid group call mode.');
        $max = $mode === 'video' ? 4 : 6;
        if (!array_is_list($invitees) || count($invitees) < 1 || count($invitees) >= $max) Validation::fail('Invalid invitee count.');
        foreach ($invitees as $v) if (!is_string($v) || !preg_match('/^[1-9][0-9]{0,9}$/D', $v) || (int) $v > 4294967295) Validation::fail('Invitee IDs must be user ID strings.');
        $invitees = array_map('intval', $invitees);
        if (count(array_unique($invitees)) !== count($invitees) || in_array($uid, $invitees, true)) Validation::fail('Duplicate or self invitation.');
        sort($invitees, SORT_NUMERIC);
        return $this->run(function () use ($uid, $id, $cid, $device, $mode, $invitees, $max) {
            $this->owned($uid, $device);
            $existing = $this->db()->table('xn_chat_group_calls')->where('id', $id)->first();
            if ($existing) {
                $m = $this->participant($id, $uid);
                $original = $this->db()->table('xn_chat_group_call_members')->where('call_id', $id)->where('user_id', '!=', $uid)->orderBy('user_id')->pluck('user_id')->map(fn ($v) => (int) $v)->all();
                if ((int) $existing->creator_id !== $uid || !$m || $m->device_id !== $device || (string) $existing->conversation_id !== $cid || $existing->mode !== $mode || $original !== $invitees) $this->conflict('Group call UUID already used.');
                return ['call' => $this->json($this->row($uid, $id))];
            }
            $r = (object) ['id' => $id, 'conversation_id' => $cid, 'creator_id' => $uid, 'mode' => $mode, 'state' => 'active', 'reason' => null, 'max_participants' => $max, 'created_at' => ChatStore::now(), 'ended_at' => null, 'signal_bytes' => 0];
            foreach (array_merge([$uid], $invitees) as $v) {
                if (!$this->memberValid($r, $v) || !$this->deviceValid($v)) $this->missing();
                if ($v !== $uid && $this->db()->table('xn_chat_group_call_members')->where('user_id', $v)->where('state', 'invited')->whereIn('call_id', $this->db()->table('xn_chat_group_calls')->where('state', 'active')->select('id'))->count() >= 10) throw new ApiError(429, 'invite_quota', 'User has too many pending group invitations.');
            }
            if (self::busy($this->db(), $uid)) throw new ApiError(409, 'busy', 'Already in a call.');
            $this->db()->table('xn_chat_group_calls')->insert((array) $r);
            foreach (array_merge([$uid], $invitees) as $v) $this->db()->table('xn_chat_group_call_members')->insert(['call_id' => $id, 'user_id' => $v, 'device_id' => $v === $uid ? $device : null, 'state' => $v === $uid ? 'joined' : 'invited', 'joined_at' => $v === $uid ? $r->created_at : null, 'heartbeat_at' => $v === $uid ? $r->created_at : null]);
            return ['call' => $this->json($r)];
        });
    }
    public function listing(int $uid, string $device): array
    {
        return $this->run(function () use ($uid, $device) {
            $this->owned($uid, $device);
            $out = [];
            foreach ($this->db()->table('xn_chat_group_call_members')->where('user_id', $uid)->get() as $m) {
                $r = $this->db()->table('xn_chat_group_calls')->where('id', $m->call_id)->first();
                if ($r && $this->memberValid($r, $uid) && ($m->device_id === null || $m->device_id === $device)) $out[] = $this->json($r);
            }
            return ['calls' => $out];
        });
    }
    public function action(int $uid, string $id, string $device, string $action): array
    {
        return $this->run(function () use ($uid, $id, $device, $action) {
            $this->owned($uid, $device);
            $r = $this->row($uid, $id);
            $m = $this->participant($id, $uid);
            if ($action === 'accept') {
                if ($r->state !== 'active') $this->conflict('Group call ended.');
                if ($m->state === 'joined' && $m->device_id === $device) return ['call' => $this->json($r)];
                if ($m->state !== 'invited') $this->conflict('Invitation unavailable or claimed by another device; no rejoin.');
                if (self::busy($this->db(), $uid)) throw new ApiError(409, 'busy', 'Already in a call.');
                $this->db()->table('xn_chat_group_call_members')->where('call_id', $id)->where('user_id', $uid)->update(['state' => 'joined', 'device_id' => $device, 'joined_at' => ChatStore::now(), 'heartbeat_at' => ChatStore::now()]);
            } elseif ($action === 'reject') {
                if ($m->state !== 'invited' && $m->state !== 'rejected') $this->conflict('Only invited participants may reject.');
                if ($m->state === 'invited') self::depart($this->db(), $id, $uid, 'rejected');
            } elseif ($action === 'leave' || $action === 'heartbeat') {
                if ($m->device_id !== $device) $this->missing();
                if ($action === 'leave') {
                    if ($m->state === 'joined') self::depart($this->db(), $id, $uid);
                } else {
                    if ($r->state !== 'active' || $m->state !== 'joined') $this->conflict('Participant is not joined.');
                    $this->db()->table('xn_chat_group_call_members')->where('call_id', $id)->where('user_id', $uid)->update(['heartbeat_at' => ChatStore::now()]);
                }
            } else Validation::fail('Invalid group call action.');
            self::settle($this->db(), $id);
            return ['call' => $this->json($this->row($uid, $id))];
        });
    }
    private function joined(int $uid, string $id, string $device): object
    {
        $this->owned($uid, $device);
        $r = $this->row($uid, $id);
        $m = $this->participant($id, $uid);
        if ($m->device_id !== $device) $this->missing();
        if ($r->state !== 'active' || $m->state !== 'joined') $this->conflict('Signals require a joined participant.');
        return $r;
    }
    public function signals(int $uid, string $id, string $device, string $after): array
    {
        return $this->run(function () use ($uid, $id, $device, $after) {
            $this->joined($uid, $id, $device);
            return ['signals' => $this->db()->table('xn_chat_group_call_signals')->where('call_id', $id)->where('to_user_id', $uid)->where('id', '>', $after)->orderBy('id')->get()->map(fn ($s) => ['id' => (string) $s->id, 'senderDeviceId' => $s->sender_device_id, 'fromUserId' => (string) $s->from_user_id, 'toUserId' => (string) $s->to_user_id, 'kind' => $s->kind, 'payload' => json_decode($s->payload, true, 32, JSON_THROW_ON_ERROR)])->all()];
        });
    }
    public function sendSignal(int $uid, string $id, string $device, int $to, string $kind, array $payload): array
    {
        $encoded = CallValidation::signal($kind, $payload);
        return $this->run(function () use ($uid, $id, $device, $to, $kind, $payload, $encoded) {
            $r = $this->joined($uid, $id, $device);
            $target = $this->participant($id, $to);
            if ($to === $uid || !$target || $target->state !== 'joined' || !$this->memberValid($r, $to) || !$this->deviceValid($to, $target->device_id)) $this->missing();
            if (($kind === 'offer' && $uid > $to) || ($kind === 'answer' && $uid < $to)) $this->missing();
            $key = ['call_id' => $id, 'low_id' => min($uid, $to), 'high_id' => max($uid, $to)];
            $q = $this->db()->table('xn_chat_group_call_pairs')->where($key);
            $pair = $q->first();
            if (!$pair) { $this->db()->table('xn_chat_group_call_pairs')->insert($key); $pair = $q->first(); }
            if ($kind !== 'ice' && $pair->{$kind.'_digest'} !== null) {
                if (hash_equals($pair->{$kind.'_digest'}, hash('sha256', $encoded))) return ['id' => (string) $pair->{$kind.'_signal_id'}];
                $this->conflict('Pair SDP already sent with a different payload.');
            }
            if ($kind === 'answer' && $pair->offer_digest === null) $this->conflict('Pair offer missing.');
            $count = $kind === 'ice' ? count($payload['candidates']) : 1;
            $bytes = strlen($encoded);
            if ((int) $pair->signal_count + $count > 512 || (int) $pair->signal_bytes + $bytes > 2097152 || (int) $r->signal_bytes + $bytes > 10485760 || (int) $this->db()->table('xn_chat_group_call_signals')->sum('bytes') + $bytes > 33554432) throw new ApiError(429, 'signal_quota', 'Group signal quota exceeded.');
            $sid = $this->db()->table('xn_chat_group_call_signals')->insertGetId(['call_id' => $id, 'sender_device_id' => $device, 'from_user_id' => $uid, 'to_user_id' => $to, 'kind' => $kind, 'payload' => $encoded, 'bytes' => $bytes, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 300)]);
            $updates = ['signal_count' => (int) $pair->signal_count + $count, 'signal_bytes' => (int) $pair->signal_bytes + $bytes];
            if ($kind !== 'ice') { $updates[$kind.'_digest'] = hash('sha256', $encoded); $updates[$kind.'_signal_id'] = $sid; }
            $q->update($updates);
            $this->db()->table('xn_chat_group_calls')->where('id', $id)->update(['signal_bytes' => (int) $r->signal_bytes + $bytes]);
            return ['id' => (string) $sid];
        });
    }
}
