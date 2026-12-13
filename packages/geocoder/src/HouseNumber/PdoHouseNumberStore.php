<?php

namespace Tito10047\Geocoder\HouseNumber;

use Tito10047\Geocoder\Coordinates;
use Tito10047\Geocoder\Exception\GeocoderUnavailableException;
use Tito10047\Geocoder\Exception\InvalidArgumentException;
use Tito10047\Geocoder\Storage\Pdo\PdoBuildMetadata;
use Tito10047\Geocoder\Storage\Pdo\PdoSchema;
use Tito10047\Geocoder\Storage\TableNames;
use Tito10047\Geocoder\StreetKey;

/**
 * Reads the house numbers from the SQL table written by the import (SQLite, MariaDB, PostgreSQL).
 *
 * The indexes by street start with street_key, so a lookup reads the rows of one street only;
 * the prefix is then matched on them with LOWER() … LIKE, which is case-insensitive on every
 * database (PostgreSQL's LIKE is not) and needs no collation-dependent range trick. A lookup by
 * suburb reads the rows of one suburb by the index on (suburb, number, orientation), which tables
 * of a schema older than PdoSchema::SUBURB_INDEX_VERSION do not have: on them it finds nothing
 * rather than scan the whole table.
 */
final readonly class PdoHouseNumberStore implements HouseNumberStoreInterface, HouseNumberReferenceStoreInterface, HouseNumberSuburbStoreInterface
{
    public const DEFAULT_SUBURB_RADIUS = 5000;

    private const METRES_PER_DEGREE = 111320.0;

    private const ESCAPE = '!';

    /**
     * The same house number may be stored more than once (one per OSM object): more rows are read
     * than needed and the duplicates dropped.
     */
    private const OVERFETCH = 3;

    /**
     * @param int $suburbRadius how far from the point of a part of a town its houses are looked for, in metres
     *
     * @throws InvalidArgumentException when the radius is not positive
     */
    public function __construct(
        private \PDO $connection,
        private TableNames $tables = new TableNames(),
        private int $suburbRadius = self::DEFAULT_SUBURB_RADIUS,
    ) {
        if ($suburbRadius < 1) {
            throw new InvalidArgumentException(\sprintf('The suburb radius must be positive, %d given.', $suburbRadius));
        }
    }

    public function find(StreetKey $streetKey, string $number, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException(\sprintf('The limit must be positive, %d given.', $limit));
        }

        $number = strtolower(trim($number));
        $prefix = $this->escape($number).'%';

        // the limit is an int interpolated: a bound LIMIT is quoted as a string by emulated prepares (MariaDB)
        // exact first: the number itself, then the orientation number ("42" of "606/42", the one on
        // the street signs in Czechia and Slovakia), then the conscription number ("606/…"), then prefixes
        $sql = \sprintf(
            "SELECT street_key, number, postcode, lat, lon, suburb, reference FROM %1\$s WHERE street_key = ? AND (LOWER(number) LIKE ? ESCAPE '%3\$s' OR LOWER(orientation) LIKE ? ESCAPE '%3\$s')"
            ." ORDER BY CASE WHEN LOWER(number) = ? THEN 0 WHEN LOWER(orientation) = ? THEN 1 WHEN LOWER(number) LIKE ? ESCAPE '%3\$s' THEN 2 ELSE 3 END,"
            .' LENGTH(number), LOWER(number) LIMIT %2$d',
            $this->tables->houseNumbers,
            $limit * self::OVERFETCH,
            self::ESCAPE,
        );

        $rows = $this->rows($sql, [
            [$streetKey->value, \PDO::PARAM_INT],
            [$prefix, \PDO::PARAM_STR],
            [$prefix, \PDO::PARAM_STR],
            [$number, \PDO::PARAM_STR],
            [$number, \PDO::PARAM_STR],
            [$this->escape($number).'/%', \PDO::PARAM_STR],
        ]);

        return $this->distinct($rows, $limit);
    }

    public function findInSuburb(string $suburb, string $number, Coordinates $near, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException(\sprintf('The limit must be positive, %d given.', $limit));
        }
        $suburb = trim($suburb);
        $number = strtolower(trim($number));
        if ('' === $suburb || '' === $number || !$this->hasSuburbIndex()) {
            return [];
        }

        $prefix = $this->escape($number).'%';
        // a box around the point: the latitude and longitude are not indexed, but the rows of one suburb are few
        $latitudeDelta = $this->suburbRadius / self::METRES_PER_DEGREE;
        $longitudeDelta = $latitudeDelta / max(cos(deg2rad($near->latitude)), 0.01);

        // exact first: the number itself, then the conscription number ("126/…", written next to the
        // name of a part of a town), then the orientation number, then prefixes
        $sql = \sprintf(
            "SELECT street_key, number, postcode, lat, lon, suburb, reference FROM %1\$s WHERE suburb = ? AND (LOWER(number) LIKE ? ESCAPE '%3\$s' OR LOWER(orientation) LIKE ? ESCAPE '%3\$s')"
            .' AND lat BETWEEN ? AND ? AND lon BETWEEN ? AND ?'
            ." ORDER BY CASE WHEN LOWER(number) = ? THEN 0 WHEN LOWER(number) LIKE ? ESCAPE '%3\$s' THEN 1 WHEN LOWER(orientation) = ? THEN 2 ELSE 3 END,"
            .' LENGTH(number), LOWER(number) LIMIT %2$d',
            $this->tables->houseNumbers,
            $limit * self::OVERFETCH,
            self::ESCAPE,
        );

        $rows = $this->rows($sql, [
            [$suburb, \PDO::PARAM_STR],
            [$prefix, \PDO::PARAM_STR],
            [$prefix, \PDO::PARAM_STR],
            [(string) ($near->latitude - $latitudeDelta), \PDO::PARAM_STR],
            [(string) ($near->latitude + $latitudeDelta), \PDO::PARAM_STR],
            [(string) ($near->longitude - $longitudeDelta), \PDO::PARAM_STR],
            [(string) ($near->longitude + $longitudeDelta), \PDO::PARAM_STR],
            [$number, \PDO::PARAM_STR],
            [$this->escape($number).'/%', \PDO::PARAM_STR],
            [$number, \PDO::PARAM_STR],
        ]);

        return $this->distinct($rows, $limit);
    }

    public function findByReference(string $reference): ?HouseNumber
    {
        // the same house may be several OSM objects: any of them
        $sql = \sprintf('SELECT street_key, number, postcode, lat, lon, suburb, reference FROM %s WHERE reference = ? LIMIT 1', $this->tables->houseNumbers);
        $rows = $this->rows($sql, [[$reference, \PDO::PARAM_STR]]);

        return [] === $rows ? null : $this->houseNumber($rows[0]);
    }

    /**
     * The house numbers of the rows, each once (by street and number), at most $limit.
     *
     * @param list<array<array-key, mixed>> $rows
     *
     * @return list<HouseNumber>
     */
    private function distinct(array $rows, int $limit): array
    {
        $houseNumbers = [];
        foreach ($rows as $row) {
            $houseNumber = $this->houseNumber($row);
            $houseNumbers[$houseNumber->streetKey->value.'#'.$houseNumber->number] ??= $houseNumber;
            if (\count($houseNumbers) === $limit) {
                break;
            }
        }

        return array_values($houseNumbers);
    }

    /**
     * Whether the tables are of a schema with the index by suburb, by the version in their metadata.
     * Tables without metadata (not written by the import) are taken for tables without the index.
     */
    private function hasSuburbIndex(): bool
    {
        try {
            $rows = $this->rows(\sprintf('SELECT meta_value FROM %s WHERE meta_key = ?', $this->tables->metadata), [[PdoBuildMetadata::SCHEMA_VERSION, \PDO::PARAM_STR]]);
        } catch (GeocoderUnavailableException) {
            return false;
        }
        $version = $rows[0]['meta_value'] ?? null;

        return is_numeric($version) && (int) $version >= PdoSchema::SUBURB_INDEX_VERSION;
    }

    /**
     * @param list<array{int|string, int}> $parameters the values and their PDO types
     *
     * @return list<array<array-key, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        try {
            $statement = $this->connection->prepare($sql);
            if (false === $statement) {
                throw $this->unavailable($this->connection->errorInfo());
            }
            foreach ($parameters as $index => [$value, $type]) {
                $statement->bindValue($index + 1, $value, $type);
            }
            if (!$statement->execute()) {
                throw $this->unavailable($statement->errorInfo());
            }

            return array_values($statement->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\PDOException $e) {
            throw new GeocoderUnavailableException(\sprintf('The house numbers cannot be read from the table "%s": %s', $this->tables->houseNumbers, $e->getMessage()), 0, $e);
        }
    }

    /**
     * The text matched literally by LIKE.
     */
    private function escape(string $text): string
    {
        return strtr($text, [self::ESCAPE => self::ESCAPE.self::ESCAPE, '%' => self::ESCAPE.'%', '_' => self::ESCAPE.'_']);
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function houseNumber(array $row): HouseNumber
    {
        $streetKey = $row['street_key'] ?? null;
        $number = $row['number'] ?? null;
        $postcode = $row['postcode'] ?? null;
        $latitude = $row['lat'] ?? null;
        $longitude = $row['lon'] ?? null;
        $suburb = $row['suburb'] ?? null;
        $reference = $row['reference'] ?? null;
        if (!is_numeric($streetKey) || !\is_scalar($number) || !is_numeric($latitude) || !is_numeric($longitude)
            || null !== $postcode && !\is_scalar($postcode) || null !== $suburb && !\is_scalar($suburb) || null !== $reference && !\is_scalar($reference)) {
            throw new GeocoderUnavailableException(\sprintf('The table "%s" holds an invalid house number.', $this->tables->houseNumbers));
        }

        try {
            return new HouseNumber(
                new StreetKey((int) $streetKey),
                (string) $number,
                $this->optional($postcode),
                new Coordinates((float) $latitude, (float) $longitude),
                $this->optional($suburb),
                $this->optional($reference),
            );
        } catch (InvalidArgumentException $e) {
            throw new GeocoderUnavailableException(\sprintf('The table "%s" holds an invalid house number of the street %s: %s', $this->tables->houseNumbers, (string) $streetKey, $e->getMessage()), 0, $e);
        }
    }

    /**
     * A nullable column: an empty value is none.
     *
     * @param scalar|null $value
     */
    private function optional(mixed $value): ?string
    {
        return null === $value || '' === (string) $value ? null : (string) $value;
    }

    /**
     * @param array<int, mixed> $errorInfo
     */
    private function unavailable(array $errorInfo): GeocoderUnavailableException
    {
        $message = $errorInfo[2] ?? null;

        return new GeocoderUnavailableException(\sprintf('The house numbers cannot be read from the table "%s": %s', $this->tables->houseNumbers, \is_string($message) ? $message : 'unknown database error'));
    }
}
