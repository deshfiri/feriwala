import {
    BookUser,
    Car,
    Check,
    ChevronDown,
    Eye,
    FileText,
    IdCard,
    Lock,
    RefreshCw,
    Trash2,
    Upload,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import DocumentViewer from '@/components/kyc/document-viewer';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { KycBatchGroup, KycBatchOption, KycBatchSlot } from '@/types';
import {
    formatSize,
    useEvidenceRequest,
    type KycBatchEndpoints,
} from './use-evidence-request';

/**
 * One verification group as the applicant fills it in (D30), drawn by its rule:
 *
 * - **any one** — a single dropdown ("Select identification document"), and only
 *   the chosen option's evidence slots under it. Nothing else is shown to upload
 *   until something is chosen, and the options not chosen never count as missing.
 * - **at least N** — a checkbox for each option; only the ticked ones show their
 *   slots.
 * - **all required** — every option, with its slots.
 *
 * Whether a group is satisfied, and what each option holds, comes from the
 * server; this only draws it and sends what the applicant does.
 */
export default function GroupCard({
    group,
    endpoints,
    editable,
    position,
    open = true,
    onToggle,
}: {
    group: KycBatchGroup;
    endpoints: KycBatchEndpoints;
    editable: boolean;
    /** Its number in the batch, shown until the group is done. */
    position?: number;
    /** Folded or not: the page opens one group at a time. */
    open?: boolean;
    onToggle?: () => void;
}) {
    const { t } = useTranslation();
    const bodyId = useId();
    const chosen = group.options.filter((option) =>
        group.selected.includes(option.key),
    );
    const done = group.status === 'complete';

    return (
        <section
            id={`kyc-group-${group.key}`}
            className={cn(
                'bg-card scroll-mt-[calc(var(--header-height)+1rem)] rounded-xl border shadow-sm transition-colors',
                done && 'border-success/40',
            )}
            data-test="kyc-group"
        >
            {/* The whole row folds the group; the heading's button is what a
                keyboard or screen reader uses. On a phone the pills take a
                line of their own under the title, so the title keeps the
                width; the chevron stays at the end of the first line. From
                `sm`, all on one row. */}
            <div
                onClick={onToggle}
                className="hover:bg-accent/40 flex cursor-pointer items-start gap-3 rounded-xl p-4 transition-colors max-sm:flex-wrap max-sm:gap-y-2 sm:p-5"
            >
                <span
                    aria-hidden="true"
                    className={cn(
                        'mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold',
                        done
                            ? 'bg-success-subtle text-success'
                            : group.status === 'in_progress'
                              ? 'bg-info-subtle text-info'
                              : 'bg-muted text-muted-foreground',
                    )}
                >
                    {done ? <Check className="size-4" /> : (position ?? '•')}
                </span>
                <div className="min-w-0 flex-1 space-y-1">
                    <h2 className="text-base leading-6 font-semibold tracking-tight">
                        <button
                            type="button"
                            aria-expanded={open}
                            aria-controls={bodyId}
                            onClick={(event) => {
                                event.stopPropagation();
                                onToggle?.();
                            }}
                            className="focus-visible:ring-ring rounded text-left focus-visible:ring-2 focus-visible:outline-none"
                        >
                            {group.name}
                        </button>
                    </h2>
                    {group.description && (
                        <p className="text-muted-foreground text-sm">
                            {group.description}
                        </p>
                    )}
                </div>
                <div className="flex shrink-0 items-center gap-1.5 max-sm:contents">
                    <div className="flex flex-wrap items-center justify-end gap-1.5 max-sm:order-last max-sm:basis-full max-sm:justify-start max-sm:pl-10">
                        {/* Nearly everything is required: only the exception is said. */}
                        {!group.required && (
                            <StatusPill
                                tone="neutral"
                                label={t('kyc.batch_form.optional')}
                            />
                        )}
                        <StatusPill
                            tone={
                                done
                                    ? 'success'
                                    : group.status === 'in_progress'
                                      ? 'info'
                                      : 'neutral'
                            }
                            label={t(`kyc.batch_form.status_${group.status}`)}
                        />
                    </div>
                    <ChevronDown
                        aria-hidden="true"
                        className={cn(
                            'text-muted-foreground ml-1 size-5 shrink-0 transition-transform duration-200 max-sm:mt-0.5',
                            open && 'rotate-180',
                        )}
                    />
                </div>
            </div>

            {open && (
                <div id={bodyId} className="space-y-4 border-t p-4 sm:p-5">
                    {group.rule === 'any' && (
                        <ChooseOne
                            group={group}
                            current={chosen[0] ?? null}
                            endpoints={endpoints}
                            editable={editable}
                        />
                    )}

                    {group.rule === 'min' && (
                        <ChooseSome
                            group={group}
                            chosen={chosen}
                            endpoints={endpoints}
                            editable={editable}
                        />
                    )}

                    {group.rule === 'all' &&
                        group.options.length === 1 && (
                            // One required option: nothing to choose, so its files are
                            // simply there under the group.
                            <OptionPanel
                                option={group.options[0]}
                                endpoints={endpoints}
                                editable={editable}
                                bare
                            />
                        )}

                    {group.rule === 'all' && group.options.length !== 1 && (
                        <>
                            <GroupProgress group={group} />
                            <div className="space-y-4">
                                {group.options.map((option) => (
                                    <OptionPanel
                                        key={option.key}
                                        option={option}
                                        endpoints={endpoints}
                                        editable={editable}
                                        // Said where it differs from its group: an optional group's options all are.
                                        optional={
                                            group.required && !option.required
                                        }
                                    />
                                ))}
                            </div>
                        </>
                    )}
                </div>
            )}
        </section>
    );
}

/** The progress of an "all required" or "at least N" group, as a bar and words. */
function GroupProgress({ group }: { group: KycBatchGroup }) {
    const { t } = useTranslation();

    // An optional group owes nothing: a full bar reading "0 of 0" would mislead.
    if (group.needed === 0) {
        return (
            <p className="text-muted-foreground text-sm">
                {t('kyc.batch_form.optional_group')}
            </p>
        );
    }

    const percent =
        group.needed === 0
            ? 100
            : Math.round((group.done / group.needed) * 100);

    const words =
        group.rule === 'min'
            ? t('kyc.batch_form.options_complete', {
                  done: group.done,
                  needed: group.needed,
              })
            : t('kyc.batch_form.progress', {
                  done: group.done,
                  total: group.needed,
              });

    return (
        <div className="space-y-1.5">
            <p className="text-sm font-medium">
                {group.rule === 'min'
                    ? t('kyc.batch_form.min_instruction', {
                          count: group.needed,
                          total: group.offered,
                      })
                    : group.options.some((option) => !option.required)
                      ? t('kyc.batch_form.all_required_some')
                      : t('kyc.batch_form.all_required')}
            </p>
            <div className="flex items-center gap-3">
                <div
                    className="bg-muted h-1.5 flex-1 overflow-hidden rounded-full"
                    role="progressbar"
                    aria-valuenow={percent}
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-label={`${group.name}: ${words}`}
                >
                    <div
                        className="bg-brand h-full transition-[width] duration-200"
                        style={{ width: `${percent}%` }}
                    />
                </div>
                <span
                    className="text-muted-foreground text-xs whitespace-nowrap tabular-nums"
                    aria-live="polite"
                >
                    {words}
                </span>
            </div>
        </div>
    );
}

/**
 * "Any one": a dropdown, then only the chosen option.
 *
 * Switching away from an option the applicant has already put files into asks
 * first, because the server then discards those drafts. It never discards
 * anything that has been sent or accepted — the dropdown is switched off for an
 * option in that state — and says why.
 */
function ChooseOne({
    group,
    current,
    endpoints,
    editable,
}: {
    group: KycBatchGroup;
    current: KycBatchOption | null;
    endpoints: KycBatchEndpoints;
    editable: boolean;
}) {
    const { t } = useTranslation();
    const id = useId();
    const request = useEvidenceRequest();
    const [pending, setPending] = useState<KycBatchOption | null>(null);

    const choose = (option: KycBatchOption) =>
        request.send(endpoints.choose, {
            group: group.key,
            requirement: option.key,
        });

    const onChange = (key: string) => {
        const next = group.options.find((option) => option.key === key);

        if (!next || next.key === current?.key) {
            return;
        }

        // Files already in the option being left would be thrown away: ask.
        if (current?.has_draft) {
            setPending(next);

            return;
        }

        choose(next);
    };

    const locked = current?.locked === true;

    return (
        <div className="space-y-4">
            <fieldset className="space-y-2" data-test="kyc-choose-one">
                <legend className="mb-2 text-sm font-medium">
                    {group.selector_label ?? t('kyc.batch_form.select_one')}
                </legend>
                <OptionTabs
                    label={
                        group.selector_label ?? t('kyc.batch_form.select_one')
                    }
                >
                    {group.options.map((option) => (
                        <OptionTile
                            key={option.key}
                            option={option}
                            kind="radio"
                            name={id}
                            checked={current?.key === option.key}
                            disabled={!editable || request.busy || locked}
                            onPick={() => onChange(option.key)}
                        />
                    ))}
                </OptionTabs>

                {locked && editable && (
                    <p className="text-muted-foreground flex items-center gap-1.5 text-xs">
                        <Lock className="size-3.5" aria-hidden="true" />
                        {t('kyc.batch_form.locked_option')}
                    </p>
                )}
                {request.error && (
                    <p role="alert" className="text-danger text-xs font-medium">
                        {request.error}
                    </p>
                )}
            </fieldset>

            <p
                className="text-muted-foreground text-sm tabular-nums"
                aria-live="polite"
            >
                {group.satisfied
                    ? t('kyc.batch_form.group_complete', { group: group.name })
                    : current === null
                      ? t('kyc.batch_form.no_selection')
                      : t('kyc.batch_form.option_progress', {
                            option: current.name,
                            provided: current.provided,
                            total: current.total,
                        })}
            </p>

            {current === null ? (
                <p className="text-muted-foreground text-xs">
                    {t('kyc.batch_form.any_one_instruction')}
                </p>
            ) : (
                // The dropdown above already names it: no second heading.
                <OptionPanel
                    option={current}
                    endpoints={endpoints}
                    editable={editable}
                    bare
                />
            )}

            <Dialog
                open={pending !== null}
                onOpenChange={(open) => !open && setPending(null)}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('kyc.batch_form.change_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('kyc.batch_form.change_body', {
                                option: current?.name ?? '',
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setPending(null)}
                        >
                            {t('kyc.batch_form.change_keep', {
                                option: current?.name ?? '',
                            })}
                        </Button>
                        <Button
                            type="button"
                            onClick={() => {
                                if (pending) {
                                    choose(pending);
                                }

                                setPending(null);
                            }}
                        >
                            {t('kyc.batch_form.change_confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

/**
 * "At least N": tick the options you will provide; only ticked ones show their
 * slots. Un-ticking an option holding files asks first, as switching does.
 */
function ChooseSome({
    group,
    chosen,
    endpoints,
    editable,
}: {
    group: KycBatchGroup;
    chosen: KycBatchOption[];
    endpoints: KycBatchEndpoints;
    editable: boolean;
}) {
    const { t } = useTranslation();
    const request = useEvidenceRequest();
    const [pending, setPending] = useState<KycBatchOption | null>(null);

    const toggle = (option: KycBatchOption, on: boolean) => {
        if (on) {
            request.send(endpoints.choose, {
                group: group.key,
                requirement: option.key,
            });

            return;
        }

        if (option.has_draft) {
            setPending(option);

            return;
        }

        request.send(endpoints.deselect, {
            group: group.key,
            requirement: option.key,
        });
    };

    return (
        <div className="space-y-4">
            <GroupProgress group={group} />

            <fieldset className="space-y-2">
                <legend className="mb-2 text-sm font-medium">
                    {group.selector_label ?? t('kyc.batch_form.select_some')}
                </legend>
                <OptionPills
                    label={
                        group.selector_label ?? t('kyc.batch_form.select_some')
                    }
                >
                    {group.options.map((option) => (
                        <OptionTile
                            key={option.key}
                            option={option}
                            kind="checkbox"
                            checked={group.selected.includes(option.key)}
                            disabled={
                                !editable || request.busy || option.locked
                            }
                            onPick={(on) => toggle(option, on)}
                        />
                    ))}
                </OptionPills>
                {request.error && (
                    <p role="alert" className="text-danger text-xs font-medium">
                        {request.error}
                    </p>
                )}
            </fieldset>

            {chosen.map((option) => (
                <OptionPanel
                    key={option.key}
                    option={option}
                    endpoints={endpoints}
                    editable={editable}
                />
            ))}

            <Dialog
                open={pending !== null}
                onOpenChange={(open) => !open && setPending(null)}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('kyc.batch_form.change_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('kyc.batch_form.change_body', {
                                option: pending?.name ?? '',
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setPending(null)}
                        >
                            {t('kyc.batch_form.change_keep', {
                                option: pending?.name ?? '',
                            })}
                        </Button>
                        <Button
                            type="button"
                            onClick={() => {
                                if (pending) {
                                    request.send(endpoints.deselect, {
                                        group: group.key,
                                        requirement: pending.key,
                                    });
                                }

                                setPending(null);
                            }}
                        >
                            {t('kyc.batch_form.change_confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

/** One option: its name, how far through it the applicant is, and its slots. */

/**
 * The document for an "any one" group, chosen as tabs, as Banij's lists
 * switch what they show (Project Owner, 2026-12-17, after cards and a
 * segmented control): the chosen document's upload fields are its tab's
 * content, right under the row. Radios underneath, so the keyboard and a
 * screen reader treat it as the choice it is. On a phone the row keeps one
 * line, without pictures, and scrolls sideways if a language needs more room.
 */
function OptionTabs({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className="flex snap-x gap-1 overflow-x-auto border-b max-lg:scrollbar-none"
            data-test="kyc-choices"
        >
            {children}
        </div>
    );
}

/** "At least N": options that each switch on and off, as pills. */
function OptionPills({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div
            role="group"
            aria-label={label}
            className="flex flex-wrap gap-2"
            data-test="kyc-choices"
        >
            {children}
        </div>
    );
}

/** A picture for a kind of document, read from its key or name. */
function optionIcon(option: KycBatchOption): LucideIcon {
    const words = `${option.key} ${option.name}`.toLowerCase();

    if (words.includes('passport')) {
        return BookUser;
    }

    if (words.includes('driving') || words.includes('licence_driv')) {
        return Car;
    }

    if (
        words.includes('national') ||
        words.includes('nid') ||
        words.includes('identity')
    ) {
        return IdCard;
    }

    return FileText;
}

/**
 * One choice in a group: a tab for "any one", a pill for "at least N". The
 * real input is inside, so the keyboard and a screen reader work as with any
 * form.
 */
function OptionTile({
    option,
    kind,
    name,
    checked,
    disabled,
    onPick,
}: {
    option: KycBatchOption;
    kind: 'radio' | 'checkbox';
    name?: string;
    checked: boolean;
    disabled: boolean;
    onPick: (on: boolean) => void;
}) {
    const { t } = useTranslation();
    const Icon = optionIcon(option);
    const tab = kind === 'radio';

    return (
        <label
            className={cn(
                'has-[:focus-visible]:ring-ring flex shrink-0 cursor-pointer items-center gap-2 text-sm whitespace-nowrap transition-colors focus-visible:outline-none has-[:focus-visible]:ring-2',
                tab
                    ? [
                          '-mb-px snap-start rounded-t-md border-b-2 px-3 py-2 max-sm:px-2.5 max-sm:text-[13px]',
                          checked
                              ? 'border-primary text-foreground font-medium'
                              : 'text-muted-foreground hover:text-foreground border-transparent',
                      ]
                    : [
                          'rounded-full border px-3 py-1.5',
                          checked
                              ? 'border-brand bg-brand text-brand-foreground font-medium'
                              : 'bg-background hover:bg-accent text-foreground',
                      ],
                disabled && 'cursor-not-allowed opacity-60',
            )}
            data-test={`kyc-option-${option.key}`}
        >
            <input
                type={kind}
                name={name}
                value={option.key}
                checked={checked}
                disabled={disabled}
                onChange={(event) => onPick(event.target.checked)}
                className="sr-only"
            />
            {tab ? (
                <Icon
                    aria-hidden="true"
                    className={cn(
                        'size-4 shrink-0 max-sm:hidden',
                        checked && 'text-brand',
                    )}
                />
            ) : (
                checked && (
                    <Check aria-hidden="true" className="size-3.5 shrink-0" />
                )
            )}
            {option.name}
            {option.locked && (
                <Lock
                    className="size-3 shrink-0 opacity-70"
                    aria-label={t('kyc.batch_form.locked_option')}
                />
            )}
        </label>
    );
}

function OptionPanel({
    option,
    endpoints,
    editable,
    bare = false,
    showCount = true,
    optional = false,
}: {
    option: KycBatchOption;
    endpoints: KycBatchEndpoints;
    editable: boolean;
    /** No frame, name or count: the group's own heading already says it. */
    bare?: boolean;
    /** Off where the line above already says how far through it is. */
    showCount?: boolean;
    /** Not owed in an "every option" group: said beside its name. */
    optional?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <div
            className={bare ? '' : 'border-t pt-4 first:border-t-0 first:pt-0'}
        >
            {!bare && (
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <h3 className="text-sm font-semibold">{option.name}</h3>
                        {optional && (
                            <StatusPill
                                tone="neutral"
                                label={t('kyc.batch_form.optional')}
                            />
                        )}
                    </div>
                    {showCount && (
                        <StatusPill
                            tone={option.complete ? 'success' : 'neutral'}
                            label={
                                option.complete
                                    ? t('kyc.batch_form.complete')
                                    : t('kyc.batch_form.items', {
                                          provided: option.provided,
                                          total: option.total,
                                      })
                            }
                        />
                    )}
                </div>
            )}

            {option.instructions && (
                <p className="text-muted-foreground mb-3 text-xs">
                    {option.instructions}
                </p>
            )}

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                {option.slots.map((slot) => (
                    <div
                        key={slot.key}
                        className={cn(
                            // A file sits beside its pair (front and back). A file
                            // with no pair — the only one, or the odd one out — and
                            // a typed value or a tick take the whole row.
                            fullWidth(option.slots, slot) && 'sm:col-span-2',
                        )}
                    >
                        <SlotField
                            requirement={option.key}
                            slot={slot}
                            endpoints={endpoints}
                            editable={editable}
                        />
                    </div>
                ))}
            </div>
        </div>
    );
}

const FILE_EVIDENCE = ['file', 'image', 'pdf'];

/** Whether a slot takes the whole row rather than half of it. */
function fullWidth(slots: KycBatchSlot[], slot: KycBatchSlot): boolean {
    if (!FILE_EVIDENCE.includes(slot.evidence)) {
        return true;
    }

    const files = slots.filter((one) => FILE_EVIDENCE.includes(one.evidence));

    return files.length % 2 === 1 && files[files.length - 1] === slot;
}

function SlotField({
    requirement,
    slot,
    endpoints,
    editable,
}: {
    requirement: string;
    slot: KycBatchSlot;
    endpoints: KycBatchEndpoints;
    editable: boolean;
}) {
    const { t } = useTranslation();
    const request = useEvidenceRequest();
    const input = useRef<HTMLInputElement>(null);
    const [value, setValue] = useState('');
    // A picture of what was just chosen, held in this browser only: shown at once,
    // without asking the server for the file back.
    const [localPreview, setLocalPreview] = useState<string | null>(null);
    const [showStored, setShowStored] = useState(false);
    const [viewing, setViewing] = useState(false);
    const [dragging, setDragging] = useState(false);
    const current = slot.current;
    const accepted = current?.verdict === 'accepted';
    const rejected = current?.verdict === 'rejected';
    const locked = !editable || accepted;
    const id = `slot-${requirement}-${slot.key}`;

    useEffect(
        () => () => {
            if (localPreview) {
                URL.revokeObjectURL(localPreview);
            }
        },
        [localPreview],
    );

    // The file is gone (removed, replaced by the server's copy): drop the picture.
    useEffect(() => {
        if (current === null) {
            setLocalPreview(null);
            setShowStored(false);
        }
    }, [current]);

    const upload = (file: File | null) => {
        if (!file) {
            return;
        }

        setLocalPreview(
            file.type.startsWith('image/') ? URL.createObjectURL(file) : null,
        );
        setShowStored(false);
        request.send(
            endpoints.file,
            { requirement, slot: slot.key, file },
            true,
        );
    };

    const clear = () => {
        setLocalPreview(null);
        setShowStored(false);
        request.send(endpoints.remove, { requirement, slot: slot.key });
    };

    const storedUrl =
        current?.document && endpoints.preview
            ? endpoints.preview(current.document)
            : null;
    const thumbnail = localPreview ?? (showStored ? storedUrl : null);

    return (
        <div className="min-w-0 space-y-2">
            <div className="flex flex-wrap items-center gap-2">
                <label htmlFor={id} className="text-sm font-medium">
                    {slot.label}
                </label>
                {/* Nearly every item is required: only the exception is said. */}
                {!slot.required && (
                    <span className="text-muted-foreground text-xs">
                        {t('kyc.batch_form.optional')}
                    </span>
                )}
                {accepted && (
                    <StatusPill
                        tone="success"
                        label={t('kyc.batch_form.accepted')}
                    />
                )}
            </div>

            {slot.instructions && (
                <p className="text-muted-foreground text-xs">
                    {slot.instructions}
                </p>
            )}

            {rejected && (
                <p
                    role="alert"
                    className="text-warning bg-warning-subtle rounded-md px-2.5 py-1.5 text-xs font-medium"
                >
                    {t('kyc.batch_form.needs_replacing')}
                    {current?.note ? `: ${current.note}` : ''}
                </p>
            )}

            {(slot.evidence === 'file' ||
                slot.evidence === 'image' ||
                slot.evidence === 'pdf') && (
                <div
                    className={cn(
                        'rounded-xl border-2 transition-colors',
                        current
                            ? 'border-border bg-card border-solid'
                            : 'border-dashed',
                        dragging && 'border-brand bg-brand-subtle/40',
                        rejected && 'border-warning',
                        !current &&
                            !locked &&
                            !dragging &&
                            'hover:border-brand/60 hover:bg-accent/40',
                    )}
                    onDragOver={(event) => {
                        if (locked || request.busy) {
                            return;
                        }

                        event.preventDefault();
                        setDragging(true);
                    }}
                    onDragLeave={() => setDragging(false)}
                    onDrop={(event) => {
                        event.preventDefault();
                        setDragging(false);

                        if (!locked && !request.busy) {
                            upload(event.dataTransfer.files?.[0] ?? null);
                        }
                    }}
                >
                    <input
                        id={id}
                        ref={input}
                        type="file"
                        accept={slot.mimes.join(',')}
                        className="sr-only"
                        disabled={locked || request.busy}
                        onChange={(event) => {
                            upload(event.target.files?.[0] ?? null);
                            event.target.value = '';
                        }}
                    />

                    {current ? (
                        <div className="flex items-center gap-3 p-3">
                            {/* The picture, or the file's mark, opens the document large. */}
                            <button
                                type="button"
                                disabled={!storedUrl}
                                onClick={() => {
                                    setShowStored(true);
                                    setViewing(true);
                                }}
                                className="focus-visible:ring-ring hover:border-brand/50 shrink-0 overflow-hidden rounded-lg border transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:cursor-default"
                                aria-label={`${t('kyc.batch_form.preview')}: ${slot.label}`}
                            >
                                {thumbnail ? (
                                    <img
                                        src={thumbnail}
                                        alt=""
                                        className="size-16 object-cover"
                                    />
                                ) : (
                                    <span className="bg-muted text-muted-foreground flex size-16 items-center justify-center">
                                        <FileText
                                            className="size-6"
                                            aria-hidden="true"
                                        />
                                    </span>
                                )}
                            </button>
                            <div className="min-w-0 flex-1 space-y-1">
                                <p className="truncate text-sm font-medium">
                                    {current.name}
                                </p>
                                <p className="text-muted-foreground text-xs tabular-nums">
                                    {current.size_bytes !== null
                                        ? formatSize(current.size_bytes)
                                        : ''}
                                </p>
                                <div className="flex flex-wrap items-center gap-1">
                                    {storedUrl && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            className="h-7 px-2"
                                            onClick={() => {
                                                setShowStored(true);
                                                setViewing(true);
                                            }}
                                            data-test="kyc-preview"
                                        >
                                            <Eye aria-hidden="true" />
                                            {t('kyc.batch_form.preview')}
                                        </Button>
                                    )}
                                    {!locked && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            className="h-7 px-2"
                                            disabled={request.busy}
                                            onClick={() =>
                                                input.current?.click()
                                            }
                                        >
                                            <RefreshCw aria-hidden="true" />
                                            {t('kyc.batch_form.replace')}
                                        </Button>
                                    )}
                                </div>
                            </div>
                            {!locked && (
                                <ConfirmButton
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="text-muted-foreground hover:text-danger size-8 shrink-0"
                                    disabled={request.busy}
                                    onClick={clear}
                                    aria-label={`${t('kyc.batch_form.remove')}: ${slot.label}`}
                                    confirm={{
                                        confirmLabel: t(
                                            'kyc.batch_form.remove',
                                        ),
                                    }}
                                >
                                    <Trash2 className="size-4" />
                                </ConfirmButton>
                            )}
                        </div>
                    ) : locked ? (
                        <p className="text-muted-foreground p-4 text-center text-sm">
                            {t('kyc.batch_form.nothing_provided')}
                        </p>
                    ) : (
                        <button
                            type="button"
                            disabled={request.busy}
                            onClick={() => input.current?.click()}
                            className="flex w-full items-center gap-3 px-4 py-3.5 text-start disabled:opacity-60 sm:flex-col sm:gap-2 sm:py-5 sm:text-center"
                            data-test="kyc-choose-file"
                        >
                            <span className="bg-brand-subtle text-brand flex size-10 shrink-0 items-center justify-center rounded-full">
                                <Upload className="size-5" aria-hidden="true" />
                            </span>
                            <span className="grid min-w-0 gap-0.5">
                                <span className="text-sm font-medium">
                                    {t('kyc.batch_form.choose_file')}
                                    <span className="text-muted-foreground font-normal max-sm:hidden">
                                        {' '}
                                        {t('kyc.batch_form.drop_hint')}
                                    </span>
                                </span>
                                <span className="text-muted-foreground text-xs">
                                    {t('kyc.batch_form.limits', {
                                        types: slot.mimes
                                            .map((mime) =>
                                                mime
                                                    .split('/')[1]
                                                    .toUpperCase(),
                                            )
                                            .join(', '),
                                        size: slot.max_kb
                                            ? Math.round(slot.max_kb / 1024) ||
                                              1
                                            : 5,
                                    })}
                                </span>
                            </span>
                        </button>
                    )}

                    {request.progress !== null && (
                        <div
                            className="bg-muted mx-3 mb-3 h-1.5 overflow-hidden rounded-full"
                            role="progressbar"
                            aria-valuenow={request.progress}
                            aria-valuemin={0}
                            aria-valuemax={100}
                            aria-label={`${t('kyc.batch_form.uploading')}: ${slot.label}`}
                        >
                            <div
                                className="bg-brand h-full transition-[width] duration-200"
                                style={{ width: `${request.progress}%` }}
                            />
                        </div>
                    )}
                </div>
            )}

            {slot.evidence === 'value' && (
                <div className="space-y-1.5">
                    {current?.value_preview && (
                        <p className="text-muted-foreground text-xs">
                            {t('kyc.batch_form.value_saved', {
                                value: current.value_preview,
                            })}
                        </p>
                    )}
                    {!locked && (
                        <div className="flex items-end gap-2">
                            <Input
                                id={id}
                                value={value}
                                autoComplete="off"
                                maxLength={255}
                                placeholder={slot.value_label ?? slot.label}
                                disabled={request.busy}
                                onChange={(event) =>
                                    setValue(event.target.value)
                                }
                                className="max-w-xs"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                disabled={request.busy || value.trim() === ''}
                                onClick={() => {
                                    request.send(endpoints.value, {
                                        requirement,
                                        slot: slot.key,
                                        value,
                                    });
                                    setValue('');
                                }}
                            >
                                {t('common.actions.save')}
                            </Button>
                        </div>
                    )}
                </div>
            )}

            {slot.evidence === 'declaration' && (
                <label className="flex items-start gap-2 text-sm">
                    <input
                        id={id}
                        type="checkbox"
                        checked={current !== null}
                        disabled={locked || request.busy}
                        onChange={(event) =>
                            event.target.checked
                                ? request.send(endpoints.value, {
                                      requirement,
                                      slot: slot.key,
                                      value: 'yes',
                                  })
                                : clear()
                        }
                        className="accent-brand mt-0.5 size-4"
                    />
                    {slot.value_label ?? slot.label}
                </label>
            )}

            {storedUrl && current && (
                <DocumentViewer
                    open={viewing}
                    onClose={() => setViewing(false)}
                    title={slot.label}
                    description={[
                        current.name,
                        current.size_bytes !== null
                            ? formatSize(current.size_bytes)
                            : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                    image={current.image}
                    url={storedUrl}
                />
            )}

            {request.error && (
                <p role="alert" className="text-danger text-xs font-medium">
                    {request.error}
                </p>
            )}
        </div>
    );
}
