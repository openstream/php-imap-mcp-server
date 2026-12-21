<?php

declare(strict_types=1);

// Synthetic configuration only: fixed fake account and a loopback IMAP endpoint.
use Cartwright\ImapMcp\Tests\Support\TestConfig;

if (PHP_SAPI !== 'cli' || getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "This helper runs only inside DDEV.\n");
    exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$path = dirname(__DIR__, 2) . '/config.php';
$raw = TestConfig::raw([
    'auth' => [
        'allowed_ips' => [],
        'oauth' => [
            'resource' => 'https://mcp-mail.ddev.site/mcp',
            'imap' => ['host' => '127.0.0.1', 'port' => 3993],
            'allowed_emails' => [TestConfig::EMAIL],
        ],
    ],
], dirname(__DIR__, 2) . '/var/ddev-http');
umask(0077);
$file = @fopen($path, 'x');
if ($file === false) {
    fwrite(STDERR, "Refusing to overwrite an existing config.php.\n");
    exit(2);
}
fwrite($file, "<?php\n// DDEV synthetic HTTP test ONLY\nreturn " . var_export($raw, true) . ";\n");
fclose($file);
echo TestConfig::accessToken(['aud' => 'https://mcp-mail.ddev.site/mcp']);
