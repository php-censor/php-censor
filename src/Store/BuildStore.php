<?php

declare(strict_types=1);

namespace PHPCensor\Store;

use Exception;
use Override;
use PDO;
use PHPCensor\DatabaseManager;
use PHPCensor\Exception\HttpException;
use PHPCensor\Model\Build;
use PHPCensor\Model\BuildMeta;
use PHPCensor\Store;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_reverse;
use function count;
use function implode;
use function json_decode;
use function max;
use function sprintf;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BuildStore extends Store
{
    protected string $tableName = 'builds';

    protected string $modelName = Build::class;

    /**
     * Get multiple Build by ProjectId.
     *
     * @throws HttpException
     */
    public function getByProjectId(int $projectId, int $limit = 1000, string $useConnection = 'read'): array
    {
        if (null === $projectId) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :project_id AND {{deleted_at}} IS NULL LIMIT :limit';
        $stmt = $this->databaseManager->getConnection($useConnection)->prepare($query);
        $stmt->bindValue(':project_id', $projectId);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $map = fn ($item) => new Build($this->storeRegistry, $item);
            $rtn = array_map($map, $res);

            $count = count($rtn);

            return ['items' => $rtn, 'count' => $count];
        }

        return ['items' => [], 'count' => 0];
    }

    /**
     * Get multiple Build by Status.
     *
     * @throws HttpException
     */
    public function getByStatus(int $status, int $limit = 1000, string $useConnection = 'read'): array
    {
        if (null === $status) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{status}} = :status AND {{deleted_at}} IS NULL ORDER BY {{create_date}} ASC LIMIT :limit';
        $stmt = $this->databaseManager->getConnection($useConnection)->prepare($query);
        $stmt->bindValue(':status', $status);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $map = fn ($item) => new Build($this->storeRegistry, $item);
            $rtn = array_map($map, $res);

            $count = count($rtn);

            return ['items' => $rtn, 'count' => $count];
        }

        return ['items' => [], 'count' => 0];
    }

    public function getBuilds(int $limit = 5, int $offset = 0): array
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{deleted_at}} IS NULL ORDER BY {{id}} DESC LIMIT :limit OFFSET :offset';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = fn ($item) => new Build($this->storeRegistry, $item);

            return array_map($map, $res);
        }

        return [];
    }

    /**
     * @throws Exception
     */
    public function getLatestBuildByProjectAndBranch(int $projectId, string $branch): ?Build
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :project_id AND {{branch}} = :branch AND {{deleted_at}} IS NULL ORDER BY {{id}} DESC';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        $stmt->bindValue(':project_id', $projectId);
        $stmt->bindValue(':branch', $branch);

        if ($stmt->execute() && $data = $stmt->fetch(PDO::FETCH_ASSOC)) {
            return new Build($this->storeRegistry, $data);
        }

        return null;
    }

    /**
     * Returns the ID of the oldest pending build of the project created before the given build.
     *
     * Reads the "write" connection: the workers rely on it to order the builds, so a replica lag is not acceptable.
     *
     * @throws Exception
     */
    public function getPreviousPendingBuildId(int $projectId, int $buildId): ?int
    {
        $query = 'SELECT MIN({{id}}) FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :project_id AND {{status}} = :status AND {{id}} < :build_id';
        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':project_id', $projectId, PDO::PARAM_INT);
        $stmt->bindValue(':status', Build::STATUS_PENDING, PDO::PARAM_INT);
        $stmt->bindValue(':build_id', $buildId, PDO::PARAM_INT);
        $stmt->execute();

        $id = $stmt->fetchColumn();

        return $id ? (int) $id : null;
    }

    /**
     * Return an array of the latest builds for a given project.
     *
     * @throws Exception
     */
    public function getLatestBuilds(?int $projectId = null, int $limit = 5): array
    {
        if (null !== $projectId) {
            $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :pid AND {{deleted_at}} IS NULL ORDER BY {{id}} DESC LIMIT :limit';
        } else {
            $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{deleted_at}} IS NULL ORDER BY {{id}} DESC LIMIT :limit';
        }

        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        if (null !== $projectId) {
            $stmt->bindValue(':pid', $projectId);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = fn ($item) => new Build($this->storeRegistry, $item);

            return array_map($map, $res);
        }

        return [];
    }

    /**
     * Return the latest build for a specific project, of a specific build status.
     */
    public function getLastBuildByStatus(?int $projectId = null, int $status = Build::STATUS_SUCCESS): ?Build
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :pid AND {{status}} = :status AND {{deleted_at}} IS NULL ORDER BY {{id}} DESC LIMIT 1';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);
        $stmt->bindValue(':pid', $projectId);
        $stmt->bindValue(':status', $status);

        if ($stmt->execute()) {
            if ($data = $stmt->fetch(PDO::FETCH_ASSOC)) {
                return new Build($this->storeRegistry, $data);
            }
        }

        return null;
    }

    /**
     * Return an array of the latest builds for all projects.
     */
    public function getAllProjectsLatestBuilds(int $limitByProject = 5, int $limitAll = 10): array
    {
        // don't fetch log field - contain many data
        $query = '
            SELECT
                {{id}},
                {{project_id}},
                {{commit_id}},
                {{status}},
                {{branch}},
                {{create_date}},
                {{start_date}},
                {{finish_date}},
                {{committer_email}},
                {{commit_message}},
                {{extra}},
                {{environment_id}},
                {{tag}}
            FROM {{' . $this->tableName . '}}
            WHERE {{deleted_at}} IS NULL
            ORDER BY {{id}} DESC
            LIMIT 10000
        ';

        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $projects = [];
            $latest = [];
            foreach ($res as $item) {
                $projectId = $item['project_id'];
                $environment = $item['environment_id'];
                if (empty($projects[$projectId])) {
                    $projects[$projectId] = [];
                }
                if (empty($projects[$projectId][$environment])) {
                    $projects[$projectId][$environment] = [
                        'latest' => [],
                        'success' => null,
                        'failed' => null,
                    ];
                }
                $build = null;
                if (count($projects[$projectId][$environment]['latest']) < $limitByProject) {
                    $build = new Build($this->storeRegistry, $item);
                    $projects[$projectId][$environment]['latest'][] = $build;
                }
                if (count($latest) < $limitAll) {
                    $build ??= new Build($this->storeRegistry, $item);
                    $latest[] = $build;
                }
                if (empty($projects[$projectId][$environment]['success']) && Build::STATUS_SUCCESS === $item['status']) {
                    $build ??= new Build($this->storeRegistry, $item);
                    $projects[$projectId][$environment]['success'] = $build;
                }
                if (empty($projects[$projectId][$environment]['failed']) && Build::STATUS_FAILED === $item['status']) {
                    $build ??= new Build($this->storeRegistry, $item);
                    $projects[$projectId][$environment]['failed'] = $build;
                }
            }

            foreach ($projects as $idx => $project) {
                $projects[$idx] = array_filter($project, static fn ($val) => Build::STATUS_SUCCESS !== $val['latest'][0]->getStatus());
            }

            $projects = array_filter($projects);

            return ['projects' => $projects, 'latest' => $latest];
        }

        return [];
    }

    /**
     * Return an array of builds for a given project and commit ID.
     */
    public function getByProjectAndCommit(int $projectId, string $commitId): array
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :project_id AND {{commit_id}} = :commit_id AND {{deleted_at}} IS NULL';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        $stmt->bindValue(':project_id', $projectId);
        $stmt->bindValue(':commit_id', $commitId);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = fn ($item) => new Build($this->storeRegistry, $item);

            $rtn = array_map($map, $res);

            return ['items' => $rtn, 'count' => count($rtn)];
        }

        return ['items' => [], 'count' => 0];
    }

    /**
     * Returns all registered branches for project.
     *
     * @throws Exception
     */
    public function getBuildBranches(int $projectId): array
    {
        $query = 'SELECT DISTINCT {{branch}} FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :project_id AND {{deleted_at}} IS NULL';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);
        $stmt->bindValue(':project_id', $projectId);

        if ($stmt->execute()) {
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        return [];
    }

    /**
     * Return build metadata by key, project and optionally build id.
     */
    public function getMeta(string $key, ?int $projectId, ?int $buildId = null, ?string $branch = null, int $numResults = 1): ?array
    {
        $query = 'SELECT bm.build_id, bm.meta_key, bm.meta_value
                    FROM {{build_metas}} AS {{bm}}
                    LEFT JOIN {{' . $this->tableName . '}} AS {{b}} ON b.id = bm.build_id
                    WHERE bm.meta_key = :key AND b.project_id = :projectId AND b.deleted_at IS NULL';

        // If we're getting comparative meta data, include previous builds
        // otherwise just include the specified build ID:
        if ($numResults > 1) {
            $query .= ' AND bm.build_id <= :buildId ';
        } else {
            $query .= ' AND bm.build_id = :buildId ';
        }

        // Include specific branch information if required:
        if (null !== $branch) {
            $query .= ' AND b.branch = :branch ';
        }

        $query .= ' ORDER BY bm.id DESC LIMIT :numResults';

        $stmt = $this->databaseManager->getConnection('read')->prepare($query);
        $stmt->bindValue(':key', $key, PDO::PARAM_STR);
        $stmt->bindValue(':projectId', $projectId, PDO::PARAM_INT);
        $stmt->bindValue(':buildId', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':numResults', $numResults, PDO::PARAM_INT);

        if (null !== $branch) {
            $stmt->bindValue(':branch', $branch, PDO::PARAM_STR);
        }

        if ($stmt->execute()) {
            $rtn = $stmt->fetchAll(PDO::FETCH_ASSOC);

            /** @var BuildErrorStore $errorStore */
            $errorStore = $this->storeRegistry->get('BuildError');

            $rtn = array_reverse($rtn);
            $rtn = array_map(static function ($item) use ($key, $errorStore, $buildId) {
                $item['meta_value'] = json_decode((string) $item['meta_value'], true);
                if ('plugin-summary' === $key) {
                    foreach ($item['meta_value'] as $stage => $stageData) {
                        foreach ($stageData as $plugin => $pluginData) {
                            $item['meta_value'][$stage][$plugin]['errors'] = $errorStore->getErrorTotalForBuild(
                                $buildId,
                                $plugin
                            );
                        }
                    }
                }

                return $item;
            }, $rtn);

            if (!count($rtn)) {
                return null;
            }

            return $rtn;
        }

        return null;
    }

    /**
     * Set a metadata value for a given project and build ID.
     */
    public function setMeta(int $buildId, string $key, string $value): void
    {
        /** @var BuildMetaStore $store */
        $store = $this->storeRegistry->get('BuildMeta');
        $meta = $store->getByKey($buildId, $key);
        if (null === $meta) {
            $meta = new BuildMeta($this->storeRegistry);
            $meta->setBuildId($buildId);
            $meta->setMetaKey($key);
        }
        $meta->setMetaValue($value);

        $store->save($meta);
    }

    public function deleteAllByProject(int $projectId): int
    {
        $q = $this->databaseManager->getConnection('write')
            ->prepare(
                'DELETE FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :project_id'
            )
        ;
        $q->bindValue(':project_id', $projectId);
        $q->execute();

        return $q->rowCount();
    }

    /**
     * @throws HttpException
     */
    public function getOldByProject(int $projectId, int $keep = 100): array
    {
        if (null === $projectId) {
            throw new HttpException('Value passed to ' . __FUNCTION__ . ' cannot be null.');
        }

        $query = 'SELECT * FROM {{' . $this->tableName . '}} WHERE {{project_id}} = :project_id AND {{deleted_at}} IS NULL ORDER BY {{create_date}} DESC LIMIT 1000000 OFFSET :keep';
        $stmt = $this->databaseManager->getConnection('read')->prepare($query);
        $stmt->bindValue(':project_id', $projectId);
        $stmt->bindValue(':keep', $keep, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = fn ($item) => new Build($this->storeRegistry, $item);
            $rtn = array_map($map, $res);

            $count = count($rtn);

            return ['items' => $rtn, 'count' => $count];
        }

        return ['items' => [], 'count' => 0];
    }

    /**
     * @throws Exception
     */
    public function getNewErrorsCount(int $buildId): int
    {
        $query = 'SELECT COUNT(*) AS {{total}} FROM {{build_errors}} WHERE {{build_id}} = :build_id AND {{is_new}} = true';

        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        $stmt->bindValue(':build_id', $buildId);

        if ($stmt->execute()) {
            $res = $stmt->fetch(PDO::FETCH_ASSOC);

            return (int) $res['total'];
        }

        return 0;
    }

    /**
     * @throws Exception
     */
    public function getErrorsCount(int $buildId): int
    {
        $query = 'SELECT COUNT(*) AS {{total}} FROM {{build_errors}} WHERE {{build_id}} = :build_id';

        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        if ($stmt) {
            $stmt->bindValue(':build_id', $buildId);

            if ($stmt->execute()) {
                $res = $stmt->fetch(PDO::FETCH_ASSOC);

                return (int) $res['total'];
            }
        }

        return 0;
    }

    /**
     * @throws Exception
     */
    public function getTestCoverage(int $buildId): string
    {
        $coverage = '0.00';
        $type = 'lines';

        try {
            $build = $this->getById($buildId);

            if (isset($build) && $build instanceof Build) {
                $coverageMeta = $this->getMeta(
                    'php_unit-coverage',
                    $build->getProjectId(),
                    $build->getId(),
                    $build->getBranch()
                );

                if ($coverageMeta && isset($coverageMeta[0]['meta_value'][$type])) {
                    $coverage = $coverageMeta[0]['meta_value'][$type];
                }
            }
        } catch (Throwable) {
        }

        return $coverage;
    }

    /**
     * @throws Exception
     */
    public function getBuildErrorsTrend(int $buildId, int $projectId, string $branch): array
    {
        $query = '
SELECT b.id AS {{build_id}}, count(be.id) AS {{count}} FROM {{' . $this->tableName . '}} AS b
LEFT JOIN {{build_errors}} AS be
ON b.id = be.build_id
WHERE b.project_id = :project_id
    AND b.branch = :branch
    AND b.id < :build_id
    AND b.deleted_at IS NULL
    AND b.status NOT IN (' . Build::STATUS_PENDING . ', ' . Build::STATUS_RUNNING . ')
GROUP BY b.id
ORDER BY b.id DESC
LIMIT 1';

        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        if ($stmt) {
            $stmt->bindValue(':build_id', $buildId, PDO::PARAM_INT);
            $stmt->bindValue(':project_id', $projectId, PDO::PARAM_INT);
            $stmt->bindValue(':branch', $branch, PDO::PARAM_STR);

            if ($stmt->execute()) {
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        return [];
    }

    /**
     * @throws Exception
     */
    public function getBuildTestCoverageTrend(int $buildId, int $projectId, string $branch): array
    {
        $query = '
SELECT b.id AS {{build_id}}, bm.coverage AS {{coverage}} FROM {{' . $this->tableName . '}} AS b
LEFT JOIN (SELECT {{build_id}}, {{meta_value}} AS {{coverage}} FROM {{build_metas}} WHERE {{meta_key}} = \'php_unit-coverage\') AS bm
ON b.id = bm.build_id
WHERE b.project_id = :project_id
    AND b.branch = :branch
    AND b.id < :build_id
    AND b.deleted_at IS NULL
    AND b.status NOT IN (' . Build::STATUS_PENDING . ', ' . Build::STATUS_RUNNING . ')
ORDER BY b.id DESC
LIMIT 1';

        $stmt = $this->databaseManager->getConnection('read')->prepare($query);

        if ($stmt) {
            $stmt->bindValue(':build_id', $buildId, PDO::PARAM_INT);
            $stmt->bindValue(':project_id', $projectId, PDO::PARAM_INT);
            $stmt->bindValue(':branch', $branch, PDO::PARAM_STR);

            if ($stmt->execute()) {
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        return [];
    }

    /**
     * Filters soft-deleted builds out of the generic selections unless explicitly requested.
     */
    #[Override]
    public function getWhere(
        array $where = [],
        int $limit = 25,
        int $offset = 0,
        array $order = [],
        string $whereType = 'AND',
        bool $includeDeleted = false,
    ): array {
        if (!$includeDeleted && !array_key_exists('deleted_at', $where)) {
            $where['deleted_at'] = null;
        }

        return parent::getWhere($where, $limit, $offset, $order, $whereType);
    }

    /**
     * Atomically claims a pending build for a worker and starts its lease.
     */
    public function claimBuild(int $buildId, string $workerId, string $leaseToken, int $leaseSeconds): ?Build
    {
        $query = 'UPDATE {{' . $this->tableName . '}}
            SET {{status}} = :running_status,
                {{start_date}} = CURRENT_TIMESTAMP,
                {{worker_id}} = :worker_id,
                {{lease_token}} = :lease_token,
                {{heartbeat_at}} = CURRENT_TIMESTAMP,
                {{lease_expires_at}} = ' . $this->getLeaseIntervalExpression($leaseSeconds) . ',
                {{process_group_id}} = NULL
            WHERE {{id}} = :id
                AND {{status}} = :pending_status
                AND {{deleted_at}} IS NULL
                AND {{cancel_requested_at}} IS NULL';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);
        $stmt->bindValue(':pending_status', Build::STATUS_PENDING, PDO::PARAM_INT);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':worker_id', $workerId);
        $stmt->bindValue(':lease_token', $leaseToken);

        if (!$stmt->execute() || $stmt->rowCount() < 1) {
            return null;
        }

        $build = $this->getById($buildId, 'write');

        return $build instanceof Build ? $build : null;
    }

    /**
     * Extends the lease of the build. Returns false if the worker no longer owns the build.
     */
    public function renewLease(int $buildId, string $workerId, string $leaseToken, int $leaseSeconds): bool
    {
        $query = 'UPDATE {{' . $this->tableName . '}}
            SET {{heartbeat_at}} = CURRENT_TIMESTAMP,
                {{lease_expires_at}} = ' . $this->getLeaseIntervalExpression($leaseSeconds) . '
            WHERE {{id}} = :id
                AND {{worker_id}} = :worker_id
                AND {{lease_token}} = :lease_token
                AND {{status}} = :running_status';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':worker_id', $workerId);
        $stmt->bindValue(':lease_token', $leaseToken);
        $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);

        if (!$stmt->execute()) {
            return false;
        }

        // MySQL reports only changed rows by default, so the row count cannot be used here.
        return $this->isLeaseOwner($buildId, $workerId, $leaseToken);
    }

    /**
     * Checks whether the worker still owns the build (optionally requiring the RUNNING status).
     */
    public function isLeaseOwner(int $buildId, string $workerId, string $leaseToken, bool $checkRunning = true): bool
    {
        $query = 'SELECT COUNT(*) AS {{count}} FROM {{' . $this->tableName . '}}
            WHERE {{id}} = :id
                AND {{worker_id}} = :worker_id
                AND {{lease_token}} = :lease_token';

        if ($checkRunning) {
            $query .= ' AND {{status}} = :running_status';
        }

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':worker_id', $workerId);
        $stmt->bindValue(':lease_token', $leaseToken);
        if ($checkRunning) {
            $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);
        }

        if (!$stmt->execute()) {
            return false;
        }

        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return !empty($result) && (int) $result['count'] > 0;
    }

    /**
     * Returns the build fresh from the write connection if the worker still owns it (by lease token),
     * regardless of its current status (to detect cancellation, deletion or external status changes).
     */
    public function getOwnedBuild(int $buildId, string $workerId, string $leaseToken): ?Build
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}}
            WHERE {{id}} = :id
                AND {{worker_id}} = :worker_id
                AND {{lease_token}} = :lease_token
            LIMIT 1';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':worker_id', $workerId);
        $stmt->bindValue(':lease_token', $leaseToken);

        if ($stmt->execute()) {
            if ($data = $stmt->fetch(PDO::FETCH_ASSOC)) {
                return new Build($this->storeRegistry, $data);
            }
        }

        return null;
    }

    /**
     * Saves the build only if the worker still owns the lease (fencing token check).
     * The service fields (worker, lease, process group) are not overwritten by this method.
     */
    public function saveOwned(Build $model, string $workerId, string $leaseToken): bool
    {
        $buildId = $model->getId();
        if (empty($buildId)) {
            return false;
        }

        $data = $this->getData($model);
        foreach (['id', 'worker_id', 'lease_token', 'heartbeat_at', 'lease_expires_at', 'process_group_id'] as $column) {
            unset($data[$column]);
        }

        if (empty($data)) {
            return $this->isLeaseOwner($buildId, $workerId, $leaseToken, false);
        }

        $updates = [];
        foreach ($data as $column => $value) {
            $updates[] = '{{' . $column . '}} = :' . $column;
        }

        $query = 'UPDATE {{' . $this->tableName . '}}
            SET ' . implode(', ', $updates) . '
            WHERE {{id}} = :id
                AND {{worker_id}} = :fencing_worker_id
                AND {{lease_token}} = :fencing_lease_token';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        foreach ($data as $column => $value) {
            $stmt->bindValue(':' . $column, $value);
        }
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':fencing_worker_id', $workerId);
        $stmt->bindValue(':fencing_lease_token', $leaseToken);

        if (!$stmt->execute()) {
            return false;
        }

        // MySQL reports only changed rows by default, so verify ownership with a separate check.
        return $this->isLeaseOwner($buildId, $workerId, $leaseToken, false);
    }

    /**
     * Clears the lease information after the build has finished.
     */
    public function releaseLease(int $buildId, string $workerId, string $leaseToken): void
    {
        $query = 'UPDATE {{' . $this->tableName . '}}
            SET {{worker_id}} = NULL,
                {{lease_token}} = NULL,
                {{lease_expires_at}} = NULL,
                {{process_group_id}} = NULL
            WHERE {{id}} = :id
                AND {{worker_id}} = :worker_id
                AND {{lease_token}} = :lease_token';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':worker_id', $workerId);
        $stmt->bindValue(':lease_token', $leaseToken);
        $stmt->execute();
    }

    /**
     * Stores the process group ID of the currently running command.
     */
    public function updateProcessGroupId(int $buildId, string $workerId, string $leaseToken, ?int $processGroupId): bool
    {
        $query = 'UPDATE {{' . $this->tableName . '}}
            SET {{process_group_id}} = :process_group_id
            WHERE {{id}} = :id
                AND {{worker_id}} = :worker_id
                AND {{lease_token}} = :lease_token
                AND {{status}} = :running_status';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':process_group_id', $processGroupId, null === $processGroupId ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':worker_id', $workerId);
        $stmt->bindValue(':lease_token', $leaseToken);
        $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);

        return $stmt->execute() && $this->isLeaseOwner($buildId, $workerId, $leaseToken);
    }

    /**
     * Marks a pending or running build as cancel-requested and soft-deleted.
     */
    public function requestCancelAndDelete(int $buildId): bool
    {
        $query = 'UPDATE {{' . $this->tableName . '}}
            SET {{cancel_requested_at}} = CURRENT_TIMESTAMP,
                {{deleted_at}} = CURRENT_TIMESTAMP
            WHERE {{id}} = :id
                AND {{status}} IN (:pending_status, :running_status)
                AND {{deleted_at}} IS NULL';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':pending_status', Build::STATUS_PENDING, PDO::PARAM_INT);
        $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);

        return $stmt->execute() && $stmt->rowCount() > 0;
    }

    /**
     * Returns RUNNING builds with an expired lease (or with no lease for legacy/abandoned builds).
     *
     * @return Build[]
     */
    public function getExpiredRunningBuilds(int $graceSeconds = 60, int $limit = 100): array
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}}
            WHERE {{status}} = :running_status
                AND (
                    ({{lease_expires_at}} IS NOT NULL AND {{lease_expires_at}} < CURRENT_TIMESTAMP)
                    OR (
                        {{lease_expires_at}} IS NULL
                        AND {{start_date}} IS NOT NULL
                        AND {{start_date}} < ' . $this->getPastTimestampExpression($graceSeconds) . '
                    )
                )
            ORDER BY {{id}} ASC
            LIMIT :limit';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = fn ($item) => new Build($this->storeRegistry, $item);

            return array_map($map, $res);
        }

        return [];
    }

    /**
     * Returns builds marked for deletion whose worker is no longer active (or has no lease).
     *
     * @return Build[]
     */
    public function getBuildsPendingDeletion(int $limit = 100): array
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}}
            WHERE {{deleted_at}} IS NOT NULL
                AND (
                    {{status}} <> :running_status
                    OR {{lease_expires_at}} IS NULL
                    OR {{lease_expires_at}} < CURRENT_TIMESTAMP
                )
            ORDER BY {{id}} ASC
            LIMIT :limit';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = fn ($item) => new Build($this->storeRegistry, $item);

            return array_map($map, $res);
        }

        return [];
    }

    /**
     * Atomically fails a build whose lease has expired (or which has no lease token).
     */
    public function failExpiredBuild(int $buildId, ?string $leaseToken, string $reason): bool
    {
        $tokenCondition = null === $leaseToken
            ? 'AND {{lease_token}} IS NULL'
            : 'AND {{lease_token}} = :lease_token';

        $query = 'UPDATE {{' . $this->tableName . '}}
            SET {{status}} = :failed_status,
                {{finish_date}} = CURRENT_TIMESTAMP,
                {{log}} = CONCAT(COALESCE({{log}}, \'\'), :reason),
                {{worker_id}} = NULL,
                {{lease_token}} = NULL,
                {{lease_expires_at}} = NULL,
                {{process_group_id}} = NULL
            WHERE {{id}} = :id
                AND {{status}} = :running_status
                AND ({{lease_expires_at}} IS NULL OR {{lease_expires_at}} < CURRENT_TIMESTAMP)
                ' . $tokenCondition;

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':failed_status', Build::STATUS_FAILED, PDO::PARAM_INT);
        $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->bindValue(':reason', $reason);
        if (null !== $leaseToken) {
            $stmt->bindValue(':lease_token', $leaseToken);
        }

        return $stmt->execute() && $stmt->rowCount() > 0;
    }

    /**
     * Atomically returns an expired build to the PENDING state for another attempt.
     */
    public function requeueExpiredBuild(int $buildId, ?string $leaseToken, ?string $extra = null): bool
    {
        $tokenCondition = null === $leaseToken
            ? 'AND {{lease_token}} IS NULL'
            : 'AND {{lease_token}} = :lease_token';

        $extraUpdate = null === $extra ? '' : ',
                {{extra}} = :extra';

        $query = 'UPDATE {{' . $this->tableName . '}}
            SET {{status}} = :pending_status,
                {{start_date}} = NULL,
                {{worker_id}} = NULL,
                {{lease_token}} = NULL,
                {{lease_expires_at}} = NULL,
                {{process_group_id}} = NULL' . $extraUpdate . '
            WHERE {{id}} = :id
                AND {{status}} = :running_status
                AND {{cancel_requested_at}} IS NULL
                AND {{deleted_at}} IS NULL
                AND ({{lease_expires_at}} IS NULL OR {{lease_expires_at}} < CURRENT_TIMESTAMP)
                ' . $tokenCondition;

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':pending_status', Build::STATUS_PENDING, PDO::PARAM_INT);
        $stmt->bindValue(':running_status', Build::STATUS_RUNNING, PDO::PARAM_INT);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        if (null !== $leaseToken) {
            $stmt->bindValue(':lease_token', $leaseToken);
        }
        if (null !== $extra) {
            $stmt->bindValue(':extra', $extra);
        }

        return $stmt->execute() && $stmt->rowCount() > 0;
    }

    /**
     * Returns IDs of pending builds (for re-queueing).
     *
     * @return int[]
     */
    public function getPendingBuildIds(int $limit = 100): array
    {
        $query = 'SELECT {{id}} FROM {{' . $this->tableName . '}}
            WHERE {{status}} = :pending_status
                AND {{deleted_at}} IS NULL
                AND {{cancel_requested_at}} IS NULL
            ORDER BY {{create_date}} ASC
            LIMIT :limit';

        $stmt = $this->databaseManager->getConnection('read')->prepare($query);
        $stmt->bindValue(':pending_status', Build::STATUS_PENDING, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        return [];
    }

    /**
     * Returns pending builds that have not been put into the queue for a long time.
     *
     * @return Build[]
     */
    public function getStalePendingBuilds(int $olderThanSeconds, int $limit = 100): array
    {
        $query = 'SELECT * FROM {{' . $this->tableName . '}}
            WHERE {{status}} = :pending_status
                AND {{deleted_at}} IS NULL
                AND {{cancel_requested_at}} IS NULL
                AND ({{queued_at}} IS NULL OR {{queued_at}} < ' . $this->getPastTimestampExpression($olderThanSeconds) . ')
            ORDER BY {{create_date}} ASC
            LIMIT :limit';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':pending_status', Build::STATUS_PENDING, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = fn ($item) => new Build($this->storeRegistry, $item);

            return array_map($map, $res);
        }

        return [];
    }

    /**
     * Marks the build as recently put into the queue.
     */
    public function markQueued(int $buildId): void
    {
        $query = 'UPDATE {{' . $this->tableName . '}}
            SET {{queued_at}} = CURRENT_TIMESTAMP
            WHERE {{id}} = :id';

        $stmt = $this->databaseManager->getConnection('write')->prepare($query);
        $stmt->bindValue(':id', $buildId, PDO::PARAM_INT);
        $stmt->execute();
    }

    private function getDriverName(): string
    {
        return (string) $this->databaseManager->getConnection('write')->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    private function getLeaseIntervalExpression(int $seconds): string
    {
        $seconds = max(1, $seconds);

        if (DatabaseManager::MYSQL_TYPE === $this->getDriverName()) {
            return sprintf('DATE_ADD(CURRENT_TIMESTAMP, INTERVAL %d SECOND)', $seconds);
        }

        return sprintf("CURRENT_TIMESTAMP + INTERVAL '%d seconds'", $seconds);
    }

    private function getPastTimestampExpression(int $seconds): string
    {
        $seconds = max(0, $seconds);

        if (DatabaseManager::MYSQL_TYPE === $this->getDriverName()) {
            return sprintf('DATE_SUB(CURRENT_TIMESTAMP, INTERVAL %d SECOND)', $seconds);
        }

        return sprintf("CURRENT_TIMESTAMP - INTERVAL '%d seconds'", $seconds);
    }
}
