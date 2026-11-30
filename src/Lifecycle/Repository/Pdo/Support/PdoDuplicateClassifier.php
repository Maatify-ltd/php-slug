<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Repository\Pdo\Support;

use PDOException;

/** Classifies PDO duplicate-key errors without changing the original exception. */
final class PdoDuplicateClassifier
{
    /**
     * Reports whether the exception is a duplicate-key error for exactly the given unique key.
     *
     * The driver error number must be 1062, as an integer or a numeric string. The key
     * is the quoted name that ends the driver message, in every server message
     * language, so text inside the duplicated value cannot select another key. MySQL
     * qualifies the key with its table name and MariaDB does not; both forms are
     * accepted. When the key cannot be identified, this returns false and the caller
     * keeps the original exception.
     */
    public static function matches(PDOException $exception, string $constraint): bool
    {
        $errorInfo = $exception->errorInfo;
        if (! is_array($errorInfo) || ! array_key_exists(1, $errorInfo)) {
            return false;
        }
        $errorNumber = $errorInfo[1];
        if (! ((is_int($errorNumber) && $errorNumber === 1062) || (is_string($errorNumber) && $errorNumber === '1062'))) {
            return false;
        }

        $detail = array_key_exists(2, $errorInfo) && is_string($errorInfo[2]) && $errorInfo[2] !== ''
            ? $errorInfo[2]
            : $exception->getMessage();
        if (preg_match("/'(?:[^'.]+\\.)?([^'.]+)'\\z/", $detail, $match) !== 1) {
            return false;
        }

        return $match[1] === $constraint;
    }

    private function __construct() {}
}
