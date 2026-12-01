<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reifegrad-Snapshot am Ticket: unter welchem Modul-Reifegrad ist das Issue
 * entstanden. Denormalisiert, damit ein altes Ticket seinen Entstehungs-Grad
 * mitführt, auch wenn das Modul inzwischen weiter ist — und Agenten/Triage ihre
 * Haltung danach wählen können. Nullable: Alt-Tickets bleiben leer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dev_issues', function (Blueprint $table) {
            $table->string('maturity', 20)->nullable()->after('labels');
        });
    }

    public function down(): void
    {
        Schema::table('dev_issues', function (Blueprint $table) {
            $table->dropColumn('maturity');
        });
    }
};
