<?php

namespace XN\Chat\Tests;

use Flarum\Extend;
use Flarum\Http\RequestUtil;
use Flarum\Http\RouteCollection;
use Flarum\Http\RouteHandlerFactory;
use Flarum\Http\UrlGenerator;
use Flarum\User\Guest;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\SQLiteConnection;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use XN\Chat\Api\CallHandler;
use XN\Chat\Api\ChatHandler;
use XN\Chat\Api\FriendHandler;
use XN\Chat\Api\GroupCallHandler;
use XN\Chat\CallStore;
use XN\Chat\Console\CleanupCommand;
use XN\Chat\GroupCallStore;

/** Contracts exercised against the installed, Composer-pinned Flarum 1.8.17 / Illuminate 8. */
final class BackendCompatibilityTest extends TestCase
{
    private function container(): Container
    {
        $container = new Container();
        $container->instance(\Illuminate\Contracts\Container\Container::class, $container);
        $container->instance(ConnectionInterface::class, $this->createMock(ConnectionInterface::class));
        $container->instance(LoggerInterface::class, new NullLogger());
        $container->instance(UrlGenerator::class, $this->createMock(UrlGenerator::class));
        return $container;
    }

    public function testContainerResolvesOptionalPermissionClosuresAndAllHandlers(): void
    {
        $container = $this->container();
        foreach ([CallStore::class, GroupCallStore::class] as $class) {
            $store = $container->make($class);
            $permission = new \ReflectionProperty($class, 'permission');
            self::assertNull($permission->getValue($store));
        }
        foreach ([ChatHandler::class, CallHandler::class, GroupCallHandler::class, FriendHandler::class] as $class) {
            $handler = $container->make($class);
            $request = RequestUtil::withActor(new ServerRequest([], [], '/api/xn-chat/v1/bootstrap', 'GET'), new Guest());
            self::assertSame(401, $handler->handle($request)->getStatusCode());
        }
        self::assertSame('xn-chat:cleanup', $container->make(CleanupCommand::class)->getName());
    }

    public function testApiRoutesRegisterAndResolvePsrHandlersThroughCoreFactory(): void
    {
        $container = $this->container();
        $container->bind('flarum.api.routes', fn () => new RouteCollection());
        foreach (require dirname(__DIR__).'/extend.php' as $extender) {
            if ($extender instanceof Extend\Routes) $extender->extend($container);
        }
        $collection = $container->make('flarum.api.routes');
        $routes = $collection->getRoutes();
        self::assertCount(31, $routes);
        // Compile FastRoute's route data as well as checking named registration.
        self::assertNotEmpty($collection->getRouteData());
        $request = RequestUtil::withActor(new ServerRequest([], [], '/api/xn-chat/v1/bootstrap', 'GET'), new Guest());
        self::assertSame(401, $routes['xn-chat.bootstrap']['handler']($request, [])->getStatusCode());
        self::assertInstanceOf(RouteHandlerFactory::class, $container->make(RouteHandlerFactory::class));
    }

    public function testPermissionDenialDoesNotQueryUnmigratedPluginTables(): void
    {
        $container = $this->container();
        $actor = $this->createMock(\Flarum\User\User::class);
        $actor->method('isGuest')->willReturn(false);
        $actor->method('assertCan')->willThrowException(new \Flarum\User\Exception\PermissionDeniedException());
        foreach ([ChatHandler::class, CallHandler::class, GroupCallHandler::class, FriendHandler::class] as $class) {
            $request = RequestUtil::withActor(new ServerRequest([], [], '/api/xn-chat/v1/bootstrap', 'GET'), $actor);
            self::assertSame(403, $container->make($class)->handle($request)->getStatusCode());
        }
    }

    public function testConsoleRegistrationConfiguresEventWithoutQueryingPluginTables(): void
    {
        $container = $this->container();
        $container->instance('flarum.console.commands', []);
        $container->instance('flarum.console.scheduled', []);
        foreach (require dirname(__DIR__).'/extend.php' as $extender) {
            if ($extender instanceof Extend\Console) $extender->extend($container);
        }
        self::assertSame([CleanupCommand::class], $container->make('flarum.console.commands'));
        $scheduled = $container->make('flarum.console.scheduled');
        self::assertCount(1, $scheduled);
        self::assertSame(CleanupCommand::class, $scheduled[0]['command']);
        $event = new \Illuminate\Console\Scheduling\Event($this->createMock(\Illuminate\Console\Scheduling\EventMutex::class), 'php flarum xn-chat:cleanup');
        ($scheduled[0]['callback'])($event);
        self::assertSame('*/5 * * * *', $event->expression);
        self::assertTrue($event->withoutOverlapping);
    }

    public function testCoreInjectedRouteIdsAreAcceptedBySignalPollingHandlers(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('pdo_sqlite required');
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach (['000001_create_chat_tables', '000003_create_attachment_tables', '000004_create_call_tables', '000005_create_group_call_tables', '000006_create_friend_tables'] as $name) {
            $migration = require dirname(__DIR__).'/migrations/2026_11_29_'.$name.'.php';
            $migration['up']($db->getSchemaBuilder());
        }
        $chat = new \XN\Chat\ChatStore($db);
        $container = $this->container();
        $container->instance(CallStore::class, new CallStore($chat, fn ($id) => true));
        $container->instance(GroupCallStore::class, new GroupCallStore($chat, fn ($id) => true));
        $actor = $this->getMockBuilder(\Flarum\User\User::class)->onlyMethods(['isGuest', 'assertCan'])->getMock();
        $actor->setRawAttributes(['id' => 1]);
        $actor->method('isGuest')->willReturn(false);
        $id = 'c9a8679e-8333-4abc-9445-cf618a8e5100';
        $device = 'c9a8679e-8333-4abc-9445-cf618a8e5101';
        foreach (['calls' => CallHandler::class, 'group-calls' => GroupCallHandler::class] as $path => $handler) {
            $request = RequestUtil::withActor(new ServerRequest([], [], '/api/xn-chat/v1/'.$path.'/'.$id.'/signals', 'GET'), $actor)
                ->withQueryParams(['deviceId' => $device, 'after' => '0']);
            $response = $container->make(RouteHandlerFactory::class)->toController($handler)($request, ['id' => $id]);
            // Unknown device is 404: core-injected route id must not cause validation 422.
            self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        }
    }

    public function testCompletePluginSchemaMigratesAndRollsBack(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('pdo_sqlite required');
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $schema = $db->getSchemaBuilder();
        $migrations = [];
        foreach (['000001_create_chat_tables', '000003_create_attachment_tables', '000004_create_call_tables', '000005_create_group_call_tables', '000006_create_friend_tables'] as $name) {
            $migration = require dirname(__DIR__).'/migrations/2026_11_29_'.$name.'.php';
            $migration['up']($schema);
            $migrations[] = $migration;
        }
        self::assertSame(0, (new \XN\Chat\ChatStore($db))->cleanup());
        foreach (array_reverse($migrations) as $migration) $migration['down']($schema);
        self::assertFalse($schema->hasTable('xn_chat_locks'));
        self::assertSame([], $db->select("select name from sqlite_master where type = 'table' and name like 'xn_chat_%'"));
    }

    public function testMemberPermissionMigrationIsIdempotentAndReversible(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('pdo_sqlite required');
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $schema = $db->getSchemaBuilder();
        $schema->create('groups', function ($t) { $t->unsignedInteger('id')->primary(); });
        $schema->create('group_permission', function ($t) { $t->unsignedInteger('group_id'); $t->string('permission'); });
        $db->table('groups')->insert(['id' => \Flarum\Group\Group::MEMBER_ID]);
        $migration = require dirname(__DIR__).'/migrations/2026_11_29_000002_grant_member_permission.php';
        $migration['up']($schema);
        $migration['up']($schema);
        self::assertSame(1, $db->table('group_permission')->where('permission', 'xnChat.use')->count());
        $migration['down']($schema);
        self::assertSame(0, $db->table('group_permission')->count());
    }
}
