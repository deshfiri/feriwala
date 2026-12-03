<?php

namespace App\Domain\Risk\Data;

/**
 * Where an order came from, as the storefront's server saw it (D47): the
 * customer's internet address, browser and the shop's own device cookie.
 *
 * Anything that is not what it claims to be is dropped, never refused: an order
 * is not lost because a browser said something odd. An address inside a private
 * network says nothing about a customer, so it is dropped too.
 */
readonly class ClientSignals
{
    public function __construct(
        public ?string $ip = null,
        public ?string $browser = null,
        public ?string $deviceId = null,
    ) {}

    /**
     * The shape the storefront may send (additive, optional).
     *
     * @return array<string, list<string>>
     */
    public static function rules(string $field): array
    {
        return [
            $field => ['sometimes', 'nullable', 'array'],
            $field.'.ip' => ['nullable', 'string', 'max:64'],
            $field.'.user_agent' => ['nullable', 'string', 'max:1000'],
            $field.'.device_id' => ['nullable', 'string', 'max:100'],
        ];
    }

    public static function from(mixed $input): self
    {
        $input = is_array($input) ? $input : [];
        $ip = is_string($input['ip'] ?? null) ? trim($input['ip']) : '';
        $agent = is_string($input['user_agent'] ?? null) ? $input['user_agent'] : '';
        $device = is_string($input['device_id'] ?? null) ? $input['device_id'] : '';

        return new self(
            ip: filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false ? $ip : null,
            browser: self::browserName($agent),
            deviceId: preg_match('/^[A-Za-z0-9_-]{16,64}$/', $device) === 1 ? $device : null,
        );
    }

    /**
     * The browser and system in a few words ("Chrome on Android"), which is all
     * a person reviewing an order needs. The full text is not kept.
     */
    public static function browserName(string $agent): ?string
    {
        if (trim($agent) === '') {
            return null;
        }

        $pick = function (array $names) use ($agent): ?string {
            foreach ($names as $needle => $name) {
                if (stripos($agent, (string) $needle) !== false) {
                    return $name;
                }
            }

            return null;
        };

        $browser = $pick([
            'bot' => 'Bot', 'curl/' => 'curl', 'python' => 'Python', 'FBAN' => 'Facebook', 'FBAV' => 'Facebook',
            'Instagram' => 'Instagram', 'Edg' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet',
            'UCBrowser' => 'UC Browser', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox', 'CriOS' => 'Chrome',
            'Chrome' => 'Chrome', 'Safari' => 'Safari',
        ]) ?? 'Other';
        $system = $pick([
            'Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows',
            'Mac OS' => 'Mac', 'Linux' => 'Linux',
        ]);

        return $system === null ? $browser : $browser.' on '.$system;
    }
}
