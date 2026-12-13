<?php

namespace PHPCensor;

use PHPCensor\Model\User;
use PHPCensor\Store\Factory;
use PHPCensor\Store\UserStore;
use RuntimeException;
use JsonException;

class View
{
    /**
     * @var array
     */
    protected $data = [];

    /**
     * @var string
     */
    protected $viewFile;

    /**
     * @var string
     */
    protected static $extension = 'phtml';

    /**
     * @param string      $file
     * @param string|null $path
     */
    public function __construct($file, $path = null)
    {
        if (!self::exists($file, $path)) {
            throw new RuntimeException('View file does not exist: ' . $file);
        }

        $this->viewFile = self::getViewFile($file, $path);
    }

    /**
     * @param string      $file
     * @param string|null $path
     *
     * @return string
     */
    protected static function getViewFile($file, $path = null)
    {
        $viewPath = is_null($path) ? (SRC_DIR . 'View/') : $path;
        $fullPath = $viewPath . $file . '.' . static::$extension;

        return $fullPath;
    }

    /**
     * @param string      $file
     * @param string|null $path
     *
     * @return bool
     */
    public static function exists($file, $path = null)
    {
        if (!file_exists(self::getViewFile($file, $path))) {
            return false;
        }

        return true;
    }

    /**
     * @param string $key
     *
     * @return bool
     */
    public function __isset($key)
    {
        return isset($this->data[$key]);
    }

    /**
     * @param string $key
     *
     * @return mixed
     */
    public function __get($key)
    {
        return $this->data[$key];
    }

    /**
     * @param string $key
     * @param mixed  $value
     */
    public function __set($key, $value)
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
        extract($this->data);

        ob_start();

        require($this->viewFile);

        $html = ob_get_contents();
        ob_end_clean();

        return $html;
    }

    /**
     * @return bool
     */
    protected function loginIsDisabled()
    {
        $config      = Config::getInstance();
        $disableAuth = (bool)$config->get('php-censor.security.disable_auth', false);

        return $disableAuth;
    }

    /**
     * @return User|null
     *
     * @throws Exception\HttpException
     */
    protected function getUser()
    {
        if (empty($_SESSION['php-censor-user-id'])) {
            return null;
        }

        /** @var UserStore $userStore */
        $userStore = Factory::getStore('User');

        return $userStore->getById($_SESSION['php-censor-user-id']);
    }
}
