<?php

declare(strict_types=1);

/**
 * Test bootstrap.
 *
 * This plugin has no vendor/ of its own, so its PSR-4 map is registered by hand.
 * The kernel autoloader supplies the framework, `alfacode-team/ground`'s
 * `MigratedSqlite` and `FrozenClock`, and LetMigrate. Those are absent in a
 * checkout with no kernel beside it: the integration suite then cannot run, and
 * the unit suite still can, which is why the two are kept apart.
 */
$kernel = '/Users/user/Documents/HKMCODE/PHP/vendor/autoload.php';

if (is_file($kernel)) {
    require $kernel;
}

spl_autoload_register(static function (string $class): void {
    foreach ([
        'Plugins\\SchoolDocuments\\Tests\\' => __DIR__ . '/',
        'Plugins\\SchoolDocuments\\'        => dirname(__DIR__) . '/',
    ] as $prefix => $base) {
        if (! str_starts_with($class, $prefix)) {
            continue;
        }

        $file = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($file)) {
            require $file;

            return;
        }
    }
});
