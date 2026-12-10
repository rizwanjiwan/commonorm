<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

use BackedEnum;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\From;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use rizwanjiwan\commonorm\Comparison;
use rizwanjiwan\commonorm\EntityInterface;

/** Independent scalar report built from a complete entity query's filters and safe to-one joins.
 * Generated subclasses supply named field methods. No entity read/write terminal methods are inherited.
 * Applications choose result shape with an ordinary typed DTO constructor, rather than partial entities.
 */
abstract class AggregateQuery
{
    /** Count every accepted root row independently of identifier shape or nullable fields. */
    protected const string ROW_COUNT_EXPRESSION = 'COUNT(1)';
    /** Internal DQL aliases never contain caller-supplied DTO parameter names. */
    private const string RESULT_ALIAS_PREFIX = 'commonorm_report_';

    private readonly EntityManagerInterface $entityManager;
    private QueryBuilder $query;
    /** @var list<AggregateSelection> Selected grouping keys and aggregates in caller order. */
    private array $selections = [];
    /** @var list<string> Group expressions, also used to validate field ordering. */
    private array $groups = [];
    /** @var list<string> Non-aggregate order expressions that must be grouped before execution. */
    private array $orderedFields = [];
    private int $parameterNumber = 0;

    /** Validate cardinality before copying the source builder and its bound parameters.
     * Existing WHERE predicates, joins, typed bindings, and enabled manager filters are retained.
     * Entity ordering, bounds, fetch selections, and redundant root DISTINCT do not constrain report input.
     * @param EntityManagerInterface $entityManager Manager owning the original query and its connection.
     * @param QueryBuilder $source Complete root entity SELECT supplied by generated aggregate().
     * @return void
     * @throws LogicException If the source is grouped, hinted, indexed, or has unsupported selections/joins.
     * @throws \Exception If root or joined metadata cannot be loaded.
     */
    public function __construct(EntityManagerInterface $entityManager, QueryBuilder $source)
    {
        $this->entityManager = $entityManager;
        $this->validateSource($source);
        $this->query = clone $source;
        $this->copyParameters();
        $this->query->resetDQLPart('select')->resetDQLPart('orderBy')->distinct(false)->setFirstResult(0)->setMaxResults(null);
    }

    /** Keep independently customized reports from sharing builders or mutable Parameter objects.
     * @return void
     */
    public function __clone()
    {
        $this->query = clone $this->query;
        $this->copyParameters();
    }

    /** Limit completed report groups, rather than the rows used to calculate their values.
     * @param int|null $limit Nonnegative group limit, or NULL to remove it.
     * @return static This aggregate query.
     * @throws InvalidArgumentException If the limit is negative.
     */
    public function limit(?int $limit): static
    {
        if ($limit !== null && $limit < 0) { throw new InvalidArgumentException('An aggregate limit cannot be negative.'); }
        $this->query->setMaxResults($limit);
        return $this;
    }

    /** Select the number of matching SQL rows; accepted joins preserve one row per root.
     * @param string $alias DTO constructor parameter receiving the count.
     * @return static This aggregate query.
     * @throws InvalidArgumentException If the alias is invalid or already selected.
     */
    public function countRows(string $alias): static
    {
        $this->selectValue(new AggregateSelection(self::ROW_COUNT_EXPRESSION, $alias, Types::INTEGER, 'int', false, false));
        return $this;
    }

    /** Filter a completed group by its SQL row count; calls combine with AND.
     * @param int $value Count threshold, including zero.
     * @param BackedEnum $comparison Package or generated project's comparison enum.
     * @return static This aggregate query.
     * @throws InvalidArgumentException If the comparison is not a supported scalar comparison.
     */
    public function havingCountRows(int $value, BackedEnum $comparison = Comparison::EQUAL): static
    {
        $this->havingValue(self::ROW_COUNT_EXPRESSION, $value, $comparison, Types::INTEGER);
        return $this;
    }

    /** Execute one scalar SELECT and convert its payload directly into application-owned report DTOs.
     * Aliases match constructor parameter names. Required parameters must be selected, optional ones
     * retain their defaults, and parameter types must accept the full declared result contract.
     * No entities are hydrated, flushed, refreshed, detached, or attached to the manager.
     * @template TRow of object
     * @param class-string<TRow> $resultClass Instantiable DTO with a public, typed constructor.
     * @return list<TRow> Completed rows; empty for no matching groups or a zero limit.
     * @throws InvalidArgumentException If the DTO or its constructor does not match selected values.
     * @throws LogicException If no values are selected or an ordinary sort field is not grouped.
     * @throws \Exception If compilation, execution, conversion, or the DTO constructor fails.
     */
    public function findAs(string $resultClass): array
    {
        if ($this->selections === []) { throw new LogicException('Select at least one aggregate result before findAs().'); }
        foreach ($this->orderedFields as $field) {
            if (!in_array($field, $this->groups, true)) { throw new LogicException('Aggregate field ordering requires that field to be grouped.'); }
        }
        $this->validateResultClass($resultClass);
        $copy = clone $this->query;
        $select = [];
        foreach ($this->selections as $number => $selection) { $select[] = $selection->expression.' AS '.self::RESULT_ALIAS_PREFIX.$number; }
        $copy->select(...$select);
        // Compile before execution so invalid DQL never returns partial report results.
        $statement = $copy->getQuery();
        $statement->getSQL();
        $rows = [];
        $platform = $this->entityManager->getConnection()->getDatabasePlatform();
        foreach ($statement->getScalarResult() as $payload) {
            $arguments = [];
            foreach ($this->selections as $number => $selection) {
                $arguments[$selection->alias] = $selection->convert($payload[self::RESULT_ALIAS_PREFIX.$number], $platform);
            }
            $rows[] = new $resultClass(...$arguments);
        }
        return $rows;
    }

    /** Select and group one mapped scalar key, including a foreign key selected through IDENTITY().
     * @param AggregateSelection $selection Typed grouping key and its public alias.
     * @param string $groupExpression Mapped field/association path accepted by Doctrine GROUP BY.
     * @return void
     * @throws InvalidArgumentException If the alias or grouping key is already selected.
     */
    protected function groupField(AggregateSelection $selection, string $groupExpression): void
    {
        if (in_array($groupExpression, $this->groups, true)) { throw new InvalidArgumentException('An aggregate grouping field cannot be selected twice.'); }
        $this->selectValue($selection);
        $this->groups[] = $groupExpression;
        $this->query->addGroupBy($groupExpression);
    }

    /** Add a bound aggregate comparison to HAVING without changing the source WHERE predicate.
     * @param string $expression Generated aggregate expression, never caller SQL.
     * @param mixed $value Scalar threshold matching the generated method's PHP contract, or NULL.
     * @param BackedEnum $comparison Package or generated comparison enum.
     * @param string $type DBAL type used to bind the threshold.
     * @return void
     * @throws InvalidArgumentException If the operator/value combination is unsupported or nonnumeric.
     */
    protected function havingValue(string $expression, mixed $value, BackedEnum $comparison, string $type): void
    {
        $operator = Comparison::tryFrom((string) $comparison->value);
        if (!in_array($operator, [Comparison::EQUAL, Comparison::NOT_EQUAL, Comparison::GREATER_THAN, Comparison::GREATER_EQUAL,
            Comparison::LESS_THAN, Comparison::LESS_EQUAL, Comparison::ISNULL, Comparison::ISNOTNULL], true)) {
            throw new InvalidArgumentException('Aggregate HAVING requires equality, ordering, or null comparisons.');
        }
        if ($value === null) {
            if (!in_array($operator, [Comparison::EQUAL, Comparison::NOT_EQUAL, Comparison::ISNULL, Comparison::ISNOTNULL], true)) {
                throw new InvalidArgumentException('NULL aggregate values require equality or null comparisons.');
            }
            $this->query->andHaving($expression.(in_array($operator, [Comparison::EQUAL, Comparison::ISNULL], true) ? ' IS NULL' : ' IS NOT NULL'));
        } else {
            if ($operator === Comparison::ISNULL || $operator === Comparison::ISNOTNULL) {
                throw new InvalidArgumentException('Aggregate null comparisons require a NULL value.');
            }
            $numeric = in_array($type, [Types::DECIMAL, Types::BIGINT, Types::FLOAT, Types::SMALLFLOAT], true);
            $numericValid = is_numeric($value) && (!is_float($value) || is_finite($value));
            if (in_array($type, [Types::DECIMAL, Types::BIGINT], true)) {
                $pattern = $type === Types::BIGINT ? '/^[+-]?[0-9]+$/D' : '/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/D';
                $numericValid = (is_int($value) || is_string($value)) && preg_match($pattern, (string) $value) === 1;
            }
            if ($numeric && !$numericValid) {
                throw new InvalidArgumentException('Numeric aggregate thresholds require finite numeric values.');
            }
            do { $name = 'commonorm_having_'.$this->parameterNumber++; } while ($this->query->getParameter($name) !== null);
            $parameter = ':'.$name;
            // SQLite aggregate expressions have no column affinity. A decimal/BIGINT string binding
            // would otherwise compare as text against the numeric result. Native +0 coercion keeps
            // integer thresholds integral and leaves decimal precision subject to SQLite's own rules.
            if (in_array($type, [Types::DECIMAL, Types::BIGINT], true)
                && $this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
                $parameter = '('.$parameter.' + 0)';
            }
            $this->query->andHaving($expression.' '.$operator->value.' '.$parameter)->setParameter($name, $value, $type);
        }
    }

    /** Add generated aggregate ordering or remember that an ordinary field must be grouped.
     * @param string $expression DQL expression used for sorting.
     * @param string $direction Closed generated sort enum's value.
     * @param string|null $groupExpression Grouping path required for a non-aggregate field order.
     * @return void
     */
    protected function orderValue(string $expression, string $direction, ?string $groupExpression = null): void
    {
        if ($groupExpression !== null) { $this->orderedFields[] = $groupExpression; }
        $this->query->addOrderBy($expression, $direction);
    }

    /** Reserve a public alias separately from internal DQL aliases, preventing SQL identifier injection.
     * @param AggregateSelection $selection Complete typed selection to append.
     * @return void
     * @throws InvalidArgumentException If an alias is invalid or already selected.
     */
    protected function selectValue(AggregateSelection $selection): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $selection->alias) !== 1) { throw new InvalidArgumentException('Aggregate aliases must be PHP constructor parameter names.'); }
        foreach ($this->selections as $existing) {
            if ($existing->alias === $selection->alias) { throw new InvalidArgumentException('Duplicate aggregate alias '.$selection->alias.'.'); }
        }
        $this->selections[] = $selection;
    }

    /** Reject shapes where replacing entity selections could silently change root multiplicity or meaning.
     * @param QueryBuilder $source Complete entity SELECT awaiting conversion to a report.
     * @return void
     * @throws LogicException If source roots, grouping, hints, selections, or joins are unsupported.
     * @throws \Exception If mapped metadata cannot be loaded.
     */
    private function validateSource(QueryBuilder $source): void
    {
        $roots = $source->getDQLPart('from');
        if ($source->getEntityManager() !== $this->entityManager || !str_starts_with($source->getDQL(), 'SELECT ')
            || count($roots) !== 1 || !$roots[0] instanceof From
            || $roots[0]->getAlias() !== 'e' || $roots[0]->getIndexBy() !== null || $source->getHints() !== []
            || $source->getDQLPart('groupBy') !== [] || $source->getDQLPart('having') !== null) {
            throw new LogicException('Aggregate input requires one ungrouped root entity SELECT without indexing or hints.');
        }
        $root = $this->entityManager->getClassMetadata($roots[0]->getFrom());
        if (!$root->isInheritanceTypeNone()) { throw new LogicException('Aggregate input does not support entity inheritance.'); }
        $aliases = ['e' => $root];
        foreach ($source->getDQLPart('join') as $joins) {
            foreach ($joins as $join) {
                if (!$join instanceof Join || $join->getIndexBy() !== null || !str_contains($join->getJoin(), '.')) {
                    throw new LogicException('Aggregate input supports only mapped owning to-one joins without indexing.');
                }
                $path = explode('.', $join->getJoin());
                $parent = $aliases[$path[0]] ?? null;
                if (count($path) !== 2 || $parent === null || !$parent->hasAssociation($path[1])
                    || !$parent->getAssociationMapping($path[1])->isToOneOwningSide()) {
                    throw new LogicException('Aggregate input supports only mapped owning to-one joins; multiplying joins can inflate totals.');
                }
                $aliases[$join->getAlias()] = $this->entityManager->getClassMetadata($parent->getAssociationTargetClass($path[1]));
            }
        }
        $selectsRoot = false;
        foreach ($source->getDQLPart('select') as $selection) {
            foreach ($selection->getParts() as $part) {
                if (!isset($aliases[$part])) { throw new LogicException('Aggregate input requires root and optional to-one entity selections.'); }
                if ($part === 'e') { $selectsRoot = true; }
            }
        }
        if (!$selectsRoot) { throw new LogicException('Aggregate input must select its root entity.'); }
    }

    /** Copy parameter wrappers while retaining immutable values and DBAL's explicit binding types.
     * @return void
     */
    private function copyParameters(): void
    {
        $parameters = new ArrayCollection();
        foreach ($this->query->getParameters() as $parameter) {
            $parameters->add(new Parameter($parameter->getName(), $parameter->getValue(), $parameter->getType()));
        }
        $this->query->setParameters($parameters);
    }

    /** Check the complete output shape before SQL, including empty-result and grouped NULL semantics.
     * @param class-string $resultClass Application-owned typed DTO.
     * @return void
     * @throws InvalidArgumentException If the class, aliases, required arguments, or types do not match.
     */
    private function validateResultClass(string $resultClass): void
    {
        if (!class_exists($resultClass)) { throw new InvalidArgumentException('Aggregate result class does not exist: '.$resultClass.'.'); }
        $class = new ReflectionClass($resultClass);
        $constructor = $class->getConstructor();
        if (!$class->isInstantiable() || $class->implementsInterface(EntityInterface::class) || $constructor === null || !$constructor->isPublic()) {
            throw new InvalidArgumentException('Aggregate results require an instantiable DTO with a public typed constructor.');
        }
        $parameters = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isVariadic() || $parameter->isPassedByReference() || !$parameter->hasType()) {
                throw new InvalidArgumentException('Aggregate DTO parameters must be typed ordinary constructor parameters.');
            }
            $parameters[$parameter->getName()] = $parameter;
        }
        $selected = [];
        foreach ($this->selections as $selection) {
            $parameter = $parameters[$selection->alias] ?? throw new InvalidArgumentException('No DTO constructor parameter matches aggregate alias '.$selection->alias.'.');
            $type = $parameter->getType();
            if ($selection->canBeNull($this->groups !== []) && !$type->allowsNull()) {
                throw new InvalidArgumentException('Aggregate DTO parameter '.$selection->alias.' must accept NULL.');
            }
            foreach (explode('|', $selection->phpType) as $provided) {
                if (!$this->acceptsType($type, $provided)) {
                    throw new InvalidArgumentException('Aggregate DTO parameter '.$selection->alias.' must accept '.$selection->phpType.'.');
                }
            }
            $selected[] = $selection->alias;
        }
        foreach ($parameters as $name => $parameter) {
            if (!$parameter->isOptional() && !in_array($name, $selected, true)) {
                throw new InvalidArgumentException('Required aggregate DTO parameter '.$name.' is not selected.');
            }
        }
    }

    /** Compare declared output types without allowing PHP's scalar coercion to lose report precision.
     * @param ReflectionType $expected DTO constructor parameter type.
     * @param string $provided One concrete type from a generated output contract.
     * @return bool Whether this DTO parameter accepts the provided type without conversion.
     */
    private function acceptsType(ReflectionType $expected, string $provided): bool
    {
        if ($expected instanceof ReflectionNamedType) {
            return $expected->getName() === 'mixed' || $expected->getName() === $provided
                || ($expected->getName() === 'object' && class_exists($provided))
                || (!$expected->isBuiltin() && is_a($provided, $expected->getName(), true));
        }
        $accepted = $expected instanceof ReflectionIntersectionType;
        if ($expected instanceof ReflectionUnionType || $expected instanceof ReflectionIntersectionType) {
            foreach ($expected->getTypes() as $part) {
                $matches = $this->acceptsType($part, $provided);
                $accepted = $expected instanceof ReflectionUnionType ? $accepted || $matches : $accepted && $matches;
            }
        }
        return $accepted;
    }
}
