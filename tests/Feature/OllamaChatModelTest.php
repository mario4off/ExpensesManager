<?php

use App\Livewire\AssistantSidebar;
use App\Models\User;
use App\Services\Chat\ChatModel;
use App\Services\Chat\ChatModelUnavailableException;
use App\Services\Chat\ChatReply;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

const SEARCH_TOOL = [
    'type' => 'function',
    'function' => [
        'name' => 'search_documents',
        'description' => 'Busca en los documentos.',
        'parameters' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']],
    ],
];

function fakeOllama(array $message): void
{
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', ...$message]])]);
}

function ask(array $tools = []): ChatReply
{
    return app(ChatModel::class)->reply([['role' => 'user', 'content' => '¿Cuál fue el consumo?']], $tools);
}

it('sends the tools and turns a tool call into a ToolCall with its arguments', function () {
    fakeOllama([
        'content' => '',
        'tool_calls' => [['function' => ['name' => 'search_documents', 'arguments' => ['query' => 'consumo']]]],
    ]);

    $reply = ask([SEARCH_TOOL]);

    Http::assertSent(fn (Request $request) => $request['tools'] === [SEARCH_TOOL]);
    expect($reply->content)->toBe('')
        ->and($reply->toolCalls)->toHaveCount(1)
        ->and($reply->toolCalls[0]->name)->toBe('search_documents')
        ->and($reply->toolCalls[0]->arguments)->toBe(['query' => 'consumo']);
});

it('returns a normal text without tool calls and without the reasoning', function () {
    fakeOllama(['content' => '<think>Lo miro.</think> Hola.']);

    $reply = ask();

    Http::assertSent(fn (Request $request) => ! isset($request['tools']));
    expect($reply->content)->toBe('Hola.')
        ->and($reply->toolCalls)->toBe([]);
});

it('treats as unavailable an empty reply or a tool call nobody offered', function (array $message) {
    fakeOllama($message);

    ask();
})->throws(ChatModelUnavailableException::class)->with([
    'empty text' => [['content' => '  ']],
    'unrequested tool call' => [['content' => '', 'tool_calls' => [['function' => ['name' => 'search_documents', 'arguments' => []]]]]],
]);

it('keeps the assistant answering with the text of the reply', function () {
    $this->actingAs(User::factory()->create());
    fakeOllama(['content' => 'Hola, ¿en qué ayudo?']);

    Livewire::test(AssistantSidebar::class)->set('message', 'Hola')->call('send');

    expect(session('assistant.messages.1'))->toBe(['role' => 'assistant', 'content' => 'Hola, ¿en qué ayudo?']);
});
