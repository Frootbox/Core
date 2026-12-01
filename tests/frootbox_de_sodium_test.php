<?php

// Core/FrootboxDe: Ed25519 from paragonie/sodium_compat for PHP without the extension sodium.
// The polyfill functions call ParagonIE_Sodium_Compat; here it runs in plain PHP and must
// sign and verify exactly like the extension.

$base = dirname(__DIR__) . '/cms/extensions/Core/FrootboxDe/';
require $base . 'lib/sodium_compat/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

ParagonIE_Sodium_Compat::$disableFallbackForUnitTests = true;

$seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
$message = 'frootbox-connect-verify-v1:req_12345678:' . str_repeat('a', 20);

$started = microtime(true);
$pair = ParagonIE_Sodium_Compat::crypto_sign_seed_keypair($seed);
$secret = ParagonIE_Sodium_Compat::crypto_sign_secretkey($pair);
$public = ParagonIE_Sodium_Compat::crypto_sign_publickey($pair);
$signature = ParagonIE_Sodium_Compat::crypto_sign_detached($message, $secret);
$valid = ParagonIE_Sodium_Compat::crypto_sign_verify_detached($signature, $message, $public);
$tampered = ParagonIE_Sodium_Compat::crypto_sign_verify_detached($signature, $message . ' ', $public);
$elapsed = microtime(true) - $started;

if (extension_loaded('sodium')) {
    $native = sodium_crypto_sign_seed_keypair($seed);
    check($pair === $native, 'The key pair from a seed is the one of the extension.');
    check($signature === sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($native)), 'The signature is the one of the extension.');
    check(sodium_crypto_sign_verify_detached($signature, $message, $public), 'The extension accepts it.');
}

check($valid, 'The own signature verifies.');
check(!$tampered, 'A changed message does not.');

// The class of the extension loads the library only without sodium.
require $base . 'classes/Hub/Sodium.php';
Frootbox\Ext\Core\FrootboxDe\Hub\Sodium::load();
check(function_exists('sodium_crypto_sign_detached'), 'The functions exist after load().');

printf("frootbox_de_sodium_test: OK (plain PHP: %.0f ms for key pair, sign and two checks)\n", $elapsed * 1000);
