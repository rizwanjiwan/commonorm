<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use InvalidArgumentException;
use LogicException;
use rizwanjiwan\commonorm\Comparison;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Incremental, parameter-bound query shared by explicit generated filter methods.
 * @template T of object
 */
abstract class Query
{
    protected readonly EntityManagerInterface $entityManager;
    protected QueryBuilder $query;
    private int $parameterNumber = 0;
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

    /** Copy parameters and group expressions as well as the Doctrine builder.
     * @return void
     * @throws LogicException If a group is unfinished when the query is cloned.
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
     * @throws LogicException If an OR group is unfinished.
     * @throws \Exception If Doctrine cannot execute or hydrate the query.
     */
    public function find(): array
    {
        $this->assertGroupComplete();
        return $this->query->getQuery()->getResult();
    }

    /** Fetch the first match without changing the original query's limit.
     * @return T|null First model, or null.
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
     * @throws \UnexpectedValueException If there is no match.
     * @throws \Exception If execution fails.
     */
    public function requireOne(): object
    {
        return $this->findOne() ?? throw new \UnexpectedValueException('No '.static::modelClass().' matched the query.');
    }

    /** Test for a match without loading the entire result set.
     * @return bool Whether at least one model exists.
     * @throws \Exception If execution fails.
     */
    public function exists(): bool { return $this->findOne() !== null; }

    /** Count matching models independently of any prior limit or page.
     * @return int Matching model count.
     * @throws \Exception If the count query fails.
     */
    public function count(): int
    {
        $copy = clone $this;
        $copy->query->setFirstResult(0)->setMaxResults(null)->resetDQLPart('orderBy');
        $metadata = $this->entityManager->getClassMetadata(static::modelClass());
        if (count($metadata->getIdentifierFieldNames()) > 1) {
            // Doctrine's count walker cannot count composite identifiers. Hydrate only their scalar keys.
            $fields = [];
            foreach ($metadata->getIdentifierFieldNames() as $field) {
                $fields[] = $metadata->hasAssociation($field) ? 'IDENTITY(e.'.$field.')' : 'e.'.$field;
            }
            $copy->query->select(...$fields)->distinct();
            return count($copy->query->getQuery()->getScalarResult());
        }
        return count(new Paginator($copy->query, false));
    }

    /** Fetch one page from a clone so later exports remain unlimited.
     * @param int $page One-based page number.
     * @param int $pageSize Positive maximum result count.
     * @return Page<T> Completed model page.
     * @throws InvalidArgumentException If page or page size is not positive.
     * @throws \Exception If execution fails.
     */
    public function paginate(int $page, int $pageSize): Page
    {
        if ($page < 1 || $pageSize < 1) {
            throw new InvalidArgumentException('Page and page size must be positive.');
        }
        $total = $this->count();
        $copy = clone $this;
        $copy->query->setFirstResult(($page - 1) * $pageSize)->setMaxResults($pageSize);
        return new Page($copy->find(), $page, $pageSize, $total);
    }

    /** Set or clear a query limit.
     * @param int|null $limit Nonnegative limit, or null to clear it.
     * @return static This concrete query.
     * @throws InvalidArgumentException If the limit is negative.
     */
    public function limit(?int $limit): static
    {
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('A query limit cannot be negative.');
        }
        $this->query->setMaxResults($limit);
        return $this;
    }

    /** Begin or replace one named OR group without accepting arbitrary operator strings.
     * @param string $name Stable domain-search group name.
     * @return void
     * @throws LogicException If groups are nested or the name is empty.
     */
    protected function beginOrGroup(string $name): void
    {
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
     * @throws LogicException If no group is open.
     */
    protected function endOrGroup(): void
    {
        if ($this->activeGroup === null) {
            throw new LogicException('No OR group is open.');
        }
        $this->activeGroup = null;
        $this->refreshWhere();
    }

    /** Add a bound condition for a field expression owned by generated code.
     * @param string $field Generated DQL expression; never request input.
     * @param mixed $value Scalar, homogeneous list, or null.
     * @param \BackedEnum $comparison Generated project enum or the package's closed comparison enum.
     * @param string $type Registered DBAL binding type.
     * @return void
     * @throws InvalidArgumentException If a list or null is used with an incompatible operator.
     */
    protected function addFilter(string $field, mixed $value, \BackedEnum $comparison, string $type): void
    {
        $comparison = Comparison::from($comparison->value);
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
            $parameters = [];
            $valueType = null;
            foreach ($value as $item) {
                if ($item === null || is_array($item) || ($valueType !== null && get_debug_type($item) !== $valueType)) {
                    throw new InvalidArgumentException('Comparison lists must be homogeneous and cannot contain null.');
                }
                $valueType = get_debug_type($item);
                $parameters[] = $this->bind($item, $type);
            }
            $condition = $parameters === []
                ? ($comparison === Comparison::IN ? '1 = 0' : '1 = 1')
                : $field.' '.$comparison->value.' ('.implode(', ', $parameters).')';
        } else {
            if (is_array($value) && !in_array($type, ['json', 'simple_array'], true)) {
                throw new InvalidArgumentException('Lists require IN or NOT_IN.');
            }
            $condition = $field.' '.$comparison->value.' '.$this->bind($value, $type);
        }
        if ($this->activeGroup !== null) {
            $this->groups[$this->activeGroup]->add($condition);
        } else {
            $this->conditions[] = $condition;
        }
        $this->refreshWhere();
    }

    /** Bind one scalar through Doctrine's DBAL conversion boundary.
     * @param mixed $value Value accepted by the generated method and its DBAL type.
     * @param string $type Registered conversion name.
     * @return string DQL placeholder, including its leading colon.
     */
    private function bind(mixed $value, string $type): string
    {
        $name = 'commonorm_'.$this->parameterNumber++;
        $this->query->setParameter($name, $value, $type);
        if ($this->activeGroup !== null) {
            $this->groupParameters[$this->activeGroup][] = $name;
        }
        return ':'.$name;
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
     * @throws LogicException If a domain query forgot endOrGroup().
     */
    private function assertGroupComplete(): void
    {
        if ($this->activeGroup !== null) {
            throw new LogicException('Finish the active OR group before executing or cloning a query.');
        }
    }
}
