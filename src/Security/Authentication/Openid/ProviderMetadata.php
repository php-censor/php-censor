<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication\Openid;

/**
 * @package    PHP Censor
 * @subpackage Application
 */
final readonly class ProviderMetadata
{
    /**
     * Hosts for which plain http is tolerated (local development IdP).
     */
    public const array LOCAL_HOSTS = ['localhost', '127.0.0.1'];

    /**
     * @param string[] $tokenEndpointAuthMethods
     */
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public string $jwksUri,
        public ?string $userinfoEndpoint = null,
        public array $tokenEndpointAuthMethods = [],
    ) {
    }

    /**
     * True for an absolute https URL with a host; http is allowed only for localhost and 127.0.0.1.
     */
    public static function isSecureUrl(string $url): bool
    {
        $parts = \parse_url($url);
        if (!\is_array($parts)) {
            return false;
        }

        $scheme = \strtolower($parts['scheme'] ?? '');
        $host   = \strtolower($parts['host'] ?? '');
        if ('' === $host) {
            return false;
        }

        return 'https' === $scheme || ('http' === $scheme && \in_array($host, self::LOCAL_HOSTS, true));
    }

    /**
     * @param array<array-key, mixed> $doc
     *
     * @throws OpenidException
     */
    public static function fromArray(array $doc): self
    {
        if (!isset($doc['issuer']) || !\is_string($doc['issuer']) || '' === $doc['issuer']) {
            throw new OpenidException('Discovery document: "issuer" is missing or invalid.');
        }

        $userinfo = null;
        if (isset($doc['userinfo_endpoint']) && '' !== $doc['userinfo_endpoint']) {
            // Optional, but rejected rather than ignored when present and unsafe (fail closed).
            $userinfo = self::endpoint($doc, 'userinfo_endpoint');
        }

        $methods = [];
        $advertised = $doc['token_endpoint_auth_methods_supported'] ?? [];
        if (\is_array($advertised)) {
            foreach ($advertised as $method) {
                if (\is_string($method)) {
                    $methods[] = $method;
                }
            }
        }

        return new self(
            $doc['issuer'],
            self::endpoint($doc, 'authorization_endpoint'),
            self::endpoint($doc, 'token_endpoint'),
            self::endpoint($doc, 'jwks_uri'),
            $userinfo,
            $methods,
        );
    }

    /**
     * @param array<array-key, mixed> $doc
     *
     * @throws OpenidException
     */
    private static function endpoint(array $doc, string $field): string
    {
        $url = $doc[$field] ?? null;
        if (!\is_string($url) || '' === $url) {
            throw new OpenidException(\sprintf('Discovery document: "%s" is missing or invalid.', $field));
        }
        if (!self::isSecureUrl($url)) {
            throw new OpenidException(\sprintf(
                'Discovery document: "%s" must be an absolute https URL (http is only allowed for localhost).',
                $field
            ));
        }

        /**
         * Only absolute https URLs (or http on localhost) reach this point, served by the configured issuer whose
         * discovery document is trusted: safe as a redirect target (authorization endpoint, whose path and query
         * belong to the IdP) and as an HTTP request target.
         *
         * @psalm-taint-escape redirect
         * @psalm-taint-escape url_path
         * @psalm-taint-escape url_component
         * @psalm-taint-escape ssrf
         */
        $safeUrl = $url;

        return $safeUrl;
    }
}
