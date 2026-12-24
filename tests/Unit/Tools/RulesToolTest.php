<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Sieve\RuleService;
use Cartwright\ImapMcp\Mail\Sieve\RuleStorage;
use Cartwright\ImapMcp\Mail\Sieve\SieveSnapshot;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Policy\ToolPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\FakeSieve;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\RulesTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RulesToolTest extends TestCase
{
    private TempDirectory $temp;
    private FakeSieve $sieve;
    private FakeMailbox $mailbox;
    private RulesTool $preview;
    private RulesTool $create;

    protected function setUp(): void
    {
        $this->temp = new TempDirectory();
        $this->sieve = new FakeSieve();
        $this->mailbox = new FakeMailbox();
        $this->mailbox->folders = [new FolderInfo('INBOX.News', '.', null, true)];
        $this->preview = $this->tool('preview_rule');
        $this->create = $this->tool('create_rule');
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testListIsReadOnlyAndReturnsUntrustedSourceAndFingerprint(): void
    {
        $result = $this->tool('list_rules')->call([]);
        self::assertSame('roundcube', $result->structured['active'] ?? null);
        self::assertStringContainsString('untrusted', $result->text);
        self::assertSame([], $this->sieve->puts);
        self::assertSame([], $this->sieve->activations);
    }

    public function testNamesOnlyDoesNotReadSourceCheckSyntaxOrWriteAnything(): void
    {
        $this->sieve->scripts['roundcube'] = 'keep; # private-source';
        $result = $this->tool('list_rules')->call(['names_only' => true]);
        self::assertFalse($result->isError);
        self::assertSame(['roundcube'], $result->structured['script_names'] ?? null);
        self::assertSame('roundcube', $result->structured['active'] ?? null);
        self::assertSame(1, $this->sieve->inventoryReads);
        self::assertSame(0, $this->sieve->reads);
        self::assertStringNotContainsString('private-source', $result->text);
        self::assertSame([], $this->sieve->checked);
        self::assertSame([], $this->sieve->puts);
        self::assertSame([], $this->sieve->activations);
    }

    public function testPreviewChecksSyntaxButDoesNotWriteAndRunsOriginalFirst(): void
    {
        $preview = $this->prepare();
        self::assertStringContainsString('include :personal "roundcube";', $preview['sieve']);
        self::assertStringContainsString('fileinto "INBOX.News";', $preview['sieve']);
        self::assertSame([], $this->sieve->puts);
        self::assertSame([], $this->sieve->activations);
        self::assertCount(1, $this->sieve->checked);
        $path = $this->temp->glob('rules/previews/*.json')[0];
        self::assertSame(0600, fileperms($path) & 0777);
    }

    public function testApprovedCreationPreservesAllScriptsBacksUpAndIsIdempotent(): void
    {
        $old = $this->sieve->scripts;
        $preview = $this->prepare();
        $result = $this->create->call($this->approval($preview));
        self::assertSame('applied', $result->structured['status'] ?? null);
        self::assertSame($preview['candidate'], $this->sieve->active);
        self::assertSame($old['roundcube'], $this->sieve->scripts['roundcube']);
        self::assertCount(1, $this->temp->glob('rules/backups/*.json'));
        $backup = json_decode((string) file_get_contents($this->temp->glob('rules/backups/*.json')[0]), true);
        self::assertIsArray($backup);
        self::assertSame($old, $backup['scripts']);
        self::assertSame(0600, fileperms($this->temp->glob('rules/backups/*.json')[0]) & 0777);
        $again = $this->tool('create_rule')->call($this->approval($preview));
        self::assertSame($result->structured, $again->structured);
        self::assertCount(1, $this->sieve->puts);
        self::assertCount(1, $this->sieve->activations);
    }

    public function testFurtherRuleExtendsOnlyFingerprintVerifiedManagedSourceWithoutNestedIncludes(): void
    {
        $first = $this->prepare();
        $this->create->call($this->approval($first));
        $second = $this->prepare(['name' => 'Second rule']);
        self::assertStringContainsString('# rule:[Second rule]', $second['sieve']);
        self::assertSame(1, substr_count($second['sieve'], 'include :personal'));
        self::assertStringContainsString('# rule:[Newsletter]', $second['sieve']);
    }

    public function testBatchPreviewChecksAllRulesOnceAndOneApprovalActivatesThemInOrder(): void
    {
        $this->mailbox->folders[] = new FolderInfo('INBOX.Shops', '.', null, true);
        $result = $this->preview->call(['rules' => [
            ['name' => 'Newsletter A', 'header' => 'List-Id', 'value' => 'news.example.com', 'folder' => 'INBOX.News'],
            ['name' => 'Shop B', 'header' => 'List-Id', 'match' => 'is', 'value' => '<b.example.org>',
                'folder' => 'INBOX.Shops'],
        ]]);
        self::assertFalse($result->isError, $result->text);
        $preview = $result->structured;
        self::assertNotNull($preview);
        self::assertSame(2, $preview['rule_count']);
        self::assertArrayNotHasKey('name', $preview);
        self::assertSame('Shop B', $preview['rules'][1]['name']);
        self::assertIsString($preview['sieve']);
        self::assertLessThan(
            strpos($preview['sieve'], '# rule:[Shop B]'),
            strpos($preview['sieve'], '# rule:[Newsletter A]'),
        );
        self::assertStringContainsString('if header :is "List-Id" "<b.example.org>"', $preview['sieve']);
        self::assertSame(1, substr_count($preview['sieve'], 'include :personal'));
        self::assertCount(1, $this->sieve->checked);

        $created = $this->create->call($this->approval($preview));
        self::assertSame('applied', $created->structured['status'] ?? null);
        self::assertCount(1, $this->sieve->puts);
        self::assertSame($preview['sieve'], $this->sieve->scripts[$preview['candidate']]);
    }

    public function testBatchApprovalIsRefusedWhenOneTargetFolderDisappeared(): void
    {
        $this->mailbox->folders[] = new FolderInfo('INBOX.Shops', '.', null, true);
        $preview = $this->preview->call(['rules' => [
            ['name' => 'A', 'header' => 'List-Id', 'value' => 'a.example.com', 'folder' => 'INBOX.News'],
            ['name' => 'B', 'header' => 'List-Id', 'value' => 'b.example.com', 'folder' => 'INBOX.Shops'],
        ]])->structured;
        self::assertNotNull($preview);
        array_pop($this->mailbox->folders);

        try {
            $this->create->call($this->approval($preview));
            self::fail('Expected InvalidToolArguments.');
        } catch (InvalidToolArguments) {
            self::assertSame([], $this->sieve->puts);
            self::assertSame([], $this->sieve->activations);
        }
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidBatches')]
    public function testInvalidBatchesAreRejectedWithoutPreview(array $arguments): void
    {
        try {
            $this->preview->call($arguments);
            self::fail('Expected InvalidToolArguments.');
        } catch (InvalidToolArguments) {
            self::assertSame([], $this->sieve->checked);
            self::assertSame([], $this->temp->glob('rules/previews/*.json'));
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidBatches(): iterable
    {
        $rule = ['name' => 'A', 'header' => 'List-Id', 'value' => 'a.example.com', 'folder' => 'INBOX.News'];
        yield 'empty' => [['rules' => []]];
        yield 'not a list' => [['rules' => ['a' => $rule]]];
        yield 'too many' => [['rules' => array_map(
            static fn (int $i): array => ['name' => 'R' . $i] + $rule,
            range(1, RuleService::MAX_BATCH + 1),
        )]];
        yield 'mixed with single fields' => [['rules' => [$rule], 'name' => 'B']];
        yield 'duplicate names' => [['rules' => [$rule, ['value' => 'b.example.com'] + $rule]]];
        yield 'one invalid rule' => [['rules' => [$rule, ['name' => 'B', 'header' => 'X-Spam'] + $rule]]];
        yield 'one unknown folder' => [['rules' => [$rule, ['name' => 'B', 'folder' => 'Missing'] + $rule]]];
        yield 'unknown key in rule' => [['rules' => [['redirect' => 'x@example.org'] + $rule]]];
        yield 'rule not an object' => [['rules' => ['discard;']]];
    }

    public function testChangedServerStateRefusesAnyWrite(): void
    {
        $preview = $this->prepare();
        $this->sieve->scripts['roundcube'] = 'stop; # External editor changed this';
        $result = $this->create->call($this->approval($preview));
        self::assertSame('conflict', $result->structured['status'] ?? null);
        self::assertSame([], $this->sieve->puts);
        self::assertSame('roundcube', $this->sieve->active);
    }

    public function testRaceAfterInactivePutDoesNotActivateOrRemoveAnything(): void
    {
        $preview = $this->prepare();
        $this->sieve->afterPut = function (): void {
            $this->sieve->scripts['other'] = 'keep;';
            $this->sieve->active = 'other';
        };
        $result = $this->create->call($this->approval($preview));
        self::assertSame('conflict', $result->structured['status'] ?? null);
        self::assertSame('other', $this->sieve->active);
        self::assertSame([], $this->sieve->activations);
        self::assertArrayHasKey($preview['candidate'], $this->sieve->scripts);
        self::assertArrayHasKey('roundcube', $this->sieve->scripts);
    }

    public function testUncertainPutIsNotRetriedOrActivated(): void
    {
        $preview = $this->prepare();
        $this->sieve->failPut = true;
        $result = $this->create->call($this->approval($preview));
        self::assertSame('unknown', $result->structured['status'] ?? null);
        $this->create->call($this->approval($preview));
        self::assertCount(1, $this->sieve->puts);
        self::assertSame([], $this->sieve->activations);
    }

    public function testParallelGrantsShareAnAccountLockAndCannotActivateStalePreviews(): void
    {
        $first = $this->prepare();
        $otherPreview = $this->tool('preview_rule', 'other')->call($this->arguments())->structured;
        self::assertNotNull($otherPreview);
        $other = $this->tool('create_rule', 'other');
        $this->sieve->afterPut = function () use ($other, $otherPreview): void {
            self::assertTrue($other->call($this->approval($otherPreview))->isError);
        };
        self::assertSame('applied', $this->create->call($this->approval($first))->structured['status'] ?? null);
        self::assertSame('conflict', $other->call($this->approval($otherPreview))->structured['status'] ?? null);
        self::assertCount(1, $this->sieve->puts);
        self::assertCount(1, $this->sieve->activations);
    }

    public function testLostActivationReplyNeverCausesAnotherActivation(): void
    {
        $preview = $this->prepare();
        $this->sieve->failActivateAfterSuccess = true;
        $result = $this->create->call($this->approval($preview));
        self::assertSame('unknown', $result->structured['status'] ?? null);
        $this->create->call($this->approval($preview));
        self::assertCount(1, $this->sieve->activations);
    }

    public function testConfirmationAndLoginBindingAreRequired(): void
    {
        $preview = $this->prepare();
        self::assertTrue($this->tool('create_rule', 'other-grant')->call($this->approval($preview))->isError);
        self::assertSame([], $this->sieve->puts);
        $this->expectException(InvalidToolArguments::class);
        $this->create->call(['preview_id' => $preview['preview_id'], 'confirmation' => 'yes']);
    }

    public function testExpiredPreviewNeverWrites(): void
    {
        $preview = $this->prepare();
        $path = $this->temp->glob('rules/previews/*.json')[0];
        $record = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        $record['expires_at'] = time() - 1;
        file_put_contents($path, json_encode($record, JSON_THROW_ON_ERROR));
        self::assertSame('expired', $this->create->call($this->approval($preview))->structured['status'] ?? null);
        self::assertSame([], $this->sieve->puts);
    }

    public function testSyntaxFailureAndMissingExtensionsNeverCreatePreviewOrWrite(): void
    {
        $this->sieve->failCheck = true;
        self::assertTrue($this->preview->call($this->arguments())->isError);
        $this->sieve->failCheck = false;
        $this->sieve->extensions = ['fileinto'];
        self::assertTrue($this->preview->call($this->arguments())->isError);
        self::assertSame([], $this->sieve->puts);
        self::assertSame([], $this->temp->glob('rules/previews/*.json'));
    }

    public function testWithoutExistingActiveScriptNoIncludeIsRequired(): void
    {
        $this->sieve->active = null;
        $this->sieve->extensions = ['fileinto'];
        $preview = $this->prepare();
        self::assertStringNotContainsString('include', $preview['sieve']);
    }

    public function testFingerprintDoesNotDependOnScriptListOrder(): void
    {
        $a = new SieveSnapshot('a', ['a' => 'keep;', 'b' => 'stop;'], []);
        $b = new SieveSnapshot('a', ['b' => 'stop;', 'a' => 'keep;'], []);
        self::assertSame($a->fingerprint(), $b->fingerprint());
    }

    public function testExternalTopLevelReturnIsNotWrappedWithChangedSemantics(): void
    {
        $this->sieve->scripts['roundcube'] = 'require "include"; return;';
        $this->expectException(InvalidToolArguments::class);
        $this->preview->call($this->arguments());
    }

    public function testTrashTargetIsDeniedWithoutChangingScripts(): void
    {
        $this->mailbox->folders = [new FolderInfo('INBOX.Trash', '.', 'trash', true)];
        $this->expectException(InvalidToolArguments::class);
        $this->preview->call(array_replace($this->arguments(), ['folder' => 'INBOX.Trash']));
    }

    public function testRawSieveInputAndChangingAnApprovedRuleAreRejected(): void
    {
        $preview = $this->prepare();
        $this->expectException(InvalidToolArguments::class);
        $this->create->call($this->approval($preview) + ['source' => 'discard;']);
    }

    public function testRulesAreDisabledByDefaultAndAuditContainsNoMatchingValues(): void
    {
        foreach (['list_rules', 'preview_rule', 'create_rule'] as $name) {
            self::assertFalse((new ToolPolicy())->isEnabled($name));
        }
        self::assertSame(['operation' => 'preview_rule'], $this->preview->auditArguments($this->arguments()));
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('invalidArguments')]
    public function testInvalidConditionsAndActionsAreRejected(array $change): void
    {
        $this->expectException(InvalidToolArguments::class);
        $this->preview->call(array_replace($this->arguments(), $change));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidArguments(): iterable
    {
        yield 'newline injection' => [['value' => "bad\r\ndiscard;"]];
        yield 'empty match' => [['value' => '']];
        yield 'regex unsupported' => [['match' => 'regex']];
        yield 'unsupported header' => [['header' => 'X-Unsupported']];
        yield 'unknown folder' => [['folder' => 'Missing']];
        yield 'raw script' => [['sieve' => 'discard;']];
        yield 'forwarding' => [['redirect' => 'external@example.org']];
        yield 'invalid name' => [['name' => 'bad]name']];
    }

    /** @param array<string, mixed> $change
     * @return array{sieve: string, candidate: string, preview_id: string, confirmation: string}
     */
    private function prepare(array $change = []): array
    {
        $result = $this->preview->call(array_replace($this->arguments(), $change));
        self::assertFalse($result->isError, $result->text);
        self::assertNotNull($result->structured);
        self::assertIsString($result->structured['sieve']);
        self::assertIsString($result->structured['candidate']);
        self::assertIsString($result->structured['preview_id']);
        self::assertIsString($result->structured['confirmation']);

        return $result->structured;
    }

    /** @return array<string, mixed> */
    private function arguments(): array
    {
        return ['name' => 'Newsletter', 'header' => 'Subject', 'value' => 'News', 'folder' => 'INBOX.News'];
    }

    /** @param array<string, mixed> $preview
     * @return array<string, mixed>
     */
    private function approval(array $preview): array
    {
        return ['preview_id' => $preview['preview_id'], 'confirmation' => $preview['confirmation']];
    }

    private function tool(string $name, string $owner = 'grant'): RulesTool
    {
        return new RulesTool(new RuleService(
            $this->sieve,
            $this->mailbox,
            new MailPolicy(),
            new RuleStorage($this->temp->path . '/rules'),
            $owner,
            'test@example.com',
        ), $name);
    }
}
