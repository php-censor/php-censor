<?php

declare(strict_types=1);

namespace PHPCensor;

use JsonException;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Helper\Lang;

use function extract;
use function file_exists;
use function htmlspecialchars;
use function implode;
use function intdiv;
use function json_encode;
use function max;
use function ob_end_clean;
use function ob_get_contents;
use function ob_start;
use HTMLPurifier_Config;
use HTMLPurifier;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class View
{
    protected HTMLPurifier $purifier;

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

        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed', 'a[href]');
        $config->set('URI.AllowedSchemes', [
            'http' => true,
            'https' => true,
        ]);
        $config->set('HTML.TargetBlank', true);
        $config->set('AutoFormat.Linkify', true);

        $this->purifier = new HTMLPurifier($config);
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

    public function e(mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        return htmlspecialchars((string) $value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @throws JsonException
     */
    public function js(mixed $value): string
    {
        return json_encode(
            $value,
            \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_HEX_AMP | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR
        );
    }

    public function clear(mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        return $this->purifier->purify($value);
    }

    /**
     * Format a duration in seconds to a human readable string (e.g. "1ч 32мин 10сек").
     */
    public function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $seconds %= 60;

        $parts = [];

        if ($hours) {
            $parts[] = $hours . ' ' . Lang::get('hours');
        }

        if ($minutes) {
            $parts[] = $minutes . ' ' . Lang::get('minutes');
        }

        if ($seconds || [] === $parts) {
            $parts[] = $seconds . ' ' . Lang::get('seconds');
        }

        return implode(' ', $parts);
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
