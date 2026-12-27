<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the first setup of a one-click site has made so far; null once the site has been active,
     * and for every site from before this column, whose past is not known. See SetupReset.
     */
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->json('unfinished_setup')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('unfinished_setup');
        });
    }
};
