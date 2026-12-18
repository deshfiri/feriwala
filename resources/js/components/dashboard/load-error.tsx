import { router } from '@inertiajs/react';
import { RotateCw } from 'lucide-react';
import { useState } from 'react';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';

/**
 * A part of the page that could not be worked out, with the way to ask for it
 * again: only that part, as the rest is there already.
 */
export default function LoadError({ only }: { only: string[] }) {
    const { t } = useTranslation();
    const [trying, setTrying] = useState(false);

    return (
        <Notice
            tone="danger"
            action={
                <Button
                    size="sm"
                    variant="outline"
                    disabled={trying}
                    onClick={() =>
                        router.reload({
                            only,
                            onStart: () => setTrying(true),
                            onFinish: () => setTrying(false),
                        })
                    }
                >
                    <RotateCw aria-hidden="true" />
                    {t('dashboard.kit.retry')}
                </Button>
            }
        >
            {t('dashboard.kit.error')}
        </Notice>
    );
}
