<?php

namespace XN\Chat\Tests;

use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\TestCase;
use XN\Chat\Api\ApiError;
use XN\Chat\ChatStore;
use XN\Chat\FriendStore;

/** SQLite behavior coverage; verify real concurrent workers separately on InnoDB. */
final class FriendStoreTest extends TestCase
{
    private FriendStore $friends;
    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('pdo_sqlite required');
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach (['000001_create_chat_tables', '000003_create_attachment_tables', '000004_create_call_tables', '000005_create_group_call_tables', '000006_create_friend_tables'] as $name) {
            $migration = require dirname(__DIR__).'/migrations/2026_11_29_'.$name.'.php';
            $migration['up']($db->getSchemaBuilder());
        }
        $this->friends = new FriendStore(new ChatStore($db));
    }
    private function atomic(callable $fn): mixed
    {
        return $this->friends->atomic(function () use ($fn) {
            FriendStore::prune($this->friends->db());
            return $fn();
        });
    }
    private function error(callable $fn, int $status, string $code): void
    {
        try { $this->atomic($fn); self::fail('Expected API error'); }
        catch (ApiError $e) { self::assertSame($status, $e->status); self::assertSame($code, $e->errorCode); }
    }
    public function testExplicitAcceptAndIdempotentCreation(): void
    {
        $a = $this->atomic(fn () => $this->friends->create(1, 2));
        $b = $this->atomic(fn () => $this->friends->create(1, 2));
        self::assertSame($a['row']->id, $b['row']->id);
        self::assertSame([], $this->atomic(fn () => $this->friends->friends(1)));
        $this->error(fn () => $this->friends->create(2, 1), 409, 'incoming_exists');
        $this->error(fn () => $this->friends->action(1, $a['row'], 'accept'), 403, 'forbidden');
        $this->error(fn () => $this->friends->action(2, $a['row'], 'cancel'), 403, 'forbidden');
        $this->error(fn () => $this->friends->request(3, $a['row']->id), 404, 'not_found');
        self::assertSame(['ok' => true, 'status' => 'friends'], $this->atomic(fn () => $this->friends->action(2, $this->friends->request(2, $a['row']->id), 'accept')));
        self::assertSame([2], $this->atomic(fn () => $this->friends->friends(1)));
        self::assertSame([1], $this->atomic(fn () => $this->friends->friends(2)));
        self::assertSame('friends', $this->atomic(fn () => $this->friends->create(2, 1))['status']);
        self::assertSame([], $this->atomic(fn () => $this->friends->requests(1)));
    }
    public function testRejectCancelCooldownAndRemoval(): void
    {
        foreach (['reject' => 2, 'cancel' => 1] as $action => $uid) {
            $a = $this->atomic(fn () => $this->friends->create(1, 2));
            $this->atomic(fn () => $this->friends->action($uid, $a['row'], $action));
            $this->error(fn () => $this->friends->create(1, 2), 409, 'request_cooldown');
            $this->friends->db()->table('xn_chat_friend_relations')->update(['expires_at' => '2000-01-01 00:00:00']);
        }
        $a = $this->atomic(fn () => $this->friends->create(1, 2));
        $this->atomic(fn () => $this->friends->action(2, $a['row'], 'accept'));
        $this->atomic(fn () => $this->friends->remove(2, 1));
        self::assertSame(['ok' => true], $this->atomic(fn () => $this->friends->remove(2, 1)));
        self::assertSame([], $this->atomic(fn () => $this->friends->friends(1)));
        $this->error(fn () => $this->friends->create(2, 1), 409, 'request_cooldown');
    }
    public function testCodeReuseResolveAndExpiryNeverAddsFriend(): void
    {
        $a = $this->atomic(fn () => $this->friends->code(2));
        $b = $this->atomic(fn () => $this->friends->code(2));
        self::assertSame($a->token, $b->token);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $a->token);
        self::assertSame(2, (int) $this->atomic(fn () => $this->friends->resolve($a->token))->user_id);
        self::assertSame([], $this->atomic(fn () => $this->friends->friends(2)));
        self::assertCount(0, $this->atomic(fn () => $this->friends->requests(2)));
        $this->friends->db()->table('xn_chat_friend_codes')->update(['expires_at' => '2000-01-01 00:00:00']);
        $this->error(fn () => $this->friends->resolve($a->token), 404, 'not_found');
        $c = $this->atomic(fn () => $this->friends->code(2));
        self::assertNotSame($a->token, $c->token);
    }
    public function testPrunePreservesAcceptedAndExpiresPending(): void
    {
        $a = $this->atomic(fn () => $this->friends->create(1, 2));
        $this->atomic(fn () => $this->friends->action(2, $a['row'], 'accept'));
        $pending = $this->atomic(fn () => $this->friends->create(1, 3));
        $this->friends->db()->table('xn_chat_friend_relations')->where('id', $pending['row']->id)->update(['expires_at' => '2000-01-01 00:00:00']);
        $this->error(fn () => $this->friends->request(3, $pending['row']->id), 404, 'not_found');
        self::assertSame([2], $this->atomic(fn () => $this->friends->friends(1)));
        self::assertSame([], $this->atomic(fn () => $this->friends->requests(1)));
    }
    public function testSelfAndPendingLimits(): void
    {
        $this->error(fn () => $this->friends->create(1, 1), 422, 'invalid_request');
        foreach (range(2, 101) as $id) $this->atomic(fn () => $this->friends->create(1, $id));
        $this->error(fn () => $this->friends->create(1, 102), 422, 'request_limit');
        foreach (range(200, 299) as $id) $this->atomic(fn () => $this->friends->create($id, 400));
        $this->error(fn () => $this->friends->create(500, 400), 422, 'request_limit');
    }
    public function testFriendLimitRecheckedOnAccept(): void
    {
        $a = $this->atomic(fn () => $this->friends->create(1, 2));
        foreach (range(3, 1002) as $id) {
            $this->friends->db()->table('xn_chat_friend_relations')->insert(['id' => 'fixture-'.$id, 'low_id' => 2, 'high_id' => $id, 'from_id' => 2, 'to_id' => $id, 'state' => 'accepted', 'created_at' => ChatStore::now()]);
        }
        $this->error(fn () => $this->friends->action(2, $a['row'], 'accept'), 422, 'friend_limit');
        self::assertCount(1, $this->atomic(fn () => $this->friends->requests(1)));
        $this->error(fn () => $this->friends->create(2, 2000), 422, 'friend_limit');
    }
    public function testIndependentReadWriteAndActorRates(): void
    {
        $this->friends->db()->table('xn_chat_rates')->insert(['id' => '1:friend-write', 'window' => intdiv(time(), 60), 'hits' => 20]);
        $this->friends->rate(1, false);
        $this->friends->rate(2, true);
        $this->error(fn () => $this->friends->rate(1, true), 429, 'rate_limited');
    }
}
