<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

/**
 * Sessions started through the hub (frootbox.de 0040). Each sign-in notes
 * the id of the PHP session with sid, sub and the end in the state file;
 * a logout token, a revoked access or turning the sign-in off ends them by
 * opening and destroying them through the session API. So the core needs
 * no hook on every request. Entries go after twelve hours, when the
 * session has ended anyway.
 */
class Sessions
{
    public const HOURS = 12;

    public function __construct(
        private readonly State $state,
    ) {}

    public function remember(string $sessionId, ?string $sid, string $subject, int $userId, int $until): void
    {
        $this->state->update(static function (array $state) use ($sessionId, $sid, $subject, $userId, $until): array {
            $sessions = self::alive($state);
            $sessions[$sessionId] = ['sid' => $sid, 'sub' => $subject, 'userId' => $userId, 'until' => $until];
            $state['hubSessions'] = $sessions;

            return $state;
        });
    }

    public function endBySid(string $sid): int
    {
        return $this->end(static fn (array $entry): bool => is_string($entry['sid'] ?? null) && hash_equals($entry['sid'], $sid));
    }

    public function endBySubject(string $subject): int
    {
        return $this->end(static fn (array $entry): bool => is_string($entry['sub'] ?? null) && hash_equals($entry['sub'], $subject));
    }

    public function endAll(): int
    {
        return $this->end(static fn (): bool => true);
    }

    /**
     * @param callable(array<string, mixed>): bool $match
     */
    public function end(callable $match): int
    {
        $ended = [];

        $this->state->update(static function (array $state) use ($match, &$ended): array {
            $sessions = self::alive($state);

            foreach ($sessions as $id => $entry) {
                if ($match($entry)) {
                    $ended[] = (string) $id;
                    unset($sessions[$id]);
                }
            }

            $state['hubSessions'] = $sessions;

            return $state;
        });

        self::destroy($ended);

        return count($ended);
    }

    /**
     * Destroys PHP sessions by id. The session of this request is closed
     * first and not resumed: callbacks of the hub need none.
     *
     * @param list<string> $ids
     */
    public static function destroy(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $cookies = ini_get('session.use_cookies');
        $strict = ini_get('session.use_strict_mode');
        @ini_set('session.use_cookies', '0');
        @ini_set('session.use_strict_mode', '0');
        $limiter = session_cache_limiter('');

        foreach ($ids as $id) {
            if (preg_match('~^[A-Za-z0-9,-]{16,256}$~D', $id) !== 1) {
                continue;
            }

            session_id($id);

            if (@session_start()) {
                $_SESSION = [];
                session_destroy();
            }
        }

        session_cache_limiter((string) $limiter);
        @ini_set('session.use_cookies', (string) $cookies);
        @ini_set('session.use_strict_mode', (string) $strict);
        $_SESSION = [];
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, array<string, mixed>>
     */
    private static function alive(array $state): array
    {
        $now = time();

        return array_filter(
            is_array($state['hubSessions'] ?? null) ? $state['hubSessions'] : [],
            static fn (mixed $entry): bool => is_array($entry) && (int) ($entry['until'] ?? 0) > $now,
        );
    }
}
