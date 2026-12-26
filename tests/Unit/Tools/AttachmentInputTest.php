<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Mail\AttachmentContent;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\MailFixtures;
use Cartwright\ImapMcp\Tools\AttachmentInput;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AttachmentInput::class)]
final class AttachmentInputTest extends TestCase
{
    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        $this->mailbox = new FakeMailbox();
        $this->mailbox->details['INBOX'][7] = MailFixtures::detail(7);
        $this->mailbox->attachmentContents['INBOX'][7] = [new AttachmentContent('a.pdf', 'application/pdf', 'PDF')];
    }

    public function testReferencesAndSuppliedFilesInOrder(): void
    {
        $out = AttachmentInput::resolve([
            ['from' => ['folder' => 'INBOX', 'uid' => 7, 'uidvalidity' => 100, 'index' => 1]],
            ['filename' => ' Bericht 2026.txt ', 'content_type' => 'Text/Plain', 'base64' => "SGFs\nbG8="],
            ['filename' => 'blob', 'base64' => 'AAE='],
        ], $this->mailbox, new MailPolicy());

        self::assertSame(['a.pdf', 'Bericht 2026.txt', 'blob'], array_map(
            static fn (AttachmentContent $a): ?string => $a->filename,
            $out,
        ));
        self::assertSame('text/plain', $out[1]->contentType);
        self::assertSame('Hallo', $out[1]->content);
        self::assertSame('application/octet-stream', $out[2]->contentType);
        self::assertSame([], AttachmentInput::resolve(null, $this->mailbox, new MailPolicy()));
        self::assertSame(
            [['filename' => 'blob', 'content_type' => 'application/octet-stream', 'size' => 2,
                'sha256' => hash('sha256', "\x00\x01")]],
            AttachmentInput::describe([$out[2]]),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalid(): iterable
    {
        yield 'not a list' => [['filename' => 'a', 'base64' => 'eA==']];
        $file = ['filename' => 'a', 'base64' => 'eA=='];
        yield 'too many' => [array_fill(0, AttachmentInput::MAX_COUNT + 1, $file)];
        yield 'item not an object' => [['eA==']];
        yield 'no filename' => [[['base64' => 'eA==']]];
        yield 'path in filename' => [[['filename' => '../x', 'base64' => 'eA==']]];
        yield 'backslash in filename' => [[['filename' => 'a\\b', 'base64' => 'eA==']]];
        yield 'control character' => [[['filename' => "a\nb", 'base64' => 'eA==']]];
        yield 'bad content type' => [[['filename' => 'a', 'content_type' => 'text', 'base64' => 'eA==']]];
        yield 'header injection in type' => [[$file + ['content_type' => "text/plain\r\nX: y"]]];
        yield 'no content' => [[['filename' => 'a']]];
        yield 'invalid base64' => [[['filename' => 'a', 'base64' => 'not*base64']]];
        yield 'empty file' => [[['filename' => 'a', 'base64' => '']]];
        yield 'url' => [[['filename' => 'a', 'url' => 'https://example.com/a']]];
        yield 'path' => [[['filename' => 'a', 'path' => '/etc/passwd']]];
        $from = ['uid' => 7, 'uidvalidity' => 100, 'index' => 1];
        yield 'from mixed with file' => [[['from' => $from, 'base64' => 'eA==']]];
        yield 'from without index' => [[['from' => ['uid' => 7, 'uidvalidity' => 100]]]];
        yield 'unknown email' => [[['from' => ['uid' => 8, 'uidvalidity' => 100, 'index' => 1]]]];
        $tooLarge = base64_encode(str_repeat('x', AttachmentInput::MAX_BYTES + 1));
        yield 'too large' => [[['filename' => 'a', 'base64' => $tooLarge]]];
    }

    #[DataProvider('invalid')]
    public function testInvalidItemsAreRejected(mixed $value): void
    {
        $this->expectException(InvalidToolArguments::class);
        AttachmentInput::resolve($value, $this->mailbox, new MailPolicy());
    }

    public function testTotalSizeFolderPolicyAndServerErrors(): void
    {
        $big = base64_encode(str_repeat('x', AttachmentInput::MAX_BYTES));
        try {
            AttachmentInput::resolve(
                [['filename' => 'a', 'base64' => $big], ['filename' => 'b', 'base64' => $big]],
                $this->mailbox,
                new MailPolicy(),
                AttachmentInput::MAX_TOTAL_BYTES - AttachmentInput::MAX_BYTES - 1,
            );
            self::fail('Expected the total limit');
        } catch (InvalidToolArguments $e) {
            self::assertStringContainsString('together', $e->getMessage());
        }

        try {
            AttachmentInput::resolve(
                [['from' => ['uid' => 7, 'uidvalidity' => 100, 'index' => 1]]],
                $this->mailbox,
                new MailPolicy(allowedFolders: ['Other']),
            );
            self::fail('Expected the folder policy');
        } catch (InvalidToolArguments $e) {
            self::assertStringContainsString('not allowed', $e->getMessage());
        }

        $this->expectException(MailException::class);
        AttachmentInput::resolve(
            [['from' => ['uid' => 7, 'uidvalidity' => 100, 'index' => 2]]],
            $this->mailbox,
            new MailPolicy(),
        );
    }
}
