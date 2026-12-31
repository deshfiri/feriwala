import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import {
    Check,
    ChevronDown,
    Eye,
    FileText,
    Lock,
    RefreshCw,
    Trash2,
    Upload,
} from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import { ChoiceList, ChoiceRow } from '@/components/kyc/choice-list';
import DocumentViewer from '@/components/kyc/document-viewer';
import Notice from '@/components/notice';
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
import { Checkbox } from '@/components/ui/checkbox';
import DateField from '@/components/forms/date-field';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
    lead,
    trail,
    footer,
    feedback = [],
}: {
    /** What the reviewer wrote about it, where its documents do not say it. */
    feedback?: string[];
    /** At the foot of the open group: its own Submit (D110). */
    footer?: ReactNode;
    /** At the top of the open group: the issuing country, for the identity group. */
    lead?: ReactNode;
    /** At the end of the open group: the live selfie, for the identity group. */
    trail?: ReactNode;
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
    const chosen = group.options.filter((option) =>
        group.selected.includes(option.key),
    );
    const reasons =
        editable && (group.section?.status ?? 'open') === 'open'
            ? [
                  ...(group.section?.sent_back && group.section.note
                      ? [group.section.note]
                      : []),
                  ...feedback,
              ]
            : [];

    return (
        <StepCard
            id={`kyc-group-${group.key}`}
            title={group.name}
            description={group.description}
            position={position}
            status={group.status}
            sentBack={wasSentBack(group)}
            kept={group.kept}
            stage={group.section?.status}
            required={group.required}
            open={open}
            onToggle={onToggle}
            data-test="kyc-group"
        >
            {/* Sent back: why, before anything else (D110). Only while it is
                open to change: once sent again, or approved, it is over. */}
            {reasons.length > 0 && (
                <Notice
                    tone="warning"
                    title={t('kyc.section.sent_back_title')}
                    data-test="kyc-section-sent-back"
                >
                    <p className="whitespace-pre-line">{reasons.join('\n')}</p>
                </Notice>
            )}

            {lead}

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

            {/* Every option is owed: the step's own pill says how far it is,
                and each option says when it is done (Project Owner,
                2026-12-18: no extra lines). */}
            {group.rule === 'all' && group.options.length !== 1 && (
                <>
                    <div className="space-y-4">
                        {group.options.map((option) => (
                            <OptionPanel
                                key={option.key}
                                option={option}
                                endpoints={endpoints}
                                editable={editable}
                                // Said where it differs from its group: an optional group's options all are.
                                optional={group.required && !option.required}
                            />
                        ))}
                    </div>
                </>
            )}

            {trail}

            {footer}
        </StepCard>
    );
}

/**
 * Whether staff sent something in this group back: last time (a Partner's
 * correction is a round of its own), on its own, or in this very round (a
 * Vendor corrects the one they sent).
 */
export function wasSentBack(group: KycBatchGroup): boolean {
    return Boolean(
        group.sent_back ||
        group.section?.sent_back ||
        group.options.some((option) =>
            option.slots.some((slot) => slot.current?.verdict === 'rejected'),
        ),
    );
}

/**
 * One step of the KYC form, folded or open: its number (a tick once done),
 * its name and what it is for, where it stands, and what it asks for under
 * it. The document groups and the live selfie are steps alike, so the form
 * reads as one list of things to do.
 */
export function StepCard({
    id,
    title,
    description,
    position,
    status,
    sentBack = false,
    kept = false,
    stage,
    required,
    open,
    onToggle,
    children,
    'data-test': dataTest,
}: {
    /** Sent on its own and with staff, or approved by them (D110). */
    stage?: 'open' | 'submitted' | 'approved';
    id?: string;
    title: string;
    description?: string | null;
    /** Its number on the form, shown until the step is done. */
    position?: number;
    status: KycBatchGroup['status'];
    /** On a correction: the reviewer sent something in this step back. */
    sentBack?: boolean;
    /** On a correction: nothing here was sent back; it carried over. */
    kept?: boolean;
    required: boolean;
    open: boolean;
    onToggle?: () => void;
    children: ReactNode;
    'data-test'?: string;
}) {
    const { t } = useTranslation();
    const bodyId = useId();
    const approved = stage === 'approved';
    const withTeam = stage === 'submitted';
    const done = status === 'complete' || kept || approved;
    // Sent back and not yet given again: that is what this step is about now.
    const redo = sentBack && !done && !withTeam;
    const tone = approved
        ? 'success'
        : withTeam
          ? 'info'
          : done
            ? 'success'
            : redo
              ? 'warning'
              : status === 'in_progress'
                ? 'info'
                : 'neutral';

    return (
        <section
            id={id}
            className={cn(
                'bg-card scroll-mt-[calc(var(--header-height)+1rem)] rounded-xl border shadow-sm transition-colors',
                done && 'border-success/40',
                redo && 'border-warning/50',
            )}
            data-test={dataTest}
        >
            {/* The whole row folds the step; the heading's button is what a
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
                        tone === 'success'
                            ? 'bg-success-subtle text-success'
                            : tone === 'warning'
                              ? 'bg-warning-subtle text-warning'
                              : tone === 'info'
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
                            {title}
                        </button>
                    </h2>
                    {description && (
                        <p className="text-muted-foreground text-sm">
                            {description}
                        </p>
                    )}
                </div>
                <div className="flex shrink-0 items-center gap-1.5 max-sm:contents">
                    <div className="flex flex-wrap items-center justify-end gap-1.5 max-sm:order-last max-sm:basis-full max-sm:justify-start max-sm:pl-10">
                        {/* Nearly everything is required: only the exception is said. */}
                        {!required && (
                            <StatusPill
                                tone="neutral"
                                label={t('kyc.batch_form.optional')}
                            />
                        )}
                        <StatusPill
                            tone={tone}
                            label={
                                approved
                                    ? t('kyc.section.status_approved')
                                    : withTeam
                                      ? t('kyc.section.status_submitted')
                                      : kept
                                        ? t('kyc.batch_form.status_kept')
                                        : redo
                                          ? t('kyc.batch_form.status_sent_back')
                                          : t(`kyc.batch_form.status_${status}`)
                            }
                        />
                    </div>
                    <ChevronDown
                        aria-hidden="true"
                        className={cn(
                            'text-muted-foreground ml-1 size-5 shrink-0 transition-transform duration-[240ms] max-sm:mt-0.5',
                            open && 'rotate-180',
                        )}
                    />
                </div>
            </div>

            {open && (
                <div id={bodyId} className="space-y-4 border-t p-4 sm:p-5">
                    {children}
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
                        className="bg-brand h-full transition-[width] duration-[240ms]"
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
                <ChoiceList
                    kind="radio"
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
                </ChoiceList>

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

            {/* Where it stands is the step's own pill: no count here, and
                nothing to say until one is chosen (Project Owner, 2026-12-18). */}
            {current !== null && (
                // The choice above already names it: no second heading.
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
                <ChoiceList
                    kind="checkbox"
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
                </ChoiceList>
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
 * One choice in a group: its name only. What it asks for appears once it is
 * chosen, so the tile does not repeat it (Project Owner, 2026-12-18).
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

    return (
        <ChoiceRow
            kind={kind}
            name={name}
            value={option.key}
            checked={checked}
            disabled={disabled}
            onPick={onPick}
            title={option.name}
            trailing={
                option.sent_back && !option.complete ? (
                    <StatusPill
                        tone="warning"
                        label={t('kyc.batch_form.status_sent_back')}
                    />
                ) : (
                    option.locked && (
                        <Lock
                            className="text-muted-foreground size-3 shrink-0"
                            aria-label={t('kyc.batch_form.locked_option')}
                        />
                    )
                )
            }
            data-test={`kyc-option-${option.key}`}
        />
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
                    {showCount && option.complete && (
                        <StatusPill
                            tone="success"
                            label={t('kyc.batch_form.complete')}
                        />
                    )}
                </div>
            )}

            {option.instructions && (
                <p className="text-muted-foreground mb-3 text-xs">
                    {option.instructions}
                </p>
            )}

            {/* Sent back last time: why, before the files to give again. */}
            {option.sent_back && (
                <Notice
                    tone="warning"
                    title={t('kyc.batch_form.sent_back_title', {
                        document: option.name,
                    })}
                    inset
                    className="mb-4"
                    data-test="kyc-sent-back"
                >
                    {option.sent_back_note ??
                        t('kyc.batch_form.sent_back_help')}
                </Notice>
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
    if (slot.evidence === 'declaration') {
        return true;
    }

    // Files pair with files (front and back), typed answers with typed answers
    // (number and date of birth, issue and expiry dates); the odd one out of
    // either takes the whole row.
    const isFile = FILE_EVIDENCE.includes(slot.evidence);
    const kind = slots.filter(
        (one) =>
            FILE_EVIDENCE.includes(one.evidence) === isFile &&
            one.evidence !== 'declaration',
    );

    return kind.length % 2 === 1 && kind[kind.length - 1] === slot;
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

    const keepValue = () => {
        if (value.trim() === '' || request.busy) {
            return;
        }

        request.send(endpoints.value, {
            requirement,
            slot: slot.key,
            value,
        });
        setValue('');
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
                {/* A typed answer is kept as soon as it is given: a tick says so. */}
                {slot.evidence === 'value' && current && !accepted && (
                    <Check
                        className="text-success size-4"
                        role="img"
                        aria-label={t('kyc.batch_form.saved')}
                        data-test="kyc-value-saved"
                    />
                )}
            </div>

            {/* A file says what it is in its name and its upload box: no
                paragraph under it (Project Owner, 2026-12-18). A typed
                answer keeps its hint, which says what to type. */}
            {slot.instructions && !FILE_EVIDENCE.includes(slot.evidence) && (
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
                        // The file's mark and name, its actions under the
                        // name. Measured by this box, not the screen: two
                        // sit side by side (front and back), and a narrow
                        // one gives the actions the full width.
                        <div className="@container">
                            <div className="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-2 p-3">
                                {/* The picture, or the file's mark, opens the document large. */}
                                <button
                                    type="button"
                                    disabled={!storedUrl}
                                    onClick={() => {
                                        setShowStored(true);
                                        setViewing(true);
                                    }}
                                    className="focus-visible:ring-ring hover:border-brand/50 shrink-0 overflow-hidden rounded-lg border transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:cursor-default @sm:row-span-2"
                                    aria-label={`${t('kyc.batch_form.preview')}: ${slot.label}`}
                                >
                                    {thumbnail ? (
                                        <img
                                            src={thumbnail}
                                            alt=""
                                            className="size-14 object-cover sm:size-16"
                                        />
                                    ) : (
                                        <span className="bg-muted text-muted-foreground flex size-14 items-center justify-center sm:size-16">
                                            <FileText
                                                className="size-6"
                                                aria-hidden="true"
                                            />
                                        </span>
                                    )}
                                </button>
                                <div className="min-w-0 space-y-0.5 @sm:self-end">
                                    <p className="truncate text-sm font-medium">
                                        {current.name}
                                    </p>
                                    <p className="text-muted-foreground text-xs tabular-nums">
                                        {current.size_bytes !== null
                                            ? formatSize(current.size_bytes)
                                            : ''}
                                    </p>
                                </div>
                                <div className="col-span-2 -mx-1.5 flex flex-wrap items-center gap-0.5 @sm:col-span-1 @sm:col-start-2 @sm:me-0 @sm:gap-1 @sm:self-start">
                                    {storedUrl && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            className="h-7 gap-1.5 px-1.5 has-[>svg]:px-1.5 @sm:px-2 @sm:has-[>svg]:px-2"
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
                                            className="h-7 gap-1.5 px-1.5 has-[>svg]:px-1.5 @sm:px-2 @sm:has-[>svg]:px-2"
                                            disabled={request.busy}
                                            onClick={() =>
                                                input.current?.click()
                                            }
                                        >
                                            <RefreshCw aria-hidden="true" />
                                            {t('kyc.batch_form.replace')}
                                        </Button>
                                    )}
                                    {/* With the other actions, not in a
                                        column of its own: one row, on a
                                        phone too. */}
                                    {!locked && (
                                        <ConfirmButton
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="text-muted-foreground hover:text-danger ms-auto size-7"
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
                            </div>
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
                                className="bg-brand h-full transition-[width] duration-[240ms]"
                                style={{ width: `${request.progress}%` }}
                            />
                        </div>
                    )}
                </div>
            )}

            {slot.evidence === 'value' &&
                slot.format === 'date' && (
                    // Banij's own date box; the date is kept as it is picked (D106).
                    <DateField
                        id={id}
                        value={current?.date ?? ''}
                        disabled={locked || request.busy}
                        onChange={(picked) =>
                            picked
                                ? request.send(endpoints.value, {
                                      requirement,
                                      slot: slot.key,
                                      value: picked,
                                  })
                                : clear()
                        }
                    />
                )}

            {slot.evidence === 'value' &&
                slot.format !== 'date' && (
                    // Kept when the box is left or Enter is pressed: no Save button
                    // beside it. What is kept shows masked in the empty box.
                    <Input
                        id={id}
                        value={value}
                        autoComplete="off"
                        maxLength={255}
                        placeholder={
                            current?.value_preview ??
                            slot.value_label ??
                            slot.label
                        }
                        disabled={locked || request.busy}
                        onChange={(event) => setValue(event.target.value)}
                        onBlur={keepValue}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                keepValue();
                            }
                        }}
                        className={cn(current && 'placeholder:text-foreground')}
                    />
                )}

            {slot.evidence === 'declaration' && (
                <div className="flex items-start gap-2.5">
                    <Checkbox
                        id={id}
                        checked={current !== null}
                        disabled={locked || request.busy}
                        onCheckedChange={(on) =>
                            on === true
                                ? request.send(endpoints.value, {
                                      requirement,
                                      slot: slot.key,
                                      value: 'yes',
                                  })
                                : clear()
                        }
                        className="mt-0.5"
                    />
                    <Label
                        htmlFor={id}
                        className="text-sm leading-5 font-normal"
                    >
                        {slot.value_label ?? slot.label}
                    </Label>
                </div>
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
