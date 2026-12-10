{{--
    A Banij invoice or receipt as a page to print (App\Domain\Billing\Documents\BillingPrintPage),
    opened from Print the way an order's invoice is: Banij's print panel above
    the paper (paper size, copies, close, print, and the PDF), and the browser's
    print dialog straight away when asked with `autoprint`.

    The document itself, its styles and its footer are the PDF's own
    (billing.partials.*), drawn in English like the PDF. Only the panel speaks
    the reader's language; none of it reaches the paper.

    @var array<string, mixed> $document  App\Domain\Billing\Documents\BillingDocument
    @var \Illuminate\Support\HtmlString $sheet   billing.partials.sheet, already drawn in English
    @var \Illuminate\Support\HtmlString $footer  billing.partials.footer, already drawn in English
    @var string|null $watermark  the test payment's mark, in English
    @var string $size  letter | a4
    @var list<array{label: string, url: string, active: bool}> $sizes
    @var string $panelTitle
    @var string $pdfUrl
    @var bool $autoprint
--}}
@php
    $a4 = $size === 'a4';
    $paperNames = ['letter' => 'Letter', 'a4' => 'A4'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $document['title'] }} {{ $document['number'] }}</title>
    <style>
        @font-face { font-family: 'Poppins'; font-weight: normal; font-style: normal; font-display: block; src: url('{{ asset('fonts/poppins-400.woff2') }}') format('woff2'); }
        @font-face { font-family: 'Poppins'; font-weight: bold; font-style: normal; font-display: block; src: url('{{ asset('fonts/poppins-600.woff2') }}') format('woff2'); }
        @font-face { font-family: 'Poppins Medium'; font-weight: normal; font-style: normal; font-display: block; src: url('{{ asset('fonts/poppins-500.woff2') }}') format('woff2'); }

        /* The PDF's own margins, on the paper chosen. */
        @page { size: {{ $a4 ? 'A4' : 'letter' }}; margin: 0.4in 0.5in 0.6in; }

@include('billing.partials.styles')

        html, body { background: #fff; }
        body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }

        /*
         * One sheet of paper: the document, then its footer at the foot of the
         * page. Kept a little shorter than the page itself, which browsers fill
         * less than fully, so a one-page document never spills its footer over.
         */
        .paper {
            position: relative;
            display: flex;
            flex-direction: column;
            min-height: {{ $a4 ? '9.3in' : '8.7in' }};
            break-after: page;
            page-break-after: always;
        }
        .paper:last-of-type { break-after: auto; page-break-after: auto; }
        .paper__body { flex: 1 0 auto; }
        .paper .footer { margin-top: 10px; break-inside: avoid; }
        .paper .watermark { position: absolute; top: 3.2in; left: 0; width: 100%; pointer-events: none; }

        @media screen {
            body { background: #f5f5f4; padding: 0 0 32px; }
            .paper {
                width: {{ $a4 ? '210mm' : '8.5in' }};
                min-height: {{ $a4 ? '297mm' : '11in' }};
                margin: 0 auto 20px;
                padding: 0.4in 0.5in 0.6in;
                background: #fff;
                border: 1px solid #e7e5e4;
                border-radius: 10px;
                box-shadow: 0 1px 3px rgba(28, 25, 23, .06), 0 8px 24px rgba(28, 25, 23, .06);
            }
        }

        /* A phone: the paper fits the screen instead of running off it. */
        @media screen and (max-width: 9in) {
            .paper { width: auto; min-height: 0; margin: 0 8px 16px; padding: 20px 16px; }
        }
    </style>
</head>
<body>
    @include('print.panel', [
        'panelTitle' => $panelTitle,
        'panelItem' => '.paper',
        'panelSizeLabel' => __('print.panel.paper'),
        'panelSizes' => $sizes,
        'panelHint' => __('print.panel.hint_invoice', ['paper' => $paperNames[$size] ?? strtoupper($size)]),
        'panelMissing' => null,
        'panelSwitch' => ['label' => __('package.document.download_pdf'), 'url' => $pdfUrl],
    ])

    <section class="paper" data-document="{{ $document['kind'] }}" data-number="{{ $document['number'] }}">
        @if ($watermark !== null)
            <div class="watermark" aria-hidden="true">{{ $watermark }}</div>
        @endif

        <div class="paper__body">{{ $sheet }}</div>

        <div class="footer">{{ $footer }}</div>
    </section>

    @if ($autoprint)
        <script>
            // Once the page and its fonts are in, so the first print already looks right.
            window.addEventListener('load', function () {
                (document.fonts ? document.fonts.ready : Promise.resolve()).then(function () { window.print(); });
            });
        </script>
    @endif
</body>
</html>
