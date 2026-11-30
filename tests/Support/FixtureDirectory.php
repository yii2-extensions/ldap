<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\tests\Support;

use LdapRecord\Connection;
use LdapRecord\LdapInterface;
use LdapRecord\Testing\ConnectionFake;
use LogicException;
use Override;
use SensitiveParameter;
use yii2\extensions\ldap\Directory;

/**
 * Registers supplied transports through the same Yii bootstrap path as the production component.
 */
final class FixtureDirectory extends Directory
{
    /**
     * @var list<Connection>
     */
    public array $fixtures = [];

    public static function fixture(LdapInterface $ldap, string $baseDn): ConnectionFake
    {
        return (new ConnectionFake(['base_dn' => $baseDn], $ldap))->shouldBeConnected();
    }

    #[Override]
    protected function createConnection(#[SensitiveParameter] array $endpoint): Connection
    {
        return array_shift($this->fixtures) ?? throw new LogicException('Missing directory fixture.');
    }
}
