<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Mail\AttachmentContent;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageDetail;
use Cartwright\ImapMcp\Policy\MailPolicy;

/**
 * The forward_* arguments of save_draft and prepare_email: forward an existing email inline, with its attachments.
 */
final class ForwardInput
{
    public const ARGUMENTS = ['forward_uid', 'forward_folder', 'forward_uidvalidity', 'forward_attachments'];
    private const MAX_UID = 4_294_967_295;

    /** @return array<string, array<string, mixed>> */
    public static function properties(): array
    {
        return [
            'forward_uid' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_UID,
                'description' => 'Forward this email: its text is added below the body with From, Date, Subject and '
                    . 'To, and its attachments are attached',
            ],
            'forward_folder' => ['type' => 'string', 'maxLength' => 255, 'default' => 'INBOX'],
            'forward_uidvalidity' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_UID,
                'description' => 'Required with forward_uid',
            ],
            'forward_attachments' => [
                'type' => 'boolean',
                'default' => true,
                'description' => 'Attach the forwarded email\'s attachments',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{0: MessageDetail, 1: list<AttachmentContent>}|null null when nothing is forwarded
     *
     * @throws InvalidToolArguments
     * @throws MailException
     */
    public static function resolve(
        Arguments $args,
        array $arguments,
        Mailbox $mailbox,
        MailPolicy $policy,
    ): ?array {
        $uid = $args->int('forward_uid', null, 1, self::MAX_UID);
        if ($uid === null) {
            foreach (['forward_folder', 'forward_uidvalidity', 'forward_attachments'] as $name) {
                if (array_key_exists($name, $arguments)) {
                    throw new InvalidToolArguments(sprintf("'%s' needs 'forward_uid'", $name));
                }
            }

            return null;
        }
        $folder = $args->folder('forward_folder');
        $uidValidity = $args->int('forward_uidvalidity', null, 1, self::MAX_UID);
        if ($uidValidity === null) {
            throw new InvalidToolArguments("'forward_uidvalidity' is required with 'forward_uid'");
        }
        $withAttachments = $args->bool('forward_attachments', true);
        if (!$policy->isFolderAllowed($folder)) {
            throw new InvalidToolArguments(sprintf("Folder '%s' is not allowed by the server policy", $folder));
        }
        $original = $mailbox->message($folder, $uid, $policy->bodyMaxChars, false, $uidValidity);
        if ($original === null) {
            throw new InvalidToolArguments(sprintf(
                "No email with uid %d in folder '%s' to forward; search again",
                $uid,
                $folder,
            ));
        }
        $attachments = [];
        $total = 0;
        if ($withAttachments) {
            foreach (array_keys($original->attachments) as $i) {
                $attachment = $mailbox->attachment($folder, $uid, $i + 1, AttachmentInput::MAX_BYTES, $uidValidity);
                if ($attachment === null) {
                    throw MailException::attachmentNotFound($i + 1);
                }
                $total += $attachment->size();
                if ($total > AttachmentInput::MAX_TOTAL_BYTES) {
                    throw new InvalidToolArguments(sprintf(
                        "The forwarded attachments are larger than %d bytes together; pass 'forward_attachments': "
                        . 'false',
                        AttachmentInput::MAX_TOTAL_BYTES,
                    ));
                }
                $attachments[] = $attachment;
            }
        }

        return [$original, $attachments];
    }
}
