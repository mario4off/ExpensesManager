<?php

namespace App\Services\Assistant;

/**
 * What the router decides for one message: whether to search the documents
 * and, if so, with which query.
 */
final readonly class SearchDecision
{
    public function __construct(
        public bool $search,
        public string $query = '',
    ) {}
}
