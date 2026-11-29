<?php

namespace XN\Chat\Tests;

use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\TestCase;
use XN\Chat\Api\ApiError;
use XN\Chat\CallStore;
use XN\Chat\ChatStore;
use XN\Chat\GroupCallStore;

/** Behavior tests only: verify cross-worker races separately on production InnoDB. */
final class GroupCallStoreTest extends TestCase
{
    private ChatStore $chat;
    private GroupCallStore $groups;
    private CallStore $direct;
    private array $permissions = [1 => true, 2 => true, 3 => true, 4 => true, 5 => true, 6 => true, 7 => true];
    private const ID = 'c9a8679e-8333-4abc-9445-cf618a8e5100';
    private function device(int $uid): string { return sprintf('c9a8679e-8333-4abc-9445-cf618a8e%04d', $uid); }
    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('pdo_sqlite required');
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach (['000001_create_chat_tables', '000003_create_attachment_tables', '000004_create_call_tables', '000005_create_group_call_tables', '000006_create_friend_tables'] as $name) {
            $m = require dirname(__DIR__).'/migrations/2026_11_29_'.$name.'.php';
            $m['up']($db->getSchemaBuilder());
        }
        $this->chat = new ChatStore($db);
        $this->groups = new GroupCallStore($this->chat, fn ($u) => $this->permissions[$u] ?? false);
        $this->direct = new CallStore($this->chat, fn ($u) => $this->permissions[$u] ?? false);
        foreach ([1 => 'group', 2 => 'direct'] as $id => $type) $db->table('xn_chat_conversations')->insert(['id' => $id, 'type' => $type, 'owner_id' => 1, 'created_at' => ChatStore::now()]);
        foreach (range(1, 7) as $uid) {
            $db->table('xn_chat_members')->insert(['conversation_id' => 1, 'user_id' => $uid]);
            $db->table('xn_chat_devices')->insert(['id' => $this->device($uid), 'user_id' => $uid, 'label' => 'test', 'public_key' => '{}', 'created_at' => ChatStore::now()]);
        }
        foreach ([1, 2] as $uid) $db->table('xn_chat_members')->insert(['conversation_id' => 2, 'user_id' => $uid]);
        $db->table('xn_chat_devices')->insert(['id' => $this->device(20), 'user_id' => 2, 'label' => 'second', 'public_key' => '{}', 'created_at' => ChatStore::now()]);
    }
    private function create(array $invitees = ['2', '3']): array { return $this->groups->create(1, self::ID, '1', $this->device(1), 'video', $invitees); }
    private function accept(int $uid): array { return $this->groups->action($uid, self::ID, $this->device($uid), 'accept'); }
    private function error(callable $fn, int $status): void
    {
        try { $fn(); self::fail('Expected API error'); } catch (ApiError $e) { self::assertSame($status, $e->status); }
    }
    private function sdp(string $kind): array { return ['type' => $kind, 'sdp' => "v=0\r\n"]; }
    public function testExplicitRosterAndFirstDeviceClaim(): void
    {
        $r = $this->create();
        self::assertCount(3, $r['call']['participants']);
        self::assertSame($r, $this->create());
        self::assertSame([], $this->groups->listing(4, $this->device(4))['calls']);
        self::assertCount(1, $this->groups->listing(2, $this->device(20))['calls']);
        $a = $this->accept(2);
        self::assertSame($a, $this->accept(2));
        self::assertSame([], $this->groups->listing(2, $this->device(20))['calls']);
        $this->error(fn () => $this->groups->action(2, self::ID, $this->device(20), 'accept'), 409);
        $this->error(fn () => $this->groups->signals(2, self::ID, $this->device(20), '0'), 404);
    }
    public function testCreatorMayLeaveAndCannotRejoin(): void
    {
        $this->create(); $this->accept(2); $this->accept(3);
        self::assertSame('active', $this->groups->action(1, self::ID, $this->device(1), 'leave')['call']['state']);
        $this->error(fn () => $this->accept(1), 409);
        self::assertSame('ended', $this->groups->action(2, self::ID, $this->device(2), 'leave')['call']['state']);
        self::assertCount(1, $this->groups->listing(3, $this->device(3))['calls']);
        $this->chat->db->table('xn_chat_group_calls')->update(['ended_at' => gmdate('Y-m-d H:i:s', time() - 121)]);
        $this->chat->cleanup();
        self::assertSame([], $this->groups->listing(3, $this->device(3))['calls']);
    }
    public function testNumericPairRolesTargetingAndIdempotence(): void
    {
        $this->create(); $this->accept(2); $this->accept(3);
        $this->error(fn () => $this->groups->sendSignal(2, self::ID, $this->device(2), 1, 'offer', $this->sdp('offer')), 404);
        $this->error(fn () => $this->groups->sendSignal(2, self::ID, $this->device(2), 1, 'answer', $this->sdp('answer')), 409);
        $offer = $this->groups->sendSignal(1, self::ID, $this->device(1), 2, 'offer', $this->sdp('offer'));
        self::assertSame($offer, $this->groups->sendSignal(1, self::ID, $this->device(1), 2, 'offer', $this->sdp('offer')));
        $this->error(fn () => $this->groups->sendSignal(1, self::ID, $this->device(1), 2, 'offer', ['type' => 'offer', 'sdp' => 'different']), 409);
        $this->groups->sendSignal(2, self::ID, $this->device(2), 1, 'answer', $this->sdp('answer'));
        $signals = $this->groups->signals(2, self::ID, $this->device(2), '0')['signals'];
        self::assertSame('1', $signals[0]['fromUserId']); self::assertSame('2', $signals[0]['toUserId']);
        self::assertSame([], $this->groups->signals(3, self::ID, $this->device(3), '0')['signals']);
        self::assertSame([], $this->groups->signals(2, self::ID, $this->device(2), $offer['id'])['signals']);
        $this->groups->action(2, self::ID, $this->device(2), 'leave');
        self::assertSame(0, $this->chat->db->table('xn_chat_group_call_signals')->count());
    }
    public function testBusyBothDirectionsAndInvitesDoNotReserve(): void
    {
        $this->create(['3']);
        $this->error(fn () => $this->direct->create(2, $this->device(99), '2', $this->device(2), 'audio'), 409);
        $this->groups->action(1, self::ID, $this->device(1), 'leave');
        $this->direct->create(1, $this->device(99), '2', $this->device(1), 'audio');
        $this->error(fn () => $this->groups->create(2, $this->device(98), '1', $this->device(2), 'audio', ['3']), 409);
        $this->groups->create(3, $this->device(97), '1', $this->device(3), 'audio', ['2']);
        $this->error(fn () => $this->groups->action(2, $this->device(97), $this->device(2), 'accept'), 409);
    }
    public function testExpiryAndMembershipAndRevocationPurgeSignals(): void
    {
        $this->create(); $this->accept(2); $this->accept(3);
        $this->groups->sendSignal(1, self::ID, $this->device(1), 2, 'offer', $this->sdp('offer'));
        $this->chat->db->table('xn_chat_members')->where('conversation_id', 1)->where('user_id', 2)->delete();
        $this->chat->cleanup();
        self::assertSame(0, $this->chat->db->table('xn_chat_group_call_signals')->count());
        self::assertSame([], $this->groups->listing(2, $this->device(2))['calls']);
        $this->chat->db->table('xn_chat_devices')->where('id', $this->device(3))->update(['revoked_at' => ChatStore::now()]);
        $this->chat->cleanup();
        self::assertSame('ended', $this->groups->listing(1, $this->device(1))['calls'][0]['state']);
    }
    public function testInvitationTimeoutAndMaxDurationAndPermissionLoss(): void
    {
        $this->create();
        $this->chat->db->table('xn_chat_group_calls')->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 61)]);
        $this->error(fn () => $this->accept(2), 409);
        self::assertSame('ended', $this->groups->listing(1, $this->device(1))['calls'][0]['state']);
        $this->groups->create(1, $this->device(91), '1', $this->device(1), 'audio', ['2', '3']);
        $this->groups->action(2, $this->device(91), $this->device(2), 'accept');
        $this->permissions[2] = false;
        $current = array_values(array_filter($this->groups->listing(3, $this->device(3))['calls'], fn ($c) => $c['id'] === $this->device(91)))[0];
        self::assertSame('left', $current['participants'][1]['state']);
        $this->chat->db->table('xn_chat_group_calls')->where('id', $this->device(91))->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 14401)]);
        $ended = array_values(array_filter($this->groups->listing(1, $this->device(1))['calls'], fn ($c) => $c['id'] === $this->device(91)))[0];
        self::assertSame('max_duration', $ended['reason']);
    }
    public function testValidationAndCumulativePairQuota(): void
    {
        foreach ([[], ['2', '2'], ['1'], [2], ['2', '3', '4', '5']] as $bad) $this->error(fn () => $this->create($bad), 422);
        $this->create(); $this->accept(2);
        $this->groups->sendSignal(1, self::ID, $this->device(1), 2, 'offer', $this->sdp('offer'));
        $this->chat->db->table('xn_chat_group_call_pairs')->update(['signal_count' => 512]);
        $this->chat->db->table('xn_chat_group_call_signals')->delete();
        $this->error(fn () => $this->groups->sendSignal(2, self::ID, $this->device(2), 1, 'answer', $this->sdp('answer')), 429);
    }
    public function testHeartbeatOnlyRefreshesActorAndExpiresPeer(): void
    {
        $this->create(); $this->accept(2); $this->accept(3);
        $old = gmdate('Y-m-d H:i:s', time() - 30);
        $this->chat->db->table('xn_chat_group_call_members')->where('call_id', self::ID)->update(['heartbeat_at' => $old]);
        $this->groups->action(1, self::ID, $this->device(1), 'heartbeat');
        self::assertSame($old, $this->chat->db->table('xn_chat_group_call_members')->where('call_id', self::ID)->where('user_id', 2)->value('heartbeat_at'));
        $this->chat->db->table('xn_chat_group_call_members')->where('call_id', self::ID)->where('user_id', 2)->update(['heartbeat_at' => gmdate('Y-m-d H:i:s', time() - 91)]);
        $this->error(fn () => $this->accept(2), 409);
        self::assertSame('active', $this->groups->listing(1, $this->device(1))['calls'][0]['state']);
    }
    public function testPendingInvitationCapAndExpiry(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $id = $this->device(100 + $i);
            $this->groups->create(1, $id, '1', $this->device(1), 'audio', ['2', '3', '4']);
            $this->groups->action(3, $id, $this->device(3), 'accept');
            $this->groups->action(1, $id, $this->device(1), 'leave');
            // Keep one joined peer and pending invitees, freeing the next creator/acceptor.
            $this->chat->db->table('xn_chat_group_call_members')->where('call_id', $id)->where('user_id', 3)->update(['user_id' => 100 + $i]);
            $this->chat->db->table('xn_chat_members')->insert(['conversation_id' => 1, 'user_id' => 100 + $i]);
            $this->chat->db->table('xn_chat_devices')->insert(['id' => $this->device(200 + $i), 'user_id' => 100 + $i, 'label' => 'test', 'public_key' => '{}', 'created_at' => ChatStore::now()]);
            $this->chat->db->table('xn_chat_group_call_members')->where('call_id', $id)->where('user_id', 100 + $i)->update(['device_id' => $this->device(200 + $i)]);
            $this->permissions[100 + $i] = true;
        }
        $this->error(fn () => $this->groups->create(1, $this->device(999), '1', $this->device(1), 'audio', ['2']), 429);
        $this->chat->db->table('xn_chat_group_calls')->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 61)]);
        $this->groups->create(1, $this->device(999), '1', $this->device(1), 'audio', ['2']);
    }
    public function testSeparateReadAndWriteRates(): void
    {
        for ($i = 0; $i < 180; $i++) $this->groups->rate(1, true);
        $this->error(fn () => $this->groups->rate(1, true), 429);
        $this->groups->rate(1, false);
        $this->direct->rate(1, true);
    }
}
