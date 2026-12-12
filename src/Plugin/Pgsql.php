<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Override;
use PDO;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use Throwable;

use function array_key_exists;
use function array_merge;
use function is_array;
use function sprintf;

/**
 * PgSQL Plugin - Provides access to a PgSQL database.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Pgsql extends Plugin
{
    /**
     * @var string
     */
    protected $host = '127.0.0.1';

    /**
     * @var int
     */
    protected $port = 5432;

    /**
     * @var string|null
     */
    protected $dbName;

    /**
     * @var array
     */
    protected $pdoOptions = [];

    /**
     * @var string
     */
    protected $user = '';

    /**
     * @var string
     */
    protected $password = '';

    /**
     * @var array
     */
    protected $queries = [];

    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'pgsql';
    }

    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $buildSettings = $this->builder->getConfig('build_settings');

        if (!empty($buildSettings['pgsql']['host'])) {
            $this->host = $this->builder->interpolate($buildSettings['pgsql']['host'], true);
        }

        if (!empty($buildSettings['pgsql']['port'])) {
            $this->port = (int) $this->builder->interpolate($buildSettings['pgsql']['port'], true);
        }

        if (!empty($buildSettings['pgsql']['dbname'])) {
            $this->dbName = $this->builder->interpolate($buildSettings['pgsql']['dbname'], true);
        }

        if (!empty($buildSettings['pgsql']['options']) && is_array($buildSettings['pgsql']['options'])) {
            $this->pdoOptions = $buildSettings['pgsql']['options'];
        }

        if (!empty($buildSettings['pgsql']['user'])) {
            $this->user = $this->builder->interpolate($buildSettings['pgsql']['user'], true);
        }

        if (array_key_exists('password', $buildSettings['pgsql'])) {
            $this->password = $this->builder->interpolate($buildSettings['pgsql']['password'], true);
        }

        if (!empty($this->options['queries']) && is_array($this->options['queries'])) {
            foreach ($this->options['queries'] as $query) {
                $this->queries[] = $this->builder->interpolate($query, true);
            }
        }
    }

    /**
     * Connects to PgSQL and runs a specified set of queries.
     *
     * @return bool
     *
     * @psalm-suppress TaintedInput
     */
    #[Override]
    public function execute()
    {
        try {
            $pdoOptions = array_merge([
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ], $this->pdoOptions);
            $dsn = sprintf('pgsql:host=%s;port=%s', $this->host, $this->port);

            if (null !== $this->dbName) {
                $dsn .= ';dbname=' . $this->dbName;
            }

            $pdo = new PDO($dsn, $this->user, $this->password, $pdoOptions);

            foreach ($this->queries as $query) {
                $pdo->query($query);
            }
        } catch (Throwable $ex) {
            $this->builder->logFailure($ex->getMessage());

            return false;
        }

        return true;
    }
}
