<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_account_events', function (Blueprint $table) {
            $table->id();
            // Plain identifiers, not foreign keys: the history must survive
            // the deletion of the account or user it describes.
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->unsignedBigInteger('payment_account_id')->nullable()->index();
            $table->string('action', 40);
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_account_events');
    }
};
