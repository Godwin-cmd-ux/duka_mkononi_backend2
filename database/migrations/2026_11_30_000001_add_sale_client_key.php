<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales') || Schema::hasColumn('sales', 'client_sale_key')) {
            return;
        }

        Schema::table('sales', function (Blueprint $table) {
            $table->string('client_sale_key', 80)->nullable();
        });

        $seenKeys = [];
        DB::table('sales')
            ->select(['id', 'seller_id', 'notes'])
            ->orderBy('id')
            ->chunkById(500, function ($sales) use (&$seenKeys) {
                foreach ($sales as $sale) {
                    if (preg_match('/^ai_dup_([^|\s]+)/', (string) $sale->notes, $matches) !== 1) {
                        continue;
                    }

                    $key = substr($matches[1], 0, 80);
                    $identity = $sale->seller_id . ':' . $key;
                    if (isset($seenKeys[$identity])) {
                        continue;
                    }
                    $seenKeys[$identity] = true;

                    DB::table('sales')->where('id', $sale->id)->update([
                        'client_sale_key' => $key,
                    ]);
                }
            });

        Schema::table('sales', function (Blueprint $table) {
            $table->unique(['seller_id', 'client_sale_key'], 'sales_seller_client_sale_key_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('sales') || ! Schema::hasColumn('sales', 'client_sale_key')) {
            return;
        }

        Schema::table('sales', function (Blueprint $table) {
            $table->dropUnique('sales_seller_client_sale_key_unique');
            $table->dropColumn('client_sale_key');
        });
    }
};
