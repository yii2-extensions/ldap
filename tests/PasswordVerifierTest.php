<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use yii\base\InvalidConfigException;
use yii\di\ServiceLocator;
use yii2\extensions\ldap\{DirectoryConnection, DirectoryUnavailableException, PasswordVerifier};
use yii2\extensions\ldap\exception\Message;
use yii2\extensions\ldap\tests\Support\RecordingVerifier;

use function ldap_connect;
use function ldap_unbind;

use const LDAP_OPT_NETWORK_TIMEOUT;
use const LDAP_OPT_PROTOCOL_VERSION;
use const LDAP_OPT_REFERRALS;
use const LDAP_OPT_TIMEOUT;
use const LDAP_OPT_X_TLS_DEMAND;
use const LDAP_OPT_X_TLS_REQUIRE_CERT;

/**
 * Tests how {@see PasswordVerifier} authenticates a mapped identity on an isolated, secured connection.
 */
final class PasswordVerifierTest extends TestCase
{
    #[TestWith(['connect'])]
    #[TestWith(['setOption'])]
    #[TestWith(['startTLS'])]
    public function testDoesNotBindWhenSetupFails(string $step): void
    {
        $connection = $this->createMock(DirectoryConnection::class);

        $connection
            ->method('connect')
            ->willReturn($step !== 'connect');
        $connection
            ->method('setOption')
            ->willReturn($step !== 'setOption');
        $connection
            ->method('startTLS')
            ->willReturn($step !== 'startTLS');
        $connection
            ->expects(self::never())
            ->method('bindResultCode');
        $connection
            ->expects(self::once())
            ->method('close');

        $verifier = new RecordingVerifier(['host' => 'directory.example.test']);

        $verifier->connections = [$connection];

        $this->expectException(DirectoryUnavailableException::class);

        $verifier->verify('sample@example.test', 'sample');
    }

    #[TestWith([1])]
    #[TestWith([65535])]
    public function testEndpointAcceptsBoundaryValues(int $port): void
    {
        $verifier = new PasswordVerifier(
            [
                'host' => 'directory.example.test',
                'port' => $port,
                'timeout' => 1,
            ],
        );

        self::assertSame(
            $port,
            $verifier->port,
            'Both ends of the valid port range should be accepted.',
        );
        self::assertSame(
            1,
            $verifier->timeout,
            'One second is a valid network timeout.',
        );
    }

    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testNativeTransportRequiresBothAHandleAndTls(bool $secure, bool $hasHandle): void
    {
        // ldap_connect() only allocates a handle; close it before supplying it to the test double.
        $handle = ldap_connect('ldap://directory.example.test');

        self::assertNotFalse(
            $handle,
            'A local LDAP handle should be allocated without opening a socket.',
        );

        ldap_unbind($handle);

        $connection = self::getStubBuilder(DirectoryConnection::class)
            ->onlyMethods(['getConnection', 'isSecure'])
            ->getStub();

        $connection
            ->method('isSecure')
            ->willReturn($secure);
        $connection
            ->method('getConnection')
            ->willReturn($hasHandle ? $handle : null);

        $this->expectException(DirectoryUnavailableException::class);

        $connection->bindResultCode('', '');
    }

    public function testRegistersAsYiiComponent(): void
    {
        $locator = new ServiceLocator();

        $locator->set(
            'directory',
            [
                'class' => PasswordVerifier::class,
                'host' => 'ldap.example.test',
            ],
        );

        self::assertInstanceOf(
            PasswordVerifier::class,
            $locator->get('directory'),
            'Yii should resolve the component.',
        );
    }

    #[TestWith(['', 'sample'])]
    #[TestWith(['  ', 'sample'])]
    #[TestWith(["not\0a-principal", 'sample'])]
    #[TestWith(['uid=reader,dc=example', ''])]
    #[TestWith(['uid=reader,dc=example', "a\0b"])]
    public function testRejectsMissingCredentialsWithoutOpeningAConnection(string $principal, string $password): void
    {
        $verifier = new RecordingVerifier(['host' => 'directory.example.test']);

        self::assertFalse(
            $verifier->verify($principal, $password),
            'Missing credentials should not authenticate.',
        );
        self::assertSame(
            0,
            $verifier->attempts,
            'Invalid input should not open a connection.',
        );
    }

    public function testRepeatedBindsUseFreshConnectionsAndPreservePasswordBytes(): void
    {
        $principal = 'uid=reader,dc=example';

        $accepted = $this->createMock(DirectoryConnection::class);
        $rejected = $this->createMock(DirectoryConnection::class);

        foreach ([$accepted, $rejected] as $connection) {
            $connection
                ->expects(self::once())
                ->method('connect')
                ->with('directory.example.test', 1389)
                ->willReturn(true);

            $options = [];

            $connection
                ->expects(self::exactly(5))
                ->method('setOption')
                ->willReturnCallback(
                    static function (int $option, mixed $value) use (&$options): bool {
                        $options[$option] = $value;

                        return true;
                    },
                );
            $connection
                ->expects(self::once())
                ->method('startTLS')
                ->willReturnCallback(
                    static function () use (&$options): bool {
                        self::assertSame(
                            [
                                LDAP_OPT_PROTOCOL_VERSION => 3,
                                LDAP_OPT_NETWORK_TIMEOUT => 3,
                                LDAP_OPT_TIMEOUT => 3,
                                LDAP_OPT_REFERRALS => 0,
                                LDAP_OPT_X_TLS_REQUIRE_CERT => LDAP_OPT_X_TLS_DEMAND,
                            ],
                            $options,
                            'All five security and connection options must be set before TLS starts.',
                        );

                        $options = [];

                        return true;
                    },
                );
            $connection
                ->expects(self::once())
                ->method('close')
                ->willReturn(true);
        }

        $accepted
            ->expects(self::once())
            ->method('bindResultCode')
            ->with($principal, '  sample&amp;  ')
            ->willReturn(0);
        $rejected
            ->expects(self::once())
            ->method('bindResultCode')
            ->with($principal, '0')
            ->willReturn(49);

        $verifier = new RecordingVerifier(
            [
                'host' => 'directory.example.test',
                'port' => 1389,
                'timeout' => 3,
            ],
        );

        $verifier->connections = [$accepted, $rejected];

        self::assertTrue(
            $verifier->verify($principal, '  sample&amp;  '),
            'A successful bind should authenticate.',
        );
        self::assertFalse(
            $verifier->verify($principal, '0'),
            'LDAP result code 49 should reject the credentials.',
        );
        self::assertSame(
            2,
            $verifier->attempts,
            'Each attempt should request its own transport.',
        );
    }

    #[TestWith(['', 389, 5])]
    #[TestWith(['ldap://directory.example.test', 389, 5])]
    #[TestWith(['ldap.example.test', 0, 5])]
    #[TestWith(['ldap.example.test', 65536, 5])]
    #[TestWith(['ldap.example.test', 389, 0])]
    public function testThrowsInvalidConfigExceptionForInvalidEndpoint(string $host, int $port, int $timeout): void
    {
        $this->expectException(InvalidConfigException::class);

        new PasswordVerifier(
            [
                'host' => $host,
                'port' => $port,
                'timeout' => $timeout,
            ],
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnavailableDirectoryNeverExposesBackendErrors(bool $throw): void
    {
        $connection = $this->createMock(DirectoryConnection::class);

        $connection
            ->method('connect')
            ->willReturn(true);
        $connection
            ->method('setOption')
            ->willReturn(true);
        $connection
            ->method('startTLS')
            ->willReturn(true);

        $bind = $connection
            ->expects(self::once())
            ->method('bindResultCode');

        if ($throw) {
            $bind->willThrowException(
                new RuntimeException(
                    'Backend diagnostic for a private account.',
                ),
            );
        } else {
            $bind->willReturn(52);
        }

        $connection
            ->expects(self::once())
            ->method('close');

        $verifier = new RecordingVerifier(['host' => 'directory.example.test']);

        $verifier->connections = [$connection];

        try {
            $verifier->verify('sample@example.test', 'sample');

            self::fail(
                'An operational directory failure must not authenticate.',
            );
        } catch (DirectoryUnavailableException $e) {
            self::assertSame(
                Message::DIRECTORY_UNAVAILABLE->getMessage(),
                $e->getMessage(),
                'Expose a safe message.',
            );
            self::assertNull(
                $e->getPrevious(),
                'Do not attach backend diagnostics to public exceptions.',
            );
        }
    }

    public function testUnconnectedNativeTransportCannotBind(): void
    {
        $this->expectException(DirectoryUnavailableException::class);

        (new DirectoryConnection())->bindResultCode('uid=reader,dc=example', 'sample');
    }
}
