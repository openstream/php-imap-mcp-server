<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Integration;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Imap\ImapMailbox;
use Cartwright\ImapMcp\Mail\Imap\ResponseParser;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageDetail;
use Cartwright\ImapMcp\Mail\MessageSummary;
use Cartwright\ImapMcp\Mail\Mime\BodyPart;
use Cartwright\ImapMcp\Mail\Mime\ReplyQuote;
use Cartwright\ImapMcp\Mail\SearchCriteria;
use Cartwright\ImapMcp\Mail\Sieve\RuleService;
use Cartwright\ImapMcp\Mail\Sieve\RuleStorage;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeSieve;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use Cartwright\ImapMcp\Tools\CreateFolderTool;
use Cartwright\ImapMcp\Tools\MoveEmailTool;
use Cartwright\ImapMcp\Tools\SaveDraftTool;
use Cartwright\ImapMcp\Tools\SetFlagsTool;
use Cartwright\ImapMcp\Tools\TrashEmailTool;
use Cartwright\ImapMcp\Tools\UpdateDraftTool;
use Cartwright\ImapMcp\Tools\GetAttachmentTool;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\Config as WebklexConfig;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

/**
 * ImapMailbox against the test mail servers (Courier-IMAP, Dovecot) with the Japanese fixtures (SPEC.md 11).
 *
 * Every run uses a fresh folder with a Japanese name, so runs do not affect each other.
 * Skipped when the server is not running, unless IMAP_TEST_REQUIRED=1 (set in CI).
 */
#[CoversClass(ImapMailbox::class)]
#[CoversClass(ResponseParser::class)]
#[CoversClass(BodyPart::class)]
#[CoversClass(SaveDraftTool::class)]
#[CoversClass(ReplyQuote::class)]
#[CoversClass(CreateFolderTool::class)]
#[CoversClass(TrashEmailTool::class)]
#[CoversClass(SetFlagsTool::class)]
#[CoversClass(UpdateDraftTool::class)]
#[CoversClass(GetAttachmentTool::class)]
final class ImapMailboxTest extends TestCase
{
    private const FIXTURES = ['iso-2022-jp', 'shift_jis', 'html-only', 'attachment', 'euc-jp', 'reply'];

    private static string $folder = '';
    private static string $drafts = '';
    /** @var array<string, int> fixture name => UID */
    private static array $uids = [];

    private ImapMailbox $mailbox;

    public static function setUpBeforeClass(): void
    {
        $imap = self::admin();
        if ($imap === null) {
            return;
        }
        // Courier-IMAP (XServer) only allows folders under "INBOX."; Dovecot keeps them at the top level.
        $prefix = self::personalNamespace($imap);
        self::$folder = $prefix . 'テスト受信箱-' . bin2hex(random_bytes(3));
        $raw = ImapMailbox::encodeName(self::$folder);
        $imap->createFolder($raw)->validatedData();
        foreach (self::FIXTURES as $i => $name) {
            $eml = (string) file_get_contents(dirname(__DIR__) . "/fixtures/mail/$name.eml");
            $imap->appendMessage($raw, $eml)->validatedData();
            self::$uids[$name] = $i + 1; // a new folder starts at UID 1
        }
        self::$drafts = $prefix . '下書き-' . bin2hex(random_bytes(3));
        $imap->createFolder(ImapMailbox::encodeName(self::$drafts))->validatedData();
        $imap->logout();
    }

    protected function setUp(): void
    {
        if (self::$folder === '') {
            $message = 'Test mail server is not reachable. Run: docker compose up -d';
            if (getenv('IMAP_TEST_REQUIRED') === '1') {
                self::fail($message);
            }
            self::markTestSkipped($message);
        }
        $this->mailbox = new ImapMailbox(self::account(), 5, false);
    }

    protected function tearDown(): void
    {
        if (isset($this->mailbox)) {
            $this->mailbox->close();
        }
    }

    public function testListFoldersDecodesJapaneseNamesAndCounts(): void
    {
        $folders = $this->mailbox->listFolders();
        $byName = [];
        foreach ($folders as $folder) {
            $byName[$folder->name] = $folder;
        }

        self::assertSame('INBOX', $folders[0]->name);
        self::assertSame('inbox', $folders[0]->specialUse);
        self::assertArrayHasKey(self::$folder, $byName);
        self::assertSame(count(self::FIXTURES), $byName[self::$folder]->total);
        self::assertSame(count(self::FIXTURES), $byName[self::$folder]->unread);
        self::assertTrue($byName[self::$folder]->selectable);
    }

    public function testSearchWithJapaneseTermsAcrossCharsets(): void
    {
        $subject = $this->mailbox->search(self::$folder, new SearchCriteria(subject: '見積書'));
        self::assertSame([self::$uids['attachment']], $subject->uids);
        self::assertGreaterThan(0, $subject->uidValidity);

        // The ISO-2022-JP original and the UTF-8 reply both contain the phrase.
        $text = $this->mailbox->search(self::$folder, new SearchCriteria(text: '打ち合わせ'));
        self::assertSame([self::$uids['iso-2022-jp'], self::$uids['reply']], $text->uids);

        $from = $this->mailbox->search(self::$folder, new SearchCriteria(from: 'billing@example.com'));
        self::assertSame([self::$uids['shift_jis']], $from->uids);

        $all = $this->mailbox->search(self::$folder, new SearchCriteria());
        self::assertCount(count(self::FIXTURES), $all->uids);
    }

    public function testSummariesDecodeHeadersAndSnippets(): void
    {
        $uids = array_values(self::$uids);
        $summaries = $this->mailbox->summaries(self::$folder, $uids, 200, Deadline::in(25));
        $byUid = [];
        foreach ($summaries as $summary) {
            $byUid[$summary->uid] = $summary;
        }
        self::assertSame($uids, array_map(static fn (MessageSummary $s): int => $s->uid, $summaries));

        $iso = $byUid[self::$uids['iso-2022-jp']];
        self::assertSame('打ち合わせの日程について', $iso->subject);
        self::assertSame('佐藤 花子 <hanako@example.com>', $iso->from[0]->toString());
        self::assertSame('山田 太郎 <test@example.com>', $iso->to[0]->toString());
        self::assertStringStartsWith('山田様 いつもお世話になっております。', $iso->snippet);
        self::assertSame('2026-11-09T10:15:00+09:00', $iso->date?->format(DATE_ATOM));
        self::assertFalse($iso->seen);
        self::assertFalse($iso->hasAttachments);

        $sjis = $byUid[self::$uids['shift_jis']];
        self::assertSame('【請求書】①11月分～', $sjis->subject);
        self::assertStringContainsString('①ご確認ください～', $sjis->snippet);

        self::assertStringStartsWith('こんにちは 世界 価格は<100円> & 送料無料', $byUid[self::$uids['html-only']]->snippet);
        self::assertSame('日本語の本文です。', $byUid[self::$uids['euc-jp']]->snippet);

        $attachment = $byUid[self::$uids['attachment']];
        self::assertTrue($attachment->hasAttachments);
        self::assertSame('見積書を添付します。 ご確認をお願いします。', $attachment->snippet);
    }

    public function testSnippetLengthIsLimited(): void
    {
        $summary = $this->mailbox->summaries(self::$folder, [self::$uids['iso-2022-jp']], 5, Deadline::in(25))[0];

        self::assertSame('山田様 い', $summary->snippet);
    }

    public function testIso2022JpMessageReadsWithoutMojibake(): void
    {
        $message = $this->message('iso-2022-jp');

        self::assertSame('打ち合わせの日程について', $message->subject);
        self::assertSame("山田様\n\nいつもお世話になっております。\n来週の打ち合わせの件でご連絡しました。\n\n佐藤", $message->body);
        self::assertSame(MessageDetail::FORMAT_TEXT, $message->bodyFormat);
        self::assertFalse($message->bodyTruncated);
        self::assertSame('iso2022jp-1@example.com', $message->messageId);
    }

    public function testHtmlOnlyMessageIsConverted(): void
    {
        $message = $this->message('html-only');

        self::assertSame(MessageDetail::FORMAT_HTML, $message->bodyFormat);
        self::assertStringContainsString("価格は<100円> & 送料無料\n- 一つ目\n- 二つ目\nリンク (https://example.com/)", $message->body);
        self::assertStringNotContainsString('alert', $message->body);
        self::assertStringNotContainsString('color', $message->body);
    }

    public function testAttachmentsAreListedButNotDownloaded(): void
    {
        $message = $this->message('attachment');

        self::assertSame("見積書を添付します。\nご確認をお願いします。", $message->body, 'the plain alternative is used');
        self::assertSame(['test@example.com', '経理 <accounting@example.com>'], array_map(
            static fn ($a): string => $a->toString(),
            $message->to,
        ));
        self::assertSame('boss@example.com', $message->cc[0]->email);
        self::assertCount(2, $message->attachments);
        self::assertSame('見積書.pdf', $message->attachments[0]->filename);
        self::assertSame('application/pdf', $message->attachments[0]->contentType);
        self::assertGreaterThan(4000, $message->attachments[0]->size);
        self::assertSame('meeting notes.txt', $message->attachments[1]->filename);
        self::assertStringNotContainsString('attached notes', $message->body, 'text attachments are not body text');
    }

    public function testThreadingHeadersOfAReply(): void
    {
        $message = $this->message('reply');

        self::assertSame('reply-1@example.com', $message->messageId);
        self::assertSame('iso2022jp-1@example.com', $message->inReplyTo);
        self::assertSame(['root-0@example.com', 'iso2022jp-1@example.com'], $message->references);
    }

    public function testBodyIsTruncatedAtMaxChars(): void
    {
        $message = $this->mailbox->message(self::$folder, self::$uids['iso-2022-jp'], 3, false, null);

        self::assertNotNull($message);
        self::assertSame('山田様', $message->body);
        self::assertTrue($message->bodyTruncated);
    }

    public function testReadingDoesNotMarkAsSeenUnlessAsked(): void
    {
        $uid = self::$uids['euc-jp'];
        $this->mailbox->message(self::$folder, $uid, 100, false, null);
        self::assertFalse($this->summary($uid)->seen);

        $message = $this->mailbox->message(self::$folder, $uid, 100, true, null);
        self::assertNotNull($message);
        self::assertTrue($message->seen);
        self::assertTrue($this->summary($uid)->seen);
    }

    /**
     * M4 acceptance (SPEC.md 11): a reply draft lands in Drafts, threaded, readable and not sent.
     */
    public function testReplyDraftIsSavedThreadedAndReadsBack(): void
    {
        $result = $this->draftTool()->call([
            'in_reply_to_uid' => self::$uids['iso-2022-jp'],
            'in_reply_to_folder' => self::$folder,
            'body' => "佐藤様\n\n火曜日の14時でいかがでしょうか。①\n\n山田",
        ]);

        self::assertFalse($result->isError, $result->text);
        self::assertNotNull($result->structured);
        $uid = $result->structured['uid'];
        self::assertIsInt($uid);
        self::assertSame(self::$drafts, $result->structured['folder']);

        $draft = $this->mailbox->message(self::$drafts, $uid, 20000, false, null);
        self::assertNotNull($draft);
        self::assertSame('Re: 打ち合わせの日程について', $draft->subject);
        self::assertSame('佐藤 花子 <hanako@example.com>', $draft->to[0]->toString());
        self::assertSame('山田 太郎 <test@example.com>', $draft->from[0]->toString());
        self::assertSame('iso2022jp-1@example.com', $draft->inReplyTo);
        self::assertSame(['iso2022jp-1@example.com'], $draft->references);
        self::assertSame($result->structured['message_id'], $draft->messageId);
        self::assertSame("佐藤様\n\n火曜日の14時でいかがでしょうか。①\n\n山田", $draft->body);
        self::assertTrue($draft->seen, 'saved with \Seen so it does not show as unread');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function quotedFixtures(): iterable
    {
        yield 'ISO-2022-JP' => ['iso-2022-jp'];
        yield 'Shift_JIS' => ['shift_jis'];
        yield 'HTML only' => ['html-only'];
    }

    /**
     * v0.2 acceptance (SPEC.md 11): quote "full" puts the original text below the reply, without mojibake.
     */
    #[DataProvider('quotedFixtures')]
    public function testReplyDraftQuotesTheOriginal(string $fixture): void
    {
        $original = $this->message($fixture);
        $result = $this->draftTool()->call([
            'in_reply_to_uid' => self::$uids[$fixture],
            'in_reply_to_folder' => self::$folder,
            'quote' => 'full',
            'body' => '承知しました。',
        ]);

        self::assertFalse($result->isError, $result->text);
        self::assertNotNull($result->structured);
        self::assertTrue($result->structured['quoted']);
        self::assertFalse($result->structured['quote_truncated']);
        $uid = $result->structured['uid'];
        self::assertIsInt($uid);
        $draft = $this->mailbox->message(self::$drafts, $uid, 20000, false, null);
        self::assertNotNull($draft);

        $expected = "承知しました。\n\n"
            . ReplyQuote::header($original->date, $original->from, new DateTimeZone('Asia/Tokyo'), 'ja') . "\n\n"
            . implode("\n", array_map(
                static fn (string $line): string => $line === '' ? '>' : '> ' . $line,
                explode("\n", rtrim($original->body)),
            ));
        self::assertSame($expected, rtrim($draft->body));
        self::assertStringContainsString(' ' . $original->from[0]->toString() . ":\n\n> ", $draft->body);
    }

    public function testIso2022JpQuoteReadsBackLineByLine(): void
    {
        $result = $this->draftTool()->call([
            'in_reply_to_uid' => self::$uids['iso-2022-jp'],
            'in_reply_to_folder' => self::$folder,
            'quote' => 'full',
            'body' => '承知しました。',
        ]);
        self::assertNotNull($result->structured);
        $uid = $result->structured['uid'];
        self::assertIsInt($uid);
        $draft = $this->mailbox->message(self::$drafts, $uid, 20000, false, null);
        self::assertNotNull($draft);

        self::assertStringEndsWith(
            ":\n\n> 山田様\n>\n> いつもお世話になっております。\n> 来週の打ち合わせの件でご連絡しました。\n>\n> 佐藤",
            rtrim($draft->body),
        );
    }

    /**
     * move_email: UID MOVE on servers that support it; servers without MOVE are refused and keep everything.
     */
    public function testMoveUsesUidMoveOrChangesNothing(): void
    {
        $imap = self::admin();
        self::assertNotNull($imap);
        $prefix = self::personalNamespace($imap);
        $source = $prefix . 'move-source-' . bin2hex(random_bytes(3));
        $target = $prefix . 'move-target-' . bin2hex(random_bytes(3));
        $eml = (string) file_get_contents(dirname(__DIR__) . '/fixtures/mail/reply.eml');
        foreach ([$source, $target] as $folder) {
            $imap->createFolder(ImapMailbox::encodeName($folder))->validatedData();
        }
        $imap->appendMessage(ImapMailbox::encodeName($source), $eml)->validatedData();
        $imap->appendMessage(ImapMailbox::encodeName($source), $eml)->validatedData();
        $imap->logout();

        $uidValidity = $this->mailbox->search($source, new SearchCriteria())->uidValidity;
        try {
            $result = $this->mailbox->move($source, [1, 99], $target, $uidValidity);
        } catch (MailException $e) {
            self::assertSame(MailException::moveUnsupported()->getMessage(), $e->getMessage());
            self::assertSame([1, 2], $this->mailbox->search($source, new SearchCriteria())->uids, 'nothing changed');

            return;
        }
        self::assertSame([1], $result->moved);
        self::assertSame([99], $result->notFound);
        self::assertSame([2], $this->mailbox->search($source, new SearchCriteria())->uids);
        self::assertCount(1, $this->mailbox->search($target, new SearchCriteria())->uids);

        $this->expectException(MailException::class);
        $this->mailbox->move($source, [2], $target, $uidValidity + 1);
    }

    public function testListIdIsSearchableAndReturned(): void
    {
        $imap = self::admin();
        self::assertNotNull($imap);
        $folder = self::personalNamespace($imap) . 'list-id-' . bin2hex(random_bytes(3));
        $imap->createFolder(ImapMailbox::encodeName($folder))->validatedData();
        $message = static fn (string $extra, string $subject): string => "From: Shop <news@shop.example.com>\r\n"
            . "To: user@example.com\r\nSubject: {$subject}\r\nDate: Mon, 9 Nov 2026 10:15:00 +0000\r\n"
            . "Message-ID: <" . bin2hex(random_bytes(6)) . "@shop.example.com>\r\n{$extra}"
            . "Content-Type: text/plain; charset=us-ascii\r\n\r\nHello\r\n";
        $imap->appendMessage(
            ImapMailbox::encodeName($folder),
            $message("List-Id: Shop News\r\n <news.shop.example.com>\r\n", 'Newsletter'),
        )->validatedData();
        $imap->appendMessage(ImapMailbox::encodeName($folder), $message('', 'Your password was changed'))
            ->validatedData();
        $imap->logout();

        $found = $this->mailbox->search($folder, new SearchCriteria(listId: 'news.shop.example.com'));
        self::assertSame([1], $found->uids);
        $summaries = $this->mailbox->summaries($folder, [1, 2], 0, Deadline::in(25));
        self::assertSame('Shop News <news.shop.example.com>', $summaries[0]->listId);
        self::assertNull($summaries[1]->listId);
        $detail = $this->mailbox->message($folder, 1, 100, false, null);
        self::assertSame('Shop News <news.shop.example.com>', $detail?->listId);
    }

    public function testCreateFolderToolCreatesOnlyTheRequestedFolderBelowInbox(): void
    {
        $inbox = null;
        foreach ($this->mailbox->listFolders() as $info) {
            $inbox = $info->name === 'INBOX' ? $info : $inbox;
        }
        self::assertNotNull($inbox);
        self::assertNotNull($inbox->delimiter);
        $d = $inbox->delimiter;
        $name = 'INBOX' . $d . 'mcp-create-' . bin2hex(random_bytes(3));
        $tool = new CreateFolderTool($this->mailbox, new MailPolicy());

        $created = $tool->call(['folder' => $name])->toArray();
        self::assertFalse($created['isError'] ?? false, json_encode($created, JSON_THROW_ON_ERROR));
        self::assertSame(
            ['folder' => $name, 'created' => true, 'selectable' => true, 'delimiter' => $d],
            $created['structuredContent'],
        );
        self::assertFalse($tool->call(['folder' => $name])->structured['created'] ?? true, 'idempotent');
        self::assertTrue($tool->call(['folder' => $name . $d . 'Kind'])->structured['created'] ?? false);
        $missingParent = $tool->call(['folder' => $name . $d . 'fehlt' . $d . 'Kind'])->toArray();
        self::assertTrue($missingParent['isError']);
        $names = array_map(static fn (FolderInfo $f): string => $f->name, $this->mailbox->listFolders());
        self::assertNotContains($name . $d . 'fehlt', $names, 'no parent created as a side effect');

        // The new folder is usable: search, move into it, and as a rule target.
        $imap = self::admin();
        self::assertNotNull($imap);
        $source = self::personalNamespace($imap) . 'create-source-' . bin2hex(random_bytes(3));
        $imap->createFolder(ImapMailbox::encodeName($source))->validatedData();
        $imap->appendMessage(
            ImapMailbox::encodeName($source),
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/mail/reply.eml'),
        )->validatedData();
        $imap->logout();
        $before = $this->mailbox->search($name, new SearchCriteria());
        self::assertSame([], $before->uids);
        $validity = $this->mailbox->search($source, new SearchCriteria())->uidValidity;
        try {
            $this->mailbox->move($source, [1], $name, $validity);
            self::assertCount(1, $this->mailbox->search($name, new SearchCriteria())->uids);
        } catch (MailException $e) {
            self::assertSame(MailException::moveUnsupported()->getMessage(), $e->getMessage());
        }
        $temp = new TempDirectory();
        try {
            $rules = new RuleService(
                new FakeSieve(),
                $this->mailbox,
                new MailPolicy(),
                new RuleStorage($temp->path . '/rules'),
                'grant',
                'test@example.com',
            );
            $preview = $rules->preview(['name' => 'New', 'header' => 'List-Id', 'value' => 'x', 'folder' => $name]);
            self::assertIsString($preview['sieve']);
            self::assertStringContainsString('fileinto ' . RuleService::quote($name), $preview['sieve']);
        } finally {
            $temp->remove();
        }
    }

    /**
     * trash_email: UID MOVE into the trash folder, nothing expunged, and the email can be moved back.
     */
    public function testTrashEmailMovesToTheTrashAndCanBeRestored(): void
    {
        $imap = self::admin();
        self::assertNotNull($imap);
        $prefix = self::personalNamespace($imap);
        $trash = null;
        foreach ($this->mailbox->listFolders() as $info) {
            $trash = $info->selectable && MoveEmailTool::isTrash($info) ? $info->name : $trash;
        }
        if ($trash === null) {
            $trash = $prefix . 'Trash';
            $imap->createFolder(ImapMailbox::encodeName($trash))->validatedData();
        }
        $source = $prefix . 'trash-source-' . bin2hex(random_bytes(3));
        $imap->createFolder(ImapMailbox::encodeName($source))->validatedData();
        $eml = (string) file_get_contents(dirname(__DIR__) . '/fixtures/mail/reply.eml');
        $imap->appendMessage(ImapMailbox::encodeName($source), $eml)->validatedData();
        $imap->appendMessage(ImapMailbox::encodeName($source), $eml)->validatedData();
        $imap->logout();

        $validity = $this->mailbox->search($source, new SearchCriteria())->uidValidity;
        $trashBefore = count($this->mailbox->search($trash, new SearchCriteria())->uids);
        $result = (new TrashEmailTool($this->mailbox, new MailPolicy()))
            ->call(['folder' => $source, 'uids' => [1, 99], 'uidvalidity' => $validity])->toArray();
        if (($result['isError'] ?? false) === true) {
            self::assertStringContainsString('MOVE', json_encode($result, JSON_THROW_ON_ERROR));
            self::assertSame([1, 2], $this->mailbox->search($source, new SearchCriteria())->uids, 'nothing changed');

            return;
        }
        $structured = $result['structuredContent'];
        self::assertSame($trash, $structured['trash_folder']);
        self::assertSame([1], $structured['moved']);
        self::assertSame([99], $structured['not_found']);
        self::assertSame([2], $this->mailbox->search($source, new SearchCriteria())->uids);
        $inTrash = $this->mailbox->search($trash, new SearchCriteria());
        self::assertCount($trashBefore + 1, $inTrash->uids, 'the email is in the trash, not expunged');

        // Restore with move_email (only moving into the trash is refused by policy, not out of it).
        $newUid = $structured['new_uids'][0]['new_uid'] ?? max($inTrash->uids);
        $restore = (new MoveEmailTool($this->mailbox, new MailPolicy()))->call([
            'folder' => $trash, 'uids' => [$newUid], 'uidvalidity' => $inTrash->uidValidity, 'to_folder' => $source,
        ])->toArray();
        self::assertFalse($restore['isError'] ?? false, json_encode($restore, JSON_THROW_ON_ERROR));
        self::assertCount(2, $this->mailbox->search($source, new SearchCriteria())->uids);

        $again = (new TrashEmailTool($this->mailbox, new MailPolicy()))
            ->call(['folder' => $trash, 'uids' => [1], 'uidvalidity' => $inTrash->uidValidity])->toArray();
        self::assertTrue($again['isError'], 'emails already in the trash are refused');
    }

    /**
     * set_flags: UID STORE of \\Seen and \\Flagged; \\Deleted is refused by the mailbox itself.
     */
    public function testSetFlagsChangesSeenAndFlagged(): void
    {
        $imap = self::admin();
        self::assertNotNull($imap);
        $folder = self::personalNamespace($imap) . 'flags-' . bin2hex(random_bytes(3));
        $imap->createFolder(ImapMailbox::encodeName($folder))->validatedData();
        $eml = (string) file_get_contents(dirname(__DIR__) . '/fixtures/mail/reply.eml');
        $imap->appendMessage(ImapMailbox::encodeName($folder), $eml)->validatedData();
        $imap->appendMessage(ImapMailbox::encodeName($folder), $eml)->validatedData();
        $imap->logout();
        $validity = $this->mailbox->search($folder, new SearchCriteria())->uidValidity;
        $tool = new SetFlagsTool($this->mailbox, new MailPolicy());

        $result = $tool->call([
            'folder' => $folder, 'uids' => [1, 99], 'uidvalidity' => $validity, 'seen' => true, 'flagged' => true,
        ])->toArray();
        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([1], $result['structuredContent']['updated']);
        self::assertSame([99], $result['structuredContent']['not_found']);
        [$first, $second] = $this->mailbox->summaries($folder, [1, 2], 0, Deadline::in(25));
        self::assertTrue($first->seen);
        self::assertTrue($first->flagged);
        self::assertFalse($second->seen, 'other emails unchanged');

        $tool->call(['folder' => $folder, 'uids' => [1], 'uidvalidity' => $validity, 'seen' => false]);
        [$first] = $this->mailbox->summaries($folder, [1], 0, Deadline::in(25));
        self::assertFalse($first->seen);
        self::assertTrue($first->flagged, 'omitted flags unchanged');

        try {
            $this->mailbox->setFlags($folder, [1], $validity, ['\\Deleted'], []);
            self::fail('\\Deleted must be refused');
        } catch (\InvalidArgumentException) {
            self::assertSame([1, 2], $this->mailbox->search($folder, new SearchCriteria())->uids);
        }
    }

    public function testCapabilitiesAreUpperCaseTokensMatchingMoveSupport(): void
    {
        $capabilities = $this->mailbox->capabilities();

        self::assertContains('IMAP4REV1', $capabilities);
        self::assertNotContains('CAPABILITY', $capabilities);
        foreach ($capabilities as $token) {
            self::assertSame(strtoupper($token), $token);
        }
        // Courier (port 3993) has no MOVE, Dovecot (3994) has it; move() follows the same list.
        $port = getenv('IMAP_TEST_PORT');
        $port = is_string($port) && $port !== '' ? (int) $port : 3993;
        self::assertSame($port !== 3993, in_array('MOVE', $capabilities, true));
    }

    public function testAttachmentContentIsDecodedAndSizeLimited(): void
    {
        $uid = self::$uids['attachment'];

        $pdf = $this->mailbox->attachment(self::$folder, $uid, 1, 1_000_000, null);
        self::assertNotNull($pdf);
        self::assertSame('見積書.pdf', $pdf->filename);
        self::assertSame('application/pdf', $pdf->contentType);
        self::assertStringStartsWith('%PDF-1.4 dummy', $pdf->content);
        $notes = $this->mailbox->attachment(self::$folder, $uid, 2, 1_000_000, null);
        self::assertNotNull($notes);
        self::assertSame('attached notes', trim($notes->content));
        self::assertSame('utf-8', strtolower((string) $notes->charset));

        $tool = (new GetAttachmentTool($this->mailbox, new MailPolicy()))->call([
            'folder' => self::$folder, 'uid' => $uid, 'uidvalidity' => $this->message('attachment')->uidValidity,
            'index' => 1,
        ])->toArray();
        self::assertSame(base64_encode($pdf->content), $tool['content'][1]['resource']['blob'] ?? null);

        try {
            $this->mailbox->attachment(self::$folder, $uid, 3, 1_000_000, null);
            self::fail('Expected a missing attachment error.');
        } catch (MailException $e) {
            self::assertStringContainsString('no attachment number 3', $e->getMessage());
        }
        $this->expectException(MailException::class);
        $this->mailbox->attachment(self::$folder, $uid, 1, 100, null);
    }

    public function testForwardDraftCarriesTheOriginalAttachmentsByteForByte(): void
    {
        $original = $this->message('attachment');
        $result = $this->draftTool()->call([
            'to' => ['marc@example.org'],
            'body' => 'Zur Info.',
            'forward_uid' => self::$uids['attachment'],
            'forward_folder' => self::$folder,
            'forward_uidvalidity' => $original->uidValidity,
            'attachments' => [['filename' => 'liste.csv', 'content_type' => 'text/csv', 'base64' => 'YTtiCjE7Mgo=']],
        ]);

        self::assertFalse($result->isError, $result->text);
        $uid = $result->structured['uid'] ?? null;
        self::assertIsInt($uid);
        $draft = $this->mailbox->message(self::$drafts, $uid, 20000, false, null);
        self::assertNotNull($draft);
        self::assertStringStartsWith('Zur Info.', $draft->body);
        self::assertStringContainsString('見積書を添付します。', $draft->body);
        self::assertSame(['見積書.pdf', 'meeting notes.txt', 'liste.csv'], array_map(
            static fn ($a): ?string => $a->filename,
            $draft->attachments,
        ));
        $source = $this->mailbox->attachment(self::$folder, self::$uids['attachment'], 1, 1_000_000, null);
        $copy = $this->mailbox->attachment(self::$drafts, $uid, 1, 1_000_000, null);
        self::assertNotNull($source);
        self::assertSame($source->content, $copy?->content);
        self::assertSame("a;b\n1;2\n", $this->mailbox->attachment(self::$drafts, $uid, 3, 1000, null)?->content);
    }

    public function testFindByMessageId(): void
    {
        $found = $this->mailbox->findByMessageId(self::$folder, 'reply-1@example.com');

        self::assertSame([self::$uids['reply']], $found->uids);
        self::assertSame([], $this->mailbox->findByMessageId(self::$folder, 'none@example.com')->uids);
    }

    /**
     * update_draft: the new version is saved with the same Message-ID and the attachments, the old one goes to the
     * trash (or stays, without MOVE); a stale UID afterwards points to the current version.
     */
    public function testUpdateDraftReplacesTheDraftAndKeepsItsAttachments(): void
    {
        $imap = self::admin();
        self::assertNotNull($imap);
        $prefix = self::personalNamespace($imap);
        $drafts = $prefix . 'update-drafts-' . bin2hex(random_bytes(3));
        $trash = $prefix . 'update-trash-' . bin2hex(random_bytes(3));
        foreach ([$drafts, $trash] as $folder) {
            $imap->createFolder(ImapMailbox::encodeName($folder))->validatedData();
        }
        $eml = (string) file_get_contents(dirname(__DIR__) . '/fixtures/mail/attachment.eml');
        $imap->appendMessage(ImapMailbox::encodeName($drafts), $eml, ['\\Draft', '\\Seen'])->validatedData();
        $imap->logout();
        $account = new Account(
            'default',
            'test@example.com',
            'test-password',
            self::host(),
            self::port(),
            'ssl',
            null,
            $drafts,
        );
        $tool = new UpdateDraftTool(
            $this->mailbox,
            $account,
            new MailPolicy(trashFolder: $trash),
            new DateTimeZone('Europe/Zurich'),
        );
        $before = $this->mailbox->message($drafts, 1, 20000, false, null);
        self::assertNotNull($before);
        self::assertTrue($before->draft);

        $result = $tool->call([
            'uid' => 1,
            'uidvalidity' => $before->uidValidity,
            'message_id' => 'attach-1@example.com',
            'body' => "Grüezi\n\nNeue Fassung.",
        ])->toArray();

        self::assertFalse($result['isError'], json_encode($result, JSON_THROW_ON_ERROR));
        $out = $result['structuredContent'];
        $newUid = $out['uid'];
        self::assertIsInt($newUid);
        $after = $this->mailbox->message($drafts, $newUid, 20000, false, null);
        self::assertNotNull($after);
        self::assertSame("Grüezi\n\nNeue Fassung.", $after->body);
        self::assertSame('attach-1@example.com', $after->messageId);
        self::assertSame('見積書の送付', $after->subject);
        self::assertTrue($after->draft);
        self::assertCount(2, $after->attachments);
        $pdf = $this->mailbox->attachment($drafts, $newUid, 1, 1_000_000, null);
        $original = $this->mailbox->attachment(self::$folder, self::$uids['attachment'], 1, 1_000_000, null);
        self::assertSame($original?->content, $pdf?->content);
        self::assertSame('見積書.pdf', $pdf?->filename);

        $port = getenv('IMAP_TEST_PORT');
        if ($port === false || $port === '' || $port === '3993') {
            // Courier has no MOVE: the old version stays, nothing is deleted.
            self::assertSame('kept', $out['previous_version']);
            self::assertSame([1, $newUid], $this->mailbox->search($drafts, new SearchCriteria())->uids);

            return;
        }
        self::assertSame('moved_to_trash', $out['previous_version']);
        self::assertSame([$newUid], $this->mailbox->search($drafts, new SearchCriteria())->uids);
        self::assertCount(1, $this->mailbox->search($trash, new SearchCriteria())->uids, 'in the trash, not deleted');

        $stale = $tool->call([
            'uid' => 1,
            'uidvalidity' => $before->uidValidity,
            'message_id' => 'attach-1@example.com',
            'body' => 'Agent',
        ])->toArray();
        self::assertTrue($stale['isError']);
        self::assertStringContainsString(sprintf('current version is uid %d', $newUid), $stale['content'][0]['text']);
    }

    public function testUnknownUidIsNull(): void
    {
        self::assertNull($this->mailbox->message(self::$folder, 9999, 100, false, null));
    }

    public function testChangedUidValidityIsDetected(): void
    {
        $current = $this->mailbox->search(self::$folder, new SearchCriteria())->uidValidity;

        $this->expectException(MailException::class);
        $this->expectExceptionMessage('have changed');

        $this->mailbox->message(self::$folder, 1, 100, false, $current + 1);
    }

    public function testUnknownFolder(): void
    {
        $this->expectException(MailException::class);
        $this->expectExceptionMessage("Folder '存在しないフォルダ' does not exist");

        $this->mailbox->search('存在しないフォルダ', new SearchCriteria());
    }

    public function testWrongPasswordIsALoginError(): void
    {
        $account = new Account('default', 'test@example.com', 'wrong-password', self::host(), self::port(), 'ssl');
        $mailbox = new ImapMailbox($account, 5, false);
        $logged = ini_set('error_log', '/dev/null');

        try {
            $mailbox->listFolders();
            self::fail('Expected MailException');
        } catch (MailException $e) {
            self::assertStringContainsString('rejected the login', $e->getMessage());
            self::assertStringNotContainsString('wrong-password', $e->getMessage());
        } finally {
            ini_set('error_log', (string) $logged);
        }
    }

    public function testSelfSignedCertificateIsRejectedByDefault(): void
    {
        $mailbox = new ImapMailbox(self::account(), 5); // verification on, as in production
        $logged = ini_set('error_log', '/dev/null');

        try {
            $mailbox->listFolders();
            self::fail('Expected MailException');
        } catch (MailException $e) {
            self::assertStringContainsString('Could not connect', $e->getMessage());
        } finally {
            ini_set('error_log', (string) $logged);
        }
    }

    private function draftTool(): SaveDraftTool
    {
        $account = new Account(
            'default',
            'test@example.com',
            'test-password',
            self::host(),
            self::port(),
            'ssl',
            '山田 太郎',
            self::$drafts,
        );

        return new SaveDraftTool($this->mailbox, $account, new MailPolicy(), new DateTimeZone('Asia/Tokyo'), 'ja');
    }

    private function message(string $fixture): MessageDetail
    {
        $message = $this->mailbox->message(self::$folder, self::$uids[$fixture], 20000, false, null);
        self::assertNotNull($message);

        return $message;
    }

    private function summary(int $uid): MessageSummary
    {
        $mailbox = new ImapMailbox(self::account(), 5, false);
        try {
            return $mailbox->summaries(self::$folder, [$uid], 0, Deadline::in(25))[0];
        } finally {
            $mailbox->close();
        }
    }

    private static function account(): Account
    {
        return new Account('default', 'test@example.com', 'test-password', self::host(), self::port(), 'ssl');
    }

    /**
     * A raw connection for setting up fixtures. The test server's certificate is self-signed.
     */
    /**
     * The personal namespace prefix (RFC 2342), e.g. "INBOX." on Courier; "" when the server has no NAMESPACE.
     */
    private static function personalNamespace(ImapProtocol $imap): string
    {
        try {
            $lines = $imap->requestAndResponse('NAMESPACE', [], true)->validatedData();
        } catch (\Throwable) {
            return '';
        }
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_string($line) && preg_match('/NAMESPACE \(\("([^"]*)"/', $line, $m) === 1) {
                return $m[1];
            }
        }

        return '';
    }

    private static function admin(): ?ImapProtocol
    {
        try {
            $imap = new ImapProtocol(WebklexConfig::make([]), false, 'ssl');
            $imap->setConnectionTimeout(5);
            $imap->connect(self::host(), self::port());
            $imap->login('test@example.com', 'test-password')->validatedData();

            return $imap;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function host(): string
    {
        $host = getenv('IMAP_TEST_HOST');

        return is_string($host) && $host !== '' ? $host : '127.0.0.1';
    }

    private static function port(): int
    {
        $port = getenv('IMAP_TEST_PORT');

        return is_string($port) && ctype_digit($port) ? (int) $port : 3993;
    }
}
