<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class LoanSchedule
{
    public static function defaultRate(string $type): float
    {
        return match ($type) { 'business' => 14.4, 'emergency' => 10.2, default => 12.0 };
    }

    /**
     * Suggested default monthly loan interest rate (% per month / p.m.).
     */
    public static function defaultMonthlyRate(string $type): float
    {
        return match ($type) { 'business' => 1.20, 'emergency' => 0.85, default => 1.00 };
    }

    /**
     * Returns the effective per-month interest rate (% p.m.) for a loan record.
     */
    public static function effectiveMonthlyRate(object $loan): float
    {
        if (isset($loan->monthly_interest_rate) && $loan->monthly_interest_rate !== null) {
            return (float) $loan->monthly_interest_rate;
        }
        if (isset($loan->annual_interest_rate) && $loan->annual_interest_rate !== null) {
            return round((float) $loan->annual_interest_rate / 12, 3);
        }
        return self::defaultMonthlyRate((string) ($loan->loan_type ?? 'personal'));
    }

    public static function generate(int $loanId, float $principal, float $rate, string $rateUnit = 'monthly'): void
    {
        $loan = DB::table('loan_applications')->where('id', $loanId)->firstOrFail();
        DB::table('loan_installments')->where('loan_id', $loanId)->delete();
        $frequency = $loan->emi_frequency;
        $periods = match ($frequency) {
            'daily' => max(1, (int) $loan->tenure_months * 30),
            'weekly' => max(1, (int) ceil((int) $loan->tenure_months * 4.345)),
            default => max(1, (int) $loan->tenure_months),
        };
        if ($rateUnit === 'monthly') {
            $monthlyRate = $rate;
            $annualRate = round($rate * 12, 3);
            $periodRate = match ($frequency) {
                'daily' => ($monthlyRate / 100) / 30,
                'weekly' => ($monthlyRate / 100) / 4.345,
                default => $monthlyRate / 100,
            };
        } else {
            $annualRate = $rate;
            $monthlyRate = round($rate / 12, 3);
            $periodsPerYear = match ($frequency) { 'daily' => 365, 'weekly' => 52, default => 12 };
            $periodRate = ($annualRate / 100) / $periodsPerYear;
        }
        $payment = $periodRate > 0
            ? $principal * $periodRate * pow(1 + $periodRate, $periods) / (pow(1 + $periodRate, $periods) - 1)
            : $principal / $periods;
        $remaining = $principal;
        $date = Carbon::today();
        for ($i = 1; $i <= $periods; $i++) {
            $date = match ($frequency) { 'daily' => $date->addDay(), 'weekly' => $date->addWeek(), default => $date->addMonthNoOverflow() };
            $interest = round($remaining * $periodRate, 2);
            $principalDue = $i === $periods ? round($remaining, 2) : round(min($remaining, $payment - $interest), 2);
            $remaining = max(0, $remaining - $principalDue);
            DB::table('loan_installments')->insert([
                'loan_id' => $loanId, 'installment_no' => $i, 'due_on' => $date->toDateString(),
                'principal_due' => $principalDue, 'interest_due' => $interest, 'penalty_due' => 0,
                'paid_amount' => 0, 'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('loan_applications')->where('id', $loanId)->update([
            'annual_interest_rate' => $annualRate,
            'monthly_interest_rate' => round($monthlyRate, 3),
            'interest_rate_unit' => $rateUnit,
            'outstanding_principal' => $principal,
            'repayment_started_on' => today(), 'next_due_on' => DB::table('loan_installments')->where('loan_id',$loanId)->min('due_on'),
            'updated_at' => now(),
        ]);
    }

    public static function applyRepayment(int $loanId, float $amount): array
    {
        $remainingPayment = round($amount, 2);
        $principalApplied = 0.0;
        $interestApplied = 0.0;
        $penaltyApplied = 0.0;
        $installments = DB::table('loan_installments')->where('loan_id', $loanId)
            ->whereIn('status', ['scheduled','due','partial','overdue'])->orderBy('installment_no')->lockForUpdate()->get();
        foreach ($installments as $installment) {
            if ($remainingPayment <= 0) break;
            $totalDue = (float) $installment->principal_due + (float) $installment->interest_due + (float) $installment->penalty_due;
            $remainingDue = max(0, $totalDue - (float) $installment->paid_amount);
            $applied = min($remainingDue, $remainingPayment);
            $newPaid = round((float) $installment->paid_amount + $applied, 2);
            $beforePenalty = min((float) $installment->penalty_due, (float) $installment->paid_amount);
            $afterPenalty = min((float) $installment->penalty_due, $newPaid);
            $beforeInterest = min((float) $installment->interest_due, max(0, (float) $installment->paid_amount - (float) $installment->penalty_due));
            $afterInterest = min((float) $installment->interest_due, max(0, $newPaid - (float) $installment->penalty_due));
            $principalBefore = min((float) $installment->principal_due, max(0, (float) $installment->paid_amount - (float) $installment->penalty_due - (float) $installment->interest_due));
            $principalAfter = min((float) $installment->principal_due, max(0, $newPaid - (float) $installment->penalty_due - (float) $installment->interest_due));
            $penaltyApplied += max(0, $afterPenalty - $beforePenalty);
            $interestApplied += max(0, $afterInterest - $beforeInterest);
            $principalApplied += max(0, $principalAfter - $principalBefore);
            $paid = $newPaid + 0.005 >= $totalDue;
            DB::table('loan_installments')->where('id', $installment->id)->update([
                'paid_amount' => $newPaid, 'status' => $paid ? 'paid' : 'partial',
                'paid_at' => $paid ? now() : null, 'updated_at' => now(),
            ]);
            $remainingPayment = round($remainingPayment - $applied, 2);
        }
        $principalApplied = min((float) DB::table('loan_applications')->where('id',$loanId)->value('outstanding_principal'), $principalApplied);
        DB::table('loan_applications')->where('id', $loanId)->decrement('outstanding_principal', $principalApplied);
        $open = DB::table('loan_installments')->where('loan_id',$loanId)->where('status','!=','paid')->orderBy('installment_no')->first();
        DB::table('loan_applications')->where('id',$loanId)->update([
            'next_due_on' => $open?->due_on, 'status' => $open ? 'disbursed' : 'closed',
            'updated_at' => now(),
        ]);
        return [
            'principal' => round($principalApplied, 2),
            'interest' => round($interestApplied, 2),
            'penalty' => round($penaltyApplied, 2),
            'unallocated' => round($remainingPayment, 2),
        ];
    }

    /**
     * Updates an existing loan's per-month rate (% p.m.) & method and recalculates only remaining unpaid EMIs.
     * Already-paid EMIs, existing due dates, and accrued penalties are preserved.
     */
    public static function updateRateAndRecalculateRemaining(
        int $loanId,
        float $monthlyRate,
        ?string $interestMethod = null
    ): array {
        return DB::transaction(function () use ($loanId, $monthlyRate, $interestMethod) {
            $loan = DB::table('loan_applications')->where('id', $loanId)->lockForUpdate()->firstOrFail();
            if (in_array($loan->status, ['closed', 'rejected'], true)) {
                throw new \InvalidArgumentException('Closed or rejected loans cannot have their interest rate modified.');
            }

            $method = in_array($interestMethod, ['simple', 'compound'], true)
                ? $interestMethod
                : ($loan->interest_method ?? 'simple');
            $annualRate = round($monthlyRate * 12, 3);

            DB::table('loan_applications')->where('id', $loanId)->update([
                'monthly_interest_rate' => round($monthlyRate, 3),
                'interest_rate_unit' => 'monthly',
                'annual_interest_rate' => $annualRate,
                'interest_method' => $method,
                'updated_at' => now(),
            ]);

            $recalculatedCount = 0;
            $emiEstimate = null;

            $openInstallments = DB::table('loan_installments')
                ->where('loan_id', $loanId)
                ->where('status', '!=', 'paid')
                ->orderBy('installment_no')
                ->lockForUpdate()
                ->get();

            if ($openInstallments->isNotEmpty()) {
                $principalBase = max(0.0, (float) ($loan->outstanding_principal ?? $loan->sanctioned_amount ?? $loan->amount));
                $periods = $openInstallments->count();
                $frequency = $loan->emi_frequency ?: 'monthly';
                $periodRate = match ($frequency) {
                    'daily' => ($monthlyRate / 100) / 30,
                    'weekly' => ($monthlyRate / 100) / 4.345,
                    default => $monthlyRate / 100,
                };

                $payment = $periodRate > 0
                    ? $principalBase * $periodRate * pow(1 + $periodRate, $periods) / (pow(1 + $periodRate, $periods) - 1)
                    : ($periods > 0 ? $principalBase / $periods : 0.0);
                $emiEstimate = round($payment, 2);

                $remaining = $principalBase;
                $idx = 0;
                foreach ($openInstallments as $inst) {
                    $idx++;
                    $interest = round($remaining * $periodRate, 2);
                    $principalDue = $idx === $periods
                        ? round($remaining, 2)
                        : round(min($remaining, max(0.0, $payment - $interest)), 2);
                    $remaining = max(0.0, round($remaining - $principalDue, 2));

                    $newTotal = round($principalDue + $interest + (float) $inst->penalty_due, 2);
                    $paidSoFar = (float) $inst->paid_amount;
                    $isPaid = $paidSoFar > 0 && ($paidSoFar + 0.005 >= $newTotal);

                    DB::table('loan_installments')->where('id', $inst->id)->update([
                        'principal_due' => $principalDue,
                        'interest_due' => $interest,
                        'status' => $isPaid ? 'paid' : $inst->status,
                        'paid_at' => $isPaid ? ($inst->paid_at ?: now()) : null,
                        'updated_at' => now(),
                    ]);
                    $recalculatedCount++;
                }

                $nextOpen = DB::table('loan_installments')
                    ->where('loan_id', $loanId)
                    ->where('status', '!=', 'paid')
                    ->orderBy('installment_no')
                    ->first();

                DB::table('loan_applications')->where('id', $loanId)->update([
                    'next_due_on' => $nextOpen?->due_on,
                    'status' => $nextOpen ? $loan->status : 'closed',
                    'updated_at' => now(),
                ]);
            }

            return [
                'loan_id' => $loanId,
                'monthly_interest_rate' => round($monthlyRate, 3),
                'annual_interest_rate' => $annualRate,
                'interest_method' => $method,
                'recalculated_installments' => $recalculatedCount,
                'emi_estimate' => $emiEstimate,
            ];
        });
    }
}
