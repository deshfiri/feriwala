{{--
    A page whose scripts did not all arrive -- a weak connection, mostly -- is a
    white screen, or with server rendering one that looks right and does nothing.
    Nothing written in React can say so, as React is what is missing. So this
    asks for the page once more by itself, and if that does not help either says
    what is wrong, with a button to try again (2026-12-17).

    Only Banij's own files count. Cloudflare adds a script of its own to every
    live page, which ad blockers and some networks refuse; that one failing is
    nothing to Banij, and asking again for it never ended (2026-12-18).

    Once Banij is running it says `data-ready` on <html> (page-loads.ts) and looks
    after every later page itself.
--}}
<script>
    (function() {
        const words = @js(['title' => __('errors.kinds.network.title'), 'reason' => __('errors.kinds.network.reason'), 'retry' => __('errors.actions.retry')]);
        const missing = /dynamically imported module|importing a module script failed|unable to preload css/i;
        const ours = @js(asset('build').'/');
        const root = document.documentElement;
        const tried = 'page-asked-for-again';
        let told = false;

        const tell = () => {
            const box = document.createElement('div');
            const title = document.createElement('strong');
            const reason = document.createElement('p');
            const button = document.createElement('button');

            box.id = 'page-not-loaded';
            box.setAttribute('role', 'alert');
            box.style.cssText = 'position:fixed;inset:auto 1rem max(1rem,env(safe-area-inset-bottom));z-index:2147483647;max-width:26rem;margin:0 auto;padding:1.25rem;border:1px solid var(--border,#d6d3d1);border-radius:.75rem;background:var(--card,#fff);color:var(--card-foreground,#1c1917);box-shadow:0 10px 30px rgb(0 0 0/.2);font:400 .9375rem/1.5 system-ui,-apple-system,"Segoe UI",Roboto,"Li Ador Noirrit",sans-serif;text-align:left';
            title.textContent = words.title;
            reason.textContent = words.reason;
            reason.style.cssText = 'margin:.25rem 0 1rem';
            button.textContent = words.retry;
            button.type = 'button';
            button.style.cssText = 'min-height:2.75rem;padding:0 1.25rem;border:0;border-radius:.5rem;background:var(--primary,#1c1917);color:var(--primary-foreground,#fff);font:inherit;font-weight:600;cursor:pointer';
            button.onclick = () => location.reload();
            box.append(title, reason, button);
            document.body.append(box);
        };

        const failed = () => {
            if (told || 'ready' in root.dataset) {
                return;
            }

            told = true;

            try {
                // Without a connection the browser would put its own page here.
                if (navigator.onLine && sessionStorage.getItem(tried) !== location.href) {
                    sessionStorage.setItem(tried, location.href);
                    // This page runs on until the next one is there, and must
                    // not forget that it was asked for (page-loads.ts).
                    root.dataset.askedAgain = '';
                    location.reload();

                    return;
                }
            } catch {
                // No storage to remember it in: it would ask for ever.
            }

            document.body ? tell() : addEventListener('DOMContentLoaded', tell);
        };

        addEventListener('error', (event) => {
            if (event.target instanceof HTMLScriptElement && event.target.src.startsWith(ours)) {
                failed();
            }
        }, true);
        addEventListener('unhandledrejection', (event) => {
            if (missing.test(String(event.reason && event.reason.message))) {
                failed();
            }
        });
    })();
</script>
