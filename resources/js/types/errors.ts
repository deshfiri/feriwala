/**
 * What the server says about a failed request
 * (App\Support\Errors\ErrorPresenter::present), shown by the error pop-up.
 */
export type BanijError = {
    kind: string;
    status: number;
    tone: string;
    title: string;
    reason: string;
    solution: string;
    action: {
        key: string;
        label: string;
        href: string | null;
        method?: 'get' | 'post';
    } | null;
    support: { label: string; href: string } | null;
    retry: boolean;
    reference: string | null;
    labels: Record<string, string>;
};
