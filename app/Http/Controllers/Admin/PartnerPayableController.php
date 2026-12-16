<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Queries\PartnerPayableBook;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What every Partner owes Banij for sales below their wholesale price (D72).
 *
 * Read-only: it is raised by the sale, recovered from the wallet and undone with
 * the sale, so there is nothing here for a person to change.
 */
class PartnerPayableController extends Controller
{
    public function __construct(protected PartnerPayableBook $book) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', PartnerPayable::class);

        $filters = $this->book->filters($request->query());

        return Inertia::render('admin/partner-payables/index', [
            'payables' => $this->book->paginate(null, $filters),
            'totals' => $this->book->totals(null, $filters),
            'filters' => $filters,
            'statuses' => $this->book->statuses(),
        ]);
    }

    public function show(PartnerPayable $payable): Response
    {
        Gate::authorize('viewAny', PartnerPayable::class);

        return Inertia::render('admin/partner-payables/show', ['payable' => $this->book->detail($payable, forStaff: true)]);
    }
}
