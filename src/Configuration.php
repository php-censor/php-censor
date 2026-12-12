<?php

declare(strict_types=1);

namespace PHPCensor;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\ParameterBag;
use Symfony\Component\Yaml\Parser as YamlParser;

use function file_exists;
use function file_get_contents;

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
