<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

/**
 * Outcome of Mailbox::setFlags().
 */
final class FlagResult
{
    /**
     * @param list<int> $updated UIDs whose flags were set
     * @param list<int> $notFound requested UIDs that do not exist (any more) in the folder
     */
    public function __construct(
        public readonly array $updated,
        public readonly array $notFound,
    ) {
    }
}
