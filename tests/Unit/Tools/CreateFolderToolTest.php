<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageSummary;
use Cartwright\ImapMcp\Mail\Sieve\RuleService;
use Cartwright\ImapMcp\Mail\Sieve\RuleStorage;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Policy\ToolPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\FakeSieve;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use Cartwright\ImapMcp\Tools\CreateFolderTool;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\MoveEmailTool;
use Cartwright\ImapMcp\Tools\RulesTool;
use Cartwright\ImapMcp\Tools\SearchEmailsTool;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreateFolderTool::class)]
final class CreateFolderToolTest extends TestCase
{
    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        $this->mailbox = new FakeMailbox();
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo('INBOX.News', '.', null, true),
            new FolderInfo('INBOX.Archiv', '.', null, false),
        ];
    }

    public function testCreatesTheFolderAndVerifiesIt(): void
    {
        $result = $this->tool()->call(['folder' => 'INBOX.Streaming'])->toArray();

        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame(
            ['folder' => 'INBOX.Streaming', 'created' => true, 'selectable' => true, 'delimiter' => '.'],
            $result['structuredContent'],
        );
        self::assertSame(['INBOX.Streaming'], $this->mailbox->created);
    }

    public function testCreatesBelowAnExistingSubfolderAndBelowANonSelectableParent(): void
    {
        self::assertTrue($this->tool()->call(['folder' => 'INBOX.News.Shops'])->structured['created'] ?? false);
        self::assertTrue($this->tool()->call(['folder' => 'INBOX.Archiv.2026'])->structured['created'] ?? false);
        self::assertSame(['INBOX.News.Shops', 'INBOX.Archiv.2026'], $this->mailbox->created);
    }

    public function testExistingFolderIsAnIdempotentSuccessWithoutCreate(): void
    {
        $first = $this->tool()->call(['folder' => 'INBOX.Streaming'])->structured;
        $again = $this->tool()->call(['folder' => 'INBOX.Streaming'])->structured;
        $existing = $this->tool()->call(['folder' => 'INBOX.Archiv'])->structured;

        self::assertTrue($first['created'] ?? null);
        self::assertSame(
            ['folder' => 'INBOX.Streaming', 'created' => false, 'selectable' => true, 'delimiter' => '.'],
            $again,
        );
        self::assertSame(['created' => false, 'selectable' => false], [
            'created' => $existing['created'] ?? null,
            'selectable' => $existing['selectable'] ?? null,
        ]);
        self::assertSame(['INBOX.Streaming'], $this->mailbox->created, 'CREATE only once');
    }

    public function testAConcurrentCreateCountsAsExisting(): void
    {
        // The folder appears between our listing and CREATE: the server answers NO, the new listing shows it.
        $this->mailbox->createRaces = true;
        $tool = $this->tool();

        $result = $tool->call(['folder' => 'INBOX.Streaming'])->structured;

        self::assertFalse($result['created'] ?? true);
    }

    public function testServerErrorsAndUnverifiedCreatesAreToolErrors(): void
    {
        $this->mailbox->createIsNoop = true;
        $unverified = $this->tool()->call(['folder' => 'INBOX.Streaming'])->toArray();
        self::assertTrue($unverified['isError']);
        self::assertStringContainsString('not listed', json_encode($unverified, JSON_THROW_ON_ERROR));

        $this->mailbox->failWith = MailException::unavailable();
        self::assertTrue($this->tool()->call(['folder' => 'INBOX.Other'])->toArray()['isError']);
    }

    public function testParentMustExistAndIsNeverCreated(): void
    {
        $result = $this->tool()->call(['folder' => 'INBOX.Missing.Child'])->toArray();

        self::assertTrue($result['isError']);
        self::assertStringContainsString("'INBOX.Missing' does not exist", json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->mailbox->created);
    }

    public function testTheServersDelimiterIsUsed(): void
    {
        $this->mailbox->folders = [new FolderInfo('INBOX', '/', 'inbox', true)];

        self::assertTrue($this->tool()->call(['folder' => 'INBOX/Streaming'])->structured['created'] ?? false);
        $this->expectException(InvalidToolArguments::class);
        $this->tool()->call(['folder' => 'INBOX.Streaming']);
    }

    public function testServersWithoutHierarchyBelowInboxAreRefused(): void
    {
        $this->mailbox->folders = [new FolderInfo('INBOX', null, 'inbox', true)];

        self::assertTrue($this->tool()->call(['folder' => 'INBOX.Streaming'])->toArray()['isError']);
        self::assertSame([], $this->mailbox->created);
    }

    public function testCaseVariantOfAnExistingFolderIsRefused(): void
    {
        $result = $this->tool()->call(['folder' => 'INBOX.news'])->toArray();

        self::assertTrue($result['isError']);
        self::assertSame([], $this->mailbox->created);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidNames(): iterable
    {
        yield 'missing' => [null];
        yield 'not a string' => [42];
        yield 'empty' => [''];
        yield 'inbox itself' => ['INBOX'];
        yield 'top level' => ['Streaming'];
        yield 'other case inbox' => ['inbox.Streaming'];
        yield 'other namespace' => ['#shared.Streaming'];
        yield 'empty segment' => ['INBOX..Streaming'];
        yield 'trailing delimiter' => ['INBOX.Streaming.'];
        yield 'leading space' => ['INBOX. Streaming'];
        yield 'trailing space' => ['INBOX.Streaming '];
        yield 'wildcard star' => ['INBOX.Stream*'];
        yield 'wildcard percent' => ['INBOX.Stream%'];
        yield 'quote' => ['INBOX.Stream"ing'];
        yield 'backslash' => ['INBOX.Stream\\ing'];
        yield 'slash' => ['INBOX.Stream/ing'];
        yield 'newline' => ["INBOX.Stream\ning"];
        yield 'nul' => ["INBOX.Stream\0ing"];
        yield 'delete char' => ["INBOX.Stream\x7Fing"];
        yield 'zero width space' => ["INBOX.Stream\u{200B}ing"];
        yield 'bidi override' => ["INBOX.Stream\u{202E}ing"];
        yield 'too long' => ['INBOX.' . str_repeat('a', 250)];
        yield 'too deep' => ['INBOX' . str_repeat('.a', CreateFolderTool::MAX_DEPTH + 1)];
    }

    #[DataProvider('invalidNames')]
    public function testInvalidNamesAreRejectedWithoutCreate(mixed $folder): void
    {
        try {
            $this->tool()->call($folder === null ? [] : ['folder' => $folder]);
            self::fail('Expected InvalidToolArguments.');
        } catch (InvalidToolArguments) {
            self::assertSame([], $this->mailbox->created);
        }
    }

    public function testUnknownArgumentsAreRejected(): void
    {
        $this->expectException(InvalidToolArguments::class);
        $this->tool()->call(['folder' => 'INBOX.Streaming', 'subscribe' => true]);
    }

    public function testFolderOutsideThePolicyIsRefused(): void
    {
        $tool = $this->tool(new MailPolicy(allowedFolders: ['INBOX', 'INBOX.News']));

        $result = $tool->call(['folder' => 'INBOX.Streaming'])->toArray();

        self::assertTrue($result['isError']);
        self::assertStringContainsString('not allowed', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->mailbox->created);
    }

    public function testDisabledByDefaultSoItIsNeitherListedNorCallable(): void
    {
        self::assertFalse((new ToolPolicy())->isEnabled('create_folder'));
        self::assertSame([], (new ToolPolicy())->filter([$this->tool()]));
        self::assertCount(1, (new ToolPolicy(['create_folder' => true]))->filter([$this->tool()]));
    }

    public function testDefinitionAndAudit(): void
    {
        $tool = $this->tool();
        $definition = $tool->definition();

        self::assertSame('create_folder', $tool->name());
        self::assertSame(['folder'], $definition['inputSchema']['required']);
        self::assertFalse($definition['annotations']['readOnlyHint']);
        self::assertFalse($definition['annotations']['destructiveHint']);
        self::assertTrue($definition['annotations']['idempotentHint']);
        self::assertSame(['folder' => 'INBOX.Streaming'], $tool->auditArguments(['folder' => 'INBOX.Streaming']));
        $result = $tool->call(['folder' => 'INBOX.Streaming']);
        self::assertSame(['created' => true], $result->audit);
    }

    public function testTheNewFolderWorksWithSearchMoveAndRulePreview(): void
    {
        $this->mailbox->summaries['INBOX'][11] = new MessageSummary(11, null, [], [], 'x', false, false, false, 1, '');
        self::assertTrue($this->tool()->call(['folder' => 'INBOX.Streaming'])->structured['created'] ?? false);
        $policy = new MailPolicy();

        $search = new SearchEmailsTool($this->mailbox, $policy, new DateTimeZone('UTC'), Deadline::in(25));
        $found = $search->call(['folder' => 'INBOX.Streaming'])->toArray();
        self::assertFalse($found['isError'] ?? false);
        self::assertSame(0, $found['structuredContent']['total']);

        $move = (new MoveEmailTool($this->mailbox, $policy))->call([
            'uids' => [11], 'uidvalidity' => 100, 'to_folder' => 'INBOX.Streaming',
        ])->toArray();
        self::assertFalse($move['isError'] ?? false, json_encode($move, JSON_THROW_ON_ERROR));
        self::assertSame([11], $move['structuredContent']['moved']);

        $temp = new TempDirectory();
        try {
            $rules = new RuleService(
                new FakeSieve(),
                $this->mailbox,
                $policy,
                new RuleStorage($temp->path . '/rules'),
                'grant',
                'test@example.com',
            );
            $preview = (new RulesTool($rules, 'preview_rule'))->call([
                'name' => 'Streaming', 'header' => 'List-Id', 'value' => 'stream.example.com',
                'folder' => 'INBOX.Streaming',
            ]);
            self::assertFalse($preview->isError, $preview->text);
            $sieve = (string) ($preview->structured['sieve'] ?? '');
            self::assertStringContainsString('fileinto "INBOX.Streaming";', $sieve);
        } finally {
            $temp->remove();
        }
    }

    private function tool(?MailPolicy $policy = null): CreateFolderTool
    {
        return new CreateFolderTool($this->mailbox, $policy ?? new MailPolicy());
    }
}
