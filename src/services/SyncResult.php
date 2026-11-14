<?php

namespace b10k\bynderassets\services;

/**
 * What one sync of a Bynder volume did.
 */
class SyncResult
{
    public int $created = 0;
    public int $updated = 0;
    public int $unchanged = 0;
    public int $deleted = 0;
    public int $skipped = 0;
    public ?int $collections = null;

    /** @var string[] */
    public array $errors = [];

    public function summary(): string
    {
        $summary = sprintf(
            '%d new, %d updated, %d unchanged, %d removed, %d skipped, %d errors',
            $this->created,
            $this->updated,
            $this->unchanged,
            $this->deleted,
            $this->skipped,
            count($this->errors),
        );

        return $this->collections !== null ? "$summary, {$this->collections} collections" : $summary;
    }
}
