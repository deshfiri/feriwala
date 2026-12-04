<?php

/*
 * Rebuilds resources/data/phone-rules.json: what a mobile number looks like in
 * every country. Read by the server (App\Support\Localization\PhoneRules) and
 * by the phone field in the browser, so the two can never disagree.
 *
 *   curl -o metadata.xml https://raw.githubusercontent.com/google/libphonenumber/master/resources/PhoneNumberMetadata.xml
 *   php scripts/build-phone-rules.php metadata.xml
 *
 * Source: Google libphonenumber (Apache License 2.0). Only the mobile rules are
 * kept. Run it again when a country changes its numbers.
 */

if (! is_file($argv[1] ?? '')) {
    fwrite(STDERR, "Usage: php scripts/build-phone-rules.php metadata.xml\n");
    exit(1);
}

$root = dirname(__DIR__);
$known = require $root.'/config/dialling_codes.php';
$xml = simplexml_load_file($argv[1]);
$squash = fn (?string $text): string => preg_replace('/\s+/', '', (string) $text) ?? '';

$lengths = function (string $text): array {
    $found = [];

    foreach (explode(',', $text) as $part) {
        if (preg_match('/^\[(\d+)-(\d+)\]$/', $part, $range) === 1) {
            array_push($found, ...range((int) $range[1], (int) $range[2]));
        } elseif (ctype_digit($part)) {
            $found[] = (int) $part;
        }
    }

    sort($found);

    return array_values(array_unique($found));
};

$countries = [];
$formats = [];

foreach ($xml->territories->territory as $territory) {
    $iso = (string) $territory['id'];
    $code = (string) $territory['countryCode'];
    $own = [];

    foreach ($territory->availableFormats->numberFormat ?? [] as $format) {
        $shape = (string) $format->intlFormat ?: (string) $format->format;

        if (trim($shape) === 'NA') {
            continue;
        }

        $leading = '';

        foreach ($format->leadingDigits as $digits) {
            $leading = $squash((string) $digits);
        }

        $own[] = [$squash((string) $format['pattern']), $leading, trim($shape)];
    }

    if ($own !== []) {
        $formats[$code] = $own;
    }

    if (! isset($known[$iso]) || ! isset($territory->mobile)) {
        continue;
    }

    $prefix = (string) $territory['nationalPrefix'];
    $mobile = $territory->mobile;
    $countries[$iso] = array_filter([
        'name' => $known[$iso][1],
        'code' => $code,
        'main' => ((string) $territory['mainCountryForCode']) === 'true',
        'mobile' => $squash((string) $mobile->nationalNumberPattern),
        'lengths' => $lengths($squash((string) $mobile->possibleLengths['national'])),
        'example' => (string) $mobile->exampleNumber,
        'prefix' => $squash((string) $territory['nationalPrefixForParsing']) ?: $prefix,
        'rewrite' => (string) $territory['nationalPrefixTransformRule'],
    ], fn ($value) => $value !== '' && $value !== false);
}

// Stricter than the source: only the operators' own numbers can get a code by SMS.
$countries['BD'] = ['mobile' => '1[3-9]\d{8}', 'lengths' => [10], 'example' => '1712345678'] + $countries['BD'];
// Pitcairn is numbered as part of New Zealand.
$countries['PN'] = ['name' => $known['PN'][1]] + array_diff_key($countries['NZ'], ['main' => true]);

ksort($countries);

foreach (array_keys($known) as $iso) {
    if (($countries[$iso]['code'] ?? null) !== $known[$iso][0]) {
        fwrite(STDERR, "No rule, or another calling code, for $iso\n");
        exit(1);
    }
}

// A format no mobile number can reach is left out.
$used = [];

foreach ($countries as $country) {
    $used[$country['code']] = array_merge($used[$country['code']] ?? [], $country['lengths']);
}

$kept = [];

foreach ($used as $code => $possible) {
    $kept[$code] = array_values(array_filter(
        $formats[$code] ?? [],
        fn (array $format) => array_filter($possible, fn (int $length) => preg_match('/^(?:'.preg_replace('/\[[^\]]*\]/', '\d', $format[0]).')$/', str_repeat('9', $length)) === 1) !== [],
    ));
}

ksort($kept);
file_put_contents($root.'/resources/data/phone-rules.json', json_encode(
    ['countries' => $countries, 'formats' => $kept],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
)."\n");
echo count($countries)." countries\n";
