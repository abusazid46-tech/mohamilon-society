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
            'rd_dues' => self::syncRdDues(),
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
     * Computes RD dues and installment schedules strictly READ-ONLY without modifying database tables.
     */
    public static function readOnlyRdDues(?int $memberId = null, ?int $accountId = null): array
    {
        $todayStr = today()->toDateString();
        $today = today();

        $accountsQuery = DB::table('accounts')
            ->join('schemes', 'schemes.id', '=', 'accounts.scheme_id')
            ->join('members', 'members.id', '=', 'accounts.member_id')
            ->join('users', 'users.id', '=', 'members.user_id')
            ->where('schemes.type', 'rd')
            ->where('accounts.status', 'active')
            ->select(
                'accounts.*',
                'schemes.name as scheme_name',
                'schemes.deposit_frequency',
                'schemes.term_months',
                'members.member_no',
                'users.name as member_name',
                'users.phone'
            );

        if ($memberId !== null) {
            $accountsQuery->where('accounts.member_id', $memberId);
        }
        if ($accountId !== null) {
            $accountsQuery->where('accounts.id', $accountId);
        }

        $rdAccounts = $accountsQuery->get();
        if ($rdAccounts->isEmpty()) {
            return [
                'summary' => ['due_count' => 0, 'total_due_amount' => 0.0, 'overdue_count' => 0],
                'by_account' => collect(),
                'due_installments' => collect(),
                'all_installments' => collect(),
            ];
        }

        $accIds = $rdAccounts->pluck('id')->all();
        $existingRowsByAcc = DB::table('rd_installments')
            ->whereIn('account_id', $accIds)
            ->orderBy('installment_no')
            ->get()
            ->groupBy('account_id');

        $missingAccIds = $rdAccounts
            ->filter(fn ($acc) => !$existingRowsByAcc->has($acc->id) || $existingRowsByAcc->get($acc->id)->isEmpty())
            ->pluck('id')
            ->all();

        $creditsByAcc = collect();
        $interestByAcc = collect();
        $debitsByAcc = collect();
        $depositEntriesByAcc = collect();

        if (!empty($missingAccIds)) {
            $creditsByAcc = DB::table('ledger_entries')
                ->whereIn('account_id', $missingAccIds)
                ->where('status', 'posted')
                ->where('direction', 'credit')
                ->select('account_id', DB::raw('COALESCE(SUM(amount), 0) as total_credits'))
                ->groupBy('account_id')
                ->pluck('total_credits', 'account_id');

            $interestByAcc = DB::table('interest_postings')
                ->whereIn('account_id', $missingAccIds)
                ->select('account_id', DB::raw('COALESCE(SUM(interest_amount), 0) as total_interest'))
                ->groupBy('account_id')
                ->pluck('total_interest', 'account_id');

            $debitsByAcc = DB::table('ledger_entries')
                ->whereIn('account_id', $missingAccIds)
                ->where('status', 'posted')
                ->where('direction', 'debit')
                ->select('account_id', DB::raw('COALESCE(SUM(amount), 0) as total_debits'))
                ->groupBy('account_id')
                ->pluck('total_debits', 'account_id');

            $depositEntriesByAcc = DB::table('ledger_entries')
                ->whereIn('account_id', $missingAccIds)
                ->where('status', 'posted')
                ->where('direction', 'credit')
                ->where('description', 'not like', 'Interest posting%')
                ->where('description', 'not like', 'Auto-accrued interest%')
                ->where('description', 'not like', 'Auto Simple Interest%')
                ->where('description', 'not like', 'Auto Compound Interest%')
                ->where('description', 'not like', 'Simple Interest (%')
                ->where('description', 'not like', 'Compound Interest (%')
                ->where('description', 'not like', 'Loan Disbursement%')
                ->select('account_id', 'amount', 'posted_at')
                ->orderBy('posted_at')
                ->orderBy('id')
                ->get()
                ->groupBy('account_id');
        }

        $allInstallments = collect();
        $byAccount = [];

        foreach ($rdAccounts as $rd) {
            $accInstallments = collect();
            $realRows = $existingRowsByAcc->get($rd->id);

            if ($realRows && $realRows->isNotEmpty()) {
                foreach ($realRows as $row) {
                    $remaining = max(0.0, round((float) $row->amount_due + (float) $row->penalty_due - (float) $row->paid_amount, 2));
                    $status = $row->status;
                    $daysOverdue = 0;
                    if ($status !== 'paid' && $remaining > 0) {
                        if ($row->due_on < $todayStr) {
                            $status = 'overdue';
                            $daysOverdue = Carbon::parse($row->due_on)->diffInDays($today);
                        } elseif ($row->due_on === $todayStr && $status === 'scheduled') {
                            $status = 'due';
                        }
                    }
                    $accInstallments->push((object) [
                        'id' => $row->id,
                        'is_virtual' => false,
                        'account_id' => $rd->id,
                        'account_no' => $rd->account_no,
                        'member_id' => $rd->member_id,
                        'name' => $rd->member_name,
                        'member_no' => $rd->member_no,
                        'phone' => $rd->phone,
                        'installment_no' => (int) $row->installment_no,
                        'due_on' => $row->due_on,
                        'amount_due' => (float) $row->amount_due,
                        'penalty_due' => (float) $row->penalty_due,
                        'paid_amount' => (float) $row->paid_amount,
                        'remaining_due' => $remaining,
                        'status' => $status,
                        'days_overdue' => $daysOverdue,
                        'paid_at' => $row->paid_at,
                    ]);
                }
            } else {
                $instAmt = (float) ($rd->monthly_commitment > 0 ? $rd->monthly_commitment : $rd->principal);
                if ($instAmt > 0) {
                    $freq = strtolower((string) ($rd->deposit_frequency ?: 'monthly'));
                    $isDaily = in_array($freq, ['daily', 'day'], true);

                    $depositEntries = ($depositEntriesByAcc->get($rd->id) ?? collect())->values();
                    $earliestDepositStr = $depositEntries->isNotEmpty()
                        ? Carbon::parse($depositEntries->first()->posted_at)->toDateString()
                        : null;
                    $openedStr = $rd->opened_on ?: Carbon::parse($rd->created_at)->toDateString();
                    $startStr = $openedStr;
                    if ($earliestDepositStr && $earliestDepositStr < $openedStr) {
                        $daysBeforeOpened = Carbon::parse($earliestDepositStr)->startOfDay()->diffInDays(Carbon::parse($openedStr)->startOfDay());
                        // Only pull start earlier for genuinely backdated historical ledgers (> 28 days before opened_on)
                        if ($daysBeforeOpened > 28) {
                            $startStr = $earliestDepositStr;
                        }
                    }
                    $start = Carbon::parse($startStr)->startOfDay();

                    $termMonths = (int) ($rd->term_months ?: 0);
                    if ($isDaily) {
                        if ($termMonths > 0) {
                            $n = $termMonths === 12 ? 365 : ($termMonths * 30);
                        } elseif ($rd->matures_on) {
                            $n = max(30, min(730, $start->diffInDays(Carbon::parse($rd->matures_on)) + 1));
                        } else {
                            $n = 365;
                        }
                    } else {
                        if ($termMonths > 0) {
                            $n = $termMonths;
                        } elseif ($rd->matures_on) {
                            $end = Carbon::parse($rd->matures_on)->startOfDay();
                            $n = max(12, (int) round($start->diffInMonths($end)));
                            if ($n === 11 && $start->diffInDays($end) >= 330) {
                                $n = 12;
                            }
                        } else {
                            $n = 12;
                        }
                    }

                    $netPrincipal = max(0.0, round(
                        (float) ($creditsByAcc->get($rd->id) ?? 0)
                        - (float) ($interestByAcc->get($rd->id) ?? 0)
                        - (float) ($debitsByAcc->get($rd->id) ?? 0),
                        2
                    ));

                    // Build deposit chunks matching net principal for accurate paid_at dates
                    $slices = [];
                    $remToMatch = $netPrincipal;
                    foreach ($depositEntries as $de) {
                        if ($remToMatch <= 0) {
                            break;
                        }
                        $take = min($remToMatch, (float) $de->amount);
                        if ($take > 0) {
                            $slices[] = ['rem' => round($take, 2), 'paid_at' => $de->posted_at];
                            $remToMatch = round($remToMatch - $take, 2);
                        }
                    }
                    if ($remToMatch > 0.009) {
                        $slices[] = ['rem' => $remToMatch, 'paid_at' => $openedStr];
                    }

                    $sliceIdx = 0;
                    for ($i = 1; $i <= $n; $i++) {
                        $dueOn = $isDaily
                            ? $start->copy()->addDays($i - 1)->toDateString()
                            : $start->copy()->addMonthsNoOverflow($i - 1)->toDateString();

                        // Optimization: only build virtual rows up to 31 upcoming scheduled periods past today for daily RDs
                        if ($isDaily && $dueOn > $todayStr && $i > 1) {
                            $daysAhead = $today->diffInDays(Carbon::parse($dueOn));
                            if ($daysAhead > 15 && $sliceIdx >= count($slices)) {
                                break;
                            }
                        }

                        $paid = 0.0;
                        $paidAt = null;
                        while ($paid + 0.009 < $instAmt && $sliceIdx < count($slices)) {
                            $need = round($instAmt - $paid, 2);
                            $avail = $slices[$sliceIdx]['rem'];
                            if ($avail <= 0) {
                                $sliceIdx++;
                                continue;
                            }
                            $alloc = min($need, $avail);
                            $paid = round($paid + $alloc, 2);
                            $paidAt = $slices[$sliceIdx]['paid_at'];
                            $slices[$sliceIdx]['rem'] = round($avail - $alloc, 2);
                            if ($slices[$sliceIdx]['rem'] <= 0.009) {
                                $sliceIdx++;
                            }
                        }

                        $remaining = max(0.0, round($instAmt - $paid, 2));
                        $daysOverdue = 0;
                        if ($remaining <= 0.009) {
                            $status = 'paid';
                            $paid = round($instAmt, 2);
                            $remaining = 0.0;
                        } elseif ($dueOn < $todayStr) {
                            $status = 'overdue';
                            $daysOverdue = Carbon::parse($dueOn)->diffInDays($today);
                        } elseif ($dueOn === $todayStr) {
                            $status = 'due';
                        } elseif ($paid > 0) {
                            $status = 'partial';
                        } else {
                            $status = 'scheduled';
                        }

                        $accInstallments->push((object) [
                            'id' => null,
                            'is_virtual' => true,
                            'account_id' => $rd->id,
                            'account_no' => $rd->account_no,
                            'member_id' => $rd->member_id,
                            'name' => $rd->member_name,
                            'member_no' => $rd->member_no,
                            'phone' => $rd->phone,
                            'installment_no' => $i,
                            'due_on' => $dueOn,
                            'amount_due' => round($instAmt, 2),
                            'penalty_due' => 0.0,
                            'paid_amount' => $paid,
                            'remaining_due' => $remaining,
                            'status' => $status,
                            'days_overdue' => $daysOverdue,
                            'paid_at' => $paidAt,
                        ]);
                    }
                }
            }

            $accDue = $accInstallments->filter(fn ($inst) =>
                in_array($inst->status, ['due', 'overdue'], true)
                || ($inst->status === 'partial' && $inst->due_on <= $todayStr)
            );
            $byAccount[$rd->id] = (object) [
                'account_id' => $rd->id,
                'total_due' => round((float) $accDue->sum('remaining_due'), 2),
                'due_count' => $accDue->count(),
                'overdue_count' => $accDue->where('status', 'overdue')->count(),
            ];

            foreach ($accInstallments as $inst) {
                $allInstallments->push($inst);
            }
        }

        $dueInstallments = $allInstallments
            ->filter(fn ($inst) =>
                in_array($inst->status, ['due', 'overdue'], true)
                || ($inst->status === 'partial' && $inst->due_on <= $todayStr)
            )
            ->sortBy([
                fn ($a, $b) => ($a->status === 'overdue' ? 0 : ($a->status === 'due' ? 1 : 2)) <=> ($b->status === 'overdue' ? 0 : ($b->status === 'due' ? 1 : 2)),
                fn ($a, $b) => strcmp($a->due_on, $b->due_on),
                fn ($a, $b) => $a->installment_no <=> $b->installment_no,
            ])
            ->values();

        return [
            'summary' => [
                'due_count' => $dueInstallments->count(),
                'total_due_amount' => round((float) $dueInstallments->sum('remaining_due'), 2),
                'overdue_count' => $dueInstallments->where('status', 'overdue')->count(),
            ],
            'by_account' => collect($byAccount),
            'due_installments' => $dueInstallments,
            'all_installments' => $allInstallments->sortBy([
                fn ($a, $b) => ($a->status === 'overdue' ? 0 : ($a->status === 'due' ? 1 : ($a->status === 'partial' ? 2 : ($a->status === 'scheduled' ? 3 : 4))))
                    <=> ($b->status === 'overdue' ? 0 : ($b->status === 'due' ? 1 : ($b->status === 'partial' ? 2 : ($b->status === 'scheduled' ? 3 : 4)))),
                fn ($a, $b) => strcmp($a->due_on, $b->due_on),
                fn ($a, $b) => $a->installment_no <=> $b->installment_no,
            ])->values(),
        ];
    }

    /**
     * Computes due and overdue Loan EMIs strictly READ-ONLY without modifying database tables.
     */
    public static function readOnlyLoanDues(?int $memberId = null): array
    {
        $todayStr = today()->toDateString();
        $today = today();

        $q = DB::table('loan_installments')
            ->join('loan_applications', 'loan_applications.id', '=', 'loan_installments.loan_id')
            ->leftJoin('members', 'members.id', '=', 'loan_applications.member_id')
            ->leftJoin('users', 'users.id', '=', 'members.user_id')
            ->where('loan_installments.status', '!=', 'paid')
            ->where(function ($sub) use ($todayStr) {
                $sub->whereIn('loan_installments.status', ['due', 'overdue'])
                    ->orWhere(function ($q2) use ($todayStr) {
                        $q2->whereIn('loan_installments.status', ['scheduled', 'partial'])
                           ->whereDate('loan_installments.due_on', '<=', $todayStr);
                    });
            })
            ->select(
                'loan_installments.*',
                'loan_applications.application_no',
                'loan_applications.loan_category',
                'loan_applications.outstanding_principal',
                'loan_applications.member_id',
                DB::raw("COALESCE(users.name, loan_applications.borrower_name) as name"),
                DB::raw("COALESCE(users.phone, loan_applications.borrower_phone) as phone"),
                DB::raw("COALESCE(members.member_no, 'NON-MEMBER') as member_no")
            )
            ->orderBy('loan_installments.due_on')
            ->limit(200);

        if ($memberId !== null) {
            $q->where('loan_applications.member_id', $memberId);
        }

        $rows = $q->get()->map(function ($row) use ($todayStr, $today) {
            $payable = round((float) $row->principal_due + (float) $row->interest_due + (float) $row->penalty_due, 2);
            $outstanding = max(0.0, round($payable - (float) $row->paid_amount, 2));
            $daysOverdue = $row->due_on < $todayStr ? Carbon::parse($row->due_on)->diffInDays($today) : 0;
            $row->total_payable = $payable;
            $row->total_outstanding = $outstanding;
            $row->days_overdue = $daysOverdue;
            if ($daysOverdue > 0) {
                $row->status = 'overdue';
            } elseif ($row->status === 'scheduled' && $row->due_on <= $todayStr) {
                $row->status = 'due';
            }
            return $row;
        });

        return [
            'summary' => [
                'due_count' => $rows->count(),
                'total_due_amount' => round((float) $rows->sum('total_outstanding'), 2),
                'overdue_count' => $rows->where('days_overdue', '>', 0)->count(),
                'earliest_due_on' => $rows->min('due_on'),
            ],
            'installments' => $rows,
        ];
    }

    public static function syncRdDues(): array
    {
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
