{{--
    The invoice's and receipt's own styles, shared by the PDF (billing.document)
    and the print page (billing.print), so the two always look alike. Tables
    only: the PDF engine has no flexbox or grid.

    @var array<string, mixed> $document  App\Domain\Billing\Documents\BillingDocument
--}}
@php
    $accent = $document['issuer']['accent'];

    // Washes of the accent: the lines' heading, and the totals box.
    [$r, $g, $b] = sscanf($accent, '#%02x%02x%02x') ?: [202, 99, 48];
    $mix = fn (float $white) => sprintf('#%02x%02x%02x', (int) round($r + (255 - $r) * $white), (int) round($g + (255 - $g) * $white), (int) round($b + (255 - $b) * $white));
    $tint = $mix(0.92);
    $edge = $mix(0.72);

    $tones = [
        'paid' => ['#15803d', '#dcfce7'],
        'due' => ['#b45309', '#fef3c7'],
        'refunded' => ['#475569', '#e2e8f0'],
        'test' => ['#b91c1c', '#fee2e2'],
    ];
    [$toneText, $toneBg] = $tones[$document['status']['tone']] ?? $tones['paid'];
@endphp
        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: 'Poppins', 'DejaVu Sans', sans-serif;
            font-size: 7.5pt;
            line-height: 1.1;
            color: #1f2937;
        }

        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; padding: 0; }

        .muted { color: #6b7280; }
        .right { text-align: right; }
        .medium { font-family: 'Poppins Medium', 'Poppins', sans-serif; }
        .mono { font-family: 'Poppins Medium', 'Poppins', sans-serif; font-weight: normal; letter-spacing: 0.2px; }
        .label {
            font-family: 'Poppins Medium', 'Poppins', sans-serif;
            font-size: 5.5pt;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .key {
            font-size: 5.5pt;
            letter-spacing: 0.6px;
            text-transform: uppercase;
            color: #6b7280;
        }

        /* Head */
        .logo { height: 22px; max-width: 120px; margin-bottom: 3px; }
        .issuer-name { font-size: 8.5pt; font-weight: bold; color: #111827; }
        .issuer-line { font-size: 6.5pt; color: #4b5563; }
        .doc-title {
            font-family: 'Poppins Medium', 'Poppins', sans-serif;
            font-size: 14pt;
            letter-spacing: 1.2px;
            line-height: 1;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .doc-number { margin-top: 2px; font-size: 7.5pt; color: #111827; }
        .status {
            display: inline-block;
            margin-top: 3px;
            padding: 1px 7px;
            border-radius: 7px;
            font-size: 5.5pt;
            font-weight: bold;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            color: {{ $toneText }};
            background: {{ $toneBg }};
        }

        /* Key facts */
        .meta {
            margin-top: 8px;
            padding: 4px 9px;
            border: 1px solid #e5e7eb;
            border-radius: 5px;
            background: #f9fafb;
        }
        .meta td { width: 25%; padding-right: 8px; }
        .meta .value { font-size: 7.5pt; font-weight: bold; color: #111827; }
        .meta .value.mono { font-weight: normal; }

        /* Parties */
        .parties { margin-top: 8px; }
        .party-name { margin-top: 1px; font-size: 8pt; font-weight: bold; color: #111827; }
        .party-line { font-size: 7pt; color: #4b5563; }
        .details { border-left: 1px solid #e5e7eb; padding-left: 12px; }
        .details td { padding: 0; font-size: 7pt; }
        .details td.k { width: 36%; color: #6b7280; }
        .details td.v { color: #111827; }

        /* Lines */
        .lines { margin-top: 8px; }
        .lines th {
            background: {{ $tint }};
            border-bottom: 1px solid {{ $edge }};
            padding: 3px 6px;
            text-align: left;
            font-family: 'Poppins Medium', 'Poppins', sans-serif;
            font-size: 5.5pt;
            font-weight: normal;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .lines th.right { text-align: right; }
        .lines td { padding: 1.5px 6px; border-bottom: 1px solid #f1f3f5; font-size: 7pt; }
        .lines td.n { width: 22px; color: #9ca3af; }
        .lines td.amount { width: 110px; text-align: right; }
        .lines thead { display: table-header-group; }
        .lines tr { page-break-inside: avoid; }
        .deduction { color: #15803d; }

        /* Words and totals */
        .summary { margin-top: 6px; page-break-inside: avoid; }
        .words { padding-right: 18px; }
        .words .text { margin-top: 1px; color: #111827; }
        .totals {
            border: 1px solid {{ $edge }};
            border-radius: 5px;
            background: {{ $tint }};
            padding: 3px 9px;
        }
        .totals td { padding: 0.5px 0; font-size: 7pt; }
        .totals tr.grand td { padding: 2px 0; vertical-align: middle; border-top: 1px solid {{ $edge }}; }
        .totals tr.grand.first td { border-top: 0; padding-top: 0; }
        .totals tr.grand td.k { font-size: 7.5pt; font-weight: bold; color: #111827; }
        .totals tr.grand td.v { font-size: 10pt; font-weight: bold; color: #111827; }
        .totals .code { font-size: 6pt; font-weight: normal; color: #6b7280; }
        .totals tr.after td { color: #4b5563; }
        .totals tr.after.first td { padding-top: 2px; border-top: 1px solid {{ $edge }}; }

        /* Smaller tables: tax, refunds */
        .section { margin-top: 6px; page-break-inside: avoid; }
        .small { margin-top: 2px; }
        .small td, .small th { padding: 1.5px 6px; border-bottom: 1px solid #f1f3f5; font-size: 6.5pt; }
        .small th { text-align: left; font-weight: normal; color: #6b7280; font-size: 5.5pt; letter-spacing: 0.6px; text-transform: uppercase; }
        .small th.right { text-align: right; }

        .note {
            margin-top: 4px;
            padding: 2px 8px;
            border-left: 2px solid {{ $accent }};
            background: #f9fafb;
            color: #374151;
            font-size: 6.5pt;
            page-break-inside: avoid;
        }

        .thanks { margin-top: 6px; font-size: 7pt; color: #4b5563; }

        .watermark {
            text-align: center;
            font-size: 58pt;
            font-weight: bold;
            letter-spacing: 6px;
            color: #fbe3e3;
            transform: rotate(-30deg);
        }

        /* The footer: who issued it, and that no signature is needed. */
        .footer {
            padding-top: 3px;
            border-top: 1px solid #e5e7eb;
            font-size: 5.5pt;
            color: #6b7280;
        }
        .footer strong { color: #374151; font-weight: bold; }
