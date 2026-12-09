<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use rizwanjiwan\commonorm\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Rejected operands must leave real generated BIGINT queries usable, including their named groups. */
class ComparisonValidationTest extends PackageTestCase
{
    /** Generate the fixture API and install only its handwritten concrete query before metadata loads.
     * @return void
     * @throws \Exception If generation, schema creation, or fixture persistence fails.
     */
    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $directory = __DIR__.'/Fixtures/comparisons';
        $mapping = file_get_contents($directory.'/ComparisonRecord.dcm.xml.tpl');
        $path = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->configuration->namespace).'.entities.ComparisonRecord.dcm.xml';
        file_put_contents($path, str_replace('NAMESPACE', $this->configuration->namespace, $mapping));
        $build = new CommandTester(Application::create($this->configuration->root, $this->project)->find('build'));
        self::assertSame(0, $build->execute([]), $build->getDisplay());
        $query = file_get_contents($directory.'/ComparisonRecordQuery.php.tpl');
        file_put_contents($this->configuration->sourceDirectory.'/query/ComparisonRecordQuery.php', str_replace('NAMESPACE', $this->configuration->namespace, $query));
        $manager = $this->createSchema();
        $class = $this->generated('entities\\ComparisonRecord');
        self::assertSame('bigint', $manager->getClassMetadata($class)->getFieldMapping('id')->type);
        foreach ([1 => 'Existing predicate', 2 => 'Existing predicate', 10 => 'Extra predicate', 20 => 'Other predicate'] as $id => $name) {
            $class::getRepository($manager)->save((new $class())->setId($id)->setName($name));
        }
        $manager->clear();
    }

    /** Both individual BIGINT representations are valid, but mixing their PHP types in one list is not.
     * @return iterable<string, array{string, list<int|string>}> Operators and late-invalid operands.
     */
    public static function mixedLists(): iterable
    {
        foreach (['IN', 'NOT_IN'] as $operator) {
            yield $operator.' integer then string' => [$operator, [1, '2']];
            yield $operator.' string then integer' => [$operator, ['1', 2]];
            yield $operator.' invalid third member' => [$operator, [1, 2, '10']];
        }
    }

    /** A rejected generated filter cannot leave orphaned parameters or consume a parameter number.
     * @param string $operator Membership operator name from the generated enum.
     * @param list<int|string> $invalid Individually valid BIGINT values with heterogeneous PHP types.
     * @return void
     * @throws \Exception If post-rejection execution or valid filtering fails.
     */
    #[DataProvider('mixedLists')]
    public function testRejectedGeneratedListsPreserveBindingsAndAllowFurtherQueries(string $operator, array $invalid): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('Existing predicate')->orderById();
        $control = clone $query;
        $before = $query->boundParameters()->toArray();
        try {
            $query->filterById($invalid, constant($comparison.'::'.$operator));
            self::fail('Mixed BIGINT representations must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('homogeneous', $exception->getMessage());
        }
        self::assertSame($before, $query->boundParameters()->toArray());
        self::assertSame([1, 2], $this->ids($query->find()));
        self::assertSame(2, $query->count());
        $copy = clone $query;
        $valid = $operator === 'IN' ? [2] : [1];
        $copy->filterById($valid, constant($comparison.'::'.$operator));
        $control->filterById($valid, constant($comparison.'::'.$operator));
        self::assertEquals($control->boundParameters()->toArray(), $copy->boundParameters()->toArray(), 'Rejected validation must not advance the parameter counter.');
        self::assertSame([2], $this->ids($copy->find()));
        self::assertSame([1, 2], $this->ids($query->find()));
        $query->filterById(['1', '2'], $comparison::IN)->filterByName('Existing%', $comparison::LIKE);
        self::assertSame([1, 2], $this->ids($query->find()));
    }

    /** Custom concrete queries also need full shared validation when generated member checks are bypassed.
     * @return iterable<string, array{string, list<mixed>}> Late invalid shared operands.
     */
    public static function invalidSharedLists(): iterable
    {
        foreach (['IN', 'NOT_IN'] as $operator) {
            yield $operator.' null after valid' => [$operator, [1, null]];
            yield $operator.' nested list after valid' => [$operator, [1, [2]]];
            yield $operator.' float after valid' => [$operator, [1, 2.5]];
        }
    }

    /** Active group members and parameter ownership survive rejection and later replacement/clearing.
     * @param string $operator Membership operator name.
     * @param list<mixed> $invalid Invalid member following an otherwise valid member.
     * @return void
     * @throws \Exception If closing, replacing, clearing, or executing the query fails.
     */
    #[DataProvider('invalidSharedLists')]
    public function testRejectedSharedListsPreserveAnActiveOrGroup(string $operator, array $invalid): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('Existing predicate')->orderById();
        $outer = $query->boundParameters()->toArray();
        $query->beginSelection()->filterById(1);
        $before = $query->boundParameters()->toArray();
        try {
            $query->filterBySharedId($invalid, constant($comparison.'::'.$operator));
            self::fail('The shared boundary must reject invalid list members.');
        } catch (\InvalidArgumentException) {
            self::assertSame($before, $query->boundParameters()->toArray());
        }
        $query->finishSelection();
        self::assertSame([1], $this->ids($query->find()));
        self::assertSame(1, $query->count());
        $copy = clone $query;
        $copy->beginSelection()->filterById(2)->finishSelection();
        self::assertSame([2], $this->ids($copy->find()));
        self::assertSame([1], $this->ids($query->find()));
        $query->clearSelection();
        self::assertSame($outer, $query->boundParameters()->toArray());
        self::assertSame([1, 2], $this->ids($query->find()));
        $query->filterById([2], $comparison::IN);
        self::assertSame([2], $this->ids($query->find()));
        self::assertSame([2], $this->ids($copy->find()));
    }

    /** Completed groups remain intact when a later ordinary filter is rejected.
     * @param string $operator Membership operator name.
     * @return void
     * @throws \Exception If query execution or group replacement fails.
     */
    #[DataProvider('membershipOperators')]
    public function testRejectedFilterPreservesCompletedGroupsAndIndependentClones(string $operator): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('%predicate', $comparison::LIKE)->orderById();
        $outer = $query->boundParameters()->toArray();
        $query->beginSelection()->filterById(1)->filterByName('Extra predicate')->finishSelection();
        $before = $query->boundParameters()->toArray();
        try {
            $query->filterById([1, '2'], constant($comparison.'::'.$operator));
            self::fail('The later filter must be rejected without changing existing groups.');
        } catch (\InvalidArgumentException) {
            self::assertSame($before, $query->boundParameters()->toArray());
        }
        self::assertSame([1, 10], $this->ids($query->find()));
        $copy = clone $query;
        $query->beginSelection()->filterById(20)->finishSelection();
        self::assertSame([20], $this->ids($query->find()));
        self::assertSame([1, 10], $this->ids($copy->find()));
        $query->clearSelection();
        self::assertSame($outer, $query->boundParameters()->toArray());
        self::assertSame(4, $query->count());
        $query->filterById([2], $comparison::IN);
        self::assertSame([2], $this->ids($query->find()));
        self::assertSame(2, $copy->count());
    }

    /** Include both membership operators independently of their operand data.
     * @return iterable<string, array{string}> Generated membership operator names.
     */
    public static function membershipOperators(): iterable
    {
        yield 'IN' => ['IN'];
        yield 'NOT_IN' => ['NOT_IN'];
    }

    /** A rejected member during explicit group replacement must preserve the replacement's valid terms.
     * @param string $operator Membership operator name.
     * @return void
     * @throws \Exception If replacement, valid subsequent filters, or execution fails.
     */
    #[DataProvider('membershipOperators')]
    public function testRejectedOperandWhileReplacingAGroupPreservesItsNewTerms(string $operator): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('%predicate', $comparison::LIKE)->orderById();
        $outer = $query->boundParameters()->toArray();
        $query->beginSelection()->filterById(1)->finishSelection();
        $previous = clone $query;
        $query->beginSelection()->filterByName('Extra predicate');
        $before = $query->boundParameters()->toArray();
        try {
            $query->filterById([1, '2'], constant($comparison.'::'.$operator));
            self::fail('Invalid replacement operands must not add bindings.');
        } catch (\InvalidArgumentException) {
            self::assertSame($before, $query->boundParameters()->toArray());
        }
        $query->filterById($operator === 'IN' ? [2] : [1, 10, 20], constant($comparison.'::'.$operator))->finishSelection();
        self::assertSame([2, 10], $this->ids($query->find()));
        self::assertSame([1], $this->ids($previous->find()));
        $query->clearSelection();
        self::assertSame($outer, $query->boundParameters()->toArray());
        self::assertSame(4, $query->count());
        self::assertSame(1, $previous->count());
    }

    /** An empty group containing only a rejected filter must add neither conditions nor parameters.
     * @param string $operator Membership operator name.
     * @return void
     * @throws \Exception If the completed empty group cannot execute or clone.
     */
    #[DataProvider('membershipOperators')]
    public function testGroupContainingOnlyARejectedFilterCanBeClosedAndCleared(string $operator): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('Existing predicate')->orderById();
        $before = $query->boundParameters()->toArray();
        $query->beginSelection();
        try {
            $query->filterById([1, '2'], constant($comparison.'::'.$operator));
            self::fail('The rejected filter must leave the group empty.');
        } catch (\InvalidArgumentException) {
            self::assertSame($before, $query->boundParameters()->toArray());
        }
        $query->finishSelection();
        self::assertSame([1, 2], $this->ids($query->find()));
        self::assertSame(2, (clone $query)->count());
        $query->clearSelection()->filterById([2], $comparison::IN);
        self::assertSame([2], $this->ids($query->find()));
    }

    /** Numeric BIGINT operands reach the shared boundary without being coerced into strings.
     * @return iterable<string, array{string, int}> Pattern operators and invalid numeric operands.
     */
    public static function numericPatterns(): iterable
    {
        foreach (['LIKE', 'NOT_LIKE'] as $operator) {
            yield $operator.' positive integer' => [$operator, 1];
            yield $operator.' zero' => [$operator, 0];
            yield $operator.' negative integer' => [$operator, -1];
        }
    }

    /** Pattern rejection preserves previous parameters and permits a valid string pattern afterward.
     * @param string $operator Pattern operator name.
     * @param int $invalid Numeric operand accepted individually by the generated BIGINT signature.
     * @return void
     * @throws \Exception If valid subsequent filtering fails.
     */
    #[DataProvider('numericPatterns')]
    public function testNumericPatternsAreRejectedBeforeBinding(string $operator, int $invalid): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('Existing predicate')->orderById();
        $control = clone $query;
        $before = $query->boundParameters()->toArray();
        try {
            $query->filterById($invalid, constant($comparison.'::'.$operator));
            self::fail('Pattern comparisons require string operands.');
        } catch (\InvalidArgumentException) {
            self::assertSame($before, $query->boundParameters()->toArray());
        }
        self::assertSame([1, 2], $this->ids($query->find()));
        self::assertSame(2, $query->count());
        $query->filterById('1%', constant($comparison.'::'.$operator));
        $control->filterById('1%', constant($comparison.'::'.$operator));
        self::assertEquals($control->boundParameters()->toArray(), $query->boundParameters()->toArray());
        self::assertSame($operator === 'LIKE' ? [1] : [2], $this->ids($query->find()));
    }

    /** Invalid non-string operands also leave a valid term inside an active group intact.
     * @return iterable<string, array{string, mixed}> Shared pattern validation cases.
     */
    public static function invalidSharedPatterns(): iterable
    {
        foreach (['LIKE', 'NOT_LIKE'] as $operator) {
            yield $operator.' float' => [$operator, 1.5];
            yield $operator.' boolean' => [$operator, false];
            yield $operator.' list' => [$operator, [1]];
            yield $operator.' null' => [$operator, null];
        }
    }

    /** Shared pattern validation must preserve the active group's conditions and owned bindings.
     * @param string $operator Pattern operator name.
     * @param mixed $invalid Operand that is not a string pattern.
     * @return void
     * @throws \Exception If the retained group cannot execute or clear.
     */
    #[DataProvider('invalidSharedPatterns')]
    public function testPatternRejectionPreservesAnActiveGroup(string $operator, mixed $invalid): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('Existing predicate')->beginSelection()->filterById(2);
        $before = $query->boundParameters()->toArray();
        try {
            $query->filterBySharedId($invalid, constant($comparison.'::'.$operator));
            self::fail('Shared pattern comparisons require string operands.');
        } catch (\InvalidArgumentException) {
            self::assertSame($before, $query->boundParameters()->toArray());
        }
        $query->finishSelection();
        self::assertSame([2], $this->ids($query->find()));
        self::assertSame(1, $query->count());
        $query->clearSelection();
        self::assertCount(1, $query->boundParameters());
        self::assertSame(2, $query->count());
    }

    /** Valid strings keep their percent/underscore behavior, including numeric strings on a BIGINT field.
     * @return iterable<string, array{string, string, list<int>, list<int>}> Patterns and expected LIKE/NOT_LIKE rows.
     */
    public static function stringPatterns(): iterable
    {
        yield 'numeric prefix' => ['id', '1%', [1, 10], [2, 20]];
        yield 'single character' => ['id', '_', [1, 2], [10, 20]];
        yield 'numeric string' => ['id', '1', [1], [2, 10, 20]];
        yield 'name wildcard' => ['name', 'Existing predicat_', [1, 2], [10, 20]];
        yield 'empty name pattern' => ['name', '', [], [1, 2, 10, 20]];
    }

    /** Execute valid LIKE and NOT_LIKE string patterns rather than comparing generated DQL text.
     * @param string $field Generated field used for the pattern.
     * @param string $pattern Valid string operand.
     * @param list<int> $included Expected IDs for LIKE.
     * @param list<int> $excluded Expected IDs for NOT_LIKE.
     * @return void
     * @throws \Exception If valid string binding or execution fails.
     */
    #[DataProvider('stringPatterns')]
    public function testValidPatternsPreserveWildcardSemantics(string $field, string $pattern, array $included, array $excluded): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        foreach (['LIKE' => $included, 'NOT_LIKE' => $excluded] as $operator => $expected) {
            $query = $class::getRepository()->query()->orderById();
            if ($field === 'id') { $query->filterById($pattern, constant($comparison.'::'.$operator)); }
            else { $query->filterByName($pattern, constant($comparison.'::'.$operator)); }
            self::assertSame($expected, $this->ids($query->find()));
        }
    }

    /** Empty membership lists retain their established false/true semantics and do not bind parameters.
     * @return void
     * @throws \Exception If an empty-list query cannot execute.
     */
    public function testEmptyMembershipListsRetainTheirSemantics(): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('Existing predicate');
        $empty = clone $query;
        self::assertSame([], $empty->filterById([], $comparison::IN)->find());
        self::assertSame([1, 2], $this->ids($query->filterById([], $comparison::NOT_IN)->orderById()->find()));
        self::assertCount(1, $empty->boundParameters());
        self::assertCount(1, $query->boundParameters());
    }

    /** Large ID lists use one binding while real execution still respects limits and exclusions.
     * @return void
     * @throws \Exception If binding, cloning, or executing the native SQLite query fails.
     */
    public function testLargeMembershipListsUseOneBindingAndPreserveResults(): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $ids = range(1, 20000);
        $query = $class::getRepository()->query()->filterById($ids, $comparison::IN)->orderById()->limit(2);
        self::assertCount(1, $query->boundParameters());
        self::assertSame($ids, $query->boundParameters()->first()->getValue());
        self::assertSame(\Doctrine\DBAL\ArrayParameterType::STRING, $query->boundParameters()->first()->getType());
        self::assertSame([1, 2], $this->ids($query->find()));
        self::assertSame(4, $query->count());
        $copy = clone $query;
        $copy->filterById([1, 2], $comparison::NOT_IN);
        self::assertSame([10, 20], $this->ids($copy->find()));
        self::assertSame([1, 2], $this->ids($query->find()));
    }

    /** Replacing or clearing list-bearing groups removes their array bindings without altering clones.
     * @return void
     * @throws \Exception If group replacement, cloning, or query execution fails.
     */
    public function testArrayBindingsRetainGroupOwnershipAndLargeBigintStrings(): void
    {
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        $query = $class::getRepository()->query()->filterByName('Existing predicate')->orderById();
        $query->beginSelection()->filterById(['1', '2'], $comparison::IN)->finishSelection();
        $copy = clone $query;
        $query->beginSelection()->filterByName(['Extra predicate', "Unknown') OR 1=1 --"], $comparison::IN)->finishSelection();
        self::assertCount(2, $query->boundParameters());
        self::assertSame([], $query->find());
        self::assertSame([1, 2], $this->ids($copy->find()));
        $query->clearSelection();
        self::assertCount(1, $query->boundParameters());
        self::assertSame([1, 2], $this->ids($query->find()));
        $query->filterById(['9223372036854775808', '18446744073709551615'], $comparison::IN);
        $parameter = $query->boundParameters()->last();
        self::assertSame(['9223372036854775808', '18446744073709551615'], $parameter->getValue());
        self::assertSame(\Doctrine\DBAL\ArrayParameterType::STRING, $parameter->getType());
    }

    /** Read the generated model IDs for independently specified result expectations.
     * @param list<object> $models Ordered generated comparison records.
     * @return list<int|string> Public BIGINT identifiers in query order.
     */
    private function ids(array $models): array
    {
        $ids = [];
        foreach ($models as $model) { $ids[] = $model->getId(); }
        return $ids;
    }
}
