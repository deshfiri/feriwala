<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A partner arranges their storefront's home page (D52): which product and
 * category sections it shows, in what order, under what title, how many, and
 * which products or categories they picked by hand; and the labels they put
 * on products (built-in ones and their own, with their own colours).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_home_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->string('key', 30);
            $table->string('title', 80)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->unsignedSmallInteger('item_limit')->default(12);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['website_id', 'key']);
        });

        Schema::create('website_home_section_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_home_section_id')->constrained('website_home_sections')->cascadeOnDelete();
            $table->foreignId('website_product_id')->nullable()->constrained('website_products')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['website_home_section_id', 'website_product_id']);
            $table->unique(['website_home_section_id', 'category_id']);
        });

        Schema::create('website_labels', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            // A built-in label's key; null for one the partner made.
            $table->string('key', 30)->nullable();
            $table->string('name', 40);
            $table->char('background', 7);
            $table->char('color', 7);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['website_id', 'key']);
        });

        Schema::create('website_product_label', function (Blueprint $table) {
            $table->foreignId('website_product_id')->constrained('website_products')->cascadeOnDelete();
            $table->foreignId('website_label_id')->constrained('website_labels')->cascadeOnDelete();

            $table->primary(['website_product_id', 'website_label_id']);
            $table->index('website_label_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_product_label');
        Schema::dropIfExists('website_labels');
        Schema::dropIfExists('website_home_section_items');
        Schema::dropIfExists('website_home_sections');
    }
};
