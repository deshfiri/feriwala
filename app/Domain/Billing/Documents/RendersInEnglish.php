<?php

namespace App\Domain\Billing\Documents;

use Closure;
use Illuminate\Support\Facades\App;

/**
 * Invoices and receipts are drawn in English, on paper and as a PDF alike: the
 * PDF engine cannot join Bangla letters, and the printout has to say exactly
 * what the PDF says.
 */
trait RendersInEnglish
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function inEnglish(Closure $callback): mixed
    {
        $locale = App::getLocale();
        App::setLocale('en');

        try {
            return $callback();
        } finally {
            App::setLocale($locale);
        }
    }
}
