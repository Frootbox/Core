<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

use Frootbox\Persistence\User;

/**
 * Accounts linked with a person in the hub (frootbox.de 0040), in the
 * table frootboxde_identities. "Managed" accounts take their role and
 * their block from the hub; an account its owner linked keeps its type.
 * Accounts of visitors (type "User") are never linked.
 *
 * The roles of the hub become types of Frootbox 1: editor is Editor,
 * admin is Admin, superuser is SuperAdmin.
 */
class Accounts
{
    public const TABLE = 'frootboxde_identities';

    public const ROLES = [
        'editor' => 'Editor',
        'admin' => 'Admin',
        'superuser' => 'SuperAdmin',
    ];

    public function __construct(
        private readonly \Frootbox\Db\Db $db,
        private readonly \Frootbox\Persistence\Repositories\Users $users,
    ) {}

    /**
     * How high a type of Frootbox 1 ranks; visitors and unknown types 0.
     */
    public static function level(?string $type): int
    {
        return match ($type) {
            'SuperAdmin' => User::ROLE_SUPERADMIN,
            'Admin' => User::ROLE_ADMIN,
            'Editor' => User::ROLE_EDITOR,
            default => 0,
        };
    }

    public static function roleLevel(?string $role): int
    {
        return self::level(self::ROLES[$role] ?? null);
    }

    /**
     * The role from the hub, never above the highest the website allows.
     */
    public static function cap(?string $role, ?string $max): ?string
    {
        if (!is_string($role) || !isset(self::ROLES[$role])) {
            return null;
        }

        if (!is_string($max) || !isset(self::ROLES[$max])) {
            return $role;
        }

        return self::roleLevel($role) <= self::roleLevel($max) ? $role : $max;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySubject(string $issuer, string $subject): ?array
    {
        return $this->one('SELECT * FROM `' . self::TABLE . '` WHERE `issuer` = ? AND `subject` = ? LIMIT 1', [$issuer, $subject]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findForUser(int $userId): ?array
    {
        return $this->one('SELECT * FROM `' . self::TABLE . '` WHERE `userId` = ? LIMIT 1', [$userId]);
    }

    /**
     * Every linked account with email and type, for the screen.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $statement = $this->db->prepare('SELECT i.*, u.email, u.type, u.firstName, u.lastName FROM `' . self::TABLE . '` i LEFT JOIN `users` u ON u.id = i.userId ORDER BY u.email');
        $statement->execute();

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function user(int $id): ?User
    {
        try {
            return $this->users->fetchById($id);
        }
        catch (\Frootbox\Exceptions\NotFound) {
            return null;
        }
    }

    public function userByEmail(string $email): ?User
    {
        $user = $this->users->fetchOne(['where' => ['email' => $email]]);

        return $user instanceof User ? $user : null;
    }

    public function link(string $issuer, string $subject, int $userId, bool $managed): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->prepare('INSERT INTO `' . self::TABLE . '` (`date`, `updated`, `userId`, `issuer`, `subject`, `managed`, `blocked`, `lastUsed`) VALUES (?, ?, ?, ?, ?, ?, 0, ?)')
            ->execute([$now, $now, $userId, $issuer, $subject, $managed ? 1 : 0, $managed ? null : $now]);
    }

    public function touch(int $id): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->prepare('UPDATE `' . self::TABLE . '` SET `lastUsed` = ?, `updated` = ? WHERE `id` = ?')->execute([$now, $now, $id]);
    }

    public function forget(int $id): void
    {
        $this->db->prepare('DELETE FROM `' . self::TABLE . '` WHERE `id` = ?')->execute([$id]);
    }

    /**
     * Creates the account, links one with the same email, or updates the
     * one already linked. Who may do that, the caller checks.
     *
     * @return array{result: 'created'|'linked'|'updated', user: User}
     */
    public function grant(string $issuer, string $subject, string $email, string $name, string $role): array
    {
        $identity = $this->findBySubject($issuer, $subject);

        if ($identity !== null) {
            $user = $this->user((int) $identity['userId']);

            if ($user === null) {
                // The account was deleted in Frootbox 1: start again.
                $this->forget((int) $identity['id']);

                return $this->grant($issuer, $subject, $email, $name, $role);
            }

            // An account its owner linked keeps its type.
            if (!empty($identity['managed'])) {
                $this->apply($user, $role, $identity);
            }

            return ['result' => 'updated', 'user' => $user];
        }

        $user = $this->userByEmail($email);

        if ($user === null) {
            [$first, $last] = self::split($name, $email);
            $user = $this->insertUser([
                'email' => $email,
                'type' => self::ROLES[$role],
                'firstName' => $first,
                'lastName' => $last,
            ]);
            $this->link($issuer, $subject, (int) $user->getId(), managed: true);

            return ['result' => 'created', 'user' => $user];
        }

        if (self::level($user->getType()) === 0) {
            throw new AccessException(409, 'visitor', 'Die E-Mail gehört einem Konto für Besucher der Website, das frootbox.de nicht übernimmt.');
        }

        if ($this->findForUser((int) $user->getId()) !== null) {
            throw new AccessException(409, 'linked-to-other', 'Das Konto mit dieser E-Mail ist schon mit einer anderen Person auf frootbox.de verknüpft.');
        }

        $this->link($issuer, $subject, (int) $user->getId(), managed: true);
        $this->apply($user, $role, $this->findBySubject($issuer, $subject));

        return ['result' => 'linked', 'user' => $user];
    }

    /**
     * The role of a managed account, and no block.
     *
     * @param array<string, mixed>|null $identity
     */
    public function apply(User $user, string $role, ?array $identity): void
    {
        if ($user->getType() !== self::ROLES[$role]) {
            $user->setType(self::ROLES[$role]);
            $this->saveUser($user);
        }

        if ($identity !== null && !empty($identity['blocked'])) {
            $this->setBlocked((int) $identity['id'], false);
        }
    }

    /**
     * Takes the access: a managed account is blocked and loses its
     * password (which also ends "stay signed in"), an account its owner
     * linked only loses the link. Sessions end through the caller.
     *
     * @return 'blocked'|'unlinked'|'none'
     */
    public function revoke(string $issuer, string $subject): string
    {
        $identity = $this->findBySubject($issuer, $subject);

        if ($identity === null) {
            return 'none';
        }

        if (empty($identity['managed'])) {
            $this->forget((int) $identity['id']);

            return 'unlinked';
        }

        $this->setBlocked((int) $identity['id'], true);
        $this->clearPassword((int) $identity['userId']);

        return 'blocked';
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function insertUser(array $data): User
    {
        return $this->users->insert(new User($data));
    }

    protected function saveUser(User $user): void
    {
        $user->save();
    }

    protected function setBlocked(int $id, bool $blocked): void
    {
        $this->db->prepare('UPDATE `' . self::TABLE . '` SET `blocked` = ?, `updated` = ? WHERE `id` = ?')->execute([$blocked ? 1 : 0, date('Y-m-d H:i:s'), $id]);
    }

    protected function clearPassword(int $userId): void
    {
        $this->db->prepare('UPDATE `users` SET `password` = NULL, `updated` = ? WHERE `id` = ?')->execute([date('Y-m-d H:i:s'), $userId]);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private static function split(string $name, string $email): array
    {
        $name = trim($name);

        if ($name === '' || $name === $email) {
            return [null, null];
        }

        $position = mb_strrpos($name, ' ');

        if ($position === false) {
            return [mb_substr($name, 0, 255), null];
        }

        return [mb_substr(trim(mb_substr($name, 0, $position)), 0, 255), mb_substr(trim(mb_substr($name, $position + 1)), 0, 255)];
    }

    /**
     * @param list<mixed> $parameters
     *
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $parameters): ?array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}
