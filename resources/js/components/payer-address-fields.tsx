import AreaPicker, {
    type AddressPlace,
} from '@/components/address-book/area-picker';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { areas, districts } from '@/routes/locations';

const districtsUrl = districts.url();
const areasUrl = (district: string) => areas.url({ query: { district } });

/** What the server shows of the address on file. */
export type PayerAddressCurrent = {
    line_1?: string | null;
    area_id?: string | null;
    area?: string | null;
    district?: string | null;
};

/** What the server says about the payer's address: which methods need one, and what is on file. */
export type PayerAddress = {
    gateways: string[];
    current: PayerAddressCurrent;
    /** Where the address on file is, for District → Area to open on. */
    place?: AddressPlace | null;
};

/**
 * The billing address every online payment is made with, asked for on a
 * payment screen only while the account has no complete one on file — then
 * kept as the account owner's billing address and never asked again. Submitted
 * as `address[...]`.
 */
export default function PayerAddressFields({
    payerAddress,
    gateway,
    errors,
}: {
    payerAddress: PayerAddress | null | undefined;
    gateway: string;
    errors: Partial<Record<string, string>>;
}) {
    const { t } = useTranslation();

    if (!payerAddress?.gateways.includes(gateway)) {
        return null;
    }

    return (
        <fieldset className="space-y-3" data-test="payer-address">
            <legend className="text-sm font-medium">
                {t('onboarding.checkout.address.heading')}
            </legend>
            <p className="text-muted-foreground text-xs">
                {t('onboarding.checkout.address.description')}
            </p>

            <PayerAddressInputs
                current={payerAddress.current}
                place={payerAddress.place}
                errors={errors}
            />
        </fieldset>
    );
}

/**
 * The address inputs alone, for a screen that always shows them (Settings →
 * Billing address): Banij's usual street, then District → Area. The division,
 * postcode and country come from the area on the server; none is asked for.
 */
export function PayerAddressInputs({
    current,
    place,
    errors,
    disabled = false,
}: {
    current: PayerAddressCurrent;
    place?: AddressPlace | null;
    errors: Partial<Record<string, string>>;
    disabled?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <>
            <div className="space-y-1.5">
                <Label htmlFor="payer-address-line_1">
                    {t('onboarding.checkout.address.line_1')}
                </Label>
                <Input
                    id="payer-address-line_1"
                    name="address[line_1]"
                    defaultValue={current.line_1 ?? ''}
                    autoComplete="street-address"
                    required
                    disabled={disabled}
                    maxLength={255}
                    placeholder={t('address.banij.detailed_placeholder')}
                />
                <InputError message={errors['address.line_1']} />
            </div>

            <fieldset disabled={disabled} className="min-w-0">
                <AreaPicker
                    idPrefix="payer-address"
                    name="address[area_id]"
                    initial={place ?? null}
                    error={errors['address.area_id']}
                    districtsUrl={districtsUrl}
                    areasUrl={areasUrl}
                />
            </fieldset>
        </>
    );
}
