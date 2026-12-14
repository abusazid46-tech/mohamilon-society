<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class DepositCalculator
{
    /**
     * Calculates Fixed Deposit (FD) maturity date, profit, and maturity amount using Simple or Compound Interest.
     */
    public static function calculateFd(
        float $principal,
        float $annualRate,
        int $tenureMonths,
        ?string $openingDate = null,
        string $interestMethod = 'simple'
    ): array {
        $startDate = Carbon::parse($openingDate ?: today());
        $maturityDate = $startDate->copy()->addMonthsNoOverflow($tenureMonths);
        $method = strtolower($interestMethod) === 'compound' ? 'compound' : 'simple';

        $t = $tenureMonths / 12;
        if ($method === 'compound') {
            // Quarterly Compound Interest formula: P * (1 + r / 400)^(4 * t)
            $quarters = 4 * $t;
            $maturityAmount = round($principal * pow(1 + ($annualRate / 400), $quarters), 2);
            $profit = round($maturityAmount - $principal, 2);
        } else {
            // Simple interest formula: Interest = P * (r / 100) * (t / 12)
            $profit = round($principal * ($annualRate / 100) * $t, 2);
            $maturityAmount = round($principal + $profit, 2);
        }

        return [
            'principal' => round($principal, 2),
            'annual_rate' => $annualRate,
            'interest_method' => $method,
            'tenure_months' => $tenureMonths,
            'opened_on' => $startDate->toDateString(),
            'matures_on' => $maturityDate->toDateString(),
            'profit' => $profit,
            'maturity_amount' => $maturityAmount,
        ];
    }

    /**
     * Calculates FD Premature Closure values with applicable early withdrawal rate deduction.
     */
    public static function calculateFdPrematureClosure(
        float $principal,
        float $originalRate,
        string $openedOn,
        ?string $closedOn = null,
        float $penaltyDeduction = 1.0
    ): array {
        $start = Carbon::parse($openedOn);
        $end = Carbon::parse($closedOn ?: today());
        $daysHeld = max(0, $start->diffInDays($end));
        $effectiveRate = max(0, $originalRate - $penaltyDeduction);

        // Simple day-count pro-rated earned interest
        $earnedInterest = round($principal * ($effectiveRate / 100) * ($daysHeld / 365), 2);
        $totalPayable = round($principal + $earnedInterest, 2);

        return [
            'principal' => $principal,
            'days_held' => $daysHeld,
            'effective_rate' => $effectiveRate,
            'penalty_rate_deducted' => $penaltyDeduction,
            'earned_interest' => $earnedInterest,
            'closure_amount' => $totalPayable,
        ];
    }

    /**
     * Calculates projected RD total principal, profit, and maturity amount without persisting rows.
     */
    public static function calculateRdSummary(
        float $installmentAmount,
        int $installmentsCount,
        float $annualRate,
        string $frequency = 'monthly',
        string $interestMethod = 'simple'
    ): array {
        $n = max(1, $installmentsCount);
        $isDaily = in_array(strtolower($frequency), ['daily', 'day'], true);
        $method = strtolower($interestMethod) === 'compound' ? 'compound' : 'simple';
        $totalPrincipal = round($installmentAmount * $n, 2);

        if ($method === 'compound') {
            $maturityVal = 0.0;
            $qRate = $annualRate / 400;
            for ($i = 1; $i <= $n; $i++) {
                $quartersRemaining = $isDaily
                    ? (4 * (($n - $i + 1) / 365))
                    : (($n - $i + 1) / 3);
                $maturityVal += $installmentAmount * pow(1 + $qRate, $quartersRemaining);
            }
            $maturityAmount = round($maturityVal, 2);
            $profit = round($maturityAmount - $totalPrincipal, 2);
        } elseif ($isDaily) {
            // Day-wise simple interest formula: P * [n(n + 1) / (2 * 365)] * (r / 100)
            $profit = round($installmentAmount * (($n * ($n + 1)) / 730) * ($annualRate / 100), 2);
            $maturityAmount = round($totalPrincipal + $profit, 2);
        } else {
            // Monthly simple interest formula: P * [n(n + 1) / (2 * 12)] * (r / 100)
            $profit = round($installmentAmount * (($n * ($n + 1)) / 24) * ($annualRate / 100), 2);
            $maturityAmount = round($totalPrincipal + $profit, 2);
        }

        return [
            'total_principal' => $totalPrincipal,
            'profit' => $profit,
            'maturity_amount' => $maturityAmount,
            'installments_count' => $n,
            'frequency' => $isDaily ? 'daily' : 'monthly',
            'interest_method' => $method,
        ];
    }

    /**
     * Generates and persists an RD installment schedule (Section 5).
     * Supports both 'monthly' and 'daily' recurring deposit frequencies.
     */
    public static function generateRdSchedule(
        int $accountId,
        float $installmentAmount,
        int $tenure,
        float $annualRate,
        ?string $startDate = null,
        string $frequency = 'monthly',
        ?int $tenureDays = null,
        string $interestMethod = 'simple'
    ): array {
        $start = Carbon::parse($startDate ?: today());
        DB::table('rd_installments')->where('account_id', $accountId)->delete();

        $isDaily = in_array(strtolower($frequency), ['daily', 'day'], true);
        $method = strtolower($interestMethod) === 'compound' ? 'compound' : 'simple';
        $n = $isDaily
            ? ($tenureDays ?: ($tenure <= 12 ? ($tenure === 12 ? 365 : $tenure * 30) : $tenure))
            : $tenure;

        $summary = self::calculateRdSummary($installmentAmount, $n, $annualRate, $frequency, $method);
        $totalPrincipal = $summary['total_principal'];
        $profit = $summary['profit'];
        $maturityAmount = $summary['maturity_amount'];

        if ($isDaily) {
            $maturityDate = $start->copy()->addDays($n);

            $installments = [];
            for ($i = 1; $i <= $n; $i++) {
                $dueOn = $start->copy()->addDays($i - 1)->toDateString();
                $installments[] = [
                    'account_id' => $accountId,
                    'installment_no' => $i,
                    'due_on' => $dueOn,
                    'amount_due' => round($installmentAmount, 2),
                    'penalty_due' => 0,
                    'paid_amount' => 0,
                    'status' => 'scheduled',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            foreach (array_chunk($installments, 150) as $chunk) {
                DB::table('rd_installments')->insert($chunk);
            }
        } else {
            $maturityDate = $start->copy()->addMonthsNoOverflow($n);

            $installments = [];
            $currentDate = $start->copy();

            for ($i = 1; $i <= $n; $i++) {
                $dueOn = $currentDate->toDateString();
                $installments[] = [
                    'account_id' => $accountId,
                    'installment_no' => $i,
                    'due_on' => $dueOn,
                    'amount_due' => round($installmentAmount, 2),
                    'penalty_due' => 0,
                    'paid_amount' => 0,
                    'status' => 'scheduled',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $currentDate->addMonthNoOverflow();
            }

            foreach (array_chunk($installments, 150) as $chunk) {
                DB::table('rd_installments')->insert($chunk);
            }
        }

        // Update the master account with calculated maturity and commitments
        DB::table('accounts')->where('id', $accountId)->update([
            'principal' => $totalPrincipal,
            'maturity_amount' => $maturityAmount,
            'monthly_commitment' => round($installmentAmount, 2),
            'interest_method' => $method,
            'opened_on' => $start->toDateString(),
            'matures_on' => $maturityDate->toDateString(),
            'updated_at' => now(),
        ]);

        return [
            'total_principal' => $totalPrincipal,
            'profit' => $profit,
            'maturity_amount' => $maturityAmount,
            'installments_count' => $n,
            'matures_on' => $maturityDate->toDateString(),
            'frequency' => $isDaily ? 'daily' : 'monthly',
            'interest_method' => $method,
        ];
    }
}
