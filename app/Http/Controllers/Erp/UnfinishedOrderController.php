<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\Notification\Website\SmsPricing;
use App\Domain\Order\Actions\ChooseUnfinishedOrders;
use App\Domain\Order\Actions\FollowUnfinishedOrder;
use App\Domain\Order\Actions\RemindShopper;
use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\Exceptions\UnfinishedOrderRefused;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Domain\Order\Queries\UnfinishedOrderIndex;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as Rows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Orders shoppers began at the partner's storefronts and did not place (D99), to
 * call, write to, or take the order for. Self-scoped: only of the websites of
 * this account that this person may run.
 */
class UnfinishedOrderController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(protected UnfinishedOrderIndex $index) {}

    public function index(Request $request, SmsPricing $pricing, SmsEventSwitch $switch): Response
    {
        $websites = $this->websites($request);
        $show = $request->string('show')->toString();
        $website = $request->string('storefront')->toString();
        $filters = [
            'show' => in_array($show, UnfinishedOrderIndex::SHOWS, true) ? $show : UnfinishedOrderIndex::SHOWS[0],
            'website' => $websites->contains('public_id', $website) ? $website : null,
            'search' => mb_substr(trim($request->string('search')->toString()), 0, 80),
        ];

        $page = $this->index->filtered($this->index->of($websites), $filters)
            ->with(['website', 'order:id,public_id,reference,storefront_order_reference'])
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->paginate(UnfinishedOrderIndex::PER_PAGE)
            ->withQueryString();
        $rows = $this->index->present($page->getCollection());

        return Inertia::render('store-orders/unfinished', [
            'orders' => $page->through(function () use (&$rows): array {
                return (array) array_shift($rows);
            }),
            'figures' => $this->index->figures($websites),
            'filters' => ['show' => $filters['show'], 'storefront' => $filters['website']],
            'kept_days' => UnfinishedOrder::KEPT_DAYS,
            'sms' => [
                'price' => $pricing->perSms()->jsonSerialize(),
                'on' => $switch->isSwitchedOn(SmsEvent::UnfinishedOrderReminder->value),
            ],
            'storefronts' => array_values($websites->map(fn (Website $one): array => [
                'value' => $one->public_id,
                'label' => $one->name,
                'keeps' => $one->keeps_unfinished_orders,
                'reminds' => $one->reminds_unfinished_orders,
            ])->all()),
        ]);
    }

    /** One SMS with the link that opens their basket again. */
    public function remind(Request $request, string $unfinished, RemindShopper $remind): RedirectResponse
    {
        try {
            $remind->handle($this->unfinished($request, $unfinished), $this->person($request));
        } catch (UnfinishedOrderRefused $refused) {
            throw ValidationException::withMessages(['unfinished' => $refused->getMessage()]);
        }

        return $this->done('reminded');
    }

    /** In touch with them, or they do not want it. */
    public function follow(Request $request, string $unfinished, FollowUnfinishedOrder $follow): RedirectResponse
    {
        $to = UnfinishedOrderStatus::from($request->validate([
            'status' => ['required', Rule::in([UnfinishedOrderStatus::Contacted->value, UnfinishedOrderStatus::Dismissed->value])],
        ])['status']);

        try {
            $follow->handle($this->unfinished($request, $unfinished), $to, $this->person($request));
        } catch (UnfinishedOrderRefused $refused) {
            throw ValidationException::withMessages(['unfinished' => $refused->getMessage()]);
        }

        return $this->done($to->value);
    }

    /** Whether each shop keeps them, and whether one SMS goes by itself. */
    public function settings(Request $request, ChooseUnfinishedOrders $choose): RedirectResponse
    {
        $websites = $this->websites($request)->keyBy('public_id');
        $chosen = $request->validate([
            'storefronts' => ['required', 'array', 'max:200'],
            'storefronts.*.id' => ['required', 'string', Rule::in($websites->keys()->all())],
            'storefronts.*.keeps' => ['required', 'boolean'],
            'storefronts.*.reminds' => ['required', 'boolean'],
        ])['storefronts'];

        foreach ($chosen as $one) {
            /** @var Website $website */
            $website = $websites[$one['id']];
            $choose->handle($website, (bool) $one['keeps'], (bool) $one['reminds'], $this->person($request));
        }

        return $this->done('saved');
    }

    protected function done(string $what): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('unfinished_orders.done.'.$what)]);

        return back();
    }

    protected function unfinished(Request $request, string $publicId): UnfinishedOrder
    {
        return $this->index->of($this->websites($request))->where('public_id', $publicId)->firstOrFail();
    }

    /** @return Rows<int, Website> */
    protected function websites(Request $request): Rows
    {
        return $this->index->websites($this->person($request), $this->businessAccountFor($request)->id);
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
