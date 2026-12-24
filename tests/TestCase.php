<?php

namespace Tests;

use Aws\BedrockAgent\BedrockAgentClient;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test ever reaches AWS: every upload or delete starts an ingestion.
        $this->app->instance(BedrockAgentClient::class, new BedrockAgentClient([
            'version' => 'latest',
            'region' => 'eu-west-1',
            'credentials' => ['key' => 'fake', 'secret' => 'fake'],
            'handler' => fn () => Create::promiseFor(new Result),
        ]));
    }
}
