<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Unit\Persistence\Support;

use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoDuplicateClassifier;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PdoDuplicateClassifierTest extends TestCase
{
    /** @return iterable<string, array{0: PDOException, 1: string, 2: bool}> */
    public static function cases(): iterable
    {
        yield 'MySQL key qualified by table' => [
            self::duplicate("Duplicate entry '1-book' for key 'maa_slug_registry.uk_registry_scope_slug'"),
            'uk_registry_scope_slug',
            true,
        ];
        yield 'MariaDB key without table' => [
            self::duplicate("Duplicate entry '1-book' for key 'uk_registry_scope_slug'"),
            'uk_registry_scope_slug',
            true,
        ];
        yield 'custom table prefix' => [
            self::duplicate("Duplicate entry '7' for key 'tenant_a_slug_scopes.uk_scope_identity'"),
            'uk_scope_identity',
            true,
        ];
        yield 'error number as string' => [
            self::duplicate("Duplicate entry 'k' for key 'uk_operation_key'", '1062'),
            'uk_operation_key',
            true,
        ];
        yield 'duplicated value names another constraint' => [
            self::duplicate("Duplicate entry 'uk_scope_identity' for key 'maa_slug_bindings.uk_binding_identity'"),
            'uk_scope_identity',
            false,
        ];
        yield 'duplicated value contains a key clause' => [
            self::duplicate("Duplicate entry 'x' for key 'uk_operation_key' for key 'maa_slug_operations.uk_operation_binding_idempotency'"),
            'uk_operation_key',
            false,
        ];
        yield 'German server message' => [
            self::duplicate("Doppelter Eintrag '1-book' f\u{00FC}r Schl\u{00FC}ssel 'maa_slug_registry.uk_registry_scope_slug'"),
            'uk_registry_scope_slug',
            true,
        ];
        yield 'French server message' => [
            self::duplicate("Duplicata du champ '1-book' pour la clef 'uk_registry_scope_slug'"),
            'uk_registry_scope_slug',
            true,
        ];
        yield 'constraint name is only a prefix of the key' => [
            self::duplicate("Duplicate entry 'k' for key 'maa_slug_operations.uk_operation_key_v2'"),
            'uk_operation_key',
            false,
        ];
        yield 'constraint name is only a suffix of the key' => [
            self::duplicate("Duplicate entry 'k' for key 'maa_slug_operations.old_uk_operation_key'"),
            'uk_operation_key',
            false,
        ];
        yield 'message without a quoted key' => [
            self::duplicate('Duplicate entry for uk_operation_key'),
            'uk_operation_key',
            false,
        ];
        yield 'other integrity error' => [
            self::duplicate("Cannot add or update a child row for key 'uk_operation_key'", 1452),
            'uk_operation_key',
            false,
        ];
        yield 'missing driver error number' => [
            self::exception(['23000']),
            'uk_operation_key',
            false,
        ];
    }

    #[DataProvider('cases')]
    public function testClassifiesOnlyTheReportedDuplicateKey(PDOException $exception, string $constraint, bool $expected): void
    {
        self::assertSame($expected, PdoDuplicateClassifier::matches($exception, $constraint));
    }

    private static function duplicate(string $detail, int|string $errorNumber = 1062): PDOException
    {
        return self::exception(['23000', $errorNumber, $detail], 'SQLSTATE[23000]: Integrity constraint violation: ' . $errorNumber . ' ' . $detail);
    }

    /** @param array<int, int|string> $errorInfo */
    private static function exception(array $errorInfo, string $message = 'SQLSTATE[23000]'): PDOException
    {
        $exception = new PDOException($message);
        $exception->errorInfo = $errorInfo;

        return $exception;
    }
}
