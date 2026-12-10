<?php

namespace App\Domain\SupportTicket;

use App\Domain\SupportTicket\Models\SupportAgentSignature;
use App\Models\User;

/**
 * How an email about a ticket is signed.
 *
 *   - The agent wrote their own signature: exactly that.
 *   - The agent filled in their name, designation or department: "Best regards,"
 *     then those lines, then "Banij Support Team".
 *   - Anything else — an agent with nothing set up, or an update the partner
 *     made themselves — signs with the company signature.
 */
class SupportSignatures
{
    public function __construct(protected SupportNotificationSettings $settings) {}

    public function for(?User $agent): string
    {
        $profile = $agent === null ? null : SupportAgentSignature::query()->where('user_id', $agent->id)->first();

        if ($agent === null || $profile === null || ! $profile->isConfigured()) {
            return $this->settings->companySignature();
        }

        if (filled($profile->custom_signature)) {
            return trim((string) $profile->custom_signature);
        }

        return implode("\n", array_values(array_filter([
            __('support.signature.regards'),
            filled($profile->full_name) ? trim((string) $profile->full_name) : $agent->name,
            filled($profile->designation) ? trim((string) $profile->designation) : null,
            filled($profile->department) ? trim((string) $profile->department) : null,
            $this->settings->team(),
        ])));
    }

    /**
     * The name the email says the reply came from: the name on the agent's
     * signature, or their account name.
     */
    public function nameOf(User $agent): string
    {
        $name = SupportAgentSignature::query()->where('user_id', $agent->id)->value('full_name');

        return is_string($name) && trim($name) !== '' ? trim($name) : $agent->name;
    }

    /**
     * What an agent has filled in, for a form.
     *
     * @return array{full_name: string, designation: string, department: string, custom_signature: string}
     */
    public function profileOf(User $agent): array
    {
        $profile = SupportAgentSignature::query()->where('user_id', $agent->id)->first();

        return [
            'full_name' => (string) ($profile->full_name ?? ''),
            'designation' => (string) ($profile->designation ?? ''),
            'department' => (string) ($profile->department ?? ''),
            'custom_signature' => (string) ($profile->custom_signature ?? ''),
        ];
    }

    /**
     * Keep what an agent's signature says, by the agent or an administrator.
     * Blank fields are stored as nothing, so an emptied form signs with the
     * company signature again.
     *
     * @param  array{full_name?: string|null, designation?: string|null, department?: string|null, custom_signature?: string|null}  $fields
     * @return array{before: array<string, string>, after: array<string, string>}
     */
    public function save(User $agent, array $fields, User $actor): array
    {
        $before = $this->profileOf($agent);

        $clean = fn (?string $value): ?string => filled($value) ? trim((string) $value) : null;

        SupportAgentSignature::query()->updateOrCreate(['user_id' => $agent->id], [
            'full_name' => $clean($fields['full_name'] ?? null),
            'designation' => $clean($fields['designation'] ?? null),
            'department' => $clean($fields['department'] ?? null),
            'custom_signature' => $clean(isset($fields['custom_signature']) ? str_replace("\r\n", "\n", $fields['custom_signature']) : null),
            'updated_by' => $actor->id,
        ]);

        return ['before' => $before, 'after' => $this->profileOf($agent)];
    }

    /**
     * The pieces a screen needs to show a signature as it will be signed.
     *
     * @return array{regards: string, team: string, company: string}
     */
    public function parts(): array
    {
        return [
            'regards' => __('support.signature.regards'),
            'team' => $this->settings->team(),
            'company' => $this->settings->companySignature(),
        ];
    }
}
