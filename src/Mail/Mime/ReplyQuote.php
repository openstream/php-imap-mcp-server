<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Mime;

use Cartwright\ImapMcp\Mail\Address;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Quotes the original email below a reply for save_draft's quote "full" (SPEC.md 6), the way Gmail does: a header
 * line in runtime.language, then each line of the original prefixed with "> ". The server copies the original text
 * as is, so the AI never rewrites it.
 *
 *   en: "On Thu, Nov 19, 2026 at 10:51 AM Taro Yamada <taro@example.com> wrote:"
 *   de: "Am Do., 19. Nov. 2026 um 10:51 Uhr schrieb Taro Yamada <taro@example.com>:"
 *   ja: "2026年11月19日(木) 10:51 山田 太郎 <taro@example.com>:"
 */
final class ReplyQuote
{
    private const TRUNCATED_MARKS = ['en' => '[truncated]', 'de' => '[gekürzt]', 'ja' => '（以下省略）'];
    private const WEEKDAYS_JA = ['月', '火', '水', '木', '金', '土', '日'];
    private const WEEKDAYS_DE = ['Mo.', 'Di.', 'Mi.', 'Do.', 'Fr.', 'Sa.', 'So.'];
    private const MONTHS_DE = [
        'Jan.', 'Feb.', 'März', 'Apr.', 'Mai', 'Juni', 'Juli', 'Aug.', 'Sept.', 'Okt.', 'Nov.', 'Dez.',
    ];

    /**
     * @param string $original the original body as get_email returns it (untrusted)
     * @param bool $truncated the original was cut, so the quote ends with a truncation mark
     * @param list<Address> $from the original's From; only the first address is shown
     * @param string $language 'en', 'de' or 'ja' (runtime.language)
     *
     * @return string|null the reply followed by the quote, with LF line endings; null when the original is empty
     */
    public static function apply(
        string $reply,
        string $original,
        bool $truncated,
        ?DateTimeImmutable $date,
        array $from,
        DateTimeZone $timezone,
        string $language = 'en',
    ): ?string {
        $lines = self::lines($original);
        if ($lines === []) {
            return null;
        }

        $out = rtrim(str_replace(["\r\n", "\r"], "\n", $reply), "\n");
        $out .= $out === '' ? '' : "\n\n";
        $header = self::header($date, $from, $timezone, $language);
        if ($header !== null) {
            $out .= $header . "\n\n";
        }
        foreach ($lines as $line) {
            $out .= ($line === '' ? '>' : '> ' . $line) . "\n";
        }
        if ($truncated) {
            $out .= self::truncatedMark($language) . "\n";
        }

        return $out;
    }

    public static function truncatedMark(string $language = 'en'): string
    {
        return self::TRUNCATED_MARKS[$language] ?? self::TRUNCATED_MARKS['en'];
    }

    /**
     * @param list<Address> $from
     *
     * @return string|null null when neither the date nor a sender is known
     */
    public static function header(
        ?DateTimeImmutable $date,
        array $from,
        DateTimeZone $timezone,
        string $language = 'en',
    ): ?string {
        $when = $date === null ? null : self::date($date->setTimezone($timezone), $language);
        $who = $from === [] ? null : $from[0]->toString();
        if ($when === null && $who === null) {
            return null;
        }

        return match ($language) {
            'ja' => implode(' ', array_filter([$when, $who], static fn (?string $part): bool => $part !== null)) . ':',
            'de' => match (true) {
                $who === null => 'Am ' . $when . ':',
                $when === null => $who . ' schrieb:',
                default => 'Am ' . $when . ' schrieb ' . $who . ':',
            },
            default => match (true) {
                $who === null => 'On ' . $when . ':',
                $when === null => $who . ' wrote:',
                default => 'On ' . $when . ' ' . $who . ' wrote:',
            },
        };
    }

    /** @internal also used by ForwardQuote */
    public static function date(DateTimeImmutable $local, string $language): string
    {
        $weekday = (int) $local->format('N') - 1;

        return match ($language) {
            'ja' => sprintf('%s(%s) %s', $local->format('Y年n月j日'), self::WEEKDAYS_JA[$weekday], $local->format('G:i')),
            'de' => sprintf(
                '%s, %d. %s %s um %s Uhr',
                self::WEEKDAYS_DE[$weekday],
                (int) $local->format('j'),
                self::MONTHS_DE[(int) $local->format('n') - 1],
                $local->format('Y'),
                $local->format('G:i'),
            ),
            default => $local->format('D, M j, Y \\a\\t g:i A'),
        };
    }

    /**
     * @return list<string> lines without trailing blank lines; [] when the text is blank
     */
    private static function lines(string $text): array
    {
        // The draft is text/plain: drop control characters other than tab and newline (as for 'body').
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        while ($lines !== [] && trim($lines[array_key_last($lines)]) === '') {
            array_pop($lines);
        }

        return $lines;
    }
}
