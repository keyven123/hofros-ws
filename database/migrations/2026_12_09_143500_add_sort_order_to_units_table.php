<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->unsignedInteger('sort_order')->default(0)->after('name');
        });

        $userIds = DB::table('units')->distinct()->pluck('user_uuid');
        foreach ($userIds as $userId) {
            $ids = DB::table('units')
                ->where('user_uuid', $userId)
                ->orderBy('name')
                ->pluck('uuid');
            foreach ($ids as $index => $uuid) {
                DB::table('units')->where('uuid', $uuid)->update(['sort_order' => $index]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->dropColumn('sort_order');
        });
    }
};
