<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crash reports: the administrator's answer, and what was sent.
     */
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table): void {
            // Null until an administrator has answered. Nothing is noted or sent unless it is true.
            $table->boolean('crash_reports')->nullable();
            $table->timestamp('crash_reports_decided_at')->nullable();
            // Random, so that fifty errors of one panel can be told from one error on fifty panels.
            $table->uuid('crash_reports_panel_id')->nullable();
        });

        Schema::create('crash_reports', function (Blueprint $table): void {
            $table->id();
            // The number the receiving side knows this report by.
            $table->string('event_id', 32)->unique();
            // Equal for the same error, here and on every other panel.
            $table->string('fingerprint', 40)->index();
            // api | job | command | setup | update | page
            $table->string('kind', 16);
            $table->string('title');
            $table->string('place')->nullable();
            // Exactly what is sent, already without private data: the panel shows this very text.
            $table->json('event');
            $table->unsignedInteger('times')->default(1);
            $table->timestamp('first_at');
            $table->timestamp('last_at');
            $table->timestamp('send_after');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crash_reports');

        Schema::table('settings', function (Blueprint $table): void {
            $table->dropColumn(['crash_reports', 'crash_reports_decided_at', 'crash_reports_panel_id']);
        });
    }
};
