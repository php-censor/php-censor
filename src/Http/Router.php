<?php

declare(strict_types=1);

namespace PHPCensor\Http;

use PHPCensor\Application;
use PHPCensor\Common\Exception\InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;

use function array_filter;
use function array_key_exists;
use function array_shift;
use function array_unshift;
use function array_values;
use function count;
use function explode;
use function is_callable;
use function is_numeric;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Router
{
    protected array $routes = [
        ['route' => '/:controller/:action', 'callback' => null, 'defaults' => []],
    ];

    public function __construct(
        protected Application $application,
        protected Request $request,
    ) {
    }

    public function clearRoutes(): void
    {
        $this->routes = [];
    }

    /**
     * @param string   $route    Route definition
     * @param array    $options
     * @param callable $callback
     *
     * @throws InvalidArgumentException
     */
    public function register($route, $options = [], $callback = null): void
    {
        if (!is_callable($callback)) {
            throw new InvalidArgumentException('$callback must be callable.');
        }

        array_unshift($this->routes, ['route' => $route, 'callback' => $callback, 'defaults' => $options]);
    }

    public function dispatch()
    {
        foreach ($this->routes as $route) {
            $pathParts = $this->request->getPathInfo();
            $pathParts = array_values(array_filter(explode('/', $pathParts)));

            $thisController = null;
            $thisAction = null;

            if (array_key_exists('controller', $route['defaults'])) {
                $thisController = $route['defaults']['controller'];
            }

            if (array_key_exists('action', $route['defaults'])) {
                $thisAction = $route['defaults']['action'];
            }

            $routeParts = array_filter(explode('/', (string) $route['route']));
            $routeMatches = true;

            while (count($routeParts)) {
                $routePart = array_shift($routeParts);
                $pathPart = array_shift($pathParts);

                switch ($routePart) {
                    case ':controller':
                        $thisController = $pathPart ?? $thisController;

                        break;
                    case ':action':
                        $thisAction = $pathPart ?? $thisAction;

                        break;
                    default:
                        if ($routePart !== $pathPart) {
                            $routeMatches = false;
                        }
                }

                if (!$routeMatches || !count($pathParts)) {
                    break;
                }
            }

            foreach ($pathParts as &$pathPart) {
                if (is_numeric($pathPart)) {
                    $pathPart = (int) $pathPart;
                }
            }
            unset($pathPart);

            if ($routeMatches) {
                $route = [
                    'controller' => $thisController,
                    'action' => $thisAction,
                    'args' => $pathParts,
                    'callback' => $route['callback'],
                ];

                if ($this->application->isValidRoute($route)) {
                    return $route;
                }
            }
        }

        return null;
    }
}
