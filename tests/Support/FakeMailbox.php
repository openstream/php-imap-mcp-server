<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Support;

use Cartwright\ImapMcp\Mail\AttachmentContent;
use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FlagResult;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageDetail;
use Cartwright\ImapMcp\Mail\MessageSummary;
use Cartwright\ImapMcp\Mail\MoveResult;
use Cartwright\ImapMcp\Mail\SearchCriteria;
use Cartwright\ImapMcp\Mail\SearchResult;

/**
 * In-memory Mailbox for tool tests (Mail/ is swappable for a mock, SPEC.md 4).
 */
final class FakeMailbox implements Mailbox
{
    /** @var list<FolderInfo> */
    public array $folders = [];
    /** @var array<string, int> folder => UIDVALIDITY */
    public array $uidValidity = ['INBOX' => 100];
    /** @var array<string, array<int, MessageSummary>> */
    public array $summaries = [];
    /** @var array<string, array<int, MessageDetail>> */
    public array $details = [];
    public ?SearchCriteria $lastCriteria = null;
    /** @var list<int> */
    public array $lastSummaryUids = [];
    /** How many summaries to return at most, to simulate the deadline. */
    public ?int $summaryLimit = null;
    public ?MailException $failWith = null;
    public bool $closed = false;
    /** @var list<array{folder: string, uid: int, maxChars: int, markSeen: bool, uidValidity: ?int}> */
    public array $messageCalls = [];

    public function checkLogin(): void
    {
        $this->fail();
    }

    /** @var list<string> */
    public array $capabilities = ['IMAP4REV1', 'IDLE', 'MOVE', 'UIDPLUS', 'SPECIAL-USE', 'NAMESPACE'];

    public function capabilities(): array
    {
        $this->fail();

        return $this->moveSupported
            ? $this->capabilities
            : array_values(array_diff($this->capabilities, ['MOVE']));
    }

    public function listFolders(): array
    {
        $this->fail();

        return $this->folders;
    }

    public function search(string $folder, SearchCriteria $criteria): SearchResult
    {
        $this->fail();
        $this->lastCriteria = $criteria;
        $uids = array_keys($this->summaries[$folder] ?? []);
        sort($uids);

        return new SearchResult($this->folderValidity($folder), $uids);
    }

    public function summaries(string $folder, array $uids, int $snippetChars, Deadline $deadline): array
    {
        $this->fail();
        $this->lastSummaryUids = $uids;
        $out = [];
        foreach ($uids as $uid) {
            if ($this->summaryLimit !== null && count($out) >= $this->summaryLimit) {
                break;
            }
            if (isset($this->summaries[$folder][$uid])) {
                $out[] = $this->summaries[$folder][$uid];
            }
        }

        return $out;
    }

    public function message(string $folder, int $uid, int $maxChars, bool $markSeen, ?int $uidValidity): ?MessageDetail
    {
        $this->fail();
        $this->messageCalls[] = compact('folder', 'uid', 'maxChars', 'markSeen', 'uidValidity');
        if ($uidValidity !== null && $uidValidity !== $this->folderValidity($folder)) {
            throw MailException::uidValidityChanged($folder);
        }

        return $this->details[$folder][$uid] ?? null;
    }

    /** @var array<string, array<int, list<AttachmentContent>>> folder => uid => attachments in order */
    public array $attachmentContents = [];

    public function attachment(
        string $folder,
        int $uid,
        int $index,
        int $maxBytes,
        ?int $uidValidity,
    ): ?AttachmentContent {
        $this->fail();
        if ($uidValidity !== null && $uidValidity !== $this->folderValidity($folder)) {
            throw MailException::uidValidityChanged($folder);
        }
        if (!isset($this->details[$folder][$uid]) && !isset($this->attachmentContents[$folder][$uid])) {
            return null;
        }
        $content = $this->attachmentContents[$folder][$uid][$index - 1] ?? null;
        if ($content === null) {
            throw MailException::attachmentNotFound($index);
        }
        if ($content->size() > $maxBytes) {
            throw MailException::attachmentTooLarge($maxBytes);
        }

        return $content;
    }

    public function findByMessageId(string $folder, string $messageId): SearchResult
    {
        $this->fail();
        $uids = [];
        foreach ($this->details[$folder] ?? [] as $uid => $detail) {
            if ($detail->messageId === $messageId) {
                $uids[] = $uid;
            }
        }
        sort($uids);

        return new SearchResult($this->folderValidity($folder), $uids);
    }

    /** @var list<array{folder: string, message: string, messageId: string}> */
    public array $appended = [];
    /** UID returned by appendDraft; null simulates a server that does not report it. */
    public ?int $nextUid = 42;

    public function appendDraft(string $folder, string $message, string $messageId): ?int
    {
        $this->fail();
        $this->folderValidity($folder);
        $this->appended[] = compact('folder', 'message', 'messageId');

        return $this->nextUid;
    }

    /** @var list<array{folder: string, message: string, messageId: string}> */
    public array $sentCopies = [];

    public function appendSent(string $folder, string $message, string $messageId): ?int
    {
        $this->fail();
        $this->folderValidity($folder);
        $this->sentCopies[] = compact('folder', 'message', 'messageId');

        return $this->nextUid;
    }

    /** @var list<array{folder: string, uids: list<int>, toFolder: string, uidValidity: int}> */
    public array $moves = [];
    public bool $moveSupported = true;

    public function move(string $folder, array $uids, string $toFolder, int $uidValidity): MoveResult
    {
        $this->fail();
        if (!$this->moveSupported) {
            throw MailException::moveUnsupported();
        }
        if ($this->folderValidity($folder) !== $uidValidity) {
            throw MailException::uidValidityChanged($folder);
        }
        $this->folderValidity($toFolder);
        $this->moves[] = compact('folder', 'uids', 'toFolder', 'uidValidity');
        $existing = array_keys($this->summaries[$folder] ?? []);
        $moved = array_values(array_intersect($uids, $existing));
        $newUids = [];
        foreach ($moved as $i => $uid) {
            $newUids[$uid] = 500 + $i;
            unset($this->summaries[$folder][$uid]);
        }

        return new MoveResult($moved, array_values(array_diff($uids, $existing)), $newUids);
    }

    /** @var list<array{folder: string, uids: list<int>, uidValidity: int, add: list<string>, remove: list<string>}> */
    public array $flagCalls = [];

    public function setFlags(string $folder, array $uids, int $uidValidity, array $add, array $remove): FlagResult
    {
        $this->fail();
        if ($this->folderValidity($folder) !== $uidValidity) {
            throw MailException::uidValidityChanged($folder);
        }
        $this->flagCalls[] = compact('folder', 'uids', 'uidValidity', 'add', 'remove');
        $existing = array_keys($this->summaries[$folder] ?? []);

        return new FlagResult(
            array_values(array_intersect($uids, $existing)),
            array_values(array_diff($uids, $existing)),
        );
    }

    /** @var list<string> */
    public array $created = [];
    /** Simulates a server that answers CREATE with OK but does not create the folder. */
    public bool $createIsNoop = false;
    /** Simulates another client creating the folder just before our CREATE. */
    public bool $createRaces = false;

    public function createFolder(string $folder): void
    {
        $this->fail();
        $this->created[] = $folder;
        if ($this->createRaces) {
            $this->folders[] = new FolderInfo($folder, '.', null, true);
        }
        foreach ($this->folders as $info) {
            if ($info->name === $folder) {
                throw MailException::serverError(); // like IMAP "NO [ALREADYEXISTS]"
            }
        }
        if (!$this->createIsNoop) {
            $this->folders[] = new FolderInfo($folder, '.', null, true);
            $this->uidValidity[$folder] = 900 + count($this->created);
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }

    private function folderValidity(string $folder): int
    {
        if (!isset($this->uidValidity[$folder])) {
            throw MailException::folderNotFound($folder);
        }

        return $this->uidValidity[$folder];
    }

    private function fail(): void
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
    }
}
