<?php

declare(strict_types=1);

/*
 * php-imap-mcp entry point. Copy this file and .htaccess to public_html/mcp/ (SPEC.md 10).
 * Edit APP_ROOT to the directory outside public_html where php-imap-mcp is installed,
 * e.g. '/home/USER/php-imap-mcp'.
 */

// Automated deployments switch a complete private release with one atomic symlink rename.
$appRoot = is_link(__DIR__ . '/../.deploy/current')
    ? __DIR__ . '/../.deploy/current'
    : __DIR__ . '/..';

// config.php must be outside public_html. The PHP_IMAP_MCP_CONFIG environment variable overrides this.
$configPath = $appRoot . '/config.php';

// Dependency notices must not corrupt protocol responses during autoload.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require $appRoot . '/vendor/autoload.php';

\Cartwright\ImapMcp\Application::run($configPath);
