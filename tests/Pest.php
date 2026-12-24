<?php

use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\Invoice;
use Aws\BedrockAgent\BedrockAgentClient;
use Aws\BedrockAgentRuntime\BedrockAgentRuntimeClient;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Replace the s3 disk with one that throws when the given operation
 * ("put", "delete", ...) is called, to simulate S3 being down.
 */
function failS3On(string $operation): void
{
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive($operation)->andThrow(new RuntimeException('S3 unavailable'));

    Storage::set('s3', $disk);
}

/**
 * Bind a Bedrock client that answers from a queue and never reaches AWS.
 */
function fakeBedrockAgent(callable|Result ...$responses): MockHandler
{
    config([
        'services.bedrock.knowledge_base_id' => 'KB00000001',
        'services.bedrock.data_source_id' => 'DS00000001',
    ]);

    $handler = new MockHandler($responses);

    app()->instance(BedrockAgentClient::class, new BedrockAgentClient([
        'version' => 'latest',
        'region' => 'eu-west-1',
        'credentials' => ['key' => 'fake', 'secret' => 'fake'],
        'handler' => $handler,
        'retries' => 0,
    ]));

    return $handler;
}

/** Bind a search client that answers with the given results and never reaches AWS. */
function fakeSearch(array ...$results): MockHandler
{
    $handler = new MockHandler(array_map(
        fn () => new Result(['retrievalResults' => $results]),
        range(1, 3),
    ));

    app()->instance(BedrockAgentRuntimeClient::class, new BedrockAgentRuntimeClient([
        'version' => 'latest',
        'region' => 'eu-west-1',
        'credentials' => ['key' => 'fake', 'secret' => 'fake'],
        'handler' => $handler,
    ]));

    return $handler;
}

function linkedDocument(string $area): Document
{
    $document = Document::factory()->create(['area' => $area, 'path' => 'docs/'.$area.'/'.fake()->uuid().'.pdf']);

    ($area === 'invoices' ? Invoice::class : InsurancePolicy::class)::factory()->create(['document_id' => $document->id]);

    return $document;
}

/** A search result as Bedrock returns it; numbers in the metadata come back as floats. */
function searchResult(Document $document, array $metadata = [], ?string $path = null, string $text = 'Consumo: 320 kWh'): array
{
    return [
        'content' => ['text' => $text],
        'location' => ['type' => 'S3', 's3Location' => ['uri' => 's3://bucket/'.($path ?? $document->path)]],
        'metadata' => [...['area' => $document->area, 'document_id' => (float) $document->id], ...$metadata],
    ];
}
