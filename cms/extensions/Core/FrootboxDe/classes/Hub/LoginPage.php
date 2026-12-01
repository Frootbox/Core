<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

/**
 * What the sign-in page of the backend shows for frootbox.de (frootbox.de
 * 0040): the button while the sign-in through the hub is on, and the
 * error of the last attempt. Read without the container, so the page in
 * the core only asks whether this class exists.
 */
final class LoginPage
{
    /**
     * @return array{url: string, title: string, error: string|null}|null
     */
    public static function button(mixed $redirect, ?State $state = null): ?array
    {
        $error = self::pull();

        try {
            $data = ($state ?? new State())->read();
        }
        catch (HubException) {
            return null;
        }

        if (!Hub::connected($data) || empty($data['login'])) {
            return $error === null ? null : ['url' => '', 'title' => '', 'error' => $error];
        }

        $base = (defined('SERVER_PATH') ? SERVER_PATH : '/') . ltrim(HubLogin::PATH, '/') . 'login';
        $next = is_string($redirect) && $redirect !== '' ? HubLogin::next($redirect) : null;

        return [
            'url' => $base . ($next !== null ? '?' . http_build_query(['next' => $next]) : ''),
            'title' => 'Mit frootbox.de anmelden',
            'error' => $error,
        ];
    }

    public static function fail(string $message): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['frootboxDe']['loginError'] = mb_substr($message, 0, 500);
        }
    }

    private static function pull(): ?string
    {
        $error = $_SESSION['frootboxDe']['loginError'] ?? null;
        unset($_SESSION['frootboxDe']['loginError']);

        return is_string($error) ? $error : null;
    }
}
