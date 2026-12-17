import { router } from '@inertiajs/react';
import { CheckCircle2, Lock, Upload } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import SelfieCapture from '@/components/forms/selfie-capture';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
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
    identityLead,
}: {
    batch: KycBatch;
    endpoints: KycBatchEndpoints;
    /**
     * At the top of the group where the identity document is chosen (the
     * first "any one" group, else the first): the country that issued it.
     */
    identityLead?: ReactNode;
}) {
    const { t } = useTranslation();
    const { openGroups, toggle } = useOneGroupAtATime(batch);
    const identityGroup = (
        batch.groups.find((group) => group.rule === 'any') ?? batch.groups[0]
    )?.key;

    // One column, the groups the whole width of the form; Submit appears under
    // the last one once everything required is in (Project Owner, 2026-12-17:
    // no panel beside it).
    return (
        <div className="space-y-4 sm:space-y-6" data-test="kyc-form">
            {!batch.editable && (
                <Notice tone="neutral">
                    <span className="flex items-center gap-2">
                        <Lock className="size-4" aria-hidden="true" />
                        {t('kyc.batch_form.locked')}
                    </span>
                </Notice>
            )}

            {batch.groups.map((group, index) => (
                <GroupCard
                    key={group.key}
                    group={group}
                    endpoints={endpoints}
                    editable={batch.editable}
                    position={index + 1}
                    open={!batch.editable || openGroups.has(group.key)}
                    onToggle={() => toggle(group.key)}
                    lead={
                        group.key === identityGroup ? identityLead : undefined
                    }
                />
            ))}

            {batch.selfie && (
                <SelfieCard
                    selfie={batch.selfie}
                    endpoints={endpoints}
                    editable={batch.editable}
                />
            )}

            {batch.editable &&
                (batch.complete ? (
                    <SubmitPanel batch={batch} endpoints={endpoints} />
                ) : (
                    <p
                        className="text-muted-foreground text-center text-sm"
                        data-test="kyc-submit-later"
                    >
                        {t('kyc.batch_form.submit_when_ready')}
                    </p>
                ))}
        </div>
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

    return { openGroups, toggle };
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
