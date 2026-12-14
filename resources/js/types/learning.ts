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

/** Learning videos are YouTube or Vimeo embeds (decided 2026-12-14). */
export type LearningPlayerSource = 'youtube' | 'vimeo';

export type LearningVideoDetail = LearningVideoCard & {
    description: string | null;
    /** Large pictures for before play, best first; the card's thumbnail after them. */
    posters: string[];
    player: {
        source: LearningPlayerSource;
        /** YouTube's or Vimeo's own id. */
        provider_id: string;
    };
    previous: { id: string; title: string } | null;
    next: { id: string; title: string } | null;
    related: LearningVideoCard[];
};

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
