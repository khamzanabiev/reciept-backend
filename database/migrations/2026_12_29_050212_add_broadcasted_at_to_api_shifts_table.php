<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('api_shifts', function (Blueprint $table) {
            $table->timestamp('broadcasted_at')->nullable()->index();
        });

        DB::table('api_shifts')->where('status', 'closed')->update(['broadcasted_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('api_shifts', function (Blueprint $table) {
            $table->dropColumn('broadcasted_at');
        });
    }
};
