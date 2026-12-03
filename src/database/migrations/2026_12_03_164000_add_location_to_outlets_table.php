<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('outlets', 'location')) {
            Schema::table('outlets', function (Blueprint $table) {
                $table->string('location')->nullable()->after('slug');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('outlets', 'location')) {
            Schema::table('outlets', function (Blueprint $table) {
                $table->dropColumn('location');
            });
        }
    }
};
