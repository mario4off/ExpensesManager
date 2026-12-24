<?php

namespace App\Services\Rag;

use Aws\BedrockAgent\BedrockAgentClient;

/**
 * The Bedrock Knowledge Base that indexes the documents stored in s3.
 */
class KnowledgeBase
{
    public function __construct(private readonly BedrockAgentClient $client) {}

    /**
     * Ask Bedrock to index the new, changed and deleted files. It only starts the
     * job; the documents are searchable once it finishes.
     */
    public function startIngestion(): void
    {
        $this->client->startIngestionJob([
            'knowledgeBaseId' => config('services.bedrock.knowledge_base_id'),
            'dataSourceId' => config('services.bedrock.data_source_id'),
        ]);
    }
}
