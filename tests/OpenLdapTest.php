<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\tests;

use LdapRecord\Container;
use LdapRecord\Exceptions\InsufficientAccessException;
use LdapRecord\LdapResultResponse;
use LdapRecord\Models\OpenLDAP;
use PHPUnit\Framework\Attributes\{Group, TestWith};
use PHPUnit\Framework\TestCase;
use Yii;
use yii\console\Application;
use yii2\extensions\ldap\Directory;
use yii2\extensions\ldap\DirectoryConnection;
use yii2\extensions\ldap\DirectoryUnavailableException;
use yii2\extensions\ldap\PasswordVerifier;
use yii2\extensions\ldap\ServiceConnection;
use yii2\extensions\ldap\UserSynchronizer;

use function getenv;

use const LDAP_CONTROL_PAGEDRESULTS;
use const LDAP_OPT_PROTOCOL_VERSION;
use const LDAP_OPT_X_TLS_DEMAND;
use const LDAP_OPT_X_TLS_REQUIRE_CERT;

/**
 * Tests the package against disposable OpenLDAP directories over loopback StartTLS, with service-account ACLs.
 *
 * Run through `tests/integration/run-openldap.sh`, which starts the directories; the tests are skipped without them.
 */
#[Group('openldap')]
final class OpenLdapTest extends TestCase
{
    private Container|null $original = null;

    public function testIncompletePagedQueryFailsWithoutAnUpsert(): void
    {
        $port = (int) getenv('LDAP_TEST_PORT_A');

        $directory = new Directory(
            [
                'connections' => [
                    'first' => [
                        'host' => '127.0.0.1',
                        'baseDn' => 'dc=first,dc=test',
                        'port' => $port,
                        'username' => 'cn=reader,dc=first,dc=test',
                        'password' => 'read&amp;fixture',
                    ],
                ],
            ],
        );
        new Application(
            [
                'id' => 'ldap-paging-failure',
                'basePath' => __DIR__,
                'bootstrap' => ['directory'],
                'components' => ['directory' => $directory],
            ],
        );

        $this->expectException(DirectoryUnavailableException::class);

        $query = OpenLDAP\User::on('first');

        $query->getQuery()->in('ou=absent,dc=first,dc=test');

        (new UserSynchronizer($directory))
            ->sync(
                $query,
                ['name' => 'cn'],
                static function (): void {
                    self::fail(
                        'A failed LDAP search must not upsert any users.',
                    );
                },
                1,
            );
    }

    public function testLoginNativeModelsPagedSyncAndScopedMembership(): void
    {
        $firstPort = (int) getenv('LDAP_TEST_PORT_A');
        $secondPort = (int) getenv('LDAP_TEST_PORT_B');

        $first = 'dc=first,dc=test';
        $second = 'dc=second,dc=test';

        $directory = new Directory(
            [
                'connections' => [
                    'first' => [
                        'host' => '127.0.0.1',
                        'baseDn' => $first,
                        'port' => $firstPort,
                        'username' => 'cn=reader,' . $first,
                        'password' => 'read&amp;fixture',
                    ],
                    'second' => [
                        'host' => '127.0.0.1',
                        'baseDn' => $second,
                        'port' => $secondPort,
                        'username' => 'cn=reader,' . $second,
                        'password' => 'read&amp;fixture',
                    ],
                    'memberships' => [
                        'host' => '127.0.0.1',
                        'baseDn' => $first,
                        'port' => $firstPort,
                        'username' => 'cn=writer,' . $first,
                        'password' => 'write&amp;fixture',
                        'writable' => true,
                    ],
                ],
            ],
        );

        new Application(
            [
                'id' => 'ldap-integration',
                'basePath' => __DIR__,
                'bootstrap' => ['directory'],
                'components' => ['directory' => $directory],
            ],
        );

        $verifier = new PasswordVerifier(
            [
                'host' => '127.0.0.1',
                'port' => $firstPort,
            ],
        );

        self::assertTrue(
            $verifier->verify(
                "uid=alex,{$first}",
                'user&amp;fixture'
            ),
            'The exact encoded-looking password should work.',
        );
        self::assertFalse(
            $verifier->verify("uid=alex,{$first}", 'user&fixture'),
            'The decoded alternative is not the password.',
        );

        $alex1 = OpenLDAP\User::on('first')
            ->whereEquals('uid', 'alex')
            ->firstOrFail();
        $alex2 = OpenLDAP\User::on('second')
            ->whereEquals('uid', 'alex')
            ->firstOrFail();

        self::assertInstanceOf(
            OpenLDAP\User::class,
            $alex1,
            'The first user should be hydrated.',
        );
        self::assertInstanceOf(
            OpenLDAP\User::class,
            $alex2,
            'The second user should be hydrated.',
        );
        self::assertSame(
            ["cn=operators,{$first}"],
            $alex1->groups()->get()->modelDns()->all(),
            'The first directory must own its groups.',
        );
        self::assertSame(
            ["cn=auditors,{$second}"],
            $alex2->groups()->get()->modelDns()->all(),
            'The second directory must own its groups.',
        );

        $rows = [];

        $upsert = static function (string $source, string $guid, array $values) use (&$rows): void {
            $rows[$source][$guid] = $values;
        };

        $sync = new UserSynchronizer($directory);

        $query = OpenLDAP\User::on('first')->select('uid');

        $mapping = [
            'name' => 'cn',
            'email' => 'mail',
        ];

        self::assertSame(
            2,
            $sync->sync($query, $mapping, $upsert, 1),
            'Page size one must still synchronize both users.',
        );
        self::assertSame(
            2,
            $sync->sync($query, $mapping, $upsert, 1),
            'The same query should be reusable.',
        );
        self::assertSame(
            2,
            $sync->sync(OpenLDAP\User::on('second'), $mapping, $upsert, 1),
            'The same usernames are independent in the second directory.',
        );
        self::assertCount(
            2,
            $rows['first'] ?? [],
            'Repeated runs replace rows under the same connection and GUID.',
        );
        self::assertContains(
            ['name' => ['Alex first'], 'email' => ['alex@first.test']],
            $rows['first'],
            'Sync should map LDAP attributes.'
        );
        self::assertContains(
            ['name' => ['Chris second'], 'email' => null],
            $rows['second'] ?? [],
            'Missing attributes must remain distinguishable.'
        );

        $group = OpenLDAP\Group::on('memberships')
            ->whereEquals('cn', 'operators')
            ->firstOrFail();
        $chris = OpenLDAP\User::on('memberships')
            ->whereEquals('uid', 'chris')
            ->firstOrFail();

        self::assertInstanceOf(
            OpenLDAP\Group::class,
            $group,
            'The write connection must hydrate its group.',
        );
        self::assertInstanceOf(
            OpenLDAP\User::class,
            $chris,
            'The write connection must hydrate its user.',
        );
        self::assertTrue(
            $directory->setMembership($group, $chris, true),
            'The writer may add one member.',
        );
        self::assertSame(
            ['cn=operators,' . $first],
            $chris->groups()->get()->modelDns()->all(),
            'The new membership should exist.',
        );
        self::assertTrue(
            $directory->setMembership($group, $chris, false),
            'The writer may remove one member.',
        );
        self::assertSame(
            [],
            $chris->groups()->get()->modelDns()->all(),
            'The removed membership should not exist.',
        );
        self::assertSame(
            ['cn=operators,' . $first],
            $alex1->groups()->get()->modelDns()->all(),
            'Removing Chris must not modify Alex.',
        );

        $this->expectException(InsufficientAccessException::class);

        $alex1
            ->getConnection()
            ->query()
            ->add(
                "cn=operators,{$first}",
                ['uniquemember' => ["uid=chris,{$first}"]],
            );
    }

    public function testMissingResponseControlRejectsAnOtherwiseSuccessfulPage(): void
    {
        new Application(
            [
                'id' => 'ldap-missing-control',
                'basePath' => __DIR__,
            ],
        );

        $transport = new class extends DirectoryConnection {
            /**
             * @param array<array-key, mixed>|null $referrals
             * @param array<array-key, mixed>|null $controls
             */
            public function parseResult(
                mixed $result,
                int &$errorCode = 0,
                string|null &$dn = null,
                string|null &$errorMessage = null,
                array|null &$referrals = null,
                array|null &$controls = null,
            ): LdapResultResponse|false {
                $response = parent::parseResult(
                    $result,
                    $errorCode,
                    $dn,
                    $errorMessage,
                    $referrals,
                    $controls,
                );

                return $response !== false && isset($response->controls[LDAP_CONTROL_PAGEDRESULTS])
                    ? new LdapResultResponse()
                    : $response;
            }
        };

        $connection = new ServiceConnection(
            [
                'base_dn' => 'dc=first,dc=test',
                'hosts' => ['127.0.0.1'],
                'port' => (int) getenv('LDAP_TEST_PORT_A'),
                'username' => 'cn=reader,dc=first,dc=test',
                'password' => 'read&amp;fixture',
            ],
            $transport,
        );

        $query = $connection
            ->query()
            ->addControl(
                LDAP_CONTROL_PAGEDRESULTS,
                true,
                [
                    'size' => 1,
                    'cookie' => '',
                ],
            );

        $this->expectException(DirectoryUnavailableException::class);

        try {
            $query->run('(objectClass=inetOrgPerson)');
        } finally {
            $connection->disconnect();
        }
    }

    public function testRejectedServiceBindDoesNotLeaveABoundHandle(): void
    {
        $directory = new Directory(
            [
                'connections' => [
                    'bad-credentials' => [
                        'host' => '127.0.0.1',
                        'baseDn' => 'dc=first,dc=test',
                        'port' => (int) getenv('LDAP_TEST_PORT_A'),
                        'username' => 'cn=reader,dc=first,dc=test',
                        'password' => 'invalid-fixture-password',
                    ],
                ],
            ],
        );

        $app = new Application(
            [
                'id' => 'ldap-rejected-service-bind',
                'basePath' => __DIR__,
            ],
        );

        $directory->bootstrap($app);

        $query = OpenLDAP\User::on('bad-credentials')->whereEquals('uid', 'alex');

        $connection = $query->getQuery()->getConnection();

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $query->get();
                self::fail(
                    'An invalid service password must stop the query.',
                );
            } catch (DirectoryUnavailableException) {
                self::assertFalse(
                    $connection->isConnected(),
                    'A rejected bind must not leave a bound session.',
                );
                self::assertNull(
                    $connection->getLdapConnection()->getConnection(),
                    'A rejected bind must close the handle.',
                );
            }
        }
    }

    public function testRejectsUntrustedCertificateForLoginAndQueries(): void
    {
        $port = (int) getenv('LDAP_TEST_PORT_C');

        new Application(
            [
                'id' => 'ldap-untrusted',
                'basePath' => __DIR__,
                'bootstrap' => ['directory'],
                'components' => [
                    'directory' => [
                        'class' => Directory::class,
                        'connections' => [
                            'third' => [
                                'host' => '127.0.0.1',
                                'baseDn' => 'dc=third,dc=test',
                                'port' => $port,
                                'username' => 'cn=reader,dc=third,dc=test',
                                'password' => 'read&amp;fixture',
                            ],
                        ],
                    ],
                ],
            ],
        );

        $verifier = new PasswordVerifier(['host' => '127.0.0.1', 'port' => $port]);

        try {
            $verifier->verify('uid=alex,dc=third,dc=test', 'user&amp;fixture');

            self::fail(
                'An untrusted certificate must prevent the password bind.',
            );
        } catch (DirectoryUnavailableException $exception) {
            self::assertNull(
                $exception->getPrevious(),
                'Public errors must not include TLS driver details.',
            );
        }

        $this->expectException(DirectoryUnavailableException::class);

        OpenLDAP\User::on('third')
            ->whereEquals('uid', 'alex')
            ->firstOrFail();
    }

    public function testSecuredTransportMarksTheSessionBoundAfterAnAcceptedBind(): void
    {
        $transport = self::securedTransport();

        try {
            $response = $transport->bind('cn=reader,dc=first,dc=test', 'read&amp;fixture');

            self::assertTrue(
                $response->successful(),
                'The directory should accept the service account.',
            );
            self::assertTrue(
                $transport->isBound(),
                'An accepted bind must mark the session as bound.',
            );
        } finally {
            $transport->close();
        }
    }

    #[TestWith(['', 'read&amp;fixture'])]
    #[TestWith(['cn=reader,dc=first,dc=test', ''])]
    public function testSecuredTransportRefusesIncompleteServiceCredentials(string $dn, string $password): void
    {
        $transport = self::securedTransport();

        $this->expectException(DirectoryUnavailableException::class);

        try {
            $transport->bind($dn, $password);
        } finally {
            $transport->close();
        }
    }

    protected function setUp(): void
    {
        // Read with getenv(): `$_ENV` is empty when `variables_order` omits `E`, as on the CI runners.
        if (getenv('LDAP_TEST_PORT_A') === false) {
            self::markTestSkipped('Start the disposable directories with tests/integration/run-openldap.sh.');
        }

        $this->original = Container::getInstance();

        Container::getNewInstance();
    }

    protected function tearDown(): void
    {
        if ($this->original === null) {
            return;
        }

        Yii::$app->getErrorHandler()->unregister();

        Yii::$app = null;

        Container::setInstance($this->original);
    }

    /**
     * Returns a transport connected to the first directory with StartTLS already negotiated.
     */
    private static function securedTransport(): DirectoryConnection
    {
        new Application(
            [
                'id' => 'ldap-transport',
                'basePath' => __DIR__,
            ],
        );

        $transport = new DirectoryConnection();

        $transport->connect('127.0.0.1', (int) getenv('LDAP_TEST_PORT_A'));
        $transport->setOption(LDAP_OPT_PROTOCOL_VERSION, 3);
        $transport->setOption(LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
        $transport->startTLS();

        return $transport;
    }
}
