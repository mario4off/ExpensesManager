<?php

namespace App\Console\Commands;

use App\Services\DocumentStorage;
use App\Services\Rag\KnowledgeBase;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('assistant:sync-documents')]
#[Description('Sincroniza los metadatos de los documentos en S3 y solicita una ingesta')]
class SyncDocuments extends Command
{
    public function handle(DocumentStorage $documents, KnowledgeBase $knowledgeBase): int
    {
        try {
            ['created' => $created, 'deleted' => $deleted] = $documents->syncMetadata();

            $knowledgeBase->startIngestion();
        } catch (Throwable $exception) {
            report($exception);

            $this->error('No se pudo completar la sincronización. Revisa el log y vuelve a ejecutar el comando.');

            return self::FAILURE;
        }

        $this->info("Metadatos creados: {$created}. Huérfanos borrados: {$deleted}. Ingesta solicitada.");

        return self::SUCCESS;
    }
}
