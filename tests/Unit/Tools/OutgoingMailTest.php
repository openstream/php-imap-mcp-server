<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\AttachmentContent;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\Smtp\OutgoingMail;
use Cartwright\ImapMcp\Mail\Smtp\SendQueue;
use Cartwright\ImapMcp\Mail\Smtp\SmtpSender;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\MailFixtures;
use Cartwright\ImapMcp\Tests\Support\RecordingSender;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\OutgoingMailTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use DateTimeZone;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

final class OutgoingMailTest extends TestCase
{
    private TempDirectory $temp;
    private FakeMailbox $mailbox;
    private Account $account;
    private OutgoingMail $mail;
    private OutgoingMailTool $prepare;
    private OutgoingMailTool $send;
    private RecordingSender $sender;

    protected function setUp(): void
    {
        $this->temp = new TempDirectory();
        $this->mailbox = new FakeMailbox();
        $this->mailbox->folders = [new FolderInfo('Sent', '.', 'sent', true)];
        $this->mailbox->uidValidity['Sent'] = 1;
        $this->account = new Account('account', 'user@example.com', 'fake-password', 'mail.example.net', 993, 'ssl');
        $this->sender = new RecordingSender();
        $this->mail = $this->service();
        $this->prepare = new OutgoingMailTool($this->mail, false);
        $this->send = new OutgoingMailTool($this->mail, true);
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testPreparationReturnsFullPreviewWithoutNetworkOrImapWrites(): void
    {
        $this->mailbox->failWith = MailException::unavailable();
        $preview = $this->preview();
        self::assertSame('user@example.com', $preview['from']);
        self::assertSame('Grüsse – Prüfung', $preview['subject']);
        self::assertSame("Hallo\nDies ist nur ein Test.", $preview['body']);
        self::assertSame([], $this->sender->messages);
        self::assertSame([], $this->mailbox->sentCopies);
        self::assertSame([], $this->mailbox->appended);
        self::assertArrayNotHasKey('owner', $preview);
        self::assertArrayNotHasKey('message', $preview);
        $path = $this->temp->glob('outbox/*.json')[0];
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0700, fileperms(dirname($path)) & 0777);
        self::assertStringNotContainsString('fake-password', (string) file_get_contents($path));
    }

    public function testApprovedSendPersistsOneCopyAndCannotSendTwiceAcrossRequests(): void
    {
        $preview = $this->preview();
        $args = $this->approval($preview);
        $first = $this->send->call($args)->structured;
        self::assertSame('sent', $first['status'] ?? null);
        self::assertSame(42, $first['sent_uid'] ?? null);
        self::assertCount(1, $this->mailbox->sentCopies);
        self::assertSame($this->sender->messages[0], $this->mailbox->sentCopies[0]['message']);
        self::assertSame(['other@example.org', 'copy@example.org'], $this->sender->recipients);
        self::assertStringContainsString('Message-ID: <' . $preview['message_id'] . '>', $this->sender->messages[0]);
        // Fresh service and queue simulate a different FastCGI worker/request.
        $again = (new OutgoingMailTool($this->service(), true))->call($args)->structured;
        self::assertSame($first, $again);
        self::assertCount(1, $this->sender->messages);
        $receipt = (string) file_get_contents($this->temp->glob('outbox/*.json')[0]);
        self::assertStringNotContainsString('Hallo', $receipt);
        self::assertStringNotContainsString('other@example.org', $receipt);
    }

    public function testMissingConfirmationDoesNotSend(): void
    {
        $preview = $this->preview();
        try {
            $this->send->call(['send_id' => $preview['send_id'], 'confirmation' => 'yes']);
            self::fail('Confirmation should be rejected');
        } catch (InvalidToolArguments) {
            self::assertSame([], $this->sender->messages);
        }
    }

    public function testChangedContentCannotBeAddedToConfirmedSend(): void
    {
        $preview = $this->preview();
        $this->expectException(InvalidToolArguments::class);
        $this->send->call($this->approval($preview) + ['body' => 'Changed after approval']);
    }

    public function testSendIsBoundToOriginalOauthGrant(): void
    {
        $preview = $this->preview();
        $other = new OutgoingMailTool($this->service('different-grant'), true);
        self::assertTrue($other->call($this->approval($preview))->isError);
        self::assertSame([], $this->sender->messages);
    }

    public function testExpiredPreviewIsScrubbedAndNeverSent(): void
    {
        $preview = $this->preview();
        $this->changeRecord(['expires_at' => time() - 1]);
        $result = $this->send->call($this->approval($preview));
        self::assertSame('expired', $result->structured['status'] ?? null);
        self::assertSame([], $this->sender->messages);
        self::assertStringNotContainsString('Hallo', (string) file_get_contents($this->temp->glob('outbox/*.json')[0]));
    }

    public function testUncertainSmtpFailureCannotBeRetried(): void
    {
        $preview = $this->preview();
        $this->sender->duringSend = static function (): void {
            throw new RuntimeException('Secret password and raw SMTP response must never reach client');
        };
        $result = $this->send->call($this->approval($preview));
        self::assertSame('unknown', $result->structured['status'] ?? null);
        self::assertStringNotContainsString('Secret', $result->text);
        $this->send->call($this->approval($preview));
        self::assertCount(1, $this->sender->messages);
        self::assertSame([], $this->mailbox->sentCopies);
    }

    public function testSentCopyFailureDoesNotRepeatAcceptedSmtpDelivery(): void
    {
        $preview = $this->preview();
        $this->sender->duringSend = function (): void {
            $this->mailbox->failWith = MailException::unavailable();
        };
        $result = $this->send->call($this->approval($preview));
        self::assertSame('sent_copy_failed', $result->structured['status'] ?? null);
        $this->send->call($this->approval($preview));
        self::assertCount(1, $this->sender->messages);
        self::assertStringContainsString('Do not send again', $result->text);
    }

    public function testParallelInvocationIsRefusedWhileSmtpRuns(): void
    {
        $preview = $this->preview();
        $this->sender->duringSend = function () use ($preview): void {
            $other = new OutgoingMailTool($this->service(), true);
            self::assertTrue($other->call($this->approval($preview))->isError);
        };
        self::assertSame('sent', $this->send->call($this->approval($preview))->structured['status'] ?? null);
        self::assertCount(1, $this->sender->messages);
    }

    public function testCrashMarkerPreventsAnySubsequentSmtpAttempt(): void
    {
        $preview = $this->preview();
        $this->changeRecord(['status' => 'sending']);
        $result = $this->send->call($this->approval($preview));
        self::assertSame('sending', $result->structured['status'] ?? null);
        self::assertSame([], $this->sender->messages);
    }

    public function testMissingOrAmbiguousSentFolderPreventsSmtp(): void
    {
        $preview = $this->preview();
        $this->mailbox->folders = [];
        self::assertTrue($this->send->call($this->approval($preview))->isError);
        $this->mailbox->folders = [
            new FolderInfo('Sent', '.', 'sent', true),
            new FolderInfo('Other Sent', '.', 'sent', true),
        ];
        self::assertTrue($this->send->call($this->approval($preview))->isError);
        self::assertSame([], $this->sender->messages);
    }

    public function testDeniedSentFolderPreventsSmtp(): void
    {
        $preview = $this->preview();
        $mail = $this->service(policy: new MailPolicy(['INBOX']));
        self::assertTrue((new OutgoingMailTool($mail, true))->call($this->approval($preview))->isError);
        self::assertSame([], $this->sender->messages);
    }

    public function testSmtpTransportRequiresCorrectTlsHostAndPortWithoutConnecting(): void
    {
        $transport = (new SmtpSender())->transport($this->account);
        $stream = $transport->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame('mail.example.net', $stream->getHost());
        self::assertSame(465, $stream->getPort());
        self::assertTrue($stream->isTLS());
        self::assertSame(10.0, $stream->getTimeout());
        self::assertTrue($stream->getStreamOptions()['ssl']['verify_peer']);
        self::assertTrue($stream->getStreamOptions()['ssl']['verify_peer_name']);
        self::assertSame('user@example.com', $transport->getUsername());
    }

    public function testForwardAndAttachmentsAreInThePreviewAndInTheSentMessage(): void
    {
        $this->mailbox->uidValidity['INBOX'] = 100;
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7, 'Originaltext');
        $this->mailbox->attachmentContents['INBOX'][7] = [
            new AttachmentContent('Offerte.pdf', 'application/pdf', '%PDF-1.7 offer'),
        ];
        $mail = new OutgoingMail(
            $this->account,
            $this->mailbox,
            new MailPolicy(),
            new SendQueue($this->temp->path . '/outbox'),
            $this->sender,
            'grant',
            new DateTimeZone('Europe/Zurich'),
            'de',
        );
        $preview = (new OutgoingMailTool($mail, false))->call([
            'to' => ['marc@example.org'],
            'body' => 'Zur Info.',
            'forward_uid' => 7,
            'forward_uidvalidity' => 100,
            'attachments' => [['filename' => 'Liste.csv', 'content_type' => 'text/csv', 'base64' => 'YTtiCg==']],
        ])->structured ?? [];

        self::assertSame('WG: 打ち合わせの日程について', $preview['subject']);
        $body = $preview['body'];
        self::assertStringContainsString("Zur Info.\n\n---------- Weitergeleitete Nachricht ---------\n", $body);
        self::assertStringContainsString("Von: 佐藤 花子 <hanako@example.com>\n", $body);
        self::assertStringContainsString("\nDatum: Mo., 9. Nov. 2026 um 2:15 Uhr\n", $body);
        self::assertStringContainsString("Originaltext\n", $preview['body']);
        self::assertSame([
            ['filename' => 'Offerte.pdf', 'content_type' => 'application/pdf', 'size' => 14,
                'sha256' => hash('sha256', '%PDF-1.7 offer')],
            ['filename' => 'Liste.csv', 'content_type' => 'text/csv', 'size' => 4, 'sha256' => hash('sha256', "a;b\n")],
        ], $preview['attachments']);
        self::assertStringContainsString('every attachment', $preview['instruction']);
        self::assertCount(0, $this->sender->messages, 'nothing sent yet');

        (new OutgoingMailTool($mail, true))->call($this->approval($preview));
        self::assertCount(1, $this->sender->messages);
        self::assertStringContainsString(base64_encode('%PDF-1.7 offer'), $this->sender->messages[0]);
        self::assertStringContainsString('filename=Liste.csv', $this->sender->messages[0]);
    }

    public function testUnreadableForwardsAreToolErrorsAndBadAttachmentsInvalid(): void
    {
        $this->mailbox->uidValidity['INBOX'] = 100;
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7);
        $changed = $this->prepare->call([
            'to' => ['a@example.org'], 'subject' => 's', 'body' => 'b', 'forward_uid' => 7, 'forward_uidvalidity' => 99,
        ]);
        self::assertTrue($changed->isError);
        self::assertStringContainsString('Nothing was prepared or sent', $changed->text);
        self::assertSame([], $this->temp->glob('outbox/*.json'));

        $this->expectException(InvalidToolArguments::class);
        $this->prepare->call([
            'to' => ['a@example.org'], 'subject' => 's', 'body' => 'b',
            'attachments' => [['filename' => '../etc/passwd', 'base64' => 'eA==']],
        ]);
    }

    public function testAuditArgumentsExcludeBodyRecipientsAndConfirmation(): void
    {
        $args = ['body' => 'private', 'confirmation' => 'secret', 'to' => ['private@example.org']];
        self::assertSame(
            ['operation' => 'prepare_email', 'attachment_count' => 0, 'forward_uid' => null],
            $this->prepare->auditArguments($args),
        );
        self::assertSame(['operation' => 'send_email'], $this->send->auditArguments($args));
    }

    public function testMaintenanceScrubsOnlyExpiredPreviewsAndRetainsReceipts(): void
    {
        $preview = $this->preview();
        $this->changeRecord(['expires_at' => time() - 1]);
        (new SendQueue($this->temp->path . '/outbox'))->purgeExpired();
        $result = $this->send->call($this->approval($preview));
        self::assertSame('expired', $result->structured['status'] ?? null);
        self::assertSame([], $this->sender->messages);
        self::assertStringNotContainsString('Hallo', (string) file_get_contents($this->temp->glob('outbox/*.json')[0]));
    }

    public function testUnknownAndInvalidIdsCannotAccessFiles(): void
    {
        foreach ([str_repeat('a', 32), '../private', ''] as $id) {
            self::assertTrue($this->send->call(['send_id' => $id, 'confirmation' => 'SEND ' . $id])->isError);
        }
        self::assertSame([], $this->sender->messages);
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('badArguments')]
    public function testInvalidMessagesAreRejectedBeforeAnySend(array $arguments): void
    {
        $this->expectException(InvalidToolArguments::class);
        $this->prepare->call($arguments);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badArguments(): iterable
    {
        $base = ['to' => ['other@example.org'], 'subject' => 'Hello', 'body' => 'Test'];
        yield 'header injection' => [array_replace($base, ['subject' => "Hello\r\nBcc: other@example.org"])];
        yield 'recipient injection' => [array_replace($base, ['to' => ["a@example.org\r\nX: bad"]])];
        yield 'invalid address' => [array_replace($base, ['to' => ['not an address']])];
        yield 'empty recipients' => [array_replace($base, ['to' => []])];
        yield 'too many recipients' => [array_replace($base, ['cc' => array_fill(0, 50, 'x@example.org')])];
        yield 'sender override' => [$base + ['from' => 'spoofed@example.org']];
        yield 'host override' => [$base + ['smtp_host' => 'evil.example.org']];
        yield 'unsupported attachment' => [$base + ['attachments' => ['file']]];
        yield 'body controls' => [array_replace($base, ['body' => "bad\0text"])];
        yield 'body too large' => [array_replace($base, ['body' => str_repeat('x', 100001)])];
    }

    /** @return array<string, mixed> */
    private function preview(): array
    {
        $result = $this->prepare->call([
            'to' => ['Other <other@example.org>'], 'cc' => ['copy@example.org'],
            'subject' => 'Grüsse – Prüfung', 'body' => "Hallo\nDies ist nur ein Test.",
        ]);
        self::assertFalse($result->isError);
        self::assertNotNull($result->structured);

        return $result->structured;
    }

    private function service(string $owner = 'grant', ?MailPolicy $policy = null): OutgoingMail
    {
        return new OutgoingMail(
            $this->account,
            $this->mailbox,
            $policy ?? new MailPolicy(),
            new SendQueue($this->temp->path . '/outbox'),
            $this->sender,
            $owner
        );
    }

    /** @param array<string, mixed> $preview
     * @return array<string, mixed>
     */
    private function approval(array $preview): array
    {
        return ['send_id' => $preview['send_id'], 'confirmation' => $preview['confirmation']];
    }

    /** @param array<string, mixed> $changes */
    private function changeRecord(array $changes): void
    {
        $path = $this->temp->glob('outbox/*.json')[0];
        $record = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        file_put_contents($path, json_encode(array_replace($record, $changes), JSON_THROW_ON_ERROR));
    }
}
