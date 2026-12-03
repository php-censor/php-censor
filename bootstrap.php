<?php

declare(strict_types=1);

use PHPCensor\Configuration;
use PHPCensor\DatabaseManager;
use PHPCensor\Environment\EnvLoader;
use PHPCensor\Helper\Lang;
use PHPCensor\StoreRegistry;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

const ROOT_DIR = __DIR__ . '/';
const SRC_DIR = ROOT_DIR . 'src/';
const PUBLIC_DIR = ROOT_DIR . 'public/';
const APP_DIR = ROOT_DIR . 'app/';
const RUNTIME_DIR = ROOT_DIR . 'runtime/';

require_once ROOT_DIR . 'vendor/autoload.php';

EnvLoader::load(ROOT_DIR);

$configurationPath = APP_DIR . 'config.yml';
$configuration = new Configuration($configurationPath);
$databaseManager = new DatabaseManager($configuration);
$storeRegistry = new StoreRegistry($databaseManager);
$session = new Session(new NativeSessionStorage([
    'cookie_httponly' => true,
    'cookie_samesite' => Cookie::SAMESITE_LAX,
]));

$session->start();

\define('APP_URL', $configuration->get('php-censor.url', '') . '/');
\define('REALTIME_UI', $configuration->get('php-censor.realtime_ui', true));

Lang::init($configuration, $storeRegistry, null, $session->get('php-censor-user-id'));
