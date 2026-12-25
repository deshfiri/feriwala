/** A learning video as a card shows it (Learning Center, decided 2026-12-14). */
export type LearningVideoCard = {
    id: string;
    title: string;
    category: { id: string; name: string };
    /** A provider's thumbnail or the image staff uploaded; null when there is neither. */
    thumbnail: string | null;
    duration_seconds: number | null;
    published_at: string | null;
    views: number;
    featured: boolean;
    /** This person's own progress; null when they have not started it. */
    progress: {
        percent: number;
        position_seconds: number;
        completed: boolean;
    } | null;
    url: string;
};

/** Where a learning video plays from (decided 2026-12-15); never an upload. */
export type LearningPlayerSource =
    | 'youtube'
    | 'vimeo'
    | 'bunny'
    | 'cloudflare_stream'
    | 'r2'
    | 'url';

export type LearningVideoDetail = LearningVideoCard & {
    /** The lesson's notes, as HTML the server has cleaned; null when there are none. */
    notes: string | null;
    /** Large pictures for before play, best first; the card's thumbnail after them. */
    posters: string[];
    player: {
        source: LearningPlayerSource;
        /** The provider's own id: YouTube's, Vimeo's, Bunny's "library/video", Cloudflare Stream's. */
        provider_id: string | null;
        /** Bunny Stream's or Cloudflare Stream's embed link. */
        embed_url: string | null;
        /** A file link's address — for a private R2 file, Banij's, which signs a fresh link. */
        src: string | null;
        /** An HLS playlist rather than one file. */
        hls: boolean;
        /** A private R2 file: its signed link may run out, and is asked for again. */
        private: boolean;
    };
};

/** A lesson in the list beside the one playing: the same for everyone on a side. */
export type LearningLesson = Pick<
    LearningVideoCard,
    'id' | 'title' | 'category' | 'thumbnail' | 'duration_seconds' | 'url'
>;

/** How far this person is with each lesson they have started, by its id. */
export type LearningWatched = Record<
    string,
    { percent: number; completed: boolean }
>;

export type LearningCategoryOption = {
    id: string;
    name: string;
    videos: number;
};

export type LearningFilters = {
    search: string | null;
    category: string | null;
    sort: 'newest' | 'oldest' | 'popular';
    learning: 'all' | 'continue' | 'completed' | 'not_started';
};

export type LearningDashboard = {
    videos?: LearningVideoCard[];
    url?: string;
    error?: boolean;
};
