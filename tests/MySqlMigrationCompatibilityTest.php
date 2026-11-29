<?php

namespace XN\Chat\Tests;

use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\TestCase;

/** Compile the actual migrations with Flarum's prefixed MySQL schema settings. */
final class MySqlMigrationCompatibilityTest extends TestCase
{
    /** SQL-only: real manager/migrator methods, in-memory settings/log, mocked assets and locale cache. */
    public function testExtensionManagerEnableCompilesMigrationsWithAssetsAndLocaleCacheMocked(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite required as an unused PDO placeholder');
        }
        $prefix = str_repeat('p', 32);
        $db = new MySqlConnection(new \PDO('sqlite::memory:'), 'diagnostic', $prefix, [
            'prefix' => $prefix, 'prefix_indexes' => true,
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'engine' => 'InnoDB',
        ]);
        $repository = new class implements \Flarum\Database\MigrationRepositoryInterface {
            public array $ran = [];
            public function getRan($extension = null) { return $this->ran[$extension] ?? []; }
            public function log($file, $extension = null) { $this->ran[$extension][] = $file; }
            public function delete($file, $extension = null) { throw new \LogicException('Unexpected rollback'); }
            public function repositoryExists() { return true; }
        };
        $settings = new class implements \Flarum\Settings\SettingsRepositoryInterface {
            public array $values = ['extensions_enabled' => '[]'];
            public function all(): array { return $this->values; }
            public function get($key, $default = null) { return $this->values[$key] ?? $default; }
            public function set($key, $value) { $this->values[$key] = $value; }
            public function delete($key) { unset($this->values[$key]); }
        };
        $files = new \Illuminate\Filesystem\Filesystem();
        // Skip only the constructor's live Doctrine server interrogation. All
        // migration discovery, execution and logging use the real core methods.
        $migrator = new class($repository, $db, $files) extends \Flarum\Database\Migrator {
            public function __construct($repository, $connection, $files)
            {
                $this->repository = $repository;
                $this->connection = $connection;
                $this->files = $files;
            }
        };
        $container = new \Illuminate\Container\Container();
        $container->instance(\Illuminate\Database\ConnectionInterface::class, $db);
        $locale = $this->getMockBuilder(\Flarum\Locale\LocaleManager::class)
            ->disableOriginalConstructor()->onlyMethods(['clearCache'])->getMock();
        $locale->expects(self::once())->method('clearCache');
        $container->instance(\Flarum\Locale\LocaleManager::class, $locale);
        $paths = new \Flarum\Foundation\Paths([
            'base' => dirname(__DIR__), 'public' => dirname(__DIR__), 'storage' => dirname(__DIR__),
        ]);
        $manager = new class($settings, $paths, $container, $migrator, new \Illuminate\Events\Dispatcher($container), $files)
            extends \Flarum\Extension\ExtensionManager {
            public int $assetPublishCalls = 0;
            public function injectExtension(\Flarum\Extension\Extension $extension): void
            {
                $this->extensions = new \Illuminate\Support\Collection([$extension->getId() => $extension]);
            }
            protected function publishAssets(\Flarum\Extension\Extension $extension)
            {
                // No public filesystem or full Flarum application is booted here.
                $this->assetPublishCalls++;
            }
        };
        $extension = new \Flarum\Extension\Extension(dirname(__DIR__), json_decode(file_get_contents(dirname(__DIR__).'/composer.json'), true));
        $extension->calculateDependencies(['mc-xiaonan/xnchat1817' => true]);
        self::assertSame('mc-xiaonan-xnchat1817', $extension->getId());
        self::assertSame([], $extension->getExtensionDependencyIds());
        $manager->injectExtension($extension);
        $queries = $db->pretend(function () use ($manager, $extension) {
            $manager->enable($extension->getId());
        });
        self::assertSame([$extension->getId()], $manager->getEnabled());
        self::assertCount(6, $repository->getRan($extension->getId()));
        self::assertCount(79, $queries);
        self::assertSame(1, $manager->assetPublishCalls);
        // Enabling an already-enabled extension is a no-op, including lifecycle.
        $queries = $db->pretend(function () use ($manager, $extension) {
            $manager->enable($extension->getId());
        });
        self::assertSame([], $queries);
        self::assertSame(1, $manager->assetPublishCalls);
        self::assertCount(6, $repository->getRan($extension->getId()));
    }

    public function testSecondaryIndexNamesRemainShortWithLongTablePrefixes(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite required as an unused PDO placeholder');
        }

        $indexNamesByPrefix = [];
        foreach (['', 'flarum_', str_repeat('p', 32)] as $prefix) {
            // pretend() compiles MySQL SQL without executing it. The SQLite PDO is
            // only a non-null placeholder; this is not a MySQL server integration test.
            $db = new MySqlConnection(new \PDO('sqlite::memory:'), 'diagnostic', $prefix, [
                'prefix' => $prefix,
                'prefix_indexes' => true, // Forced by Flarum DatabaseServiceProvider.
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'engine' => 'InnoDB',
            ]);
            $queries = $db->pretend(function () use ($db) {
                $files = glob(dirname(__DIR__).'/migrations/*.php');
                sort($files);
                foreach ($files as $file) {
                    $migration = require $file;
                    $migration['up']($db->getSchemaBuilder());
                }
            });
            $names = [];
            foreach ($queries as $query) {
                preg_match_all('/(?:index|unique|constraint) `([^`]+)`/i', $query['query'], $matches);
                foreach ($matches[1] as $name) {
                    self::assertLessThanOrEqual(64, strlen($name), $query['query']);
                    $names[] = $name;
                }
            }
            self::assertNotEmpty($names);
            $indexNamesByPrefix[] = $names;
            self::assertStringContainsString('`'.$prefix.'xn_chat_locks`', $queries[0]['query']);
            self::assertSame(79, count($queries));
        }
        self::assertSame($indexNamesByPrefix[0], $indexNamesByPrefix[1]);
        self::assertSame($indexNamesByPrefix[0], $indexNamesByPrefix[2]);
    }
}
