import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ArrowDown, ArrowUp, Search, X } from '@/components/icons';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import type { ProductLabel } from '@/components/product-label-pill';
import SectionCard from '@/components/section-card';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/** A product a partner can pick for a section: one of their own. */
export type HomeProductChoice = {
    id: string;
    name: string;
    sku: string;
    image: string | null;
    status: string;
    status_label: string;
};

export type HomeCategoryChoice = {
    id: string;
    name: string;
    parent: string | null;
};

export type HomeSection = {
    key: string;
    kind: 'products' | 'categories';
    /** The partner's own title; null follows the language. */
    title: string | null;
    default_title: string;
    enabled: boolean;
    limit: number;
    picked: (HomeProductChoice | HomeCategoryChoice)[];
    /** The built-in labels that fill it after the picked products. */
    labels: string[];
};

/** What the "Home page" settings receive (WebsiteHomeSettings::present). */
export type HomeSettings = {
    sections: HomeSection[];
    categories: HomeCategoryChoice[];
    labels: ProductLabel[];
    most: number;
    title_length: number;
    label_limits: { most: number; per_product: number };
};

/**
 * The storefront's home page sections (D52): shown or hidden, moved up or
 * down, each with its own title, how many it shows, and the products or
 * categories picked for it. Saved whole, with one button.
 *
 * Product search asks the server for the shop's own products only while the
 * partner is picking (`home_product_matches`), so a large catalogue is never
 * sent with the page.
 */
export default function WebsiteHomeSectionsCard({
    home,
    matches,
    saveUrl,
}: {
    home: HomeSettings;
    /** The last product search's results, when there was one. */
    matches?: HomeProductChoice[];
    saveUrl: string;
}) {
    const { t } = useTranslation();
    const [sections, setSections] = useState(home.sections);
    const [searchingFor, setSearchingFor] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const [searching, setSearching] = useState(false);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    useEffect(() => setSections(home.sections), [home.sections]);

    const change = (index: number, patch: Partial<HomeSection>) =>
        setSections((current) =>
            current.map((section, at) =>
                at === index ? { ...section, ...patch } : section,
            ),
        );

    const move = (from: number, to: number) =>
        setSections((current) => {
            const next = [...current];
            const [moved] = next.splice(from, 1);
            next.splice(to, 0, moved);

            return next;
        });

    const pick = (
        index: number,
        item: HomeProductChoice | HomeCategoryChoice,
    ) => {
        const section = sections[index];

        if (
            section.picked.length >= home.most ||
            section.picked.some((picked) => picked.id === item.id)
        ) {
            return;
        }

        change(index, { picked: [...section.picked, item] });
    };

    const unpick = (index: number, id: string) =>
        change(index, {
            picked: sections[index].picked.filter((item) => item.id !== id),
        });

    const find = (key: string) => {
        setSearchingFor(key);
        router.reload({
            only: ['home_product_matches'],
            data: { home_search: search },
            onStart: () => setSearching(true),
            onFinish: () => setSearching(false),
        });
    };

    const save = () =>
        router.put(
            saveUrl,
            {
                sections: sections.map((section) => ({
                    key: section.key,
                    enabled: section.enabled,
                    title: section.title,
                    limit: section.limit,
                    picked: section.picked.map((item) => item.id),
                })),
            },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => setErrors({}),
                onError: (failed) => setErrors(failed),
            },
        );

    const labelNames = (keys: string[]) =>
        keys
            .map(
                (key) =>
                    home.labels.find((label) => label.key === key)?.name ?? key,
            )
            .join(', ');

    return (
        <SectionCard
            title={t('website_home.ui.sections.title')}
            description={t('website_home.ui.sections.description')}
            footer={
                <div className="flex justify-end">
                    <Button
                        type="button"
                        onClick={save}
                        disabled={saving}
                        data-test="save-home-sections"
                    >
                        {saving && <Spinner />}
                        {t('website_home.ui.sections.save')}
                    </Button>
                </div>
            }
        >
            <InputError message={errors.sections} className="mb-3" />

            <ol className="space-y-3">
                {sections.map((section, index) => {
                    const title = section.title ?? section.default_title;
                    const full = section.picked.length >= home.most;
                    const categoryChoices = home.categories.filter(
                        (category) =>
                            !section.picked.some(
                                (picked) => picked.id === category.id,
                            ),
                    );

                    return (
                        <li
                            key={section.key}
                            className={cn(
                                'bg-muted/30 space-y-4 rounded-lg border p-4',
                                !section.enabled && 'opacity-70',
                            )}
                            data-test={`home-section-${section.key}`}
                        >
                            <div className="flex flex-wrap items-center gap-3">
                                <div className="flex gap-1">
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="outline"
                                        className="size-8"
                                        disabled={index === 0}
                                        onClick={() => move(index, index - 1)}
                                        aria-label={t(
                                            'website_home.ui.sections.move_up',
                                            { title },
                                        )}
                                    >
                                        <ArrowUp className="size-4" />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="outline"
                                        className="size-8"
                                        disabled={index === sections.length - 1}
                                        onClick={() => move(index, index + 1)}
                                        aria-label={t(
                                            'website_home.ui.sections.move_down',
                                            { title },
                                        )}
                                    >
                                        <ArrowDown className="size-4" />
                                    </Button>
                                </div>
                                <p className="min-w-0 flex-1 truncate font-medium">
                                    {title}
                                </p>
                                {!section.enabled && (
                                    <span className="text-muted-foreground text-xs">
                                        {t('website_home.ui.sections.hidden')}
                                    </span>
                                )}
                                <ToggleSwitch
                                    checked={section.enabled}
                                    onCheckedChange={(enabled) =>
                                        change(index, { enabled })
                                    }
                                    label={`${t('website_home.ui.sections.show')}: ${title}`}
                                />
                            </div>

                            <div className="grid gap-3 sm:grid-cols-[1fr_8rem]">
                                <div className="space-y-1.5">
                                    <Label
                                        htmlFor={`home-title-${section.key}`}
                                    >
                                        {t(
                                            'website_home.ui.sections.title_label',
                                        )}
                                    </Label>
                                    <Input
                                        id={`home-title-${section.key}`}
                                        value={section.title ?? ''}
                                        placeholder={section.default_title}
                                        maxLength={home.title_length}
                                        onChange={(event) =>
                                            change(index, {
                                                title:
                                                    event.target.value === ''
                                                        ? null
                                                        : event.target.value,
                                            })
                                        }
                                    />
                                    <InputError
                                        message={
                                            errors[`sections.${index}.title`]
                                        }
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label
                                        htmlFor={`home-limit-${section.key}`}
                                    >
                                        {t(
                                            'website_home.ui.sections.limit_label',
                                        )}
                                    </Label>
                                    <NativeSelect
                                        id={`home-limit-${section.key}`}
                                        value={section.limit}
                                        onChange={(event) =>
                                            change(index, {
                                                limit: Number(
                                                    event.target.value,
                                                ),
                                            })
                                        }
                                    >
                                        {Array.from(
                                            { length: home.most },
                                            (_, at) => at + 1,
                                        ).map((count) => (
                                            <option key={count} value={count}>
                                                {count}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <InputError
                                        message={
                                            errors[`sections.${index}.limit`]
                                        }
                                    />
                                </div>
                            </div>

                            <div className="space-y-2">
                                <p className="text-sm font-medium">
                                    {section.kind === 'categories'
                                        ? t(
                                              'website_home.ui.sections.picked_categories',
                                          )
                                        : t(
                                              'website_home.ui.sections.picked_products',
                                          )}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {section.kind === 'categories'
                                        ? t(
                                              'website_home.ui.sections.categories_hint',
                                          )
                                        : t(
                                              'website_home.ui.sections.products_hint',
                                              {
                                                  labels: labelNames(
                                                      section.labels,
                                                  ),
                                              },
                                          )}
                                </p>

                                {section.picked.length > 0 && (
                                    <ul className="flex flex-wrap gap-2">
                                        {section.picked.map((item) => (
                                            <li
                                                key={item.id}
                                                className="bg-background flex max-w-full items-center gap-2 rounded-md border py-1 pr-1 pl-2 text-sm"
                                            >
                                                {'image' in item &&
                                                    item.image && (
                                                        <img
                                                            src={item.image}
                                                            alt=""
                                                            className="size-6 rounded object-cover"
                                                        />
                                                    )}
                                                <span className="truncate">
                                                    {item.name}
                                                </span>
                                                <Button
                                                    type="button"
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-6"
                                                    onClick={() =>
                                                        unpick(index, item.id)
                                                    }
                                                    aria-label={t(
                                                        'website_home.ui.sections.remove',
                                                        { name: item.name },
                                                    )}
                                                >
                                                    <X className="size-3.5" />
                                                </Button>
                                            </li>
                                        ))}
                                    </ul>
                                )}

                                <InputError
                                    message={errors[`sections.${index}.picked`]}
                                />

                                {full ? (
                                    <p className="text-muted-foreground text-xs">
                                        {t('website_home.ui.sections.full')}
                                    </p>
                                ) : section.kind === 'categories' ? (
                                    home.categories.length === 0 ? (
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'website_home.ui.sections.no_categories',
                                            )}
                                        </p>
                                    ) : (
                                        <NativeSelect
                                            className="sm:w-80"
                                            value=""
                                            aria-label={t(
                                                'website_home.ui.sections.choose_category',
                                            )}
                                            onChange={(event) => {
                                                const chosen =
                                                    home.categories.find(
                                                        (category) =>
                                                            category.id ===
                                                            event.target.value,
                                                    );

                                                if (chosen) {
                                                    pick(index, chosen);
                                                }
                                            }}
                                        >
                                            <option value="">
                                                {t(
                                                    'website_home.ui.sections.choose_category',
                                                )}
                                            </option>
                                            {categoryChoices.map((category) => (
                                                <option
                                                    key={category.id}
                                                    value={category.id}
                                                >
                                                    {category.parent
                                                        ? `${category.parent} › ${category.name}`
                                                        : category.name}
                                                </option>
                                            ))}
                                        </NativeSelect>
                                    )
                                ) : (
                                    <ProductSearch
                                        value={
                                            searchingFor === section.key
                                                ? search
                                                : ''
                                        }
                                        onChange={(value) => {
                                            setSearchingFor(section.key);
                                            setSearch(value);
                                        }}
                                        onSearch={() => find(section.key)}
                                        searching={
                                            searching &&
                                            searchingFor === section.key
                                        }
                                        matches={
                                            searchingFor === section.key
                                                ? matches
                                                : undefined
                                        }
                                        picked={section.picked.map(
                                            (item) => item.id,
                                        )}
                                        onPick={(product) =>
                                            pick(index, product)
                                        }
                                    />
                                )}
                            </div>
                        </li>
                    );
                })}
            </ol>
        </SectionCard>
    );
}

function ProductSearch({
    value,
    onChange,
    onSearch,
    searching,
    matches,
    picked,
    onPick,
}: {
    value: string;
    onChange: (value: string) => void;
    onSearch: () => void;
    searching: boolean;
    matches?: HomeProductChoice[];
    picked: string[];
    onPick: (product: HomeProductChoice) => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-2">
            <div className="flex max-w-md gap-2">
                <Input
                    type="search"
                    value={value}
                    placeholder={t('common.search.products')}
                    title={t('website_home.ui.sections.search_placeholder')}
                    aria-label={t(
                        'website_home.ui.sections.search_placeholder',
                    )}
                    onChange={(event) => onChange(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            onSearch();
                        }
                    }}
                />
                <Button
                    type="button"
                    variant="outline"
                    onClick={onSearch}
                    disabled={searching || value.trim().length < 2}
                >
                    {searching ? <Spinner /> : <Search className="size-4" />}
                    {t('website_home.ui.sections.search')}
                </Button>
            </div>

            {matches !== undefined &&
                (matches.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('website_home.ui.sections.no_matches')}
                    </p>
                ) : (
                    <ul className="divide-border bg-background max-w-md divide-y rounded-md border">
                        {matches.map((match) => (
                            <li
                                key={match.id}
                                className="flex items-center justify-between gap-2 px-3 py-2 text-sm"
                            >
                                <span className="flex min-w-0 items-center gap-2">
                                    {match.image && (
                                        <img
                                            src={match.image}
                                            alt=""
                                            className="size-8 rounded object-cover"
                                        />
                                    )}
                                    <span className="min-w-0">
                                        <span className="block truncate">
                                            {match.name}
                                        </span>
                                        <span className="text-muted-foreground block text-xs">
                                            {match.sku} · {match.status_label}
                                        </span>
                                    </span>
                                </span>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={picked.includes(match.id)}
                                    onClick={() => onPick(match)}
                                >
                                    {t('website_home.ui.sections.add')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                ))}
        </div>
    );
}
