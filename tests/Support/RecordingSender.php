<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Support;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Smtp\Sender;
use Closure;

final class RecordingSender implements Sender
{
    /** @var list<string> */
    public array $messages = [];
    /** @var list<string> */
    public array $recipients = [];
    /** @var (Closure(): void)|null */
    public ?Closure $duringSend = null;

    public function send(Account $account, string $message, array $recipients): void
    {
        $this->messages[] = $message;
        $this->recipients = $recipients;
        if ($this->duringSend !== null) {
            ($this->duringSend)();
        }
    }
}
