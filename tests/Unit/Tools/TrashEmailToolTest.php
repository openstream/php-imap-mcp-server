<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageSummary;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Policy\ToolPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\MoveEmailTool;
use Cartwright\ImapMcp\Tools\TrashEmailTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TrashEmailTool::class)]
final class TrashEmailToolTest extends TestCase
{
    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        $this->mailbox = new FakeMailbox();
        $this->mailbox->uidValidity = ['INBOX' => 100, 'INBOX.News' => 200, 'INBOX.Trash' => 300];
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo('INBOX.News', '.', null, true),
            new FolderInfo('INBOX.Trash', '.', 'trash', true),
        ];
        foreach ([11, 12, 13] as $uid) {
            $this->mailbox->summaries['INBOX'][$uid]
                = new MessageSummary($uid, null, [], [], 'x', false, false, false, 1, '');
        }
    }

    public function testMovesTheEmailsToTheTrashWithUidMove(): void
    {
        $result = $this->tool()->call(['uids' => [11, 13, 99], 'uidvalidity' => 100])->toArray();

        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([
            'folder' => 'INBOX',
            'trash_folder' => 'INBOX.Trash',
            'uidvalidity' => 100,
            'moved_count' => 2,
            'moved' => [11, 13],
            'not_found' => [99],
            'new_uids' => [['uid' => 11, 'new_uid' => 500], ['uid' => 13, 'new_uid' => 501]],
        ], $result['structuredContent']);
        self::assertSame(
            [['folder' => 'INBOX', 'uids' => [11, 13, 99], 'toFolder' => 'INBOX.Trash', 'uidValidity' => 100]],
            $this->mailbox->moves,
        );
    }

    public function testWorksEvenThoughMoveEmailMayNotMoveToTheTrash(): void
    {
        self::assertTrue((new MailPolicy())->denyMoveToTrash);
        $move = (new MoveEmailTool($this->mailbox, new MailPolicy()))
            ->call(['uids' => [11], 'uidvalidity' => 100, 'to_folder' => 'INBOX.Trash'])->toArray();
        self::assertTrue($move['isError']);

        $trash = $this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->toArray();
        self::assertFalse($trash['isError'] ?? false);
    }

    public function testTheTrashIsFoundByNameWithoutSpecialUse(): void
    {
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo('INBOX.Papierkorb', '.', null, true),
        ];
        $this->mailbox->uidValidity['INBOX.Papierkorb'] = 400;

        $result = $this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->structured;

        self::assertSame('INBOX.Papierkorb', $result['trash_folder'] ?? null);
    }

    public function testAMarkedTrashWinsOverAFolderThatIsOnlyNamedLikeOne(): void
    {
        $this->mailbox->folders[] = new FolderInfo('INBOX.Papierkorb', '.', null, true);

        $result = $this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->structured;

        self::assertSame('INBOX.Trash', $result['trash_folder'] ?? null);
    }

    public function testNoOrSeveralTrashFoldersAreRefusedWithoutMoving(): void
    {
        $this->mailbox->folders = [new FolderInfo('INBOX', '.', 'inbox', true)];
        $none = $this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->toArray();
        self::assertTrue($none['isError']);
        self::assertStringContainsString('no trash folder', json_encode($none, JSON_THROW_ON_ERROR));

        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo('INBOX.Trash', '.', 'trash', true),
            new FolderInfo('INBOX.Deleted Messages', '.', 'trash', true),
        ];
        $several = $this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->toArray();
        self::assertTrue($several['isError']);
        self::assertStringContainsString('More than one', json_encode($several, JSON_THROW_ON_ERROR));

        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo('INBOX.Trash', '.', 'trash', false),
        ];
        self::assertTrue($this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->toArray()['isError']);

        self::assertSame([], $this->mailbox->moves);
    }

    public function testTheConfiguredTrashFolderResolvesSeveralCandidates(): void
    {
        $this->mailbox->folders[] = new FolderInfo('INBOX.Deleted Messages', '.', 'trash', true);
        $this->mailbox->uidValidity['INBOX.Deleted Messages'] = 400;
        self::assertTrue($this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->toArray()['isError']);

        $result = $this->tool(new MailPolicy(trashFolder: 'INBOX.Deleted Messages'))
            ->call(['uids' => [11], 'uidvalidity' => 100])->structured;

        self::assertSame('INBOX.Deleted Messages', $result['trash_folder'] ?? null);
        self::assertSame('INBOX.Deleted Messages', $this->mailbox->moves[0]['toFolder']);
    }

    public function testAMissingConfiguredTrashFolderIsRefusedWithoutFallback(): void
    {
        $result = $this->tool(new MailPolicy(trashFolder: 'INBOX.Papierkorb'))
            ->call(['uids' => [11], 'uidvalidity' => 100])->toArray();

        self::assertTrue($result['isError']);
        $text = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertStringContainsString("'INBOX.Papierkorb' does not exist", $text);
        self::assertSame([], $this->mailbox->moves, 'no fallback to the detected INBOX.Trash');
    }

    public function testEmailsAlreadyInTheTrashAreRefused(): void
    {
        $result = $this->tool()->call(['folder' => 'INBOX.Trash', 'uids' => [1], 'uidvalidity' => 300])->toArray();

        self::assertTrue($result['isError']);
        self::assertStringContainsString('already in the trash', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->mailbox->moves);
    }

    public function testFoldersOutsideThePolicyAreRefused(): void
    {
        $source = $this->tool(new MailPolicy(allowedFolders: ['INBOX.News', 'INBOX.Trash']))
            ->call(['uids' => [11], 'uidvalidity' => 100])->toArray();
        self::assertTrue($source['isError']);

        $trash = $this->tool(new MailPolicy(allowedFolders: ['INBOX']))
            ->call(['uids' => [11], 'uidvalidity' => 100])->toArray();
        self::assertTrue($trash['isError']);
        self::assertStringContainsString('trash folder', json_encode($trash, JSON_THROW_ON_ERROR));

        self::assertSame([], $this->mailbox->moves);
    }

    public function testServerErrorsAreToolErrors(): void
    {
        $changed = $this->tool()->call(['uids' => [11], 'uidvalidity' => 101])->toArray();
        self::assertTrue($changed['isError']);

        $this->mailbox->moveSupported = false;
        $unsupported = $this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->toArray();
        self::assertTrue($unsupported['isError']);
        self::assertSame([], $this->mailbox->moves);

        $this->mailbox->failWith = MailException::unavailable();
        self::assertTrue($this->tool()->call(['uids' => [11], 'uidvalidity' => 100])->toArray()['isError']);
        self::assertCount(3, $this->mailbox->summaries['INBOX'], 'nothing moved');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'no uids' => [['uidvalidity' => 100]];
        yield 'no uidvalidity' => [['uids' => [11]]];
        yield 'empty uids' => [['uids' => [], 'uidvalidity' => 100]];
        yield 'too many uids' => [['uids' => range(1, MoveEmailTool::MAX_UIDS + 1), 'uidvalidity' => 100]];
        yield 'duplicate uids' => [['uids' => [11, 11], 'uidvalidity' => 100]];
        yield 'zero uid' => [['uids' => [0], 'uidvalidity' => 100]];
        yield 'string uid' => [['uids' => ['11'], 'uidvalidity' => 100]];
        yield 'target folder' => [['uids' => [11], 'uidvalidity' => 100, 'to_folder' => 'INBOX.News']];
        yield 'expunge' => [['uids' => [11], 'uidvalidity' => 100, 'expunge' => true]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreRejectedWithoutMoving(array $arguments): void
    {
        try {
            $this->tool()->call($arguments);
            self::fail('Expected InvalidToolArguments.');
        } catch (InvalidToolArguments) {
            self::assertSame([], $this->mailbox->moves);
        }
    }

    public function testDisabledByDefault(): void
    {
        self::assertFalse((new ToolPolicy())->isEnabled('trash_email'));
        self::assertSame([], (new ToolPolicy())->filter([$this->tool()]));
        self::assertCount(1, (new ToolPolicy(['trash_email' => true]))->filter([$this->tool()]));
    }

    public function testDefinitionAndAudit(): void
    {
        $tool = $this->tool();
        $definition = $tool->definition();

        self::assertSame('trash_email', $tool->name());
        self::assertSame(['uids', 'uidvalidity'], $definition['inputSchema']['required']);
        self::assertArrayNotHasKey('to_folder', $definition['inputSchema']['properties']);
        self::assertTrue($definition['annotations']['destructiveHint']);
        self::assertFalse($definition['annotations']['readOnlyHint']);
        self::assertSame(
            ['folder' => 'INBOX', 'uid_count' => 2],
            $tool->auditArguments(['uids' => [11, 12], 'uidvalidity' => 100]),
        );
        $result = $tool->call(['uids' => [11, 99], 'uidvalidity' => 100]);
        self::assertSame(['moved_count' => 1, 'not_found_count' => 1], $result->audit);
    }

    private function tool(?MailPolicy $policy = null): TrashEmailTool
    {
        return new TrashEmailTool($this->mailbox, $policy ?? new MailPolicy());
    }
}
