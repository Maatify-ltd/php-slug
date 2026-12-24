<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Integration\Persistence\Support;

use Maatify\Slug\Canonicalization\Exception\SlugRuntimeCompatibilityException;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoCapabilityGuard;
use Maatify\Slug\Tests\Integration\Schema\MySqlIntegrationTestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * Verifies that the installed-schema probe trusts only the row it inserted.
 *
 * The probe runs inside a Host transaction on a connection whose reported insert
 * identity is replaced, so the real server executes every probe statement.
 */
final class PdoSchemaProbeIdentityTest extends MySqlIntegrationTestCase
{
    /** @return iterable<string, array{0: string}> */
    public static function identities(): iterable
    {
        yield 'identity of an existing Host row' => ['{host}'];
        yield 'numeric prefix of an existing Host row' => ['{host}abc'];
        yield 'unsigned value beyond the PHP integer range' => ['18446744073709551615'];
        yield 'zero' => ['0'];
        yield 'empty' => [''];
        yield 'no identity' => ['false'];
    }

    #[DataProvider('identities')]
    public function testRejectsAnIdentityThatIsNotTheProbeRow(string $identity): void
    {
        $pdo = $this->probeConnection();
        $pdo->beginTransaction();

        try {
            $pdo->exec(
                'INSERT INTO maa_slug_scopes (namespace, locale_key, context_key, profile_key, created_at, updated_at) '
                . "VALUES ('host-scope', '', '', 'ascii-v1', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
            );
            $hostId = (int) $pdo->lastInsertId();
            $pdo->reportedIdentity = $identity === 'false' ? false : str_replace('{host}', (string) $hostId, $identity);
            $failure = null;

            try {
                (new ReflectionMethod(PdoCapabilityGuard::class, 'probeInstalledSchemaCapabilities'))
                    ->invoke(new PdoCapabilityGuard($pdo));
            } catch (SlugRuntimeCompatibilityException $exception) {
                $failure = $exception;
            }

            self::assertNotNull($failure, 'The schema probe must reject an identity that does not belong to its own row.');
            self::assertSame('Package schema did not return a valid scope identity.', $failure->getMessage());
            self::assertTrue($pdo->inTransaction());
            self::assertSame(
                [['id' => $hostId, 'namespace' => 'host-scope']],
                self::rows($pdo, 'SELECT id, namespace FROM maa_slug_scopes ORDER BY id'),
            );
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function siblingDimensions(): iterable
    {
        yield 'another locale' => ['sibling', ''];
        yield 'another context' => ['', 'sibling'];
    }

    #[DataProvider('siblingDimensions')]
    public function testRejectsARowThatSharesOnlyTheProbeNamespace(string $locale, string $context): void
    {
        $pdo = $this->probeConnection();
        $pdo->beginTransaction();

        try {
            $pdo->exec(
                'INSERT INTO maa_slug_scopes (namespace, locale_key, context_key, profile_key, created_at, updated_at) '
                . "VALUES ('host-scope', '', '', 'ascii-v1', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
            );
            $pdo->siblingDimensions = [$locale, $context];
            $failure = null;

            try {
                (new ReflectionMethod(PdoCapabilityGuard::class, 'probeInstalledSchemaCapabilities'))
                    ->invoke(new PdoCapabilityGuard($pdo));
            } catch (SlugRuntimeCompatibilityException $exception) {
                $failure = $exception;
            }

            self::assertNotNull($failure, 'The schema probe must reject a row that differs in locale or context.');
            self::assertSame('Package schema did not return a valid scope identity.', $failure->getMessage());
            self::assertTrue($pdo->inTransaction());
            self::assertSame([['namespace' => 'host-scope']], self::rows($pdo, 'SELECT namespace FROM maa_slug_scopes'));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function testAcceptsTheIdentityOfTheProbeRow(): void
    {
        $pdo = $this->probeConnection();
        $pdo->beginTransaction();

        try {
            (new ReflectionMethod(PdoCapabilityGuard::class, 'probeInstalledSchemaCapabilities'))
                ->invoke(new PdoCapabilityGuard($pdo));

            self::assertTrue($pdo->inTransaction());
            self::assertSame([['remaining' => 0]], self::rows($pdo, 'SELECT COUNT(*) AS remaining FROM maa_slug_scopes'));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function serverLanguages(): iterable
    {
        foreach (['cs_CZ', 'de_DE', 'en_US', 'hu_HU', 'ja_JP', 'sk_SK'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('serverLanguages')]
    public function testAcceptsLocalizedServerMessages(string $locale): void
    {
        $pdo = $this->probeConnection();
        $pdo->exec(sprintf("SET SESSION lc_messages = '%s'", $locale));
        $pdo->beginTransaction();

        try {
            (new ReflectionMethod(PdoCapabilityGuard::class, 'probeInstalledSchemaCapabilities'))
                ->invoke(new PdoCapabilityGuard($pdo));

            self::assertTrue($pdo->inTransaction());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /** @return list<mixed> */
    private static function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    private function probeConnection(): SchemaProbeIdentityPdo
    {
        $configuration = $this->testConfiguration();
        $pdo = new SchemaProbeIdentityPdo(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $configuration['SLUG_TEST_DB_HOST'],
                (int) $configuration['SLUG_TEST_DB_PORT'],
                $configuration['SLUG_TEST_DB_NAME'],
            ),
            $configuration['SLUG_TEST_DB_USER'],
            $configuration['SLUG_TEST_DB_PASSWORD'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
        );
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_bin');

        return $pdo;
    }
}

/** Real PDO connection whose reported insert identity can be replaced after a Host insert. */
final class SchemaProbeIdentityPdo extends PDO
{
    /** Replacement identity; null reports the server value. */
    public string|false|null $reportedIdentity = null;

    /** @var array{0: string, 1: string}|null Locale and context of a sibling row to insert and report. */
    public ?array $siblingDimensions = null;

    public function lastInsertId(?string $name = null): string|false
    {
        if ($this->siblingDimensions !== null) {
            $sibling = $this->prepare(
                'INSERT INTO maa_slug_scopes (namespace, locale_key, context_key, profile_key, created_at, updated_at) '
                . 'SELECT namespace, :locale_key, :context_key, profile_key, created_at, updated_at FROM maa_slug_scopes WHERE id = :id',
            );
            $sibling->execute([
                'locale_key' => $this->siblingDimensions[0],
                'context_key' => $this->siblingDimensions[1],
                'id' => parent::lastInsertId(),
            ]);
        }

        return $this->reportedIdentity ?? parent::lastInsertId($name);
    }
}
