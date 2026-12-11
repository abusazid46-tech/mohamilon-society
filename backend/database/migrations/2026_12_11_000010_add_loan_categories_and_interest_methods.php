<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('members', 'interest_method')) {
            Schema::table('members', function (Blueprint $table) {
                $table->string('interest_method', 20)->default('simple')->after('mcs_score');
                $table->decimal('default_interest_rate', 6, 3)->nullable()->after('interest_method');
            });
        }

        if (!Schema::hasColumn('accounts', 'interest_method')) {
            Schema::table('accounts', function (Blueprint $table) {
                $table->string('interest_method', 20)->default('simple')->after('custom_interest_rate');
            });
        }

        if (!Schema::hasColumn('interest_postings', 'interest_method')) {
            Schema::table('interest_postings', function (Blueprint $table) {
                $table->string('interest_method', 20)->default('simple')->after('annual_rate');
            });
        }

        Schema::table('loan_applications', function (Blueprint $table) {
            if (!Schema::hasColumn('loan_applications', 'loan_category')) {
                $table->string('loan_category', 30)->default('member_loan')->index()->after('loan_type');
            }
            if (!Schema::hasColumn('loan_applications', 'borrower_name')) {
                $table->string('borrower_name', 150)->nullable()->after('member_id');
                $table->string('borrower_phone', 30)->nullable()->after('borrower_name');
                $table->text('borrower_address')->nullable()->after('borrower_phone');
                $table->string('borrower_aadhaar', 25)->nullable()->after('borrower_address');
                $table->string('borrower_pan', 20)->nullable()->after('borrower_aadhaar');
                $table->string('borrower_occupation', 120)->nullable()->after('borrower_pan');
            }
            if (!Schema::hasColumn('loan_applications', 'interest_method')) {
                $table->string('interest_method', 20)->default('simple')->after('annual_interest_rate');
            }
        });

        // Make loan_applications.member_id nullable for Non-Member Loans
        if (DB::getDriverName() === 'mysql') {
            $fkName = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'loan_applications')
                ->where('COLUMN_NAME', 'member_id')
                ->whereNotNull('REFERENCED_TABLE_NAME')
                ->value('CONSTRAINT_NAME');
            if ($fkName) {
                DB::statement("ALTER TABLE `loan_applications` DROP FOREIGN KEY `{$fkName}`");
            }
            DB::statement("ALTER TABLE `loan_applications` MODIFY `member_id` BIGINT UNSIGNED NULL");
            DB::statement("ALTER TABLE `loan_applications` ADD CONSTRAINT `loan_applications_member_id_foreign` FOREIGN KEY (`member_id`) REFERENCES `members`(`id`) ON DELETE SET NULL");

            // Make receipts.member_id nullable for Non-Member Loan receipts
            $rcpFk = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'receipts')
                ->where('COLUMN_NAME', 'member_id')
                ->whereNotNull('REFERENCED_TABLE_NAME')
                ->value('CONSTRAINT_NAME');
            if ($rcpFk) {
                DB::statement("ALTER TABLE `receipts` DROP FOREIGN KEY `{$rcpFk}`");
            }
            DB::statement("ALTER TABLE `receipts` MODIFY `member_id` BIGINT UNSIGNED NULL");
            DB::statement("ALTER TABLE `receipts` ADD CONSTRAINT `receipts_member_id_foreign` FOREIGN KEY (`member_id`) REFERENCES `members`(`id`) ON DELETE SET NULL");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('loan_applications', 'loan_category')) {
            Schema::table('loan_applications', function (Blueprint $table) {
                $table->dropColumn([
                    'loan_category', 'borrower_name', 'borrower_phone', 'borrower_address',
                    'borrower_aadhaar', 'borrower_pan', 'borrower_occupation', 'interest_method',
                ]);
            });
        }
        if (Schema::hasColumn('interest_postings', 'interest_method')) {
            Schema::table('interest_postings', fn (Blueprint $table) => $table->dropColumn('interest_method'));
        }
        if (Schema::hasColumn('accounts', 'interest_method')) {
            Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('interest_method'));
        }
        if (Schema::hasColumn('members', 'interest_method')) {
            Schema::table('members', fn (Blueprint $table) => $table->dropColumn(['interest_method', 'default_interest_rate']));
        }
    }
};
