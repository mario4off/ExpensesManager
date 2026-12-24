<?php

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
