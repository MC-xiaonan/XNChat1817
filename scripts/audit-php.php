<?php
// Run with a project's installed Flarum/PHPUnit dependencies; never edits forum config.
$root = dirname(__DIR__);
$autoload = $argv[1] ?? $root.'/vendor/autoload.php';
if (!is_file($autoload)) { fwrite(STDERR, "Provide a Composer vendor/autoload.php path.\n"); exit(1); }
require $autoload;
$parser = new Less_Parser(['compress' => false]);
$parser->parse('@muted-color:#718178;@text-color:#24362b;@primary-color:#08a652;@body-bg:#ffffff;');
$parser->parseFile($root.'/less/forum.less');
echo 'Actual PHP LESS full plugin compile: '.strlen($parser->getCss()).' bytes'.PHP_EOL;
$expected = '1.8.17.0';
$version = Composer\InstalledVersions::getVersion('flarum/core');
echo 'Installed Flarum core: '.$version.PHP_EOL;
if ($version !== $expected) { fwrite(STDERR, "This audit targets exactly Flarum1.8.17.\n"); exit(1); }
