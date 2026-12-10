# Aggregate reports

Use `aggregate()` after applying an entity query's filters. Generated methods build
`SUM`, `AVG`, `MIN`, `MAX`, counts, `GROUP BY`, `HAVING`, and report ordering.
`findAs()` executes one scalar SELECT and returns application-owned typed report
objects. It does not load entities or change the source query.

## Example schema and expected result

This example uses ordinary mappings with these fields:

| Entity | Fields |
| --- | --- |
| `Customer` | `id`: integer primary key; `tenantId`: integer; `name`: string |
| `Payment` | `id`: integer primary key; `tenantId`: integer; `customer`: required owning many-to-one to `Customer.id`; `amountCents`: required integer; `isPaid`: boolean; `paidAt`: nullable immutable datetime |

`Payment.customer` uses the physical `customer_id` column and supplies generated
`filterByCustomerId()` and `groupByCustomerId()` methods. A nullable relationship
also works, but its result DTO must accept a nullable grouping key.

The report shows each customer's total paid and payment count since a given date,
within one authorized tenant. Only totals of at least 100000 cents are included.
For Alice's paid payments of 60000 and 70000 cents and Bob's paid payment of 20000
cents, the report returns Alice with a total of `'130000'` and a count of `2`.
Unpaid rows, older payments, and other tenants' rows do not contribute. Customers
without matching payments do not appear.

## Before the generated report API

A concrete CommonORM query could already implement this report through Doctrine.
The following method belongs in the application's `PaymentQuery`, using the DTO
below and importing `Doctrine\DBAL\Types\Types`:

```php
/** Summarize filtered payments without loading their entities.
 * This example expects ordinary root filters and the schema above. It replaces
 * ordering and bounds on a clone; it is a report-specific method, not a general
 * adapter for arbitrary selections, joins, grouping, or query hints.
 * @param string $minimumTotalCents Minimum included customer total in whole cents.
 * @return list<CustomerPaymentSummary> Customer totals in descending order.
 * @throws \LogicException If a group or child scope is unfinished.
 * @throws \Exception If Doctrine compilation, execution, or DTO construction fails.
 */
public function summarizeByCustomer(string $minimumTotalCents): array
{
    $copy = clone $this;
    $alias = $copy->rootAlias;
    $total = 'SUM('.$alias.'.amountCents)';
    $minimum = ':minimumTotalCents';
    if ($this->entityManager->getConnection()->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
        $minimum = '('.$minimum.' + 0)';
    }
    $copy->query->select('NEW NAMED '.CustomerPaymentSummary::class.'('
        .'IDENTITY('.$alias.'.customer) AS customerId, '
        .$total.' AS totalPaidCents, COUNT('.$alias.'.id) AS paymentCount)')
        ->resetDQLPart('orderBy')->setFirstResult(0)->setMaxResults(null)
        ->groupBy($alias.'.customer')
        ->having($total.' >= '.$minimum)
        ->setParameter('minimumTotalCents', $minimumTotalCents, Types::BIGINT)
        ->orderBy($total, SortDirection::DESC->value)
        ->addOrderBy('IDENTITY('.$alias.'.customer)');

    return $copy->query->getQuery()->getResult();
}
```

Callers previously needed a separate method like this for each report shape.
The SQLite arithmetic on the bound threshold is necessary because aggregate
expressions do not inherit a column's numeric comparison rules. The generated
API handles that difference without requiring application code to repeat it.

## Generated CommonORM API

```php
use App\Database\Comparison;
use App\Database\SortDirection;
use App\Database\query\PaymentQuery;
use App\Reports\CustomerPaymentSummary;

$payments = PaymentQuery::create($manager)
    ->filterByTenantId($tenantId)
    ->filterByIsPaid(true)
    ->filterByPaidAt($since, Comparison::GREATER_EQUAL);

$rows = $payments->aggregate()
    ->groupByCustomerId()
    ->sumAmountCents('totalPaidCents')
    ->countRows('paymentCount')
    ->havingSumAmountCents('100000', Comparison::GREATER_EQUAL)
    ->orderBySumAmountCents(SortDirection::DESC)
    ->orderByCustomerId()
    ->findAs(CustomerPaymentSummary::class);
```

This produces the equivalent of:

```sql
SELECT customer_id, SUM(amount_cents), COUNT(*)
FROM payment
WHERE tenant_id = :tenant
  AND is_paid = :paid
  AND paid_at >= :since
GROUP BY customer_id
HAVING SUM(amount_cents) >= :minimum
ORDER BY SUM(amount_cents) DESC, customer_id ASC;
```

Doctrine chooses the physical SQL aliases and quoting. The report uses one query,
selecting only the grouping key and requested aggregate values. It does not issue
a count query, select an identifier window, or fetch each customer separately.
Appropriate application indexes still matter. For this predicate shape, evaluate
an index starting with `tenant_id`, `is_paid`, and `paid_at` against the real data
and execution plan; this feature does not create or prescribe a production index.

Define the report DTO in the application, outside generated directories:

```php
namespace App\Reports;

/** One customer's completed payment summary. */
final readonly class CustomerPaymentSummary
{
    public int $customerId;
    public string $totalPaidCents;
    public int $paymentCount;

    /** Store one grouped customer total without narrowing it to a PHP integer.
     * @param int $customerId Grouped customer identifier from the required relationship.
     * @param string $totalPaidCents SQL total in whole cents, retained as a numeric string.
     * @param int $paymentCount Number of matching payments.
     * @return void
     */
    public function __construct(int $customerId, string $totalPaidCents, int $paymentCount)
    {
        $this->customerId = $customerId;
        $this->totalPaidCents = $totalPaidCents;
        $this->paymentCount = $paymentCount;
    }
}
```

Aliases match constructor parameter names exactly. `groupByCustomerId()` defaults
to alias `customerId`; `groupByCustomerId('ownerId')` supplies a different alias.
Aliases must be ordinary PHP parameter names and must be unique. Every selected
alias must match a typed constructor parameter. Required parameters must be
selected; unselected optional parameters keep their constructor defaults.
Public, instantiable DTOs with ordinary parameters are supported. Variadic,
reference, untyped, and mapped CommonORM entity constructors are rejected.
The checks run before SQL, even if the report would return no groups.

## Supported operations and result types

| Generated call | Meaning and public output |
| --- | --- |
| `groupByCustomerId()` | Select and group a scalar field or supported foreign key; preserves its mapped PHP type. Multiple different keys are allowed. |
| `sumAmountCents('total')` | Integer/BIGINT/DECIMAL input returns a decimal `string`; FLOAT/SMALLFLOAT input returns `float`. |
| `avgAmountCents('average')` | Integer/BIGINT/DECIMAL input returns a numeric `string`; floating input returns `float`. Database precision and rounding still apply. |
| `minPaidAt('first')`, `maxPaidAt('last')` | Retain the original mapped conversion, including immutable dates, BIGINTs, booleans, and ordinal-enum public labels. |
| `countRows('payments')` | Count matching input rows as an `int`, including rows with nullable fields. |
| `countPaidAt('dated')` | Count non-null values of that field as an `int`. |
| `countDistinctCustomerId('customers')` | Count distinct non-null field/foreign-key values as an `int`. Database collation controls text equality. |
| `havingSumAmountCents($value, Comparison::GREATER_EQUAL)` | Bind a threshold to SQL HAVING; repeated calls combine with AND. |
| `orderBySumAmountCents(SortDirection::DESC)` | Sort by an aggregate without requiring that aggregate as an output column. |
| `orderByCustomerId()` | Sort by an ordinary field that must also be grouped. |
| `limit(20)` | Limit completed groups; `limit(null)` removes the limit, and `limit(0)` returns no rows. |

Every generated aggregate also has corresponding `having...()` and `orderBy...()`
methods. `countRows()` has `havingCountRows()` and `orderByCountRows()`.
Use the project's generated `Comparison` and `SortDirection` enums. Equality,
inequality, greater/less comparisons, `ISNULL`, and `ISNOTNULL` are supported in
HAVING. Null comparisons require a null value. `LIKE`, `IN`, and arbitrary SQL
expressions are not aggregate threshold operators. Count-row thresholds are
ordinary integers; counts never return SQL NULL.

Only genuinely numeric fields receive SUM/AVG methods. Ordinal enums remain
labels, not arithmetic operands. Their MIN/MAX and ordering use the original
stored ordinal order, rather than alphabetical label order. JSON/simple-array
fields receive a non-null count, without portable grouping, extrema, or DISTINCT
methods. Comparable foreign keys receive the same named operations as their
referenced scalar type.

Exact numeric thresholds are ordinary signed decimal strings, without exponent
notation. BIGINT thresholds must be integral. Generated signatures reject
incompatible PHP values; the runtime validates numeric strings before binding.
SQL errors and result/DTO conversion errors propagate without retries.

## Empty results, nulls, and numeric limits

1. A grouped report with no matching rows returns `[]`. A nullable grouping key
   produces its own NULL group, so the corresponding DTO parameter must be nullable.
2. An ungrouped report over no input returns one row: counts are `0`; SUM/AVG/MIN/MAX
   are `null`. A HAVING condition may remove that row. An ungrouped SUM DTO must
   accept `?string`, even when the source column is required.
3. For populated groups, aggregates over required fields are non-null. Aggregates
   over nullable fields can return NULL when all contributing values are NULL.
4. Exact-input totals are strings so MySQL totals larger than `PHP_INT_MAX` are
   retained. Counts remain within PHP's integer range; overflowing raw count values
   are rejected before conversion. BIGINT extrema keep the mapped `int|string` type.
5. SQLite can overflow its signed 64-bit integer SUM and raises an exception. It
   also uses approximate arithmetic for DECIMAL/AVG in relevant cases. A numeric
   string result does not create decimal precision the database did not provide.
   MySQL DECIMAL precision/scale and overflow rules also remain in force. Floating
   results are approximate and must be finite.

## Query snapshots and supported joins

Apply generated and concrete application filters before `aggregate()`. The returned
builder does not provide entity filters or entity read/write methods. It retains a
snapshot of the completed WHERE predicates and typed bindings, including named OR
groups and related `EXISTS`/`NOT EXISTS` predicates. Unfinished groups or child scopes
are rejected. Later source query edits do not change a report, and report clones
have independent builders and parameter wrappers.

The source manager and connection are shared, including its active transaction and
enabled Doctrine filters at execution time. No pending changes are flushed. Source
ordering, offset, limit, and redundant root DISTINCT are removed only from the report
snapshot. Report `limit()` applies after grouping. Existing entity `find()`, `count()`,
and pagination behavior is unchanged. This API has no implicit group-count query or
aggregate pagination/streaming contract; its returned group list is materialized.

Mapped owning to-one joins, including safe chains and bound additional join
conditions, are supported. Fetch selections are dropped without dropping their
joins or bindings. Arbitrary joins, inverse/to-many joins, collection-pagination
flags, multiple roots, scalar/partial source selections, indexed roots/joins,
inheritance, existing GROUP BY/HAVING, and query hints are rejected. Such shapes
require a separately designed report rather than guessing how to preserve totals.

A repeated payment row would inflate SUM and COUNT. `SUM(DISTINCT amount_cents)`
cannot fix that: two real payments may have the same amount. Use the existing
related-record EXISTS API when a child only determines whether a root qualifies.
Customer reports including zero matching payments need a deliberately designed
outer-join report and are outside this root-payment API.

## Upgrade and verification

Run `vendor/bin/commonorm build` and `vendor/bin/commonorm build --check` after
upgrading. The generated `query/aggregate/PaymentAggregateQuery.php` file and its
entity-query entry point are rebuilt together. Concrete queries and application
DTOs are preserved. Generation remains independent of a database. An unowned
aggregate destination or conflicting generated method names fails before writes.

Package tests verify SQLite and disposable MySQL behavior, one narrow SELECT,
absence of entity hydration, snapshot independence, invalid input before SQL,
nullable/large/decimal/date/enum results, and generated-file ownership. An indexed
400-payment MySQL fixture compares result values and EXPLAIN index/scan/sort behavior
against equivalent direct SQL. These checks do not establish consuming application
integration, production timings, publication, or deployment.
