<?php

namespace App\Domain\Account;

/**
 * The fields of a partner's application that a reviewer can name one by one
 * when sending it back (D117), and the section each belongs to: what the
 * partner's own forms ask (D113), so each can be fixed there. The sections
 * are what the onboarding steps reopen (D39, D109); the fields are what the
 * partner is asked to fix, each with the reviewer's note.
 */
final class ApplicationFields
{
    /** @var array<string, string> field => section */
    public const FIELDS = [
        'legal_name' => 'personal',
        'nationality' => 'personal',
        'country' => 'personal',
        'business_name' => 'business',
        'business_mobile' => 'business',
        'business_email' => 'business',
        'business_address' => 'business',
        'domain' => 'domain',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::FIELDS);
    }

    /**
     * The fields of some sections.
     *
     * @param  list<string>  $sections
     * @return list<string>
     */
    public static function inSections(array $sections): array
    {
        return array_keys(array_filter(self::FIELDS, fn (string $section) => in_array($section, $sections, true)));
    }

    /**
     * The sections some fields belong to, in the application's order.
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    public static function sectionsOf(array $fields): array
    {
        $sections = array_unique(array_map(fn (string $field) => self::FIELDS[$field], array_intersect($fields, self::keys())));

        return array_values(array_intersect(OnboardingApplication::SECTIONS, $sections));
    }

    public static function label(string $field): string
    {
        return (string) __('onboarding.correction.fields.'.$field);
    }

    /**
     * An open correction's fields as the partner and the reviewer read them.
     *
     * @param  array<string, string|null>|null  $fields
     * @return list<array{key: string, section: string, label: string, note: string|null}>
     */
    public static function describe(?array $fields): array
    {
        $described = [];

        foreach (self::FIELDS as $key => $section) {
            if (is_array($fields) && array_key_exists($key, $fields)) {
                $note = $fields[$key];
                $described[] = ['key' => $key, 'section' => $section, 'label' => self::label($key), 'note' => is_string($note) && trim($note) !== '' ? trim($note) : null];
            }
        }

        return $described;
    }

    /**
     * Some fields taken out of an open correction, as the partner or Banij
     * fixes them. Null when nothing is left.
     *
     * @param  array<string, string|null>|null  $fields
     * @param  list<string>  $fixed
     * @return array<string, string|null>|null
     */
    public static function without(?array $fields, array $fixed): ?array
    {
        $left = array_diff_key($fields ?? [], array_flip($fixed));

        return $left === [] ? null : $left;
    }
}
