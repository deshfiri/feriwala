<?php

use App\Support\Mail\OneWaitSmtpTransport;
use App\Support\Mail\PacedTransport;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Process\Process;

/*
 * Email no faster than the mail server takes it (2026-12-18).
 *
 * The provider refused everything past two emails a second ("452 Messages per
 * second limit exceeded"), and those emails were lost. These hold that every
 * SMTP mailer is paced, that sends past the limit wait for the next second
 * instead of failing, that a "too many" answer is waited out and tried again,
 * and that a daily limit is not.
 *
 * The clock is fake and moves with each wait, so nothing here really sleeps.
 */

beforeEach(function () {
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
});

/**
 * A mail server that records when each email reached it, refusing the first
 * ones with the given errors.
 *
 * @param  list<Throwable>  $refusals
 */
function mailPacingServer(array $refusals = []): TransportInterface
{
    return new class($refusals) implements TransportInterface
    {
        /** @var list<string> */
        public array $received = [];

        public int $tries = 0;

        /** @param  list<Throwable>  $refusals */
        public function __construct(private array $refusals) {}

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            $this->tries++;

            if ($this->refusals !== []) {
                throw array_shift($this->refusals);
            }

            $this->received[] = now()->format('Y-m-d H:i:s.v');

            return null;
        }

        public function __toString(): string
        {
            return 'smtp://mail.test';
        }
    };
}

function mailPacingEmail(): Email
{
    return (new Email)->from('banij@example.com')->to('staff@example.com')->subject('Test')->text('Test');
}

it('paces every SMTP mailer, the platform and storefront servers alike', function () {
    config([
        'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => 'mail.example.com', 'port' => 587],
        'mail.mailers.storefront' => ['transport' => 'smtp', 'host' => 'shop-mail.example.com', 'port' => 587],
    ]);
    Mail::forgetMailers();

    expect(Mail::mailer('smtp')->getSymfonyTransport())->toBeInstanceOf(PacedTransport::class)
        ->and((string) Mail::mailer('smtp')->getSymfonyTransport())->toContain('mail.example.com')
        ->and(Mail::mailer('storefront')->getSymfonyTransport())->toBeInstanceOf(PacedTransport::class);
});

it('sends two a second and holds the rest for the next second, without failing any', function () {
    $server = mailPacingServer();
    $paced = new PacedTransport($server, app(RateLimiter::class), 'platform', 2);
    $start = now();

    foreach (range(1, 5) as $email) {
        $paced->send(mailPacingEmail());
    }

    expect($server->received)->toHaveCount(5)
        ->and(array_slice($server->received, 0, 2))->each->toBe($start->format('Y-m-d H:i:s.v'))
        ->and($server->received[2])->toBeGreaterThanOrEqual($start->addSecond()->format('Y-m-d H:i:s.v'))
        ->and($server->received[4])->toBeGreaterThanOrEqual($start->addSeconds(2)->format('Y-m-d H:i:s.v'));
});

it('counts each mail server on its own', function () {
    $platform = mailPacingServer();
    $storefront = mailPacingServer();
    $limiter = app(RateLimiter::class);

    foreach (range(1, 2) as $email) {
        (new PacedTransport($platform, $limiter, 'platform', 2))->send(mailPacingEmail());
        (new PacedTransport($storefront, $limiter, 'storefront', 2))->send(mailPacingEmail());
    }

    Sleep::assertNeverSlept();
    expect($platform->received)->toHaveCount(2)->and($storefront->received)->toHaveCount(2);
});

it('waits and tries again when the server still says too many a second', function () {
    $server = mailPacingServer([
        new UnexpectedResponseException('Expected response code "250" but got code "452", with message "452 4.4.5 Messages per second limit exceeded (2/2)".', 452),
    ]);

    (new PacedTransport($server, app(RateLimiter::class), 'platform', 2))->send(mailPacingEmail());

    expect($server->tries)->toBe(2)->and($server->received)->toHaveCount(1);
    Sleep::assertSlept(fn ($duration) => $duration->totalSeconds === 1.0, 1);
});

it('gives up after the last try, so the job still fails where it can be seen', function () {
    $tooFast = fn () => new UnexpectedResponseException('452 4.4.5 Messages per second limit exceeded (2/2)', 452);
    $server = mailPacingServer([$tooFast(), $tooFast(), $tooFast(), $tooFast()]);

    expect(fn () => (new PacedTransport($server, app(RateLimiter::class), 'platform', 2))->send(mailPacingEmail()))
        ->toThrow(UnexpectedResponseException::class);
    expect($server->tries)->toBe(count(PacedTransport::RETRY_WAITS) + 1);
});

it('does not wait out a daily limit or any other refusal', function (Throwable $refusal) {
    $server = mailPacingServer([$refusal]);

    expect(fn () => (new PacedTransport($server, app(RateLimiter::class), 'platform', 2))->send(mailPacingEmail()))
        ->toThrow($refusal::class);
    expect($server->tries)->toBe(1);
    Sleep::assertNeverSlept();
})->with([
    'daily limit' => fn () => new UnexpectedResponseException('452 4.5.3 Daily message limit exceeded (101/100)', 452),
    'wrong password' => fn () => new TransportException('535 Authentication failed', 535),
]);

it('does not pace at all when set to 0', function () {
    $server = mailPacingServer();

    foreach (range(1, 5) as $email) {
        (new PacedTransport($server, app(RateLimiter::class), 'platform', 0))->send(mailPacingEmail());
    }

    Sleep::assertNeverSlept();
    expect($server->received)->toHaveCount(5);
});

it('waits 45 seconds for a mail server to answer, under the queue worker\'s 60', function () {
    foreach (['smtp', 'storefront'] as $mailer) {
        config(["mail.mailers.{$mailer}" => [...config('mail.mailers.smtp'), 'host' => "{$mailer}.example.com"]]);
        Mail::forgetMailers();

        $smtp = (fn () => $this->transport)->call(Mail::mailer($mailer)->getSymfonyTransport());

        expect($smtp->getStream()->getTimeout())->toBe(45.0);
    }
});

/*
 * A server that takes the connection and never says a word. With no limit of
 * its own the send outlived the queue worker, which was stopped first: the
 * failed job said only "has timed out", never that the mail server was silent
 * (two sign-in emails, 2026-12-20).
 */
it('says the mail server timed out when it never answers', function () {
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($silent, false), ':'), 1);

    config(['mail.mailers.smtp' => [...config('mail.mailers.smtp'), 'scheme' => 'smtp', 'url' => null, 'host' => '127.0.0.1', 'port' => $port, 'timeout' => 1]]);
    Mail::forgetMailers();

    try {
        expect(fn () => Mail::mailer('smtp')->getSymfonyTransport()->send(mailPacingEmail()))
            ->toThrow(TransportException::class, 'timed out');
    } finally {
        fclose($silent);
    }
});

it('keeps everything the mailer was set up with', function () {
    config(['mail.mailers.smtp' => [
        ...config('mail.mailers.smtp'), 'scheme' => 'smtp', 'url' => null, 'host' => 'mail.example.com', 'port' => 587,
        'username' => 'banij', 'password' => 'secret', 'local_domain' => 'banij.example.com', 'verify_peer' => false,
    ]]);
    Mail::forgetMailers();

    $smtp = (fn () => $this->transport)->call(Mail::mailer('smtp')->getSymfonyTransport());

    expect($smtp)->toBeInstanceOf(OneWaitSmtpTransport::class)
        ->and((string) $smtp)->toBe('smtp://mail.example.com:587')
        ->and($smtp->getUsername())->toBe('banij')
        ->and($smtp->getPassword())->toBe('secret')
        ->and($smtp->getLocalDomain())->toBe('banij.example.com')
        ->and($smtp->isAutoTls())->toBeTrue()
        ->and($smtp->isTlsRequired())->toBeFalse()
        ->and($smtp->getStream()->isTLS())->toBeFalse()
        ->and($smtp->getStream()->getStreamOptions()['ssl']['verify_peer'])->toBeFalse();

    config(['mail.mailers.smtp.scheme' => 'smtps', 'mail.mailers.smtp.port' => 465]);
    Mail::forgetMailers();

    expect((fn () => $this->transport)->call(Mail::mailer('smtp')->getSymfonyTransport())->getStream()->isTLS())->toBeTrue();
});

/*
 * Where the two live emails were stuck: the server had the whole email and
 * never confirmed it. Giving up must not cost a second full wait for its
 * answer to QUIT, or 45 seconds becomes 90 and the queue worker's 60 run out.
 */
it('waits once, not twice, for a server that takes the email and never confirms it', function () {
    $server = new Process([PHP_BINARY, '-r', <<<'SERVER'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
        $client = stream_socket_accept($server, 30);
        fwrite($client, "220 hello\r\n");
        while (($line = fgets($client)) !== false) {
            fwrite($client, trim($line) === 'DATA' ? "354 go on\r\n" : "250 ok\r\n");
            if (trim($line) === 'DATA') { sleep(30); }
        }
        SERVER]);
    $server->start();
    $server->waitUntil(fn (string $type, string $output): bool => str_contains($output, "\n"));

    config(['mail.mailers.smtp' => [...config('mail.mailers.smtp'), 'scheme' => 'smtp', 'url' => null, 'host' => '127.0.0.1', 'port' => (int) $server->getOutput(), 'timeout' => 4]]);
    Mail::forgetMailers();
    $started = hrtime(true);

    try {
        expect(fn () => Mail::mailer('smtp')->getSymfonyTransport()->send(mailPacingEmail()))
            ->toThrow(TransportException::class, 'timed out');
        // One wait of 4 seconds and 1 more for QUIT; two full waits would be 8.
        expect((hrtime(true) - $started) / 1e9)->toBeGreaterThan(3.5)->toBeLessThan(7.0);
    } finally {
        $server->stop(0);
    }
});
