<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Integration\Persistence\Support;

use Maatify\Slug\Canonicalization\Service\SlugProfileRegistry;
use Maatify\Slug\Canonicalization\ValueObject\Slug;
use Maatify\Slug\Canonicalization\ValueObject\SlugProfileKey;
use Maatify\Slug\Factory\SlugEngineFactory;
use Maatify\Slug\Lifecycle\Command\AssignExactCommand;
use Maatify\Slug\Lifecycle\DTO\AuditContextDTO;
use Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO;
use Maatify\Slug\Lifecycle\Enum\RegistryRoleEnum;
use Maatify\Slug\Lifecycle\Repository\Pdo\Registry\PdoRegistryRepository;
use Maatify\Slug\Lifecycle\Repository\Pdo\Scope\PdoScopeRepository;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoCapabilityGuard;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoDuplicateClassifier;
use Maatify\Slug\Lifecycle\Repository\Registry\RegistryClaimRecord;
use Maatify\Slug\Lifecycle\ValueObject\EntityReference;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;
use Maatify\Slug\Tests\Integration\Schema\MySqlIntegrationTestCase;
use Maatify\Slug\Tests\Unit\Allocation\TestReservedSlugPolicy;
use Maatify\Slug\Tests\Unit\Allocation\TestSlugProfile;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Classifies duplicate-key errors raised by the configured MySQL or MariaDB server. */
final class PdoDuplicateClassificationTest extends MySqlIntegrationTestCase
{
    public function testIdentifiesTheViolatedKeyFromTheServerMessage(): void
    {
        $exception = $this->duplicateScope('catalog');

        self::assertTrue(PdoDuplicateClassifier::matches($exception, 'maa_slug_scopes', 'uk_scope_identity'));
        self::assertFalse(PdoDuplicateClassifier::matches($exception, 'maa_slug_bindings', 'uk_binding_identity'));
    }

    public function testIgnoresAnotherKeyNameInsideTheDuplicatedValue(): void
    {
        $exception = $this->duplicateScope('uk_binding_identity');

        self::assertFalse(PdoDuplicateClassifier::matches($exception, 'maa_slug_bindings', 'uk_binding_identity'));
        self::assertTrue(PdoDuplicateClassifier::matches($exception, 'maa_slug_scopes', 'uk_scope_identity'));
    }

    /** @return iterable<string, array{0: string, 1: non-empty-string}> */
    public static function locales(): iterable
    {
        yield 'Czech' => ['cs_CZ', "Zvojen\u{00FD}"];
        yield 'Danish' => ['da_DK', 'Ens '];
        yield 'Dutch' => ['nl_NL', 'Dubbele '];
        yield 'English' => ['en_US', 'Duplicate '];
        yield 'Estonian' => ['et_EE', 'Kattuv '];
        yield 'French' => ['fr_FR', 'Duplicata '];
        yield 'German' => ['de_DE', 'Doppelter '];
        yield 'Greek' => ['el_GR', "\u{0394}"];
        yield 'Hungarian' => ['hu_HU', 'Duplikalt '];
        yield 'Italian' => ['it_IT', 'Valore '];
        yield 'Japanese' => ['ja_JP', "'"];
        yield 'Korean' => ['ko_KR', "\u{C911}"];
        yield 'Norwegian' => ['nb_NO', 'Like '];
        yield 'Polish' => ['pl_PL', 'Powt'];
        yield 'Portuguese' => ['pt_PT', 'Entrada '];
        yield 'Romanian' => ['ro_RO', 'Cimpul '];
        yield 'Russian' => ['ru_RU', "\u{0414}"];
        yield 'Serbian' => ['sr_RS', 'Dupliran '];
        yield 'Slovak' => ['sk_SK', 'Opakovan'];
        yield 'Spanish' => ['es_ES', 'Entrada duplicada '];
        yield 'Swedish' => ['sv_SE', 'Dublett '];
        yield 'Ukrainian' => ['uk_UA', "\u{0414}"];
    }

    /** @param non-empty-string $start */
    #[DataProvider('locales')]
    public function testIdentifiesTheKeyFromALocalizedServerMessage(string $locale, string $start): void
    {
        $exceptions = $this->withServerLanguage($locale, fn(): array => [
            $this->duplicateScope('localized'),
            $this->duplicateScope("x' for key 'uk_binding_identity"),
        ]);

        foreach ($exceptions as $exception) {
            $detail = $exception->errorInfo[2] ?? null;
            self::assertIsString($detail);
            self::assertStringStartsWith($start, $detail);
            self::assertTrue(PdoDuplicateClassifier::matches($exception, 'maa_slug_scopes', 'uk_scope_identity'), $detail);
            self::assertFalse(PdoDuplicateClassifier::matches($exception, 'maa_slug_bindings', 'uk_binding_identity'), $detail);
        }
    }

    #[DataProvider('locales')]
    public function testMapsALocalizedClaimDuplicateToALostRace(string $locale): void
    {
        $profiles = new SlugProfileRegistry();
        $profiles->register(new TestSlugProfile());
        $capabilities = new PdoCapabilityGuard($this->pdo);
        $scopes = new PdoScopeRepository($this->pdo, $profiles, $this->clock(), $capabilities);
        $registry = new PdoRegistryRepository($this->pdo, $profiles, $scopes, $this->clock(), $capabilities);

        $second = $this->withServerLanguage($locale, function () use ($profiles, $registry): ?RegistryClaimRecord {
            $engine = SlugEngineFactory::create($this->pdo, $profiles, new TestReservedSlugPolicy(), $this->clock());
            $engine->assignExact(new AssignExactCommand(
                new BindingIdentityDTO(
                    new ScopeProfileRequestDTO(new SlugScope('localized', null, null), new SlugProfileKey('ascii-v1')),
                    new EntityReference('article', 'owner'),
                ),
                'taken',
                null,
                new AuditContextDTO(),
            ));
            $statement = $this->pdo->query('SELECT scope_id, id FROM maa_slug_bindings');
            self::assertNotFalse($statement);
            $row = $statement->fetch(PDO::FETCH_NUM);
            self::assertIsArray($row);
            self::assertIsInt($row[0]);
            self::assertIsInt($row[1]);

            return $registry->insertClaim($row[0], $row[1], Slug::fromProfile(new TestSlugProfile(), 'taken'), RegistryRoleEnum::CurrentCanonical);
        });

        self::assertNull($second);
    }

    /**
     * Runs the action while the server reports errors in the given language.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    private function withServerLanguage(string $locale, callable $action): mixed
    {
        $this->pdo->exec(sprintf("SET SESSION lc_messages = '%s'", $locale));
        try {
            return $action();
        } finally {
            $this->pdo->exec("SET SESSION lc_messages = 'en_US'");
        }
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
