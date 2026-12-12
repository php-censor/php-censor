<?php

declare(strict_types=1);

namespace PHPCensor;

use PHPCensor\Common\Exception\RuntimeException;

use function extract;
use function file_exists;
use function ob_end_clean;
use function ob_get_contents;
use function ob_start;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class View
{
    protected array $data = [];

    protected string $viewFile;

    protected static string $extension = 'phtml';

    /**
     * @throws RuntimeException
     */
    public function __construct(string $file, ?string $path = null)
    {
        if (!self::exists($file, $path)) {
            throw new RuntimeException('View file does not exist: ' . $file);
        }

        $this->viewFile = self::getViewFile($file, $path);
    }

    protected static function getViewFile(string $file, ?string $path = null): string
    {
        $viewPath = $path ?? (SRC_DIR . 'View/');

        return $viewPath . $file . '.' . static::$extension;
    }

    public static function exists(string $file, ?string $path = null): bool
    {
        if (!file_exists(self::getViewFile($file, $path))) {
            return false;
        }

        return true;
    }

    public function __isset(string $key): bool
    {
        return isset($this->data[$key]);
    }

    public function __get(string $key)
    {
        return $this->data[$key];
    }

    public function __set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function render(): string
    {
        // The view data is intentionally extracted into the template scope; this is the templating contract.
        /** @psalm-suppress TaintedInput */
        extract($this->data);

        ob_start();

        require $this->viewFile;

        $html = ob_get_contents();
        ob_end_clean();

        return $html;
    }
}
