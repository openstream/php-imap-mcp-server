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
    public bool $checkFails = false;
    public int $checks = 0;

    public function check(Account $account): void
    {
        $this->checks++;
        if ($this->checkFails) {
            throw new \RuntimeException('SMTP login failed');
        }
    }

    public function send(Account $account, string $message, array $recipients): void
    {
        $this->messages[] = $message;
        $this->recipients = $recipients;
        if ($this->duringSend !== null) {
            ($this->duringSend)();
        }
    }
}
