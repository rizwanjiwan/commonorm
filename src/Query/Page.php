<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

/** Completed query results and stable pagination metadata.
 * @template T of object
 */
class Page
{
    /** Match the default navigation window supplied by Propel's model pager. */
    private const int DEFAULT_LINK_COUNT = 5;
    /** @var list<T> Results already fetched for this page. */
    private readonly array $results;
    private readonly int $page;
    private readonly int $pageSize;
    private readonly int $total;
    private readonly int $lastPage;

    /** Keep results independent from subsequent changes to their source query.
     * @param list<T> $results Ordered models.
     * @param int $page Effective page number; Propel mode also permits zero and negative values.
     * @param int $pageSize Maximum models per page.
     * @param int $total Number of matching models before pagination.
     * @param PaginationMode $mode Explicit page-number policy used by the source query.
     * @return void
     * @throws \InvalidArgumentException If page metadata would create an invalid page.
     */
    public function __construct(array $results, int $page, int $pageSize, int $total, PaginationMode $mode = PaginationMode::STRICT)
    {
        if (($mode === PaginationMode::STRICT && $page < 1) || $pageSize < 1 || $total < 0 || !array_is_list($results)) {
            throw new \InvalidArgumentException('Pages require a valid page number, positive page size, a nonnegative total, and a result list.');
        }
        $this->results = $results;
        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->total = $total;
        $this->lastPage = $mode === PaginationMode::PROPEL && $page === 0 ? 0 : (int) ceil($total / $pageSize);
    }

    /** Read the completed results without issuing SQL.
     * @return list<T> Ordered models.
     */
    public function getResults(): array { return $this->results; }

    /** Read the effective page after the query's selected boundary policy.
     * @return int Page number, including zero or negative values in Propel mode.
     */
    public function getPage(): int { return $this->page; }

    /** Read the result count before pagination.
     * @return int Total matching models.
     */
    public function getTotal(): int { return $this->total; }

    /** Calculate the last available page.
     * @return int Last page, or zero for empty results or Propel's unpaginated page zero.
     */
    public function getLastPage(): int { return $this->lastPage; }

    /** Build a centered navigation window, shifted at either end to retain the requested link count.
     * @param int $maximumLinks Positive maximum number of page links.
     * @return list<int> Available page numbers; empty for empty or unpaginated results.
     * @throws \InvalidArgumentException If the maximum link count is not positive.
     */
    public function getLinks(int $maximumLinks = self::DEFAULT_LINK_COUNT): array
    {
        if ($maximumLinks < 1) { throw new \InvalidArgumentException('The maximum link count must be positive.'); }
        if ($this->lastPage === 0) { return []; }
        $first = max(1, $this->page - intdiv($maximumLinks, 2));
        $first = min($first, max(1, $this->lastPage - $maximumLinks + 1));
        return range($first, min($this->lastPage, $first + $maximumLinks - 1));
    }
}
