<?php

namespace Tito10047\Geocoder\HouseNumber;

use Tito10047\Geocoder\Coordinates;
use Tito10047\Geocoder\Exception\GeocoderUnavailableException;

/**
 * Finds the house numbers of a part of a town while the user types one.
 *
 * In Slovakia and Czechia an address is often written with the part of the town instead of its
 * street, as on the house: "Medvedzie 126/7" is the house 126/7 of the street Sídlisko in the part
 * Medvedzie of Tvrdošín (in the data: addr:street=Sídlisko, addr:suburb=Medvedzie).
 */
interface HouseNumberSuburbStoreInterface
{
    /**
     * The house numbers whose suburb (HouseNumber::$suburb) is the name, compared exactly, lying
     * around the point (a few kilometres: the part of the town of that name, not one elsewhere),
     * matching the typed number as HouseNumberStoreInterface::find() does. The exact matches come
     * first, the conscription number before the orientation number: next to the name of a part of
     * a town the number written is the conscription one ("Medvedzie 126" is 126/7, not 254/126).
     *
     * @param positive-int $limit
     *
     * @return list<HouseNumber> empty also when the database cannot look them up (tables of an older schema without the index)
     *
     * @throws GeocoderUnavailableException when the database cannot answer
     */
    public function findInSuburb(string $suburb, string $number, Coordinates $near, int $limit): array;
}
