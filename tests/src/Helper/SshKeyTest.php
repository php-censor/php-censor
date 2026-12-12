<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Helper;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Configuration;
use PHPCensor\Exception\SshKeygenUnavailableException;
use PHPCensor\Helper\SshKey;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function bin2hex;
use function chmod;
use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function gethostname;
use function glob;
use function implode;
use function is_dir;
use function mkdir;
use function preg_replace;
use function putenv;
use function random_bytes;
use function realpath;
use function rmdir;
use function shell_exec;
use function sprintf;
use function str_replace;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function var_export;

/**
 * @internal
 */
#[CoversNothing]
class SshKeyTest extends TestCase
{
    /**
     * Temporary directory of this test only, so that other processes creating keys do not disturb the assertions.
     */
    private string $temporaryDirectory;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        exec('command -v ssh-keygen', $output, $exitCode);
        if (0 !== $exitCode) {
            $this->markTestSkipped('ssh-keygen is not available.');
        }

        $this->temporaryDirectory = sys_get_temp_dir() . '/ssh-key-test-' . bin2hex(random_bytes(4));
        mkdir($this->temporaryDirectory, 0o700);
    }

    #[Override]
    protected function tearDown(): void
    {
        if (isset($this->temporaryDirectory) && is_dir($this->temporaryDirectory)) {
            exec('rm -rf ' . escapeshellarg($this->temporaryDirectory));
        }

        parent::tearDown();
    }

    private function createSshKey(array $config = [], ?string $temporaryDirectory = null): SshKey
    {
        $configuration = $this->createStub(ConfigurationInterface::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $config[$key] ?? $default)
        ;

        return new SshKey($configuration, $temporaryDirectory ?? $this->temporaryDirectory);
    }

    /**
     * Runs the callback with a fake ssh-keygen first in the PATH.
     */
    private function withFakeSshKeygen(string $script, callable $callback): void
    {
        $bin = $this->temporaryDirectory . '/bin';
        mkdir($bin, 0o700);
        file_put_contents($bin . '/ssh-keygen', "#!/bin/sh\n" . $script . "\n");
        chmod($bin . '/ssh-keygen', 0o700);

        $path = (string) getenv('PATH');
        putenv('PATH=' . $bin . ':' . $path);

        try {
            $callback();
        } finally {
            putenv('PATH=' . $path);
        }
    }

    /**
     * Type and blob of a public key: whether "ssh-keygen -y" also prints the comment depends on the OpenSSH version.
     */
    private static function keyMaterial(string $publicKey): string
    {
        return implode(' ', array_slice(explode(' ', $publicKey), 0, 2));
    }

    /**
     * @return string[]
     */
    private function getTemporaryDirectories(): array
    {
        return glob($this->temporaryDirectory . '/php-censor-ssh-*') ?: [];
    }

    public function testGenerateEd25519ByDefault(): void
    {
        $sshKey = $this->createSshKey();
        $key = $sshKey->generate(['%PROJECT_TITLE%' => 'my-project']);

        $this->assertStringStartsWith('-----BEGIN OPENSSH PRIVATE KEY-----', $key['ssh_private_key']);
        $this->assertStringEndsWith("-----\n", $key['ssh_private_key']);
        $this->assertStringStartsWith('ssh-ed25519 ', $key['ssh_public_key']);
        $this->assertStringEndsWith(' my-project@php-censor', $key['ssh_public_key']);

        $this->assertSame(self::keyMaterial($key['ssh_public_key']), self::keyMaterial($sshKey->getPublicKey($key['ssh_private_key'])));

        $this->assertSame([], $this->getTemporaryDirectories(), 'The generated key pair must not be left on disk.');
    }

    public function testGenerateRsa(): void
    {
        $key = $this->createSshKey([
            'php-censor.ssh.type' => 'rsa',
            'php-censor.ssh.strength' => '2048',
        ])->generate();

        $this->assertStringStartsWith('ssh-rsa ', $key['ssh_public_key']);
    }

    public function testGenerateRsaIs3072BitsByDefault(): void
    {
        $publicKey = $this->createSshKey(['php-censor.ssh.type' => 'rsa'])->generate()['ssh_public_key'];

        $file = $this->temporaryDirectory . '/id.pub';
        file_put_contents($file, $publicKey . "\n");

        $this->assertStringStartsWith('3072 ', (string) shell_exec(sprintf('ssh-keygen -l -f %s', escapeshellarg($file))));
    }

    public function testGenerateEscapesTheComment(): void
    {
        $key = $this->createSshKey(['php-censor.ssh.comment' => 'ci "server" $HOME; x'])->generate();

        $this->assertStringEndsWith(' ci "server" $HOME; x', $key['ssh_public_key']);
    }

    public function testGenerateWithCommentVariables(): void
    {
        $key = $this->createSshKey()->generate(['%PROJECT_TITLE%' => " My  \"project\"\nwith a newline "]);

        $this->assertStringEndsWith(' My-"project"-with-a-newline@php-censor', $key['ssh_public_key']);
        $this->assertSame(1, substr_count($key['ssh_public_key'] . "\n", "\n"), 'The public key must stay on one line.');
    }

    public function testGetCommentWithHostname(): void
    {
        $comment = $this->createSshKey(['php-censor.ssh.comment' => '%PROJECT_TITLE%@%HOSTNAME%'])
            ->getComment(['%PROJECT_TITLE%' => 'My project'])
        ;

        $this->assertSame('My-project@' . preg_replace('/\s+/', '-', (string) gethostname()), $comment);
    }

    public function testGetCommentWithoutVariableValues(): void
    {
        $this->assertSame('php-censor %PROJECT_TITLE%', $this->createSshKey(['php-censor.ssh.comment' => 'php-censor %PROJECT_TITLE%'])->getComment());
        $this->assertSame('x@php-censor', $this->createSshKey()->getComment(['%PROJECT_TITLE%' => 'x']));
        $this->assertSame('ci for My-project', $this->createSshKey(['php-censor.ssh.comment' => 'ci for %PROJECT_TITLE%'])
            ->getComment(['%PROJECT_TITLE%' => 'My project']), 'Only the variable values lose their whitespace.');
    }

    public function testGenerateWithInvalidType(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid SSH key type "dsa; touch x"');

        $this->createSshKey(['php-censor.ssh.type' => 'dsa; touch x'])->generate();
    }

    public function testGetPublicKeyAcceptsCrlfAndMissingTrailingNewline(): void
    {
        $sshKey = $this->createSshKey();
        $key = $sshKey->generate();

        $pasted = str_replace("\n", "\r\n", trim($key['ssh_private_key']));

        $this->assertSame(self::keyMaterial($key['ssh_public_key']), self::keyMaterial($sshKey->getPublicKey($pasted)));
    }

    public function testGetPublicKeyWithInvalidKey(): void
    {
        try {
            $this->createSshKey()->getPublicKey("not a key\n");
            $this->fail('An invalid private key must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(SshKeygenUnavailableException::class, $e, 'ssh-keygen ran and rejected the key.');
            $this->assertStringContainsString('ssh-keygen failed', $e->getMessage());
        }

        $this->assertSame([], $this->getTemporaryDirectories());
    }

    public function testGetPublicKeyWhenSshKeygenFailsWithoutLoadingTheKey(): void
    {
        // E.g. a container user without a passwd entry: ssh-keygen fails, but says nothing about the key.
        $this->withFakeSshKeygen('echo "No user exists for uid 1001" >&2; exit 255', function (): void {
            $this->expectException(SshKeygenUnavailableException::class);
            $this->expectExceptionMessage('No user exists for uid 1001');

            $this->createSshKey()->getPublicKey("any key\n");
        });
    }

    public function testGetPublicKeyWhenSshKeygenRejectsTheKey(): void
    {
        $this->withFakeSshKeygen('echo "Load key \"$4\": invalid format" >&2; exit 255', function (): void {
            try {
                $this->createSshKey()->getPublicKey("any key\n");
                self::fail('The key must be rejected.');
            } catch (RuntimeException $e) {
                self::assertNotInstanceOf(SshKeygenUnavailableException::class, $e);
                self::assertStringContainsString('invalid format', $e->getMessage());
            }
        });
    }

    public function testGetPublicKeyWithoutWritableTemporaryDirectory(): void
    {
        $this->expectException(SshKeygenUnavailableException::class);

        $this->createSshKey([], $this->temporaryDirectory . '/does-not-exist')->getPublicKey("any key\n");
    }

    public function testGenerateUnderOpenBasedirWithoutDev(): void
    {
        // php-fpm pools often restrict open_basedir to the application and the temporary directory.
        $script = sprintf(
            'require %s; echo \explode(" ", (new %s(new %s(""), %s))->generate()["ssh_public_key"])[0];',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            '\\' . SshKey::class,
            '\\' . Configuration::class,
            var_export($this->temporaryDirectory, true)
        );

        $output = (string) shell_exec(sprintf(
            '%s -d open_basedir=%s -r %s 2>&1',
            escapeshellarg(\PHP_BINARY),
            // realpath(): vendor/ may be a symbolic link, open_basedir checks the resolved paths.
            escapeshellarg(dirname(__DIR__, 3) . ':' . realpath(dirname(__DIR__, 3) . '/vendor') . ':' . $this->temporaryDirectory),
            escapeshellarg($script)
        ));

        $this->assertSame('ssh-ed25519', trim($output));
    }

    public function testGetPublicKeyWithEncryptedKey(): void
    {
        $directory = sys_get_temp_dir() . '/ssh-key-test-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o700);

        try {
            exec(sprintf('ssh-keygen -q -t ed25519 -N secret -f %s', escapeshellarg($directory . '/id')));
            $encryptedKey = (string) file_get_contents($directory . '/id');
        } finally {
            @unlink($directory . '/id');
            @unlink($directory . '/id.pub');
            rmdir($directory);
        }

        $this->expectException(RuntimeException::class);

        $this->createSshKey()->getPublicKey($encryptedKey);
    }

    public function testMissingSshKeygen(): void
    {
        $path = (string) getenv('PATH');
        putenv('PATH=/nonexistent');

        try {
            $this->expectException(SshKeygenUnavailableException::class);

            $this->createSshKey()->getPublicKey("not a key\n");
        } finally {
            putenv('PATH=' . $path);
        }
    }

    public function testGetPublicKeyWithEmptyKey(): void
    {
        $this->expectException(RuntimeException::class);

        $this->createSshKey()->getPublicKey(" \r\n");
    }

    public function testGetFingerprintMatchesSshKeygen(): void
    {
        foreach (['ed25519', 'rsa'] as $type) {
            $publicKey = $this->createSshKey(['php-censor.ssh.type' => $type])->generate()['ssh_public_key'];

            $file = (string) tempnam(sys_get_temp_dir(), 'pub_');
            file_put_contents($file, $publicKey . "\n");
            $expected = explode(' ', (string) shell_exec(sprintf('ssh-keygen -l -E sha256 -f %s', escapeshellarg($file))))[1];
            unlink($file);

            $this->assertSame($expected, SshKey::getFingerprint($publicKey), $type);
        }
    }

    public function testGetFingerprintOfInvalidKey(): void
    {
        $this->assertNull(SshKey::getFingerprint(null));
        $this->assertNull(SshKey::getFingerprint(''));
        $this->assertNull(SshKey::getFingerprint('ssh-ed25519'));
        $this->assertNull(SshKey::getFingerprint('ssh-ed25519 not*base64'));
    }

    public function testNormalizePrivateKey(): void
    {
        $this->assertSame('', SshKey::normalizePrivateKey(null));
        $this->assertSame('', SshKey::normalizePrivateKey(" \r\n "));
        $this->assertSame("a\nb\n", SshKey::normalizePrivateKey("a\r\nb"));
        $this->assertSame("a\nb\n", SshKey::normalizePrivateKey("\na\nb\n\n"));
    }
}
