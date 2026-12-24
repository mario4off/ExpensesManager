<?php

namespace App\Livewire;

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
            $message['records'] = $this->recordNames($message['sources'] ?? []);
            $messages[] = $message;
        }

        return view('livewire.assistant-sidebar', ['messages' => $messages]);
    }

    /**
     * The invoices and policies behind the sources of an answer. It is checked
     * on every render: a permission or a record may be gone since then.
     *
     * @param  list<int>  $documentIds
     * @return list<string>
     */
    private function recordNames(array $documentIds): array
    {
        $visible = app(CitedDocuments::class)->visible(auth()->user(), $documentIds);
        $names = [];

        foreach ($visible as [$document, $record]) {
            $names[] = $record instanceof Invoice
                ? "Factura {$record->number}"
                : "Póliza {$record->policy_number}";
        }

        return $names;
    }
}
