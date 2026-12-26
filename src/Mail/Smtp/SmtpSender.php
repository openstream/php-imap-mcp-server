<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Smtp;

use Cartwright\ImapMcp\Auth\Account;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/** Configured endpoint (auth.oauth.smtp): tool arguments cannot change host, sender or TLS settings. */
final class SmtpSender implements Sender
{
    public function transport(Account $account): EsmtpTransport
    {
        $transport = new EsmtpTransport($account->smtpHost, $account->smtpPort, true);
        $transport->setUsername($account->email);
        $transport->setPassword($account->password());
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(10);
            $stream->setStreamOptions(['ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $account->smtpHost,
                'allow_self_signed' => false,
            ]]);
        }

        return $transport;
    }

    public function send(Account $account, string $message, array $recipients): void
    {
        $transport = $this->transport($account);
        try {
            $transport->send(new RawMessage($message), new Envelope(
                new Address($account->email),
                array_map(static fn (string $address): Address => new Address($address), $recipients),
            ));
        } finally {
            $transport->stop();
        }
    }

    public function check(Account $account): void
    {
        $transport = $this->transport($account);
        try {
            $transport->start();
        } finally {
            $transport->stop();
        }
    }
}
