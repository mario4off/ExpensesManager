<?php

use App\Models\Document;
use App\Services\DocumentStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('writes the metadata file with the area and document id next to the document', function (string $area) {
    Storage::fake('s3');

    $document = app(DocumentStorage::class)->store(UploadedFile::fake()->create('documento.pdf', 10), $area);

    expect(Storage::disk('s3')->json($document->path.'.metadata.json'))->toBe([
        'metadataAttributes' => [
            'area' => ['value' => ['type' => 'STRING', 'stringValue' => $area]],
            'document_id' => ['value' => ['type' => 'NUMBER', 'numberValue' => $document->id]],
        ],
    ]);
})->with(['invoices', 'insurance_policies']);

it('deletes the metadata file with the document', function () {
    Storage::fake('s3');
    $document = app(DocumentStorage::class)->store(UploadedFile::fake()->create('documento.pdf', 10), 'invoices');

    app(DocumentStorage::class)->delete($document);

    expect(Storage::disk('s3')->allFiles())->toBeEmpty();
});

it('keeps neither the document row nor its file when the metadata cannot be written', function () {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->once()->andReturnTrue();
    $disk->shouldReceive('put')->once()->andThrow(new RuntimeException('S3 unavailable'));
    $disk->shouldReceive('delete')->once()->andReturnTrue();
    Storage::set('s3', $disk);

    expect(fn () => app(DocumentStorage::class)->store(UploadedFile::fake()->create('documento.pdf', 10), 'invoices'))
        ->toThrow(RuntimeException::class, 'S3 unavailable');

    expect(Document::count())->toBe(0);
});
