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
        Schema::create('audit_competitor_comparisons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_audit_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 253);
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts');
            $table->json('result')->nullable();
            $table->timestamps();
            $table->unique(['website_audit_id', 'domain']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_competitor_comparisons');
    }
};
