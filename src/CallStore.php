<?php

namespace XN\Chat;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use XN\Chat\Api\ApiError;

/** All authorization, user-busy checks, claims and signals share ChatStore's FIRST global lock. */
final class CallStore
{
    public const SIGNAL_TTL = 300;
    public const MAX_SIGNAL_BYTES = 2097152;
    public const GLOBAL_SIGNAL_BYTES = 33554432;

    // Illuminate 8 falls back to this null default when Closure cannot be resolved;
    // production authorization therefore always uses Flarum User::can below.
    public function __construct(private ChatStore $store, private ?\Closure $permission = null) {}
    private function db(): ConnectionInterface { return $this->store->db; }
    private function missing(): never { throw new ApiError(404, 'not_found', 'Call or device unavailable.'); }
    private function conflict(string $message): never { throw new ApiError(409, 'conflict', $message); }

    public function rate(int $uid, bool $write): void
    {
        $this->store->atomic(function () use ($uid, $write) {
            $id = $uid.':call:'.($write ? 'write' : 'read');
            $window = intdiv(time(), 60);
            $row = $this->db()->table('xn_chat_rates')->where('id', $id)->first();
            $hits = $row && (int) $row->window === $window ? (int) $row->hits : 0;
            if ($hits >= 180) throw new ApiError(429, 'rate_limited', 'Call request limit reached; retry next minute.');
            $this->db()->table('xn_chat_rates')->updateOrInsert(['id' => $id], ['window' => $window, 'hits' => $hits + 1]);
        });
    }

    public static function finish(ConnectionInterface $db, object $row, string $state, string $reason): void
    {
        $db->table('xn_chat_calls')->where('id', $row->id)->update(['state' => $state, 'reason' => $reason, 'ended_at' => ChatStore::now()]);
        // No reason to retain sensitive network information once negotiation is over.
        $db->table('xn_chat_call_signals')->where('call_id', $row->id)->delete();
    }

    /** Under the global lock. Does not recurse through ChatStore::prune(). */
    public static function prune(ConnectionInterface $db): int
    {
        $now = time();
        foreach ($db->table('xn_chat_calls')->whereIn('state', ['ringing', 'accepted'])->get() as $row) {
            if ($row->state === 'ringing' && strtotime($row->created_at.' UTC') <= $now - 60) self::finish($db, $row, 'missed', 'ring_timeout');
            elseif ($row->state === 'accepted') {
                if (strtotime($row->accepted_at.' UTC') <= $now - 14400) self::finish($db, $row, 'ended', 'max_duration');
                elseif (strtotime($row->caller_heartbeat_at.' UTC') <= $now - 90 || strtotime($row->callee_heartbeat_at.' UTC') <= $now - 90) self::finish($db, $row, 'ended', 'heartbeat_timeout');
            }
        }
        $n = $db->table('xn_chat_call_signals')->where('expires_at', '<=', ChatStore::now())->delete();
        $expired = $db->table('xn_chat_calls')->whereNotNull('ended_at')->where('ended_at', '<=', gmdate('Y-m-d H:i:s', $now - 120));
        $db->table('xn_chat_call_signals')->whereIn('call_id', (clone $expired)->select('id'))->delete();
        return $n + $expired->delete();
    }

    private function permitted(int $uid): bool
    {
        if ($this->permission) return (bool) ($this->permission)($uid);
        $user = User::find($uid);
        return $user && $user->can('xnChat.use');
    }

    private function deviceValid(int $uid, string $device): bool
    {
        return $this->db()->table('xn_chat_devices')->where('id', $device)->where('user_id', $uid)->whereNull('revoked_at')->exists();
    }

    private function valid(object $row): bool
    {
        $conversation = $this->db()->table('xn_chat_conversations')->where('id', $row->conversation_id)->first();
        $members = $this->db()->table('xn_chat_members')->where('conversation_id', $row->conversation_id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        return $conversation && $conversation->type === 'direct' && count($members) === 2
            && in_array((int) $row->caller_id, $members, true) && in_array((int) $row->callee_id, $members, true)
            && $this->permitted((int) $row->caller_id) && $this->permitted((int) $row->callee_id)
            && $this->deviceValid((int) $row->caller_id, $row->caller_device_id)
            && ($row->callee_device_id === null || $this->deviceValid((int) $row->callee_id, $row->callee_device_id));
    }

    /** Commit expiry/invalidation even when the subsequent operation returns an error. */
    public function cleanup(): void
    {
        (new GroupCallStore($this->store, $this->permission))->cleanup();
        $this->store->atomic(function () {
            self::prune($this->db());
            foreach ($this->db()->table('xn_chat_calls')->whereIn('state', ['ringing', 'accepted'])->get() as $row) {
                if (!$this->valid($row)) self::finish($this->db(), $row, 'ended', 'unavailable');
            }
        });
    }

    private function run(callable $callback): array
    {
        $this->cleanup();
        return $this->store->atomic($callback);
    }

    public static function json(object $r): array
    {
        return ['id' => $r->id, 'conversationId' => (string) $r->conversation_id, 'callerId' => (string) $r->caller_id, 'calleeId' => (string) $r->callee_id,
            'callerDeviceId' => $r->caller_device_id, 'calleeDeviceId' => $r->callee_device_id, 'mode' => $r->mode, 'state' => $r->state, 'reason' => $r->reason,
            'createdAt' => ChatStore::iso($r->created_at), 'acceptedAt' => $r->accepted_at === null ? null : ChatStore::iso($r->accepted_at), 'endedAt' => $r->ended_at === null ? null : ChatStore::iso($r->ended_at)];
    }

    private function owned(int $uid, string $device): void
    {
        if (!$this->deviceValid($uid, $device) || !$this->permitted($uid)) $this->missing();
    }

    private function row(int $uid, string $id): object
    {
        $r = $this->db()->table('xn_chat_calls')->where('id', $id)->first();
        if (!$r || !in_array($uid, [(int) $r->caller_id, (int) $r->callee_id], true) || !$this->valid($r)) $this->missing();
        return $r;
    }

    private function bound(object $r, int $uid, string $device): bool
    {
        return ((int) $r->caller_id === $uid && $r->caller_device_id === $device) || ((int) $r->callee_id === $uid && $r->callee_device_id === $device);
    }

    public function create(int $uid, string $id, string $cid, string $device, string $mode): array
    {
        return $this->run(function () use ($uid, $id, $cid, $device, $mode) {
            $this->owned($uid, $device);
            $existing = $this->db()->table('xn_chat_calls')->where('id', $id)->first();
            if ($existing) {
                if ((int) $existing->caller_id !== $uid || $existing->caller_device_id !== $device || (string) $existing->conversation_id !== $cid || $existing->mode !== $mode) $this->conflict('Call UUID already used.');
                return ['call' => self::json($this->row($uid, $id))];
            }
            $members = $this->db()->table('xn_chat_members')->where('conversation_id', $cid)->pluck('user_id')->map(fn ($v) => (int) $v)->all();
            if (count($members) !== 2 || !in_array($uid, $members, true)) $this->missing();
            $callee = array_values(array_diff($members, [$uid]))[0];
            $now = ChatStore::now();
            $r = (object) ['id' => $id, 'conversation_id' => $cid, 'caller_id' => $uid, 'callee_id' => $callee, 'caller_device_id' => $device, 'callee_device_id' => null,
                'mode' => $mode, 'state' => 'ringing', 'reason' => null, 'created_at' => $now, 'accepted_at' => null, 'ended_at' => null, 'caller_heartbeat_at' => $now, 'callee_heartbeat_at' => null];
            if (!$this->valid($r) || !$this->db()->table('xn_chat_devices')->where('user_id', $callee)->whereNull('revoked_at')->exists()) $this->missing();
            if (GroupCallStore::busy($this->db(), $uid) || GroupCallStore::busy($this->db(), $callee)) throw new ApiError(409, 'busy', 'A participant is already in a call.');
            $this->db()->table('xn_chat_calls')->insert((array) $r);
            return ['call' => self::json($r)];
        });
    }

    public function listing(int $uid, string $device): array
    {
        return $this->run(function () use ($uid, $device) {
            $this->owned($uid, $device);
            $rows = $this->db()->table('xn_chat_calls')->where(function ($q) use ($uid) { $q->where('caller_id', $uid)->orWhere('callee_id', $uid); })->orderBy('created_at')->get();
            $out = [];
            foreach ($rows as $r) {
                if (!$this->valid($r)) continue;
                if ($this->bound($r, $uid, $device) || ((int) $r->callee_id === $uid && $r->state !== 'accepted')) $out[] = self::json($r);
            }
            return ['calls' => $out];
        });
    }

    public function action(int $uid, string $id, string $device, string $action): array
    {
        return $this->run(function () use ($uid, $id, $device, $action) {
            $this->owned($uid, $device);
            $r = $this->row($uid, $id);
            $bound = $this->bound($r, $uid, $device);
            if ($action === 'accept') {
                if ((int) $r->callee_id !== $uid) $this->missing();
                if ($r->state === 'accepted' && $r->callee_device_id === $device) return ['call' => self::json($r)];
                if ($r->state !== 'ringing') $this->conflict('Call is not ringing or was claimed by another device.');
                if ($this->db()->table('xn_chat_group_call_members')->where('user_id', $uid)->where('state', 'joined')->whereIn('call_id', $this->db()->table('xn_chat_group_calls')->where('state', 'active')->select('id'))->exists()) throw new ApiError(409, 'busy', 'Already in a group call.');
                $now = ChatStore::now();
                $this->db()->table('xn_chat_calls')->where('id', $id)->update(['state' => 'accepted', 'callee_device_id' => $device, 'accepted_at' => $now, 'caller_heartbeat_at' => $now, 'callee_heartbeat_at' => $now]);
            } elseif ($action === 'reject') {
                if ((int) $r->callee_id !== $uid) $this->missing();
                if ($r->state === 'ringing') self::finish($this->db(), $r, 'rejected', 'rejected');
                elseif ($r->state !== 'rejected') $this->conflict('Only ringing calls may be rejected.');
            } elseif ($action === 'end') {
                if (!$bound) $this->missing();
                if (in_array($r->state, ['ringing', 'accepted'], true)) self::finish($this->db(), $r, 'ended', $r->state === 'ringing' ? 'cancelled' : 'hangup');
            } elseif ($action === 'heartbeat') {
                if (!$bound) $this->missing();
                if (!in_array($r->state, ['ringing', 'accepted'], true)) $this->conflict('Call is terminal.');
                $this->db()->table('xn_chat_calls')->where('id', $id)->update([((int) $r->caller_id === $uid ? 'caller_heartbeat_at' : 'callee_heartbeat_at') => ChatStore::now()]);
            } else Validation::fail('Invalid call action.');
            return ['call' => self::json($this->row($uid, $id))];
        });
    }

    public function signals(int $uid, string $id, string $device, string $after): array
    {
        return $this->run(function () use ($uid, $id, $device, $after) {
            $this->owned($uid, $device);
            $r = $this->row($uid, $id);
            if (!$this->bound($r, $uid, $device)) $this->missing();
            if ($r->state !== 'accepted') $this->conflict('Signals require an accepted call.');
            return ['signals' => $this->db()->table('xn_chat_call_signals')->where('call_id', $id)->where('sender_device_id', '!=', $device)->where('id', '>', $after)->orderBy('id')->get()->map(fn ($s) => ['id' => (string) $s->id, 'senderDeviceId' => $s->sender_device_id, 'kind' => $s->kind, 'payload' => json_decode($s->payload, true, 32, JSON_THROW_ON_ERROR)])->all()];
        });
    }

    public function sendSignal(int $uid, string $id, string $device, string $kind, array $payload): array
    {
        $encoded = CallValidation::signal($kind, $payload);
        return $this->run(function () use ($uid, $id, $device, $kind, $payload, $encoded) {
            $this->owned($uid, $device);
            $r = $this->row($uid, $id);
            if (!$this->bound($r, $uid, $device)) $this->missing();
            if ($r->state !== 'accepted') $this->conflict('Signals require an accepted call.');
            if ($kind === 'offer' && (int) $r->caller_id !== $uid) $this->missing();
            if ($kind === 'answer' && (int) $r->callee_id !== $uid) $this->missing();
            if ($kind !== 'ice' && $r->{$kind.'_sent'}) {
                if (hash_equals((string) $r->{$kind.'_digest'}, hash('sha256', $encoded))) return ['id' => (string) $r->{$kind.'_signal_id'}];
                $this->conflict('SDP already sent with a different payload.');
            }
            if ($kind === 'answer' && !$r->offer_sent) $this->conflict('Offer missing.');
            $count = $kind === 'ice' ? count($payload['candidates']) : 1;
            $bytes = strlen($encoded);
            if ((int) $r->signal_count + $count > 512 || (int) $r->signal_bytes + $bytes > self::MAX_SIGNAL_BYTES || (int) $this->db()->table('xn_chat_call_signals')->sum('bytes') + $bytes > self::GLOBAL_SIGNAL_BYTES) throw new ApiError(429, 'signal_quota', 'Call signal quota exceeded.');
            $sid = $this->db()->table('xn_chat_call_signals')->insertGetId(['call_id' => $id, 'sender_device_id' => $device, 'kind' => $kind, 'payload' => $encoded, 'bytes' => $bytes, 'expires_at' => gmdate('Y-m-d H:i:s', time() + self::SIGNAL_TTL)]);
            $updates = ['signal_count' => (int) $r->signal_count + $count, 'signal_bytes' => (int) $r->signal_bytes + $bytes];
            if ($kind !== 'ice') {
                $updates[$kind.'_sent'] = true;
                $updates[$kind.'_digest'] = hash('sha256', $encoded);
                $updates[$kind.'_signal_id'] = $sid;
            }
            $this->db()->table('xn_chat_calls')->where('id', $id)->update($updates);
            return ['id' => (string) $sid];
        });
    }
}
