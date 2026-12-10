# Relationship query scopes

Use `useOwnerQuery()` to follow a mapped owning `owner` relationship with the
target's generated filters and concrete application query methods. Choose one SQL
purpose, apply conditions, then call `end()`. Execute the retained root query.

## Example schema

| Entity | Relevant fields and relationships |
| --- | --- |
| `Task` | integer `id`, integer `tenantId`, nullable `owner → User`, nullable `reviewer → User` |
| `User` | integer `id`, string `name`, boolean `isActive`, nullable `team → Team`, nullable `manager → User` |
| `Team` | integer `id`, string `name` |

These are ordinary owning many-to-one or one-to-one mappings. Method names use
the relationship role: `useOwnerQuery()`, `useReviewerQuery()`, `useTeamQuery()`,
and `useManagerQuery()`. The returned scope inherits the target's concrete query,
so application methods such as `UserQuery::filterByActive()` remain available.

## Choose a purpose

| Method on an owning scope | Meaning |
| --- | --- |
| `asExists()` | Keep roots with a related row matching the complete scope; do not fetch that row. |
| `asNotExists()` | Keep roots without a matching related row, including an absent relationship. |
| `asInnerJoin(fetch: false)` | Require a joined row; scope filters become WHERE conditions. |
| `asLeftJoin(fetch: false)` | Preserve unmatched roots unless later WHERE conditions exclude them. |
| `asInnerJoin(fetch: true)` or `asLeftJoin(fetch: true)` | Also select the complete related entity for mapped getters. |

For owning relationships, select mode **before filters, groups, ordering, or nested
joins**. A mode can be changed while the scope is still fresh. Starting work first
fails without binding values or changing parent predicates. This avoids rewriting
aliases when changing between a separate EXISTS subquery and an attached join.

```php
use App\Database\query\TaskQuery;

$tasks = TaskQuery::create($manager)->filterByTenantId($authorizedTenantId);
$tasks->useOwnerQuery()->asExists()->filterByIsActive(true)->end();
$results = $tasks->orderById()->find();
```

The existence predicate executes within the root SELECT. Several matching children
in an inverse existence scope still yield one root. An ordinary LEFT JOIN followed
by an `IS NOT NULL` check can repeat roots for a to-many relationship. Replacing
`asExists()` with `asNotExists()` asks for no matching active owner, not merely a
NULL foreign key: inactive and absent owners both qualify.

The terminal `$tasks->exists(): bool` is a different operation. It executes the
completed root query as one scalar existence SELECT and returns a boolean.

## Fetch a nested path in one query

Find one tenant's tasks whose owner is active and belongs to Support. Load the
owner, team, and optional reviewer for display:

```php
$tasks = TaskQuery::create($manager)->filterByTenantId($authorizedTenantId);

$owner = $tasks->useOwnerQuery()->asInnerJoin(fetch: true);
$owner->filterByIsActive(true);
$owner->useTeamQuery()->asInnerJoin(fetch: true)->filterByName('Support')->end();
$owner->end();

$tasks->useReviewerQuery()->asLeftJoin(fetch: true)->end();
$results = $tasks->orderById()->find();

foreach ($results as $task) {
    $ownerName = $task->getOwner()->getName();
    $teamName = $task->getOwner()->getTeam()->getName();
    $reviewerName = $task->getReviewer()?->getName();
}
```

This selects task, owner, team, and reviewer columns in one SELECT. The displayed
getters need no additional queries on a cold manager with these mappings. Tasks
without matching owners or teams are excluded. Tasks without reviewers remain.
Mapped eager loading or application listeners can add their own work; the scope
does not override those configurations.

Fetching a nested relationship requires fetching its ancestors. For example, a
fetched team needs the fetched owner to which it belongs. An incomplete fetch path
is rejected. Choose LEFT along an optional path when all roots should remain;
a later INNER JOIN can exclude roots preserved by an earlier LEFT JOIN.

Joins only filter when conditions or INNER semantics require a matching row.
Fetching is explicit because related entities add columns and hydration work.
These owning to-one paths preserve one SQL row per root. They do not enable
DISTINCT or collection pagination. Ordinary pagination still uses a count SELECT
and a row SELECT; `find()` needs no identifier window solely for these joins.

## Reuse, roles, aliases, and ordering

Owner and reviewer use separate aliases even though both target User. A manager
path follows the same rules for self-relations. Generated aliases retain the
`related_owner` root form and add path segments for nesting, such as
`related_owner_related_team`. Custom target methods should use `$this->rootAlias`
and the generated role aliases rather than hardcoding `e`.

Repeated scopes on the same relationship reuse the same join. Compatible direct
shorthand also remains available:

```php
use App\Database\JoinType;

$tasks->joinOwner(type: JoinType::INNER);
$tasks->useOwnerQuery()->asInnerJoin()->filterByIsActive(true)->end();
$tasks->joinOwner(true); // Fetch that same INNER JOIN once.
```

`joinOwner(bool $fetch = false, ?JoinType $type = null, ?string $alias = null)`
uses LEFT when creating a join without an explicit type. An omitted type reuses
an existing definition. Conflicting explicit types, paths, or alias spelling fail
rather than silently changing SQL meaning. Repeated fetch requests select the
target once. Use the generated project's `JoinType`, `Comparison`, and
`SortDirection` enums.

`useOwnerQuery('active_owner')` supplies a developer-owned alias for deliberate
separate joins. Alias names must be valid DQL identifiers and cannot collide
with roots or reserved subquery aliases. Do not take aliases from request input.

Ordering inside a joined scope contributes to the root query's ordering. For
example, `$owner->orderByName(SortDirection::DESC)` sorts tasks by owner name.
Ordering calls append in application call order, including nested scopes. Root
tie breakers such as `orderById()` should make pagination order explicit.
Custom ordering bindings persist independently of replaceable WHERE groups.
When count, existence, or aggregate execution omits ordering, its clone removes
only sort bindings that no retained clause still references.

## Additional ON conditions

WHERE conditions restrict the final root rows. `asJoinCondition()` instead adds
the scope's local predicates to its association's ON condition, represented by
Doctrine's mapped-association WITH clause. Choose it after a nonfetching join
mode and before adding predicates:

```php
use App\Database\Comparison;

$tasks = TaskQuery::create($manager)->filterByTenantId($authorizedTenantId);
$tasks->useOwnerQuery()
    ->asLeftJoin()
    ->asJoinCondition()
    ->filterByIsActive(true)
    ->end();

$tasks->useOwnerQuery()->asLeftJoin()->filterById(null, Comparison::ISNULL)->end();
$results = $tasks->find();
```

This is the equivalent of `LEFT JOIN user owner ON owner.id = task.owner_id AND
owner.is_active = :active WHERE owner.id IS NULL`. It returns tasks without an
active owner. Use `asNotExists()->filterByIsActive(true)` when absence is the whole
requirement; explicit ON conditions are useful when other joined predicates need
that alias.

ON scopes are nonfetching. Fetching a conditional relationship could make a real
related entity appear absent in the managed graph. Fetching that same conditional
alias later is also rejected. A separate unconditional fetch alias is supported
when the actual relationship is needed. Calling `getOwner()` after a nonfetching
conditional join still represents the actual owner and may execute a lazy read.

ON scopes cannot add nested joins, ordering, or fetches, belong to an open parent
WHERE group, or restrict an association mapped EAGER. Completed existence
predicates may be used within local ON conditions. ON bindings persist when a
separate named WHERE group is replaced or cleared.

## Inverse child existence scopes

When `Communication.file` points to File, `FileQuery::useCommunicationQuery()`
still filters files through matching communications:

```php
$files->useCommunicationQuery()
    ->asNotExists()
    ->filterByType(Communication::TYPE_EMAIL)
    ->end();
```

The returned `CommunicationChildQuery` supports `asExists()`, `asNotExists()`,
and `end()`. It does not expose join modes or generate an inverse collection.
The owning direction, `CommunicationQuery::useFileQuery()`, returns a File scope
with all four modes. Existence and join scopes can nest in either direction as
long as each scope's capability and fetch rules are respected.

Inverse existence scopes continue to allow choosing existence mode after filters;
using mode-first consistently also works. They reject ordering, bounds, DISTINCT,
fetch selections, grouping, and terminal execution, as before.

## Ownership, validation, and limits

1. Close the innermost scope first. Parent edits, execution, or cloning are blocked
   while a scope is open. `end(): void` captures its completed contribution. Closed
   scopes cannot be reused or closed again. Only the root query executes.
2. Generated scopes inherit concrete target query methods. Constructors must leave
   a fresh query. Custom methods must be alias-aware and remain within the scope's
   shape: joined scopes allow filters, mapped to-one joins, and ordering, while
   existence scopes retain their narrower predicate-only contract.
3. Joined scopes reject independent limits/offsets, DISTINCT, grouping/HAVING,
   indexed roots/joins, hints, scalar/partial selections, arbitrary/to-many joins,
   and terminal reads/writes/aggregation. Complete the root before invoking those
   operations. Unsupported attachment fails before SQL and before parent mutation.
4. Closed predicates, join conditions, and bindings are captured independently of
   retained child builders. Root clones have independent parameters and join
   definitions while sharing the same manager, connection, and managed objects.
   No scope executes, flushes, clears, or refreshes objects during construction.
5. A joined WHERE scope contributes one complete predicate to the parent's active
   AND/OR owner. Joins themselves remain global. Clearing an OR group removes its
   WHERE bindings; it does not undo an INNER JOIN, root ordering, or their persistent
   bindings. An INNER JOIN can therefore still exclude unmatched roots.
6. Existing single-column owning mappings are supported, including association-
   identified targets and composite parent roots for owning existence predicates.
   Composite foreign keys and inverse collection fetching remain unsupported.
   SQL limits and database-specific field behavior still follow their normal rules.

## Generate and upgrade

Run `vendor/bin/commonorm build`, then `vendor/bin/commonorm build --check`.
Rebuild `query/base/`, `query/child/`, `query/related/`, and the generated enums
together. The build owns `query/related/UserRelatedQuery.php`; concrete queries
and entity files remain application-owned. Concrete queries must be extendable.
Generation is database-independent and rejects unowned destinations before writes.

Owning entry points use relationship roles, such as `useOwnerQuery()`. Inverse
entry points use the child model and add `Via<Association>` for multiple roles.
An owning role that would collide with an inverse name also makes that inverse
name explicit. For a User with an owning `user → User` relationship, `useUserQuery()`
follows the owning role and `useUserViaUserQuery()` follows its inverse children.
Review affected concrete method names and callers when upgrading; generation does
not add compatibility aliases for ambiguous names. Generated mode methods and
`end()` belong only on scope subtypes, not ordinary application queries.

Package tests cover SQLite and disposable MySQL results, cold fetch query counts,
mixed nested modes, ON/WHERE ownership, type conversions, source independence,
existing root operations, and invalid shapes before SQL. An indexed MySQL fixture
also compares native results and EXPLAIN access paths with equivalent direct SQL.
These checks do not establish consuming application integration or production timings.
