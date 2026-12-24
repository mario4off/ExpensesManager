<?php

namespace App\Services\Chat;

/**
 * What the model answers: a text, or the tools it wants to run first.
 */
final readonly class ChatReply
{
    /**
     * @param  list<ToolCall>  $toolCalls
     */
    public function __construct(
        public string $content,
        public array $toolCalls = [],
    ) {}
}
