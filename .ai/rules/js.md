---
paths:
    - 'resources/js/**'
---

# Js

## Escape a literal hyphen in an HTML pattern attribute's character class

`pattern="^[a-z0-9-]+$"` (and even `^[-a-z0-9]+$`) throws "Uncaught SyntaxError: Invalid regular expression" in current Chrome, which compiles the `pattern` attribute under Unicode Sets (`v`) mode. The uncaught exception can abort in-flight form handling, not just skip validation. Either escape it (`pattern="^[a-z0-9\\-]+$"` — note the double backslash needed in a JS string so a literal `\-` reaches the DOM) or, simpler, drop the client-side `pattern` entirely and rely on server validation + `InputError` for anything already enforced by a FormRequest rule (`regex:/^[a-z0-9-]+$/`). Found in `section-dialog.tsx`'s section-key field (Stage 7).

## Pass explicit paths to vp check --fix

`npx vp check --fix <path> [<path>...]` works and only touches the files you name. Use it instead of a bare `npx vp check --fix`, which reformats the whole repo including `.md` files you did not touch and leaves unrelated churn in `git status`.

Bare `npx vp check` (no `--fix`) is still the right way to see whether anything is wrong.

## Start-up code also runs on the page server, where there is no window

The live site draws every page on the server first, from the same `app.tsx`. Whatever runs at the top of that file, or of anything it imports, runs there too: check `typeof window === 'undefined'` before using `window`, `document` or `localStorage` (see `startWarmingNextPages`). One `window.addEventListener` without it kept the live page server from starting from 2026-12-26 on. No page failed, they were only drawn by the browser alone, so nobody noticed. `npm run check:ssr` starts the page server once and names the line.
