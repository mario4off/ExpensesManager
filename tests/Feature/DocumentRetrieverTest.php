<?php

use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Rag\DocumentRetriever;
use Aws\BedrockAgentRuntime\BedrockAgentRuntimeClient;
use Aws\MockHandler;
use Aws\Result;
use Database\Seeders\RoleSeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    config(['services.bedrock.knowledge_base_id' => 'KB00000001', 'services.bedrock.results' => 5]);
});

/** Bind a search client that answers with the given results and never reaches AWS. */
function fakeSearch(array ...$results): MockHandler
{
    $handler = new MockHandler([new Result(['retrievalResults' => $results])]);

    app()->instance(BedrockAgentRuntimeClient::class, new BedrockAgentRuntimeClient([
        'version' => 'latest',
        'region' => 'eu-west-1',
        'credentials' => ['key' => 'fake', 'secret' => 'fake'],
        'handler' => $handler,
    ]));

    return $handler;
}

function linkedDocument(string $area): Document
{
    $document = Document::factory()->create(['area' => $area, 'path' => 'docs/'.$area.'/'.fake()->uuid().'.pdf']);

    ($area === 'invoices' ? Invoice::class : InsurancePolicy::class)::factory()->create(['document_id' => $document->id]);

    return $document;
}

/** A search result as Bedrock returns it; numbers in the metadata come back as floats. */
function result(Document $document, array $metadata = [], ?string $path = null, string $text = 'Consumo: 320 kWh'): array
{
    return [
        'content' => ['text' => $text],
        'location' => ['type' => 'S3', 's3Location' => ['uri' => 's3://bucket/'.($path ?? $document->path)]],
        'metadata' => [...['area' => $document->area, 'document_id' => (float) $document->id], ...$metadata],
    ];
}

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
    $bedrock = fakeSearch(result($document));

    search(User::factory()->invoices()->create(), documentId: $document->id);

    expect(sentSearch($bedrock)['filter'])->toBe(['andAll' => [
        ['in' => ['key' => 'area', 'value' => ['invoices']]],
        ['equals' => ['key' => 'document_id', 'value' => $document->id]],
    ]]);
});

it('does not search for an area or a document the user cannot see', function (Closure $request) {
    $policyDocument = linkedDocument('insurance_policies');
    $bedrock = fakeSearch(result($policyDocument));

    expect($request(User::factory()->invoices()->create(), $policyDocument))->toBe([])
        ->and($bedrock)->toHaveCount(1);
})->with([
    'another area' => [fn (User $user) => search($user, 'insurance_policies')],
    'a document of another area' => [fn (User $user, Document $document) => search($user, documentId: $document->id)],
    'a missing document' => [fn (User $user) => search($user, documentId: 999999)],
    'a user without areas' => [fn () => search(User::factory()->create())],
]);

it('returns labelled fragments of the documents the user can see', function () {
    $document = linkedDocument('invoices');
    fakeSearch(result($document), result($document, text: str_repeat('a', 2000)));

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
    fakeSearch($bad($good), result($good));

    $fragments = search(User::factory()->invoices()->create());

    expect($fragments)->toHaveCount(1)
        ->and($fragments[0]->label)->toBe('D1')
        ->and($fragments[0]->documentId)->toBe($good->id);
})->with([
    'another area' => [fn () => result(linkedDocument('insurance_policies'))],
    'another area disguised as allowed' => [fn () => result(linkedDocument('insurance_policies'), ['area' => 'invoices'])],
    'an area that does not match the database' => [fn (Document $good) => result($good, ['area' => 'insurance_policies'])],
    'a path that does not match the id' => [fn (Document $good) => result($good, path: 'docs/invoices/other.pdf')],
    'no metadata' => [fn (Document $good) => ['metadata' => []] + result($good)],
    'a deleted document' => [fn (Document $good) => result($good, ['document_id' => 999999.0])],
    'a document without a record' => [fn () => result(Document::factory()->create(['area' => 'invoices']))],
]);
