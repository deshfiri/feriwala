import AppearanceMenu from '@/components/appearance-menu';
import LanguageSwitcher from '@/components/language-switcher';

/**
 * Language and light/dark/system, on every sign-in screen of all three panels:
 * somebody signed out has no settings page to find them on. They are the top
 * bar's own two controls, so they look and work the same before and after
 * signing in (2026-12-15).
 *
 * From `md` they sit in the top corner over a centred form. On a phone they
 * are the first row of the page instead, so a tall form on a short screen can
 * never run up under them.
 */
export default function AuthPageControls() {
    return (
        <div className="-me-2 flex w-full items-center justify-end gap-1 md:absolute md:end-5 md:top-4 md:me-0 md:w-auto">
            <LanguageSwitcher variant="header" />
            <AppearanceMenu />
        </div>
    );
}
