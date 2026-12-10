<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;

/** Test-only output stream that can fail at a specific write or after a fixed byte budget. */
class CsvOutputStream
{
    /** PHP supplies this standard stream-wrapper context before stream_open(). */
    public mixed $context = null;
    /** Only one registered test stream is active during a sequential package test. */
    public static ?CsvExportProbe $probe = null;
    private CsvExportProbe $activeProbe;

    /** Bind this opened stream to the current test's probe; unused wrapper arguments are omitted.
     * @param string $path Requested fixture URI.
     * @param string $mode Requested output mode.
     * @param int $options PHP stream-open flags.
     * @return bool Whether this fixture permits opening the output.
     * @throws LogicException If no fixture probe was configured.
     */
    public function stream_open(string $path, string $mode, int $options): bool
    {
        if (self::$probe === null) { throw new LogicException('Configure the CSV stream probe before opening it.'); }
        $this->activeProbe = self::$probe;
        return !$this->activeProbe->failOpen;
    }

    /** Accept bytes or simulate disk/output failure without generating a PHP warning.
     * @param string $data Bytes supplied by the native stream writer.
     * @return int Bytes accepted; zero signals output failure.
     */
    public function stream_write(string $data): int
    {
        $probe = $this->activeProbe;
        if ($probe->failAfterWrites !== null && $probe->successfulWrites >= $probe->failAfterWrites) { return 0; }
        $length = strlen($data);
        if ($probe->byteBudget !== null) { $length = min($length, $probe->byteBudget); }
        if ($length > 0) {
            $probe->output .= substr($data, 0, $length);
            $probe->successfulWrites++;
            if ($probe->byteBudget !== null) { $probe->byteBudget -= $length; }
        }
        return $length;
    }

    /** Simulate a final flush failure after otherwise accepted output.
     * @return bool Whether buffered output can be committed.
     */
    public function stream_flush(): bool { return !$this->activeProbe->failFlush; }

    /** Mark resource closure so failures and early returns can assert cleanup.
     * @return void
     */
    public function stream_close(): void { $this->activeProbe->closed = true; }

    /** Satisfy native copy operations without supplying filesystem metadata.
     * @return array<array-key, int> Empty framework stream-stat payload.
     */
    public function stream_stat(): array { return []; }
}
