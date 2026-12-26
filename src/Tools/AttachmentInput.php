<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Mail\AttachmentContent;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Policy\MailPolicy;

/**
 * The 'attachments' argument of save_draft, update_draft and prepare_email (SPEC.md 6 "Attachments").
 *
 * Each item is either a reference to an attachment of an existing email, whose bytes the server copies
 * ({"from": {"folder", "uid", "uidvalidity", "index"}}), or a file the client supplies
 * ({"filename", "content_type", "base64"}). Nothing is read from the server's file system or from URLs.
 */
final class AttachmentInput
{
    public const MAX_COUNT = 10;
    /** Per attachment, decoded. */
    public const MAX_BYTES = 5_242_880;
    /** All attachments of one message together, decoded. */
    public const MAX_TOTAL_BYTES = 15_728_640;
    private const MAX_UID = 4_294_967_295;
    private const CONTENT_TYPE = '/^[a-z0-9][a-z0-9!#$&^_.+-]{0,126}\/[a-z0-9][a-z0-9!#$&^_.+-]{0,126}$/i';

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $int = static fn (string $description): array => [
            'type' => 'integer',
            'minimum' => 1,
            'maximum' => self::MAX_UID,
            'description' => $description,
        ];

        return [
            'type' => 'array',
            'maxItems' => self::MAX_COUNT,
            'description' => sprintf(
                'Files to attach (at most %d, %d bytes each, %d together). Either copy an attachment of an '
                . 'existing email with {"from": {folder, uid, uidvalidity, index}} (index from get_email), or '
                . 'supply a file with {filename, content_type, base64}.',
                self::MAX_COUNT,
                self::MAX_BYTES,
                self::MAX_TOTAL_BYTES,
            ),
            'items' => [
                'type' => 'object',
                'properties' => [
                    'from' => [
                        'type' => 'object',
                        'properties' => [
                            'folder' => ['type' => 'string', 'maxLength' => 255, 'default' => 'INBOX'],
                            'uid' => $int('uid of the email that has the attachment'),
                            'uidvalidity' => $int('uidvalidity of its folder'),
                            'index' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                        ],
                        'required' => ['uid', 'uidvalidity', 'index'],
                        'additionalProperties' => false,
                    ],
                    'filename' => ['type' => 'string', 'maxLength' => 255],
                    'content_type' => ['type' => 'string', 'maxLength' => 255, 'default' => 'application/octet-stream'],
                    'base64' => ['type' => 'string', 'description' => 'The file content, base64-encoded'],
                ],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * @param int $alreadyBytes bytes of attachments the message has besides these (kept or forwarded ones)
     *
     * @return list<AttachmentContent>
     *
     * @throws InvalidToolArguments for malformed items, disallowed folders and size limits
     * @throws MailException when a referenced email or attachment cannot be read
     */
    public static function resolve(mixed $value, Mailbox $mailbox, MailPolicy $policy, int $alreadyBytes = 0): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidToolArguments("'attachments' must be a list");
        }
        if (count($value) > self::MAX_COUNT) {
            throw new InvalidToolArguments(sprintf('At most %d attachments', self::MAX_COUNT));
        }
        $out = [];
        $total = $alreadyBytes;
        foreach ($value as $i => $item) {
            $name = sprintf("'attachments[%d]'", $i);
            if (!is_array($item) || array_is_list($item)) {
                throw new InvalidToolArguments($name . ' must be an object');
            }
            $attachment = array_key_exists('from', $item)
                ? self::fromEmail($item, $name, $mailbox, $policy)
                : self::fromClient($item, $name);
            $total += $attachment->size();
            if ($total > self::MAX_TOTAL_BYTES) {
                throw new InvalidToolArguments(sprintf(
                    'The attachments are larger than %d bytes together',
                    self::MAX_TOTAL_BYTES,
                ));
            }
            $out[] = $attachment;
        }

        return $out;
    }

    /**
     * What the preview and the tool results show of each attachment.
     *
     * @param list<AttachmentContent> $attachments
     *
     * @return list<array{filename: string, content_type: string, size: int, sha256: string}>
     */
    public static function describe(array $attachments): array
    {
        return array_map(static fn (AttachmentContent $a): array => [
            'filename' => $a->filename ?? 'attachment',
            'content_type' => $a->contentType,
            'size' => $a->size(),
            'sha256' => hash('sha256', $a->content),
        ], $attachments);
    }

    /** @return array<string, mixed> */
    public static function describeSchema(): array
    {
        return [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'filename' => ['type' => 'string'],
                    'content_type' => ['type' => 'string'],
                    'size' => ['type' => 'integer'],
                    'sha256' => ['type' => 'string'],
                ],
                'required' => ['filename', 'content_type', 'size', 'sha256'],
            ],
        ];
    }

    /**
     * @param list<AttachmentContent> $attachments
     */
    public static function totalBytes(array $attachments): int
    {
        return array_sum(array_map(static fn (AttachmentContent $a): int => $a->size(), $attachments));
    }

    /** @param array<mixed> $item */
    private static function fromEmail(
        array $item,
        string $name,
        Mailbox $mailbox,
        MailPolicy $policy,
    ): AttachmentContent {
        if (array_diff(array_keys($item), ['from']) !== []) {
            throw new InvalidToolArguments($name . ": 'from' cannot be combined with a supplied file");
        }
        $from = $item['from'];
        if (!is_array($from) || array_is_list($from)) {
            throw new InvalidToolArguments($name . ".from must be an object");
        }
        $args = new Arguments($from, ['folder', 'uid', 'uidvalidity', 'index']);
        $folder = $args->folder();
        $uid = $args->requiredInt('uid', 1, self::MAX_UID);
        $uidValidity = $args->requiredInt('uidvalidity', 1, self::MAX_UID);
        $index = $args->requiredInt('index', 1, 1000);
        if (!$policy->isFolderAllowed($folder)) {
            throw new InvalidToolArguments(
                sprintf("%s: folder '%s' is not allowed by the server policy", $name, $folder),
            );
        }
        $attachment = $mailbox->attachment($folder, $uid, $index, self::MAX_BYTES, $uidValidity);
        if ($attachment === null) {
            throw new InvalidToolArguments(sprintf(
                "%s: no email with uid %d in folder '%s'; search again",
                $name,
                $uid,
                $folder,
            ));
        }

        return $attachment;
    }

    /** @param array<mixed> $item */
    private static function fromClient(array $item, string $name): AttachmentContent
    {
        $args = new Arguments($item, ['filename', 'content_type', 'base64']);
        $filename = $args->string('filename', 255);
        if ($filename === null || trim($filename) === '' || preg_match('/[\x00-\x1f\x7f\/\\\\]/u', $filename) === 1) {
            throw new InvalidToolArguments($name . ": 'filename' is required and must not contain / \\ or control "
                . 'characters');
        }
        $type = strtolower($args->string('content_type', 255, 'application/octet-stream') ?? '');
        if (preg_match(self::CONTENT_TYPE, $type) !== 1) {
            throw new InvalidToolArguments($name . ": 'content_type' must be a MIME type such as text/csv");
        }
        $encoded = $item['base64'] ?? null;
        if (!is_string($encoded) || $encoded === '') {
            throw new InvalidToolArguments($name . ": 'base64' is required");
        }
        if (strlen($encoded) > intdiv(self::MAX_BYTES * 4, 3) + 8192) {
            throw new InvalidToolArguments(sprintf('%s is larger than %d bytes', $name, self::MAX_BYTES));
        }
        $content = base64_decode((string) preg_replace('/\s+/', '', $encoded), true);
        if ($content === false || $content === '') {
            throw new InvalidToolArguments($name . ": 'base64' is not valid base64");
        }
        if (strlen($content) > self::MAX_BYTES) {
            throw new InvalidToolArguments(sprintf('%s is larger than %d bytes', $name, self::MAX_BYTES));
        }

        return new AttachmentContent(trim($filename), $type, $content);
    }
}
