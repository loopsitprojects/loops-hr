<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE candidates MODIFY COLUMN stage ENUM('default', 'shortlisted', 'test_sent', 'test_received', '1st_interview', '2nd_interview', 'offer_sent', 'offer_accepted', 'joined', 'rejected', 'benched') DEFAULT 'default'");
        }

        Schema::table('candidates', function (Blueprint $table) {
            $table->string('previous_stage')->nullable()->after('stage');
            $table->boolean('is_cv_unread')->default(false)->after('cv_path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            $table->dropColumn(['previous_stage', 'is_cv_unread']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("UPDATE candidates SET stage = 'default' WHERE stage = 'benched'");
            DB::statement("ALTER TABLE candidates MODIFY COLUMN stage ENUM('default', 'shortlisted', 'test_sent', 'test_received', '1st_interview', '2nd_interview', 'offer_sent', 'offer_accepted', 'joined', 'rejected') DEFAULT 'default'");
        }
    }
};
