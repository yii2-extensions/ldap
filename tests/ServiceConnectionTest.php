<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\tests;

use LdapRecord\Events\{Connected, Connecting, DispatcherInterface};
use LdapRecord\{LdapInterface, LdapResultResponse};
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use yii2\extensions\ldap\{DirectoryUnavailableException, ServiceConnection};
use yii2\extensions\ldap\exception\Message;

use const LDAP_OPT_NETWORK_TIMEOUT;
use const LDAP_OPT_PROTOCOL_VERSION;
use const LDAP_OPT_REFERRALS;
use const LDAP_OPT_TIMEOUT;
use const LDAP_OPT_X_TLS_DEMAND;
use const LDAP_OPT_X_TLS_REQUIRE_CERT;

/**
 * Verifies ordering and failure handling for named service-account connections.
 */
final class ServiceConnectionTest extends TestCase
{
    public function testConnectingWithoutArgumentsBindsTheConfiguredServiceAccount(): void
    {
        $ldap = $this->createMock(LdapInterface::class);

        $ldap
            ->method('isSecure')
            ->willReturn(true);
        $ldap
            ->expects(self::once())
            ->method('bind')
            ->with('cn=reader,dc=example', 'fixture')
            ->willReturn(new LdapResultResponse());

        $connection = new ServiceConnection(
            [
                'username' => 'cn=reader,dc=example',
                'password' => 'fixture',
            ],
            $ldap,
        );

        $connection->connect();
    }
    public function testExplicitBindUsesOnlyTheSuppliedCredentialsAndFiresSuccessEvents(): void
    {
        $ldap = $this->createMock(LdapInterface::class);

        $ldap
            ->method('isSecure')
            ->willReturn(true);
        $ldap
            ->expects(self::once())
            ->method('bind')
            ->with('cn=explicit,dc=example', 'explicit-secret')
            ->willReturn(new LdapResultResponse());
        $ldap
            ->expects(self::never())
            ->method('close');

        $dispatcher = $this->createMock(DispatcherInterface::class);

        $events = [];

        $dispatcher
            ->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(
                static function (object $event) use (&$events): void {
                    $events[] = $event::class;
                },
            );

        $connection = new ServiceConnection(
            [
                'username' => 'cn=reader,dc=example',
                'password' => 'fixture',
            ],
            $ldap,
        );

        $connection->setDispatcher($dispatcher);
        $connection->connect('cn=explicit,dc=example', 'explicit-secret');

        self::assertSame(
            [Connecting::class, Connected::class],
            $events,
            'Notify listeners in bind order.',
        );
    }

    public function testExplicitUsernameWithoutPasswordNeverUsesTheConfiguredCredentials(): void
    {
        $ldap = $this->createMock(LdapInterface::class);

        $ldap
            ->method('isSecure')
            ->willReturn(true);
        $ldap
            ->expects(self::once())
            ->method('bind')
            ->with('cn=explicit,dc=example', null)
            ->willThrowException(new DirectoryUnavailableException());
        $ldap
            ->expects(self::once())
            ->method('close')
            ->willReturn(true);

        $connection = new ServiceConnection(
            [
                'username' => 'cn=reader,dc=example',
                'password' => 'fixture',
            ],
            $ldap,
        );

        $this->expectException(DirectoryUnavailableException::class);

        $connection->connect('cn=explicit,dc=example');
    }
    #[TestWith(['connect'])]
    #[TestWith(['option'])]
    #[TestWith(['starttls'])]
    #[TestWith(['exception'])]
    public function testFailedSetupClosesTransportBeforeAnyBind(string $step): void
    {
        $ldap = $this->createMock(LdapInterface::class);

        $ldap
            ->expects(self::never())
            ->method('bind');
        $ldap
            ->expects(self::once())
            ->method('close')
            ->willReturn(true);
        $ldap
            ->method('connect')
            ->willReturn($step !== 'connect');
        $ldap
            ->method('setOption')
            ->willReturn($step !== 'option');

        if ($step === 'exception') {
            $ldap
                ->method('startTLS')
                ->willThrowException(
                    new RuntimeException(
                        'private driver diagnostic',
                    ),
                );
        } else {
            $ldap
                ->method('startTLS')
                ->willReturn($step !== 'starttls');
        }

        $this->expectException(DirectoryUnavailableException::class);
        $this->expectExceptionMessage(
            Message::DIRECTORY_UNAVAILABLE->getMessage(),
        );

        (new ServiceConnection(ldap: $ldap))->auth();
    }

    public function testOptionsApplyToTheNewTransportBeforeStartTls(): void
    {
        $ldap = $this->createMock(LdapInterface::class);

        $ldap
            ->expects(self::once())
            ->method('connect')
            ->with('directory.test', 1389, LdapInterface::PROTOCOL)
            ->willReturn(true);

        $options = [];

        $ldap
            ->expects(self::exactly(5))
            ->method('setOption')
            ->willReturnCallback(
                static function (int $key, mixed $value) use (&$options): bool {
                    $options[$key] = $value;

                    return true;
                },
            );
        $ldap
            ->expects(self::once())
            ->method('startTLS')
            ->willReturnCallback(
                static function () use (&$options): bool {
                    self::assertSame(
                        [
                            LDAP_OPT_PROTOCOL_VERSION => 3,
                            LDAP_OPT_NETWORK_TIMEOUT => 4,
                            LDAP_OPT_TIMEOUT => 4,
                            LDAP_OPT_REFERRALS => 0,
                            LDAP_OPT_X_TLS_REQUIRE_CERT => LDAP_OPT_X_TLS_DEMAND,
                        ],
                        $options,
                        'Require TLS with certificate validation and without referrals before binding.',
                    );

                    return true;
                },
            );

        $connection = new ServiceConnection(
            [
                'hosts' => ['directory.test'],
                'port' => 1389,
                'timeout' => 4,
            ],
            $ldap,
        );

        self::assertNull(
            $connection->auth()->getDispatcher(),
            'The guard must not expose service credentials to global listeners.',
        );
    }

    public function testQueryIsScopedToTheConfiguredBaseDn(): void
    {
        $connection = new ServiceConnection(['base_dn' => 'dc=example']);

        self::assertSame(
            'dc=example',
            $connection->query()->getBaseDn(),
            'Queries must start at the configured base DN.',
        );
    }
}
