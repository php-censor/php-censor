<?php

declare(strict_types=1);

namespace PHPCensor;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\ParameterBag;
use PHPCensor\Environment\EnvResolutionException;
use PHPCensor\Environment\EnvVarResolver;
use RuntimeException;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\Yaml\Parser as YamlParser;

use function file_exists;
use function file_get_contents;
use function sprintf;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Configuration extends ParameterBag implements ConfigurationInterface
{
    public function __construct(private readonly string $configurationPath)
    {
        parent::__construct([]);

        $this->load();
    }

    #[Override]
    public function load(): void
    {
        $parameters = [];
        if ($this->configurationPath && file_exists($this->configurationPath)) {
            $parameters = $this->loadYaml($this->configurationPath);

            try {
                $parameters = new EnvVarResolver()->resolve($parameters);
            } catch (EnvNotFoundException|EnvResolutionException $e) {
                throw new RuntimeException(sprintf('Configuration "%s": %s', $this->configurationPath, $e->getMessage()), 0, $e);
            }
        }

        $this->parameters = $parameters;
    }

    private function loadYaml(string $configurationPath): array
    {
        $parser = new YamlParser();
        $yaml = file_get_contents($configurationPath);

        return (array) $parser->parse($yaml);
    }
}
