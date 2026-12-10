import { Form, Head, Link } from '@inertiajs/react';
import { Copy, KeyRound, RefreshCw } from 'lucide-react';
import { useRef, useState } from 'react';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import FormField from '@/components/forms/form-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SubmitButton from '@/components/forms/submit-button';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import SupplierProfileFields from '@/components/suppliers/supplier-profile-fields';
import type { SupplierFormOptions } from '@/components/suppliers/supplier-profile-fields';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { index as suppliersIndex } from '@/routes/admin/suppliers';

type Props = SupplierFormOptions & {
    draft: {
        id: string;
        data: Record<string, string | null>;
        updated_at: string;
        updated_by: string | null;
    } | null;
};

/** Letters and digits that cannot be misread, plus symbols. */
const ALPHABET =
    'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*';

const KINDS = [
    'ABCDEFGHJKLMNPQRSTUVWXYZ',
    'abcdefghijkmnopqrstuvwxyz',
    '23456789',
    '!@#$%^&*',
];

/**
 * A strong password made in the browser from its secure random source. The
 * server receives it like a typed one and never shows it back.
 */
export function generatePassword(length = 16): string {
    const random = (max: number) => {
        const value = new Uint32Array(1);
        crypto.getRandomValues(value);

        return value[0] % max;
    };

    const chars = Array.from(
        { length },
        () => ALPHABET[random(ALPHABET.length)],
    );

    // One of each kind, so every password rule is met.
    KINDS.forEach((set, i) => {
        chars[i] = set[random(set.length)];
    });

    // Then shuffled, so the kinds are not always in front.
    for (let i = chars.length - 1; i > 0; i--) {
        const j = random(i + 1);
        [chars[i], chars[j]] = [chars[j], chars[i]];
    }

    return chars.join('');
}

/**
 * Staff opening a Supplier account. Suppliers cannot register themselves:
 * this is the only way an account is created. The account starts pending
 * contact verification; nothing here verifies, passes KYC or activates it.
 *
 * What is typed can be kept as a draft and finished later. A draft never
 * holds a password.
 */
export default function CreateSupplier({
    dialling_codes,
    countries,
    business_types,
    draft,
}: Props) {
    const { t, locale } = useTranslation();
    const [mode, setMode] = useState<'set' | 'link'>('set');
    const [password, setPassword] = useState('');
    const [shown, setShown] = useState(false);
    const [copied, setCopied] = useState(false);
    // Read when the form is sent; a ref, so the button that sent it decides.
    const asDraft = useRef(false);

    const generate = () => {
        setPassword(generatePassword());
        setShown(true);
        setCopied(false);
    };

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(password);
            setCopied(true);
        } catch {
            setCopied(false);
        }
    };

    return (
        <>
            <Head title={t('supplier.onboarding.create_title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('supplier.onboarding.create_title')}
                    description={t('supplier.onboarding.create_description')}
                    actions={
                        <Button asChild variant="outline">
                            <Link href={suppliersIndex()}>
                                {t('supplier.admin.suppliers.back')}
                            </Link>
                        </Button>
                    }
                />

                {draft && (
                    <p className="text-muted-foreground mb-4 rounded-md border border-dashed px-3 py-2 text-sm">
                        {t('supplier.onboarding.draft_from', {
                            date: new Date(draft.updated_at).toLocaleString(
                                locale,
                            ),
                            name: draft.updated_by ?? '—',
                        })}
                    </p>
                )}

                <Form
                    {...ManagedSupplierController.store.form()}
                    className="space-y-6"
                    transform={(data) => ({
                        ...data,
                        save_as_draft: asDraft.current ? 1 : 0,
                        draft: draft?.id ?? '',
                        // A draft never keeps a password.
                        ...(asDraft.current
                            ? { password: '', password_confirmation: '' }
                            : {}),
                    })}
                >
                    {({ processing, errors }) => (
                        <>
                            <SectionCard
                                title={t(
                                    'supplier.onboarding.sections.details',
                                )}
                            >
                                <SupplierProfileFields
                                    options={{
                                        dialling_codes,
                                        countries,
                                        business_types,
                                    }}
                                    values={draft?.data ?? {}}
                                    errors={errors}
                                />
                            </SectionCard>

                            <SectionCard
                                title={t(
                                    'supplier.onboarding.sections.credentials',
                                )}
                                description={t(
                                    'supplier.onboarding.credentials_help',
                                )}
                            >
                                <div className="space-y-4">
                                    <input
                                        type="hidden"
                                        name="password_mode"
                                        value={mode}
                                    />
                                    <div
                                        className="grid gap-2 sm:grid-cols-2"
                                        role="radiogroup"
                                    >
                                        {(['set', 'link'] as const).map(
                                            (option) => (
                                                <button
                                                    key={option}
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={
                                                        mode === option
                                                    }
                                                    onClick={() =>
                                                        setMode(option)
                                                    }
                                                    className={`rounded-lg border p-3 text-left text-sm transition ${
                                                        mode === option
                                                            ? 'border-brand bg-brand/5 ring-brand/30 ring-2'
                                                            : 'hover:bg-muted/50'
                                                    }`}
                                                >
                                                    <span className="font-medium">
                                                        {t(
                                                            `supplier.onboarding.password_modes.${option}`,
                                                        )}
                                                    </span>
                                                    <span className="text-muted-foreground mt-1 block text-xs">
                                                        {t(
                                                            `supplier.onboarding.password_modes.${option}_help`,
                                                        )}
                                                    </span>
                                                </button>
                                            ),
                                        )}
                                    </div>

                                    {mode === 'set' && (
                                        <div className="space-y-3">
                                            <div className="grid gap-3 sm:grid-cols-2">
                                                <FormField
                                                    label={t(
                                                        'managed_accounts.fields.password',
                                                    )}
                                                    error={errors.password}
                                                    required
                                                >
                                                    {(field) => (
                                                        <Input
                                                            {...field}
                                                            type={
                                                                shown
                                                                    ? 'text'
                                                                    : 'password'
                                                            }
                                                            name="password"
                                                            value={password}
                                                            onChange={(e) => {
                                                                setPassword(
                                                                    e.target
                                                                        .value,
                                                                );
                                                                setCopied(
                                                                    false,
                                                                );
                                                            }}
                                                            autoComplete="new-password"
                                                            className="font-mono"
                                                            required
                                                        />
                                                    )}
                                                </FormField>
                                                <FormField
                                                    label={t(
                                                        'managed_accounts.fields.password_confirmation',
                                                    )}
                                                    required
                                                >
                                                    {(field) => (
                                                        <Input
                                                            {...field}
                                                            type={
                                                                shown
                                                                    ? 'text'
                                                                    : 'password'
                                                            }
                                                            name="password_confirmation"
                                                            autoComplete="new-password"
                                                            className="font-mono"
                                                            required
                                                            key={
                                                                shown
                                                                    ? password
                                                                    : 'typed'
                                                            }
                                                            defaultValue={
                                                                shown
                                                                    ? password
                                                                    : undefined
                                                            }
                                                        />
                                                    )}
                                                </FormField>
                                            </div>
                                            <div className="flex flex-wrap gap-2">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={generate}
                                                    data-test="generate-password"
                                                >
                                                    {password ? (
                                                        <RefreshCw aria-hidden="true" />
                                                    ) : (
                                                        <KeyRound aria-hidden="true" />
                                                    )}
                                                    {t(
                                                        'supplier.onboarding.generate_password',
                                                    )}
                                                </Button>
                                                {password && (
                                                    <>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() =>
                                                                setShown(
                                                                    (s) => !s,
                                                                )
                                                            }
                                                        >
                                                            {shown
                                                                ? t(
                                                                      'supplier.onboarding.hide_password',
                                                                  )
                                                                : t(
                                                                      'supplier.onboarding.show_password',
                                                                  )}
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() =>
                                                                void copy()
                                                            }
                                                        >
                                                            <Copy aria-hidden="true" />
                                                            {copied
                                                                ? t(
                                                                      'supplier.onboarding.copied',
                                                                  )
                                                                : t(
                                                                      'supplier.onboarding.copy',
                                                                  )}
                                                        </Button>
                                                    </>
                                                )}
                                            </div>
                                            <label className="flex items-center gap-2 text-sm">
                                                <input
                                                    type="hidden"
                                                    name="must_change_password"
                                                    value="0"
                                                />
                                                <input
                                                    type="checkbox"
                                                    name="must_change_password"
                                                    value="1"
                                                    defaultChecked
                                                />
                                                {t(
                                                    'supplier.onboarding.must_change_password',
                                                )}
                                            </label>
                                            <p className="text-muted-foreground text-xs">
                                                {t(
                                                    'supplier.onboarding.password_never_sent',
                                                )}
                                            </p>
                                        </div>
                                    )}

                                    <p className="text-muted-foreground text-xs">
                                        {t('supplier.onboarding.login_with')}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        {t('supplier.onboarding.starts_as')}
                                    </p>
                                </div>
                            </SectionCard>

                            <SectionCard>
                                <div className="space-y-4">
                                    <FormField
                                        label={t(
                                            'managed_accounts.fields.reason',
                                        )}
                                        description={t(
                                            'managed_accounts.fields.reason_help',
                                        )}
                                        error={errors.reason}
                                        required
                                    >
                                        {(field) => (
                                            <ReasonTextarea
                                                context="supplier_create"
                                                {...field}
                                                name="reason"
                                                defaultValue={
                                                    draft?.data.reason ?? ''
                                                }
                                                required
                                            />
                                        )}
                                    </FormField>

                                    <div className="flex flex-wrap justify-end gap-2">
                                        <SubmitButton
                                            processing={processing}
                                            variant="outline"
                                            formNoValidate
                                            onClick={() => {
                                                asDraft.current = true;
                                            }}
                                            data-test="save-supplier-draft"
                                        >
                                            {t(
                                                'supplier.onboarding.save_draft',
                                            )}
                                        </SubmitButton>
                                        <SubmitButton
                                            processing={processing}
                                            onClick={() => {
                                                asDraft.current = false;
                                            }}
                                            data-test="create-supplier"
                                        >
                                            {t('supplier.onboarding.create')}
                                        </SubmitButton>
                                    </div>
                                </div>
                            </SectionCard>
                        </>
                    )}
                </Form>
            </PageContainer>
        </>
    );
}
