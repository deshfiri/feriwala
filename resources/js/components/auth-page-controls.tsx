import AppearanceMenu from '@/components/appearance-menu';
import LanguageSwitcher from '@/components/language-switcher';

/**
 * Language and light/dark/system, in the top right corner of every sign-in
 * screen of all three panels: somebody signed out has no settings page to find
 * them on. They are the top bar's own two controls, in the bar's own place, so
 * they look and work the same before and after signing in (2026-12-15). The
 * language in use is named on a phone too, where the bar has no room for it.
 */
export default function AuthPageControls() {
    return (
        <>
            <LanguageSwitcher
                variant="header"
                className="w-auto px-3 [&>span]:inline"
            />
            <AppearanceMenu />
        </>
    );
}
