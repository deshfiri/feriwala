<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\BannerLink;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteSlide;
use App\Domain\Website\WebsiteImageStore;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The home page slider of a storefront: add, change, arrange and remove its
 * pictures (basic branding, §16.3, alongside the single banner). One picture a
 * slide, {@see WIDTH} × {@see HEIGHT}: the storefront scales it to any screen.
 *
 * Files are checked and stored by {@see WebsiteImageStore}, the same as the
 * logo and the banner, and a replaced picture is deleted only once the new
 * one is recorded. Every change is audited and tells the storefront to read
 * its site again, so the slider changes on the next page view.
 */
class ManageWebsiteSlides
{
    /** Enough for a campaign; more is a slider nobody watches to the end. */
    public const MAX_SLIDES = 10;

    /** The frame the storefront shows a slide in, in pixels. */
    public const WIDTH = 1280;

    public const HEIGHT = 400;

    public function __construct(
        protected WebsiteImageStore $images,
        protected RecordAuditLog $audit,
        protected AnnounceWebsiteUpdated $announce,
    ) {}

    /**
     * @param  array{title?: string|null, link_url?: string|null}  $details  already validated
     *
     * @throws WebsiteRefused
     */
    public function add(Website $website, User $actor, UploadedFile $image, array $details): WebsiteSlide
    {
        $this->assertEditable($website);

        if ($website->slides()->count() >= self::MAX_SLIDES) {
            throw WebsiteRefused::tooManySlides(self::MAX_SLIDES);
        }

        $slide = $website->slides()->create([
            'image_path' => $this->images->store($image, $website->public_id, 'slide'),
            'title' => self::title($details['title'] ?? null),
            'link_url' => BannerLink::normalise($details['link_url'] ?? null),
            'position' => ((int) $website->slides()->max('position')) + 1,
            'is_active' => true,
        ]);

        $this->record($website, $actor, 'website.slide_added', ['slide' => $slide->public_id]);
        $this->announce->handle($website);

        return $slide;
    }

    /**
     * Change a slide's caption, link or visibility, and replace its picture.
     *
     * @param  array{title?: string|null, link_url?: string|null, is_active?: bool}  $details  already validated
     *
     * @throws WebsiteRefused
     */
    public function update(
        WebsiteSlide $slide,
        User $actor,
        array $details,
        ?UploadedFile $image = null,
    ): WebsiteSlide {
        $website = $slide->website;
        $this->assertEditable($website);

        $replaced = null;

        if ($image !== null) {
            $path = $this->images->store($image, $website->public_id, 'slide');
            $replaced = $slide->image_path;
            $slide->image_path = $path;
        }

        if (array_key_exists('title', $details)) {
            $slide->title = self::title($details['title']);
        }

        if (array_key_exists('link_url', $details)) {
            $slide->link_url = BannerLink::normalise($details['link_url']);
        }

        if (array_key_exists('is_active', $details)) {
            $slide->is_active = (bool) $details['is_active'];
        }

        $changed = $slide->isDirty();
        $changes = array_keys($slide->getDirty());
        $slide->save();

        // Only once the new one is recorded: an interrupted replacement leaves
        // a stale picture, never a missing one.
        $this->images->delete($replaced);

        if ($changed) {
            $this->record($website, $actor, 'website.slide_updated', ['slide' => $slide->public_id, 'changed' => $changes]);
            $this->announce->handle($website);
        }

        return $slide;
    }

    /**
     * @throws WebsiteRefused
     */
    public function remove(WebsiteSlide $slide, User $actor): void
    {
        $website = $slide->website;
        $this->assertEditable($website);

        $path = $slide->image_path;
        $publicId = $slide->public_id;
        $slide->delete();

        $this->images->delete($path);

        $this->record($website, $actor, 'website.slide_removed', ['slide' => $publicId]);
        $this->announce->handle($website);
    }

    /**
     * Put the shop's slides in the given order: every one of them, each once.
     *
     * @param  list<string>  $publicIds
     *
     * @throws WebsiteRefused
     */
    public function reorder(Website $website, User $actor, array $publicIds): void
    {
        $this->assertEditable($website);

        DB::transaction(function () use ($website, $publicIds): void {
            /** @var array<string, WebsiteSlide> $slides */
            $slides = $website->slides()->lockForUpdate()->get()->keyBy('public_id')->all();

            if (count($publicIds) !== count($slides) || count(array_unique($publicIds)) !== count($publicIds) || array_diff($publicIds, array_keys($slides)) !== []) {
                throw WebsiteRefused::slidesMismatch();
            }

            foreach ($publicIds as $position => $publicId) {
                $slides[$publicId]->forceFill(['position' => $position + 1])->save();
            }
        });

        $this->record($website, $actor, 'website.slides_reordered', ['order' => $publicIds]);
        $this->announce->handle($website);
    }

    private static function title(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 160);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    protected function record(Website $website, User $actor, string $action, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: Website::class,
            auditableId: $website->id,
            after: $after,
            accountId: $website->business_account_id,
            module: 'website',
        ));
    }

    /**
     * @throws WebsiteRefused
     */
    protected function assertEditable(Website $website): void
    {
        if ($website->status->isTerminal()) {
            throw WebsiteRefused::notEditable();
        }
    }
}
