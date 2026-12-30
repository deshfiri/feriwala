import { createLucideIcon, type IconNode, type LucideIcon } from 'lucide-react';

/**
 * Every icon Banij shows (the owner, 2026-12-30: "a consistent rounded outline
 * icon system", the same in all the panels). A screen takes its icons from here
 * and never from `lucide-react`; only the vendored `components/ui` does.
 *
 * All follow the same rules, so they read as one set. On the 24 grid a drawing
 * fills 3 to 21; an outer corner is 4 and an inner one 2; it is an outline with
 * round ends, and holds no more inside than still reads at 18px. The weight of
 * the line is not set here: `app.css` gives one weight to every icon.
 *
 * One thing has one icon wherever it is shown, the one its menu entry has: an
 * order is `ClipboardList`, a product and the catalogue `BookMarked`, a vendor's
 * listing `Tag`, the inventory `StockBoxes`, stock `Boxes`, a vendor `Factory`, a
 * customer `Contact`, a website `MonitorSmartphone`, a delivery `PackageSend`, a
 * return `PackageReturn`, an invoice `ReceiptText`, a payable `Coins`, a
 * withdrawal `Banknote`, support `LifeBuoy`, the Partner Network `Network`.
 *
 * They carry the names Lucide gives the same things and are Lucide components,
 * so anything that takes a `LucideIcon` takes them. A new one is drawn below, or
 * added to Lucide's list when its drawing there already follows the rules.
 */
const icon = (name: string, drawing: IconNode): LucideIcon =>
    createLucideIcon(
        name,
        drawing.map(([tag, attributes], index) => [
            tag,
            { ...attributes, key: `${index}` },
        ]),
    );

export type { LucideIcon };

/**
 * Lucide's own drawings that already follow the rules, and two the owner asked to
 * keep as the menu had them: `Library` and `MonitorSmartphone` (2026-12-30).
 */
export {
    AlarmClock,
    AlertCircle,
    AlertTriangle,
    AlignCenter,
    AlignJustify,
    AlignLeft,
    AlignRight,
    ArrowDown,
    ArrowDownRight,
    ArrowLeft,
    ArrowLeftRight,
    ArrowRight,
    ArrowRightLeft,
    ArrowUp,
    ArrowUpCircle,
    ArrowUpDown,
    ArrowUpRight,
    BadgeCheck,
    Ban,
    Bell,
    BellOff,
    BellRing,
    Bike,
    Bold,
    Check,
    CheckCheck,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronUp,
    ChevronsUpDown,
    Circle,
    CircleAlert,
    CircleCheck,
    CircleCheckBig,
    CircleDashed,
    CircleDot,
    CircleHelp,
    CircleOff,
    CirclePause,
    CircleSlash,
    Clock,
    CornerDownRight,
    Eye,
    EyeOff,
    Flag,
    Hash,
    Heading2,
    Heading3,
    Heading4,
    Hourglass,
    Infinity,
    Info,
    Italic,
    Languages,
    Library,
    Link,
    Link2,
    List,
    ListOrdered,
    Loader2,
    LoaderCircle,
    Maximize,
    MessageCircle,
    Minus,
    MonitorSmartphone,
    Moon,
    MoreHorizontal,
    Palette,
    Paperclip,
    Pause,
    PauseCircle,
    Phone,
    PhoneCall,
    Pilcrow,
    Plus,
    Pointer,
    Power,
    PowerOff,
    Quote,
    Radar,
    Redo2,
    RemoveFormatting,
    Repeat,
    Rocket,
    RotateCcw,
    RotateCw,
    Scale,
    ScanLine,
    Search,
    SearchX,
    SendHorizontal,
    Settings,
    Shuffle,
    Sparkles,
    Star,
    Strikethrough,
    Sun,
    TimerOff,
    TrendingUp,
    TriangleAlert,
    Type,
    Underline,
    Unlink,
    Wand2,
    WifiOff,
    Wrench,
    X,
    XCircle,
    ZoomIn,
    ZoomOut,
} from 'lucide-react';

export const BookMarked = icon('BookMarked', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['path', { d: 'M8 3.5v17' }],
    [
        'path',
        {
            d: 'M12 3.5v6.2a.6.6 0 0 0 .98.46l1.52-1.26 1.52 1.26a.6.6 0 0 0 .98-.46V3.5',
        },
    ],
]);

export const Boxes = icon('Boxes', [
    ['rect', { x: '8.25', y: '3.5', width: '7.5', height: '7', rx: '2.25' }],
    ['rect', { x: '3.5', y: '13.5', width: '7', height: '7', rx: '2.25' }],
    ['rect', { x: '13.5', y: '13.5', width: '7', height: '7', rx: '2.25' }],
]);

export const StockBoxes = icon('StockBoxes', [
    [
        'path',
        {
            d: 'M7.25 12V5.75A2.75 2.75 0 0 1 10 3h4a2.75 2.75 0 0 1 2.75 2.75V12',
        },
    ],
    ['rect', { x: '3', y: '12', width: '18', height: '9', rx: '3' }],
    ['path', { d: 'M12 12v9' }],
    ['path', { d: 'M10.75 6.75h2.5' }],
    ['path', { d: 'M6.25 15.75h2.5' }],
    ['path', { d: 'M15.25 15.75h2.5' }],
]);

export const Activity = icon('Activity', [
    [
        'path',
        {
            d: 'M3 12h3.2a1.5 1.5 0 0 0 1.4-1l1.9-5.3a.6.6 0 0 1 1.1 0l3.3 12.6a.6.6 0 0 0 1.1 0l1.6-5.3a1.5 1.5 0 0 1 1.4-1h3',
        },
    ],
]);

export const Archive = icon('Archive', [
    ['rect', { x: '3', y: '4', width: '18', height: '5', rx: '2' }],
    ['path', { d: 'M4.5 9v7.5a4 4 0 0 0 4 4h7a4 4 0 0 0 4-4V9' }],
    ['path', { d: 'M10 13h4' }],
]);

export const ArchiveRestore = icon('ArchiveRestore', [
    ['rect', { x: '3', y: '4', width: '18', height: '5', rx: '2' }],
    ['path', { d: 'M4.5 9v7.5a4 4 0 0 0 4 4h7a4 4 0 0 0 4-4V9' }],
    ['path', { d: 'M12 17.25v-5' }],
    ['path', { d: 'm9.75 14.25 2.25-2.25 2.25 2.25' }],
]);

export const ArchiveX = icon('ArchiveX', [
    ['rect', { x: '3', y: '4', width: '18', height: '5', rx: '2' }],
    ['path', { d: 'M4.5 9v7.5a4 4 0 0 0 4 4h7a4 4 0 0 0 4-4V9' }],
    ['path', { d: 'm10 12.75 4 4' }],
    ['path', { d: 'm14 12.75-4 4' }],
]);

export const Banknote = icon('Banknote', [
    ['rect', { x: '3', y: '5.5', width: '18', height: '13', rx: '4' }],
    ['circle', { cx: '12', cy: '12', r: '2.5' }],
    ['path', { d: 'M6.75 12h.01' }],
    ['path', { d: 'M17.25 12h.01' }],
]);

export const BookmarkPlus = icon('BookmarkPlus', [
    [
        'path',
        {
            d: 'M5.5 7a4 4 0 0 1 4-4h5a4 4 0 0 1 4 4v12.6a1.2 1.2 0 0 1-1.9 1L12 17.6l-4.6 3a1.2 1.2 0 0 1-1.9-1z',
        },
    ],
    ['path', { d: 'M12 7.5v5' }],
    ['path', { d: 'M9.5 10h5' }],
]);

export const Bug = icon('Bug', [
    ['rect', { x: '7', y: '8', width: '10', height: '12.5', rx: '5' }],
    ['path', { d: 'M9 8a3 3 0 0 1 6 0' }],
    ['path', { d: 'M3.5 14H7' }],
    ['path', { d: 'M17 14h3.5' }],
    ['path', { d: 'm4.5 8.5 2.9 2' }],
    ['path', { d: 'm19.5 8.5-2.9 2' }],
    ['path', { d: 'm4.5 20 2.9-2' }],
    ['path', { d: 'm19.5 20-2.9-2' }],
]);

export const Building2 = icon('Building2', [
    ['path', { d: 'M5 21V7a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v14' }],
    ['path', { d: 'M3 21h18' }],
    ['path', { d: 'M9.5 8h5' }],
    ['path', { d: 'M9.5 12h5' }],
    ['path', { d: 'M10 21v-3a2 2 0 0 1 4 0v3' }],
]);

export const Calculator = icon('Calculator', [
    ['rect', { x: '4.5', y: '3', width: '15', height: '18', rx: '4' }],
    ['path', { d: 'M8.5 7.5h7' }],
    ['path', { d: 'M8.5 12h.01' }],
    ['path', { d: 'M12 12h.01' }],
    ['path', { d: 'M15.5 12h.01' }],
    ['path', { d: 'M8.5 16h.01' }],
    ['path', { d: 'M12 16h.01' }],
    ['path', { d: 'M15.5 16h.01' }],
]);

export const CalendarCheck = icon('CalendarCheck', [
    ['rect', { x: '3.5', y: '4.5', width: '17', height: '16', rx: '4.5' }],
    ['path', { d: 'M3.5 10h17' }],
    ['path', { d: 'M8 2.75v3.5' }],
    ['path', { d: 'M16 2.75v3.5' }],
    ['path', { d: 'm9.25 15.1 1.9 1.9 3.6-3.7' }],
]);

export const CalendarClock = icon('CalendarClock', [
    [
        'path',
        {
            d: 'M20.5 10V9A4.5 4.5 0 0 0 16 4.5H8A4.5 4.5 0 0 0 3.5 9v7A4.5 4.5 0 0 0 8 20.5h2',
        },
    ],
    ['path', { d: 'M3.5 10h17' }],
    ['path', { d: 'M8 2.75v3.5' }],
    ['path', { d: 'M16 2.75v3.5' }],
    ['circle', { cx: '16.75', cy: '16.75', r: '4.25' }],
    ['path', { d: 'M16.75 14.9v1.85l1.2.9' }],
]);

export const CalendarDays = icon('CalendarDays', [
    ['rect', { x: '3.5', y: '4.5', width: '17', height: '16', rx: '4.5' }],
    ['path', { d: 'M3.5 10h17' }],
    ['path', { d: 'M8 2.75v3.5' }],
    ['path', { d: 'M16 2.75v3.5' }],
    ['path', { d: 'M8 13.75h.01' }],
    ['path', { d: 'M12 13.75h.01' }],
    ['path', { d: 'M16 13.75h.01' }],
    ['path', { d: 'M8 17h.01' }],
    ['path', { d: 'M12 17h.01' }],
]);

export const CalendarX = icon('CalendarX', [
    ['rect', { x: '3.5', y: '4.5', width: '17', height: '16', rx: '4.5' }],
    ['path', { d: 'M3.5 10h17' }],
    ['path', { d: 'M8 2.75v3.5' }],
    ['path', { d: 'M16 2.75v3.5' }],
    ['path', { d: 'm10 13.25 4 4' }],
    ['path', { d: 'm14 13.25-4 4' }],
]);

export const Camera = icon('Camera', [
    [
        'path',
        {
            d: 'M8.9 4.9 8 6.3a1.5 1.5 0 0 1-1.25.7H6.5A3.5 3.5 0 0 0 3 10.5V16a4 4 0 0 0 4 4h10a4 4 0 0 0 4-4v-5.5A3.5 3.5 0 0 0 17.5 7h-.25A1.5 1.5 0 0 1 16 6.3l-.9-1.4a2 2 0 0 0-1.7-.9h-2.8a2 2 0 0 0-1.7.9z',
        },
    ],
    ['circle', { cx: '12', cy: '13', r: '3.25' }],
]);

export const ChartColumn = icon('ChartColumn', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['path', { d: 'M8 16v-3.5' }],
    ['path', { d: 'M12 16V8' }],
    ['path', { d: 'M16 16v-5.5' }],
]);

export const CircleTaka = icon('CircleTaka', [
    ['circle', { cx: '12', cy: '12', r: '9' }],
    [
        'path',
        {
            d: 'M8.75 7.75c1.4-.4 2.25.3 2.25 1.6v4.4a2.5 2.5 0 0 0 5 0c0-.9-.5-1.5-1.25-1.5',
        },
    ],
    ['path', { d: 'M8.5 11.25h5' }],
]);

export const ClipboardCheck = icon('ClipboardCheck', [
    [
        'path',
        {
            d: 'M8.5 4.5a4 4 0 0 0-4 4V17a4 4 0 0 0 4 4h7a4 4 0 0 0 4-4V8.5a4 4 0 0 0-4-4',
        },
    ],
    ['rect', { x: '8.5', y: '2.75', width: '7', height: '3.5', rx: '1.75' }],
    ['path', { d: 'm9 13.6 2.1 2.1 4-4.1' }],
]);

export const ClipboardList = icon('ClipboardList', [
    [
        'path',
        {
            d: 'M8.5 4.5a4 4 0 0 0-4 4V17a4 4 0 0 0 4 4h7a4 4 0 0 0 4-4V8.5a4 4 0 0 0-4-4',
        },
    ],
    ['rect', { x: '8.5', y: '2.75', width: '7', height: '3.5', rx: '1.75' }],
    ['path', { d: 'M8.75 11.5h6.5' }],
    ['path', { d: 'M8.75 15.75h3.5' }],
]);

export const Coins = icon('Coins', [
    ['circle', { cx: '8.75', cy: '8.75', r: '5.75' }],
    ['path', { d: 'M18.3 10.4a5.75 5.75 0 1 1-7.9 7.9' }],
]);

export const Columns3 = icon('Columns3', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['path', { d: 'M9.25 3.5v17' }],
    ['path', { d: 'M14.75 3.5v17' }],
]);

export const Contact = icon('Contact', [
    ['rect', { x: '5', y: '3', width: '15', height: '18', rx: '4' }],
    ['circle', { cx: '12.5', cy: '9.5', r: '2.25' }],
    ['path', { d: 'M8.75 16.75a3.75 3.75 0 0 1 7.5 0' }],
    ['path', { d: 'M3 8.5h2' }],
    ['path', { d: 'M3 15.5h2' }],
]);

export const Container = icon('Container', [
    ['rect', { x: '3', y: '5', width: '18', height: '14', rx: '4' }],
    ['path', { d: 'M8 9.5v5' }],
    ['path', { d: 'M12 9.5v5' }],
    ['path', { d: 'M16 9.5v5' }],
]);

export const Copy = icon('Copy', [
    ['rect', { x: '8.5', y: '8.5', width: '12', height: '12', rx: '3.5' }],
    [
        'path',
        {
            d: 'M15.5 5.5a3.5 3.5 0 0 0-3-2H7A3.5 3.5 0 0 0 3.5 7v5.5a3.5 3.5 0 0 0 2 3',
        },
    ],
]);

export const CreditCard = icon('CreditCard', [
    ['rect', { x: '3', y: '5', width: '18', height: '14', rx: '4' }],
    ['path', { d: 'M3 10h18' }],
    ['path', { d: 'M7 15h3' }],
]);

export const DatabaseBackup = icon('DatabaseBackup', [
    ['ellipse', { cx: '12', cy: '6', rx: '7.5', ry: '2.75' }],
    ['path', { d: 'M4.5 6v12c0 1.5 3.4 2.75 7.5 2.75s7.5-1.25 7.5-2.75V6' }],
    ['path', { d: 'M4.5 12c0 1.5 3.4 2.75 7.5 2.75s7.5-1.25 7.5-2.75' }],
]);

export const Download = icon('Download', [
    ['path', { d: 'M12 3.5v11' }],
    ['path', { d: 'm7.5 10.25 4.5 4.5 4.5-4.5' }],
    [
        'path',
        { d: 'M3.5 16.5v.5A3.5 3.5 0 0 0 7 20.5h10a3.5 3.5 0 0 0 3.5-3.5v-.5' },
    ],
]);

export const ExternalLink = icon('ExternalLink', [
    ['path', { d: 'M14 3.5h6.5V10' }],
    ['path', { d: 'm20.5 3.5-9 9' }],
    [
        'path',
        {
            d: 'M18.5 14v2a4.5 4.5 0 0 1-4.5 4.5H8A4.5 4.5 0 0 1 3.5 16v-6A4.5 4.5 0 0 1 8 5.5h2',
        },
    ],
]);

export const Factory = icon('Factory', [
    [
        'path',
        {
            d: 'M3.5 6v10.5a4 4 0 0 0 4 4h9a4 4 0 0 0 4-4V9.4a1 1 0 0 0-1.6-.8l-4.4 3.2V9.4a1 1 0 0 0-1.6-.8l-4.4 3.2V6a2.5 2.5 0 0 0-5 0z',
        },
    ],
    ['path', { d: 'M8.5 16h7' }],
]);

export const FileCheck2 = icon('FileCheck2', [
    [
        'path',
        { d: 'M13.5 3h-5a4 4 0 0 0-4 4v10a4 4 0 0 0 4 4h7a4 4 0 0 0 4-4V9z' },
    ],
    ['path', { d: 'M13.5 3v4a2 2 0 0 0 2 2h4' }],
    ['path', { d: 'm9 14.75 2.1 2.1 4-4.1' }],
]);

export const FileClock = icon('FileClock', [
    ['path', { d: 'M19.5 10V9l-6-6h-5a4 4 0 0 0-4 4v10a4 4 0 0 0 4 4H10' }],
    ['path', { d: 'M13.5 3v4a2 2 0 0 0 2 2h4' }],
    ['circle', { cx: '16.75', cy: '16.75', r: '4.25' }],
    ['path', { d: 'M16.75 14.9v1.85l1.2.9' }],
]);

export const FileStack = icon('FileStack', [
    [
        'path',
        {
            d: 'M15 3h-3.5A3.5 3.5 0 0 0 8 6.5v7a3.5 3.5 0 0 0 3.5 3.5H17a3.5 3.5 0 0 0 3.5-3.5v-5z',
        },
    ],
    ['path', { d: 'M15 3v3.5a2 2 0 0 0 2 2h3.5' }],
    ['path', { d: 'M4 8v9a4 4 0 0 0 4 4h7.5' }],
]);

export const FileText = icon('FileText', [
    [
        'path',
        { d: 'M13.5 3h-5a4 4 0 0 0-4 4v10a4 4 0 0 0 4 4h7a4 4 0 0 0 4-4V9z' },
    ],
    ['path', { d: 'M13.5 3v4a2 2 0 0 0 2 2h4' }],
    ['path', { d: 'M8.75 13h6.5' }],
    ['path', { d: 'M8.75 16.75h3.5' }],
]);

export const Film = icon('Film', [
    ['rect', { x: '3', y: '4.5', width: '18', height: '15', rx: '4' }],
    [
        'path',
        {
            d: 'M10.25 9.5v5a.6.6 0 0 0 .9.5l4-2.5a.6.6 0 0 0 0-1l-4-2.5a.6.6 0 0 0-.9.5z',
        },
    ],
]);

export const FolderTree = icon('FolderTree', [
    [
        'path',
        {
            d: 'M3.5 7.75A3.75 3.75 0 0 1 7.25 4h2.1a3 3 0 0 1 2.35 1.1l.6.8A3 3 0 0 0 14.65 7h2.1a3.75 3.75 0 0 1 3.75 3.75V16a4 4 0 0 1-4 4h-9a4 4 0 0 1-4-4z',
        },
    ],
    ['path', { d: 'M8 15.5h4' }],
]);

export const GalleryHorizontalEnd = icon('GalleryHorizontalEnd', [
    ['rect', { x: '10', y: '3.5', width: '11', height: '17', rx: '4' }],
    ['path', { d: 'M6.5 5.5v13' }],
    ['path', { d: 'M3 8v8' }],
]);

export const Gauge = icon('Gauge', [
    ['path', { d: 'M5.5 19a9 9 0 1 1 13 0' }],
    ['path', { d: 'm12 13 3.5-4' }],
]);

export const Globe = icon('Globe', [
    ['circle', { cx: '12', cy: '12', r: '9' }],
    ['path', { d: 'M3 12h18' }],
    [
        'path',
        {
            d: 'M12 3c2.5 2.5 3.75 5.5 3.75 9S14.5 18.5 12 21c-2.5-2.5-3.75-5.5-3.75-9S9.5 5.5 12 3z',
        },
    ],
]);

export const GraduationCap = icon('GraduationCap', [
    [
        'path',
        {
            d: 'M10.6 4.6a3.5 3.5 0 0 1 2.8 0l7 3.1a1.1 1.1 0 0 1 0 2l-7 3.1a3.5 3.5 0 0 1-2.8 0l-7-3.1a1.1 1.1 0 0 1 0-2z',
        },
    ],
    [
        'path',
        {
            d: 'M6.5 11.5v4.1a2.5 2.5 0 0 0 1.4 2.25 9.3 9.3 0 0 0 8.2 0 2.5 2.5 0 0 0 1.4-2.25v-4.1',
        },
    ],
    ['path', { d: 'M21 9v5.5' }],
]);

export const HandCoins = icon('HandCoins', [
    ['circle', { cx: '15', cy: '6.75', r: '3.5' }],
    [
        'path',
        { d: 'M3 13.5h2.7a4 4 0 0 1 2.4.8l.9.7h3a1.75 1.75 0 0 1 0 3.5H9.25' },
    ],
    [
        'path',
        {
            d: 'm13.6 17.5 4.5-2.4a1.7 1.7 0 0 1 1.7 2.95l-5.4 3.1a4.5 4.5 0 0 1-3.5.4L3 19.4',
        },
    ],
]);

export const Handshake = icon('Handshake', [
    ['circle', { cx: '9.5', cy: '7.5', r: '4' }],
    ['path', { d: 'M2.75 20.25a6.75 6 0 0 1 7.5-5.7' }],
    ['circle', { cx: '17', cy: '16.75', r: '4' }],
    ['path', { d: 'M17 15.5V18' }],
]);

export const HardDrive = icon('HardDrive', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '7.25', rx: '3' }],
    ['rect', { x: '3.5', y: '13.25', width: '17', height: '7.25', rx: '3' }],
    ['path', { d: 'M7.5 7.1h.01' }],
    ['path', { d: 'M7.5 16.9h.01' }],
]);

export const History = icon('History', [
    ['path', { d: 'M3.5 4v4.5H8' }],
    ['path', { d: 'M3.9 8.5A9 9 0 1 1 3 12' }],
    ['path', { d: 'M12 7.5V12l3 2' }],
]);

export const House = icon('House', [
    [
        'path',
        {
            d: 'M4 11.2a3.5 3.5 0 0 1 1.3-2.7l4.5-3.7a3.5 3.5 0 0 1 4.4 0l4.5 3.7a3.5 3.5 0 0 1 1.3 2.7V17a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4z',
        },
    ],
    ['path', { d: 'M9.5 21v-3.5a2.5 2.5 0 0 1 5 0V21' }],
]);

export const IdCard = icon('IdCard', [
    ['rect', { x: '3', y: '4.5', width: '18', height: '15', rx: '4' }],
    ['circle', { cx: '8.5', cy: '10.5', r: '1.9' }],
    ['path', { d: 'M5.75 15.9a2.9 2.9 0 0 1 5.5 0' }],
    ['path', { d: 'M14.5 10h3' }],
    ['path', { d: 'M14.5 14h3' }],
]);

export const Image = icon('Image', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['circle', { cx: '8.75', cy: '8.75', r: '1.75' }],
    ['path', { d: 'm20.5 14.75-1.75-1.75a2.75 2.75 0 0 0-3.9 0l-7.3 7.4' }],
]);

export const ImageOff = icon('ImageOff', [
    ['path', { d: 'm3 3 18 18' }],
    ['path', { d: 'M8.2 3.5H16A4.5 4.5 0 0 1 20.5 8v7.8' }],
    [
        'path',
        {
            d: 'M4.6 5A4.5 4.5 0 0 0 3.5 8v8A4.5 4.5 0 0 0 8 20.5h8a4.5 4.5 0 0 0 3-1.15',
        },
    ],
    ['path', { d: 'm7.55 20.4 5.9-6' }],
]);

export const ImagePlus = icon('ImagePlus', [
    [
        'path',
        {
            d: 'M20.5 11.5V16a4.5 4.5 0 0 1-4.5 4.5H8A4.5 4.5 0 0 1 3.5 16V8A4.5 4.5 0 0 1 8 3.5h4.5',
        },
    ],
    ['circle', { cx: '8.75', cy: '8.75', r: '1.75' }],
    ['path', { d: 'm20.5 14.75-1.75-1.75a2.75 2.75 0 0 0-3.9 0l-7.3 7.4' }],
    ['path', { d: 'M18.25 3v5.5' }],
    ['path', { d: 'M15.5 5.75H21' }],
]);

export const ImageUp = icon('ImageUp', [
    [
        'path',
        {
            d: 'M20.5 11.5V8A4.5 4.5 0 0 0 16 3.5H8A4.5 4.5 0 0 0 3.5 8v8A4.5 4.5 0 0 0 8 20.5h5',
        },
    ],
    ['circle', { cx: '8.75', cy: '8.75', r: '1.75' }],
    ['path', { d: 'm7.55 20.4 5.2-5.3' }],
    ['path', { d: 'M18 21v-6.25' }],
    ['path', { d: 'm15.5 17 2.5-2.5 2.5 2.5' }],
]);

export const Inbox = icon('Inbox', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    [
        'path',
        {
            d: 'M3.5 13.5h4.2a1.5 1.5 0 0 1 1.3.8l.5 1a1.5 1.5 0 0 0 1.3.7h2.4a1.5 1.5 0 0 0 1.3-.7l.5-1a1.5 1.5 0 0 1 1.3-.8h4.2',
        },
    ],
]);

export const KeyRound = icon('KeyRound', [
    ['circle', { cx: '8', cy: '16', r: '4.75' }],
    ['path', { d: 'M11.4 12.6 20 4' }],
    ['path', { d: 'm16.25 7.75 3 3' }],
]);

export const Landmark = icon('Landmark', [
    [
        'path',
        {
            d: 'M10.4 3.7a3.2 3.2 0 0 1 3.2 0l6.1 3.5a1.65 1.65 0 0 1-.8 3.1H5.1a1.65 1.65 0 0 1-.8-3.1z',
        },
    ],
    ['path', { d: 'M7 10.3v6.5' }],
    ['path', { d: 'M12 10.3v6.5' }],
    ['path', { d: 'M17 10.3v6.5' }],
    ['path', { d: 'M4 20.75h16' }],
]);

export const Layers = icon('Layers', [
    [
        'path',
        {
            d: 'M10.4 3.6a3.5 3.5 0 0 1 3.2 0l6.2 3.1a1.3 1.3 0 0 1 0 2.4l-6.2 3.1a3.5 3.5 0 0 1-3.2 0L4.2 9.1a1.3 1.3 0 0 1 0-2.4z',
        },
    ],
    ['path', { d: 'm3.5 12.75 6.9 3.45a3.5 3.5 0 0 0 3.2 0l6.9-3.45' }],
    ['path', { d: 'm3.5 16.9 6.9 3.45a3.5 3.5 0 0 0 3.2 0l6.9-3.45' }],
]);

export const LayoutGrid = icon('LayoutGrid', [
    ['rect', { x: '3.5', y: '3.5', width: '7', height: '7', rx: '2.25' }],
    ['rect', { x: '13.5', y: '3.5', width: '7', height: '7', rx: '2.25' }],
    ['rect', { x: '3.5', y: '13.5', width: '7', height: '7', rx: '2.25' }],
    ['rect', { x: '13.5', y: '13.5', width: '7', height: '7', rx: '2.25' }],
]);

export const LayoutList = icon('LayoutList', [
    ['rect', { x: '3.5', y: '3.5', width: '7', height: '7', rx: '2.25' }],
    ['rect', { x: '3.5', y: '13.5', width: '7', height: '7', rx: '2.25' }],
    ['path', { d: 'M14 5.25h6.5' }],
    ['path', { d: 'M14 8.75h4' }],
    ['path', { d: 'M14 15.25h6.5' }],
    ['path', { d: 'M14 18.75h4' }],
]);

export const LifeBuoy = icon('LifeBuoy', [
    [
        'path',
        {
            d: 'M7.5 4h9A4.5 4.5 0 0 1 21 8.5v5a4.5 4.5 0 0 1-4.5 4.5H12l-3.7 2.8a.8.8 0 0 1-1.3-.65V18a4.5 4.5 0 0 1-4-4.5v-5A4.5 4.5 0 0 1 7.5 4z',
        },
    ],
    ['path', { d: 'M10 9.1a2.1 2.1 0 1 1 3.1 1.85c-.7.4-1.1.75-1.1 1.4' }],
    ['path', { d: 'M12 14.9h.01' }],
]);

export const ListChecks = icon('ListChecks', [
    ['path', { d: 'm3.5 6.75 1.6 1.6L8 5.25' }],
    ['path', { d: 'm3.5 16.5 1.6 1.6L8 15' }],
    ['path', { d: 'M12.5 7h8' }],
    ['path', { d: 'M12.5 16.75h8' }],
]);

export const Lock = icon('Lock', [
    ['rect', { x: '4.5', y: '10', width: '15', height: '11', rx: '4' }],
    ['path', { d: 'M12 14.5v2' }],
    ['path', { d: 'M8 10V7a4 4 0 0 1 8 0v3' }],
]);

export const LockKeyhole = Lock;

export const LogOut = icon('LogOut', [
    ['path', { d: 'M10 3.5H8A4.5 4.5 0 0 0 3.5 8v8A4.5 4.5 0 0 0 8 20.5h2' }],
    ['path', { d: 'M9.5 12h11' }],
    ['path', { d: 'm16.25 7.75 4.25 4.25-4.25 4.25' }],
]);

export const Mail = icon('Mail', [
    ['rect', { x: '3', y: '4.5', width: '18', height: '15', rx: '4' }],
    ['path', { d: 'm7 9 3.2 2.5a3 3 0 0 0 3.6 0L17 9' }],
]);

export const MailCheck = icon('MailCheck', [
    [
        'path',
        { d: 'M21 11V8.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v7a4 4 0 0 0 4 4h4.5' },
    ],
    ['path', { d: 'm7 9 3.2 2.5a3 3 0 0 0 3.6 0L17 9' }],
    ['path', { d: 'm15.25 17.75 2 2 3.75-4' }],
]);

export const MapPin = icon('MapPin', [
    [
        'path',
        {
            d: 'M19.5 10.5c0 4-3.6 7.7-6 9.8a2.3 2.3 0 0 1-3 0c-2.4-2.1-6-5.8-6-9.8a7.5 7.5 0 0 1 15 0z',
        },
    ],
    ['circle', { cx: '12', cy: '10.5', r: '2.5' }],
]);

export const MapPinned = icon('MapPinned', [
    [
        'path',
        {
            d: 'M17.25 8.25c0 2.8-2.4 5.3-4.1 6.8a1.75 1.75 0 0 1-2.3 0c-1.7-1.5-4.1-4-4.1-6.8a5.25 5.25 0 0 1 10.5 0z',
        },
    ],
    ['circle', { cx: '12', cy: '8.25', r: '1.6' }],
    [
        'path',
        {
            d: 'M6.25 14.5 4.3 17.6A2 2 0 0 0 6 20.75h12a2 2 0 0 0 1.7-3.15l-1.95-3.1',
        },
    ],
]);

export const Megaphone = icon('Megaphone', [
    [
        'path',
        {
            d: 'M18.2 4.3 8.7 7.5H6.5a3.5 3.5 0 0 0 0 7h2.2l9.5 3.2a1.4 1.4 0 0 0 1.8-1.3V5.6a1.4 1.4 0 0 0-1.8-1.3z',
        },
    ],
    ['path', { d: 'M7.5 14.5V18a2.5 2.5 0 0 0 5 0v-2.2' }],
]);

export const Menu = icon('Menu', [
    ['path', { d: 'M4 6.5h16' }],
    ['path', { d: 'M4 12h16' }],
    ['path', { d: 'M4 17.5h16' }],
]);

export const MessageSquare = icon('MessageSquare', [
    [
        'path',
        {
            d: 'M7.5 4h9A4.5 4.5 0 0 1 21 8.5v5a4.5 4.5 0 0 1-4.5 4.5H12l-3.7 2.8a.8.8 0 0 1-1.3-.65V18a4.5 4.5 0 0 1-4-4.5v-5A4.5 4.5 0 0 1 7.5 4z',
        },
    ],
]);

export const MessageSquareLock = icon('MessageSquareLock', [
    [
        'path',
        {
            d: 'M7.5 4h9A4.5 4.5 0 0 1 21 8.5v5a4.5 4.5 0 0 1-4.5 4.5H12l-3.7 2.8a.8.8 0 0 1-1.3-.65V18a4.5 4.5 0 0 1-4-4.5v-5A4.5 4.5 0 0 1 7.5 4z',
        },
    ],
    ['rect', { x: '9.25', y: '10.5', width: '5.5', height: '4', rx: '1.5' }],
    ['path', { d: 'M10.25 10.5V9.25a1.75 1.75 0 0 1 3.5 0v1.25' }],
]);

export const MessageSquareQuote = icon('MessageSquareQuote', [
    [
        'path',
        {
            d: 'M7.5 4h9A4.5 4.5 0 0 1 21 8.5v5a4.5 4.5 0 0 1-4.5 4.5H12l-3.7 2.8a.8.8 0 0 1-1.3-.65V18a4.5 4.5 0 0 1-4-4.5v-5A4.5 4.5 0 0 1 7.5 4z',
        },
    ],
    ['path', { d: 'M8 9h8' }],
    ['path', { d: 'M8 13h4' }],
]);

export const MessageSquareText = MessageSquareQuote;

export const Monitor = icon('Monitor', [
    ['rect', { x: '3', y: '3.75', width: '18', height: '13', rx: '4' }],
    ['path', { d: 'M12 16.75v3.75' }],
    ['path', { d: 'M8 20.5h8' }],
]);

export const Network = icon('Network', [
    ['circle', { cx: '12', cy: '5.75', r: '2.75' }],
    ['circle', { cx: '5.75', cy: '18.25', r: '2.75' }],
    ['circle', { cx: '18.25', cy: '18.25', r: '2.75' }],
    ['path', { d: 'M12 8.5V12' }],
    ['path', { d: 'M5.75 15.5v-.5a3 3 0 0 1 3-3h6.5a3 3 0 0 1 3 3v.5' }],
]);

export const Package = icon('Package', [
    [
        'path',
        {
            d: 'M10.25 3.45a3.5 3.5 0 0 1 3.5 0l5 2.85a3.5 3.5 0 0 1 1.75 3.05v5.3a3.5 3.5 0 0 1-1.75 3.05l-5 2.85a3.5 3.5 0 0 1-3.5 0l-5-2.85a3.5 3.5 0 0 1-1.75-3.05v-5.3A3.5 3.5 0 0 1 5.25 6.3z',
        },
    ],
    ['path', { d: 'M4.1 7.5 12 12l7.9-4.5' }],
    ['path', { d: 'M12 12v9' }],
]);

export const PackageCheck = icon('PackageCheck', [
    [
        'path',
        {
            d: 'M20.5 11V9.35a3.5 3.5 0 0 0-1.75-3.05l-5-2.85a3.5 3.5 0 0 0-3.5 0l-5 2.85A3.5 3.5 0 0 0 3.5 9.35v5.3a3.5 3.5 0 0 0 1.75 3.05l5 2.85a3.5 3.5 0 0 0 1.75.45',
        },
    ],
    ['path', { d: 'M4.1 7.5 12 12l7.9-4.5' }],
    ['path', { d: 'M12 12v9' }],
    ['path', { d: 'm15.5 17.75 2 2 3.75-4' }],
]);

export const PackageMinus = icon('PackageMinus', [
    [
        'path',
        {
            d: 'M20.5 11V9.35a3.5 3.5 0 0 0-1.75-3.05l-5-2.85a3.5 3.5 0 0 0-3.5 0l-5 2.85A3.5 3.5 0 0 0 3.5 9.35v5.3a3.5 3.5 0 0 0 1.75 3.05l5 2.85a3.5 3.5 0 0 0 1.75.45',
        },
    ],
    ['path', { d: 'M4.1 7.5 12 12l7.9-4.5' }],
    ['path', { d: 'M12 12v9' }],
    ['path', { d: 'M15.75 18h5.5' }],
]);

export const PackageOpen = icon('PackageOpen', [
    [
        'path',
        {
            d: 'M20.5 11V9.35a3.5 3.5 0 0 0-1.75-3.05l-5-2.85a3.5 3.5 0 0 0-3.5 0l-5 2.85A3.5 3.5 0 0 0 3.5 9.35v5.3a3.5 3.5 0 0 0 1.75 3.05l5 2.85a3.5 3.5 0 0 0 1.75.45',
        },
    ],
    ['path', { d: 'M4.1 7.5 12 12l7.9-4.5' }],
    ['path', { d: 'M12 12v9' }],
    ['path', { d: 'M18.25 14.75v6' }],
    ['path', { d: 'm16 18.5 2.25 2.25 2.25-2.25' }],
]);

export const PackagePlus = icon('PackagePlus', [
    [
        'path',
        {
            d: 'M20.5 11V9.35a3.5 3.5 0 0 0-1.75-3.05l-5-2.85a3.5 3.5 0 0 0-3.5 0l-5 2.85A3.5 3.5 0 0 0 3.5 9.35v5.3a3.5 3.5 0 0 0 1.75 3.05l5 2.85a3.5 3.5 0 0 0 1.75.45',
        },
    ],
    ['path', { d: 'M4.1 7.5 12 12l7.9-4.5' }],
    ['path', { d: 'M12 12v9' }],
    ['path', { d: 'M18.5 15.25v5.5' }],
    ['path', { d: 'M15.75 18h5.5' }],
]);

export const PackageReturn = icon('PackageReturn', [
    [
        'path',
        {
            d: 'M20.5 11V9.35a3.5 3.5 0 0 0-1.75-3.05l-5-2.85a3.5 3.5 0 0 0-3.5 0l-5 2.85A3.5 3.5 0 0 0 3.5 9.35v5.3a3.5 3.5 0 0 0 1.75 3.05l5 2.85a3.5 3.5 0 0 0 1.75.45',
        },
    ],
    ['path', { d: 'M4.1 7.5 12 12l7.9-4.5' }],
    ['path', { d: 'M12 12v9' }],
    ['path', { d: 'M21.25 18h-5.5' }],
    ['path', { d: 'm18 15.75-2.25 2.25L18 20.25' }],
]);

export const PackageSearch = icon('PackageSearch', [
    [
        'path',
        {
            d: 'M20.5 11V9.35a3.5 3.5 0 0 0-1.75-3.05l-5-2.85a3.5 3.5 0 0 0-3.5 0l-5 2.85A3.5 3.5 0 0 0 3.5 9.35v5.3a3.5 3.5 0 0 0 1.75 3.05l5 2.85a3.5 3.5 0 0 0 1.75.45',
        },
    ],
    ['path', { d: 'M4.1 7.5 12 12l7.9-4.5' }],
    ['path', { d: 'M12 12v9' }],
    ['circle', { cx: '17.5', cy: '17', r: '2.5' }],
    ['path', { d: 'm19.35 18.85 1.9 1.9' }],
]);

export const PackageX = icon('PackageX', [
    [
        'path',
        {
            d: 'M20.5 11V9.35a3.5 3.5 0 0 0-1.75-3.05l-5-2.85a3.5 3.5 0 0 0-3.5 0l-5 2.85A3.5 3.5 0 0 0 3.5 9.35v5.3a3.5 3.5 0 0 0 1.75 3.05l5 2.85a3.5 3.5 0 0 0 1.75.45',
        },
    ],
    ['path', { d: 'M4.1 7.5 12 12l7.9-4.5' }],
    ['path', { d: 'M12 12v9' }],
    ['path', { d: 'm16 15.75 4.5 4.5' }],
    ['path', { d: 'm20.5 15.75-4.5 4.5' }],
]);

export const PanelLeftClose = icon('PanelLeftClose', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['path', { d: 'M9.25 3.5v17' }],
    ['path', { d: 'm16.25 9.25-2.75 2.75 2.75 2.75' }],
]);

export const PanelLeftOpen = icon('PanelLeftOpen', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['path', { d: 'M9.25 3.5v17' }],
    ['path', { d: 'm13.5 9.25 2.75 2.75-2.75 2.75' }],
]);

export const PanelRight = icon('PanelRight', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['path', { d: 'M14.75 3.5v17' }],
]);

export const PenLine = icon('PenLine', [
    [
        'path',
        {
            d: 'M15.2 4.8a2.83 2.83 0 0 1 4 4L9 19l-4.2 1.1a.7.7 0 0 1-.9-.9L5 15z',
        },
    ],
    ['path', { d: 'M13.5 20.5h7' }],
]);

export const Pencil = icon('Pencil', [
    [
        'path',
        {
            d: 'M15.2 4.8a2.83 2.83 0 0 1 4 4L9 19l-4.2 1.1a.7.7 0 0 1-.9-.9L5 15z',
        },
    ],
    ['path', { d: 'm13 7 4 4' }],
]);

export const Percent = icon('Percent', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['path', { d: 'm15 9-6 6' }],
    ['path', { d: 'M9 9h.01' }],
    ['path', { d: 'M15 15h.01' }],
]);

export const Play = icon('Play', [
    [
        'path',
        {
            d: 'M7 5.9v12.2a1.9 1.9 0 0 0 2.9 1.6l9.7-6.1a1.9 1.9 0 0 0 0-3.2L9.9 4.3A1.9 1.9 0 0 0 7 5.9z',
        },
    ],
]);

export const PlayCircle = icon('PlayCircle', [
    ['circle', { cx: '12', cy: '12', r: '9' }],
    [
        'path',
        {
            d: 'M10.25 9.5v5a.6.6 0 0 0 .9.5l4-2.5a.6.6 0 0 0 0-1l-4-2.5a.6.6 0 0 0-.9.5z',
        },
    ],
]);

export const PlaySquare = icon('PlaySquare', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    [
        'path',
        {
            d: 'M10.25 9.5v5a.6.6 0 0 0 .9.5l4-2.5a.6.6 0 0 0 0-1l-4-2.5a.6.6 0 0 0-.9.5z',
        },
    ],
]);

export const Printer = icon('Printer', [
    ['path', { d: 'M7 8V6a2.5 2.5 0 0 1 2.5-2.5h5A2.5 2.5 0 0 1 17 6v2' }],
    [
        'path',
        {
            d: 'M7 17.5h-.5A3.5 3.5 0 0 1 3 14v-2.5A3.5 3.5 0 0 1 6.5 8h11a3.5 3.5 0 0 1 3.5 3.5V14a3.5 3.5 0 0 1-3.5 3.5H17',
        },
    ],
    ['rect', { x: '7', y: '13.5', width: '10', height: '7.25', rx: '2.25' }],
]);

export const Receipt = icon('Receipt', [
    [
        'path',
        {
            d: 'M5 7a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v13.5l-2.33-1.6-2.34 1.6L12 18.9l-2.33 1.6-2.34-1.6L5 20.5z',
        },
    ],
    ['path', { d: 'M9 8h6' }],
    ['path', { d: 'M9 12.5h3.5' }],
]);

export const ReceiptText = icon('ReceiptText', [
    [
        'path',
        {
            d: 'M5 7a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v13.5l-2.33-1.6-2.34 1.6L12 18.9l-2.33 1.6-2.34-1.6L5 20.5z',
        },
    ],
    ['path', { d: 'M9 7.5h6' }],
    ['path', { d: 'M9 11h6' }],
    ['path', { d: 'M9 14.5h3' }],
]);

export const RefreshCw = icon('RefreshCw', [
    ['path', { d: 'M20.5 4.5V9H16' }],
    ['path', { d: 'M19.9 9A8.75 8.75 0 0 0 4 9' }],
    ['path', { d: 'M3.5 19.5V15H8' }],
    ['path', { d: 'M4.1 15A8.75 8.75 0 0 0 20 15' }],
]);

export const Save = icon('Save', [
    [
        'path',
        {
            d: 'M8 3.5h6.9a4 4 0 0 1 2.8 1.2l1.6 1.6a4 4 0 0 1 1.2 2.8V16a4.5 4.5 0 0 1-4.5 4.5H8A4.5 4.5 0 0 1 3.5 16V8A4.5 4.5 0 0 1 8 3.5z',
        },
    ],
    ['path', { d: 'M8 20.5V16a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v4.5' }],
    ['path', { d: 'M8.5 3.5V6A1.75 1.75 0 0 0 10.25 7.75h3' }],
]);

export const ScrollText = icon('ScrollText', [
    ['rect', { x: '4.5', y: '3', width: '15', height: '18', rx: '4' }],
    ['path', { d: 'M8.5 8h7' }],
    ['path', { d: 'M8.5 12h7' }],
    ['path', { d: 'M8.5 16h4' }],
]);

export const Send = icon('Send', [
    [
        'path',
        {
            d: 'M18.9 3.6 4.6 8.4a1.4 1.4 0 0 0-.1 2.6l5.9 2.6 2.6 5.9a1.4 1.4 0 0 0 2.6-.1l4.8-14.3a1.2 1.2 0 0 0-1.5-1.5z',
        },
    ],
    ['path', { d: 'm10.4 13.6 3.6-3.6' }],
]);

export const Server = HardDrive;

export const Share2 = icon('Share2', [
    ['circle', { cx: '17.5', cy: '5.75', r: '2.75' }],
    ['circle', { cx: '6.25', cy: '12', r: '2.75' }],
    ['circle', { cx: '17.5', cy: '18.25', r: '2.75' }],
    ['path', { d: 'm8.7 10.7 6.4-3.6' }],
    ['path', { d: 'm8.7 13.3 6.4 3.6' }],
]);

export const ShieldAlert = icon('ShieldAlert', [
    [
        'path',
        {
            d: 'M10.9 3.3a3 3 0 0 1 2.2 0l5 1.9A3 3 0 0 1 20 8v3.6c0 4.3-2.7 7.3-6.9 9.1a2.8 2.8 0 0 1-2.2 0C6.7 18.9 4 15.9 4 11.6V8a3 3 0 0 1 1.9-2.8z',
        },
    ],
    ['path', { d: 'M12 8v4.25' }],
    ['path', { d: 'M12 15.75h.01' }],
]);

export const ShieldCheck = icon('ShieldCheck', [
    [
        'path',
        {
            d: 'M10.9 3.3a3 3 0 0 1 2.2 0l5 1.9A3 3 0 0 1 20 8v3.6c0 4.3-2.7 7.3-6.9 9.1a2.8 2.8 0 0 1-2.2 0C6.7 18.9 4 15.9 4 11.6V8a3 3 0 0 1 1.9-2.8z',
        },
    ],
    ['path', { d: 'm8.75 12 2.2 2.2 4.3-4.4' }],
]);

export const ShieldQuestion = icon('ShieldQuestion', [
    [
        'path',
        {
            d: 'M10.9 3.3a3 3 0 0 1 2.2 0l5 1.9A3 3 0 0 1 20 8v3.6c0 4.3-2.7 7.3-6.9 9.1a2.8 2.8 0 0 1-2.2 0C6.7 18.9 4 15.9 4 11.6V8a3 3 0 0 1 1.9-2.8z',
        },
    ],
    ['path', { d: 'M10 9.25a2.1 2.1 0 1 1 3.1 1.85c-.7.4-1.1.75-1.1 1.4' }],
    ['path', { d: 'M12 15.4h.01' }],
]);

export const ShoppingCart = icon('ShoppingCart', [
    [
        'path',
        {
            d: 'M2.75 3.5h1a2 2 0 0 1 2 1.7l1.2 8.4a2.5 2.5 0 0 0 2.5 2.1h7.2a2.5 2.5 0 0 0 2.4-1.9l1.4-5.4a1.5 1.5 0 0 0-1.5-1.9H6',
        },
    ],
    ['circle', { cx: '9.5', cy: '19.75', r: '1.25' }],
    ['circle', { cx: '16.5', cy: '19.75', r: '1.25' }],
]);

export const SlidersHorizontal = icon('SlidersHorizontal', [
    ['path', { d: 'M3.5 7.5h8.5' }],
    ['circle', { cx: '14.75', cy: '7.5', r: '2.75' }],
    ['path', { d: 'M17.5 7.5h3' }],
    ['path', { d: 'M3.5 16.5h2.25' }],
    ['circle', { cx: '8.5', cy: '16.5', r: '2.75' }],
    ['path', { d: 'M11.25 16.5h9.25' }],
]);

export const Smartphone = icon('Smartphone', [
    ['rect', { x: '6', y: '3', width: '12', height: '18', rx: '3.5' }],
    ['path', { d: 'M11 17.5h2' }],
]);

export const Split = icon('Split', [
    ['path', { d: 'M3.25 12H7c3.5 0 4-6.25 8-6.25h5.25' }],
    ['path', { d: 'M7 12c3.5 0 4 6.25 8 6.25h5.25' }],
    ['path', { d: 'm17.5 3 2.75 2.75-2.75 2.75' }],
    ['path', { d: 'm17.5 15.5 2.75 2.75L17.5 21' }],
]);

export const Square = icon('Square', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
]);

export const Store = icon('Store', [
    ['path', { d: 'M4.5 12v4.5a4 4 0 0 0 4 4h7a4 4 0 0 0 4-4V12' }],
    [
        'path',
        {
            d: 'M6 3.5h12a2 2 0 0 1 1.9 1.3l1.1 3.3a2.7 2.7 0 0 1-5 1.7 2.4 2.4 0 0 1-4 0 2.4 2.4 0 0 1-4 0 2.7 2.7 0 0 1-5-1.7l1.1-3.3A2 2 0 0 1 6 3.5z',
        },
    ],
    ['path', { d: 'M9.5 20.5v-3a2.5 2.5 0 0 1 5 0v3' }],
]);

export const Table = icon('Table', [
    ['rect', { x: '3.5', y: '3.5', width: '17', height: '17', rx: '4.5' }],
    ['path', { d: 'M3.5 9h17' }],
    ['path', { d: 'M3.5 14.75h17' }],
    ['path', { d: 'M12 9v11.5' }],
]);

export const Tag = icon('Tag', [
    [
        'path',
        {
            d: 'M3.5 6A2.5 2.5 0 0 1 6 3.5h5a3 3 0 0 1 2.1.9l6.8 6.8a3 3 0 0 1 0 4.2l-4.5 4.5a3 3 0 0 1-4.2 0l-6.8-6.8a3 3 0 0 1-.9-2.1z',
        },
    ],
    ['circle', { cx: '8.4', cy: '8.4', r: '1.4' }],
]);

export const Tags = icon('Tags', [
    [
        'path',
        {
            d: 'M3 6.5a2.25 2.25 0 0 1 2.25-2.25h4a2.5 2.5 0 0 1 1.77.73l5.9 5.9a2.5 2.5 0 0 1 0 3.54l-3.7 3.7a2.5 2.5 0 0 1-3.54 0l-5.95-5.95A2.5 2.5 0 0 1 3 10.4z',
        },
    ],
    ['path', { d: 'M7.25 8.5h.01' }],
    ['path', { d: 'm15 4.75 4.9 4.9a3.25 3.25 0 0 1 0 4.6l-4.4 4.4' }],
]);

export const TicketPercent = icon('TicketPercent', [
    [
        'path',
        {
            d: 'M3 9a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4v.5a2.5 2.5 0 0 0 0 5v.5a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4v-.5a2.5 2.5 0 0 0 0-5z',
        },
    ],
    ['path', { d: 'm14.5 9.5-5 5' }],
    ['path', { d: 'M9.5 9.5h.01' }],
    ['path', { d: 'M14.5 14.5h.01' }],
]);

export const Trash2 = icon('Trash2', [
    ['path', { d: 'M4 6.5h16' }],
    [
        'path',
        {
            d: 'M9 6.5V5.25A2.25 2.25 0 0 1 11.25 3h1.5A2.25 2.25 0 0 1 15 5.25V6.5',
        },
    ],
    [
        'path',
        {
            d: 'm5.75 6.5.75 10.75a4 4 0 0 0 4 3.75h3a4 4 0 0 0 4-3.75l.75-10.75',
        },
    ],
    ['path', { d: 'M10 11v5' }],
    ['path', { d: 'M14 11v5' }],
]);

export const PackageSend = icon('PackageSend', [
    [
        'path',
        {
            d: 'M20.5 10.5V9.2a4 4 0 0 0-.65-2.2l-1.2-1.85a3.5 3.5 0 0 0-2.95-1.65H8.3a3.5 3.5 0 0 0-2.95 1.65L4.15 7a4 4 0 0 0-.65 2.2v7.3a4 4 0 0 0 4 4H12',
        },
    ],
    ['path', { d: 'M3.75 8.5h16.5' }],
    ['path', { d: 'M12 3.5v5' }],
    [
        'path',
        {
            d: 'M17.5 21.25c2.1-1.65 3.25-3.15 3.25-4.75a3.25 3.25 0 0 0-6.5 0c0 1.6 1.15 3.1 3.25 4.75z',
        },
    ],
    ['path', { d: 'M17.5 16.5h.01' }],
]);

export const Undo2 = icon('Undo2', [
    ['path', { d: 'M8 4.5 3.75 8.75 8 13' }],
    ['path', { d: 'M3.75 8.75H14.5a5.75 5.75 0 0 1 0 11.5H9' }],
]);

export const Unlock = icon('Unlock', [
    ['rect', { x: '4.5', y: '10', width: '15', height: '11', rx: '4' }],
    ['path', { d: 'M12 14.5v2' }],
    ['path', { d: 'M8 10V7a4 4 0 0 1 7.6-1.75' }],
]);

export const Upload = icon('Upload', [
    ['path', { d: 'M12 14.5v-11' }],
    ['path', { d: 'm7.5 7.75 4.5-4.5 4.5 4.5' }],
    [
        'path',
        { d: 'M3.5 16.5v.5A3.5 3.5 0 0 0 7 20.5h10a3.5 3.5 0 0 0 3.5-3.5v-.5' },
    ],
]);

export const User = icon('User', [
    ['circle', { cx: '12', cy: '7.5', r: '4' }],
    ['path', { d: 'M4.75 20.75a7.25 6 0 0 1 14.5 0' }],
]);

export const UserCheck = icon('UserCheck', [
    ['circle', { cx: '9.5', cy: '7.5', r: '4' }],
    ['path', { d: 'M2.75 20.25a6.75 6 0 0 1 9-5.66' }],
    ['path', { d: 'm15 17.25 2 2 4-4.1' }],
]);

export const UserCog = icon('UserCog', [
    ['circle', { cx: '9.5', cy: '7.5', r: '4' }],
    ['path', { d: 'M2.75 20.25a6.75 6 0 0 1 7.5-5.7' }],
    [
        'path',
        {
            d: 'M16.3 13.2a2 2 0 0 1 1.4 0l2 .75a1.3 1.3 0 0 1 .8 1.2v1.4c0 2-1.2 3.4-3 4.3a1.2 1.2 0 0 1-1 0c-1.8-.9-3-2.3-3-4.3v-1.4a1.3 1.3 0 0 1 .8-1.2z',
        },
    ],
]);

export const UserPlus = icon('UserPlus', [
    ['circle', { cx: '9.5', cy: '7.5', r: '4' }],
    ['path', { d: 'M2.75 20.25a6.75 6 0 0 1 9-5.66' }],
    ['path', { d: 'M18 14.5v6' }],
    ['path', { d: 'M15 17.5h6' }],
]);

export const UserRound = User;

export const UserSearch = icon('UserSearch', [
    ['circle', { cx: '9.5', cy: '7.5', r: '4' }],
    ['path', { d: 'M2.75 20.25a6.75 6 0 0 1 9-5.66' }],
    ['circle', { cx: '16.75', cy: '16.75', r: '2.75' }],
    ['path', { d: 'm18.8 18.8 2 2' }],
]);

export const UserX = icon('UserX', [
    ['circle', { cx: '9.5', cy: '7.5', r: '4' }],
    ['path', { d: 'M2.75 20.25a6.75 6 0 0 1 9-5.66' }],
    ['path', { d: 'm15.75 15.25 4.5 4.5' }],
    ['path', { d: 'm20.25 15.25-4.5 4.5' }],
]);

export const Users = icon('Users', [
    ['circle', { cx: '9', cy: '7.5', r: '4' }],
    ['path', { d: 'M2.5 20.25a6.5 5.75 0 0 1 13 0' }],
    ['path', { d: 'M15.75 3.8a4 4 0 0 1 0 7.4' }],
    ['path', { d: 'M18.25 15.1a5.75 5.75 0 0 1 3.25 5.15' }],
]);

export const UsersRound = icon('UsersRound', [
    ['circle', { cx: '12', cy: '8', r: '3.5' }],
    ['path', { d: 'M6 19.75a6 5.25 0 0 1 12 0' }],
    ['path', { d: 'M5.75 11.25a2.75 2.75 0 0 1 0-5.4' }],
    ['path', { d: 'M2.5 17.5a4.5 4.5 0 0 1 2-3' }],
    ['path', { d: 'M18.25 11.25a2.75 2.75 0 0 0 0-5.4' }],
    ['path', { d: 'M21.5 17.5a4.5 4.5 0 0 0-2-3' }],
]);

export const Video = icon('Video', [
    ['rect', { x: '3', y: '5.5', width: '12.5', height: '13', rx: '4' }],
    [
        'path',
        {
            d: 'm15.5 10.6 3.35-2.3A1.4 1.4 0 0 1 21 9.45v5.1a1.4 1.4 0 0 1-2.15 1.15l-3.35-2.3',
        },
    ],
]);

export const Wallet = icon('Wallet', [
    [
        'path',
        {
            d: 'M17.5 8V6.5a3 3 0 0 0-3-3H5.75a2.25 2.25 0 0 0 0 4.5h10.75a4 4 0 0 1 4 4v4.5a4 4 0 0 1-4 4h-9a4 4 0 0 1-4-4V5.75',
        },
    ],
    ['path', { d: 'M20.5 12.15h-2.4a2.1 2.1 0 0 0 0 4.2h2.4' }],
]);

export const Warehouse = icon('Warehouse', [
    [
        'path',
        {
            d: 'M3.5 20.5V10.3a3.5 3.5 0 0 1 1.9-3.1l5-2.6a3.5 3.5 0 0 1 3.2 0l5 2.6a3.5 3.5 0 0 1 1.9 3.1v10.2',
        },
    ],
    ['path', { d: 'M7.5 20.5v-6a2 2 0 0 1 2-2h5a2 2 0 0 1 2 2v6' }],
    ['path', { d: 'M7.5 16.5h9' }],
]);

export const Weight = icon('Weight', [
    ['circle', { cx: '12', cy: '5.75', r: '2.75' }],
    [
        'path',
        {
            d: 'M7.9 8.5h8.2a2.5 2.5 0 0 1 2.45 2l1.45 7a2.5 2.5 0 0 1-2.45 3H6.45a2.5 2.5 0 0 1-2.45-3l1.45-7a2.5 2.5 0 0 1 2.45-2z',
        },
    ],
]);
