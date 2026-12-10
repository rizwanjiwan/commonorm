<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Cursor;
use Doctrine\ORM\Tools\Pagination\CursorPaginator;
use InvalidArgumentException;
use Iterator;
use LogicException;

/** Single-pass batches whose previous list is released before the next SELECT starts.
 * A PHP generator retains its yielded value while fetching the next one. An explicit Iterator
 * lets next() release that value first. Doctrine still owns SQL and cursor construction; the
 * caller owns manager cleanup and any references copied from current(). No result stays open
 * between batches. This internal implementation is returned by Query::batches().
 * @internal
 * @template T of object
 * @implements Iterator<int, list<T>>
 */
final class BatchIterator implements Iterator
{
    /** Validated snapshot, already independent of the caller's CommonORM query. */
    private readonly QueryBuilder $query;
    private readonly int $batchSize;
    private ?int $remaining;
    private ?Cursor $cursor = null;
    /** @var list<T> Only the current returned batch; the lookahead stays solely manager-owned. */
    private array $rows = [];
    private bool $started = false;
    private bool $hasMore;
    private int $position = 0;

    /** Retain traversal settings without executing SQL or changing manager state.
     * @param QueryBuilder $query Validated entity snapshot with a deterministic complete cursor order.
     * @param int $batchSize Positive root window smaller than PHP_INT_MAX for lookahead arithmetic.
     * @return void
     * @throws InvalidArgumentException If the batch size cannot accommodate one lookahead row.
     */
    public function __construct(QueryBuilder $query, int $batchSize)
    {
        if ($batchSize < 1 || $batchSize === PHP_INT_MAX) {
            throw new InvalidArgumentException('A batch size must be positive and smaller than PHP_INT_MAX.');
        }
        $this->query = $query;
        $this->batchSize = $batchSize;
        $this->remaining = $query->getMaxResults();
        $this->hasMore = $this->remaining !== 0;
    }

    /** Start this single traversal; repeated rewinds cannot accidentally repeat application work.
     * @return void
     * @throws LogicException If iteration was already started.
     * @throws \Exception If SQL, hydration, or cursor conversion fails.
     */
    public function rewind(): void
    {
        if ($this->started) { throw new LogicException('Batch iteration is single-pass and cannot be rewound.'); }
        $this->started = true;
        $this->readNext();
    }

    /** Read the completed current batch without executing SQL.
     * @return list<T> Current roots, or an empty list outside a valid position.
     */
    public function current(): array { return $this->rows; }

    /** Read this batch's zero-based position without executing SQL.
     * @return int Current batch number.
     */
    public function key(): int { return $this->position; }

    /** Release the previous list before selecting any later batch.
     * @return void
     * @throws LogicException If iteration has not started.
     * @throws \Exception If SQL, hydration, or cursor conversion fails.
     */
    public function next(): void
    {
        if (!$this->started) { throw new LogicException('Start batch iteration before requesting the next batch.'); }
        $this->rows = [];
        $this->position++;
        $this->readNext();
    }

    /** Check whether the current position contains roots, without executing SQL.
     * @return bool Whether current() contains a nonempty batch.
     */
    public function valid(): bool { return $this->rows !== []; }

    /** Fetch one bounded page and copy its continuation before exposing mutable models.
     * Accepted joins preserve one row per root, avoiding the paginator's extra identifier query.
     * Mark the iterator exhausted before the read so a failure cannot implicitly retry that SELECT.
     * @return void
     * @throws \Exception If SQL, hydration, or exact mapped cursor conversion fails.
     */
    private function readNext(): void
    {
        if ($this->hasMore) {
            $this->hasMore = false;
            $size = $this->remaining === null ? $this->batchSize : min($this->batchSize, $this->remaining);
            $page = (new CursorPaginator($size, queryProducesDuplicates: false))->paginate($this->query, $this->cursor);
            $rows = $page->getItems();
            if ($this->remaining !== null) { $this->remaining -= count($rows); }
            $hasMore = $page->hasNextPage() && ($this->remaining === null || $this->remaining > 0);
            $cursor = $hasMore ? $page->getNextCursor() : null;
            $this->cursor = $cursor;
            $this->hasMore = $hasMore;
            $this->rows = $rows;
        }
    }
}
