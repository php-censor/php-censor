<?php

declare(strict_types=1);

namespace PHPCensor\Helper;

use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Exception\SshKeygenUnavailableException;
use Symfony\Component\Filesystem\Filesystem;

use function array_map;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function chmod;
use function count;
use function escapeshellarg;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function gethostname;
use function hash;
use function in_array;
use function is_resource;
use function mkdir;
use function preg_replace;
use function preg_split;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_replace;
use function stream_get_contents;
use function strtr;
use function sys_get_temp_dir;
use function trim;

/**
 * Helper class for dealing with SSH keys.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class SshKey
{
    public const string TYPE_ED25519 = 'ed25519';
    public const string TYPE_RSA = 'rsa';

    public const string DEFAULT_TYPE = self::TYPE_ED25519;
    public const int DEFAULT_RSA_STRENGTH = 3072;
    public const string DEFAULT_COMMENT = '%PROJECT_TITLE%@php-censor';

    /**
     * @param string|null $temporaryDirectory where the key files are written while ssh-keygen runs (default: the
     *                                        system temporary directory)
     */
    public function __construct(
        protected ConfigurationInterface $configuration,
        protected ?string $temporaryDirectory = null,
    ) {
    }

    /**
     * Uses ssh-keygen to generate a new key pair (type, RSA strength and comment from the "php-censor.ssh" config).
     *
     * @param array<string, string> $variables Values of the comment variables, e.g. ['%PROJECT_TITLE%' => 'My project'].
     *
     * @return array{ssh_private_key: string, ssh_public_key: string}
     *
     * @throws SshKeygenUnavailableException when ssh-keygen cannot run on this host
     * @throws RuntimeException              when the config is invalid or ssh-keygen fails
     */
    public function generate(array $variables = []): array
    {
        $type = (string) $this->configuration->get('php-censor.ssh.type', self::DEFAULT_TYPE);
        if (!in_array($type, [self::TYPE_ED25519, self::TYPE_RSA], true)) {
            throw new RuntimeException(sprintf('Invalid SSH key type "%s" (php-censor.ssh.type): expected "%s" or "%s".', $type, self::TYPE_ED25519, self::TYPE_RSA));
        }

        $command = 'ssh-keygen -q -t ' . $type;
        if (self::TYPE_RSA === $type) {
            $command .= ' -b ' . (int) $this->configuration->get('php-censor.ssh.strength', self::DEFAULT_RSA_STRENGTH);
        }

        $comment = $this->getComment($variables);

        return $this->withTemporaryDirectory(function (string $directory) use ($command, $comment): array {
            $keyFile = $directory . '/id';

            $this->runSshKeygen(sprintf(
                '%s -N "" -C %s -f %s',
                $command,
                escapeshellarg($comment),
                escapeshellarg($keyFile)
            ));

            $privateKey = @file_get_contents($keyFile);
            $publicKey = @file_get_contents($keyFile . '.pub');
            if (!$privateKey || !$publicKey) {
                throw new RuntimeException('ssh-keygen did not write the SSH key pair.');
            }

            return [
                'ssh_private_key' => self::normalizePrivateKey($privateKey),
                'ssh_public_key' => trim($publicKey),
            ];
        });
    }

    /**
     * Comment of the generated keys, with its variables replaced.
     *
     * The values have no whitespace ("My project" gives "My-project", as in "My-project@php-censor"), and the comment no
     * control character: either would break the "user@host"-like name or the public key line.
     *
     * @param array<string, string> $variables values of the comment variables; %HOSTNAME% (the host generating the
     *                                         key) is provided
     */
    public function getComment(array $variables = []): string
    {
        $variables = array_map(
            static fn (string $value): string => trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', '-', $value), '-'),
            $variables + ['%HOSTNAME%' => (string) gethostname()]
        );

        $comment = strtr((string) $this->configuration->get('php-censor.ssh.comment', self::DEFAULT_COMMENT), $variables);

        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $comment)));
    }

    /**
     * Derives the public key from a private key, so that the stored public key always matches the private key.
     *
     * @throws SshKeygenUnavailableException when ssh-keygen cannot run on this host: the key could not be checked
     * @throws RuntimeException              when ssh-keygen rejected the key (invalid, or protected by a passphrase)
     */
    public function getPublicKey(string $privateKey): string
    {
        $privateKey = self::normalizePrivateKey($privateKey);
        if ('' === $privateKey) {
            throw new RuntimeException('The SSH private key is empty.');
        }

        return $this->withTemporaryDirectory(function (string $directory) use ($privateKey): string {
            $keyFile = $directory . '/id';

            if (false === @file_put_contents($keyFile, $privateKey) || !@chmod($keyFile, 0o600)) {
                throw new SshKeygenUnavailableException(sprintf('Unable to write the key file "%s".', $keyFile));
            }

            // -P "": fail instead of asking for a passphrase.
            $publicKey = trim($this->runSshKeygen(sprintf('ssh-keygen -y -P "" -f %s', escapeshellarg($keyFile))));
            if ('' === $publicKey) {
                throw new RuntimeException('ssh-keygen did not return the public key.');
            }

            return $publicKey;
        });
    }

    /**
     * SHA256 fingerprint of a public key, as displayed by ssh-keygen -l and by the deploy keys pages of GitHub/GitLab.
     */
    public static function getFingerprint(?string $publicKey): ?string
    {
        $parts = preg_split('/\s+/', trim((string) $publicKey));
        if (!$parts || count($parts) < 2) {
            return null;
        }

        $blob = base64_decode($parts[1], true);
        if (!$blob) {
            return null;
        }

        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    /**
     * OpenSSH rejects a private key with CRLF line endings or without a trailing newline ("invalid format").
     */
    public static function normalizePrivateKey(?string $privateKey): string
    {
        $privateKey = trim(str_replace("\r", '', (string) $privateKey));

        return '' === $privateKey ? '' : $privateKey . "\n";
    }

    /**
     * @template T
     *
     * @param callable(string): T $callback
     *
     * @return T
     */
    private function withTemporaryDirectory(callable $callback): mixed
    {
        $root = $this->temporaryDirectory ?? sys_get_temp_dir();
        $directory = rtrim($root, '/') . '/php-censor-ssh-' . bin2hex(random_bytes(8));
        if (!@mkdir($directory, 0o700)) {
            throw new SshKeygenUnavailableException(sprintf('Unable to create the temporary directory "%s".', $directory));
        }

        try {
            return $callback($directory);
        } finally {
            new Filesystem()->remove($directory);
        }
    }

    /**
     * Runs ssh-keygen and returns its standard output (its error output is only used in the exception message).
     *
     * @throws SshKeygenUnavailableException when ssh-keygen cannot run, or fails without loading the key
     * @throws RuntimeException              When ssh-keygen could not load the key ("Load key ...").
     */
    private function runSshKeygen(string $command): string
    {
        if (!function_exists('proc_open')) {
            throw new SshKeygenUnavailableException('Unable to run ssh-keygen: proc_open() is disabled.');
        }

        // stdin is a pipe closed at once (no prompt can block); not /dev/null, which open_basedir may forbid.
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new SshKeygenUnavailableException('Unable to run ssh-keygen (proc_open() failed).');
        }

        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        if (0 === $exitCode) {
            return $output;
        }

        $message = sprintf('ssh-keygen failed (exit code %d): %s', $exitCode, $errors);

        // ssh-keygen reports a key it cannot use as 'Load key "<file>": <reason>' ("load failed" before OpenSSH 7.3);
        // any other failure (127: not installed, -1, a host issue...) says nothing about the key.
        if (str_contains($errors, 'Load key') || str_contains($errors, 'load failed')) {
            throw new RuntimeException($message);
        }

        throw new SshKeygenUnavailableException($message);
    }
}
