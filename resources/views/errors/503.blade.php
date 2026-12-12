@php
    /*
     * Under maintenance: a small card in the middle of a plain white page, a
     * large maintenance mark, and the message in English and Bangla.
     *
     * Always light, whatever theme the visitor chose: nothing of the app is
     * running to read it from. It needs nothing that may be down: the logo is
     * inlined, and errors/partials/frame falls back to the default colours and
     * the next font in the list when the build, the database or a font file is
     * not there.
     */
    $logoFile = resource_path('images/brand/banij-logo.png');
    $logo = is_readable($logoFile) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile)) : null;
    $brand = 'Banij';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    {{-- Checks again on its own, so nobody has to remember to come back. --}}
    <meta http-equiv="refresh" content="60">
    <title>{{ $brand }} | Under maintenance</title>

    @include('errors.partials.frame', ['standalone' => true])

    <style>
        .card {
            max-width: 26rem;
            text-align: center;
        }

        .card-body {
            padding: 2rem 1.75rem 1.75rem;
        }

        .mark {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
            width: 5rem;
            height: 5rem;
            margin: 0 auto 1.25rem;
            border-radius: 9999px;
            background: var(--brand-subtle);
            color: var(--brand);
        }

        .mark svg {
            width: 2.75rem;
            height: 2.75rem;
        }

        .lead {
            margin: 0.5rem 0 0;
        }

        .bn {
            margin-top: 1.25rem;
            padding-top: 1.25rem;
            border-top: 1px solid var(--border);
        }

        .bn h2 {
            margin: 0;
            font-size: 1rem;
            font-weight: 600;
        }

        .bn p {
            margin: 0.375rem 0 0;
        }

        .status {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            margin-top: 1.5rem;
            color: var(--muted-foreground);
            font-size: 0.75rem;
        }

        .status::before {
            content: '';
            width: 0.5rem;
            height: 0.5rem;
            border-radius: 9999px;
            background: var(--brand);
        }

        /* A soft ring around the mark, for the pulse below. */
        .mark::after {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: 9999px;
            border: 2px solid var(--brand);
            opacity: 0;
        }

        @media (prefers-reduced-motion: no-preference) {
            .status::before {
                animation: pulse 1.6s ease-in-out infinite;
            }

            /* The spanner turning as if it were tightening a bolt, and a ring breathing out. */
            .mark svg {
                transform-origin: 70% 30%;
                animation: tighten 2.4s ease-in-out infinite;
            }

            .mark::after {
                animation: ring 2.4s ease-out infinite;
            }

            @keyframes tighten {
                0%, 100% {
                    transform: rotate(0deg);
                }
                20% {
                    transform: rotate(-24deg);
                }
                40% {
                    transform: rotate(8deg);
                }
                55% {
                    transform: rotate(-12deg);
                }
                70% {
                    transform: rotate(0deg);
                }
            }

            @keyframes ring {
                0% {
                    transform: scale(1);
                    opacity: 0.45;
                }
                100% {
                    transform: scale(1.45);
                    opacity: 0;
                }
            }

            @keyframes pulse {
                50% {
                    opacity: 0.3;
                }
            }
        }
    </style>
</head>

<body>
    @if ($logo)
        <img class="logo" src="{{ $logo }}" alt="{{ $brand }}" width="92" height="32">
    @else
        <p class="logo-text">{{ $brand }}</p>
    @endif

    <main class="card" aria-labelledby="maintenance-title">
        <div class="card-body">
            <div class="mark" aria-hidden="true">
                {{-- A spanner over a gear: work in progress. --}}
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z" />
                </svg>
            </div>

            <h1 id="maintenance-title">We'll be right back</h1>
            <p class="lead muted">{{ $brand }} is under scheduled maintenance. Your data is safe, and everything will be back shortly.</p>

            <div class="bn" lang="bn">
                <h2>আমরা শিগগিরই ফিরে আসছি</h2>
                <p class="muted">{{ $brand }}-এ নির্ধারিত রক্ষণাবেক্ষণের কাজ চলছে। আপনার তথ্য নিরাপদ, কিছুক্ষণের মধ্যেই সব আবার চালু হবে।</p>
            </div>

            <p class="status">Refreshing automatically · <span lang="bn">নিজে থেকেই রিফ্রেশ হচ্ছে</span></p>
        </div>
    </main>

    <p class="footnote">© {{ date('Y') }} {{ $brand }}</p>
</body>

</html>
