<?php

declare(strict_types=1);

namespace FancySign\Repository;

/** Optional operation-wide transactions; both shipped repositories implement it. */
interface AtomicRepository extends Repository
{
    /**
     * Commit every store write by `$operation`, or roll them all back on a throw.
     * Nested calls must retain the enclosing transaction's rollback boundary.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    public function transaction(callable $operation): mixed;
}
