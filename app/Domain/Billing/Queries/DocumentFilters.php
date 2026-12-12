<?php

namespace App\Domain\Billing\Queries;

use Illuminate\Http\Request;

/**
 * What the Invoices and receipts page narrows its list by (D68): a typed
 * number or reference, a state where the list has one, and a date range.
 */
final class DocumentFilters
{
    /**
     * @param  list<string>  $states  The states this list can be narrowed to.
     * @return array{search: string|null, status: string|null, from: string|null, to: string|null}
     */
    public static function from(Request $request, array $states): array
    {
        $search = trim($request->string('search')->toString());
        $status = $request->string('status')->toString();
        $date = fn (string $key): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value = $request->string($key)->toString()) === 1 ? $value : null;

        return [
            'search' => $search === '' ? null : mb_substr($search, 0, 64),
            'status' => in_array($status, $states, true) ? $status : null,
            'from' => $date('from'),
            'to' => $date('to'),
        ];
    }

    /** A LIKE pattern matching the term anywhere, the term's own wildcards escaped. */
    public static function like(string $term): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
    }
}
