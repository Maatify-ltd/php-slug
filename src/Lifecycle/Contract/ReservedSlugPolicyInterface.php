<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Contract;

use Maatify\Slug\Canonicalization\ValueObject\Slug;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;

/**
 * Host-supplied policy used to reject slugs reserved outside this package.
 *
 * Mutations call the policy inside their database transaction, between a savepoint and its
 * release. Advisory availability checks call it without a savepoint. A policy may query the
 * PDO connection injected into the engine. It must then let database errors propagate, close
 * its results before returning, and leave transaction control to its owner.
 */
interface ReservedSlugPolicyInterface
{
    /**
     * Reports whether a canonical slug is reserved for the supplied scope.
     *
     * If the transaction ends during the call, the mutation stops with
     * SlugTransactionParticipationException even when the policy returns normally. An
     * exception thrown here stops the mutation.
     */
    public function isReserved(SlugScope $scope, Slug $slug): bool;
}
