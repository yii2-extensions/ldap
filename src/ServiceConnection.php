<?php

declare(strict_types=1);

namespace yii2\extensions\ldap;

use LdapRecord\Auth\Guard;
use LdapRecord\Connection;
use LdapRecord\Events\{Connected, Connecting};
use LdapRecord\LdapInterface;
use LdapRecord\Query\Builder;
use SensitiveParameter;
use Throwable;

use function is_int;
use function is_string;

use const LDAP_OPT_NETWORK_TIMEOUT;
use const LDAP_OPT_PROTOCOL_VERSION;
use const LDAP_OPT_REFERRALS;
use const LDAP_OPT_TIMEOUT;
use const LDAP_OPT_X_TLS_DEMAND;
use const LDAP_OPT_X_TLS_REQUIRE_CERT;

/**
 * Opens a service-account connection only after requiring and establishing verified StartTLS.
 */
final class ServiceConnection extends Connection
{
    /**
     * Creates a guard without sending service credentials to global authentication event listeners.
     *
     * @throws DirectoryUnavailableException if the connection cannot establish verified StartTLS.
     *
     * @return Guard Authentication guard for this connection.
     */
    public function auth(): Guard
    {
        $ldap = $this->getLdapConnection();

        if (!$ldap->isSecure()) {
            $this->initialize();
        }

        return new Guard($ldap, $this->getConfiguration());
    }

    /**
     * Establishes a bound session or fails outside the native query retry handler.
     *
     * @throws DirectoryUnavailableException if the service account could not bind.
     *
     * @param string|null $username Explicit bind name. When both arguments are null, uses the configured account.
     * @param string|null $password Password corresponding to the explicit bind name.
     */
    public function connect(string|null $username = null, #[SensitiveParameter] string|null $password = null): void
    {
        try {
            $this->dispatch(new Connecting($this));

            if ($username === null && $password === null) {
                $this->auth()->bindAsConfiguredUser();
            } else {
                $this->auth()->bind($username, $password);
            }

            $this->dispatch(new Connected($this));
        } catch (Throwable) {
            $this->disconnect();

            throw new DirectoryUnavailableException();
        }
    }

    /**
     * Sets options on the specific LDAP handle, not on the process-wide defaults.
     *
     * @throws DirectoryUnavailableException if StartTLS or a required option fails.
     */
    public function initialize(): void
    {
        $ldap = $this->getLdapConnection();
        $configuration = $this->getConfiguration();

        $port = $configuration->get('port');

        try {
            if (
                is_int($port)
                && $ldap->connect($this->host, $port, LdapInterface::PROTOCOL)
                && $ldap->setOption(LDAP_OPT_PROTOCOL_VERSION, 3)
                && $ldap->setOption(LDAP_OPT_NETWORK_TIMEOUT, $configuration->get('timeout'))
                && $ldap->setOption(LDAP_OPT_TIMEOUT, $configuration->get('timeout'))
                && $ldap->setOption(LDAP_OPT_REFERRALS, 0)
                && $ldap->setOption(LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND)
                && $ldap->startTLS()
            ) {
                return;
            }
        } catch (Throwable) {
            // Do not expose driver diagnostics from security setup.
        }

        $this->disconnect();

        throw new DirectoryUnavailableException();
    }

    /**
     * Creates the native query builder with strict paged-result handling.
     *
     * @return Builder Query builder configured with this connection's base DN and cache.
     */
    public function query(): Builder
    {
        $baseDn = $this->getConfiguration()->get('base_dn');

        return (new ServiceQuery($this))
            ->setCache($this->getCache())
            ->setBaseDn(is_string($baseDn) ? $baseDn : null);
    }
}
