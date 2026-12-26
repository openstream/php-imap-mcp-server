<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\AttachmentContent;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageDetail;
use Cartwright\ImapMcp\Mail\Mime\DraftBuilder;
use Cartwright\ImapMcp\Policy\MailPolicy;
use DateTimeImmutable;
use DateTimeZone;

/**
 * update_draft (SPEC.md 6): replaces a draft in the Drafts folder with a changed version.
 *
 * IMAP messages cannot be changed, so a mail client that edits a draft saves a new message and removes the old
 * one; the old UID then no longer exists or is flagged \Deleted. Folder + UID + UIDVALIDITY therefore identify
 * exactly the version the caller has read. When that version is gone, nothing is saved and the current version
 * is looked up by its Message-ID, so the caller can read it and apply the change to what the user wrote.
 *
 * Fields that are not given are taken from the current version, attachments included. The new version keeps the
 * Message-ID and threading headers and is saved first (APPEND); only then is the old version moved to the trash
 * folder with UID MOVE. Nothing is ever deleted permanently or expunged.
 */
final class UpdateDraftTool implements Tool
{
    /** All attachments kept from the current version together. */
    public const MAX_KEPT_ATTACHMENT_BYTES = AttachmentInput::MAX_TOTAL_BYTES;
    private const ARGUMENTS = [
        'uid', 'uidvalidity', 'message_id', 'to', 'cc', 'subject', 'body', 'remove_attachments', 'attachments',
    ];
    private const MAX_UID = 4_294_967_295;
    private const SUBJECT_MAX = 255;
    private const NOTE = 'Draft updated. Nothing was sent: a person must check the recipients and content and send '
        . 'it from their mail client.';

    public function __construct(
        private readonly Mailbox $mailbox,
        private readonly Account $account,
        private readonly MailPolicy $policy,
        private readonly DateTimeZone $timezone,
    ) {
    }

    public function name(): string
    {
        return 'update_draft';
    }

    public function definition(): array
    {
        $addresses = static fn (string $what): array => [
            'type' => 'array',
            'maxItems' => SaveDraftTool::MAX_RECIPIENTS,
            'items' => ['type' => 'string', 'maxLength' => 320],
            'description' => $what . ' (replaces the current list): "user@example.com" or "Name <user@example.com>"',
        ];
        $strings = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'title' => 'Update a draft',
            'description' => 'Changes a draft in the Drafts folder: pass uid, uidvalidity and message_id from '
                . 'get_email and only the fields to change; the others (and the attachments) are kept. '
                . 'remove_attachments leaves attachments out, attachments adds new ones. Read the '
                . 'draft with get_email first and base the new body on it, because the user may have edited it in '
                . 'their mail client. If the draft was changed there in the meantime, nothing is saved and the '
                . 'result names the current version: read it again and apply your change to it. The previous '
                . 'version is moved to the trash. Nothing is sent.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'uid' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_UID],
                    'uidvalidity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_UID],
                    'message_id' => [
                        'type' => 'string',
                        'maxLength' => 998,
                        'description' => 'message_id from get_email; finds the current version if it changed',
                    ],
                    'to' => $addresses('Recipients'),
                    'cc' => $addresses('Cc recipients'),
                    'subject' => ['type' => 'string', 'maxLength' => self::SUBJECT_MAX],
                    'body' => [
                        'type' => 'string',
                        'maxLength' => SaveDraftTool::BODY_MAX_CHARS,
                        'description' => 'Plain text; replaces the whole body',
                    ],
                    'remove_attachments' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                        'maxItems' => 100,
                        'uniqueItems' => true,
                        'description' => 'Attachment indexes from get_email to leave out',
                    ],
                    'attachments' => AttachmentInput::schema() + ['$comment' => 'Added after the kept ones'],
                ],
                'required' => ['uid', 'uidvalidity'],
                'additionalProperties' => false,
            ],
            'outputSchema' => [
                'type' => 'object',
                'properties' => [
                    'folder' => ['type' => 'string'],
                    'uid' => ['type' => ['integer', 'null']],
                    'previous_uid' => ['type' => 'integer'],
                    'previous_version' => ['type' => 'string', 'enum' => ['moved_to_trash', 'kept', 'already_gone']],
                    'trash_folder' => ['type' => ['string', 'null']],
                    'message_id' => ['type' => 'string'],
                    'to' => $strings,
                    'cc' => $strings,
                    'subject' => ['type' => 'string'],
                    'attachments' => AttachmentInput::describeSchema(),
                    'warning' => ['type' => ['string', 'null']],
                    'note' => ['type' => 'string'],
                ],
                'required' => [
                    'folder', 'uid', 'previous_uid', 'previous_version', 'trash_folder', 'message_id', 'to', 'cc',
                    'subject', 'attachments', 'warning', 'note',
                ],
            ],
            'annotations' => [
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
            ],
        ];
    }

    public function call(array $arguments): ToolResult
    {
        $args = new Arguments($arguments, self::ARGUMENTS);
        $uid = $args->requiredInt('uid', 1, self::MAX_UID);
        $uidValidity = $args->requiredInt('uidvalidity', 1, self::MAX_UID);
        $knownMessageId = $args->string('message_id', 998);
        $knownMessageId = $knownMessageId === null ? null : trim($knownMessageId, " <>\t");
        $to = array_key_exists('to', $arguments) ? SaveDraftTool::addresses($args, 'to') : null;
        $cc = array_key_exists('cc', $arguments) ? SaveDraftTool::addresses($args, 'cc') : null;
        $subject = $args->string('subject', self::SUBJECT_MAX);
        $body = $args->text('body', SaveDraftTool::BODY_MAX_CHARS);
        $remove = self::indexes($arguments['remove_attachments'] ?? []);

        try {
            $folder = SaveDraftTool::findDraftsFolder($this->mailbox, $this->account);
            if ($folder === null) {
                return ToolResult::error('No Drafts folder was found. Set auth.oauth.folders.drafts in config.php.');
            }
            if (!$this->policy->isFolderAllowed($folder)) {
                return ToolResult::error(sprintf("Folder '%s' is not allowed by the server policy.", $folder));
            }
            $current = $this->mailbox->message($folder, $uid, $this->policy->bodyMaxChars, false, $uidValidity);
            if ($current === null || $current->deleted) {
                return $this->changedElsewhere($folder, $uid, $current->messageId ?? $knownMessageId);
            }
            if ($knownMessageId !== null && $current->messageId !== null && $knownMessageId !== $current->messageId) {
                return ToolResult::error(sprintf(
                    "uid %d in '%s' is a different email than the given message_id. Nothing was saved; read the "
                    . 'draft again with get_email.',
                    $uid,
                    $folder,
                ));
            }
            if ($body === null && ($current->bodyFormat !== MessageDetail::FORMAT_TEXT || $current->bodyTruncated)) {
                return ToolResult::error(
                    'The current body is HTML or too long to keep unchanged as plain text. Nothing was saved; pass '
                    . 'the complete new body.',
                );
            }
            $to ??= SaveDraftTool::toMime($current->to);
            $cc ??= SaveDraftTool::toMime($current->cc);
            if ($to === [] && $cc === []) {
                throw new InvalidToolArguments("The draft needs at least one recipient; pass 'to'");
            }
            if (count($to) + count($cc) > SaveDraftTool::MAX_RECIPIENTS) {
                throw new InvalidToolArguments(
                    sprintf('At most %d recipients in total', SaveDraftTool::MAX_RECIPIENTS),
                );
            }
            $unknown = array_diff($remove, range(1, max(1, count($current->attachments))));
            if ($unknown !== [] || ($remove !== [] && $current->attachments === [])) {
                throw new InvalidToolArguments("'remove_attachments' names attachments the draft does not have");
            }
            $attachments = $this->keptAttachments($folder, $current, $remove);
            if (is_string($attachments)) {
                return ToolResult::error($attachments);
            }
            $attachments = [...$attachments, ...AttachmentInput::resolve(
                $arguments['attachments'] ?? null,
                $this->mailbox,
                $this->policy,
                AttachmentInput::totalBytes($attachments),
            )];
            $draft = DraftBuilder::build(
                $this->account,
                $to,
                $cc,
                $subject ?? $current->subject,
                $body ?? $current->body,
                $current->inReplyTo,
                $current->references,
                new DateTimeImmutable('now', $this->timezone),
                $attachments,
                $current->messageId,
            );
            $newUid = $this->mailbox->appendDraft($folder, $draft->message, $draft->messageId);
        } catch (MailException $e) {
            return ToolResult::error($e->getMessage() . ' Nothing was changed.');
        }

        [$previous, $trashName, $warning] = $this->retire($folder, $uid, $uidValidity);
        $structured = [
            'folder' => $folder,
            'uid' => $newUid,
            'previous_uid' => $uid,
            'previous_version' => $previous,
            'trash_folder' => $trashName,
            'message_id' => $draft->messageId,
            'to' => SaveDraftTool::display($to),
            'cc' => SaveDraftTool::display($cc),
            'subject' => $subject ?? $current->subject,
            'attachments' => AttachmentInput::describe($attachments),
            'warning' => $warning,
            'note' => self::NOTE,
        ];

        return ToolResult::success(MailOutput::text($structured), $structured)
            ->withAudit(['previous_version' => $previous, 'attachment_count' => count($attachments)]);
    }

    public function auditArguments(array $arguments): array
    {
        $audit = (new SaveDraftTool(
            $this->mailbox,
            $this->account,
            $this->policy,
            $this->timezone,
        ))->auditArguments(array_intersect_key($arguments, array_flip(['to', 'cc', 'subject', 'body'])));
        unset($audit['in_reply_to_uid'], $audit['quote'], $audit['forward_uid']);

        return [
            'uid' => is_int($arguments['uid'] ?? null) ? $arguments['uid'] : null,
            'changed' => array_values(array_intersect(
                ['to', 'cc', 'subject', 'body', 'remove_attachments', 'attachments'],
                array_keys($arguments),
            )),
        ] + $audit;
    }

    /**
     * The version the caller read is gone or flagged \Deleted: a mail client saved a newer one, or it was sent.
     */
    private function changedElsewhere(string $folder, int $uid, ?string $messageId): ToolResult
    {
        if ($messageId !== null && $messageId !== '') {
            $result = $this->mailbox->findByMessageId($folder, $messageId);
            foreach (array_reverse($result->uids) as $candidate) {
                if ($candidate === $uid) {
                    continue;
                }
                $detail = $this->mailbox->message($folder, $candidate, 1, false, $result->uidValidity);
                if ($detail !== null && !$detail->deleted) {
                    return ToolResult::error(sprintf(
                        "The draft was changed in a mail client since you read it. Nothing was saved. The current "
                        . "version is uid %d (uidvalidity %d) in '%s': read it with get_email and apply your change "
                        . 'to it.',
                        $candidate,
                        $result->uidValidity,
                        $folder,
                    ));
                }
            }
        }

        return ToolResult::error(sprintf(
            "The draft (uid %d) is no longer in '%s': it was changed or sent in a mail client, or moved. Nothing was "
            . 'saved. Search the Drafts folder again with search_emails and read the current version first.',
            $uid,
            $folder,
        ));
    }

    /**
     * @param list<int> $remove
     *
     * @return list<AttachmentContent>|string the attachments to keep, or an error message
     */
    private function keptAttachments(string $folder, MessageDetail $current, array $remove): array|string
    {
        $kept = [];
        $total = 0;
        foreach (array_keys($current->attachments) as $i) {
            $index = $i + 1;
            if (in_array($index, $remove, true)) {
                continue;
            }
            $attachment = $this->mailbox->attachment(
                $folder,
                $current->uid,
                $index,
                self::MAX_KEPT_ATTACHMENT_BYTES - $total,
                $current->uidValidity,
            );
            if ($attachment === null) {
                return 'The draft changed while it was being read. Nothing was saved; read it again.';
            }
            $total += $attachment->size();
            $kept[] = $attachment;
        }

        return $kept;
    }

    /**
     * Moves the previous version to the trash after the new one was saved. Never deletes it.
     *
     * @return array{0: string, 1: ?string, 2: ?string} previous_version, trash folder, warning
     */
    private function retire(string $folder, int $uid, int $uidValidity): array
    {
        $kept = 'The previous version is still in the Drafts folder, so there are two versions now; the user can '
            . 'remove the older one in their mail client.';
        try {
            $trash = TrashEmailTool::trashFolder($this->mailbox->listFolders(), $this->policy->trashFolder);
            if (!$trash instanceof FolderInfo) {
                return ['kept', null, $trash . ' ' . $kept];
            }
            if (!$this->policy->isFolderAllowed($trash->name)) {
                return ['kept', null, 'The trash folder is not allowed by the server policy. ' . $kept];
            }
            $moved = $this->mailbox->move($folder, [$uid], $trash->name, $uidValidity);
        } catch (MailException $e) {
            return ['kept', null, $e->getMessage() . ' ' . $kept];
        }
        if ($moved->moved === []) {
            return [
                'already_gone',
                $trash->name,
                'The previous version disappeared while saving: it was probably changed in a mail client at the same '
                . 'time. Check the Drafts folder for two versions.',
            ];
        }

        return ['moved_to_trash', $trash->name, null];
    }

    /**
     * @return list<int>
     */
    private static function indexes(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
            throw new InvalidToolArguments("'remove_attachments' must be a list of attachment indexes");
        }
        foreach ($value as $index) {
            if (!is_int($index) || $index < 1 || $index > 1000) {
                throw new InvalidToolArguments("'remove_attachments' must be a list of attachment indexes");
            }
        }
        if (count(array_unique($value)) !== count($value)) {
            throw new InvalidToolArguments("'remove_attachments' contains an index twice");
        }

        return $value;
    }
}
