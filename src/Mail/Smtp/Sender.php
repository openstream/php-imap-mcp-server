<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Smtp;

use Cartwright\ImapMcp\Auth\Account;

interface Sender
{
    /** @param list<string> $recipients */
    public function send(Account $account, string $message, array $recipients): void;

    /** Connects and logs in, then disconnects. Sends nothing. */
    public function check(Account $account): void;
}
