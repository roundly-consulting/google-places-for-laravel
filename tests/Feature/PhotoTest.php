<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RoundlyConsulting\GooglePlaces\Events\PlacesRequestFailed;
use RoundlyConsulting\GooglePlaces\Events\PlacesResponseReceived;
use RoundlyConsulting\GooglePlaces\Exceptions\PlacesException;
use RoundlyConsulting\GooglePlaces\Facades\GooglePlaces;
use RoundlyConsulting\GooglePlaces\Support\PendingPhoto;

beforeEach(fn () => Http::preventStrayRequests());

function fakePhotoEndpoint(): void
{
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'skipHttpRedirect=true')) {
            return Http::response(['photoUri' => 'https://lh3.googleusercontent.com/key-free', 'name' => 'x']);
        }

        return Http::response('RAW-IMAGE-BYTES', 200, ['Content-Type' => 'image/jpeg']);
    });
}

it('returns a pending photo from the facade', function () {
    expect(GooglePlaces::photo('places/p1/photos/abc'))->toBeInstanceOf(PendingPhoto::class);
});

it('resolves a key-free media url with header auth', function () {
    fakePhotoEndpoint();

    $url = GooglePlaces::photo('places/p1/photos/abc', 400, 300)->url();

    expect($url)->toBe('https://lh3.googleusercontent.com/key-free');

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Goog-Api-Key', 'GoogleApiKey')
        && str_contains($request->url(), 'maxWidthPx=400')
        && str_contains($request->url(), 'skipHttpRedirect=true')
        && ! str_contains($request->url(), 'key=GoogleApiKey'));
});

it('fetches the raw photo bytes', function () {
    fakePhotoEndpoint();

    expect(GooglePlaces::photo('places/p1/photos/abc')->contents())->toBe('RAW-IMAGE-BYTES');
});

it('saves the photo to a storage disk', function () {
    fakePhotoEndpoint();

    Storage::fake('photos');

    $path = GooglePlaces::photo('places/p1/photos/abc')->save('photos', 'places/p1.jpg');

    expect($path)->toBe('places/p1.jpg');

    Storage::disk('photos')->assertExists('places/p1.jpg');
    expect(Storage::disk('photos')->get('places/p1.jpg'))->toBe('RAW-IMAGE-BYTES');
});

it('throws a missing-key exception when no key is configured', function () {
    config()->set('google-places.key', null);

    GooglePlaces::photo('places/p1/photos/abc')->contents();
})->throws(PlacesException::class, 'API key is missing');

it('throws when the media endpoint fails', function () {
    Http::fake([
        'places.googleapis.com/v1/*' => Http::response(['error' => ['status' => 'NOT_FOUND']], 404),
    ]);

    GooglePlaces::photo('places/p1/photos/missing')->contents();
})->throws(PlacesException::class);

it('throws when resolving the url fails', function () {
    Http::fake([
        'places.googleapis.com/v1/*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403),
    ]);

    GooglePlaces::photo('places/p1/photos/x')->url();
})->throws(PlacesException::class);

it('throws when the media endpoint is unreachable', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    GooglePlaces::photo('places/p1/photos/x')->contents();
})->throws(PlacesException::class);

it('reports photo requests through the client lifecycle events', function () {
    fakePhotoEndpoint();
    Event::fake([PlacesResponseReceived::class, PlacesRequestFailed::class]);

    GooglePlaces::photo('places/p1/photos/abc')->contents();
    GooglePlaces::photo('places/p1/photos/abc')->url();

    Event::assertDispatched(PlacesResponseReceived::class, fn (PlacesResponseReceived $event): bool => $event->endpoint === 'photoContents');
    Event::assertDispatched(PlacesResponseReceived::class, fn (PlacesResponseReceived $event): bool => $event->endpoint === 'photoUri');
});

it('reports a failed photo request', function () {
    Http::fake(['places.googleapis.com/v1/*' => Http::response(['error' => ['status' => 'NOT_FOUND']], 404)]);
    Event::fake([PlacesRequestFailed::class]);

    expect(fn () => GooglePlaces::photoContents('places/p1/photos/missing'))->toThrow(PlacesException::class);

    Event::assertDispatched(PlacesRequestFailed::class, fn (PlacesRequestFailed $event): bool => $event->endpoint === 'photoContents'
        && $event->httpStatus === 404);
});

it('follows the photo redirect without sending the api key to the image host', function () {
    Http::fake(function (Request $request) {
        if (str_starts_with($request->url(), 'https://places.googleapis.com/')) {
            return Http::response('', 302, ['Location' => 'https://lh3.googleusercontent.com/p/abc']);
        }

        return Http::response('RAW-IMAGE-BYTES', 200, ['Content-Type' => 'image/jpeg']);
    });

    expect(GooglePlaces::photoContents('places/p1/photos/abc'))->toBe('RAW-IMAGE-BYTES');

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://lh3.googleusercontent.com/p/abc')
        && ! $request->hasHeader('X-Goog-Api-Key'));
    Http::assertSentCount(2);
});

it('refuses a photo name that walks out of the photo path', function () {
    Http::fake();

    expect(fn () => GooglePlaces::photoContents('places/p1/photos/../../../x'))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});
