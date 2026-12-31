import { Form } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import Textarea from '@/components/forms/textarea';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { RouteFormDefinition } from '@/wayfinder';

export type SignatureProfile = {
    full_name: string;
    designation: string;
    department: string;
    custom_signature: string;
};

export type SignatureParts = {
    regards: string;
    team: string;
    company: string;
};

/**
 * How a signature will be signed, worked out the way the server does
 * (App\Domain\SupportTicket\SupportSignatures): the agent's own text, else
 * their filled-in lines, else the company signature.
 */
export function composeSignature(
    profile: SignatureProfile,
    parts: SignatureParts,
    accountName: string,
): string {
    const custom = profile.custom_signature.trim();

    if (custom !== '') {
        return custom;
    }

    const name = profile.full_name.trim();
    const designation = profile.designation.trim();
    const department = profile.department.trim();

    if (name === '' && designation === '' && department === '') {
        return parts.company;
    }

    return [
        parts.regards,
        name || accountName,
        designation,
        department,
        parts.team,
    ]
        .filter((line) => line !== '')
        .join('\n');
}

export function SignaturePreview({
    signature,
    label,
}: {
    signature: string;
    label: string;
}) {
    return (
        <div className="bg-muted/40 grid gap-1 rounded-lg border p-4">
            <span className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                {label}
            </span>
            <p className="text-sm leading-relaxed whitespace-pre-line">
                {signature}
            </p>
        </div>
    );
}

/**
 * The fields of one agent's signature, with what it will look like beside
 * them. Used by the agent for their own and by whoever manages support
 * settings for anyone's.
 */
export default function SignatureForm({
    form,
    profile,
    parts,
    accountName,
    onSaved,
    onCancel,
}: {
    form: RouteFormDefinition<'put'> | RouteFormDefinition<'post'>;
    profile: SignatureProfile;
    parts: SignatureParts;
    accountName: string;
    onSaved?: () => void;
    onCancel?: () => void;
}) {
    const { t } = useTranslation();
    const [draft, setDraft] = useState<SignatureProfile>(profile);

    const field = (key: keyof SignatureProfile) => ({
        name: key,
        value: draft[key],
        onChange: (
            event: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>,
        ) => setDraft((current) => ({ ...current, [key]: event.target.value })),
    });

    return (
        <Form
            {...form}
            options={{ preserveScroll: true }}
            onSuccess={() => onSaved?.()}
            className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,18rem)]"
        >
            {({ errors, processing }) => (
                <>
                    <div className="grid gap-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5 sm:col-span-2">
                                <Label htmlFor="signature-full-name">
                                    {t('support.signatures.full_name')}
                                </Label>
                                <Input
                                    id="signature-full-name"
                                    maxLength={120}
                                    placeholder={accountName}
                                    autoComplete="name"
                                    {...field('full_name')}
                                />
                                <InputError message={errors.full_name} />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label htmlFor="signature-designation">
                                    {t('support.signatures.designation')}
                                </Label>
                                <Input
                                    id="signature-designation"
                                    maxLength={120}
                                    placeholder={t(
                                        'support.signatures.designation_placeholder',
                                    )}
                                    {...field('designation')}
                                />
                                <InputError message={errors.designation} />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label htmlFor="signature-department">
                                    {t('support.signatures.department')}
                                </Label>
                                <Input
                                    id="signature-department"
                                    maxLength={120}
                                    placeholder={t(
                                        'support.signatures.department_placeholder',
                                    )}
                                    {...field('department')}
                                />
                                <InputError message={errors.department} />
                            </div>
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="signature-custom">
                                {t('support.signatures.custom')}
                            </Label>
                            <Textarea
                                id="signature-custom"
                                rows={4}
                                maxLength={1000}
                                placeholder={t('placeholder.signature')}
                                {...field('custom_signature')}
                            />
                            <p className="text-muted-foreground text-xs">
                                {t('support.signatures.custom_help')}
                            </p>
                            <InputError message={errors.custom_signature} />
                        </div>
                        {/* On a phone the buttons share the form's width. */}
                        <div className="flex flex-wrap gap-2 max-sm:*:flex-1">
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                {t('support.signatures.save')}
                            </Button>
                            {onCancel && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={onCancel}
                                >
                                    {t('support.signatures.cancel')}
                                </Button>
                            )}
                        </div>
                    </div>
                    <SignaturePreview
                        label={t('support.signatures.preview')}
                        signature={composeSignature(draft, parts, accountName)}
                    />
                </>
            )}
        </Form>
    );
}
