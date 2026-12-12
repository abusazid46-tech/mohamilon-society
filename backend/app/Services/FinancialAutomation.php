<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FinancialAutomation
{
    public static function run(): array
    {
        return [
            'interest_postings' => self::postDueInterest(),
            'overdue_installments' => self::markOverdueInstallments(),
            'rd_dues' => self::syncAllDues()['rd_dues'],
            'closures_available' => self::activateClosureWithdrawals(),
            'emergency_alerts' => self::alertEmergencyLoans(),
        ];
    }

    public static function postDueInterest(): int
    {
        $posted = 0;
        $accounts = DB::table('accounts')
            ->join('schemes', 'schemes.id', '=', 'accounts.scheme_id')
            ->join('members', 'members.id', '=', 'accounts.member_id')
            ->where('accounts.status', 'active')
            ->where('accounts.balance', '>', 0)
            ->select('accounts.*', 'schemes.deposit_frequency', 'schemes.annual_rate', 'members.interest_method as member_interest_method')
            ->get();
        foreach ($accounts as $account) {
            $rate = (float) ($account->custom_interest_rate ?? $account->annual_rate);
            if ($rate <= 0) continue;
            $method = in_array($account->interest_method ?? '', ['simple', 'compound'], true)
                ? $account->interest_method
                : (in_array($account->member_interest_method ?? '', ['simple', 'compound'], true) ? $account->member_interest_method : 'simple');
            $daily = $account->deposit_frequency === 'daily';
            for ($catchUp = 0; $catchUp < 400; $catchUp++) {
                $last = Carbon::parse($account->last_interest_posted_on ?: $account->opened_on ?: $account->created_at)->startOfDay();
                $periodEnd = $daily
                    ? $last->copy()->addDay()
                    : ($account->last_interest_posted_on ? $last->copy()->addDay()->endOfMonth() : $last->copy()->endOfMonth());
                if ($periodEnd->isFuture()) break;
                $opening = self::ledgerBalanceOn($account->id, $last);
                $days = max(0, $last->diffInDays($periodEnd));
                $interest = 0.0;

                if ($method === 'compound') {
                    // Quarterly-equivalent daily compounding on full balance (principal + prior credited interest)
                    $dailyFactor = pow(1 + ($rate / 400), 4 / 365) - 1;
                    for ($day = $last->copy()->addDay(); $day->lte($periodEnd); $day->addDay()) {
                        $dayBal = self::ledgerBalanceOn($account->id, $day);
                        if ($dayBal > 0) {
                            $interest += ($dayBal + $interest) * $dailyFactor;
                        }
                    }
                } else {
                    // Simple interest strictly on non-interest principal balance
                    $creditedSoFar = (float) DB::table('interest_postings')->where('account_id', $account->id)->sum('interest_amount');
                    for ($day = $last->copy()->addDay(); $day->lte($periodEnd); $day->addDay()) {
                        $simpleBase = max(0, self::ledgerBalanceOn($account->id, $day) - $creditedSoFar);
                        $interest += $simpleBase * ($rate / 100) / 365;
                    }
                }
                $interest = round($interest, 2);
                if ($interest <= 0) break;
                $inserted = DB::transaction(function () use ($account, $last, $periodEnd, $rate, $method, $opening, $interest) {
                    $exists = DB::table('interest_postings')->where('account_id', $account->id)->whereDate('period_end', '>=', $periodEnd)->exists();
                    if ($exists) return false;
                    $ledgerId = DB::table('ledger_entries')->insertGetId([
                        'reference' => (string) Str::uuid(), 'account_id' => $account->id, 'direction' => 'credit',
                        'amount' => $interest, 'description' => ucfirst($method) . " Interest ({$rate}%) through " . $periodEnd->toDateString(),
                        'status' => 'posted', 'posted_at' => $periodEnd->copy()->startOfDay(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('accounts')->where('id', $account->id)->increment('balance', $interest, [
                        'last_interest_posted_on' => $periodEnd->toDateString(), 'updated_at' => now(),
                    ]);
                    $postingData = [
                        'account_id' => $account->id, 'period_start' => $last->toDateString(), 'period_end' => $periodEnd->toDateString(),
                        'annual_rate' => $rate, 'interest_method' => $method, 'opening_balance' => $opening,
                        'interest_amount' => $interest, 'ledger_entry_id' => $ledgerId,
                        'created_at' => now(), 'updated_at' => now(),
                    ];
                    if (!\Illuminate\Support\Facades\Schema::hasColumn('interest_postings', 'interest_method')) {
                        unset($postingData['interest_method']);
                    }
                    $postingId = DB::table('interest_postings')->insertGetId($postingData);
                    FinanceLedger::profitLoss(
                        'expense', 'member_interest', $interest,
                        ucfirst($method) . ' interest credited to member account ' . $account->account_no,
                        null, 'interest_posting', $postingId, $periodEnd->toDateString()
                    );
                    return true;
                });
                $account->last_interest_posted_on = $periodEnd->toDateString();
                if ($inserted) { $account->balance = $opening + $interest; $posted++; }
                else $account->balance = (float) DB::table('accounts')->where('id', $account->id)->value('balance');
            }
        }
        return $posted;
    }

    private static function ledgerBalanceOn(int $accountId, Carbon $date): float
    {
        return (float) DB::table('ledger_entries')->where('account_id',$accountId)->where('status','posted')
            ->where('posted_at','<=',$date->copy()->endOfDay())
            ->selectRaw("COALESCE(SUM(CASE WHEN direction='credit' THEN amount ELSE -amount END),0) balance")
            ->value('balance');
    }

    public static function markOverdueInstallments(): int
    {
        $count = 0;
        self::ensureRdInstallmentSchedules();
        self::syncRdDues();

        DB::table('loan_installments')->whereDate('due_on','<=',today())->where('status','scheduled')
            ->update(['status'=>'due','updated_at'=>now()]);
        $installments = DB::table('loan_installments')->join('loan_applications','loan_applications.id','=','loan_installments.loan_id')
            ->whereDate('loan_installments.due_on','<',today())->whereIn('loan_installments.status',['scheduled','due','partial'])
            ->select('loan_installments.*','loan_applications.member_id')->get();
        foreach ($installments as $installment) {
            DB::table('loan_installments')->where('id',$installment->id)->update([
                'status'=>'overdue','updated_at'=>now()
            ]);
            if ($installment->member_id) {
                $userId = MemberNotifier::memberUserId($installment->member_id);
                MemberNotifier::send($userId,'loan_overdue','Loan installment overdue',
                    'Installment '.$installment->installment_no.' is overdue. Society staff will review any applicable fine.',
                    'installment-overdue-'.$installment->id,'/loan');
                CreditScore::recalculate($installment->member_id);
            }
            $count++;
        }
        return $count;
    }

    /**
     * Ensures every active RD account has a generated rd_installments schedule and reconciles prior deposits.
     */
    public static function ensureRdInstallmentSchedules(): int
    {
        $missingAccounts = DB::table('accounts')
            ->join('schemes', 'schemes.id', '=', 'accounts.scheme_id')
            ->join('members', 'members.id', '=', 'accounts.member_id')
            ->where('schemes.type', 'rd')
            ->where('accounts.status', 'active')
            ->whereNotExists(function ($q) {
                $q->from('rd_installments')->whereColumn('rd_installments.account_id', 'accounts.id');
            })
            ->select(
                'accounts.*',
                'schemes.deposit_frequency',
                'schemes.term_months',
                'schemes.annual_rate',
                'members.interest_method as member_interest_method',
                'members.default_interest_rate as member_default_rate'
            )
            ->get();

        $generated = 0;
        foreach ($missingAccounts as $rd) {
            $instAmt = (float) ($rd->monthly_commitment > 0 ? $rd->monthly_commitment : $rd->principal);
            if ($instAmt <= 0) {
                continue;
            }
            $freq = strtolower((string) ($rd->deposit_frequency ?: 'monthly'));
            $startDate = $rd->opened_on ?: Carbon::parse($rd->created_at)->toDateString();
            $rate = (float) ($rd->custom_interest_rate ?? $rd->member_default_rate ?? $rd->annual_rate ?? 8.0);
            $method = (string) ($rd->interest_method ?? $rd->member_interest_method ?? 'simple');

            $tenure = (int) ($rd->term_months ?: 0);
            $tenureDays = null;
            if ($tenure <= 0 && $rd->opened_on && $rd->matures_on) {
                $start = Carbon::parse($rd->opened_on);
                $end = Carbon::parse($rd->matures_on);
                if ($freq === 'daily') {
                    $tenureDays = max(30, $start->diffInDays($end) + 1);
                    $tenure = max(1, (int) round($tenureDays / 30));
                } else {
                    $tenure = max(1, $start->diffInMonths($end) + ($end->day >= $start->day ? 0 : 1));
                    if ($tenure === 11 && $start->diffInDays($end) >= 330) {
                        $tenure = 12;
                    }
                }
            }
            if ($tenure <= 0) {
                $tenure = 12;
            }

            $origMaturesOn = $rd->matures_on;
            DepositCalculator::generateRdSchedule(
                (int) $rd->id,
                $instAmt,
                $tenure,
                $rate,
                $startDate,
                $freq,
                $tenureDays,
                $method
            );
            if ($origMaturesOn) {
                DB::table('accounts')->where('id', $rd->id)->update(['matures_on' => $origMaturesOn]);
            }

            // Reconcile existing posted principal deposits (subtracting all interest postings & withdrawals)
            $credits = (float) DB::table('ledger_entries')
                ->where('account_id', $rd->id)
                ->where('status', 'posted')
                ->where('direction', 'credit')
                ->sum('amount');
            $interestPosted = (float) DB::table('interest_postings')
                ->where('account_id', $rd->id)
                ->sum('interest_amount');
            $debits = (float) DB::table('ledger_entries')
                ->where('account_id', $rd->id)
                ->where('status', 'posted')
                ->where('direction', 'debit')
                ->sum('amount');
            $remainingPaid = max(0.0, round($credits - $interestPosted - $debits, 2));

            if ($remainingPaid > 0) {
                $installments = DB::table('rd_installments')
                    ->where('account_id', $rd->id)
                    ->orderBy('installment_no')
                    ->get();
                foreach ($installments as $inst) {
                    if ($remainingPaid <= 0) {
                        break;
                    }
                    $due = (float) $inst->amount_due;
                    if ($remainingPaid + 0.009 >= $due) {
                        DB::table('rd_installments')->where('id', $inst->id)->update([
                            'paid_amount' => $due,
                            'status' => 'paid',
                            'paid_at' => $inst->due_on <= today()->toDateString() ? $inst->due_on . ' 12:00:00' : now(),
                            'updated_at' => now(),
                        ]);
                        $remainingPaid = round($remainingPaid - $due, 2);
                    } else {
                        DB::table('rd_installments')->where('id', $inst->id)->update([
                            'paid_amount' => round($remainingPaid, 2),
                            'status' => 'partial',
                            'updated_at' => now(),
                        ]);
                        $remainingPaid = 0.0;
                    }
                }
            }

            $generated++;
        }

        return $generated;
    }

    /**
     * Synchronizes RD and Loan installment due/overdue statuses in real time for dashboard & mobile views.
     */
    public static function syncAllDues(): array
    {
        $generatedRd = self::ensureRdInstallmentSchedules();
        $rdDues = self::syncRdDues();
        $loanDues = self::syncLoanDues();

        return [
            'generated_rd_schedules' => $generatedRd,
            'rd_dues' => $rdDues,
            'loan_dues' => $loanDues,
        ];
    }

    public static function syncLoanDues(): array
    {
        $markedDue = DB::table('loan_installments')
            ->whereDate('due_on', '<=', today())
            ->where('status', 'scheduled')
            ->update(['status' => 'due', 'updated_at' => now()]);

        $markedOverdue = DB::table('loan_installments')
            ->whereDate('due_on', '<', today())
            ->whereIn('status', ['scheduled', 'due', 'partial'])
            ->update(['status' => 'overdue', 'updated_at' => now()]);

        return [
            'marked_due' => $markedDue,
            'marked_overdue' => $markedOverdue,
        ];
    }

    public static function syncRdDues(): array
    {
        self::ensureRdInstallmentSchedules();
        $markedDue = DB::table('rd_installments')
            ->whereDate('due_on', '<=', today())
            ->where('status', 'scheduled')
            ->update(['status' => 'due', 'updated_at' => now()]);

        $markedOverdue = DB::table('rd_installments')
            ->whereDate('due_on', '<', today())
            ->whereIn('status', ['due', 'partial'])
            ->update(['status' => 'overdue', 'updated_at' => now()]);

        return [
            'marked_due' => $markedDue,
            'marked_overdue' => $markedOverdue,
        ];
    }

    public static function activateClosureWithdrawals(): int
    {
        return DB::table('account_closures')
            ->where('status', 'notice_period')
            ->whereDate('withdrawal_available_on', '<=', today())
            ->update(['status' => 'withdrawal_available', 'updated_at' => now()]);
    }

    public static function alertEmergencyLoans(): int
    {
        $count = 0;
        $loans = DB::table('loan_applications')->where('loan_type','emergency')
            ->whereIn('status',['submitted','under_review'])->where('created_at','<=',now()->subDays(2))->get();
        foreach ($loans as $loan) {
            $days = Carbon::parse($loan->created_at)->diffInDays(now());
            $overdue = $days >= 3;
            $title = $overdue ? 'Emergency loan SLA breached' : 'Emergency loan decision due tomorrow';
            foreach (DB::table('users')->whereIn('role',['super_admin','president','manager'])->where('status','active')->pluck('id') as $userId) {
                MemberNotifier::send((int)$userId,'emergency_sla',$title,
                    $loan->application_no.' requires an immediate decision.',
                    'emergency-'.$loan->id.'-'.($overdue?'breach':'warning'),'/admin#loans');
            }
            if ($loan->member_id) {
                MemberNotifier::send(MemberNotifier::memberUserId($loan->member_id),'emergency_sla',
                    $overdue ? 'Emergency loan decision delayed' : 'Emergency loan is under priority review',
                    $overdue ? 'Your emergency loan exceeded the three-day decision target and has been escalated.' : 'Your emergency loan is due for a decision within one day.',
                    'member-emergency-'.$loan->id.'-'.($overdue?'breach':'warning'),'/loan');
            }
            $count++;
        }
        return $count;
    }
}
