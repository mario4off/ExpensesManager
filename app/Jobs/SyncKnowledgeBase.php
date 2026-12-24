<?php

namespace App\Jobs;

use App\Services\Rag\KnowledgeBase;
use Aws\Exception\AwsException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Index the latest document changes. Bedrock rejects an ingestion while another
 * one is running, so only that case goes back to the queue. Any other failure is
 * recovered by the next change or with "assistant:sync-documents".
 */
class SyncKnowledgeBase implements ShouldQueue
{
    use Queueable;

    /** Attempts while Bedrock is busy; the worker allows only one by default. */
    public int $tries = 10;

    private const BUSY_DELAY_SECONDS = 60;

    public function handle(KnowledgeBase $knowledgeBase): void
    {
        try {
            $knowledgeBase->startIngestion();
        } catch (Throwable $exception) {
            $code = $exception instanceof AwsException ? $exception->getAwsErrorCode() : null;

            if ($code === 'ConflictException' && $this->attempts() < $this->tries) {
                $this->release(self::BUSY_DELAY_SECONDS);

                return;
            }

            // Caught so that a Bedrock failure never reaches whoever saved the record.
            Log::error('Knowledge Base ingestion failed.', [
                'exception' => $exception::class,
                'code' => $code,
            ]);
        }
    }
}
