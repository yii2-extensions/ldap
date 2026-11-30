<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\exception;

use function sprintf;

/**
 * Defines LDAP exception message templates.
 *
 * Use {@see Message::getMessage()} to format the template with `sprintf()` arguments.
 */
enum Message: string
{
    /**
     * Error when the LdapRecord connection manager changed while this directory still owns registrations.
     */
    case CONNECTION_MANAGER_CHANGED = 'Unregister this directory before changing the LDAP connection manager.';

    /**
     * Error when another component already registered the connection name.
     */
    case CONNECTION_NAME_ALREADY_REGISTERED = 'An LDAP connection with this name is already registered.';

    /**
     * Error when a connection name is not a string of letters, digits, underscores or hyphens starting with a letter.
     */
    case CONNECTION_NAME_INVALID = 'Specify a valid LDAP connection name.';

    /**
     * Error when a directory operation fails; it carries no backend diagnostics or credentials.
     */
    case DIRECTORY_UNAVAILABLE = 'The directory operation could not be completed.';

    /**
     * Error when the host, port, timeout, base DN, credentials or writable flag of an endpoint is invalid.
     */
    case ENDPOINT_INVALID = 'Specify a valid LDAP endpoint, base DN, and service-account credentials.';

    /**
     * Error when the settings of a connection are not an array.
     */
    case ENDPOINT_MUST_BE_ARRAY = 'Specify LDAP endpoint settings as an array.';

    /**
     * Error when a synchronization mapping names something other than one explicit LDAP attribute.
     */
    case LDAP_ATTRIBUTE_NAME_INVALID = 'Map only explicit LDAP attribute names.';

    /**
     * Error when the group and user are not persisted models of one schema on a writable connection.
     */
    case MEMBERSHIP_MODELS_INVALID = 'Use persisted models of the same schema on an enabled LDAP write connection.';

    /**
     * Error when the group or user resolves to a connection other than the registered write connection.
     */
    case MEMBERSHIP_MODELS_NOT_ON_WRITE_CONNECTION = 'The models must resolve to the registered LDAP write connection.';

    /**
     * Error when the synchronization query, mapping or page size is invalid.
     */
    case SYNC_SOURCE_INVALID = 'Sync requires a mapped user query on a named LDAP read connection and a positive '
        . 'page size.';

    /**
     * Error when the password verifier host is not a bare hostname.
     */
    case VERIFIER_HOST_INVALID = 'Specify one LDAP hostname without a scheme or port.';

    /**
     * Error when the password verifier port or timeout is out of range.
     */
    case VERIFIER_PORT_OR_TIMEOUT_INVALID = 'Specify a valid LDAP port and a positive network timeout.';

    /**
     * Returns the formatted message string for the error case.
     *
     * @param int|string ...$argument Values to insert into the message template.
     */
    public function getMessage(int|string ...$argument): string
    {
        return sprintf($this->value, ...$argument);
    }
}
