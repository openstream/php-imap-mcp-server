<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Address;
use Cartwright\ImapMcp\Mail\AttachmentContent;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageDetail;
use Cartwright\ImapMcp\Mail\Mime\DraftBuilder;
use Cartwright\ImapMcp\Mail\Mime\HeaderBlock;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\MailFixtures;
use Cartwright\ImapMcp\Tools\Arguments;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\MailOutput;
use Cartwright\ImapMcp\Tools\SaveDraftTool;
use Cartwright\ImapMcp\Tools\ToolResult;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SaveDraftTool::class)]
#[CoversClass(Arguments::class)]
#[CoversClass(DraftBuilder::class)]
#[CoversClass(MailOutput::class)]
#[CoversClass(ToolResult::class)]
final class SaveDraftToolTest extends TestCase
{
    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        $this->mailbox = new FakeMailbox();
        $this->mailbox->uidValidity['Drafts'] = 300;
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo('Drafts', '.', 'drafts', true),
        ];
    }

    public function testNewDraftIsSavedToTheDetectedDraftsFolder(): void
    {
        $out = $this->structured($this->tool()->call([
            'to' => ['佐藤 花子 <hanako@example.com>'],
            'cc' => ['boss@example.com'],
            'subject' => '来週の打ち合わせ',
            'body' => "佐藤様\n\n来週の打ち合わせの件です。",
        ]));

        self::assertSame('Drafts', $out['folder']);
        self::assertSame(42, $out['uid']);
        self::assertSame('山田 太郎 <test@example.com>', $out['from']);
        self::assertSame(['佐藤 花子 <hanako@example.com>'], $out['to']);
        self::assertSame(['boss@example.com'], $out['cc']);
        self::assertNull($out['in_reply_to']);
        self::assertStringContainsString('Nothing was sent', $out['note']);

        $appended = $this->mailbox->appended[0];
        self::assertSame('Drafts', $appended['folder']);
        self::assertSame($out['message_id'], $appended['messageId']);
        $headers = new HeaderBlock(explode("\r\n\r\n", $appended['message'], 2)[0]);
        self::assertSame('来週の打ち合わせ', $headers->text('Subject'));
    }

    public function testConfiguredDraftsFolderWins(): void
    {
        $this->mailbox->uidValidity['INBOX.Drafts'] = 301;

        $out = $this->structured($this->tool('INBOX.Drafts')->call(['to' => ['a@example.com'], 'body' => 'x']));

        self::assertSame('INBOX.Drafts', $out['folder']);
    }

    public function testReplyIsThreadedAndDefaultsToTheSenderAndRe(): void
    {
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7);

        $out = $this->structured($this->tool()->call([
            'in_reply_to_uid' => 7,
            'in_reply_to_uidvalidity' => 100,
            'body' => '承知しました。',
        ]));

        self::assertSame(['佐藤 花子 <hanako@example.com>'], $out['to']);
        self::assertSame('Re: 打ち合わせの日程について', $out['subject']);
        self::assertSame('msg-1@example.com', $out['in_reply_to']);
        self::assertSame(['root-0@example.com', 'msg-1@example.com'], $out['references']);
        self::assertSame(1, $this->mailbox->messageCalls[0]['maxChars'], 'only the headers are needed');
        self::assertFalse($this->mailbox->messageCalls[0]['markSeen']);
        self::assertSame(100, $this->mailbox->messageCalls[0]['uidValidity']);

        $headers = new HeaderBlock(explode("\r\n\r\n", $this->mailbox->appended[0]['message'], 2)[0]);
        self::assertSame(['msg-1@example.com'], $headers->messageIds('In-Reply-To'));
        self::assertSame(['root-0@example.com', 'msg-1@example.com'], $headers->messageIds('References'));
    }

    public function testReplyPrefersReplyToAndDoesNotDoubleRe(): void
    {
        $original = MailFixtures::detail(7);
        $this->mailbox->details['INBOX'][7] = new MessageDetail(
            7,
            100,
            $original->date,
            $original->from,
            $original->to,
            [],
            [new Address('support@example.com', 'サポート')],
            'Re：お問い合わせ',
            null,
            null,
            [],
            true,
            false,
            '',
            MessageDetail::FORMAT_TEXT,
            false,
            [],
        );

        $out = $this->structured($this->tool()->call(['in_reply_to_uid' => 7, 'subject' => null, 'body' => 'x']));

        self::assertSame(['サポート <support@example.com>'], $out['to']);
        self::assertSame('Re：お問い合わせ', $out['subject']);
        self::assertNull($out['in_reply_to'], 'no Message-ID in the original');
        self::assertSame([], $out['references']);
    }

    public function testWithoutQuoteTheDraftHasOnlyTheCallersBody(): void
    {
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7, '元の本文');

        $out = $this->structured($this->tool()->call(['in_reply_to_uid' => 7, 'quote' => 'none', 'body' => '了解']));

        self::assertFalse($out['quoted']);
        self::assertSame('none', $out['quote']);
        self::assertFalse($out['quote_truncated']);
        self::assertSame('了解', $this->appendedBody());
        self::assertSame(1, $this->mailbox->messageCalls[0]['maxChars']);
    }

    public function testFullQuoteAppendsTheOriginalBodyVerbatim(): void
    {
        $original = "佐藤です。（ご確認ください）😀\n\n> 山田様\n> 先日の件";
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7, $original);

        $result = $this->tool()->call(['in_reply_to_uid' => 7, 'quote' => 'full', 'body' => '承知しました。']);
        $out = $this->structured($result);

        self::assertTrue($out['quoted']);
        self::assertSame('full', $out['quote']);
        self::assertFalse($out['quote_truncated']);
        self::assertSame(20000, $this->mailbox->messageCalls[0]['maxChars']);
        self::assertFalse($this->mailbox->messageCalls[0]['markSeen']);
        self::assertSame(
            "承知しました。\r\n\r\n"
            . "2026年11月9日(月) 10:15 佐藤 花子 <hanako@example.com>:\r\n\r\n"
            . "> 佐藤です。（ご確認ください）😀\r\n"
            . ">\r\n"
            . "> > 山田様\r\n"
            . "> > 先日の件\r\n",
            $this->appendedBody(),
        );
        self::assertSame(['quote' => 'full', 'quote_chars' => mb_strlen($original, 'UTF-8')], $result->audit);
        self::assertStringNotContainsString('佐藤です', $result->text, 'the quote is not echoed back to the AI');
    }

    public function testMaxQuoteCharsIsPassedToTheMailboxAndTruncationIsReported(): void
    {
        $original = MailFixtures::detail(7, 'あいう');
        $this->mailbox->details['INBOX'][7] = new MessageDetail(
            7,
            100,
            $original->date,
            $original->from,
            $original->to,
            [],
            [],
            $original->subject,
            null,
            null,
            [],
            true,
            false,
            'あいう',
            MessageDetail::FORMAT_HTML,
            true,
            [],
        );

        $result = $this->tool()->call([
            'in_reply_to_uid' => 7,
            'quote' => 'full',
            'max_quote_chars' => 3,
            'body' => 'x',
        ]);
        $out = $this->structured($result);

        self::assertSame(3, $this->mailbox->messageCalls[0]['maxChars']);
        self::assertTrue($out['quote_truncated']);
        self::assertStringEndsWith("> あいう\r\n（以下省略）\r\n", $this->appendedBody());
        self::assertSame(['quote' => 'full', 'quote_chars' => 3], $result->audit);
    }

    public function testDefaultMaxQuoteCharsFollowsALowerPolicyLimit(): void
    {
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7);

        $this->tool(null, new MailPolicy(bodyMaxChars: 500))
            ->call(['in_reply_to_uid' => 7, 'quote' => 'full', 'body' => 'x']);

        self::assertSame(500, $this->mailbox->messageCalls[0]['maxChars']);
    }

    public function testEmptyOriginalIsNotQuoted(): void
    {
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7, "\n\n");

        $result = $this->tool()->call(['in_reply_to_uid' => 7, 'quote' => 'full', 'body' => '了解']);
        $out = $this->structured($result);

        self::assertFalse($out['quoted']);
        self::assertSame('full', $out['quote']);
        self::assertSame('了解', $this->appendedBody());
        self::assertSame(['quote' => 'full', 'quote_chars' => 0], $result->audit);
    }

    public function testQuoteWithAMaxAboveThePolicyIsRefused(): void
    {
        $this->expectException(InvalidToolArguments::class);
        $this->expectExceptionMessage("'max_quote_chars'");

        $this->tool(null, new MailPolicy(bodyMaxChars: 500))
            ->call(['in_reply_to_uid' => 7, 'quote' => 'full', 'max_quote_chars' => 501, 'body' => 'x']);
    }

    public function testDefinitionDescribesTheQuote(): void
    {
        $definition = $this->tool(null, new MailPolicy(bodyMaxChars: 500))->definition();
        $properties = $definition['inputSchema']['properties'];

        self::assertSame(['none', 'full'], $properties['quote']['enum']);
        self::assertSame('none', $properties['quote']['default']);
        self::assertSame(500, $properties['max_quote_chars']['maximum']);
        self::assertSame(500, $properties['max_quote_chars']['default']);
        self::assertStringContainsString('do not write the quote yourself', $definition['description']);
        self::assertStringContainsString('whoever the recipients are', $definition['description']);
        self::assertContains('quote_truncated', $definition['outputSchema']['required']);
    }

    public function testExplicitRecipientsAndSubjectOverrideTheReplyDefaults(): void
    {
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7);

        $out = $this->structured($this->tool()->call([
            'in_reply_to_uid' => 7,
            'to' => ['other@example.com'],
            'subject' => '別件',
            'body' => 'x',
        ]));

        self::assertSame(['other@example.com'], $out['to']);
        self::assertSame('別件', $out['subject']);
        self::assertSame('msg-1@example.com', $out['in_reply_to']);
    }

    public function testMissingOriginalIsAToolError(): void
    {
        $result = $this->tool()->call(['in_reply_to_uid' => 99, 'body' => 'x']);

        self::assertTrue($result->isError);
        self::assertSame([], $this->mailbox->appended);
    }

    public function testReplyFromAFolderOutsideThePolicyIsRefused(): void
    {
        $result = $this->tool(null, new MailPolicy(['INBOX']))->call([
            'in_reply_to_uid' => 1,
            'in_reply_to_folder' => 'Private',
            'body' => 'x',
        ]);

        self::assertTrue($result->isError);
        self::assertSame([], $this->mailbox->messageCalls);
    }

    public function testNoDraftsFolderIsAToolError(): void
    {
        $this->mailbox->folders = [new FolderInfo('INBOX', '.', 'inbox', true)];

        $result = $this->tool()->call(['to' => ['a@example.com'], 'body' => 'x']);

        self::assertTrue($result->isError);
        self::assertStringContainsString('folders.drafts', $result->text);
    }

    public function testServerWithoutUidReportStillSucceeds(): void
    {
        $this->mailbox->nextUid = null;

        self::assertNull($this->structured($this->tool()->call(['to' => ['a@example.com'], 'body' => 'x']))['uid']);
    }

    public function testMailErrorIsAToolError(): void
    {
        $this->mailbox->failWith = MailException::unavailable();

        self::assertTrue($this->tool()->call(['to' => ['a@example.com'], 'body' => 'x'])->isError);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'no body' => [['to' => ['a@example.com']], "'body'"];
        yield 'no recipient and no reply' => [['body' => 'x'], "'to' needs at least one recipient"];
        yield 'invalid address' => [
            ['to' => ['not an address'], 'body' => 'x'],
            "'to[0]' is not a valid email address",
        ];
        yield 'header injection in address' => [
            ['to' => ["a@example.com\r\nBcc: evil@example.com"], 'body' => 'x'],
            'control characters',
        ];
        yield 'header injection in subject' => [
            ['to' => ['a@example.com'], 'subject' => "x\r\nBcc: evil@example.com", 'body' => 'x'],
            'control characters',
        ];
        yield 'to as a string' => [['to' => 'a@example.com', 'body' => 'x'], "'to' must be a list"];
        yield 'too many recipients' => [
            ['to' => array_fill(0, 30, 'a@example.com'), 'cc' => array_fill(0, 21, 'b@example.com'), 'body' => 'x'],
            'At most 50 recipients',
        ];
        yield 'body too long' => [
            ['to' => ['a@example.com'], 'body' => str_repeat('あ', 100_001)],
            "'body' must be at most",
        ];
        yield 'control character in body' => [['to' => ['a@example.com'], 'body' => "x\x1b[31m"], 'control characters'];
        yield 'quote without a reply' => [
            ['to' => ['a@example.com'], 'quote' => 'full', 'body' => 'x'],
            "'quote' needs 'in_reply_to_uid'",
        ];
        yield 'unknown quote method' => [
            ['in_reply_to_uid' => 7, 'quote' => 'last', 'body' => 'x'],
            "'quote' must be one of: none, full",
        ];
        yield 'max_quote_chars below 1' => [
            ['in_reply_to_uid' => 7, 'quote' => 'full', 'max_quote_chars' => 0, 'body' => 'x'],
            "'max_quote_chars'",
        ];
        yield 'bcc is not supported' => [
            ['to' => ['a@example.com'], 'bcc' => ['b@example.com'], 'body' => 'x'],
            'Unknown argument: bcc',
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalid')]
    public function testInvalidArguments(array $arguments, string $message): void
    {
        $this->expectException(InvalidToolArguments::class);
        $this->expectExceptionMessage($message);

        $this->tool()->call($arguments);
    }

    public function testBodyMayContainNewlinesAndTabs(): void
    {
        self::assertFalse($this->tool()->call(['to' => ['a@example.com'], 'body' => "a\r\n\tb"])->isError);
    }

    public function testAuditRecordsRecipientsAndSubjectButNotTheBody(): void
    {
        $audit = $this->tool()->auditArguments([
            'to' => ['a@example.com'],
            'subject' => '件名',
            'body' => '秘密の本文',
            'in_reply_to_uid' => 7,
            'quote' => 'full',
        ]);

        self::assertSame(
            [
                'to' => ['a@example.com'],
                'cc' => [],
                'subject' => '件名',
                'body_chars' => 5,
                'in_reply_to_uid' => 7,
                'quote' => 'full',
                'forward_uid' => null,
            ],
            $audit,
        );
        self::assertStringNotContainsString('秘密', serialize($audit));
    }

    public function testDefinitionSaysNothingIsSent(): void
    {
        $definition = $this->tool()->definition();

        self::assertStringContainsString('NOT sent', $definition['description']);
        self::assertFalse($definition['annotations']['readOnlyHint']);
        self::assertFalse($definition['annotations']['destructiveHint']);
        self::assertArrayNotHasKey('bcc', $definition['inputSchema']['properties']);
    }

    public function testForwardsInlineWithTheAttachments(): void
    {
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7, "元の本文\n2行目");
        $this->mailbox->attachmentContents['INBOX'][7] = [
            new AttachmentContent('見積書.pdf', 'application/pdf', '%PDF-1.4 quote'),
        ];

        $out = $this->structured($this->tool()->call([
            'to' => ['marc@example.org'],
            'body' => 'ご参考までに。',
            'forward_uid' => 7,
            'forward_uidvalidity' => 100,
            'attachments' => [['filename' => 'memo.txt', 'content_type' => 'text/plain', 'base64' => 'bWVtbw==']],
        ]));

        self::assertTrue($out['forwarded']);
        self::assertSame('Fwd: 打ち合わせの日程について', $out['subject']);
        self::assertNull($out['in_reply_to'], 'a forward does not join the thread');
        self::assertSame(['見積書.pdf', 'memo.txt'], array_column($out['attachments'], 'filename'));
        self::assertSame(hash('sha256', '%PDF-1.4 quote'), $out['attachments'][0]['sha256']);
        $raw = $this->mailbox->appended[0]['message'];
        $message = str_replace("\r\n", "\n", quoted_printable_decode($raw));
        self::assertStringContainsString("ご参考までに。\n\n---------- 転送メッセージ ---------\n", $message);
        self::assertStringContainsString('差出人: 佐藤 花子 <hanako@example.com>', $message);
        self::assertStringContainsString("件名: 打ち合わせの日程について\n", $message);
        self::assertStringContainsString("元の本文\n2行目", $message);
        self::assertStringContainsString(base64_encode('%PDF-1.4 quote'), $raw);
        self::assertStringContainsString(base64_encode('memo'), $raw);
    }

    public function testForwardingWithoutAttachmentsAndInvalidCombinations(): void
    {
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7);
        $out = $this->structured($this->tool()->call([
            'to' => ['marc@example.org'],
            'body' => '',
            'subject' => 'Eigener Betreff',
            'forward_uid' => 7,
            'forward_uidvalidity' => 100,
            'forward_attachments' => false,
        ]));
        self::assertSame([], $out['attachments']);
        self::assertSame('Eigener Betreff', $out['subject']);

        $invalid = [
            ['to' => ['a@example.org'], 'body' => 'x', 'forward_uid' => 7],
            ['to' => ['a@example.org'], 'body' => 'x', 'forward_uidvalidity' => 100],
            ['body' => 'x', 'in_reply_to_uid' => 7, 'forward_uid' => 7, 'forward_uidvalidity' => 100],
            ['to' => ['a@example.org'], 'body' => 'x', 'forward_uid' => 8, 'forward_uidvalidity' => 100],
            ['to' => ['a@example.org'], 'body' => 'x', 'attachments' => [['filename' => 'a', 'base64' => '%%%']]],
        ];
        foreach ($invalid as $arguments) {
            try {
                $this->tool()->call($arguments);
                self::fail('Expected InvalidToolArguments for ' . json_encode($arguments));
            } catch (InvalidToolArguments) {
                self::addToAssertionCount(1);
            }
        }
        self::assertCount(1, $this->mailbox->appended);

        $error = $this->tool()->call([
            'to' => ['a@example.org'], 'body' => 'x', 'forward_uid' => 7, 'forward_uidvalidity' => 101,
        ]);
        self::assertTrue($error->isError, 'a changed uidvalidity is a tool error');
    }

    private function tool(?string $draftsFolder = null, ?MailPolicy $policy = null): SaveDraftTool
    {
        return new SaveDraftTool(
            $this->mailbox,
            new Account('default', 'test@example.com', 'x', 'imap.example.com', 993, 'ssl', '山田 太郎', $draftsFolder),
            $policy ?? new MailPolicy(),
            new DateTimeZone('Asia/Tokyo'),
            'ja',
        );
    }

    /**
     * The decoded text/plain body of the last appended draft.
     */
    private function appendedBody(): string
    {
        $appended = end($this->mailbox->appended);
        self::assertIsArray($appended, 'a draft was saved');
        $message = $appended['message'];

        return quoted_printable_decode(explode("\r\n\r\n", $message, 2)[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function structured(ToolResult $result): array
    {
        self::assertFalse($result->isError, $result->text);
        self::assertNotNull($result->structured);

        return $result->structured;
    }
}
