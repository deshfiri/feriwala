<?php

return [
    /*
     * One entry per event written to the database channel (D20).
     *
     * The stored notification keeps only an `event` plus that event's own
     * fields, so the wording lives here rather than in the row. That is what
     * lets a notification sent in English read in Bangla when the recipient
     * switches language — and what lets us reword an alert without rewriting
     * history.
     *
     * A `description` is the generic fallback. Where an administrator wrote
     * instructions or feedback of their own, those are shown instead: their
     * words say what to do, this line only says what happened.
     */
    'events' => [
        'content_library.released' => ['title' => 'New content available', 'description' => ':contents have been released for :product.', 'description_one' => ':contents has been released for :product.'],
        'learning.video_published' => ['title' => 'New learning video', 'description' => 'A new video is in the Learning Center.'],
        'wallet.payable_raised' => [
            'title' => 'A sale came to less than the wholesale price',
            'description' => 'The difference is owed to Banij and is taken from your wallet.',
            'description_amount' => ':amount is owed to Banij. It is taken from your wallet as money arrives.',
        ],

        'wallet.payable_partly_recovered' => [
            'title' => 'Part of what you owe was paid',
            'description' => 'It was taken from your wallet. The rest is taken as money arrives.',
            'description_amount' => ':amount was taken from your wallet. The rest is taken as money arrives.',
        ],

        'wallet.payable_settled' => [
            'title' => 'What you owed is paid',
            'description' => 'The last of it was taken from your wallet. Nothing more is owed for this sale.',
            'description_amount' => ':amount was taken from your wallet. Nothing more is owed for this sale.',
        ],

        'wallet.payable_reversed' => [
            'title' => 'What you owed was reduced',
            'description' => 'The sale was undone. Anything already taken is back in your wallet.',
            'description_amount' => 'The sale was undone, so :amount is no longer owed. Anything already taken for it is back in your wallet.',
        ],

        'wallet.due_raised' => [
            'title' => 'Banij added a due',
            'description' => 'It is taken from your wallet as money arrives.',
            'description_amount' => ':amount is owed to Banij. It is taken from your wallet as money arrives.',
        ],

        'wallet.due_partly_recovered' => [
            'title' => 'Part of a due was paid',
            'description' => 'It was taken from your wallet. The rest is taken as money arrives.',
            'description_amount' => ':amount was taken from your wallet. The rest is taken as money arrives.',
        ],

        'wallet.due_settled' => [
            'title' => 'A due is paid',
            'description' => 'The last of it was taken from your wallet. Nothing more is owed for it.',
            'description_amount' => ':amount was taken from your wallet. Nothing more is owed for it.',
        ],

        'wallet.due_reversed' => [
            'title' => 'Banij lowered a due',
            'description' => 'Less is owed now.',
            'description_amount' => ':amount is no longer owed.',
        ],

        'wallet.payable_adjusted' => [
            'title' => 'Banij changed what you owe',
            'description' => 'Anything you paid above the new amount is back in your wallet.',
            'description_amount' => 'It now stands at :amount. Anything you paid above that is back in your wallet.',
        ],

        'wallet.payable_cancelled' => [
            'title' => 'Banij cancelled what you owed',
            'description' => 'Nothing is owed for it, and everything you paid for it is back in your wallet.',
        ],

        'wallet.due_adjusted' => [
            'title' => 'Banij changed a due',
            'description' => 'Anything you paid above the new amount is back in your wallet.',
            'description_amount' => 'It now stands at :amount. Anything you paid above that is back in your wallet.',
        ],

        'wallet.due_cancelled' => [
            'title' => 'Banij cancelled a due',
            'description' => 'Nothing is owed for it, and everything you paid for it is back in your wallet.',
        ],

        'wallet.order_refused' => [
            'title' => 'An order could not be taken: wallet balance too low',
            'description' => 'Add balance so the wholesale price and delivery charge of your next orders are covered.',
        ],

        'announcement.published' => ['title' => 'Announcement from Banij'],
        'notice.published' => ['title' => 'Important notice from Banij'],
        'notification.published' => ['title' => 'Notification from Banij'],
        'support.ticket.opened' => ['title' => 'New support ticket', 'description' => 'A partner opened a ticket for your team.'],
        'support.ticket.received' => ['title' => 'Support ticket received', 'description' => 'We have your ticket and will reply here.'],
        'support.ticket.partner_replied' => ['title' => 'Partner replied', 'description' => 'There is a new reply on a support ticket.'],
        'support.ticket.vendor_replied' => ['title' => 'Vendor replied', 'description' => 'There is a new reply from a vendor on a support ticket.'],
        'support.ticket.agent_replied' => ['title' => 'Banij support replied', 'description' => 'There is a new reply on your support ticket.'],
        'support.ticket.awaiting_reply' => ['title' => 'Support needs your reply', 'description' => 'Banij support asked for more information on your ticket.'],
        'support.ticket.in_progress' => ['title' => 'Support is working on your ticket', 'description' => 'Banij support started work on your ticket.'],
        'support.ticket.resolved' => ['title' => 'Support ticket resolved', 'description' => 'Your ticket was resolved. Reopen it if the problem is not fixed.'],
        'support.ticket.closed' => ['title' => 'Support ticket closed', 'description' => 'Your support ticket was closed.'],
        'support.ticket.closed_by_partner' => ['title' => 'Support ticket closed', 'description' => 'The support ticket was closed.'],
        'support.ticket.reopened' => ['title' => 'Support ticket reopened', 'description' => 'A support ticket was reopened and needs attention.'],
        'support.ticket.assigned' => ['title' => 'Support ticket assigned', 'description' => 'A support ticket is now with you or your team.'],
        'payment.received' => [
            'title' => 'Payment received',
            'description' => 'Your payment went through. Open it to see where it went.',
        ],
        'payment.received.wallet' => [
            'title' => 'Money added to your wallet',
            'description' => 'Your payment went through and the money is in your wallet.',
        ],
        'kyc.deadline_approaching' => [
            'title' => 'Your verification is due soon',
            'description' => 'Finish your verification before the deadline to keep your account active.',
        ],

        'kyc.deadline_missed' => [
            'title' => 'Your verification is overdue',
            'description' => 'Submit your verification documents to restore full access.',
        ],

        'kyc.deadline_restriction_lifted' => [
            'title' => 'Your account restriction has been lifted',
            'description' => 'Your verification is complete and the restriction has been removed.',
        ],

        'kyc.update_requested' => [
            'title' => 'We need updated verification documents',
            'description' => 'An administrator has asked for changes to your verification.',
        ],

        'account.kyc_resubmission_requested' => [
            'title' => 'Your verification needs a correction',
            'description' => 'Review the feedback and submit your documents again.',
        ],

        'account.application_correction_requested' => [
            'title' => 'Your application needs a correction',
            'description' => 'Review the feedback, correct your application and submit it again.',
        ],

        'account.kyc_approved' => [
            'title' => 'Your verification has been approved',
            'description' => 'You can continue setting up your account.',
        ],

        'account.kyc_rejected' => [
            'title' => 'Your verification was not approved',
            'description' => 'Open your status to see what to do next.',
        ],

        'account.onboarding_package_assigned' => [
            'title' => 'Banij has assigned your package',
            'description' => 'Continue setting up your account.',
        ],

        'account.activated' => [
            'title' => 'Your account is now active',
            'description' => 'You now have full access to your Banij account.',
        ],

        // Feature restrictions (D137). :features is filled in when it is read.
        'restriction.applied' => [
            'title' => 'Some features of your account are restricted',
            'description' => 'Restricted: :features. Everything else works as usual.',
        ],
        'restriction.extended' => [
            'title' => 'A restriction on your account was extended',
            'description' => 'Now restricted: :features.',
        ],
        'restriction.changed' => [
            'title' => 'A restriction on your account was changed',
            'description' => 'Now restricted: :features.',
        ],
        'restriction.removed' => [
            'title' => 'A restriction on your account was removed',
            'description' => 'You can use :features again.',
        ],
        'restriction.expired' => [
            'title' => 'A restriction on your account has ended',
            'description' => 'You can use :features again.',
        ],

        'account.suspended' => [
            'title' => 'Your account has been suspended',
            'description' => 'Contact support to find out what is needed to restore access.',
        ],

        'account.suspension_changed' => [
            'title' => 'Your suspension has changed',
            'description' => 'Your account stays suspended until our team lifts it. Contact support if you have a question.',
        ],

        'account.closed' => [
            'title' => 'Your account has been closed',
            'description' => 'It can no longer be used. Your records are kept. Contact support if you think this is a mistake.',
        ],

        'account.reopened' => [
            'title' => 'Your account is open again',
            'description' => 'It has been reopened with all of its records.',
        ],

        'identity.new_device_sign_in' => [
            'title' => 'A new device signed in',
            'description' => 'If this was not you, change your password and sign out the other devices.',
        ],

        'identity.locked' => [
            'title' => 'Your sign-in has been locked',
            'description' => 'Contact support to have access restored.',
        ],

        'identity.unlocked' => [
            'title' => 'Your sign-in has been restored',
            'description' => 'You can sign in again.',
        ],

        'identity.password_changed' => [
            'title' => 'Your password was changed',
            'description' => 'If you did not change it, contact support immediately.',
        ],

        'inventory.stock_low' => [
            'title' => 'Stock is running low',
            'description' => 'A BPC has fallen to its low-stock threshold in a warehouse.',
        ],

        'inventory.stock_out' => [
            'title' => 'Stock has run out',
            'description' => 'A BPC has no stock available in a warehouse.',
        ],

        'orders.wholesale_changed' => [
            'title' => 'Your wholesale order was changed',
            'description' => 'Open the order to see what changed.',
        ],

        'orders.wholesale_changed_more' => [
            'title' => 'Your wholesale order was changed',
            'description' => 'The difference was paid. Open the order to see what changed.',
            'description_amount' => 'Your order was changed and :amount more was paid for it. Open the order to see what changed.',
        ],

        'orders.wholesale_changed_less' => [
            'title' => 'Your wholesale order was changed',
            'description' => 'The difference is back in your wallet. Open the order to see what changed.',
            'description_amount' => 'Your order was changed and :amount is back in your wallet. Open the order to see what changed.',
        ],

        'orders.wholesale_change_returned' => [
            'title' => 'A change to your order could not be made',
            'description' => 'Your payment arrived, but the change could no longer be made. The money is in your wallet and your order is as it was.',
            'description_amount' => 'Your payment of :amount arrived, but the change could no longer be made. The money is in your wallet and your order is as it was.',
        ],

        'orders.late_payment_returned' => [
            'title' => 'Your payment is in your wallet',
            'description' => 'Your payment arrived after the order was cancelled, so the money is in your wallet.',
            'description_amount' => 'Your payment of :amount arrived after the order was cancelled, so the money is in your wallet.',
        ],

        'orders.website_order_paid' => [
            'title' => 'A website order has been paid',
            'description' => 'A customer paid for an order on your website. Open the order to see where it stands.',
        ],

        'orders.storefront_profit_pending' => [
            'title' => 'Order delivered',
            'description' => 'Your order was delivered. Your profit is under review and will be added to your wallet after 24 hours.',
            'description_amount' => 'Your order was delivered. Your profit of :amount is under review and will be added to your wallet after 24 hours.',
        ],

        'orders.storefront_profit_released' => [
            'title' => 'Storefront profit credited',
            'description' => 'Your profit on a Storefront order is now in your withdrawable balance.',
        ],

        'orders.storefront_profit_reversed' => [
            'title' => 'Storefront profit taken back',
            'description' => 'An order earned less than the profit already credited for it, so the difference was taken back.',
        ],

        'orders.storefront_profit_review' => [
            'title' => 'A Storefront profit needs review',
            'description' => 'A Partner\'s profit could not be credited automatically. Open it to see why.',
        ],

        'referral.commission_paid' => [
            'title' => 'A Partner Network commission was paid',
            'description' => 'It is in your wallet. Your Partner Network page shows each earning and its level.',
        ],

        'website.status_changed' => [
            'title' => 'Your website has changed state',
            'description' => 'Open the website to see where it stands and what it is waiting for.',
        ],

        'website.needs_attention' => [
            'title' => 'A partner website needs attention',
            'description' => 'Its storefront cannot be reached, is not receiving updates, or a domain or hosting term is ending. Open the website to see which.',
        ],

        'website.renewal_due' => [
            'title' => 'A website renewal is due',
            'description' => 'A domain or hosting term is running out. Contact Banij to renew it and keep the shop reachable.',
        ],

        /*
         * The Supplier account domain (D25). A wholly separate set of events
         * from the Partner ones above — a Supplier never receives the
         * `account.*` notifications, and vice versa.
         */
        'supplier.kyc_submitted' => [
            'title' => 'Your verification documents were received',
            'description' => 'We will review your Vendor application and let you know the outcome.',
        ],

        'supplier.kyc_correction_requested' => [
            'title' => 'Your verification needs a correction',
            'description' => 'Review the feedback and submit your documents again.',
        ],

        'supplier.approved' => [
            'title' => 'Your Vendor account is now active',
            'description' => 'Your account is approved. Sign in to start submitting product listing requests.',
        ],

        'supplier.rejected' => [
            'title' => 'Your Vendor application was not approved',
            'description' => 'Contact support to find out what is needed to reapply.',
        ],

        'supplier.suspended' => [
            'title' => 'Your Vendor account has been suspended',
            'description' => 'Contact support to find out what is needed to restore access.',
        ],

        'supplier.suspension_changed' => [
            'title' => 'Your Vendor suspension has changed',
            'description' => 'Your account stays suspended until our team lifts it. Contact support if you have a question.',
        ],

        'supplier.account_created' => [
            'title' => 'A Banij Vendor account has been registered for you',
            'description' => 'Sign in with your email address or mobile number and the password our team gave you. If you have not received a password yet, use the set-password link we sent separately.',
        ],

        // An active vendor asked to verify part of their KYC again (D114).
        'supplier.kyc_update_requested' => [
            'title' => 'Please verify part of your account again',
            'description' => 'Banij needs an updated document from you. Open your verification to see what is needed. Your account keeps working meanwhile.',
        ],

        'supplier.reverification_submitted' => [
            'title' => 'We received your updated verification',
            'description' => 'Our team will check it and let you know. Your account keeps working meanwhile.',
        ],

        'supplier.reverified' => [
            'title' => 'Your updated verification is approved',
            'description' => 'Thank you. Your verification is up to date.',
        ],

        'supplier.kyc_deadline_approaching' => [
            'title' => 'Your verification is due soon',
            'description' => 'Please send the verification Banij asked for before the deadline.',
        ],

        'supplier.kyc_deadline_missed' => [
            'title' => 'The deadline to verify again has passed',
            'description' => 'Please send the verification Banij asked for as soon as you can.',
        ],

        'supplier.reverification_rejected' => [
            'title' => 'Your updated verification was not approved',
            'description' => 'Read the note, then send it again from your verification page.',
        ],

        'supplier.kyc_verified' => [
            'title' => 'Your KYC documents are verified',
            'description' => 'Every document you sent is verified. Your account is now waiting for activation; we will let you know as soon as it is active.',
        ],

        'supplier.deactivated' => [
            'title' => 'Your Vendor account has been closed',
            'description' => 'It can no longer be used. Your records are kept. Contact support if you think this is a mistake.',
        ],

        'supplier.reopened' => [
            'title' => 'Your Vendor account is open again',
            'description' => 'It has been reopened with all of its records.',
        ],

        'supplier.document_expiring' => [
            'title' => 'One of your documents expires soon',
            'description' => 'Send a current copy before it expires so your account stays active.',
        ],

        'supplier.document_expired' => [
            'title' => 'One of your documents has expired',
            'description' => 'Send a current copy to keep your account active.',
        ],

        'supplier.reactivated' => [
            'title' => 'Your Vendor account has been reactivated',
            'description' => 'You can resume submitting and managing listings.',
        ],

        'supplier.listing_submitted' => [
            'title' => 'Your product listing request was received',
            'description' => 'We will review it and let you know the outcome.',
        ],

        'supplier.listing_lot_submitted' => [
            'title' => 'Your product listing batch was received',
            'description' => 'We will review every product in the batch and let you know the outcome.',
        ],

        'supplier.availability_approved' => [
            'title' => 'Your product is available again',
            'description' => 'Banij approved your request. The product takes orders and stock again.',
        ],
        'supplier.availability_refused' => [
            'title' => 'Your product stays unavailable',
            'description' => 'Banij did not approve your request to make the product available again. Open it to see why.',
        ],
        'supplier.goods_approved' => [
            'title' => 'Banij approved your goods',
            'description' => 'Banij checked the goods you handed over and approved them. Open the order to see how many.',
        ],
        'supplier.goods_rejected' => [
            'title' => 'Banij did not approve your goods',
            'description' => 'Banij checked the goods you handed over and approved none of them. Open the order to see why.',
        ],
        'supplier.order_allocated' => [
            'title' => 'New order to supply',
            'description' => 'Banij has given you an order to supply. Open it to see the product, quantity and your price.',
        ],
        'supplier.order_withdrawn' => [
            'title' => 'An order was cancelled',
            'description' => 'Banij no longer needs these goods, so do not prepare or send them. Open the order to see which one it was.',
        ],
        'supplier.fulfilment_commitment_expired' => [
            'title' => 'A fulfilment commitment was cancelled',
            'description' => 'You did not confirm it before the deadline, so it has been cancelled and returned to staff for reassignment.',
        ],

        'supplier.listing_correction_requested' => [
            'title' => 'Your product listing needs a correction',
            'description' => 'Review the feedback and resubmit your listing.',
        ],

        'supplier.listing_approved' => [
            'title' => 'Your product listing has been approved',
            'description' => 'Open the listing to see which items were connected to the catalogue.',
        ],

        'supplier.listing_rejected' => [
            'title' => 'Your product listing was not approved',
            'description' => 'Open the listing to see the reason.',
        ],

        'supplier.offer_suspended' => [
            'title' => 'One of your offers has been suspended',
            'description' => 'It is no longer available for purchase until reactivated.',
        ],

        // Banij paid a vendor, and took units off a payable it had paid (D25, D131).
        'supplier.payable_settled' => [
            'title' => 'You were paid',
            'description' => 'Banij paid you for goods you supplied. The money is in your wallet.',
            'description_amount' => ':amount is in your wallet for goods you supplied.',
        ],

        'supplier.payable_reversal_settled' => [
            'title' => 'Units came off a payable you were paid for',
            'description' => 'What you were paid for them comes out of your wallet. Open the payable to see how many, and why.',
        ],

        'supplier.withdrawal_requested' => [
            'title' => 'Your withdrawal request was received',
            'description' => 'We will review it and let you know the outcome.',
            'description_amount' => 'You asked to withdraw :amount. We will review it and let you know the outcome.',
        ],

        'supplier.withdrawal_rejected' => [
            'title' => 'Your withdrawal was not approved',
            'description' => 'The money is back in your wallet. Open the request to see why.',
            'description_amount' => ':amount is back in your wallet. Open the request to see why.',
        ],

        'supplier.withdrawal_paid' => [
            'title' => 'Your withdrawal was paid',
            'description' => 'The money was sent to your payout method.',
            'description_amount' => ':amount was sent to your payout method.',
        ],

        'supplier.withdrawal_failed' => [
            'title' => 'Your withdrawal could not be paid',
            'description' => 'The money is back in your wallet. Open the request to see why.',
            'description_amount' => ':amount is back in your wallet. Open the request to see why.',
        ],

        /*
         * Work that has arrived in a staff queue (StaffQueue). The bell appends
         * the submission's own reference to each description.
         */
        'queue.kyc' => [
            'title' => 'New KYC application to review',
            'description' => 'A business has submitted its KYC documents.',
        ],
        'queue.supplier_kyc' => [
            'title' => 'New Vendor application to review',
            'description' => 'A Vendor has submitted its application.',
        ],
        'queue.supplier_listing' => [
            'title' => 'New Vendor listing to review',
            'description' => 'A Vendor has submitted a product listing.',
        ],
        'queue.supplier_listing_lot' => [
            'title' => 'New Vendor listing lot to review',
            'description' => 'A Vendor has submitted a batch of listings.',
        ],
        'queue.supplier_stock_update' => [
            'title' => 'New availability update to review',
            'description' => 'A Vendor has asked to change the stock it offers.',
        ],
        'queue.account_withdrawal' => [
            'title' => 'New withdrawal request',
            'description' => 'A partner has requested a withdrawal.',
        ],
        'queue.supplier_withdrawal' => [
            'title' => 'New Vendor withdrawal request',
            'description' => 'A Vendor has requested a withdrawal.',
        ],
        'queue.order_return' => [
            'title' => 'New return request',
            'description' => 'A return is waiting for a decision.',
        ],
        'queue.exchange_case' => [
            'title' => 'New exchange request',
            'description' => 'An exchange is waiting for a decision.',
        ],
        'queue.damage_case' => [
            'title' => 'New damage reported',
            'description' => 'A Partner has reported a damaged item.',
        ],
        'courier.staff.booking_failed' => [
            'title' => 'Courier booking failed',
            'description' => 'The courier did not take a parcel. Open the order to see why and try again.',
        ],
        'courier.staff.booking_uncertain' => [
            'title' => 'Courier booking outcome unknown',
            'description' => 'The courier did not give a clear answer. Check the booking before trying again.',
        ],
        'courier.staff.status_review' => [
            'title' => 'A parcel needs review',
            'description' => 'The courier reported something that needs a person to look.',
        ],
        'courier.staff.status_unknown' => [
            'title' => 'Unrecognised courier status',
            'description' => 'The courier sent a status Banij does not know. Nothing was changed.',
        ],
        'courier.staff.label_blocked' => [
            'title' => 'Shipping label needs review',
            'description' => 'A parcel\'s label could not be issued. Open the order to see what is missing.',
        ],
        'health.workers_quiet' => [
            'title' => 'No queue worker is running',
            'description' => 'Jobs are waiting and no worker is picking them up. Banij is draining the queues itself for now; restart the queue workers.',
        ],
        'backup.late' => [
            'title' => 'The database was not backed up',
            'description' => 'There is no good copy from the last day. Open Backups to see why.',
        ],
        'health.backlog' => [
            'title' => 'A queue is backing up',
            'description' => 'More jobs are waiting than the workers are getting through. Open System health to see which queue.',
        ],
        'health.failing' => [
            'title' => 'Background jobs are failing',
            'description' => 'Many jobs failed in the last hour. Open System health to see which ones.',
        ],
        'access.change_requested' => [
            'title' => 'A Super Admin asks to change your sign-in',
            'description' => 'Nothing changes unless you approve it. Open it to approve or reject.',
        ],
        'access.change_approved' => [
            'title' => 'Your request was approved',
            'description' => 'The Super Admin approved it and the change has been made.',
        ],
        'access.change_rejected' => [
            'title' => 'Your request was rejected',
            'description' => 'The Super Admin rejected it. Nothing was changed.',
        ],
        'access.change_withdrawn' => [
            'title' => 'A request about your sign-in was withdrawn',
            'description' => 'There is nothing left for you to decide.',
        ],
        'health.resolved' => [
            'title' => 'Background work is back to normal',
            'description' => 'The problem reported earlier is over.',
        ],
        'courier.partner.booked' => [
            'title' => 'Courier booked',
            'description' => 'A courier has been booked for your order.',
        ],
        'courier.partner.picked_up' => [
            'title' => 'Parcel picked up',
            'description' => 'The courier has picked up your order.',
        ],
        'courier.partner.in_transit' => [
            'title' => 'Parcel in transit',
            'description' => 'Your order is on its way.',
        ],
        'courier.partner.out_for_delivery' => [
            'title' => 'Out for delivery',
            'description' => 'The rider has your order and is delivering it today.',
        ],
        'courier.partner.partially_delivered' => [
            'title' => 'Partly delivered',
            'description' => 'The customer kept part of the order; the rest is coming back.',
        ],
        'courier.partner.delivered' => [
            'title' => 'Parcel delivered',
            'description' => 'Your order was delivered.',
        ],
        'courier.partner.failed' => [
            'title' => 'Delivery failed',
            'description' => 'The courier could not deliver your order. Open it to see where it stands.',
        ],
        'courier.partner.returned' => [
            'title' => 'Parcel returned',
            'description' => 'Your order is on its way back to us.',
        ],
        'courier.partner.label_ready' => [
            'title' => 'Shipping label ready',
            'description' => 'The courier confirmed your parcel. Its label can be printed from the order.',
        ],
        'case.step.inspect' => [
            'title' => 'Inspection required',
            'description' => 'The goods have arrived and are waiting to be inspected.',
        ],
        'case.step.assign_liability' => [
            'title' => 'Responsibility review required',
            'description' => 'Inspection is finished: who bears the loss has to be decided.',
        ],
        'case.step.finalize' => [
            'title' => 'Damage ready to be posted',
            'description' => 'The loss has been decided and is waiting to be posted.',
        ],
        'case.step.dispatch' => [
            'title' => 'Damaged-item delivery requested',
            'description' => 'A Partner has asked for a held item to be delivered to them.',
        ],
        'case.outcome.request_cancelled_by_staff' => [
            'title' => 'Your request was cancelled',
            'description' => 'Our team cancelled this request. Open it to see where it stands.',
        ],
        'case.outcome.parcel_received' => [
            'title' => 'We received your parcel',
            'description' => 'It will be inspected next.',
        ],
        'case.outcome.inspection_completed' => [
            'title' => 'Inspection is finished',
            'description' => 'We have finished checking the goods. Open the request to see the outcome.',
        ],
        'case.outcome.responsibility_finalized' => [
            'title' => 'Who bears the cost has been decided',
            'description' => 'Open the request to see the decision.',
        ],
        'case.outcome.responsibility_corrected' => [
            'title' => 'Who bears the cost was corrected',
            'description' => 'Any amount affected has been put right. Open the request to see how.',
        ],
        'case.outcome.charge_posted' => [
            'title' => 'A charge was posted to your wallet',
            'description' => 'See the wallet entry on the request.',
        ],
        'case.outcome.refund_posted' => [
            'title' => 'A refund was posted',
            'description' => 'The refund for this request has been completed.',
        ],
        'case.outcome.exchange_order_created' => [
            'title' => 'Your replacement order was created',
            'description' => 'The replacement is now being prepared.',
        ],
        'case.outcome.exchange_dispatched' => [
            'title' => 'Your replacement was sent',
            'description' => 'It has been handed to the courier.',
        ],
        'case.outcome.damage_finalized' => [
            'title' => 'A damage was finalized',
            'description' => 'The damage on your item has been decided and posted.',
        ],
        'case.outcome.delivery_accepted' => [
            'title' => 'Your delivery request was accepted',
            'description' => 'We will send the item to the address you chose.',
        ],
        'case.outcome.damage_dispatched' => [
            'title' => 'Your damaged item was sent',
            'description' => 'It is on its way to you.',
        ],
        'case.outcome.damage_received' => [
            'title' => 'Your damaged item was marked received',
            'description' => 'Our team confirmed it reached you.',
        ],
        'case.outcome.request_rejected' => [
            'title' => 'Your damage report was not accepted',
            'description' => 'Open it to see where it stands.',
        ],
        'queue.refund_request' => [
            'title' => 'New refund request',
            'description' => 'A refund is waiting for a decision.',
        ],
        'queue.website_request' => [
            'title' => 'New website request',
            'description' => 'A partner has asked for a website to be set up.',
        ],
        'queue.account_deletion' => [
            'title' => 'New account deletion request',
            'description' => 'Someone has asked to have their account erased.',
        ],
        'queue.supplier_deletion' => [
            'title' => 'New Vendor deletion request',
            'description' => 'A Vendor has asked to have its account erased.',
        ],
        'decision.deletion.rejected' => [
            'title' => 'Your deletion request was not approved',
            'description' => 'Open your profile to read why.',
        ],

        /*
         * Staff answered something the recipient asked for. Only the outcome is
         * shown; a reviewer's own note stays in the audit trail.
         */
        'decision.refund.approved' => [
            'title' => 'Your refund request was approved',
            'description' => 'Open your receipt to follow the refund.',
        ],
        'decision.refund.rejected' => [
            'title' => 'Your refund request was not approved',
            'description' => 'Open your receipt for the details.',
        ],
        'decision.return.approved' => [
            'title' => 'A return was approved',
            'description' => 'Open the order to see what happens next.',
        ],
        'decision.return.rejected' => [
            'title' => 'A return was not approved',
            'description' => 'Open the order to see the outcome.',
        ],
        'decision.stock_update.approved' => [
            'title' => 'Your availability update was approved',
            'description' => 'The new quantity is now live.',
        ],
        'decision.stock_update.rejected' => [
            'title' => 'Your availability update was not approved',
            'description' => 'The previous quantity stays in place.',
        ],
    ],

    'reference' => 'Reference :reference',
];
