<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Repository\Pdo\Transaction;

use Maatify\Slug\Canonicalization\ValueObject\Slug;
use Maatify\Slug\Lifecycle\Contract\ReservedSlugPolicyInterface;
use Maatify\Slug\Lifecycle\Exception\SlugTransactionParticipationException;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;

/**
 * Stops a mutation when its transaction ends during the Host reservation policy.
 *
 * A policy that queries the injected PDO can lose the transaction to a deadlock
 * and swallow the error. Later package writes would then autocommit separately.
 */
final readonly class PdoTransactionBoundReservedSlugPolicy implements ReservedSlugPolicyInterface
{
    /** Binds the Host policy to the coordinator that owns the mutation transaction. */
    public function __construct(
        private ReservedSlugPolicyInterface $policy,
        private PdoTransactionCoordinator $transactions,
    ) {}

    /**
     * Returns the Host decision only while the mutation transaction is still in place.
     *
     * @throws SlugTransactionParticipationException If the transaction did not survive the policy call.
     */
    public function isReserved(SlugScope $scope, Slug $slug): bool
    {
        return $this->transactions->callWithinTransaction(fn(): bool => $this->policy->isReserved($scope, $slug));
    }
}
