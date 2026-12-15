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

    public static function periodRate(float $monthlyRate, string $frequency = 'monthly', string $rateUnit = 'monthly', ?float $annualRate = null): float
    {
        if ($rateUnit === 'annual' && $annualRate !== null) {
            $periodsPerYear = match ($frequency) { 'daily' => 365, 'weekly' => 52, default => 12 };
            return ($annualRate / 100) / $periodsPerYear;
        }
        return match ($frequency) {
            'daily' => ($monthlyRate / 100) / 30,
            'weekly' => ($monthlyRate / 100) / 4.345,
            default => $monthlyRate / 100,
        };
    }

    public static function repaymentModeLabel(?string $mode): string
    {
        return match ($mode) {
            'interest_only' => 'Interest-Only + Bullet Principal',
            'flexible_part' => 'Flexible Part-Payment / Interest-Only',
            default => 'Standard Fixed EMI',
        };
    }

    public static function paymentTypeLabel(?string $type): string
    {
        return match ($type) {
            'interest_only' => 'Only Interest Payment',
            'part_payment' => 'Part Payment (Principal Reduction)',
            default => 'Regular EMI',
        };
    }

    public static function generate(
        int $loanId,
        float $principal,
        float $rate,
        string $rateUnit = 'monthly',
        ?string $repaymentMode = null
    ): void {
        $loan = DB::table('loan_applications')->where('id', $loanId)->firstOrFail();
        DB::table('loan_installments')->where('loan_id', $loanId)->delete();
        $frequency = $loan->emi_frequency ?: 'monthly';
        $mode = in_array($repaymentMode, ['standard_emi', 'interest_only', 'flexible_part'], true)
            ? $repaymentMode
            : ($loan->repayment_mode ?? 'standard_emi');

        $periods = match ($frequency) {
            'daily' => max(1, (int) $loan->tenure_months * 30),
            'weekly' => max(1, (int) ceil((int) $loan->tenure_months * 4.345)),
            default => max(1, (int) $loan->tenure_months),
        };
        if ($rateUnit === 'monthly') {
            $monthlyRate = $rate;
            $annualRate = round($rate * 12, 3);
            $periodRate = self::periodRate($monthlyRate, $frequency, 'monthly');
        } else {
            $annualRate = $rate;
            $monthlyRate = round($rate / 12, 3);
            $periodRate = self::periodRate($monthlyRate, $frequency, 'annual', $annualRate);
        }

        $isInterestOnlySchedule = in_array($mode, ['interest_only', 'flexible_part'], true);
        $payment = (!$isInterestOnlySchedule && $periodRate > 0)
            ? $principal * $periodRate * pow(1 + $periodRate, $periods) / (pow(1 + $periodRate, $periods) - 1)
            : ($periods > 0 ? $principal / $periods : $principal);

        $remaining = $principal;
        $date = Carbon::today();
        for ($i = 1; $i <= $periods; $i++) {
            $date = match ($frequency) { 'daily' => $date->addDay(), 'weekly' => $date->addWeek(), default => $date->addMonthNoOverflow() };
            if ($isInterestOnlySchedule) {
                $interest = round($principal * $periodRate, 2);
                $principalDue = $i === $periods ? round($principal, 2) : 0.0;
            } else {
                $interest = round($remaining * $periodRate, 2);
                $principalDue = $i === $periods ? round($remaining, 2) : round(min($remaining, max(0.0, $payment - $interest)), 2);
                $remaining = max(0, round($remaining - $principalDue, 2));
            }
            DB::table('loan_installments')->insert([
                'loan_id' => $loanId, 'installment_no' => $i, 'due_on' => $date->toDateString(),
                'principal_due' => $principalDue, 'interest_due' => $interest, 'penalty_due' => 0,
                'paid_amount' => 0, 'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('loan_applications')->where('id', $loanId)->update([
            'repayment_mode' => $mode,
            'annual_interest_rate' => $annualRate,
            'monthly_interest_rate' => round($monthlyRate, 3),
            'interest_rate_unit' => $rateUnit,
            'outstanding_principal' => $principal,
            'repayment_started_on' => today(), 'next_due_on' => DB::table('loan_installments')->where('loan_id', $loanId)->min('due_on'),
            'updated_at' => now(),
        ]);
    }

    public static function applyRepayment(int $loanId, float $amount, string $paymentType = 'regular_emi'): array
    {
        $type = in_array($paymentType, ['regular_emi', 'interest_only', 'part_payment'], true)
            ? $paymentType
            : 'regular_emi';

        if ($type === 'interest_only') {
            return self::applyInterestOnlyRepayment($loanId, $amount);
        }
        if ($type === 'part_payment') {
            return self::applyPartPrincipalRepayment($loanId, $amount);
        }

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
        $principalApplied = min((float) DB::table('loan_applications')->where('id', $loanId)->value('outstanding_principal'), $principalApplied);
        DB::table('loan_applications')->where('id', $loanId)->decrement('outstanding_principal', $principalApplied);
        $open = DB::table('loan_installments')->where('loan_id', $loanId)->where('status', '!=', 'paid')->orderBy('installment_no')->first();
        DB::table('loan_applications')->where('id', $loanId)->update([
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
     * Collects Penalty + Interest ONLY without reducing loan principal.
     */
    private static function applyInterestOnlyRepayment(int $loanId, float $amount): array
    {
        $loan = DB::table('loan_applications')->where('id', $loanId)->lockForUpdate()->firstOrFail();
        $remainingPayment = round($amount, 2);
        $interestApplied = 0.0;
        $penaltyApplied = 0.0;

        $installments = DB::table('loan_installments')->where('loan_id', $loanId)
            ->whereIn('status', ['scheduled', 'due', 'partial', 'overdue'])
            ->orderBy('installment_no')
            ->lockForUpdate()
            ->get();

        foreach ($installments as $installment) {
            if ($remainingPayment <= 0) break;

            $paidSoFar = (float) $installment->paid_amount;
            $penDue = (float) $installment->penalty_due;
            $intDue = (float) $installment->interest_due;
            $prinDue = (float) $installment->principal_due;

            $paidPen = min($penDue, $paidSoFar);
            $remPen = max(0.0, round($penDue - $paidPen, 2));

            $paidInt = min($intDue, max(0.0, $paidSoFar - $penDue));
            $remInt = max(0.0, round($intDue - $paidInt, 2));

            $applyPen = min($remPen, $remainingPayment);
            $remainingPayment = round($remainingPayment - $applyPen, 2);

            $applyInt = min($remInt, $remainingPayment);
            $remainingPayment = round($remainingPayment - $applyInt, 2);

            $applied = round($applyPen + $applyInt, 2);
            if ($applied <= 0) {
                continue;
            }

            $penaltyApplied += $applyPen;
            $interestApplied += $applyInt;

            $newPaid = round($paidSoFar + $applied, 2);
            $totalDue = round($penDue + $intDue + $prinDue, 2);
            $isFullyPaid = $newPaid + 0.005 >= $totalDue;

            DB::table('loan_installments')->where('id', $installment->id)->update([
                'paid_amount' => $newPaid,
                'status' => $isFullyPaid ? 'paid' : 'partial',
                'paid_at' => $isFullyPaid ? now() : null,
                'updated_at' => now(),
            ]);
        }

        // If all scheduled interest rows are already settled and borrower still pays monthly/adhoc interest
        if ($remainingPayment > 0 && (float) $loan->outstanding_principal > 0) {
            $interestApplied = round($interestApplied + $remainingPayment, 2);
            $remainingPayment = 0.0;
        }

        $open = DB::table('loan_installments')->where('loan_id', $loanId)->where('status', '!=', 'paid')->orderBy('installment_no')->first();
        DB::table('loan_applications')->where('id', $loanId)->update([
            'next_due_on' => $open?->due_on,
            'status' => ($open || (float) $loan->outstanding_principal > 0) ? 'disbursed' : 'closed',
            'updated_at' => now(),
        ]);

        return [
            'principal' => 0.0,
            'interest' => round($interestApplied, 2),
            'penalty' => round($penaltyApplied, 2),
            'unallocated' => round($remainingPayment, 2),
        ];
    }

    /**
     * Collects a Part Payment: settles currently due Penalty + Interest first, then applies remaining
     * 100% directly to outstanding_principal and recalculates future EMIs (same tenure, lower EMI).
     */
    private static function applyPartPrincipalRepayment(int $loanId, float $amount): array
    {
        $loan = DB::table('loan_applications')->where('id', $loanId)->lockForUpdate()->firstOrFail();
        $remainingPayment = round($amount, 2);
        $interestApplied = 0.0;
        $penaltyApplied = 0.0;
        $todayStr = Carbon::today()->toDateString();

        $allOpen = DB::table('loan_installments')->where('loan_id', $loanId)
            ->whereIn('status', ['scheduled', 'due', 'partial', 'overdue'])
            ->orderBy('installment_no')
            ->lockForUpdate()
            ->get();

        // 1. Settle unpaid penalties + interest on installments currently due up to today (or partial/overdue)
        $dueRows = $allOpen->filter(fn ($r) => $r->due_on <= $todayStr || in_array($r->status, ['due', 'overdue', 'partial'], true))->values();
        $futureRowsCount = $allOpen->count() - $dueRows->count();

        $settledDueIds = [];
        foreach ($dueRows as $inst) {
            if ($remainingPayment <= 0) break;
            $paidSoFar = (float) $inst->paid_amount;
            $penDue = (float) $inst->penalty_due;
            $intDue = (float) $inst->interest_due;

            $paidPen = min($penDue, $paidSoFar);
            $remPen = max(0.0, round($penDue - $paidPen, 2));
            $paidInt = min($intDue, max(0.0, $paidSoFar - $penDue));
            $remInt = max(0.0, round($intDue - $paidInt, 2));

            $applyPen = min($remPen, $remainingPayment);
            $remainingPayment = round($remainingPayment - $applyPen, 2);

            $applyInt = min($remInt, $remainingPayment);
            $remainingPayment = round($remainingPayment - $applyInt, 2);

            $penaltyApplied += $applyPen;
            $interestApplied += $applyInt;

            $newPaid = round($paidSoFar + $applyPen + $applyInt, 2);
            DB::table('loan_installments')->where('id', $inst->id)->update([
                'paid_amount' => $newPaid,
                'status' => ($applyPen + $applyInt) > 0 ? 'partial' : $inst->status,
                'updated_at' => now(),
            ]);

            if ($newPaid + 0.005 >= round($penDue + $intDue, 2)) {
                $settledDueIds[] = $inst->id;
            }
        }

        // 2. Apply remaining amount 100% directly toward outstanding_principal
        $currentOutstanding = max(0.0, (float) ($loan->outstanding_principal ?? $loan->sanctioned_amount ?? $loan->amount));
        if ($remainingPayment > $currentOutstanding + 0.01) {
            throw new \InvalidArgumentException(
                'Part payment principal portion (₹' . number_format($remainingPayment, 2) . ') exceeds outstanding principal (₹' . number_format($currentOutstanding, 2) . ').'
            );
        }

        $principalApplied = min($currentOutstanding, $remainingPayment);
        $unallocated = round(max(0.0, $remainingPayment - $principalApplied), 2);
        $newOutstanding = max(0.0, round($currentOutstanding - $principalApplied, 2));

        // 3. Close settled due rows cleanly if future installments exist so remaining schedule reconciles to newOutstanding
        if ($principalApplied > 0 && $futureRowsCount > 0 && count($settledDueIds) > 0) {
            foreach ($settledDueIds as $dueId) {
                $row = DB::table('loan_installments')->where('id', $dueId)->first();
                if ($row) {
                    $paidCap = round((float) $row->penalty_due + (float) $row->interest_due, 2);
                    DB::table('loan_installments')->where('id', $dueId)->update([
                        'principal_due' => 0.0,
                        'paid_amount' => min((float) $row->paid_amount, $paidCap),
                        'status' => 'paid',
                        'paid_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        DB::table('loan_applications')->where('id', $loanId)->update([
            'outstanding_principal' => $newOutstanding,
            'updated_at' => now(),
        ]);

        // 4. Close loan if fully paid, or recalculate remaining unpaid installments on the reduced principal
        if ($newOutstanding <= 0.005) {
            DB::table('loan_installments')
                ->where('loan_id', $loanId)
                ->where('status', '!=', 'paid')
                ->update([
                    'principal_due' => 0.0,
                    'status' => 'paid',
                    'paid_at' => now(),
                    'updated_at' => now(),
                ]);
            DB::table('loan_applications')->where('id', $loanId)->update([
                'outstanding_principal' => 0.0,
                'next_due_on' => null,
                'status' => 'closed',
                'updated_at' => now(),
            ]);
        } else {
            self::recalculateRemainingSchedule($loanId);
        }

        return [
            'principal' => round($principalApplied, 2),
            'interest' => round($interestApplied, 2),
            'penalty' => round($penaltyApplied, 2),
            'unallocated' => $unallocated,
        ];
    }

    /**
     * Recalculates remaining unpaid installments from current outstanding_principal, rate, and repayment_mode.
     * Already-paid installments and original due dates are preserved.
     */
    public static function recalculateRemainingSchedule(int $loanId): array
    {
        $loan = DB::table('loan_applications')->where('id', $loanId)->lockForUpdate()->firstOrFail();
        $monthlyRate = self::effectiveMonthlyRate($loan);
        $frequency = $loan->emi_frequency ?: 'monthly';
        $mode = in_array($loan->repayment_mode ?? 'standard_emi', ['standard_emi', 'interest_only', 'flexible_part'], true)
            ? $loan->repayment_mode
            : 'standard_emi';
        $periodRate = self::periodRate($monthlyRate, $frequency, 'monthly');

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
            $isInterestOnlySchedule = in_array($mode, ['interest_only', 'flexible_part'], true);

            if ($isInterestOnlySchedule) {
                $emiEstimate = round($principalBase * $periodRate, 2);
                $idx = 0;
                foreach ($openInstallments as $inst) {
                    $idx++;
                    $interest = round($principalBase * $periodRate, 2);
                    $principalDue = $idx === $periods ? round($principalBase, 2) : 0.0;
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
            } else {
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
            }

            $nextOpen = DB::table('loan_installments')
                ->where('loan_id', $loanId)
                ->where('status', '!=', 'paid')
                ->orderBy('installment_no')
                ->first();

            DB::table('loan_applications')->where('id', $loanId)->update([
                'next_due_on' => $nextOpen?->due_on,
                'status' => ($nextOpen || (float) $loan->outstanding_principal > 0) ? $loan->status : 'closed',
                'updated_at' => now(),
            ]);
        }

        return [
            'repayment_mode' => $mode,
            'recalculated_installments' => $recalculatedCount,
            'emi_estimate' => $emiEstimate,
        ];
    }

    /**
     * Updates an existing loan's per-month rate (% p.m.), method, or repayment mode and recalculates remaining unpaid EMIs.
     * Already-paid EMIs, existing due dates, and accrued penalties are preserved.
     */
    public static function updateRateAndRecalculateRemaining(
        int $loanId,
        float $monthlyRate,
        ?string $interestMethod = null,
        ?string $repaymentMode = null
    ): array {
        return DB::transaction(function () use ($loanId, $monthlyRate, $interestMethod, $repaymentMode) {
            $loan = DB::table('loan_applications')->where('id', $loanId)->lockForUpdate()->firstOrFail();
            if (in_array($loan->status, ['closed', 'rejected'], true)) {
                throw new \InvalidArgumentException('Closed or rejected loans cannot have their interest rate modified.');
            }

            $method = in_array($interestMethod, ['simple', 'compound'], true)
                ? $interestMethod
                : ($loan->interest_method ?? 'simple');
            $mode = in_array($repaymentMode, ['standard_emi', 'interest_only', 'flexible_part'], true)
                ? $repaymentMode
                : ($loan->repayment_mode ?? 'standard_emi');
            $annualRate = round($monthlyRate * 12, 3);

            DB::table('loan_applications')->where('id', $loanId)->update([
                'monthly_interest_rate' => round($monthlyRate, 3),
                'interest_rate_unit' => 'monthly',
                'annual_interest_rate' => $annualRate,
                'interest_method' => $method,
                'repayment_mode' => $mode,
                'updated_at' => now(),
            ]);

            $calc = self::recalculateRemainingSchedule($loanId);

            return [
                'loan_id' => $loanId,
                'monthly_interest_rate' => round($monthlyRate, 3),
                'annual_interest_rate' => $annualRate,
                'interest_method' => $method,
                'repayment_mode' => $mode,
                'recalculated_installments' => $calc['recalculated_installments'],
                'emi_estimate' => $calc['emi_estimate'],
            ];
        });
    }
}
