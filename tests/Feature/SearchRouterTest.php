<?php

use App\Services\Assistant\SearchRouter;
use App\Services\Chat\ChatModel;
use App\Services\Chat\ChatReply;

/** Simulate a model that answers the router with the given text. */
function fakeRouterReply(string $content, ?array &$sent = null): void
{
    $model = Mockery::mock(ChatModel::class);
    $model->shouldReceive('reply')->once()->andReturnUsing(
        function (array $messages) use ($content, &$sent): ChatReply {
            $sent = $messages;

            return new ChatReply($content);
        },
    );

    app()->instance(ChatModel::class, $model);
}

it('does not search on a greeting', function () {
    fakeRouterReply('{"search": false, "query": ""}');

    $decision = app(SearchRouter::class)->decide([['role' => 'user', 'content' => 'Hola']]);

    expect($decision->search)->toBeFalse();
});

it('searches with the query written from the conversation', function () {
    fakeRouterReply('{"search": true, "query": "correo del tomador de la póliza de Qualitas"}', $sent);

    $history = [
        ['role' => 'user', 'content' => '¿Cuál es el número de póliza de Qualitas?'],
        ['role' => 'assistant', 'content' => 'Es la AU02 2026/5605131.'],
        ['role' => 'user', 'content' => '¿y el mail?'],
    ];

    $decision = app(SearchRouter::class)->decide($history);

    expect($decision->search)->toBeTrue()
        ->and($decision->query)->toBe('correo del tomador de la póliza de Qualitas')
        ->and($sent)->toBe([['role' => 'system', 'content' => config('assistant.router_prompt')], ...$history]);
});

it('reads a decision wrapped in other text', function () {
    fakeRouterReply("```json\n{\"search\": true, \"query\": \"consumo de la factura de Aqualia\"}\n```");

    $decision = app(SearchRouter::class)->decide([['role' => 'user', 'content' => '¿Qué consumo tiene Aqualia?']]);

    expect($decision->query)->toBe('consumo de la factura de Aqualia');
});

it('searches with the user message when the decision is unreadable', function (string $reply) {
    fakeRouterReply($reply);

    $decision = app(SearchRouter::class)->decide([['role' => 'user', 'content' => '¿Cuánto es la factura de Aqualia?']]);

    expect($decision->search)->toBeTrue()
        ->and($decision->query)->toBe('¿Cuánto es la factura de Aqualia?');
})->with([
    'plain text' => 'Claro, ahora lo busco.',
    'broken JSON' => '{"search": true, "query": ',
    'search is not a boolean' => '{"search": "no", "query": "factura"}',
    'no query' => '{"search": true, "query": "  "}',
]);

it('offers the documents to the model and returns the chosen one', function () {
    fakeRouterReply('{"search": true, "query": "número de la factura de Aqualia", "document": "factura_aqualia.pdf"}', $sent);

    $decision = app(SearchRouter::class)->decide(
        [['role' => 'user', 'content' => '¿y su número?']],
        ['factura_aqualia.pdf' => 12, 'recibo.pdf' => 15],
    );

    expect($decision->documentId)->toBe(12)
        ->and($sent[0]['content'])->toStartWith(config('assistant.router_prompt'))
        ->toContain("- factura_aqualia.pdf\n- recibo.pdf");
});

it('ignores a document that was not offered', function (string $document) {
    fakeRouterReply('{"search": true, "query": "número", "document": '.$document.'}');

    $decision = app(SearchRouter::class)->decide([['role' => 'user', 'content' => '¿y su número?']], ['recibo.pdf' => 15]);

    expect($decision->documentId)->toBeNull()
        ->and($decision->query)->toBe('número');
})->with([
    'unknown name' => '"otra.pdf"',
    'empty' => '""',
    'an id instead of a name' => '15',
    'not a text' => '["recibo.pdf"]',
]);
