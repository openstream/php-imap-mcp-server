<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Support;

use Cartwright\ImapMcp\Mail\Sieve\SieveClient;
use Cartwright\ImapMcp\Mail\Sieve\SieveSnapshot;
use Closure;
use RuntimeException;

final class FakeSieve implements SieveClient
{
    /** @var array<string, string> */
    public array $scripts = ['roundcube' => '# Existing rules remain unchanged'];
    public ?string $active = 'roundcube';
    /** @var list<string> */
    public array $extensions = ['fileinto', 'include'];
    /** @var list<string> */
    public array $checked = [];
    /** @var list<string> */
    public array $puts = [];
    /** @var list<string> */
    public array $activations = [];
    public bool $failCheck = false;
    public bool $failInventory = false;
    public bool $failPut = false;
    public bool $failActivateAfterSuccess = false;
    public bool $closed = false;
    public int $reads = 0;
    public int $inventoryReads = 0;
    /** @var (Closure(): void)|null */
    public ?Closure $afterPut = null;

    public function inventory(): array
    {
        $this->inventoryReads++;
        if ($this->failInventory) {
            throw new RuntimeException('connect to 192.0.2.1:4190 failed: secret detail');
        }

        return ['active' => $this->active, 'script_names' => array_keys($this->scripts),
            'extensions' => $this->extensions];
    }

    public function snapshot(): SieveSnapshot
    {
        $this->reads++;
        return new SieveSnapshot($this->active, $this->scripts, $this->extensions);
    }

    public function check(string $script): void
    {
        $this->checked[] = $script;
        if ($this->failCheck) {
            throw new RuntimeException('Syntax check failed.');
        }
    }

    public function put(string $name, string $script): void
    {
        $this->puts[] = $name;
        $this->scripts[$name] = $script;
        if ($this->afterPut !== null) {
            ($this->afterPut)();
        }
        if ($this->failPut) {
            throw new RuntimeException('Lost PUT reply.');
        }
    }

    public function activate(string $name): void
    {
        $this->activations[] = $name;
        $this->active = $name;
        if ($this->failActivateAfterSuccess) {
            throw new RuntimeException('Lost activation reply.');
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
