<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Integration\Persistence\Support;

use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoDuplicateClassifier;
use Maatify\Slug\Tests\Integration\Schema\MySqlIntegrationTestCase;
use PDOException;

/** Classifies duplicate-key errors raised by the configured MySQL or MariaDB server. */
final class PdoDuplicateClassificationTest extends MySqlIntegrationTestCase
{
    public function testIdentifiesTheViolatedKeyFromTheServerMessage(): void
    {
        $exception = $this->duplicateScope('catalog');

        self::assertTrue(PdoDuplicateClassifier::matches($exception, 'uk_scope_identity'));
        self::assertFalse(PdoDuplicateClassifier::matches($exception, 'uk_binding_identity'));
    }

    public function testIgnoresAnotherKeyNameInsideTheDuplicatedValue(): void
    {
        $exception = $this->duplicateScope('uk_binding_identity');

        self::assertFalse(PdoDuplicateClassifier::matches($exception, 'uk_binding_identity'));
        self::assertTrue(PdoDuplicateClassifier::matches($exception, 'uk_scope_identity'));
    }

    public function testIdentifiesTheKeyFromALocalizedServerMessage(): void
    {
        $this->pdo->exec("SET SESSION lc_messages = 'de_DE'");
        try {
            $exception = $this->duplicateScope('lokalisiert');
        } finally {
            $this->pdo->exec("SET SESSION lc_messages = 'en_US'");
        }

        $detail = $exception->errorInfo[2] ?? null;
        self::assertIsString($detail);
        self::assertStringNotContainsString(' for key ', $detail);
        self::assertTrue(PdoDuplicateClassifier::matches($exception, 'uk_scope_identity'));
        self::assertFalse(PdoDuplicateClassifier::matches($exception, 'uk_binding_identity'));
    }

    private function duplicateScope(string $namespace): PDOException
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO maa_slug_scopes (namespace, locale_key, context_key, profile_key, created_at, updated_at) '
            . "VALUES (:namespace, '', '', 'ascii-v1', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
        );
        $insert->execute(['namespace' => $namespace]);

        try {
            $insert->execute(['namespace' => $namespace]);
        } catch (PDOException $exception) {
            return $exception;
        }

        self::fail('The second Scope insert must violate uk_scope_identity.');
    }
}
