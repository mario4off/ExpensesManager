<?php

namespace App\Services\Chat;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the local Ollama server through its /api/chat endpoint, with the
 * whole reply in one response (no streaming) and without the model's reasoning.
 */
class OllamaChatModel implements ChatModel
{
    public function reply(array $messages, array $tools = []): ChatReply
    {
        try {
            $response = Http::baseUrl(config('services.ollama.url'))
                ->timeout(config('services.ollama.timeout'))
                ->post('/api/chat', [
                    'model' => config('services.ollama.model'),
                    'messages' => $messages,
                    'stream' => false,
                    'think' => false,
                    ...($tools === [] ? [] : ['tools' => $tools]),
                ])
                ->throw();
        } catch (ConnectionException|RequestException $exception) {
            throw new ChatModelUnavailableException('Ollama request failed: '.$exception->getMessage(), previous: $exception);
        }

        $content = $response->json('message.content');
        // A call to a tool that was never offered is ignored.
        $toolCalls = $tools === [] ? [] : $this->toolCalls($response->json('message.tool_calls'));

        if (! is_string($content)) {
            throw new ChatModelUnavailableException('Ollama returned no message content.');
        }

        // Some models still reason inside <think> blocks, even closed or cut off.
        $reply = trim(preg_replace('/<think>.*?(<\/think>|$)/s', '', $content));

        // A tool call usually comes without any text.
        if ($reply === '' && $toolCalls === []) {
            throw new ChatModelUnavailableException('Ollama returned an empty reply.');
        }

        return new ChatReply($reply, $toolCalls);
    }

    /**
     * @return list<ToolCall>
     */
    private function toolCalls(mixed $calls): array
    {
        $toolCalls = [];

        foreach (is_array($calls) ? $calls : [] as $call) {
            $name = $call['function']['name'] ?? null;
            $arguments = $call['function']['arguments'] ?? [];

            if (is_string($name)) {
                $toolCalls[] = new ToolCall($name, is_array($arguments) ? $arguments : []);
            }
        }

        return $toolCalls;
    }
}
