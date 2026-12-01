<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Apps\Connection;

use Frootbox\Admin\Controller\Response;
use Frootbox\Ext\Core\FrootboxDe\Hub\AccessException;
use Frootbox\Ext\Core\FrootboxDe\Hub\Accounts;
use Frootbox\Ext\Core\FrootboxDe\Hub\Hub;
use Frootbox\Ext\Core\FrootboxDe\Hub\HubLogin;
use Frootbox\Ext\Core\FrootboxDe\Hub\HubException;
use Frootbox\Ext\Core\FrootboxDe\Hub\StatusDocument;

/**
 * Backend screen "frootbox.de": connect, turn the status and signing in
 * through frootbox.de on or off, link the own account, disconnect, and
 * show exactly what frootbox.de reads. Only for
 * SuperAdmins. Plain forms with POST and a token in the session; each
 * action goes back to the screen with a message.
 */
class App extends \Frootbox\Admin\Persistence\AbstractApp
{
    public function getPath(): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR;
    }

    public function indexAction(
        \Frootbox\Http\Get $get,
        \Frootbox\Session $session,
        Hub $hub,
        StatusDocument $document,
        Accounts $accounts,
    ): Response {
        $allowed = $this->allowed($session);
        $details = $allowed ? $hub->details() : null;
        $linked = [];
        $own = null;

        if ($allowed) {
            try {
                $linked = $accounts->list();
                $own = $accounts->findForUser((int) $session->getUserId());
            }
            catch (\Throwable) {
                // Before the migration to 0.2.0 there is no table yet.
                $linked = null;
            }
        }

        return self::getResponse('html', 200, [
            'allowed' => $allowed,
            'details' => $details,
            'linked' => $linked,
            'own' => $own,
            'roles' => ['editor' => 'Redakteur', 'admin' => 'Admin', 'superuser' => 'SuperAdmin'],
            'document' => $allowed ? json_encode($document->build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'token' => $this->token(),
            'returned' => [
                'request' => is_string($get->get('request')) ? $get->get('request') : null,
                'code' => is_string($get->get('code')) ? $get->get('code') : null,
            ],
            'message' => is_string($get->get('message')) ? $get->get('message') : null,
            'error' => is_string($get->get('error')) ? $get->get('error') : null,
        ]);
    }

    public function connectAction(\Frootbox\Http\Post $post, \Frootbox\Session $session, Hub $hub): never
    {
        $this->guard($post, $session);

        try {
            $target = $hub->connect(!empty($post->get('status')), $this->absolute($this->getUri('index')));
        }
        catch (HubException $exception) {
            $this->back(['error' => $exception->getMessage()]);
        }

        header('Location: ' . $target, true, 303);
        exit;
    }

    public function completeAction(\Frootbox\Http\Post $post, \Frootbox\Session $session, Hub $hub): never
    {
        $this->guard($post, $session);
        $request = trim((string) $post->get('request'));

        try {
            $hub->complete(trim((string) $post->get('code')), $request === '' ? null : $request, !empty($post->get('status')));
        }
        catch (HubException $exception) {
            $this->back(['error' => $exception->getMessage()]);
        }

        $this->back(['message' => 'Die Website ist mit frootbox.de verbunden.']);
    }

    public function switchAction(\Frootbox\Http\Post $post, \Frootbox\Session $session, Hub $hub): never
    {
        $this->guard($post, $session);
        $status = !empty($post->get('status'));

        try {
            $warning = $hub->switchStatus($status);
        }
        catch (HubException $exception) {
            $this->back(['error' => $exception->getMessage()]);
        }

        $this->back($warning !== null ? ['error' => $warning] : ['message' => $status ? 'frootbox.de darf den Status lesen.' : 'frootbox.de liest den Status nicht mehr.']);
    }

    /**
     * Turns signing in through frootbox.de on or off. On goes once through
     * the sign-in at frootbox.de and links the own account, unless it is
     * linked already.
     */
    public function loginAction(\Frootbox\Http\Post $post, \Frootbox\Session $session, Hub $hub, HubLogin $login, Accounts $accounts): never
    {
        $this->guard($post, $session);
        $on = !empty($post->get('login'));
        $maxRole = (string) ($post->get('maxRole') ?: HubLogin::DEFAULT_MAX_ROLE);

        try {
            $warning = $hub->switchLogin($on, $maxRole);

            if ($on && $accounts->findForUser((int) $session->getUserId()) === null) {
                $this->away($login->start($this->here(), (int) $session->getUserId()));
            }
        }
        catch (HubException | AccessException $exception) {
            $this->back(['error' => $exception->getMessage()]);
        }
        catch (\PDOException) {
            $this->back(['error' => 'Bitte zuerst die Extension Core/FrootboxDe unter „Erweiterungen“ aktualisieren (Migration auf 0.2.0).']);
        }

        $this->back($warning !== null ? ['error' => $warning] : ['message' => $on ? 'Die Anmeldung über frootbox.de ist an.' : 'Die Anmeldung über frootbox.de ist aus, alle Sitzungen darüber sind beendet.']);
    }

    /**
     * Links the own account with the person on frootbox.de.
     */
    public function linkAction(\Frootbox\Http\Post $post, \Frootbox\Session $session, HubLogin $login): never
    {
        $this->guard($post, $session);

        try {
            $target = $login->start($this->here(), (int) $session->getUserId());
        }
        catch (HubException | AccessException $exception) {
            $this->back(['error' => $exception->getMessage()]);
        }

        $this->away($target);
    }

    /**
     * Ends the link of the own account; its sessions through frootbox.de
     * end with it.
     */
    public function unlinkAction(\Frootbox\Http\Post $post, \Frootbox\Session $session, Accounts $accounts, \Frootbox\Ext\Core\FrootboxDe\Hub\Sessions $sessions): never
    {
        $this->guard($post, $session);
        $own = $accounts->findForUser((int) $session->getUserId());

        if ($own !== null) {
            $accounts->forget((int) $own['id']);
            $sessions->endBySubject((string) $own['subject']);
        }

        $this->back(['message' => 'Die Verknüpfung mit frootbox.de ist gelöst.']);
    }

    public function disconnectAction(\Frootbox\Http\Post $post, \Frootbox\Session $session, Hub $hub): never
    {
        $this->guard($post, $session);

        try {
            $warning = $hub->disconnect(true, !empty($post->get('forgetKey')));
        }
        catch (HubException $exception) {
            $this->back(['error' => $exception->getMessage()]);
        }

        $this->back($warning !== null ? ['error' => $warning] : ['message' => 'Die Verbindung zu frootbox.de ist getrennt.']);
    }

    private function allowed(\Frootbox\Session $session): bool
    {
        $user = $session->getUser();

        return $user !== null && $user->getType() === 'SuperAdmin';
    }

    private function token(): string
    {
        if (empty($_SESSION['frootboxDe']['token']) || !is_string($_SESSION['frootboxDe']['token'])) {
            $_SESSION['frootboxDe']['token'] = bin2hex(random_bytes(16));
        }

        return $_SESSION['frootboxDe']['token'];
    }

    private function guard(\Frootbox\Http\Post $post, \Frootbox\Session $session): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !hash_equals($this->token(), (string) $post->get('token'))) {
            $this->back(['error' => 'Die Anfrage ist abgelaufen. Bitte noch einmal versuchen.']);
        }

        if (!$this->allowed($session)) {
            $this->back(['error' => 'Die Verbindung zu frootbox.de verwalten nur SuperAdmins.']);
        }
    }

    private function away(string $target): never
    {
        header('Location: ' . $target, true, 303);
        exit;
    }

    /**
     * @param array<string, string> $query
     */
    private function back(array $query): never
    {
        header('Location: ' . $this->getUri('index', $query), true, 303);
        exit;
    }

    /**
     * This screen as a path, the way back after linking.
     */
    private function here(): string
    {
        $uri = $this->absolute($this->getUri('index'));

        return str_starts_with($uri, SERVER_PATH_PROTOCOL) ? SERVER_PATH . substr($uri, strlen(SERVER_PATH_PROTOCOL)) : $uri;
    }

    private function absolute(string $uri): string
    {
        // The hub appends ?request=…&code=…; the session id has no place in it.
        $uri = preg_replace('~([?&])' . preg_quote(session_name(), '~') . '=[^&]*&?~', '$1', $uri) ?? $uri;

        return rtrim($uri, '?&');
    }
}
