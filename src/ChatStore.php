<?php

namespace XN\Chat;

use Illuminate\Database\ConnectionInterface;
use XN\Chat\Api\ApiError;

final class ChatStore
{
    public const TTL_HOURS = 168;
    public const RETRY_HOURS = 24;
    public const MAX_MESSAGE_BYTES = 65536;
    public const MAX_GROUP_MEMBERS = 100;
    public const MAX_DEVICES = 10;
    // Revoked UUIDs remain reserved: bound their permanent metadata without recycling keys.
    public const MAX_DEVICE_RECORDS = 100;
    public const MAX_CONVERSATIONS = 100;
    public const SENDER_BYTES = 33554432;
    public const GLOBAL_BYTES = 536870912;
    public const MAX_PREVIEW_BYTES = 1048576;
    public const MAX_ORIGINAL_BYTES = 10485760;
    public const ATTACHMENT_TTL_HOURS = 72;
    public const ATTACHMENT_ORPHAN_HOURS = 1;
    public const ATTACHMENT_SENDER_BYTES = 33554432;
    public const ATTACHMENT_GLOBAL_BYTES = 536870912;

    public function __construct(public readonly ConnectionInterface $db) {}

    public static function now(): string { return gmdate('Y-m-d H:i:s'); }
    public static function iso(string $date): string { return str_replace(' ', 'T', $date).'Z'; }

    // All queue, membership, device and quota mutations share this FIRST lock.
    // This intentionally trades throughput for a simple auditable cross-worker invariant.
    public function atomic(callable $callback): mixed
    {
        return $this->db->transaction(function () use ($callback) {
            $lock = $this->db->table('xn_chat_locks')->where('id', 'global')->lockForUpdate()->first();
            if (!$lock) throw new \RuntimeException('XN Chat migration/lock row missing.');
            return $callback();
        }, 5);
    }

    public function rate(int $userId, bool $write): void
    {
        $this->atomic(function () use ($userId, $write) {
            $window = intdiv(time(), 60);
            $id = $userId.':'.($write ? 'write' : 'read');
            $row = $this->db->table('xn_chat_rates')->where('id', $id)->first();
            $hits = $row && (int) $row->window === $window ? (int) $row->hits : 0;
            if ($hits >= ($write ? 60 : 180)) throw new ApiError(429, 'rate_limited', 'Request limit reached; retry next minute.');
            $this->db->table('xn_chat_rates')->updateOrInsert(['id' => $id], ['window' => $window, 'hits' => $hits + 1]);
        });
    }

    /** Must be called only inside atomic(): ack does not shorten the retry window. */
    public function prune(): int
    {
        $expired = $this->db->table('xn_chat_attachments')->where('expires_at', '<=', self::now());
        $this->db->table('xn_chat_attachment_grants')->whereIn('attachment_id', (clone $expired)->select('id'))->delete();
        $assets = $expired->delete();
        $n = $this->db->table('xn_chat_deliveries')->where('expires_at', '<=', self::now())->delete();
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::RETRY_HOURS * 3600);
        $this->db->table('xn_chat_messages')->where('expires_at', '<=', $cutoff)->delete();
        $this->db->table('xn_chat_rates')->where('window', '<', intdiv(time(), 60) - 1440)->delete();
        return $n + $assets + CallStore::prune($this->db) + GroupCallStore::prune($this->db) + FriendStore::prune($this->db);
    }

    /** Inside atomic(): never collect pending uploads merely because they have no grants. */
    public function collectAttachments(): int
    {
        return $this->db->table('xn_chat_attachments')->whereNotNull('message_id')
            ->whereNotIn('id', $this->db->table('xn_chat_attachment_grants')->select('attachment_id'))->delete();
    }

    public function cleanup(): int
    {
        return $this->atomic(fn () => $this->prune());
    }
}
