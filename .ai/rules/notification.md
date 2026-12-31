---
paths:
    - 'app/Domain/Notification/**'
---

# Notification

## Notification event names contain dots — index the lang array, do not path into it

Stored notifications keep an `event` like `account.activated` plus that event's own fields; no two events agree on a shape, so `RecentNotifications` turns them into a title and description for the header bell.

The trap: `__('notification.events.account.activated.title')` does NOT work. The translator splits on dots and looks for a nested `account` array, then silently returns the key. Fetch `__('notification.events')` and index it with the raw event string instead.

A missing line falls back to the raw event name, deliberately — a visible `wallet.topped_up` in the bell is a bug someone fixes; a dropped row is one nobody notices.

## Case notifications come from the models' moveTo(), after commit
Return/exchange/damage notifications are sent by AnnounceCaseEvent, called from OrderReturn::moveTo, OrderDamage::moveTo, a few actions and Order::moveTo (exchange shipped). Never add a second sender in an action. Ids are uuid5 of event+case+recipient so repeats write one row; sending is wrapped in DB::afterCommit. Bell links for case events are computed at read time in RecentNotifications::caseHref (permission/ownership checked), never stored.

## An email's font comes from MailFonts, never from the template
Owner instruction (2026-12-31, D157): Bangla is Li Ador Noirrit and English is Poppins in every email, a partner shop's to its customers included. A template takes `MailFonts::stack($locale)` and puts `MailFonts::head($locale)` in its `<head>`; never write a `font-family` by hand, not even a monospace one for a code. `BanglaMailFontTest` guards it. Gmail and Outlook load no web font, whatever the email says.

## A notification staff write is worded in its own language
`announcements.locale` is what staff chose. `AnnouncementMessage` sets it as its locale and stores it in the bell entry, and whoever words that entry passes it on (`RecentNotifications::line`, `SupplierLifecycleNotification::line`). Every other event is still worded in the reader's language.
