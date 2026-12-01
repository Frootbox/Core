<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

/**
 * Ed25519 without the extension sodium: some hosters leave it out, and
 * the website cannot change PHP. Then the same functions come from
 * paragonie/sodium_compat (ISC) in lib/sodium_compat, plain PHP, slower,
 * but only a few signatures per exchange with the hub.
 */
final class Sodium
{
    public static function load(): void
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            require_once dirname(__DIR__, 2) . '/lib/sodium_compat/autoload.php';
        }
    }

    public static function native(): bool
    {
        return extension_loaded('sodium');
    }
}
