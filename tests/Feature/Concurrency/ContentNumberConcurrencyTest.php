<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Support\ContentNumbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

it('leaves no gap and no number twice when some delete while others publish', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs pcntl.');
    }

    $product = $this->product->id;
    $publish = function (int $count) use ($product): void {
        DB::transaction(function () use ($product, $count): void {
            $release = DB::table('content_releases')->insertGetId(['public_id' => (string) Str::ulid(), 'product_id' => $product, 'status' => 'unpublished', 'source' => 'upload', 'published_at' => now()]);
            foreach (app(ContentNumbers::class)->next($product, ContentType::GeneralText, $count) as $serial) {
                DB::table('content_items')->insert(['public_id' => (string) Str::ulid(), 'product_id' => $product, 'content_release_id' => $release, 'type' => 'general_text', 'status' => 'unpublished', 'body' => 'x', 'serial' => $serial]);
            }
        });
    };
    $publish(24);

    DB::purge('content_race');
    $start = microtime(true) + 0.4;
    $children = [];

    foreach (range(1, 8) as $worker) {
        $child = pcntl_fork();

        if ($child === 0) {
            try {
                time_sleep_until($start);

                foreach (range(1, 4) as $_) {
                    if ($worker % 2 === 0) {
                        $publish(2);

                        continue;
                    }

                    DB::transaction(function () use ($product): void {
                        app(ContentNumbers::class)->hold([$product]);
                        $gone = DB::table('content_items')->where('product_id', $product)->whereNull('deleted_at')->inRandomOrder()->value('id');
                        DB::table('content_items')->where('id', $gone)->update(['deleted_at' => now()]);
                        usleep(1000);
                        app(ContentNumbers::class)->close($product, ['general_text']);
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

    // 24, and 32 published, and 16 deleted.
    expect(DB::table('content_items')->where('product_id', $product)->whereNull('deleted_at')->orderBy('serial')->pluck('serial')->all())->toBe(range(1, 40))
        ->and(app(ContentNumbers::class)->last($product))->toBe(['general_text' => 40]);
});
