import { router } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import { ChevronDown, CircleDot, Flag, UserRound } from '@/components/icons';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { bulk } from '@/routes/admin/support';
import type { SupportOption } from '@/types/support';

/** One request carries at most this many tickets (the server's own limit). */
export const TICKET_BULK_LIMIT = 100;

type Change =
    | { action: 'status'; status: string; resolution_summary?: string }
    | { action: 'assign'; assigned_to: string }
    | { action: 'priority'; priority: string };

/**
 * What can be done to the selected tickets at once: move them to a status,
 * give them to an agent (or to nobody), or set their priority.
 *
 * Each ticket is changed on the server exactly as on its own page, and the page
 * is told in one notification how many changed and which did not, and why.
 * Resolving asks for the resolution once for them all, as one ticket does;
 * closing asks first, as closing one does.
 */
export default function TicketBulkActions({
    ids,
    statuses,
    agents,
    priorities,
    onDone,
}: {
    ids: string[];
    statuses: SupportOption[];
    agents: SupportOption[];
    priorities: SupportOption[];
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [processing, setProcessing] = useState(false);
    const [resolving, setResolving] = useState(false);
    const [summary, setSummary] = useState('');
    const [error, setError] = useState<string | null>(null);

    const send = (change: Change) => {
        setProcessing(true);
        router.post(
            bulk().url,
            { tickets: ids, ...change },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setResolving(false);
                    setSummary('');
                    onDone();
                },
                onError: (errors) =>
                    setError(
                        errors.resolution_summary ??
                            errors.tickets ??
                            Object.values(errors)[0] ??
                            null,
                    ),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const chooseStatus = async (status: string) => {
        setError(null);

        if (status === 'resolved') {
            setResolving(true);

            return;
        }

        if (
            status === 'closed' &&
            !(await confirm({
                title: t('support.bulk.close_title'),
                description: t('support.bulk.close_body'),
                confirmLabel: t('support.bulk.close'),
            }))
        ) {
            return;
        }

        send({ action: 'status', status });
    };

    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-test="ticket-bulk-actions"
        >
            <BulkMenu
                icon={<CircleDot aria-hidden="true" />}
                label={t('support.bulk.status_label')}
                options={statuses}
                disabled={processing}
                onChoose={chooseStatus}
            />
            <BulkMenu
                icon={<UserRound aria-hidden="true" />}
                label={t('support.bulk.assign_label')}
                options={[
                    ...agents,
                    { value: 'none', label: t('support.bulk.unassign') },
                ]}
                disabled={processing}
                onChoose={(agent) =>
                    send({ action: 'assign', assigned_to: agent })
                }
            />
            <BulkMenu
                icon={<Flag aria-hidden="true" />}
                label={t('support.bulk.priority_label')}
                options={priorities}
                disabled={processing}
                onChoose={(priority) => send({ action: 'priority', priority })}
            />
            {processing && !resolving && <Spinner />}
            {!resolving && error && <InputError message={error} />}

            <Dialog
                open={resolving}
                onOpenChange={(open) =>
                    !open && !processing && setResolving(false)
                }
            >
                <DialogContent
                    className="sm:max-w-md"
                    data-test="ticket-bulk-resolve"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('support.bulk.resolve_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('support.bulk.resolve_help')}
                        </DialogDescription>
                    </DialogHeader>
                    <Textarea
                        name="resolution_summary"
                        aria-label={t('support.bulk.resolve_title')}
                        value={summary}
                        onChange={(event) => setSummary(event.target.value)}
                        rows={4}
                        maxLength={5000}
                        placeholder={t('placeholder.resolution')}
                    />
                    <InputError message={error ?? undefined} />
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={() => setResolving(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <Button
                            type="button"
                            disabled={processing || summary.trim() === ''}
                            onClick={() =>
                                send({
                                    action: 'status',
                                    status: 'resolved',
                                    resolution_summary: summary,
                                })
                            }
                        >
                            {processing && <Spinner />}
                            {t('support.bulk.resolve')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

function BulkMenu({
    icon,
    label,
    options,
    disabled,
    onChoose,
}: {
    icon: ReactNode;
    label: string;
    options: SupportOption[];
    disabled: boolean;
    onChoose: (value: string) => void;
}) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline" size="sm" disabled={disabled}>
                    {icon}
                    {label}
                    <ChevronDown aria-hidden="true" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="end"
                className="max-h-80 overflow-y-auto"
            >
                {options.map((option) => (
                    <DropdownMenuItem
                        key={option.value}
                        onSelect={() => onChoose(option.value)}
                    >
                        {option.label}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
