<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Mime;

use Cartwright\ImapMcp\Mail\Address;
use Cartwright\ImapMcp\Mail\MessageDetail;
use DateTimeZone;

/**
 * The inline forward block below the new text, as mail clients write it (save_draft and prepare_email with
 * forward_uid):
 *
 *     ---------- Forwarded message ---------
 *     From: ...
 *     Date: ...
 *     Subject: ...
 *     To: ...
 *
 *     <original body>
 */
final class ForwardQuote
{
    private const LABELS = [
        'en' => ['Forwarded message', 'From', 'Date', 'Subject', 'To', 'Cc'],
        'de' => ['Weitergeleitete Nachricht', 'Von', 'Datum', 'Betreff', 'An', 'Cc'],
        'ja' => ['転送メッセージ', '差出人', '日付', '件名', '宛先', 'Cc'],
    ];
    private const PREFIXES = ['en' => 'Fwd: ', 'de' => 'WG: ', 'ja' => 'Fwd: '];

    /**
     * @return string the new text followed by the forward block, with LF line endings
     */
    public static function apply(
        string $body,
        MessageDetail $original,
        DateTimeZone $timezone,
        string $language,
    ): string {
        [$title, $from, $date, $subject, $to, $cc] = self::LABELS[$language] ?? self::LABELS['en'];
        $out = rtrim(str_replace(["\r\n", "\r"], "\n", $body), "\n");
        $out .= $out === '' ? '' : "\n\n";
        $out .= '---------- ' . $title . " ---------\n";
        $out .= $from . ': ' . self::addresses($original->from) . "\n";
        if ($original->date !== null) {
            $out .= $date . ': ' . ReplyQuote::date($original->date->setTimezone($timezone), $language) . "\n";
        }
        $out .= $subject . ': ' . $original->subject . "\n";
        $out .= $to . ': ' . self::addresses($original->to) . "\n";
        if ($original->cc !== []) {
            $out .= $cc . ': ' . self::addresses($original->cc) . "\n";
        }
        $out .= "\n" . rtrim(str_replace(["\r\n", "\r"], "\n", $original->body), "\n") . "\n";
        if ($original->bodyTruncated) {
            $out .= ReplyQuote::truncatedMark($language) . "\n";
        }

        return $out;
    }

    /** "Fwd: <subject>" (German: "WG: "), without adding a second prefix. */
    public static function subject(string $subject, string $language): string
    {
        if (preg_match('/^\s*(fwd?|wg|転送)\s*[:：]/iu', $subject) === 1) {
            return $subject;
        }

        return (self::PREFIXES[$language] ?? self::PREFIXES['en']) . $subject;
    }

    /** @param list<Address> $addresses */
    private static function addresses(array $addresses): string
    {
        return implode(', ', array_map(static fn (Address $a): string => $a->toString(), $addresses));
    }
}
