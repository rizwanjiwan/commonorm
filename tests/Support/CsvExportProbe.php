<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use WeakReference;

/** Observe real SQL, hydration, and output progress without retaining hydrated fixture entities. */
class CsvExportProbe extends TestHandler
{
    public ?EntityManagerInterface $manager = null;
    /** @var list<CsvReadSnapshot> State before each root SELECT, including an optional final empty read. */
    public array $rootReads = [];
    /** @var list<int> Actual root IDs hydrated by Doctrine, in observation order. */
    public array $rootIds = [];
    /** @var list<int> Actual owner IDs hydrated by Doctrine, including rehydration in later chunks. */
    public array $ownerIds = [];
    /** @var list<WeakReference<object>> References that cannot extend an entity's lifetime. */
    private array $entities = [];
    public int $peakManagedEntities = 0;
    public int $successfulWrites = 0;
    /** Output is collected only by the test stream; the application example never retains it. */
    public string $output = '';
    public bool $closed = false;
    public bool $failOpen = false;
    public bool $failFlush = false;
    public bool $failFactory = false;
    public ?int $failAfterWrites = null;
    /** Permit only this many bytes overall to exercise an incomplete positive write. */
    public ?int $byteBudget = null;

    /** Record hydrated models and the largest observed identity map for deterministic bounds.
     * @param PostLoadEventArgs $event Hydrated fixture entity and its real manager.
     * @return void
     */
    public function postLoad(PostLoadEventArgs $event): void
    {
        $entity = $event->getObject();
        $this->entities[] = WeakReference::create($entity);
        if (str_ends_with($entity::class, '\\ReportRow')) { $this->rootIds[] = $entity->getId(); }
        else { $this->ownerIds[] = $entity->getId(); }
        $this->peakManagedEntities = max($this->peakManagedEntities, $event->getObjectManager()->getUnitOfWork()->size());
    }

    /** Count surviving hydrated objects without holding a strong reference after this call.
     * @return int Number of still-live exported models and owners.
     */
    public function liveEntities(): int
    {
        $live = 0;
        foreach ($this->entities as $reference) { if ($reference->get() !== null) { $live++; } }
        return $live;
    }

    /** Observe batch boundaries at DBAL execution time, then retain the ordinary SQL log record.
     * @param LogRecord $record DBAL's framework logging payload, including SQL and bound parameters.
     * @return void
     */
    protected function write(LogRecord $record): void
    {
        $sql = $record->context['sql'] ?? '';
        if (str_starts_with($sql, 'SELECT') && str_contains($sql, 'FROM export_report_rows')) {
            $this->rootReads[] = new CsvReadSnapshot(max(0, $this->successfulWrites - 1), $this->liveEntities(), $this->manager?->getUnitOfWork()->size() ?? 0);
        }
        parent::write($record);
    }
}
