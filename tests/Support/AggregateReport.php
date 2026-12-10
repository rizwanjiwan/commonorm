<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;

/** Optional typed slots let integration tests select different independently checked report shapes. */
final readonly class AggregateReport
{
    public ?int $rows;
    public ?int $values;
    public ?int $distinctValues;
    public ?string $total;
    public ?string $average;
    public ?int $minimum;
    public ?int $maximum;
    public int|string|null $big;
    public ?float $floating;
    public ?DateTimeImmutable $date;
    public ?object $dateObject;
    public ?string $label;
    public ?bool $flag;
    public ?int $customerId;
    public int $defaulted;

    /** Accept selected values by name while preserving unselected defaults.
     * @param int|null $rows SQL row count.
     * @param int|null $values Count of non-null column values.
     * @param int|null $distinctValues Distinct non-null column count.
     * @param string|null $total Exact-input SUM represented as a decimal string.
     * @param string|null $average Database AVG represented as a numeric string.
     * @param int|null $minimum Minimum ordinary integer value.
     * @param int|null $maximum Maximum ordinary integer value.
     * @param int|string|null $big BIGINT grouping key or extremum.
     * @param float|null $floating Aggregate from floating input.
     * @param DateTimeImmutable|null $date Grouped or minimum/maximum immutable date.
     * @param string|null $label Grouped text or ordinal-enum public label.
     * @param bool|null $flag Grouped boolean.
     * @param int|null $customerId Grouped owner identifier, including its NULL group.
     * @param int $defaulted Unselected optional value used to verify constructor defaults.
     * @param object|null $dateObject Broad object parameter that still accepts a mapped immutable date.
     * @return void
     */
    public function __construct(?int $rows = null, ?int $values = null, ?int $distinctValues = null, ?string $total = null,
        ?string $average = null, ?int $minimum = null, ?int $maximum = null, int|string|null $big = null,
        ?float $floating = null, ?DateTimeImmutable $date = null, ?string $label = null, ?bool $flag = null,
        ?int $customerId = null, int $defaulted = 73, ?object $dateObject = null)
    {
        $this->rows = $rows;
        $this->values = $values;
        $this->distinctValues = $distinctValues;
        $this->total = $total;
        $this->average = $average;
        $this->minimum = $minimum;
        $this->maximum = $maximum;
        $this->big = $big;
        $this->floating = $floating;
        $this->date = $date;
        $this->dateObject = $dateObject;
        $this->label = $label;
        $this->flag = $flag;
        $this->customerId = $customerId;
        $this->defaulted = $defaulted;
    }
}
