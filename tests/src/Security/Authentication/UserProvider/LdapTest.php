<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\UserProvider;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\UserProvider\Ldap;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use TypeError;

/**
 * @internal
 */
#[CoversNothing]
class LdapTest extends TestCase
{
    private StoreRegistry $storeRegistry;

    #[Override]
    protected function setUp(): void
    {
        $configuration = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;
    }

    /**
     * A host that is not a string makes the very first ldap_* call (ldap_connect) throw a TypeError:
     * it proves whether the LDAP code is reached at all, without any LDAP server.
     */
    private function provider(): Ldap
    {
        return new Ldap($this->storeRegistry, 'ldap', [
            'type' => 'ldap',
            'data' => ['host' => ['probe'], 'base_dn' => 'dc=example,dc=com'],
        ]);
    }

    private function user(): User
    {
        $user = new User($this->storeRegistry);
        $user->setEmail('jane@example.com');

        return $user;
    }

    public function testEmptyPasswordIsRefusedBeforeAnyLdapCall(): void
    {
        // An empty password is an unauthenticated LDAP bind, which most servers accept.
        $this->assertFalse($this->provider()->verifyPassword($this->user(), ''));
    }

    #[RequiresPhpExtension('ldap')]
    public function testNonEmptyPasswordReachesLdap(): void
    {
        $this->expectException(TypeError::class);

        $this->provider()->verifyPassword($this->user(), 'secret');
    }
}
