import { RestrictedPage } from '@/components/restrictions/restricted-state';
import type { RestrictedPageProp } from '@/lib/restrictions';
import type { ComponentProps } from 'react';
import { Form, Head, Link } from '@inertiajs/react';
import WithdrawalController from '@/actions/App/Http/Controllers/Supplier/WithdrawalController';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index as payoutMethods } from '@/routes/supplier/payout-methods';
import { index } from '@/routes/supplier/withdrawals';

type Method = {
    id: string;
    label: string;
    type_label: string;
    masked_number: string;
    is_default: boolean;
};

type Props = {
    available_balance: Money;
    minimum: Money;
    maximum: Money | null;
    currency: string;
    methods: Method[];
    idempotency_key: string;
};

/**
 * A Supplier's own withdrawal request (D25, P13-24).
 *
 * The server remains authoritative for balance, limits and eligibility — the
 * figures shown here are informational, and `RequestSupplierWithdrawal`
 * re-checks all of them fresh, under a row lock, at submit time. The hidden
 * `idempotency_key` is generated once when this page loads and stays the
 * same across a retried submission of this form, so a double-click or a
 * network retry lands on the server's own idempotency guard rather than
 * creating a second request — the button is also disabled while the request
 * is in flight, as a first line of defence.
 */
function SupplierWithdrawalCreatePage({
    available_balance: availableBalance,
    minimum,
    maximum,
    methods,
    idempotency_key: idempotencyKey,
}: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('supplier.withdrawals.request')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('supplier.withdrawals.request')}
                    description={t('supplier.withdrawals.description')}
                    back={{
                        href: index(),
                        label: t('supplier.nav.withdrawals'),
                    }}
                />

                <SectionCard
                    title={t('supplier.withdrawals.available_balance')}
                >
                    <MoneyAmount
                        amount={availableBalance}
                        size="large"
                        direction="credit"
                    />
                    <p className="text-muted-foreground mt-2 text-xs">
                        {t('supplier.withdrawals.minimum')}:{' '}
                        <MoneyAmount amount={minimum} size="small" />
                        {' · '}
                        {t('supplier.withdrawals.maximum')}:{' '}
                        {maximum ? (
                            <MoneyAmount amount={maximum} size="small" />
                        ) : (
                            t('supplier.withdrawals.no_maximum')
                        )}
                    </p>
                </SectionCard>

                {methods.length === 0 ? (
                    <SectionCard
                        title={t('supplier.withdrawals.select_method')}
                    >
                        <p className="text-muted-foreground text-sm">
                            {t('supplier.withdrawals.no_methods')}
                        </p>
                        <Button
                            size="sm"
                            className="mt-3 w-full sm:w-auto"
                            asChild
                        >
                            <Link href={payoutMethods()}>
                                {t('supplier.withdrawals.add_method')}
                            </Link>
                        </Button>
                    </SectionCard>
                ) : (
                    <SectionCard title={t('supplier.withdrawals.request')}>
                        <Form
                            {...WithdrawalController.store.form()}
                            options={{ preserveScroll: true }}
                            className="space-y-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="idempotency_key"
                                        value={idempotencyKey}
                                    />

                                    <div className="grid gap-2">
                                        <Label htmlFor="withdrawal-method">
                                            {t(
                                                'supplier.withdrawals.payout_method',
                                            )}
                                        </Label>
                                        <NativeSelect
                                            id="withdrawal-method"
                                            name="payout_method_id"
                                            required
                                            defaultValue={
                                                methods.find(
                                                    (method) =>
                                                        method.is_default,
                                                )?.id ?? methods[0]?.id
                                            }
                                        >
                                            {methods.map((method) => (
                                                <option
                                                    key={method.id}
                                                    value={method.id}
                                                >
                                                    {method.label} (
                                                    {method.type_label} ·{' '}
                                                    {method.masked_number})
                                                </option>
                                            ))}
                                        </NativeSelect>
                                        <InputError
                                            message={errors.payout_method_id}
                                        />
                                    </div>

                                    <MoneyInput
                                        id="withdrawal-amount"
                                        name="amount"
                                        label={t('supplier.withdrawals.amount')}
                                        required
                                        error={errors.amount}
                                    />

                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        className="w-full sm:w-auto"
                                    >
                                        {processing && <Spinner />}
                                        {t('supplier.withdrawals.submit')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}

/**
 * Restricted by staff (D137), the page holds only the locked state, under its
 * own heading; none of its data was sent.
 */
export default function SupplierWithdrawalCreate(
    props: ComponentProps<typeof SupplierWithdrawalCreatePage> & {
        restricted?: RestrictedPageProp;
    },
) {
    const { t } = useTranslation();

    if (props.restricted) {
        return (
            <RestrictedPage
                title={t('supplier.withdrawals.request')}
                restriction={props.restricted}
            />
        );
    }

    return <SupplierWithdrawalCreatePage {...props} />;
}
