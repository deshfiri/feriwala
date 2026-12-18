import { Form, Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import AccountWithdrawalController from '@/actions/App/Http/Controllers/Admin/AccountWithdrawalController';
import BackLink from '@/components/back-link';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PayoutAccountDetails from '@/components/withdrawal/payout-account-details';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index } from '@/routes/admin/account-withdrawals';
import { confirm as confirmPassword } from '@/routes/password';
import ReasonTextarea from '@/components/forms/reason-textarea';
import type { ReasonContext } from '@/lib/reasons';

type Withdrawal = {
    id: string;
    reference: string;
    account_name: string;
    account_id: string;
    amount: Money;
    currency: string;
    status: string;
    status_label: string;
    status_tone: string;
    payout_snapshot: {
        type_label: string | null;
        label: string | null;
        masked_number: string | null;
        bank_name?: string | null;
        branch_name?: string | null;
        district?: string | null;
        routing_number?: string | null;
    };
    failure_reason: string | null;
    external_reference: string | null;
    decision_note: string | null;
    requested_at: string;
    decided_at: string | null;
    paid_at: string | null;
    history: {
        previous_status: string | null;
        new_status: string;
        reason: string | null;
        changed_by: string | null;
        changed_at: string;
    }[];
};

type Props = {
    withdrawal: Withdrawal;
    can: { decide: boolean; reject: boolean; release_payment: boolean };
    password_confirmed: boolean;
};

/**
 * One Client/Partner withdrawal, and its decision (§27, mirrors
 * `resources/js/pages/admin/supplier-withdrawals/show.tsx` for a different
 * owner).
 *
 * `markPaid` sits behind `RequirePassword` on the route; this screen shows
 * the form only once the password has actually been confirmed, exactly the
 * pattern the Supplier withdrawal screen already uses.
 */
export default function AdminAccountWithdrawalShow({
    withdrawal,
    can,
    password_confirmed: passwordConfirmed,
}: Props) {
    const { t, locale } = useTranslation();
    const [rejecting, setRejecting] = useState(false);
    const [failing, setFailing] = useState(false);

    // Money is about to move: the confirmation names which withdrawal and how much.
    const confirmDescription = (
        <>
            {t('common.confirm.description')}{' '}
            <span className="text-foreground font-medium">
                {withdrawal.reference} ·{' '}
                <MoneyAmount amount={withdrawal.amount} />
            </span>
        </>
    );

    return (
        <>
            <Head title={withdrawal.reference} />

            <PageContainer>
                <PageHeader
                    title={withdrawal.reference}
                    description={`${withdrawal.account_name} · ${withdrawal.payout_snapshot.type_label} · ${withdrawal.payout_snapshot.masked_number}`}
                    actions={
                        <>
                            <StatusPill
                                tone={withdrawal.status_tone as never}
                                label={withdrawal.status_label}
                            />
                            <Button variant="outline" size="sm" asChild>
                                <BackLink href={index()}>
                                    <ArrowLeft
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('withdrawal.admin.back')}
                                </BackLink>
                            </Button>
                        </>
                    }
                />

                <SectionCard title={t('withdrawal.admin.columns.amount')}>
                    <MoneyAmount amount={withdrawal.amount} size="large" />

                    <p className="text-muted-foreground mt-4 text-sm">
                        {t('withdrawal.admin.payout_destination')}:{' '}
                        {withdrawal.payout_snapshot.label} (
                        {withdrawal.payout_snapshot.masked_number})
                    </p>

                    {withdrawal.payout_snapshot.bank_name && (
                        <dl className="mt-4 grid gap-3 text-sm sm:grid-cols-3">
                            <div>
                                <dt className="text-muted-foreground text-xs">
                                    {t('withdrawal.admin.bank')}
                                </dt>
                                <dd>{withdrawal.payout_snapshot.bank_name}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground text-xs">
                                    {t('withdrawal.admin.branch')}
                                </dt>
                                <dd>
                                    {withdrawal.payout_snapshot.branch_name ??
                                        t('withdrawal.admin.not_available')}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground text-xs">
                                    {t('withdrawal.admin.district')}
                                </dt>
                                <dd>
                                    {withdrawal.payout_snapshot.district ??
                                        t('withdrawal.admin.not_available')}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground text-xs">
                                    {t('withdrawal.admin.routing_number')}
                                </dt>
                                <dd className="font-mono">
                                    {withdrawal.payout_snapshot
                                        .routing_number ??
                                        t('withdrawal.admin.not_available')}
                                </dd>
                            </div>
                        </dl>
                    )}

                    {can.release_payment &&
                        (withdrawal.status === 'approved' ||
                            withdrawal.status === 'processing') && (
                            <PayoutAccountDetails
                                url={AccountWithdrawalController.payoutDetails.url(
                                    withdrawal.id,
                                )}
                            />
                        )}

                    {withdrawal.external_reference && (
                        <p className="text-muted-foreground mt-2 text-xs">
                            {t('withdrawal.erp.external_reference')}:{' '}
                            <span className="font-mono">
                                {withdrawal.external_reference}
                            </span>
                        </p>
                    )}

                    {withdrawal.failure_reason && (
                        <p
                            className="text-warning-foreground mt-2 text-sm font-medium"
                            role="status"
                        >
                            {withdrawal.failure_reason}
                        </p>
                    )}
                </SectionCard>

                {(withdrawal.status === 'requested' ||
                    withdrawal.status === 'under_review' ||
                    withdrawal.status === 'approved' ||
                    withdrawal.status === 'processing') && (
                    <SectionCard title={t('withdrawal.admin.title')}>
                        {/* One under another and the full width on a
                            phone; a row from sm, as before. */}
                        <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                            {can.decide &&
                                (withdrawal.status === 'requested' ||
                                    withdrawal.status === 'under_review') && (
                                    <Form
                                        {...AccountWithdrawalController.approve.form(
                                            withdrawal.id,
                                        )}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing }) => (
                                            <ConfirmButton
                                                type="submit"
                                                disabled={processing}
                                                className="w-full sm:w-auto"
                                                confirm={{
                                                    description:
                                                        confirmDescription,
                                                    confirmLabel: t(
                                                        'withdrawal.admin.approve',
                                                    ),
                                                }}
                                            >
                                                {processing && <Spinner />}
                                                {t('withdrawal.admin.approve')}
                                            </ConfirmButton>
                                        )}
                                    </Form>
                                )}

                            {can.reject &&
                                (withdrawal.status === 'requested' ||
                                    withdrawal.status === 'under_review') && (
                                    <Button
                                        variant="outline"
                                        onClick={() => setRejecting(true)}
                                    >
                                        {t('withdrawal.admin.reject')}
                                    </Button>
                                )}

                            {can.decide && withdrawal.status === 'approved' && (
                                <Form
                                    {...AccountWithdrawalController.process.form(
                                        withdrawal.id,
                                    )}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <ConfirmButton
                                            type="submit"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                            confirm={{
                                                description: confirmDescription,
                                                confirmLabel: t(
                                                    'withdrawal.admin.process',
                                                ),
                                            }}
                                        >
                                            {processing && <Spinner />}
                                            {t('withdrawal.admin.process')}
                                        </ConfirmButton>
                                    )}
                                </Form>
                            )}

                            {can.release_payment &&
                                withdrawal.status === 'processing' &&
                                (passwordConfirmed ? (
                                    <MarkPaidForm
                                        withdrawalId={withdrawal.id}
                                        confirmDescription={confirmDescription}
                                    />
                                ) : (
                                    <Button variant="outline" asChild>
                                        <Link href={confirmPassword()}>
                                            {t(
                                                'withdrawal.admin.confirm_password',
                                            )}
                                        </Link>
                                    </Button>
                                ))}

                            {can.reject &&
                                withdrawal.status === 'processing' && (
                                    <Button
                                        variant="outline"
                                        onClick={() => setFailing(true)}
                                    >
                                        {t('withdrawal.admin.mark_failed')}
                                    </Button>
                                )}
                        </div>
                    </SectionCard>
                )}

                <SectionCard title={t('withdrawal.admin.history')}>
                    <ol className="divide-border divide-y text-sm">
                        {withdrawal.history.map((change, position) => (
                            <li
                                key={position}
                                className="py-2 first:pt-0 last:pb-0"
                            >
                                {/* The time under the change on a phone,
                                    so every entry reads the same way. */}
                                <div className="flex flex-col gap-0.5 sm:flex-row sm:flex-wrap sm:justify-between sm:gap-2">
                                    <span>
                                        {change.new_status} ·{' '}
                                        {change.changed_by ?? '—'}
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        {new Date(
                                            change.changed_at,
                                        ).toLocaleString(locale)}
                                    </span>
                                </div>
                                {change.reason && (
                                    <p className="text-muted-foreground">
                                        {change.reason}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ol>
                </SectionCard>
            </PageContainer>

            {rejecting && (
                <ReasonDialog
                    title={t('withdrawal.admin.reject')}
                    label={t('withdrawal.admin.reject_reason')}
                    context="withdrawal_reject"
                    action={AccountWithdrawalController.reject.form(
                        withdrawal.id,
                    )}
                    onClose={() => setRejecting(false)}
                />
            )}

            {failing && (
                <ReasonDialog
                    title={t('withdrawal.admin.mark_failed')}
                    label={t('withdrawal.admin.failed_reason')}
                    context="withdrawal_failed"
                    action={AccountWithdrawalController.markFailed.form(
                        withdrawal.id,
                    )}
                    onClose={() => setFailing(false)}
                />
            )}
        </>
    );
}

function MarkPaidForm({
    withdrawalId,
    confirmDescription,
}: {
    withdrawalId: string;
    confirmDescription: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <Form
            {...AccountWithdrawalController.markPaid.form(withdrawalId)}
            options={{ preserveScroll: true }}
            className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-end"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-1.5">
                        <Label htmlFor="external-reference">
                            {t('withdrawal.admin.external_reference')}
                        </Label>
                        <Input
                            id="external-reference"
                            name="external_reference"
                            required
                            maxLength={120}
                            className="h-9 w-full sm:w-56"
                        />
                        <InputError message={errors.external_reference} />
                    </div>
                    <ConfirmButton
                        type="submit"
                        disabled={processing}
                        confirm={{
                            description: confirmDescription,
                            confirmLabel: t('withdrawal.admin.mark_paid'),
                        }}
                    >
                        {processing && <Spinner />}
                        {t('withdrawal.admin.mark_paid')}
                    </ConfirmButton>
                </>
            )}
        </Form>
    );
}

function ReasonDialog({
    title,
    label,
    action,
    onClose,
    context,
}: {
    title: string;
    label: string;
    /** Which ready-made reasons fit this action (reject, or mark failed). */
    context: ReasonContext;
    action: ReturnType<typeof AccountWithdrawalController.reject.form>;
    onClose: () => void;
}) {
    const { t } = useTranslation();

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{label}</DialogDescription>
                </DialogHeader>

                <Form
                    {...action}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onClose()}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="reason">{label}</Label>
                                <ReasonTextarea
                                    context={context}
                                    id="reason"
                                    name="reason"
                                    rows={3}
                                    minLength={5}
                                    maxLength={500}
                                    required
                                    className="border-input bg-background w-full rounded-lg border px-3 py-2 text-sm"
                                />
                                <InputError message={errors.reason} />
                            </div>

                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={onClose}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                <Button
                                    type="submit"
                                    variant="destructive"
                                    disabled={processing}
                                >
                                    {processing && <Spinner />}
                                    {title}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

AdminAccountWithdrawalShow.layout = {
    breadcrumbs: [{ title: 'nav.account_withdrawals', href: index() }],
};
