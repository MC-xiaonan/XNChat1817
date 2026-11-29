<?php
/** CLI only, read-only: inspect schema without leaking database credentials. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$base = $argv[1] ?? getcwd();
if (!is_file($base.'/config.php')) { fwrite(STDERR, "Usage: php diagnose-enable.php /absolute/forum/root\n"); exit(1); }
$config = require $base.'/config.php';
$db = $config['database'] ?? [];
echo 'PHP: '.PHP_VERSION.PHP_EOL;
echo 'Database driver: '.(is_scalar($db['driver'] ?? null) ? (string) $db['driver'] : 'invalid').PHP_EOL;
$prefix = $db['prefix'] ?? '';
if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_]*$/D', $prefix)) { fwrite(STDERR, "Unexpected prefix; stopped.\n"); exit(1); }
echo 'Table prefix length: '.strlen($prefix).PHP_EOL;
try {
    if (($db['driver'] ?? null) !== 'mysql') throw new RuntimeException('Expected mysql driver');
    $dsn = !empty($db['unix_socket']) ? 'mysql:unix_socket='.$db['unix_socket'] : 'mysql:host='.($db['host'] ?? 'localhost').';port='.($db['port'] ?? 3306);
    $dsn .= ';dbname='.($db['database'] ?? '').';charset=utf8mb4';
    $pdo = new PDO($dsn, $db['username'] ?? '', $db['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    echo 'Database connection: OK'.PHP_EOL;
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) if (str_starts_with($table, $prefix.'xn_chat_')) echo 'Plugin table: '.$table.PHP_EOL;
    if (in_array($prefix.'migrations', $tables, true)) {
        $q = $pdo->prepare('SELECT extension,migration FROM `'.$prefix.'migrations` WHERE extension IN (?,?,?,?) ORDER BY extension,migration');
        $q->execute(['xn-chat','mc-xiaonan-xnchat18','mc-xiaonan-xnchat1817','mc-xiaonan-xnchat21']);
        foreach ($q as $row) echo 'Migration: '.$row['extension'].' '.$row['migration'].PHP_EOL;
    }
    echo 'No data was modified. To capture actual enable failure, run php flarum extension:enable mc-xiaonan-xnchat1817 -vvv in the forum root.'.PHP_EOL;
} catch (PDOException $e) { fwrite(STDERR, 'Database check failed; SQLSTATE '.$e->getCode().'. Credentials omitted.'.PHP_EOL); exit(1); }
catch (Throwable $e) { fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL); exit(1); }
