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
        Schema::create('api_records', function (Blueprint $table) {
            $table->id();
            $table->string('kind')->index();
            $table->json('data');
            $table->timestamps();
        });

        Schema::create('api_orders', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('open')->index();
            $table->json('data');
            $table->timestamps();
        });

        Schema::create('api_shifts', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('open')->index();
            $table->string('kind')->default('general')->index();
            $table->json('data');
            $table->timestamps();
        });

        Schema::create('api_notices', function (Blueprint $table) {
            $table->id();
            $table->json('data');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('api_notices');
        Schema::dropIfExists('api_shifts');
        Schema::dropIfExists('api_orders');
        Schema::dropIfExists('api_records');
    }
};
