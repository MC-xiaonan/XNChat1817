<?php

namespace XN\Chat\Tests;

use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\TestCase;
use XN\Chat\Api\ApiError;
use XN\Chat\CallStore;
use XN\Chat\ChatStore;

/** SQLite behavior tests; first-wins concurrency must additionally be tested on InnoDB. */
final class CallStoreTest extends TestCase
{
    private ChatStore $chat;
    private CallStore $calls;
    private const ID = 'c9a8679e-8333-4abc-9445-cf618a8e5001';
    private const A = 'c9a8679e-8333-4abc-9445-cf618a8e5002';
    private const B = 'c9a8679e-8333-4abc-9445-cf618a8e5003';
    private const C = 'c9a8679e-8333-4abc-9445-cf618a8e5004';
    private array $permissions = [1 => true, 2 => true];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('pdo_sqlite required');
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach (['000001_create_chat_tables', '000003_create_attachment_tables', '000004_create_call_tables', '000005_create_group_call_tables', '000006_create_friend_tables'] as $name) {
            $m = require dirname(__DIR__).'/migrations/2026_11_29_'.$name.'.php';
            $m['up']($db->getSchemaBuilder());
        }
        $this->chat = new ChatStore($db);
        $this->calls = new CallStore($this->chat, fn ($uid) => $this->permissions[$uid] ?? false);
        $db->table('xn_chat_conversations')->insert(['id' => 1, 'type' => 'direct', 'owner_id' => 1, 'created_at' => ChatStore::now()]);
        foreach ([1, 2] as $uid) $db->table('xn_chat_members')->insert(['conversation_id' => 1, 'user_id' => $uid]);
        foreach ([self::A => 1, self::B => 2, self::C => 2] as $id => $uid) $db->table('xn_chat_devices')->insert(['id' => $id, 'user_id' => $uid, 'label' => 'test', 'public_key' => '{}', 'created_at' => ChatStore::now()]);
    }

    private function create(): array { return $this->calls->create(1, self::ID, '1', self::A, 'video'); }
    private function accept(): void { $this->create(); $this->calls->action(2, self::ID, self::B, 'accept'); }
    private function error(callable $fn, int $status): void
    {
        try { $fn(); self::fail('Expected error'); }
        catch (ApiError $e) { self::assertSame($status, $e->status); }
    }
    private function sdp(string $kind): array { return ['type' => $kind, 'sdp' => "v=0\r\n"]; }

    public function testRingingFanoutFirstAcceptWinsAndSameDeviceIsIdempotent(): void
    {
        $first = $this->create();
        self::assertSame($first, $this->create());
        foreach ([self::B, self::C] as $d) self::assertCount(1, $this->calls->listing(2, $d)['calls']);
        $claim = $this->calls->action(2, self::ID, self::B, 'accept');
        self::assertSame(self::B, $claim['call']['calleeDeviceId']);
        self::assertSame($claim, $this->calls->action(2, self::ID, self::B, 'accept'));
        self::assertSame([], $this->calls->listing(2, self::C)['calls']);
        $this->error(fn () => $this->calls->action(2, self::ID, self::C, 'accept'), 409);
    }

    public function testBusyIsAcrossBothUsersAndDirections(): void
    {
        $this->create();
        $this->error(fn () => $this->calls->create(2, self::C, '1', self::B, 'audio'), 409);
    }

    public function testSignalRolesSequenceCursorAndRemoteFiltering(): void
    {
        $this->accept();
        $this->error(fn () => $this->calls->sendSignal(2, self::ID, self::B, 'answer', $this->sdp('answer')), 409);
        $this->error(fn () => $this->calls->sendSignal(2, self::ID, self::B, 'offer', $this->sdp('offer')), 404);
        $offer = $this->calls->sendSignal(1, self::ID, self::A, 'offer', $this->sdp('offer'));
        $answer = $this->calls->sendSignal(2, self::ID, self::B, 'answer', $this->sdp('answer'));
        self::assertSame($offer['id'], $this->calls->signals(2, self::ID, self::B, '0')['signals'][0]['id']);
        self::assertSame($answer['id'], $this->calls->signals(1, self::ID, self::A, '0')['signals'][0]['id']);
        self::assertSame([], $this->calls->signals(2, self::ID, self::B, $offer['id'])['signals']);
        $this->error(fn () => $this->calls->signals(2, self::ID, self::C, '0'), 404);
        self::assertSame($offer, $this->calls->sendSignal(1, self::ID, self::A, 'offer', $this->sdp('offer')));
        $this->error(fn () => $this->calls->sendSignal(1, self::ID, self::A, 'offer', ['type' => 'offer', 'sdp' => 'different']), 409);
    }

    public function testEndDeletesSignalsRetainsTerminalAndPrunesAfter120Seconds(): void
    {
        $this->accept();
        $this->calls->sendSignal(1, self::ID, self::A, 'offer', $this->sdp('offer'));
        self::assertSame('ended', $this->calls->action(1, self::ID, self::A, 'end')['call']['state']);
        self::assertSame(0, $this->chat->db->table('xn_chat_call_signals')->count());
        self::assertCount(1, $this->calls->listing(2, self::C)['calls']);
        $this->error(fn () => $this->calls->signals(1, self::ID, self::A, '0'), 409);
        $this->chat->db->table('xn_chat_calls')->update(['ended_at' => gmdate('Y-m-d H:i:s', time() - 121)]);
        $this->chat->cleanup();
        self::assertSame([], $this->calls->listing(1, self::A)['calls']);
    }

    public function testRingAndHeartbeatTimeoutsCannotBeRevivedByActions(): void
    {
        $this->create();
        $this->chat->db->table('xn_chat_calls')->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 61)]);
        $this->error(fn () => $this->calls->action(2, self::ID, self::B, 'accept'), 409);
        self::assertSame('missed', $this->calls->listing(1, self::A)['calls'][0]['state']);
        $this->chat->db->table('xn_chat_calls')->delete();
        $this->accept();
        $this->chat->db->table('xn_chat_calls')->update(['callee_heartbeat_at' => gmdate('Y-m-d H:i:s', time() - 91)]);
        $this->error(fn () => $this->calls->action(2, self::ID, self::B, 'heartbeat'), 409);
        self::assertSame('heartbeat_timeout', $this->calls->listing(1, self::A)['calls'][0]['reason']);
    }

    public function testHeartbeatRefreshesOnlyOwnTimestamp(): void
    {
        $this->accept();
        $old = gmdate('Y-m-d H:i:s', time() - 10);
        $this->chat->db->table('xn_chat_calls')->update(['caller_heartbeat_at' => $old, 'callee_heartbeat_at' => $old]);
        $this->calls->action(1, self::ID, self::A, 'heartbeat');
        $r = $this->chat->db->table('xn_chat_calls')->first();
        self::assertSame($old, $r->callee_heartbeat_at);
        self::assertNotSame($old, $r->caller_heartbeat_at);
        $this->error(fn () => $this->calls->action(2, self::ID, self::C, 'heartbeat'), 404);
    }

    public function testRevocationMembershipAndPermissionInvalidateSignals(): void
    {
        $this->accept();
        $this->calls->sendSignal(1, self::ID, self::A, 'offer', $this->sdp('offer'));
        $this->chat->db->table('xn_chat_devices')->where('id', self::B)->update(['revoked_at' => ChatStore::now()]);
        $this->error(fn () => $this->calls->signals(1, self::ID, self::A, '0'), 404);
        self::assertSame(0, $this->chat->db->table('xn_chat_call_signals')->count());
        self::assertSame('unavailable', $this->chat->db->table('xn_chat_calls')->first()->reason);
        $this->chat->db->table('xn_chat_devices')->where('id', self::B)->update(['revoked_at' => null]);
        $this->permissions[2] = false;
        self::assertSame([], $this->calls->listing(1, self::A)['calls']);
        $this->permissions[2] = true;
        $this->chat->db->table('xn_chat_members')->where('user_id', 2)->delete();
        self::assertSame([], $this->calls->listing(1, self::A)['calls']);
    }

    public function testSignalExpiryDoesNotPermitSecondOfferAndQuotasCountBatchCandidates(): void
    {
        $this->accept();
        $this->calls->sendSignal(1, self::ID, self::A, 'offer', $this->sdp('offer'));
        $this->chat->db->table('xn_chat_call_signals')->update(['expires_at' => '2000-01-01 00:00:00']);
        self::assertSame([], $this->calls->signals(2, self::ID, self::B, '0')['signals']);
        $this->calls->sendSignal(1, self::ID, self::A, 'offer', $this->sdp('offer'));
        self::assertSame(0, $this->chat->db->table('xn_chat_call_signals')->count());
        $this->error(fn () => $this->calls->sendSignal(1, self::ID, self::A, 'offer', ['type' => 'offer', 'sdp' => 'different']), 409);
        $this->chat->db->table('xn_chat_calls')->update(['signal_count' => 511]);
        $ice = ['candidate' => 'candidate:1', 'sdpMid' => '0', 'sdpMLineIndex' => 0];
        $this->error(fn () => $this->calls->sendSignal(1, self::ID, self::A, 'ice', ['candidates' => [$ice, $ice]]), 429);
    }

    public function testMaxDurationRejectAndCallerCancellation(): void
    {
        $this->create();
        self::assertSame('rejected', $this->calls->action(2, self::ID, self::C, 'reject')['call']['state']);
        self::assertSame('rejected', $this->calls->action(2, self::ID, self::B, 'reject')['call']['state']);
        $this->chat->db->table('xn_chat_calls')->delete();
        $this->create();
        self::assertSame('cancelled', $this->calls->action(1, self::ID, self::A, 'end')['call']['reason']);
        $this->chat->db->table('xn_chat_calls')->delete();
        $this->accept();
        $this->chat->db->table('xn_chat_calls')->update(['accepted_at' => gmdate('Y-m-d H:i:s', time() - 14401)]);
        self::assertSame('max_duration', $this->calls->listing(1, self::A)['calls'][0]['reason']);
    }

    public function testRingingSignalsGroupAndForeignDeviceDenied(): void
    {
        $this->create();
        $this->error(fn () => $this->calls->signals(1, self::ID, self::A, '0'), 409);
        $this->error(fn () => $this->calls->action(1, self::ID, self::B, 'end'), 404);
        $this->chat->db->table('xn_chat_calls')->delete();
        $this->chat->db->table('xn_chat_conversations')->update(['type' => 'group']);
        $this->error(fn () => $this->create(), 404);
    }

    public function testIndependentCallRateBucket(): void
    {
        $this->chat->db->table('xn_chat_rates')->insert(['id' => '1:write', 'window' => intdiv(time(), 60), 'hits' => 60]);
        $this->calls->rate(1, true);
        $this->chat->db->table('xn_chat_rates')->insert(['id' => '1:call:read', 'window' => intdiv(time(), 60), 'hits' => 180]);
        $this->error(fn () => $this->calls->rate(1, false), 429);
    }
}
