<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

/**
 * Outcome of Mailbox::move().
 */
final class MoveResult
{
    /**
     * @param list<int> $moved source UIDs that were moved
     * @param list<int> $notFound requested UIDs that do not exist (any more) in the source folder
     * @param array<int, int> $newUids source UID => UID in the destination, when the server reports it (UIDPLUS)
     */
    public function __construct(
        public readonly array $moved,
        public readonly array $notFound,
        public readonly array $newUids = [],
    ) {
    }
}
