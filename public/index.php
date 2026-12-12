<?php

declare(strict_types=1);

use PHPCensor\Application;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\StoreRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;

/** @var ConfigurationInterface $configuration */
/** @var DatabaseManager $databaseManager */
/** @var StoreRegistry $storeRegistry */
/** @var Session $session */
require_once \dirname(__DIR__) . '/bootstrap.php';

$request = Request::createFromGlobals();
$application = new Application($configuration, $storeRegistry, $request, $session);

$application->handleRequest()->send();
