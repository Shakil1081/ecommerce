<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One ledger row per change to inventory_stocks: received, reserved, shipped,
     * returned, adjusted... with the change and the balance after it.
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->foreignUlid('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('type', 30);
            $table->integer('physical_change')->default(0);
            $table->integer('reserved_change')->default(0);
            $table->integer('physical_after');
            $table->integer('reserved_after');
            $table->string('reference', 100)->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_variant_id', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index('created_at');
        });

        // Opening balance for stock that existed before the ledger started.
        DB::table('stock_movements')->insertUsing(
            ['warehouse_id', 'product_variant_id', 'type', 'physical_change', 'reserved_change', 'physical_after', 'reserved_after', 'note', 'created_at'],
            DB::table('inventory_stocks')->selectRaw(
                "warehouse_id, product_variant_id, 'opening_balance', physical_quantity, reserved_quantity, physical_quantity, reserved_quantity, 'Stock on hand when the movement ledger started', NOW()"
            )
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
