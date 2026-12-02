<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Žiadosti projektu o napojenie na firmu, ktorú už Account pozná.
     *
     * Kým ju firma neschváli, projekt sa na ňu nenaviaže – inak by stačilo
     * zadať cudzie IČO a vidieť (aj meniť) cudzie fakturačné údaje.
     */
    public function up(): void
    {
        Schema::create('link_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('external_ref')->nullable();
            $table->string('requester_name')->nullable();
            $table->string('requester_email')->nullable();
            // `owner` = fakturačný e-mail firmy, `operator` = firma žiadny nemá
            $table->string('delivery', 20);
            $table->string('status', 20)->default('pending');
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'product_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('link_requests');
    }
};
