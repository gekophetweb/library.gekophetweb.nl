<?php

use App\Models\Artist;
use App\Models\Category;
use App\Models\CollectionObject;
use App\Models\Genre;
use App\Models\Language;
use App\Models\Platform;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\SsoProvider;
use App\Services\Auth\SsoDriverFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Two\User;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => Http::preventStrayRequests())
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Series API fixtures
|--------------------------------------------------------------------------
|
| Real responses recorded once from NDL Search, Open Library and Wikidata
| (2026-11-09) and replayed here — the test suite makes no live calls.
|
*/

function seriesFixture(string $name): string
{
    return file_get_contents(__DIR__.'/Fixtures/series/'.$name);
}

/**
 * Http::fake() stacks: the router from fakeSeriesApis() would still answer first. Call
 * this before a test-specific Http::fake() to start from a clean client.
 */
function withoutSeriesFixtures(): void
{
    Http::swap(new Factory(app('events')));
    Http::preventStrayRequests();
}

function emptyNdlResponse(): string
{
    return <<<'XML'
        <rss xmlns:openSearch="http://a9.com/-/spec/opensearchrss/1.0/" version="2.0">
          <channel><openSearch:totalResults>0</openSearch:totalResults></channel>
        </rss>
        XML;
}

/**
 * Routes NDL / Open Library / Wikidata requests to the recorded fixtures. Unknown ISBNs
 * get an empty NDL result, a 404 from Open Library and no Wikidata bindings.
 */
function fakeSeriesApis(): void
{
    Http::fake(function (Request $request) {
        $url = $request->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if (str_contains($url, 'ndlsearch.ndl.go.jp')) {
            if (isset($query['isbn'])) {
                $file = __DIR__."/Fixtures/series/ndl-isbn-{$query['isbn']}.xml";

                return Factory::response(is_file($file) ? file_get_contents($file) : emptyNdlResponse());
            }

            return Factory::response(($query['title'] ?? null) === 'ベルセルク'
                ? seriesFixture('ndl-volumes-berserk.xml')
                : emptyNdlResponse());
        }

        if (str_contains($url, 'openlibrary.org/isbn/')) {
            $isbn = basename((string) parse_url($url, PHP_URL_PATH), '.json');
            $file = __DIR__."/Fixtures/series/openlibrary-isbn-{$isbn}.json";

            return is_file($file)
                ? Factory::response(file_get_contents($file))
                : Factory::response(['error' => 'notfound'], 404);
        }

        if (str_contains($url, 'query.wikidata.org')) {
            $sparql = $query['query'] ?? '';

            return Factory::response(match (true) {
                str_contains($sparql, 'wdt:P648 "OL24593432W"') => seriesFixture('wikidata-book-OL24593432W.json'),
                str_contains($sparql, 'ps:P179 wd:Q131612237') => seriesFixture('wikidata-volumes-Q131612237.json'),
                default => json_encode(['head' => ['vars' => []], 'results' => ['bindings' => []]]),
            });
        }

        // Hand-written fixtures (tests/Fixtures/series/README.md).
        if (str_contains($url, 'googleapis.com/books/v1/volumes')) {
            $isbn = str_replace('isbn:', '', $query['q'] ?? '');
            $file = __DIR__."/Fixtures/series/googlebooks-isbn-{$isbn}.json";

            return Factory::response(is_file($file) ? file_get_contents($file) : ['kind' => 'books#volumes', 'totalItems' => 0]);
        }

        if (str_contains($url, 'googleapis.com/books/v1/series/membership/get')) {
            $page = ($query['page_token'] ?? null) === 'page2' ? 'page2' : 'page1';
            $file = __DIR__."/Fixtures/series/googlebooks-membership-{$query['series_id']}-{$page}.json";

            return Factory::response(is_file($file) ? file_get_contents($file) : ['kind' => 'books#series#membership']);
        }

        if (str_contains($url, 'googleapis.com/books/v1/series/get')) {
            $file = __DIR__."/Fixtures/series/googlebooks-series-{$query['series_id']}.json";

            return Factory::response(is_file($file) ? file_get_contents($file) : ['kind' => 'books#series']);
        }

        if (str_contains($url, 'api.hardcover.app')) {
            $variables = $request['variables'] ?? [];
            $file = isset($variables['isbn'])
                ? __DIR__."/Fixtures/series/hardcover-isbn-{$variables['isbn']}.json"
                : __DIR__.'/Fixtures/series/hardcover-volumes-'.($variables['id'] ?? '').'.json';

            return Factory::response(is_file($file) ? file_get_contents($file) : ['data' => ['editions' => [], 'series_by_pk' => null]]);
        }

        return Factory::response('Unexpected request: '.$url, 500);
    });
}

/*
|--------------------------------------------------------------------------
| SSO
|--------------------------------------------------------------------------
|
| Swaps the SSO driver factory for one whose provider "redirects" to a fake identity
| provider and returns $user from the callback, so no OAuth round trip is needed.
|
*/

function fakeSsoUser(string $id, ?string $email, array $raw = [], string $name = 'Sso Person'): User
{
    return (new User)
        ->setRaw($raw + ['sub' => $id, 'email' => $email])
        ->map(['id' => $id, 'email' => $email, 'name' => $name, 'nickname' => null]);
}

function fakeSso(User $user): void
{
    app()->instance(SsoDriverFactory::class, new class($user) implements SsoDriverFactory
    {
        public function __construct(private User $user) {}

        public function for(SsoProvider $provider): Provider
        {
            return new class($this->user) implements Provider
            {
                public function __construct(private User $user) {}

                public function redirect()
                {
                    return redirect()->away('https://idp.test/authorize');
                }

                public function user()
                {
                    return $this->user;
                }
            };
        }
    });
}

/*
|--------------------------------------------------------------------------
| Library export / import
|--------------------------------------------------------------------------
|
| A small library with one of everything an export carries: a manga in a series (with a
| volume list), a wished-for CD with an artist, and a game on a platform. Needs
| CatalogueSeeder.
|
*/

/** @return array{manga: CollectionObject, cd: CollectionObject, game: CollectionObject, series: Series} */
function libraryWithEverything(\App\Models\User $user): array
{
    $category = fn (string $slug) => Category::query()->where('slug', $slug)->sole();
    $ja = Language::query()->where('code', 'ja')->sole();

    $series = Series::factory()->for($user)->create([
        'name' => 'ベルセルク', 'name_romanized' => 'Berserk', 'name_english' => null,
        'external_source' => 'ndl', 'external_id' => 'berserk-1',
    ]);
    $series->volumes()->create(['volume_number' => '3', 'volume_sort' => 3, 'edition' => '', 'title' => 'ベルセルク 3', 'isbns' => ['9784000000001'], 'release_date' => '1990-12']);

    $manga = CollectionObject::factory()->for($user)->create([
        'category_id' => $category('books')->id,
        'sub_category_id' => $category('manga')->id,
        'barcode' => '9784000000001',
        'name' => 'ベルセルク 3', 'name_romanized' => 'Berserk 3', 'name_english' => 'Berserk 3',
        'publisher_id' => Publisher::factory()->create(['name' => '白泉社', 'name_romanized' => 'Hakusensha'])->id,
        'release_date' => '1990-12-01',
        'serie_id' => $series->id,
    ]);
    $manga->languages()->attach($ja);
    $manga->genres()->attach(Genre::factory()->create(['category_id' => $category('books')->id, 'name' => 'Seinen']));
    $author = Artist::factory()->create(['name' => '三浦建太郎', 'name_romanized' => 'Kentaro Miura']);
    $author->languages()->attach($ja);
    $manga->bookDetail()->create(['artist_id' => $author->id, 'volume' => '3', 'volume_sort' => 3, 'volume_manual' => true]);

    $music = $category('music');
    $cd = CollectionObject::factory()->for($user)->wishlisted()->create([
        'category_id' => $music->id,
        'sub_category_id' => Category::query()->where('parent_id', $music->id)->where('slug', 'cd')->sole()->id,
        'barcode' => '4988000000002', 'name' => 'Album', 'name_romanized' => 'Album', 'publisher_id' => null, 'release_date' => null,
    ]);
    $cd->languages()->attach($ja);
    $cd->musicDetail()->create(['artist_id' => Artist::factory()->create(['name' => 'Band', 'name_romanized' => 'Band'])->id]);

    $game = CollectionObject::factory()->for($user)->create([
        'category_id' => $category('games')->id, 'sub_category_id' => null,
        'barcode' => null, 'name' => 'Game', 'name_romanized' => 'Game', 'publisher_id' => null,
    ]);
    $game->languages()->attach(Language::query()->where('code', 'en')->sole());
    $game->gameDetail()->create(['platform_id' => Platform::query()->firstOrCreate(['name' => 'Switch'])->id]);

    return compact('manga', 'cd', 'game', 'series');
}
