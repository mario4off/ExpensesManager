<?php

use App\Filament\Resources\InsurancePolicies\InsurancePolicyResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Livewire\AssistantSidebar;
use App\Models\InsurancePolicy;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

it('shows under an answer the record linked to each source', function () {
    $invoice = linkedDocument('invoices');
    $policy = linkedDocument('insurance_policies');
    $this->actingAs(User::factory()->admin()->create());
    session()->put('assistant.messages', [
        ['role' => 'assistant', 'content' => 'Son 40 €.', 'sources' => [$invoice->id, $policy->id]],
    ]);

    Livewire::test(AssistantSidebar::class)
        ->assertSeeInOrder([
            'Son 40 €.',
            'Factura '.Invoice::where('document_id', $invoice->id)->value('number'),
            'Póliza '.InsurancePolicy::where('document_id', $policy->id)->value('policy_number'),
        ]);
});

it('does not show a source the user cannot see', function () {
    $invoice = linkedDocument('invoices');
    $policy = linkedDocument('insurance_policies');
    $this->actingAs(User::factory()->invoices()->create());
    session()->put('assistant.messages', [
        ['role' => 'assistant', 'content' => 'Respuesta.', 'sources' => [$invoice->id, $policy->id]],
    ]);

    Livewire::test(AssistantSidebar::class)
        ->assertSee('Factura '.Invoice::where('document_id', $invoice->id)->value('number'))
        ->assertDontSee(InsurancePolicy::where('document_id', $policy->id)->value('policy_number'))
        ->assertDontSee($policy->original_name);
});

it('shows no sources under an answer without them', function () {
    $this->actingAs(User::factory()->invoices()->create());
    session()->put('assistant.messages', [['role' => 'assistant', 'content' => '¡Hola!']]);

    Livewire::test(AssistantSidebar::class)->assertDontSee('Fuentes');
});

it('links each source to the edit page of its record', function () {
    $invoice = linkedDocument('invoices');
    $policy = linkedDocument('insurance_policies');
    $this->actingAs(User::factory()->admin()->create());
    session()->put('assistant.messages', [
        ['role' => 'assistant', 'content' => 'Respuesta.', 'sources' => [$invoice->id, $policy->id]],
    ]);

    $record = Invoice::where('document_id', $invoice->id)->first();
    $other = InsurancePolicy::where('document_id', $policy->id)->first();

    Livewire::test(AssistantSidebar::class)
        ->assertSeeHtmlInOrder([
            'href="'.InvoiceResource::getUrl('edit', ['record' => $record]).'"', "Factura {$record->number}", '</a>',
            'href="'.InsurancePolicyResource::getUrl('edit', ['record' => $other]).'"', "Póliza {$other->policy_number}", '</a>',
        ])
        ->assertDontSee('Abrir registro');
});

it('does not link to a record the user cannot see', function () {
    $policy = linkedDocument('insurance_policies');
    $this->actingAs(User::factory()->invoices()->create());
    session()->put('assistant.messages', [
        ['role' => 'assistant', 'content' => 'Respuesta.', 'sources' => [$policy->id]],
    ]);

    Livewire::test(AssistantSidebar::class)
        ->assertDontSeeHtml(InsurancePolicyResource::getUrl('edit', ['record' => InsurancePolicy::where('document_id', $policy->id)->first()]))
        ->assertDontSee('Abrir registro');
});
