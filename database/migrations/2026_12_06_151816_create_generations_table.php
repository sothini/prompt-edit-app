<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->uuid('id')->primary();                       // our id: Idempotency-Key + metadata.generation_id
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider_id')->nullable()->unique(); // Pixelforge's gen_… id, known after acceptance

            $table->string('status', 20)->index();
            $table->text('prompt');
            $table->string('size', 16);
            $table->string('quality', 16);
            $table->json('reference_images');

            // Money: integer nanodollars ($1 = 1,000,000,000). User prices include the markup.
            $table->unsignedBigInteger('estimated_min_price_nanos');
            $table->unsignedBigInteger('estimated_max_price_nanos');
            $table->unsignedBigInteger('provider_cost_nanos')->nullable(); // what Pixelforge charged us
            $table->unsignedBigInteger('price_nanos')->nullable();         // what the user paid

            // Actual usage and the rates frozen at creation, as reported by Pixelforge.
            $table->unsignedInteger('input_text_tokens')->nullable();
            $table->unsignedInteger('input_image_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->json('rates')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamp('submitted_at')->nullable();   // accepted by Pixelforge
            $table->timestamp('completed_at')->nullable()->index(); // Pixelforge bills on the UTC day of completion
            $table->timestamps();

            $table->index(['user_id', 'created_at']);       // history page: my generations, newest first
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
