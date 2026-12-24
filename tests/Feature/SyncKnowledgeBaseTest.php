<?php

use App\Jobs\SyncKnowledgeBase;
use App\Models\Document;
use App\Services\DocumentStorage;
use App\Services\Rag\KnowledgeBase;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3');
});

function uploadDocument(): Document
{
    return app(DocumentStorage::class)->store(UploadedFile::fake()->create('nomina-secreta.pdf', 10), 'invoices');
}

it('starts an ingestion only after the upload is committed', function () {
    $bedrock = fakeBedrockAgent(new Result);

    DB::transaction(function () use ($bedrock) {
        uploadDocument();

        expect($bedrock)->toHaveCount(1);
    });

    expect($bedrock)->toHaveCount(0)
        ->and($bedrock->getLastCommand()->getName())->toBe('StartIngestionJob');
});

it('starts an ingestion when a document is deleted', function () {
    $document = uploadDocument();
    $bedrock = fakeBedrockAgent(new Result);

    app(DocumentStorage::class)->delete($document);

    expect($bedrock)->toHaveCount(0)
        ->and($bedrock->getLastCommand()->getName())->toBe('StartIngestionJob');
});

it('starts no ingestion when the upload is rolled back', function () {
    $bedrock = fakeBedrockAgent(new Result);

    expect(fn () => DB::transaction(function () {
        uploadDocument();

        throw new RuntimeException('Database unavailable');
    }))->toThrow(RuntimeException::class);

    expect($bedrock)->toHaveCount(1);
});

it('keeps the document and logs the failure without its content when Bedrock fails', function () {
    Log::spy();
    fakeBedrockAgent(fn (CommandInterface $command) => new AwsException('Denied', $command, ['code' => 'AccessDeniedException']));

    $document = uploadDocument();

    expect(Document::count())->toBe(1);
    Storage::disk('s3')->assertExists($document->path);
    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => $context['code'] === 'AccessDeniedException'
            && ! str_contains($message.json_encode($context), 'nomina-secreta'),
    );
});

it('goes back to the queue while Bedrock is busy with another ingestion', function () {
    fakeBedrockAgent(fn (CommandInterface $command) => new AwsException('Conflict', $command, ['code' => 'ConflictException']));
    $job = (new SyncKnowledgeBase)->withFakeQueueInteractions();

    $job->handle(app(KnowledgeBase::class));

    $job->assertReleased(60);
});
