<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Bankverbindung des Unternehmers: Pflicht in der E-Gutschrift (Zahlungsempfänger der Überweisung).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (!Schema::hasColumn('drivers', 'iban')) {
                $table->string('iban')->nullable();
            }
            if (!Schema::hasColumn('drivers', 'bic')) {
                $table->string('bic')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->dropColumn(['iban', 'bic']);
        });
    }
};
