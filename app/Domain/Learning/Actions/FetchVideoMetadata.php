<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\PrivateR2Videos;
use App\Domain\Learning\VideoLinks;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * What a provider says about a video link (decided 2026-12-14, more sources
 * 2026-12-15): which source it is, its title, thumbnail and, where the
 * provider tells it, its length. YouTube's thumbnail needs no request; its
 * length is read by the admin form's player, as YouTube gives none without an
 * API key. Vimeo's oEmbed gives all three; Cloudflare Stream a thumbnail.
 * Bunny Stream and file links say nothing here — the admin form reads a file
 * link's length and picture itself. A private R2 link comes back with a
 * short signed link for the form to read it by. A provider that does not
 * answer leaves the fields for staff to fill — never a guess.
 */
class FetchVideoMetadata
{
    protected const TIMEOUT_SECONDS = 5;

    /**
     * @return array{source: string|null, provider_id: string|null, title: string|null, thumbnail_url: string|null, duration_seconds: int|null, read_url?: string|null}
     */
    public function handle(string $url): array
    {
        $url = trim($url);

        if (($id = VideoLinks::youtubeId($url)) !== null) {
            $oembed = $this->oembed('https://www.youtube.com/oembed', $url);

            return [
                'source' => LearningVideoSource::Youtube->value,
                'provider_id' => $id,
                'title' => is_string($oembed['title'] ?? null) ? $oembed['title'] : null,
                'thumbnail_url' => VideoLinks::youtubeThumbnail($id),
                'duration_seconds' => null,
            ];
        }

        if (($id = VideoLinks::vimeoId($url)) !== null) {
            $oembed = $this->oembed('https://vimeo.com/api/oembed.json', $url);

            return [
                'source' => LearningVideoSource::Vimeo->value,
                'provider_id' => $id,
                'title' => is_string($oembed['title'] ?? null) ? $oembed['title'] : null,
                'thumbnail_url' => is_string($oembed['thumbnail_url'] ?? null) ? $oembed['thumbnail_url'] : null,
                'duration_seconds' => is_numeric($oembed['duration'] ?? null) ? (int) $oembed['duration'] : null,
            ];
        }

        if (($id = VideoLinks::bunnyId($url)) !== null) {
            return $this->found(LearningVideoSource::Bunny, $id);
        }

        if (($stream = VideoLinks::cloudflareStream($url)) !== null) {
            return $this->found(LearningVideoSource::CloudflareStream, $stream['id'], VideoLinks::cloudflareThumbnail($stream['id'], $stream['customer']));
        }

        if (VideoLinks::isFileLink($url)) {
            $private = VideoLinks::privateR2($url);
            $r2 = app(PrivateR2Videos::class);

            return [
                ...$this->found($private !== null || str_ends_with((string) parse_url($url, PHP_URL_HOST), '.r2.dev') ? LearningVideoSource::R2 : LearningVideoSource::Url, null),
                'read_url' => $private === null ? $url : $this->privateFile($url, $private, $r2),
            ];
        }

        return $this->found(null, null);
    }

    /**
     * Where staff's browser reads a private file: one already saved, through
     * Banij; one not saved yet, through a link signed for a few minutes.
     *
     * @param  array{bucket: string, key: string}  $private
     */
    protected function privateFile(string $url, array $private, PrivateR2Videos $r2): ?string
    {
        $saved = LearningVideo::query()->where('url', $url)->whereNotNull('storage_key')->first();

        return match (true) {
            $saved !== null => route('admin.learning-center.videos.file', $saved->public_id),
            $r2->isConnected($private['bucket']) => $r2->linkBeforeSaving($private['key']),
            default => $url,
        };
    }

    /**
     * @return array{source: string|null, provider_id: string|null, title: null, thumbnail_url: string|null, duration_seconds: null}
     */
    protected function found(?LearningVideoSource $source, ?string $id, ?string $thumbnail = null): array
    {
        return [
            'source' => $source?->value,
            'provider_id' => $id,
            'title' => null,
            'thumbnail_url' => $thumbnail,
            'duration_seconds' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function oembed(string $endpoint, string $url): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->acceptJson()->get($endpoint, ['url' => $url, 'format' => 'json']);

            return $response->successful() && is_array($response->json()) ? $response->json() : [];
        } catch (Throwable) {
            return [];
        }
    }
}
