<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Auth\OAuth;

/**
 * User-facing texts of the login page. The browser's Accept-Language decides; runtime.language is the fallback.
 * English is the default; German uses Swiss spelling ("ss", never "ß"; quotation marks « »).
 * Texts are plain strings and are escaped by LoginPage.
 */
final class LoginText
{
    public const DEFAULT = 'en';

    private const TEXTS = [
        'en' => [
            'title' => 'Sign in',
            'heading' => 'Sign in with your email account',
            'intro' => '%s wants to access your mailbox. After signing in you will return to %s.',
            'email' => 'Email address',
            'password' => 'Password',
            'submit' => 'Sign in and allow',
            'note' => 'Your password is used to sign in to the mail server and is not passed on to %s in plain text. '
                . 'Depending on what is enabled, the app can read emails and create drafts. If sending is enabled, '
                . 'it may also send emails after you explicitly confirm a complete preview.',
            'error_title' => 'Error',
            'error_heading' => 'Sign-in not possible',
            'error_retry' => 'Return to the requesting app and start the sign-in again.',
            'repeated_parameter' => 'Invalid request (a parameter was given more than once).',
            'unknown_client' => 'This client is not registered.',
            'redirect_mismatch' => 'The redirect address does not match the registered one.',
            'expired' => 'The sign-in has expired.',
            'browser_check' => 'The browser check failed (please enable cookies).',
            'https_required' => 'Please open this page over HTTPS (https://).',
            'email_not_allowed' => 'This email address cannot sign in here.',
            'bad_credentials' => 'Email address or password is incorrect.',
            'too_many' => 'Too many attempts. Please try again later.',
            'unreachable' => 'The mail server cannot be reached. Please try again later.',
        ],
        'de' => [
            'title' => 'Anmeldung',
            'heading' => 'Mit deinem E-Mail-Konto anmelden',
            'intro' => '%s möchte auf dein Postfach zugreifen. Nach der Anmeldung kehrst du zu %s zurück.',
            'email' => 'E-Mail-Adresse',
            'password' => 'Passwort',
            'submit' => 'Anmelden und erlauben',
            'note' => 'Dein Passwort wird zur Anmeldung beim Mailserver verwendet und nicht im Klartext an %s '
                . 'weitergegeben. Je nach Freigabe kann die App E-Mails lesen und Entwürfe erstellen. Ist der Versand '
                . 'freigeschaltet, darf sie nach deiner ausdrücklichen Bestätigung einer vollständigen Vorschau auch '
                . 'E-Mails senden.',
            'error_title' => 'Fehler',
            'error_heading' => 'Anmeldung nicht möglich',
            'error_retry' => 'Kehre zur anfragenden App zurück und starte die Anmeldung erneut.',
            'repeated_parameter' => 'Ungültige Anfrage (ein Parameter wurde mehrfach angegeben).',
            'unknown_client' => 'Dieser Client ist nicht registriert.',
            'redirect_mismatch' => 'Die Weiterleitungsadresse stimmt nicht mit der registrierten überein.',
            'expired' => 'Die Anmeldung ist abgelaufen.',
            'browser_check' => 'Die Browserprüfung ist fehlgeschlagen (bitte Cookies aktivieren).',
            'https_required' => 'Bitte öffne diese Seite über HTTPS (https://).',
            'email_not_allowed' => 'Mit dieser E-Mail-Adresse ist hier keine Anmeldung möglich.',
            'bad_credentials' => 'E-Mail-Adresse oder Passwort ist falsch.',
            'too_many' => 'Zu viele Versuche. Bitte versuche es später erneut.',
            'unreachable' => 'Der Mailserver ist nicht erreichbar. Bitte versuche es später erneut.',
        ],
    ];

    private function __construct(public readonly string $language)
    {
    }

    /**
     * @param string $fallback runtime.language; used when the browser asks for no supported language
     */
    public static function forRequest(string $fallback, ?string $acceptLanguage): self
    {
        return new self(self::negotiate($acceptLanguage ?? '') ?? self::of($fallback)->language);
    }

    public static function of(string $language): self
    {
        return new self(isset(self::TEXTS[$language]) ? $language : self::DEFAULT);
    }

    public function get(string $key, string ...$args): string
    {
        $text = self::TEXTS[$this->language][$key] ?? self::TEXTS[self::DEFAULT][$key] ?? $key;

        return $args === [] ? $text : sprintf($text, ...$args);
    }

    /**
     * The supported language the browser prefers most (RFC 9110 12.5.4); null if none matches.
     */
    private static function negotiate(string $header): ?string
    {
        $best = null;
        $bestQ = 0.0;
        foreach (array_slice(explode(',', $header), 0, 20) as $part) {
            $pieces = explode(';', trim($part));
            $primary = strtolower(explode('-', trim($pieces[0]))[0]);
            $q = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([01](?:\.\d{0,3})?)\s*$/i', $param, $m) === 1) {
                    $q = (float) $m[1];
                }
            }
            // Earlier entries win ties; q=0 means "not acceptable".
            if (isset(self::TEXTS[$primary]) && $q > 0.0 && $q > $bestQ) {
                $best = $primary;
                $bestQ = $q;
            }
        }

        return $best;
    }
}
