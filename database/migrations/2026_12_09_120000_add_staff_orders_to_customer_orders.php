<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orders taken by the store's own people («طلبية»), next to the online shop's: who took it and
 * for which visit. They wait for their goods without moving stock or balances.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_orders', function (Blueprint $table): void {
            $table->string('source', 20)->default('store');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('visit_date')->nullable();
            $table->index(['tenant_id', 'source', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('customer_orders', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'source', 'status']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['source', 'visit_date']);
        });
    }
};
