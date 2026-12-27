import { LoaderCircle } from 'lucide-react';
import { Toaster as Sonner, type ToasterProps } from 'sonner';
import { noticeParts, noticeTones, type NoticeTone } from '@/components/notice';
import { useAppearance } from '@/hooks/use-appearance';
import { useFlashToast } from '@/hooks/use-flash-toast';
import { cn } from '@/lib/utils';

/** The notice's tile with its tone's icon, exactly as a notice draws it. */
function Tile({ tone, spin = false }: { tone: NoticeTone; spin?: boolean }) {
    const Icon = spin ? LoaderCircle : noticeTones[tone].icon;

    return (
        <span className={cn(noticeParts.tile, noticeTones[tone].tile)}>
            <Icon className={cn(noticeParts.icon, spin && 'animate-spin')} />
        </span>
    );
}

/**
 * Pop-up messages, drawn as the very same box as a notice on the page: the
 * card, its tone's colour, the tile and its icon, and the type all come from
 * the notice, so the two can never drift apart. Done is green, gone wrong is
 * red, take care is amber, and everything else takes the Banij orange.
 */
function Toaster({ ...props }: ToasterProps) {
    const { appearance } = useAppearance();

    useFlashToast();

    return (
        <Sonner
            theme={appearance}
            className="toaster group"
            position="bottom-right"
            // Clear of a phone's bottom bar.
            mobileOffset={{
                bottom: 'calc(var(--phone-bar, 0px) + var(--safe-bottom) + 1rem)',
            }}
            icons={{
                success: <Tile tone="success" />,
                error: <Tile tone="danger" />,
                warning: <Tile tone="warning" />,
                info: <Tile tone="info" />,
                loading: <Tile tone="info" spin />,
            }}
            toastOptions={{
                unstyled: true,
                classNames: {
                    toast: cn(
                        noticeParts.box,
                        'w-(--width) shadow-lg shadow-black/10',
                    ),
                    icon: 'shrink-0',
                    content: noticeParts.text,
                    title: noticeParts.title,
                    description: cn(noticeParts.body, 'mt-0.5'),
                    success: noticeTones.success.floating,
                    error: noticeTones.danger.floating,
                    warning: noticeTones.warning.floating,
                    info: noticeTones.info.floating,
                    loading: noticeTones.info.floating,
                    default: noticeTones.info.floating,
                },
            }}
            {...props}
        />
    );
}

export { Toaster };
