import { router } from '@inertiajs/react';
import {
    Camera,
    Check,
    CheckCheck,
    ExternalLink,
    Eye,
    FileText,
    Hash,
    ImageIcon,
    Lock,
    X,
} from 'lucide-react';
import {
    createContext,
    useContext,
    useId,
    useState,
    type ReactNode,
} from 'react';
import SectionCard from '@/components/section-card';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type {
    KycBatchEvidence,
    KycBatchForReview,
    KycBatchGroup,
    KycBatchOption,
    KycBatchSlot,
} from '@/types';

type Verdict = {
    requirement: string;
    slot: string;
    status: 'accepted' | 'rejected';
    note?: string;
    /** Supplier review only: when an accepted document stops being valid. */
    expires_on?: string;
    /** Supplier review only: a note staff read, never the applicant. */
    internal_note?: string;
};

/** Whether this review asks for an expiry date and a staff note per document. */
const DetailsContext = createContext(false);

/**
 * How a typed value is read in full, for those allowed to. The ordinary payload
 * carries only the masked form; revealing is a separate request that the server
 * checks and records every time, and the value is held here only until the
 * reviewer hides it or leaves the page.
 */
type RevealAccess = {
    allowed: boolean;
    url: (requirement: string, slot: string) => string;
};

const RevealContext = createContext<RevealAccess>({
    allowed: false,
    url: () => '#',
});

const formatSize = (bytes: number): string =>
    bytes < 1024 ? `${bytes} B` : `${Math.round(bytes / 1024)} KB`;

/**
 * A round on a KYC batch as a reviewer works it (D30): group by group, slot by
 * slot, each piece of evidence accepted or sent back with the instruction the
 * applicant will read.
 *
 * Nothing here decides anything. Whether a group is satisfied, what stands in the
 * way of approval and what the applicant will be told all come from the server;
 * this component shows them and posts the reviewer's verdicts. A file is only ever
 * a link to the route that authorises and records each opening (§7.5) — there is
 * no path, URL or thumbnail of a document in the payload.
 */
export default function BatchReview({
    batch,
    verdictUrl,
    documentUrl,
    revealUrl,
    withExpiry = false,
}: {
    batch: KycBatchForReview;
    /** Ask for an expiry date and a staff-only note with each verdict (Suppliers). */
    withExpiry?: boolean;
    /** Where verdicts are posted (the Partner or the Supplier endpoint). */
    verdictUrl: string;
    /** The authorised route that serves one document. */
    documentUrl: (documentId: string) => string;
    /** The route that returns one typed value in full (and records that it was read). */
    revealUrl: (requirement: string, slot: string) => string;
}) {
    const { t } = useTranslation();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const { review } = batch;

    const send = (verdicts: Verdict[], onDone?: () => void) =>
        router.post(verdictUrl, { verdicts } as never, {
            preserveScroll: true,
            onStart: () => {
                setBusy(true);
                setError(null);
            },
            onError: (errors) => setError(Object.values(errors)[0] ?? null),
            onSuccess: () => onDone?.(),
            onFinish: () => setBusy(false),
        });

    // Everything not yet judged and still current — "accept the rest".
    const pending = collectEvidence(batch).filter(
        (entry) => entry.current.verdict === null,
    );

    return (
        <DetailsContext.Provider value={withExpiry}>
            <RevealContext.Provider
                value={{ allowed: review.can_view_sensitive, url: revealUrl }}
            >
                <div className="space-y-4 sm:space-y-6">
                    <SectionCard
                        title={batch.name}
                        description={t('kyc.review_ui.subtitle', {
                            version: batch.version,
                        })}
                        actions={
                            review.can_judge && pending.length > 0 ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={busy}
                                    onClick={() =>
                                        send(
                                            pending.map((entry) => ({
                                                requirement:
                                                    entry.current.requirement,
                                                slot: entry.current.slot,
                                                status: 'accepted' as const,
                                            })),
                                        )
                                    }
                                >
                                    {busy ? (
                                        <Spinner className="size-4" />
                                    ) : (
                                        <CheckCheck
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    {t('kyc.review_ui.accept_all', {
                                        count: pending.length,
                                    })}
                                </Button>
                            ) : undefined
                        }
                    >
                        <div aria-live="polite" className="space-y-2">
                            {review.problems.length === 0 ? (
                                <p className="text-success flex items-center gap-2 text-sm font-medium">
                                    <Check
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('kyc.review_ui.ready')}
                                </p>
                            ) : (
                                <>
                                    <p className="text-sm font-medium">
                                        {t('kyc.review_ui.before_approval')}
                                    </p>
                                    <ul className="text-muted-foreground list-disc space-y-0.5 pl-5 text-xs">
                                        {review.problems.map((line) => (
                                            <li key={line}>{line}</li>
                                        ))}
                                    </ul>
                                </>
                            )}

                            {review.corrections.length > 0 && (
                                <div className="bg-warning-subtle mt-3 space-y-1 rounded-md p-3">
                                    <p className="text-sm font-medium">
                                        {t('kyc.review_ui.corrections_title')}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        {t('kyc.review_ui.corrections_help')}
                                    </p>
                                    <ul className="list-disc space-y-0.5 pl-5 text-xs">
                                        {review.corrections.map((line) => (
                                            <li key={line}>{line}</li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {error && (
                                <p
                                    role="alert"
                                    className="text-danger text-sm font-medium"
                                >
                                    {error}
                                </p>
                            )}
                        </div>
                    </SectionCard>

                    {batch.groups.map((group) => (
                        <ReviewGroup
                            key={group.key}
                            group={group}
                            canJudge={review.can_judge}
                            canOpen={review.can_open_documents}
                            busy={busy}
                            send={send}
                            documentUrl={documentUrl}
                        />
                    ))}

                    {batch.selfie && (
                        <SectionCard
                            title={t('kyc.review_ui.selfie')}
                            actions={
                                <StatusPill
                                    tone={
                                        batch.selfie.required
                                            ? 'info'
                                            : 'neutral'
                                    }
                                    label={t(
                                        batch.selfie.required
                                            ? 'kyc.batch_form.required'
                                            : 'kyc.batch_form.optional',
                                    )}
                                />
                            }
                        >
                            <SlotReview
                                requirement={batch.selfie.requirement}
                                slot={batch.selfie.slot}
                                canJudge={review.can_judge}
                                canOpen={review.can_open_documents}
                                busy={busy}
                                send={send}
                                documentUrl={documentUrl}
                            />
                        </SectionCard>
                    )}
                </div>
            </RevealContext.Provider>
        </DetailsContext.Provider>
    );
}

/** Every piece of evidence on the round, flattened, for "accept the rest". */
function collectEvidence(
    batch: KycBatchForReview,
): { current: KycBatchEvidence }[] {
    const entries: { current: KycBatchEvidence }[] = [];

    for (const group of batch.groups) {
        for (const option of group.options) {
            // Only what counts: in a choosing group, the option the applicant picked.
            if (group.choose && !option.chosen) {
                continue;
            }

            for (const slot of option.slots) {
                if (slot.current) {
                    entries.push({ current: slot.current });
                }
            }
        }
    }

    const selfie = batch.selfie?.slot.current;

    if (selfie) {
        entries.push({ current: selfie });
    }

    return entries;
}

function ReviewGroup({
    group,
    canJudge,
    canOpen,
    busy,
    send,
    documentUrl,
}: {
    group: KycBatchGroup;
    canJudge: boolean;
    canOpen: boolean;
    busy: boolean;
    send: (verdicts: Verdict[], onDone?: () => void) => void;
    documentUrl: (documentId: string) => string;
}) {
    const { t } = useTranslation();

    const rule =
        group.rule === 'any'
            ? t('kyc.batch_form.any_one')
            : group.rule === 'min'
              ? t('kyc.batch_form.min_of', {
                    count: group.needed,
                    total: group.offered,
                })
              : group.options.some((option) => !option.required)
                ? t('kyc.batch_form.all_required_some')
                : t('kyc.batch_form.all_required');

    // In a choosing group, what the applicant did not choose does not count:
    // named in one line, not drawn as empty boxes to read past.
    const shown = group.options.filter(
        (option) => !group.choose || option.chosen,
    );
    const skipped = group.options.filter(
        (option) => group.choose && !option.chosen,
    );

    return (
        <SectionCard
            title={group.name}
            description={rule}
            actions={
                <StatusPill
                    tone={group.satisfied ? 'success' : 'warning'}
                    label={
                        group.satisfied
                            ? t('kyc.batch_form.complete')
                            : t('kyc.batch_form.progress', {
                                  done: group.done,
                                  total: group.needed,
                              })
                    }
                />
            }
            contentClassName="p-0"
        >
            <div className="divide-y" data-test="kyc-review-group">
                {shown.map((option) => (
                    <ReviewOption
                        key={option.key}
                        option={option}
                        heading={shown.length > 1 || group.choose}
                        canJudge={canJudge}
                        canOpen={canOpen}
                        busy={busy}
                        send={send}
                        documentUrl={documentUrl}
                    />
                ))}
                {shown.length === 0 && (
                    <p className="text-muted-foreground px-4 py-4 text-sm sm:px-5">
                        {t('kyc.review_ui.nothing_given')}
                    </p>
                )}
                {skipped.length > 0 && (
                    <p
                        className="text-muted-foreground bg-muted/30 px-4 py-2.5 text-xs sm:px-5"
                        data-test="kyc-review-not-chosen"
                    >
                        {t('kyc.review_ui.not_chosen_list', {
                            options: skipped
                                .map((option) => option.name)
                                .join(', '),
                        })}
                    </p>
                )}
            </div>
        </SectionCard>
    );
}

function ReviewOption({
    option,
    heading,
    canJudge,
    canOpen,
    busy,
    send,
    documentUrl,
}: {
    option: KycBatchOption;
    /** Its name over its items: off where the group holds only this one. */
    heading: boolean;
    canJudge: boolean;
    canOpen: boolean;
    busy: boolean;
    send: (verdicts: Verdict[], onDone?: () => void) => void;
    documentUrl: (documentId: string) => string;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-1 px-4 py-4 sm:px-5">
            {heading && (
                <div className="flex flex-wrap items-center justify-between gap-2 pb-1">
                    <h3 className="text-sm font-semibold">{option.name}</h3>
                    <span className="text-muted-foreground text-xs tabular-nums">
                        {t('kyc.batch_form.items', {
                            provided: option.provided,
                            total: option.total,
                        })}
                    </span>
                </div>
            )}

            <ul className="divide-border divide-y">
                {option.slots.map((slot) => (
                    <li key={slot.key} className="py-3 first:pt-1 last:pb-0">
                        <SlotReview
                            requirement={option.key}
                            context={option.name}
                            slot={slot}
                            canJudge={canJudge}
                            canOpen={canOpen}
                            busy={busy}
                            send={send}
                            documentUrl={documentUrl}
                        />
                    </li>
                ))}
            </ul>
        </div>
    );
}

function ValueView({
    requirement,
    slot,
    preview,
    typed,
}: {
    requirement: string;
    slot: string;
    preview: string;
    typed: boolean;
}) {
    const { t } = useTranslation();
    const access = useContext(RevealContext);
    const [value, setValue] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);

    const reveal = async () => {
        setBusy(true);
        setFailed(false);

        try {
            const response = await fetch(access.url(requirement, slot), {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('refused');
            }

            setValue((await response.json()).value as string);
        } catch {
            setFailed(true);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="flex flex-wrap items-center gap-2">
            <p className="text-sm tabular-nums" aria-live="polite">
                {value ?? preview}
            </p>

            {typed && access.allowed && (
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={busy}
                    onClick={() => (value === null ? reveal() : setValue(null))}
                >
                    {value === null
                        ? t('kyc.review_ui.show_value')
                        : t('kyc.review_ui.hide_value')}
                </Button>
            )}

            {failed && (
                <span role="alert" className="text-danger text-xs">
                    {t('kyc.review_ui.reveal_failed')}
                </span>
            )}
        </div>
    );
}

function SlotReview({
    requirement,
    context,
    slot,
    canJudge,
    canOpen,
    busy,
    send,
    documentUrl,
}: {
    requirement: string;
    /** The document it belongs to, for the viewer's heading. */
    context?: string;
    slot: KycBatchSlot;
    canJudge: boolean;
    canOpen: boolean;
    busy: boolean;
    send: (verdicts: Verdict[], onDone?: () => void) => void;
    documentUrl: (documentId: string) => string;
}) {
    const { t } = useTranslation();
    const withDetails = useContext(DetailsContext);
    const [showDetails, setShowDetails] = useState(false);
    const [expiresOn, setExpiresOn] = useState('');
    const [internalNote, setInternalNote] = useState('');
    const [viewing, setViewing] = useState(false);
    const current = slot.current;
    const details = withDetails
        ? {
              ...(expiresOn ? { expires_on: expiresOn } : {}),
              ...(internalNote.trim() ? { internal_note: internalNote } : {}),
          }
        : {};
    const tomorrow = new Date(Date.now() + 86_400_000)
        .toISOString()
        .slice(0, 10);
    const opens = current?.kind === 'file' && canOpen && current.document;

    return (
        <div className="space-y-2" data-test="kyc-review-item">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                {/* The document's mark, and the way into it: nothing is fetched until it is opened. */}
                {opens ? (
                    <button
                        type="button"
                        onClick={() => setViewing(true)}
                        className="bg-muted text-muted-foreground hover:text-foreground hover:border-brand/50 focus-visible:ring-ring grid size-11 shrink-0 place-items-center rounded-lg border transition-colors focus-visible:ring-2 focus-visible:outline-none"
                        aria-label={`${t('kyc.detail.view')}: ${slot.label}`}
                    >
                        {current.image ? (
                            <ImageIcon className="size-5" aria-hidden="true" />
                        ) : (
                            <FileText className="size-5" aria-hidden="true" />
                        )}
                    </button>
                ) : (
                    <span className="bg-muted text-muted-foreground grid size-11 shrink-0 place-items-center rounded-lg border">
                        {current?.kind === 'value' ? (
                            <Hash className="size-5" aria-hidden="true" />
                        ) : current?.kind === 'file' ? (
                            <Lock className="size-4" aria-hidden="true" />
                        ) : (
                            <FileText
                                className="size-5 opacity-50"
                                aria-hidden="true"
                            />
                        )}
                    </span>
                )}

                <div className="min-w-0 flex-1 basis-48">
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <p className="text-sm font-medium">{slot.label}</p>
                        {!slot.required && (
                            <span className="text-muted-foreground text-xs">
                                {t('kyc.batch_form.optional')}
                            </span>
                        )}
                        <VerdictPill current={current} />
                    </div>

                    {current === null ? (
                        <p className="text-muted-foreground text-xs">
                            {t('kyc.review_ui.nothing_given')}
                        </p>
                    ) : current.kind === 'file' ? (
                        <p className="text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-2 text-xs tabular-nums">
                            <span className="min-w-0 truncate">
                                {current.name}
                            </span>
                            {current.size_bytes !== null && (
                                <span>{formatSize(current.size_bytes)}</span>
                            )}
                            {current.live && (
                                <span className="inline-flex items-center gap-1">
                                    <Camera
                                        className="size-3"
                                        aria-hidden="true"
                                    />
                                    {t('kyc.batch_form.live_badge')}
                                </span>
                            )}
                            {!canOpen && (
                                <span className="inline-flex items-center gap-1">
                                    <Lock
                                        className="size-3"
                                        aria-hidden="true"
                                    />
                                    {t('kyc.detail.documents_hidden')}
                                </span>
                            )}
                        </p>
                    ) : (
                        <ValueView
                            requirement={requirement}
                            slot={slot.key}
                            preview={
                                current.value_preview ??
                                t('kyc.review_ui.declared')
                            }
                            typed={slot.evidence === 'value'}
                        />
                    )}
                </div>

                <div className="flex flex-wrap items-center gap-2 max-sm:w-full max-sm:*:flex-1">
                    {opens && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setViewing(true)}
                            data-test="kyc-review-view"
                        >
                            <Eye className="size-4" aria-hidden="true" />
                            {t('kyc.detail.view')}
                        </Button>
                    )}
                    {canJudge && current !== null && (
                        <VerdictButtons
                            requirement={requirement}
                            slot={slot}
                            busy={busy}
                            send={send}
                            details={details}
                        />
                    )}
                </div>
            </div>

            {current?.verdict === 'rejected' && current.note && (
                <p className="text-warning bg-warning-subtle rounded-md px-2.5 py-1.5 text-xs sm:ms-14">
                    {current.note}
                </p>
            )}

            {/* A Vendor's document can carry an expiry date and a staff note: asked
                for when wanted, not as two empty fields under every item. */}
            {withDetails &&
                canJudge &&
                current !== null &&
                (showDetails ? (
                    <div className="grid grid-cols-1 gap-2 sm:ms-14 sm:grid-cols-2">
                        <label className="grid gap-1 text-xs">
                            <span className="font-medium">
                                {t('supplier.documents.expires_on')}
                            </span>
                            <input
                                type="date"
                                min={tomorrow}
                                value={expiresOn}
                                onChange={(event) =>
                                    setExpiresOn(event.target.value)
                                }
                                className="border-input h-8 rounded-md border bg-transparent px-2 text-sm max-sm:h-9"
                            />
                        </label>
                        <label className="grid gap-1 text-xs">
                            <span className="font-medium">
                                {t('supplier.documents.internal_note')}
                            </span>
                            <input
                                type="text"
                                maxLength={1000}
                                value={internalNote}
                                onChange={(event) =>
                                    setInternalNote(event.target.value)
                                }
                                className="border-input h-8 rounded-md border bg-transparent px-2 text-sm max-sm:h-9"
                            />
                        </label>
                    </div>
                ) : (
                    <button
                        type="button"
                        onClick={() => setShowDetails(true)}
                        className="text-brand text-xs font-medium underline-offset-4 hover:underline sm:ms-14"
                        data-test="kyc-review-add-details"
                    >
                        {t('kyc.review_ui.add_details')}
                    </button>
                ))}

            {opens && (
                <DocumentViewer
                    open={viewing}
                    onClose={() => setViewing(false)}
                    title={slot.label}
                    context={context}
                    current={current}
                    url={documentUrl(current.document as string)}
                    footer={
                        canJudge ? (
                            <VerdictButtons
                                requirement={requirement}
                                slot={slot}
                                busy={busy}
                                send={send}
                                details={details}
                                onDone={() => setViewing(false)}
                            />
                        ) : null
                    }
                />
            )}
        </div>
    );
}

function VerdictPill({ current }: { current: KycBatchEvidence | null }) {
    const { t } = useTranslation();

    if (current === null) {
        return null;
    }

    return current.verdict === 'accepted' ? (
        <StatusPill tone="success" label={t('kyc.review_ui.accepted')} />
    ) : current.verdict === 'rejected' ? (
        <StatusPill tone="danger" label={t('kyc.review_ui.rejected')} />
    ) : (
        <StatusPill tone="warning" label={t('kyc.review_ui.pending')} />
    );
}

/**
 * Accept, or send back with the instruction the applicant will read: beside
 * each item, and again under the document in the viewer.
 */
function VerdictButtons({
    requirement,
    slot,
    busy,
    send,
    details,
    onDone,
}: {
    requirement: string;
    slot: KycBatchSlot;
    busy: boolean;
    send: (verdicts: Verdict[], onDone?: () => void) => void;
    details: Partial<Verdict>;
    onDone?: () => void;
}) {
    const { t } = useTranslation();
    const [rejecting, setRejecting] = useState(false);
    const [note, setNote] = useState('');
    const current = slot.current;
    const noteId = useId();

    if (current === null) {
        return null;
    }

    if (rejecting) {
        return (
            <div className="grid w-full gap-2" data-test="kyc-review-reject">
                <label htmlFor={noteId} className="text-xs font-medium">
                    {t('kyc.review_ui.note_label')}
                </label>
                <textarea
                    id={noteId}
                    rows={2}
                    maxLength={500}
                    value={note}
                    autoFocus
                    onChange={(event) => setNote(event.target.value)}
                    placeholder={t('kyc.review_ui.note_placeholder')}
                    className="border-input focus-visible:border-ring focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]"
                />
                <div className="flex gap-2">
                    <Button
                        type="button"
                        size="sm"
                        disabled={busy || note.trim() === ''}
                        onClick={() =>
                            send(
                                [
                                    {
                                        requirement,
                                        slot: slot.key,
                                        status: 'rejected',
                                        note,
                                        ...(details.internal_note
                                            ? {
                                                  internal_note:
                                                      details.internal_note,
                                              }
                                            : {}),
                                    },
                                ],
                                () => {
                                    setRejecting(false);
                                    setNote('');
                                    onDone?.();
                                },
                            )
                        }
                    >
                        {t('kyc.review_ui.confirm_reject')}
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => setRejecting(false)}
                    >
                        {t('kyc.review_ui.cancel')}
                    </Button>
                </div>
            </div>
        );
    }

    return (
        <>
            {current.verdict !== 'accepted' && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    className="hover:border-success/50 hover:text-success"
                    onClick={() =>
                        send(
                            [
                                {
                                    requirement,
                                    slot: slot.key,
                                    status: 'accepted',
                                    ...details,
                                },
                            ],
                            onDone,
                        )
                    }
                    data-test="kyc-review-accept"
                >
                    <Check className="size-4" aria-hidden="true" />
                    {t('kyc.review_ui.accept')}
                </Button>
            )}
            {current.verdict !== 'rejected' && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    className="hover:border-danger/50 hover:text-danger"
                    onClick={() => setRejecting(true)}
                    data-test="kyc-review-send-back"
                >
                    <X className="size-4" aria-hidden="true" />
                    {t('kyc.review_ui.reject')}
                </Button>
            )}
        </>
    );
}

/**
 * One document, opened on the page: the picture or the PDF, and the verdict
 * under it, so a reviewer goes from looking to deciding without a new tab.
 * The file is fetched only when this opens — through the same route as before,
 * which authorises and records each opening (§7.5).
 */
function DocumentViewer({
    open,
    onClose,
    title,
    context,
    current,
    url,
    footer,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    context?: string;
    current: KycBatchEvidence;
    url: string;
    footer: ReactNode;
}) {
    const { t } = useTranslation();
    const [loaded, setLoaded] = useState(false);

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    onClose();
                    setLoaded(false);
                }
            }}
        >
            <DialogContent
                className="flex max-h-[calc(100svh-2rem)] flex-col gap-3 sm:max-w-4xl"
                data-test="kyc-document-viewer"
            >
                <DialogHeader>
                    <DialogTitle className="flex flex-wrap items-center gap-2 pe-8">
                        {context ? `${context} · ${title}` : title}
                        <VerdictPill current={current} />
                    </DialogTitle>
                    <DialogDescription className="truncate">
                        {current.name}
                        {current.size_bytes !== null &&
                            ` · ${formatSize(current.size_bytes)}`}
                    </DialogDescription>
                </DialogHeader>

                <div className="bg-muted/40 relative grid min-h-64 flex-1 place-items-center overflow-auto rounded-lg border">
                    {!loaded && (
                        <Spinner className="text-muted-foreground absolute size-6" />
                    )}
                    {open &&
                        (current.image ? (
                            <img
                                src={url}
                                alt={title}
                                onLoad={() => setLoaded(true)}
                                className="max-h-[65svh] w-auto object-contain"
                            />
                        ) : (
                            <iframe
                                src={url}
                                title={title}
                                onLoad={() => setLoaded(true)}
                                className="h-[65svh] w-full rounded-lg"
                            />
                        ))}
                </div>

                <DialogFooter className="flex-wrap items-center gap-2 sm:justify-between">
                    <Button variant="ghost" size="sm" asChild>
                        <a href={url} target="_blank" rel="noreferrer">
                            <ExternalLink
                                className="size-4"
                                aria-hidden="true"
                            />
                            {t('kyc.review_ui.open_new_tab')}
                        </a>
                    </Button>
                    <div className="flex flex-wrap items-center gap-2 max-sm:w-full max-sm:*:flex-1">
                        {footer}
                    </div>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
