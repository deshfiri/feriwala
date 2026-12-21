<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Actions\RecordContentUse;
use App\Domain\ContentLibrary\Actions\RequestContentArchive;
use App\Domain\ContentLibrary\ContentPresenter;
use App\Domain\ContentLibrary\Enums\ContentGroup;
use App\Domain\ContentLibrary\Models\ContentArchive;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Queries\PartnerContentLibrary;
use App\Domain\ContentLibrary\Support\ContentDownload;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The Partner's Content Library (D90, D92): the Products that have content, the
 * content of one, and saving it, one item or a ZIP. Every request asks again
 * whether the account may use the Product; what it may not is a 404, as in the
 * catalogue.
 */
class ContentLibraryController extends Controller
{
    use ResolvesBusinessAccount;

    public const PER_PAGE = [25, 50, 100];

    public const MOST_OPEN = 5;

    public function __construct(
        protected PartnerContentLibrary $library,
        protected ContentPresenter $presenter,
        protected RecordContentUse $uses,
        protected ContentDownload $downloads,
    ) {}

    public function index(Request $request): Response
    {
        $account = $this->businessAccountFor($request);
        $reader = $this->reader($request);
        $perPage = (int) $request->query('per_page', '25');

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['nullable', Rule::in(PartnerContentLibrary::SORTS)],
        ]);

        $products = $this->library->products(
            $account,
            trim($request->string('search')->toString()),
            in_array($perPage, self::PER_PAGE, true) ? $perPage : self::PER_PAGE[0],
            [
                'group' => ContentGroup::tryFrom($request->string('group')->toString()),
                'only_new' => $request->boolean('new'),
                'from' => isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->startOfDay() : null,
                'to' => isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->endOfDay() : null,
                'sort' => $validated['sort'] ?? 'latest',
            ],
            $reader,
        );

        $listed = $products->getCollection()->pluck('slug');
        $opened = [];
        $focus = null;

        // The rows the address says are open come with their content, so Back
        // finds the list as it was left. One a notification points at that is not
        // on this page is put at the top of it.
        foreach (array_slice(array_filter(explode(',', $request->string('open')->toString())), 0, self::MOST_OPEN) as $slug) {
            $product = $this->library->product($account, $slug, $reader);

            if ($product === null) {
                continue;
            }

            $opened[$slug] = $this->library->items($product, null, 1, $reader);

            if ($request->filled('release') && ! $listed->contains($slug)) {
                $focus = $this->row($product);
            }
        }

        return Inertia::render('content-library/index', [
            'products' => $products->through($this->row(...)),
            'opened' => $opened === [] ? (object) [] : $opened,
            'focus' => $focus,
            'new_count' => $this->library->newCount($account, $reader),
        ]);
    }

    /** The address a Product's content had of its own (D90): now a row of the list, opened. */
    public function show(Request $request, string $product): RedirectResponse
    {
        abort_if($this->library->product($this->businessAccountFor($request), $product) === null, 404);

        return to_route('content-library.index', ['open' => $product, 'release' => 'latest']);
    }

    /** A page of one Product's content, for a row opened in the list. */
    public function items(Request $request, string $product): JsonResponse
    {
        return response()->json($this->library->items(
            $this->productFor($request, $product),
            ContentGroup::tryFrom($request->string('group')->toString()),
            $request->integer('page', 1),
            $this->reader($request),
        ));
    }

    /** One item opened. It is no longer new to this person. */
    public function item(Request $request, string $item): JsonResponse
    {
        $record = $this->itemFor($request, $item);
        $this->uses->seen($this->reader($request), $this->currentBusinessAccount($request), [$record->id]);

        return response()->json($this->presenter->preview($record, $record->product));
    }

    /** Copied, or opened somewhere else. */
    public function seen(Request $request, string $item): JsonResponse
    {
        $this->uses->seen($this->reader($request), $this->currentBusinessAccount($request), [$this->itemFor($request, $item)->id]);

        return response()->json(['message' => 'ok']);
    }

    public function readAll(Request $request): JsonResponse
    {
        $this->businessAccountFor($request);
        $this->uses->allRead($this->reader($request));

        return response()->json(['message' => __('content_library.said.all_read')]);
    }

    public function download(Request $request, string $item): HttpResponse
    {
        $record = $this->itemFor($request, $item);
        $answer = $this->downloads->respond($record);

        // Counted when there is something to save, not when it was only asked for.
        if ($answer === null) {
            return $this->downloads->missing();
        }

        $this->uses->downloaded($this->reader($request), $this->currentBusinessAccount($request), [$record->id], 'single');

        return $answer;
    }

    /** Asks for a ZIP: everything, one kind, or the ones chosen. */
    public function archive(Request $request, RequestContentArchive $archives, string $product): JsonResponse
    {
        $record = $this->productFor($request, $product);

        $validated = $request->validate([
            'group' => ['nullable', Rule::enum(ContentGroup::class)],
            'ids' => ['nullable', 'array', 'list', 'min:1', 'max:500'],
            'ids.*' => ['string'],
        ]);

        $group = isset($validated['group']) ? ContentGroup::from($validated['group']) : null;

        try {
            $archive = $archives->handle($this->reader($request), $record, $this->library->downloadable($record, $group, $validated['ids'] ?? null), $group);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['archive' => $refused->getMessage()]);
        }

        return response()->json($this->stateOf($archive), 202);
    }

    /** How far a ZIP is. */
    public function archiveState(Request $request, string $archive): JsonResponse
    {
        return response()->json($this->stateOf($this->archiveFor($request, $archive)));
    }

    public function archiveDownload(Request $request, string $archive): HttpResponse
    {
        $record = $this->archiveFor($request, $archive);
        $answer = $this->downloads->archive($record);

        if ($answer === null) {
            return $this->downloads->missing();
        }

        $this->uses->downloaded($this->reader($request), $this->currentBusinessAccount($request), $record->item_ids, 'archive');

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(Product $product): array
    {
        return [
            'slug' => $product->slug,
            'name' => $product->name,
            'bpc' => $product->sku,
            'image' => $this->presenter->picture($product),
            'counts' => (object) $product->getAttribute('content_counts'),
            'latest_at' => $product->getAttribute('latest_release_at')->toIso8601String(),
            'new_count' => (int) $product->getAttribute('new_count'),
        ];
    }

    /**
     * @return array{id: string, status: string, percent: int, files: int, skipped: list<string>, failure: string|null}
     */
    protected function stateOf(ContentArchive $archive): array
    {
        return [
            'id' => $archive->public_id,
            'status' => $archive->status,
            'percent' => $archive->percent(),
            'files' => $archive->files_total,
            'skipped' => $archive->skipped,
            'failure' => $archive->failure === null ? null : (string) __('content_library.archive.failure.'.$archive->failure),
        ];
    }

    protected function productFor(Request $request, string $slug): Product
    {
        return $this->library->product($this->businessAccountFor($request), $slug) ?? abort(404);
    }

    protected function itemFor(Request $request, string $publicId): ContentItem
    {
        return $this->library->item($this->businessAccountFor($request), $publicId) ?? abort(404);
    }

    protected function archiveFor(Request $request, string $publicId): ContentArchive
    {
        return $this->library->archive($this->businessAccountFor($request), $publicId) ?? abort(404);
    }

    protected function reader(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
