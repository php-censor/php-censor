<?php

declare(strict_types=1);

namespace PHPCensor;

use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Exception\HttpException\NotFoundException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;

use function array_key_exists;
use function call_user_func_array;
use function ctype_digit;
use function is_int;
use function is_string;
use function method_exists;
use function str_ends_with;
use function strlen;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
abstract class Controller
{
    private const int MAX_ID = 2147483647;

    public function __construct(
        protected ConfigurationInterface $configuration,
        protected StoreRegistry $storeRegistry,
        protected Request $request,
        protected Session $session,
    ) {
    }

    /**
     * Initialise the controller.
     */
    abstract public function init(): void;

    public function hasAction(string $name): bool
    {
        if (method_exists($this, $name)) {
            return true;
        }

        return false;
    }

    /**
     * Handles an action on this controller and returns a Response object (or a string, an array of data for
     * the webhooks, see WebhookController::handleAction(), or null for void actions rendered via a view).
     */
    public function handleAction(string $action, array $actionParams): Response|string|array|null
    {
        $this->assertValidIdParameters($action, $actionParams);

        return call_user_func_array([$this, $action], $actionParams);
    }

    /**
     * @throws NotFoundException
     */
    private function assertValidIdParameters(string $action, array $actionParams): void
    {
        foreach (new ReflectionMethod($this, $action)->getParameters() as $position => $parameter) {
            if (!$this->isIdParameter($parameter)) {
                continue;
            }

            $key = array_key_exists($parameter->getName(), $actionParams) ? $parameter->getName() : $position;

            if (!array_key_exists($key, $actionParams)) {
                if ($parameter->isOptional()) {
                    continue;
                }

                throw new NotFoundException('Not found');
            }

            if (!$this->isValidId($actionParams[$key])) {
                throw new NotFoundException('Not found');
            }
        }
    }

    private function isIdParameter(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return ($type instanceof ReflectionNamedType && 'int' === $type->getName())
            || str_ends_with($parameter->getName(), 'Id');
    }

    private function isValidId(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 0 && $value <= self::MAX_ID;
        }

        return is_string($value)
            && '' !== $value
            && strlen($value) <= 10
            && ctype_digit($value)
            && (int) $value <= self::MAX_ID;
    }

    /**
     * Get a specific incoming request parameter.
     *
     * @param mixed $default Default return value (if key does not exist)
     */
    public function getParam(string $key, mixed $default = null)
    {
        // Same lookup order as the former Request::get() (removed in Symfony 8): route attributes, query, then body.
        // all() is used on purpose: InputBag::get() rejects non-scalar values (e.g. "field[]" arrays).
        foreach ([$this->request->attributes, $this->request->query, $this->request->request] as $parameters) {
            if ($parameters->has($key)) {
                return $parameters->all()[$key];
            }
        }

        return $default;
    }
}
