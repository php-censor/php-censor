<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication\UserProvider;

use Override;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\LoginPasswordProviderInterface;

use function password_verify;

/**
 * @author Adirelle <adirelle@gmail.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Internal extends AbstractProvider implements LoginPasswordProviderInterface
{
    #[Override]
    public function verifyPassword(User $user, string $password): bool
    {
        return password_verify($password, $user->getHash());
    }

    #[Override]
    public function checkRequirements(): void
    {
        // Always fine
    }

    #[Override]
    public function provisionUser(?string $identifier): ?User
    {
        return null;
    }
}
