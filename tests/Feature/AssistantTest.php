<?php

use App\Livewire\AssistantSidebar;
use App\Models\User;
use App\Services\Chat\ChatModel;
use App\Services\Chat\ChatReply;
use Aws\BedrockAgentRuntime\BedrockAgentRuntimeClient;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Database\Seeders\RoleSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    config(['services.bedrock.knowledge_base_id' => 'KB00000001', 'services.bedrock.results' => 5]);
    $this->actingAs(User::factory()->invoices()->create());
});

it('answers from the documents and keeps only the question and the answer', function () {
    $document = linkedDocument('invoices');
    $bedrock = fakeSearch(searchResult($document));
    $model = Mockery::mock(ChatModel::class);
    $model->shouldReceive('reply')->twice()->andReturn(
        new ChatReply('{"search": true, "query": "consumo de la factura"}'),
        new ChatReply('Son 320 kWh.'),
    );
    app()->instance(ChatModel::class, $model);

    Livewire::test(AssistantSidebar::class)
        ->set('message', '¿Qué consumo tiene la factura?')
        ->call('send')
        ->assertSet('message', '')
        ->assertSet('error', null);

    expect($bedrock)->toHaveCount(2)
        ->and(session('assistant.messages'))->toBe([
            ['role' => 'user', 'content' => '¿Qué consumo tiene la factura?'],
            ['role' => 'assistant', 'content' => 'Son 320 kWh.', 'sources' => [$document->id]],
        ]);
});

it('shows an error and stores nothing when Bedrock fails', function () {
    app()->instance(BedrockAgentRuntimeClient::class, new BedrockAgentRuntimeClient([
        'version' => 'latest',
        'region' => 'eu-west-1',
        'credentials' => ['key' => 'fake', 'secret' => 'fake'],
        'retries' => 0,
        'handler' => new MockHandler([fn ($command) => new AwsException('Bedrock is down', $command)]),
    ]));
    $model = Mockery::mock(ChatModel::class);
    $model->shouldReceive('reply')->once()->andReturn(new ChatReply('{"search": true, "query": "consumo"}'));
    app()->instance(ChatModel::class, $model);
    $previous = [['role' => 'user', 'content' => 'Hola'], ['role' => 'assistant', 'content' => '¡Hola!']];
    session()->put('assistant.messages', $previous);

    Livewire::test(AssistantSidebar::class)
        ->set('message', '¿Qué consumo tiene la factura?')
        ->call('send')
        ->assertSet('message', '¿Qué consumo tiene la factura?')
        ->assertSet('error', 'El asistente no está disponible ahora mismo. Inténtalo de nuevo en unos minutos.');

    expect(session('assistant.messages'))->toBe($previous);
});

it('stores the sources with the answer', function () {
    $document = linkedDocument('invoices');
    fakeSearch(searchResult($document));
    $model = Mockery::mock(ChatModel::class);
    $model->shouldReceive('reply')->twice()->andReturn(
        new ChatReply('{"search": true, "query": "consumo"}'),
        new ChatReply('Son 320 kWh.'),
    );
    app()->instance(ChatModel::class, $model);

    Livewire::test(AssistantSidebar::class)->set('message', '¿Qué consumo tiene?')->call('send');

    expect(session('assistant.messages.1'))->toBe(['role' => 'assistant', 'content' => 'Son 320 kWh.', 'sources' => [$document->id]]);
});

it('stores no sources key when there are none and never sends them to the model', function () {
    fakeSearch();
    $calls = [];
    $model = Mockery::mock(ChatModel::class);
    $model->shouldReceive('reply')->twice()->andReturnUsing(function (array $messages) use (&$calls) {
        $calls[] = $messages;

        return new ChatReply(count($calls) === 1 ? '{"search": false, "query": ""}' : '¡De nada!');
    });
    app()->instance(ChatModel::class, $model);
    session()->put('assistant.messages', [
        ['role' => 'user', 'content' => '¿Qué consumo tiene?'],
        ['role' => 'assistant', 'content' => 'Son 320 kWh.', 'sources' => [7]],
    ]);

    Livewire::test(AssistantSidebar::class)->set('message', 'Gracias')->call('send');

    expect(session('assistant.messages.3'))->toBe(['role' => 'assistant', 'content' => '¡De nada!'])
        ->and(session('assistant.messages.1.sources'))->toBe([7])
        ->and(json_encode($calls))->not->toContain('sources');
});
