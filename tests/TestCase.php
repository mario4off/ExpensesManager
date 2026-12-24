<?php

namespace Tests;

use Aws\BedrockAgent\BedrockAgentClient;
use Aws\BedrockAgentRuntime\BedrockAgentRuntimeClient;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // An unfaked HTTP request, such as one to Ollama, fails instead of being sent.
        Http::preventStrayRequests();

        // No test ever reaches AWS: every upload or delete starts an ingestion,
        // and searches find nothing unless a test says otherwise.
        foreach ([BedrockAgentClient::class, BedrockAgentRuntimeClient::class] as $client) {
            $this->app->instance($client, new $client([
                'version' => 'latest',
                'region' => 'eu-west-1',
                'credentials' => ['key' => 'fake', 'secret' => 'fake'],
                'handler' => fn () => Create::promiseFor(new Result(['retrievalResults' => []])),
            ]));
        }
    }
}
