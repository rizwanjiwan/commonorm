<?php

declare(strict_types=1);

namespace Tests\Support;

/** Required result shape used by the documented grouped payment report. */
final readonly class CustomerPaymentSummary
{
    public ?int $customerId;
    public string $totalPaidCents;
    public int $paymentCount;

    /** Store one customer's total without narrowing it to a PHP integer.
     * @param int|null $customerId Grouped owner identifier, including this fixture's nullable association.
     * @param string $totalPaidCents SQL-computed total in whole cents.
     * @param int $paymentCount Number of matching paid payments.
     * @return void
     */
    public function __construct(?int $customerId, string $totalPaidCents, int $paymentCount)
    {
        $this->customerId = $customerId;
        $this->totalPaidCents = $totalPaidCents;
        $this->paymentCount = $paymentCount;
    }
}
