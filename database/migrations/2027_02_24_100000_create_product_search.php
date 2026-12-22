<?php

use App\Domain\Catalog\Search\ProductSearchIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the product search reads (D98): the words each product is found by.
 *
 * The words are worked out from the products and can be made again at any time;
 * nothing else refers to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_search_documents', function (Blueprint $table) {
            $table->foreignId('product_id')->primary()->constrained('products')->cascadeOnDelete();
            // When what it was made from last changed: older than that, it is made again.
            $table->timestamp('source_at');
            $table->timestamp('indexed_at', 6)->index();
        });

        Schema::create('product_search_words', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('word', 64)->index();
            // The word in Latin letters, and how it sounds: the same for জুতা, juta and joota.
            $table->string('latin', 160);
            $table->string('sound', 160);
            // How much finding it says: its name more than its category.
            $table->unsignedSmallInteger('weight');
            $table->primary(['product_id', 'word']);
        });

        app(ProductSearchIndex::class)->rebuild();
    }

    public function down(): void
    {
        Schema::dropIfExists('product_search_words');
        Schema::dropIfExists('product_search_documents');
    }
};
