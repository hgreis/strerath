<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// companies.phone/email und customers.email existieren bereits.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('customers', 'leitweg_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->string('leitweg_id')->nullable(); // nur bei Behörden (XRechnung BT-10)
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('customers', 'leitweg_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('leitweg_id');
            });
        }
    }
};
