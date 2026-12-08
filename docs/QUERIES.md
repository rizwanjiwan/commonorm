# Using generated queries

Generated queries expose named methods such as `filterByEmail()` and `orderById()`. Each method updates Doctrine's query builder immediately. Keep application searches in concrete query classes and specialized database operations in concrete repositories. Rebuilding replaces generated bases and preserves those concrete files.

Examples use the `App\Database` namespace and the `User` mapping from the [README](../README.md). The phone, created, and deletion examples additionally require mapped `phone`, `created`, and ordinal-enum `isDeleted` fields. Relationship examples assume a `Post` entity with an owning `user` association as described in the [schema guide](SCHEMA.md#owning-relationships). Only methods for fields and relationships present in your XML are generated.

## Start a query

Load Composer and bootstrap the project once at the request or job boundary:

```php
use App\Database\Comparison;
use App\Database\SortDirection;
use App\Database\entities\User;
use App\Database\query\UserQuery;
use rizwanjiwan\commonorm\Runtime\Project;

require __DIR__.'/vendor/autoload.php';

$project = new Project(__DIR__);
$manager = $project->getDefaultManager();

$query = UserQuery::create($manager);
$users = $query->filterByName('Ada')->orderById()->find();
```

The generated project `Comparison` and `SortDirection` enums are the types accepted by its generated methods. Import these project enums, rather than passing operator strings or the package's own enums.

A repository supplies the same concrete query type using its own manager:

```php
$repository = User::getRepository($manager);
$users = $repository->query()->filterByEmail('ada@example.test')->find();
```

Each `create()` or repository `query()` call starts an independent query. `getDefaultManager()` also binds the manager to the current scope, allowing `UserQuery::create()` and `User::getRepository()` without explicit manager arguments. Prefer explicit arguments when the caller owns a particular manager or transaction. Bind a fresh manager at each request/job boundary; see the [bootstrap rules](../README.md#application-bootstrap-and-queries).

The following snippets assume the imports and manager above unless a full class is shown.

## Comparisons and values

Equality is the default. Pass the generated comparison enum to change it:

```php
$exact = UserQuery::create($manager)->filterByName('Ada')->find();
$laterIds = UserQuery::create($manager)
    ->filterById(100, Comparison::GREATER_EQUAL)
    ->find();
$selected = UserQuery::create($manager)
    ->filterById([10, 20, 30], Comparison::IN)
    ->find();
```

| Comparison | Meaning | Expected value |
| --- | --- | --- |
| `EQUAL` | `=`; `IS NULL` for a null value | Scalar or null |
| `NOT_EQUAL` | `<>`; `IS NOT NULL` for a null value | Scalar or null |
| `GREATER_THAN`, `GREATER_EQUAL` | `>`, `>=` | Compatible non-null scalar |
| `LESS_THAN`, `LESS_EQUAL` | `<`, `<=` | Compatible non-null scalar |
| `LIKE`, `NOT_LIKE` | SQL pattern comparison | String pattern |
| `IN`, `NOT_IN` | Membership or exclusion | Homogeneous list of compatible non-null values |
| `ISNULL`, `ISNOTNULL` | Explicit null checks | Null |

These value rules describe scalar columns. JSON and simple-array fields accept array column values and should not be treated as scalar membership lists.

Values are bound through Doctrine. They are not inserted into SQL strings. Generated signatures and list validation reject incompatible values. Scalar columns require `IN` or `NOT_IN` when given a list; associative arrays and lists containing null or mixed value types are rejected.

Empty `IN` matches no rows. Empty `NOT_IN` adds a true condition, which makes an enclosing OR group true as well. Ordinary SQL null rules still apply to a nonempty `NOT_IN`: it does not include null-valued rows automatically.

Null checks on the optional phone field:

```php
$withoutPhone = UserQuery::create($manager)->filterByPhone(null)->find();
$withPhone = UserQuery::create($manager)
    ->filterByPhone(null, Comparison::ISNOTNULL)
    ->find();
```

Passing null with `NOT_EQUAL` also means `IS NOT NULL`. Passing null with a range or pattern comparison is rejected.

LIKE values retain their pattern meaning:

```php
$matching = UserQuery::create($manager)
    ->filterByName('%Ada%', Comparison::LIKE)
    ->find();
```

`%` matches any sequence and `_` matches one character. Binding prevents values from becoming SQL syntax; it does not escape these pattern characters. If a search requires literal `%` or `_`, implement and test escaping for the chosen database in a named application method. Case and accent matching follow the database's collation and operator behavior; SQLite and MySQL can differ.

Use generated public label constants for ordinal enum fields:

```php
$active = UserQuery::create($manager)
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->find();
```

`IS_DELETED_FALSE` is a public value. `COL_IS_DELETED` identifies a physical column and is not a value. Do not pass stored numeric ordinals instead of labels; Doctrine's type conversion owns that boundary.

Date filters accept `DateTimeImmutable` for the supported immutable date/time mappings:

```php
$cutoff = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));
$recent = UserQuery::create($manager)
    ->filterByCreated($cutoff, Comparison::GREATER_EQUAL)
    ->find();
```

Choose timezone handling in the application and format dates at the output boundary.

## AND filters

Filters outside an OR group combine with AND:

```php
$users = UserQuery::create($manager)
    ->filterByName('Ada')
    ->filterByEmail('%@example.test', Comparison::LIKE)
    ->find();
```

This expresses `name = :name AND email LIKE :email`. The placeholder names here explain the logic; commonorm generates its own binding names. Repeating an ordinary filter adds another AND condition rather than replacing the earlier filter.

## OR groups in concrete queries

Add application search methods to `src/Database/query/UserQuery.php`. The group methods are protected and are used inside that concrete class. Preserve any other methods already in the file:

```php
namespace App\Database\query;

use App\Database\Comparison;
use App\Database\query\base\UserQueryBase;

/** Application searches composed from the generated User filters. */
class UserQuery extends UserQueryBase
{
    /** Match name or email with a LIKE pattern, or clear this search when empty.
     * @param string $search Search text; percent and underscore retain LIKE wildcard meaning.
     * @return static This query with the named search group replaced.
     * @throws \LogicException If another OR group is already open.
     * @throws \InvalidArgumentException If a generated filter rejects its comparison.
     */
    public function filterBySearch(string $search): static
    {
        $this->beginOrGroup('search');
        if ($search !== '') {
            $this->filterByName('%'.$search.'%', Comparison::LIKE)
                ->filterByEmail('%'.$search.'%', Comparison::LIKE);
        }
        $this->endOrGroup();

        return $this;
    }
}
```

Callers keep a named, typed API:

```php
$users = UserQuery::create($manager)
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->filterBySearch('Ada')
    ->orderById()
    ->find();
```

The logic is `is_deleted = :deleted AND (name LIKE :name OR email LIKE :email)`. The deletion label is converted to its stored ordinal when bound.

The group name belongs to the concrete application's search method. Opening the same name replaces its previous conditions and removes its old bindings. Different group names combine with AND, allowing shapes such as `A AND (B OR C) AND (D OR E)`.

With the method above:

```php
$query = UserQuery::create($manager)
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->filterBySearch('Ada');

$query->filterBySearch('Bob'); // Replace only the search group.
$query->filterBySearch('');    // Clear that group; keep the deletion filter.
```

An empty group adds no condition. Groups cannot nest. Starting a second group before closing the first throws `LogicException`. Executing or cloning a query with an unfinished group also throws. There is no public `_or()`, callback group builder, or general nested AND/OR API. For `(A AND B) OR (C AND D)`, put a deliberately composed Doctrine query in a specialized repository method.

## Ordering and results

Ordering methods add terms in call order:

```php
$users = UserQuery::create($manager)
    ->orderByName(SortDirection::ASC)
    ->orderById(SortDirection::DESC)
    ->find();
```

The default direction is `ASC`. The ID term provides a stable tie-breaker for equal names. Subsequent ordering calls append; they do not clear previous ordering. Select allowed sort fields through named methods rather than inserting request-supplied field names or SQL into the query.

| Method | Result and behavior |
| --- | --- |
| `find()` | A `list<User>`, possibly empty; respects an explicit limit |
| `findOne()` | First `User` or null; applies a one-row limit on a clone |
| `requireOne()` | First matching `User`; throws `UnexpectedValueException` when none match |
| `exists()` | Boolean based on `findOne()`; can hydrate one entity |
| `count()` | Integer count of matches, ignoring ordering and limits on a clone |
| `paginate($page, $pageSize)` | A typed `Page<User>` with results and total count |

`requireOne()` does not assert that exactly one row matches. Use ordering when the choice of first row matters. Query construction and filter chaining do not fetch results; execution methods can surface Doctrine/database errors.

For composite identifiers, the current count implementation loads distinct scalar identifier rows and counts them in PHP. Account for that cost in large specialized queries.

## Pagination, limits, and clones

```php
$query = UserQuery::create($manager)->orderByName()->orderById();
$page = $query->paginate(2, 25);

$users = $page->getResults();
$pageNumber = $page->getPage();
$total = $page->getTotal();
$lastPage = $page->getLastPage();

$allUsers = $query->find(); // Pagination did not add a limit to this query.
```

Page numbers start at one, and page size must be positive. Pagination counts matches and fetches the requested page as separate operations. It returns fetched results, not a deferred query. Reading the page's getters issues no SQL. `getLastPage()` returns zero for an empty result set. A page beyond the available results can be empty while retaining the matching total.

Use `limit($maximum)` to limit `find()`, and `limit(null)` to clear that limit. Negative limits are rejected. `count()` ignores a prior limit, `findOne()` uses its own one-row limit, and `paginate()` uses its requested page size. These methods preserve the original query's limit. An unlimited `find()` loads all matches; it is not a streaming or batching API.

Query objects are mutable. Clone a completed query when deriving independent searches:

```php
$base = UserQuery::create($manager)->filterByIsDeleted(User::IS_DELETED_FALSE);

$adaQuery = clone $base;
$ada = $adaQuery->filterBySearch('Ada')->find();

$bobQuery = clone $base;
$bob = $bobQuery->filterBySearch('Bob')->find();
```

The builder, bindings, and group expressions are copied. The manager and its managed entities remain shared; a query clone does not create a new transaction or identity map. A normal assignment such as `$other = $base` keeps the same query object.

## Relationships and joins

Assume `Post.user` owns a single-column foreign key to `User.id`. Add these imports for the example:

```php
use App\Database\query\PostQuery;

$user = UserQuery::create($manager)->filterById(10)->requireOne();
// Apply this application's authorization checks before using the user as an owner.

$posts = PostQuery::create($manager)
    ->filterByUser($user)
    ->joinUser(true)
    ->orderById()
    ->find();
```

`filterByUser($user)` uses the model's identifier; a non-null model with no identifier is rejected. `filterByUserId($id)` filters the same relationship through its scalar identifier. `filterByUser(null)` performs a null relationship check. Neither form supplies application authorization or proves that an arbitrary identifier exists.

`joinUser()` adds a LEFT JOIN. `joinUser(true)` also selects the related entity so accessing it need not cause one additional read per result. Joining alone does not filter to a particular user and does not generate an inner join. Repeated calls reuse that generated join. The generator supports the owning single-column associations described in the schema guide; it does not generate inverse collections, `useUserQuery()`, or a complete relationship traversal API.

## Custom DQL expressions

DQL is Doctrine's query language: expressions refer to mapped entity properties rather than physical table/column names. The root alias used by commonorm is `e`. A developer-owned expression can participate in existing filters and OR groups through protected `addFilter()`.

For example, add this method to the concrete `UserQuery` above:

```php
/** Compare an email using a lowercased DQL expression and a bound string value.
 * @param string $email Email to compare after lowercasing.
 * @return static This query with an additional condition in the current group or outer AND.
 * @throws \InvalidArgumentException If the comparison or binding value is rejected.
 */
public function filterByEmailCaseInsensitive(string $email): static
{
    $this->addFilter('LOWER(e.email)', strtolower($email), Comparison::EQUAL, \Doctrine\DBAL\Types\Types::STRING);

    return $this;
}
```

Callers can combine it in either order with generated filters:

```php
$user = UserQuery::create($manager)
    ->filterByEmailCaseInsensitive('ADA@EXAMPLE.TEST')
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->findOne();
```

The expression and binding type belong to the handwritten method. Only values come from callers; never accept a request value as the expression itself. The method uses the inherited condition/binding mechanism, so later filters retain it. This example targets ordinary string email mappings; database case conversion and Unicode behavior still need application-specific validation.

`addFilter()` accepts a comparable DQL expression, a value, a closed comparison enum, and a DBAL type. It is not a general raw-predicate or native-SQL API. Complex DQL can instead live in a concrete repository method using the existing entity manager's `createQueryBuilder()`, its expression builder, and parameter binding. Such a separate query owns all its predicates and does not inherit filters from a commonorm query object.

## Native SQL in concrete repositories

Use the repository's existing manager connection when an operation needs actual database SQL. Keep the operation behind a named method with an explicit return type. This small aggregate illustrates the connection, generated identifier constants, and binding boundary:

```php
namespace App\Database\repositories;

use App\Database\entities\User;
use App\Database\repositories\base\UserRepositoryBase;

/** Application database operations for users. */
class UserRepository extends UserRepositoryBase
{
    /** Count stored users matching an email LIKE pattern through native SQL.
     * @param string $pattern Complete LIKE pattern; percent and underscore remain wildcards.
     * @return int Number of matching stored users.
     * @throws \Doctrine\DBAL\Exception If SQL execution fails.
     */
    public function countByEmailPattern(string $pattern): int
    {
        $connection = $this->entityManager->getConnection();
        $sql = 'SELECT COUNT(*) FROM '.$connection->quoteIdentifier(User::TABLE_NAME)
            .' WHERE '.$connection->quoteIdentifier(User::COL_EMAIL).' LIKE :email';

        return (int) $connection->executeQuery($sql, ['email' => $pattern])->fetchOne();
    }
}
```

```php
$total = User::getRepository($manager)->countByEmailPattern('%@example.test');
```

Generated constants and identifier quoting keep physical names tied to the model. Parameter placeholders bind values, not identifiers or SQL syntax. Arrays here are DBAL's parameter payload; normal model access still uses generated getters, setters, and filters.

Native parameters do not infer ORM mapping conversions. When binding enum labels or immutable dates, supply the mapped DBAL type explicitly in `executeQuery()`/`executeStatement()`'s third argument. Generated enum `..._TYPE` constants identify their registered conversion type; the project's manager initializes those registrations. Do not assume an untyped label is already its physical stored ordinal.

For an ordinary filtered count, `filterByEmail($pattern, Comparison::LIKE)->count()` already provides the generated API. A specialized repository method can hold SQL for reporting or database-specific features that need a separate operation.

Native SQL uses the same connection and participates in an active transaction, subject to the database's normal behavior. It does not automatically apply a query object's filters, ORM filters, authorization rules, or pending unflushed model changes. DBAL returns scalar or row data; convert fixed-shape application results into typed records. Entity hydration requires a deliberately configured Doctrine native query and result-set mapping.

For native writes, use DBAL's `executeStatement()` with bound values. Such writes bypass ORM change tracking and lifecycle callbacks. Refresh or clear affected managed state deliberately before relying on it. Never retry failed writes automatically. SQL that uses platform-specific features needs tests on that platform; MySQL SQL does not become SQLite SQL automatically.

## Current limits and common mistakes

1. Add methods to concrete query/repository classes. Do not edit generated bases to keep application behavior; the next build replaces them.
2. AND chaining and flat named OR groups are implemented. Nested groups and a general custom-condition builder are not. Do not assume Propel's `_or()`, `condition()`, or `combine()` methods exist.
3. There is no public `whereSql()`, `getQueryBuilder()`, or native SQL fragment method on commonorm queries. The protected Doctrine builder remains available to subclasses for deliberate customization, but it is not a stable predicate-composition boundary.
4. Do not mix direct `$this->query->where()`, `andWhere()`, or `orWhere()` calls with generated filters. Commonorm rebuilds WHERE from its owned conditions; a later generated filter or completed group can discard direct WHERE changes and leave their parameters behind. Use `addFilter()` for a supported custom DQL comparison, or a separately owned Doctrine query in a repository for more complex predicates. This can otherwise make behavior depend on call order.
5. Physical `COL_...` constants are for database identifiers; DQL uses mapped property expressions. Public enum constants are values. Keep those roles separate.
6. A fetch join improves related-object loading but does not authorize access or supply an owner filter. A reference object does not prove an identifier exists.
7. Pagination, count, and first-result helpers work on clones. Query assignment does not clone, and a clone still shares its manager. Reset or replace request/job scope at the application boundary.

See the [AI integration guide](AI-INTEGRATION.md) for repository-wide usage rules and the [migration guide](MIGRATING-FROM-PROPEL.md#5-port-handwritten-behavior) when porting existing callers.
