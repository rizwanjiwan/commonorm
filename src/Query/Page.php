<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

/** Completed query results and stable pagination metadata.
 * @template T of object
 */
class Page
{
    /** @var list<T> Results already fetched for this page. */
    private readonly array $results;
    private readonly int $page;
    private readonly int $pageSize;
    private readonly int $total;

    /** Keep results independent from subsequent changes to their source query.
     * @param list<T> $results Ordered models.
     * @param int $page One-based page number.
     * @param int $pageSize Maximum models per page.
     * @param int $total Number of matching models before pagination.
     * @return void
     * @throws \InvalidArgumentException If page metadata would create an invalid page.
     */
    public function __construct(array $results, int $page, int $pageSize, int $total)
    {
        if ($page < 1 || $pageSize < 1 || $total < 0 || !array_is_list($results)) {
            throw new \InvalidArgumentException('Pages require positive page/page size, a nonnegative total, and a result list.');
        }
        $this->results = $results;
        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->total = $total;
    }

    /** Read the completed results without issuing SQL.
     * @return list<T> Ordered models.
     */
    public function getResults(): array { return $this->results; }

    /** Read the requested page.
     * @return int One-based page number.
     */
    public function getPage(): int { return $this->page; }

    /** Read the result count before pagination.
     * @return int Total matching models.
     */
    public function getTotal(): int { return $this->total; }

    /** Calculate the last available page.
     * @return int Last page, or zero when there are no results.
     */
    public function getLastPage(): int { return (int) ceil($this->total / $this->pageSize); }
}
