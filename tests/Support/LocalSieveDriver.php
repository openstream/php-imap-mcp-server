<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Support;

use Net_Sieve;
use PEAR_Error;

/** Local test-server transport only; keeps the production peer-name and verification options. */
final class LocalSieveDriver extends Net_Sieve
{
    public function __construct(private readonly int $testPort, private readonly string $testCa)
    {
        parent::__construct();
    }

    /** @param array<mixed>|null $options */
    public function connect($host, $port, $options = null, $useTLS = true): bool|PEAR_Error
    {
        $options ??= [];
        $ssl = $options['ssl'] ?? [];
        if (!is_array($ssl)) {
            return new PEAR_Error('Invalid test TLS options');
        }
        $ssl['cafile'] = $this->testCa;
        $options['ssl'] = $ssl;

        return parent::connect('127.0.0.1', $this->testPort, $options, $useTLS);
    }
}
