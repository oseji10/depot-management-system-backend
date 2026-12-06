<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fuel voucher can go to anyone: a van salesman, any other user, or someone who is not on the system
 * (a hired driver, say), recorded by name and phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fuel_vouchers', function (Blueprint $t) {
            $t->unsignedBigInteger('driver_id')->nullable()->change();
            if (! Schema::hasColumn('fuel_vouchers', 'recipient_type')) {
                $t->string('recipient_type', 20)->default('user')->after('driver_id'); // van_salesman | user | other
                $t->string('recipient_name', 120)->nullable()->after('recipient_type');
                $t->string('recipient_phone', 30)->nullable()->after('recipient_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('fuel_vouchers', function (Blueprint $t) {
            $t->dropColumn(['recipient_type', 'recipient_name', 'recipient_phone']);
        });
    }
};
