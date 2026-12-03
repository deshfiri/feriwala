<?php

namespace App\Domain\Website;

use App\Domain\Settings\SettingsRepository;
use App\Support\Security\SafeHtml;

/**
 * The policy pages every storefront shows — Privacy policy, Terms of service,
 * Delivery & return policy — kept once in Banij for all websites.
 *
 * Rich text (formatted in the admin's editor), in English and Bangla, kept as
 * HTML that has been through {@see SafeHtml}: only basic formatting and safe
 * links ever reach a storefront. `:shop` and `:contact` in the text are filled
 * in by each storefront with its own name and contact details, so one wording
 * serves every shop. A page left empty in both languages shows the storefront's
 * own standard wording. Text saved before the editor existed (plain text) is
 * read as paragraphs.
 */
class StorefrontPolicies
{
    public const SETTING = 'storefront.policies';

    public const PAGES = ['privacy_policy', 'terms_of_service', 'delivery_return_policy'];

    public const LOCALES = ['en', 'bn'];

    /** Characters of HTML a page may hold (formatting included). */
    public const MAX_LENGTH = 60000;

    public function __construct(protected SettingsRepository $settings) {}

    /**
     * Every page in every language, null where none is set.
     *
     * @return array<string, array{en: string|null, bn: string|null}>
     */
    public function all(): array
    {
        $stored = $this->settings->get(self::SETTING);
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;

        return self::normalise(is_array($stored) ? $stored : []);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        $rules = [];

        foreach (self::PAGES as $page) {
            foreach (self::LOCALES as $locale) {
                $rules["{$page}.{$locale}"] = ['nullable', 'string', 'max:'.self::MAX_LENGTH];
            }
        }

        return $rules;
    }

    /**
     * Made safe and tidy: rich text through {@see SafeHtml}, older plain text as
     * paragraphs, and a page with no words left null.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array{en: string|null, bn: string|null}>
     */
    public static function normalise(array $input, bool $fromEditor = false): array
    {
        $pages = [];

        foreach (self::PAGES as $page) {
            foreach (self::LOCALES as $locale) {
                $value = $input[$page][$locale] ?? null;
                $value = is_string($value) ? trim($value) : '';
                // From the editor: HTML. Read back: HTML when it was saved by the
                // editor, otherwise text from before it, shown as paragraphs.
                $html = match (true) {
                    $fromEditor => SafeHtml::cleanBlocks($value),
                    SafeHtml::looksLikeHtml($value) => SafeHtml::clean($value),
                    default => SafeHtml::fromPlainText($value),
                };
                $pages[$page][$locale] = trim(strip_tags($html)) === '' ? null : $html;
            }
        }

        /** @var array<string, array{en: string|null, bn: string|null}> $pages */
        return $pages;
    }
}
