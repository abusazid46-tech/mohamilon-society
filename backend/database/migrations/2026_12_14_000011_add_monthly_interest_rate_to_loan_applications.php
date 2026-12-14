<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('loan_applications', function (Blueprint $table) {
            if (!Schema::hasColumn('loan_applications', 'monthly_interest_rate')) {
                $table->decimal('monthly_interest_rate', 6, 3)->nullable()->after('annual_interest_rate');
            }
            if (!Schema::hasColumn('loan_applications', 'interest_rate_unit')) {
                $table->string('interest_rate_unit', 16)->default('annual')->after('monthly_interest_rate');
            }
        });
    }

    public function down(): void
    {
        Schema::table('loan_applications', function (Blueprint $table) {
            if (Schema::hasColumn('loan_applications', 'interest_rate_unit')) {
                $table->dropColumn('interest_rate_unit');
            }
            if (Schema::hasColumn('loan_applications', 'monthly_interest_rate')) {
                $table->dropColumn('monthly_interest_rate');
            }
        });
    }
};
