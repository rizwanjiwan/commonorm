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
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use InvalidArgumentException;
use LogicException;
use rizwanjiwan\commonorm\Comparison;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Incremental, parameter-bound query shared by explicit generated filter methods.
 * @template T of object
 */
abstract class Query
{
    /** Stay below SQLite's legacy 999-variable limit and keep composite OR expressions bounded. */
    private const int BULK_DELETE_PARAMETER_LIMIT = 900;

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
     * AggregateQuery validates selections, grouping, and joins, then replaces entity ordering and bounds.
     * @return QueryBuilder Independent builder on the same manager and connection.
     * @throws LogicException If scopes are unfinished, this is a child, or collection pagination is enabled.
     */
    protected function aggregateBuilder(): QueryBuilder
    {
        $copy = clone $this;
        if ($copy->joinsCollection) { throw new LogicException('Aggregate input cannot use collection pagination or multiplying joins.'); }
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
     * a row remains after that offset. Filters, joins, bindings, and the source query stay intact.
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
        $copy->query->select(...$fields)->setMaxResults(1)->resetDQLPart('orderBy');
        if ($copy->joinsCollection) { $copy->query->distinct(); }
        return $copy->query->getQuery()->getScalarResult() !== [];
    }

    /** Count matching root identities in the database independently of ordering, offset, or limit.
     * Doctrine's output walker counts complete scalar and owning-association composite identifiers
     * without loading models or transferring identifier lists to PHP. Filters, joins, typed bindings,
     * and completed named groups remain on the execution clone. Custom GROUP BY/HAVING queries use
     * Doctrine's grouped-result count. Composite-root collection entity pagination remains unsupported.
     * @return int Distinct matching root count, or result-group count for a grouped query.
     * @throws LogicException If a group/child is unfinished, this is a child scope, or aliases collide.
     * @throws \Exception If the count query fails.
     */
    public function count(): int
    {
        $copy = clone $this;
        $copy->query->setFirstResult(0)->setMaxResults(null)->resetDQLPart('orderBy');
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
     * @param string $parentIdentifier Generated DQL expression for this parent's complete single identifier.
     * @return void
     * @throws LogicException If a child is already open or the supplied child is not a fresh query.
     */
    protected function beginChildQuery(Query $child, string $association, string $parentIdentifier): void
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
        $child->relatedContext = new RelatedQueryContext($this, $association, $parentIdentifier);
        $this->openChildQuery = $child;
    }

    /** Select the predicate mode without executing SQL or finishing the child scope.
     * @param bool $negated True for NOT EXISTS, false for EXISTS; the last selection wins.
     * @return void
     * @throws LogicException If this is not an open child scope or it has an unfinished child.
     */
    protected function setChildQueryMode(bool $negated): void
    {
        $this->assertMutable();
        if ($this->relatedContext === null) { throw new LogicException('Existence modes require a child opened by use...Query().'); }
        $this->relatedContext->negated = $negated;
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
        $this->assertMutable();
        $context = $this->relatedContext;
        if ($context === null || $context->negated === null || $this->activeGroup !== null) {
            throw new LogicException('Finish child OR groups and select asExists() or asNotExists() before end().');
        }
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
        $subquery->select('1')->andWhere('IDENTITY('.$this->rootAlias.'.'.$context->association.') = '.$context->parentIdentifier);
        $predicate = $parent->query->expr()->exists($subquery->getDQL());
        if ($context->negated) { $predicate = $parent->query->expr()->not($predicate); }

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
     * @return void
     * @throws LogicException If this child is closed or another child must be finished first.
     */
    protected function assertMutable(): void
    {
        if ($this->relatedContext?->closed || $this->openChildQuery !== null) {
            throw new LogicException('Finish the open child before changing its parent; a closed child cannot be reused.');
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
