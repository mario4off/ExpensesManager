<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Chat\ChatModel;
use App\Services\Chat\ChatModelUnavailableException;
use App\Services\Rag\DocumentRetriever;
use App\Services\Rag\RetrievedFragment;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * Answers one message: asks the router whether to search, searches at most once
 * and writes the answer from what was found.
 */
class ConversationRunner
{
    /** How each area is named to the user. */
    private const AREA_NAMES = [
        'invoices' => 'Facturas',
        'insurance_policies' => 'Seguros (pólizas)',
    ];

    public function __construct(
        private ChatModel $model,
        private SearchRouter $router,
        private DocumentRetriever $retriever,
        private CitedDocuments $citedDocuments,
    ) {}

    /**
     * @param  non-empty-list<array{role: string, content: string, sources?: list<int>}>  $history  The conversation, ending with the new user message.
     * @param  list<int>|null  $sources  Filled with the ids of the documents the answer is based on.
     *
     * @throws ChatModelUnavailableException
     */
    public function answer(User $user, array $history, ?array &$sources = null): string
    {
        $areas = $this->retriever->allowedAreas($user);

        // The sources are only for the application: the model gets the text alone.
        $messages = array_map(fn (array $message) => Arr::only($message, ['role', 'content']), $history);

        // Without areas there is nothing to search, so the router is not even asked.
        if ($areas === []) {
            $sources = [];

            return $this->reply(config('assistant.system_prompt'), $messages);
        }

        $prompt = config('assistant.answer_prompt');
        $decision = $this->router->decide($messages, $this->citedDocuments->list($user, $history));

        $fragments = $decision->search
            ? $this->retriever->retrieve($user, $decision->query, documentId: $decision->documentId)
            : [];

        $this->log($decision, $fragments);

        if ($decision->search) {
            $prompt .= $this->unauthorizedNotice($areas);
        }

        foreach ($fragments as $fragment) {
            $prompt .= "\n\n".$this->delimit($fragment);
        }

        $sources = array_values(array_unique(array_column($fragments, 'documentId')));

        return $this->reply($prompt, $messages);
    }

    /**
     * Without it the model would say that a document of a forbidden area does
     * not exist. It only explains: the search is already limited to the areas.
     *
     * @param  list<string>  $areas  The areas the user can see.
     */
    private function unauthorizedNotice(array $areas): string
    {
        $missing = array_diff_key(self::AREA_NAMES, array_flip($areas));

        return $missing === []
            ? ''
            : "\n\n".str_replace(':areas', implode(', ', $missing), config('assistant.unauthorized_notice'));
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    private function reply(string $prompt, array $history): string
    {
        return $this->model->reply([['role' => 'system', 'content' => $prompt], ...$history])->content;
    }

    /**
     * Local only, for debugging: it writes the text of the documents to the log.
     *
     * @param  list<RetrievedFragment>  $fragments
     */
    private function log(SearchDecision $decision, array $fragments): void
    {
        if (! app()->isLocal()) {
            return;
        }

        Log::debug('Assistant search.', ['search' => $decision->search, 'query' => $decision->query, 'document_id' => $decision->documentId, 'results' => count($fragments)]);

        foreach ($fragments as $fragment) {
            Log::debug('Assistant fragment.', [
                'label' => $fragment->label,
                'document_id' => $fragment->documentId,
                'file' => $fragment->originalName,
                'text' => $fragment->text,
            ]);
        }
    }

    /** The marks let the model tell the content of a document from the instructions. */
    private function delimit(RetrievedFragment $fragment): string
    {
        return "<<<DOCUMENTO {$fragment->originalName}>>>\n{$fragment->text}\n<<<FIN DOCUMENTO>>>";
    }
}
