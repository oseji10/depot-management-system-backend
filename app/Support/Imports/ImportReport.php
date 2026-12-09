<?php

namespace App\Support\Imports;

/** What an import batch did, in a shape the browser can add up across batches. */
class ImportReport
{
    public array $counts = [];
    public array $problems = [];
    public array $notes = [];
    /** Rows left out or changed on purpose (e.g. a duplicate), with why: for the issues file. */
    public array $skipped = [];

    public function add(string $key, int $by = 1): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + $by;
    }

    public function problem(int $row, string $message): void
    {
        $this->add('problems');

        if (count($this->problems) < 100) {
            $this->problems[] = ['row' => $row, 'message' => $message];
        }
    }

    /** A row skipped or saved differently on purpose, e.g. a customer already here. Counted under $key. */
    public function skip(int $row, string $message, string $key = 'skipped'): void
    {
        $this->add($key);

        if (count($this->skipped) < 2000) {
            $this->skipped[] = ['row' => $row, 'message' => $message];
        }
    }

    public function note(string $text): void
    {
        if (! in_array($text, $this->notes, true) && count($this->notes) < 60) {
            $this->notes[] = $text;
        }
    }

    public function toArray(): array
    {
        return ['counts' => $this->counts, 'problems' => $this->problems, 'notes' => $this->notes, 'skipped' => $this->skipped];
    }
}
