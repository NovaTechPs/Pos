<?php

use App\Services\SchemaIntegrity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Credit and debit notes: they move a customer's or supplier's account without any cash,
     * so they appear in the account statement but not in the cash box or the expenses.
     */
    public function up(): void
    {
        SchemaIntegrity::create('account_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 10);
            $table->string('note_number', 50);
            $table->decimal('amount', 12, 2);
            $table->date('note_date');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'note_number']);
            $table->index(['tenant_id', 'party_id', 'note_date']);
        });

        // A fresh database gets its permissions from PermissionSeeder; an existing one gets them here,
        // given to every role that already handles the matching receipt vouchers.
        if (! DB::table('permissions')->exists()) {
            return;
        }
        $now = now();
        foreach ([
            'view' => 'عرض إشعارات دائن ومدين',
            'create' => 'إضافة إشعار دائن أو مدين',
            'edit' => 'تعديل إشعار دائن أو مدين',
            'delete' => 'حذف إشعار دائن أو مدين',
        ] as $action => $label) {
            $permissionId = DB::table('permissions')->where('name', "accounting.notes.{$action}")->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => "accounting.notes.{$action}", 'display_name' => $label, 'group' => 'المحاسبة', 'created_at' => $now, 'updated_at' => $now]);
            $receiptPermissionId = DB::table('permissions')->where('name', "accounting.receipt.{$action}")->value('id');
            if ($receiptPermissionId) {
                foreach (DB::table('permission_role')->where('permission_id', $receiptPermissionId)->pluck('role_id') as $roleId) {
                    DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_notes');
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->where('name', 'like', 'accounting.notes.%')->pluck('id');
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }
    }
};
