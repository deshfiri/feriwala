<?php

namespace App\Support\Mail;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * An SMTP connection that waits out a silent mail server once, not twice
 * (2026-12-21).
 *
 * When a server stops answering, Symfony gives up after the mailer's `timeout`
 * and then says QUIT, waiting just as long again for an answer to that. Two
 * waits of 45 seconds outlive the queue worker's 60, so the worker was stopped
 * first: the failed job said only "has timed out" and its tries ran back to
 * back. After the first wait, anything else said on that connection gets
 * {@see self::SECONDS_AFTER_SILENCE}. A new connection starts with the full
 * wait again.
 */
class OneWaitSmtpTransport extends EsmtpTransport
{
    /** The wait for any further answer once the server has gone silent. */
    public const SECONDS_AFTER_SILENCE = 1;

    /**
     * The same connection Laravel set up from the mailer's config, on this class.
     */
    public static function from(EsmtpTransport $transport): self
    {
        /** @var SocketStream $stream */
        $stream = $transport->getStream();

        $copy = new self($stream->getHost(), $stream->getPort(), $stream->isTLS(), stream: $stream);

        return $copy->setUsername($transport->getUsername())
            ->setPassword($transport->getPassword())
            ->setAutoTls($transport->isAutoTls())
            ->setRequireTls($transport->isTlsRequired())
            ->setLocalDomain($transport->getLocalDomain());
    }

    public function executeCommand(string $command, array $codes): string
    {
        try {
            return parent::executeCommand($command, $codes);
        } catch (TransportException $exception) {
            if (str_contains($exception->getMessage(), 'timed out')) {
                $this->waitBrieflyFromNowOn();
            }

            throw $exception;
        }
    }

    protected function waitBrieflyFromNowOn(): void
    {
        $seconds = self::SECONDS_AFTER_SILENCE;

        // Symfony takes a timeout only before connecting, so set it on the open socket.
        (function () use ($seconds): void {
            if (is_resource($this->stream)) {
                stream_set_timeout($this->stream, $seconds);
            }
        })->call($this->getStream());
    }
}
