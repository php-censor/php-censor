<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Exception;
use Override;
use PDO;
use PHPCensor\Builder;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use Throwable;

use function array_key_exists;
use function array_merge;
use function escapeshellarg;
use function is_array;
use function is_readable;
use function pathinfo;
use function sprintf;
use function strtolower;
use function strtr;

/**
 * MySQL Plugin - Provides access to a MySQL database.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Steve Kamerman <stevekamerman@gmail.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Mysql extends Plugin
{
    /**
     * @var string
     */
    protected $host = '127.0.0.1';

    /**
     * @var int
     */
    protected $port = 3306;

    /**
     * @var string|null
     */
    protected $dbName;

    /**
     * @var string|null
     */
    protected $charset;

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
     * @var array
     */
    protected $imports = [];

    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'mysql';
    }

    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $buildSettings = $this->builder->getConfig('build_settings');
        if (!isset($buildSettings['mysql'])) {
            return;
        }

        if (!empty($buildSettings['mysql']['host'])) {
            $this->host = $this->builder->interpolate($buildSettings['mysql']['host'], true);
        }

        if (!empty($buildSettings['mysql']['port'])) {
            $this->port = (int) $this->builder->interpolate($buildSettings['mysql']['port'], true);
        }

        if (!empty($buildSettings['mysql']['dbname'])) {
            $this->dbName = $this->builder->interpolate($buildSettings['mysql']['dbname'], true);
        }

        if (!empty($buildSettings['mysql']['charset'])) {
            $this->charset = $this->builder->interpolate($buildSettings['mysql']['charset'], true);
        }

        if (!empty($buildSettings['mysql']['options']) && is_array($buildSettings['mysql']['options'])) {
            $this->pdoOptions = $buildSettings['mysql']['options'];
        }

        if (!empty($buildSettings['mysql']['user'])) {
            $this->user = $this->builder->interpolate($buildSettings['mysql']['user'], true);
        }

        if (array_key_exists('password', $buildSettings['mysql'])) {
            $this->password = $this->builder->interpolate($buildSettings['mysql']['password'], true);
        }

        if (!empty($this->options['queries']) && is_array($this->options['queries'])) {
            foreach ($this->options['queries'] as $query) {
                $this->queries[] = $this->builder->interpolate($query, true);
            }
        }

        if (!empty($this->options['imports']) && is_array($this->options['imports'])) {
            $this->imports = $this->options['imports'];
        }
    }

    /**
     * Connects to MySQL and runs a specified set of queries.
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
            $dsn = sprintf('mysql:host=%s;port=%s', $this->host, $this->port);

            if (null !== $this->dbName) {
                $dsn .= ';dbname=' . $this->dbName;
            }

            if (null !== $this->charset) {
                $dsn .= ';charset=' . $this->charset;
            }

            $pdo = new PDO($dsn, $this->user, $this->password, $pdoOptions);

            foreach ($this->queries as $query) {
                $pdo->query($query);
            }

            foreach ($this->imports as $import) {
                $this->executeFile($import);
            }
        } catch (Throwable $ex) {
            $this->builder->logFailure($ex->getMessage());

            return false;
        }

        return true;
    }

    /**
     * @return bool
     *
     * @throws Exception
     */
    protected function executeFile(array $query)
    {
        if (!isset($query['file'])) {
            throw new InvalidArgumentException('Import statement must contain a \'file\' key');
        }

        $importFile = $this->builder->buildPath . $this->builder->interpolate($query['file'], true);
        if (!is_readable($importFile)) {
            throw new RuntimeException(sprintf('Cannot open SQL import file: %s', $importFile));
        }

        $database = isset($query['database']) ? $this->builder->interpolate($query['database'], true) : null;

        $importCommand = $this->getImportCommand($importFile, $database);
        if (!$this->builder->executeCommand($importCommand)) {
            throw new RuntimeException('Unable to execute SQL file');
        }

        return true;
    }

    /**
     * Builds the MySQL import command required to import/execute the specified file.
     *
     * @param string $importFile Path to file, relative to the build root
     * @param string $database   If specified, this database is selected before execution
     *
     * @return string
     */
    protected function getImportCommand($importFile, $database = null)
    {
        $decompression = [
            'bz2' => '| bzip2 --decompress',
            'gz' => '| gzip --decompress',
        ];

        $extension = strtolower(pathinfo($importFile, \PATHINFO_EXTENSION));
        $decompressionCmd = '';
        if (array_key_exists($extension, $decompression)) {
            $decompressionCmd = $decompression[$extension];
        }

        $args = [
            ':import_file' => escapeshellarg($importFile),
            ':decomp_cmd' => $decompressionCmd,
            ':host' => escapeshellarg($this->host),
            ':user' => escapeshellarg($this->user),
            ':pass' => (!$this->password) ? '' : '-p' . escapeshellarg($this->password),
            ':database' => (null === $database) ? '' : escapeshellarg($database),
        ];

        return strtr('cat :import_file :decomp_cmd | mysql -h:host -u:user :pass :database', $args);
    }
}
