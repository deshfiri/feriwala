import type { UrlMethodPair } from '@inertiajs/core';
import { login } from '@/routes';
import { login as adminLogin } from '@/routes/admin';
import { store as adminStore } from '@/routes/admin/login';
import {
    login as adminPasskey,
    loginOptions as adminPasskeyOptions,
} from '@/routes/admin/passkey';
import { request as adminRequest } from '@/routes/admin/password';
import { store } from '@/routes/login';
import {
    confirm as confirmPasskey,
    confirmOptions as confirmPasskeyOptions,
    login as passkey,
    loginOptions as passkeyOptions,
} from '@/routes/passkey';
import { email, request, update } from '@/routes/password';
import { store as confirm } from '@/routes/password/confirm';
import { login as supplierLogin } from '@/routes/supplier';
import { store as supplierStore } from '@/routes/supplier/login';
import {
    confirm as supplierConfirmPasskey,
    confirmOptions as supplierConfirmPasskeyOptions,
    login as supplierPasskey,
    loginOptions as supplierPasskeyOptions,
} from '@/routes/supplier/passkey';
import {
    email as supplierEmail,
    request as supplierRequest,
    update as supplierUpdate,
} from '@/routes/supplier/password';
import { store as supplierConfirm } from '@/routes/supplier/password/confirm';

/**
 * Whose sign-in pages these are, and where each one leads. All three panels show
 * the same screens; besides these addresses only the name at the top of the
 * sign-in page, its last line and what its email box accepts differ.
 */
export type SignInPortal = 'partner' | 'admin' | 'supplier';

type FormTarget = { action: string; method: 'post' };
type PasskeyTargets = { options: UrlMethodPair; submit: UrlMethodPair };

type PortalPages = {
    login: () => UrlMethodPair;
    submit: () => FormTarget;
    passkey: PasskeyTargets;
    forgotPassword: () => UrlMethodPair;
    sendResetLink: () => FormTarget;
    resetPassword: () => FormTarget;
    confirmPassword: () => FormTarget;
    confirmPasskey: PasskeyTargets;
};

// Partners and staff are in one table, so these are one address for both.
const shared = {
    sendResetLink: () => email.form(),
    resetPassword: () => update.form(),
    confirmPassword: () => confirm.form(),
    confirmPasskey: {
        options: confirmPasskeyOptions(),
        submit: confirmPasskey(),
    },
};

export const signInPortals: Record<SignInPortal, PortalPages> = {
    partner: {
        ...shared,
        login: () => login(),
        submit: () => store.form(),
        passkey: { options: passkeyOptions(), submit: passkey() },
        forgotPassword: () => request(),
    },
    admin: {
        ...shared,
        login: () => adminLogin(),
        submit: () => adminStore.form(),
        passkey: { options: adminPasskeyOptions(), submit: adminPasskey() },
        forgotPassword: () => adminRequest(),
    },
    supplier: {
        login: () => supplierLogin(),
        submit: () => supplierStore.form(),
        passkey: {
            options: supplierPasskeyOptions(),
            submit: supplierPasskey(),
        },
        forgotPassword: () => supplierRequest(),
        sendResetLink: () => supplierEmail.form(),
        resetPassword: () => supplierUpdate.form(),
        confirmPassword: () => supplierConfirm.form(),
        confirmPasskey: {
            options: supplierConfirmPasskeyOptions(),
            submit: supplierConfirmPasskey(),
        },
    },
};
