<?php

namespace App\Services\Assistant;

/**
 * What the router decides for one message: whether to search the documents
 * and, if so, with which query and whether only in one of them.
 */
final readonly class SearchDecision
{
    public function __construct(
        public bool $search,
        public string $query = '',
        public ?int $documentId = null,
    ) {}
}
