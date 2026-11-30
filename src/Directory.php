<?php

declare(strict_types=1);

namespace yii2\extensions\ldap;

use Exception;
use LdapRecord\{Connection,ConnectionManager, Container};
use LdapRecord\Models\{ActiveDirectory, OpenLDAP};
use SensitiveParameter;
use Throwable;
use yii\base\{Application, BaseObject, BootstrapInterface, InvalidConfigException};
use yii2\extensions\ldap\exception\Message;

use function array_key_exists;
use function filter_var;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function preg_match;
use function str_contains;
use function trim;

use const FILTER_FLAG_HOSTNAME;
use const FILTER_VALIDATE_DOMAIN;

/**
 * Registers named service-account connections for native LdapRecord models and explicit membership changes.
 *
 * @phpstan-type Endpoint array{
 *   host: string,
 *   baseDn: string,
 *   username: string,
 *   password: string,
 *   port: int,
 *   timeout: int,
 *   writable: bool
 * }
 */
class Directory extends BaseObject implements BootstrapInterface
{
    /**
     * @var array<array-key, mixed> Trusted application configuration keyed by connection name.
     */
    public array $connections = [];

    /**
     * Registry that owns this component's connections, or null before registration.
     */
    private ConnectionManager|null $manager = null;
    /**
     * @var array<string, array{connection: Connection, writable: bool}> Connections registered by this component.
     */
    private array $registered = [];

    /**
     * Registers this application's connections without replacing any existing connection or changing the default.
     *
     * @throws InvalidConfigException if a name or endpoint is invalid or the name is already registered.
     *
     * @param Application $app Application bootstrapping this component.
     */
    public function bootstrap($app): void
    {
        $manager = Container::getInstance()->getConnectionManager();

        if ($this->manager !== null && $this->manager !== $manager) {
            throw new InvalidConfigException(
                Message::CONNECTION_MANAGER_CHANGED->getMessage(),
            );
        }

        $pending = [];

        foreach ($this->connections as $name => $endpoint) {
            if (!is_string($name) || preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $name) !== 1) {
                throw new InvalidConfigException(
                    Message::CONNECTION_NAME_INVALID->getMessage(),
                );
            }

            $endpoint = self::validateEndpoint($endpoint);

            if ($manager->hasConnection($name)) {
                if (($this->registered[$name]['connection'] ?? null) === $manager->getConnection($name)) {
                    continue;
                }

                throw new InvalidConfigException(
                    Message::CONNECTION_NAME_ALREADY_REGISTERED->getMessage(),
                );
            }

            $pending[$name] = [
                'connection' => $this->createConnection($endpoint),
                'writable' => $endpoint['writable'],
            ];
        }

        foreach ($pending as $name => $registration) {
            $manager->addConnection($registration['connection'], $name);
            $this->registered[$name] = $registration;
            $this->manager = $manager;
        }
    }

    /**
     * Closes this component's open LDAP handles without changing the registry.
     *
     * Subsequent operations reconnect as the original configured service account. Every handle is closed even if one
     * of them fails; the first failure is then rethrown.
     *
     * @throws Throwable if a connection cannot be closed.
     */
    public function disconnect(): void
    {
        $failure = null;

        foreach ($this->registered as $registration) {
            try {
                $registration['connection']->disconnect();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Confirms that a query uses one of this component's read connections.
     *
     * @param string $name Name used to register the connection.
     * @param Connection $connection Connection instance used by the query.
     *
     * @return bool Whether the registry still owns the exact connection and it is not enabled for writes.
     */
    public function isReadConnection(string $name, Connection $connection): bool
    {
        $registration = $this->registered[$name] ?? null;

        $manager = $this->manager;

        if ($manager === null || $manager !== Container::getInstance()->getConnectionManager()) {
            return false;
        }

        return $registration !== null
            && !$registration['writable']
            && $registration['connection'] === $connection
            && $manager->hasConnection($name)
            && $manager->getConnection($name) === $connection;
    }

    /**
     * Adds or removes one direct membership through an explicitly writable connection.
     *
     * Both persisted models must be loaded on that connection and use the same supported schema. This does not change
     * AD primary groups, follow nested groups, replace an entire member list, or delete any directory entry.
     *
     * @param ActiveDirectory\Group|OpenLDAP\Group $group Persisted group to modify.
     * @param ActiveDirectory\User|OpenLDAP\User $user Persisted user whose direct membership is changed.
     * @param bool $member Whether to add the membership instead of removing it.
     *
     * @throws InvalidConfigException if the models or write connection do not meet those requirements.
     * @throws Exception if LdapRecord cannot bind or perform the requested write.
     *
     * @return bool Whether the LDAP modification succeeded.
     */
    public function setMembership(
        ActiveDirectory\Group|OpenLDAP\Group $group,
        ActiveDirectory\User|OpenLDAP\User $user,
        bool $member,
    ): bool {
        $name = $group->getConnectionName();
        $groupDn = $group->getDn();
        $userDn = $user->getDn();
        $registration = $name === null ? null : ($this->registered[$name] ?? null);

        if (
            $registration === null
            || !$registration['writable']
            || $user->getConnectionName() !== $name
            || !$group->exists
            || !$user->exists
            || $groupDn === null
            || $groupDn === ''
            || $userDn === null
            || $userDn === ''
            || str_contains($groupDn, "\0")
            || str_contains($userDn, "\0")
            || ($group instanceof ActiveDirectory\Group) !== ($user instanceof ActiveDirectory\User)
        ) {
            throw new InvalidConfigException(
                Message::MEMBERSHIP_MODELS_INVALID->getMessage(),
            );
        }

        $connection = $registration['connection'];

        $manager = Container::getInstance()->getConnectionManager();

        if (
            !$manager->hasConnection($name)
            || $group->getConnection() !== $connection
            || $user->getConnection() !== $connection
        ) {
            throw new InvalidConfigException(
                Message::MEMBERSHIP_MODELS_NOT_ON_WRITE_CONNECTION->getMessage(),
            );
        }

        $query = $connection->query();

        $attributes = [$group instanceof ActiveDirectory\Group ? 'member' : 'uniquemember' => [$userDn]];

        return $member
            ? $query->add($groupDn, $attributes)
            : $query->remove($groupDn, $attributes);
    }

    /**
     * Releases owned names and closes their handles before the application is recreated.
     *
     * Does not remove another component's replacement connection. Call only after the application
     * has stopped using native LDAP models and queries.
     */
    public function unregister(): void
    {
        $manager = $this->manager;

        if ($manager === null) {
            return;
        }

        foreach ($this->registered as $name => $registration) {
            if ($manager->hasConnection($name) && $manager->getConnection($name) === $registration['connection']) {
                $manager->removeConnection($name);
            }
        }

        try {
            $this->disconnect();
        } finally {
            $this->registered = [];
            $this->manager = null;
        }
    }

    /**
     * Creates an unconnected LdapRecord connection using this package's service-account transport.
     *
     * @param Endpoint $endpoint Validated settings for one connection.
     *
     * @return Connection Service connection with no open LDAP handle.
     */
    protected function createConnection(#[SensitiveParameter] array $endpoint): Connection
    {
        return new ServiceConnection(
            [
                'base_dn' => $endpoint['baseDn'],
                'follow_referrals' => false,
                'hosts' => [$endpoint['host']],
                'password' => $endpoint['password'],
                'port' => $endpoint['port'],
                'timeout' => $endpoint['timeout'],
                'use_starttls' => true,
                'username' => $endpoint['username'],
            ],
            new DirectoryConnection(),
        );
    }

    /**
     * Accepts only an integer that is not below the minimum, without coercing other types.
     *
     * @param mixed $value Candidate setting.
     * @param int $minimum Smallest accepted value.
     *
     * @return bool Whether the setting is an integer at or above the minimum.
     *
     * @phpstan-assert-if-true int $value
     */
    private static function isIntAtLeast(mixed $value, int $minimum): bool
    {
        return is_int($value) && $value >= $minimum;
    }

    /**
     * Accepts only a non-empty string without NUL bytes, which would truncate the value inside the LDAP client.
     *
     * @param mixed $value Candidate setting.
     *
     * @return bool Whether the setting is a non-empty string without NUL bytes.
     *
     * @phpstan-assert-if-true non-empty-string $value
     */
    private static function isText(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && $value !== '' && !str_contains($value, "\0");
    }

    /**
     * Rejects incorrect types rather than allowing PHP to coerce endpoint settings.
     *
     * @param mixed $endpoint Raw connection configuration.
     *
     * @return Endpoint Validated settings with defaults applied.
     *
     * @throws InvalidConfigException if the endpoint or account settings are invalid.
     */
    private static function validateEndpoint(#[SensitiveParameter] mixed $endpoint): array
    {
        if (!is_array($endpoint)) {
            throw new InvalidConfigException(
                Message::ENDPOINT_MUST_BE_ARRAY->getMessage(),
            );
        }

        $host = $endpoint['host'] ?? null;
        $baseDn = $endpoint['baseDn'] ?? null;
        $username = $endpoint['username'] ?? null;
        $password = $endpoint['password'] ?? null;

        $port = array_key_exists('port', $endpoint) ? $endpoint['port'] : 389;
        $timeout = array_key_exists('timeout', $endpoint) ? $endpoint['timeout'] : 5;
        $writable = array_key_exists('writable', $endpoint) ? $endpoint['writable'] : false;

        if (
            !is_string($host)
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || !self::isIntAtLeast($port, 1)
            || $port > 65535
            || !self::isIntAtLeast($timeout, 1)
            || !self::isText($baseDn)
            || trim($baseDn) === ''
            || !self::isText($username)
            || trim($username) === ''
            || !self::isText($password)
            || !is_bool($writable)
        ) {
            throw new InvalidConfigException(
                Message::ENDPOINT_INVALID->getMessage(),
            );
        }

        return [
            'host' => $host,
            'baseDn' => $baseDn,
            'username' => $username,
            'password' => $password,
            'port' => $port,
            'timeout' => $timeout,
            'writable' => $writable,
        ];
    }
}
