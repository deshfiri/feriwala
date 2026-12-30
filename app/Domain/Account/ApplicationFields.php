<?php

namespace App\Domain\Account;

/**
 * The fields of a partner's application that a reviewer can name one by one
 * when sending it back (D117), and the section each belongs to: what the
 * partner's own forms ask (D113), so each can be fixed there. The sections
 * are what the onboarding steps reopen (D39, D109); the fields are what the
 * partner is asked to fix, each with the reviewer's note.
 *
 * The one place a field is named (D120). A field added to the application
 * gets a line in {@see FIELDS}, its label in `onboarding.correction.fields`,
 * and, if a list fits it better than the general one, its ready-made reasons
 * in {@see REASONS}. From these alone it can be sent back from the activation
 * review, is listed to the partner on their status page and forms and in the
 * mobile app, and comes off their list when they or Banij fix it. A document
 * added to the verification needs nothing here: the send-back offers every
 * document the approved verification requires, from its own definition.
 */
final class ApplicationFields
{
    /**
     * Nothing of the person is among them (D121): their name and country
     * were given at registration and are never asked again, so Banij
     * corrects them itself, or sends the identity document back; nationality
     * is not needed at all (D120).
     *
     * @var array<string, string> field => section
     */
    public const FIELDS = [
        'business_name' => 'business',
        'business_mobile' => 'business',
        'business_email' => 'business',
        'business_address' => 'business',
        'domain' => 'domain',
    ];

    /**
     * Fields the partner is no longer asked for (D150), so they could not fix
     * them: never offered to send back. One sent back before is still named, and
     * comes off the list when the partner saves the page or Banij fixes it.
     */
    public const NO_LONGER_ASKED = ['domain'];

    /**
     * The ready-made reasons offered for a field, a list in
     * `resources/js/lib/reasons.ts`. A field not named here is offered the
     * general list.
     *
     * @var array<string, string> field => reason list
     */
    public const REASONS = [
        'business_name' => 'correction_business_name',
        'business_mobile' => 'correction_mobile',
        'business_email' => 'correction_email',
        'business_address' => 'correction_address',
        'domain' => 'correction_domain',
    ];

    public const GENERAL_REASONS = 'correction_general';

    /**
     * Every field as the send-back offers it: its section, its label and its
     * ready-made reasons.
     *
     * @return list<array{key: string, section: string, label: string, reasons: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (string $key) => ['key' => $key, 'section' => self::FIELDS[$key], 'label' => self::label($key), 'reasons' => self::REASONS[$key] ?? self::GENERAL_REASONS],
            self::askable(),
        );
    }

    /**
     * The fields a reviewer may send back.
     *
     * @return list<string>
     */
    public static function askable(): array
    {
        return array_values(array_diff(self::keys(), self::NO_LONGER_ASKED));
    }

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

    /**
     * What is still asked of the partner once some fields were fixed (D117,
     * D120). The fixed fields come off. A section stays open while a field
     * asked in it is left. A section asked as a whole, with no field named,
     * closes once anything in it was fixed.
     *
     * @param  list<string>|null  $sections
     * @param  array<string, string|null>|null  $fields
     * @param  list<string>  $fixed
     * @return array{sections: list<string>|null, fields: array<string, string|null>|null}
     */
    public static function afterFixing(?array $sections, ?array $fields, array $fixed): array
    {
        $left = self::without($fields, $fixed);
        $touched = self::sectionsOf($fixed);

        $open = array_values(array_filter($sections ?? [], function (string $section) use ($fields, $left, $touched): bool {
            $inSection = self::inSections([$section]);

            if (array_intersect(array_keys($fields ?? []), $inSection) === []) {
                return ! in_array($section, $touched, true);
            }

            return array_intersect(array_keys($left ?? []), $inSection) !== [];
        }));

        return ['sections' => $open === [] ? null : $open, 'fields' => $left];
    }
}
