<?php

namespace App\Livewire;

use App\Filament\Resources\InsurancePolicies\InsurancePolicyResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\Invoice;
use App\Services\Assistant\CitedDocuments;
use Illuminate\Contracts\View\View;

/**
 * The assistant as a slide-over sidebar available on every panel page. It
 * inherits all the logic and the session history from Assistant.
 */
class AssistantSidebar extends Assistant
{
    public function render(): View
    {
        $messages = [];

        foreach ($this->messages() as $message) {
            $message['records'] = $this->sourceRecords($message['sources'] ?? []);
            $messages[] = $message;
        }

        return view('livewire.assistant-sidebar', ['messages' => $messages]);
    }

    /**
     * The invoices and policies behind the sources of an answer. It is checked
     * on every render: a permission or a record may be gone since then.
     *
     * @param  list<int>  $documentIds
     * @return list<array{name: string, url: string}> Each record with the address of its edit page.
     */
    private function sourceRecords(array $documentIds): array
    {
        $visible = app(CitedDocuments::class)->visible(auth()->user(), $documentIds);
        $records = [];

        foreach ($visible as [$document, $record]) {
            $records[] = $record instanceof Invoice
                ? ['name' => "Factura {$record->number}", 'url' => InvoiceResource::getUrl('edit', ['record' => $record])]
                : ['name' => "Póliza {$record->policy_number}", 'url' => InsurancePolicyResource::getUrl('edit', ['record' => $record])];
        }

        return $records;
    }
}
