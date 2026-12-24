<?php

namespace App\Livewire;

use App\Services\Assistant\ConversationRunner;
use App\Services\Chat\ChatModelUnavailableException;
use Aws\Exception\AwsException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

abstract class Assistant extends Component
{
    private const SESSION_KEY = 'assistant.messages';

    public string $message = '';

    public ?string $error = null;

    public function send(ConversationRunner $runner): void
    {
        $this->error = null;

        $this->validate(
            ['message' => ['required', 'string', 'max:2000']],
            [
                'message.required' => 'Escribe un mensaje.',
                'message.max' => 'El mensaje no puede superar los :max caracteres.',
            ],
        );

        $history = [...$this->messages(), ['role' => 'user', 'content' => trim($this->message)]];
        $history = $this->latest($history);

        try {
            $reply = $runner->answer(auth()->user(), $this->withoutSources($history), $sources);
        } catch (ChatModelUnavailableException|AwsException $exception) {
            report($exception);

            // The failed exchange is not stored and the text stays in the field to retry.
            $this->error = 'El asistente no está disponible ahora mismo. Inténtalo de nuevo en unos minutos.';

            return;
        }

        // Local only, for debugging.
        if (app()->isLocal()) {
            Log::debug('Assistant answer.', ['user_id' => auth()->id(), 'question' => trim($this->message), 'answer' => $reply]);
        }

        $answer = ['role' => 'assistant', 'content' => $reply];

        if ($sources !== []) {
            $answer['sources'] = $sources;
        }

        session()->put(self::SESSION_KEY, $this->latest([...$history, $answer]));

        $this->message = '';
    }

    public function resetConversation(): void
    {
        session()->forget(self::SESSION_KEY);

        $this->message = '';
        $this->error = null;
        $this->resetValidation();
    }

    /**
     * The history is read from the session on every render and never held in a
     * public property, so the client cannot tamper with what is sent to the model.
     *
     * @return array<int, array{role: string, content: string, sources?: list<int>}>
     */
    public function messages(): array
    {
        return session(self::SESSION_KEY, []);
    }

    /**
     * The sources are only for the application: the model gets the text alone.
     *
     * @param  array<int, array{role: string, content: string, sources?: list<int>}>  $messages
     * @return array<int, array{role: string, content: string}>
     */
    private function withoutSources(array $messages): array
    {
        return array_map(fn (array $message) => Arr::only($message, ['role', 'content']), $messages);
    }

    /**
     * @param  array<int, array{role: string, content: string, sources?: list<int>}>  $messages
     * @return array<int, array{role: string, content: string, sources?: list<int>}>
     */
    private function latest(array $messages): array
    {
        return array_slice($messages, -config('assistant.history_limit'));
    }
}
