<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Sieve;

interface SieveClient
{
    public function snapshot(): SieveSnapshot;
    public function check(string $script): void;
    public function put(string $name, string $script): void;
    public function activate(string $name): void;
    public function close(): void;
}
