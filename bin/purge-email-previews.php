<?php

declare(strict_types=1);

use Cartwright\ImapMcp\Config\ConfigLoader;
use Cartwright\ImapMcp\Mail\Smtp\SendQueue;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
require __DIR__ . '/../vendor/autoload.php';

try {
    $config = ConfigLoader::load(ConfigLoader::resolvePath(__DIR__ . '/../config.php'), null);
    (new SendQueue($config->runtime->storageDir . '/outbox'))->purgeExpired();
    fwrite(STDOUT, "Expired email preview bodies removed; delivery receipts retained.\n");
} catch (Throwable) {
    fwrite(STDERR, "Could not purge email previews.\n");
    exit(1);
}
