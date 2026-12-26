<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

/**
 * One attachment's decoded bytes (get_attachment, update_draft, forwarding). Untrusted.
 */
final class AttachmentContent
{
    public function __construct(
        public readonly ?string $filename,
        public readonly string $contentType,
        /** The decoded content; its length is the real size. */
        public readonly string $content,
        /** The charset parameter of text parts, or null. */
        public readonly ?string $charset = null,
    ) {
    }

    public function size(): int
    {
        return strlen($this->content);
    }
}
