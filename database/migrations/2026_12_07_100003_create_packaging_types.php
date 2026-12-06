<?php

use App\Modules\Catalogue\Support\PackagingTypes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Packaging types become a list each business can edit (they were fixed: RGB, PET, Can, Other). Products keep their codes. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('packaging_types')) {
            Schema::create('packaging_types', function (Blueprint $t) {
                $t->id();
                $t->foreignId('store_id')->constrained()->cascadeOnDelete();
                $t->string('code', 30);
                $t->string('name', 60);
                $t->boolean('is_returnable')->default(false);
                $t->string('usual_unit', 50)->nullable();
                $t->boolean('is_active')->default(true);
                $t->unsignedSmallInteger('sort_order')->default(5);
                $t->timestamps();
                $t->unique(['store_id', 'code']);
            });
        }

        Schema::table('products', fn (Blueprint $t) => $t->string('packaging', 30)->default('other')->change());

        foreach (DB::table('stores')->pluck('id') as $storeId) {
            PackagingTypes::ensure((int) $storeId);

            // Any code already on products that is not in the list (should not happen) gets a type of its own.
            $known = DB::table('packaging_types')->where('store_id', $storeId)->pluck('code')->all();
            foreach (DB::table('products')->where('store_id', $storeId)->whereNotIn('packaging', $known)->distinct()->pluck('packaging') as $code) {
                DB::table('packaging_types')->insert(['store_id' => $storeId, 'code' => $code, 'name' => ucfirst($code), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('packaging_types');
    }
};
