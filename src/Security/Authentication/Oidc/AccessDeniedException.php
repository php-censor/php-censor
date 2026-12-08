<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication\Oidc;

/**
 * Policy refusal: carries a language key for the user and a reason for the logs.
 *
 * @package    PHP Censor
 * @subpackage Application
 */
class AccessDeniedException extends OidcException
{
    public function __construct(private readonly string $langKey, string $logReason = '')
    {
        parent::__construct('' !== $logReason ? $logReason : $langKey);
    }

    public function getLangKey(): string
    {
        return $this->langKey;
    }
}
