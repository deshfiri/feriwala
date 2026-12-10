<?php

namespace App\Domain\Billing\Documents;

use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;

/**
 * An invoice or receipt as a page to print, the way an order's invoice
 * prints: Banij's print panel above the paper — paper size, copies, close,
 * print, and the PDF — and with `autoprint` the browser's print dialog at
 * once. Download PDF stays {@see BillingPdf}'s, a file and nothing else.
 *
 * The paper is the PDF's own template (billing.partials.*), drawn in English
 * like the PDF, so the printout and the download always say the same thing.
 */
class BillingPrintPage
{
    use RendersInEnglish;

    public const VIEW = 'billing.print';

    /** The papers it prints on: US Letter first, as the PDF. */
    public const SIZES = ['letter' => 'Letter', 'a4' => 'A4'];

    /**
     * @param  Closure(): array<string, mixed>  $document  built inside the English locale
     * @param  string  $pageUrl  this page's own address, without size or autoprint
     */
    public function response(Closure $document, string $pageUrl, string $pdfUrl, string $size, bool $autoprint): Response
    {
        $size = array_key_exists($size, self::SIZES) ? $size : 'letter';

        [$data, $sheet, $footer, $watermark] = $this->inEnglish(function () use ($document) {
            $data = $document();

            return [
                $data,
                new HtmlString(View::make('billing.partials.sheet', ['document' => $data])->render()),
                new HtmlString(View::make('billing.partials.footer', ['document' => $data, 'numbered' => false])->render()),
                $data['is_sandbox'] ? __('package.document.test_watermark') : null,
            ];
        });

        $html = View::make(self::VIEW, [
            'document' => $data,
            'sheet' => $sheet,
            'footer' => $footer,
            'watermark' => is_string($watermark) ? $watermark : null,
            'size' => $size,
            'sizes' => array_map(fn (string $paper) => [
                'label' => self::SIZES[$paper],
                'url' => $pageUrl.'?'.http_build_query(['size' => $paper]),
                'active' => $paper === $size,
            ], array_keys(self::SIZES)),
            // The panel speaks the reader's language; the paper stays English.
            'panelTitle' => __('package.document.'.$data['kind']).' '.$data['number'],
            'pdfUrl' => $pdfUrl,
            'autoprint' => $autoprint,
        ])->render();

        return new Response($html, Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            // A financial document with the account's address: never cached, never indexed, never framed elsewhere.
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src 'self'; script-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
        ]);
    }
}
