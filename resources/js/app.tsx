import { createInertiaApp, http, router } from '@inertiajs/react';
import { ConfirmProvider } from '@/components/confirm/confirm-provider';
import ErrorDialogHost from '@/components/errors/error-dialog-host';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';
import SupplierAuthLayout from '@/layouts/supplier-auth-layout';
import SupplierLayout from '@/layouts/supplier-layout';
import { compressFormData } from '@/lib/image-compression';
import { syncDocumentLocale } from '@/lib/sync-document-locale';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

router.on('success', (event) => syncDocumentLocale(event.detail.page.props));

// Every photo any form uploads goes up under 2 MB (D66): one place, so no
// upload screen, today's or a future one, has to remember to do it.
http.onRequest(async (config) =>
    config.data instanceof FormData
        ? { ...config, data: await compressFormData(config.data) }
        : config,
);

/**
 * Screens that draw their own full-screen, two-panel shell. Every other page
 * under `auth/` and `supplier/auth/` still gets its shared auth layout — they
 * had all lost it, which left register, password reset, email verification and
 * the two-factor challenge rendering with no frame, title or logo at all.
 */
const fullScreenPages = new Set(['welcome']);

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case fullScreenPages.has(name):
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            // The Supplier account domain (D25) has its own shells, visibly
            // separate from the Client/Partner ERP.
            case name.startsWith('supplier/auth/'):
                return SupplierAuthLayout;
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
                    {app}
                    <Toaster />
                    {/* Every failed request, explained in one pop-up. */}
                    <ErrorDialogHost />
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
