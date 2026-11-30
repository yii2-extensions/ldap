<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\tests\Support;

use LogicException;
use Override;
use yii2\extensions\ldap\DirectoryConnection;
use yii2\extensions\ldap\PasswordVerifier;

use function array_shift;

/**
 * Supplies one local test transport per verification, without contacting a directory.
 */
final class RecordingVerifier extends PasswordVerifier
{
    public int $attempts = 0;

    /**
     * @var list<DirectoryConnection>
     */
    public array $connections = [];

    #[Override]
    protected function newConnection(): DirectoryConnection
    {
        ++$this->attempts;

        return array_shift($this->connections) ?? throw new LogicException('Unexpected connection.');
    }
}
