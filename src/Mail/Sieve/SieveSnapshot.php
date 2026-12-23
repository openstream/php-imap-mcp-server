<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Sieve;

final class SieveSnapshot
{
    /** @param array<string, string> $scripts
     * @param list<string> $extensions
     */
    public function __construct(
        public readonly ?string $active,
        public readonly array $scripts,
        public readonly array $extensions,
    ) {
    }

    public function fingerprint(): string
    {
        $scripts = $this->scripts;
        ksort($scripts);

        return hash('sha256', json_encode([$this->active, $scripts], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function export(): array
    {
        return ['active' => $this->active, 'scripts' => $this->scripts, 'fingerprint' => $this->fingerprint()];
    }

    public function withCandidate(string $name, string $script, bool $active): self
    {
        return new self($active ? $name : $this->active, $this->scripts + [$name => $script], $this->extensions);
    }
}
