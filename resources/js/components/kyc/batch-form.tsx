import { router } from '@inertiajs/react';
import { Check, CheckCircle2, Lock, Upload } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import SelfieCapture from '@/components/forms/selfie-capture';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useIsMobile } from '@/hooks/use-mobile';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import GroupCard from './batch-group';
import {
    useEvidenceRequest,
    type KycBatchEndpoints,
} from './use-evidence-request';
import type { KycBatch } from '@/types';

export type { KycBatchEndpoints };

/**
 * A KYC batch as the applicant fills it in (D30): groups, each saying how it is
 * satisfied, options to choose between, the files and values each needs, an
 * optional live selfie, and one confirmed submission.
 *
 * Every figure and every verdict comes from the server. Nothing here decides
 * whether a group is satisfied or whether a file is acceptable — the form only
 * shows what the server says and sends what the applicant gives.
 */
export default function BatchKycForm({
    batch,
    endpoints,
    before,
}: {
    batch: KycBatch;
    endpoints: KycBatchEndpoints;
    /** Shown above the groups: the document's issuing country. */
    before?: ReactNode;
}) {
    const { t } = useTranslation();
    const mobile = useIsMobile();
    const { openGroups, toggle, open } = useOneGroupAtATime(batch);

    // A step in the progress opens its group and brings it into view.
    const goTo = (key: string) => {
        open(key);
        requestAnimationFrame(() =>
            document
                .getElementById(`kyc-group-${key}`)
                ?.scrollIntoView?.({ behavior: 'smooth', block: 'start' }),
        );
    };

    const progress = <ProgressCard batch={batch} onStep={goTo} />;
    const submit = batch.editable ? (
        <SubmitPanel batch={batch} endpoints={endpoints} />
    ) : null;

    return (
        <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div className="min-w-0 space-y-4 sm:space-y-6">
                {/* On a phone the progress comes first, not under every group. */}
                {mobile && progress}

                {!batch.editable && (
                    <Notice tone="neutral">
                        <span className="flex items-center gap-2">
                            <Lock className="size-4" aria-hidden="true" />
                            {t('kyc.batch_form.locked')}
                        </span>
                    </Notice>
                )}

                {before}

                {batch.groups.map((group, index) => (
                    <GroupCard
                        key={group.key}
                        group={group}
                        endpoints={endpoints}
                        editable={batch.editable}
                        position={index + 1}
                        open={!batch.editable || openGroups.has(group.key)}
                        onToggle={() => toggle(group.key)}
                    />
                ))}

                {batch.selfie && (
                    <SelfieCard
                        selfie={batch.selfie}
                        endpoints={endpoints}
                        editable={batch.editable}
                    />
                )}

                {mobile && submit}
            </div>

            {!mobile && (
                <aside className="space-y-4 lg:sticky lg:top-[calc(var(--header-height)+1.5rem)] lg:self-start">
                    {progress}
                    {submit}
                </aside>
            )}
        </div>
    );
}

/**
 * Where the applicant stands: the batch, a bar, and each group as a step that
 * opens it. On a computer it stays beside the form; on a phone it heads it.
 */
function ProgressCard({
    batch,
    onStep,
}: {
    batch: KycBatch;
    onStep: (key: string) => void;
}) {
    const { t } = useTranslation();
    const requiredGroups = batch.groups.filter((group) => group.required);
    const doneGroups = requiredGroups.filter((group) => group.satisfied);
    const percent =
        requiredGroups.length === 0
            ? 100
            : Math.round((doneGroups.length / requiredGroups.length) * 100);

    return (
        <SectionCard
            title={t('kyc.batch_form.your_progress')}
            description={batch.name}
            actions={
                <span className="text-brand text-lg font-semibold tabular-nums">
                    {percent}%
                </span>
            }
            actionsInline
        >
            <div className="space-y-4" data-test="kyc-progress">
                <div className="space-y-1.5">
                    <div
                        className="bg-muted h-2 overflow-hidden rounded-full"
                        role="progressbar"
                        aria-valuenow={percent}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-label={t('kyc.batch_form.your_progress')}
                    >
                        <div
                            className="bg-brand h-full transition-[width] duration-300"
                            style={{ width: `${percent}%` }}
                        />
                    </div>
                    <p
                        className="text-muted-foreground text-xs tabular-nums"
                        aria-live="polite"
                    >
                        {batch.complete
                            ? t('kyc.batch_form.ready')
                            : t('kyc.batch_form.summary', {
                                  done: doneGroups.length,
                                  total: requiredGroups.length,
                              })}
                    </p>
                </div>

                <ol className="-mx-2 space-y-0.5">
                    {batch.groups.map((group, index) => {
                        const done =
                            group.status === 'complete' ||
                            (group.required && group.satisfied);

                        return (
                            <li key={group.key}>
                                <button
                                    type="button"
                                    onClick={() => onStep(group.key)}
                                    className="hover:bg-accent focus-visible:ring-ring flex w-full items-center gap-3 rounded-lg px-2 py-1.5 text-start text-sm focus-visible:ring-2 focus-visible:outline-none"
                                    data-test={`kyc-step-${group.key}`}
                                >
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            'flex size-6 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold',
                                            done
                                                ? 'bg-success-subtle text-success'
                                                : group.status === 'in_progress'
                                                  ? 'bg-info-subtle text-info'
                                                  : 'bg-muted text-muted-foreground',
                                        )}
                                    >
                                        {done ? (
                                            <Check className="size-3.5" />
                                        ) : (
                                            index + 1
                                        )}
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-medium">
                                            {group.name}
                                        </span>
                                        <span className="text-muted-foreground block text-xs">
                                            {!group.required &&
                                                `${t('kyc.batch_form.optional')} · `}
                                            {t(
                                                `kyc.batch_form.status_${group.status}`,
                                            )}
                                        </span>
                                    </span>
                                </button>
                            </li>
                        );
                    })}
                </ol>
            </div>
        </SectionCard>
    );
}

/**
 * Which groups are unfolded. The first group still to do starts open; when a
 * group is completed it folds up and the next one still to do opens, so the
 * applicant is walked through the batch. Any group can be opened or folded by
 * hand at any time.
 */
function useOneGroupAtATime(batch: KycBatch) {
    const firstToDo = () =>
        (
            batch.groups.find((group) => group.status !== 'complete') ??
            batch.groups[0]
        )?.key;
    const [openGroups, setOpenGroups] = useState<Set<string>>(() => {
        const first = firstToDo();

        return new Set(first ? [first] : []);
    });
    const previous = useRef(
        new Map(batch.groups.map((group) => [group.key, group.status])),
    );

    useEffect(() => {
        const justDone = batch.groups.filter(
            (group) =>
                group.status === 'complete' &&
                previous.current.get(group.key) !== 'complete',
        );

        previous.current = new Map(
            batch.groups.map((group) => [group.key, group.status]),
        );

        if (justDone.length === 0) {
            return;
        }

        setOpenGroups((current) => {
            const next = new Set(current);

            justDone.forEach((group) => next.delete(group.key));

            const following = batch.groups.find(
                (group) => group.status !== 'complete',
            );

            if (following) {
                next.add(following.key);
            }

            return next;
        });
    }, [batch.groups]);

    const open = (key: string) =>
        setOpenGroups((current) => new Set(current).add(key));

    const toggle = (key: string) =>
        setOpenGroups((current) => {
            const next = new Set(current);

            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }

            return next;
        });

    return { openGroups, toggle, open };
}

function SelfieCard({
    selfie,
    endpoints,
    editable,
}: {
    selfie: NonNullable<KycBatch['selfie']>;
    endpoints: KycBatchEndpoints;
    editable: boolean;
}) {
    const { t } = useTranslation();
    const request = useEvidenceRequest();
    const input = useRef<HTMLInputElement>(null);
    const current = selfie.slot.current;
    const accepted = current?.verdict === 'accepted';
    const rejected = current?.verdict === 'rejected';
    const locked = !editable || accepted;
    // A saved selfie is shown as saved, with a way to retake it; the camera only
    // comes back when the applicant asks (or the reviewer sent it back).
    const [retaking, setRetaking] = useState(false);
    const savedUrl =
        current?.document && endpoints.preview
            ? endpoints.preview(current.document)
            : null;
    const showSaved = current !== null && !rejected && !retaking;

    useEffect(() => {
        setRetaking(false);
    }, [current?.document]);

    return (
        <SectionCard
            title={t('kyc.batch_form.selfie_title')}
            description={selfie.slot.instructions ?? undefined}
            actions={
                <>
                    <StatusPill
                        tone={selfie.required ? 'info' : 'neutral'}
                        label={t(
                            selfie.required
                                ? 'kyc.batch_form.selfie_required'
                                : 'kyc.batch_form.optional',
                        )}
                    />
                    {current && !rejected && (
                        <StatusPill
                            tone="success"
                            label={t('kyc.batch_form.live_badge')}
                        />
                    )}
                </>
            }
        >
            <div className="space-y-3">
                {rejected && (
                    <p
                        role="alert"
                        className="text-warning bg-warning-subtle rounded-md px-2.5 py-1.5 text-xs font-medium"
                    >
                        {t('kyc.batch_form.needs_replacing')}
                        {current?.note ? `: ${current.note}` : ''}
                    </p>
                )}

                {showSaved && (
                    <div className="space-y-2">
                        <p className="text-success flex items-center gap-1.5 text-sm font-medium">
                            <CheckCircle2
                                className="size-4"
                                aria-hidden="true"
                            />
                            {accepted
                                ? t('kyc.batch_form.accepted')
                                : t('kyc.batch_form.selfie_saved')}
                        </p>
                        {savedUrl && current?.image && (
                            <img
                                src={savedUrl}
                                alt={t('kyc.batch_form.selfie_title')}
                                className="aspect-[4/3] w-full max-w-xs rounded-xl border object-cover"
                            />
                        )}
                        {!locked && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setRetaking(true)}
                            >
                                {t('kyc.batch_form.selfie_retake')}
                            </Button>
                        )}
                    </div>
                )}

                {!locked && !showSaved && (
                    <SelfieCapture
                        saving={request.busy}
                        onCancel={
                            current && !rejected
                                ? () => setRetaking(false)
                                : undefined
                        }
                        onCapture={(file, meta) =>
                            request.send(
                                endpoints.file,
                                {
                                    requirement: selfie.requirement,
                                    slot: selfie.slot.key,
                                    file,
                                    captured_live: 1,
                                    capture_meta: meta,
                                },
                                true,
                            )
                        }
                    />
                )}

                {!locked && selfie.allows_upload && (
                    <div className="space-y-1.5">
                        <p className="text-muted-foreground text-xs">
                            {t('kyc.batch_form.selfie_fallback')}
                        </p>
                        <input
                            ref={input}
                            type="file"
                            accept={selfie.slot.mimes.join(',')}
                            className="sr-only"
                            aria-label={t('kyc.batch_form.selfie_upload')}
                            onChange={(event) => {
                                const file = event.target.files?.[0];

                                if (file) {
                                    request.send(
                                        endpoints.file,
                                        {
                                            requirement: selfie.requirement,
                                            slot: selfie.slot.key,
                                            file,
                                        },
                                        true,
                                    );
                                }

                                event.target.value = '';
                            }}
                        />
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={request.busy}
                            onClick={() => input.current?.click()}
                        >
                            <Upload className="size-4" aria-hidden="true" />
                            {t('kyc.batch_form.selfie_upload')}
                        </Button>
                    </div>
                )}

                {request.error && (
                    <p role="alert" className="text-danger text-xs font-medium">
                        {request.error}
                    </p>
                )}
            </div>
        </SectionCard>
    );
}

function SubmitPanel({
    batch,
    endpoints,
}: {
    batch: KycBatch;
    endpoints: KycBatchEndpoints;
}) {
    const { t } = useTranslation();
    const [confirmed, setConfirmed] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    return (
        <SectionCard
            title={t('kyc.batch_form.submit_title')}
            description={t('kyc.batch_form.submit_help')}
        >
            <form
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();

                    router.post(
                        endpoints.submit,
                        { confirm: confirmed ? 1 : 0 },
                        {
                            onStart: () => {
                                setProcessing(true);
                                setErrors({});
                            },
                            onError: (failed) => setErrors(failed),
                            onFinish: () => setProcessing(false),
                        },
                    );
                }}
            >
                {!batch.complete && batch.missing.length > 0 && (
                    <div aria-live="polite" className="space-y-1">
                        <p className="text-sm font-medium">
                            {t('kyc.batch_form.still_needed')}
                        </p>
                        <ul className="text-muted-foreground list-disc space-y-0.5 pl-5 text-xs">
                            {batch.missing.map((line) => (
                                <li key={line}>{line}</li>
                            ))}
                        </ul>
                    </div>
                )}

                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={confirmed}
                        onChange={(event) => setConfirmed(event.target.checked)}
                        disabled={!batch.complete}
                        className="accent-brand mt-0.5 size-4"
                    />
                    {t('kyc.batch_form.confirm')}
                </label>

                {(errors.submission || errors.confirm) && (
                    <p role="alert" className="text-danger text-sm font-medium">
                        {errors.submission ?? errors.confirm}
                    </p>
                )}

                <SubmitButton
                    processing={processing}
                    disabled={!batch.complete || !confirmed}
                >
                    {t('kyc.batch_form.submit_button')}
                </SubmitButton>
            </form>
        </SectionCard>
    );
}
