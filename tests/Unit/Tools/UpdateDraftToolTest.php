<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Address;
use Cartwright\ImapMcp\Mail\AttachmentContent;
use Cartwright\ImapMcp\Mail\AttachmentInfo;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageDetail;
use Cartwright\ImapMcp\Mail\Mime\DraftBuilder;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Policy\ToolPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\MailFixtures;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\UpdateDraftTool;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(UpdateDraftTool::class)]
#[CoversClass(DraftBuilder::class)]
final class UpdateDraftToolTest extends TestCase
{
    private const DRAFTS = 'INBOX.Drafts';

    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        $this->mailbox = new FakeMailbox();
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true),
            new FolderInfo(self::DRAFTS, '.', 'drafts', true),
            new FolderInfo('INBOX.Trash', '.', 'trash', true),
        ];
        $this->mailbox->uidValidity = ['INBOX' => 100, self::DRAFTS => 200, 'INBOX.Trash' => 300];
        $this->addDraft(5);
        $this->mailbox->nextUid = 6;
    }

    public function testKeepsWhatIsNotGivenAndMovesTheOldVersionToTheTrash(): void
    {
        $result = $this->tool()->call([
            'uid' => 5,
            'uidvalidity' => 200,
            'message_id' => '<draft-1@example.com>',
            'body' => "Neuer Text\nZeile zwei",
        ])->toArray();

        self::assertFalse($result['isError'], json_encode($result, JSON_THROW_ON_ERROR));
        $out = $result['structuredContent'];
        self::assertSame(6, $out['uid']);
        self::assertSame(5, $out['previous_uid']);
        self::assertSame('moved_to_trash', $out['previous_version']);
        self::assertSame('INBOX.Trash', $out['trash_folder']);
        self::assertSame('draft-1@example.com', $out['message_id'], 'the Message-ID is kept');
        self::assertSame(['Marc <marc@example.org>'], $out['to']);
        self::assertSame('Offerte', $out['subject']);
        self::assertSame([[
            'filename' => 'Offerte.pdf',
            'content_type' => 'application/pdf',
            'size' => 16,
            'sha256' => hash('sha256', '%PDF-1.7 Offerte'),
        ]], $out['attachments']);
        self::assertNull($out['warning']);

        self::assertCount(1, $this->mailbox->appended);
        $message = $this->mailbox->appended[0]['message'];
        self::assertSame(self::DRAFTS, $this->mailbox->appended[0]['folder']);
        self::assertStringContainsString('Message-ID: <draft-1@example.com>', $message);
        self::assertStringContainsString('In-Reply-To: <orig@example.org>', $message);
        self::assertStringContainsString('References: <root@example.org> <orig@example.org>', $message);
        self::assertStringContainsString('Neuer Text', $message);
        self::assertStringContainsString('filename=Offerte.pdf', $message);
        self::assertStringContainsString(base64_encode('%PDF-1.7 Offerte'), $message);
        self::assertSame(
            [['folder' => self::DRAFTS, 'uids' => [5], 'toFolder' => 'INBOX.Trash', 'uidValidity' => 200]],
            $this->mailbox->moves,
            'the old version is moved only after the new one was saved',
        );
    }

    public function testChangesRecipientsAndSubjectAndRemovesAnAttachment(): void
    {
        $out = $this->tool()->call([
            'uid' => 5,
            'uidvalidity' => 200,
            'to' => ['anna@example.org'],
            'cc' => ['Ben <ben@example.org>'],
            'subject' => 'Offerte v2',
            'remove_attachments' => [1],
        ])->structured ?? [];

        self::assertSame(['anna@example.org'], $out['to']);
        self::assertSame(['Ben <ben@example.org>'], $out['cc']);
        self::assertSame('Offerte v2', $out['subject']);
        self::assertSame([], $out['attachments']);
        $message = $this->mailbox->appended[0]['message'];
        self::assertStringContainsString('Alter Text', $message, 'body kept');
        self::assertStringNotContainsString('Offerte.pdf', $message);
    }

    public function testAddsAttachmentsAfterTheKeptOnes(): void
    {
        $this->mailbox->details['INBOX'][3] = MailFixtures::detail(3);
        $this->mailbox->attachmentContents['INBOX'][3] = [new AttachmentContent('Plan.png', 'image/png', 'PNGDATA')];

        $out = $this->tool()->call([
            'uid' => 5,
            'uidvalidity' => 200,
            'attachments' => [
                ['from' => ['uid' => 3, 'uidvalidity' => 100, 'index' => 1]],
                ['filename' => 'Liste.csv', 'content_type' => 'text/csv', 'base64' => base64_encode("a;b\n1;2\n")],
            ],
        ])->structured ?? [];

        self::assertSame(['Offerte.pdf', 'Plan.png', 'Liste.csv'], array_column($out['attachments'], 'filename'));
        self::assertSame(hash('sha256', "a;b\n1;2\n"), $out['attachments'][2]['sha256']);
        $message = $this->mailbox->appended[0]['message'];
        self::assertStringContainsString(base64_encode('PNGDATA'), $message);
        self::assertStringContainsString('filename=Liste.csv', $message);
    }

    public function testADraftChangedInTheMailClientIsNotOverwritten(): void
    {
        // The mail client saved uid 9 with the same Message-ID and removed uid 5.
        $this->addDraft(9, 'Vom Benutzer geändert');
        unset($this->mailbox->details[self::DRAFTS][5], $this->mailbox->summaries[self::DRAFTS][5]);

        $result = $this->tool()->call([
            'uid' => 5,
            'uidvalidity' => 200,
            'message_id' => 'draft-1@example.com',
            'body' => 'Agent',
        ])->toArray();

        self::assertTrue($result['isError']);
        self::assertStringContainsString('current version is uid 9 (uidvalidity 200)', $result['content'][0]['text']);
        self::assertSame([], $this->mailbox->appended);
        self::assertSame([], $this->mailbox->moves);
    }

    public function testAVersionFlaggedDeletedCountsAsChanged(): void
    {
        $this->addDraft(5, deleted: true);
        $this->addDraft(9, 'Neu');

        $result = $this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'Agent'])->toArray();

        self::assertTrue($result['isError']);
        self::assertStringContainsString('uid 9', $result['content'][0]['text'], 'found by its own Message-ID');
        self::assertSame([], $this->mailbox->appended);
    }

    public function testAGoneDraftWithoutNewVersionAsksToSearchAgain(): void
    {
        $result = $this->tool()->call(['uid' => 77, 'uidvalidity' => 200, 'body' => 'x'])->toArray();
        self::assertTrue($result['isError']);
        self::assertStringContainsString('no longer in', $result['content'][0]['text']);

        $changed = $this->tool()->call(['uid' => 5, 'uidvalidity' => 201, 'body' => 'x'])->toArray();
        self::assertTrue($changed['isError']);
        self::assertSame([], $this->mailbox->appended);
    }

    public function testAnotherEmailUnderTheUidIsRefused(): void
    {
        $result = $this->tool()->call([
            'uid' => 5,
            'uidvalidity' => 200,
            'message_id' => 'other@example.com',
            'body' => 'x',
        ])->toArray();

        self::assertTrue($result['isError']);
        self::assertSame([], $this->mailbox->appended);
    }

    public function testHtmlOrCutBodiesNeedANewBody(): void
    {
        $this->addDraft(5, format: MessageDetail::FORMAT_HTML);

        $refused = $this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'subject' => 'Neu'])->toArray();
        self::assertTrue($refused['isError']);
        self::assertStringContainsString('pass the complete new body', $refused['content'][0]['text']);

        $ok = $this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'Neu'])->toArray();
        self::assertFalse($ok['isError']);
    }

    public function testTheOldVersionIsKeptWhenItCannotBeMovedToTheTrash(): void
    {
        $this->mailbox->moveSupported = false;
        $noMove = $this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x'])->structured ?? [];
        self::assertSame('kept', $noMove['previous_version']);
        self::assertStringContainsString('two versions', $noMove['warning']);
        self::assertCount(1, $this->mailbox->appended, 'the new version is saved anyway');

        $this->mailbox->moveSupported = true;
        $this->mailbox->folders[] = new FolderInfo('INBOX.Deleted Messages', '.', 'trash', true);
        $ambiguous = $this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x'])->structured ?? [];
        self::assertSame('kept', $ambiguous['previous_version']);

        $configured = $this->tool(new MailPolicy(trashFolder: 'INBOX.Trash'))
            ->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x'])->structured ?? [];
        self::assertSame('moved_to_trash', $configured['previous_version']);
    }

    public function testAnOldVersionThatDisappearsWhileSavingIsReported(): void
    {
        unset($this->mailbox->summaries[self::DRAFTS][5]); // move() finds nothing to move

        $out = $this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x'])->structured ?? [];

        self::assertSame('already_gone', $out['previous_version']);
        self::assertStringContainsString('two versions', $out['warning']);
    }

    public function testAFailedSaveChangesNothing(): void
    {
        $this->mailbox->attachmentContents[self::DRAFTS][5] = [];
        $result = $this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x'])->toArray();

        self::assertTrue($result['isError']);
        self::assertSame([], $this->mailbox->appended);
        self::assertSame([], $this->mailbox->moves);
    }

    public function testTooLargeKeptAttachmentsAreRefused(): void
    {
        $this->mailbox->attachmentContents[self::DRAFTS][5] = [new AttachmentContent(
            'big.bin',
            'application/octet-stream',
            str_repeat('x', UpdateDraftTool::MAX_KEPT_ATTACHMENT_BYTES + 1),
        )];

        $result = $this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x'])->toArray();

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Nothing was changed', $result['content'][0]['text']);
        self::assertSame([], $this->mailbox->appended);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'no uid' => [['uidvalidity' => 200, 'body' => 'x']];
        yield 'no uidvalidity' => [['uid' => 5, 'body' => 'x']];
        yield 'bad address' => [['uid' => 5, 'uidvalidity' => 200, 'to' => ['not an address']]];
        yield 'no recipients left' => [['uid' => 5, 'uidvalidity' => 200, 'to' => []]];
        yield 'unknown attachment' => [['uid' => 5, 'uidvalidity' => 200, 'remove_attachments' => [2]]];
        yield 'duplicate index' => [['uid' => 5, 'uidvalidity' => 200, 'remove_attachments' => [1, 1]]];
        yield 'string index' => [['uid' => 5, 'uidvalidity' => 200, 'remove_attachments' => ['1']]];
        yield 'folder' => [['uid' => 5, 'uidvalidity' => 200, 'folder' => 'INBOX']];
        yield 'send' => [['uid' => 5, 'uidvalidity' => 200, 'send' => true]];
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
            self::assertSame([], $this->mailbox->appended);
            self::assertSame([], $this->mailbox->moves);
        }
    }

    public function testErrorsFromTheServer(): void
    {
        $this->mailbox->failWith = MailException::unavailable();
        self::assertTrue($this->tool()->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x'])->toArray()['isError']);

        $this->mailbox->failWith = null;
        $policy = new MailPolicy(allowedFolders: ['INBOX']);
        self::assertTrue($this->tool($policy)->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x'])
            ->toArray()['isError']);
        self::assertSame([], $this->mailbox->appended);
    }

    public function testDefinitionPolicyAndAudit(): void
    {
        $tool = $this->tool();
        self::assertSame('update_draft', $tool->name());
        self::assertSame(['uid', 'uidvalidity'], $tool->definition()['inputSchema']['required']);
        self::assertFalse((new ToolPolicy())->isEnabled('update_draft'));
        $audit = $tool->auditArguments(['uid' => 5, 'uidvalidity' => 200, 'body' => 'geheim', 'subject' => 'S']);
        self::assertSame(5, $audit['uid']);
        self::assertSame(['subject', 'body'], $audit['changed']);
        self::assertSame(6, $audit['body_chars']);
        self::assertStringNotContainsString('geheim', json_encode($audit, JSON_THROW_ON_ERROR));
        $result = $tool->call(['uid' => 5, 'uidvalidity' => 200, 'body' => 'x']);
        self::assertSame(['previous_version' => 'moved_to_trash', 'attachment_count' => 1], $result->audit);
    }

    private function addDraft(
        int $uid,
        string $body = 'Alter Text',
        bool $deleted = false,
        string $format = MessageDetail::FORMAT_TEXT,
    ): void {
        $this->mailbox->details[self::DRAFTS][$uid] = new MessageDetail(
            $uid,
            200,
            new DateTimeImmutable('2026-12-20T10:00:00+00:00'),
            [new Address('user@example.com')],
            [new Address('marc@example.org', 'Marc')],
            [],
            [],
            'Offerte',
            'draft-1@example.com',
            'orig@example.org',
            ['root@example.org', 'orig@example.org'],
            true,
            false,
            $body,
            $format,
            false,
            [new AttachmentInfo('Offerte.pdf', 'application/pdf', 100)],
            draft: true,
            deleted: $deleted,
        );
        $this->mailbox->summaries[self::DRAFTS][$uid] = MailFixtures::summary($uid);
        $this->mailbox->attachmentContents[self::DRAFTS][$uid] = [
            new AttachmentContent('Offerte.pdf', 'application/pdf', '%PDF-1.7 Offerte'),
        ];
    }

    private function tool(?MailPolicy $policy = null): UpdateDraftTool
    {
        return new UpdateDraftTool(
            $this->mailbox,
            new Account('user@example.com', 'user@example.com', 'pw', 'mail.example.net', 993, 'ssl'),
            $policy ?? new MailPolicy(),
            new DateTimeZone('Europe/Zurich'),
        );
    }
}
