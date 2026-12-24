<?php

declare(strict_types=1);

/* Connection and folder-list check for the explicitly authorized mailbox. Never fetches messages. */
if (PHP_SAPI !== 'cli' || !isset($argv)) {
    exit(1);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
require dirname(__DIR__) . '/vendor/autoload.php';

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Imap\ImapMailbox;
use Cartwright\ImapMcp\Mail\FolderInfo;

$options = array_slice($argv, 1);
if ($options !== [] && $options !== ['--tls-only']) {
    fwrite(STDERR, "Usage: php bin/check-imap-readonly.php [--tls-only]\n");
    exit(2);
}
// Host and account come from the environment, e.g. via .env.imap.local and `op run --env-file`.
$host = (string) getenv('MCP_IMAP_HOST');
$email = (string) getenv('MCP_IMAP_USER');
if ($host === '' || $email === '') {
    fwrite(STDERR, "Set MCP_IMAP_HOST and MCP_IMAP_USER (and MCP_IMAP_PASSWORD) in the environment.\n");
    exit(2);
}
$mailbox = null;
try {
    if ($options === ['--tls-only']) {
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'SNI_enabled' => true,
        ]]);
        $socket = @stream_socket_client(
            'tls://' . $host . ':993',
            $errno,
            $error,
            10,
            STREAM_CLIENT_CONNECT,
            $context,
        );
        if ($socket === false) {
            throw new RuntimeException('TLS connection failed');
        }
        stream_set_timeout($socket, 10);
        $greeting = fgets($socket, 4096);
        fclose($socket);
        if (!is_string($greeting) || !str_starts_with(strtoupper($greeting), '* OK')) {
            throw new RuntimeException('IMAP greeting missing');
        }
        echo "PASS TLS certificate and peer name validated; "
            . "IMAP greeting received. No login attempted.\n";
        exit(0);
    }
    $password = getenv('MCP_IMAP_PASSWORD');
    if ($password === false || $password === '') {
        fwrite(
            STDERR,
            "MCP_IMAP_PASSWORD is missing. Supply it with 1Password op run; never pass it as an argument.\n",
        );
        exit(2);
    }
    $account = new Account($email, $email, $password, $host, 993, 'ssl', null, null, null);
    $mailbox = new ImapMailbox($account, 10);
    $mailbox->checkLogin();
    $folders = $mailbox->listFolders();
    echo json_encode(
        [
            'connected' => true,
            'folders' => array_map(static fn (FolderInfo $folder): string => $folder->name, $folders),
        ],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
    ), "\n";
} catch (Throwable) {
    // Never print exception messages, credentials, IMAP responses or message content.
    fwrite(
        STDERR,
        "Connection check failed. Verify connectivity, TLS trust and 1Password credentials locally.\n",
    );
    exit(1);
} finally {
    $mailbox?->close();
}
