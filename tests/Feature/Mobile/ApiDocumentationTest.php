<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Http\Controllers\ApiDocumentController;
use App\Providers\ApiServiceProvider;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

beforeEach(function () {
    // The suite runs as `testing`, not `local`, so the gate would close the docs.
    config(['scramble.public' => true]);
});

test('each API publishes an OpenAPI document', function (string $api, string $title) {
    $document = $this->getJson("docs/{$api}.json")->assertOk()->json();

    expect($document['openapi'])->toStartWith('3.')
        ->and($document['info']['title'])->toBe($title)
        ->and($document['paths'])->not->toBeEmpty();
})->with([
    'mobile' => ['mobile', 'Banij Mobile API'],
    'storefront' => ['storefront', 'Banij Storefront API'],
]);

test('the mobile document declares bearer authentication and leaves login public', function () {
    $document = $this->getJson('docs/mobile.json')->json();

    expect($document['components']['securitySchemes'])->toHaveCount(1)
        ->and($document['paths']['/auth/login']['post']['security'] ?? null)->toBe([])
        ->and($document['paths']['/auth/me']['get'])->not->toHaveKey('security');
});

test('Swagger UI renders for each API', function (string $api) {
    $this->get("docs/{$api}")
        ->assertOk()
        ->assertSee("url: \"\\/docs\\/{$api}.json\"", false)
        ->assertDontSee('http://', false)
        ->assertSee('swagger-ui', false);
})->with(['mobile', 'storefront']);

test('the mobile documentation is open to anyone, and the storefront\'s only to staff, outside local development', function () {
    config(['scramble.public' => false]);

    // For the app's own developer, who has no staff login.
    $this->get('docs/mobile')->assertOk();
    $this->getJson('docs/mobile.json')->assertOk();

    $this->get('docs/storefront')->assertForbidden();
    $this->getJson('docs/storefront.json')->assertForbidden();
    $this->get('docs/storefront/scramble')->assertForbidden();
    // Scramble's own viewer builds the document on every visit: staff only.
    $this->get('docs/mobile/scramble')->assertForbidden();

    config(['scramble.public' => true]);
    $this->get('docs/storefront')->assertOk();

    config(['scramble.public' => false]);
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->actingAs(testPlatformStaff(PlatformRole::SystemAdministrator))
        ->get('docs/storefront')
        ->assertOk();
});

test('every mobile route is documented, so nothing ships invisible', function () {
    $document = $this->getJson('docs/mobile.json')->json();

    $documented = collect($document['paths'])
        ->flatMap(fn (array $operations, string $path) => collect($operations)
            ->keys()
            ->map(fn (string $method) => strtoupper($method).' '.$path))
        ->all();

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/mobile/v1/'))
        ->map(fn (RoutingRoute $route) => $route->methods()[0].' /'.substr($route->uri(), strlen('api/mobile/v1/')))
        ->values()
        ->all();

    expect(array_diff($routes, $documented))->toBe([]);
});

test('operations are filed under the module their route name gives', function (string $name, array $tags) {
    expect(ApiServiceProvider::tagFor($name))->toBe($tags);
})->with([
    ['mobile.v1.auth.login', ['Authentication']],
    ['mobile.v1.wallet.transactions.show', ['Wallet']],
    ['mobile.v1.admin.orders.index', ['Admin · Orders']],
    ['mobile.v1.supplier.listings.store', ['Supplier · Listings']],
    ['mobile.v1.wholesale.cart.items.store', ['Wholesale · Cart']],
    ['mobile.v1.wholesale.orders.index', ['Wholesale · Orders']],
    ['mobile.v1.health', ['System']],
    ['storefront.v1.products.index', ['Products']],
]);

test('the supplier dashboard documents its figures with their real types', function () {
    $schema = $this->getJson('docs/mobile.json')->json('components.schemas.SupplierDashboardResource.properties');

    expect($schema['status']['enum'])->toContain('approved', 'verification_pending')
        ->and($schema['is_operational']['type'])->toBe('boolean')
        ->and(collect($schema['snapshot']['properties'])
            ->only(['active_listings', 'pending_listings', 'active_offers', 'stock_available', 'withdrawals_pending'])
            ->map(fn (array $property) => $property['type'])
            ->unique()
            ->all())->toBe(['active_listings' => 'integer']);
});

test('the deploy builds each document once, and its address serves that file without building it', function () {
    config(['scramble.built_path' => $folder = sys_get_temp_dir().'/api-docs-'.Str::random(8)]);

    $this->artisan('api-docs:build')->assertSuccessful();

    expect(json_decode((string) file_get_contents("{$folder}/mobile.json"), true)['info']['title'])->toBe('Banij Mobile API')
        ->and(json_decode((string) file_get_contents("{$folder}/storefront.json"), true)['info']['title'])->toBe('Banij Storefront API');

    // What is served is the built file, as it is.
    file_put_contents("{$folder}/mobile.json", '{"openapi":"3.1.0","info":{"title":"Built at deploy"},"paths":{}}');

    $this->getJson('docs/mobile.json')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('info.title', 'Built at deploy');

    File::deleteDirectory($folder);

    // No file: built on the visit, as before.
    $this->getJson('docs/mobile.json')->assertOk()->assertJsonPath('info.title', 'Banij Mobile API');
});

test('the document addresses are controllers, so they survive the live route cache', function (string $api) {
    // A closure here came back from `route:cache` as the wrong one on the live site.
    $route = Route::getRoutes()->match(Request::create("docs/{$api}.json"));

    expect($route->getActionName())->toBe(ApiDocumentController::class)
        ->and($route->defaults['api'])->toBe($api);
})->with(['mobile', 'storefront']);
