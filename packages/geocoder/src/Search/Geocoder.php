<?php

namespace Tito10047\Geocoder\Search;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tito10047\Geocoder\Document\Document;
use Tito10047\Geocoder\Document\DocumentKind;
use Tito10047\Geocoder\Exception\GeocoderUnavailableException;
use Tito10047\Geocoder\Exception\InvalidArgumentException;
use Tito10047\Geocoder\HouseNumber\HouseNumber;
use Tito10047\Geocoder\HouseNumber\HouseNumberStoreInterface;
use Tito10047\Geocoder\HouseNumber\HouseNumberSuburbStoreInterface;
use Tito10047\Geocoder\Name\NameCatalogInterface;
use Tito10047\Geocoder\Search\Backend\BackendQuery;
use Tito10047\Geocoder\Search\Backend\DocumentSourceInterface;
use Tito10047\Geocoder\Search\Backend\SearchBackendInterface;
use Tito10047\Geocoder\Search\Backend\SearchHit;
use Tito10047\Geocoder\Search\Query\ParsedQuery;
use Tito10047\Geocoder\Search\Query\QueryParser;
use Tito10047\Geocoder\Search\Query\QueryParserInterface;
use Tito10047\Geocoder\Search\Query\RecognizedCountry;
use Tito10047\Geocoder\Search\Text\NameNormalizer;
use Tito10047\Geocoder\Search\Text\NameNormalizerInterface;
use Tito10047\Geocoder\StreetKey;

/**
 * The geocoder: the search engine finds the documents by name, the database adds the house
 * numbers, the reranker prefers the country of the user and the label formatter writes the lines.
 *
 * suggest(), step by step:
 *  1. the text is parsed: whitespace normalized, the house number, the postcode and a country taken
 *     out ("Hlavná 12, 040 01 Koš, Slovensko" searches "Hlavná Koš" in Slovakia and the number 12, see
 *     QueryParser); under 2 characters nothing is searched;
 *  2. the search engine is asked for the documents of the requested countries and kinds (an
 *     address is a street document): $limit of them, or $rerankWindow when a country is preferred,
 *     so that the reranker has candidates to promote. A country typed restricts the search to it,
 *     within the requested countries (none of them: nothing is found). As a country name may be a
 *     part of a name ("Via Italia", "Hotel Austria", "Włochy" in Warszawa), the text is searched
 *     first with the name kept: when a document matching every word is named by the words typed
 *     around the country name and the name itself (with at least one of those words, or the name
 *     alone when it was typed alone between commas), that literal reading is kept;
 *  3. with a house number, the matching numbers of every street found become addresses, put right
 *     before their street. The name of a place or a street found may also be the part of a town
 *     the houses are written with instead of their street ("Medvedzie 126/7" is the house 126/7 of
 *     the street Sídlisko in the part Medvedzie of Tvrdošín): the matching numbers of the houses of
 *     that suburb around it become addresses too, put before that place or street (with a store of
 *     the house numbers by suburb and a source of the street documents; see
 *     HouseNumberSuburbStoreInterface). That lookup only adds addresses: when the store or the
 *     source of the documents cannot answer (an API key without the action documents.get), the
 *     failure is logged as a warning and the search goes on as without it. When neither a street
 *     nor such a house is found, the number is a part of the name ("Praha 11", "Wien 3") and the
 *     whole text is searched again;
 *  4. every suggestion is named in the requested language (the translations of the document, the
 *     parts of towns, towns, counties and regions from the name catalog), labelled and given how
 *     many words of the searched text (without the house number, the postcode and the country) its
 *     document matched; an address matched as its street;
 *  5. the reranker reorders them (knowing the ranks of their documents); with
 *     SearchOptions::$completeMatchesOnly the partial matches are dropped then;
 *  6. with a house number, the addresses go first: among the suggestions matching as many words,
 *     the addresses with the number typed (itself, or the orientation or conscription part of
 *     "606/42"), then those with a number starting with it, then the rest, each in the order so
 *     far. A house typed is what was asked for, and the streets of the same name in other towns
 *     ("SNP", "Hlavná", or the street named after a village without streets) would otherwise push
 *     it out of the first $limit. A suggestion matching fewer words never goes before one
 *     matching more: "Hlavná 12 Žilina" keeps the Hlavná of Žilina before a house 12 elsewhere;
 *  7. the first $limit are returned. The search engine ranks the documents matching more words
 *     first, so the complete matches are among the $limit (or $rerankWindow) documents fetched.
 */
final readonly class Geocoder implements GeocoderInterface
{
    public const DEFAULT_RERANK_WINDOW = 15;
    private const MIN_LENGTH = 2;

    /**
     * The places and streets found whose name is looked up as a suburb, at most: one database
     * query each, and the first ones found are those the text names.
     */
    private const MAX_SUBURB_LOOKUPS = 3;

    private SuggestionFactory $suggestions;

    /**
     * @param positive-int                         $rerankWindow       the number of documents fetched for the reranker when a country is preferred
     * @param HouseNumberSuburbStoreInterface|null $suburbHouseNumbers the house numbers by the part of the town; without it (or the
     *                                                                 documents) the houses are found by their street only
     * @param DocumentSourceInterface|null         $documents          the street documents of the houses found by their suburb
     * @param LoggerInterface                      $logger             told when the lookup by suburb fails (never with the text searched)
     *
     * @throws InvalidArgumentException when the window is not positive
     */
    public function __construct(
        private SearchBackendInterface $backend,
        private HouseNumberStoreInterface $houseNumbers,
        NameCatalogInterface $catalog,
        private RerankerInterface $reranker,
        LabelFormatterInterface $labelFormatter,
        private QueryParserInterface $parser = new QueryParser(),
        private int $rerankWindow = self::DEFAULT_RERANK_WINDOW,
        private NameNormalizerInterface $normalizer = new NameNormalizer(),
        private ?HouseNumberSuburbStoreInterface $suburbHouseNumbers = null,
        private ?DocumentSourceInterface $documents = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        if ($rerankWindow < 1) {
            throw new InvalidArgumentException(\sprintf('The rerank window must be positive, %d given.', $rerankWindow));
        }
        $this->suggestions = new SuggestionFactory($catalog, $labelFormatter);
    }

    /**
     * @throws InvalidArgumentException     when the text is not valid UTF-8
     * @throws GeocoderUnavailableException when the search engine or the database of the house numbers of the streets cannot answer
     */
    public function suggest(string $text, ?SearchOptions $options = null): array
    {
        $options ??= new SearchOptions();
        $query = $this->parser->parse($text);
        if (!$query instanceof ParsedQuery || $this->length($query) < self::MIN_LENGTH) {
            return [];
        }

        [$query, $hits, $suburbAddresses] = $this->search($query, $options);

        $candidates = [];
        $addressIds = [];
        foreach ($hits as $i => $hit) {
            $document = $hit->document;
            $suggestion = $this->suggestions->fromDocument($document, $options->language())->withMatch($hit->match());
            $addresses = [];
            if (null !== $query->houseNumber && DocumentKind::Street === $document->kind) {
                foreach ($this->addresses($document, $suggestion, $query->houseNumber, $options) as $address) {
                    $addresses[] = new RankedSuggestion($address, $document->rank, $hit->matchingWords);
                }
            }
            foreach ([...$addresses, ...$suburbAddresses[$i] ?? []] as $address) {
                // a house of a street found may be found by its suburb too
                if (!isset($addressIds[$address->suggestion->id])) {
                    $addressIds[$address->suggestion->id] = true;
                    $candidates[] = $address;
                }
            }
            $candidates[] = new RankedSuggestion($suggestion, $document->rank, $hit->matchingWords);
        }

        $candidates = array_values(array_filter($candidates, static fn (RankedSuggestion $candidate): bool => self::isRequested($candidate->suggestion->kind, $options)));

        $reranked = $this->reranker->rerank($candidates, $options);
        if ($options->completeMatchesOnly) {
            $reranked = array_values(array_filter($reranked, static fn (RankedSuggestion $candidate): bool => $candidate->suggestion->isCompleteMatch()));
        }
        if (null !== $query->houseNumber) {
            $reranked = self::addressesFirst($reranked, $query->houseNumber);
        }

        return array_map(static fn (RankedSuggestion $candidate): Suggestion => $candidate->suggestion, \array_slice($reranked, 0, $options->limit));
    }

    /**
     * @throws InvalidArgumentException when the text is not valid UTF-8
     */
    public function geocode(string $text, ?SearchOptions $options = null): ?Suggestion
    {
        return $this->suggest($text, ($options ?? new SearchOptions())->withLimit(1))[0] ?? null;
    }

    /**
     * The hits of the query, or of its literal reading when the country typed is a part of a name.
     *
     * @return array{ParsedQuery, list<SearchHit>, array<int, list<RankedSuggestion>>} the reading searched, its hits and
     *                                                                                 the addresses found by the suburb named by each hit
     */
    private function search(ParsedQuery $query, SearchOptions $options): array
    {
        $country = $query->country;
        if ($country instanceof RecognizedCountry) {
            $literal = $this->searchReading($country->literal, $options);
            if ($this->namesAPlace($country, $literal[1])) {
                return $literal;
            }
        }

        return $this->searchReading($query, $options);
    }

    /**
     * @return array{ParsedQuery, list<SearchHit>, array<int, list<RankedSuggestion>>}
     */
    private function searchReading(ParsedQuery $query, SearchOptions $options): array
    {
        $countries = $this->countries($query, $options);
        if (null === $countries) {
            return [$query, [], []];
        }

        $hits = $this->hits($query->text, $countries, $options);
        if (null === $query->houseNumber) {
            return [$query, $hits, []];
        }
        $suburbAddresses = $this->suburbAddresses($hits, $query->houseNumber, $options);
        if (!$this->hasStreet($hits) && [] === $suburbAddresses) {
            // neither a street nor a part of a town to take the number: it belongs to the name ("Praha 11", "Wien 3")
            $query = $query->withoutHouseNumber();

            return [$query, $this->hits($query->text, $countries, $options), []];
        }

        return [$query, $hits, $suburbAddresses];
    }

    /**
     * The houses of the parts of towns named like the places and streets found, around each of them,
     * with the number typed: by the index of their hit. An address matched the searched text as the
     * place or street naming its suburb did.
     *
     * The lookup only adds addresses, so its failure does not fail the search: none of them is
     * returned, as without the lookup, and the host application is told by a warning carrying the
     * class of the exception only (its message may hold the name or the number typed). Each search
     * tries again: a permission added to the key or a database back up is used at once.
     *
     * @param list<SearchHit> $hits
     *
     * @return array<int, list<RankedSuggestion>>
     */
    private function suburbAddresses(array $hits, string $number, SearchOptions $options): array
    {
        if (null === $this->suburbHouseNumbers || null === $this->documents) {
            return [];
        }

        try {
            return $this->lookUpSuburbs($this->suburbHouseNumbers, $this->documents, $hits, $number, $options);
        } catch (GeocoderUnavailableException $e) {
            $this->logger->warning('The houses by the part of the town cannot be looked up, the suggestions are returned without them.', ['exception_class' => $e::class]);

            return [];
        }
    }

    /**
     * @param list<SearchHit> $hits
     *
     * @return array<int, list<RankedSuggestion>>
     *
     * @throws GeocoderUnavailableException when the store or the source of the documents cannot answer
     */
    private function lookUpSuburbs(HouseNumberSuburbStoreInterface $suburbHouseNumbers, DocumentSourceInterface $documents, array $hits, string $number, SearchOptions $options): array
    {
        $language = $options->language();
        $addresses = [];
        $looked = [];
        /** @var array<string, Document|null> $streets */
        $streets = [];
        foreach ($hits as $i => $hit) {
            $document = $hit->document;
            if (DocumentKind::Poi === $document->kind) {
                continue;
            }
            // the same name at the same place (a neighbourhood and its street of the same name) is looked up once
            $key = $this->normalizer->normalize($document->name).'|'.round($document->coordinates->latitude, 2).'|'.round($document->coordinates->longitude, 2);
            if (isset($looked[$key])) {
                continue;
            }
            if (self::MAX_SUBURB_LOOKUPS === \count($looked)) {
                break;
            }
            $looked[$key] = true;

            foreach ($suburbHouseNumbers->findInSuburb($document->name, $number, $document->coordinates, $options->limit) as $houseNumber) {
                $id = $houseNumber->streetKey->documentId();
                if (!\array_key_exists($id, $streets)) {
                    $streets[$id] = $documents->document($id);
                }
                $street = $streets[$id];
                if (!$street instanceof Document) {
                    // a street of an index built elsewhere
                    continue;
                }
                $streetSuggestion = $this->suggestions->fromDocument($street, $language)->withMatch($hit->match());
                $addresses[$i][] = new RankedSuggestion($this->suggestions->address($street, $streetSuggestion, $houseNumber, $language), $street->rank, $hit->matchingWords);
            }
        }

        return $addresses;
    }

    /**
     * The countries to search: those requested, restricted to the country typed.
     *
     * @return list<string>|null the countries, all when empty; null for none (the country typed is not requested)
     */
    private function countries(ParsedQuery $query, SearchOptions $options): ?array
    {
        $typed = $query->countries();
        if ([] === $typed) {
            return $options->countries;
        }
        if ([] === $options->countries) {
            return $typed;
        }
        $both = array_values(array_intersect($options->countries, $typed));

        return [] === $both ? null : $both;
    }

    /**
     * Whether a hit of the literal reading matching every word is named by the country name and
     * the words typed around it: "Via Italia", "Roma Hotel Italia" (the hotel), "Warszawa, Włochy"
     * (the district). Its name is a run of those words holding the country name and, unless the
     * country name was typed alone, at least one of the other words: "Penzion Slovakia" does not
     * name "Kosice Slovakia", nor "Austria Classic Hotel Wien" "Wien, Austria".
     *
     * @param list<SearchHit> $hits
     */
    private function namesAPlace(RecognizedCountry $country, array $hits): bool
    {
        $before = $this->words($country->before);
        $name = $this->words($country->name);
        $typed = [...$before, ...$name, ...$this->words($country->after)];
        $from = \count($before);
        $to = $from + \count($name);
        $minLength = $country->standsAlone() ? \count($name) : \count($name) + 1;

        foreach ($hits as $hit) {
            if (false === $hit->match()?->isComplete()) {
                continue;
            }
            foreach ([$hit->document->name, ...array_values($hit->document->namesI18n)] as $documentName) {
                $words = $this->words($documentName);
                $length = \count($words);
                if ($length < $minLength) {
                    continue;
                }
                // a run of $length typed words covering the country name: it starts at most at $from
                for ($start = max(0, $to - $length); $start <= $from && $start + $length <= \count($typed); ++$start) {
                    if (\array_slice($typed, $start, $length) === $words) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $this->normalizer->normalize($text), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @param list<string> $countries
     *
     * @return list<SearchHit>
     */
    private function hits(string $text, array $countries, SearchOptions $options): array
    {
        $limit = null === $options->preferredCountry ? $options->limit : max($options->limit, $this->rerankWindow);
        $kinds = [];
        foreach ($options->kinds as $kind) {
            $documentKind = match ($kind) {
                Kind::Place => DocumentKind::Place,
                Kind::Street, Kind::Address => DocumentKind::Street,
                Kind::Poi => DocumentKind::Poi,
            };
            $kinds[$documentKind->value] = $documentKind;
        }

        return $this->backend->search(new BackendQuery($text, $limit, $countries, array_values($kinds)));
    }

    /**
     * The house numbers of the street matching the typed one, as addresses.
     *
     * @return list<Suggestion>
     */
    private function addresses(Document $street, Suggestion $streetSuggestion, string $number, SearchOptions $options): array
    {
        try {
            $streetKey = StreetKey::fromDocumentId($street->id);
        } catch (InvalidArgumentException) {
            // a street of an index built elsewhere, without house numbers
            return [];
        }

        return array_map(
            fn (HouseNumber $houseNumber): Suggestion => $this->suggestions->address($street, $streetSuggestion, $houseNumber, $options->language()),
            $this->houseNumbers->find($streetKey, $number, $options->limit),
        );
    }

    /**
     * The addresses before the other suggestions matching as many words, the number typed before
     * the numbers starting with it; a stable order otherwise (see suggest(), step 6).
     *
     * @param list<RankedSuggestion> $candidates
     *
     * @return list<RankedSuggestion>
     */
    private static function addressesFirst(array $candidates, string $houseNumber): array
    {
        $typed = strtolower($houseNumber);
        $keys = [];
        foreach ($candidates as $i => $candidate) {
            $suggestion = $candidate->suggestion;
            $tier = 2;
            if (Kind::Address === $suggestion->kind && null !== $suggestion->houseNumber) {
                $number = strtolower($suggestion->houseNumber);
                $isExact = $number === $typed || (!str_contains($typed, '/') && \in_array($typed, explode('/', $number), true));
                $tier = $isExact ? 0 : 1;
            }
            // unknown (a backend not counting the words): as few as possible, so it never jumps ahead
            $keys[] = [-($candidate->matchingWords ?? 0), $tier, $i];
        }
        sort($keys);

        return array_map(static fn (array $key): RankedSuggestion => $candidates[$key[2]], $keys);
    }

    /**
     * Whether the kind was asked for; a street is kept with the addresses, as they are typed through it.
     */
    private static function isRequested(Kind $kind, SearchOptions $options): bool
    {
        return [] === $options->kinds
            || \in_array($kind, $options->kinds, true)
            || (Kind::Street === $kind && \in_array(Kind::Address, $options->kinds, true));
    }

    /**
     * @param list<SearchHit> $hits
     */
    private function hasStreet(array $hits): bool
    {
        foreach ($hits as $hit) {
            if (DocumentKind::Street === $hit->document->kind) {
                return true;
            }
        }

        return false;
    }

    private function length(ParsedQuery $query): int
    {
        return (int) preg_match_all('/./su', $query->text.(null === $query->houseNumber ? '' : ' '.$query->houseNumber));
    }
}
