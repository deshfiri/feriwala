{{--
    The footer line: who issued the document, and that it needs no signature.
    On the PDF the right-hand side is left empty for BillingPdf to draw
    "Generated … · Page x of y" once the pages are counted; on the print page
    it says when the document was generated.

    @var array<string, mixed> $document
    @var bool $numbered  whether BillingPdf draws the right-hand side
--}}
@php($issuer = $document['issuer'])
<table>
    <tr>
        <td style="width: 66%;">
            @if ($issuer['trading_as'])
                <strong>{{ __('package.document.brand_of', ['brand' => $issuer['trading_as'], 'company' => $issuer['legal_name']]) }}</strong>
            @else
                <strong>{{ $issuer['legal_name'] }}</strong>
            @endif
            &nbsp;·&nbsp; {{ __('package.document.computer_generated') }}
        </td>
        <td class="right" style="width: 34%;">
            @if ($numbered)
                &nbsp;
            @else
                {{ __('package.document.generated_at', ['at' => $document['generated_at']]) }}
            @endif
        </td>
    </tr>
</table>
