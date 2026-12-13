<?php

namespace Tito10047\Geocoder\Tests\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tito10047\Geocoder\Coordinates;
use Tito10047\Geocoder\Document\Document;
use Tito10047\Geocoder\Document\DocumentKind;
use Tito10047\Geocoder\Exception\GeocoderUnavailableException;
use Tito10047\Geocoder\Exception\InvalidArgumentException;
use Tito10047\Geocoder\HouseNumber\HouseNumber;
use Tito10047\Geocoder\HouseNumber\PdoHouseNumberStore;
use Tito10047\Geocoder\Search\Backend\BackendQuery;
use Tito10047\Geocoder\Search\Backend\SearchHit;
use Tito10047\Geocoder\Search\Geocoder;
use Tito10047\Geocoder\Search\Kind;
use Tito10047\Geocoder\Search\LabelFormatter;
use Tito10047\Geocoder\Search\Query\QueryParser;
use Tito10047\Geocoder\Search\QueryMatch;
use Tito10047\Geocoder\Search\RankedSuggestion;
use Tito10047\Geocoder\Search\Reranker;
use Tito10047\Geocoder\Search\RerankerInterface;
use Tito10047\Geocoder\Search\SearchOptions;
use Tito10047\Geocoder\Search\Suggestion;
use Tito10047\Geocoder\Storage\Pdo\PdoBuildStorage;
use Tito10047\Geocoder\Storage\Pdo\PdoSchema;
use Tito10047\Geocoder\Storage\TableNames;
use Tito10047\Geocoder\StreetKey;
use Tito10047\Geocoder\Tests\Fake\Documents;
use Tito10047\Geocoder\Tests\Fake\FakeCountryRecognizer;
use Tito10047\Geocoder\Tests\Fake\FakeHouseNumberStore;
use Tito10047\Geocoder\Tests\Fake\FakeNameCatalog;
use Tito10047\Geocoder\Tests\Fake\FakeSearchBackend;
use Tito10047\Geocoder\Tests\Fake\RecordingLogger;
use Tito10047\Geocoder\Tests\Fake\ReversingReranker;
use Tito10047\Geocoder\Tests\Fake\Unavailable;

final class GeocoderTest extends TestCase
{
    private const HLAVNA_KEY = 909109604356383787;
    private const SIDLISKO_KEY = 116646547152604960;

    private const TRANSLATIONS = [
        'AT|country|AT|sk' => 'Rakúsko',
        'SK|country|SK|sk' => 'Slovensko',
        'CZ|country|CZ|sk' => 'Česko',
        'AT|city|Wien|sk' => 'Viedeň',
        'SK|region|Košický kraj|en' => 'Košice Region',
    ];

    #[DataProvider('provideTooShort')]
    public function testDoesNotSearchATooShortText(string $text): void
    {
        $backend = new FakeSearchBackend([Documents::create('R1', 'Košice')]);

        $this->assertSame([], $this->geocoder($backend)->suggest($text));
        $this->assertSame([], $backend->queries);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTooShort(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'one letter' => ['k'];
        yield 'one multibyte letter' => [' ž '];
    }

    public function testSuggestsInTheRequestedLanguage(): void
    {
        $backend = new FakeSearchBackend([
            Documents::create('R109166', 'Wien', 'AT', type: 'city', rank: 90830, namesI18n: ['sk' => 'Viedeň', 'en' => 'Vienna']),
            Documents::create('s791028875740832172', 'Stephansplatz', 'AT', DocumentKind::Street, 'street', 25000, 'Wien', 'Wien', postcode: '1010'),
            Documents::create('W1', 'Hotel Sacher', 'AT', DocumentKind::Poi, 'hotel', 20000, 'Wien'),
        ]);

        $suggestions = $this->geocoder($backend)->suggest('  wien ', new SearchOptions(locale: 'sk_SK'));

        $this->assertSame('wien', $backend->queries[0]->text);
        $this->assertSame(['R109166', 's791028875740832172', 'W1'], $this->ids($suggestions));
        [$town, $street, $poi] = $suggestions;

        $this->assertSame(Kind::Place, $town->kind);
        $this->assertSame('city', $town->type);
        $this->assertSame('Viedeň', $town->name);
        $this->assertSame('Viedeň, Rakúsko', $town->label);
        $this->assertNull($town->city);
        $this->assertNull($town->region);
        $this->assertSame('AT', $town->countryCode);

        $this->assertSame(Kind::Street, $street->kind);
        $this->assertSame('Stephansplatz', $street->name);
        $this->assertSame('Viedeň', $street->city);
        $this->assertSame('Wien', $street->region);
        $this->assertSame('1010', $street->postcode);
        $this->assertSame('Stephansplatz, Viedeň, Rakúsko', $street->label);
        $this->assertNull($street->street);
        $this->assertNull($street->houseNumber);

        $this->assertSame(Kind::Poi, $poi->kind);
        $this->assertSame('Hotel Sacher, Viedeň, Rakúsko', $poi->label);
    }

    public function testSuggestsTheLocalNamesWithoutALocale(): void
    {
        $backend = new FakeSearchBackend([Documents::create('R109166', 'Wien', 'AT', region: 'Wien', namesI18n: ['sk' => 'Viedeň'])]);

        $suggestions = $this->geocoder($backend)->suggest('viedeň');

        $this->assertSame('Wien', $suggestions[0]->name);
        $this->assertSame('Wien', $suggestions[0]->region);
        $this->assertSame('Wien, AT', $suggestions[0]->label);
    }

    public function testTranslatesTheRegion(): void
    {
        $backend = new FakeSearchBackend([Documents::create('R1', 'Bystré', city: 'Bystré', region: 'Košický kraj')]);

        $suggestion = $this->geocoder($backend)->suggest('bystre', new SearchOptions(locale: 'en'))[0];

        $this->assertSame('Bystré', $suggestion->city);
        $this->assertSame('Košice Region', $suggestion->region);
        $this->assertSame('Bystré, Košice Region, SK', $suggestion->label);
    }

    /**
     * @param list<Kind>         $kinds
     * @param list<DocumentKind> $expectedKinds
     */
    #[DataProvider('provideBackendQueries')]
    public function testAsksTheBackend(SearchOptions $options, int $expectedLimit, array $kinds, array $expectedKinds): void
    {
        $backend = new FakeSearchBackend();

        $this->geocoder($backend)->suggest('Hlavná, Košice', $options->withKinds($kinds)->withCountries(['SK', 'CZ']));

        $query = $backend->queries[0];
        $this->assertSame('Hlavná Košice', $query->text);
        $this->assertSame($expectedLimit, $query->limit);
        $this->assertSame(['SK', 'CZ'], $query->countries);
        $this->assertSame($expectedKinds, $query->kinds);
    }

    /**
     * @return iterable<string, array{SearchOptions, int, list<Kind>, list<DocumentKind>}>
     */
    public static function provideBackendQueries(): iterable
    {
        yield 'the limit without a preferred country' => [new SearchOptions(limit: 7), 7, [], []];
        yield 'the rerank window with a preferred country' => [new SearchOptions(limit: 7, preferredCountry: 'SK'), 15, [], []];
        yield 'a limit above the window' => [new SearchOptions(limit: 20, preferredCountry: 'SK'), 20, [], []];
        yield 'kinds' => [new SearchOptions(), 5, [Kind::Place, Kind::Poi], [DocumentKind::Place, DocumentKind::Poi]];
        yield 'an address is a street' => [new SearchOptions(), 5, [Kind::Address, Kind::Street], [DocumentKind::Street]];
    }

    public function testCustomRerankWindow(): void
    {
        $backend = new FakeSearchBackend();
        $geocoder = new Geocoder($backend, new FakeHouseNumberStore(), new FakeNameCatalog(), new Reranker(), new LabelFormatter(new FakeNameCatalog()), rerankWindow: 10);

        $geocoder->suggest('bystre', new SearchOptions(preferredCountry: 'SK'));

        $this->assertSame(10, $backend->queries[0]->limit);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('provideInvalidArguments')]
    public function testRejectsInvalidArguments(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Geocoder(new FakeSearchBackend(), new FakeHouseNumberStore(), new FakeNameCatalog(), new Reranker(), new LabelFormatter(new FakeNameCatalog()), ...$arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideInvalidArguments(): iterable
    {
        yield 'zero rerank window' => [['rerankWindow' => 0]];
        yield 'negative rerank window' => [['rerankWindow' => -1]];
    }

    public function testPutsTheAddressesBeforeTheirStreet(): void
    {
        $backend = new FakeSearchBackend([
            Documents::create('R1', 'Hlavná', type: 'hamlet'),
            $this->hlavna(),
            Documents::create('s12', 'Hlavná', 'CZ', DocumentKind::Street, 'street', 25000, 'Žampach'),
        ]);
        $houseNumbers = new FakeHouseNumberStore([
            $this->houseNumber('12/18', '040 01'),
            $this->houseNumber('120/7', null),
            $this->houseNumber('5', null),
        ]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Hlavná 12 Košice', new SearchOptions(locale: 'sk', limit: 10));

        $this->assertSame('Hlavná Košice', $backend->queries[0]->text);
        $this->assertSame([[self::HLAVNA_KEY, '12', 10], [12, '12', 10]], $houseNumbers->lookups);
        $this->assertSame(['s'.self::HLAVNA_KEY.'#12/18', 's'.self::HLAVNA_KEY.'#120/7', 'R1', 's'.self::HLAVNA_KEY, 's12'], $this->ids($suggestions));

        $address = $suggestions[0];
        $this->assertSame(Kind::Address, $address->kind);
        $this->assertSame('house', $address->type);
        $this->assertSame('Hlavná 12/18', $address->name);
        $this->assertSame('Hlavná 12/18, Košice, Slovensko', $address->label);
        $this->assertSame('Hlavná', $address->street);
        $this->assertSame('12/18', $address->houseNumber);
        $this->assertSame('040 01', $address->postcode);
        $this->assertSame('Košice', $address->city);
        $this->assertSame('Košický kraj', $address->region);
        $this->assertEquals(new Coordinates(48.72, 21.25), $address->coordinates);
        $this->assertSame('SK', $address->countryCode);

        $this->assertSame('094 01', $suggestions[1]->postcode, 'The postcode of the street when the house has none.');
    }

    /**
     * "SNP 794, Belá": the streets of the same name in other towns do not push the house typed out
     * of the suggestions; the reranker gathers the streets of the same name, the addresses go first.
     */
    public function testPutsTheAddressesWithTheTypedNumberFirst(): void
    {
        $backend = new FakeSearchBackend([
            new SearchHit(Documents::create('s1', 'SNP', 'SK', DocumentKind::Street, 'street', 25000, 'Belá nad Cirochou'), 2, 2),
            new SearchHit(Documents::create('s'.self::HLAVNA_KEY, 'SNP', 'SK', DocumentKind::Street, 'street', 25000, 'Belá'), 2, 2),
            new SearchHit(Documents::create('s3', 'SNP', 'SK', DocumentKind::Street, 'street', 25000, 'Hraň'), 1, 2),
            new SearchHit(Documents::create('s4', 'SNP', 'SK', DocumentKind::Street, 'street', 25000, 'Sečovce'), 1, 2),
        ]);
        $houseNumbers = new FakeHouseNumberStore([$this->houseNumber('794/241', null)]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('SNP 794, Belá', new SearchOptions(limit: 3, preferredCountry: 'SK', countries: ['SK'], kinds: [Kind::Address, Kind::Street]));

        $this->assertSame(['s'.self::HLAVNA_KEY.'#794/241', 's1', 's'.self::HLAVNA_KEY], $this->ids($suggestions));
    }

    /**
     * "Raková 1782": a village without streets (its houses on a street named after it) behind the
     * streets of the same name in other towns.
     */
    public function testPutsTheAddressOfAVillageBeforeTheStreetsOfTheSameName(): void
    {
        $backend = new FakeSearchBackend([
            new SearchHit(Documents::create('s1', 'Raková', 'SK', DocumentKind::Street, 'street', 25000, 'Zubrohlava'), 1, 1),
            new SearchHit(Documents::create('s2', 'Raková', 'SK', DocumentKind::Street, 'street', 25000, 'Pezinok'), 1, 1),
            new SearchHit(Documents::create('s'.self::HLAVNA_KEY, 'Raková', 'SK', DocumentKind::Street, 'street', 25000, 'Raková'), 1, 1),
        ]);
        $houseNumbers = new FakeHouseNumberStore([$this->houseNumber('1782', null)]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Raková 1782', new SearchOptions(limit: 2, preferredCountry: 'SK'));

        $this->assertSame(['s'.self::HLAVNA_KEY.'#1782', 's1'], $this->ids($suggestions));
    }

    /**
     * The number typed itself (or its orientation or conscription part) before the numbers only
     * starting with it, whichever street they are on; within each, the order of the search.
     */
    public function testPutsTheExactNumbersBeforeTheNumbersStartingWithIt(): void
    {
        $other = 404404404404404404;
        $backend = new FakeSearchBackend([
            new SearchHit($this->hlavna(), 1, 1),
            new SearchHit(Documents::create('s'.$other, 'Hlavná', 'SK', DocumentKind::Street, 'street', 25000, 'Martin'), 1, 1),
        ]);
        $houseNumbers = new FakeHouseNumberStore([
            $this->houseNumber('120', null),
            new HouseNumber(new StreetKey($other), '12/3', null, new Coordinates(49.06, 18.92)),
            new HouseNumber(new StreetKey($other), '121', null, new Coordinates(49.06, 18.92)),
        ]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Hlavná 12', new SearchOptions(limit: 10));

        $this->assertSame(['s'.$other.'#12/3', 's'.self::HLAVNA_KEY.'#120', 's'.$other.'#121', 's'.self::HLAVNA_KEY, 's'.$other], $this->ids($suggestions));
    }

    /**
     * "Hlavná 12 Žilina": the Hlavná of Žilina without the number 12 stays before the house 12 of
     * a Hlavná elsewhere, which matched fewer words of the text.
     */
    public function testDoesNotPutAnAddressBeforeABetterMatch(): void
    {
        $other = 404404404404404404;
        $backend = new FakeSearchBackend([
            new SearchHit(Documents::create('s1', 'Hlavná', 'SK', DocumentKind::Street, 'street', 25000, 'Žilina'), 2, 2),
            new SearchHit(Documents::create('s'.$other, 'Hlavná', 'SK', DocumentKind::Street, 'street', 25000, 'Martin'), 1, 2),
        ]);
        $houseNumbers = new FakeHouseNumberStore([new HouseNumber(new StreetKey($other), '12', null, new Coordinates(49.06, 18.92))]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Hlavná 12 Žilina', new SearchOptions(preferredCountry: 'SK'));

        $this->assertSame(['s1', 's'.$other.'#12', 's'.$other], $this->ids($suggestions));
    }

    public function testLeavesTheOrderWithoutAHouseNumber(): void
    {
        $backend = new FakeSearchBackend([
            new SearchHit(Documents::create('s1', 'Hlavná', 'SK', DocumentKind::Street, 'street', 25000, 'Martin'), 1, 2),
            new SearchHit(Documents::create('R1', 'Žilina', type: 'city'), 2, 2),
        ]);

        $this->assertSame(['s1', 'R1'], $this->ids($this->geocoder($backend)->suggest('Hlavná Žilina')));
    }

    public function testSearchesTheWholeTextWhenNoStreetTakesTheNumber(): void
    {
        $backend = new FakeSearchBackend([Documents::create('R1', 'Praha 11', 'CZ', type: 'suburb')]);
        $houseNumbers = new FakeHouseNumberStore();

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Praha 11');

        $this->assertSame(['Praha', 'Praha 11'], array_map(static fn (BackendQuery $query): string => $query->text, $backend->queries));
        $this->assertSame(5, $backend->queries[1]->limit);
        $this->assertSame(['R1'], $this->ids($suggestions));
        $this->assertSame([], $houseNumbers->lookups);
    }

    public function testKeepsTheWholeTextInItsOrderForTheSecondSearch(): void
    {
        $backend = new FakeSearchBackend();

        $this->geocoder($backend)->suggest('Wien 3, Landstraße', new SearchOptions(preferredCountry: 'AT', countries: ['AT']));

        $this->assertSame(['Wien Landstraße', 'Wien 3 Landstraße'], array_map(static fn (BackendQuery $query): string => $query->text, $backend->queries));
        $this->assertSame(['AT'], $backend->queries[1]->countries);
        $this->assertSame(15, $backend->queries[1]->limit);
    }

    public function testDoesNotSearchAgainWhenAStreetWasFound(): void
    {
        $backend = new FakeSearchBackend([$this->hlavna()]);

        $suggestions = $this->geocoder($backend)->suggest('Hlavná 999');

        $this->assertCount(1, $backend->queries);
        $this->assertSame(['s'.self::HLAVNA_KEY], $this->ids($suggestions));
    }

    public function testDoesNotSearchAgainWithoutAHouseNumber(): void
    {
        $backend = new FakeSearchBackend();

        $this->assertSame([], $this->geocoder($backend)->suggest('Atlantis'));
        $this->assertCount(1, $backend->queries);
    }

    public function testSkipsTheHouseNumbersOfAStreetWithoutAKey(): void
    {
        $houseNumbers = new FakeHouseNumberStore();
        $backend = new FakeSearchBackend([Documents::create('way-1', 'Hlavná', kind: DocumentKind::Street, type: 'street')]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Hlavná 12');

        $this->assertSame(['way-1'], $this->ids($suggestions));
        $this->assertSame([], $houseNumbers->lookups);
    }

    /**
     * @param list<Kind>   $kinds
     * @param list<string> $expected
     */
    #[DataProvider('provideKinds')]
    public function testReturnsOnlyTheRequestedKinds(array $kinds, array $expected): void
    {
        // the fake backend does not filter, as a backend ignoring the kinds would not
        $backend = new FakeSearchBackend([
            Documents::create('R1', 'Hlavná', type: 'hamlet'),
            $this->hlavna(),
            Documents::create('W1', 'Hlavná pošta', kind: DocumentKind::Poi, type: 'post_office'),
        ]);
        $houseNumbers = new FakeHouseNumberStore([$this->houseNumber('12', null)]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Hlavná 12', new SearchOptions(kinds: $kinds));

        $this->assertSame($expected, $this->ids($suggestions));
    }

    /**
     * @return iterable<string, array{list<Kind>, list<string>}>
     */
    public static function provideKinds(): iterable
    {
        $street = 's'.self::HLAVNA_KEY;
        yield 'all' => [[], [$street.'#12', 'R1', $street, 'W1']];
        yield 'places' => [[Kind::Place], ['R1']];
        yield 'streets' => [[Kind::Street], [$street]];
        yield 'addresses keep their streets' => [[Kind::Address], [$street.'#12', $street]];
        yield 'points of interest' => [[Kind::Poi], ['W1']];
    }

    public function testPrefersTheHomeCountry(): void
    {
        $backend = new FakeSearchBackend([
            Documents::create('R436705', 'Bystré', 'CZ', type: 'town', rank: 70497),
            Documents::create('N26036462', 'Rožňavské Bystré', rank: 50480),
            Documents::create('N26036911', 'Bystré', rank: 50487),
            Documents::create('R435514', 'Praha', 'CZ', type: 'city', rank: 90790),
            Documents::create('N26036928', 'Praha', rank: 50402),
        ]);
        $geocoder = $this->geocoder($backend);

        $this->assertSame(['R436705', 'N26036462', 'N26036911'], $this->ids($geocoder->suggest('bystre', new SearchOptions(limit: 3))));
        $this->assertSame(['N26036911', 'R436705', 'N26036462', 'R435514', 'N26036928'], $this->ids($geocoder->suggest('bystre', new SearchOptions(preferredCountry: 'SK'))));
        $this->assertSame(['N26036911', 'R436705'], $this->ids($geocoder->suggest('bystre', new SearchOptions(limit: 2, preferredCountry: 'SK'))), 'Cut to the limit after the rerank.');
    }

    public function testPassesTheMatchingWordsToTheReranker(): void
    {
        $backend = new FakeSearchBackend([
            new SearchHit($this->hlavna(), 2),
            new SearchHit(Documents::create('s12', 'Hlavná', 'CZ', DocumentKind::Street, 'street', 25000, 'Žampach'), 1),
        ]);

        $suggestions = $this->geocoder($backend)->suggest('hlavna kosice', new SearchOptions(preferredCountry: 'CZ'));

        $this->assertSame(['s'.self::HLAVNA_KEY, 's12'], $this->ids($suggestions));
    }

    public function testTellsHowWellEverySuggestionMatched(): void
    {
        $backend = new FakeSearchBackend([
            new SearchHit($this->hlavna(), 2, 2),
            new SearchHit(Documents::create('s12', 'Hlavná', 'CZ', DocumentKind::Street, 'street', 25000, 'Žampach'), 1, 2),
            new SearchHit(Documents::create('R1', 'Košice'), 1),
        ]);
        $houseNumbers = new FakeHouseNumberStore([$this->houseNumber('12', null)]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Hlavná 12 Košice', new SearchOptions(limit: 10));

        $this->assertSame(['s'.self::HLAVNA_KEY.'#12', 's'.self::HLAVNA_KEY, 's12', 'R1'], $this->ids($suggestions));
        $this->assertEquals(new QueryMatch(2, 2), $suggestions[0]->match, 'An address matched as its street: the house number is not a word of the search.');
        $this->assertTrue($suggestions[0]->isCompleteMatch());
        $this->assertEquals(new QueryMatch(2, 2), $suggestions[1]->match);
        $this->assertEquals(new QueryMatch(1, 2), $suggestions[2]->match);
        $this->assertFalse($suggestions[2]->isCompleteMatch());
        $this->assertNull($suggestions[3]->match, 'Unknown when the search engine does not tell the number of words of the query.');
        $this->assertFalse($suggestions[3]->isCompleteMatch());
    }

    /**
     * @param list<SearchHit> $hits
     * @param list<string>    $expected
     */
    #[DataProvider('provideCompleteMatchesOnly')]
    public function testReturnsOnlyCompleteMatchesWhenAsked(array $hits, SearchOptions $options, array $expected): void
    {
        $suggestions = $this->geocoder(new FakeSearchBackend($hits))->suggest('Champs-Élysées, Paris', $options->withCompleteMatchesOnly());

        $this->assertSame($expected, $this->ids($suggestions));
    }

    /**
     * @return iterable<string, array{list<SearchHit>, SearchOptions, list<string>}>
     */
    public static function provideCompleteMatchesOnly(): iterable
    {
        $rust = new SearchHit(Documents::create('s1', 'Avenue des Champs-Élysées', 'DE', DocumentKind::Street, 'street', 25000, 'Rust'), 2, 3);
        $hamlet = new SearchHit(Documents::create('N2', 'Champs', 'CH', type: 'hamlet', rank: 40000), 1, 3);
        $paris = new SearchHit(Documents::create('s3', 'Avenue des Champs-Élysées', 'FR', DocumentKind::Street, 'street', 25000, 'Paris'), 3, 3);
        $unknown = new SearchHit(Documents::create('s4', 'Avenue des Champs-Élysées', 'FR', DocumentKind::Street, 'street', 25000, 'Paris'));

        yield 'outside the imported countries: nothing' => [[$rust, $hamlet], new SearchOptions(), []];
        yield 'the complete match only' => [[$paris, $rust, $hamlet], new SearchOptions(), ['s3']];
        yield 'with a preferred country' => [[$paris, $rust], new SearchOptions(preferredCountry: 'DE'), ['s3']];
        yield 'an unknown match is not complete' => [[$unknown], new SearchOptions(), []];
    }

    public function testDropsThePartialMatchesAfterTheRerankAndBeforeTheLimit(): void
    {
        $backend = new FakeSearchBackend([
            new SearchHit(Documents::create('s3', 'Avenue des Champs-Élysées', 'FR', DocumentKind::Street, 'street', 25000, 'Paris'), 3, 3),
            new SearchHit(Documents::create('s1', 'Avenue des Champs-Élysées', 'DE', DocumentKind::Street, 'street', 25000, 'Rust'), 2, 3),
        ]);
        $reranker = new ReversingReranker();

        $suggestions = $this->geocoder($backend, reranker: $reranker)->suggest('Champs-Élysées, Paris', new SearchOptions(limit: 1, preferredCountry: 'DE', completeMatchesOnly: true));

        $this->assertCount(2, $reranker->received, 'The reranker receives the partial matches too.');
        $this->assertSame(['s3'], $this->ids($suggestions));
    }

    public function testKeepsThePartialMatchesByDefault(): void
    {
        $backend = new FakeSearchBackend([
            new SearchHit(Documents::create('s1', 'Avenue des Champs-Élysées', 'DE', DocumentKind::Street, 'street', 25000, 'Rust'), 2, 3),
        ]);

        $this->assertSame(['s1'], $this->ids($this->geocoder($backend)->suggest('Champs-Élysées, Paris')));
    }

    public function testTheWholeTextSearchedAgainIsMatchedWithItsNumber(): void
    {
        // the second search ("Praha 11") answers with the words of the whole text
        $backend = new FakeSearchBackend([new SearchHit(Documents::create('R1', 'Praha 11', 'CZ', type: 'suburb'), 2, 2)]);

        $suggestions = $this->geocoder($backend)->suggest('Praha 11', new SearchOptions(completeMatchesOnly: true));

        $this->assertCount(2, $backend->queries);
        $this->assertSame(['R1'], $this->ids($suggestions));
        $this->assertEquals(new QueryMatch(2, 2), $suggestions[0]->match);
    }

    public function testSearchesOnlyTheCountryTyped(): void
    {
        $bratislava = new SearchHit(Documents::create('R1', 'Bratislava', type: 'city'), 1, 1);
        $backend = new FakeSearchBackend([], ['Bratislava' => [$bratislava]]);

        $suggestions = $this->recognizingGeocoder($backend)->suggest('Bratislava, Slovensko', new SearchOptions(completeMatchesOnly: true));

        $this->assertSame(['R1'], $this->ids($suggestions), 'The country name is no word of the search: the town matches completely.');
        $this->assertEquals(new QueryMatch(1, 1), $suggestions[0]->match);
        $this->assertCount(2, $backend->queries, 'The literal reading is searched first.');
        $this->assertSame('Bratislava Slovensko', $backend->queries[0]->text);
        $this->assertSame([], $backend->queries[0]->countries);
        $this->assertSame('Bratislava', $backend->queries[1]->text);
        $this->assertSame(['SK'], $backend->queries[1]->countries);
    }

    /**
     * @param list<string> $requested
     * @param list<string> $expected
     */
    #[DataProvider('provideRequestedCountries')]
    public function testRestrictsTheRequestedCountriesToTheCountryTyped(array $requested, array $expected): void
    {
        $backend = new FakeSearchBackend();

        $this->recognizingGeocoder($backend)->suggest('Kosice Slovakia', new SearchOptions(countries: $requested));

        $this->assertSame($requested, $backend->queries[0]->countries, 'The literal reading searches the requested countries.');
        $this->assertSame($expected, $backend->queries[1]->countries);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function provideRequestedCountries(): iterable
    {
        yield 'all requested' => [[], ['SK']];
        yield 'among the requested' => [['CZ', 'SK'], ['SK']];
        yield 'the only one requested' => [['SK'], ['SK']];
    }

    public function testFindsNothingWhenTheCountryTypedIsNotRequested(): void
    {
        $backend = new FakeSearchBackend([new SearchHit(Documents::create('R1', 'Košice', 'SK', type: 'city'), 1, 2)]);

        $this->assertSame([], $this->recognizingGeocoder($backend)->suggest('Kosice Slovakia', new SearchOptions(countries: ['AT', 'CZ'])));
        $this->assertCount(1, $backend->queries, 'Only the literal reading is searched.');
    }

    /**
     * @param list<SearchHit> $literalHits
     */
    #[DataProvider('provideNamesWithACountry')]
    public function testKeepsTheCountryNameOfAName(string $text, string $literalText, array $literalHits, bool $expectedLiteral): void
    {
        $recognized = new SearchHit(Documents::create('R9', 'Recognized'), 1, 1);
        $backend = new FakeSearchBackend([$recognized], [$literalText => $literalHits]);

        $suggestions = $this->recognizingGeocoder($backend)->suggest($text);

        $this->assertSame($expectedLiteral ? $literalHits[0]->document->id : 'R9', $suggestions[0]->id ?? null);
        $this->assertCount($expectedLiteral ? 1 : 2, $backend->queries);
    }

    /**
     * @return iterable<string, array{string, string, list<SearchHit>, bool}>
     */
    public static function provideNamesWithACountry(): iterable
    {
        $street = static fn (string $name, ?int $matching = 2, ?int $words = 2): SearchHit => new SearchHit(Documents::create('s1', $name, 'IT', DocumentKind::Street, 'street', 25000, 'Roma'), $matching, $words);

        yield 'a street' => ['Via Italia', 'Via Italia', [$street('Via Italia')], true];
        yield 'a street, without diacritics' => ['Via Italia', 'Via Italia', [$street('VIA ITÁLIA')], true];
        yield 'a hotel in a town' => ['Roma Hotel Italia', 'Roma Hotel Italia', [$street('Hotel Italia', 3, 3)], true];
        yield 'a district named alone' => ['Warszawa, Włochy', 'Warszawa Włochy', [new SearchHit(Documents::create('R2', 'Włochy', 'PL', type: 'suburb', city: 'Warszawa'), 2, 2)], true];
        yield 'a translation of the name' => ['Via Italia', 'Via Italia', [new SearchHit(Documents::create('s1', 'Italienstraße', 'IT', DocumentKind::Street, 'street', namesI18n: ['it' => 'Via Italia']), 2, 2)], true];
        yield 'a match with an unknown number of words' => ['Via Italia', 'Via Italia', [$street('Via Italia', null, null)], true];
        yield 'a partial match' => ['Via Italia', 'Via Italia', [$street('Via Italia', 1)], false];
        yield 'the country name only' => ['Kosice Slovakia', 'Kosice Slovakia', [new SearchHit(Documents::create('N1', 'Slovakia', city: 'Košice'), 2, 2)], false];
        yield 'another word of the name' => ['Kosice Slovakia', 'Kosice Slovakia', [new SearchHit(Documents::create('N1', 'Penzion Slovakia', city: 'Košice'), 2, 2)], false];
        yield 'a longer name' => ['Wien, Austria', 'Wien Austria', [new SearchHit(Documents::create('N1', 'Austria Classic Hotel Wien', 'AT'), 2, 2)], false];
        yield 'the words of another part' => ['Wien, Austria', 'Wien Austria', [new SearchHit(Documents::create('N1', 'Wien Austria', 'AT'), 2, 2)], false];
        yield 'nothing found' => ['Via Italia', 'Via Italia', [], false];
    }

    public function testSearchesTheWholeTextInTheCountryTypedWhenNoStreetTakesTheNumber(): void
    {
        $backend = new FakeSearchBackend([], ['Praha 11' => [new SearchHit(Documents::create('R1', 'Praha 11', 'CZ', type: 'suburb'), 2, 2)]]);

        $suggestions = $this->recognizingGeocoder($backend)->suggest('Praha 11, 110 00 Česko', new SearchOptions(completeMatchesOnly: true));

        $this->assertSame(['R1'], $this->ids($suggestions));
        $this->assertSame(['Praha Česko', 'Praha 11 Česko', 'Praha', 'Praha 11'], array_map(static fn (BackendQuery $query): string => $query->text, $backend->queries));
        $this->assertSame(['CZ'], $backend->queries[3]->countries);
    }

    public function testDoesNotSearchThePostcode(): void
    {
        $backend = new FakeSearchBackend([new SearchHit($this->hlavna(), 2, 2)]);
        $houseNumbers = new FakeHouseNumberStore([$this->houseNumber('12', '040 01')]);

        $suggestions = $this->geocoder($backend, $houseNumbers)->suggest('Hlavná 12, 040 01 Košice', new SearchOptions(completeMatchesOnly: true));

        $this->assertSame('Hlavná Košice', $backend->queries[0]->text);
        $this->assertSame(['s'.self::HLAVNA_KEY.'#12', 's'.self::HLAVNA_KEY], $this->ids($suggestions));
    }

    public function testUsesAnyReranker(): void
    {
        $backend = new FakeSearchBackend([Documents::create('R1', 'Bystré'), Documents::create('R2', 'Bystrá')]);
        $reranker = new ReversingReranker();

        $suggestions = $this->geocoder($backend, reranker: $reranker)->suggest('bystr', new SearchOptions(locale: 'sk'));

        $this->assertSame(['R2', 'R1'], $this->ids($suggestions));
        $received = array_map(static fn (RankedSuggestion $candidate): Suggestion => $candidate->suggestion, $reranker->received);
        $this->assertSame(['R1', 'R2'], $this->ids($received));
        $this->assertSame('Bystré, Slovensko', $received[0]->label, 'The reranker receives complete suggestions.');
        $this->assertSame(50000, $reranker->received[0]->rank);
    }

    public function testGeocodeReturnsTheBestMatch(): void
    {
        $backend = new FakeSearchBackend([$this->hlavna(), Documents::create('s12', 'Hlavná', 'CZ', DocumentKind::Street, 'street')]);
        $houseNumbers = new FakeHouseNumberStore([$this->houseNumber('12', null), $this->houseNumber('120', null)]);

        $best = $this->geocoder($backend, $houseNumbers)->geocode('Hlavná 12, Košice', new SearchOptions(limit: 10));

        $this->assertInstanceOf(Suggestion::class, $best);
        $this->assertSame('s'.self::HLAVNA_KEY.'#12', $best->id);
        $this->assertSame(1, $backend->queries[0]->limit);
    }

    public function testGeocodeReturnsNullWithoutAMatch(): void
    {
        $this->assertNull($this->geocoder(new FakeSearchBackend())->geocode('Atlantis'));
        $this->assertNull($this->geocoder(new FakeSearchBackend())->geocode('x'));
    }

    public function testRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->geocoder(new FakeSearchBackend())->suggest("Ko\xC5");
    }

    /**
     * "Hlavná 42" over the house numbers stored by the import: the number 42 itself first, then
     * the conscription/orientation number "606/42" (42 on the street sign), then the conscription
     * number 42 ("42/7"), then the numbers that only start with 42.
     */
    public function testFindsTheOrientationNumberInTheDatabase(): void
    {
        $connection = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $tables = new TableNames();
        $storage = new PdoBuildStorage($connection);
        $storage->create($tables);
        $writer = $storage->houseNumberWriter($tables);
        foreach (['420', '42/7', '606/42', '42a', '1/4', '42', '7/420'] as $number) {
            $writer->write($this->houseNumber($number, null));
        }
        $writer->close();
        (new PdoSchema($connection))->createIndexes($tables);
        $catalog = new FakeNameCatalog(self::TRANSLATIONS);
        $geocoder = new Geocoder(new FakeSearchBackend([$this->hlavna()]), new PdoHouseNumberStore($connection, $tables), $catalog, new Reranker(), new LabelFormatter($catalog));

        $suggestions = $geocoder->suggest('Hlavná 42', new SearchOptions(limit: 10));

        $numbers = array_map(static fn (Suggestion $suggestion): ?string => $suggestion->houseNumber, $suggestions);
        $this->assertSame(['42', '606/42', '42/7', '420', '42a', '7/420', null], $numbers);

        $withoutExact = $geocoder->suggest('Hlavná 606/4', new SearchOptions(limit: 10));
        $this->assertSame(['606/42', null], array_map(static fn (Suggestion $suggestion): ?string => $suggestion->houseNumber, $withoutExact));
    }

    public function testGivesTheSuburbTheCountyAndTheReference(): void
    {
        $street = Documents::create('s'.self::HLAVNA_KEY, 'Hlavná', 'SK', DocumentKind::Street, 'street', 25000, 'Košice', 'Košický kraj',
            postcode: '040 01', suburb: 'Staré Mesto', county: 'okres Košice I');
        $houseNumbers = new FakeHouseNumberStore([
            new HouseNumber(new StreetKey(self::HLAVNA_KEY), '12', null, new Coordinates(48.72, 21.25), 'Sever', '7101722639'),
        ]);

        [$address, $streetSuggestion] = $this->geocoder(new FakeSearchBackend([$street]), $houseNumbers)->suggest('Hlavná 12');

        $this->assertSame('Sever', $address->suburb);
        $this->assertSame('okres Košice I', $address->county);
        $this->assertSame('7101722639', $address->reference);
        $this->assertSame('Hlavná 12, Sever, Košice, SK', $address->label);
        $this->assertSame('Staré Mesto', $streetSuggestion->suburb);
        $this->assertSame('okres Košice I', $streetSuggestion->county);
        $this->assertNull($streetSuggestion->reference);
    }

    /**
     * "Medvedzie 126/7": the house 126/7 of the street Sídlisko in the part Medvedzie of Tvrdošín,
     * whose street document names the town as its suburb. Medvedzie is also a hamlet of Papradno.
     */
    #[DataProvider('provideSuburbTexts')]
    public function testFindsAHouseByThePartOfTheTownWrittenInsteadOfItsStreet(string $text, string $expectedId): void
    {
        $backend = $this->medvedzie();

        $suggestions = $this->suburbGeocoder($backend, $this->medvedzieHouses())->suggest($text, new SearchOptions(limit: 6, preferredCountry: 'SK'));

        $this->assertSame($expectedId, $suggestions[0]->id);
        $this->assertSame(Kind::Address, $suggestions[0]->kind);
        $this->assertSame('Sídlisko', $suggestions[0]->street);
        $this->assertSame('Medvedzie', $suggestions[0]->suburb);
        $this->assertSame('Tvrdošín', $suggestions[0]->city);
        $this->assertSame('Žilinský kraj', $suggestions[0]->region);
        $this->assertTrue($suggestions[0]->isCompleteMatch());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSuburbTexts(): iterable
    {
        yield 'whole number' => ['Medvedzie 126/7', 's'.self::SIDLISKO_KEY.'#126/7'];
        // next to a part of a town the conscription number is written: 126/7 before 254/126
        yield 'conscription number' => ['Medvedzie 126', 's'.self::SIDLISKO_KEY.'#126/7'];
        yield 'another house' => ['Medvedzie 140', 's'.self::SIDLISKO_KEY.'#140/20'];
    }

    public function testLabelsTheHouseFoundByItsSuburbWithIt(): void
    {
        $suggestions = $this->suburbGeocoder($this->medvedzie(), $this->medvedzieHouses())->suggest('Medvedzie 126/7', new SearchOptions(locale: 'sk'));

        $this->assertSame('Sídlisko 126/7', $suggestions[0]->name);
        $this->assertSame('Sídlisko 126/7, Medvedzie, Tvrdošín, Slovensko', $suggestions[0]->label);
    }

    public function testLooksUpEveryNameAroundItsPlaceOnce(): void
    {
        $backend = $this->medvedzie();
        $houseNumbers = $this->medvedzieHouses();

        $this->suburbGeocoder($backend, $houseNumbers)->suggest('Medvedzie 126');

        // the street Medvedzie lies at the neighbourhood Medvedzie; the hotel is not a part of a town;
        // three names at most
        $this->assertSame([['Medvedzie', '126'], ['Medvedzie', '126'], ['Sídlisko', '126']], $houseNumbers->suburbLookups);
        // each street read once; Družstevná has no document
        $this->assertSame(['s'.self::SIDLISKO_KEY, 's975492410156703723'], $backend->documentReads);
    }

    public function testFindsAHouseOfTheStreetFoundOnceAlsoByItsSuburb(): void
    {
        $sidlisko = Documents::create('s'.self::SIDLISKO_KEY, 'Sídlisko', 'SK', DocumentKind::Street, 'street', 25000, 'Tvrdošín', 'Žilinský kraj', suburb: 'Tvrdošín', coordinates: new Coordinates(49.3290, 19.5480));
        $backend = new FakeSearchBackend([
            new SearchHit(Documents::create('N1', 'Medvedzie', type: 'neighbourhood', rank: 30080, city: 'Tvrdošín', coordinates: new Coordinates(49.3304, 19.5459)), 1, 1),
            new SearchHit($sidlisko, 1, 1),
        ]);

        $suggestions = $this->suburbGeocoder($backend, $this->medvedzieHouses())->suggest('Medvedzie 126/7');

        $this->assertSame(['s'.self::SIDLISKO_KEY.'#126/7', 'N1', 's'.self::SIDLISKO_KEY], $this->ids($suggestions));
    }

    public function testKeepsTheNumberWhenOnlyAPartOfATownTakesIt(): void
    {
        $backend = new FakeSearchBackend(
            [new SearchHit(Documents::create('N1', 'Medvedzie', type: 'neighbourhood', rank: 30080, city: 'Tvrdošín', coordinates: new Coordinates(49.3304, 19.5459)), 1, 1)],
            documents: [$this->sidlisko()],
        );

        $suggestions = $this->suburbGeocoder($backend, $this->medvedzieHouses())->suggest('Medvedzie 140');

        $this->assertSame(['Medvedzie'], array_map(static fn (BackendQuery $query): string => $query->text, $backend->queries));
        $this->assertSame(['s'.self::SIDLISKO_KEY.'#140/20', 'N1'], $this->ids($suggestions));
    }

    public function testSearchesTheWholeTextWhenNoPartOfATownTakesTheNumber(): void
    {
        $backend = new FakeSearchBackend([Documents::create('R1', 'Praha 11', 'CZ', type: 'suburb')]);
        $houseNumbers = new FakeHouseNumberStore();

        $suggestions = $this->suburbGeocoder($backend, $houseNumbers)->suggest('Praha 11');

        $this->assertSame([['Praha 11', '11']], $houseNumbers->suburbLookups);
        $this->assertSame(['Praha', 'Praha 11'], array_map(static fn (BackendQuery $query): string => $query->text, $backend->queries));
        $this->assertSame(['R1'], $this->ids($suggestions));
    }

    public function testDoesNotLookUpTheSuburbsWithoutAHouseNumber(): void
    {
        $houseNumbers = $this->medvedzieHouses();

        $this->suburbGeocoder($this->medvedzie(), $houseNumbers)->suggest('Medvedzie');

        $this->assertSame([], $houseNumbers->suburbLookups);
    }

    /**
     * The lookup by suburb only adds addresses: when the street documents cannot be read (an API
     * key without documents.get) or the database cannot answer, the suggestions are those of a
     * geocoder without it, and the host application is told without the text searched.
     */
    #[DataProvider('provideUnavailableSuburbLookups')]
    public function testKeepsTheSuggestionsWhenTheLookupBySuburbFails(bool $storeFails): void
    {
        $backend = $this->medvedzie();
        $houseNumbers = $this->medvedzieHouses();
        $unavailable = new Unavailable();
        $logger = new RecordingLogger();
        $catalog = new FakeNameCatalog(self::TRANSLATIONS);
        $geocoder = new Geocoder(
            $backend,
            $houseNumbers,
            $catalog,
            new Reranker(),
            new LabelFormatter($catalog),
            suburbHouseNumbers: $storeFails ? $unavailable : $houseNumbers,
            documents: $storeFails ? $backend : $unavailable,
            logger: $logger,
        );
        $options = new SearchOptions(limit: 6, preferredCountry: 'SK');

        $suggestions = $geocoder->suggest('Medvedzie 126/7', $options);

        $this->assertSame($this->ids($this->geocoder($this->medvedzie(), $this->medvedzieHouses())->suggest('Medvedzie 126/7', $options)), $this->ids($suggestions));
        $this->assertNotSame([], $suggestions);
        // the first failure ends the lookup: no more failing calls in the same search
        $this->assertSame(1, $unavailable->calls);
        $this->assertSame(['warning'], $logger->levels());
        $this->assertSame(['exception_class' => GeocoderUnavailableException::class], $logger->records[0]['context']);
        $this->assertStringNotContainsString('Medvedzie', $logger->records[0]['message']);
        $this->assertStringNotContainsString('126', $logger->records[0]['message']);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideUnavailableSuburbLookups(): iterable
    {
        yield 'street documents' => [false];
        yield 'house numbers by suburb' => [true];
    }

    public function testSearchesTheWholeTextWhenTheLookupBySuburbFailsWithoutAStreet(): void
    {
        $backend = new FakeSearchBackend([Documents::create('R1', 'Praha 11', 'CZ', type: 'suburb')]);
        $catalog = new FakeNameCatalog(self::TRANSLATIONS);
        $unavailable = new Unavailable();

        $suggestions = (new Geocoder($backend, new FakeHouseNumberStore(), $catalog, new Reranker(), new LabelFormatter($catalog), suburbHouseNumbers: $unavailable, documents: $backend))->suggest('Praha 11');

        $this->assertSame(['Praha', 'Praha 11'], array_map(static fn (BackendQuery $query): string => $query->text, $backend->queries));
        $this->assertSame(['R1'], $this->ids($suggestions));
    }

    public function testDoesNotHideAFailureOfTheSearch(): void
    {
        $catalog = new FakeNameCatalog(self::TRANSLATIONS);
        $unavailable = new Unavailable();
        $logger = new RecordingLogger();
        $geocoder = new Geocoder($unavailable, $this->medvedzieHouses(), $catalog, new Reranker(), new LabelFormatter($catalog), suburbHouseNumbers: $this->medvedzieHouses(), documents: $unavailable, logger: $logger);

        $this->expectException(GeocoderUnavailableException::class);

        try {
            $geocoder->suggest('Medvedzie 126/7');
        } finally {
            $this->assertSame([], $logger->records);
        }
    }

    private function medvedzie(): FakeSearchBackend
    {
        return new FakeSearchBackend([
            new SearchHit(Documents::create('N2', 'Medvedzie', type: 'hamlet', rank: 30133, city: 'Papradno', coordinates: new Coordinates(49.2555, 18.3987)), 1, 1),
            new SearchHit(Documents::create('W1', 'Medvedzie', kind: DocumentKind::Poi, type: 'hotel', rank: 30000, city: 'Tvrdošín', coordinates: new Coordinates(49.3304, 19.5459)), 1, 1),
            new SearchHit(Documents::create('N1', 'Medvedzie', type: 'neighbourhood', rank: 30080, city: 'Tvrdošín', suburb: 'Tvrdošín', coordinates: new Coordinates(49.3304, 19.5459)), 1, 1),
            new SearchHit(Documents::create('s131840818637084386', 'Medvedzie', kind: DocumentKind::Street, type: 'street', rank: 25000, city: 'Tvrdošín', suburb: 'Tvrdošín', coordinates: new Coordinates(49.3262, 19.5465)), 1, 1),
            new SearchHit(Documents::create('s842377906733890525', 'Sídlisko', kind: DocumentKind::Street, type: 'street', rank: 25000, city: 'Tvrdošín-Medvedzie', suburb: 'Medvedzie', coordinates: new Coordinates(49.3298, 19.5522)), 1, 1),
            new SearchHit(Documents::create('N3', 'Medvedie', type: 'village', rank: 50489, city: 'Medvedie', coordinates: new Coordinates(49.3985, 21.6403)), 1, 1),
        ], documents: [$this->sidlisko()]);
    }

    private function sidlisko(): Document
    {
        return Documents::create('s'.self::SIDLISKO_KEY, 'Sídlisko', 'SK', DocumentKind::Street, 'street', 25000, 'Tvrdošín', 'Žilinský kraj', suburb: 'Tvrdošín', coordinates: new Coordinates(49.3290, 19.5480));
    }

    private function medvedzieHouses(): FakeHouseNumberStore
    {
        return new FakeHouseNumberStore([
            new HouseNumber(new StreetKey(self::SIDLISKO_KEY), '126/7', '027 44', new Coordinates(49.3293, 19.5479), 'Medvedzie', '8041979'),
            new HouseNumber(new StreetKey(self::SIDLISKO_KEY), '140/20', '027 44', new Coordinates(49.3270, 19.5500), 'Medvedzie'),
            // Družstevná, without a document here
            new HouseNumber(new StreetKey(975492410156703723), '308/126', '027 44', new Coordinates(49.3280, 19.5490), 'Medvedzie'),
            new HouseNumber(new StreetKey(131840818637084386), '147/28', '027 44', new Coordinates(49.3263, 19.5466), 'Medvedzie'),
        ]);
    }

    private function suburbGeocoder(FakeSearchBackend $backend, FakeHouseNumberStore $houseNumbers): Geocoder
    {
        $catalog = new FakeNameCatalog(self::TRANSLATIONS);

        return new Geocoder($backend, $houseNumbers, $catalog, new Reranker(), new LabelFormatter($catalog), suburbHouseNumbers: $houseNumbers, documents: $backend);
    }

    private function geocoder(FakeSearchBackend $backend, ?FakeHouseNumberStore $houseNumbers = null, ?RerankerInterface $reranker = null): Geocoder
    {
        $catalog = new FakeNameCatalog(self::TRANSLATIONS);

        return new Geocoder($backend, $houseNumbers ?? new FakeHouseNumberStore(), $catalog, $reranker ?? new Reranker(), new LabelFormatter($catalog));
    }

    private function recognizingGeocoder(FakeSearchBackend $backend, ?FakeHouseNumberStore $houseNumbers = null): Geocoder
    {
        $catalog = new FakeNameCatalog(self::TRANSLATIONS);

        return new Geocoder($backend, $houseNumbers ?? new FakeHouseNumberStore(), $catalog, new Reranker(), new LabelFormatter($catalog), new QueryParser(new FakeCountryRecognizer()));
    }

    private function hlavna(): Document
    {
        return Documents::create('s'.self::HLAVNA_KEY, 'Hlavná', 'SK', DocumentKind::Street, 'street', 25000, 'Košice', 'Košický kraj', postcode: '094 01');
    }

    private function houseNumber(string $number, ?string $postcode): HouseNumber
    {
        return new HouseNumber(new StreetKey(self::HLAVNA_KEY), $number, $postcode, new Coordinates(48.72, 21.25));
    }

    /**
     * @param list<Suggestion> $suggestions
     *
     * @return list<string>
     */
    private function ids(array $suggestions): array
    {
        return array_map(static fn (Suggestion $suggestion): string => $suggestion->id, $suggestions);
    }
}
