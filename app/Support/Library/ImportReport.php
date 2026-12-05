<?php

namespace App\Support\Library;

/** What an import did: items added, items skipped because the library already had them, and rows it could not import. */
final readonly class ImportReport
{
    /** @param  list<string>  $errors  e.g. 'row 88: unknown category "Comics"' */
    public function __construct(
        public int $added,
        public int $skipped,
        public array $errors,
    ) {}

    public function summary(): string
    {
        $errors = count($this->errors);

        return sprintf('%d added, %d skipped (already there), %d %s', $this->added, $this->skipped, $errors, $errors === 1 ? 'error' : 'errors');
    }
}
