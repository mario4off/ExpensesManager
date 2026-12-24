<?php

use App\Models\User;
use App\Services\Assistant\ConversationRunner;
use App\Services\Chat\ChatModel;
use App\Services\Chat\ChatReply;
use Database\Seeders\RoleSeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    config(['services.bedrock.knowledge_base_id' => 'KB00000001', 'services.bedrock.results' => 5]);
});

/** Simulate a model that gives these replies in order, keeping what it received. */
function fakeModel(?array &$calls, string ...$replies): void
{
    $calls = [];
    $model = Mockery::mock(ChatModel::class);
    $model->shouldReceive('reply')->times(count($replies))->andReturnUsing(
        function (array $messages) use (&$calls, &$replies): ChatReply {
            $calls[] = $messages;

            return new ChatReply(array_shift($replies));
        },
    );

    app()->instance(ChatModel::class, $model);
}

it('answers without calling Bedrock when the router says not to search', function () {
    fakeModel($calls, '{"search": false, "query": ""}', '¡Hola!');
    $bedrock = fakeSearch();
    $history = [['role' => 'user', 'content' => 'Hola']];

    $answer = app(ConversationRunner::class)->answer(User::factory()->invoices()->create(), $history);

    expect($answer)->toBe('¡Hola!')
        ->and($bedrock)->toHaveCount(3)
        ->and($calls[1])->toBe([['role' => 'system', 'content' => config('assistant.answer_prompt')], ...$history]);
});

it('gives the model the fragments found with the query of the router', function () {
    $document = linkedDocument('invoices');
    fakeModel($calls, '{"search": true, "query": "consumo de la factura de Aqualia"}', 'Son 320 kWh.');
    $bedrock = fakeSearch(searchResult($document));
    $history = [
        ['role' => 'user', 'content' => '¿Tienes la factura de Aqualia?'],
        ['role' => 'assistant', 'content' => 'Sí.'],
        ['role' => 'user', 'content' => '¿y el consumo?'],
    ];

    $answer = app(ConversationRunner::class)->answer(User::factory()->invoices()->create(), $history);

    expect($answer)->toBe('Son 320 kWh.')
        ->and($bedrock->getLastCommand()['retrievalQuery'])->toBe(['text' => 'consumo de la factura de Aqualia'])
        ->and($calls[1][0]['role'])->toBe('system')
        ->and($calls[1][0]['content'])->toStartWith(config('assistant.answer_prompt'))
        ->toContain("<<<DOCUMENTO {$document->original_name}>>>\nConsumo: 320 kWh\n<<<FIN DOCUMENTO>>>")
        ->and(array_slice($calls[1], 1))->toBe($history);
});

it('neither routes nor searches for a user without areas', function () {
    fakeModel($calls, 'No tengo acceso a documentos.');
    $bedrock = fakeSearch();
    $history = [['role' => 'user', 'content' => '¿Cuánto es la factura de Aqualia?']];

    $answer = app(ConversationRunner::class)->answer(User::factory()->create(), $history);

    expect($answer)->toBe('No tengo acceso a documentos.')
        ->and($bedrock)->toHaveCount(3)
        ->and($calls[0])->toBe([['role' => 'system', 'content' => config('assistant.system_prompt')], ...$history]);
});

it('returns the retrieved documents as sources, each one once', function () {
    $first = linkedDocument('invoices');
    $second = linkedDocument('invoices');
    fakeModel($calls, '{"search": true, "query": "consumo"}', 'Son 320 kWh.');
    // Two fragments of the same document are a single source.
    fakeSearch(searchResult($first), searchResult($second), searchResult($first, text: 'Importe: 40 €'));
    $history = [['role' => 'user', 'content' => '¿Cuál es el consumo?']];
    $sources = null;

    app(ConversationRunner::class)->answer(User::factory()->invoices()->create(), $history, $sources);

    expect($sources)->toBe([$first->id, $second->id])
        ->and($calls[1][0]['content'])->not->toContain('D1');
});

it('returns no sources when it did not search', function () {
    fakeModel($calls, '{"search": false, "query": ""}', '¡Hola!');
    fakeSearch();
    $sources = null;

    app(ConversationRunner::class)->answer(User::factory()->invoices()->create(), [['role' => 'user', 'content' => 'Hola']], $sources);

    expect($sources)->toBe([]);
});

it('searches only in the document the router chooses among the previous sources', function () {
    $document = linkedDocument('invoices');
    fakeModel($calls, json_encode(['search' => true, 'query' => 'número de factura', 'document' => $document->original_name]), 'Es la F-1.');
    $bedrock = fakeSearch(searchResult($document));
    $history = [
        ['role' => 'user', 'content' => '¿Cuánto es la factura?'],
        ['role' => 'assistant', 'content' => '40 €.', 'sources' => [$document->id]],
        ['role' => 'user', 'content' => '¿y su número?'],
    ];

    app(ConversationRunner::class)->answer(User::factory()->invoices()->create(), $history);

    expect($bedrock->getLastCommand()['retrievalConfiguration']['managedSearchConfiguration']['filter'])->toBe([
        'andAll' => [
            ['in' => ['key' => 'area', 'value' => ['invoices']]],
            ['equals' => ['key' => 'document_id', 'value' => $document->id]],
        ],
    ])
        ->and($calls[0][0]['content'])->toContain("- {$document->original_name}")
        ->and(json_encode($calls))->not->toContain('sources');
});

it('searches in every allowed area when the router chooses no document', function () {
    $document = linkedDocument('invoices');
    fakeModel($calls, '{"search": true, "query": "consumo", "document": ""}', 'Son 320 kWh.');
    $bedrock = fakeSearch(searchResult($document));
    $history = [
        ['role' => 'assistant', 'content' => '40 €.', 'sources' => [$document->id]],
        ['role' => 'user', 'content' => '¿Y el consumo del agua?'],
    ];

    app(ConversationRunner::class)->answer(User::factory()->invoices()->create(), $history);

    expect($bedrock->getLastCommand()['retrievalConfiguration']['managedSearchConfiguration']['filter'])
        ->toBe(['in' => ['key' => 'area', 'value' => ['invoices']]]);
});
