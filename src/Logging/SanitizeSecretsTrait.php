<?php

declare(strict_types=1);

namespace PHPCensor\Logging;

use PHPCensor\Model\Secret;
use PHPCensor\Store\SecretStore;

use function array_keys;
use function sprintf;
use function str_replace;
use function trim;

/**
 * Replaces secret values with their "%SECRET:name%" placeholders in log messages, so that a secret
 * expanded by a plugin is never written to a log in plain text.
 */
trait SanitizeSecretsTrait
{
    abstract protected function getSecretStore(): ?SecretStore;

    protected function sanitizeSecrets(string $message): string
    {
        $secretStore = $this->getSecretStore();
        if (null === $secretStore) {
            return $message;
        }

        $replace = [];
        $secrets = $secretStore->getAll();
        /** @var Secret $secret */
        foreach ($secrets['items'] as $secret) {
            $value = $secret->getValue();
            $name = '%' . sprintf('SECRET:%s', $secret->getName()) . '%';
            if (trim($value)) {
                $replace[$name] = $secret->getValue();
            }
        }

        return str_replace($replace, array_keys($replace), $message);
    }
}
