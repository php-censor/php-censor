<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication\Openid;

/**
 * Policy refusal: carries a language key for the user and a reason for the logs.
 */
class AccessDeniedException extends OpenidException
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
