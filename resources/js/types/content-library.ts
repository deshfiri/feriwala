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
    /** Where a link leads; null for anything else. */
    link: string | null;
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
    text: string | null;
    description: string | null;
    filename: string | null;
};

/** A page of one product's content. */
export type ContentPage<TRow = ContentRow> = {
    data: TRow[];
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
    /** The form it is edited in, when it was written there. */
    form: string | null;
    scheduled_at: string | null;
};

export type AdminContentPage = ContentPage<AdminContentRow> & { bytes: number };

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

export type ContentReleaseRow = {
    id: string;
    status: ContentStatus;
    title: string | null;
    contents: string;
    items: number;
    at: string;
    by: string | null;
    notes: string | null;
    internal_notes: string | null;
    notified: boolean;
    form: string | null;
};

export type ContentAbilities = {
    publish: boolean;
    edit: boolean;
    delete: boolean;
};

/** The types an item can be, by what it is. */
export type ContentTypes = Record<ContentKind, string[]>;

/** A block as the content form holds it and the server stores it. */
export type EditorBlock =
    | { key: string; type: 'text'; text: string }
    | {
          key: string;
          type: 'image';
          file_id: string;
          thumbnail_id: string | null;
          url: string;
          alt: string;
          caption: string;
      }
    | {
          key: string;
          type: 'video';
          /** Either an uploaded file (file_id and url) or a link. */
          file_id: string;
          thumbnail_id: string | null;
          url: string;
          source: 'upload' | 'link';
          caption: string;
      }
    | {
          key: string;
          type: 'link';
          url: string;
          label: string;
          description: string;
      };

/** A block as the form's Preview renders it. */
export type PresentedBlock =
    | { type: 'text'; text: string }
    | {
          type: 'image';
          url: string;
          alt: string | null;
          caption: string | null;
      }
    | {
          type: 'video';
          url: string;
          embed_url?: string | null;
          mime_type: string | null;
          caption: string | null;
      }
    | {
          type: 'link';
          url: string;
          label: string;
          description: string | null;
      };

export type LibraryLimits = {
    image_types: string[];
    video_types: string[];
    /** From this size a file goes up in parts. */
    parts_from_bytes: number;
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
