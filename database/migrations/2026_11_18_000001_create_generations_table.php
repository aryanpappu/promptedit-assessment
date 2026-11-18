<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('email');
        });

        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            // Our own reference: sent to Pixelforge as the Idempotency-Key and as metadata,
            // so a webhook can be matched even if it arrives before the create call returns.
            $table->uuid('ref')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('pixelforge_id')->nullable()->unique();
            $table->string('status')->default('pending')->index();

            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');

            // Money is stored as integer nanodollars (1 USD = 1,000,000,000).
            $table->unsignedBigInteger('estimated_price_nano');
            $table->unsignedBigInteger('max_price_nano');
            $table->unsignedBigInteger('provider_cost_nano')->nullable();
            $table->unsignedBigInteger('price_nano')->nullable();

            $table->json('rates')->nullable();
            $table->json('usage')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            $table->unsignedInteger('submit_attempts')->default(0);
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('provider_completed_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('type');
            $table->string('pixelforge_id')->nullable()->index();
            $table->json('payload');
            $table->timestamps();
        });

        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('generation_id')->nullable()->constrained()->cascadeOnDelete();
            // grant | purchase | hold | release | charge
            $table->string('type');
            // Signed integer nanodollars: credits are positive, debits negative.
            $table->bigInteger('amount_nano');
            $table->string('description')->nullable();
            $table->timestamps();

            // A generation can be held, released and charged at most once each,
            // so a duplicated webhook can never record a second charge.
            $table->unique(['generation_id', 'type']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_transactions');
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('generations');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_admin'));
    }
};
