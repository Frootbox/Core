<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

require_once __DIR__ . '/Sodium.php';
Sodium::load();

/**
 * Compact JWS with EdDSA (Ed25519) and nothing else (frootbox.de 0040).
 * The hub signs ID and logout tokens only this way, and Frootbox 1 loads
 * no library for it: sodium checks and makes the signatures. Any other
 * "alg", a key of another type or a token without a matching key fails.
 */
final class Jws
{
    public const ALGORITHM = 'EdDSA';
    private const MAX_LENGTH = 8000;

    /**
     * The payload of a token signed by one of the keys, or null.
     *
     * @param list<array<string, mixed>> $jwks the "keys" of a JWK set
     *
     * @return array<string, mixed>|null
     */
    public static function verify(string $token, array $jwks): ?array
    {
        if (strlen($token) > self::MAX_LENGTH || substr_count($token, '.') !== 2) {
            return null;
        }

        [$head, $body, $signature] = explode('.', $token);
        $header = json_decode((string) self::decode($head), true);
        $raw = self::decode($signature);

        if (!is_array($header) || ($header['alg'] ?? null) !== self::ALGORITHM || isset($header['crit']) || !is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        $kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;
        $verified = false;

        foreach (self::publicKeys($jwks) as $id => $key) {
            if ($kid !== null && is_string($id) && $id !== $kid) {
                continue;
            }

            if (sodium_crypto_sign_verify_detached($raw, $head . '.' . $body, $key)) {
                $verified = true;
                break;
            }
        }

        if (!$verified) {
            return null;
        }

        $claims = json_decode((string) self::decode($body), true);

        return is_array($claims) && $claims !== [] && !array_is_list($claims) ? $claims : null;
    }

    /**
     * A token signed with a secret key "whsk_…", e.g. the key of the
     * connection for private_key_jwt.
     *
     * @param array<string, mixed> $claims
     */
    public static function sign(array $claims, string $secretKey): string
    {
        $head = self::encode(json_encode(['alg' => self::ALGORITHM, 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $body = self::encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $signature = sodium_crypto_sign_detached($head . '.' . $body, StandardWebhooks::secretKeyBytes($secretKey));

        return $head . '.' . $body . '.' . self::encode($signature);
    }

    /**
     * The Ed25519 keys of a JWK set, by kid where there is one.
     *
     * @param list<array<string, mixed>> $jwks
     *
     * @return array<int|string, string>
     */
    public static function publicKeys(array $jwks): array
    {
        $keys = [];

        foreach ($jwks as $jwk) {
            if (!is_array($jwk) || ($jwk['kty'] ?? null) !== 'OKP' || ($jwk['crv'] ?? null) !== 'Ed25519' || ($jwk['use'] ?? 'sig') !== 'sig' || ($jwk['alg'] ?? self::ALGORITHM) !== self::ALGORITHM) {
                continue;
            }

            $key = is_string($jwk['x'] ?? null) ? self::decode($jwk['x']) : null;

            if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                continue;
            }

            if (is_string($jwk['kid'] ?? null) && $jwk['kid'] !== '') {
                $keys[$jwk['kid']] = $key;
            }
            else {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    public static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function decode(string $data): ?string
    {
        if (preg_match('~^[A-Za-z0-9_-]*$~D', $data) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }
}
