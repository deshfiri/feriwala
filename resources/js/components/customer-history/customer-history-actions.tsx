import { useId, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import Textarea from '@/components/forms/textarea';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { CustomerHistory } from './types';

type Decision = 'hold' | 'release' | 'reject';

/**
 * What can be done about the customer and the order. Each is offered only with
 * an address to send it to, which the server leaves out where it would refuse.
 */
export default function CustomerHistoryActions({
    history,
    act,
    extra,
}: {
    history: CustomerHistory;
    /** Sends it; answers what to show when it was refused. */
    act: (url: string, body: Record<string, string>) => Promise<string | null>;
    /** Another button for the same row, such as Restrictions. */
    extra?: ReactNode;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const noteId = useId();
    const [deciding, setDeciding] = useState<Decision | null>(null);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const { urls, list } = history;

    const run = async (url: string, body: Record<string, string>) => {
        setBusy(true);
        setError(null);

        const refused = await act(url, body);

        setBusy(false);
        setError(refused);

        return refused === null;
    };

    const setList = async (
        effect: 'block' | 'allow' | 'none',
        kind: 'mobile' | 'ip' | 'device',
        label: string,
    ) => {
        if (!urls.list) {
            return;
        }

        if (
            effect === 'block' &&
            !(await confirm({
                description:
                    kind === 'mobile'
                        ? t('fraud.history.block_confirm')
                        : undefined,
                confirmLabel: label,
            }))
        ) {
            return;
        }

        await run(urls.list, { effect, kind });
    };

    const decide = async (event: FormEvent) => {
        event.preventDefault();

        const url = deciding && urls[deciding];

        if (url && (await run(url, { note: note.trim() }))) {
            setDeciding(null);
            setNote('');
        }
    };

    const listButton = (
        effect: 'block' | 'allow' | 'none',
        label: string,
        kind: 'mobile' | 'ip' | 'device' = 'mobile',
    ) => (
        <Button
            key={`${kind}-${effect}`}
            type="button"
            size="sm"
            variant="outline"
            disabled={busy}
            onClick={() => void setList(effect, kind, label)}
            data-test={`list-${kind}-${effect}`}
        >
            {label}
        </Button>
    );

    const decisionButton = (decision: Decision) =>
        urls[decision] && (
            <Button
                key={decision}
                type="button"
                size="sm"
                variant={decision === 'release' ? 'default' : 'outline'}
                disabled={busy}
                onClick={() => {
                    setError(null);
                    setDeciding(decision);
                }}
                data-test={`decide-${decision}`}
            >
                {t(`fraud.history.${decision}`)}
            </Button>
        );

    const any = urls.list || urls.hold || urls.release || urls.reject || extra;

    if (!any) {
        return null;
    }

    if (deciding && urls[deciding]) {
        return (
            <form onSubmit={decide} className="space-y-2">
                <Label htmlFor={noteId}>
                    {t(
                        deciding === 'release'
                            ? 'fraud.history.note'
                            : 'fraud.history.note_required',
                    )}
                </Label>
                <Textarea
                    id={noteId}
                    rows={2}
                    maxLength={500}
                    required={deciding !== 'release'}
                    value={note}
                    onChange={(event) => setNote(event.target.value)}
                    autoFocus
                    placeholder={t(
                        deciding === 'release'
                            ? 'placeholder.note'
                            : 'reasons.write',
                    )}
                />
                {error && (
                    <p role="alert" className="text-danger text-sm">
                        {error}
                    </p>
                )}
                <div className="flex gap-2">
                    <Button type="submit" size="sm" disabled={busy}>
                        {busy && <Spinner />}
                        {t(`fraud.history.${deciding}`)}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        onClick={() => setDeciding(null)}
                    >
                        {t('common.actions.back')}
                    </Button>
                </div>
            </form>
        );
    }

    return (
        <div className="space-y-2">
            {error && (
                <p role="alert" className="text-danger text-sm">
                    {error}
                </p>
            )}
            {/*
                On a phone the buttons fill their rows: two to a row when
                their words fit, one when they do not, never a ragged pile.
            */}
            <div className="flex flex-wrap gap-2 max-sm:*:grow max-sm:*:basis-[calc(50%-0.25rem)]">
                {(['release', 'reject', 'hold'] as const).map(decisionButton)}
                {extra}
                {urls.list && (
                    <>
                        {history.customer.has_number &&
                            (list.state === 'block'
                                ? listButton('none', t('fraud.history.unblock'))
                                : listButton(
                                      'block',
                                      t('fraud.history.block'),
                                  ))}
                        {history.customer.has_number &&
                            (list.state === 'allow'
                                ? listButton('none', t('fraud.history.untrust'))
                                : listButton(
                                      'allow',
                                      t('fraud.history.trust'),
                                  ))}
                        {history.origin?.ip &&
                            listButton(
                                'block',
                                t('fraud.history.block_ip'),
                                'ip',
                            )}
                        {history.origin?.device &&
                            listButton(
                                'block',
                                t('fraud.history.block_device'),
                                'device',
                            )}
                    </>
                )}
            </div>
        </div>
    );
}
