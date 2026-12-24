<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageSummary;
use Cartwright\ImapMcp\Mail\MoveResult;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\MoveEmailTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MoveEmailTool::class)]
#[CoversClass(MoveResult::class)]
#[CoversClass(MailException::class)]
final class MoveEmailToolTest extends TestCase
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

    public function testMovesTheGivenEmailsAndReportsMissingOnes(): void
    {
        $result = $this->tool()->call([
            'folder' => 'INBOX',
            'uids' => [11, 13, 99],
            'uidvalidity' => 100,
            'to_folder' => 'INBOX.News',
        ])->toArray();

        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
        $structured = $result['structuredContent'];
        self::assertSame(2, $structured['moved_count']);
        self::assertSame([11, 13], $structured['moved']);
        self::assertSame([99], $structured['not_found']);
        self::assertSame([['uid' => 11, 'new_uid' => 500], ['uid' => 13, 'new_uid' => 501]], $structured['new_uids']);
        self::assertSame(
            [['folder' => 'INBOX', 'uids' => [11, 13, 99], 'toFolder' => 'INBOX.News', 'uidValidity' => 100]],
            $this->mailbox->moves,
        );
        self::assertSame([12], array_keys($this->mailbox->summaries['INBOX']));
    }

    public function testTrashIsRefusedByDefaultButCanBeAllowed(): void
    {
        $arguments = ['uids' => [11], 'uidvalidity' => 100, 'to_folder' => 'INBOX.Trash'];

        $refused = $this->tool()->call($arguments)->toArray();
        self::assertTrue($refused['isError']);
        self::assertSame([], $this->mailbox->moves);

        $allowed = $this->tool(new MailPolicy(denyMoveToTrash: false))->call($arguments)->toArray();
        self::assertFalse($allowed['isError'] ?? false);
    }

    public function testTrashIsRecognisedByNameWithoutSpecialUse(): void
    {
        $this->mailbox->folders[] = new FolderInfo('INBOX.Papierkorb', '.', null, true);
        $this->mailbox->uidValidity['INBOX.Papierkorb'] = 400;

        $result = $this->tool()->call(['uids' => [11], 'uidvalidity' => 100, 'to_folder' => 'INBOX.Papierkorb']);

        self::assertTrue($result->toArray()['isError']);
    }

    public function testAChangedUidValidityMovesNothing(): void
    {
        $result = $this->tool()->call(['uids' => [11], 'uidvalidity' => 99, 'to_folder' => 'INBOX.News'])->toArray();

        self::assertTrue($result['isError']);
        self::assertStringContainsString('search_emails again', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([11, 12, 13], array_keys($this->mailbox->summaries['INBOX']));
    }

    public function testUnknownSameOrDisallowedFoldersAreRefused(): void
    {
        $base = ['uids' => [11], 'uidvalidity' => 100];

        self::assertTrue($this->tool()->call($base + ['to_folder' => 'Nope'])->toArray()['isError']);
        self::assertTrue($this->tool()->call($base + ['to_folder' => 'INBOX'])->toArray()['isError']);
        $limited = $this->tool(new MailPolicy(allowedFolders: ['INBOX']));
        self::assertTrue($limited->call($base + ['to_folder' => 'INBOX.News'])->toArray()['isError']);
        self::assertSame([], $this->mailbox->moves);
    }

    public function testServersWithoutMoveAreRefusedInsteadOfExpunging(): void
    {
        $this->mailbox->moveSupported = false;

        $result = $this->tool()->call(['uids' => [11], 'uidvalidity' => 100, 'to_folder' => 'INBOX.News'])->toArray();

        self::assertTrue($result['isError']);
        self::assertStringContainsString('IMAP MOVE', json_encode($result, JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'no uids' => [['uidvalidity' => 100, 'to_folder' => 'INBOX.News']];
        yield 'empty uids' => [['uids' => [], 'uidvalidity' => 100, 'to_folder' => 'INBOX.News']];
        yield 'too many' => [['uids' => range(1, 51), 'uidvalidity' => 100, 'to_folder' => 'INBOX.News']];
        yield 'duplicates' => [['uids' => [11, 11], 'uidvalidity' => 100, 'to_folder' => 'INBOX.News']];
        yield 'not integers' => [['uids' => ['11'], 'uidvalidity' => 100, 'to_folder' => 'INBOX.News']];
        yield 'no uidvalidity' => [['uids' => [11], 'to_folder' => 'INBOX.News']];
        yield 'no destination' => [['uids' => [11], 'uidvalidity' => 100]];
        yield 'unknown argument' => [['uids' => [11], 'uidvalidity' => 100, 'to_folder' => 'X', 'expunge' => true]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalid')]
    public function testInvalidArgumentsAreRejected(array $arguments): void
    {
        $this->expectException(InvalidToolArguments::class);
        $this->tool()->call($arguments);
    }

    public function testDefinitionAndAuditNeverIncludeContent(): void
    {
        $tool = $this->tool();
        $definition = $tool->definition();

        self::assertSame('move_email', $tool->name());
        self::assertFalse($definition['annotations']['readOnlyHint']);
        self::assertFalse($definition['annotations']['destructiveHint']);
        self::assertSame(50, $definition['inputSchema']['properties']['uids']['maxItems']);
        self::assertSame(
            ['folder' => 'INBOX', 'to_folder' => 'INBOX.News', 'uid_count' => 2],
            $tool->auditArguments(['uids' => [1, 2], 'to_folder' => 'INBOX.News']),
        );
    }

    private function tool(?MailPolicy $policy = null): MoveEmailTool
    {
        return new MoveEmailTool($this->mailbox, $policy ?? new MailPolicy());
    }
}
