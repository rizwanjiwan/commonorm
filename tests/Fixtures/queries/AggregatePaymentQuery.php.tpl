<?php

declare(strict_types=1);

namespace NAMESPACE\query;

/** Application-owned searches used to verify report snapshots of existing condition ownership. */
class PaymentQuery extends base\PaymentQueryBase
{
    /** Replace a named OR search over payment labels and amounts.
     * @param string $label Label substring, or empty to clear the named search.
     * @return static This payment query.
     * @throws \LogicException If a group or child scope is unfinished.
     */
    public function filterByNamedSearch(string $label): static
    {
        $this->beginOrGroup('report_search');
        if ($label !== '') {
            $this->filterByLabel('%'.$label.'%', \NAMESPACE\Comparison::LIKE)
                ->filterByAmountCents(-5);
        }
        $this->endOrGroup();
        return $this;
    }

    /** Leave an unfinished group to establish failure before aggregation or SQL.
     * @return static This intentionally incomplete test query.
     * @throws \LogicException If another group or child scope is unfinished.
     */
    public function incompleteSearch(): static
    {
        $this->beginOrGroup('unfinished_report');
        return $this;
    }
}
