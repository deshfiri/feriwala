{{--
    The print panel above every printable page (invoices, shipping labels), in
    Banij's own look: its logo, Poppins, rounded controls and the button colour
    chosen under Admin → Branding. What is about to print, the paper or label
    size, how many copies, print, and the one tip that makes the printout come
    out right. Shown on screen only — none of it reaches the paper.

    The page's content policy allows no form and no outside asset, so options
    are links (a size reloads the page at that size) and one inline script
    (copies are drawn on the page itself, so the print dialog needs no setting).

    @var string $panelTitle             e.g. "3 invoices"
    @var string $panelItem              CSS selector of one printable page: ".invoice" or ".label"
    @var list<array{label: string, url: string, active: bool}> $panelSizes
    @var string|null $panelSizeLabel    what the size options are called
    @var string|null $panelHint         how to set up the print dialog
    @var string|null $panelMissing      what was asked for but could not be printed
    @var array{label: string, url: string}|null $panelSwitch   the same orders' other printout
--}}
@php($printBrand = app(\App\Domain\Settings\PrintBrand::class))
@php($printButton = app(\App\Domain\Settings\Branding::class)->button())
@php($printLogo = $printBrand->banijLogo())
<style>
    @foreach ([400, 500, 600] as $weight)
    @if (is_file(public_path("fonts/poppins-{$weight}.woff2")))
    @font-face { font-family: 'Poppins'; font-style: normal; font-weight: {{ $weight }}; font-display: swap; src: url('{{ asset("fonts/poppins-{$weight}.woff2") }}') format('woff2'); }
    @endif
    @endforeach

    /* Banij's own controls, drawn with borders only: nothing here may tint or shade the printout. */
    .print-panel {
        --pp-brand: {{ $printButton->hex() }};
        --pp-on: {{ $printButton->onColor() }};
        position: sticky; top: 0; z-index: 10;
        font-family: 'Poppins', 'Li Ador Noirrit', system-ui, -apple-system, 'Segoe UI', sans-serif;
        font-size: 13px; line-height: 1; color: #1c1917;
        background: #fff; border-bottom: 1px solid #e7e5e4;
        margin: 0 0 20px;
    }
    .print-panel__inner {
        max-width: 1040px; margin: 0 auto; padding: 8px 16px; min-height: 48px; box-sizing: border-box;
        display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px;
    }
    .print-panel__brand { display: flex; align-items: center; gap: 10px; margin-right: auto; min-width: 0; }
    .print-panel__logo { height: 20px; width: auto; display: block; }
    .print-panel__divider { width: 1px; height: 18px; background: #e7e5e4; }
    .print-panel__title { font-weight: 500; font-size: 13px; color: #44403c; white-space: nowrap; }

    /* A segmented choice, as Banij's tabs draw one. */
    .print-panel__tabs { display: inline-flex; align-items: center; gap: 2px; height: 32px; padding: 3px; box-sizing: border-box; border-radius: 8px; background: #f5f5f4; }
    .print-panel__tabs a {
        display: inline-flex; align-items: center; height: 26px; padding: 0 10px; box-sizing: border-box;
        border-radius: 6px; border: 1px solid transparent; color: #78716c; text-decoration: none; font-weight: 500; white-space: nowrap;
    }
    .print-panel__tabs a:hover { color: #1c1917; }
    .print-panel__tabs a[aria-current="true"] { background: #fff; border-color: #e7e5e4; color: #1c1917; }

    /* Copies: minus, the count, plus. */
    .print-panel__stepper { display: inline-flex; align-items: center; height: 32px; border: 1px solid #e7e5e4; border-radius: 8px; overflow: hidden; background: #fff; }
    .print-panel__stepper button {
        font: inherit; width: 28px; height: 30px; border: 0; background: #fff; color: #57534e; cursor: pointer; font-size: 15px;
    }
    .print-panel__stepper button:hover { background: #f5f5f4; color: #1c1917; }
    .print-panel__stepper button:disabled { color: #d6d3d1; cursor: default; background: #fff; }
    .print-panel__stepper output {
        min-width: 58px; padding: 0 4px; text-align: center; font-weight: 500; white-space: nowrap;
        border-left: 1px solid #e7e5e4; border-right: 1px solid #e7e5e4; line-height: 30px;
    }

    .print-panel__outline, .print-panel__primary {
        font: inherit; font-weight: 500; height: 32px; padding: 0 12px; box-sizing: border-box; border-radius: 8px;
        display: inline-flex; align-items: center; gap: 6px; cursor: pointer; text-decoration: none; white-space: nowrap;
    }
    .print-panel__outline { border: 1px solid #e7e5e4; background: #fff; color: #1c1917; }
    .print-panel__outline:hover { background: #f5f5f4; }
    .print-panel__primary { border: 1px solid var(--pp-brand); background: var(--pp-brand); color: var(--pp-on); }
    .print-panel__primary:hover { filter: brightness(.94); }
    .print-panel__primary svg { width: 15px; height: 15px; }
    .print-panel a:focus-visible, .print-panel button:focus-visible { outline: 2px solid var(--pp-brand); outline-offset: 2px; }

    .print-panel__warning {
        max-width: 1040px; margin: 0 auto; padding: 0 16px 8px; box-sizing: border-box; font-size: 12px; line-height: 1.4; color: #9a3412;
    }

    @media print {
        .print-panel, .print-panel__copy-marker { display: none !important; }
    }
</style>

<div class="print-panel" role="region" aria-label="{{ __('print.panel.aria') }}" data-print-panel>
    <div class="print-panel__inner">
        <div class="print-panel__brand">
            @if ($printLogo)
                <img class="print-panel__logo" src="{{ $printLogo }}" alt="{{ config('app.name') }}">
                <span class="print-panel__divider" aria-hidden="true"></span>
            @endif
            <div class="print-panel__title" data-field="print-title">{{ $panelTitle }}</div>
        </div>

        @if (($panelSizes ?? []) !== [])
            <div class="print-panel__tabs" role="group" aria-label="{{ $panelSizeLabel ?? __('print.panel.size') }}">
                @foreach ($panelSizes as $option)
                    <a href="{{ $option['url'] }}" aria-current="{{ $option['active'] ? 'true' : 'false' }}" data-size-option="{{ $option['label'] }}">{{ $option['label'] }}</a>
                @endforeach
            </div>
        @endif

        <div class="print-panel__stepper" role="group" aria-label="{{ __('print.panel.copies') }}" data-print-copies>
            <button type="button" data-print-less aria-label="−" disabled>−</button>
            <output data-print-count aria-live="polite">1 {{ __('print.panel.copy_unit') }}</output>
            <button type="button" data-print-more aria-label="+">+</button>
        </div>

        @if (($panelSwitch ?? null) !== null)
            <a class="print-panel__outline" href="{{ $panelSwitch['url'] }}" data-field="print-switch">{{ $panelSwitch['label'] }}</a>
        @endif

        <button type="button" class="print-panel__outline" data-print-close>{{ __('print.panel.close') }}</button>
        <button type="button" class="print-panel__primary" data-print-now>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 8V6a2.5 2.5 0 0 1 2.5-2.5h5A2.5 2.5 0 0 1 17 6v2"/><path d="M7 17.5h-.5A3.5 3.5 0 0 1 3 14v-2.5A3.5 3.5 0 0 1 6.5 8h11a3.5 3.5 0 0 1 3.5 3.5V14a3.5 3.5 0 0 1-3.5 3.5H17"/><rect x="7" y="13.5" width="10" height="7.25" rx="2.25"/></svg>
            {{ __('print.panel.print') }}
        </button>
    </div>

    @if ($panelMissing ?? null)
        <p class="print-panel__warning" role="status" data-field="print-missing">{{ $panelMissing }}</p>
    @endif
</div>

<script>
    (function () {
        var selector = @json($panelItem);
        var unit = @json(__('print.panel.copy_unit'));
        var units = @json(__('print.panel.copies_unit'));
        var panel = document.querySelector('[data-print-panel]');

        if (!panel) {
            return;
        }

        // Copies are drawn on the page, after each original, so every printer prints them the same.
        var originals = null;
        var count = 1;
        var less = panel.querySelector('[data-print-less]');
        var more = panel.querySelector('[data-print-more]');
        var shown = panel.querySelector('[data-print-count]');

        function setCopies(next) {
            count = Math.max(1, Math.min(5, next));
            originals = originals || Array.prototype.slice.call(document.querySelectorAll(selector));
            document.querySelectorAll('[data-print-copy]').forEach(function (copy) { copy.remove(); });

            originals.forEach(function (page) {
                var after = page;

                for (var i = 1; i < count; i++) {
                    var copy = page.cloneNode(true);
                    copy.setAttribute('data-print-copy', String(i + 1));
                    after.parentNode.insertBefore(copy, after.nextSibling);
                    after = copy;
                }
            });

            shown.textContent = count + ' ' + (count === 1 ? unit : units);
            less.disabled = count <= 1;
            more.disabled = count >= 5;
        }

        less.addEventListener('click', function () { setCopies(count - 1); });
        more.addEventListener('click', function () { setCopies(count + 1); });
        // Called, not written out: the page prints by itself only once its labels are fitted.
        panel.querySelector('[data-print-now]').addEventListener('click', function () { window.print.call(window); });
        panel.querySelector('[data-print-close]').addEventListener('click', function () { window.close(); });
    })();
</script>
