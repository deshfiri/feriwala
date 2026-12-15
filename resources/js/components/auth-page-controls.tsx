import AppearanceToggleTab from '@/components/appearance-tabs';
import LanguageSwitcher from '@/components/language-switcher';

/**
 * Language and light/dark/system, on every sign-in screen of all three panels:
 * somebody signed out has no settings page to find them on.
 *
 * From `md` they sit in the top corner over a centred form. On a phone they
 * are the first row of the page instead, so a tall form on a short screen can
 * never run up under them, and the appearance choices are icons, their names
 * kept for screen readers.
 */
export default function AuthPageControls() {
    return (
        <div className="flex w-full items-center justify-end gap-2 md:absolute md:end-4 md:top-4 md:w-auto">
            <LanguageSwitcher />
            <AppearanceToggleTab iconOnly className="sm:hidden" />
            <AppearanceToggleTab className="hidden sm:inline-flex" />
        </div>
    );
}
