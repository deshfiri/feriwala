@php
    /*
     * Under maintenance, drawn as Banij's error page is (owner, 2026-12-22): on
     * the page itself, with no logo and no box. In place of the error's number,
     * two gears turning and a bar moving under them, so it reads at a glance
     * that Banij is being updated; still for those who ask for less motion.
     * The message in English and Bangla.
     *
     * Always light, whatever theme the visitor chose: nothing of the app is
     * running to read it from. It needs nothing that may be down and loads
     * nothing: no scripts, no images, and errors/partials/frame falls back to
     * the default colours and the next font in the list when the build, the
     * database or a font file is not there.
     */
    $brand = 'Banij';
    $gear = '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>';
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
        .page {
            display: flex;
            flex-direction: column;
            align-items: center;
            width: 100%;
            max-width: 28rem;
            padding-bottom: 4rem;
            text-align: center;
        }

        /* Two gears turning against each other: work in progress. */
        .gears {
            position: relative;
            width: 6.5rem;
            height: 4.75rem;
            margin-bottom: 1.25rem;
            color: var(--brand);
        }

        .gears svg {
            position: absolute;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.75;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .gear-large {
            top: 0;
            left: 0;
            width: 4rem;
            height: 4rem;
        }

        .gear-small {
            right: 0;
            bottom: 0;
            width: 2.75rem;
            height: 2.75rem;
            opacity: 0.7;
        }

        h1 {
            font-size: 1.25rem;
            line-height: 1.3;
        }

        .lead {
            margin: 0.5rem 0 0;
            max-width: 24rem;
            text-wrap: pretty;
        }

        /* A bar that keeps moving: the update is under way. */
        .progress {
            width: 100%;
            max-width: 15rem;
            margin-top: 1.5rem;
        }

        .track {
            position: relative;
            height: 0.375rem;
            overflow: hidden;
            border-radius: 9999px;
            background: var(--muted);
        }

        .track::before {
            content: '';
            position: absolute;
            inset: 0 auto 0 0;
            width: 40%;
            border-radius: inherit;
            background: var(--brand);
        }

        .progress p {
            margin: 0.5rem 0 0;
            color: var(--muted-foreground);
            font-size: 0.8125rem;
            font-weight: 500;
        }

        .bn {
            margin-top: 1.75rem;
        }

        .bn h2 {
            margin: 0;
            font-size: 1.0625rem;
            font-weight: 600;
        }

        .bn p {
            margin: 0.375rem auto 0;
            max-width: 24rem;
            text-wrap: pretty;
        }

        @media (prefers-reduced-motion: no-preference) {
            .gear-large {
                animation: turn 6s linear infinite;
            }

            .gear-small {
                animation: turn 4s linear infinite reverse;
            }

            .track::before {
                animation: slide 1.6s ease-in-out infinite;
            }

            @keyframes turn {
                to {
                    transform: rotate(360deg);
                }
            }

            @keyframes slide {
                0% {
                    transform: translateX(-100%);
                }

                100% {
                    transform: translateX(250%);
                }
            }
        }
    </style>
</head>

<body>
    <main class="page" aria-labelledby="maintenance-title">
        <div class="gears" aria-hidden="true">
            <svg class="gear-large" viewBox="0 0 24 24">{!! $gear !!}</svg>
            <svg class="gear-small" viewBox="0 0 24 24">{!! $gear !!}</svg>
        </div>

        <h1 id="maintenance-title">We'll be right back</h1>
        <p class="lead muted">{{ $brand }} is being updated. Your data is safe, and everything will be back shortly.</p>

        <div class="progress" role="status">
            <div class="track" aria-hidden="true"></div>
            <p>Updating · <span lang="bn">আপডেট হচ্ছে</span></p>
        </div>

        <div class="bn" lang="bn">
            <h2>আমরা শিগগিরই ফিরে আসছি</h2>
            <p class="muted">{{ $brand }} আপডেট করা হচ্ছে। আপনার তথ্য নিরাপদ, কিছুক্ষণের মধ্যেই সব আবার চালু হবে।</p>
        </div>
    </main>
</body>

</html>
