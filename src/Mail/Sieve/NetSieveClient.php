<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Sieve;

use Cartwright\ImapMcp\Auth\Account;
use Closure;
use Net_Sieve;
use PEAR_Error;
use RuntimeException;
use Throwable;

final class NetSieveClient implements SieveClient
{
    private ?Net_Sieve $connection = null;

    /** @param (Closure(): Net_Sieve)|null $factory Dependency injection for isolated tests. */
    public function __construct(private readonly Account $account, private readonly ?Closure $factory = null)
    {
    }

    /** @return array{ssl: array<string, bool|int|string>} */
    public static function tlsOptions(string $peerName): array
    {
        return ['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $peerName,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]];
    }

    public function inventory(): array
    {
        $connection = $this->connection();
        $active = null;
        $names = self::strings(self::checked($connection->listScripts($active)));
        if (count($names) > 64) {
            throw new RuntimeException('Too many Sieve scripts for this operation.');
        }
        foreach ($names as $name) {
            self::name($name);
        }
        if ($active !== null && !in_array($active, $names, true)) {
            throw new RuntimeException('Invalid active Sieve script.');
        }

        return [
            'active' => $active,
            'script_names' => $names,
            'extensions' => array_map('strtolower', self::strings($connection->getExtensions())),
        ];
    }

    public function snapshot(): SieveSnapshot
    {
        $connection = $this->connection();
        $active = null;
        $names = self::strings(self::checked($connection->listScripts($active)));
        if (count($names) > 64) {
            throw new RuntimeException('Too many Sieve scripts for this operation.');
        }
        $scripts = [];
        $bytes = 0;
        foreach ($names as $name) {
            self::name($name);
            $source = self::checked($connection->getScript($name));
            if (!is_string($source) || !mb_check_encoding($source, 'UTF-8')) {
                throw new RuntimeException('Unsupported Sieve script encoding.');
            }
            $source = self::canonical($source);
            $bytes += strlen($source);
            if (strlen($source) > 262144 || $bytes > 1048576) {
                throw new RuntimeException('Sieve scripts exceed the operation size limit.');
            }
            $scripts[$name] = $source;
        }
        $afterActive = null;
        $after = self::strings(self::checked($connection->listScripts($afterActive)));
        sort($after);
        sort($names);
        if ($after !== $names || $active !== $afterActive) {
            throw new RuntimeException('Sieve scripts changed while reading.');
        }
        if ($active !== null && !isset($scripts[$active])) {
            throw new RuntimeException('Invalid active Sieve script.');
        }

        $extensions = array_map('strtolower', self::strings($connection->getExtensions()));

        return new SieveSnapshot($active, $scripts, $extensions);
    }

    public function check(string $script): void
    {
        $connection = $this->connection();
        // Net_Sieve handles literal framing and replies; CHECKSCRIPT does not store or activate a script.
        self::checked($connection->_doCmd('CHECKSCRIPT ' . $connection->_escape($script)));
    }

    public function put(string $name, string $script): void
    {
        self::name($name);
        self::checked($this->connection()->installScript($name, $script, false));
    }

    public function activate(string $name): void
    {
        self::name($name);
        self::checked($this->connection()->setActive($name));
    }

    public function close(): void
    {
        if ($this->connection !== null) {
            try {
                $this->connection->disconnect(false);
            } catch (Throwable) {
            }
            $this->connection = null;
        }
    }

    private function connection(): Net_Sieve
    {
        if ($this->connection !== null) {
            return $this->connection;
        }
        $host = $this->account->sieveHost;
        $port = $this->account->sievePort;
        $client = $this->factory === null ? new PinnedNetSieve($host, $port) : ($this->factory)();
        $client->setDebug(false);
        try {
            if ($client->connect($host, $port, self::tlsOptions($host), true) !== true) {
                throw new RuntimeException('Verified STARTTLS connection failed.');
            }
            // Never let the library choose a method or authenticate before mandatory verified STARTTLS.
            if ($client->login($this->account->email, $this->account->password(), 'PLAIN') !== true) {
                throw new RuntimeException('ManageSieve authentication failed.');
            }
        } catch (Throwable) {
            $client->disconnect(false);
            throw new RuntimeException('ManageSieve TLS connection or authentication failed.');
        }

        return $this->connection = $client;
    }

    public static function canonical(string $source): string
    {
        return rtrim(str_replace("\r\n", "\n", $source), "\r\n");
    }

    public static function name(string $name): void
    {
        if ($name === '' || strlen($name) > 128 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new RuntimeException('Unsupported Sieve script name.');
        }
    }

    private static function checked(mixed $value): mixed
    {
        if ($value instanceof PEAR_Error || $value === false) {
            throw new RuntimeException('ManageSieve operation failed.');
        }

        return $value;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        if (!is_array($value) || count(array_filter($value, 'is_string')) !== count($value)) {
            throw new RuntimeException('Invalid ManageSieve response.');
        }

        /** @var list<string> $strings */
        $strings = array_values($value);

        return $strings;
    }
}
