<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Environment;

use Override;
use PHPCensor\Environment\EnvResolutionException;
use PHPCensor\Environment\EnvVarResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * @internal
 */
#[CoversClass(EnvVarResolver::class)]
final class EnvVarResolverTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $serverBackup = [];

    /** @var array<string, mixed> */
    private array $envBackup = [];

    private EnvVarResolver $resolver;

    #[Override]
    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->envBackup = $_ENV;
        $this->resolver = new EnvVarResolver();
    }

    #[Override]
    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        $_ENV = $this->envBackup;
    }

    public function testResolveValuesWithoutPlaceholders(): void
    {
        $configuration = [
            'string' => 'plain value',
            'integer' => 10,
            'float' => 1.5,
            'bool' => true,
            'null' => null,
            'nested' => [
                'key' => 'another % literal',
            ],
        ];

        $this->assertSame($configuration, $this->resolver->resolve($configuration));
    }

    public function testResolveStringPlaceholder(): void
    {
        $this->setEnvVariable('DB_HOST', 'db.internal');

        $resolved = $this->resolver->resolve(['host' => '%env(DB_HOST)%']);

        $this->assertSame(['host' => 'db.internal'], $resolved);
    }

    public function testResolvePlaceholderInsideString(): void
    {
        $this->setEnvVariable('DB_NAME', 'php_censor');

        $resolved = $this->resolver->resolve(['dsn' => 'mysql:host=localhost;dbname=%env(DB_NAME)%']);

        $this->assertSame(['dsn' => 'mysql:host=localhost;dbname=php_censor'], $resolved);
    }

    public function testResolveMultiplePlaceholdersInsideString(): void
    {
        $this->setEnvVariable('HOST', 'localhost');
        $this->setEnvVariable('PORT', '3306');

        $resolved = $this->resolver->resolve(['url' => '%env(HOST)%:%env(PORT)%']);

        $this->assertSame(['url' => 'localhost:3306'], $resolved);
    }

    public function testResolvePlaceholdersInNestedArrays(): void
    {
        $this->setEnvVariable('DB_PASSWORD', 'secret');

        $resolved = $this->resolver->resolve([
            'database' => [
                'servers' => [
                    ['password' => '%env(DB_PASSWORD)%'],
                ],
            ],
        ]);

        $this->assertSame([
            'database' => [
                'servers' => [
                    ['password' => 'secret'],
                ],
            ],
        ], $resolved);
    }

    /**
     * @param array<array-key, mixed>|bool|float|int|string|null $expected
     */
    #[DataProvider('provideResolvePlaceholdersWithPrefixesCases')]
    public function testResolvePlaceholdersWithPrefixes(string $placeholder, mixed $expected): void
    {
        $resolved = $this->resolver->resolve(['value' => $placeholder]);

        $this->assertSame(['value' => $expected], $resolved);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function provideResolvePlaceholdersWithPrefixesCases(): iterable
    {
        return [
            'int' => ['%env(int:TEST_INT)%', 5432],
            'float' => ['%env(float:TEST_FLOAT)%', 1.5],
            'bool-true' => ['%env(bool:TEST_TRUE)%', true],
            'bool-false' => ['%env(bool:TEST_FALSE)%', false],
            'string' => ['%env(string:TEST_INT)%', '5432'],
            'json' => ['%env(json:TEST_JSON)%', ['a' => 1, 'b' => [2, 3]]],
            'csv' => ['%env(csv:TEST_CSV)%', ['one', ' two']],
            'base64' => ['%env(base64:TEST_BASE64)%', 'decoded value'],
            'trim' => ['%env(trim:TEST_TRIMMED)%', 'spaced'],
            'urlencode' => ['%env(urlencode:TEST_SLASH)%', 'a%20b'],
            'not' => ['%env(not:TEST_TRUE)%', false],
            'defined-yes' => ['%env(defined:TEST_INT)%', true],
            'defined-no' => ['%env(defined:TEST_MISSING_DEFINITION)%', false],
            'key' => ['%env(key:sub:json:TEST_JSON_MAP)%', 'nested'],
            'combined' => ['%env(base64:trim:TEST_BASE64_SPACED)%', 'decoded'],
        ];
    }

    #[Override]
    public static function setUpBeforeClass(): void
    {
        self::setStaticEnvVariables([
            'TEST_INT' => '5432',
            'TEST_FLOAT' => '1.5',
            'TEST_TRUE' => 'true',
            'TEST_FALSE' => 'false',
            'TEST_JSON' => '{"a":1,"b":[2,3]}',
            'TEST_JSON_MAP' => '{"sub":"nested"}',
            'TEST_CSV' => 'one, two',
            'TEST_BASE64' => 'ZGVjb2RlZCB2YWx1ZQ==',
            'TEST_BASE64_SPACED' => ' ZGVjb2RlZA== ',
            'TEST_TRIMMED' => '  spaced  ',
            'TEST_SLASH' => 'a b',
        ]);
    }

    public function testResolveBoolPlaceholderInsideString(): void
    {
        $this->setEnvVariable('TEST_TRUE', 'true');
        $this->setEnvVariable('TEST_FALSE', 'false');

        $resolved = $this->resolver->resolve([
            'enabled' => 'flag=%env(bool:TEST_TRUE)%',
            'disabled' => 'flag=%env(bool:TEST_FALSE)%',
        ]);

        $this->assertSame(['enabled' => 'flag=1', 'disabled' => 'flag=0'], $resolved);
    }

    public function testResolveArrayPlaceholderInsideStringThrowsException(): void
    {
        $this->setEnvVariable('TEST_JSON', '{"a":1}');

        $this->expectException(EnvResolutionException::class);

        $this->resolver->resolve(['value' => 'prefix-%env(json:TEST_JSON)%']);
    }

    public function testResolveMissingVariableThrowsException(): void
    {
        $this->expectException(EnvNotFoundException::class);

        $this->resolver->resolve(['value' => '%env(TEST_DEFINITELY_MISSING)%']);
    }

    public function testResolveUnknownPrefixThrowsException(): void
    {
        $this->expectException(EnvResolutionException::class);

        $this->resolver->resolve(['value' => '%env(unknown_prefix:TEST_INT)%']);
    }

    public function testResolveEmptyVariableNameThrowsException(): void
    {
        $this->expectException(EnvResolutionException::class);

        $this->resolver->resolve(['value' => '%env(int:)%']);
    }

    /**
     * @param array<array-key, mixed>|bool|float|int|string|null $expected
     */
    #[DataProvider('provideResolveDefaultPrefixCases')]
    public function testResolveDefaultPrefix(string $placeholder, mixed $expected): void
    {
        $this->setEnvVariable('TEST_SET_VAR', 'actual');

        $resolved = $this->resolver->resolve(['value' => $placeholder]);

        $this->assertSame(['value' => $expected], $resolved);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function provideResolveDefaultPrefixCases(): iterable
    {
        return [
            'fallback used' => ['%env(default:localhost:TEST_MISSING_DEFAULT)%', 'localhost'],
            'fallback not used' => ['%env(default:localhost:TEST_SET_VAR)%', 'actual'],
            'empty fallback null' => ['%env(default::TEST_MISSING_DEFAULT)%', null],
            'numeric fallback' => ['%env(int:default:10:TEST_MISSING_DEFAULT)%', 10],
            'bool fallback' => ['%env(default:true:TEST_MISSING_DEFAULT)%', true],
            'null fallback' => ['%env(default:null:TEST_MISSING_DEFAULT)%', null],
        ];
    }

    public function testResolveInvalidDefaultPrefixThrowsException(): void
    {
        $this->expectException(EnvResolutionException::class);

        $this->resolver->resolve(['value' => '%env(default:)%']);
    }

    public function testResolveNestedPlaceholder(): void
    {
        $this->setEnvVariable('TOKEN_ENV_NAME', 'TEST_TOKEN');
        $this->setEnvVariable('TEST_TOKEN', 'secret-token');

        $resolved = $this->resolver->resolve(['token' => '%env(%env(TOKEN_ENV_NAME)%)%']);

        $this->assertSame(['token' => 'secret-token'], $resolved);
    }

    public function testResolveFilePrefix(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'php-censor-env-');
        $this->assertIsString($file);
        file_put_contents($file, "file contents\n");

        try {
            $this->setEnvVariable('TEST_SECRET_FILE', $file);

            $resolved = $this->resolver->resolve(['secret' => '%env(file:TEST_SECRET_FILE)%']);

            $this->assertSame(['secret' => "file contents\n"], $resolved);
        } finally {
            unlink($file);
        }
    }

    public function testResolveEnumPrefix(): void
    {
        $this->setEnvVariable('TEST_ENUM_VALUE', 'beta');

        $resolved = $this->resolver->resolve([
            'value' => '%env(enum:' . TestEnvEnum::class . ':TEST_ENUM_VALUE)%',
        ]);

        $this->assertSame(['value' => TestEnvEnum::Beta], $resolved);
    }

    private function setEnvVariable(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    /**
     * @param array<string, string> $variables
     */
    private static function setStaticEnvVariables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }
}

enum TestEnvEnum: string
{
    case Alpha = 'alpha';
    case Beta = 'beta';
}
