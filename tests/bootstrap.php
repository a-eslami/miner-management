<?php

/*
 * PHPUnit bootstrap (design.md TS0; requirements 8.5 and NFR-3).
 *
 * In Docker the entrypoint gives the test container an ephemeral key file (APP_KEY_FILE, ADR-22),
 * which config/app.php reads. When the suite runs any other way and no key is configured at all,
 * this gives the PHPUnit process a throwaway random key. The key exists only in this process's
 * environment: it is never written to disk, so no key is ever committed or reused.
 */

require __DIR__.'/../vendor/autoload.php';

(static function (): void {
    $read = static function (string $name): ?string {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    };

    // Same precedence as config/app.php: a readable key file wins, then APP_KEY.
    $keyFile = $read('APP_KEY_FILE');

    if (($keyFile !== null && is_readable($keyFile)) || $read('APP_KEY') !== null) {
        return;
    }

    $throwawayKey = 'base64:'.base64_encode(random_bytes(32));

    putenv('APP_KEY='.$throwawayKey);
    $_ENV['APP_KEY'] = $throwawayKey;
    $_SERVER['APP_KEY'] = $throwawayKey;
})();
