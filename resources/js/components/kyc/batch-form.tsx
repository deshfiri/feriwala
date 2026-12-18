import { router } from '@inertiajs/react';
import {
    Camera,
    CheckCircle2,
    Eye,
    ImageUp,
    Lock,
    RefreshCw,
    UserRound,
} from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import SelfieCapture from '@/components/forms/selfie-capture';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import GroupCard, { StepCard } from './batch-group';
import DocumentViewer from './document-viewer';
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
                    position={batch.groups.length + 1}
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

/**
 * The live selfie as one more step of the form, drawn as the document groups
 * are (Project Owner, 2026-12-17): its number, its standing, and under it
 * either a box to open the camera in — the camera then runs inside it — or,
 * once saved, the selfie as a saved file is shown: a mark that opens it large,
 * "Taken live", Preview and Retake. A photo may be uploaded instead only where
 * the batch allows it.
 */
function SelfieCard({
    selfie,
    endpoints,
    editable,
    position,
}: {
    selfie: NonNullable<KycBatch['selfie']>;
    endpoints: KycBatchEndpoints;
    editable: boolean;
    position: number;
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
    const [viewing, setViewing] = useState(false);
    const savedUrl =
        current?.document && endpoints.preview
            ? endpoints.preview(current.document)
            : null;
    const showSaved = current !== null && !rejected && !retaking;
    const status =
        current === null
            ? 'not_started'
            : rejected
              ? 'in_progress'
              : 'complete';
    const [open, setOpen] = useState(status !== 'complete');

    useEffect(() => {
        setRetaking(false);
    }, [current?.document]);

    const sendFile = (file: File, live = false, meta?: object) =>
        request.send(
            endpoints.file,
            {
                requirement: selfie.requirement,
                slot: selfie.slot.key,
                file,
                ...(live ? { captured_live: 1, capture_meta: meta } : {}),
            },
            true,
        );

    // A photo from the gallery, only where the batch allows one in place of
    // the camera.
    const gallery = selfie.allows_upload ? (
        <Button
            type="button"
            variant="outline"
            disabled={request.busy}
            onClick={() => input.current?.click()}
            data-test="kyc-selfie-gallery"
        >
            <ImageUp aria-hidden="true" />
            {t('kyc.batch_form.selfie_gallery')}
        </Button>
    ) : null;

    return (
        <StepCard
            id="kyc-group-selfie"
            title={t('kyc.batch_form.selfie_title')}
            description={
                selfie.slot.instructions ?? t('kyc.batch_form.selfie_help')
            }
            position={position}
            status={status}
            sentBack={selfie.sent_back}
            kept={selfie.kept}
            required={selfie.required}
            open={!editable || open}
            onToggle={() => setOpen((was) => !was)}
            data-test="kyc-selfie"
        >
            {/* Sent back last time: why, before taking it again. */}
            {selfie.sent_back && current === null && (
                <Notice
                    tone="warning"
                    title={t('kyc.batch_form.selfie_sent_back')}
                    inset
                    data-test="kyc-sent-back"
                >
                    {selfie.sent_back_note ??
                        t('kyc.batch_form.sent_back_help')}
                </Notice>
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

            {showSaved ? (
                // Saved: as an uploaded file is shown.
                <div
                    className="border-border bg-card flex items-center gap-3 rounded-xl border-2 p-3"
                    data-test="kyc-selfie-saved"
                >
                    <button
                        type="button"
                        disabled={!savedUrl}
                        onClick={() => setViewing(true)}
                        className="bg-muted text-muted-foreground hover:border-brand/50 focus-visible:ring-ring flex size-16 shrink-0 items-center justify-center rounded-lg border transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:cursor-default"
                        aria-label={`${t('kyc.batch_form.preview')}: ${t('kyc.batch_form.selfie_title')}`}
                    >
                        <UserRound className="size-6" aria-hidden="true" />
                    </button>
                    <div className="min-w-0 flex-1 space-y-1">
                        <p className="truncate text-sm font-medium">
                            {t('kyc.batch_form.selfie_name')}
                        </p>
                        <p className="text-muted-foreground flex flex-wrap items-center gap-2 text-xs">
                            {accepted ? (
                                <span className="text-success inline-flex items-center gap-1 font-medium">
                                    <CheckCircle2
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {t('kyc.batch_form.accepted')}
                                </span>
                            ) : current?.live ? (
                                <span className="inline-flex items-center gap-1">
                                    <Camera
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {t('kyc.batch_form.live_badge')}
                                </span>
                            ) : (
                                t('kyc.batch_form.selfie_saved')
                            )}
                        </p>
                        <div className="flex flex-wrap items-center gap-1">
                            {savedUrl && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="h-7 px-2"
                                    onClick={() => setViewing(true)}
                                    data-test="kyc-selfie-preview"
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
                                    onClick={() => setRetaking(true)}
                                >
                                    <RefreshCw aria-hidden="true" />
                                    {t('kyc.batch_form.selfie_retake')}
                                </Button>
                            )}
                        </div>
                    </div>
                </div>
            ) : locked ? (
                <p className="text-muted-foreground rounded-xl border-2 border-dashed p-4 text-center text-sm">
                    {t('kyc.batch_form.nothing_provided')}
                </p>
            ) : (
                <SelfieCapture
                    saving={request.busy}
                    onCancel={
                        current && !rejected
                            ? () => setRetaking(false)
                            : undefined
                    }
                    onCapture={(file, meta) => sendFile(file, true, meta)}
                    alternative={gallery}
                    idle={(start) => (
                        // As a document's upload box looks: the camera, and
                        // the gallery where the batch allows a photo, as two
                        // buttons in the middle (Project Owner, 2026-12-18).
                        <div
                            className="grid justify-items-center gap-3 rounded-xl border-2 border-dashed px-4 py-5 text-center sm:py-6"
                            data-test="kyc-selfie-start"
                        >
                            <span className="bg-brand-subtle text-brand flex size-10 items-center justify-center rounded-full">
                                <Camera className="size-5" aria-hidden="true" />
                            </span>
                            <p className="text-muted-foreground max-w-sm text-xs">
                                {t('kyc.batch_form.selfie_start_hint')}
                            </p>
                            <div className="flex flex-wrap justify-center gap-2">
                                <Button
                                    type="button"
                                    disabled={request.busy}
                                    onClick={start}
                                    data-test="kyc-selfie-open"
                                >
                                    <Camera aria-hidden="true" />
                                    {t('kyc.batch_form.selfie_start')}
                                </Button>
                                {gallery}
                                {current && !rejected && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setRetaking(false)}
                                    >
                                        {t('kyc.batch_form.selfie_cancel')}
                                    </Button>
                                )}
                            </div>
                        </div>
                    )}
                />
            )}

            {/* The gallery's file picker, opened by "Upload from gallery". */}
            {!locked && !showSaved && selfie.allows_upload && (
                <input
                    ref={input}
                    type="file"
                    accept={selfie.slot.mimes.join(',')}
                    className="sr-only"
                    tabIndex={-1}
                    aria-label={t('kyc.batch_form.selfie_gallery')}
                    onChange={(event) => {
                        const file = event.target.files?.[0];

                        if (file) {
                            sendFile(file);
                        }

                        event.target.value = '';
                    }}
                />
            )}

            {request.error && (
                <p role="alert" className="text-danger text-xs font-medium">
                    {request.error}
                </p>
            )}

            {savedUrl && current && (
                <DocumentViewer
                    open={viewing}
                    onClose={() => setViewing(false)}
                    title={t('kyc.batch_form.selfie_title')}
                    image
                    url={savedUrl}
                />
            )}
        </StepCard>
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
    const confirmId = useId();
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

                {/* Banij's own tick box, as on every other form. */}
                <div className="flex items-start gap-2.5">
                    <Checkbox
                        id={confirmId}
                        checked={confirmed}
                        onCheckedChange={(on) => setConfirmed(on === true)}
                        disabled={!batch.complete}
                        className="mt-0.5"
                    />
                    <Label
                        htmlFor={confirmId}
                        className="text-sm leading-5 font-normal"
                    >
                        {t('kyc.batch_form.confirm')}
                    </Label>
                </div>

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
