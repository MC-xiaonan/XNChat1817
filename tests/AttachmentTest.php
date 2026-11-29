<?php

namespace XN\Chat\Tests;

use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use XN\Chat\Api\ApiError;
use XN\Chat\Api\ChatHandler;
use XN\Chat\ChatStore;

/** Behavior tests only: production InnoDB concurrent locking still needs integration testing. */
final class AttachmentTest extends TestCase
{
    private ChatStore $store;
    private ChatHandler $handler;
    private const ASSET = 'c9a8679e-8333-4abc-9445-cf618a8e5001';
    private const SENDER = 'c9a8679e-8333-4abc-9445-cf618a8e5002';
    private const TARGET = 'c9a8679e-8333-4abc-9445-cf618a8e5003';
    private const NEW_DEVICE = 'c9a8679e-8333-4abc-9445-cf618a8e5004';

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('pdo_sqlite required');
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach (['000001_create_chat_tables', '000003_create_attachment_tables', '000004_create_call_tables', '000005_create_group_call_tables', '000006_create_friend_tables'] as $name) {
            $migration = require dirname(__DIR__).'/migrations/2026_11_29_'.$name.'.php';
            $migration['up']($db->getSchemaBuilder());
        }
        $this->store = new ChatStore($db);
        $this->handler = new ChatHandler($this->store, new NullLogger());
        $db->table('xn_chat_conversations')->insert(['id' => 1, 'type' => 'group', 'title' => '', 'owner_id' => 1, 'created_at' => ChatStore::now()]);
        foreach ([1, 2] as $uid) $db->table('xn_chat_members')->insert(['conversation_id' => 1, 'user_id' => $uid]);
        foreach ([self::SENDER => 1, self::TARGET => 2, self::NEW_DEVICE => 2] as $id => $uid) $db->table('xn_chat_devices')->insert(['id' => $id, 'user_id' => $uid, 'label' => 'test', 'public_key' => '{}', 'created_at' => ChatStore::now()]);
    }

    private function call(string $method, mixed ...$args): array
    {
        return (new \ReflectionMethod(ChatHandler::class, $method))->invoke($this->handler, ...$args);
    }

    private function upload(array $changes = []): array
    {
        return $this->call('uploadAttachment', 1, array_replace(['id' => self::ASSET, 'conversationId' => '1', 'senderDeviceId' => self::SENDER, 'variant' => 'preview', 'iv' => base64_encode(str_repeat('i', 12)), 'ciphertext' => base64_encode(str_repeat('c', 16))], $changes));
    }

    private function bind(): void
    {
        $this->store->atomic(function () {
            $this->store->db->table('xn_chat_attachments')->where('id', self::ASSET)->update(['message_id' => self::ASSET, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 72 * 3600)]);
            $this->store->db->table('xn_chat_attachment_grants')->insert(['attachment_id' => self::ASSET, 'device_id' => self::TARGET, 'recipient_id' => 2, 'conversation_id' => 1]);
        });
    }

    public function testUploadIsOneBlobIdempotentAndPendingTtlNotExtended(): void
    {
        $first = $this->upload();
        self::assertSame($first, $this->upload());
        self::assertLessThanOrEqual(time() + 3600, strtotime($first['attachment']['expiresAt']));
        self::assertSame(1, $this->store->db->table('xn_chat_attachments')->count());
        self::assertSame(0, $this->store->db->table('xn_chat_attachment_grants')->count());
        $download = $this->call('getAttachment', 1, self::ASSET, self::SENDER);
        self::assertSame($first['attachment'], array_diff_key($download['attachment'], array_flip(['iv', 'ciphertext'])));
        self::assertArrayNotHasKey('ciphertext', $first['attachment']);
        self::assertSame(base64_encode(str_repeat('c', 16)), $download['attachment']['ciphertext']);
        $this->expectException(ApiError::class);
        $this->call('getAttachment', 2, self::ASSET, self::TARGET);
    }

    public function testGrantRequiredEvenForNewDeviceOfExistingMember(): void
    {
        $this->upload();
        $this->bind();
        self::assertSame(self::ASSET, $this->call('getAttachment', 2, self::ASSET, self::TARGET)['attachment']['id']);
        $this->expectException(ApiError::class);
        $this->call('getAttachment', 2, self::ASSET, self::NEW_DEVICE);
    }

    public function testTextAckDoesNotDeleteAssetAndAssetAckIsDeviceScoped(): void
    {
        $this->upload();
        $this->bind();
        $this->call('ack', 2, ['deviceId' => self::TARGET, 'deliveryIds' => []]);
        self::assertSame(1, $this->store->db->table('xn_chat_attachments')->count());
        self::assertSame(0, $this->call('ackAttachment', 2, self::ASSET, ['deviceId' => self::NEW_DEVICE])['deleted']);
        self::assertSame(1, $this->store->db->table('xn_chat_attachments')->count());
        self::assertSame(1, $this->call('ackAttachment', 2, self::ASSET, ['deviceId' => self::TARGET])['deleted']);
        self::assertSame(0, $this->store->db->table('xn_chat_attachments')->count());
        self::assertSame(0, $this->call('ackAttachment', 2, self::ASSET, ['deviceId' => self::TARGET])['deleted']);
    }

    public function testGroupAssetRetainedUntilAllDevicesAck(): void
    {
        $this->upload();
        $this->bind();
        $this->store->db->table('xn_chat_attachment_grants')->insert(['attachment_id' => self::ASSET, 'device_id' => self::NEW_DEVICE, 'recipient_id' => 2, 'conversation_id' => 1]);
        self::assertSame(1, $this->call('ackAttachment', 2, self::ASSET, ['deviceId' => self::TARGET])['deleted']);
        self::assertSame(1, $this->store->db->table('xn_chat_attachments')->count());
        self::assertSame(self::ASSET, $this->call('getAttachment', 2, self::ASSET, self::NEW_DEVICE)['attachment']['id']);
        self::assertSame(1, $this->call('ackAttachment', 2, self::ASSET, ['deviceId' => self::NEW_DEVICE])['deleted']);
        self::assertSame(0, $this->store->db->table('xn_chat_attachments')->count());
    }

    public function testGrantDoesNotBypassCurrentMembership(): void
    {
        $this->upload();
        $this->bind();
        $this->store->db->table('xn_chat_members')->where('user_id', 2)->delete();
        $this->expectException(ApiError::class);
        $this->call('getAttachment', 2, self::ASSET, self::TARGET);
    }

    public function testLastRevokedGrantCollectsBoundButNotPending(): void
    {
        $this->upload();
        $this->bind();
        $pending = 'c9a8679e-8333-4abc-9445-cf618a8e5005';
        $this->upload(['id' => $pending]);
        $this->call('revokeDevice', 2, self::TARGET);
        self::assertSame([$pending], $this->store->db->table('xn_chat_attachments')->pluck('id')->all());
        self::assertSame(0, $this->store->db->table('xn_chat_attachment_grants')->count());
    }

    public function testCleanupDeletesExpiredBlobAndGrantsAtomically(): void
    {
        $this->upload();
        $this->bind();
        $this->store->db->table('xn_chat_attachments')->update(['expires_at' => '2000-01-01 00:00:00']);
        self::assertSame(1, $this->store->cleanup());
        self::assertSame(0, $this->store->db->table('xn_chat_attachments')->count());
        self::assertSame(0, $this->store->db->table('xn_chat_attachment_grants')->count());
    }

    public function testUploadRejectsForeignSenderDevice(): void
    {
        $this->expectException(ApiError::class);
        $this->upload(['senderDeviceId' => self::TARGET]);
    }

    public function testUploadRejectsPlainMetadata(): void
    {
        $this->expectException(ApiError::class);
        $this->upload(['mime' => 'image/jpeg']);
    }

    public function testPreviewCiphertextBoundaryIncludesTag(): void
    {
        $this->upload(['ciphertext' => base64_encode(str_repeat('c', ChatStore::MAX_PREVIEW_BYTES + 16))]);
        $this->expectException(ApiError::class);
        $this->upload(['ciphertext' => base64_encode(str_repeat('c', ChatStore::MAX_PREVIEW_BYTES + 17))]);
    }

    public function testAttachmentQuotaCountsDecodedBlobNotGrants(): void
    {
        $this->upload();
        $this->store->db->table('xn_chat_attachments')->update(['bytes' => ChatStore::ATTACHMENT_SENDER_BYTES]);
        $this->expectException(ApiError::class);
        $this->upload(['id' => 'c9a8679e-8333-4abc-9445-cf618a8e5005']);
    }

    public function testOriginalCiphertextBoundaryIncludesTag(): void
    {
        $this->upload(['variant' => 'original', 'ciphertext' => base64_encode(str_repeat('c', ChatStore::MAX_ORIGINAL_BYTES + 16))]);
        $this->expectException(ApiError::class);
        $this->upload(['variant' => 'original', 'ciphertext' => base64_encode(str_repeat('c', ChatStore::MAX_ORIGINAL_BYTES + 17))]);
    }

    public function testForeignAttachmentCannotBind(): void
    {
        $this->upload();
        $this->expectException(ApiError::class);
        (new \ReflectionMethod(ChatHandler::class, 'messageAttachments'))->invoke($this->handler, 2, self::ASSET, '1', self::TARGET, [self::ASSET], false);
    }

    public function testOriginalCannotBindWithFalseFlag(): void
    {
        $this->upload(['variant' => 'original']);
        $this->expectException(ApiError::class);
        (new \ReflectionMethod(ChatHandler::class, 'messageAttachments'))->invoke($this->handler, 1, self::ASSET, '1', self::SENDER, [self::ASSET], false);
    }

    public function testExpiredOriginalCannotBindAndReturns404(): void
    {
        $this->upload(['variant' => 'original']);
        $this->store->db->table('xn_chat_attachments')->update(['expires_at' => '2000-01-01 00:00:00']);
        try {
            (new \ReflectionMethod(ChatHandler::class, 'messageAttachments'))->invoke($this->handler, 1, self::ASSET, '1', self::SENDER, [self::ASSET], true);
            self::fail('Expected expired attachment rejection');
        } catch (ApiError $e) {
            self::assertSame(404, $e->status);
        }
    }

    public function testSenderAssetAckHarmlessWhileRecipientGrantRemains(): void
    {
        $this->upload();
        $this->bind();
        self::assertSame(0, $this->call('ackAttachment', 1, self::ASSET, ['deviceId' => self::SENDER])['deleted']);
        self::assertSame(1, $this->store->db->table('xn_chat_attachments')->count());
        self::assertSame(1, $this->store->db->table('xn_chat_attachment_grants')->count());
    }

    public function testLegacyTextRetryDigestRemainsAccepted(): void
    {
        $digest = hash('sha256', json_encode(['1', self::SENDER, []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->store->db->table('xn_chat_messages')->insert(['id' => self::ASSET, 'sender_id' => 1, 'conversation_id' => 1, 'digest' => $digest, 'created_at' => ChatStore::now(), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
        self::assertTrue($this->call('send', 1, ['id' => self::ASSET, 'conversationId' => '1', 'senderDeviceId' => self::SENDER, 'envelopes' => []])['accepted']);
    }

    public function testRetryIncludesAttachmentIdsAndFlagInDigestEvenAfterAssetsGone(): void
    {
        $ids = [self::ASSET, self::TARGET];
        $digest = hash('sha256', json_encode(['1', self::SENDER, [], $ids, true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->store->db->table('xn_chat_messages')->insert(['id' => self::ASSET, 'sender_id' => 1, 'conversation_id' => 1, 'digest' => $digest, 'created_at' => ChatStore::now(), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
        $body = ['id' => self::ASSET, 'conversationId' => '1', 'senderDeviceId' => self::SENDER, 'envelopes' => [], 'attachmentIds' => array_reverse($ids), 'sendOriginal' => true];
        self::assertTrue($this->call('send', 1, $body)['accepted']);
        $body['attachmentIds'] = [self::ASSET];
        $body['sendOriginal'] = false;
        $this->expectException(ApiError::class);
        $this->call('send', 1, $body);
    }

    public function testExplicitNullOriginalFlagRejected(): void
    {
        $this->expectException(ApiError::class);
        $this->call('send', 1, ['sendOriginal' => null]);
    }

    public function testRevokedDeviceRecordsAreBoundedWithoutRecyclingTheirIds(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ec = openssl_pkey_get_details($key)['ec'];
        $encode = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $public = ['kty' => 'EC', 'crv' => 'P-256', 'x' => $encode($ec['x']), 'y' => $encode($ec['y'])];
        $new = 'c9a8679e-8333-4abc-9445-cf618a8e5999';
        $body = ['id' => $new, 'label' => 'test', 'publicKey' => $public];
        // One active sender already exists; fill the remaining record allowance with tombstones.
        for ($i = 0; $i < ChatStore::MAX_DEVICE_RECORDS - 2; $i++) {
            $this->store->db->table('xn_chat_devices')->insert(['id' => sprintf('c9a8679e-8333-4abc-9445-cf618a8f%04d', $i), 'user_id' => 1, 'label' => 'old', 'public_key' => '{}', 'created_at' => ChatStore::now(), 'revoked_at' => ChatStore::now()]);
        }
        self::assertSame($new, $this->call('registerDevice', 1, $body)['id']);
        self::assertSame(ChatStore::MAX_DEVICE_RECORDS, $this->store->db->table('xn_chat_devices')->where('user_id', 1)->count());
        // At capacity, an existing active registration remains idempotent.
        self::assertSame($new, $this->call('registerDevice', 1, $body)['id']);
        $this->call('revokeDevice', 1, $new);
        try {
            $this->call('registerDevice', 1, $body);
            self::fail('Revoked UUID must not be recycled.');
        } catch (ApiError $e) { self::assertSame(409, $e->status); }
        $body['id'] = 'c9a8679e-8333-4abc-9445-cf618a8e5998';
        try {
            $this->call('registerDevice', 1, $body);
            self::fail('Device tombstone limit must apply to fresh UUIDs.');
        } catch (ApiError $e) { self::assertSame('device_record_limit', $e->errorCode); }
    }

    public function testOriginalRequiresTwoReferencesAndTrueBoolean(): void
    {
        $this->expectException(ApiError::class);
        $this->call('send', 1, ['sendOriginal' => true, 'attachmentIds' => [self::ASSET]]);
    }
}
