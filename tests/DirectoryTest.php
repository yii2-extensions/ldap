<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\tests;

use LdapRecord\{Connection, Container, LdapInterface, LdapResultResponse};
use LdapRecord\Models\Model;
use LdapRecord\Models\OpenLDAP\{Group, User};
use LdapRecord\Models\ActiveDirectory;
use PHPUnit\Framework\Attributes\{DataProviderExternal, TestWith};
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yii;
use yii\base\InvalidConfigException;
use yii\console\Application;
use yii2\extensions\ldap\{Directory, ServiceConnection};
use yii2\extensions\ldap\tests\provider\DirectoryProvider;
use yii2\extensions\ldap\tests\Support\FixtureDirectory;

use function str_contains;

/**
 * Covers Yii bootstrap, named model queries, and opt-in direct membership writes.
 *
 * {@see DirectoryProvider} for test case data providers.
 */
final class DirectoryTest extends TestCase
{
    private Container $original;

    public function testInvalidConfigurationDoesNotPublishEarlierEntries(): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );
        $directory = new Directory(
            [
                'connections' => [
                    'valid' => self::endpoint(),
                    'invalid' => ['host' => 'ldap://directory.test'] + self::endpoint(),
                ],
            ],
        );

        try {
            $directory->bootstrap($app);

            self::fail(
                'The invalid endpoint must fail the entire registration.',
            );
        } catch (InvalidConfigException) {
            self::assertFalse(
                Container::getInstance()->getConnectionManager()->hasConnection('valid'),
                'No connection should have leaked.',
            );
        }
    }

    #[TestWith([1])]
    #[TestWith([65535])]
    public function testRegistersExactEndpointSettings(int $port): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );
        $directory = new Directory(
            [
                'connections' => [
                    'default-settings' => self::endpoint(),
                    'custom-settings' => ['port' => $port, 'timeout' => 1] + self::endpoint(),
                ],
            ],
        );

        $directory->bootstrap($app);

        $defaults = User::on('default-settings')
            ->getQuery()
            ->getConnection()
            ->getConfiguration();
        $custom = User::on('custom-settings')
            ->getQuery()
            ->getConnection()
            ->getConfiguration();

        self::assertSame(
            389,
            $defaults->get('port'),
            'Use the LDAP default port.',
        );
        self::assertSame(
            5,
            $defaults->get('timeout'),
            'Use a five-second connection timeout.',
        );
        self::assertSame(
            $port,
            $custom->get('port'),
            'Both valid port boundaries should be honored.',
        );
        self::assertSame(
            1,
            $custom->get('timeout'),
            'A one-second timeout should be honored.',
        );
        self::assertSame(
            ['directory.test'],
            $custom->get('hosts'),
            'The configured DNS hostname must be preserved.',
        );
        self::assertSame(
            'dc=example',
            $custom->get('base_dn'),
            'Queries must scope to the configured base.',
        );
        self::assertSame(
            'fixture',
            $custom->get('password'),
            'The service password must be passed through unchanged.',
        );
        self::assertTrue(
            $custom->get('use_starttls'),
            'The native config should describe StartTLS.',
        );
        self::assertFalse(
            $custom->get('follow_referrals'),
            'The native config should show that referrals are disabled.',
        );
    }

    public function testRejectsAListOfEndpoints(): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );
        $directory = new Directory(['connections' => [self::endpoint()]]);

        $this->expectException(InvalidConfigException::class);

        $directory->bootstrap($app);
    }

    #[DataProviderExternal(DirectoryProvider::class, 'invalidMembership')]
    public function testRejectsInvalidMembershipWithoutSendingAWrite(string $case): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );

        $ldap = $this->createMock(LdapInterface::class);

        $ldap
            ->expects(self::never())
            ->method('modAdd');
        $ldap
            ->expects(self::never())
            ->method('modDelete');

        $directory = new FixtureDirectory(
            [
                'connections' => [
                    'reader' => self::endpoint(),
                    'writer' => ['writable' => true] + self::endpoint(),
                ],
            ],
        );

        $directory->fixtures = [
            FixtureDirectory::fixture($ldap, 'dc=example'),
            FixtureDirectory::fixture($ldap, 'dc=example'),
        ];

        $directory->bootstrap($app);

        $group = new Group();

        $user = match ($case) {
            'schema' => new ActiveDirectory\User(),
            'divergent-user-model' => new class extends User {
                public function getConnection(): Connection
                {
                    return new Connection();
                }
            },
            default => new User(),
        };

        self::persisted(
            $group,
            $case === 'read' ? 'reader' : 'writer',
            'cn=team,dc=example',
        );
        self::persisted(
            $user,
            $case === 'read' || $case === 'cross' ? 'reader' : 'writer',
            'uid=alex,dc=example',
        );

        $user->exists = $case !== 'not-persisted';
        $group->exists = $case !== 'group-not-persisted';

        match ($case) {
            'group-empty' => $group->setDn(''),
            'group-null' => $group->setDn(null),
            'group-NUL' => $group->setDn("cn=group,dc=example\0"),
            'user-empty' => $user->setDn(''),
            'user-null' => $user->setDn(null),
            'user-NUL' => $user->setDn("cn=user,dc=example\0"),
            'unregistered' => $group->setConnection('unregistered'),
            default => null,
        };

        if ($case === 'replaced') {
            Container::getInstance()
                ->getConnectionManager()
                ->addConnection(FixtureDirectory::fixture($ldap, 'dc=example'), 'writer');
        }

        $this->expectException(InvalidConfigException::class);

        $directory->setMembership($group, $user, true);
    }

    #[TestWith(['9invalid'])]
    #[TestWith(['already-registered'])]
    public function testRejectsInvalidOrConflictingNames(string $name): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );

        (new Directory(['connections' => ['already-registered' => self::endpoint()]]))->bootstrap($app);

        $this->expectException(InvalidConfigException::class);

        (new Directory(['connections' => [$name => self::endpoint()]]))->bootstrap($app);
    }

    #[DataProviderExternal(DirectoryProvider::class, 'malformedEndpoint')]
    public function testRejectsMalformedEndpoint(string $field, mixed $value): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );
        $directory = new Directory(
            [
                'connections' => ['malformed' => [$field => $value] + self::endpoint()],
            ],
        );

        $this->expectException(InvalidConfigException::class);

        $directory->bootstrap($app);
    }

    public function testSameUsernameResolvesOnSeparateDirectoriesWithDifferentGroups(): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );

        $first = $this->modelDirectory('dc=first', 'cn=operators,dc=first');
        $second = $this->modelDirectory('dc=second', 'cn=auditors,dc=second');

        $directory = new FixtureDirectory(
            [
                'connections' => [
                    'first' => self::endpoint(),
                    'second' => self::endpoint(),
                ],
            ],
        );

        $directory->fixtures = [
            FixtureDirectory::fixture($first, 'dc=first'),
            FixtureDirectory::fixture($second, 'dc=second'),
        ];

        $directory->bootstrap($app);

        $firstUser = User::on('first')
            ->whereEquals('uid', 'alex')
            ->firstOrFail();
        $secondUser = User::on('second')
            ->whereEquals('uid', 'alex')
            ->firstOrFail();

        self::assertInstanceOf(
            User::class,
            $firstUser,
            'The first record must hydrate as a native OpenLDAP user.',
        );
        self::assertInstanceOf(
            User::class,
            $secondUser,
            'The second record must hydrate as a native OpenLDAP user.',
        );
        self::assertSame(
            'uid=alex,dc=first',
            $firstUser->getDn(),
            'Lookup should stay in the first directory.',
        );
        self::assertSame(
            'uid=alex,dc=second',
            $secondUser->getDn(),
            'Lookup should stay in the second directory.',
        );
        self::assertSame(
            ['cn=operators,dc=first'],
            $firstUser->groups()->get()->modelDns()->all(),
            'Groups should stay in the first directory.',
        );
        self::assertSame(
            ['cn=auditors,dc=second'],
            $secondUser->groups()->get()->modelDns()->all(),
            'Groups should stay in the second directory.',
        );
    }

    public function testSyncRequiresTheOriginalRegistryAndNotMerelyARegisteredConnection(): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );
        $directory = new Directory(
            [
                'connections' => [
                    'writer' => ['writable' => true] + self::endpoint(),
                ],
            ],
        );

        $directory->bootstrap($app);

        $manager = Container::getInstance()->getConnectionManager();

        $writer = $manager->getConnection('writer');

        $manager->addConnection($writer, 'external');

        self::assertFalse(
            $directory->isReadConnection('writer', $writer),
            'A writer is never a reader.',
        );
        self::assertFalse(
            $directory->isReadConnection('external', $writer),
            'A registered but unowned name is not a reader.',
        );

        $reader = new Directory(
            [
                'connections' => ['reader' => self::endpoint()],
            ],
        );

        $reader->bootstrap($app);

        $connection = $manager->getConnection('reader');

        Container::getNewInstance()
            ->getConnectionManager()
            ->addConnection($connection, 'reader');

        self::assertFalse(
            $reader->isReadConnection('reader', $connection),
            'The same handle under another registry is not owned.',
        );

        $this->expectException(InvalidConfigException::class);

        $reader->bootstrap($app);
    }

    public function testUnregisterClearsOwnershipEvenIfClosingFails(): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );

        $ldap = $this->createMock(LdapInterface::class);

        $failure = new RuntimeException('close failed');

        $ldap
            ->expects(self::once())
            ->method('close')
            ->willThrowException($failure);

        $directory = new FixtureDirectory(
            [
                'connections' => ['people' => self::endpoint()],
            ],
        );

        $directory->fixtures = [FixtureDirectory::fixture($ldap, 'dc=example')];

        $directory->bootstrap($app);

        try {
            $directory->unregister();

            self::fail(
                'The close failure should propagate.',
            );
        } catch (RuntimeException $exception) {
            self::assertSame(
                $failure,
                $exception,
                'Propagate the original close failure.',
            );
        }

        $directory->unregister();

        self::assertFalse(
            Container::getInstance()->getConnectionManager()->hasConnection('people'),
            'The name must be freed.',
        );
    }

    public function testUnregisterClosesOwnedConnectionsAndAllowsANewApplication(): void
    {
        $config = [
            'id' => 'ldap-test',
            'basePath' => __DIR__,
        ];

        $app = new Application($config);

        $manager = Container::getInstance()->getConnectionManager();

        $ldap = $this->createMock(LdapInterface::class);

        $ldap
            ->expects(self::exactly(2))
            ->method('close')
            ->willReturn(true);

        $first = new FixtureDirectory(
            [
                'connections' => [
                    'people' => self::endpoint(),
                    'other' => self::endpoint(),
                ],
            ],
        );

        $first->fixtures = [
            FixtureDirectory::fixture($ldap, 'dc=example'),
            FixtureDirectory::fixture($ldap, 'dc=example'),
        ];

        $first->bootstrap($app);

        $old = $manager->getConnection('people');

        $replacement = new Connection();

        $manager->addConnection($replacement, 'other');
        $first->unregister();
        $first->unregister();

        self::assertFalse(
            $manager->hasConnection('people'),
            'The old name must be freed.',
        );
        self::assertFalse(
            $first->isReadConnection('people', $old),
            'An unregistered component cannot run sync.',
        );
        self::assertSame(
            $replacement,
            $manager->getConnection('other'),
            'Never unregister a replacement.',
        );

        $app->getErrorHandler()->unregister();

        $second = new Directory(
            [
                'connections' => ['people' => self::endpoint()],
            ],
        );

        $second->bootstrap(new Application($config));

        self::assertNotSame(
            $old,
            $manager->getConnection('people'),
            'The next application must create its own connection.',
        );
    }

    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function testWritesOneSchemaSpecificMemberValue(bool $ad, bool $add): void
    {
        $app = new Application(
            [
                'id' => 'ldap-test',
                'basePath' => __DIR__,
            ],
        );

        $ldap = $this->createMock(LdapInterface::class);

        $method = $add ? 'modAdd' : 'modDelete';

        $ldap->expects(self::once())
            ->method($method)
            ->with('cn=team,dc=example', [$ad ? 'member' : 'uniquemember' => ['uid=alex,dc=example']])
            ->willReturn(true);
        $ldap
            ->expects(self::never())
            ->method($add ? 'modDelete' : 'modAdd');
        $ldap
            ->expects(self::never())
            ->method('delete');

        $directory = new FixtureDirectory(
            [
                'connections' => [
                    'writer' => ['writable' => true] + self::endpoint(),
                ],
            ],
        );

        $directory->fixtures = [
            FixtureDirectory::fixture($ldap, 'dc=example'),
        ];

        $directory->bootstrap($app);

        $group = $ad ? new ActiveDirectory\Group() : new Group();
        $user = $ad ? new ActiveDirectory\User() : new User();

        self::persisted(
            $group,
            'writer',
            'cn=team,dc=example',
        );
        self::persisted(
            $user,
            'writer',
            'uid=alex,dc=example',
        );

        self::assertTrue(
            $directory->setMembership($group, $user, $add),
            'The selected direct write should succeed.',
        );
    }

    public function testYiiRegistersNativeConnectionsWithoutOpeningSockets(): void
    {
        $default = Container::getInstance()->getConnectionManager()->getDefaultConnectionName();
        $app = new Application([
            'id' => 'ldap-test',
            'basePath' => __DIR__,
            'bootstrap' => ['directory'],
            'components' => [
                'directory' => [
                    'class' => Directory::class,
                    'connections' => ['people' => self::endpoint()],
                ],
            ],
        ]);

        $directory = $app->get('directory');

        self::assertInstanceOf(
            Directory::class,
            $directory,
            'Yii should instantiate the bootstrapped component.',
        );

        $connection = User::on('people')
            ->getQuery()
            ->getConnection();

        $directory->connections['next-directory'] = self::endpoint();

        $directory->bootstrap($app);

        self::assertSame(
            $connection,
            User::on('people')->getQuery()->getConnection(),
            'Repeated bootstrap must preserve the original connection.',
        );
        self::assertTrue(
            $directory->isReadConnection('next-directory', User::on('next-directory')->getQuery()->getConnection()),
            'A previously registered name must not prevent registering a new name later in the list.',
        );
        self::assertInstanceOf(
            ServiceConnection::class,
            $connection,
            'Native models should resolve the named service connection.',
        );
        self::assertFalse(
            $connection->isConnected(),
            'Bootstrapping must be lazy.'
        );
        self::assertSame(
            $default,
            Container::getInstance()->getConnectionManager()->getDefaultConnectionName(),
            'The default must not change.'
        );
        self::assertTrue(
            $directory->isReadConnection('people', $connection),
            'The connection should default to read-only.'
        );
        self::assertFalse(
            $directory->isReadConnection('missing', $connection),
            'Unknown connections cannot be used for sync.'
        );
        self::assertFalse(
            $directory->isReadConnection('people', new ServiceConnection()),
            'A different connection must not be recognized.'
        );

        $directory->disconnect();
    }

    protected function setUp(): void
    {
        $this->original = Container::getInstance();

        Container::getNewInstance();
    }

    protected function tearDown(): void
    {
        Yii::$app->getErrorHandler()->unregister();

        Yii::$app = null;

        Container::setInstance($this->original);
    }

    /**
     * @return array{host: string, baseDn: string, username: string, password: string}
     */
    private static function endpoint(): array
    {
        return [
            'host' => 'directory.test',
            'baseDn' => 'dc=example',
            'username' => 'cn=service,dc=example',
            'password' => 'fixture',
        ];
    }

    private function modelDirectory(string $baseDn, string $groupDn): LdapInterface
    {
        $ldap = self::createStub(LdapInterface::class);

        $ldap
            ->method('setOption')
            ->willReturn(true);
        $ldap
            ->method('parseResult')
            ->willReturn(new LdapResultResponse());
        $ldap
            ->method('search')
            ->willReturnCallback(
                static function (string $dn, string $filter) use ($baseDn, $groupDn): string {
                    self::assertSame(
                        $baseDn,
                        $dn,
                        'Queries must use the named directory base.',
                    );

                    if (str_contains($filter, '(uid=\61\6c\65\78)')) {
                        return 'user';
                    }

                    self::assertStringContainsString(
                        '(uniquemember=uid\3dalex\2c',
                        $filter,
                        'OpenLDAP membership should use uniqueMember.',
                    );

                    return $groupDn;
                },
            );
        $ldap
            ->method('getEntries')
            ->willReturnCallback(
                static fn(string $result): array => $result === 'user'
                    ? [
                        'count' => 1,
                        [
                            'dn' => "uid=alex,{$baseDn}",
                            'uid' => ['count' => 1, 'alex'],
                        ],
                    ]
                    : ['count' => 1,
                        [
                            'dn' => $result,
                            'objectclass' => [
                                'count' => 2,
                                'top',
                                'groupofuniquenames',
                            ],
                        ],
                    ],
            );

        return $ldap;
    }

    private static function persisted(Model $model, string $name, string $dn): void
    {
        $model->setConnection($name)->setDn($dn);

        $model->exists = true;
    }
}
