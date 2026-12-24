<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Mail;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Sieve\NetSieveClient;
use Cartwright\ImapMcp\Mail\Sieve\PinnedNetSieve;
use Net_Sieve;
use PEAR_Error;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NetSieveClientTest extends TestCase
{
    public function testInventoryAuthenticatesButCannotFetchSourceOrWriteScripts(): void
    {
        $driver = $this->driver();
        $driver->expects(self::once())->method('connect')
            ->with('mail.example.net', 4190, NetSieveClient::tlsOptions('mail.example.net'), true)->willReturn(true);
        $driver->expects(self::once())->method('login')->with('test@example.com', 'fake-password', 'PLAIN')
            ->willReturn(true);
        $driver->expects(self::once())->method('listScripts')
            ->willReturnCallback(static function (?string &$active = null): array {
                $active = 'roundcube';

                return ['roundcube', 'other'];
            });
        $driver->method('getExtensions')->willReturn(['FILEINTO', 'INCLUDE']);
        $driver->expects(self::never())->method('getScript');
        $driver->expects(self::never())->method('installScript');
        $driver->expects(self::never())->method('setActive');
        $driver->expects(self::never())->method('_doCmd');
        $driver->expects(self::once())->method('disconnect')->with(false)->willReturn(true);
        $client = $this->client($driver);
        try {
            self::assertSame([
                'active' => 'roundcube', 'script_names' => ['roundcube', 'other'],
                'extensions' => ['fileinto', 'include'],
            ], $client->inventory());
        } finally {
            $client->close();
        }
    }

    public function testVerifiedTlsIsRequiredBeforePlainAuthenticationAndCloseDisconnects(): void
    {
        $driver = $this->driver();
        $driver->expects(self::once())->method('connect')
            ->with('mail.example.net', 4190, NetSieveClient::tlsOptions('mail.example.net'), true)->willReturn(true);
        $driver->expects(self::once())->method('login')->with('test@example.com', 'fake-password', 'PLAIN')
            ->willReturn(true);
        $driver->method('listScripts')->willReturnCallback(static function (?string &$active = null): array {
            $active = 'roundcube';

            return ['roundcube'];
        });
        $driver->method('getScript')->willReturn("keep;\r\n");
        $driver->method('getExtensions')->willReturn(['FILEINTO', 'INCLUDE']);
        $driver->expects(self::once())->method('disconnect')->with(false)->willReturn(true);
        $driver->expects(self::never())->method('installScript');
        $driver->expects(self::never())->method('setActive');
        $client = $this->client($driver);
        $snapshot = $client->snapshot();
        self::assertSame(['roundcube' => 'keep;'], $snapshot->scripts);
        self::assertSame(['fileinto', 'include'], $snapshot->extensions);
        $client->close();
        $client->close();
    }

    public function testTlsFailureCannotTriggerLoginAndDoesNotExposeRawError(): void
    {
        $driver = $this->driver();
        $driver->method('connect')->willReturn(new PEAR_Error('Sensitive raw server response'));
        $driver->expects(self::never())->method('login');
        $driver->method('disconnect')->willReturn(true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ManageSieve TLS connection or authentication failed.');
        $this->client($driver)->snapshot();
    }

    public function testCheckScriptUsesLibraryLiteralFramingWithoutStoringAnything(): void
    {
        $driver = $this->driver();
        $driver->method('connect')->willReturn(true);
        $driver->method('login')->willReturn(true);
        $source = "require [\"fileinto\"];\nfileinto \"News\";";
        $driver->expects(self::once())->method('_doCmd')
            ->with('CHECKSCRIPT {' . strlen($source) . "+}\r\n" . $source)->willReturn('OK');
        $driver->expects(self::never())->method('installScript');
        $driver->expects(self::never())->method('setActive');
        $this->client($driver)->check($source);
    }

    public function testPinnedDriverRefusesOtherHostsAndPlaintextBeforeConnecting(): void
    {
        $driver = new PinnedNetSieve('mail.example.net', 4190);
        self::assertInstanceOf(PEAR_Error::class, $driver->connect('untrusted.example', 4190));
        self::assertInstanceOf(PEAR_Error::class, $driver->connect('mail.example.net', 4190, null, false));
        self::assertInstanceOf(PEAR_Error::class, $driver->connect('mail.example.net', 2000));
    }

    public function testTlsOptionsEnforceHostnameChainAndCurrentTlsVersions(): void
    {
        $options = NetSieveClient::tlsOptions('mail.example.net')['ssl'];
        self::assertTrue($options['verify_peer']);
        self::assertTrue($options['verify_peer_name']);
        self::assertFalse($options['allow_self_signed']);
        self::assertSame('mail.example.net', $options['peer_name']);
        self::assertSame(
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $options['crypto_method']
        );
    }

    private function driver(): Net_Sieve&MockObject
    {
        $driver = $this->getMockBuilder(Net_Sieve::class)->disableOriginalConstructor()->onlyMethods([
            'connect', 'login', 'listScripts', 'getScript', 'getExtensions', 'disconnect', 'setDebug',
            'installScript', 'setActive', '_doCmd',
        ])->getMock();
        $driver->expects(self::once())->method('setDebug')->with(false);

        return $driver;
    }

    private function client(Net_Sieve $driver): NetSieveClient
    {
        $account = new Account('test', 'test@example.com', 'fake-password', 'mail.example.net', 993, 'ssl');

        return new NetSieveClient($account, static fn (): Net_Sieve => $driver);
    }
}
