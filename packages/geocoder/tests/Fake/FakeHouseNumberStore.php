<?php

namespace Tito10047\Geocoder\Tests\Fake;

use Tito10047\Geocoder\Coordinates;
use Tito10047\Geocoder\HouseNumber\HouseNumber;
use Tito10047\Geocoder\HouseNumber\HouseNumberReferenceStoreInterface;
use Tito10047\Geocoder\HouseNumber\HouseNumberStoreInterface;
use Tito10047\Geocoder\HouseNumber\HouseNumberSuburbStoreInterface;
use Tito10047\Geocoder\StreetKey;

/**
 * Finds the house numbers given to it whose number starts with the typed one, or by their reference,
 * or by their suburb within 0.1° of the point (in the order given).
 */
final class FakeHouseNumberStore implements HouseNumberStoreInterface, HouseNumberReferenceStoreInterface, HouseNumberSuburbStoreInterface
{
    /**
     * @var list<array{string, string}> the suburb and the number of every lookup by suburb
     */
    public array $suburbLookups = [];

    /**
     * @var list<array{int, string, int}> the street key, the number and the limit of every lookup
     */
    public array $lookups = [];

    /**
     * @param list<HouseNumber> $houseNumbers
     */
    public function __construct(
        private readonly array $houseNumbers = [],
    ) {
    }

    public function find(StreetKey $streetKey, string $number, int $limit): array
    {
        $this->lookups[] = [$streetKey->value, $number, $limit];
        $found = array_filter($this->houseNumbers, static fn (HouseNumber $houseNumber): bool => $houseNumber->streetKey->value === $streetKey->value && str_starts_with($houseNumber->number, $number));

        return \array_slice(array_values($found), 0, $limit);
    }

    public function findInSuburb(string $suburb, string $number, Coordinates $near, int $limit): array
    {
        $this->suburbLookups[] = [$suburb, $number];
        $found = array_filter($this->houseNumbers, static fn (HouseNumber $houseNumber): bool => $houseNumber->suburb === $suburb
            && (str_starts_with($houseNumber->number, $number) || str_starts_with((string) $houseNumber->orientation, $number))
            && abs($houseNumber->coordinates->latitude - $near->latitude) < 0.1 && abs($houseNumber->coordinates->longitude - $near->longitude) < 0.1);

        return \array_slice(array_values($found), 0, $limit);
    }

    public function findByReference(string $reference): ?HouseNumber
    {
        foreach ($this->houseNumbers as $houseNumber) {
            if ($houseNumber->reference === $reference) {
                return $houseNumber;
            }
        }

        return null;
    }
}
