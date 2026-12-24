<?php

namespace App\Services\Rag;

use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\Invoice;
use App\Models\User;
use Aws\BedrockAgentRuntime\BedrockAgentRuntimeClient;
use Illuminate\Support\Str;

/**
 * Searches the Knowledge Base within the areas of a user. Isolation has two
 * barriers: Bedrock filters by metadata and every result is checked in MySQL.
 */
class DocumentRetriever
{
    /** Each area permission with the record its documents belong to. */
    private const RECORDS = [
        'invoices' => Invoice::class,
        'insurance_policies' => InsurancePolicy::class,
    ];

    private const MAX_FRAGMENT_LENGTH = 1500;

    public function __construct(private readonly BedrockAgentRuntimeClient $client) {}

    /**
     * @return list<string>
     */
    public function allowedAreas(User $user): array
    {
        return array_values(array_filter(array_keys(self::RECORDS), fn (string $area) => $user->can($area)));
    }

    /**
     * The requested area and document can only narrow what the user already
     * sees. Nothing is searched when they fall outside of it.
     *
     * @return list<RetrievedFragment>
     */
    public function retrieve(User $user, string $query, ?string $area = null, ?int $documentId = null): array
    {
        $areas = $this->allowedAreas($user);

        if ($area !== null) {
            $areas = array_values(array_intersect($areas, [$area]));
        }

        if ($areas === [] || ($documentId !== null && ! Document::whereKey($documentId)->whereIn('area', $areas)->exists())) {
            return [];
        }

        $filter = ['in' => ['key' => 'area', 'value' => $areas]];

        if ($documentId !== null) {
            $filter = ['andAll' => [$filter, ['equals' => ['key' => 'document_id', 'value' => $documentId]]]];
        }

        // The Knowledge Base is a managed one: it rejects vectorSearchConfiguration.
        $response = $this->client->retrieve([
            'knowledgeBaseId' => config('services.bedrock.knowledge_base_id'),
            'retrievalQuery' => ['text' => $query],
            'retrievalConfiguration' => [
                'managedSearchConfiguration' => [
                    'filter' => $filter,
                    'numberOfResults' => config('services.bedrock.results'),
                ],
            ],
        ]);

        $fragments = [];

        foreach ($response['retrievalResults'] as $result) {
            $fragment = $this->verify($result, $areas, $documentId, 'D'.(count($fragments) + 1));

            if ($fragment) {
                $fragments[] = $fragment;
            }
        }

        return $fragments;
    }

    /**
     * Turn a search result into a fragment only if its metadata and location
     * match a document of an allowed area that is linked to a record.
     *
     * @param  array<string, mixed>  $result
     * @param  list<string>  $areas
     */
    private function verify(array $result, array $areas, ?int $documentId, string $label): ?RetrievedFragment
    {
        $metadata = $result['metadata'] ?? [];
        $text = $result['content']['text'] ?? '';
        $uri = $result['location']['s3Location']['uri'] ?? $metadata['_source_uri'] ?? '';

        if ($text === '' || ! is_numeric($metadata['document_id'] ?? null)) {
            return null;
        }

        $document = Document::find((int) $metadata['document_id']);

        if (! $document
            || ! in_array($document->area, $areas, true)
            || ($metadata['area'] ?? null) !== $document->area
            || ! str_ends_with($uri, '/'.$document->path)
            || ($documentId !== null && $document->getKey() !== $documentId)) {
            return null;
        }

        $record = self::RECORDS[$document->area]::where('document_id', $document->getKey())->first();

        if (! $record) {
            return null;
        }

        return new RetrievedFragment(
            $label,
            $document->getKey(),
            $document->original_name,
            $record,
            Str::substr($text, 0, self::MAX_FRAGMENT_LENGTH),
        );
    }
}
