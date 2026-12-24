<?php

namespace App\Services\Assistant;

use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\Invoice;
use App\Models\User;

/**
 * The documents behind the previous answers, so a follow-up question can be
 * narrowed to one of them.
 */
class CitedDocuments
{
    /**
     * Permissions are checked again: the history may name documents that have
     * been deleted or that the user can no longer see.
     *
     * @param  list<array{role: string, content: string, sources?: list<int>}>  $history
     * @return array<string, int> The id of each document, by a name that tells it apart.
     */
    public function list(User $user, array $history): array
    {
        $visible = $this->visible($user, array_merge([], ...array_column($history, 'sources')));

        $names = array_count_values(array_map(fn (array $entry) => $entry[0]->original_name, $visible));
        $list = [];

        foreach ($visible as [$document, $record]) {
            $name = $document->original_name;

            if ($names[$name] > 1) {
                $name .= $record instanceof Invoice
                    ? " (factura {$record->number})"
                    : " (póliza {$record->policy_number})";
            }

            $list[$name] = $document->id;
        }

        return $list;
    }

    /**
     * The documents the user can see right now, each with its invoice or policy.
     *
     * @param  list<int>  $ids
     * @return list<array{Document, Invoice|InsurancePolicy}>
     */
    public function visible(User $user, array $ids): array
    {
        $ids = array_unique($ids);
        $documents = Document::findMany($ids)->keyBy('id');
        $visible = [];

        foreach ($ids as $id) {
            $document = $documents->get($id);
            $record = $document ? $this->record($document) : null;

            if ($record && $user->can('view', $record)) {
                $visible[] = [$document, $record];
            }
        }

        return $visible;
    }

    private function record(Document $document): Invoice|InsurancePolicy|null
    {
        $model = $document->area === 'invoices' ? Invoice::class : InsurancePolicy::class;

        return $model::where('document_id', $document->id)->first();
    }
}
