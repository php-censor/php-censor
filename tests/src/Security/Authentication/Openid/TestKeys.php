<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\Openid;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\Algorithm\PS256;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;

use function array_filter;
use function array_merge;
use function base64_encode;
use function json_encode;
use function rtrim;
use function str_starts_with;
use function strtr;

/**
 * Test-only key material and token signing helpers.
 */
final class TestKeys
{
    /**
     * @var array<string, JWK>
     */
    private static array $keys = [];

    private static function key(string $kid): JWK
    {
        self::$keys[$kid] ??= str_starts_with($kid, 'ec')
            ? JWKFactory::createECKey('P-256', ['kid' => $kid, 'use' => 'sig', 'alg' => 'ES256'])
            : JWKFactory::createRSAKey(2048, ['kid' => $kid, 'use' => 'sig', 'alg' => 'RS256']);

        return self::$keys[$kid];
    }

    /**
     * Private key without its "alg" restriction, so tokens can be signed with any algorithm
     * (the published public key keeps its declared alg).
     */
    private static function signingKey(string $kid): JWK
    {
        $values = self::key($kid)->all();
        unset($values['alg']);

        return new JWK($values);
    }

    /**
     * @param string[] $kids
     *
     * @return array{keys: array<int, array<string, mixed>>}
     */
    public static function publicJwks(array $kids = ['rsa1'], bool $withoutAlg = false): array
    {
        $keys = [];
        foreach ($kids as $kid) {
            $values = self::key($kid)->toPublic()->all();
            if ($withoutAlg) {
                unset($values['alg']);
            }
            $keys[] = $values;
        }

        return ['keys' => $keys];
    }

    /**
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $extraHeader A null value removes the header (e.g. ['kid' => null])
     */
    public static function sign(array $claims, string $kid = 'rsa1', string $alg = 'RS256', array $extraHeader = []): string
    {
        $builder = new JWSBuilder(new AlgorithmManager([new RS256(), new ES256(), new PS256()]));
        $jws = $builder
            ->create()
            ->withPayload(json_encode($claims, \JSON_THROW_ON_ERROR))
            ->addSignature(self::signingKey($kid), array_filter(
                array_merge(['alg' => $alg, 'kid' => $kid], $extraHeader),
                static fn (mixed $value): bool => null !== $value
            ))
            ->build()
        ;

        return new CompactSerializer()->serialize($jws, 0);
    }

    /**
     * HS256 token signed with a shared secret (must be rejected by the client).
     *
     * @param array<string, mixed> $claims
     */
    public static function signHmac(array $claims, string $secret): string
    {
        $builder = new JWSBuilder(new AlgorithmManager([new HS256()]));
        $jws = $builder
            ->create()
            ->withPayload(json_encode($claims, \JSON_THROW_ON_ERROR))
            ->addSignature(JWKFactory::createFromSecret($secret), ['alg' => 'HS256'])
            ->build()
        ;

        return new CompactSerializer()->serialize($jws, 0);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public static function unsignedToken(array $claims): string
    {
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return $encode('{"alg":"none"}')
            . '.' . $encode(json_encode($claims, \JSON_THROW_ON_ERROR))
            . '.';
    }
}
