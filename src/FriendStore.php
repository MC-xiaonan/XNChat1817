<?php

namespace XN\Chat;

use Illuminate\Database\ConnectionInterface;
use XN\Chat\Api\ApiError;

/** All methods except rate() run inside ChatStore::atomic(), including reads. */
final class FriendStore
{
    public const MAX_FRIENDS = 1000;
    public const MAX_PENDING = 100;
    public const CODE_HOURS = 24;
    public const REQUEST_HOURS = 168;
    public const COOLDOWN_HOURS = 1;

    public function __construct(private ChatStore $chat) {}
    public function db(): ConnectionInterface { return $this->chat->db; }
    public function atomic(callable $callback): mixed { return $this->chat->atomic($callback); }

    public function rate(int $uid, bool $write): void
    {
        $this->atomic(function () use ($uid, $write) {
            $id = $uid.':friend-'.($write ? 'write' : 'read');
            $window = intdiv(time(), 60);
            $row = $this->db()->table('xn_chat_rates')->where('id', $id)->first();
            $hits = $row && (int) $row->window === $window ? (int) $row->hits : 0;
            if ($hits >= ($write ? 20 : 60)) throw new ApiError(429, 'rate_limited', 'Request limit reached; retry next minute.');
            $this->db()->table('xn_chat_rates')->updateOrInsert(['id' => $id], ['window' => $window, 'hits' => $hits + 1]);
        });
    }

    public static function prune(ConnectionInterface $db): int
    {
        return $db->table('xn_chat_friend_codes')->where('expires_at', '<=', ChatStore::now())->delete()
            + $db->table('xn_chat_friend_relations')->where('state', '!=', 'accepted')->where('expires_at', '<=', ChatStore::now())->delete();
    }

    private static function expires(int $hours): string { return gmdate('Y-m-d H:i:s', time() + $hours * 3600); }
    private function relations() { return $this->db()->table('xn_chat_friend_relations'); }
    private function pair(int $a, int $b) { return $this->relations()->where('low_id', min($a, $b))->where('high_id', max($a, $b)); }
    public function friendCount(int $uid): int
    {
        return $this->relations()->where('state', 'accepted')->where(fn ($q) => $q->where('low_id', $uid)->orWhere('high_id', $uid))->count();
    }
    private function capacity(int $a, int $b): void
    {
        foreach ([$a, $b] as $id) if ($this->friendCount($id) >= self::MAX_FRIENDS) throw new ApiError(422, 'friend_limit', 'Friend limit reached.');
    }
    public function code(int $uid): object
    {
        $row = $this->db()->table('xn_chat_friend_codes')->where('user_id', $uid)->first();
        if (!$row) {
            $row = (object) ['user_id' => $uid, 'token' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), 'expires_at' => self::expires(self::CODE_HOURS)];
            $this->db()->table('xn_chat_friend_codes')->insert((array) $row);
        }
        return $row;
    }
    public function resolve(string $token): object
    {
        $row = $this->db()->table('xn_chat_friend_codes')->where('token', $token)->where('expires_at', '>', ChatStore::now())->first();
        // MySQL's default collation is case insensitive; tokens are not.
        if (!$row || !hash_equals($row->token, $token)) throw new ApiError(404, 'not_found', 'Resource not found.');
        return $row;
    }
    public function friends(int $uid): array
    {
        return $this->relations()->where('state', 'accepted')->where(fn ($q) => $q->where('low_id', $uid)->orWhere('high_id', $uid))->orderBy('id')->limit(self::MAX_FRIENDS)->get()->map(fn ($r) => (int) $r->low_id === $uid ? (int) $r->high_id : (int) $r->low_id)->all();
    }
    public function requests(int $uid): array
    {
        return $this->relations()->where('state', 'pending')->where(fn ($q) => $q->where('from_id', $uid)->orWhere('to_id', $uid))->orderBy('created_at')->orderBy('id')->limit(self::MAX_PENDING * 2)->get()->all();
    }
    public function create(int $uid, int $target): array
    {
        if ($uid === $target) throw new ApiError(422, 'invalid_request', 'Cannot add yourself.');
        $old = $this->pair($uid, $target)->first();
        if ($old) {
            if ($old->state === 'accepted') return ['row' => $old, 'status' => 'friends'];
            if ($old->state === 'pending') {
                if ((int) $old->from_id !== $uid) throw new ApiError(409, 'incoming_exists', 'Accept or reject the existing incoming request.');
                return ['row' => $old, 'status' => 'pending'];
            }
            throw new ApiError(409, 'request_cooldown', 'Please wait one hour after rejection, cancellation or removal.');
        }
        $this->capacity($uid, $target);
        if ($this->relations()->where('state', 'pending')->where('from_id', $uid)->count() >= self::MAX_PENDING || $this->relations()->where('state', 'pending')->where('to_id', $target)->count() >= self::MAX_PENDING) throw new ApiError(422, 'request_limit', 'Pending request limit reached.');
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes);
        $id = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        $row = (object) ['id' => $id, 'low_id' => min($uid, $target), 'high_id' => max($uid, $target), 'from_id' => $uid, 'to_id' => $target, 'state' => 'pending', 'created_at' => ChatStore::now(), 'expires_at' => self::expires(self::REQUEST_HOURS)];
        $this->relations()->insert((array) $row);
        return ['row' => $row, 'status' => 'pending'];
    }
    public function request(int $uid, string $id): object
    {
        $row = $this->relations()->where('id', $id)->first();
        if (!$row || !in_array($uid, [(int) $row->from_id, (int) $row->to_id], true)) throw new ApiError(404, 'not_found', 'Resource not found.');
        return $row;
    }
    public function action(int $uid, object $row, string $action): array
    {
        $recipient = (int) $row->to_id === $uid;
        if (($action === 'cancel' && $recipient) || ($action !== 'cancel' && !$recipient)) throw new ApiError(403, 'forbidden', 'Only the designated sender or recipient may perform this action.');
        if ($row->state === 'accepted' && $action === 'accept') return ['ok' => true, 'status' => 'friends'];
        if ($row->state === ($action === 'reject' ? 'rejected' : 'cancelled') && $action !== 'accept') return ['ok' => true, 'status' => $row->state];
        if ($row->state !== 'pending') throw new ApiError(409, 'conflict', 'Request is no longer pending.');
        if ($action === 'accept') $this->capacity((int) $row->from_id, (int) $row->to_id);
        $state = match ($action) { 'accept' => 'accepted', 'reject' => 'rejected', 'cancel' => 'cancelled' };
        $this->relations()->where('id', $row->id)->update(['state' => $state, 'expires_at' => $state === 'accepted' ? null : self::expires(self::COOLDOWN_HOURS)]);
        return ['ok' => true, 'status' => $state === 'accepted' ? 'friends' : $state];
    }
    public function remove(int $uid, int $target): array
    {
        $this->pair($uid, $target)->where('state', 'accepted')->update(['state' => 'cancelled', 'expires_at' => self::expires(self::COOLDOWN_HOURS)]);
        return ['ok' => true];
    }
}
