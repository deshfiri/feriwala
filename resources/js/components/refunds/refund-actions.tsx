import { Form, Link } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import RefundController from '@/actions/App/Http/Controllers/Admin/RefundController';
import PaymentRefundController from '@/actions/App/Http/Controllers/Admin/PaymentRefundController';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import type { RefundDetail } from '@/components/refunds/types';
import SectionCard from '@/components/section-card';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { confirm as confirmPassword } from '@/routes/password';
import { edit as securitySettings } from '@/routes/security';

export type RefundAbilities = {
    approve: boolean;
    reject: boolean;
    /** A cancelled order's refund was refused, and can be asked for again. */
    reopen?: boolean;
    send: boolean;
    record: boolean;
};

export type RefundSecurity = {
    password_confirmed: boolean;
    two_factor: boolean;
};

/** Which refund, and how much: repeated in every question asked about it. */
function Subject({ refund }: { refund: RefundDetail }) {
    return (
        <span className="text-foreground font-medium">
            {[
                refund.order?.reference ?? refund.reference,
                refund.customer?.name,
            ]
                .filter(Boolean)
                .join(' · ')}{' '}
            · <MoneyAmount amount={refund.amount} />
        </span>
    );
}

/** Approve it or reject it (D75). Neither moves any money. */
export function DecideRefundCard({
    refund,
    can,
}: {
    refund: RefundDetail;
    can: RefundAbilities;
}) {
    const { t } = useTranslation();
    const [rejecting, setRejecting] = useState(false);

    return (
        <SectionCard
            title={t('refunds.sections.decide')}
            description={t(
                can.approve
                    ? 'refunds.decide.help'
                    : 'refunds.decide.withdraw_help',
            )}
        >
            <div className="flex flex-wrap items-start gap-2">
                {can.approve && (
                    <Form
                        {...RefundController.decide.form(refund.id)}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing, errors }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="decision"
                                    value="approve"
                                />
                                <ConfirmButton
                                    type="submit"
                                    disabled={processing}
                                    confirm={{
                                        title: t(
                                            'refunds.decide.approve_title',
                                        ),
                                        description: (
                                            <Subject refund={refund} />
                                        ),
                                        confirmLabel: t(
                                            'refunds.decide.approve',
                                        ),
                                    }}
                                >
                                    {processing && <Spinner />}
                                    {t('refunds.decide.approve')}
                                </ConfirmButton>
                                <InputError
                                    message={errors.note}
                                    className="mt-2"
                                />
                            </>
                        )}
                    </Form>
                )}
                {can.reject && (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => setRejecting(true)}
                    >
                        {t('refunds.decide.reject')}
                    </Button>
                )}
            </div>

            <Dialog open={rejecting} onOpenChange={setRejecting}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('refunds.decide.reject_title')}
                        </DialogTitle>
                        <DialogDescription>
                            <Subject refund={refund} />
                            <br />
                            {t('refunds.decide.reject_body')}
                        </DialogDescription>
                    </DialogHeader>
                    <Form
                        {...RefundController.decide.form(refund.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setRejecting(false)}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="decision"
                                    value={
                                        refund.status === 'requested'
                                            ? 'reject'
                                            : 'withdraw'
                                    }
                                />
                                <FormField
                                    label={t('refunds.decide.why')}
                                    error={errors.note}
                                    required
                                >
                                    {(field) => (
                                        <Textarea
                                            {...field}
                                            name="note"
                                            rows={3}
                                            minLength={10}
                                            maxLength={1000}
                                            required
                                        />
                                    )}
                                </FormField>
                                <DialogFooter>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setRejecting(false)}
                                    >
                                        {t('common.actions.cancel')}
                                    </Button>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        disabled={processing}
                                    >
                                        {processing && <Spinner />}
                                        {t('refunds.decide.reject')}
                                    </Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
        </SectionCard>
    );
}

/** A cancelled order's refund was refused, but is owed after all (D75). */
export function ReopenRefundCard({ refund }: { refund: RefundDetail }) {
    const { t } = useTranslation();

    return (
        <SectionCard
            title={t('refunds.reopen.title')}
            description={t('refunds.reopen.help')}
        >
            <Form {...RefundController.reopen.form(refund.id)}>
                {({ processing }) => (
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={processing}
                    >
                        {processing && <Spinner />}
                        {t('refunds.reopen.button')}
                    </Button>
                )}
            </Form>
        </SectionCard>
    );
}

/**
 * Give the money back (D75): sent by the gateway or the wallet that took it, or
 * given back by hand where the gateway cannot be told to, and then recorded.
 */
export function GiveBackCard({
    refund,
    can,
    security,
}: {
    refund: RefundDetail;
    can: RefundAbilities;
    security: RefundSecurity;
}) {
    const { t } = useTranslation();
    const [recording, setRecording] = useState(false);
    const method = refund.payment.method ?? t('refunds.fields.payment');

    const wrap = (children: ReactNode) => (
        <SectionCard title={t('refunds.sections.give_back')}>
            <div className="space-y-4 text-sm">
                {refund.status === 'failed' && refund.failure_reason && (
                    <Notice tone="danger" inset>
                        {t('refunds.send.failed', {
                            reason: refund.failure_reason,
                        })}
                    </Notice>
                )}
                {children}
            </div>
        </SectionCard>
    );

    if (refund.in_flight) {
        return wrap(<p>{t('refunds.send.in_flight', { method })}</p>);
    }

    if (!can.send && !can.record) {
        return null;
    }

    // Both are asked before anything is typed, so nothing typed is lost.
    if (!security.two_factor) {
        return wrap(
            <>
                <p>{t('refunds.security.two_factor')}</p>
                <Button variant="outline" size="sm" asChild>
                    <Link href={securitySettings()}>
                        {t('refunds.security.two_factor_button')}
                    </Link>
                </Button>
            </>,
        );
    }

    if (!security.password_confirmed) {
        return wrap(
            <>
                <p>{t('refunds.security.password')}</p>
                <Button variant="outline" size="sm" asChild>
                    <Link href={confirmPassword()}>
                        {t('refunds.security.password_button')}
                    </Link>
                </Button>
            </>,
        );
    }

    return wrap(
        <>
            {can.send && (
                <Form
                    {...PaymentRefundController.store.form(refund.id)}
                    options={{ preserveScroll: true }}
                    className="space-y-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <p className="text-muted-foreground">
                                {refund.unanswered
                                    ? t('refunds.send.unanswered')
                                    : refund.to_wallet
                                      ? t('refunds.send.wallet_help')
                                      : t('refunds.send.help', { method })}
                            </p>
                            <input type="hidden" name="confirm" value="1" />
                            <ConfirmButton
                                type="submit"
                                disabled={processing}
                                confirm={{
                                    title: t('refunds.send.title'),
                                    description: <Subject refund={refund} />,
                                    confirmLabel: t('refunds.send.button'),
                                }}
                            >
                                {processing && <Spinner />}
                                {t('refunds.send.button')}
                            </ConfirmButton>
                            <InputError message={errors.confirm} />
                        </>
                    )}
                </Form>
            )}

            {can.record && (
                <div className="space-y-3">
                    <p className="text-muted-foreground">
                        {can.send
                            ? t('refunds.record.help_failed')
                            : t('refunds.record.help', { method })}
                    </p>
                    <Button
                        type="button"
                        variant={can.send ? 'outline' : 'default'}
                        onClick={() => setRecording(true)}
                    >
                        {t('refunds.record.button')}
                    </Button>
                </div>
            )}

            <Dialog open={recording} onOpenChange={setRecording}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('refunds.record.title')}</DialogTitle>
                        <DialogDescription>
                            <Subject refund={refund} />
                            <br />
                            {t('refunds.record.body')}
                        </DialogDescription>
                    </DialogHeader>
                    <Form
                        {...RefundController.record.form(refund.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setRecording(false)}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormField
                                    label={t('refunds.record.how')}
                                    description={t('refunds.record.how_hint')}
                                    error={errors.how}
                                    required
                                >
                                    {(field) => (
                                        <Textarea
                                            {...field}
                                            name="how"
                                            rows={3}
                                            minLength={10}
                                            maxLength={1000}
                                            required
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('refunds.record.reference')}
                                    error={errors.reference}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="reference"
                                            maxLength={190}
                                        />
                                    )}
                                </FormField>
                                <DialogFooter>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setRecording(false)}
                                    >
                                        {t('common.actions.cancel')}
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {processing && <Spinner />}
                                        {t('refunds.record.button')}
                                    </Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
        </>,
    );
}
