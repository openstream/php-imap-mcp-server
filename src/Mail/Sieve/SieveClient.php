<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Sieve;

interface SieveClient
{
    /** @return array{active: ?string, script_names: list<string>, extensions: list<string>} */
    public function inventory(): array;
    public function snapshot(): SieveSnapshot;
    public function check(string $script): void;
    public function put(string $name, string $script): void;
    public function activate(string $name): void;
    public function close(): void;
}
