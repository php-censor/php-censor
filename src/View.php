<?php

declare(strict_types=1);

namespace PHPCensor;

use JsonException;
use PHPCensor\Common\Exception\RuntimeException;

/**
 * @package    PHP Censor
 * @subpackage Application
 *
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
        $viewPath = \is_null($path) ? (SRC_DIR . 'View/') : $path;

        return $viewPath . $file . '.' . static::$extension;
    }

    public static function exists(string $file, ?string $path = null): bool
    {
        if (!\file_exists(self::getViewFile($file, $path))) {
            return false;
        }

        return true;
    }

    public function __isset(string $key): bool
    {
        return isset($this->data[$key]);
    }

    /**
     * @return mixed
     */
    public function __get(string $key)
    {
        return $this->data[$key];
    }

    /**
     * @param mixed  $value
     */
    public function __set(string $key, $value): void
    {
        $this->data[$key] = $value;
    }

    public function e($value): string
    {
        if (null === $value) {
            return '';
        }

        return \htmlspecialchars((string) $value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @throws JsonException
     */
    public function js($value): string
    {
        return \json_encode(
            $value,
            \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_HEX_AMP | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR
        );
    }

    public function render(): string
    {
        \extract($this->data);

        \ob_start();

        require($this->viewFile);

        $html = \ob_get_contents();
        \ob_end_clean();

        return $html;
    }
}
