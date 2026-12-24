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
        Schema::table('users', function (Blueprint $table) {
            $table->string('pin', 20)->nullable()->after('password');
            $table->string('role')->default('waiter')->after('pin');
            $table->json('rights')->nullable()->after('role');
            $table->unsignedBigInteger('station_id')->nullable()->after('rights');
            $table->boolean('active')->default(true)->after('station_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['pin', 'role', 'rights', 'station_id', 'active']);
        });
    }
};
