<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Unit\Persistence\Support;

use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoDuplicateClassifier;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PdoDuplicateClassifierTest extends TestCase
{
    /** @return iterable<string, array{0: PDOException, 1: string, 2: string, 3: bool}> */
    public static function cases(): iterable
    {
        yield 'MySQL key qualified by table' => [
            self::duplicate("Duplicate entry '1-book' for key 'maa_slug_registry.uk_registry_scope_slug'"),
            'maa_slug_registry',
            'uk_registry_scope_slug',
            true,
        ];
        yield 'MariaDB key without table' => [
            self::duplicate("Duplicate entry '1-book' for key 'uk_registry_scope_slug'"),
            'maa_slug_registry',
            'uk_registry_scope_slug',
            true,
        ];
        yield 'key qualified by another table' => [
            self::duplicate("Duplicate entry '7' for key 'tenant_a_slug_scopes.uk_scope_identity'"),
            'maa_slug_scopes',
            'uk_scope_identity',
            false,
        ];
        yield 'key qualified by a schema and the table' => [
            self::duplicate("Duplicate entry '7' for key 'other.maa_slug_scopes.uk_scope_identity'"),
            'maa_slug_scopes',
            'uk_scope_identity',
            false,
        ];
        yield 'error number as string' => [
            self::duplicate("Duplicate entry 'k' for key 'uk_operation_key'", '1062'),
            'maa_slug_operations',
            'uk_operation_key',
            true,
        ];
        yield 'duplicated value names another constraint' => [
            self::duplicate("Duplicate entry 'uk_scope_identity' for key 'maa_slug_bindings.uk_binding_identity'"),
            'maa_slug_scopes',
            'uk_scope_identity',
            false,
        ];
        yield 'duplicated value contains a key clause' => [
            self::duplicate("Duplicate entry 'x' for key 'uk_operation_key' for key 'maa_slug_operations.uk_operation_binding_idempotency'"),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
        yield 'German server message' => [
            self::duplicate("Doppelter Eintrag '1-book' f\u{00FC}r Schl\u{00FC}ssel 'maa_slug_registry.uk_registry_scope_slug'"),
            'maa_slug_registry',
            'uk_registry_scope_slug',
            true,
        ];
        yield 'French server message' => [
            self::duplicate("Duplicata du champ '1-book' pour la clef 'uk_registry_scope_slug'"),
            'maa_slug_registry',
            'uk_registry_scope_slug',
            true,
        ];
        yield 'duplicated value contains a localized key clause' => [
            self::duplicate("Zvojen\u{00FD} kl\u{00ED}\u{010D} 'x' (\u{010D}\u{00ED}slo kl\u{00ED}\u{010D}e 'uk_operation_key')' (\u{010D}\u{00ED}slo kl\u{00ED}\u{010D}e 'uk_operation_binding_idempotency')"),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
        yield 'unknown message that ends with the key' => [
            self::duplicate("Unrecognized text '1-book' about 'uk_registry_scope_slug'"),
            'maa_slug_registry',
            'uk_registry_scope_slug',
            false,
        ];
        yield 'known message followed by other text' => [
            self::duplicate("Duplicate entry '1-book' for key 'uk_registry_scope_slug' and more"),
            'maa_slug_registry',
            'uk_registry_scope_slug',
            false,
        ];
        yield 'MariaDB translation that prints the value as the key' => [
            self::duplicate("Ingizo rudufu '%-.64T' kwa ufunguo wa 'uk_operation_key'"),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
        yield 'constraint name is only a prefix of the key' => [
            self::duplicate("Duplicate entry 'k' for key 'maa_slug_operations.uk_operation_key_v2'"),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
        yield 'constraint name is only a suffix of the key' => [
            self::duplicate("Duplicate entry 'k' for key 'maa_slug_operations.old_uk_operation_key'"),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
        yield 'message without a quoted key' => [
            self::duplicate('Duplicate entry for uk_operation_key'),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
        yield 'other integrity error' => [
            self::duplicate("Cannot add or update a child row for key 'uk_operation_key'", 1452),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
        yield 'missing driver message' => [
            self::exception(['23000', 1062], "Duplicate entry 'k' for key 'uk_operation_key'"),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
        yield 'missing driver error number' => [
            self::exception(['23000']),
            'maa_slug_operations',
            'uk_operation_key',
            false,
        ];
    }

    #[DataProvider('cases')]
    public function testClassifiesOnlyTheReportedDuplicateKey(PDOException $exception, string $table, string $constraint, bool $expected): void
    {
        self::assertSame($expected, PdoDuplicateClassifier::matches($exception, $table, $constraint));
    }

    /**
     * Supplies each message format of the MySQL and MariaDB sources.
     *
     * The first placeholder is the duplicated value and the second is the key name.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function serverMessages(): iterable
    {
        yield 'Chinese' => ["重复条目'%s'键'%s'"];
        yield 'Czech' => ["Zvojený klíč '%s' (číslo klíče '%s')"];
        yield 'Danish' => ["Ens værdier '%s' for indeks '%s'"];
        yield 'Dutch' => ["Dubbele ingang '%s' voor zoeksleutel '%s'"];
        yield 'English' => ["Duplicate entry '%s' for key '%s'"];
        yield 'Estonian' => ["Kattuv väärtus '%s' võtmele '%s'"];
        yield 'French' => ["Duplicata du champ '%s' pour la clef '%s'"];
        yield 'Georgian' => ["დუბლირებული ჩანაწერი '%s' გასაღებისთვის '%s'"];
        yield 'German' => ["Doppelter Eintrag '%s' für Schlüssel '%s'"];
        yield 'Greek' => ["Διπλή εγγραφή '%s' για το κλειδί '%s'"];
        yield 'MariaDB Hungarian' => ["Duplikalt bejegyzes '%s' a '%s' kulcs szerint"];
        yield 'MySQL Hungarian' => ["Duplikalt bejegyzes '%s' a '%s' kulcs szerint."];
        yield 'Italian' => ["Valore duplicato '%s' per la chiave '%s'"];
        yield 'Japanese' => ["'%s' は索引 '%s' で重複しています。"];
        yield 'Korean' => ["중복된 입력 값 '%s': key '%s'"];
        yield 'Norwegian' => ["Like verdier '%s' for nøkkel '%s'"];
        yield 'Norwegian Nynorsk' => ["Like verdiar '%s' for nykkel '%s'"];
        yield 'Polish' => ["Powtórzone wystąpienie '%s' dla klucza '%s'"];
        yield 'Portuguese' => ["Entrada '%s' duplicada para a chave '%s'"];
        yield 'Romanian' => ["Cimpul '%s' e duplicat pentru cheia '%s'"];
        yield 'Russian' => ["Дублирующаяся запись '%s' по ключу '%s'"];
        yield 'Serbian' => ["Dupliran unos '%s' za ključ '%s'"];
        yield 'Slovak' => ["Opakovaný kľúč '%s' (číslo kľúča '%s')"];
        yield 'Spanish' => ["Entrada duplicada '%s' para la clave '%s'"];
        yield 'Swahili' => ["Ingizo rudufu '%s' kwa ufunguo wa '%s'"];
        yield 'Swedish' => ["Dublett '%s' för nyckel '%s'"];
        yield 'Ukrainian' => ["Дублюючий запис '%s' для ключа '%s'"];
    }

    #[DataProvider('serverMessages')]
    public function testIdentifiesTheKeyInEveryServerMessage(string $format): void
    {
        $values = [
            '1-book',
            "it's",
            '',
            'uk_binding_identity',
            'maa_slug_bindings.uk_binding_identity',
            sprintf($format, 'x', 'uk_binding_identity'),
        ];
        foreach ($values as $value) {
            foreach (['uk_scope_identity', 'maa_slug_scopes.uk_scope_identity'] as $key) {
                $exception = self::duplicate(sprintf($format, $value, $key));

                self::assertTrue(PdoDuplicateClassifier::matches($exception, 'maa_slug_scopes', 'uk_scope_identity'));
                self::assertFalse(PdoDuplicateClassifier::matches($exception, 'maa_slug_bindings', 'uk_binding_identity'));
            }
            $exception = self::duplicate(sprintf($format, $value, 'other_table.uk_scope_identity'));
            self::assertFalse(PdoDuplicateClassifier::matches($exception, 'maa_slug_scopes', 'uk_scope_identity'));
        }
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
