<?php

declare(strict_types=1);

namespace yii2\extensions\ldap;

use LDAP\Result;
use LdapRecord\Query\Builder;

use function is_array;
use function is_string;

use const LDAP_CONTROL_PAGEDRESULTS;

/**
 * Rejects incomplete paged results so partial directory reads cannot look like a completed synchronization.
 *
 * @internal
 */
final class ServiceQuery extends Builder
{
    /**
     * Runs an LDAP query and checks the server's paging response when paging is requested.
     *
     * @param string $filter LDAP filter to execute.
     *
     * @throws DirectoryUnavailableException if a requested page fails or does not carry a paging cookie.
     *
     * @return mixed Native search result, unchanged when paging is not requested.
     */
    public function run(string $filter): mixed
    {
        $result = parent::run($filter);

        if (!isset($this->controls[LDAP_CONTROL_PAGEDRESULTS])) {
            return $result;
        }

        $ldap = $this->getConnection()->getLdapConnection();

        if (!$result instanceof Result) {
            throw new DirectoryUnavailableException();
        }

        $response = $ldap->parseResult($result);

        $control = $response === false ? null : ($response->controls[LDAP_CONTROL_PAGEDRESULTS] ?? null);

        $value = is_array($control) ? ($control['value'] ?? null) : null;

        if (
            $response === false
            || $response->failed()
            || (!is_array($value) || !is_string($value['cookie'] ?? null))
        ) {
            $ldap->freeResult($result);

            throw new DirectoryUnavailableException();
        }

        return $result;
    }
}
