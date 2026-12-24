<?php

namespace App\Services\Rag;

use App\Models\InsurancePolicy;
use App\Models\Invoice;

/**
 * A verified piece of a document, ready to be given to the model. It lives only
 * while a message is being answered.
 */
final readonly class RetrievedFragment
{
    public function __construct(
        public string $label,
        public int $documentId,
        public string $originalName,
        public Invoice|InsurancePolicy $record,
        public string $text,
    ) {}
}
