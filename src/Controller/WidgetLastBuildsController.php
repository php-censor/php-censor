<?php

declare(strict_types=1);

namespace PHPCensor\Controller;

use Override;
use PHPCensor\BuildFactory;
use PHPCensor\Store\BuildStore;
use PHPCensor\View;
use PHPCensor\WebController;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class WidgetLastBuildsController extends WebController
{
    protected BuildStore $buildStore;

    protected BuildFactory $buildFactory;

    /**
     * Initialise the controller, set up stores and services.
     */
    #[Override]
    public function init(): void
    {
        parent::init();

        $this->buildStore = $this->storeRegistry->get('Build');

        $this->buildFactory = new BuildFactory(
            $this->configuration,
            $this->storeRegistry
        );
    }

    /**
     * Display dashboard.
     */
    public function index(): Response
    {
        $builds = $this->buildStore->getLatestBuilds(null, 10);

        foreach ($builds as &$build) {
            $build = $this->buildFactory->getBuild($build);
        }

        $view = new View('WidgetLastBuilds/update');

        $view->builds = $builds;
        $view->environmentStore = $this->storeRegistry->get('Environment');
        $this->view->timeline = $view->render();

        $response = new Response();
        $response->setContent($this->view->render());

        return $response;
    }

    public function update(): Response
    {
        $builds = $this->buildStore->getLatestBuilds(null, 10);

        foreach ($builds as &$build) {
            $build = $this->buildFactory->getBuild($build);
        }

        $this->view->builds = $builds;
        $this->view->environmentStore = $this->storeRegistry->get('Environment');

        $response = new Response();
        $response->setContent($this->view->render());

        return $response;
    }
}
