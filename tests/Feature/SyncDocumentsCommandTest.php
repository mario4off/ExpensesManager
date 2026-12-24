<?php

use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\Invoice;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3');
});

it('creates missing metadata, deletes orphans, requests an ingestion and can be repeated', function () {
    $bedrock = fakeBedrockAgent(new Result, new Result);
    $invoiceDocument = Document::factory()->create(['area' => 'invoices', 'path' => 'docs/invoices/a.pdf']);
    $policyDocument = Document::factory()->create(['area' => 'insurance_policies', 'path' => 'docs/insurance_policies/b.pdf']);
    $unlinkedDocument = Document::factory()->create(['area' => 'invoices', 'path' => 'docs/invoices/unlinked.pdf']);
    Invoice::factory()->create(['document_id' => $invoiceDocument->id]);
    InsurancePolicy::factory()->create(['document_id' => $policyDocument->id]);

    foreach ([$invoiceDocument, $policyDocument, $unlinkedDocument] as $document) {
        Storage::disk('s3')->put($document->path, 'pdf');
    }
    Storage::disk('s3')->put('docs/invoices/gone.pdf.metadata.json', '{}');

    $expectedFiles = [
        'docs/insurance_policies/b.pdf',
        'docs/insurance_policies/b.pdf.metadata.json',
        'docs/invoices/a.pdf',
        'docs/invoices/a.pdf.metadata.json',
        'docs/invoices/unlinked.pdf',
    ];

    foreach ([1, 2] as $run) {
        $this->artisan('assistant:sync-documents')->assertSuccessful();

        expect(Storage::disk('s3')->allFiles())->toEqualCanonicalizing($expectedFiles);
    }

    expect(Storage::disk('s3')->json('docs/invoices/a.pdf.metadata.json')['metadataAttributes']['document_id']['value']['numberValue'])
        ->toBe($invoiceDocument->id)
        ->and($bedrock)->toHaveCount(0)
        ->and($bedrock->getLastCommand()->getName())->toBe('StartIngestionJob')
        ->and($bedrock->getLastCommand()['knowledgeBaseId'])->toBe('KB00000001')
        ->and($bedrock->getLastCommand()['dataSourceId'])->toBe('DS00000001');
});

it('fails with a message in Spanish when Bedrock rejects the ingestion', function () {
    fakeBedrockAgent(fn (CommandInterface $command) => new AwsException('Conflict', $command));

    $this->artisan('assistant:sync-documents')
        ->expectsOutputToContain('No se pudo completar la sincronización')
        ->assertFailed();
});
