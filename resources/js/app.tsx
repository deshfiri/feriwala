import {
    getInitialPageFromDOM,
    HttpCancelledError,
    type Page,
} from '@inertiajs/core';
import { createInertiaApp, http, router } from '@inertiajs/react';
import ConfirmIdentityHost from '@/components/confirm/confirm-identity-host';
import { ConfirmProvider } from '@/components/confirm/confirm-provider';
import ErrorDialogHost from '@/components/errors/error-dialog-host';
import PageErrorBoundary from '@/components/errors/page-error-boundary';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import { repeatErrorToasts } from '@/hooks/use-error-toast';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';
import SupplierLayout from '@/layouts/supplier-layout';
import { authHeading } from '@/lib/auth-heading';
import type { AuthPageProps } from '@/lib/auth-heading';
import { startBackNavigation } from '@/lib/back-navigation';
import { startConfirmingInPlace } from '@/lib/confirm-in-place';
import {
    forgetSentFiles,
    sendFilesStraight,
    stopIfLeft,
} from '@/lib/direct-upload';
import { compressFormData } from '@/lib/image-compression';
import { keepLinesOfResponse, withLinesOf } from '@/lib/interface-lines';
import { keepPageFonts } from '@/lib/page-fonts';
import { setPageServerClock } from '@/lib/page-server-clock';
import { startReloadingOnMissingCode } from '@/lib/reload-once';
import '@/lib/skeleton/shipped';
import { syncDocumentLocale } from '@/lib/sync-document-locale';
import { startWarmingNextPages } from '@/lib/warm-next-page';
import { edit as security } from '@/routes/security';
import { edit as supplierSecurity } from '@/routes/supplier/security';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Before anything is drawn: the times on a page are Bangladesh's.
setPageServerClock();

router.on('success', (event) => syncDocumentLocale(event.detail.page.props));

// The lines of the interface stay in one place, not in every page's props.
http.onResponse(keepLinesOfResponse);

const firstPage = getInitialPageFromDOM<Page>('app');

// A page loaded afresh brings the address of its lines, already on their way
// (LinesOutsidePage.php); it comes alive once they are here. On the server
// there is no such page, and nothing to wait for.
const firstPageWithLines = firstPage ? await withLinesOf(firstPage) : undefined;

// Every refused form, even when it is refused in the same words as before.
router.on('error', (event) => repeatErrorToasts(event.detail.errors));

// Asked for a password or passkey, a person's page is kept while they answer,
// and what they were doing carries on by itself (D91).
// Before anything else that listens for Back.
startConfirmingInPlace([security.url(), supplierSecurity.url()]);

// Back, the browser's or a screen's own, returns to a list as it was left.
startBackNavigation();

// The next page's code comes with its data, and a touch on a link starts both.
startWarmingNextPages();

// A page whose code is gone since the last deploy is loaded again, once.
startReloadingOnMissingCode();

// The fonts come after a first page, and with every page from then on (D142).
void keepPageFonts();

// A form was taken, so the files it sent to R2 are finished with; or R2 no
// longer had one of them, so the next try sends them again.
router.on('success', () => forgetSentFiles());
router.on('error', (event) => {
    if ('uploads' in event.detail.errors) {
        forgetSentFiles();
    }
});

// Every photo any form uploads goes up under 2 MB (D66), and every file straight
// to Cloudflare R2 (D73): one place, so no upload screen, today's or a future
// one, has to remember to do it.
http.onRequest(async (config) => {
    if (!(config.data instanceof FormData)) {
        return config;
    }

    try {
        const form = await sendFilesStraight(
            await compressFormData(config.data),
            { url: config.url, method: config.method },
            {
                onProgress: (loaded, total) =>
                    config.onUploadProgress?.({
                        loaded,
                        total,
                        progress: loaded / total,
                        percentage: Math.round((loaded / total) * 100),
                    }),
                signal: config.signal,
                reuse: true,
            },
        );

        stopIfLeft(config.signal);

        return { ...config, data: form };
    } catch (failure) {
        // Leaving the page while files are on their way is no fault: the form
        // is not sent, and nothing is said over the page they went to.
        throw config.signal?.aborted ? new HttpCancelledError() : failure;
    }
});

/**
 * Screens that draw their own full-screen, two-panel shell. Every other page
 * under `auth/`, the vendor's sign-in screens among them, still gets the shared
 * auth layout — they had all lost it, which left register, password reset,
 * email verification and the two-factor challenge rendering with no frame,
 * title or logo at all.
 */
const fullScreenPages = new Set(['welcome']);

void createInertiaApp({
    page: firstPageWithLines,
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name, page) => {
        switch (true) {
            case fullScreenPages.has(name):
                return null;
            case name.startsWith('auth/'):
                return [
                    AuthLayout,
                    authHeading(name, page.props as AuthPageProps),
                ];
            case name.startsWith('supplier/'):
                return SupplierLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {/* The one "Are you sure?" dialog every dangerous action asks through. */}
                <ConfirmProvider>
                    {/* A page that fails is never a white screen. */}
                    <PageErrorBoundary>{app}</PageErrorBoundary>
                    {/* A notification can be closed while a window is open under
                        it: the window turns clicks off for the rest of the page,
                        and would take this one as a click beside itself. */}
                    <div
                        className="pointer-events-auto"
                        onPointerDown={(event) => event.stopPropagation()}
                    >
                        <Toaster />
                    </div>
                    {/* Every failed request, explained in one pop-up. */}
                    <ErrorDialogHost />
                    {/* The confirmation page, over whatever page asked for it. */}
                    <ConfirmIdentityHost />
                </ConfirmProvider>
            </TooltipProvider>
        );
    },
    progress: {
        // The brand token, so the bar re-themes with the page instead of
        // carrying a grey that belongs to neither mode.
        color: 'var(--brand)',
    },
});

// This will set light / dark mode on load...
initializeTheme();
