import type { Auth } from '@/types/auth';
import type { AccountContext } from '@/types/account';
import type { Branding } from '@/types/branding';
import type { HeaderNotification } from '@/types/notification';
import type { OnboardingOutline } from '@/types/onboarding';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            /** The logo and browser icon every layout and the document head use. */
            branding: Branding;
            auth: Auth;
            sidebarOpen: boolean;
            /** The panel is a suspended or closed partner's or vendor's: its menu is headed by Account status (D147, D148). */
            panelRestriction?: 'suspended' | 'closed' | null;
            /**
             * The stepper and the next thing to do, on each page of setting
             * up an account; null elsewhere and once the account is active.
             */
            onboarding?: OnboardingOutline | null;
            /**
             * The one business account this person works in, or null for
             * platform staff who have none. Never a list: there is nothing to
             * switch between (D1).
             */
            account: AccountContext | null;
            /**
             * The abilities the navigation gates on — not the whole permission
             * set. Hiding a link is a convenience; the route's policy refuses.
             */
            permissions: Record<string, boolean>;
            /** False where staff switched customer history off for Partners (D47). */
            customerHistory: boolean;
            /**
             * The most recent notifications for the header bell, capped
             * server-side. Empty for a guest, and never invented (D20).
             */
            notifications: HeaderNotification[];
            /**
             * Counted server-side rather than derived from the capped list —
             * someone with twelve unread should not be told they have ten.
             */
            unreadNotificationCount: number;
            /**
             * This person's private WebSocket channel, or null for a guest.
             * Named by public id; the server only authorises its own owner.
             */
            realtimeChannel: string | null;
            [key: string]: unknown;
        };
    }
}
