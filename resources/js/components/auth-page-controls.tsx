import AppearanceMenu from '@/components/appearance-menu';
import LanguageSwitcher from '@/components/language-switcher';

/**
 * Language and light/dark/system, at the foot of every sign-in screen of all
 * three panels, centred under the form: somebody signed out has no settings
 * page to find them on. They are the top bar's own two controls, so they look
 * and work the same before and after signing in (2026-12-15).
 */
export default function AuthPageControls() {
    return (
        <div className="flex items-center justify-center gap-1 border-t pt-6">
            <LanguageSwitcher variant="header" />
            <AppearanceMenu />
        </div>
    );
}
