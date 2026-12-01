<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Routing;

use Frootbox\Ext\Core\FrootboxDe\Hub\AccessException;
use Frootbox\Ext\Core\FrootboxDe\Hub\BearerToken;
use Frootbox\Ext\Core\FrootboxDe\Hub\Hub;
use Frootbox\Ext\Core\FrootboxDe\Hub\HubException;
use Frootbox\Ext\Core\FrootboxDe\Hub\HubLogin;
use Frootbox\Ext\Core\FrootboxDe\Hub\LoginPage;
use Frootbox\Ext\Core\FrootboxDe\Hub\StandardWebhooks;
use Frootbox\Ext\Core\FrootboxDe\Hub\StatusDocument;

/**
 * The addresses frootbox.de calls under /.well-known/frootbox/: verify,
 * disconnect, keys and access, each signed with a key of the hub, the
 * status with the bearer token of the connection, and for signing in
 * through the hub (frootbox.de 0040) login (start, also from the hub),
 * login/callback and logout (back-channel). They run past the site
 * password (GlobalPasswordRoute lets them through).
 */
class CallbackRoute extends \Frootbox\Routing\AbstractRoute
{
    public const VERIFY_LABEL = 'frootbox-connect-verify-v1';
    private const SIZE = 10000;

    protected function getMatchingRegex(): string
    {
        return '#^\.well-known/frootbox/(verify|disconnect|keys|status|access|logout|login(?:/callback)?)/?(?:\?.*)?$#D';
    }

    public function performRouting(\DI\Container $container): void
    {
        preg_match($this->getMatchingRegex(), $this->getRequest()->getRequestTarget(), $match);

        $hub = $container->get(Hub::class);
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($match[1] === 'login' || $match[1] === 'login/callback') {
            $this->login($container, $match[1] === 'login/callback');
        }

        try {
            if ($match[1] === 'status') {
                if ($method !== 'GET' && $method !== 'HEAD') {
                    $this->problem(405, 'method', 'Only GET.');
                }

                $this->status($hub, $container->get(StatusDocument::class));
            }

            if ($method !== 'POST') {
                $this->problem(405, 'method', 'Only POST.');
            }

            if ($match[1] === 'logout') {
                $this->logout($container->get(HubLogin::class));
            }

            $this->callback($hub, $match[1], $container);
        }
        catch (HubException $exception) {
            $this->problem(503, 'unavailable', $exception->getMessage());
        }
    }

    private function status(Hub $hub, StatusDocument $document): never
    {
        $header = BearerToken::header($_SERVER);

        if ($header === null) {
            // Tells a missing header apart from a wrong token: the web server
            // dropped it on the way to PHP and needs the rule from the README.
            header('WWW-Authenticate: Bearer');
            $this->problem(401, 'no-authorization-header', 'No Authorization header reached PHP. Pass it on in .htaccess (see README of Core/FrootboxDe).');
        }

        $token = BearerToken::token($header);

        if ($token === '' || !$hub->allowsStatus($token)) {
            header('WWW-Authenticate: Bearer');
            $this->problem(401, 'unauthorized', 'A valid bearer token is required.');
        }

        // Wrapped like an answer of the REST API of Frootbox 2.
        $this->json(200, ['data' => $document->build()]);
    }

    /**
     * GET login (with next, or iss from the hub) and GET login/callback.
     * Errors go to the sign-in page of the backend, or for an account
     * signed in already (linking) back where it came from.
     */
    private function login(\DI\Container $container, bool $callback): never
    {
        $session = $container->get(\Frootbox\Session::class);
        $login = $container->get(HubLogin::class);
        $next = null;

        try {
            if (!$callback) {
                $target = isset($_GET['iss']) ? $login->initiate($_GET['iss']) : $login->start($_GET['next'] ?? null);
            }
            else {
                $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : null;
                $next = $state !== null ? ($_SESSION['frootboxDe']['signIn'][$state]['next'] ?? null) : null;

                if (isset($_GET['error'])) {
                    if ($state !== null) {
                        unset($_SESSION['frootboxDe']['signIn'][$state]);
                    }

                    throw new AccessException(400, 'denied', is_string($_GET['error_description'] ?? null) ? mb_substr($_GET['error_description'], 0, 300) : 'frootbox.de hat die Anmeldung abgebrochen.');
                }

                $result = $login->complete($_GET['code'] ?? null, $state, $session);
                $target = $result['linked'] ? self::withQuery($result['next'], ['message' => 'Dein Konto ist mit frootbox.de verknüpft.']) : $result['next'];
            }
        }
        catch (AccessException | HubException $exception) {
            if ($session->isLoggedIn() && $next !== null) {
                $target = self::withQuery(HubLogin::next($next), ['error' => $exception->getMessage()]);
            }
            else {
                LoginPage::fail($exception->getMessage());
                $target = (defined('SERVER_PATH') ? SERVER_PATH : '/') . 'cms/admin/Session/login';
            }
        }

        $this->headers(303);
        header('Location: ' . $target);
        exit;
    }

    /**
     * POST logout with a logout token (Back-Channel Logout 1.0).
     */
    private function logout(HubLogin $login): never
    {
        try {
            $login->logout($_POST['logout_token'] ?? null);
        }
        catch (AccessException $exception) {
            $this->json(400, ['error' => 'invalid_request', 'error_description' => $exception->getMessage()]);
        }

        $this->json(200, []);
    }

    /**
     * @param array<string, string> $query
     */
    private static function withQuery(string $url, array $query): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    }

    private function callback(Hub $hub, string $name, \DI\Container $container): never
    {
        $body = (string) file_get_contents('php://input', false, null, 0, self::SIZE + 1);

        if (strlen($body) > self::SIZE) {
            $this->problem(413, 'too-large', 'The message is too large.');
        }

        $state = $hub->current();
        $keys = is_array($state['hubKeys'] ?? null) ? array_values(array_filter($state['hubKeys'], 'is_string')) : [];

        if ($keys === []) {
            $this->problem(404, 'not-connected', 'The website is not connected.');
        }

        $headers = [
            'webhook-id' => (string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? ''),
            'webhook-timestamp' => (string) ($_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? ''),
            'webhook-signature' => (string) ($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? ''),
        ];

        if (!StandardWebhooks::verify($keys, $headers, $body)) {
            $this->problem(401, 'signature', 'The signature does not belong to a key of the hub, or the message is too old.');
        }

        if (!$hub->firstSeen($headers['webhook-id'])) {
            $this->problem(409, 'replay', 'This message came already.');
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            $this->problem(400, 'json', 'The body is no JSON object.');
        }

        if ($name === 'verify') {
            $this->verify($hub, $state, $data);
        }

        if ($name === 'access') {
            $id = $data['connection'] ?? null;

            if (!Hub::connected($state) || !is_string($id) || !hash_equals((string) $state['connectionId'], $id)) {
                $this->problem(404, 'unknown', 'There is no connection with this id.');
            }

            try {
                $this->json(200, $container->get(HubLogin::class)->access($data));
            }
            catch (AccessException $exception) {
                $this->problem($exception->status, $exception->problem, $exception->getMessage());
            }
        }

        if ($name === 'disconnect') {
            $id = $data['connection'] ?? null;

            if (!Hub::connected($state) || !is_string($id) || !hash_equals((string) $state['connectionId'], $id)) {
                $this->problem(404, 'unknown', 'There is no connection with this id.');
            }

            $hub->disconnect(notify: false);
            $this->empty();
        }

        $keys = $data['keys'] ?? null;
        $keys = is_array($keys) ? array_map(static fn (mixed $entry): mixed => is_array($entry) ? ($entry['key'] ?? null) : $entry, array_values($keys)) : null;

        if ($keys === null || !Hub::connected($state)) {
            $this->problem(400, 'input', 'keys must be a list of public keys.');
        }

        try {
            $hub->updateKeys($keys);
        }
        catch (HubException $exception) {
            $this->problem(422, 'unprocessable', $exception->getMessage());
        }

        $this->empty();
    }

    /**
     * @param array<string, mixed> $state
     * @param array<mixed>         $data
     */
    private function verify(Hub $hub, array $state, array $data): never
    {
        $id = $data['id'] ?? null;
        $challenge = $data['challenge'] ?? null;

        if (!is_string($id) || !is_string($challenge) || preg_match('~^[A-Za-z0-9_-]{16,128}$~D', $challenge) !== 1) {
            $this->problem(400, 'input', 'id and challenge are required, the challenge 16 to 128 characters of base64url.');
        }

        $known = (Hub::pending($state) && hash_equals((string) $state['requestId'], $id))
            || (Hub::connected($state) && hash_equals((string) $state['connectionId'], $id));

        if (!$known || empty($state['secretKey'])) {
            $this->problem(404, 'unknown', 'There is no open request or connection with this id.');
        }

        $this->json(200, ['signature' => StandardWebhooks::signContent((string) $state['secretKey'], self::VERIFY_LABEL . ':' . $id . ':' . $challenge)]);
    }

    private function problem(int $status, string $code, string $detail): never
    {
        $this->json($status, [
            'type' => 'https://frootbox.de/problems/' . $code,
            'code' => $code,
            'title' => $detail,
            'status' => $status,
            'detail' => $detail,
        ], 'application/problem+json');
    }

    /**
     * @param array<mixed> $data
     */
    private function json(int $status, array $data, string $type = 'application/json'): never
    {
        $this->headers($status);
        header('Content-Type: ' . $type . '; charset=utf-8');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        exit;
    }

    private function empty(): never
    {
        $this->headers(204);
        exit;
    }

    private function headers(int $status): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code($status);
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
    }
}
