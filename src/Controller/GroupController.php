<?php

declare(strict_types=1);

namespace PHPCensor\Controller;

use DateTime;
use Override;
use PHPCensor\Common\Exception\Exception;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Exception\HttpException;
use PHPCensor\Exception\HttpException\NotFoundException;
use PHPCensor\Form;
use PHPCensor\Form\Element\Csrf;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\ProjectGroup;
use PHPCensor\Model\User;
use PHPCensor\Security\RequirePost;
use PHPCensor\Store\ProjectGroupStore;
use PHPCensor\WebController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

use function array_merge;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class GroupController extends WebController
{
    public string $layoutName = 'layout';

    protected ProjectGroupStore $groupStore;

    #[Override]
    public function init(): void
    {
        parent::init();

        $this->groupStore = $this->storeRegistry->get('ProjectGroup');
    }

    /**
     * List project groups.
     */
    public function index(): void
    {
        $this->requireAdmin();

        $groups = [];
        $groupList = $this->groupStore->getWhere([], 100, 0, ['title' => 'ASC']);

        foreach ($groupList['items'] as $group) {
            $thisGroup = [
                'title' => $group->getTitle(),
                'id' => $group->getId(),
            ];
            $projectsActive = $this->storeRegistry->get('Project')->getByGroupId($group->getId(), false);
            $projectsArchived = $this->storeRegistry->get('Project')->getByGroupId($group->getId(), true);

            $thisGroup['projects'] = array_merge($projectsActive['items'], $projectsArchived['items']);
            $groups[] = $thisGroup;
        }

        $this->layout->title = Lang::get('group_projects');
        $this->view->groups = $groups;
        $this->view->user = $this->getUser();
    }

    /**
     * Add or edit a project group.
     *
     * @return Response
     *
     * @throws InvalidArgumentException
     * @throws RuntimeException
     * @throws HttpException
     * @throws NotFoundException
     */
    public function edit(?int $groupId = null)
    {
        $this->requireAdmin();

        if (null !== $groupId) {
            $group = $this->groupStore->getById($groupId);

            if (empty($group)) {
                throw new NotFoundException(Lang::get('group_x_not_found', $groupId));
            }
        } else {
            $group = new ProjectGroup($this->storeRegistry);
        }

        if ('POST' === $this->request->getMethod()) {
            $group->setTitle($this->getParam('title'));
            if (null === $groupId) {
                /** @var User $user */
                $user = $this->getUser();

                $group->setCreateDate(new DateTime());
                $group->setUserId($user->getId());
            }

            $this->groupStore->save($group);

            return new RedirectResponse(APP_URL . 'group');
        }

        $form = new Form();

        $form->setMethod('POST');
        $form->setAction(APP_URL . 'group/edit' . (null !== $groupId ? '/' . $groupId : ''));

        $form->addField(new Csrf($this->csrfTokenManager));

        $title = new Form\Element\Text('title');
        $title->setContainerClass('form-group');
        $title->setClass('form-control');
        $title->setLabel(Lang::get('group_title'));
        $title->setValue($group->getTitle());

        $submit = new Form\Element\Submit();
        $submit->setClass('btn btn-success');
        $submit->setValue(Lang::get('group_save'));

        $form->addField($title);
        $form->addField($submit);

        $this->view->form = $form;
    }

    /**
     * Delete a project group.
     *
     * @throws Exception
     * @throws InvalidArgumentException
     * @throws HttpException
     */
    #[RequirePost]
    public function delete(int $groupId): Response
    {
        $this->requireAdmin();
        $group = $this->groupStore->getById($groupId);

        $this->groupStore->delete($group);

        return new RedirectResponse(APP_URL . 'group');
    }
}
