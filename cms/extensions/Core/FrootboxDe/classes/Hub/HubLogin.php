<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

/**
 * Signing in through frootbox.de (frootbox.de 0040, after CMS 0322 in
 * Frootbox 2): OpenID Connect with the hub as the only provider, the
 * authorization code flow with PKCE (S256), private_key_jwt with the key
 * of the connection, back-channel logout and the messages of the hub
 * about access. Nothing of the hub is kept except the link of an account.
 */
class HubLogin
{
    public const PATH = '/.well-known/frootbox/';
    public const LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';
    public const ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
    public const DEFAULT_MAX_ROLE = 'admin';
    private const STATE_MINUTES = 10;
    private const LEEWAY = 60;
    private const MAX_AGE = 300;

    /** @var array<string, array<string, string>> */
    private array $metadata = [];

    public function __construct(
        private readonly Hub $hub,
        private readonly HubClient $client,
        private readonly Accounts $accounts,
        private readonly Sessions $sessions,
        private readonly \DI\Container $container,
    ) {}

    /**
     * The hub as provider while the sign-in is on, or null.
     *
     * @return array{issuer: string, clientId: string, secretKey: string, maxRole: string}|null
     */
    public function provider(): ?array
    {
        $state = $this->hub->current();

        if (!Hub::connected($state) || empty($state['login']) || empty($state['secretKey']) || !is_string($state['hubUrl'] ?? null)) {
            return null;
        }

        return [
            'issuer' => $state['hubUrl'],
            'clientId' => (string) $state['connectionId'],
            'secretKey' => (string) $state['secretKey'],
            'maxRole' => isset(Accounts::ROLES[$state['loginMaxRole'] ?? '']) ? $state['loginMaxRole'] : self::DEFAULT_MAX_ROLE,
        ];
    }

    /**
     * @return array{redirectUri: string, logoutUri: string, initiateUri: string}
     */
    public static function addresses(string $site): array
    {
        return [
            'redirectUri' => $site . self::PATH . 'login/callback',
            'logoutUri' => $site . self::PATH . 'logout',
            'initiateUri' => $site . self::PATH . 'login',
        ];
    }

    /**
     * Where the backend goes after signing in: a path under /cms/admin,
     * nothing else.
     */
    public static function next(mixed $next): string
    {
        $base = self::serverPath() . 'cms/admin';

        if (!is_string($next) || !str_starts_with($next, $base) || preg_match('~[\s\x00-\x1f\\\\]|//~', $next) === 1 || strlen($next) > 1000) {
            return $base . '/';
        }

        return $next;
    }

    /**
     * Starts signing in and returns the address of the hub for the browser.
     * $linkUserId links the account signed in now instead (switching on).
     */
    public function start(mixed $next, ?int $linkUserId = null): string
    {
        $provider = $this->provider() ?? throw new AccessException(409, 'login-off', 'Die Anmeldung über frootbox.de ist auf dieser Website aus.');
        $site = $this->hub->siteUrl() ?? throw new AccessException(409, 'no-site', 'Die Adresse der Website ist unbekannt.');
        $metadata = $this->metadata($provider['issuer']);

        $state = self::random();
        $nonce = self::random();
        $verifier = self::random() . self::random();
        $redirectUri = self::addresses($site)['redirectUri'];

        $pending = is_array($_SESSION['frootboxDe']['signIn'] ?? null) ? $_SESSION['frootboxDe']['signIn'] : [];
        $pending = array_filter($pending, static fn (mixed $entry): bool => is_array($entry) && (int) ($entry['until'] ?? 0) > time());
        $pending = array_slice($pending, -4, null, true);
        $pending[$state] = [
            'nonce' => $nonce,
            'verifier' => $verifier,
            'redirectUri' => $redirectUri,
            'next' => self::next($next),
            'link' => $linkUserId,
            'until' => time() + self::STATE_MINUTES * 60,
        ];
        $_SESSION['frootboxDe']['signIn'] = $pending;

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $provider['clientId'],
            'redirect_uri' => $redirectUri,
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => Jws::encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return $metadata['authorization_endpoint'] . (str_contains($metadata['authorization_endpoint'], '?') ? '&' : '?') . $query;
    }

    /**
     * The start from the hub ("open", OIDC Core 4): only with the issuer
     * of the connection, so the hub never carries a code into the website.
     */
    public function initiate(mixed $issuer): string
    {
        $provider = $this->provider() ?? throw new AccessException(409, 'login-off', 'Die Anmeldung über frootbox.de ist auf dieser Website aus.');

        if (!is_string($issuer) || rtrim($issuer, '/') !== $provider['issuer']) {
            throw new AccessException(400, 'issuer', 'Der Start kommt nicht vom verbundenen frootbox.de.');
        }

        return $this->start(null);
    }

    /**
     * Back from the hub with code and state: redeems the code, checks the
     * ID token, finds or makes the account and signs it in.
     *
     * @return array{next: string, linked: bool}
     */
    public function complete(mixed $code, mixed $stateParameter, \Frootbox\Session $session): array
    {
        $pending = is_string($stateParameter) ? ($_SESSION['frootboxDe']['signIn'][$stateParameter] ?? null) : null;

        if (is_string($stateParameter)) {
            unset($_SESSION['frootboxDe']['signIn'][$stateParameter]);
        }

        if (!is_array($pending) || (int) ($pending['until'] ?? 0) <= time()) {
            throw new AccessException(400, 'state', 'Die Anmeldung ist abgelaufen oder kam aus einem anderen Browser. Bitte noch einmal beginnen.');
        }

        $next = self::next($pending['next'] ?? null);
        $provider = $this->provider() ?? throw new AccessException(409, 'login-off', 'Die Anmeldung über frootbox.de ist auf dieser Website aus.');

        if (!is_string($code) || $code === '' || strlen($code) > 2000) {
            throw new AccessException(400, 'code', 'frootbox.de hat keinen Code geschickt.');
        }

        $claims = $this->signIn($provider, $code, $pending);
        $subject = (string) $claims['sub'];
        $identity = $this->accounts->findBySubject($provider['issuer'], $subject);

        if (is_int($pending['link'] ?? null)) {
            $userId = $pending['link'];

            if ($session->getUserId() === null || (int) $session->getUserId() !== $userId) {
                throw new AccessException(400, 'state', 'Verknüpfen geht nur mit dem Konto, das gerade angemeldet ist.');
            }

            if ($identity !== null && (int) $identity['userId'] !== $userId) {
                throw new AccessException(409, 'linked-to-other', 'Dein Konto auf frootbox.de ist schon mit einem anderen Konto dieser Website verknüpft.');
            }

            if ($identity === null) {
                if ($this->accounts->findForUser($userId) !== null) {
                    throw new AccessException(409, 'linked-to-other', 'Dieses Konto ist schon mit einer anderen Person auf frootbox.de verknüpft.');
                }

                $this->accounts->link($provider['issuer'], $subject, $userId, managed: false);
            }

            $this->log('FrootboxDeLinked', $userId, [$subject]);

            return ['next' => $next, 'linked' => true];
        }

        $role = Accounts::cap(is_array($claims['hub_access'] ?? null) ? ($claims['hub_access']['role'] ?? null) : null, $provider['maxRole']);

        if ($role === null) {
            throw new AccessException(403, 'no-access', 'Du hast über frootbox.de keinen Zugang zu dieser Website.');
        }

        $user = $identity === null ? null : $this->accounts->user((int) $identity['userId']);

        if ($identity !== null && $user === null) {
            $this->accounts->forget((int) $identity['id']);
            $identity = null;
        }

        if ($identity === null) {
            $email = is_string($claims['email'] ?? null) ? $claims['email'] : '';

            if ($email === '' || $this->accounts->userByEmail($email) !== null) {
                throw new AccessException(409, 'email-taken', $email === ''
                    ? 'frootbox.de hat keine E-Mail geschickt.'
                    : 'Zu Deiner E-Mail gibt es hier schon ein Konto. Ein Admin verknüpft es auf frootbox.de, oder Du selbst in der App „frootbox.de“ nach der Anmeldung mit Passwort.');
            }

            if (($claims['email_verified'] ?? null) !== true) {
                throw new AccessException(409, 'email-unverified', 'Bestätige zuerst Deine E-Mail auf frootbox.de.');
            }

            $name = is_string($claims['name'] ?? null) && trim($claims['name']) !== '' ? trim($claims['name']) : $email;
            $user = $this->accounts->grant($provider['issuer'], $subject, $email, $name, $role)['user'];
            $identity = $this->accounts->findBySubject($provider['issuer'], $subject) ?? throw new AccessException(500, 'link', 'Die Verknüpfung fehlt.');
        }
        elseif (!empty($identity['managed'])) {
            $this->accounts->apply($user, $role, $identity);
        }
        elseif (Accounts::level($user->getType()) > Accounts::roleLevel($role)) {
            throw new AccessException(403, 'ranks-higher', 'Dein Konto hat hier mehr Rechte, als über frootbox.de erlaubt sind. Melde Dich mit Passwort an.');
        }

        if (Accounts::level($user->getType()) === 0) {
            throw new AccessException(403, 'visitor', 'Konten für Besucher melden sich nicht über frootbox.de an.');
        }

        $this->accounts->touch((int) $identity['id']);

        // A new session id for the new rights, and an end after twelve hours.
        $session->setUser($user);
        session_regenerate_id(true);
        $until = time() + Sessions::HOURS * 3600;
        $_SESSION['user']['expiresAt'] = $until;
        $sid = is_string($claims['sid'] ?? null) ? mb_substr($claims['sid'], 0, 255) : null;
        $this->sessions->remember(session_id(), $sid, $subject, (int) $user->getId(), $until);
        $this->log('FrootboxDeSignedIn', (int) $user->getId(), [$subject, $role]);

        return ['next' => $next, 'linked' => false];
    }

    /**
     * A logout token of the hub (Back-Channel Logout 1.0): ends the
     * sessions of this sign-in (sid) or all of the person (sub).
     */
    public function logout(mixed $token): int
    {
        $provider = $this->provider() ?? throw new AccessException(400, 'login-off', 'Signing in through the hub is off.');

        if (!is_string($token) || $token === '') {
            throw new AccessException(400, 'invalid_request', 'logout_token is missing.');
        }

        $claims = $this->decode($provider, $token);
        $events = $claims['events'] ?? null;

        if (!is_array($events) || !array_key_exists(self::LOGOUT_EVENT, $events) || array_key_exists('nonce', $claims)) {
            throw new AccessException(400, 'invalid_request', 'This is no logout token.');
        }

        $jti = $claims['jti'] ?? null;
        $sid = $claims['sid'] ?? null;
        $sub = $claims['sub'] ?? null;

        if (!is_string($jti) || $jti === '' || (!is_string($sid) && !is_string($sub))) {
            throw new AccessException(400, 'invalid_request', 'jti and sid or sub are required.');
        }

        if (!$this->hub->firstSeen('jti ' . $jti)) {
            throw new AccessException(400, 'invalid_request', 'This logout token came already.');
        }

        $ended = is_string($sid) ? $this->sessions->endBySid($sid) : $this->sessions->endBySubject((string) $sub);
        $this->log('FrootboxDeLogout', null, [is_string($sid) ? 'sid' : 'sub', $ended]);

        return $ended;
    }

    /**
     * A message of the hub about access (frootbox.de 0038): gives or
     * changes access in the name of the actor, with the rights of the
     * actor's account here, or takes it (role null) without them.
     *
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    public function access(array $data): array
    {
        $provider = $this->provider() ?? throw new AccessException(409, 'login-off', 'Signing in through the hub is off on this website.');
        $person = is_array($data['person'] ?? null) ? $data['person'] : [];
        $actor = is_array($data['actor'] ?? null) ? $data['actor'] : [];
        $subject = $person['sub'] ?? null;
        $role = $data['role'] ?? null;

        if (!is_string($subject) || $subject === '' || ($role !== null && !is_string($role))) {
            throw new AccessException(400, 'input', 'person.sub is required, role is a name or null.');
        }

        if ($role === null) {
            $result = $this->accounts->revoke($provider['issuer'], $subject);
            $this->sessions->endBySubject($subject);
            $this->log('FrootboxDeAccess', null, [$subject, null, $result]);

            return ['result' => $result];
        }

        if (!isset(Accounts::ROLES[$role])) {
            throw new AccessException(422, 'input', 'role must be editor, admin, superuser or null.');
        }

        $email = $person['email'] ?? null;
        $name = is_string($person['name'] ?? null) && trim($person['name']) !== '' ? trim($person['name']) : $email;

        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false || !is_string($name) || ($person['email_verified'] ?? null) !== true) {
            throw new AccessException(422, 'input', 'person needs a confirmed email.');
        }

        $identity = is_string($actor['sub'] ?? null) ? $this->accounts->findBySubject($provider['issuer'], $actor['sub']) : null;
        $user = $identity === null || !empty($identity['blocked']) ? null : $this->accounts->user((int) $identity['userId']);

        if ($user === null) {
            throw new AccessException(404, 'unknown-actor', 'The website does not know you yet: sign in there through the hub once.');
        }

        // The same rule as for signing in: never more than the hub may give.
        $allowed = Accounts::cap(is_string($actor['role'] ?? null) ? $actor['role'] : null, $provider['maxRole']);
        $level = Accounts::level($user->getType());

        if ($allowed === null) {
            throw new AccessException(403, 'forbidden', 'You have no access to this website through the hub.');
        }

        if ($level > Accounts::roleLevel($allowed)) {
            throw new AccessException(409, 'ranks-higher', 'Your account on the website ranks above what the hub may give.');
        }

        // As in the user manager: only admins manage accounts, and only up to their own rank.
        $target = Accounts::cap($role, $provider['maxRole']);
        $existing = $this->accounts->findBySubject($provider['issuer'], $subject);
        $existingUser = $existing !== null ? $this->accounts->user((int) $existing['userId']) : $this->accounts->userByEmail($email);

        if ($level < Accounts::level('Admin') || Accounts::roleLevel($target) > $level || ($existingUser !== null && Accounts::level($existingUser->getType()) > $level)) {
            throw new AccessException(403, 'forbidden', 'Your account on the website may not give this access.');
        }

        $granted = $this->accounts->grant($provider['issuer'], $subject, $email, mb_substr($name, 0, 255), (string) $target);
        $this->log('FrootboxDeAccess', (int) $user->getId(), [$subject, $target, $granted['result']]);

        return ['result' => $granted['result'], 'user' => ['id' => (int) $granted['user']->getId(), 'name' => $granted['user']->getName()]];
    }

    /**
     * Redeems the code at the token endpoint and checks the ID token after
     * OIDC Core 3.1.3.7.
     *
     * @param array{issuer: string, clientId: string, secretKey: string, maxRole: string} $provider
     * @param array<string, mixed>                                                         $pending
     *
     * @return array<string, mixed>
     */
    private function signIn(array $provider, string $code, array $pending): array
    {
        $endpoint = $this->metadata($provider['issuer'])['token_endpoint'];
        $now = time();

        try {
            $answer = $this->client->form($endpoint, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => (string) $pending['redirectUri'],
                'code_verifier' => (string) $pending['verifier'],
                'client_id' => $provider['clientId'],
                'client_assertion_type' => self::ASSERTION_TYPE,
                'client_assertion' => Jws::sign([
                    'iss' => $provider['clientId'],
                    'sub' => $provider['clientId'],
                    'aud' => $endpoint,
                    'jti' => self::random(),
                    'iat' => $now,
                    'exp' => $now + 60,
                ], $provider['secretKey']),
            ]);
        }
        catch (HubException $exception) {
            throw new AccessException(502, 'token', 'frootbox.de hat die Anmeldung nicht bestätigt. ' . $exception->getMessage());
        }

        $claims = $this->decode($provider, is_string($answer['id_token'] ?? null) ? $answer['id_token'] : '');

        if (!is_string($claims['nonce'] ?? null) || !hash_equals((string) $pending['nonce'], $claims['nonce'])) {
            throw new AccessException(400, 'nonce', 'Die Antwort von frootbox.de gehört nicht zu dieser Anmeldung.');
        }

        if (!is_int($claims['exp'] ?? null) || !is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new AccessException(400, 'token', 'Die Antwort von frootbox.de ist unvollständig.');
        }

        return $claims;
    }

    /**
     * Checks signature, issuer, audience and times of a token of the hub.
     *
     * @param array{issuer: string, clientId: string, secretKey: string, maxRole: string} $provider
     *
     * @return array<string, mixed>
     */
    private function decode(array $provider, string $token): array
    {
        $claims = Jws::verify($token, $this->keys($provider['issuer']));
        $now = time();

        if ($claims === null || ($claims['iss'] ?? null) !== $provider['issuer']) {
            throw new AccessException(400, 'invalid_request', 'The token is not signed by the hub of the connection.');
        }

        $audience = $claims['aud'] ?? null;
        $audience = is_string($audience) ? [$audience] : (is_array($audience) ? $audience : []);
        $party = $claims['azp'] ?? null;

        if (!in_array($provider['clientId'], $audience, true) || (count($audience) > 1 && $party === null) || ($party !== null && $party !== $provider['clientId'])) {
            throw new AccessException(400, 'invalid_request', 'The token is for another website.');
        }

        $issuedAt = $claims['iat'] ?? null;
        $expires = $claims['exp'] ?? null;

        if (!is_int($issuedAt) || $issuedAt < $now - self::MAX_AGE - self::LEEWAY || $issuedAt > $now + self::LEEWAY || (is_int($expires) && $expires < $now - self::LEEWAY) || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now + self::LEEWAY))) {
            throw new AccessException(400, 'invalid_request', 'The token is too old or not yet valid.');
        }

        return $claims;
    }

    /**
     * Discovery of the hub: the endpoints must lie under the issuer.
     *
     * @return array<string, string>
     */
    private function metadata(string $issuer): array
    {
        if (isset($this->metadata[$issuer])) {
            return $this->metadata[$issuer];
        }

        try {
            $data = $this->client->json($issuer . '/.well-known/openid-configuration');
        }
        catch (HubException $exception) {
            throw new AccessException(502, 'discovery', $exception->getMessage());
        }

        if (($data['issuer'] ?? null) !== $issuer) {
            throw new AccessException(502, 'discovery', 'frootbox.de meldet einen anderen Issuer.');
        }

        $metadata = [];

        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $name) {
            $value = $data[$name] ?? null;

            if (!is_string($value) || !str_starts_with($value, $issuer . '/') || preg_match('~[\s\x00-\x1f]~', $value) === 1) {
                throw new AccessException(502, 'discovery', 'frootbox.de meldet keine gültige Adresse für ' . $name . '.');
            }

            $metadata[$name] = $value;
        }

        return $this->metadata[$issuer] = $metadata;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function keys(string $issuer): array
    {
        try {
            $data = $this->client->json($this->metadata($issuer)['jwks_uri']);
        }
        catch (HubException $exception) {
            throw new AccessException(502, 'keys', $exception->getMessage());
        }

        $keys = is_array($data['keys'] ?? null) ? array_values(array_filter($data['keys'], 'is_array')) : [];

        return Jws::publicKeys($keys) === [] ? throw new AccessException(502, 'keys', 'frootbox.de nennt keine Schlüssel.') : $keys;
    }

    /**
     * @param list<mixed> $details
     */
    private function log(string $code, ?int $userId, array $details): void
    {
        try {
            $this->container->get(\Frootbox\Persistence\Repositories\SystemLogs::class)->insert(new \Frootbox\Persistence\SystemLog([
                'userId' => $userId,
                'log_code' => $code,
                'config' => $details,
            ]));
        }
        catch (\Throwable) {
            // The log never stops signing in.
        }
    }

    private static function random(): string
    {
        return Jws::encode(random_bytes(32));
    }

    private static function serverPath(): string
    {
        return defined('SERVER_PATH') ? (string) SERVER_PATH : '/';
    }
}
