<?php

namespace App\Domain\Billing\Documents;

use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns a {@see BillingDocument} into a real PDF, drawn on the server on US
 * Letter paper (8.5 × 11 in).
 *
 * Two ways out: as a download (an attachment named after the document) or
 * inline, which the browser opens in its own PDF viewer — what "Print" uses,
 * so the printed page is the PDF itself and never a screen layout.
 *
 * Always drawn in English. The PDF engine cannot join Bangla letters, so a
 * Bangla document would come out broken; a formal invoice in English is what
 * a business keeps for its books either way. The page reads only what it is
 * given — remote loading and PHP in the template stay off; the only files it
 * may open are its own fonts and the public folder.
 */
class BillingPdf
{
    public const VIEW = 'billing.document';

    /** The template's TrueType fonts: the PDF engine cannot read the browser's woff2 files. */
    public const FONTS = 'fonts/pdf';

    /** The page's right margin in points (0.55 in), matching the template's `@page`. */
    protected const MARGIN_RIGHT = 39.6;

    /** Where the page number's baseline sits, in points up from the bottom edge: the footer's second line. */
    protected const PAGE_NUMBER_FROM_BOTTOM = 38;

    /**
     * @param  Closure(): array<string, mixed>  $document  built inside the English locale
     */
    public function download(Closure $document, string $number): Response
    {
        return $this->respond($document, $number, HeaderUtils::DISPOSITION_ATTACHMENT);
    }

    /**
     * The same PDF for the browser to open in place, for viewing or printing.
     *
     * @param  Closure(): array<string, mixed>  $document
     */
    public function inline(Closure $document, string $number): Response
    {
        return $this->respond($document, $number, HeaderUtils::DISPOSITION_INLINE);
    }

    /**
     * The PDF's bytes.
     *
     * @param  Closure(): array<string, mixed>  $document
     */
    public function render(Closure $document): string
    {
        // dompdf caches the fonts it has measured here, and does not create it.
        File::ensureDirectoryExists(storage_path('fonts'));

        $pdf = Pdf::loadHTML($this->html($document))
            ->setPaper('letter', 'portrait')
            ->setOption([
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isFontSubsettingEnabled' => true,
                'defaultFont' => 'Poppins',
                'chroot' => [public_path(), resource_path(self::FONTS)],
            ]);

        $pdf->render();
        $this->numberPages($pdf->getDomPDF());

        return $pdf->output();
    }

    /**
     * "Page x of y" in the footer's bottom-right corner of every page. Drawn
     * once the layout is done, because only then is the page count known —
     * CSS counters cannot give it.
     */
    protected function numberPages(Dompdf $dompdf): void
    {
        $canvas = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $font = $metrics->getFont('Poppins');
        $size = 6.5;

        // The template's own font failed to load: the document is still whole, only unnumbered.
        if ($font === null) {
            return;
        }

        // Right-aligned by measuring the widest it will be on this document.
        $widest = 'Page '.$canvas->get_page_count().' of '.$canvas->get_page_count();
        $x = $canvas->get_width() - self::MARGIN_RIGHT - $metrics->getTextWidth($widest, $font, $size);

        $canvas->page_text($x, $canvas->get_height() - self::PAGE_NUMBER_FROM_BOTTOM, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, $size, [0.42, 0.45, 0.5]);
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
     * @param  Closure(): array<string, mixed>  $document
     */
    protected function respond(Closure $document, string $number, string $disposition): Response
    {
        return new Response($this->render($document), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, self::filename($number)),
            // A financial document: never kept by a shared cache, never read as anything but a PDF.
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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
