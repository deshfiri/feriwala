<?php

namespace App\Domain\Notification;

use App\Domain\Notification\Models\ShortLink;
use App\Models\User;
use App\Support\Security\OwnAddress;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Short, unguessable addresses for text messages, where every character costs.
 *
 * A code is 10 random letters and digits (about 59 bits), so nobody finds one
 * by counting. It only ever points at a path on this site — never somewhere
 * else — and grants nothing: the page behind it still asks who is signed in.
 * One person gets one code per page, reused until it expires.
 */
class ShortLinks
{
    public const LENGTH = 10;

    /**
     * @param  string  $path  a path on this site, e.g. "/support/01J…"
     */
    public function to(string $path, string $purpose, ?User $for = null, ?CarbonImmutable $expiresAt = null): string
    {
        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new InvalidArgumentException('A short link points at a path on this site.');
        }

        $existing = ShortLink::query()
            ->where('purpose', $purpose)
            ->where('target', $path)
            ->where('user_id', $for?->id)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();

        return $this->url($existing ?? $this->create($path, $purpose, $for, $expiresAt));
    }

    public function url(ShortLink $link): string
    {
        return OwnAddress::for(route('short-link', $link->code, false));
    }

    protected function create(string $path, string $purpose, ?User $for, ?CarbonImmutable $expiresAt): ShortLink
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return ShortLink::query()->create([
                    'code' => Str::random(self::LENGTH),
                    'purpose' => $purpose,
                    'target' => $path,
                    'user_id' => $for?->id,
                    'expires_at' => $expiresAt,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Two codes alike is vanishingly rare; draw again, but never forever.
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }
}
