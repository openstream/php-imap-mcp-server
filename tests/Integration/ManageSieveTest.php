<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Integration;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Sieve\NetSieveClient;
use Cartwright\ImapMcp\Mail\Sieve\RuleService;
use Cartwright\ImapMcp\Mail\Sieve\RuleStorage;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\LocalSieveDriver;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use PEAR_Error;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Genuine TLS, SASL PLAIN and Sieve protocol against the fixed local Docker test account only. */
final class ManageSieveTest extends TestCase
{
    public function testApprovedRulesCompileAndActivateWithoutReplacingAnExistingScript(): void
    {
        $port = getenv('SIEVE_TEST_PORT');
        $ca = getenv('SIEVE_TEST_CA');
        if ($port === false || $ca === false || !is_file($ca)) {
            if (getenv('SIEVE_TEST_REQUIRED') === '1') {
                self::fail('Required ManageSieve fixture configuration missing.');
            }
            self::markTestSkipped('Isolated ManageSieve server not requested.');
        }
        self::assertTrue(ctype_digit($port));
        $driver = new LocalSieveDriver((int) $port, $ca);
        // The fixture certificate is issued for mail.example.net; LocalSieveDriver connects to 127.0.0.1 with it.
        $account = new Account(
            'test',
            'test@example.com',
            'test-password',
            '127.0.0.1',
            3994,
            'ssl',
            sieveHost: 'mail.example.net',
        );
        $client = new NetSieveClient($account, static fn (): LocalSieveDriver => $driver);
        $temp = new TempDirectory();
        $owned = [];
        $before = null;
        try {
            $before = $client->snapshot();
            $inventory = $client->inventory();
            self::assertSame($before->active, $inventory['active']);
            self::assertSame(array_keys($before->scripts), $inventory['script_names']);
            self::assertContains('fileinto', $before->extensions);
            self::assertContains('include', $before->extensions);
            $baseName = 'roundcube-fixture-' . bin2hex(random_bytes(6));
            $base = '# rule:[Existing]' . "\nif header :is \"Subject\" \"Keep existing\" { keep; stop; }";
            $owned[] = $baseName;
            $client->check($base);
            $client->put($baseName, $base);
            $client->activate($baseName);
            $mailbox = new FakeMailbox();
            $mailbox->folders = [new FolderInfo('INBOX.News', '.', null, true)];
            $rules = new RuleService(
                $client,
                $mailbox,
                new MailPolicy(),
                new RuleStorage($temp->path . '/rules'),
                'test-grant',
                $account->email
            );
            $preview = $rules->preview([
                'name' => 'Unicode test', 'header' => 'Subject', 'match' => 'contains',
                'value' => 'Grüsse "News" \\ 2026', 'folder' => 'INBOX.News',
            ]);
            self::assertIsString($preview['preview_id']);
            self::assertIsString($preview['confirmation']);
            self::assertIsString($preview['candidate']);
            $owned[] = $preview['candidate'];
            self::assertSame($baseName, $client->snapshot()->active, 'Preview cannot activate anything');
            $result = $rules->create($preview['preview_id'], $preview['confirmation']);
            self::assertSame('applied', $result['status']);
            $after = $client->snapshot();
            self::assertSame($base, $after->scripts[$baseName]);
            self::assertSame($preview['candidate'], $after->active);
            $second = $rules->preview([
                'name' => 'Second rule', 'header' => 'From', 'value' => 'newsletter@example.net',
                'folder' => 'INBOX.News',
            ]);
            self::assertIsString($second['preview_id']);
            self::assertIsString($second['confirmation']);
            self::assertIsString($second['candidate']);
            $owned[] = $second['candidate'];
            self::assertSame('applied', $rules->create($second['preview_id'], $second['confirmation'])['status']);
            $after = $client->snapshot();
            self::assertSame($base, $after->scripts[$baseName]);
            self::assertSame(1, substr_count($after->scripts[$second['candidate']], 'include :personal'));
            try {
                $client->check('this is not valid Sieve;');
                self::fail('Dovecot must reject malformed Sieve.');
            } catch (RuntimeException) {
                self::assertSame($after->fingerprint(), $client->snapshot()->fingerprint());
            }
        } finally {
            // Fixture cleanup only: restore its original active script and remove only names created here.
            if ($before !== null && $owned !== []) {
                self::assertNotInstanceOf(PEAR_Error::class, $driver->setActive($before->active ?? ''));
                $scripts = $client->snapshot()->scripts;
                foreach ($owned as $name) {
                    if (isset($scripts[$name])) {
                        self::assertNotInstanceOf(PEAR_Error::class, $driver->removeScript($name));
                    }
                }
            }
            $client->close();
            $temp->remove();
        }
    }
}
