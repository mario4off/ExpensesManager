<?php

namespace App\Services;

use App\Jobs\SyncKnowledgeBase;
use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\Invoice;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only place that talks to the private s3 disk for documents. The s3 disk
 * is configured with "throw", so a failure raises an exception: the file goes
 * first and the row second on store, the file first and the row second on delete.
 */
class DocumentStorage
{
    /** Root folder of every document in the bucket. */
    private const ROOT = 'docs';

    /** Sidecar the Knowledge Base expects next to each document. */
    private const METADATA_SUFFIX = '.metadata.json';

    /**
     * Upload the file to s3 as docs/{area}/{uuid}.{ext} and create its document
     * row, keeping the area in the database, the path and the metadata file.
     */
    public function store(UploadedFile $file, string $area): Document
    {
        $extension = $file->guessExtension() ?? $file->getClientOriginalExtension();
        $path = self::ROOT.'/'.$area.'/'.Str::uuid().'.'.$extension;

        $stream = fopen($file->getRealPath(), 'r');

        try {
            Storage::disk('s3')->put($path, $stream);
        } finally {
            fclose($stream);
        }

        try {
            // The row and its metadata go together: without the id there is no metadata to write.
            $document = DB::transaction(function () use ($file, $area, $path) {
                $document = Document::create([
                    'area' => $area,
                    'path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                ]);

                $this->writeMetadata($document);

                return $document;
            });
        } catch (Throwable $exception) {
            Storage::disk('s3')->delete($path);

            throw $exception;
        }

        // Outside the try: a queueing failure must not delete the file of a saved document.
        SyncKnowledgeBase::dispatch()->afterCommit();

        return $document;
    }

    /**
     * Write the sidecar file the Knowledge Base reads to filter by area and
     * document. Managed Knowledge Bases document only this typed format.
     */
    public function writeMetadata(Document $document): void
    {
        Storage::disk('s3')->put($this->metadataPath($document->path), json_encode([
            'metadataAttributes' => [
                'area' => ['value' => ['type' => 'STRING', 'stringValue' => $document->area]],
                'document_id' => ['value' => ['type' => 'NUMBER', 'numberValue' => $document->getKey()]],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    public function metadataPath(string $path): string
    {
        return $path.self::METADATA_SUFFIX;
    }

    /**
     * Create the missing metadata of the documents linked to a record and delete
     * the metadata files that belong to no document. Safe to repeat.
     *
     * @return array{created: int, deleted: int}
     */
    public function syncMetadata(): array
    {
        $disk = Storage::disk('s3');

        // The files are listed before reading the documents, so a concurrent upload is never an orphan.
        $existing = array_filter(
            $disk->allFiles(self::ROOT),
            fn (string $file) => str_ends_with($file, self::METADATA_SUFFIX),
        );

        $orphans = array_values(array_diff(
            $existing,
            Document::pluck('path')->map($this->metadataPath(...))->all(),
        ));

        if ($orphans !== []) {
            $disk->delete($orphans);
        }

        $missing = Document::query()
            ->whereIn('id', Invoice::query()->select('document_id')->whereNotNull('document_id'))
            ->orWhereIn('id', InsurancePolicy::query()->select('document_id')->whereNotNull('document_id'))
            ->get()
            ->reject(fn (Document $document) => in_array($this->metadataPath($document->path), $existing, true));

        $missing->each($this->writeMetadata(...));

        return ['created' => $missing->count(), 'deleted' => count($orphans)];
    }

    /**
     * Delete the file and its metadata from s3 and then the row; if s3 fails the
     * row is kept.
     */
    public function delete(Document $document): void
    {
        Storage::disk('s3')->delete([$document->path, $this->metadataPath($document->path)]);

        $document->delete();

        SyncKnowledgeBase::dispatch()->afterCommit();
    }

    /**
     * Delete the document with the given id, if it exists. Used to undo an upload
     * whose record could not be saved.
     */
    public function discard(int|string|null $documentId): void
    {
        $document = Document::find($documentId);

        if ($document) {
            $this->delete($document);
        }
    }
}
