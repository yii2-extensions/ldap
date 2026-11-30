<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\tests\provider;

use yii2\extensions\ldap\tests\DirectoryTest;

/**
 * Data provider for {@see DirectoryTest} test cases.
 */
final class DirectoryProvider
{
    /**
     * @return array<string, array{string}>
     */
    public static function invalidMembership(): array
    {
        return [
            'group DN contains a NUL byte' => ['group-NUL'],
            'group DN is empty' => ['group-empty'],
            'group DN is null' => ['group-null'],
            'group is not persisted' => ['group-not-persisted'],
            'group names an unregistered connection' => ['unregistered'],
            'group on the write connection and user on the read connection' => ['cross'],
            'models loaded on the read connection' => ['read'],
            'user DN contains a NUL byte' => ['user-NUL'],
            'user DN is empty' => ['user-empty'],
            'user DN is null' => ['user-null'],
            'user is not persisted' => ['not-persisted'],
            'user model resolves to another connection' => ['divergent-user-model'],
            'user uses the Active Directory schema with an OpenLDAP group' => ['schema'],
            'write connection name was removed from the registry' => ['removed'],
            'write connection name was replaced in the registry' => ['replaced'],
        ];
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function malformedEndpoint(): array
    {
        return [
            'base DN contains a NUL byte' => ['baseDn', "dc=invalid\0"],
            'base DN is blank' => ['baseDn', '  '],
            'base DN is null' => ['baseDn', null],
            'host has a scheme' => ['host', 'ldap://directory.test'],
            'host is a boolean' => ['host', false],
            'host is empty' => ['host', ''],
            'password contains a NUL byte' => ['password', "invalid\0"],
            'password is a boolean' => ['password', false],
            'password is empty' => ['password', ''],
            'port is a numeric string' => ['port', '389'],
            'port is above the valid range' => ['port', 65536],
            'port is null' => ['port', null],
            'port is zero' => ['port', 0],
            'timeout is a numeric string' => ['timeout', '5'],
            'timeout is zero' => ['timeout', 0],
            'username contains a NUL byte' => ['username', "cn=invalid\0"],
            'username is blank' => ['username', '  '],
            'writable is a string' => ['writable', 'false'],
            'writable is null' => ['writable', null],
        ];
    }
}
