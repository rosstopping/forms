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
        Schema::create('tik_tok_ads_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('connected_by')->constrained('users')->cascadeOnDelete();
            $table->string('advertiser_id', 25)->unique();
            $table->string('binding', 64);
            $table->text('access_token');
            $table->longText('snapshot')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tik_tok_ads_connections');
    }
};
