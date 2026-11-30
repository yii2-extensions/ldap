<?php

declare(strict_types=1);

namespace yii2\extensions\ldap;

use LdapRecord\{Ldap, LdapResultResponse};
use SensitiveParameter;

use function ldap_bind_ext;
use function str_contains;

use const LDAP_OPT_SERVER_CONTROLS;

/**
 * Binds the exact supplied credentials on a LdapRecord transport without dispatching authentication events.
 */
class DirectoryConnection extends Ldap
{
    /**
     * Binds a service account without transforming its password or allowing anonymous fallback.
     *
     * @param string|null $dn Service-account bind name. A missing or empty name is rejected.
     * @param string|null $password Exact password supplied for the bind. A missing or empty password is rejected.
     * @param array<array-key, mixed>|null $controls Optional LDAP request controls.
     *
     * @return LdapResultResponse Parsed bind response after validation.
     *
     * @throws DirectoryUnavailableException If the transport is not secure or the bind cannot be performed.
     */
    public function bind(
        #[SensitiveParameter]
        string|null $dn = null,
        #[SensitiveParameter]
        string|null $password = null,
        array|null $controls = null,
    ): LdapResultResponse {
        $handle = $this->secureHandle();

        if (
            $dn === null
            || $dn === ''
            || str_contains($dn, "\0")
            || $password === null
            || $password === ''
            || str_contains($password, "\0")
        ) {
            throw new DirectoryUnavailableException();
        }

        // LdapRecord 4.1.1 HTML-decodes passwords in simple binds. Pass the original bytes instead.
        $result = @ldap_bind_ext($handle, $dn, $password, $controls);

        $response = $result === false ? false : $this->parseResult($result);

        if ($response === false) {
            throw new DirectoryUnavailableException();
        }

        $this->handleBindResponse($response);

        return $response;
    }

    /**
     * Returns the LDAP result code without interpreting account or server diagnostics.
     *
     * @param string $principal Directory bind name.
     * @param string $password Password to submit unchanged.
     *
     * @throws DirectoryUnavailableException when StartTLS has not completed, or the result cannot be obtained.
     *
     * @return int LDAP result code; empty or NUL-containing credentials are treated as invalid credentials (49).
     */
    public function bindResultCode(#[SensitiveParameter] string $principal, #[SensitiveParameter] string $password): int
    {
        $handle = $this->secureHandle();

        if ($principal === '' || $password === '' || str_contains($principal, "\0") || str_contains($password, "\0")) {
            return 49;
        }

        $result = @ldap_bind_ext($handle, $principal, $password);

        $response = $result === false ? false : $this->parseResult($result);

        if ($response === false) {
            throw new DirectoryUnavailableException();
        }

        return $response->errorCode;
    }

    /**
     * Opens a new handle after discarding the previous one, so its TLS state never carries over.
     *
     * @param array<array-key, mixed>|string $hosts Directory host or hosts.
     * @param int $port Directory port.
     * @param string|null $protocol URI scheme prefix, or `null` for the transport default.
     *
     * @return bool Whether a handle was allocated.
     */
    public function connect(array|string $hosts = [], int $port = 389, string|null $protocol = null): bool
    {
        $this->close();

        return parent::connect($hosts, $port, $protocol);
    }

    /**
     * Refuses to continue an operation if its requested server controls cannot be installed.
     *
     * @param int $option LDAP option identifier.
     * @param mixed $value Value accepted by that LDAP option.
     *
     * @throws DirectoryUnavailableException when the LDAP client rejects the server controls.
     *
     * @return bool Whether the option was set.
     */
    public function setOption(int $option, mixed $value): bool
    {
        $set = parent::setOption($option, $value);

        if (!$set && $option === LDAP_OPT_SERVER_CONTROLS) {
            throw new DirectoryUnavailableException();
        }

        return $set;
    }

    /**
     * Gets the native handle only while the transport is secured.
     *
     * @throws DirectoryUnavailableException if no verified StartTLS session is open.
     *
     * @return \LDAP\Connection Open LDAP handle after verified StartTLS.
     */
    private function secureHandle(): \LDAP\Connection
    {
        $handle = $this->getConnection();

        if (!$this->isSecure() || $handle === null) {
            throw new DirectoryUnavailableException();
        }

        return $handle;
    }
}
