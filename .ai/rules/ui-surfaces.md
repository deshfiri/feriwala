---
paths:
    - 'resources/js/pages/**'
    - 'resources/js/layouts/**'
    - 'resources/js/components/**'
    - 'resources/css/app.css'
---

# Page surfaces and layout

Reach for these before writing a wrapper `div`. Three idioms for "a card" had already
grown once — one with a background at 8px, one bordered with no background at all, one at
16px — and on an off-white canvas the backgroundless ones were not cards, they were
outlines with the page showing through.

## `PageContainer` owns the gutters

Every authenticated screen opens with it. It sets 16px on a phone and 24px from `sm` up,
plus the vertical rhythm between sections. Do not hand-roll `space-y-6 p-4`: the gutter
then becomes whatever the last person typed, and a screen that disagrees with its
neighbour by four pixels is the kind of thing nobody reports and everybody feels.

`width="narrow"` for forms and detail panels, the default `full` for tables and
dashboards. A 1600px-wide text input is harder to fill in than a narrow one, not easier.

## `SectionCard` is the panel

Title, optional `info` mark, optional actions and footer, on the standard card surface.
Use it for every grouped block on a form or detail screen rather than writing
`bg-card border-border rounded-xl border p-5 shadow-sm` again.

- `headingLevel` is a prop because a section is not always second-level; nesting an `h3`
  under an `h2` is what lets a screen-reader user move through the page by structure.
- `tone="destructive"` marks the whole panel, not the button, so someone scrolling past
  can tell this is the dangerous end of the page before reading a word.

## `StatCard` / `StatCardGrid` for figures

A KPI row is a description list and is marked up as one, so it reads as "Orders today,
42" rather than two unrelated numbers. Pass an already-formatted value — a percentage
computed in the browser is one the server cannot vouch for (§36.1). `change` spells its
direction out in the text; the colour is never the only carrier (§33.9).

Every figure, summary or overview card in Banij is a `StatCard`, and it has one look: the
compact Store updates card (owner, 2026-12-25). There is no size prop; do not add one, and
do not hand-roll a bordered tile with a label and a number. Put the cards in a
`StatCardGrid` so a row shares one height (a card wrapped in a button or link still
counts). Money inside one is `<MoneyAmount size="inherit" />`, so it takes the figure size
instead of the small default. Give each card an icon and a tone.

Every card is also one height, 120px on every screen (owner, 2026-12-26): the label always
has room for three lines (four smaller ones on a phone), and the figure has one line that also
carries its change and a note of up to two small lines. Do not add lines under the figure or
give a card a height of its own. Labels are never hyphenated or cut: a row that would make its
cards too narrow for their words wraps onto a second row until the screen is wide enough
(`2xl:grid-cols-7`, `2xl:grid-cols-5`; named breakpoints only, since an arbitrary `min-[…]` one loses to `lg:`), and a row whose notes need the width goes one
to a row on a phone (`max-sm:grid-cols-1`). A card that opens something presses in when tapped.

## Radius is a token, not a choice

`--radius` (8px) drives controls. Surfaces are rounder: `rounded-xl` is 12px and
`rounded-2xl` is 16px, both derived from it in `app.css`. Never pick a radius per screen.
Alert boxes and dialog fieldsets stay at `rounded-lg` on purpose — they sit _on_ a
surface, they are not one. `Notice` follows the same rule through its `inset` prop.

## Reach for the shared control, not its class string

- `DetailList` / `DetailItem` for label-and-value pairs. Not a local `Detail` helper.
- `Notice` for a shortfall, a reconciliation flag, a returned round — anything stated
  in words in a tinted box.
- `NativeSelect` and `Textarea` for native form controls. They match `Input`; a
  hand-typed `border-input … rounded-lg px-3 py-2` does not.
- Status hues (`text-warning`, `text-danger`…) are dark enough to be text on their
  own `-subtle` ground in both themes. Do not reach for a Tailwind palette colour.

## The vendored primitives are skinned by `data-slot`, not edited

`components/ui` is never hand-edited. The few defaults that do not belong to the
palette — dialog overlay, dialog surface and corner — are corrected at the bottom of
`app.css` against the `data-slot` each primitive stamps.

## Anything painted before hydration must track its token

`resources/views/app.blade.php` paints the canvas colour inline, before the stylesheet
loads. Those two values mirror `--background` for each theme; if you change the token,
change them. They had drifted once, and every page load opened with a flash of a colour
the page was about to stop being. `tests/Feature/Ui/AppearanceShellTest.php` fails if they
drift again.

## Appearance is exactly Light, Dark and System

No Dim, no High Contrast, no brand themes — a fourth palette is a whole second set of
surfaces to keep in step, and the one that gets forgotten is always the one nobody is
looking at. "System" is not a third palette; it is a standing instruction to follow
`prefers-color-scheme`, including when the device flips at sunset. The preference is
stored in `localStorage` _and_ a cookie, and the cookie is exempt from encryption in
`bootstrap/app.php` because the hook writes it from JavaScript.

## Page breadcrumb titles are hard-coded English — fix app-wide on the UI-upgrade branch

Admin pages set `Page.layout = { breadcrumbs: [{ title: 'Stock', ... }] }` with literal English strings (15+ pages: inventory, KYC, payments, wallets, activations), so the header breadcrumb stays English in Bangla. Known app-wide debt, recorded 2026-09-14 for `ui/ultra-modern-saas`: translate breadcrumbs in one pass there (e.g. resolve a lang key in the layout). Do not patch it piecemeal inside feature tasks; new pages follow the existing pattern until that pass lands.

## A derived-once "kind"/"type" value must be React state, not a constant

In a create/edit dialog with a `<select>` that changes which fields render (e.g. `SectionDialog` picking content fields by `kind`), never compute that value once as `const kind = x ?? y` and read the `<select>` as uncontrolled (`defaultValue`). The dropdown will visually show the new choice but nothing driven by `kind` will update, and the mismatch only surfaces when you actually submit and compare. Make it `useState`, seed it from props via `useEffect`, and drive the `<select>` with `value`/`onChange`. Caught by browser-testing `section-dialog.tsx` (Stage 7): selecting a different section kind never changed the content fields shown, though the underlying native select still posted the right value.

## Every dangerous action asks "Are you sure?" through ConfirmButton / useConfirm
Owner instruction (2026-11-24): any delete, remove, cancel, withdraw, reject, revoke, suspend, disconnect, archive, close, turn-off, refund or money release must show the confirm popup before it acts. Use `ConfirmButton` (components/confirm/confirm-button.tsx, drop-in for Button; works for onClick and form submits incl. name/value) or `await useConfirm()(...)` for switches, selects, menu items. Never `window.confirm`, never a one-click destructive action. The single dialog is ConfirmProvider, mounted in app.tsx withApp. Routine forward moves (e.g. packing → shipped) do not ask.

## A way back is a BackLink, and a page's place lives in the address
Owner instruction (2026-12-18): Back, in-app or the browser's, returns a list exactly as it was left (page, filters, search, tab, scroll). Any link that goes back to the page a screen was opened from uses `BackLink` (components/back-link.tsx, drop-in for Inertia `Link`, works inside `<Button asChild>`), never a plain `Link`; `PageHeader`'s `back`, `KycHeader` and breadcrumbs already do. It steps back in history when the step before is that page, else reopens it at its remembered address and scroll (lib/back-navigation.ts). Local state that should survive Back goes in the URL: tabs through `useUrlTab`, an order drawer through `useUrlView` (`?view=`); filters through `useTableQuery` (replace + preserveScroll).

## Never build a "confirm your password first" step
Owner instruction (2026-12-21, D91): put `RequirePassword` on the route (or call `ConfirmInPlace::demand($request)` in the controller when only some of its actions need it) and show the real button at once. `ConfirmingHttpClient` (resources/js/lib/confirm-in-place.ts) draws the confirmation page (a full page, never a pop-up: owner) over the one they are on, keeps that one underneath, and sends the same request again. No `password_confirmed` prop, no link to `password.confirm`, no password field for this in a form, no `setIntendedUrl`. It only covers requests sent through Inertia (`router`, `<Form>`, `useForm`, `useHttp`), not a bare `fetch`. A new page behind `RequirePassword` is added to `startConfirmingInPlace([...])` in app.tsx, so it is not fetched on hover.

## Every date, and date and time, is a DateField
Owner instruction (2026-12-21): the date and time selection is Banij's own everywhere. Use `DateField` (components/forms/date-field.tsx), with `time` for a time as well; never `<input type="date">`, `datetime-local` or `time`, whose calendar each browser draws its own way. It takes and gives the same strings (`YYYY-MM-DD`, `YYYY-MM-DDTHH:mm`), works controlled (`value` + `onChange(value)`) or in a plain form (`name` + `defaultValue`), and honours `required`, `min` and `max`. `size="sm"` in a table's filters; `end` where something ends (a day gets 11:59 PM, and no "Set to now"). The calendar itself is `MonthGrid`, shared with the dashboards' period picker. A test in date-field.test.tsx fails when a browser date box comes back.

## A search box says what it searches, and is never cut off
Owner instruction (2026-12-30): every search box says "Search orders", "Search partners" and so on, from the one shared set in `common.search` (English and Bangla): `searchPlaceholder={t('common.search.orders')}`. Never a list of what can be typed, and never a bare "Search…". What can be typed ("Search by name, BPC or barcode") goes in `searchHelp` on a `DataTable`, or in `title` on a box of its own: it shows on hover. When a search finds nothing the list says so, never "nothing yet": `emptyState={<ListEmptyState … />}`. `SearchHintsFitTest` fails on a list without a hint, on a hint too long for its box, and on a list whose empty message ignores the search.

## Every icon comes from components/icons.ts
Owner instruction (2026-12-30): one consistent rounded outline set, the same in the admin, partner and vendor panels. Import icons and the `LucideIcon` type from `@/components/icons`, never from `lucide-react` (only the vendored `components/ui` does; `icons.test.tsx` fails otherwise). One thing has one icon everywhere: order `ClipboardList`, product and catalogue `BookMarked`, vendor listing `Tag`, inventory `StockBoxes`, stock `Boxes`, vendor `Factory`, customer `Contact`, invoice `ReceiptText`, payable `Coins`, website `MonitorSmartphone`, delivery `PackageSend`, return `PackageReturn`, withdrawal `Banknote`, support `LifeBuoy`, Partner Network `Network`; money is `CircleTaka`, never a dollar sign. A missing icon is drawn there to the rules in its comment, or added to its Lucide list when that drawing already fits. Do not set `strokeWidth`: `app.css` gives every icon one weight.

## A screen says it in a few words
Owner instruction (2026-12-30, D151): minimal text, everywhere. Before writing a line of help, ask what is lost without it:

- **Nothing: do not write it.** A subtitle that repeats the title, "Optional.", what a button plainly does, a card title that repeats the page title, a second sentence under "No orders yet".
- **A rule needed once: `info`.** `PageHeader`, `SectionCard`, `EditCard`, `Panel` and `FormField` take it and draw `InfoTip` beside the title or label. It opens on hover, focus and tap. Never hand-roll a tooltip on an icon, and never put a warning in one.
- **Needed while filling it in: one short line** (`description` or `hint` on `FormField`), such as a format, a limit or who sees it. It is always under the box, never between the label and the box, which pushes that box lower than the one beside it.
- **Stays on the screen, whole:** warnings, errors, what something costs, what cannot be undone, why something is refused, and what happens next while somebody waits.

A dialog whose title and fields say it all keeps its `DialogDescription` as `sr-only`: Radix needs one. Choices drawn as cards are a `ChoiceGroup`, never hand-built: one height, labels level. Two equal columns on a card are `gap-4` apart, choices included, so the right-hand column keeps one edge down the page. `HelpTextStaysShortTest` fails on a line over 100 characters in either language; a real warning is named in its list.

## Every box says what goes in it
Owner instruction (2026-12-31): no box is left blank. Each `Input`, `Textarea`, `PasswordInput`, `DescriptionEditor` and `RichTextEditor` has a `placeholder`, from the one shared set in `lang/{en,bn}/placeholder.php`: an example (`t('placeholder.person')`, "e.g. Rahim Uddin"), a few words on what to write (`t('placeholder.note')`), or what empty means where empty is an answer (`t('placeholder.no_limit')`). A figure or code is `t('placeholder.example', { value: '250' })`; a format that is the same in every language is written as it is (`email@example.com`, `01XXXXXXXXX`, `0.00`). It never repeats the label, never replaces it, and never holds a rule or a warning: those stay under the box. A saved secret shows `••••••••`. The first choice of a dropdown says "Select…" or "All …", never "—". `placeholder-everywhere.test.ts` fails on a box without one, `PlaceholdersTest` on a line that is missing in a language or too long for a narrow box.

## Tabs are a line, never a grey switch
Owner instruction (2026-12-31, D154): every row of tabs is plain words on a thin line, with a thicker brand line under the open one, in all three panels. The one exception is Support tickets, whose Reply and Internal note keep the grey switch (owner, 2026-12-31): leave it. The look lives in `components/tab-look.ts` (`TAB_ROW`, `tabLook`, `EDGE_TAB`): use `SectionTabs` for a page's parts and `BoardSections` for a list's, and never draw a grey bar with a white pill by hand. The status boxes under a list's tabs (`BoardTiles`) stay as they are, and so does a choice that is not a tab, such as Light, Dark or System. They all move alike (owner, 2026-12-31: "animation and smoothness consistent"): the pressed tab is lit at once, the line slides to it (`useSlidingLine`), and what is under it rises in a `SectionTabPanel`, also when the server has to answer first (`tab` and `active` are then both the tab shown). A row that leads to pages of their own carries `data-stays`, so it stands still while they change. `tab-look.test.ts` fails when a grey tab bar comes back, or a page draws its tabs or their panel by hand.

## One pace for everything that moves
Owner instruction (2026-12-31, "animation and smoothness consistent"): a colour under the pointer changes with `transition-colors` alone (0.15s, from the theme), and what opens, turns, fills or zooms takes `duration-[240ms]`. No `duration-200`, `duration-300` or `ease-out` by hand. The side menu and the wallet's balance pill keep the pace the owner chose for them. `one-pace.test.ts` fails on any other.

## Filters stand beside the search when they all fit
Owner instruction (2026-12-31, D155): on every list the filters stand on the search's own line when all of them fit there with the search at its full width (20rem). If not, all of them stay together on the next line; the search is never made small for them, and never some up and some down. `DataTable` does it by itself (`data-table-controls` and `data-table-filters` in `app.css`): hand it the controls and give a menu no fixed width, for it takes what it says and shares what is left, up to 13rem. The buttons at the end (Export, Columns) stay on the first line. What a filter button opens (More filters) goes in `UnderFilters`, on a full line of its own: inside the filters' box it would count as wide and send them down. A search row drawn by hand (the catalogue) follows the same rule: the filters in one `flex-auto` box beside a search of fixed width.
