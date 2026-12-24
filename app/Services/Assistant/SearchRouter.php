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
     * @param  array<string, int>  $documents  The documents the message may refer to: id by name.
     *
     * @throws ChatModelUnavailableException
     */
    public function decide(array $history, array $documents = []): SearchDecision
    {
        $reply = $this->model->reply([
            ['role' => 'system', 'content' => $this->prompt($documents)],
            ...$history,
        ]);

        $decision = $this->parse($reply->content);

        if (($decision['search'] ?? null) === false) {
            return new SearchDecision(false);
        }

        $query = $decision['query'] ?? null;

        if (($decision['search'] ?? null) === true && is_string($query) && trim($query) !== '') {
            $name = $decision['document'] ?? null;

            // Only an offered name counts, so the model cannot point anywhere else.
            return new SearchDecision(true, trim($query), is_string($name) ? $documents[$name] ?? null : null);
        }

        // Unreadable decision: searching is safer than answering without documents.
        return new SearchDecision(true, $history[array_key_last($history)]['content']);
    }

    /**
     * @param  array<string, int>  $documents
     */
    private function prompt(array $documents): string
    {
        $prompt = config('assistant.router_prompt');

        if ($documents === []) {
            return $prompt;
        }

        return $prompt."\n\nDocumentos de los que ya se ha hablado:\n- ".implode("\n- ", array_keys($documents));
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
