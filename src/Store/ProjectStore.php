<?php

declare(strict_types=1);

namespace PHPCensor\Store;

use Exception;
use Override;
use PDO;
use PHPCensor\Exception\HttpException;
use PHPCensor\Model\Project;
use PHPCensor\Store;

use function array_map;
use function count;
use function implode;
use function intval;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class ProjectStore extends Store
{
    protected string $tableName = 'projects';

    protected string $modelName = Project::class;

    /**
     * Get a single Project by Ids.
     *
     * @param int[] $values
     *
     * @return Project[]
     *
     * @throws HttpException
     */
    public function getByIds(array $values, string $useConnection = 'read'): array
    {
        if (empty($values)) {
            throw new HttpException('Values passed to ' . __FUNCTION__ . ' cannot be empty.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{id}} IN (' . implode(', ', array_map(intval(...), $values)) . ')';
        $stmt = $this->databaseManager->getConnection($useConnection)->prepare($query);

        $rtn = [];
        if ($stmt->execute()) {
            while ($data = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $rtn[$data['id']] = new Project($this->storeRegistry, $data);
            }
        }

        return $rtn;
    }

    /**
     * Get multiple Project by Title.
     *
     * @throws HttpException
     */
    public function getByTitle(string $title, int $limit = 1000, string $useConnection = 'read'): array
    {
        if (null === $title) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{title}} = :title LIMIT :limit';
        $stmt = $this->databaseManager->getConnection($useConnection)->prepare($query);
        $stmt->bindValue(':title', $title);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $map = fn ($item) => new Project($this->storeRegistry, $item);
            $rtn = array_map($map, $res);

            $count = count($rtn);

            return ['items' => $rtn, 'count' => $count];
        }

        return ['items' => [], 'count' => 0];
    }

    /**
     * Returns a list of all branch names.
     */
    public function getKnownBranches(int $projectId): array
    {
        $query = 'SELECT {{branch}}, COUNT(1) AS {{count}} from {{builds}} WHERE {{project_id}} = :pid GROUP BY {{branch}} ORDER BY {{count}} DESC';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);
        $stmt->bindValue(':pid', $projectId);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $map = static fn ($item) => $item['branch'];

            return array_map($map, $res);
        }

        return [];
    }

    /**
     * Get a list of all projects, ordered by their title.
     */
    #[Override]
    public function getAll(string $useConnection = 'read', bool $archived = false): array
    {
        $archived = (int) $archived;

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{archived}} = :archived ORDER BY {{title}} ASC';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        $stmt->bindValue(':archived', $archived);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $map = fn ($item) => new Project($this->storeRegistry, $item);
            $rtn = array_map($map, $res);

            $count = count($rtn);

            return ['items' => $rtn, 'count' => $count];
        }

        return ['items' => [], 'count' => 0];
    }

    /**
     * Get multiple Project by GroupId.
     *
     * @throws Exception
     */
    public function getByGroupId(int $groupId, bool $archived = false, int $limit = 1000, string $useConnection = 'read'): array
    {
        if (null === $groupId) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }
        $archived = (int) $archived;

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{group_id}} = :group_id AND {{archived}} = :archived ORDER BY {{title}} LIMIT :limit';
        $stmt = $this->databaseManager->getConnection($useConnection)->prepare($query);

        $stmt->bindValue(':group_id', $groupId);
        $stmt->bindValue(':archived', $archived);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $map = fn ($item) => new Project($this->storeRegistry, $item);
            $rtn = array_map($map, $res);

            $count = count($rtn);

            return ['items' => $rtn, 'count' => $count];
        }

        return ['items' => [], 'count' => 0];
    }
}
