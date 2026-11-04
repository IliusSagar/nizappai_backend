<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Make ecommerce_connection_id nullable in ecommerce_products
        if (Schema::hasTable('ecommerce_products') && Schema::hasColumn('ecommerce_products', 'ecommerce_connection_id')) {
            try {
                Schema::table('ecommerce_products', function (Blueprint $table) {
                    $table->unsignedBigInteger('ecommerce_connection_id')->nullable()->change();
                });
            } catch (\Throwable $e) {
                // If using doctrine/dbal or raw SQL fallback
                try {
                    DB::statement('ALTER TABLE ecommerce_products MODIFY ecommerce_connection_id BIGINT UNSIGNED NULL');
                } catch (\Throwable $ex) {}
            }
        }

        // 2. Make ecommerce_connection_id and customer_email nullable in ecommerce_orders
        if (Schema::hasTable('ecommerce_orders')) {
            if (Schema::hasColumn('ecommerce_orders', 'ecommerce_connection_id')) {
                try {
                    Schema::table('ecommerce_orders', function (Blueprint $table) {
                        $table->unsignedBigInteger('ecommerce_connection_id')->nullable()->change();
                    });
                } catch (\Throwable $e) {
                    try {
                        DB::statement('ALTER TABLE ecommerce_orders MODIFY ecommerce_connection_id BIGINT UNSIGNED NULL');
                    } catch (\Throwable $ex) {}
                }
            }

            if (Schema::hasColumn('ecommerce_orders', 'customer_email')) {
                try {
                    Schema::table('ecommerce_orders', function (Blueprint $table) {
                        $table->string('customer_email')->nullable()->change();
                    });
                } catch (\Throwable $e) {
                    try {
                        DB::statement('ALTER TABLE ecommerce_orders MODIFY customer_email VARCHAR(255) NULL');
                    } catch (\Throwable $ex) {}
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No-op for safety
    }
};
