<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->uuid('user_uuid');
            $table->decimal('amount', 10, 2);
            $table->string('currency', 8)->default('PHP');
            $table->date('due_on');
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->unique(['user_uuid', 'due_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
