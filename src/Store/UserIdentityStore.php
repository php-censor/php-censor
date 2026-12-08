<?php

declare(strict_types=1);

namespace PHPCensor\Store;

use PHPCensor\Model\UserIdentity;
use PHPCensor\Store;

/**
 * @package    PHP Censor
 * @subpackage Application
 */
class UserIdentityStore extends Store
{
    protected string $tableName = 'user_identities';

    protected string $modelName = UserIdentity::class;

    /**
     * Build a new, unsaved identity bound to this store's registry.
     */
    public function newIdentity(): UserIdentity
    {
        return new UserIdentity($this->storeRegistry);
    }

    /**
     * Get a single identity by issuer and subject (both compared case-sensitively).
     */
    public function getByIssuerAndSubject(string $issuer, string $subject): ?UserIdentity
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{issuer}} = :issuer AND {{subject}} = :subject LIMIT 1';
        $stmt  = $this->databaseManager->getConnection('read')->prepare($query);

        $stmt->bindValue(':issuer', $issuer);
        $stmt->bindValue(':subject', $subject);

        if ($stmt->execute()) {
            if ($data = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $identity = new UserIdentity($this->storeRegistry, $data);

                // Strict re-check: the database collation may conflate distinct values.
                if ($identity->getIssuer() === $issuer && $identity->getSubject() === $subject) {
                    return $identity;
                }
            }
        }

        return null;
    }

    /**
     * True when at least one identity is bound to this user.
     */
    public function hasAnyForUser(int $userId): bool
    {
        $query = 'SELECT 1 FROM {{' . $this->tableName . '}} WHERE {{user_id}} = :user_id LIMIT 1';
        $stmt  = $this->databaseManager->getConnection('read')->prepare($query);

        $stmt->bindValue(':user_id', $userId, \PDO::PARAM_INT);

        if ($stmt->execute()) {
            return false !== $stmt->fetchColumn();
        }

        return false;
    }

    /**
     * Date of the most recent single sign-on of each user who has at least one identity, indexed by user id.
     *
     * @return array<int, \DateTime|null>
     */
    public function getLastLoginDatesByUser(): array
    {
        $query = 'SELECT {{user_id}}, MAX({{last_login_date}}) AS {{last_login_date}} FROM {{' . $this->tableName . '}}'
            . ' GROUP BY {{user_id}}';
        $stmt  = $this->databaseManager->getConnection('read')->prepare($query);

        $dates = [];
        if ($stmt->execute()) {
            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $date = null;
                if (!empty($row['last_login_date'])) {
                    try {
                        $date = new \DateTime((string)$row['last_login_date']);
                    } catch (\Exception) {
                        $date = null;
                    }
                }
                $dates[(int)$row['user_id']] = $date;
            }
        }

        return $dates;
    }
}
