<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\VideoLinks;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * What a provider says about a video link (decided 2026-12-14): its title,
 * thumbnail and, where the provider tells it, its length. YouTube's thumbnail
 * needs no request; its length is read by the admin form's player, as YouTube
 * gives none without an API key. Vimeo's oEmbed gives all three. A provider
 * that does not answer leaves the fields for staff to fill — never a guess.
 */
class FetchVideoMetadata
{
    protected const TIMEOUT_SECONDS = 5;

    /**
     * @return array{source: string|null, provider_id: string|null, title: string|null, thumbnail_url: string|null, duration_seconds: int|null}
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

        return [
            'source' => VideoLinks::isPlayableLink($url) ? LearningVideoSource::Url->value : null,
            'provider_id' => null,
            'title' => null,
            'thumbnail_url' => null,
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
