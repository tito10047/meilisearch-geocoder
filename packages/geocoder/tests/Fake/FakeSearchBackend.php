<?php

namespace Tito10047\Geocoder\Tests\Fake;

use Tito10047\Geocoder\Document\Document;
use Tito10047\Geocoder\Search\Backend\BackendQuery;
use Tito10047\Geocoder\Search\Backend\DocumentSourceInterface;
use Tito10047\Geocoder\Search\Backend\SearchBackendInterface;
use Tito10047\Geocoder\Search\Backend\SearchHit;

/**
 * Answers every search with the same hits (cut to the limit), or with the hits given for its text,
 * and remembers the queries; reads the documents of the hits by id.
 */
final class FakeSearchBackend implements SearchBackendInterface, DocumentSourceInterface
{
    /**
     * @var list<BackendQuery>
     */
    public array $queries = [];

    /**
     * @var list<SearchHit>
     */
    private readonly array $hits;

    /**
     * @var array<string, list<SearchHit>>
     */
    private readonly array $hitsByText;

    /**
     * @param list<Document|SearchHit>                $hits       a document is a hit without the number of matching words
     * @param array<string, list<Document|SearchHit>> $hitsByText the hits of the searches of these texts
     * @param list<Document>                          $documents  more documents read by id, never found by a search
     */
    public function __construct(array $hits = [], array $hitsByText = [], private readonly array $documents = [])
    {
        $this->hits = $this->hits($hits);
        $this->hitsByText = array_map($this->hits(...), $hitsByText);
    }

    public function search(BackendQuery $query): array
    {
        $this->queries[] = $query;

        return \array_slice($this->hitsByText[$query->text] ?? $this->hits, 0, $query->limit);
    }

    /**
     * @var list<string> the ids of the documents read
     */
    public array $documentReads = [];

    public function document(string $id): ?Document
    {
        $this->documentReads[] = $id;
        foreach ([...array_map(static fn (SearchHit $hit): Document => $hit->document, $this->hits), ...$this->documents] as $document) {
            if ($document->id === $id) {
                return $document;
            }
        }

        return null;
    }

    /**
     * @param list<Document|SearchHit> $hits
     *
     * @return list<SearchHit>
     */
    private function hits(array $hits): array
    {
        return array_map(static fn (Document|SearchHit $hit): SearchHit => $hit instanceof SearchHit ? $hit : new SearchHit($hit), $hits);
    }
}
