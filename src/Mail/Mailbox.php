<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

/**
 * One mail account for the length of one request (SPEC.md 4: connect, work, disconnect).
 *
 * Folder names are UTF-8 here; implementations convert to the server's encoding. Only attachment() downloads
 * attachment contents, one at a time and size-limited.
 *
 * @throws MailException from every method
 */
interface Mailbox
{
    /**
     * Connects and logs in, to confirm the credentials (OAuth login and refresh).
     */
    public function checkLogin(): void;

    /**
     * The server's CAPABILITY tokens after login, in upper case (e.g. MOVE, UIDPLUS, SPECIAL-USE).
     *
     * @return list<string>
     */
    public function capabilities(): array;

    /**
     * @return list<FolderInfo>
     */
    public function listFolders(): array;

    /**
     * Matching UIDs in ascending order, with the folder's UIDVALIDITY.
     */
    public function search(string $folder, SearchCriteria $criteria): SearchResult;

    /**
     * Headers, flags and a body snippet for each UID, in the given order. Stops early (returning fewer)
     * when the deadline is near; returns at least one when any exists.
     *
     * @param list<int> $uids
     *
     * @return list<MessageSummary>
     */
    public function summaries(string $folder, array $uids, int $snippetChars, Deadline $deadline): array;

    /**
     * The message, with the readable body cut at $maxChars, or null when the UID does not exist.
     *
     * @param int|null $uidValidity when given and the folder's current value differs, throws UidValidityChanged
     */
    public function message(string $folder, int $uid, int $maxChars, bool $markSeen, ?int $uidValidity): ?MessageDetail;

    /**
     * The decoded content of one attachment, or null when the UID does not exist.
     *
     * @param int $index 1-based position in the message's attachment list (as MessageDetail::$attachments)
     * @param int $maxBytes larger attachments throw MailException::attachmentTooLarge() without being downloaded
     *
     * @throws MailException also when there is no such attachment or UIDVALIDITY differs from $uidValidity
     */
    public function attachment(
        string $folder,
        int $uid,
        int $index,
        int $maxBytes,
        ?int $uidValidity,
    ): ?AttachmentContent;

    /**
     * UIDs of the messages in the folder whose Message-ID header is $messageId (without angle brackets).
     */
    public function findByMessageId(string $folder, string $messageId): SearchResult;

    /**
     * Saves a message to the folder with the \Draft and \Seen flags (IMAP APPEND). Never sends anything.
     *
     * @param string $messageId used to find the UID when the server does not report it (no UIDPLUS)
     *
     * @return int|null the new UID, or null when the server does not tell
     */
    public function appendDraft(string $folder, string $message, string $messageId): ?int;

    /** Saves an accepted outgoing message with \Seen only, never \Draft. */
    public function appendSent(string $folder, string $message, string $messageId): ?int;

    /**
     * Moves messages to another folder with IMAP UID MOVE (RFC 6851). Never falls back to COPY + EXPUNGE:
     * servers without MOVE get MailException::moveUnsupported().
     *
     * @param list<int> $uids
     *
     * @throws MailException also when the folder's UIDVALIDITY is no longer $uidValidity
     */
    public function move(string $folder, array $uids, string $toFolder, int $uidValidity): MoveResult;

    /**
     * Adds and removes flags with IMAP UID STORE (silent). Callers pass only \Seen, \Flagged and \Answered;
     * implementations refuse anything else, so \Deleted and \Draft can never be set or removed here.
     *
     * @param list<int> $uids
     * @param list<string> $add
     * @param list<string> $remove
     *
     * @throws MailException also when the folder's UIDVALIDITY is no longer $uidValidity
     * @throws \InvalidArgumentException for any other flag
     */
    public function setFlags(string $folder, array $uids, int $uidValidity, array $add, array $remove): FlagResult;

    /**
     * Creates one folder with IMAP CREATE. Nothing else: callers check the name, the parent and whether the folder
     * already exists, and list the folders afterwards to verify the result.
     *
     * @param string $folder full UTF-8 name, using the server's hierarchy delimiter
     */
    public function createFolder(string $folder): void;

    /**
     * Disconnects. Safe to call more than once and when never connected.
     */
    public function close(): void;
}
