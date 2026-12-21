<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Support\ContentNumbers;
use Illuminate\Support\Facades\DB;

/*
 * Several people publishing content for one product at the same moment (D92): no
 * number is given twice and none is skipped, proved with real processes, each on
 * a connection of its own, as the stock and wallet races are.
 */

beforeEach(function () {
    config()->set('database.connections.content_race', config('database.connections.pgsql'));
    config()->set('database.default', 'content_race');

    $this->category = Category::create(['name' => 'Race '.uniqid()]);
    $this->product = Product::create(['name' => 'Race film', 'sku' => 'FW-FILM-'.strtoupper(uniqid()), 'category_id' => $this->category->id]);
    DB::statement('CREATE TABLE IF NOT EXISTS content_race_given (serial int)');
});

afterEach(function () {
    DB::statement('DROP TABLE IF EXISTS content_race_given');
    DB::table('products')->where('id', $this->product->id)->delete();
    DB::table('categories')->where('id', $this->category->id)->delete();
});

it('gives every number once to eight at the same time', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs pcntl.');
    }

    $product = $this->product->id;
    DB::purge('content_race');
    $start = microtime(true) + 0.4;
    $children = [];

    foreach (range(1, 8) as $_) {
        $child = pcntl_fork();

        if ($child === 0) {
            try {
                time_sleep_until($start);

                foreach (range(1, 5) as $__) {
                    DB::transaction(function () use ($product) {
                        $serials = app(ContentNumbers::class)->next($product, ContentType::ProductVideo, 3);
                        usleep(2000);
                        DB::table('content_race_given')->insert(array_map(fn (int $serial) => ['serial' => $serial], $serials));
                    });
                }
            } finally {
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        $children[] = $child;
    }

    foreach ($children as $child) {
        pcntl_waitpid($child, $status);
    }

    expect(DB::table('content_race_given')->orderBy('serial')->pluck('serial')->all())->toBe(range(1, 120))
        ->and(app(ContentNumbers::class)->last($product))->toBe(['product_video' => 120]);
});
