<?php

use App\Models\Document;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Rag\DocumentRetriever;
use Aws\MockHandler;
use Database\Seeders\RoleSeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    config(['services.bedrock.knowledge_base_id' => 'KB00000001', 'services.bedrock.results' => 5]);
});

function search(User $user, ?string $area = null, ?int $documentId = null): array
{
    return app(DocumentRetriever::class)->retrieve($user, 'consumo', $area, $documentId);
}

function sentSearch(MockHandler $bedrock): array
{
    return $bedrock->getLastCommand()['retrievalConfiguration']['managedSearchConfiguration'];
}

it('filters the search by the areas of the user only', function (?string $requested) {
    $bedrock = fakeSearch();

    search(User::factory()->invoices()->create(), $requested);

    expect(sentSearch($bedrock))->toBe([
        'filter' => ['in' => ['key' => 'area', 'value' => ['invoices']]],
        'numberOfResults' => 5,
    ])->and($bedrock->getLastCommand()['knowledgeBaseId'])->toBe('KB00000001');
})->with([null, 'invoices']);

it('narrows the areas to the requested one for a user with several', function () {
    $bedrock = fakeSearch();

    search(User::factory()->admin()->create(), 'insurance_policies');

    expect(sentSearch($bedrock)['filter'])->toBe(['in' => ['key' => 'area', 'value' => ['insurance_policies']]]);
});

it('adds the document to the area filter without replacing it', function () {
    $document = linkedDocument('invoices');
    $bedrock = fakeSearch(searchResult($document));

    search(User::factory()->invoices()->create(), documentId: $document->id);

    expect(sentSearch($bedrock)['filter'])->toBe(['andAll' => [
        ['in' => ['key' => 'area', 'value' => ['invoices']]],
        ['equals' => ['key' => 'document_id', 'value' => $document->id]],
    ]]);
});

it('does not search for an area or a document the user cannot see', function (Closure $request) {
    $policyDocument = linkedDocument('insurance_policies');
    $bedrock = fakeSearch(searchResult($policyDocument));

    expect($request(User::factory()->invoices()->create(), $policyDocument))->toBe([])
        ->and($bedrock)->toHaveCount(3);
})->with([
    'another area' => [fn (User $user) => search($user, 'insurance_policies')],
    'a document of another area' => [fn (User $user, Document $document) => search($user, documentId: $document->id)],
    'a missing document' => [fn (User $user) => search($user, documentId: 999999)],
    'a user without areas' => [fn () => search(User::factory()->create())],
]);

it('returns labelled fragments of the documents the user can see', function () {
    $document = linkedDocument('invoices');
    fakeSearch(searchResult($document), searchResult($document, text: str_repeat('a', 2000)));

    $fragments = search(User::factory()->invoices()->create());

    expect($fragments)->toHaveCount(2)
        ->and($fragments[0]->label)->toBe('D1')
        ->and($fragments[0]->documentId)->toBe($document->id)
        ->and($fragments[0]->originalName)->toBe($document->original_name)
        ->and($fragments[0]->record->is(Invoice::first()))->toBeTrue()
        ->and($fragments[0]->text)->toBe('Consumo: 320 kWh')
        ->and($fragments[1]->label)->toBe('D2')
        ->and(mb_strlen($fragments[1]->text))->toBe(1500);
});

it('discards foreign, tampered and orphan results', function (Closure $bad) {
    $good = linkedDocument('invoices');
    fakeSearch($bad($good), searchResult($good));

    $fragments = search(User::factory()->invoices()->create());

    expect($fragments)->toHaveCount(1)
        ->and($fragments[0]->label)->toBe('D1')
        ->and($fragments[0]->documentId)->toBe($good->id);
})->with([
    'another area' => [fn () => searchResult(linkedDocument('insurance_policies'))],
    'another area disguised as allowed' => [fn () => searchResult(linkedDocument('insurance_policies'), ['area' => 'invoices'])],
    'an area that does not match the database' => [fn (Document $good) => searchResult($good, ['area' => 'insurance_policies'])],
    'a path that does not match the id' => [fn (Document $good) => searchResult($good, path: 'docs/invoices/other.pdf')],
    'no metadata' => [fn (Document $good) => ['metadata' => []] + searchResult($good)],
    'a deleted document' => [fn (Document $good) => searchResult($good, ['document_id' => 999999.0])],
    'a document without a record' => [fn () => searchResult(Document::factory()->create(['area' => 'invoices']))],
]);
