<?php

declare(strict_types=1);

namespace yii2\extensions\ldap;

use SensitiveParameter;
use Throwable;
use yii\base\{BaseObject, InvalidConfigException};
use yii2\extensions\ldap\exception\Message;

use function filter_var;
use function str_contains;
use function trim;

use const FILTER_FLAG_HOSTNAME;
use const FILTER_VALIDATE_DOMAIN;
use const LDAP_OPT_NETWORK_TIMEOUT;
use const LDAP_OPT_PROTOCOL_VERSION;
use const LDAP_OPT_REFERRALS;
use const LDAP_OPT_TIMEOUT;
use const LDAP_OPT_X_TLS_DEMAND;
use const LDAP_OPT_X_TLS_REQUIRE_CERT;

/**
 * Verifies credentials for an existing application's directory identity without creating a Yii session.
 */
class PasswordVerifier extends BaseObject
{
    /**
     * Directory hostname matching the server certificate, without a scheme or port.
     */
    public string $host = '';
    /**
     * LDAP port accepting StartTLS, not an implicit TLS port.
     */
    public int $port = 389;
    /**
     * Seconds allowed for the network connection and for each directory reply.
     */
    public int $timeout = 5;

    /**
     * Validates the endpoint and timeout without opening a connection.
     *
     * @throws InvalidConfigException when the endpoint or timeout is invalid.
     */
    public function init(): void
    {
        if ($this->host === '' || filter_var($this->host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new InvalidConfigException(
                Message::VERIFIER_HOST_INVALID->getMessage(),
            );
        }

        if ($this->port < 1 || $this->port > 65535 || $this->timeout < 1) {
            throw new InvalidConfigException(
                Message::VERIFIER_PORT_OR_TIMEOUT_INVALID->getMessage(),
            );
        }
    }

    /**
     * Checks the password against a principal obtained from the application's trusted identity mapping.
     *
     * Returns `false` for missing credentials, NUL bytes, or a rejected password. Each attempt owns its connection,
     * even in a persistent worker. No directory error or submitted credential is included in exception messages.
     *
     * @param string $principal Bind name resolved from the application's trusted identity mapping.
     * @param string $password Password submitted by the user.
     *
     * @throws DirectoryUnavailableException when the connection cannot be secured or the directory fails.
     *
     * @return bool Whether the directory accepted the credentials.
     */
    public function verify(#[SensitiveParameter] string $principal, #[SensitiveParameter] string $password): bool
    {
        if (
            trim($principal) === ''
            || str_contains($principal, "\0")
            || $password === ''
            || str_contains($password, "\0")
        ) {
            return false;
        }

        $connection = $this->newConnection();

        try {
            try {
                if (
                    !$connection->connect($this->host, $this->port)
                    || !$connection->setOption(LDAP_OPT_PROTOCOL_VERSION, 3)
                    || !$connection->setOption(LDAP_OPT_NETWORK_TIMEOUT, $this->timeout)
                    || !$connection->setOption(LDAP_OPT_TIMEOUT, $this->timeout)
                    || !$connection->setOption(LDAP_OPT_REFERRALS, 0)
                    || !$connection->setOption(LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND)
                    || !$connection->startTLS()
                ) {
                    throw new DirectoryUnavailableException();
                }

                $code = $connection->bindResultCode($principal, $password);
            } finally {
                $connection->close();
            }
        } catch (Throwable) {
            // Includes LDAP clients that do not implement the required certificate validation options.
            throw new DirectoryUnavailableException();
        }

        return match ($code) {
            0 => true,
            49 => false,
            default => throw new DirectoryUnavailableException(),
        };
    }

    /**
     * Creates an unconnected transport for one verification attempt.
     *
     * @return DirectoryConnection Transport with no open LDAP handle.
     */
    protected function newConnection(): DirectoryConnection
    {
        return new DirectoryConnection();
    }
}
