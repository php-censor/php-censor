<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Override;
use PHPCensor\Builder;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use Symfony\Component\Filesystem\Filesystem;

use function count;
use function file_exists;
use function implode;
use function is_writable;
use function sprintf;
use function umask;

/**
 * Pdepend Plugin - Allows Pdepend report.
 *
 * @author Johan van der Heide <info@japaveh.nl>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Pdepend extends Plugin
{
    protected $args;

    /**
     * @var string
     */
    protected $buildDirectory;

    /**
     * @var string
     */
    protected $buildBranchDirectory;

    /**
     * @var string File where the summary.xml is stored
     */
    protected $summary = 'summary.xml';

    /**
     * @var string File where the chart.svg is stored
     */
    protected $chart = 'chart.svg';

    /**
     * @var string File where the pyramid.svg is stored
     */
    protected $pyramid = 'pyramid.svg';

    /**
     * @var string
     */
    protected $buildLocation;

    /**
     * @var string
     */
    protected $buildBranchLocation;

    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'pdepend';
    }

    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $this->executable = $this->findBinary(['pdepend', 'pdepend.phar']);

        $this->buildDirectory = $build->getBuildDirectory();
        $this->buildBranchDirectory = $build->getBuildBranchDirectory();

        $this->buildLocation = PUBLIC_DIR . 'artifacts/pdepend/' . $this->buildDirectory;
        $this->buildBranchLocation = PUBLIC_DIR . 'artifacts/pdepend/' . $this->buildBranchDirectory;
    }

    /**
     * Runs Pdepend with the given criteria as arguments.
     */
    #[Override]
    public function execute()
    {
        $allowPublicArtifacts = (bool) $this->builder->getConfiguration()->get(
            'php-censor.build.allow_public_artifacts',
            false
        );

        $fileSystem = new Filesystem();

        if (!$fileSystem->exists($this->buildLocation)) {
            $fileSystem->mkdir($this->buildLocation, 0o777 & ~umask());
        }

        if (!is_writable($this->buildLocation)) {
            throw new RuntimeException(sprintf('The location %s is not writable or does not exist.', $this->buildLocation));
        }

        $pdepend = $this->executable;
        $cmd = 'cd "%s" && ' . Builder::PHP_CLI_TAG . ' ' . $pdepend . ' --summary-xml="%s" --jdepend-chart="%s" --overview-pyramid="%s" %s "%s"';

        $ignore = '';
        if (count($this->ignore)) {
            $ignore = sprintf(' --ignore="%s"', implode(',', $this->ignore));
        }

        $success = $this->builder->executeCommand(
            $cmd,
            $this->builder->buildPath,
            $this->buildLocation . '/' . $this->summary,
            $this->buildLocation . '/' . $this->chart,
            $this->buildLocation . '/' . $this->pyramid,
            $ignore,
            $this->directory
        );

        if (!$allowPublicArtifacts) {
            $fileSystem->remove($this->buildLocation);
        }
        if ($allowPublicArtifacts && file_exists($this->buildLocation)) {
            $fileSystem->remove($this->buildBranchLocation);
            $fileSystem->mirror($this->buildLocation, $this->buildBranchLocation);
        }

        if ($allowPublicArtifacts && $success) {
            $this->builder->logSuccess(
                sprintf(
                    "\nPdepend successful build report.\nYou can use report for this build for inclusion in the readme.md file:\n%s,\n![Chart](%s \"Pdepend Chart\") and\n![Pyramid](%s \"Pdepend Pyramid\")\n\nOr report for last build in the branch:\n%s,\n![Chart](%s \"Pdepend Chart\") and\n![Pyramid](%s \"Pdepend Pyramid\")\n",
                    APP_URL . 'artifacts/pdepend/' . $this->buildDirectory . '/' . $this->summary,
                    APP_URL . 'artifacts/pdepend/' . $this->buildDirectory . '/' . $this->chart,
                    APP_URL . 'artifacts/pdepend/' . $this->buildDirectory . '/' . $this->pyramid,
                    APP_URL . 'artifacts/pdepend/' . $this->buildBranchDirectory . '/' . $this->summary,
                    APP_URL . 'artifacts/pdepend/' . $this->buildBranchDirectory . '/' . $this->chart,
                    APP_URL . 'artifacts/pdepend/' . $this->buildBranchDirectory . '/' . $this->pyramid
                )
            );
        }

        return $success;
    }
}
