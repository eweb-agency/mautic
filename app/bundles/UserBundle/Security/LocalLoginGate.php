<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Security;

use Mautic\CoreBundle\Helper\PathsHelper;

/**
 * Tells whether local accounts (username and password) may sign in.
 *
 * They always may when single sign-on is off. When it is on, everyone signs in
 * through the identity provider and the local form stays closed, unless someone
 * with access to the server opens it for a short while because the identity
 * provider is unavailable. The opening closes by itself.
 */
class LocalLoginGate
{
    public const DEFAULT_MINUTES = 30;
    public const MAX_MINUTES     = 60;
    private const FILE_NAME      = 'local-login-until';

    public function __construct(private bool $samlEnabled, private PathsHelper $pathsHelper)
    {
    }

    public function isSsoOnly(): bool
    {
        return $this->samlEnabled;
    }

    public function isOpen(): bool
    {
        return !$this->samlEnabled || $this->getSecondsLeft() > 0;
    }

    /**
     * Seconds before the emergency opening ends, 0 when there is none.
     */
    public function getSecondsLeft(): int
    {
        $file = $this->getFile();
        if (!is_file($file)) {
            return 0;
        }

        $until = trim((string) @file_get_contents($file));
        if (!ctype_digit($until)) {
            return 0;
        }

        $left = (int) $until - time();

        // Never trust an opening longer than the longest one we can write.
        return $left > 0 && $left <= self::MAX_MINUTES * 60 ? $left : 0;
    }

    public function open(int $minutes): void
    {
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new \InvalidArgumentException(sprintf('The opening must last between 1 and %d minutes.', self::MAX_MINUTES));
        }

        if (false === @file_put_contents($this->getFile(), (string) (time() + $minutes * 60), LOCK_EX)) {
            throw new \RuntimeException('The opening could not be saved.');
        }
    }

    public function close(): void
    {
        $file = $this->getFile();
        if (is_file($file) && !@unlink($file)) {
            throw new \RuntimeException('The opening could not be removed.');
        }
    }

    private function getFile(): string
    {
        return dirname($this->pathsHelper->getLocalConfigurationFile()).'/'.self::FILE_NAME;
    }
}
