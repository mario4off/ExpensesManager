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

/** Ask for a policy and return the system prompt the model answers with. */
function answerPromptFor(User $user): string
{
    $prompts = [];
    $model = Mockery::mock(ChatModel::class);
    $model->shouldReceive('reply')->twice()->andReturnUsing(function (array $messages) use (&$prompts): ChatReply {
        $prompts[] = $messages[0]['content'];

        return new ChatReply('{"search": true, "query": "número de póliza de Qualitas"}');
    });
    app()->instance(ChatModel::class, $model);

    app(ConversationRunner::class)->answer($user, [['role' => 'user', 'content' => '¿Cuál es el número de póliza de Qualitas?']]);

    return $prompts[1];
}

it('tells the model which area the user is not authorized to see', function (string $role, string $missing, string $allowed) {
    $bedrock = fakeSearch();
    $user = User::factory()->create()->assignRole($role);

    $prompt = answerPromptFor($user);
    $filter = $bedrock->getLastCommand()['retrievalConfiguration']['managedSearchConfiguration']['filter'];

    expect($prompt)->toContain("El usuario NO está autorizado a consultar: {$missing}.")
        ->not->toContain("autorizado a consultar: {$allowed}")
        ->and($filter)->toBe(['in' => ['key' => 'area', 'value' => [$role]]]);
})->with([
    'invoices only' => ['invoices', 'Seguros (pólizas)', 'Facturas'],
    'policies only' => ['insurance_policies', 'Facturas', 'Seguros'],
]);

it('adds no notice for a user with every area', function () {
    fakeSearch();

    expect(answerPromptFor(User::factory()->admin()->create()))->not->toContain('NO está autorizado');
});
