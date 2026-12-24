<?php

use App\Models\InsurancePolicy;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Assistant\CitedDocuments;
use Database\Seeders\RoleSeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

/** A history with one answer per list of document ids. */
function historyWithSources(array ...$sources): array
{
    return array_map(fn (array $ids) => ['role' => 'assistant', 'content' => 'Respuesta.', 'sources' => $ids], $sources);
}

it('lists each source of the history once', function () {
    $first = linkedDocument('invoices');
    $second = linkedDocument('invoices');
    $history = [['role' => 'user', 'content' => 'Hola'], ...historyWithSources([$first->id], [$second->id, $first->id])];

    $documents = app(CitedDocuments::class)->list(User::factory()->invoices()->create(), $history);

    expect($documents)->toBe([$first->original_name => $first->id, $second->original_name => $second->id]);
});

it('leaves out deleted, unlinked and forbidden documents', function () {
    $visible = linkedDocument('invoices');
    $forbidden = linkedDocument('insurance_policies');
    $deleted = linkedDocument('invoices');
    $unlinked = linkedDocument('invoices');
    $history = historyWithSources([$visible->id, $forbidden->id, $deleted->id, $unlinked->id]);
    Invoice::where('document_id', $deleted->id)->delete();
    $deleted->delete();
    Invoice::where('document_id', $unlinked->id)->delete();

    $documents = app(CitedDocuments::class)->list(User::factory()->invoices()->create(), $history);

    expect($documents)->toBe([$visible->original_name => $visible->id]);
});

it('tells apart two files with the same name by their record', function () {
    $invoice = linkedDocument('invoices');
    $policy = linkedDocument('insurance_policies');
    $invoice->update(['original_name' => 'recibo.pdf']);
    $policy->update(['original_name' => 'recibo.pdf']);
    $number = Invoice::where('document_id', $invoice->id)->value('number');
    $policyNumber = InsurancePolicy::where('document_id', $policy->id)->value('policy_number');

    $documents = app(CitedDocuments::class)->list(User::factory()->admin()->create(), historyWithSources([$invoice->id, $policy->id]));

    expect($documents)->toBe([
        "recibo.pdf (factura {$number})" => $invoice->id,
        "recibo.pdf (póliza {$policyNumber})" => $policy->id,
    ]);
});
