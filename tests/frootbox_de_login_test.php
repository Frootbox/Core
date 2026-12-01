<?php

// Core/FrootboxDe: signing in through frootbox.de (frootbox.de 0040) against a hub
// played by this test: JWS, the code flow, linking, roles, access, back-channel logout.

require dirname(__DIR__) . '/lib/autoload.php';
define('CORE_DIR', dirname(__DIR__) . '/');
define('SERVER_PATH', '/');
require CORE_DIR . 'cms/classes/Front.php';
spl_autoload_register('Frootbox\\Front::autoload');
spl_autoload_register(static function (string $class): void {
    $prefix = 'Frootbox\\Ext\\Core\\FrootboxDe\\';
    if (str_starts_with($class, $prefix)) {
        require CORE_DIR . 'cms/extensions/Core/FrootboxDe/classes/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

use Frootbox\Ext\Core\FrootboxDe\Hub\AccessException;
use Frootbox\Ext\Core\FrootboxDe\Hub\Accounts;
use Frootbox\Ext\Core\FrootboxDe\Hub\Hub;
use Frootbox\Ext\Core\FrootboxDe\Hub\HubClient;
use Frootbox\Ext\Core\FrootboxDe\Hub\HubLogin;
use Frootbox\Ext\Core\FrootboxDe\Hub\Jws;
use Frootbox\Ext\Core\FrootboxDe\Hub\LoginPage;
use Frootbox\Ext\Core\FrootboxDe\Hub\Sessions;
use Frootbox\Ext\Core\FrootboxDe\Hub\StandardWebhooks;
use Frootbox\Ext\Core\FrootboxDe\Hub\State;
use Frootbox\Persistence\User;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param callable(): mixed $call
 */
function fails(callable $call, string $code, string $message): AccessException
{
    try {
        $call();
    }
    catch (AccessException $exception) {
        check($exception->problem === $code, $message . ' (got ' . $exception->problem . ': ' . $exception->getMessage() . ')');

        return $exception;
    }

    throw new RuntimeException($message . ' (no exception)');
}

const ISSUER = 'https://hub.example.org';
const SITE = 'https://www.example.org';
const CONNECTION = 'con_0123456789abcdef';

$hubKey = StandardWebhooks::keyPair();
$siteKey = StandardWebhooks::keyPair();
$otherKey = StandardWebhooks::keyPair();

function jwk(string $public, string $kid): array
{
    return ['kty' => 'OKP', 'crv' => 'Ed25519', 'use' => 'sig', 'alg' => 'EdDSA', 'kid' => $kid, 'x' => Jws::encode((string) base64_decode(substr($public, 5), true))];
}

/** A token of the hub, signed with its key. */
function token(array $claims, string $secret, string $kid = 'k1'): string
{
    $head = Jws::encode(json_encode(['alg' => 'EdDSA', 'kid' => $kid, 'typ' => 'JWT']));
    $body = Jws::encode(json_encode($claims));

    return $head . '.' . $body . '.' . Jws::encode(sodium_crypto_sign_detached($head . '.' . $body, StandardWebhooks::secretKeyBytes($secret)));
}

// JWS: EdDSA only, the key from the set, nothing else
$jwks = [jwk($hubKey['public'], 'k1')];
$signed = token(['iss' => ISSUER, 'sub' => 'usr_1'], $hubKey['secret']);
check(Jws::verify($signed, $jwks) === ['iss' => ISSUER, 'sub' => 'usr_1'], 'A token of the hub verifies.');
check(Jws::verify($signed, [jwk($otherKey['public'], 'k1')]) === null, 'Another key does not.');
check(Jws::verify($signed, [jwk($hubKey['public'], 'k2')]) === null, 'A key with another kid is not tried.');
[$h, $b, $s] = explode('.', $signed);
check(Jws::verify(Jws::encode('{"alg":"none"}') . '.' . $b . '.', $jwks) === null, 'alg none never.');
check(Jws::verify(Jws::encode('{"alg":"HS256","kid":"k1"}') . '.' . $b . '.' . $s, $jwks) === null, 'HS256 never.');
check(Jws::verify($h . '.' . Jws::encode('{"iss":"x"}') . '.' . $s, $jwks) === null, 'A changed payload fails.');
check(Jws::publicKeys([['kty' => 'RSA', 'n' => 'x', 'e' => 'AQAB']]) === [], 'RSA keys are not taken.');
$own = Jws::sign(['iss' => CONNECTION], $siteKey['secret']);
check(Jws::verify($own, [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => Jws::encode((string) base64_decode(substr($siteKey['public'], 5), true))]]) === ['iss' => CONNECTION], 'The site signs its assertion with the key of the connection.');

// Roles: the hub never gives more than the highest role
check(Accounts::cap('superuser', 'admin') === 'admin', 'superuser is capped to admin.');
check(Accounts::cap('editor', 'admin') === 'editor', 'editor stays editor.');
check(Accounts::cap('owner', 'admin') === null, 'An unknown role is no access.');
check(Accounts::cap(null, 'superuser') === null, 'No role is no access.');
check(Accounts::level('User') === 0 && Accounts::level('SuperAdmin') > Accounts::level('Admin'), 'Visitors rank nowhere.');

// Where the backend goes after signing in
check(HubLogin::next('/cms/admin/Page/index') === '/cms/admin/Page/index', 'A path of the backend is kept.');
check(HubLogin::next('https://evil.example/cms/admin') === '/cms/admin/', 'Another host is not.');
check(HubLogin::next('/cms/admin//evil.example') === '/cms/admin/', 'Two slashes are not.');
check(HubLogin::next('/news') === '/cms/admin/', 'Paths outside the backend are not.');

/** Accounts in memory instead of the database. */
final class MemoryAccounts extends Accounts
{
    /** @var array<int, array<string, mixed>> */
    public array $identities = [];
    /** @var array<int, User> */
    public array $users = [];
    public array $passwords = [];
    private int $next = 1;

    public function __construct() {}

    public function addUser(string $email, string $type, string $password = 'hash'): User
    {
        $user = new User(['id' => 100 + count($this->users), 'email' => $email, 'type' => $type]);
        $this->users[$user->getId()] = $user;
        $this->passwords[$user->getId()] = $password;

        return $user;
    }

    public function findBySubject(string $issuer, string $subject): ?array
    {
        foreach ($this->identities as $row) {
            if ($row['issuer'] === $issuer && $row['subject'] === $subject) {
                return $row;
            }
        }

        return null;
    }

    public function findForUser(int $userId): ?array
    {
        foreach ($this->identities as $row) {
            if ($row['userId'] === $userId) {
                return $row;
            }
        }

        return null;
    }

    public function list(): array
    {
        return array_values($this->identities);
    }

    public function user(int $id): ?User
    {
        return $this->users[$id] ?? null;
    }

    public function userByEmail(string $email): ?User
    {
        foreach ($this->users as $user) {
            if ($user->getEmail() === $email) {
                return $user;
            }
        }

        return null;
    }

    public function link(string $issuer, string $subject, int $userId, bool $managed): void
    {
        $id = $this->next++;
        $this->identities[$id] = ['id' => $id, 'issuer' => $issuer, 'subject' => $subject, 'userId' => $userId, 'managed' => $managed ? 1 : 0, 'blocked' => 0, 'lastUsed' => null];
    }

    public function touch(int $id): void
    {
        $this->identities[$id]['lastUsed'] = date('Y-m-d H:i:s');
    }

    public function forget(int $id): void
    {
        unset($this->identities[$id]);
    }

    protected function insertUser(array $data): User
    {
        $user = $this->addUser($data['email'], $data['type'], '');
        $user->setFirstName($data['firstName']);
        $user->setLastName($data['lastName']);
        $this->passwords[$user->getId()] = null;

        return $user;
    }

    protected function saveUser(User $user): void {}

    protected function setBlocked(int $id, bool $blocked): void
    {
        $this->identities[$id]['blocked'] = $blocked ? 1 : 0;
    }

    protected function clearPassword(int $userId): void
    {
        $this->passwords[$userId] = null;
    }
}

/** The hub: discovery, keys and the token endpoint. */
final class FakeHub extends HubClient
{
    public ?array $idClaims = null;
    public array $forms = [];
    public array $sent = [];

    public function __construct(private readonly array $keys, private readonly string $secret, private readonly string $sitePublic) {}

    public function send(string $secretKey, string $hubUrl, string $method, string $path, array $body = []): array
    {
        $this->sent[] = [$method, $path, $body];

        return [];
    }

    protected function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if ($url === ISSUER . '/.well-known/openid-configuration') {
            return ['issuer' => ISSUER, 'authorization_endpoint' => ISSUER . '/oidc/authorize', 'token_endpoint' => ISSUER . '/oidc/token', 'jwks_uri' => ISSUER . '/oidc/jwks'];
        }

        if ($url === ISSUER . '/oidc/jwks') {
            return ['keys' => $this->keys];
        }

        if ($url === ISSUER . '/oidc/token') {
            parse_str((string) $body, $form);
            $this->forms[] = $form;
            $assertion = Jws::verify($form['client_assertion'], [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => Jws::encode((string) base64_decode(substr($this->sitePublic, 5), true))]]);
            check($assertion !== null && $assertion['iss'] === CONNECTION && $assertion['aud'] === ISSUER . '/oidc/token', 'The site proves itself with private_key_jwt.');
            check($form['client_assertion_type'] === HubLogin::ASSERTION_TYPE && $form['grant_type'] === 'authorization_code', 'The form is a code grant.');

            return ['id_token' => token($this->idClaims, $this->secret), 'token_type' => 'Bearer'];
        }

        throw new RuntimeException('Unexpected request ' . $method . ' ' . $url);
    }
}

session_save_path($sessions = sys_get_temp_dir() . '/frootbox-de-sessions-' . bin2hex(random_bytes(4)));
mkdir($sessions);
ini_set('session.use_cookies', '0');
ini_set('session.use_strict_mode', '0');
session_cache_limiter('');

$file = sys_get_temp_dir() . '/frootbox-de-login-' . bin2hex(random_bytes(4)) . '.php';
$state = new State($file);
$state->update(static fn (): array => [
    'secretKey' => $siteKey['secret'],
    'publicKey' => $siteKey['public'],
    'hubUrl' => ISSUER,
    'hubKeys' => [$hubKey['public']],
    'connectionId' => CONNECTION,
    'status' => true,
    'login' => true,
    'loginMaxRole' => 'admin',
]);

$config = new \Frootbox\Config\Config();
$config->append(['Ext' => ['Core' => ['FrootboxDe' => ['siteUrl' => SITE]]]]);
$client = new FakeHub([jwk($hubKey['public'], 'k1')], $hubKey['secret'], $siteKey['public']);
$tracked = new Sessions($state);
$hub = new Hub($config, $state, $client, $tracked);
$accounts = new MemoryAccounts();
$login = new HubLogin($hub, $client, $accounts, $tracked, new \DI\Container());

/** A session of the backend as the browser has it. */
function browser(): \Frootbox\Session
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    session_id('test' . bin2hex(random_bytes(12)));
    session_start();
    $_SESSION = [];

    return (new ReflectionClass(\Frootbox\Session::class))->newInstanceWithoutConstructor();
}

/** Starts signing in and comes back with the claims the hub puts in the ID token. */
function signIn(HubLogin $login, FakeHub $client, \Frootbox\Session $session, array $claims, ?int $link = null, ?string $next = null): array
{
    $url = $login->start($next, $link);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    check(str_starts_with($url, ISSUER . '/oidc/authorize?'), 'The browser goes to the hub.');
    check($query['client_id'] === CONNECTION && $query['redirect_uri'] === SITE . '/.well-known/frootbox/login/callback' && $query['code_challenge_method'] === 'S256', 'The request names the connection, the callback and PKCE.');
    $client->idClaims = $claims + ['iss' => ISSUER, 'aud' => CONNECTION, 'iat' => time(), 'exp' => time() + 300, 'nonce' => $query['nonce']];
    $result = $login->complete('code-' . bin2hex(random_bytes(4)), $query['state'], $session);
    $verifier = end($client->forms)['code_verifier'];
    check(Jws::encode(hash('sha256', $verifier, true)) === $query['code_challenge'], 'The verifier belongs to the challenge.');

    return $result;
}

$person = ['sub' => 'usr_anna', 'sid' => 'ses_1', 'email' => 'anna@example.org', 'email_verified' => true, 'name' => 'Anna Beispiel', 'hub_access' => ['role' => 'admin', 'organization' => ['id' => 1, 'name' => 'Agentur']]];

// A new person with access: the account comes with the first sign-in, capped by maxRole
$session = browser();
$result = signIn($login, $client, $session, ['hub_access' => ['role' => 'superuser']] + $person, next: '/cms/admin/Page/index');
$anna = $accounts->userByEmail('anna@example.org');
check($result === ['next' => '/cms/admin/Page/index', 'linked' => false], 'Back to where the backend wanted to go.');
check($anna !== null && $anna->getType() === 'Admin' && $anna->getFirstName() === 'Anna' && $anna->getLastName() === 'Beispiel', 'A new account as Admin, never above maxRole.');
check($_SESSION['user']['id'] === $anna->getId() && $_SESSION['user']['expiresAt'] > time() + 11 * 3600, 'Signed in for at most twelve hours.');
check(!empty($accounts->findBySubject(ISSUER, 'usr_anna')['managed']), 'The account is managed through the hub.');
$annaSession = session_id();
session_write_close();
check(is_file($sessions . "/sess_" . $annaSession), "The session is there.");

// A state counts once, and only in the browser that started
fails(fn () => $login->complete('code', 'unknown-state', browser()), 'state', 'An unknown state fails.');
$url = $login->start(null);
parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
$client->idClaims = $person + ['iss' => ISSUER, 'aud' => CONNECTION, 'iat' => time(), 'exp' => time() + 300, 'nonce' => 'other'];
fails(fn () => $login->complete('code', $query['state'], new class extends \Frootbox\Session { public function __construct() {} }), 'nonce', 'A token for another sign-in fails.');
fails(fn () => $login->complete('code', $query['state'], browser()), 'state', 'The state is gone after one try.');

// Tokens of another issuer, for another website or too old
foreach ([
    ['iss' => 'https://evil.example'] + $person,
    ['aud' => 'con_other'] + $person,
    ['iat' => time() - 3600] + $person,
] as $index => $claims) {
    $session = browser();
    $url = $login->start(null);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $client->idClaims = $claims + ['iss' => ISSUER, 'aud' => CONNECTION, 'iat' => time(), 'exp' => time() + 300, 'nonce' => $query['nonce']];
    fails(fn () => $login->complete('code', $query['state'], $session), 'invalid_request', 'Bad token ' . $index . ' fails.');
}

// No access through the hub, a taken email, an unverified email
fails(fn () => signIn($login, $client, browser(), ['sub' => 'usr_x', 'hub_access' => ['role' => null]] + $person), 'no-access', 'Without a role there is no way in.');
$accounts->addUser('bert@example.org', 'Editor');
fails(fn () => signIn($login, $client, browser(), ['sub' => 'usr_bert', 'email' => 'bert@example.org'] + $person), 'email-taken', 'An existing account is not taken over at sign-in.');
fails(fn () => signIn($login, $client, browser(), ['sub' => 'usr_carl', 'email' => 'carl@example.org', 'email_verified' => false] + $person), 'email-unverified', 'An unconfirmed email makes no account.');

// Linking the own account: it keeps its type, and ranks above maxRole only with the password
$admin = $accounts->addUser('owner@example.org', 'SuperAdmin');
$session = browser();
$session->setUser($admin);
$result = signIn($login, $client, $session, ['sub' => 'usr_owner', 'email' => 'owner@example.org'] + $person, link: (int) $admin->getId(), next: '/cms/admin/App/index');
check($result['linked'] === true && empty($accounts->findForUser((int) $admin->getId())['managed']), 'The own account is linked by its owner.');
check($admin->getType() === 'SuperAdmin', 'It keeps its type.');
fails(fn () => signIn($login, $client, browser(), ['sub' => 'usr_owner', 'email' => 'owner@example.org'] + $person), 'ranks-higher', 'A SuperAdmin does not come in while maxRole is admin.');
$state->update(static fn (array $data): array => ['loginMaxRole' => 'superuser'] + $data);
$ownerSession = browser();
signIn($login, $client, $ownerSession, ['sub' => 'usr_owner', 'email' => 'owner@example.org', 'sid' => 'ses_owner', 'hub_access' => ['role' => 'superuser']] + $person);
check($_SESSION['user']['id'] === $admin->getId(), 'With maxRole superuser and the role from the hub it does.');
$ownerSessionId = session_id();
session_write_close();
fails(function () use ($login, $client, $admin): void {
    $session = browser();
    $session->setUser($admin);
    signIn($login, $client, $session, ['sub' => 'usr_anna'] + $GLOBALS['person'], link: (int) $admin->getId());
}, 'linked-to-other', 'A person of the hub links one account only.');

// Access from the hub: in the name of the actor, with the rights of its account here
$message = static fn (array $data): array => $data + ['connection' => CONNECTION, 'actor' => ['sub' => 'usr_owner', 'role' => 'superuser']];
$dora = ['sub' => 'usr_dora', 'email' => 'dora@example.org', 'email_verified' => true, 'name' => 'Dora'];
check($login->access($message(['person' => $dora, 'role' => 'editor']))['result'] === 'created', 'Giving access makes the account at once.');
check($accounts->userByEmail('dora@example.org')->getType() === 'Editor', 'As Editor.');
check($login->access($message(['person' => $dora, 'role' => 'admin']))['result'] === 'updated', 'Changing the role updates it.');
check($accounts->userByEmail('dora@example.org')->getType() === 'Admin', 'Now Admin.');
check($login->access($message(['person' => ['sub' => 'usr_bert', 'email' => 'bert@example.org', 'email_verified' => true, 'name' => 'Bert'], 'role' => 'editor']))['result'] === 'linked', 'An existing account with the email is linked.');
$accounts->addUser('visitor@example.org', 'User');
fails(fn () => $login->access($message(['person' => ['sub' => 'usr_vis', 'email' => 'visitor@example.org', 'email_verified' => true, 'name' => 'V'], 'role' => 'editor'])), 'visitor', 'Accounts of visitors are never taken.');
fails(fn () => $login->access(['connection' => CONNECTION, 'actor' => ['sub' => 'usr_nobody', 'role' => 'admin'], 'person' => $dora, 'role' => 'editor']), 'unknown-actor', 'An actor the website does not know fails.');
fails(fn () => $login->access(['connection' => CONNECTION, 'actor' => ['sub' => 'usr_owner', 'role' => 'editor'], 'person' => $dora, 'role' => 'editor']), 'ranks-higher', 'An actor whose account ranks above its role in the hub fails.');
fails(fn () => $login->access(['connection' => CONNECTION, 'actor' => ['sub' => 'usr_bert', 'role' => 'admin'], 'person' => $dora, 'role' => 'editor']), 'forbidden', 'An Editor manages no accounts.');
fails(fn () => $login->access(['connection' => CONNECTION, 'actor' => ['sub' => 'usr_anna', 'role' => 'admin'], 'person' => ['sub' => 'usr_owner', 'email' => 'owner@example.org', 'email_verified' => true, 'name' => 'O'], 'role' => 'admin']), 'forbidden', 'An Admin does not touch a SuperAdmin.');
fails(fn () => $login->access($message(['person' => ['email_verified' => false] + $dora, 'role' => 'editor'])), 'input', 'An unconfirmed email fails.');

// Taking access: a managed account is blocked, loses its password and its sessions
$annaId = (int) $anna->getId();
$accounts->passwords[$annaId] = 'hash';
check($login->access($message(['person' => ['sub' => 'usr_anna'], 'role' => null]))['result'] === 'blocked', 'Taking access blocks.');
check(!empty($accounts->findBySubject(ISSUER, 'usr_anna')['blocked']) && $accounts->passwords[$annaId] === null, 'Blocked and without password.');
check(!is_file($sessions . '/sess_' . $annaSession), 'Her session through the hub ended.');
signIn($login, $client, browser(), $person);
check(empty($accounts->findBySubject(ISSUER, 'usr_anna')['blocked']), 'Access from the hub at sign-in lifts the block.');
session_write_close();
check($login->access($message(['person' => ['sub' => 'usr_owner'], 'role' => null]))['result'] === 'unlinked', 'An own link only ends.');
check($accounts->user((int) $admin->getId()) !== null && $accounts->findForUser((int) $admin->getId()) === null, 'The own account stays.');
check(!is_file($sessions . '/sess_' . $ownerSessionId), 'Its sessions through the hub end.');
check($login->access($message(['person' => ['sub' => 'usr_never'], 'role' => null]))['result'] === 'none', 'Taking from nobody is nothing.');

// Back-channel logout: sid ends one sign-in, sub all of the person, each token once
$accounts->link(ISSUER, 'usr_owner', (int) $admin->getId(), managed: false);
$first = browser();
signIn($login, $client, $first, ['sub' => 'usr_owner', 'email' => 'owner@example.org', 'sid' => 'ses_a', 'hub_access' => ['role' => 'superuser']] + $person);
$a = session_id();
signIn($login, $client, browser(), ['sub' => 'usr_owner', 'email' => 'owner@example.org', 'sid' => 'ses_b', 'hub_access' => ['role' => 'superuser']] + $person);
$b = session_id();
session_write_close();
$logout = static fn (array $claims, ?string $secret = null): string => token($claims + ['iss' => ISSUER, 'aud' => CONNECTION, 'iat' => time(), 'jti' => bin2hex(random_bytes(8)), 'events' => [HubLogin::LOGOUT_EVENT => new stdClass()]], $secret ?? $GLOBALS['hubKey']['secret']);
check($login->logout($logout(['sid' => 'ses_a'])) === 1 && !is_file($sessions . '/sess_' . $a) && is_file($sessions . '/sess_' . $b), 'sid ends that sign-in only.');
$token = $logout(['sub' => 'usr_owner']);
check($login->logout($token) === 1 && !is_file($sessions . '/sess_' . $b), 'sub ends the rest.');
fails(fn () => $login->logout($token), 'invalid_request', 'A logout token counts once.');
fails(fn () => $login->logout($logout(['sid' => 'ses_a'], $otherKey['secret'])), 'invalid_request', 'A token not signed by the hub fails.');
fails(fn () => $login->logout($logout(['sid' => 'ses_a', 'nonce' => 'x'])), 'invalid_request', 'A logout token has no nonce.');
fails(fn () => $login->logout(token(['iss' => ISSUER, 'aud' => CONNECTION, 'iat' => time(), 'jti' => 'j', 'sid' => 'ses_a'], $hubKey['secret'])), 'invalid_request', 'Without the event it is no logout token.');

// Start from the hub only with its issuer
check(str_starts_with($login->initiate(ISSUER), ISSUER . '/oidc/authorize?'), 'The hub of the connection may start.');
fails(fn () => $login->initiate('https://evil.example'), 'issuer', 'Another issuer may not.');

// Switching: status keeps the sign-in, off ends all sessions through the hub
$client->sent = [];
$hub->switchStatus(false);
check($client->sent[0][2]['switches'] === ['status' => false, 'packages' => false, 'login' => true], 'Turning the status off keeps the sign-in at the hub.');
$hub->switchLogin(true, 'editor');
check($client->sent[1][2]['login'] === HubLogin::addresses(SITE) + ['maxRole' => 'editor'] && $client->sent[1][2]['switches']['login'] === true, 'On sends the addresses and the highest role.');
signIn($login, $client, browser(), ['hub_access' => ['role' => 'editor']] + $person);
$c = session_id();
session_write_close();
$hub->switchLogin(false);
check(!is_file($sessions . '/sess_' . $c) && $state->read()['hubSessions'] === [], 'Off ends every session through the hub.');
check($login->provider() === null, 'Off means no provider.');
fails(fn () => $login->start(null), 'login-off', 'And no sign-in.');

// The sign-in page: a button while it is on, the last error once
$_SESSION = [];
check(LoginPage::button('/cms/admin/Page', $state) === null, 'No button while off.');
$state->update(static fn (array $data): array => ['login' => true] + $data);
$button = LoginPage::button('/cms/admin/Page', $state);
check($button['url'] === '/.well-known/frootbox/login?next=%2Fcms%2Fadmin%2FPage' && $button['error'] === null, 'A button with the way back.');
session_id('testerror'); session_start();
LoginPage::fail('Kaputt');
check(LoginPage::button(null, $state)['error'] === 'Kaputt' && LoginPage::button(null, $state)['error'] === null, 'An error shows once.');
session_destroy();

// Twelve hours: the core ends a session at expiresAt
$_SESSION = ['user' => ['id' => 5, 'type' => 'Admin', 'expiresAt' => time() - 1]];
$source = (string) file_get_contents(CORE_DIR . 'cms/classes/Session.php');
check(str_contains($source, "\$_SESSION['user']['expiresAt']") && str_contains($source, 'unset($_SESSION[\'user\']);'), 'Frootbox\\Session ends a sign-in at expiresAt.');

@unlink($file);
array_map('unlink', glob($sessions . '/*') ?: []);
@rmdir($sessions);

echo "Core/FrootboxDe sign-in: OK\n";
