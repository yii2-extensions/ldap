<?php

declare(strict_types=1);

namespace yii2\extensions\ldap;

use Closure;
use LdapRecord\LdapRecordException;
use LdapRecord\Models\{ActiveDirectory, Collection, Model, OpenLDAP};
use LdapRecord\Query\Model\Builder;
use yii\base\InvalidConfigException;
use yii2\extensions\ldap\exception\Message;

use function preg_match;

/**
 * Reads explicitly mapped LDAP user attributes in batches and passes them to application-owned persistence.
 */
final class UserSynchronizer
{
    /**
     * Creates a synchronizer restricted to the directory component's registered read connections.
     */
    public function __construct(
        /**
         * @var Directory Component that owns the named read connections.
         */
        private readonly Directory $directory,
    ) {}

    /**
     * Upserts each row using the configured connection name and the directory's stable user identifier.
     *
     * Missing or unreadable attributes are passed as null and all available values retain their native model
     * representation. No local users are deleted. If a read or upsert fails, earlier successful upserts are not rolled
     * back.
     *
     * @param Builder $query User query built on an explicitly named read connection.
     * @param array<non-empty-string, non-empty-string> $attributes Map of application field to LDAP attribute.
     * @param Closure(string, string, array<string, mixed>): void $upsert Persists one user using the connection and
     * GUID as the key.
     * @param int $pageSize LDAP page size; the server must support paged results.
     *
     * @throws InvalidConfigException if the mapping, query, or page size is invalid.
     * @throws DirectoryUnavailableException if a result lacks a stable identifier or paging does not complete.
     * @throws LdapRecordException if LdapRecord cannot bind or query the directory. Upsert exceptions propagate
     * unchanged.
     *
     * @return int Number of users passed successfully to the persistence callback.
     */
    public function sync(Builder $query, array $attributes, Closure $upsert, int $pageSize = 500): int
    {
        $model = $query->getModel();
        $name = $model->getConnectionName();

        if (
            $pageSize < 1
            || $attributes === []
            || (!$model instanceof ActiveDirectory\User && !$model instanceof OpenLDAP\User)
            || $name === null
            || !$this->directory->isReadConnection($name, $query->getQuery()->getConnection())
        ) {
            throw new InvalidConfigException(
                Message::SYNC_SOURCE_INVALID->getMessage(),
            );
        }

        foreach ($attributes as $attribute) {
            if (preg_match('/\A[A-Za-z][A-Za-z0-9-]*\z/', $attribute) !== 1) {
                throw new InvalidConfigException(
                    Message::LDAP_ATTRIBUTE_NAME_INVALID->getMessage(),
                );
            }
        }

        $count = 0;

        (clone $query)->select($attributes)->chunk(
            $pageSize,
            static function (Collection $users) use ($name, $attributes, $upsert, &$count): void {
                foreach ($users as $user) {
                    if (!$user instanceof Model) {
                        throw new DirectoryUnavailableException();
                    }

                    self::upsert($user, $name, $attributes, $upsert);

                    ++$count;
                }
            },
            isCritical: true,
            isolate: true,
        );

        return $count;
    }

    /**
     * Persists one directory user and its mapped attributes.
     *
     * @param Model $user Directory user returned by the current page.
     * @param string $name Name of the LDAP read connection.
     * @param array<string, string> $attributes Map of application field to LDAP attribute.
     * @param Closure(string, string, array<string, mixed>): void $upsert Application persistence callback.
     *
     * @throws DirectoryUnavailableException if the directory entry has no stable identifier.
     */
    private static function upsert(Model $user, string $name, array $attributes, Closure $upsert): void
    {
        $guid = $user->getConvertedGuid();

        if ($guid === null || $guid === '') {
            throw new DirectoryUnavailableException();
        }

        $values = [];

        foreach ($attributes as $field => $attribute) {
            $values[$field] = $user->getAttribute($attribute);
        }

        $upsert($name, $guid, $values);
    }
}
