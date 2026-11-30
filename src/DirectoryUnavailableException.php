<?php

declare(strict_types=1);

namespace yii2\extensions\ldap;

use RuntimeException;
use yii2\extensions\ldap\exception\Message;

/**
 * Signals an operational directory failure without exposing backend diagnostics or the submitted credentials.
 */
final class DirectoryUnavailableException extends RuntimeException
{
    /**
     * Creates an exception with a generic message safe to expose to application callers.
     */
    public function __construct()
    {
        parent::__construct(
            Message::DIRECTORY_UNAVAILABLE->getMessage(),
        );
    }
}
