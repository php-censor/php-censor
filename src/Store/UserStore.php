<?php

declare(strict_types=1);

namespace PHPCensor\Store;

use PDO;
use PHPCensor\Exception\HttpException;
use PHPCensor\Model\User;
use PHPCensor\Store;
use UnexpectedValueException;

use function array_map;
use function count;
use function mb_strtolower;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class UserStore extends Store
{
    protected string $tableName = 'users';

    protected string $modelName = User::class;

    /**
     * Get a single User by Email.
     *
     * @throws HttpException
     */
    public function getByEmail(string $email): ?User
    {
        if (null === $email) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{email}} = :email LIMIT 1';
        $stmt = $this->databaseManager->getConnection()->prepare($query);

        $stmt->bindValue(':email', $email);

        if ($stmt->execute()) {
            if ($data = $stmt->fetch(PDO::FETCH_ASSOC)) {
                return new User($this->storeRegistry, $data);
            }
        }

        return null;
    }

    /**
     * Get a single User by Email, ignoring case.
     *
     * @throws UnexpectedValueException When several users match the email ignoring case (fail closed)
     */
    public function getByEmailCaseInsensitive(string $email): ?User
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE LOWER({{email}}) = LOWER(:email) ORDER BY {{id}} LIMIT 2';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        $stmt->bindValue(':email', $email);

        $matches = [];
        if ($stmt->execute()) {
            while ($data = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $user = new User($this->storeRegistry, $data);

                // Strict re-check in PHP, in case the database lower-casing differs.
                if (mb_strtolower((string) $user->getEmail()) === mb_strtolower($email)) {
                    $matches[] = $user;
                }
            }
        }

        if (count($matches) > 1) {
            throw new UnexpectedValueException('Several users match this email ignoring case.');
        }

        return $matches[0] ?? null;
    }

    /**
     * Get a single User by Email or Name.
     *
     * @throws HttpException
     */
    public function getByEmailOrName(string $emailOrName): ?User
    {
        if (null === $emailOrName) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{email}} = :value OR {{name}} = :value LIMIT 1';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);
        $stmt->bindValue(':value', $emailOrName);

        if ($stmt->execute()) {
            if ($data = $stmt->fetch(PDO::FETCH_ASSOC)) {
                return new User($this->storeRegistry, $data);
            }
        }

        return null;
    }

    /**
     * Get a single User by RememberKey.
     *
     * @throws HttpException
     */
    public function getByRememberKey(string $rememberKey): ?User
    {
        if (null === $rememberKey) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{remember_key}} = :remember_key LIMIT 1';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);
        $stmt->bindValue(':remember_key', $rememberKey);

        if ($stmt->execute()) {
            if ($data = $stmt->fetch(PDO::FETCH_ASSOC)) {
                return new User($this->storeRegistry, $data);
            }
        }

        return null;
    }

    /**
     * Get multiple User by Name.
     *
     * @throws HttpException
     */
    public function getByName(string $name, int $limit = 1000, string $useConnection = 'read'): array
    {
        if (null === $name) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{name}} = :name LIMIT :limit';
        $stmt = $this->databaseManager->getConnection($useConnection)->prepare($query);
        $stmt->bindValue(':name', $name);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $map = fn ($item) => new User($this->storeRegistry, $item);
            $rtn = array_map($map, $res);

            $count = count($rtn);

            return ['items' => $rtn, 'count' => $count];
        }

        return ['items' => [], 'count' => 0];
    }
}
