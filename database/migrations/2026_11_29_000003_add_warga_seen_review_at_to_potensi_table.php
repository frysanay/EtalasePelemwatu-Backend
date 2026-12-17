<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('potensi', function (Blueprint $table) {
            $table->timestamp('warga_seen_review_at')->nullable()->after('reviewed_at');
        });

        DB::table('potensi')
            ->whereNotNull('reviewed_at')
            ->update(['warga_seen_review_at' => DB::raw('reviewed_at')]);
    }

    public function down(): void
    {
        Schema::table('potensi', function (Blueprint $table) {
            $table->dropColumn('warga_seen_review_at');
        });
    }
};
