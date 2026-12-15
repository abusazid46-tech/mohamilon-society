<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('loan_applications', function (Blueprint $table) {
            if (!Schema::hasColumn('loan_applications', 'repayment_mode')) {
                $table->string('repayment_mode', 24)->default('standard_emi')->after('emi_frequency');
            }
        });

        Schema::table('loan_repayments', function (Blueprint $table) {
            if (!Schema::hasColumn('loan_repayments', 'payment_type')) {
                $table->string('payment_type', 24)->default('regular_emi')->after('amount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('loan_repayments', function (Blueprint $table) {
            if (Schema::hasColumn('loan_repayments', 'payment_type')) {
                $table->dropColumn('payment_type');
            }
        });

        Schema::table('loan_applications', function (Blueprint $table) {
            if (Schema::hasColumn('loan_applications', 'repayment_mode')) {
                $table->dropColumn('repayment_mode');
            }
        });
    }
};
