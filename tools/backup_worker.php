<?php

if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/lib.php';

try {
    if (!backup_restore_run()) backup_run();
} catch (Throwable $e) {
    fwrite(STDERR, 'submw backup worker: ' . ($e instanceof RuntimeException ? $e->getMessage() : get_class($e)) . PHP_EOL);
    exit(1);
}
