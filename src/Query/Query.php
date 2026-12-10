<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Expr\Comparison as ExpressionComparison;
use Doctrine\ORM\Query\Expr\From;
use Doctrine\ORM\Query\Expr\Func;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\Query\Lexer;
use Doctrine\ORM\Query\TokenType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\CountWalker;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use InvalidArgumentException;
use LogicException;
use rizwanjiwan\commonorm\Comparison;
use rizwanjiwan\commonorm\JoinType;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Incremental, parameter-bound query shared by explicit generated filter methods.
 * @template T of object
 */
abstract class Query
{
    /** Stay below SQLite's legacy 999-variable limit and keep composite OR expressions bounded. */
    private const int BULK_DELETE_PARAMETER_LIMIT = 900;

    /** Default root window; cursor pagination reads one additional root to detect another batch. */
    private const int DEFAULT_BATCH_SIZE = 500;

    protected readonly EntityManagerInterface $entityManager;
    protected QueryBuilder $query;
    /** Generated filters use this alias; ordinary queries retain the established e alias. */
    protected string $rootAlias = 'e';
    /** Enable Doctrine's identifier window when joins can produce several rows per root model. */
    protected bool $joinsCollection = false;
    private int $parameterNumber = 0;
    /** Separate namespaces let child bindings move to the parent without rewriting DQL. */
    private string $parameterPrefix = 'commonorm_';
    /** Monotonic scope number owned by the outermost query, including nested child scopes. */
    private int $childQueryNumber = 0;
    /** @var array<string, string> Reserved DQL aliases mapped to the child root that owns them. */
    private array $childAliases = [];
    /** The related-only public API lives on generated child subclasses, not ordinary queries. */
    private ?RelatedQueryContext $relatedContext = null;
    /** @var Query<object>|null Unfinished child; keeps the parent's condition ownership fixed. */
    private ?Query $openChildQuery = null;
    /** @var list<string> Ordinary AND conditions. */
    private array $conditions = [];
    /** @var array<string, Orx> Replaceable, named OR expressions. */
    private array $groups = [];
    /** @var array<string, list<string>> Parameters owned by each named group. */
    private array $groupParameters = [];
    /** @var array<string, true> ON/ORDER BY bindings independent of replaceable WHERE groups. */
    private array $persistentParameters = [];
    private ?string $activeGroup = null;

    /** Create the underlying Doctrine query immediately.
     * @param EntityManagerInterface|null $entityManager Explicit manager, or the bound request scope.
     * @return void
     * @throws LogicException If no open request manager is available.
     */
    public function __construct(?EntityManagerInterface $entityManager = null)
    {
        $this->entityManager = $entityManager ?? Scope::manager();
        $this->query = $this->entityManager->createQueryBuilder()->select('e')->from(static::modelClass(), 'e');
    }

    /** Declare the concrete model required by each generated query.
     * @return class-string<T> Mapped application model.
     */
    abstract protected static function modelClass(): string;

    /** Start a fresh concrete query without sharing mutable builder state.
     * @param EntityManagerInterface|null $entityManager Explicit scope, or the current request manager.
     * @return static New concrete query.
     * @throws LogicException If no open manager is bound.
     */
    public static function create(?EntityManagerInterface $entityManager = null): static
    {
        return new static($entityManager);
    }

    /** Snapshot complete entity predicates for a generated aggregate builder without sharing bindings.
     * Ordering-only bindings are removed with ordering on this snapshot. AggregateQuery validates
     * selections, grouping, and joins, then replaces the entity bounds.
     * @return QueryBuilder Independent builder on the same manager and connection.
     * @throws LogicException If scopes are unfinished, this is a child, or collection pagination is enabled.
     */
    protected function aggregateBuilder(): QueryBuilder
    {
        $copy = clone $this;
        if ($copy->joinsCollection) { throw new LogicException('Aggregate input cannot use collection pagination or multiplying joins.'); }
        $copy->removeOrdering();
        return $copy->query;
    }

    /** Copy bindings and named groups as well as the Doctrine builder.
     * Custom expression trees are captured as strings when appended, so their mutable child objects
     * cannot be shared by this query and its clone. Immutable date binding values can remain shared.
     * @return void
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     */
    public function __clone()
    {
        $this->assertGroupComplete();
        $this->query = clone $this->query;
        $parameters = new ArrayCollection();
        foreach ($this->query->getParameters() as $parameter) {
            $parameters->add(new Parameter($parameter->getName(), $parameter->getValue(), $parameter->getType()));
        }
        $this->query->setParameters($parameters);
        foreach ($this->groups as $name => $group) {
            $this->groups[$name] = clone $group;
        }
    }

    /** Fetch models matching the query built so far.
     * @return list<T> Ordered models, respecting an explicit limit.
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     * @throws \Exception If Doctrine cannot execute or hydrate the query.
     */
    public function find(): array
    {
        $this->assertGroupComplete();
        $limit = $this->query->getMaxResults();
        if ($this->joinsCollection && $limit !== null && $limit > 0) {
            return (new OffsetPaginator(true))->paginate($this->query, new Window($this->query->getFirstResult(), $limit))->getItems();
        }
        return $this->query->getQuery()->getResult();
    }

    /** Hydrate models one at a time from one SELECT on an independent query snapshot.
     * Execution starts when consumed. Models remain managed; release them explicitly on a dedicated
     * read manager to bound tracking. The driver may buffer the entire result. Exhaust or release the
     * iterator to free its result cursor, including after early termination. This never flushes,
     * clears, detaches, closes the manager, or changes the source query. Owning to-one joins may fetch.
     * @return iterable<int, T> Single-pass models respecting the source ordering and total limit.
     * @throws LogicException If scopes, selections, joins, or other query shape are unsupported.
     * @throws \Exception If metadata loading, SQL execution, or hydration fails.
     */
    public function iterate(): iterable
    {
        $copy = clone $this;
        $copy->prepareIteration(false);
        return $copy->iterateModels();
    }

    /** Read forward through bounded SELECTs without COUNT or OFFSET queries.
     * Each SELECT reads at most batchSize + 1 roots. A single integer/string scalar primary key
     * completes nonnullable root-field ordering, defaulting to primary-key ASC. The source limit caps
     * the total returned models. Continuation values are captured before yielding, so caller edits
     * cannot change the next cursor. Concurrent database changes are not a fixed snapshot; keep
     * ordering fields immutable during traversal. The caller must clear a dedicated read manager
     * and release each batch to bound tracking. No manager state or transaction is changed here.
     * @param int $batchSize Positive root window smaller than PHP_INT_MAX to allow one lookahead row.
     * @return iterable<int, list<T>> Single-pass, nonempty model batches; empty input yields no batches.
     * @throws InvalidArgumentException If the batch size cannot accommodate a lookahead row.
     * @throws LogicException If scopes, keys, ordering, selections, joins, or query shape are unsupported.
     * @throws \Exception If metadata loading, SQL execution, conversion, or hydration fails.
     */
    public function batches(int $batchSize = self::DEFAULT_BATCH_SIZE): iterable
    {
        $copy = clone $this;
        $copy->prepareIteration(true);
        return new BatchIterator($copy->query, $batchSize);
    }

    /** Validate entity traversal without changing selections, bindings, or accepted join conditions.
     * Both paths require one complete root and mapped owning to-one joins. Batches additionally
     * require an unambiguous scalar cursor and comparable nonnullable root fields. Keeping this
     * validation local avoids changing the separate rules for aggregates and bulk deletion.
     * @param bool $batched Whether to validate and complete keyset ordering on this execution clone.
     * @return void
     * @throws LogicException If the source shape or cursor ordering is unsupported.
     * @throws \Exception If root or joined metadata cannot be loaded.
     */
    private function prepareIteration(bool $batched): void
    {
        $metadata = $this->entityManager->getClassMetadata(static::modelClass());
        $roots = $this->query->getDQLPart('from');
        if ($this->joinsCollection || !str_starts_with($this->query->getDQL(), 'SELECT ')
            || count($roots) !== 1 || !$roots[0] instanceof From || $roots[0]->getAlias() !== $this->rootAlias
            || $roots[0]->getFrom() !== static::modelClass() || $roots[0]->getIndexBy() !== null
            || $this->query->getFirstResult() !== 0 || ($this->query->getMaxResults() ?? 0) < 0
            || !$metadata->isInheritanceTypeNone() || $this->query->getDQLPart('groupBy') !== []
            || $this->query->getDQLPart('having') !== null || $this->query->getHints() !== []) {
            throw new LogicException('Iteration requires a single-root entity SELECT without offsets, collection pagination, grouping, indexing, inheritance, or query hints.');
        }
        $aliases = [$this->rootAlias => $metadata];
        foreach ($this->query->getDQLPart('join') as $joins) {
            foreach ($joins as $join) {
                if (!$join instanceof Join || $join->getIndexBy() !== null) {
                    throw new LogicException('Iteration supports only mapped owning to-one joins without indexing.');
                }
                $path = explode('.', $join->getJoin());
                $parent = $aliases[$path[0]] ?? null;
                if (count($path) !== 2 || $parent === null || !$parent->hasAssociation($path[1])
                    || !$parent->getAssociationMapping($path[1])->isToOneOwningSide()) {
                    throw new LogicException('Iteration supports only mapped owning to-one joins without indexing.');
                }
                $aliases[$join->getAlias()] = $this->entityManager->getClassMetadata($parent->getAssociationTargetClass($path[1]));
            }
        }
        $selected = [];
        foreach ($this->query->getDQLPart('select') as $selection) {
            foreach ($selection->getParts() as $part) {
                if (!isset($aliases[$part])) { throw new LogicException('Iteration requires complete root and joined-entity selections.'); }
                $selected[$part] = true;
            }
        }
        if (!isset($selected[$this->rootAlias])) { throw new LogicException('Iteration must select the complete root entity.'); }

        if ($batched) {
            $keys = $metadata->getIdentifierFieldNames();
            $keyTypes = [Types::SMALLINT, Types::INTEGER, Types::BIGINT, Types::STRING, Types::ASCII_STRING, Types::GUID];
            if (count($keys) !== 1 || !$metadata->hasField($keys[0]) || $metadata->getFieldMapping($keys[0])->enumType !== null
                || !in_array($metadata->getTypeOfField($keys[0]), $keyTypes, true)) {
                throw new LogicException('Batches require a single integer/string scalar primary key.');
            }
            foreach ($this->query->getParameters() as $parameter) {
                if (str_starts_with((string) $parameter->getName(), 'dctrn_cursor_')) {
                    throw new LogicException('Batch query parameters cannot use Doctrine\'s reserved dctrn_cursor_ prefix.');
                }
            }
            $ordered = [];
            // Doctrine infers cursor binding types from converted PHP values. Float-to-string
            // rounding (also possible for SQLite NUMERIC/DECIMAL storage) can move a pivot and
            // repeat/skip rows, so approximate numeric ordering is deliberately excluded here.
            $sortTypes = [...$keyTypes, Types::BOOLEAN,
                Types::DATE_MUTABLE, Types::DATE_IMMUTABLE, Types::DATETIME_MUTABLE, Types::DATETIME_IMMUTABLE,
                Types::DATETIMETZ_MUTABLE, Types::DATETIMETZ_IMMUTABLE, Types::TIME_MUTABLE, Types::TIME_IMMUTABLE];
            foreach ($this->query->getDQLPart('orderBy') as $ordering) {
                if (!$ordering instanceof OrderBy) { throw new LogicException('Batches require nonnullable mapped root-field ordering.'); }
                foreach ($ordering->getParts() as $part) {
                    if (!preg_match('/^'.preg_quote($this->rootAlias, '/').'\.([A-Za-z_][A-Za-z0-9_]*) (ASC|DESC)$/D', $part, $match)
                        || !$metadata->hasField($match[1])) {
                        throw new LogicException('Batches require nonnullable mapped root-field ordering.');
                    }
                    $field = $metadata->getFieldMapping($match[1]);
                    if ($field->nullable || $field->enumType !== null || isset($ordered[$match[1]])
                        || !in_array($field->type, $sortTypes, true)) {
                        throw new LogicException('Batches require distinct, nonnullable root fields with supported scalar ordering types.');
                    }
                    $ordered[$match[1]] = true;
                }
            }
            if (!isset($ordered[$keys[0]])) { $this->query->addOrderBy($this->rootAlias.'.'.$keys[0], 'ASC'); }
        }
    }

    /** Defer opening the single result until consumption and delegate cursor cleanup to Doctrine.
     * The inner generator frees its DBAL result in finally when exhausted, failed, or released.
     * @return iterable<int, T> Models from this validated snapshot; a zero limit executes no SELECT.
     * @throws \Exception If query execution or hydration fails.
     */
    private function iterateModels(): iterable
    {
        if ($this->query->getMaxResults() !== 0) { yield from $this->query->getQuery()->toIterable(); }
    }

    /** Remove matching models through Doctrine so lifecycle hooks and mapped cascades still run.
     * Like repository save/remove, this flushes the manager's entire pending unit of work once.
     * @return int Number of selected root models removed, respecting an explicit query limit.
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     * @throws \Exception If selection, removal, a lifecycle hook, or the flush fails. Writes are never retried.
     */
    public function delete(): int
    {
        $models = $this->find();
        foreach ($models as $model) { $this->entityManager->remove($model); }
        $this->entityManager->flush();
        return count($models);
    }

    /** Delete a bounded identifier window without loading models or flushing managed changes.
     * Supports scalar single/composite keys, owning to-one joins, and root field/foreign-key ordering.
     * Missing identifier sort fields are appended as ascending tie breakers on an execution clone.
     * ORM load/removal events, removal cascades, and implicit version checks are bypassed; database
     * constraints and database cascades still apply. The manager must be empty by default. Use a
     * dedicated manager and close it afterwards, or explicitly accept stale existing objects.
     * The caller's transaction is retained. Otherwise this call owns one transaction for the whole
     * batch, including all chunks. A caller-owned transaction must be rolled back by its caller
     * after a failure; this method never retries a write, flushes, clears, or detaches objects.
     * @param bool $allowStaleManagedState Whether to preserve existing managed/pending objects even
     *     though deleted rows leave those objects stale. Discard or reconcile affected state before reuse.
     * @return int Actual root rows deleted, excluding database cascades; concurrent removals may
     *     reduce this below the selected count. limit(0) returns zero without executing SQL.
     * @throws LogicException If query bounds are missing/negative, it has an unsupported shape or unfinished
     *     scope, its aliases collide, or its manager contains managed/pending state without explicit permission.
     * @throws \Exception If metadata loading, conversion, selection, deletion, or a transaction fails.
     */
    public function deleteBulk(bool $allowStaleManagedState = false): int
    {
        $copy = clone $this;
        $metadata = $this->entityManager->getClassMetadata(static::modelClass());
        $copy->prepareBulkDeleteSelection($metadata);
        if ($copy->query->getMaxResults() === 0) { return 0; }

        $work = $this->entityManager->getUnitOfWork();
        if (!$allowStaleManagedState && ($work->size() !== 0 || $work->getScheduledEntityInsertions() !== []
            || $work->getScheduledEntityUpdates() !== [] || $work->getScheduledEntityDeletions() !== []
            || $work->getScheduledCollectionUpdates() !== [] || $work->getScheduledCollectionDeletions() !== [])) {
            throw new LogicException('Bulk deletion requires an empty manager or allowStaleManagedState: true.');
        }

        $connection = $this->entityManager->getConnection();
        $ownsTransaction = !$connection->isTransactionActive();
        if ($ownsTransaction) { $connection->beginTransaction(); }
        try {
            // Array hydration converts scalar keys through their mapped DBAL types, including enums.
            // Scalar hydration alone can leave physical values that cannot be rebound as public values.
            $identifiers = $copy->query->getQuery()->getArrayResult();
            $fields = $metadata->getIdentifierFieldNames();
            $chunkSize = intdiv(self::BULK_DELETE_PARAMETER_LIMIT, count($fields));
            $deletions = [];
            foreach (array_chunk($identifiers, $chunkSize) as $chunk) {
                $delete = $this->entityManager->createQueryBuilder()->delete(static::modelClass(), 'e');
                $tuples = [];
                $singleKeyParameters = [];
                foreach ($chunk as $rowNumber => $identifier) {
                    $components = [];
                    foreach ($fields as $field) {
                        $parameter = 'commonorm_bulk_'.$rowNumber.'_'.$field;
                        $delete->setParameter($parameter, $identifier['commonorm_bulk_'.$field], $metadata->getTypeOfField($field));
                        $components[] = 'e.'.$field.' = :'.$parameter;
                        if (count($fields) === 1) { $singleKeyParameters[] = ':'.$parameter; }
                    }
                    $tuples[] = '('.implode(' AND ', $components).')';
                }
                $delete->where(count($fields) === 1
                    ? 'e.'.$fields[0].' IN ('.implode(', ', $singleKeyParameters).')'
                    : implode(' OR ', $tuples));
                $statement = $delete->getQuery();
                // Compile every generated predicate before the first write. Composite tuples must
                // remain paired; separate IN lists would also delete unselected identifier pairs.
                $statement->getSQL();
                $deletions[] = $statement;
            }
            $removed = 0;
            foreach ($deletions as $statement) { $removed += $statement->execute(); }
            if ($ownsTransaction) { $connection->commit(); }
            return $removed;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $connection->isTransactionActive()) { $connection->rollBack(); }
            throw $exception;
        }
    }

    /** Validate the supported bulk shape, then select complete scalar identifiers on this clone.
     * Root-only ordering remains valid when fetched selections are removed. Owning to-one joins
     * preserve one row per root; arbitrary/collection joins and aggregate selections do not have
     * that guarantee and must fail before any write. Do not reuse this preparation for entity reads.
     * @param ClassMetadata<T> $metadata Root mapping used to validate identifiers and ordering.
     * @return void
     * @throws LogicException If bounds, roots, keys, joins, selections, hints, or ordering are unsupported.
     * @throws \Exception If joined metadata cannot be loaded.
     */
    private function prepareBulkDeleteSelection(ClassMetadata $metadata): void
    {
        $roots = $this->query->getDQLPart('from');
        $limit = $this->query->getMaxResults();
        if ($limit === null || $limit < 0 || $this->query->getFirstResult() < 0 || !str_starts_with($this->query->getDQL(), 'SELECT ')
            || count($roots) !== 1 || !$roots[0] instanceof From || $roots[0]->getAlias() !== 'e'
            || $roots[0]->getFrom() !== static::modelClass() || $roots[0]->getIndexBy() !== null
            || !$metadata->isInheritanceTypeNone() || $this->query->getDQLPart('groupBy') !== []
            || $this->query->getDQLPart('having') !== null || $this->query->getHints() !== []) {
            throw new LogicException('Bulk deletion requires a nonnegative limit/offset and a single-root SELECT without grouping, indexing, inheritance, or query hints.');
        }
        $fields = $metadata->getIdentifierFieldNames();
        if ($fields === [] || count($fields) > self::BULK_DELETE_PARAMETER_LIMIT) {
            throw new LogicException('Bulk deletion requires a complete scalar identifier within the parameter budget.');
        }
        foreach ($fields as $field) {
            if (!$metadata->hasField($field)) {
                throw new LogicException('Bulk deletion does not support association-based identifiers.');
            }
        }

        $aliases = ['e' => $metadata];
        foreach ($this->query->getDQLPart('join') as $joins) {
            foreach ($joins as $join) {
                if (!$join instanceof Join || $join->getIndexBy() !== null || !str_contains($join->getJoin(), '.')) {
                    throw new LogicException('Bulk deletion supports only mapped owning to-one joins without indexing.');
                }
                $path = explode('.', $join->getJoin());
                $parent = $aliases[$path[0]] ?? null;
                if (count($path) !== 2 || $parent === null || !$parent->hasAssociation($path[1])
                    || !$parent->getAssociationMapping($path[1])->isToOneOwningSide()) {
                    throw new LogicException('Bulk deletion supports only mapped owning to-one joins without indexing.');
                }
                $aliases[$join->getAlias()] = $this->entityManager->getClassMetadata($parent->getAssociationTargetClass($path[1]));
            }
        }
        foreach ($this->query->getDQLPart('select') as $selection) {
            foreach ($selection->getParts() as $part) {
                if (!isset($aliases[$part])) {
                    throw new LogicException('Bulk deletion supports only root and joined-entity selections.');
                }
            }
        }
        $orderedFields = [];
        foreach ($this->query->getDQLPart('orderBy') as $ordering) {
            if (!$ordering instanceof OrderBy) { throw new LogicException('Bulk deletion requires explicit root-field ordering.'); }
            foreach ($ordering->getParts() as $part) {
                if (!preg_match('/^(?:e\.([A-Za-z_][A-Za-z0-9_]*)|IDENTITY\(e\.([A-Za-z_][A-Za-z0-9_]*)\)) (ASC|DESC)$/D', $part, $match)) {
                    throw new LogicException('Bulk deletion requires explicit root-field ordering.');
                }
                if ($match[1] !== '') {
                    if (!$metadata->hasField($match[1])) { throw new LogicException('Bulk deletion requires mapped root-field ordering.'); }
                    $orderedFields[] = $match[1];
                } elseif (!$metadata->hasAssociation($match[2]) || !$metadata->getAssociationMapping($match[2])->isToOneOwningSide()) {
                    throw new LogicException('Bulk deletion requires mapped root-field ordering.');
                }
            }
        }
        $selections = [];
        foreach ($fields as $field) {
            $selections[] = 'e.'.$field.' AS commonorm_bulk_'.$field;
            if (!in_array($field, $orderedFields, true)) { $this->query->addOrderBy('e.'.$field, 'ASC'); }
        }
        // Accepted joins cannot multiply roots. Dropping redundant DISTINCT also permits MySQL to
        // order by root fields without adding payload columns to the identifier-only SELECT list.
        $this->query->select(...$selections)->distinct(false);
    }

    /** Fetch the first match without changing the original query's limit.
     * @return T|null First model, or null.
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     * @throws \Exception If query execution fails.
     */
    public function findOne(): ?object
    {
        $copy = clone $this;
        $copy->query->setMaxResults(1);
        return $copy->find()[0] ?? null;
    }

    /** Fetch a required model using the same failure boundary as other query operations.
     * @return T First matching model.
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     * @throws \UnexpectedValueException If there is no match.
     * @throws \Exception If execution fails.
     */
    public function requireOne(): object
    {
        return $this->findOne() ?? throw new \UnexpectedValueException('No '.static::modelClass().' matched the query.');
    }

    /** Test for a match with one scalar SELECT and no entity hydration or collection paginator.
     * Like findOne(), this replaces any limit (including zero) with one and retains the offset.
     * Collection pagination offsets count distinct root identifiers; ordinary reads retain their
     * SQL-row offset policy. Ordering is omitted only on the clone because it cannot change whether
     * a row remains after that offset. Filter/join bindings and the source query stay intact;
     * bindings used only by dropped ordering are removed on the execution clone.
     * @return bool Whether at least one matching row remains after the retained offset.
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     * @throws \Exception If metadata loading, parameter conversion, or query execution fails.
     */
    public function exists(): bool
    {
        $copy = clone $this;
        $metadata = $this->entityManager->getClassMetadata(static::modelClass());
        $fields = [];
        foreach ($metadata->getIdentifierFieldNames() as $field) {
            $fields[] = $metadata->hasAssociation($field) ? 'IDENTITY(e.'.$field.')' : 'e.'.$field;
        }
        // Selecting keys rather than a constant preserves DISTINCT offsets, including composite
        // and derived identifiers. Replacing all fetch selections also prevents related hydration.
        $copy->query->select(...$fields)->setMaxResults(1);
        $copy->removeOrdering();
        if ($copy->joinsCollection) { $copy->query->distinct(); }
        return $copy->query->getQuery()->getScalarResult() !== [];
    }

    /** Count matching root identities in the database independently of ordering, offset, or limit.
     * Ordinary single-root entity queries with scalar keys use Doctrine's direct COUNT(*). Queries
     * with joins, grouping, inheritance, custom selections/hints, or composite/association keys retain
     * its output walker, without loading models or transferring identifier lists to PHP. Filters, typed bindings,
     * and completed named groups remain on the execution clone. Ordering-only bindings are removed
     * with ordering; bindings still used by predicates are retained. Custom GROUP BY/HAVING queries use
     * Doctrine's grouped-result count. Composite-root collection entity pagination remains unsupported.
     * @return int Distinct matching root count, or result-group count for a grouped query.
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     * @throws \Exception If the count query fails.
     */
    public function count(): int
    {
        $copy = clone $this;
        $copy->query->setFirstResult(0)->setMaxResults(null);
        $copy->removeOrdering();
        $metadata = $this->entityManager->getClassMetadata(static::modelClass());
        $roots = $copy->query->getDQLPart('from');
        $selections = $copy->query->getDQLPart('select');
        $identifiers = $metadata->getIdentifierFieldNames();
        // Without multiplying joins or inheritance, each selected root is exactly one physical row.
        // Keep unfamiliar shapes on Doctrine's established wrapper instead of guessing their totals.
        if (!$copy->joinsCollection && str_starts_with($copy->query->getDQL(), 'SELECT ')
            && count($roots) === 1 && $roots[0] instanceof From
            && $roots[0]->getFrom() === static::modelClass() && $roots[0]->getAlias() === $copy->rootAlias
            && $roots[0]->getIndexBy() === null && count($selections) === 1
            && $selections[0]->getParts() === [$copy->rootAlias]
            && $copy->query->getDQLPart('join') === [] && $copy->query->getDQLPart('groupBy') === []
            && $copy->query->getDQLPart('having') === null && $copy->query->getHints() === []
            && $metadata->isInheritanceTypeNone() && count($identifiers) === 1
            && $metadata->hasField($identifiers[0])) {
            // DISTINCT on a single aggregate row is redundant, including when the source requests it.
            $copy->query->distinct(false);
            $copy->query->setHint(CountWalker::HINT_DISTINCT, false);
            return (new OffsetPaginator($copy->joinsCollection, useOutputWalkers: false))->getTotalCount($copy->query);
        }
        return (new OffsetPaginator($this->joinsCollection))->getTotalCount($copy->query);
    }

    /** Fetch one page from a clone so later exports remain unlimited.
     * @param int $page Requested page; Propel mode additionally accepts zero and negative pages.
     * @param int $pageSize Positive maximum result count.
     * @param PaginationMode $mode Strict boundaries by default; opt into legacy endpoint behavior explicitly.
     * @return Page<T> Completed model page.
     * @throws InvalidArgumentException If the page size is not positive, or a strict page is not positive.
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     * @throws \Exception If execution fails.
     */
    public function paginate(int $page, int $pageSize, PaginationMode $mode = PaginationMode::STRICT): Page
    {
        if (($mode === PaginationMode::STRICT && $page < 1) || $pageSize < 1) {
            throw new InvalidArgumentException('Page size must be positive; strict pages must also be positive.');
        }
        $total = $this->count();
        if ($mode === PaginationMode::PROPEL) {
            $page = min($page, $page === 0 ? 0 : (int) ceil($total / $pageSize));
        }
        $copy = clone $this;
        $unlimited = $mode === PaginationMode::PROPEL && $page === 0;
        $copy->query->setFirstResult((max(1, $page) - 1) * $pageSize)->setMaxResults($unlimited ? null : $pageSize);
        return new Page($copy->find(), $page, $pageSize, $total, $mode);
    }

    /** Select distinct root rows when a custom join repeats the same model in the SQL result.
     * @param bool $enabled Whether SQL should remove duplicate selected rows before limiting.
     * @return static This query with its distinct selection policy updated.
     * @throws LogicException If a child is closed or another child scope is unfinished.
     */
    public function distinct(bool $enabled = true): static
    {
        $this->assertMutable();
        $this->query->distinct($enabled);
        return $this;
    }

    /** Page root identifiers before hydrating joins that can multiply rows per model.
     * Doctrine's collection paginator requires a single-column root identifier. For composite roots,
     * use distinct() with a root-only selection or an application-specific query instead.
     * @param bool $enabled Whether limited reads need Doctrine's collection-join pagination strategy.
     * @return static This query; unlimited exports still execute without an identifier window.
     * @throws LogicException If a child is closed or another child scope is unfinished.
     */
    public function withCollectionPagination(bool $enabled = true): static
    {
        $this->assertMutable();
        $this->joinsCollection = $enabled;
        return $this;
    }

    /** Set or clear a query limit.
     * @param int|null $limit Nonnegative limit, or null to clear it.
     * @return static This concrete query.
     * @throws InvalidArgumentException If the limit is negative.
     * @throws LogicException If a child is closed or another child scope is unfinished.
     */
    public function limit(?int $limit): static
    {
        $this->assertMutable();
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('A query limit cannot be negative.');
        }
        $this->query->setMaxResults($limit);
        return $this;
    }

    /** Begin or replace one named OR group without accepting arbitrary operator strings.
     * @param string $name Stable domain-search group name.
     * @return void
     * @throws LogicException If groups are nested, the name is empty, or a child prevents edits.
     */
    protected function beginOrGroup(string $name): void
    {
        $this->assertMutable();
        if ($name === '' || $this->activeGroup !== null) {
            throw new LogicException('OR groups need a nonempty name and cannot be nested.');
        }
        foreach ($this->groupParameters[$name] ?? [] as $parameterName) {
            $parameter = $this->query->getParameter($parameterName);
            if ($parameter !== null) {
                $this->query->getParameters()->removeElement($parameter);
            }
        }
        $this->groups[$name] = new Orx();
        $this->groupParameters[$name] = [];
        $this->activeGroup = $name;
    }

    /** Finish the current OR group and immediately update Doctrine's WHERE expression.
     * @return void
     * @throws LogicException If no group is open or a child prevents edits.
     */
    protected function endOrGroup(): void
    {
        $this->assertMutable();
        if ($this->activeGroup === null) {
            throw new LogicException('No OR group is open.');
        }
        $this->activeGroup = null;
        $this->refreshWhere();
    }

    /** Validate a complete operand before adding its bound condition for a generated field expression.
     * Rejected operands leave predicates, bindings, parameter numbering, and active-group ownership
     * unchanged. Opening/replacing/closing a named group remains a separate caller-owned operation.
     * Standard integer/text lists share one typed array parameter. Types requiring database-value
     * conversion retain individual bindings so enums, dates, and custom types keep their behavior.
     * @param string $field Generated DQL expression; never request input.
     * @param mixed $value Scalar, homogeneous list, or null; LIKE/NOT_LIKE require a string pattern.
     * @param \BackedEnum $comparison Generated project enum or the package's closed comparison enum.
     * @param string $type Registered DBAL binding type.
     * @return void
     * @throws InvalidArgumentException If the complete operand is invalid for the comparison.
     * @throws LogicException If a child is closed or another child scope is unfinished.
     */
    protected function addFilter(string $field, mixed $value, \BackedEnum $comparison, string $type): void
    {
        $this->assertMutable();
        $comparison = Comparison::from($comparison->value);
        if (($comparison === Comparison::LIKE || $comparison === Comparison::NOT_LIKE) && !is_string($value)) {
            throw new InvalidArgumentException('LIKE and NOT_LIKE require string patterns.');
        }
        if ($comparison === Comparison::ISNULL || $comparison === Comparison::ISNOTNULL) {
            if ($value !== null) {
                throw new InvalidArgumentException('Null comparisons require a null value.');
            }
            $condition = $field.' '.$comparison->value;
        } elseif ($value === null) {
            if ($comparison !== Comparison::EQUAL && $comparison !== Comparison::NOT_EQUAL) {
                throw new InvalidArgumentException('Only equality and null operators accept null.');
            }
            $condition = $field.($comparison === Comparison::EQUAL ? ' IS NULL' : ' IS NOT NULL');
        } elseif ($comparison === Comparison::IN || $comparison === Comparison::NOT_IN) {
            if (!is_array($value) || !array_is_list($value)) {
                throw new InvalidArgumentException('IN and NOT_IN require a list.');
            }
            $valueType = null;
            foreach ($value as $item) {
                if ($item === null || is_array($item) || ($valueType !== null && get_debug_type($item) !== $valueType)) {
                    throw new InvalidArgumentException('Comparison lists must be homogeneous and cannot contain null.');
                }
                $valueType = get_debug_type($item);
            }
            // Doctrine scans existing parameters when adding a binding. One parameter per ID
            // makes large membership lists increasingly expensive before SQL even executes.
            // Only bypass per-value conversion for standard types with compatible PHP values.
            $arrayType = match (true) {
                $valueType === 'int' && in_array($type, [Types::INTEGER, Types::SMALLINT], true) => ArrayParameterType::INTEGER,
                in_array($valueType, ['int', 'string'], true) && $type === Types::BIGINT => ArrayParameterType::STRING,
                $valueType === 'string' && in_array($type, [Types::STRING, Types::TEXT, Types::GUID], true) => ArrayParameterType::STRING,
                $valueType === 'string' && $type === Types::ASCII_STRING => ArrayParameterType::ASCII,
                default => null,
            };
            // Validate the complete list before consuming a parameter number or group ownership.
            if ($value === []) {
                $condition = $comparison === Comparison::IN ? '1 = 0' : '1 = 1';
            } elseif ($arrayType !== null) {
                $condition = $field.' '.$comparison->value.' ('.$this->bindValue($value, $arrayType).')';
            } else {
                $parameters = [];
                foreach ($value as $item) {
                    $parameters[] = $this->bindValue($item, $type);
                }
                $condition = $field.' '.$comparison->value.' ('.implode(', ', $parameters).')';
            }
        } else {
            if (is_array($value) && !in_array($type, ['json', 'simple_array'], true)) {
                throw new InvalidArgumentException('Lists require IN or NOT_IN.');
            }
            $condition = $field.' '.$comparison->value.' '.$this->bindValue($value, $type);
        }
        $this->appendCondition($condition);
    }

    /** Append a completed developer-owned DQL predicate to the current group or outer AND.
     * Doctrine's expression builder handles nested AND/OR composition. Capture its rendered DQL now
     * so later mutation of the supplied tree cannot alter stored criteria or an independent clone.
     * Bind caller values with bindValue(); expressions and identifiers must remain developer-owned.
     * @param string|Andx|Orx|ExpressionComparison|Func $condition Complete nonempty DQL predicate.
     * @return void
     * @throws InvalidArgumentException If the supplied predicate is empty or contains only whitespace.
     * @throws LogicException If a child is closed or another child scope is unfinished.
     */
    protected function appendCondition(string|Andx|Orx|ExpressionComparison|Func $condition): void
    {
        $this->assertMutable();
        $condition = (string) $condition;
        if (trim($condition) === '') { throw new InvalidArgumentException('A custom DQL condition cannot be empty.'); }
        if ($this->activeGroup !== null) {
            $this->groups[$this->activeGroup]->add($condition);
        } else {
            $this->conditions[] = $condition;
        }
        $this->refreshWhere();
    }

    /** Bind a value with a unique placeholder and retain ownership by the active named group.
     * Generated and custom conditions share the same counter. Replacing/clearing a group removes
     * its bindings; values bound outside a group remain attached to ordinary AND conditions.
     * Doctrine/DBAL perform the requested conversion when the query executes. Validate application
     * input before binding, and use immutable date values when query clones must remain independent.
     * @param mixed $value Scalar, homogeneous list, immutable date, or another value accepted by the explicit type.
     * @param string|ParameterType|ArrayParameterType $type Registered DBAL conversion name or native scalar/list binding enum.
     * @return string Unique DQL placeholder, including its leading colon, for use in the appended predicate.
     * @throws LogicException If a child is closed or another child scope is unfinished.
     */
    protected function bindValue(mixed $value, string|ParameterType|ArrayParameterType $type): string
    {
        $this->assertMutable();
        do {
            $name = $this->parameterPrefix.$this->parameterNumber++;
        } while ($this->query->getParameter($name) !== null);
        $this->registerParameter($name, $value, $type);
        return ':'.$name;
    }

    /** Register one fresh binding with the current condition owner, including imported child values.
     * @param string $name Collision-checked placeholder name without its leading colon.
     * @param mixed $value Value accepted by the explicit Doctrine binding type.
     * @param string|ParameterType|ArrayParameterType $type Mapped conversion name or native binding enum.
     * @return void
     */
    private function registerParameter(string $name, mixed $value, string|ParameterType|ArrayParameterType $type): void
    {
        $this->query->setParameter($name, $value, $type);
        if ($this->activeGroup !== null) {
            $this->groupParameters[$this->activeGroup][] = $name;
        }
    }

    /** Open a freshly constructed, generated child subtype on this query's own manager.
     * No database metadata or rows are loaded. Alias and binding namespaces are assigned before
     * callers add filters. Constructors that already changed the child query are rejected so their
     * conditions cannot be silently discarded or left pointing at its former root alias.
     * @param Query<object> $child New generated child subtype, extending its concrete entity query.
     * @param string $association Mapped owning child association that points to this model.
     * @param string $parentIdentifier Generated parent identifier for inverse scopes; empty for owning scopes.
     * @param bool $owning Whether traversal follows an association mapped on this parent.
     * @param string|null $alias Optional owning join alias, never caller SQL.
     * @return void
     * @throws LogicException If a child is already open or the supplied child is not a fresh query.
     */
    protected function beginChildQuery(Query $child, string $association, string $parentIdentifier, bool $owning = false, ?string $alias = null): void
    {
        $this->assertMutable();
        if ($child->entityManager !== $this->entityManager || $child->relatedContext !== null
            || $child->conditions !== [] || $child->groups !== [] || $child->query->getParameters()->count() !== 0
            || $child->query->getDQL() !== 'SELECT e FROM '.$child::modelClass().' e'
            || $child->query->getMaxResults() !== null || $child->query->getFirstResult() !== 0
            || $child->query->getHints() !== [] || $child->joinsCollection) {
            throw new LogicException('Child query constructors must leave a fresh query; apply filters after use...Query().');
        }
        $child->rootAlias = $this->reserveChildAlias();
        $child->parameterPrefix = $child->rootAlias.'_';
        $child->query->select($child->rootAlias)->resetDQLPart('from');
        $child->query->from($child::modelClass(), $child->rootAlias);
        $child->relatedContext = new RelatedQueryContext($this, $association, $parentIdentifier, $owning, $child->rootAlias, $alias);
        $this->openChildQuery = $child;
    }

    /** Join one generated owning relationship, retaining stable role aliases and existing join types.
     * @param string $association Mapped owning to-one property supplied by the generator.
     * @param bool $fetch Whether to hydrate the related entity as well as joining it.
     * @param \BackedEnum|null $type Explicit package/project join type, or NULL to reuse/default to LEFT.
     * @param string|null $alias Developer-owned DQL alias, or NULL for the generated role alias.
     * @return void
     * @throws LogicException If scope state, aliases, join type, or fetch ancestry is unsupported.
     * @throws \Exception If association metadata cannot be loaded.
     */
    protected function joinAssociation(string $association, bool $fetch, ?\BackedEnum $type = null, ?string $alias = null): void
    {
        $this->assertMutable();
        $alias ??= $this->associationAlias($association);
        $existing = $this->findAssociationJoin($alias);
        $joinType = $type === null ? ($existing === null ? JoinType::LEFT : JoinType::from($existing->getJoinType())) : JoinType::from($type->value);
        $this->validateAssociationJoin($association, $alias, $joinType, $fetch);
        if ($this->relatedContext?->joinCondition) { throw new LogicException('ON-condition scopes cannot add nested joins.'); }
        if ($fetch && $this->relatedContext?->owning && $this->relatedContext->mode?->isJoin() && !$this->relatedContext->fetch) {
            throw new LogicException('Nested fetching requires every parent scope to select a fetching join mode.');
        }
        $this->mergeAssociationJoin($this->query, new Join($joinType->value, $this->rootAlias.'.'.$association, $alias));
        if ($fetch) { $this->selectJoinedAlias($this->query, $alias); }
    }

    /** Put this owning join scope's local filters in its ON condition rather than WHERE.
     * Conditional joins remain nonfetching so a real relationship cannot be hydrated as absent.
     * @return void
     * @throws LogicException If mode, timing, fetching, eager mapping, or parent group state is incompatible.
     * @throws \Exception If the mapped association metadata cannot be resolved.
     */
    protected function setJoinConditionMode(): void
    {
        $this->assertMutable();
        $context = $this->relatedContext;
        if ($context === null || !$context->owning || !$context->mode?->isJoin() || $context->fetch) {
            throw new LogicException('asJoinCondition() requires a nonfetching owning join mode.');
        }
        $this->assertFreshRelationMode();
        if ($context->parent->activeGroup !== null || $context->parent->isAliasSelected($this->rootAlias)) {
            throw new LogicException('ON conditions cannot belong to a parent WHERE group or a fetched relationship.');
        }
        $mapping = $this->entityManager->getClassMetadata($context->parent::modelClass())->getAssociationMapping($context->association);
        if ($mapping->fetch === ClassMetadata::FETCH_EAGER) { throw new LogicException('EAGER associations cannot have additional ON conditions.'); }
        $context->joinCondition = true;
    }

    /** Require mode selection before owning filters, groups, joins, or ordering assign aliases meaning.
     * @return void
     * @throws LogicException If the owning scope has already accumulated query work.
     */
    private function assertFreshRelationMode(): void
    {
        if ($this->conditions !== [] || $this->groups !== [] || $this->query->getParameters()->count() !== 0
            || $this->query->getDQL() !== 'SELECT '.$this->rootAlias.' FROM '.static::modelClass().' '.$this->rootAlias
            || $this->query->getMaxResults() !== null || $this->query->getFirstResult() !== 0 || $this->query->getHints() !== []) {
            throw new LogicException('Select the owning relationship mode and condition placement before adding filters, groups, joins, or ordering.');
        }
    }

    /** Derive a readable role alias that also distinguishes nested paths and self-relations.
     * @param string $association Generated mapped association name.
     * @return string Alias stable across reopening the same relationship scope.
     */
    private function associationAlias(string $association): string
    {
        return ($this->rootAlias === 'e' ? '' : $this->rootAlias.'_').'related_'.$association;
    }

    /** Find a staged or attached join, including joins on ancestors while a scope is reopened.
     * @param string $alias Exact developer-owned/generated alias being resolved.
     * @return Join|null Existing definition, or NULL if this alias has no join.
     */
    private function findAssociationJoin(string $alias): ?Join
    {
        $found = null;
        foreach ($this->query->getDQLPart('join') as $joins) {
            foreach ($joins as $join) {
                if (strtolower($join->getAlias()) === strtolower($alias)) { $found = $join; }
            }
        }
        return $found ?? $this->relatedContext?->parent->findAssociationJoin($alias);
    }

    /** Check an alias against captured subqueries without confusing a joined scope's staged root.
     * @param string $alias Proposed root-level or nested join alias.
     * @return bool Whether an EXISTS scope has reserved this alias anywhere in the query tree.
     */
    private function isReservedChildAlias(string $alias): bool
    {
        return isset($this->childAliases[strtolower($alias)]) || ($this->relatedContext?->parent->isReservedChildAlias($alias) ?? false);
    }

    /** Determine whether a join alias is already selected, including on an outer staged builder.
     * @param string $alias Mapped association alias whose fetch policy is being checked.
     * @return bool Whether this alias will hydrate a complete entity.
     */
    private function isAliasSelected(string $alias): bool
    {
        $selected = false;
        foreach ($this->query->getDQLPart('select') as $selection) {
            if (in_array($alias, $selection->getParts(), true)) { $selected = true; }
        }
        return $selected || ($this->relatedContext?->parent->isAliasSelected($alias) ?? false);
    }

    /** Validate a mapped to-one path before any join definition or fetch selection is changed.
     * @param string $association Generated owning property on the current model.
     * @param string $alias Proposed association alias, distinct from roots and captured subqueries.
     * @param JoinType $type Explicit INNER/LEFT choice to compare with any existing definition.
     * @param bool $fetch Whether the caller requests complete related-object hydration.
     * @return void
     * @throws LogicException If aliases, relationship cardinality, join types, or conditional fetching conflict.
     * @throws \Exception If association metadata cannot be loaded.
     */
    private function validateAssociationJoin(string $association, string $alias, JoinType $type, bool $fetch): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias) !== 1 || $this->isReservedChildAlias($alias)) {
            throw new LogicException('A join alias must be a valid, unreserved DQL identifier.');
        }
        $scope = $this;
        while ($scope !== null) {
            foreach ($scope->query->getRootAliases() as $root) {
                if (strtolower($root) === strtolower($alias)) { throw new LogicException('A join alias cannot shadow a query root.'); }
            }
            $scope = $scope->relatedContext?->parent;
        }
        $metadata = $this->entityManager->getClassMetadata(static::modelClass());
        if (!$metadata->hasAssociation($association) || !$metadata->getAssociationMapping($association)->isToOneOwningSide()) {
            throw new LogicException('Relationship joins require a mapped owning to-one association.');
        }
        $existing = $this->findAssociationJoin($alias);
        if ($existing !== null && ($existing->getAlias() !== $alias || $existing->getJoin() !== $this->rootAlias.'.'.$association
            || $existing->getJoinType() !== $type->value || $existing->getIndexBy() !== null)) {
            throw new LogicException('A reused join alias must retain its relationship, exact spelling, and explicit join type.');
        }
        if ($fetch && $existing?->getCondition() !== null) { throw new LogicException('Conditionally joined relationships cannot be fetched.'); }
    }

    /** Add a whole-entity selection once without creating duplicate payload columns on repeated calls.
     * @param QueryBuilder $builder Destination builder being assembled or edited.
     * @param string $alias Validated mapped relationship alias.
     * @return void
     */
    private function selectJoinedAlias(QueryBuilder $builder, string $alias): void
    {
        $selected = false;
        foreach ($builder->getDQLPart('select') as $selection) {
            if (in_array($alias, $selection->getParts(), true)) { $selected = true; }
        }
        if (!$selected) { $builder->addSelect($alias); }
    }

    /** Merge immutable join definitions while retaining previously attached ON restrictions.
     * Rebuilding through Doctrine's join methods preserves its alias ownership for nested paths.
     * @param QueryBuilder $builder Private destination builder; callers clone before multi-part attachment.
     * @param Join $incoming New or reopened mapped association join.
     * @return void
     * @throws LogicException If an existing alias represents a different path or join type.
     */
    private function mergeAssociationJoin(QueryBuilder $builder, Join $incoming): void
    {
        $joins = [];
        $replaced = false;
        foreach ($builder->getDQLPart('join') as $parts) {
            foreach ($parts as $existing) {
                $join = $existing;
                if (strtolower($existing->getAlias()) === strtolower($incoming->getAlias())) {
                    if ($existing->getAlias() !== $incoming->getAlias() || $existing->getJoin() !== $incoming->getJoin()
                        || $existing->getJoinType() !== $incoming->getJoinType() || $existing->getIndexBy() !== null) {
                        throw new LogicException('A reused join alias must retain its relationship and explicit join type.');
                    }
                    $old = (string) $existing->getCondition();
                    $new = (string) $incoming->getCondition();
                    $condition = $old === '' ? $new : ($new === '' || $new === $old ? $old : '('.$old.') AND ('.$new.')');
                    $join = new Join($existing->getJoinType(), $existing->getJoin(), $existing->getAlias(), Join::WITH, $condition === '' ? null : $condition);
                    $replaced = true;
                }
                $joins[] = new Join($join->getJoinType(), $join->getJoin(), $join->getAlias(), $join->getConditionType(),
                    $join->getCondition() === null ? null : (string) $join->getCondition(), $join->getIndexBy());
            }
        }
        if (!$replaced) { $joins[] = $incoming; }
        $builder->resetDQLPart('join');
        foreach ($joins as $join) {
            if ($join->getJoinType() === Join::LEFT_JOIN) {
                $builder->leftJoin($join->getJoin(), $join->getAlias(), $join->getConditionType(), $join->getCondition(), $join->getIndexBy());
            } else {
                $builder->innerJoin($join->getJoin(), $join->getAlias(), $join->getConditionType(), $join->getCondition(), $join->getIndexBy());
            }
        }
    }

    /** Attach one complete owning join scope after validating all staged selections, joins, and bindings.
     * Joins and ON bindings persist independently of replaceable parent WHERE groups. WHERE predicates
     * are appended as one complete expression to their current owner; existing conditions never disappear.
     * @param RelatedQueryContext $context Open owning scope with an INNER/LEFT mode already selected.
     * @return void
     * @throws LogicException If the shape, aliases, parameter ownership, or fetching path is invalid.
     * @throws \Exception If joined metadata cannot be loaded.
     */
    private function finishJoinedQuery(RelatedQueryContext $context): void
    {
        $parent = $context->parent;
        $roots = $this->query->getDQLPart('from');
        if (!$context->owning || $parent->openChildQuery !== $this || count($roots) !== 1 || !$roots[0] instanceof From
            || $roots[0]->getFrom() !== static::modelClass() || $roots[0]->getAlias() !== $this->rootAlias || $roots[0]->getIndexBy() !== null
            || !str_starts_with($this->query->getDQL(), 'SELECT ') || $this->query->getMaxResults() !== null || $this->query->getFirstResult() !== 0
            || $this->query->getDQLPart('groupBy') !== [] || $this->query->getDQLPart('having') !== null
            || $this->query->getDQLPart('distinct') || $this->query->getHints() !== [] || $this->joinsCollection) {
            throw new LogicException('Joined scopes require an unbounded entity SELECT without grouping, indexing, DISTINCT, or hints.');
        }
        $parent->validateAssociationJoin($context->association, $this->rootAlias, JoinType::from($context->mode->value), $context->fetch);
        $metadata = $this->entityManager->getClassMetadata(static::modelClass());
        $aliases = [$this->rootAlias => $metadata];
        $nested = [];
        $persistent = $this->persistentParameters;
        foreach ($this->query->getDQLPart('join') as $joins) {
            foreach ($joins as $join) {
                $path = explode('.', $join->getJoin());
                $owner = $aliases[$path[0]] ?? null;
                if (count($path) !== 2 || $owner === null || !$owner->hasAssociation($path[1])
                    || !$owner->getAssociationMapping($path[1])->isToOneOwningSide() || $join->getIndexBy() !== null) {
                    throw new LogicException('Joined scopes support only mapped owning to-one paths.');
                }
                $aliases[$join->getAlias()] = $this->entityManager->getClassMetadata($owner->getAssociationTargetClass($path[1]));
                $nested[] = $join;
                foreach ($this->parameterNames((string) $join->getCondition()) as $name => $present) { $persistent[$name] = true; }
            }
        }
        $fetches = [];
        $selectsRoot = false;
        foreach ($this->query->getDQLPart('select') as $selection) {
            foreach ($selection->getParts() as $part) {
                if (!isset($aliases[$part])) { throw new LogicException('Joined scopes cannot return scalar or partial selections.'); }
                if ($part === $this->rootAlias) { $selectsRoot = true; }
                if ($part !== $this->rootAlias) { $fetches[] = $part; }
            }
        }
        if (!$selectsRoot) { throw new LogicException('Joined scopes must retain their complete target entity selection.'); }
        if ($fetches !== [] && !$context->fetch) { throw new LogicException('Nested fetching requires every parent scope to select a fetching join mode.'); }
        if ($context->joinCondition && ($nested !== [] || $fetches !== [] || $this->query->getDQLPart('orderBy') !== []
            || $context->fetch || $parent->activeGroup !== null || $parent->isAliasSelected($this->rootAlias))) {
            throw new LogicException('ON-condition scopes require local nonfetching predicates outside parent WHERE groups.');
        }
        foreach ($this->query->getParameters() as $parameter) {
            if ($parent->query->getParameter($parameter->getName()) !== null) { throw new LogicException('A relationship parameter collides with an existing parent binding.'); }
        }
        $predicate = $this->query->getDQLPart('where');
        $copy = clone $parent->query;
        $parent->mergeAssociationJoin($copy, new Join($context->mode->value, $parent->rootAlias.'.'.$context->association,
            $this->rootAlias, $context->joinCondition ? Join::WITH : null, $context->joinCondition && $predicate !== null ? (string) $predicate : null));
        foreach ($nested as $join) { $parent->mergeAssociationJoin($copy, $join); }
        foreach ($copy->getDQLPart('join') as $joins) {
            foreach ($joins as $join) {
                if ($parent->isReservedChildAlias($join->getAlias())) { throw new LogicException('A joined alias collides with a captured child scope.'); }
            }
        }
        if ($context->fetch) { $parent->selectJoinedAlias($copy, $this->rootAlias); }
        foreach ($fetches as $alias) { $parent->selectJoinedAlias($copy, $alias); }
        foreach ($this->query->getDQLPart('orderBy') as $ordering) { $copy->add('orderBy', clone $ordering, true); }
        foreach ($this->query->getDQLPart('orderBy') as $ordering) {
            foreach ($this->parameterNames((string) $ordering) as $name => $present) { $persistent[$name] = true; }
        }

        // All shape and collision checks above precede mutation of the parent. New Parameter wrappers
        // and rendered predicates/joins prevent retained child builders from modifying the attachment.
        $parent->query = $copy;
        foreach ($this->query->getParameters() as $parameter) {
            $name = (string) $parameter->getName();
            if ($context->joinCondition || isset($persistent[$name])) {
                $parent->query->setParameter($name, $parameter->getValue(), $parameter->getType());
                $parent->persistentParameters[$name] = true;
            } else {
                $parent->registerParameter($name, $parameter->getValue(), $parameter->getType());
            }
        }
        $parent->openChildQuery = null;
        if (!$context->joinCondition && $predicate !== null) { $parent->appendCondition((string) $predicate); }
        $context->closed = true;
    }

    /** Remove ordering and only the bindings no retained clause still needs, on an execution clone.
     * Generated field ordering has no bindings. Custom target methods may bind sort priorities;
     * retaining those after dropping ORDER BY would cause Doctrine's parameter-count validation to fail.
     * @return void
     */
    private function removeOrdering(): void
    {
        $ordered = [];
        foreach ($this->query->getDQLPart('orderBy') as $ordering) {
            foreach ($this->parameterNames((string) $ordering) as $name => $present) { $ordered[$name] = true; }
        }
        $this->query->resetDQLPart('orderBy');
        if ($ordered !== []) {
            $retained = $this->parameterNames($this->query->getDQL());
            foreach ($ordered as $name => $present) {
                $parameter = $this->query->getParameter($name);
                if (!isset($retained[$name]) && $parameter !== null) { $this->query->getParameters()->removeElement($parameter); }
            }
        }
    }

    /** Read actual named/positional placeholders with Doctrine's lexer, ignoring quoted literal text.
     * This only identifies parameter ownership; Doctrine remains responsible for parsing and SQL generation.
     * @param string $dql Complete query or developer-owned join/order expression.
     * @return array<int|string, true> Parameter names without their leading colon or question mark.
     */
    private function parameterNames(string $dql): array
    {
        $names = [];
        $lexer = new Lexer($dql);
        while ($lexer->moveNext()) {
            if ($lexer->lookahead->type === TokenType::T_INPUT_PARAMETER) {
                $names[ltrim($lexer->lookahead->value, ':?')] = true;
            }
        }
        return $names;
    }

    /** Select one explicit SQL mode without executing or changing the parent's builder.
     * Owning modes are selected before predicates so aliases never require text rewriting.
     * Inverse scopes retain their ability to change existence mode after adding filters.
     * @param RelatedQueryMode $mode Existence predicate or an owning to-one join.
     * @param bool $fetch Whether a join also selects its target entity.
     * @return void
     * @throws LogicException If direction, mode timing, aliases, fetch ancestry, or scope state is invalid.
     */
    protected function setRelatedMode(RelatedQueryMode $mode, bool $fetch = false): void
    {
        $this->assertMutable(true);
        $context = $this->relatedContext;
        if ($context === null) { throw new LogicException('Relationship modes require a scope opened by use...Query().'); }
        if (!$context->owning && $mode->isJoin()) { throw new LogicException('Inverse child scopes support only existence predicates.'); }
        if ($context->owning) {
            $this->assertFreshRelationMode();
            $alias = $context->subqueryAlias;
            if ($mode->isJoin()) {
                if ($context->parent->relatedContext?->joinCondition) { throw new LogicException('ON-condition scopes cannot add nested joins.'); }
                $alias = $context->requestedAlias ?? $context->parent->associationAlias($context->association);
                $context->parent->validateAssociationJoin($context->association, $alias, JoinType::from($mode->value), $fetch);
                if ($fetch && $context->parent->relatedContext !== null
                    && (!$context->parent->relatedContext->mode?->isJoin() || !$context->parent->relatedContext->fetch)) {
                    throw new LogicException('Nested fetching requires every parent scope to select a fetching join mode.');
                }
            }
            $this->rootAlias = $alias;
            $this->query->select($alias)->resetDQLPart('from')->from(static::modelClass(), $alias);
        }
        $context->mode = $mode;
        $context->fetch = $fetch;
        $context->joinCondition = false;
    }

    /** Capture a complete correlated subquery and transfer its bindings to the parent's active owner.
     * Correlation is appended outside the child's complete WHERE expression so a child OR condition
     * cannot escape the relationship restriction. Copies of the builder and Parameter objects keep
     * the captured predicate independent of retained child builders and completed parent clones.
     * @return void
     * @throws LogicException If mode/completion, query shape, aliases, or parameter ownership is invalid.
     */
    protected function finishChildQuery(): void
    {
        $this->assertMutable(true);
        $context = $this->relatedContext;
        if ($context === null || $context->mode === null || $this->activeGroup !== null) {
            $choices = $context?->owning ? 'asExists(), asNotExists(), asInnerJoin(), or asLeftJoin()' : 'asExists() or asNotExists()';
            throw new LogicException('Finish child OR groups and select '.$choices.' before end().');
        }
        if ($context->mode->isJoin()) { $this->finishJoinedQuery($context); return; }
        $parent = $context->parent;
        $roots = $this->query->getDQLPart('from');
        $selections = $this->query->getDQLPart('select');
        if ($parent->openChildQuery !== $this || !str_starts_with($this->query->getDQL(), 'SELECT ')
            || count($roots) !== 1 || !$roots[0] instanceof From || $roots[0]->getFrom() !== static::modelClass()
            || $roots[0]->getAlias() !== $this->rootAlias || $roots[0]->getIndexBy() !== null
            || count($selections) !== 1 || $selections[0]->getParts() !== [$this->rootAlias]
            || $this->query->getMaxResults() !== null || $this->query->getFirstResult() !== 0
            || $this->query->getDQLPart('orderBy') !== [] || $this->query->getDQLPart('groupBy') !== []
            || $this->query->getDQLPart('having') !== null || $this->query->getDQLPart('distinct')
            || $this->query->getHints() !== [] || $this->joinsCollection) {
            throw new LogicException('Child predicates require an unbounded root-only SELECT without ordering, grouping, DISTINCT, indexing, or hints.');
        }
        foreach ($this->query->getParameters() as $parameter) {
            if ($parent->query->getParameter($parameter->getName()) !== null) {
                throw new LogicException('A child parameter collides with an existing parent binding.');
            }
        }
        $this->rememberChildAliases($this->queryAliases(), $this->rootAlias);
        $subquery = clone $this->query;
        $correlation = 'IDENTITY('.$this->rootAlias.'.'.$context->association.') = '.$context->parentIdentifier;
        if ($context->owning) {
            $metadata = $this->entityManager->getClassMetadata(static::modelClass());
            $fields = $metadata->getIdentifierFieldNames();
            if (count($fields) !== 1) { throw new LogicException('Owning existence scopes require a single target identifier.'); }
            $target = $metadata->hasAssociation($fields[0]) ? 'IDENTITY('.$this->rootAlias.'.'.$fields[0].')' : $this->rootAlias.'.'.$fields[0];
            $correlation = $target.' = IDENTITY('.$parent->rootAlias.'.'.$context->association.')';
        }
        $subquery->select('1')->andWhere($correlation);
        $predicate = $parent->query->expr()->exists($subquery->getDQL());
        if ($context->mode === RelatedQueryMode::NOT_EXISTS) { $predicate = $parent->query->expr()->not($predicate); }

        // Validation above leaves the parent untouched on failure. Import every child binding into
        // the current group before appending its single predicate; group replacement owns them all.
        $parent->openChildQuery = null;
        foreach ($this->query->getParameters() as $parameter) {
            $parent->registerParameter((string) $parameter->getName(), $parameter->getValue(), $parameter->getType());
        }
        $parent->appendCondition($predicate);
        $context->closed = true;
    }

    /** Allocate a globally distinct alias within this complete parent/subquery tree.
     * @return string Reserved generated alias, also used as the child's binding namespace.
     */
    private function reserveChildAlias(): string
    {
        if ($this->relatedContext !== null) { return $this->relatedContext->parent->reserveChildAlias(); }
        do {
            $alias = 'commonorm_child_'.$this->childQueryNumber++;
            $occupied = isset($this->childAliases[strtolower($alias)]);
            $scope = $this;
            while ($scope !== null) {
                foreach ($scope->queryAliases() as $existing) {
                    if (strtolower($existing) === strtolower($alias)) { $occupied = true; }
                }
                $scope = $scope->openChildQuery;
            }
        } while ($occupied);
        $this->childAliases[strtolower($alias)] = $alias;
        return $alias;
    }

    /** Reserve child joins after checking earlier scopes and all currently open ancestor builders.
     * @param list<string> $aliases Child root and join aliases supplied by Doctrine.
     * @param string $ownerAlias Child root that owns these names.
     * @return void
     * @throws LogicException If another scope already owns one of these DQL aliases.
     */
    private function rememberChildAliases(array $aliases, string $ownerAlias): void
    {
        if ($this->relatedContext !== null) {
            $this->relatedContext->parent->rememberChildAliases($aliases, $ownerAlias);
        } else {
            $seen = [];
            foreach ($aliases as $alias) {
                if (isset($seen[strtolower($alias)])) { throw new LogicException('A child DQL alias collides with another query scope.'); }
                $seen[strtolower($alias)] = true;
                $owner = $this->childAliases[strtolower($alias)] ?? null;
                if ($owner !== null && $owner !== $ownerAlias) { throw new LogicException('A child DQL alias collides with another query scope.'); }
                $scope = $this;
                while ($scope !== null) {
                    if ($scope->rootAlias !== $ownerAlias) {
                        foreach ($scope->queryAliases() as $existing) {
                            if (strtolower($existing) === strtolower($alias)) { throw new LogicException('A child DQL alias collides with another query scope.'); }
                        }
                    }
                    $scope = $scope->openChildQuery;
                }
            }
            foreach ($aliases as $alias) { $this->childAliases[strtolower($alias)] = $ownerAlias; }
        }
    }

    /** Read aliases from current FROM/JOIN parts, excluding Doctrine's stale reset-join alias cache.
     * Doctrine keeps getAllAliases() entries after resetDQLPart('join'). Actual DQL parts determine
     * whether a name still occupies a scope, including after a rejected child predicate is corrected.
     * @return list<string> Current root and join aliases in builder order.
     */
    private function queryAliases(): array
    {
        $aliases = $this->query->getRootAliases();
        foreach ($this->query->getDQLPart('join') as $joins) {
            foreach ($joins as $join) { $aliases[] = $join->getAlias(); }
        }
        return $aliases;
    }

    /** Keep closed snapshots fixed and prevent parent edits from changing an open child's owner.
     * @param bool $allowUnselectedMode Whether internal mode/completion operations may precede owning mode selection.
     * @return void
     * @throws LogicException If this child is closed or another child must be finished first.
     */
    protected function assertMutable(bool $allowUnselectedMode = false): void
    {
        if ($this->relatedContext?->closed || $this->openChildQuery !== null) {
            throw new LogicException('Finish the open child before changing its parent; a closed child cannot be reused.');
        }
        if (!$allowUnselectedMode && $this->relatedContext?->owning && $this->relatedContext->mode === null) {
            throw new LogicException('Select asExists(), asNotExists(), asInnerJoin(), or asLeftJoin() before editing an owning relationship scope.');
        }
    }

    /** Rebuild only the WHERE expression while preserving joins, ordering, and bound parameters.
     * @return void
     */
    private function refreshWhere(): void
    {
        $conditions = $this->conditions;
        foreach ($this->groups as $group) {
            if ($group->count() > 0) {
                $conditions[] = $group;
            }
        }
        $this->query->resetDQLPart('where');
        if ($conditions !== []) {
            $this->query->where($this->query->expr()->andX(...$conditions));
        }
    }

    /** Reject execution of an incomplete search composition.
     * @return void
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     */
    protected function assertGroupComplete(): void
    {
        if ($this->activeGroup !== null) {
            throw new LogicException('Finish the active OR group before executing or cloning a query.');
        }
        if ($this->relatedContext !== null || $this->openChildQuery !== null) {
            throw new LogicException('Finish child predicates with end() and execute or clone only the parent query.');
        }
        foreach ($this->queryAliases() as $alias) {
            if (isset($this->childAliases[strtolower($alias)])) { throw new LogicException('A parent DQL alias collides with a captured child scope.'); }
        }
    }
}
