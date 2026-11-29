<?php

namespace XN\Chat\Tests;

use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\TestCase;
use XN\Chat\Api\ApiError;
use XN\Chat\ChatStore;

/** SQLite tests check behavior, NOT production row-lock/concurrency semantics. */
final class ChatStoreTest extends TestCase
{
    private ChatStore $store;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('pdo_sqlite required');
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $migration = require dirname(__DIR__).'/migrations/2026_11_29_000001_create_chat_tables.php';
        $migration['up']($db->getSchemaBuilder());
        $attachments = require dirname(__DIR__).'/migrations/2026_11_29_000003_create_attachment_tables.php';
        $attachments['up']($db->getSchemaBuilder());
        $calls = require dirname(__DIR__).'/migrations/2026_11_29_000004_create_call_tables.php';
        $calls['up']($db->getSchemaBuilder());
        $groups = require dirname(__DIR__).'/migrations/2026_11_29_000005_create_group_call_tables.php';
        $groups['up']($db->getSchemaBuilder());
        $friends = require dirname(__DIR__).'/migrations/2026_11_29_000006_create_friend_tables.php';
        $friends['up']($db->getSchemaBuilder());
        $this->store = new ChatStore($db);
    }

    public function testAtomicRollsBackAllChanges(): void
    {
        try {
            $this->store->atomic(function () {
                $this->store->db->table('xn_chat_rates')->insert(['id' => 'rollback', 'window' => 1, 'hits' => 1]);
                throw new \RuntimeException('rollback');
            });
            self::fail('Expected rollback');
        } catch (\RuntimeException $e) {
            self::assertSame('rollback', $e->getMessage());
        }
        self::assertSame(0, $this->store->db->table('xn_chat_rates')->count());
    }

    public function testWriteRateIsIndependentPerUser(): void
    {
        // Set the current window counter directly to avoid a minute-boundary flaky loop.
        $this->store->db->table('xn_chat_rates')->insert(['id' => '1:write', 'window' => intdiv(time(), 60), 'hits' => 60]);
        $this->store->rate(2, true);
        $this->expectException(ApiError::class);
        $this->store->rate(1, true);
    }

    public function testCleanupPrunesOldTombstonesButRetainsGraceAndLiveCiphertext(): void
    {
        $this->store->db->table('xn_chat_messages')->insert(['id' => 'c9a8679e-8333-4abc-9445-cf618a8e50b2', 'sender_id' => 1, 'conversation_id' => 1, 'digest' => str_repeat('a', 64), 'created_at' => '2000-01-01 00:00:00', 'expires_at' => '2000-01-08 00:00:00']);
        $this->store->db->table('xn_chat_messages')->insert(['id' => 'c9a8679e-8333-4abc-9445-cf618a8e50b6', 'sender_id' => 1, 'conversation_id' => 1, 'digest' => str_repeat('b', 64), 'created_at' => gmdate('Y-m-d H:i:s', time() - 7 * 86400 - 3600), 'expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)]);
        $base = ['message_id' => 'c9a8679e-8333-4abc-9445-cf618a8e50b2', 'conversation_id' => 1, 'sender_id' => 1, 'sender_device_id' => 'c9a8679e-8333-4abc-9445-cf618a8e50b3', 'sender_public_key' => '{}', 'recipient_id' => 2, 'iv' => base64_encode(str_repeat('a', 12)), 'ciphertext' => base64_encode(str_repeat('a', 16)), 'bytes' => 28, 'created_at' => '2000-01-01 00:00:00'];
        $this->store->db->table('xn_chat_deliveries')->insert($base + ['device_id' => 'c9a8679e-8333-4abc-9445-cf618a8e50b4', 'expires_at' => '2000-01-08 00:00:00']);
        $this->store->db->table('xn_chat_deliveries')->insert($base + ['device_id' => 'c9a8679e-8333-4abc-9445-cf618a8e50b5', 'expires_at' => '2099-01-08 00:00:00']);
        self::assertSame(1, $this->store->cleanup());
        self::assertSame(1, $this->store->db->table('xn_chat_deliveries')->count());
        self::assertSame(1, $this->store->db->table('xn_chat_messages')->count());
        self::assertFalse($this->store->db->table('xn_chat_messages')->where('id', 'c9a8679e-8333-4abc-9445-cf618a8e50b2')->exists());
        self::assertTrue($this->store->db->table('xn_chat_messages')->where('id', 'c9a8679e-8333-4abc-9445-cf618a8e50b6')->exists());
    }
}
