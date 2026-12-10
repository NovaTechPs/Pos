<?php

use App\Services\SchemaIntegrity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A deleted purchase return is removed from purchase_returns, so its lines are kept here and it can be
 * restored or copied from the deleted invoices bin, like the soft-deleted sales and purchase invoices.
 */
return new class extends Migration
{
    public function up(): void
    {
        SchemaIntegrity::create('deleted_purchase_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('reference_number');
            $table->date('invoice_date')->nullable();
            $table->decimal('total', 15, 2)->default(0);
            $table->json('payload');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_purchase_returns');
    }
};
