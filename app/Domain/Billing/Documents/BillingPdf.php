<?php

namespace App\Domain\Billing\Documents;

use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns a {@see BillingDocument} into a downloadable A4 PDF.
 *
 * Always drawn in English. The PDF engine cannot join Bangla letters, so a
 * Bangla document would come out broken; a formal invoice in English is what
 * a business keeps for its books either way. The page reads only what it is
 * given — remote loading and PHP in the template stay off.
 */
class BillingPdf
{
    public const VIEW = 'billing.document';

    /**
     * @param  Closure(): array<string, mixed>  $document  built inside the English locale
     */
    public function download(Closure $document, string $number): Response
    {
        $html = $this->inEnglish(fn () => View::make(self::VIEW, ['document' => $document()])->render());

        // dompdf caches the fonts it has measured here, and does not create it.
        File::ensureDirectoryExists(storage_path('fonts'));

        return Pdf::loadHTML($html)
            ->setPaper('a4')
            ->setOption([
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isFontSubsettingEnabled' => true,
                'defaultFont' => 'Noirrit',
                'chroot' => [public_path()],
            ])
            ->download(self::filename($number));
    }

    /**
     * The HTML the PDF is drawn from, for checking what a document says.
     *
     * @param  Closure(): array<string, mixed>  $document
     */
    public function html(Closure $document): string
    {
        return $this->inEnglish(fn () => View::make(self::VIEW, ['document' => $document()])->render());
    }

    public static function filename(string $number): string
    {
        return preg_replace('/[^A-Za-z0-9_-]+/', '-', $number).'.pdf';
    }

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
