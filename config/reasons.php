<?php

/*
|--------------------------------------------------------------------------
| Where a reason is required
|--------------------------------------------------------------------------
|
| A reason is asked for only where it is a security matter. Everywhere else it
| is optional, and {@see \App\Http\Middleware\DefaultReasonUnlessSecurity}
| supplies "No reason given." when it is left out, so the audit trail and the
| code that stores a reason are unchanged.
|
| Both lists are route-name patterns (`Str::is`). A route is defaulted when it
| matches `default_for` and does not match `required_for`.
|
*/

return [
    // Staff screens, and the two partner forms with a free-text reason.
    'default_for' => [
        'admin.*',
        'subscription.cancel',
        'websites.integration.*',
    ],

    // Security: who can do what, sign-in access, account and Supplier
    // suspension, verification done by hand, and money moved or corrected by
    // hand. These keep demanding a reason.
    'required_for' => [
        // Every order revision says why it was made (D38).
        'admin.orders.revisions.*',
        // Sending an application back for correction no longer demands a
        // reason (Project Owner, 2026-12-18): approving, rejecting and sending
        // back fill one in, as everywhere else.
        'admin.roles.*',
        'admin.permissions.*',
        'admin.staff.*',
        'admin.identities.*',
        'admin.accounts.suspend',
        'admin.accounts.suspension.update',
        'admin.activations.suspend',
        'admin.accounts.reactivate',
        // Closing an account, and opening a closed one again (D148).
        'admin.accounts.close',
        'admin.accounts.reopen',
        'admin.suppliers.deactivation.*',
        'admin.suppliers.reopening.*',
        'admin.suppliers.suspension.*',
        'admin.suppliers.reactivation.*',
        // Stopping single features, changing or ending that (D137).
        'admin.accounts.restrictions.*',
        'admin.suppliers.restrictions.*',
        'admin.accounts.verify-contact',
        'admin.suppliers.verify-contact',

        // Verifies contacts, approves KYC and waives the activation payment in
        // one decision: the reason is the only record of why.
        'admin.accounts.complete-manually',
        'admin.suppliers.complete',

        // Identity documents entered on an applicant's behalf: who supplied them
        // and why is the whole of their provenance.
        'admin.accounts.kyc-upload.store',
        'admin.suppliers.kyc-upload.store',
        'admin.*.setup-link.*',
        // A password staff set for an owner is sign-in access handed over.
        'admin.accounts.password.*',
        'admin.suppliers.password.*',
        // Changing an owner's login email or mobile changes who can sign in.
        'admin.accounts.details.*',
        // The same Edit details pop-ups on a vendor's page, which ask for the
        // reason just as the partner's do (2026-12-27).
        'admin.suppliers.details.update',
        // Banij changing a partner's application for them (D117).
        'admin.accounts.application.*',
        'admin.payments.manual-settlement',
        'admin.wallets.adjustments.*',
        'admin.wallets.reversals.*',
        // Money moved by hand, or made withdrawable, on a wallet or a Supplier's.
        'admin.wallets.conversions.*',
        'admin.supplier-wallets.adjustments.*',
        'admin.supplier-wallets.conversions.*',
        // A due added by hand (D122), or any payable adjusted or cancelled (D126): the Partner reads why.
        'admin.partner-payables.store',
        'admin.partner-payables.adjust',
        'admin.partner-payables.cancel',
        // Revoking a storefront's API credential cuts off a live storefront.
        'admin.websites.credentials.*',

        // So does disconnecting its store, which revokes the same credentials.
        'admin.websites.connection.disconnection',

        // Telling Banij a courier booking never happened lets the same parcel be
        // booked again, and a chargeable parcel twice if that is wrong.
        'admin.courier.booking-attempts.not-booked',

        // A consignment id or tracking code typed in by hand is printed on the
        // parcel's label and matched against the courier's webhooks.
        'admin.shipments.courier-references.*',

        // A corrected label replaces what is printed on a parcel in transit.
        'admin.shipments.label.reissue',
    ],
];
