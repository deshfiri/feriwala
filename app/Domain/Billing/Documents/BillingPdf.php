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
use Throwable;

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
 *
 * It never depends on PHP's GD extension, which a server may not have: the
 * engine needs GD for PNG, WebP and GIF pictures, so without it the logo is
 * drawn from a JPEG or SVG only, and a picture that still fails to draw is
 * left out rather than failing the whole document.
 */
class BillingPdf
{
    public const VIEW = 'billing.document';

    /** The template's TrueType fonts: the PDF engine cannot read the browser's woff2 files. */
    public const FONTS = 'fonts/pdf';

    /** Banij's logo as a JPEG on white, which the engine draws without GD. */
    public const PLAIN_LOGO = 'images/pdf/logo.jpg';

    /** The page's right margin in points (0.5 in), matching the template's `@page`. */
    protected const MARGIN_RIGHT = 36.0;

    /** Where the page number sits, in points up from the bottom edge: on the footer's line. */
    protected const PAGE_NUMBER_FROM_BOTTOM = 35;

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

        $data = $this->drawable($this->inEnglish($document));

        try {
            return $this->draw($data);
        } catch (Throwable $e) {
            if (($data['issuer']['logo'] ?? null) === null) {
                throw $e;
            }

            // Most likely a picture the engine cannot draw here: the document goes out without it.
            report($e);
            $data['issuer']['logo'] = null;

            return $this->draw($data);
        }
    }

    /**
     * @param  array<string, mixed>  $document
     */
    protected function draw(array $document): string
    {
        $pdf = Pdf::loadHTML($this->view($document))
            ->setPaper('letter', 'portrait')
            ->setOption([
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isFontSubsettingEnabled' => true,
                'defaultFont' => 'Poppins',
                // Poppins is tall for its size; the engine's usual allowance leaves every line airy.
                'fontHeightRatio' => 0.85,
                'chroot' => [public_path(), resource_path(self::FONTS)],
            ]);

        $pdf->render();
        $generated = $this->inEnglish(fn () => __('package.document.generated_at', ['at' => (string) ($document['generated_at'] ?? '')]));
        $this->numberPages($pdf->getDomPDF(), is_string($generated) ? $generated.'  ·  ' : '');

        return $pdf->output();
    }

    /**
     * The document with a logo this server can draw. Without GD only a JPEG or
     * an SVG can be drawn, so any other logo gives way to Banij's own as a JPEG.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    protected function drawable(array $document): array
    {
        $logo = $document['issuer']['logo'] ?? null;

        if (is_string($logo) && ! $this->canDraw($logo)) {
            $bytes = @file_get_contents(resource_path(self::PLAIN_LOGO));
            $document['issuer']['logo'] = is_string($bytes) ? 'data:image/jpeg;base64,'.base64_encode($bytes) : null;
        }

        return $document;
    }

    /**
     * Whether the engine can draw this picture (a data URI) on this server.
     */
    protected function canDraw(string $image): bool
    {
        return $this->hasGd() || str_starts_with($image, 'data:image/jpeg') || str_starts_with($image, 'data:image/svg+xml');
    }

    /**
     * Whether PHP's GD extension is here, which the engine needs for PNG, WebP and GIF.
     */
    protected function hasGd(): bool
    {
        return function_exists('imagecreatefrompng') && function_exists('imagepng');
    }

    /**
     * "Generated … · Page x of y" in the footer's right-hand corner of every
     * page. Drawn once the layout is done, because only then is the page count
     * known — CSS counters cannot give it.
     */
    protected function numberPages(Dompdf $dompdf, string $prefix = ''): void
    {
        $canvas = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $font = $metrics->getFont('Poppins');
        $size = 5.5;

        // The template's own font failed to load: the document is still whole, only unnumbered.
        if ($font === null) {
            return;
        }

        // Right-aligned by measuring the widest it will be on this document.
        $widest = $prefix.'Page '.$canvas->get_page_count().' of '.$canvas->get_page_count();
        $x = $canvas->get_width() - self::MARGIN_RIGHT - $metrics->getTextWidth($widest, $font, $size);

        $canvas->page_text($x, $canvas->get_height() - self::PAGE_NUMBER_FROM_BOTTOM, $prefix.'Page {PAGE_NUM} of {PAGE_COUNT}', $font, $size, [0.42, 0.45, 0.5]);
    }

    /**
     * The HTML the PDF is drawn from, for checking what a document says.
     *
     * @param  Closure(): array<string, mixed>  $document
     */
    public function html(Closure $document): string
    {
        return $this->view($this->drawable($this->inEnglish($document)));
    }

    /**
     * @param  array<string, mixed>  $document
     */
    protected function view(array $document): string
    {
        return $this->inEnglish(fn () => View::make(self::VIEW, ['document' => $document])->render());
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
