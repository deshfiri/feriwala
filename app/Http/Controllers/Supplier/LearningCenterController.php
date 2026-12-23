<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Learning\LearningViewer;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Concerns\ServesLearningCenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * The Learning Center in the Vendor panel (D112): the published videos meant
 * for vendors, or for everyone. Each vendor's progress is their own.
 */
class LearningCenterController extends Controller
{
    use ServesLearningCenter;

    protected function viewer(Request $request): LearningViewer
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        return LearningViewer::vendor($supplier);
    }

    protected function pages(): string
    {
        return 'supplier/learning';
    }
}
