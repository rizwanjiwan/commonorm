<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

/** Internal ownership and completion state for one generated child-query scope.
 * The parent and mapped association stay fixed. The caller selects a mode before closing the
 * scope, after which neither its filters nor its mode may change the parent's captured predicate.
 * @internal Created only by Query::beginChildQuery().
 */
final class RelatedQueryContext
{
    /** @var Query<object> Parent that receives the completed predicate and its bindings. */
    public readonly Query $parent;
    /** Mapped owning association on the child that points back to the parent. */
    public readonly string $association;
    /** Generated DQL expression for the parent's scalar or association-derived identifier. */
    public readonly string $parentIdentifier;
    /** Null until explicitly selected; true means NOT EXISTS and false means EXISTS. */
    public ?bool $negated = null;
    /** Closed scopes cannot be reused, executed, cloned, or attached a second time. */
    public bool $closed = false;

    /** Record the relationship without copying the parent's mutable query state.
     * @param Query<object> $parent Query that opened this scope.
     * @param string $association Developer-owned mapped child association name.
     * @param string $parentIdentifier Alias-aware mapped parent identifier expression.
     * @return void
     */
    public function __construct(Query $parent, string $association, string $parentIdentifier)
    {
        $this->parent = $parent;
        $this->association = $association;
        $this->parentIdentifier = $parentIdentifier;
    }
}
