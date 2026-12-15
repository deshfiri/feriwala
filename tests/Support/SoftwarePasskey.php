<?php

namespace Tests\Support;

use Laravel\Passkeys\Passkeys;
use OpenSSLAsymmetricKey;

/**
 * A passkey made of software. It holds a real key and answers a page's
 * challenge with a real signature, as a phone or a laptop does, so a test
 * registers and signs in for real instead of mocking the check away.
 */
final class SoftwarePasskey
{
    private const USER_PRESENT_AND_VERIFIED = 0x05;

    private const HAS_NEW_CREDENTIAL = 0x40;

    public readonly string $credentialId;

    private readonly OpenSSLAsymmetricKey $key;

    private string $userHandle = '';

    public function __construct()
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->credentialId = random_bytes(16);
    }

    /**
     * What the browser sends once the person agrees to make a passkey.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function register(array $options): array
    {
        $this->userHandle = self::decode($options['user']['id']);

        $point = openssl_pkey_get_details($this->key)['ec'];
        $coordinate = fn (string $axis) => str_pad($point[$axis], 32, "\0", STR_PAD_LEFT);

        // The public key as COSE writes it: EC2, ES256, P-256, then x and y.
        $publicKey = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20".$coordinate('x')."\x22\x58\x20".$coordinate('y');

        $data = $this->authenticatorData(self::USER_PRESENT_AND_VERIFIED | self::HAS_NEW_CREDENTIAL)
            .str_repeat("\0", 16)
            .pack('n', strlen($this->credentialId)).$this->credentialId
            .$publicKey;

        // CBOR: {"fmt": "none", "attStmt": {}, "authData": the bytes above}
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58".chr(strlen($data)).$data;

        return $this->credential([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options)),
            'attestationObject' => self::encode($attestation),
            'transports' => ['internal'],
        ]);
    }

    /**
     * What the browser sends once the person agrees to use it.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function sign(array $options): array
    {
        $clientData = $this->clientData('webauthn.get', $options);
        $data = $this->authenticatorData(self::USER_PRESENT_AND_VERIFIED);

        openssl_sign($data.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($data),
            'signature' => self::encode($signature),
            'userHandle' => self::encode($this->userHandle),
        ]);
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function credential(array $response): array
    {
        return [
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => $response,
            'clientExtensionResults' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function clientData(string $type, array $options): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $options['challenge'],
            'origin' => Passkeys::allowedOrigins()[0],
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function authenticatorData(int $flags): string
    {
        return hash('sha256', Passkeys::relyingPartyId(), true).chr($flags).pack('N', 0);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'));
    }
}
