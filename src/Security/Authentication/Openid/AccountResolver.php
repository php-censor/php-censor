<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication\Openid;

use Closure;
use DateTime;
use PHPCensor\Model\User;
use PHPCensor\Service\UserService;
use PHPCensor\Store\UserIdentityStore;
use PHPCensor\Store\UserStore;
use Throwable;
use UnexpectedValueException;

use function array_filter;
use function array_intersect;
use function array_map;
use function array_values;
use function bin2hex;
use function filter_var;
use function in_array;
use function is_array;
use function is_string;
use function mb_strtolower;
use function mb_substr;
use function preg_match;
use function random_bytes;
use function sprintf;
use function strrpos;
use function substr;
use function trim;

/**
 * Account policy: maps validated OpenID Connect claims to a PHP Censor user
 * (known identity, email linking, auto-creation, admin sync).
 */
class AccountResolver
{
    private const int NAME_MAX_LENGTH = 250;

    /**
     * @var array{allowed_groups: list<string>, allowed_domains: list<string>, admin_groups: list<string>, groups_claim: string, link_existing_users: bool, trust_email: bool}
     */
    private array $options;

    /**
     * @param array<string, mixed>   $options
     * @param Closure(?string): bool $isPasswordProviderKey True for `internal`, an empty key or a configured password provider key
     */
    public function __construct(
        private readonly UserStore $users,
        private readonly UserIdentityStore $identities,
        private readonly UserService $userService,
        private readonly string $providerKey,
        array $options,
        private readonly Closure $isPasswordProviderKey,
    ) {
        $this->options = [
            'allowed_groups' => self::stringList($options['allowed_groups'] ?? []),
            'allowed_domains' => array_map(mb_strtolower(...), self::stringList($options['allowed_domains'] ?? [])),
            'admin_groups' => self::stringList($options['admin_groups'] ?? []),
            'groups_claim' => is_string($options['groups_claim'] ?? null) && '' !== $options['groups_claim'] ? $options['groups_claim'] : 'groups',
            'link_existing_users' => true === ($options['link_existing_users'] ?? false),
            'trust_email' => true === ($options['trust_email'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $claims Validated and merged claims (ID token + userinfo)
     *
     * @throws AccessDeniedException
     */
    public function resolve(array $claims, string $issuer): User
    {
        $subject = $claims['sub'] ?? null;
        if (!is_string($subject) || '' === $subject) {
            throw new AccessDeniedException('openid_error_not_allowed', $this->reason('missing subject', $issuer));
        }

        $email = $claims['email'] ?? null;
        if (!is_string($email) || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new AccessDeniedException('openid_error_no_email', $this->reason('no email', $issuer, $subject));
        }

        $emailVerified = $this->options['trust_email'] || true === ($claims['email_verified'] ?? null);
        $groups = $this->groups($claims);

        if ([] !== $this->options['allowed_domains']) {
            if (!$emailVerified) {
                throw new AccessDeniedException('openid_error_email_not_verified', $this->reason('email not verified (domain filter)', $issuer, $subject));
            }

            $domain = mb_strtolower(substr($email, (int) strrpos($email, '@') + 1));
            if (!in_array($domain, $this->options['allowed_domains'], true)) {
                throw new AccessDeniedException('openid_error_not_allowed', $this->reason('domain not allowed', $issuer, $subject));
            }
        }

        if ([] !== $this->options['allowed_groups'] && [] === array_intersect($groups, $this->options['allowed_groups'])) {
            throw new AccessDeniedException('openid_error_not_allowed', $this->reason('no allowed group', $issuer, $subject));
        }

        $identity = $this->identities->getByIssuerAndSubject($issuer, $subject);
        if (null !== $identity) {
            $user = null !== $identity->getUserId() ? $this->users->getById($identity->getUserId()) : null;
            if (!$user instanceof User) {
                throw new AccessDeniedException('openid_error_not_allowed', $this->reason('identity without user', $issuer, $subject));
            }

            $identity->setLastLoginDate(new DateTime());
            $this->identities->save($identity);

            $this->syncAdmin($user, $groups);

            return $user;
        }

        try {
            $existing = $this->users->getByEmailCaseInsensitive($email);
        } catch (UnexpectedValueException) {
            throw new AccessDeniedException('openid_error_account_exists', $this->reason('ambiguous email', $issuer, $subject));
        }

        if (null !== $existing) {
            // A genuine orphan is never admin (created with is_admin false, admin sync not yet run).
            if ($emailVerified
                && !$existing->getIsAdmin()
                && $existing->getProviderKey() === $this->providerKey
                && null !== $existing->getId()
                && !$this->identities->hasAnyForUser($existing->getId())
            ) {
                // Orphan left by a creation whose identity insert failed: adopt it.
                $this->createIdentity($existing, $issuer, $subject);
                $this->syncAdmin($existing, $groups);

                return $existing;
            }

            return $this->link($existing, $emailVerified, $issuer, $subject);
        }

        if (!$emailVerified) {
            throw new AccessDeniedException('openid_error_email_not_verified', $this->reason('email not verified (creation)', $issuer, $subject));
        }

        $user = $this->createUser($claims, $email, $issuer, $subject);
        $this->syncAdmin($user, $groups);

        return $user;
    }

    private function link(User $existing, bool $emailVerified, string $issuer, string $subject): User
    {
        if (!$this->options['link_existing_users']) {
            throw new AccessDeniedException('openid_error_account_exists', $this->reason('linking disabled', $issuer, $subject));
        }

        if (!$emailVerified) {
            throw new AccessDeniedException('openid_error_email_not_verified', $this->reason('email not verified (linking)', $issuer, $subject));
        }

        $existingKey = $existing->getProviderKey();
        if ($existing->getIsAdmin()
            || $existingKey === $this->providerKey
            || null === $existing->getId()
            || !($this->isPasswordProviderKey)($existingKey)
        ) {
            throw new AccessDeniedException('openid_error_account_exists', $this->reason('account not linkable', $issuer, $subject));
        }

        $this->createIdentity($existing, $issuer, $subject);

        return $existing;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function createUser(array $claims, string $email, string $issuer, string $subject): User
    {
        $name = '';
        foreach (['preferred_username', 'name'] as $claim) {
            if (is_string($claims[$claim] ?? null) && '' !== trim($claims[$claim])) {
                $name = trim($claims[$claim]);

                break;
            }
        }
        if ('' === $name) {
            $name = substr($email, 0, (int) strrpos($email, '@'));
        }
        // Characters outside the BMP (emoji) do not fit a 3-byte utf8 column; invalid UTF-8 never fits.
        $unstorable = 1 !== preg_match('//u', $name) || 1 === preg_match('/[\x{10000}-\x{10FFFF}]/u', $name);
        $name = $unstorable ? '' : mb_substr($name, 0, self::NAME_MAX_LENGTH);

        if ('' === $name || null !== $this->users->getByEmailOrName($name)) {
            // Do not shadow another user's login: use the email as name.
            $name = $email;

            if (null !== $this->users->getByEmailOrName($name)) {
                throw new AccessDeniedException('openid_error_account_exists', $this->reason('name collision', $issuer, $subject));
            }
        }

        $user = $this->userService->createUser(
            $name,
            $email,
            $this->providerKey,
            [],
            bin2hex(random_bytes(32)),
            false,
        );

        if (!$user instanceof User || null === $user->getId()) {
            throw new OpenidException($this->reason('user creation failed', $issuer, $subject));
        }

        try {
            $this->createIdentity($user, $issuer, $subject);
        } catch (Throwable $e) {
            $this->users->delete($user);

            throw $e;
        }

        return $user;
    }

    private function createIdentity(User $user, string $issuer, string $subject): void
    {
        $identity = $this->identities->newIdentity();
        $identity->setUserId($user->getId());
        $identity->setIssuer($issuer);
        $identity->setSubject($subject);
        $identity->setCreateDate(new DateTime());
        $identity->setLastLoginDate(new DateTime());

        $this->identities->save($identity);
    }

    /**
     * @param list<string> $groups
     */
    private function syncAdmin(User $user, array $groups): void
    {
        // Linked local accounts (password provider key) keep their admin flag; accounts created by any OpenID Connect
        // entry, even under an old (renamed) key, follow admin_groups.
        if ([] === $this->options['admin_groups'] || ($this->isPasswordProviderKey)($user->getProviderKey())) {
            return;
        }

        $isAdmin = [] !== array_intersect($groups, $this->options['admin_groups']);
        if ($user->getIsAdmin() !== $isAdmin) {
            $user->setIsAdmin($isAdmin);
            $this->users->save($user);
        }
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return list<string>
     */
    private function groups(array $claims): array
    {
        $value = $claims[$this->options['groups_claim']] ?? [];
        if (is_string($value)) {
            $value = [$value];
        }

        return is_array($value) ? self::stringList($value) : [];
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(...)));
    }

    private function reason(string $reason, string $issuer, string $subject = ''): string
    {
        return sprintf('provider=%s reason=%s iss=%s sub=%s', $this->providerKey, $reason, $issuer, $subject);
    }
}
