<?php

namespace Tito10047\Geocoder\Tests\Fake;

use Tito10047\Geocoder\Coordinates;
use Tito10047\Geocoder\Document\Document;
use Tito10047\Geocoder\Exception\GeocoderUnavailableException;
use Tito10047\Geocoder\HouseNumber\HouseNumberSuburbStoreInterface;
use Tito10047\Geocoder\Search\Backend\BackendQuery;
use Tito10047\Geocoder\Search\Backend\DocumentSourceInterface;
use Tito10047\Geocoder\Search\Backend\SearchBackendInterface;

/**
 * A search engine or a database that cannot answer: every call throws, with what was asked in the
 * message (as the real implementations do), and is counted.
 */
final class Unavailable implements SearchBackendInterface, DocumentSourceInterface, HouseNumberSuburbStoreInterface
{
    public int $calls = 0;

    public function search(BackendQuery $query): array
    {
        throw $this->failure($query->text);
    }

    public function document(string $id): ?Document
    {
        throw $this->failure($id);
    }

    public function findInSuburb(string $suburb, string $number, Coordinates $near, int $limit): array
    {
        throw $this->failure($suburb.' '.$number);
    }

    private function failure(string $asked): GeocoderUnavailableException
    {
        ++$this->calls;

        return new GeocoderUnavailableException(\sprintf('The provided API key is invalid (asked for "%s").', $asked));
    }
}
