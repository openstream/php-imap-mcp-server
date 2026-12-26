<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Compat\CapabilityCache;
use Cartwright\ImapMcp\Compat\CapabilityProbe;
use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Policy\ToolPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\FakeSieve;
use Cartwright\ImapMcp\Tests\Support\RecordingSender;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\ServerCapabilitiesTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ServerCapabilitiesTool::class)]
#[CoversClass(CapabilityProbe::class)]
#[CoversClass(CapabilityCache::class)]
final class ServerCapabilitiesToolTest extends TestCase
{
    private TempDirectory $dir;
    private FakeMailbox $mailbox;
    private FakeSieve $sieve;
    private RecordingSender $sender;
    private Account $account;

    protected function setUp(): void
    {
        $this->dir = new TempDirectory();
        $this->mailbox = new FakeMailbox();
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo('INBOX.Drafts', '.', 'drafts', true),
            new FolderInfo('INBOX.Sent', '.', 'sent', true),
            new FolderInfo('INBOX.Trash', '.', 'trash', true),
        ];
        $this->sieve = new FakeSieve();
        $this->sender = new RecordingSender();
        $this->account = new Account(
            'user@example.com',
            'user@example.com',
            'secret-password',
            'mail.example.net',
            993,
            'ssl',
            sieveHost: 'sieve.example.net',
        );
    }

    protected function tearDown(): void
    {
        $this->dir->remove();
    }

    public function testReportsCapabilitiesFoldersAndWhatWorks(): void
    {
        $result = $this->tool()->call([])->toArray();

        self::assertFalse($result['isError'] ?? false);
        $report = $result['structuredContent'];
        self::assertTrue($report['imap']['ok']);
        self::assertSame('mail.example.net', $report['imap']['host']);
        self::assertTrue($report['imap']['move']);
        self::assertTrue($report['imap']['uidplus']);
        self::assertContains('SPECIAL-USE', $report['imap']['capabilities']);
        self::assertSame('INBOX.Drafts', $report['folders']['drafts']);
        self::assertSame('INBOX.Sent', $report['folders']['sent']);
        self::assertSame('INBOX.Trash', $report['folders']['trash']);
        self::assertNull($report['folders']['trash_problem']);
        self::assertSame('.', $report['folders']['delimiter']);
        self::assertTrue($report['smtp']['ok']);
        self::assertSame(465, $report['smtp']['port']);
        self::assertTrue($report['sieve']['ok']);
        self::assertSame('sieve.example.net', $report['sieve']['host']);
        self::assertTrue($report['sieve']['fileinto']);
        self::assertSame(1, $report['sieve']['script_count']);
        self::assertSame(PHP_VERSION, $report['php']['version']);
        self::assertSame(array_fill_keys(
            ['read', 'save_draft', 'move_email', 'trash_email', 'set_flags', 'send_email', 'rules'],
            true,
        ), $report['features']);
        self::assertSame(1, $this->sender->checks);
        self::assertSame([], $this->sender->messages, 'nothing is sent');
        self::assertSame(0, $this->sieve->reads, 'no Sieve script source is read');
        self::assertSame([], $this->sieve->puts);
        self::assertStringNotContainsString('secret-password', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testMissingFeaturesAreReportedWithoutServerDetails(): void
    {
        $this->mailbox->moveSupported = false;
        $this->mailbox->folders[] = new FolderInfo('INBOX.Deleted Messages', '.', 'trash', true);
        $this->sender->checkFails = true;
        $this->sieve->failInventory = true;

        $report = $this->tool()->call([])->structured ?? [];

        self::assertFalse($report['imap']['move']);
        self::assertNull($report['folders']['trash']);
        self::assertStringContainsString('More than one', $report['folders']['trash_problem']);
        self::assertFalse($report['smtp']['ok']);
        self::assertFalse($report['sieve']['ok']);
        self::assertFalse($report['features']['move_email']);
        self::assertFalse($report['features']['trash_email']);
        self::assertFalse($report['features']['send_email']);
        self::assertFalse($report['features']['rules']);
        self::assertTrue($report['features']['save_draft']);
        self::assertStringNotContainsString('secret detail', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testRulesNeedFileinto(): void
    {
        $this->sieve->extensions = ['include'];

        $report = $this->tool()->call([])->structured ?? [];

        self::assertTrue($report['sieve']['ok']);
        self::assertFalse($report['features']['rules']);
    }

    public function testImapFailureIsReportedNotThrown(): void
    {
        $this->mailbox->failWith = MailException::unavailable();

        $report = $this->tool()->call([])->structured ?? [];

        self::assertFalse($report['imap']['ok']);
        self::assertFalse($report['folders']['ok']);
        self::assertFalse($report['features']['read']);
        self::assertFalse($report['features']['save_draft']);
        self::assertTrue($report['smtp']['ok'], 'the other checks still run');
    }

    public function testSlowChecksAreSkippedWhenTheRequestBudgetIsNearlyUsed(): void
    {
        $report = $this->tool(Deadline::in(5))->call([])->structured ?? [];

        self::assertNull($report['smtp']['ok']);
        self::assertNull($report['sieve']['ok']);
        self::assertSame(0, $this->sender->checks);
        self::assertFalse(
            (new CapabilityCache($this->dir->path))->sieveUnavailable('user@example.com'),
            'a skipped check never hides the rule tools',
        );
    }

    public function testTheResultIsCachedAndOnlyAnUnavailableSieveHidesRules(): void
    {
        $cache = new CapabilityCache($this->dir->path);
        self::assertFalse($cache->sieveUnavailable('user@example.com'), 'no result yet');

        $this->tool()->call([]);
        self::assertFalse($cache->sieveUnavailable('user@example.com'));

        $this->sieve->failInventory = true;
        $this->tool()->call([]);
        self::assertTrue($cache->sieveUnavailable('user@example.com'));
        self::assertFalse($cache->sieveUnavailable('other@example.com'));
        self::assertFalse($cache->sieveUnavailable('user@example.com', time() + CapabilityCache::TTL_SEC));

        $files = glob($this->dir->path . '/*.json');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertStringNotContainsString('user@example.com', $files[0]);
        self::assertSame(0600, fileperms($files[0]) & 0777);
    }

    public function testDefinitionPolicyAndAudit(): void
    {
        $tool = $this->tool();
        $definition = $tool->definition();

        self::assertSame('server_capabilities', $tool->name());
        self::assertTrue($definition['annotations']['readOnlyHint']);
        self::assertFalse((new ToolPolicy())->isEnabled('server_capabilities'));
        self::assertSame([], $tool->auditArguments([]));
        self::assertSame(1, $tool->call([])->audit['rules'] ?? null);

        $this->expectException(InvalidToolArguments::class);
        $tool->call(['host' => 'evil.example']);
    }

    private function tool(?Deadline $deadline = null): ServerCapabilitiesTool
    {
        return new ServerCapabilitiesTool(
            new CapabilityProbe($this->account, $this->mailbox, $this->sieve, $this->sender, new MailPolicy()),
            new CapabilityCache($this->dir->path),
            'user@example.com',
            $deadline,
        );
    }
}
