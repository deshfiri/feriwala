import { router } from '@inertiajs/react';
import { Component, type ErrorInfo, type ReactNode } from 'react';
import { RotateCw } from '@/components/icons';
import { isStaleCode, reloadOnce } from '@/lib/reload-once';

/** Outside the app's own pages, so its words cannot depend on them. */
const WORDS = {
    en: {
        title: 'Something went wrong',
        description: 'This page could not be shown. Load it again to carry on.',
        reload: 'Reload',
    },
    bn: {
        title: 'কিছু একটা ভুল হয়েছে',
        description: 'পেজটি দেখানো যায়নি। চালিয়ে যেতে আবার লোড করুন।',
        reload: 'আবার লোড করুন',
    },
};

/**
 * A page that fails while it is drawn never leaves a white screen (Project
 * Owner, 2026-12-26): a page whose code is from a replaced build is loaded
 * again by itself, and anything else shows a way to reload. The next page
 * opened starts afresh.
 */
export default class PageErrorBoundary extends Component<
    { children: ReactNode },
    { failed: boolean }
> {
    state = { failed: false };

    private stopListening?: () => void;

    static getDerivedStateFromError(): { failed: boolean } {
        return { failed: true };
    }

    componentDidMount(): void {
        this.stopListening = router.on('navigate', () => {
            if (this.state.failed) {
                this.setState({ failed: false });
            }
        });
    }

    componentWillUnmount(): void {
        this.stopListening?.();
    }

    componentDidCatch(error: Error, info: ErrorInfo): void {
        if (isStaleCode(error)) {
            reloadOnce();

            return;
        }

        console.error(error, info.componentStack);
    }

    render(): ReactNode {
        if (!this.state.failed) {
            return this.props.children;
        }

        const words =
            typeof document !== 'undefined' &&
            document.documentElement.lang.startsWith('bn')
                ? WORDS.bn
                : WORDS.en;

        return (
            <div
                role="alert"
                className="bg-background text-foreground flex min-h-svh flex-col items-center justify-center gap-3 p-6 text-center"
                data-test="page-error"
            >
                <h1 className="text-lg font-semibold">{words.title}</h1>
                <p className="text-muted-foreground max-w-sm text-sm">
                    {words.description}
                </p>
                <button
                    type="button"
                    onClick={() => window.location.reload()}
                    className="bg-primary text-primary-foreground hover:bg-primary/90 inline-flex h-9 items-center gap-2 rounded-md px-4 text-sm font-medium"
                >
                    <RotateCw className="size-4" aria-hidden="true" />
                    {words.reload}
                </button>
            </div>
        );
    }
}
