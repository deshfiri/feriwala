import type { ProductLinkSummary } from '@/types';

/**
 * Content Library shapes (D92): a product has releases, a release has items, and
 * an item is one file, one text or one link. Everything is data, never HTML.
 */

export type ContentKind = 'video' | 'image' | 'document' | 'text' | 'link';

export type ContentGroup =
    | 'videos'
    | 'posters'
    | 'images'
    | 'ad_copies'
    | 'descriptions'
    | 'documents'
    | 'links'
    | 'other';

export type ContentCounts = Partial<Record<ContentGroup, number>>;

/** One row of a list. Never carries a file's own address. */
export type ContentRow = {
    id: string;
    release: string;
    name: string;
    type: string;
    group: ContentGroup;
    kind: ContentKind;
    label: string | null;
    excerpt: string | null;
    format: string | null;
    size: number | null;
    thumbnail: string | null;
    /** Where a link leads; null for anything else, a picture's link too (D123). */
    link: string | null;
    /** Kept as an address on another website: a link, or a picture's link. */
    by_link: boolean;
    published_at: string | null;
    is_new: boolean;
};

/** One item opened. */
export type ContentPreview = {
    id: string;
    name: string;
    product: string;
    kind: ContentKind;
    label: string | null;
    format: string | null;
    size: number | null;
    mime: string | null;
    url: string | null;
    embed_url: string | null;
    /** A picture's link is shown from the other website, which may be down. */
    by_link: boolean;
    text: string | null;
    /** Given by staff if they wanted to, for the partner to use. */
    title: string | null;
    /** Laid out as staff wrote it: cleaned HTML. */
    description: string | null;
    /** The words of it alone. */
    description_text: string | null;
    filename: string | null;
};

/** A release as a Partner reads it. */
export type ContentReleaseInfo = {
    /** Counted for the product, in the order they went out. */
    number: number;
    /** What staff called it before titles were gone. */
    title: string | null;
    at: string;
    contents: string;
    latest: boolean;
};

/** A page of one product's content. */
export type ContentPage<TRow = ContentRow, TRelease = ContentReleaseInfo> = {
    data: TRow[];
    /** The releases those rows are of, by id. */
    releases: Record<string, TRelease>;
    counts: ContentCounts;
    total: number;
    next: number | null;
};

/** A product in the Partner's list. */
export type ContentProduct = {
    slug: string;
    name: string;
    bpc: string;
    image: string | null;
    counts: ContentCounts;
    latest_at: string;
    new_count: number;
};

/** A ZIP being prepared, or ready. */
export type ContentArchive = {
    id: string;
    status: 'pending' | 'preparing' | 'ready' | 'failed';
    percent: number;
    files: number;
    skipped: string[];
    failure: string | null;
};

export type ContentStatus = 'draft' | 'scheduled' | 'published' | 'unpublished';

export type AdminContentRow = ContentRow & {
    status: ContentStatus;
    review: string | null;
    downloads: number;
    original_name: string | null;
    scheduled_at: string | null;
};

export type AdminContentPage = ContentPage<
    AdminContentRow,
    AdminReleaseInfo
> & { bytes: number };

export type AdminContentProduct = {
    id: string;
    name: string;
    bpc: string;
    image: string | null;
    counts: ContentCounts;
    waiting: number;
    total: number;
    latest_at: string | null;
};

/** A release as staff see it: a number only once it has been out. */
export type AdminReleaseInfo = Omit<ContentReleaseInfo, 'number'> & {
    id: string;
    number: number | null;
    status: ContentStatus;
    by: string | null;
    notes: string | null;
    internal_notes: string | null;
    notified: boolean;
    editable: boolean;
};

export type ContentAbilities = {
    publish: boolean;
    edit: boolean;
    delete: boolean;
};

/** The types an item can be, by what it is; a picture's link has its own (D123). */
export type ContentTypes = Record<ContentKind, string[]> & {
    image_link: string[];
};

/** A product as the picker lists it, with the last number given for each type. */
export type UploadProduct = ProductLinkSummary & {
    last: Record<string, number>;
};

export type UploadLimits = {
    accepts: string[];
    max_bytes: number;
    /** From this size a file goes up in parts. */
    parts_from_bytes: number;
    /** The largest picture a picture's link may give (D123). */
    link_max_bytes: number;
};

/** What the server says of a file it has kept. */
export type KeptFile = {
    id: string;
    mime: string;
    size: number;
    url: string | null;
    thumbnail_id: string | null;
    same_as: string | null;
};

/** The title and description given to a block; the description is HTML. */
export type PresentedAbout = { title: string | null; html: string | null };

/** A block as the form's Preview renders it. */
export type PresentedBlock =
    | { type: 'text'; text: string }
    | {
          type: 'image';
          url: string;
          alt: string | null;
          about: PresentedAbout;
      }
    | {
          type: 'video';
          url: string;
          embed_url?: string | null;
          mime_type: string | null;
          about: PresentedAbout;
      }
    | {
          type: 'link';
          url: string;
          about: PresentedAbout;
      };
