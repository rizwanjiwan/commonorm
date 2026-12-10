<?php

declare(strict_types=1);

namespace App\Export;

use App\Database\Comparison;
use App\Database\entities\Owner;
use App\Database\entities\ReportRow;
use InvalidArgumentException;
use RuntimeException;
use rizwanjiwan\commonorm\Runtime\Project;

/** Export authorized report rows in ascending immutable integer-ID order.
 * This application example owns a fresh read manager, its separate connection, and the output
 * stream. It never binds static scope or flushes writes. Owner labels are shared reference data;
 * tenant-specific owners require their own authorization policy before adopting this example.
 * Each batch and its lookup are released before the next read. The CSV scratch stream holds
 * only one serialized row, allowing incomplete output writes to be detected without retries.
 * @param Project $project Configured project whose factory returns a fresh manager and connection
 *     when createManager() receives no connection. Configure required Doctrine filters there.
 * @param string $outputPath Application-validated destination opened with wb; an existing file is truncated.
 * @param int $tenantId Tenant already authorized by the application, reapplied to every root query.
 * @param int $batchSize Positive maximum number of root models per read; related labels are also bounded.
 * @param int|null $maxRows Optional nonnegative row cap for early termination; null exports all matches.
 * @return int Number of data rows written successfully, excluding the header.
 * @throws InvalidArgumentException If the batch size or row cap is invalid, before opening resources.
 * @throws RuntimeException If a referenced owner is missing or output cannot be opened, written, or flushed.
 * @throws \Exception If manager creation, mapping, database access, hydration, or cleanup fails.
 */
function exportReportRows(Project $project, string $outputPath, int $tenantId, int $batchSize = 100, ?int $maxRows = null): int
{
    if ($batchSize < 1 || ($maxRows !== null && $maxRows < 0)) {
        throw new InvalidArgumentException('Use a positive batch size and a nonnegative row cap.');
    }

    $output = null;
    $csv = null;
    $readManager = null;
    $readConnection = null;
    try {
        // Native stream warnings become one explicit failure for the application's existing error boundary.
        $output = @fopen($outputPath, 'wb');
        if ($output === false) { throw new RuntimeException('Cannot open CSV output.'); }
        $csv = fopen('php://memory', 'w+b');
        if ($csv === false) { throw new RuntimeException('Cannot open the CSV row buffer.'); }
        $readManager = $project->createManager();
        $readConnection = $readManager->getConnection();
        $sourceRepository = ReportRow::getRepository($readManager);
        $ownerRepository = Owner::getRepository($readManager);

        $header = "id,label,owner\r\n";
        if (@fwrite($output, $header) !== strlen($header)) { throw new RuntimeException('Cannot write the CSV header.'); }
        $written = 0;
        $lastId = null;
        $hasMore = $maxRows === null || $maxRows > 0;
        while ($hasMore) {
            $limit = $maxRows === null ? $batchSize : min($batchSize, $maxRows - $written);
            $query = $sourceRepository->query()->filterByTenantId($tenantId)->orderById()->limit($limit);
            if ($lastId !== null) { $query->filterById($lastId, Comparison::GREATER_THAN); }
            $rows = $query->find();
            if ($rows !== []) {
                $ownerIds = [];
                foreach ($rows as $row) { $ownerIds[] = $row->getOwnerId(); }
                $owners = $ownerRepository->findPks($ownerIds);
                foreach ($rows as $row) {
                    $owner = $owners->get($row->getOwnerId());
                    if ($owner === null) { throw new RuntimeException('Missing export owner '.$row->getOwnerId().'.'); }
                    if (!rewind($csv) || !ftruncate($csv, 0)) { throw new RuntimeException('Cannot reset the CSV row buffer.'); }
                    $bytes = fputcsv($csv, [$row->getId(), $row->getLabel(), $owner->getLabel()], ',', '"', '', "\r\n");
                    if ($bytes === false || !rewind($csv)) { throw new RuntimeException('Cannot encode a CSV row.'); }
                    if (@stream_copy_to_stream($csv, $output) !== $bytes) { throw new RuntimeException('Cannot write a complete CSV row.'); }
                    // Advance only after this row has been accepted by the output stream.
                    $lastId = $row->getId();
                    $written++;
                }
            }
            $hasMore = count($rows) === $limit && ($maxRows === null || $written < $maxRows);
            $readManager->clear();
            // clear() detaches models; application variables and lookup results must release them too.
            unset($rows, $query, $ownerIds, $owners, $row, $owner);
        }
        if (!@fflush($output)) { throw new RuntimeException('Cannot flush CSV output.'); }
        if (!@fclose($output)) { throw new RuntimeException('Cannot close CSV output.'); }
        $output = null;
        return $written;
    } finally {
        unset($rows, $query, $ownerIds, $owners, $row, $owner);
        // Nested cleanup releases owned resources even if a manager lifecycle listener throws.
        try { $readManager?->close(); }
        finally {
            try { $readConnection?->close(); }
            finally {
                if (is_resource($csv)) { fclose($csv); }
                if (is_resource($output)) { fclose($output); }
            }
        }
    }
}
