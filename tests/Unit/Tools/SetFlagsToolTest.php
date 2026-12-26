<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Mail\FlagResult;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageSummary;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Policy\ToolPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\MoveEmailTool;
use Cartwright\ImapMcp\Tools\SetFlagsTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SetFlagsTool::class)]
#[CoversClass(FlagResult::class)]
final class SetFlagsToolTest extends TestCase
{
    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        $this->mailbox = new FakeMailbox();
        $this->mailbox->uidValidity = ['INBOX' => 100, 'INBOX.News' => 200];
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo('INBOX.News', '.', null, true),
        ];
        foreach ([11, 12] as $uid) {
            $this->mailbox->summaries['INBOX'][$uid]
                = new MessageSummary($uid, null, [], [], 'x', false, false, false, 1, '');
        }
    }

    public function testAddsAndRemovesOnlyTheGivenFlags(): void
    {
        $result = $this->tool()->call([
            'uids' => [11, 12, 99], 'uidvalidity' => 100, 'seen' => true, 'flagged' => false,
        ])->toArray();

        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([
            'folder' => 'INBOX',
            'uidvalidity' => 100,
            'updated' => [11, 12],
            'not_found' => [99],
            'set' => ['seen' => true, 'flagged' => false],
        ], $result['structuredContent']);
        self::assertSame([[
            'folder' => 'INBOX', 'uids' => [11, 12, 99], 'uidValidity' => 100,
            'add' => ['\\Seen'], 'remove' => ['\\Flagged'],
        ]], $this->mailbox->flagCalls);
    }

    public function testAnsweredAndUnread(): void
    {
        $this->tool()->call(['uids' => [11], 'uidvalidity' => 100, 'answered' => true, 'seen' => false]);

        self::assertSame(['\\Answered'], $this->mailbox->flagCalls[0]['add']);
        self::assertSame(['\\Seen'], $this->mailbox->flagCalls[0]['remove']);
    }

    public function testServerErrorsAndPolicy(): void
    {
        $changed = $this->tool()->call(['uids' => [11], 'uidvalidity' => 101, 'seen' => true])->toArray();
        self::assertTrue($changed['isError']);

        $outside = $this->tool(new MailPolicy(allowedFolders: ['INBOX.News']))
            ->call(['uids' => [11], 'uidvalidity' => 100, 'seen' => true])->toArray();
        self::assertTrue($outside['isError']);
        self::assertSame([], $this->mailbox->flagCalls);

        $this->mailbox->failWith = MailException::unavailable();
        self::assertTrue(
            $this->tool()->call(['uids' => [11], 'uidvalidity' => 100, 'seen' => true])->toArray()['isError'],
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'no flag' => [['uids' => [11], 'uidvalidity' => 100]];
        yield 'flag not bool' => [['uids' => [11], 'uidvalidity' => 100, 'seen' => 'yes']];
        yield 'deleted' => [['uids' => [11], 'uidvalidity' => 100, 'deleted' => true]];
        yield 'draft' => [['uids' => [11], 'uidvalidity' => 100, 'draft' => false]];
        yield 'raw flags' => [['uids' => [11], 'uidvalidity' => 100, 'flags' => ['\\Deleted']]];
        yield 'no uids' => [['uidvalidity' => 100, 'seen' => true]];
        yield 'no uidvalidity' => [['uids' => [11], 'seen' => true]];
        yield 'too many uids' => [[
            'uids' => range(1, MoveEmailTool::MAX_UIDS + 1), 'uidvalidity' => 100, 'seen' => true,
        ]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsChangeNothing(array $arguments): void
    {
        try {
            $this->tool()->call($arguments);
            self::fail('Expected InvalidToolArguments.');
        } catch (InvalidToolArguments) {
            self::assertSame([], $this->mailbox->flagCalls);
        }
    }

    public function testDisabledByDefaultAndDefinition(): void
    {
        $tool = $this->tool();
        self::assertFalse((new ToolPolicy())->isEnabled('set_flags'));
        self::assertSame([], (new ToolPolicy())->filter([$tool]));

        $definition = $tool->definition();
        self::assertSame('set_flags', $tool->name());
        self::assertSame(['uids', 'uidvalidity'], $definition['inputSchema']['required']);
        self::assertSame(
            ['folder', 'uids', 'uidvalidity', 'seen', 'flagged', 'answered'],
            array_keys($definition['inputSchema']['properties']),
        );
        self::assertFalse($definition['annotations']['destructiveHint']);
        self::assertSame(
            ['folder' => 'INBOX', 'uid_count' => 1, 'seen' => true],
            $tool->auditArguments(['uids' => [11], 'uidvalidity' => 100, 'seen' => true]),
        );
    }

    private function tool(?MailPolicy $policy = null): SetFlagsTool
    {
        return new SetFlagsTool($this->mailbox, $policy ?? new MailPolicy());
    }
}
