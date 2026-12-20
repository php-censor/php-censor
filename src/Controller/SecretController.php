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
use PHPCensor\Model\Secret;
use PHPCensor\Model\User;
use PHPCensor\Security\RequirePost;
use PHPCensor\Store\SecretStore;
use PHPCensor\WebController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class SecretController extends WebController
{
    public string $layoutName = 'layout';

    protected SecretStore $secretStore;

    #[Override]
    public function init(): void
    {
        parent::init();

        $this->secretStore = $this->storeRegistry->get('Secret');
    }

    public function index(): void
    {
        $this->requireAdmin();

        $secrets = [];
        $secretList = $this->secretStore->getWhere([], 100, 0, ['name' => 'ASC']);

        foreach ($secretList['items'] as $secret) {
            $thisSecret = [
                'name' => $secret->getName(),
                'id' => $secret->getId(),
            ];
            $secrets[] = $thisSecret;
        }

        $this->layout->title = Lang::get('secrets');
        $this->view->secrets = $secrets;
        $this->view->user = $this->getUser();
    }

    /**
     * @return Response
     *
     * @throws InvalidArgumentException
     * @throws RuntimeException
     * @throws HttpException
     * @throws NotFoundException
     */
    public function edit(?int $secretId = null)
    {
        $this->requireAdmin();

        if (null !== $secretId) {
            $secret = $this->secretStore->getById($secretId);

            if (empty($secret)) {
                throw new NotFoundException(Lang::get('secret_x_not_found', $secretId));
            }
        } else {
            $secret = new Secret($this->storeRegistry);
        }

        if ('POST' === $this->request->getMethod()) {
            $secret->setName($this->getParam('name'));
            $secret->setValue($this->getParam('value'));
            if (null === $secretId) {
                /** @var User $user */
                $user = $this->getUser();

                $secret->setCreateDate(new DateTime());
                $secret->setUserId($user->getId());
            }

            $this->secretStore->save($secret);

            return new RedirectResponse(APP_URL . 'secret');
        }

        $form = new Form();

        $form->setMethod('POST');
        $form->setAction(APP_URL . 'secret/edit' . (null !== $secretId ? '/' . $secretId : ''));

        $form->addField(new Csrf($this->csrfTokenManager));

        $field = Form\Element\Text::create('name', Lang::get('secret_name'), true);
        $field
            ->setClass('form-control')
            ->setContainerClass('form-group')
            ->setPattern(Secret::SECRET_NAME_PATTERN)
            ->setValue($secret->getName())
        ;
        $form->addField($field);

        $field = Form\Element\TextArea::create('value', Lang::get('secret_value'), true);
        $field
            ->setClass('form-control')
            ->setContainerClass('form-group')
            ->setRows(8)
            ->setValue($secret->getValue())
        ;
        $form->addField($field);

        $submit = new Form\Element\Submit();
        $submit->setClass('btn btn-success');
        $submit->setValue(Lang::get('secret_save'));
        $form->addField($submit);

        $this->view->form = $form;
    }

    /**
     * @throws Exception
     * @throws InvalidArgumentException
     * @throws HttpException
     */
    #[RequirePost]
    public function delete(int $secretId): Response
    {
        $this->requireAdmin();

        $group = $this->secretStore->getById($secretId);

        $this->secretStore->delete($group);

        return new RedirectResponse(APP_URL . 'secret');
    }
}
