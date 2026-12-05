<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\AddressComponent;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\AddressComponents;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\ApiCheckResult;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\AutocompletePrediction;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\AutocompleteQuery;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\DetailsQuery;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\Distance;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\DistanceMatrix;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\DistanceQuery;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\GeocodingQuery;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\Geometry;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\Location;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\LocationDefinition;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\MatrixElement;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\MatrixQuery;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\MultipleDistances;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\MultipleLocations;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\NearbySearchQuery;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\OpeningHourPeriod;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\OpeningHours;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\PhotoQuery;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\Place;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\ReverseGeocodingQuery;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\ReverseGeocodingResult;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\SearchPage;
use RoundlyConsulting\GooglePlaces\DataTransferObjects\TextSearchQuery;
use RoundlyConsulting\GooglePlaces\Enums\TravelMode;
use RoundlyConsulting\GooglePlaces\Events\PlacesRequestFailed;
use RoundlyConsulting\GooglePlaces\Events\PlacesResponseReceived;
use RoundlyConsulting\GooglePlaces\Exceptions\PlacesException;
use RoundlyConsulting\GooglePlaces\Exceptions\RateLimitExceededException;
use RoundlyConsulting\GooglePlaces\Rules\ValidCoordinates;
use RoundlyConsulting\GooglePlaces\Rules\ValidPlaceId;
use RoundlyConsulting\GooglePlaces\Support\Redactor;

/*
 * The contract fixtures the Rust twin (google-places-for-rust-laravel) copies byte-identical:
 * every request the client sends (URL, query order, headers, the exact JSON body) and how each
 * answer maps into the DTOs or an exception, the DTO mapping over loose provider input, the
 * request strings and cache keys, every exception message and classification, the redactor,
 * the validation rules and the DTOs' JSON form. Run with GOOGLE_PLACES_WRITE_CONTRACT=1 to
 * rewrite them. The API key is written as `<KEY>`.
 */

const CONTRACT_KEY = 'GoogleApiKey';

function placesContract(string $name, array $value): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;
    $actual = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

    if (getenv('GOOGLE_PLACES_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

function placesContractKeyless(string $text): string
{
    return str_replace(CONTRACT_KEY, '<KEY>', $text);
}

/**
 * A DTO (or a list of them) as the JSON `json_encode` gives it.
 */
function placesContractEncode(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR);
}

/** @return array<string, mixed> */
function placesContractError(PlacesException $exception): array
{
    return [
        'message' => placesContractKeyless($exception->getMessage()),
        'code' => $exception->getCode(),
        'google_status' => $exception->googleStatus(),
        'google_reason' => $exception->googleReason(),
        'google_error_message' => $exception->googleErrorMessage(),
        'rate_limited' => $exception->isRateLimited(),
        'denied' => $exception->isDenied(),
        'unreachable' => $exception->isUnreachable(),
        'invalid_request' => $exception->isInvalidRequest(),
    ];
}

function placesContractLocation(array $pair): Location
{
    return new Location((float) $pair[0], (float) $pair[1]);
}

function placesContractArea(?array $area): LocationDefinition
{
    return match (true) {
        $area === null => new LocationDefinition,
        isset($area['circle']) => (new LocationDefinition)->circle(placesContractLocation($area['circle']['center']), (int) $area['circle']['radius']),
        default => (new LocationDefinition)->rectangle(placesContractLocation($area['rectangle']['low']), placesContractLocation($area['rectangle']['high'])),
    };
}

/**
 * Run one scenario call through the client.
 */
function placesContractCall(array $call): mixed
{
    $places = places();

    return match ($call['kind']) {
        'details' => $places->details(new DetailsQuery(
            $call['place'],
            $call['fields'] ?? null,
            $call['language'] ?? 'en',
            $call['session_token'] ?? null,
            $call['fresh'] ?? false,
        )),
        'autocomplete' => $places->autocomplete(new AutocompleteQuery(
            $call['input'],
            $call['language'] ?? 'en',
            $call['types'] ?? [],
            placesContractArea($call['bias'] ?? null),
            placesContractArea($call['restriction'] ?? null),
            $call['regions'] ?? [],
            isset($call['origin']) ? placesContractLocation($call['origin']) : null,
            $call['session_token'] ?? null,
        ))->all(),
        'geocode' => $places->geocode(new ReverseGeocodingQuery(
            placesContractLocation($call['location']),
            $call['result_types'] ?? [],
            $call['location_types'] ?? [],
            $call['language'] ?? 'en',
            $call['fresh'] ?? false,
        ))->all(),
        'geocode_address' => $places->geocodeAddress(new GeocodingQuery(
            $call['address'],
            $call['language'] ?? 'en',
            $call['region'] ?? null,
            $call['components'] ?? [],
            $call['fresh'] ?? false,
        ))->all(),
        'text_search' => $places->textSearch(placesContractTextQuery($call))->all(),
        'text_search_all' => $places->textSearchPaginated(placesContractTextQuery($call))->all()->all(),
        'nearby_search' => $places->nearbySearch(placesContractNearbyQuery($call))->all(),
        'nearby_search_all' => $places->nearbySearchPaginated(placesContractNearbyQuery($call))->all()->all(),
        'find_place' => $places->findPlace($call['text'], isset($call['bias']) ? placesContractLocation($call['bias']) : null),
        'distance' => $places->distance(new DistanceQuery(
            placesContractLocation($call['from']),
            is_array($call['to'][0])
                ? new MultipleLocations(array_map(placesContractLocation(...), $call['to']))
                : placesContractLocation($call['to']),
            $call['mode'] ?? 'driving',
            isset($call['departure']) ? Carbon::parse($call['departure']) : null,
            $call['fresh'] ?? false,
        )),
        'matrix' => $places->computeMatrix(new MatrixQuery(
            array_map(placesContractLocation(...), $call['origins']),
            array_map(placesContractLocation(...), $call['destinations']),
            $call['mode'] ?? 'driving',
            isset($call['departure']) ? Carbon::parse($call['departure']) : null,
            $call['fresh'] ?? false,
        )),
        'photo_uri' => $places->photoUri($call['name'], $call['width'] ?? 1600, $call['height'] ?? 1600),
        'photo_contents' => base64_encode($places->photoContents($call['name'], $call['width'] ?? 1600, $call['height'] ?? 1600)),
        'check' => $places->check(),
        default => throw new RuntimeException("Unknown call [{$call['kind']}]."),
    };
}

function placesContractTextQuery(array $call): TextSearchQuery
{
    return new TextSearchQuery(
        $call['text'],
        $call['language'] ?? 'en',
        $call['region'] ?? null,
        $call['page_size'] ?? null,
        $call['included_type'] ?? null,
        $call['open_now'] ?? null,
        isset($call['min_rating']) ? (float) $call['min_rating'] : null,
        $call['price_levels'] ?? [],
        placesContractArea($call['bias'] ?? null),
        placesContractArea($call['restriction'] ?? null),
        $call['rank'] ?? null,
        $call['page_token'] ?? null,
        $call['fresh'] ?? false,
    );
}

function placesContractNearbyQuery(array $call): NearbySearchQuery
{
    return new NearbySearchQuery(
        placesContractLocation($call['location']),
        $call['radius'] ?? 5000,
        $call['included'] ?? [],
        $call['excluded'] ?? [],
        $call['max'] ?? null,
        $call['rank'] ?? null,
        $call['language'] ?? 'en',
        $call['fresh'] ?? false,
    );
}

/**
 * A recorded Places API (New) place, used by the request scenarios.
 *
 * @return array<string, mixed>
 */
function placesContractPlace(string $id = 'place-1', string $name = 'Somewhere'): array
{
    $place = placeResponse();
    $place['id'] = $id;
    $place['displayName']['text'] = $name;
    $place['primaryType'] = 'cafe';
    $place['addressComponents'] = [
        ['longText' => '12', 'shortText' => '12', 'types' => ['street_number']],
        ['longText' => 'Hlavná', 'types' => ['route']],
        ['longText' => 'Košice', 'shortText' => 'KE', 'types' => ['locality', 'political']],
        ['longText' => 'Slovakia', 'shortText' => 'SK', 'types' => ['country', 'political']],
    ];

    return $place;
}

/** @return array<string, mixed> */
function placesContractGeocodeResult(): array
{
    return [
        'formatted_address' => 'Hlavná 12, 040 01 Košice, Slovakia',
        'place_id' => 'geo-1',
        'geometry' => [
            'location' => ['lat' => 48.7208, 'lng' => 21.2575],
            'viewport' => [
                'northeast' => ['lat' => 48.73, 'lng' => 21.27],
                'southwest' => ['lat' => 48.71, 'lng' => 21.25],
            ],
        ],
        'types' => ['street_address'],
        'address_components' => [
            ['long_name' => '12', 'short_name' => '12', 'types' => ['street_number']],
            ['long_name' => 'Hlavná', 'short_name' => 'Hlavná', 'types' => ['route']],
            ['long_name' => 'Košice', 'short_name' => 'KE', 'types' => ['locality', 'political']],
            ['long_name' => '040 01', 'short_name' => '040 01', 'types' => ['postal_code']],
            ['long_name' => 'Slovakia', 'short_name' => 'SK', 'types' => ['country', 'political']],
        ],
    ];
}

/** @return array<string, array<string, mixed>> */
function placesContractScenarios(): array
{
    $route = static fn (int $origin, int $destination, int $meters, string $duration): array => [
        'originIndex' => $origin, 'destinationIndex' => $destination, 'distanceMeters' => $meters,
        'duration' => $duration, 'condition' => 'ROUTE_EXISTS',
    ];
    $recorded = static fn (string $name): mixed => json_decode((string) file_get_contents(__DIR__.'/../Fixtures/errors/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);

    return [
        'details' => [
            'call' => ['kind' => 'details', 'place' => 'place-1'],
            'responses' => [['body' => placesContractPlace()]],
        ],
        'details with a mask, a language and a session token' => [
            'call' => ['kind' => 'details', 'place' => 'ChIJ/x y', 'fields' => ['id', 'displayName', 'addressComponents'], 'language' => 'sk', 'session_token' => 'tok-1'],
            'responses' => [['body' => placesContractPlace()]],
        ],
        'details not found' => [
            'call' => ['kind' => 'details', 'place' => 'missing'],
            'responses' => [['status' => 404, 'body' => ['error' => ['code' => 404, 'message' => 'Not found', 'status' => 'NOT_FOUND']]]],
        ],
        'details denied' => [
            'call' => ['kind' => 'details', 'place' => 'place-1'],
            'responses' => [['status' => 403, 'body' => ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'The key '.CONTRACT_KEY.' is denied.']]]],
        ],
        'details server error' => [
            'call' => ['kind' => 'details', 'place' => 'place-1'],
            'responses' => [['status' => 500, 'body' => 'upstream exploded']],
        ],
        'details cached' => [
            'config' => ['cache.enabled' => true],
            'repeat' => 2,
            'call' => ['kind' => 'details', 'place' => 'place-1'],
            'responses' => [['body' => placesContractPlace()]],
        ],
        'details not found cached' => [
            'config' => ['cache.enabled' => true],
            'repeat' => 2,
            'call' => ['kind' => 'details', 'place' => 'missing'],
            'responses' => [['status' => 404, 'body' => []]],
        ],
        'details fresh writes through' => [
            'config' => ['cache.enabled' => true],
            'repeat' => 2,
            'call' => ['kind' => 'details', 'place' => 'place-1', 'fresh' => true],
            'responses' => [['body' => placesContractPlace()], ['body' => placesContractPlace('place-1', 'Renamed')]],
        ],
        'details unreachable after retries' => [
            'config' => ['http.retries' => 2],
            'call' => ['kind' => 'details', 'place' => 'place-1'],
            'responses' => ['connection', 'connection', 'connection'],
        ],
        'details retried then answered' => [
            'config' => ['http.retries' => 2],
            'call' => ['kind' => 'details', 'place' => 'place-1'],
            'responses' => ['connection', ['body' => placesContractPlace()]],
        ],
        'details from a proxied host' => [
            'config' => ['hosts.places' => 'https://proxy.test/places/v1/'],
            'call' => ['kind' => 'details', 'place' => 'place-1'],
            'responses' => [['body' => placesContractPlace()]],
        ],
        'details with a malformed photo' => [
            'call' => ['kind' => 'details', 'place' => 'place-1'],
            'responses' => [['body' => ['displayName' => ['text' => 'X'], 'photos' => [['uri' => 'no name']]]]],
        ],
        'autocomplete' => [
            'call' => [
                'kind' => 'autocomplete', 'input' => 'Café / Roma', 'language' => 'sk', 'types' => ['cafe', 'bakery'],
                'bias' => ['circle' => ['center' => [48.1486, 17.1077], 'radius' => 2000]],
                'restriction' => ['rectangle' => ['low' => [48.0, 17.0], 'high' => [48.3, 17.3]]],
                'regions' => ['sk', 'cz'], 'origin' => [48.1486, 1.0e-5], 'session_token' => 'tok-1',
            ],
            'responses' => [['body' => ['suggestions' => [
                ['placePrediction' => [
                    'placeId' => 'p1',
                    'text' => ['text' => 'Café Roma'],
                    'structuredFormat' => ['mainText' => ['text' => 'Café Roma'], 'secondaryText' => ['text' => 'Bratislava']],
                    'types' => ['cafe'],
                ]],
                ['queryPrediction' => ['text' => ['text' => 'coffee near me']]],
                'junk',
                ['placePrediction' => ['placeId' => 'p2', 'text' => ['text' => 'Plain']]],
            ]]]],
        ],
        'autocomplete plain' => [
            'call' => ['kind' => 'autocomplete', 'input' => 'x'],
            'responses' => [['body' => []]],
        ],
        'autocomplete invalid key' => [
            'call' => ['kind' => 'autocomplete', 'input' => 'x'],
            'responses' => [['status' => 400, 'body' => $recorded('places-api-key-invalid')]],
        ],
        'autocomplete too many types' => [
            'call' => ['kind' => 'autocomplete', 'input' => 'x', 'types' => ['a', 'b', 'c', 'd', 'e', 'f']],
            'responses' => [],
        ],
        'autocomplete too many regions' => [
            'call' => ['kind' => 'autocomplete', 'input' => 'x', 'regions' => array_fill(0, 16, 'sk')],
            'responses' => [],
        ],
        'reverse geocode' => [
            'call' => ['kind' => 'geocode', 'location' => [48.7208, 21.2575], 'result_types' => ['street_address', 'route'], 'location_types' => ['ROOFTOP'], 'language' => 'sk'],
            'responses' => [['body' => ['status' => 'OK', 'results' => [placesContractGeocodeResult(), 'junk']]]],
        ],
        'reverse geocode tiny coordinates' => [
            'call' => ['kind' => 'geocode', 'location' => [1.0e-5, -0.0]],
            'responses' => [['body' => ['status' => 'ZERO_RESULTS', 'results' => []]]],
        ],
        'reverse geocode denied at 200' => [
            'call' => ['kind' => 'geocode', 'location' => [1, 2]],
            'responses' => [['body' => $recorded('geocoding-request-denied')]],
        ],
        'reverse geocode over daily limit' => [
            'call' => ['kind' => 'geocode', 'location' => [1, 2]],
            'responses' => [['body' => ['status' => 'OVER_DAILY_LIMIT', 'error_message' => 'quota', 'results' => []]]],
        ],
        'reverse geocode over query limit' => [
            'call' => ['kind' => 'geocode', 'location' => [1, 2]],
            'responses' => [['status' => 429, 'body' => ['status' => 'OVER_QUERY_LIMIT']]],
        ],
        'forward geocode' => [
            'call' => ['kind' => 'geocode_address', 'address' => 'Hlavná 12, Košice & co', 'language' => 'sk', 'region' => 'sk', 'components' => ['country:SK', 'postal_code:040 01']],
            'responses' => [['body' => ['status' => 'OK', 'results' => [placesContractGeocodeResult()]]]],
        ],
        'forward geocode cached' => [
            'config' => ['cache.enabled' => true],
            'repeat' => 2,
            'call' => ['kind' => 'geocode_address', 'address' => 'Bratislava'],
            'responses' => [['body' => ['status' => 'OK', 'results' => [placesContractGeocodeResult()]]]],
        ],
        'forward geocode invalid request' => [
            'call' => ['kind' => 'geocode_address', 'address' => ''],
            'responses' => [['body' => ['status' => 'INVALID_REQUEST']]],
        ],
        'forward geocode echoes the key' => [
            'call' => ['kind' => 'geocode_address', 'address' => 'x'],
            'responses' => [['body' => ['status' => 'REQUEST_DENIED', 'error_message' => 'The provided API key '.CONTRACT_KEY.' is invalid.']]],
        ],
        'forward geocode not json' => [
            'call' => ['kind' => 'geocode_address', 'address' => 'x'],
            'responses' => [['status' => 502, 'body' => '<html>bad gateway</html>']],
        ],
        'text search' => [
            'call' => [
                'kind' => 'text_search', 'text' => 'pizza "in" Bratislava', 'language' => 'sk', 'region' => 'sk', 'page_size' => 10,
                'included_type' => 'restaurant', 'open_now' => true, 'min_rating' => 4.0, 'price_levels' => ['PRICE_LEVEL_MODERATE'],
                'bias' => ['circle' => ['center' => [48.1, 17.1], 'radius' => 500]], 'rank' => 'DISTANCE', 'page_token' => 'next-1',
            ],
            'responses' => [['body' => ['places' => [placesContractPlace(), 'junk', placesContractPlace('place-2', 'Other')]]]],
        ],
        'text search minimal' => [
            'call' => ['kind' => 'text_search', 'text' => 'x', 'min_rating' => 4.5, 'open_now' => false],
            'responses' => [['body' => []]],
        ],
        'text search cached' => [
            'config' => ['cache.enabled' => true],
            'repeat' => 2,
            'call' => ['kind' => 'text_search', 'text' => 'museums'],
            'responses' => [['body' => ['places' => [placesContractPlace()]]]],
        ],
        'text search paginated' => [
            'call' => ['kind' => 'text_search_all', 'text' => 'museums'],
            'responses' => [
                ['body' => ['places' => [placesContractPlace('a', 'Page 1')], 'nextPageToken' => 'token-2']],
                ['body' => ['places' => [placesContractPlace('b', 'Page 2')], 'nextPageToken' => 'token-3']],
                ['body' => ['places' => [placesContractPlace('c', 'Page 3')], 'nextPageToken' => '']],
            ],
        ],
        'text search paginated to the cap' => [
            'config' => ['pagination.max_pages' => 2],
            'call' => ['kind' => 'text_search_all', 'text' => 'museums'],
            'responses' => [
                ['body' => ['places' => [placesContractPlace('a', 'Page 1')], 'nextPageToken' => 'token-2']],
                ['body' => ['places' => [placesContractPlace('b', 'Page 2')], 'nextPageToken' => 'token-3']],
            ],
        ],
        'nearby search' => [
            'call' => ['kind' => 'nearby_search', 'location' => [48.1486, 17.1077], 'radius' => 1500, 'included' => ['cafe'], 'excluded' => ['bar', 'pub'], 'max' => 5, 'rank' => 'POPULARITY', 'language' => 'de'],
            'responses' => [['body' => ['places' => [placesContractPlace()]]]],
        ],
        'nearby search radius out of range' => [
            'call' => ['kind' => 'nearby_search', 'location' => [1, 2], 'radius' => 50001],
            'responses' => [],
        ],
        'nearby search paginated' => [
            'call' => ['kind' => 'nearby_search_all', 'location' => [1, 2]],
            'responses' => [['body' => ['places' => [placesContractPlace()], 'nextPageToken' => 'ignored']]],
        ],
        'find place with a bias' => [
            'call' => ['kind' => 'find_place', 'text' => 'Somewhere', 'bias' => [1, 2]],
            'responses' => [['body' => ['places' => [placesContractPlace()]]]],
        ],
        'find place without a match' => [
            'call' => ['kind' => 'find_place', 'text' => 'nothing'],
            'responses' => [['body' => []]],
        ],
        'distance' => [
            'call' => ['kind' => 'distance', 'from' => [48.1486, 17.1077], 'to' => [48.2082, 16.3738], 'mode' => 'walking'],
            'responses' => [['body' => [$route(0, 0, 79_450, '62400s')]]],
        ],
        'distance departing' => [
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [3, 4], 'mode' => 'driving', 'departure' => '2026-06-26T12:00:00+02:00'],
            'responses' => [['body' => [$route(0, 0, 10_000, '600s')]]],
        ],
        'distance transit departing' => [
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [3, 4], 'mode' => 'transit', 'departure' => '2026-06-26T10:00:00Z'],
            'responses' => [['body' => [$route(0, 0, 10_000, '3725.9s')]]],
        ],
        'distance to several destinations' => [
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [[3, 4], [5, 6]], 'mode' => 'bicycling'],
            'responses' => [['body' => [$route(0, 1, 15_000, '900s'), $route(0, 0, 10_000, '600s')]]],
        ],
        'distance without a route' => [
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [[3, 4], [5, 6]]],
            'responses' => [['body' => [$route(0, 0, 10_000, '600s'), ['originIndex' => 0, 'destinationIndex' => 1, 'condition' => 'ROUTE_NOT_FOUND']]]],
        ],
        'distance empty answer' => [
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [3, 4]],
            'responses' => [['body' => []]],
        ],
        'distance not json' => [
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [3, 4]],
            'responses' => [['body' => 'not json']],
        ],
        'distance invalid key (array-wrapped)' => [
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [3, 4]],
            'responses' => [['status' => 400, 'body' => $recorded('routes-api-key-invalid')]],
        ],
        'distance quota (array-wrapped)' => [
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [3, 4]],
            'responses' => [['status' => 429, 'body' => [['error' => ['code' => 429, 'message' => 'Quota exceeded.', 'status' => 'RESOURCE_EXHAUSTED']]]]],
        ],
        'distance cached' => [
            'config' => ['cache.enabled' => true],
            'repeat' => 2,
            'call' => ['kind' => 'distance', 'from' => [1, 2], 'to' => [3, 4]],
            'responses' => [['body' => [$route(0, 0, 1_450, '59s')]]],
        ],
        'matrix' => [
            'call' => ['kind' => 'matrix', 'origins' => [[1, 1], [2, 2]], 'destinations' => [[3, 3], [4, 4]], 'mode' => 'driving', 'departure' => '2026-06-26T10:00:00Z'],
            'responses' => [['body' => [
                $route(1, 0, 20_000, '1200s'),
                $route(0, 0, 10_000, '600s'),
                ['originIndex' => 0, 'destinationIndex' => 1, 'condition' => 'ROUTE_NOT_FOUND', 'status' => ['code' => 5]],
                $route(1, 1, 30_000, '1800s'),
            ]]],
        ],
        'matrix walking' => [
            'call' => ['kind' => 'matrix', 'origins' => [[1, 1]], 'destinations' => [[2, 2]], 'mode' => 'walking', 'departure' => '2026-06-26T10:00:00Z'],
            'responses' => [['body' => [['originIndex' => 0, 'destinationIndex' => 0, 'condition' => 7]]]],
        ],
        'matrix not json' => [
            'call' => ['kind' => 'matrix', 'origins' => [[1, 1]], 'destinations' => [[2, 2]]],
            'responses' => [['body' => 'upstream proxy says hi']],
        ],
        'matrix empty' => [
            'call' => ['kind' => 'matrix', 'origins' => [[1, 1]], 'destinations' => [[2, 2]]],
            'responses' => [['body' => []]],
        ],
        'photo uri' => [
            'call' => ['kind' => 'photo_uri', 'name' => '/places/p1/photos/abc', 'width' => 400, 'height' => 300],
            'responses' => [['body' => ['name' => 'places/p1/photos/abc/media', 'photoUri' => 'https://lh3.googleusercontent.com/key-free']]],
        ],
        'photo uri missing' => [
            'call' => ['kind' => 'photo_uri', 'name' => 'places/p1/photos/abc'],
            'responses' => [['body' => ['name' => 'x']]],
        ],
        'photo contents' => [
            'call' => ['kind' => 'photo_contents', 'name' => 'places/p1/photos/abc'],
            'responses' => [['body' => 'RAW-IMAGE-BYTES', 'type' => 'image/jpeg']],
        ],
        'photo contents not found' => [
            'call' => ['kind' => 'photo_contents', 'name' => 'places/p1/photos/missing'],
            'responses' => [['status' => 404, 'body' => ['error' => ['status' => 'NOT_FOUND']]]],
        ],
        'check healthy' => [
            'call' => ['kind' => 'check'],
            'responses' => [['body' => ['places' => []]], ['body' => []], ['body' => ['status' => 'ZERO_RESULTS', 'results' => []]]],
        ],
        'check failing' => [
            'config' => ['http.retries' => 2],
            'call' => ['kind' => 'check'],
            'responses' => [
                ['status' => 403, 'body' => ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'denied for '.CONTRACT_KEY]]],
                ['status' => 400, 'body' => $recorded('routes-api-key-invalid')],
                ['body' => $recorded('geocoding-request-denied')],
            ],
        ],
        'check empty rejection' => [
            'call' => ['kind' => 'check'],
            'responses' => [['status' => 500, 'body' => ''], ['status' => 503, 'body' => 'down'], ['body' => ['status' => 'UNKNOWN_ERROR']]],
        ],
        'missing key' => [
            'config' => ['key' => null],
            'call' => ['kind' => 'text_search', 'text' => 'x'],
            'responses' => [],
        ],
    ];
}

it('pins every request and how each answer maps', function (): void {
    $results = [];

    foreach (placesContractScenarios() as $name => $scenario) {
        $this->refreshApplication();
        config()->set('google-places.key', CONTRACT_KEY);
        config()->set('google-places.http.retries', 0);
        config()->set('google-places.http.retry_delay', 0);
        config()->set('google-places.rate_limits.places.enabled', false);
        config()->set('google-places.rate_limits.routes.enabled', false);
        config()->set('google-places.rate_limits.geocoding.enabled', false);

        foreach ($scenario['config'] ?? [] as $key => $value) {
            config()->set("google-places.{$key}", $value);
        }

        Cache::flush();
        Http::swap(new HttpFactory);

        $responses = $scenario['responses'];
        Http::fake(static function (Request $request) use (&$responses) {
            $next = array_shift($responses);

            if ($next === 'connection' || $next === null) {
                throw new ConnectionException('cURL error 7: Failed to connect for '.$request->url());
            }

            $body = $next['body'];

            return Http::response(
                is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR),
                $next['status'] ?? 200,
                ['Content-Type' => $next['type'] ?? 'application/json'],
            );
        });

        $events = [];
        Event::listen(PlacesResponseReceived::class, static function (PlacesResponseReceived $event) use (&$events): void {
            $events[] = ['event' => 'received', 'endpoint' => $event->endpoint, 'http_status' => $event->httpStatus, 'google_status' => $event->googleStatus];
        });
        Event::listen(PlacesRequestFailed::class, static function (PlacesRequestFailed $event) use (&$events): void {
            $events[] = ['event' => 'failed', 'endpoint' => $event->endpoint, 'http_status' => $event->httpStatus, 'google_status' => $event->googleStatus, 'message' => placesContractKeyless($event->message)];
        });

        $outcome = [];

        for ($run = 0; $run < ($scenario['repeat'] ?? 1); $run++) {
            try {
                $result = placesContractCall($scenario['call']);
                $outcome = ['result' => placesContractEncode($result)];
            } catch (PlacesException $exception) {
                $outcome = ['error' => placesContractError($exception)];
            } catch (ErrorException|TypeError) {
                $outcome = ['malformed' => true];
            }
        }

        $requests = array_map(static function (array $pair): array {
            /** @var Request $request */
            [$request] = $pair;
            $headers = [];

            foreach (['Accept', 'Content-Type', 'X-Goog-Api-Key', 'X-Goog-FieldMask'] as $header) {
                if ($request->hasHeader($header)) {
                    $headers[strtolower($header)] = placesContractKeyless($request->header($header)[0]);
                }
            }

            return [
                'method' => $request->method(),
                'url' => placesContractKeyless($request->url()),
                'headers' => $headers,
                'body' => $request->method() === 'GET' ? null : placesContractKeyless($request->body()),
            ];
        }, Http::recorded()->all());

        $results[] = [
            'name' => $name,
            'config' => $scenario['config'] ?? (object) [],
            'repeat' => $scenario['repeat'] ?? 1,
            'call' => $scenario['call'],
            'responses' => array_map(
                static fn (mixed $response): mixed => is_array($response) && ! is_string($response['body'])
                    ? ['body' => json_encode($response['body'], JSON_THROW_ON_ERROR)] + $response
                    : $response,
                $scenario['responses'],
            ),
            'requests' => $requests,
            'events' => $events,
        ] + $outcome;
    }

    placesContract('requests.json', $results);
});

/**
 * Map one loose provider item through a DTO factory, or note that PHP failed on it.
 */
function placesContractMap(Closure $map, string $json): array
{
    try {
        return ['input' => $json, 'output' => placesContractEncode($map(json_decode($json, true, flags: JSON_THROW_ON_ERROR)))];
    } catch (ErrorException|TypeError|ValueError) {
        return ['input' => $json, 'malformed' => true];
    }
}

it('pins the dto mapping over loose provider input', function (): void {
    $vectors = [
        'place' => [static fn (array $item): Place => Place::fromResponse($item), [
            json_encode(placesContractPlace(), JSON_THROW_ON_ERROR),
            '{"displayName":{"text":"Bare"}}',
            '{}',
            '{"id":42,"displayName":{"text":7},"formattedAddress":true,"types":"cafe","primaryType":"bar"}',
            '{"displayName":"flat","types":[1,2.5,true,false,null],"primaryType":""}',
            '{"displayName":{"text":null},"id":null,"location":null,"regularOpeningHours":null}',
            '{"location":{"latitude":"48.1","longitude":"17.1abc"}}',
            '{"location":{"latitude":1,"longitude":2},"viewport":{"high":{"latitude":3,"longitude":4}}}',
            '{"location":{"latitude":1}}',
            '{"location":"here"}',
            '{"photos":["places/x"]}',
            '{"photos":[{"name":123},{"name":"places/p/photos/a"}]}',
            '{"photos":{"first":{"name":"places/p/photos/a"}}}',
            '{"types":[["nested"]]}',
            '{"addressComponents":[{"longText":"Main"},{"shortText":"S"},{"longText":"x","shortText":null,"types":"route"}]}',
            '{"addressComponents":"none"}',
            '{"regularOpeningHours":{"openNow":"yes","periods":[{"open":{"day":"2","hour":"8","minute":5.9},"close":{"day":2,"hour":22}},{"open":{}},"junk"]}}',
            '{"regularOpeningHours":{"openNow":0,"periods":{"a":{"open":{"day":1,"hour":24,"minute":0}}}}}',
            '{"regularOpeningHours":[]}',
        ]],
        'geometry' => [static fn (array $item): Geometry => Geometry::fromResponse($item), [
            '{"location":{"lat":1,"lng":2},"viewport":{"northeast":{"lat":3,"lng":4},"southwest":{"lat":5,"lng":6}}}',
            '{"location":{"lat":"1.5","lng":"x"},"viewport":{"northeast":{"lat":3,"lng":4},"southwest":{"lat":5,"lng":6}}}',
            '{"location":{"lat":1,"lng":2}}',
            '{"location":{"lat":1,"lng":2},"viewport":{"northeast":{"lat":3},"southwest":{"lat":5,"lng":6}}}',
        ]],
        'prediction' => [static fn (array $item): AutocompletePrediction => AutocompletePrediction::fromResponse($item), [
            '{"placeId":"p1","text":{"text":"Café Roma"},"structuredFormat":{"mainText":{"text":"Café Roma"},"secondaryText":{"text":"Bratislava"}},"types":["cafe"]}',
            '{"placeId":"p2","text":{"text":"Plain"}}',
            '{}',
            '{"placeId":5,"text":"flat","structuredFormat":{"mainText":{"text":null},"secondaryText":{"text":false}},"types":"cafe"}',
            '{"text":{"text":["x"]}}',
        ]],
        'reverse_result' => [static fn (array $item): ReverseGeocodingResult => ReverseGeocodingResult::fromResponse($item), [
            json_encode(placesContractGeocodeResult(), JSON_THROW_ON_ERROR),
            '{"formatted_address":1,"place_id":true,"geometry":{"location":{"lat":1,"lng":2},"viewport":{"northeast":{"lat":3,"lng":4},"southwest":{"lat":5,"lng":6}}},"types":"route","address_components":[]}',
            '{"place_id":"x","geometry":{"location":{"lat":1,"lng":2},"viewport":{"northeast":{"lat":3,"lng":4},"southwest":{"lat":5,"lng":6}}},"types":[],"address_components":[]}',
            '{"formatted_address":"a","place_id":"x","geometry":{"location":{"lat":1,"lng":2},"viewport":{"northeast":{"lat":3,"lng":4},"southwest":{"lat":5,"lng":6}}},"types":[],"address_components":[{"long_name":"a","short_name":"b"}]}',
        ]],
        'distance' => [static fn (array $item): Distance => Distance::fromRoutesElement($item, TravelMode::Bicycling), [
            '{"distanceMeters":10000,"duration":"600s"}',
            '{"distanceMeters":1450,"duration":"59s"}',
            '{}',
            '{"distanceMeters":"999","duration":"3725.9s"}',
            '{"distanceMeters":12.7,"duration":"90061s"}',
            '{"distanceMeters":1,"duration":"604800s"}',
            '{"distanceMeters":1,"duration":"2419200s"}',
            '{"distanceMeters":1,"duration":"31536000s"}',
            '{"distanceMeters":1,"duration":"0s"}',
            '{"distanceMeters":1,"duration":"abc"}',
            '{"distanceMeters":1,"duration":"-5s"}',
            '{"distanceMeters":1,"duration":"1e3s"}',
            '{"distanceMeters":1,"duration":"86399s"}',
            '{"distanceMeters":999999999,"duration":"1s"}',
            '{"distanceMeters":-1,"duration":"61s"}',
            '{"distanceMeters":true,"duration":5}',
        ]],
        'matrix_element' => [static fn (array $item): MatrixElement => MatrixElement::fromRoutesElement($item, TravelMode::Driving), [
            '{"originIndex":1,"destinationIndex":0,"distanceMeters":20000,"duration":"1200s","condition":"ROUTE_EXISTS"}',
            '{"originIndex":0,"destinationIndex":1,"condition":"ROUTE_NOT_FOUND","status":{"code":5}}',
            '{"originIndex":"2","destinationIndex":"3"}',
            '{"condition":7,"status":{"code":"NOT_FOUND","message":"x"}}',
            '{"condition":"ROUTE_EXISTS","status":[]}',
        ]],
        'matrix' => [static fn (array $items): DistanceMatrix => DistanceMatrix::fromRoutesElements($items, 2, 2, TravelMode::Walking), [
            '[{"originIndex":1,"destinationIndex":1,"condition":"ROUTE_EXISTS","distanceMeters":4,"duration":"4s"},{"originIndex":0,"destinationIndex":1,"condition":"ROUTE_EXISTS","distanceMeters":2,"duration":"2s"},{"originIndex":1,"destinationIndex":0,"condition":"ROUTE_NOT_FOUND"},{"destinationIndex":0,"condition":"ROUTE_EXISTS","distanceMeters":1,"duration":"1s"}]',
            '[]',
            '["junk",5]',
        ]],
        'multiple_distances' => [static fn (array $items): MultipleDistances => MultipleDistances::fromRoutesElements($items, TravelMode::Transit), [
            '[{"distanceMeters":10000,"duration":"600s"},{"distanceMeters":15000,"duration":"900s"}]',
            '[]',
        ]],
        'period' => [static fn (array $item): OpeningHourPeriod => OpeningHourPeriod::fromResponse($item), [
            '{"open":{"day":2,"hour":8,"minute":5},"close":{"day":2,"hour":22,"minute":0}}',
            '{"open":{"day":0,"hour":0,"minute":0}}',
            '{"open":{"day":"6","hour":"23","minute":"59.9"},"close":"x"}',
            '{"open":{"hour":123,"minute":-1}}',
        ]],
        'hours' => [static fn (array $item): OpeningHours => OpeningHours::fromResponse($item), [
            '{}',
            '{"openNow":true,"periods":[]}',
            '{"openNow":"0"}',
            '{"openNow":"false"}',
            '{"openNow":[],"periods":"x"}',
        ]],
        'component' => [static fn (array $item): AddressComponent => AddressComponent::fromResponse($item), [
            '{"long_name":"Main Street","short_name":"Main St","types":["route"]}',
            '{"long_name":5,"short_name":null,"types":"route"}',
            '{"long_name":"a","short_name":"b"}',
        ]],
        'place_component' => [static fn (array $item): AddressComponent => AddressComponent::fromPlace($item), [
            '{"longText":"Main","shortText":"M","types":["route"]}',
            '{"longText":"Main"}',
            '{}',
            '{"longText":1.5,"shortText":false,"types":[3]}',
        ]],
    ];

    $out = [];

    foreach ($vectors as $type => [$map, $inputs]) {
        $out[$type] = array_map(static fn (string $json): array => placesContractMap($map, $json), $inputs);
    }

    placesContract('mapping.json', $out);
});

it('pins request strings, cache keys, human distances and durations', function (): void {
    $locations = [
        [48.1486, 17.1077], [0.00001, 17.0], [48.1486, -0.000012345], [-0.0, 0.0], [1.0E-9, -1.0E-9],
        [1.0, 2.0], [0.1, 0.30000000000000004], [-89.99999999999999, 179.99999999999997], [1.0E-5, 1.0E-13],
        [12345678.9, -0.5], [1.5E-7, 99.0],
    ];

    $keys = static fn (string $endpoint, array $params): string => 'google-places:'.$endpoint.':'.sha1((string) json_encode($params));
    $details = static fn (DetailsQuery $query): array => [
        'place' => $query->place,
        'fields' => $query->fieldMask() ?? (string) config('google-places.field_masks.details'),
        'request' => $query->toRequest(),
    ];

    $cacheKeys = [
        ['endpoint' => 'details', 'call' => ['place' => 'place-1'], 'key' => $keys('details', $details(new DetailsQuery('place-1')))],
        ['endpoint' => 'details', 'call' => ['place' => 'ChIJ/é', 'fields' => ['id', 'types'], 'language' => 'sk', 'session_token' => 'tok'], 'key' => $keys('details', $details(new DetailsQuery('ChIJ/é', ['id', 'types'], 'sk', 'tok')))],
        ['endpoint' => 'geocode', 'call' => ['location' => [48.1486, 1.0e-5], 'result_types' => ['route']], 'key' => $keys('geocode', (new ReverseGeocodingQuery(new Location(48.1486, 1.0e-5), ['route']))->toRequest())],
        ['endpoint' => 'geocodeAddress', 'call' => ['address' => 'Hlavná 12/A', 'region' => 'sk', 'components' => ['country:SK']], 'key' => $keys('geocodeAddress', (new GeocodingQuery('Hlavná 12/A', 'en', 'sk', ['country:SK']))->toRequest())],
        ['endpoint' => 'textSearch', 'call' => ['text' => 'pizza / "Bratislava"', 'min_rating' => 4.0, 'open_now' => true, 'bias' => ['circle' => ['center' => [48.1, 17.1], 'radius' => 500]]], 'key' => $keys('textSearch', placesContractTextQuery(['text' => 'pizza / "Bratislava"', 'min_rating' => 4.0, 'open_now' => true, 'bias' => ['circle' => ['center' => [48.1, 17.1], 'radius' => 500]]])->toBody())],
        ['endpoint' => 'nearbySearch', 'call' => ['location' => [48.1486, 17.1077], 'radius' => 1000, 'included' => ['cafe']], 'key' => $keys('nearbySearch', placesContractNearbyQuery(['location' => [48.1486, 17.1077], 'radius' => 1000, 'included' => ['cafe']])->toBody())],
        ['endpoint' => 'distance', 'call' => ['from' => [1, 2], 'to' => [[3, 4], [5.5, 6]], 'mode' => 'walking'], 'key' => $keys('distance', (new DistanceQuery(new Location(1, 2), new MultipleLocations([new Location(3, 4), new Location(5.5, 6)]), TravelMode::Walking))->toRoutesBody())],
        ['endpoint' => 'computeMatrix', 'call' => ['origins' => [[1, 1]], 'destinations' => [[2, 2]], 'departure' => '2026-06-26T10:00:00Z'], 'key' => $keys('computeMatrix', (new MatrixQuery([new Location(1, 1)], [new Location(2, 2)], TravelMode::Driving, Carbon::parse('2026-06-26T10:00:00Z')))->toRoutesBody())],
    ];

    $meters = [0, 1, 49, 50, 999, 1000, 1049, 1050, 1450, 10000, 15050, 123456, 999999999, -1, -1450, PHP_INT_MAX];
    $seconds = [0, 1, 59, 60, 61, 600, 3599, 3600, 3725, 86399, 86400, 90061, 604799, 604800, 2419199, 2419200, 2678400, 29030400, 31536000, 63072000, 1000000000, -5, -3725];

    placesContract('strings.json', [
        'locations' => array_map(static fn (array $pair): array => [
            'latitude' => $pair[0],
            'longitude' => $pair[1],
            'request' => (new Location($pair[0], $pair[1]))->toRequest(),
        ], $locations),
        'cache_keys' => $cacheKeys,
        'photo_urls' => [
            ['name' => 'places/p1/photos/abc', 'width' => 800, 'height' => 600, 'url' => placesContractKeyless(places()->photoUrl('places/p1/photos/abc', 800, 600))],
            ['name' => '/places/p 1/photos/ä', 'width' => 1600, 'height' => 1600, 'url' => placesContractKeyless(places()->photoUrl('/places/p 1/photos/ä'))],
        ],
        'meters' => array_map(static fn (int $value): array => ['meters' => $value, 'human' => Distance::metersToHuman($value)], $meters),
        'durations' => array_map(static fn (int $value): array => [
            'seconds' => $value,
            'human' => Distance::fromRoutesElement(['distanceMeters' => 0, 'duration' => $value.'s'])->humanReadableDuration,
        ], $seconds),
        'travel_modes' => array_map(static fn (TravelMode $mode): array => ['value' => $mode->value, 'routes' => $mode->routesValue(), 'label' => $mode->label()], TravelMode::cases()),
    ]);
});

it('pins every exception message, its classification and the redactor', function (): void {
    config()->set('google-places.key', CONTRACT_KEY);

    $bodies = [
        ['status' => 403, 'body' => '{"error":{"status":"PERMISSION_DENIED","message":"denied"}}'],
        ['status' => 200, 'body' => '{"status":"OVER_QUERY_LIMIT","error_message":"slow down"}'],
        ['status' => 400, 'body' => '{"error":{"status":"INVALID_ARGUMENT"}}'],
        ['status' => 200, 'body' => '{"status":"INVALID_REQUEST"}'],
        ['status' => 200, 'body' => '{"status":"REQUEST_DENIED"}'],
        ['status' => 400, 'body' => (string) file_get_contents(__DIR__.'/../Fixtures/errors/places-api-key-invalid.json')],
        ['status' => 403, 'body' => (string) file_get_contents(__DIR__.'/../Fixtures/errors/places-unregistered-caller.json')],
        ['status' => 400, 'body' => (string) file_get_contents(__DIR__.'/../Fixtures/errors/routes-api-key-invalid.json')],
        ['status' => 200, 'body' => (string) file_get_contents(__DIR__.'/../Fixtures/errors/geocoding-request-denied.json')],
        ['status' => 429, 'body' => '[{"error":{"code":429,"message":"Quota exceeded.","status":"RESOURCE_EXHAUSTED"}}]'],
        ['status' => 403, 'body' => '{"error":{"status":"PERMISSION_DENIED","details":[{"@type":"type.googleapis.com/google.rpc.ErrorInfo","reason":"BILLING_DISABLED"}]}}'],
        ['status' => 400, 'body' => '{"error":{"status":"INVALID_ARGUMENT","details":[{"@type":"type.googleapis.com/google.rpc.BadRequest"},{"@type":"x.ErrorInfo","reason":5},{"@type":"google.rpc.ErrorInfo","reason":"API_KEY_EXPIRED"}]}}'],
        ['status' => 400, 'body' => '{"error":{"status":"INVALID_ARGUMENT","details":"none"}}'],
        ['status' => 500, 'body' => 'plain text '.CONTRACT_KEY],
        ['status' => 500, 'body' => '[]'],
        ['status' => 500, 'body' => '["x"]'],
        ['status' => 500, 'body' => '[{"error":"flat"}]'],
        ['status' => 500, 'body' => '{"error":{"status":5,"message":["x"]},"status":"OK","error_message":"top"}'],
        ['status' => 500, 'body' => '{"status":"OK","error_message":"top level"}'],
        ['status' => 200, 'body' => '"just a string"'],
        ['status' => 200, 'body' => '{"error":{"message":"key='.CONTRACT_KEY.'&x=1"}}'],
    ];

    $classified = array_map(static fn (array $response): array => [
        'status' => $response['status'],
        'body' => placesContractKeyless($response['body']),
        'error' => placesContractError(PlacesException::fromResponse(new Response(new GuzzleHttp\Psr7\Response(
            $response['status'],
            ['Content-Type' => 'application/json'],
            $response['body'],
        )))),
    ], $bodies);

    $redactions = [
        ['text' => 'raw AIza/Secret+Key=99, encoded '.rawurlencode('AIza/Secret+Key=99').' and '.urlencode('AIza/Secret+Key=99'), 'key' => 'AIza/Secret+Key=99'],
        ['text' => 'GET https://x.test/a?key=OtherKey12345&address=Main+St&token=tok_abcdefgh9&signature=s', 'key' => 'unused-key'],
        ['text' => 'for https://maps.test/geocode/json?key=GoogleApiKey&address=x', 'key' => null],
        ['text' => 'for https://maps.test/geocode/json?key=********iKey&address=x', 'key' => null],
        ['text' => 'a  b   c', 'key' => ''],
        ['text' => 'a  b   c', 'key' => '  '],
        ['text' => '?KEY=AbCdEfGhIjK&ApiKey=12345678901&API_KEY=x%20yz%2Fabcdef&access_token=tok"quoted&client_secret=sec<ret>', 'key' => null],
        ['text' => 'https://a.test/?q=1&apikey=%41%42cdefghij%2B#frag&key=k', 'key' => null],
        ['text' => 'nothing to hide', 'key' => 'GoogleApiKey'],
        ['text' => 'x?token=abc def', 'key' => null],
    ];

    placesContract('errors.json', [
        'messages' => [
            'missing_api_key' => PlacesException::missingApiKey()->getMessage(),
            'connection_failed' => PlacesException::connectionFailed(new ConnectionException('cURL error 28: timed out for https://maps.test/geocode/json?key='.CONTRACT_KEY))->getMessage(),
            'too_many_primary_types' => PlacesException::tooManyPrimaryTypes()->getMessage(),
            'too_many_region_codes' => PlacesException::tooManyRegionCodes()->getMessage(),
            'invalid_radius' => PlacesException::invalidRadius(0, 50000)->getMessage(),
            'session_finished' => PlacesException::sessionFinished()->getMessage(),
            'route_not_found' => PlacesException::routeNotFound(0, 1, 'ROUTE_NOT_FOUND')->getMessage(),
            'route_not_found_unknown' => PlacesException::routeNotFound(0, 0, null)->getMessage(),
            'rate_limit_exceeded' => placesContractError(RateLimitExceededException::for('geocoding', 3)),
        ],
        'responses' => $classified,
        'redactions' => array_map(static fn (array $vector): array => $vector + [
            'redacted' => placesContractKeyless(Redactor::redact($vector['text'], $vector['key'])),
        ], $redactions),
        'masks' => array_map(static fn (string $secret): array => ['secret' => $secret, 'mask' => Redactor::mask($secret)], [
            str_repeat('s', 13).'1234', '123456789', '12345678', '', 'a', 'ééééé', 'abcdefghij€',
        ]),
    ]);
});

it('pins the validation rules', function (): void {
    $rule = static function (object $rule, mixed $value): array {
        $errors = [];
        $rule->validate('point', $value, static function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        return $errors;
    };

    $coordinates = [
        '[48.1, 17.1]', '{"lat":48.1,"lng":17.1}', '{"latitude":-89.9,"longitude":179.9}', '"48.1,17.1"', '[90,-180]',
        '[91,17]', '[45,181]', '[91,181]', 'null', '"nope"', '48.1', '["a","b"]', '" 48.1 , 17.1 "', '"48.1,17.1,5"',
        '{"lat":"1e1","lng":"0x1A"}', '{"0":1,"1":2}', '{"lat":1,"longitude":2}', '{"lat":null,"latitude":5,"lng":1}',
        '[true,1]', '["1.5","-2.5"]', '[]', '{}', '"1,"', '",1"', '{"lat":-90.0000001,"lng":0}', '[" 1","2 "]',
    ];
    $placeIds = [
        '"ChIJN1t_tDeuEmsRUsoyG83frY4"', '"abcde"', '"abcdef"', '"has space"', '"a+b/c=d"', '""', '5', 'null', '["ChIJN1t_tDeuEmsRUsoyG83frY4"]',
        json_encode(str_repeat('a', 512)), json_encode(str_repeat('a', 513)), '"abcdef\n"', '"ÄbcdefÖ"',
    ];

    placesContract('rules.json', [
        'coordinates' => array_map(static fn (string $json): array => ['value' => $json, 'errors' => $rule(new ValidCoordinates, json_decode($json, true))], $coordinates),
        'place_ids' => array_map(static fn (string $json): array => ['value' => $json, 'errors' => $rule(new ValidPlaceId, json_decode($json, true))], $placeIds),
    ]);
});

it('pins the json form of every result dto', function (): void {
    $place = Place::fromResponse(placesContractPlace());
    $components = new AddressComponents($place->addressComponents);

    placesContract('wire.json', [
        'place' => placesContractEncode($place),
        'bare_place' => placesContractEncode(new Place('Bare')),
        'reverse_result' => placesContractEncode(ReverseGeocodingResult::fromResponse(placesContractGeocodeResult())),
        'prediction' => placesContractEncode(AutocompletePrediction::fromResponse(['placeId' => 'p1', 'text' => ['text' => 'Café / Roma']])),
        'distance' => placesContractEncode(Distance::fromRoutesElement(['distanceMeters' => 1450, 'duration' => '3725s'], TravelMode::Walking)),
        'multiple_distances' => placesContractEncode(MultipleDistances::fromRoutesElements([['distanceMeters' => 1, 'duration' => '1s']], TravelMode::Transit)),
        'matrix' => placesContractEncode(DistanceMatrix::fromRoutesElements([
            ['originIndex' => 0, 'destinationIndex' => 0, 'distanceMeters' => 1, 'duration' => '1s', 'condition' => 'ROUTE_EXISTS'],
            ['originIndex' => 0, 'destinationIndex' => 1, 'condition' => 'ROUTE_NOT_FOUND', 'status' => ['code' => 5]],
        ], 1, 2, TravelMode::Driving)),
        'search_page' => placesContractEncode(new SearchPage([new Place('A')], 'token')),
        'check_result' => placesContractEncode(new ApiCheckResult('Routes API', false, '400 INVALID_ARGUMENT')),
        'photo_query' => placesContractEncode(new PhotoQuery('places/p/photos/a', 400, 300, contents: false)),
        'components' => [
            'street_number' => $components->streetNumber(),
            'street' => $components->street(),
            'city' => $components->city(),
            'postal_code' => $components->postalCode(),
            'state' => $components->state(),
            'country' => $components->country(),
            'country_code' => $components->countryCode(),
            'has_route' => $components->has('route'),
            'has_postal_town' => $components->has('postal_town'),
        ],
        'helpers' => [
            'is_open_now' => $place->isOpenNow(),
            'primary_type' => $place->primaryType(),
            'primary_type_fallback' => Place::fromResponse(['types' => ['museum', 'park']])->primaryType(),
            'primary_type_none' => Place::fromResponse([])->primaryType(),
            'monday' => placesContractEncode($place->openingHoursFor(1)),
            'sunday' => placesContractEncode($place->openingHoursFor(0)),
            'coordinates' => placesContractEncode($place->coordinates()),
        ],
    ]);
});
