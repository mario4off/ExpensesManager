<?php

namespace App\Services\Chat;

/**
 * A tool the model asks to run. Its arguments are untrusted input.
 */
final readonly class ToolCall
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public string $name,
        public array $arguments,
    ) {}
}
