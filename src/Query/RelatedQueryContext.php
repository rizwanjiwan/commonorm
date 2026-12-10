<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

/** Internal ownership and completion state for one generated relationship scope.
 * The parent, direction, and mapped association stay fixed. Owning scopes choose their SQL mode
 * before adding predicates. Inverse child scopes retain their existence-only contract.
 * @internal Created only by Query::beginChildQuery().
 */
final class RelatedQueryContext
{
    /** @var Query<object> Parent that receives the completed predicate and its bindings. */
    public readonly Query $parent;
    /** Mapped association on the parent for owning scopes, or on the child for inverse scopes. */
    public readonly string $association;
    /** Parent identifier expression for inverse correlation; owning scopes derive their comparison. */
    public readonly string $parentIdentifier;
    /** True when traversal follows an owning to-one relationship from parent to target. */
    public readonly bool $owning;
    /** Globally reserved alias used when this scope contributes an independent subquery. */
    public readonly string $subqueryAlias;
    /** Optional developer-owned join alias; NULL uses the generated relationship-role alias. */
    public readonly ?string $requestedAlias;
    /** Explicit SQL purpose, absent until a generated mode method is called. */
    public ?RelatedQueryMode $mode = null;
    /** Join modes may request complete related entity hydration. */
    public bool $fetch = false;
    /** Put local predicates in the association's ON condition instead of the parent WHERE. */
    public bool $joinCondition = false;
    /** Closed scopes cannot be reused, executed, cloned, or attached a second time. */
    public bool $closed = false;

    /** Record the relationship without copying the parent's mutable query state.
     * @param Query<object> $parent Query that opened this scope.
     * @param string $association Developer-owned mapped child association name.
     * @param string $parentIdentifier Alias-aware mapped parent identifier expression.
     * @param bool $owning Whether the association belongs to the parent rather than the child.
     * @param string $subqueryAlias Reserved, independent DQL alias for existence modes.
     * @param string|null $requestedAlias Explicit join alias, or NULL for its generated role name.
     * @return void
     */
    public function __construct(Query $parent, string $association, string $parentIdentifier, bool $owning, string $subqueryAlias, ?string $requestedAlias = null)
    {
        $this->parent = $parent;
        $this->association = $association;
        $this->parentIdentifier = $parentIdentifier;
        $this->owning = $owning;
        $this->subqueryAlias = $subqueryAlias;
        $this->requestedAlias = $requestedAlias;
    }
}
