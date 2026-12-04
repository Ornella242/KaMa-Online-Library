<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lomi_checkouts', function (Blueprint $table) {
            $table->id();
            // Référence KaMa (UUID) transmise à lomi. dans metadata et dans l'URL de retour.
            $table->uuid('reference')->unique();
            // Identifiant de la session de paiement côté lomi.
            $table->string('session_id')->nullable()->unique();
            // order | publication | sponsorship | audiobook
            $table->string('type', 32);
            // Identifiant local de l'objet payé (commande, paiement, sponsoring…).
            $table->string('payable_id', 64);
            // Métadonnées passées à PaymentFulfillmentService.
            $table->json('metadata');
            $table->decimal('amount_eur', 12, 2);
            $table->decimal('amount', 14, 2);
            $table->string('currency', 3);
            $table->string('status', 20)->default('pending');
            $table->string('transaction_id')->nullable();
            $table->string('success_redirect', 2048)->nullable();
            $table->string('cancel_redirect', 2048)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['type', 'payable_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lomi_checkouts');
    }
};
