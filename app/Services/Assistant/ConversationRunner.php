<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Chat\ChatModel;
use App\Services\Chat\ChatModelUnavailableException;
use App\Services\Rag\DocumentRetriever;
use App\Services\Rag\RetrievedFragment;

/**
 * Answers one message: asks the router whether to search, searches at most once
 * and writes the answer from what was found.
 */
class ConversationRunner
{
    public function __construct(
        private ChatModel $model,
        private SearchRouter $router,
        private DocumentRetriever $retriever,
    ) {}

    /**
     * @param  non-empty-list<array{role: string, content: string}>  $history  The conversation, ending with the new user message.
     *
     * @throws ChatModelUnavailableException
     */
    public function answer(User $user, array $history): string
    {
        // Without areas there is nothing to search, so the router is not even asked.
        if ($this->retriever->allowedAreas($user) === []) {
            return $this->reply(config('assistant.system_prompt'), $history);
        }

        $prompt = config('assistant.answer_prompt');
        $decision = $this->router->decide($history);

        if ($decision->search) {
            foreach ($this->retriever->retrieve($user, $decision->query) as $fragment) {
                $prompt .= "\n\n".$this->delimit($fragment);
            }
        }

        return $this->reply($prompt, $history);
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    private function reply(string $prompt, array $history): string
    {
        return $this->model->reply([['role' => 'system', 'content' => $prompt], ...$history])->content;
    }

    /** The marks let the model tell the content of a document from the instructions. */
    private function delimit(RetrievedFragment $fragment): string
    {
        return "<<<{$fragment->label} {$fragment->originalName}>>>\n{$fragment->text}\n<<<FIN {$fragment->label}>>>";
    }
}
