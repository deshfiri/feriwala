import { router } from '@inertiajs/react';
import { Lock, MoreHorizontal, Pencil, Plus, X } from 'lucide-react';
import {
    createContext,
    useContext,
    useState,
    type FormEvent,
    type ReactNode,
} from 'react';
import DetailList, { DetailItem } from '@/components/detail-list';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import ReasonTextarea from '@/components/forms/reason-textarea';
import Notice from '@/components/notice';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { formatRestrictionEnd } from '@/lib/restrictions';
import type { StatusTone } from '@/lib/status';

export type RestrictionInForce = {
    id: string;
    feature: string;
    label: string;
    sensitive: boolean;
    reason: string;
    starts_at: string;
    ends_at: string | null;
    applied_by: string | null;
    changed_at: string | null;
    changed_by: string | null;
};

export type RestrictionHistoryRow = {
    id: string;
    event: string;
    event_label: string;
    feature: string | null;
    at: string;
    by: string | null;
    reason: string | null;
    ends_before: string | null;
    ends_after: string | null;
    had_end_before: boolean;
};

export type RestrictionPanelData = {
    may_restrict: boolean;
    in_force: RestrictionInForce[];
    offered: Array<{
        value: string;
        label: string;
        description: string;
        sensitive: boolean;
        in_force: boolean;
    }>;
    lengths: Array<{ value: string; label: string }>;
    history: RestrictionHistoryRow[];
};

export type RestrictionUrls = {
    store: string;
    update: (id: string) => string;
    remove: string;
};

type View =
    | { name: 'list' }
    | { name: 'add' }
    | { name: 'edit'; row: RestrictionInForce }
    | { name: 'remove'; ids: string[] };

type Choice = { length: string; ends_at: string };

const DEFAULT_LENGTH = '7_days';

/** The lines that speak of "the account", said of a customer instead. */
const CUSTOMER_WORDING = [
    'restriction.panel.description',
    'restriction.panel.remove_description',
    'restriction.panel.reason_help',
];

const PanelSubject = createContext<'account' | 'customer'>('account');

/** The panel's words, with a customer's own where the account's would be wrong. */
function usePanelTranslation(subject?: 'account' | 'customer') {
    const translation = useTranslation();
    const fromContext = useContext(PanelSubject);
    const who = subject ?? fromContext;
    const t: typeof translation.t = (key, ...rest) =>
        translation.t(
            who === 'customer' && CUSTOMER_WORDING.includes(key)
                ? key.replace('restriction.panel.', 'restriction.customer.')
                : key,
            ...rest,
        );

    return { ...translation, t };
}

/**
 * "Restricted · 2" beside the account's status, for staff (D137). Opens the
 * panel. Never shown when nothing is restricted, and never in place of the
 * account's own status: a suspension still reads first.
 */
export function RestrictedPill({
    count,
    onClick,
}: {
    count: number;
    onClick: () => void;
}) {
    const { t } = useTranslation();

    if (count === 0) {
        return null;
    }

    return (
        <button
            type="button"
            onClick={onClick}
            className="focus-visible:ring-ring/50 rounded-full focus-visible:ring-[3px] focus-visible:outline-none"
            data-test="restricted-pill"
        >
            <StatusPill
                tone="warning"
                icon={Lock}
                label={t('restriction.panel.pill', { count })}
            />
        </button>
    );
}

/**
 * The Restrictions panel on a partner's or a vendor's page (D137): what is in
 * force, with its own end, and every change ever made; and, for staff who may,
 * adding several at once, a new end for one, or removing several. Reasons are
 * staff-only and shown here, never to the account.
 */
export default function RestrictionsPanel({
    open,
    onOpenChange,
    panel,
    canRestrict,
    urls,
    subject = 'account',
    onSaved,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    panel: RestrictionPanelData;
    canRestrict: boolean;
    urls: RestrictionUrls;
    /** A customer's number is restricted, not an account: the words say so. */
    subject?: 'account' | 'customer';
    /** Called once a change is saved, for a screen that fetched the panel itself. */
    onSaved?: () => void;
}) {
    const { t } = usePanelTranslation(subject);
    const [view, setView] = useState<View>({ name: 'list' });
    const [selected, setSelected] = useState<string[]>([]);
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const close = (next: boolean) => {
        if (processing) {
            return;
        }

        onOpenChange(next);

        if (!next) {
            setView({ name: 'list' });
            setSelected([]);
            setErrors({});
        }
    };

    const send = (
        method: 'post' | 'put',
        url: string,
        data: Record<string, unknown>,
    ) => {
        setProcessing(true);
        setErrors({});

        router[method](url, data as never, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setView({ name: 'list' });
                setSelected([]);
                onSaved?.();
            },
            onError: (bag) => setErrors(bag as Record<string, string>),
            onFinish: () => setProcessing(false),
        });
    };

    const titles: Record<View['name'], string> = {
        list: t('restriction.panel.title'),
        add: t('restriction.panel.add_title'),
        edit:
            view.name === 'edit'
                ? t('restriction.panel.edit_title', { feature: view.row.label })
                : '',
        remove:
            view.name === 'remove'
                ? t('restriction.panel.remove_title', {
                      count: view.ids.length,
                  })
                : '',
    };

    return (
        <PanelSubject.Provider value={subject}>
            <Sheet open={open} onOpenChange={close}>
                <SheetContent
                    side="right"
                    data-full-phone=""
                    data-test="restrictions-panel"
                    className="w-full gap-0 sm:max-w-2xl"
                >
                    <SheetHeader className="border-border border-b px-4 py-4 pr-12 sm:px-6">
                        <SheetTitle className="text-lg">
                            {titles[view.name]}
                        </SheetTitle>
                        <SheetDescription>
                            {view.name === 'add'
                                ? t('restriction.panel.add_description')
                                : view.name === 'edit'
                                  ? t('restriction.panel.edit_description')
                                  : view.name === 'remove'
                                    ? t('restriction.panel.remove_description')
                                    : t('restriction.panel.description')}
                        </SheetDescription>
                    </SheetHeader>

                    {view.name === 'list' && (
                        <ListView
                            panel={panel}
                            canRestrict={canRestrict}
                            selected={selected}
                            onSelect={setSelected}
                            onEdit={(row) => setView({ name: 'edit', row })}
                            onRemove={(ids) => setView({ name: 'remove', ids })}
                            onAdd={() => setView({ name: 'add' })}
                            onClose={() => close(false)}
                        />
                    )}

                    {view.name === 'add' && (
                        <AddView
                            panel={panel}
                            errors={errors}
                            processing={processing}
                            onBack={() => setView({ name: 'list' })}
                            onSubmit={(restrictions, reason) =>
                                send('post', urls.store, {
                                    restrictions,
                                    reason,
                                })
                            }
                        />
                    )}

                    {view.name === 'edit' && (
                        <EditView
                            row={view.row}
                            lengths={panel.lengths}
                            errors={errors}
                            processing={processing}
                            onBack={() => setView({ name: 'list' })}
                            onSubmit={(data) =>
                                send('put', urls.update(view.row.id), data)
                            }
                        />
                    )}

                    {view.name === 'remove' && (
                        <RemoveView
                            rows={panel.in_force.filter((row) =>
                                view.ids.includes(row.id),
                            )}
                            errors={errors}
                            processing={processing}
                            onBack={() => setView({ name: 'list' })}
                            onSubmit={(reason) =>
                                send('post', urls.remove, {
                                    restrictions: view.ids,
                                    reason,
                                })
                            }
                        />
                    )}
                </SheetContent>
            </Sheet>
        </PanelSubject.Provider>
    );
}

function Body({ children }: { children: ReactNode }) {
    return (
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 py-5 sm:px-6">
            <div className="space-y-6">{children}</div>
        </div>
    );
}

function Footer({ children }: { children: ReactNode }) {
    return (
        <SheetFooter className="border-border flex-row justify-end gap-2 border-t px-4 py-3 sm:px-6">
            {children}
        </SheetFooter>
    );
}

function SectionTitle({ children }: { children: ReactNode }) {
    return (
        <h3 className="text-foreground mb-3 text-base font-semibold">
            {children}
        </h3>
    );
}

function useWhen() {
    const { t, locale } = usePanelTranslation();

    return {
        at: (instant: string) => formatRestrictionEnd(instant, locale),
        until: (instant: string | null) =>
            instant
                ? t('restriction.panel.until', {
                      date: formatRestrictionEnd(instant, locale),
                  })
                : t('restriction.panel.until_removed'),
    };
}

/** Each kind of change in its own colour, said in words beside it. */
function historyTone(event: string): StatusTone {
    switch (event) {
        case 'restriction.applied':
            return 'warning';
        case 'restriction.removed':
            return 'success';
        case 'restriction.expired':
            return 'neutral';
        default:
            return 'info';
    }
}

/** The end a change set, where it set one. */
function historyEnd(
    entry: RestrictionHistoryRow,
    when: ReturnType<typeof useWhen>,
): string | null {
    return [
        'restriction.applied',
        'restriction.extended',
        'restriction.changed',
    ].includes(entry.event)
        ? when.until(entry.ends_after)
        : null;
}

function ListView({
    panel,
    canRestrict,
    selected,
    onSelect,
    onEdit,
    onRemove,
    onAdd,
    onClose,
}: {
    panel: RestrictionPanelData;
    canRestrict: boolean;
    selected: string[];
    onSelect: (ids: string[]) => void;
    onEdit: (row: RestrictionInForce) => void;
    onRemove: (ids: string[]) => void;
    onAdd: () => void;
    onClose: () => void;
}) {
    const { t } = usePanelTranslation();
    const when = useWhen();
    const canAdd =
        canRestrict &&
        panel.may_restrict &&
        panel.offered.some((feature) => !feature.in_force);

    const toggle = (id: string, on: boolean) =>
        onSelect(on ? [...selected, id] : selected.filter((x) => x !== id));

    return (
        <>
            <Body>
                {canRestrict && !panel.may_restrict && (
                    <Notice tone="neutral" inset>
                        {t('restriction.panel.not_restrictable')}
                    </Notice>
                )}

                <section data-test="restrictions-in-force">
                    <SectionTitle>
                        {t('restriction.panel.in_force')}
                    </SectionTitle>
                    {panel.in_force.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('restriction.panel.none')}
                        </p>
                    ) : (
                        <ul className="divide-border bg-card divide-y rounded-xl border">
                            {panel.in_force.map((row) => (
                                <li
                                    key={row.id}
                                    className="flex items-start gap-3 p-4"
                                    data-test="restriction-row"
                                >
                                    {canRestrict && (
                                        <Checkbox
                                            className="mt-0.5"
                                            checked={selected.includes(row.id)}
                                            onCheckedChange={(on) =>
                                                toggle(row.id, on === true)
                                            }
                                            aria-label={t(
                                                'restriction.panel.select',
                                                { feature: row.label },
                                            )}
                                        />
                                    )}
                                    <div className="min-w-0 flex-1 space-y-1.5 text-sm">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="text-foreground font-medium">
                                                {row.label}
                                            </span>
                                            <StatusPill
                                                tone="warning"
                                                label={when.until(row.ends_at)}
                                            />
                                        </div>
                                        <p className="text-muted-foreground">
                                            {row.reason}
                                        </p>
                                    </div>
                                    {canRestrict && (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-8"
                                                    aria-label={row.label}
                                                >
                                                    <MoreHorizontal className="size-4" />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                <DropdownMenuItem
                                                    onSelect={() => onEdit(row)}
                                                >
                                                    <Pencil className="size-4" />
                                                    {t(
                                                        'restriction.panel.edit',
                                                    )}
                                                </DropdownMenuItem>
                                                <DropdownMenuItem
                                                    variant="destructive"
                                                    onSelect={() =>
                                                        onRemove([row.id])
                                                    }
                                                >
                                                    <X className="size-4" />
                                                    {t(
                                                        'restriction.panel.remove',
                                                    )}
                                                </DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section data-test="restrictions-history">
                    <SectionTitle>
                        {t('restriction.panel.history')}
                    </SectionTitle>
                    {panel.history.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('restriction.panel.no_history')}
                        </p>
                    ) : (
                        <ol className="divide-border bg-card divide-y rounded-xl border">
                            {panel.history.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="space-y-1.5 p-4 text-sm"
                                    data-test="restriction-history-row"
                                >
                                    <div className="flex flex-wrap items-center gap-2">
                                        <StatusPill
                                            tone={historyTone(entry.event)}
                                            label={entry.event_label}
                                        />
                                        {entry.feature && (
                                            <span className="text-foreground font-medium">
                                                {entry.feature}
                                            </span>
                                        )}
                                        <span className="text-muted-foreground ms-auto text-xs tabular-nums">
                                            {when.at(entry.at)}
                                        </span>
                                    </div>
                                    <p className="text-muted-foreground">
                                        {[
                                            entry.by ??
                                                t(
                                                    'restriction.history.by_system',
                                                ),
                                            historyEnd(entry, when),
                                            entry.reason,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </li>
                            ))}
                        </ol>
                    )}
                </section>
            </Body>

            <Footer>
                {selected.length > 0 ? (
                    <Button
                        variant="outline"
                        onClick={() => onRemove(selected)}
                        data-test="restrictions-remove-selected"
                    >
                        <X className="size-4" />
                        {t('restriction.panel.remove_selected', {
                            count: selected.length,
                        })}
                    </Button>
                ) : (
                    <Button variant="outline" onClick={onClose}>
                        {t('restriction.panel.close')}
                    </Button>
                )}
                {canAdd && (
                    <Button onClick={onAdd} data-test="restrictions-add">
                        <Plus className="size-4" />
                        {t('restriction.panel.add')}
                    </Button>
                )}
            </Footer>
        </>
    );
}

function LengthFields({
    lengths,
    value,
    onChange,
    lengthError,
    endError,
}: {
    lengths: RestrictionPanelData['lengths'];
    value: Choice;
    onChange: (value: Choice) => void;
    lengthError?: string;
    endError?: string;
}) {
    const { t } = usePanelTranslation();

    return (
        <div className="grid gap-3 @md:grid-cols-2">
            <FormField
                label={t('restriction.panel.length')}
                error={lengthError}
                required
            >
                {(field) => (
                    <NativeSelect
                        {...field}
                        value={value.length}
                        onChange={(event) =>
                            onChange({ ...value, length: event.target.value })
                        }
                    >
                        {lengths.map((length) => (
                            <option key={length.value} value={length.value}>
                                {length.label}
                            </option>
                        ))}
                    </NativeSelect>
                )}
            </FormField>
            {value.length === 'custom' && (
                <FormField
                    label={t('restriction.panel.ends_at')}
                    error={endError}
                    required
                >
                    {(field) => (
                        <DateField
                            {...field}
                            time
                            end
                            value={value.ends_at}
                            onChange={(ends_at) =>
                                onChange({ ...value, ends_at })
                            }
                        />
                    )}
                </FormField>
            )}
        </div>
    );
}

function AddView({
    panel,
    errors,
    processing,
    onBack,
    onSubmit,
}: {
    panel: RestrictionPanelData;
    errors: Record<string, string>;
    processing: boolean;
    onBack: () => void;
    onSubmit: (
        restrictions: Array<{ feature: string } & Choice>,
        reason: string,
    ) => void;
}) {
    const { t } = usePanelTranslation();
    const [chosen, setChosen] = useState<Record<string, Choice>>({});
    const [reason, setReason] = useState('');
    const features = Object.keys(chosen);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        // In the order they are listed, so a field's error finds its row.
        const ordered = panel.offered
            .filter((feature) => chosen[feature.value])
            .map((feature) => ({
                feature: feature.value,
                ...chosen[feature.value],
            }));

        onSubmit(ordered, reason);
    };

    const indexOf = (feature: string) =>
        panel.offered
            .filter((item) => chosen[item.value])
            .findIndex((item) => item.value === feature);

    return (
        <form
            onSubmit={submit}
            noValidate
            className="flex min-h-0 flex-1 flex-col"
        >
            <Body>
                {errors.restrictions && (
                    <Notice tone="danger" inset>
                        {errors.restrictions}
                    </Notice>
                )}

                <section className="@container">
                    <SectionTitle>{t('restriction.panel.choose')}</SectionTitle>
                    <ul className="divide-border bg-card divide-y rounded-xl border">
                        {panel.offered.map((feature) => {
                            const on = chosen[feature.value] !== undefined;
                            const index = indexOf(feature.value);

                            return (
                                <li
                                    key={feature.value}
                                    className="space-y-3 p-4"
                                    data-test="restriction-option"
                                    data-feature={feature.value}
                                >
                                    <label className="flex items-start gap-3">
                                        <Checkbox
                                            className="mt-0.5"
                                            checked={on}
                                            disabled={feature.in_force}
                                            onCheckedChange={(next) =>
                                                setChosen((current) => {
                                                    const copy = { ...current };

                                                    if (next === true) {
                                                        copy[feature.value] = {
                                                            length: DEFAULT_LENGTH,
                                                            ends_at: '',
                                                        };
                                                    } else {
                                                        delete copy[
                                                            feature.value
                                                        ];
                                                    }

                                                    return copy;
                                                })
                                            }
                                        />
                                        <span className="min-w-0 flex-1 text-sm">
                                            <span className="text-foreground flex flex-wrap items-center gap-2 font-medium">
                                                {feature.label}
                                                {feature.in_force && (
                                                    <StatusPill
                                                        tone="neutral"
                                                        label={t(
                                                            'restriction.panel.already',
                                                        )}
                                                    />
                                                )}
                                                {feature.sensitive &&
                                                    !feature.in_force && (
                                                        <StatusPill
                                                            tone="info"
                                                            icon={Lock}
                                                            label={t(
                                                                'restriction.panel.sensitive',
                                                            )}
                                                        />
                                                    )}
                                            </span>
                                            {/* What it stops, once it is chosen. */}
                                            {on && (
                                                <span className="text-muted-foreground mt-1 block">
                                                    {feature.description}
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                    {on && (
                                        <div className="pl-7">
                                            <LengthFields
                                                lengths={panel.lengths}
                                                value={chosen[feature.value]}
                                                onChange={(value) =>
                                                    setChosen((current) => ({
                                                        ...current,
                                                        [feature.value]: value,
                                                    }))
                                                }
                                                lengthError={
                                                    errors[
                                                        `restrictions.${index}.length`
                                                    ]
                                                }
                                                endError={
                                                    errors[
                                                        `restrictions.${index}.ends_at`
                                                    ]
                                                }
                                            />
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </section>

                <FormField
                    label={t('restriction.panel.reason')}
                    hint={t('restriction.panel.reason_help')}
                    error={errors.reason}
                    required
                >
                    {(field) => (
                        <ReasonTextarea
                            {...field}
                            context="restriction_apply"
                            required
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        />
                    )}
                </FormField>
            </Body>

            <Footer>
                <Button
                    type="button"
                    variant="outline"
                    onClick={onBack}
                    disabled={processing}
                >
                    {t('restriction.panel.cancel')}
                </Button>
                <Button
                    type="submit"
                    disabled={processing || features.length === 0}
                    aria-busy={processing || undefined}
                    data-test="restrictions-apply"
                >
                    {processing && <Spinner />}
                    {features.length > 0
                        ? t('restriction.panel.apply_count', {
                              count: features.length,
                          })
                        : t('restriction.panel.apply')}
                </Button>
            </Footer>
        </form>
    );
}

function EditView({
    row,
    lengths,
    errors,
    processing,
    onBack,
    onSubmit,
}: {
    row: RestrictionInForce;
    lengths: RestrictionPanelData['lengths'];
    errors: Record<string, string>;
    processing: boolean;
    onBack: () => void;
    onSubmit: (data: Choice & { reason: string }) => void;
}) {
    const { t } = usePanelTranslation();
    const when = useWhen();
    const [choice, setChoice] = useState<Choice>({
        length: DEFAULT_LENGTH,
        ends_at: '',
    });
    const [reason, setReason] = useState('');

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                onSubmit({ ...choice, reason });
            }}
            noValidate
            className="flex min-h-0 flex-1 flex-col"
        >
            <Body>
                <DetailList className="bg-card rounded-xl border p-4">
                    <DetailItem label={t('restriction.panel.started')}>
                        {when.at(row.starts_at)}
                    </DetailItem>
                    <DetailItem label={t('restriction.panel.ends_now')}>
                        {row.ends_at
                            ? when.at(row.ends_at)
                            : t('restriction.panel.until_removed')}
                    </DetailItem>
                    {row.applied_by && (
                        <DetailItem label={t('restriction.panel.applied_by')}>
                            {row.applied_by}
                        </DetailItem>
                    )}
                    <DetailItem label={t('restriction.panel.reason')}>
                        {row.reason}
                    </DetailItem>
                </DetailList>
                <section className="@container">
                    <LengthFields
                        lengths={lengths}
                        value={choice}
                        onChange={setChoice}
                        lengthError={errors.length}
                        endError={errors.ends_at}
                    />
                </section>
                <FormField
                    label={t('restriction.panel.change_reason')}
                    hint={t('restriction.panel.reason_help')}
                    error={errors.reason}
                    required
                >
                    {(field) => (
                        <ReasonTextarea
                            {...field}
                            context="restriction_change"
                            required
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        />
                    )}
                </FormField>
            </Body>
            <Footer>
                <Button
                    type="button"
                    variant="outline"
                    onClick={onBack}
                    disabled={processing}
                >
                    {t('restriction.panel.cancel')}
                </Button>
                <Button
                    type="submit"
                    disabled={processing}
                    aria-busy={processing || undefined}
                    data-test="restriction-save"
                >
                    {processing && <Spinner />}
                    {t('restriction.panel.save')}
                </Button>
            </Footer>
        </form>
    );
}

function RemoveView({
    rows,
    errors,
    processing,
    onBack,
    onSubmit,
}: {
    rows: RestrictionInForce[];
    errors: Record<string, string>;
    processing: boolean;
    onBack: () => void;
    onSubmit: (reason: string) => void;
}) {
    const { t } = usePanelTranslation();
    const [reason, setReason] = useState('');

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                onSubmit(reason);
            }}
            noValidate
            className="flex min-h-0 flex-1 flex-col"
        >
            <Body>
                {errors.restrictions && (
                    <Notice tone="danger" inset>
                        {errors.restrictions}
                    </Notice>
                )}
                <ul className="divide-border bg-card divide-y rounded-xl border text-sm">
                    {rows.map((row) => (
                        <li
                            key={row.id}
                            className="text-foreground p-3 font-medium"
                        >
                            {row.label}
                        </li>
                    ))}
                </ul>
                <FormField
                    label={t('restriction.panel.remove_reason')}
                    hint={t('restriction.panel.reason_help')}
                    error={errors.reason}
                    required
                >
                    {(field) => (
                        <ReasonTextarea
                            {...field}
                            context="restriction_change"
                            required
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        />
                    )}
                </FormField>
            </Body>
            <Footer>
                <Button
                    type="button"
                    variant="outline"
                    onClick={onBack}
                    disabled={processing}
                >
                    {t('restriction.panel.cancel')}
                </Button>
                <Button
                    type="submit"
                    variant="destructive"
                    disabled={processing}
                    aria-busy={processing || undefined}
                    data-test="restrictions-remove"
                >
                    {processing && <Spinner />}
                    {t('restriction.panel.remove_confirm')}
                </Button>
            </Footer>
        </form>
    );
}
