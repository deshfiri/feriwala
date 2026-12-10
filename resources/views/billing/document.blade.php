{{--
    A Banij invoice or receipt as a US Letter PDF (App\Domain\Billing\Documents\BillingPdf).

    The document itself, its styles and its footer are shared with the print
    page (billing.print); this shell adds what only the PDF engine needs: its
    TrueType fonts, and a footer fixed to the bottom of every page.

    Long documents run onto more pages by themselves: the lines' heading
    repeats on each page, a line never splits across two, the totals stay in
    one piece, and BillingPdf draws "Page x of y" in the footer.

    @var array<string, mixed> $document  App\Domain\Billing\Documents\BillingDocument
--}}
@php($font = fn (string $file) => 'file://'.resource_path(App\Domain\Billing\Documents\BillingPdf::FONTS.'/'.$file))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $document['title'] }} {{ $document['number'] }}</title>
    <style>
        @font-face { font-family: 'Poppins'; font-weight: normal; font-style: normal; src: url('{{ $font('Poppins-Regular.ttf') }}') format('truetype'); }
        @font-face { font-family: 'Poppins'; font-weight: bold; font-style: normal; src: url('{{ $font('Poppins-SemiBold.ttf') }}') format('truetype'); }
        @font-face { font-family: 'Poppins Medium'; font-weight: normal; font-style: normal; src: url('{{ $font('Poppins-Medium.ttf') }}') format('truetype'); }

        /* US Letter; the bottom margin holds the one-line footer. Kept tight so a page holds as many lines as it can. */
        @page { size: 8.5in 11in; margin: 0.4in 0.5in 0.6in; }

@include('billing.partials.styles')

        .watermark { position: fixed; top: 3.6in; left: 0; width: 100%; }
        .footer { position: fixed; left: 0; right: 0; bottom: -0.38in; height: 0.24in; }
    </style>
</head>
<body>
    @if ($document['is_sandbox'])
        <div class="watermark">{{ __('package.document.test_watermark') }}</div>
    @endif

    <div class="footer">
        @include('billing.partials.footer', ['numbered' => true])
    </div>

    @include('billing.partials.sheet')
</body>
</html>
