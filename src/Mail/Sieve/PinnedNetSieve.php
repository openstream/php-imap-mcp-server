<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Sieve;

use Net_Sieve;
use PEAR_Error;

/** Referrals must never forward the mailbox credentials to another server. */
final class PinnedNetSieve extends Net_Sieve
{
    private bool $attempted = false;

    /** @param array<mixed>|null $options */
    public function connect($host, $port, $options = null, $useTLS = true): bool|PEAR_Error
    {
        if ($this->attempted || $host !== 'mail.example.net' || $port !== 4190 || $useTLS !== true) {
            return new PEAR_Error('ManageSieve referrals or insecure connections are disabled.');
        }
        $this->attempted = true;

        return parent::connect($host, $port, $options, true);
    }
}
