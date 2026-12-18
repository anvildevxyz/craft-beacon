<?php

namespace anvildev\beacon\models;

/**
 * `redirectId` is the ID of the redirect in Retour.
 *
 * @phpstan-type RetourIssue array{redirectId:int, reason:string}
 */
class RetourImportResult
{
    /**
     * @param list<RetourIssue> $skipped
     * @param list<RetourIssue> $warnings Imported redirects that need a manual check.
     */
    public function __construct(
        public readonly int $insertedCount,
        public readonly array $skipped = [],
        public readonly array $warnings = [],
    ) {
    }
}
