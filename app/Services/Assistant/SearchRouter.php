<?php

namespace App\Services\Assistant;

use App\Services\Chat\ChatModel;
use App\Services\Chat\ChatModelUnavailableException;

/**
 * Asks the model, apart from the answer, whether the last message needs a
 * document search.
 */
class SearchRouter
{
    public function __construct(private ChatModel $model) {}

    /**
     * @param  non-empty-list<array{role: string, content: string}>  $history  The conversation, ending with the new user message.
     *
     * @throws ChatModelUnavailableException
     */
    public function decide(array $history): SearchDecision
    {
        $reply = $this->model->reply([
            ['role' => 'system', 'content' => config('assistant.router_prompt')],
            ...$history,
        ]);

        $decision = $this->parse($reply->content);

        if (($decision['search'] ?? null) === false) {
            return new SearchDecision(false);
        }

        $query = $decision['query'] ?? null;

        if (($decision['search'] ?? null) === true && is_string($query) && trim($query) !== '') {
            return new SearchDecision(true, trim($query));
        }

        // Unreadable decision: searching is safer than answering without documents.
        return new SearchDecision(true, $history[array_key_last($history)]['content']);
    }

    /**
     * Small models often wrap the JSON in other text, so only the part between
     * the first and the last brace is read.
     *
     * @return array<string, mixed>
     */
    private function parse(string $content): array
    {
        preg_match('/\{.*\}/s', $content, $matches);

        $decision = json_decode($matches[0] ?? '', true);

        return is_array($decision) ? $decision : [];
    }
}
