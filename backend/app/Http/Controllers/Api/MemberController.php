<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CreditScore;
use App\Services\FinancialAutomation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;

class MemberController extends Controller
{
    private function member(Request $request): object
    {
        return DB::table('members')->where('user_id', $request->user()->id)->firstOrFail();
    }

    private function audit(Request $request, string $action, string $type, ?int $id, array $after = []): void
    {
        DB::table('audit_logs')->insert([
            'actor_id' => $request->user()?->id, 'action' => $action, 'entity_type' => $type,
            'entity_id' => $id, 'after' => json_encode($after), 'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500), 'created_at' => now(),
        ]);
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120', 'phone' => 'required|regex:/^[6-9][0-9]{9}$/|unique:users,phone',
            'email' => 'nullable|email|unique:users,email', 'mpin' => 'required|digits:6',
            'address' => 'required|string|max:1000', 'nominee_name' => 'required|string|max:120',
            'occupation' => 'nullable|string|max:120', 'aadhaar' => 'required|digits:12',
            'pan' => 'nullable|regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/',
        ]);
        return DB::transaction(function () use ($data, $request) {
            $user = User::create([
                'name' => $data['name'], 'email' => $data['email'] ?? null, 'phone' => $data['phone'],
                'password' => Hash::make(Str::random(48)), 'mpin_hash' => Hash::make($data['mpin']),
                'role' => 'member', 'status' => 'pending',
            ]);
            $memberNo = 'MS-'.now()->format('Y').'-'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT);
            $id = DB::table('members')->insertGetId([
                'user_id' => $user->id, 'member_no' => $memberNo, 'address' => $data['address'],
                'nominee_name' => $data['nominee_name'], 'occupation' => $data['occupation'] ?? null,
                'aadhaar_last4' => substr($data['aadhaar'], -4),
                'pan_last4' => isset($data['pan']) ? substr($data['pan'], -4) : null,
                'kyc_status' => 'pending', 'mcs_score' => 500, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($request, 'member.registered', 'member', $id);
            return response()->json(['message' => 'Registration received for staff approval', 'member_no' => $memberNo], 201);
        });
    }

    public function login(Request $request)
    {
        $data = $request->validate(['phone' => 'required|string', 'mpin' => 'required|string', 'device_name' => 'required|string|max:100']);
        $digits = preg_replace('/\D/', '', $data['phone']);
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        $user = User::where('phone', $digits)->orWhere('phone', trim($data['phone']))->first();
        if (! $user || empty($user->mpin_hash) || ! Hash::check(trim($data['mpin']), $user->mpin_hash)) {
            return response()->json(['message' => 'Invalid phone or MPIN'], 422);
        }
        if ($user->status !== 'active') {
            return response()->json(['message' => 'Membership is not active', 'status' => $user->status], 403);
        }
        $plain = Str::random(80);
        DB::table('api_tokens')->insert([
            'user_id' => $user->id, 'token_hash' => hash('sha256', $plain),
            'device_name' => $data['device_name'], 'expires_at' => now()->addDays(30),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $user->update(['last_login_at' => now()]);
        return ['token' => $plain, 'token_type' => 'Bearer', 'expires_at' => now()->addDays(30)->toIso8601String()];
    }

    public function logout(Request $request)
    {
        DB::table('api_tokens')->where('token_hash', hash('sha256', (string) $request->bearerToken()))->delete();
        return response()->noContent();
    }

    public function me(Request $request)
    {
        return ['user' => $request->user()->only(['id','name','phone','email','status']), 'member' => $this->member($request)];
    }

    public function schemes()
    {
        return DB::table('schemes')->where('active', true)->orderBy('type')->get();
    }

    public function dashboard(Request $request)
    {
        $member = $this->member($request);
        $score = CreditScore::recalculate($member->id);

        $rdDues = FinancialAutomation::readOnlyRdDues($member->id);
        $rdDuesMap = $rdDues['by_account'];
        $rdDueSummary = (object) $rdDues['summary'];

        $loanDues = FinancialAutomation::readOnlyLoanDues($member->id);
        $loanDueSummary = (object) $loanDues['summary'];

        $defaultRateExpr = $member->default_interest_rate !== null
            ? (float) $member->default_interest_rate
            : 'NULL';

        $accounts = DB::table('accounts')->join('schemes', 'schemes.id', '=', 'accounts.scheme_id')
            ->where('member_id', $member->id)
            ->select('accounts.*', 'schemes.name as scheme_name', 'schemes.type as scheme_type',
                'schemes.code as scheme_code', 'schemes.deposit_frequency', 'schemes.term_months',
                DB::raw("COALESCE(accounts.custom_interest_rate, {$defaultRateExpr}, schemes.annual_rate) as effective_interest_rate"),
                DB::raw("COALESCE(accounts.interest_method, '" . ($member->interest_method ?? 'simple') . "', 'simple') as interest_method"))
            ->get()
            ->map(function ($acc) use ($rdDuesMap) {
                $dueInfo = $rdDuesMap->get($acc->id);
                $acc->total_due = $dueInfo ? (float) $dueInfo->total_due : 0.0;
                $acc->due_count = $dueInfo ? (int) $dueInfo->due_count : 0;
                return $acc;
            });

        $payments = DB::table('payments')->join('accounts', 'accounts.id', '=', 'payments.account_id')
            ->where('accounts.member_id', $member->id)
            ->select('payments.*', 'accounts.account_no')->latest('payments.id')->get();
        $totalSavings = (float) $accounts->where('status', 'active')->sum('balance');
        $fdBalance = (float) $accounts->where('scheme_type', 'fd')->where('status', 'active')->sum('balance');
        $rdBalance = (float) $accounts->where('scheme_type', 'rd')->where('status', 'active')->sum('balance');
        $savingsBalance = (float) $accounts->where('scheme_type', 'savings')->where('status', 'active')->sum('balance');
        $kycRejection = DB::table('kyc_documents')->where('member_id', $member->id)->where('status', 'rejected')->latest('id')->first();

        // Compute running balance per account for all ledger entries
        $allLedgerEntries = DB::table('ledger_entries')
            ->join('accounts', 'accounts.id', '=', 'ledger_entries.account_id')
            ->where('accounts.member_id', $member->id)
            ->where('ledger_entries.status', 'posted')
            ->select('ledger_entries.*', 'accounts.account_no')
            ->orderBy('ledger_entries.posted_at', 'asc')
            ->orderBy('ledger_entries.id', 'asc')
            ->get();

        $accountRunningBalances = [];
        $computedLedger = $allLedgerEntries->map(function ($entry) use (&$accountRunningBalances) {
            $accId = $entry->account_id;
            if (!isset($accountRunningBalances[$accId])) {
                $accountRunningBalances[$accId] = 0.0;
            }
            $amt = (float) $entry->amount;
            if ($entry->direction === 'credit') {
                $accountRunningBalances[$accId] += $amt;
            } else {
                $accountRunningBalances[$accId] -= $amt;
            }
            $entry->running_balance = round($accountRunningBalances[$accId], 2);
            return $entry;
        });

        $recentLedger = $computedLedger->sortByDesc('id')->take(50)->values();
        $withdrawals = $computedLedger->where('direction', 'debit')->sortByDesc('id')->take(50)->values();

        return [
            'profile' => [
                'name' => $request->user()->name, 'member_no' => $member->member_no, 'phone' => $request->user()->phone,
                'email' => $request->user()->email, 'address' => $member->address, 'nominee' => $member->nominee_name,
                'occupation' => $member->occupation, 'kyc_status' => $member->kyc_status,
                'kyc_rejection_note' => $kycRejection ? $kycRejection->review_note : null,
                'total_balance' => (string) $totalSavings,
                'savings_balance' => (string) $savingsBalance,
                'fd_balance' => (string) $fdBalance,
                'rd_balance' => (string) $rdBalance,
                'rd_due_amount' => (float) ($rdDueSummary?->total_due_amount ?? 0),
                'rd_due_count' => (int) ($rdDueSummary?->due_count ?? 0),
                'rd_overdue_count' => (int) ($rdDueSummary?->overdue_count ?? 0),
                'loan_due_amount' => (float) ($loanDueSummary?->total_due_amount ?? 0),
                'loan_due_count' => (int) ($loanDueSummary?->due_count ?? 0),
                'loan_overdue_count' => (int) ($loanDueSummary?->overdue_count ?? 0),
                'next_loan_due_on' => $loanDueSummary?->earliest_due_on ?? null,
                'active_accounts' => $accounts->where('status', 'active')->count(),
                'mcs_score' => $score, 'maximum_loan' => round($totalSavings * .85, 2),
                'interest_method' => $member->interest_method ?? 'simple',
            ],
            'accounts' => $accounts, 'payments' => $payments,
            'receipts' => DB::table('receipts')->where('member_id', $member->id)->latest('id')->limit(50)->get(),
            'loans' => DB::table('loan_applications')->where('member_id', $member->id)->latest()->get()->map(function ($loan) {
                $loan->monthly_interest_rate = $loan->monthly_interest_rate !== null
                    ? (float) $loan->monthly_interest_rate
                    : ($loan->annual_interest_rate !== null ? round((float) $loan->annual_interest_rate / 12, 2) : \App\Services\LoanSchedule::defaultMonthlyRate((string) $loan->loan_type));
                $loan->repayment_mode = $loan->repayment_mode ?? 'standard_emi';
                $nextOpen = DB::table('loan_installments')->where('loan_id', $loan->id)->where('status', '!=', 'paid')->orderBy('installment_no')->first();
                $loan->current_interest_due = $nextOpen
                    ? max(0.0, round((float) $nextOpen->interest_due - min((float) $nextOpen->interest_due, max(0.0, (float) $nextOpen->paid_amount - (float) $nextOpen->penalty_due)), 2))
                    : round(((float) ($loan->outstanding_principal ?? 0)) * ($loan->monthly_interest_rate / 100), 2);
                $loan->current_penalty_due = $nextOpen
                    ? max(0.0, round((float) $nextOpen->penalty_due - min((float) $nextOpen->penalty_due, (float) $nextOpen->paid_amount), 2))
                    : 0.0;
                return $loan;
            }),
            'installments' => DB::table('loan_installments')->join('loan_applications','loan_applications.id','=','loan_installments.loan_id')
                ->where('loan_applications.member_id',$member->id)
                ->select('loan_installments.*','loan_applications.application_no')
                ->orderBy('due_on')->limit(200)->get()
                ->map(function ($inst) {
                    $todayStr = today()->toDateString();
                    if ($inst->status !== 'paid') {
                        if ($inst->due_on < $todayStr) {
                            $inst->status = 'overdue';
                        } elseif ($inst->due_on === $todayStr && $inst->status === 'scheduled') {
                            $inst->status = 'due';
                        }
                    }
                    return $inst;
                })
                ->sortBy([
                    fn ($a, $b) => ($a->status === 'overdue' ? 0 : ($a->status === 'due' ? 1 : ($a->status === 'partial' ? 2 : ($a->status === 'scheduled' ? 3 : 4))))
                        <=> ($b->status === 'overdue' ? 0 : ($b->status === 'due' ? 1 : ($b->status === 'partial' ? 2 : ($b->status === 'scheduled' ? 3 : 4)))),
                    fn ($a, $b) => strcmp($a->due_on, $b->due_on),
                ])->values(),
            'repayments' => DB::table('loan_repayments')->join('loan_applications','loan_applications.id','=','loan_repayments.loan_id')
                ->where('loan_applications.member_id',$member->id)
                ->select('loan_repayments.*','loan_applications.application_no')->latest('loan_repayments.id')->get(),
            'notifications' => DB::table('member_notifications')->where('user_id',$request->user()->id)
                ->latest('id')->limit(50)->get(),
            'rd_installments' => $rdDues['all_installments']->take(200)->values(),
            'profit_earned' => (float) DB::table('interest_postings')->join('accounts','accounts.id','=','interest_postings.account_id')
                ->where('accounts.member_id', $member->id)->sum('interest_amount'),
            'penalties_due' => (float) DB::table('loan_installments')->join('loan_applications','loan_applications.id','=','loan_installments.loan_id')
                ->where('loan_applications.member_id', $member->id)->whereIn('loan_installments.status',['due','overdue','partial'])->sum('penalty_due'),
            'documents' => DB::table('kyc_documents')->where('member_id', $member->id)->select('id','type','mime','status','review_note','created_at')->latest('id')->get(),
            'withdrawals' => $withdrawals,
            'ledger' => $recentLedger,
        ];
    }

    public function receipts(Request $request)
    {
        $member = $this->member($request);
        return DB::table('receipts')->where('member_id', $member->id)->latest('id')->paginate(20);
    }

    public function openAccount(Request $request)
    {
        $data = $request->validate([
            'scheme_id' => 'required|exists:schemes,id', 'opening_deposit' => 'required|numeric|min:1',
            'share_count' => 'nullable|integer|min:0|max:100',
        ]);
        $member = $this->member($request);
        $scheme = DB::table('schemes')->where('id', $data['scheme_id'])->where('active', true)->firstOrFail();
        $isFd = $scheme->type === 'fd';
        $shares = $isFd ? 0 : max(1, (int) ($data['share_count'] ?? 1));
        $calculatedShareDeposit = $shares * 500;
        if (! $isFd && (empty($data['opening_deposit']) || (in_array($scheme->type, ['savings', 'rd'], true) && (float) $data['opening_deposit'] < $calculatedShareDeposit))) {
            $data['opening_deposit'] = $calculatedShareDeposit;
        }
        $minimum = $isFd
            ? max(1000.0, (float) $scheme->minimum_amount)
            : (in_array($scheme->type, ['savings', 'rd'], true) || in_array($scheme->code, ['SAVINGS', 'RD-MONTHLY'], true)
                ? $calculatedShareDeposit
                : (float) $scheme->minimum_amount);
        if ((float) $data['opening_deposit'] < $minimum) {
            return response()->json(['message' => "Minimum amount is ₹".number_format($minimum, 2)], 422);
        }
        $id = DB::table('accounts')->insertGetId([
            'account_no' => 'AC'.now()->format('ymd').str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'member_id' => $member->id, 'scheme_id' => $scheme->id, 'share_count' => $shares,
            'monthly_commitment' => (!$isFd && (in_array($scheme->code, ['SAVINGS','RD-MONTHLY'], true) || $scheme->type === 'rd')) ? 500 * $shares : 0,
            'principal' => $data['opening_deposit'], 'balance' => 0,
            'interest_method' => $member->interest_method ?? 'simple',
            'status' => 'pending',
            'onboarding_status' => 'awaiting_review', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($request, 'account.requested', 'account', $id, $data);
        return response()->json(['message' => 'Account request submitted for approval', 'id' => $id], 201);
    }

    public function accountPassbook(Request $request, int $id)
    {
        $member = $this->member($request);

        $defaultRateExpr = $member->default_interest_rate !== null
            ? (float) $member->default_interest_rate
            : 'NULL';

        $account = DB::table('accounts')
            ->join('schemes', 'schemes.id', '=', 'accounts.scheme_id')
            ->where('accounts.id', $id)
            ->where('accounts.member_id', $member->id)
            ->select(
                'accounts.*',
                'schemes.name as scheme_name',
                'schemes.type as scheme_type',
                'schemes.code as scheme_code',
                'schemes.deposit_frequency',
                'schemes.term_months',
                'schemes.annual_rate as default_rate',
                DB::raw("COALESCE(accounts.custom_interest_rate, {$defaultRateExpr}, schemes.annual_rate) as effective_interest_rate"),
                DB::raw("COALESCE(accounts.interest_method, '" . ($member->interest_method ?? 'simple') . "', 'simple') as interest_method")
            )
            ->firstOrFail();

        $ledgerEntries = DB::table('ledger_entries')
            ->where('account_id', $id)
            ->where('status', 'posted')
            ->orderBy('posted_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $runningBalance = 0.0;
        $totalCredits = 0.0;
        $totalDebits = 0.0;

        $transactions = $ledgerEntries->map(function ($entry) use (&$runningBalance, &$totalCredits, &$totalDebits) {
            $amt = (float) $entry->amount;
            if ($entry->direction === 'credit') {
                $runningBalance += $amt;
                $totalCredits += $amt;
            } else {
                $runningBalance -= $amt;
                $totalDebits += $amt;
            }
            $entry->running_balance = round($runningBalance, 2);
            return $entry;
        });

        $installments = collect();
        $rdSummary = null;
        if ($account->scheme_type === 'rd') {
            $rdDues = FinancialAutomation::readOnlyRdDues(null, $id);
            $installments = $rdDues['all_installments']->sortBy('installment_no')->values();

            $paidCount = $installments->where('status', 'paid')->count();
            $totalCount = $installments->count();
            $dueCount = (int) ($rdDues['summary']['due_count'] ?? 0);
            $totalDueAmount = (float) ($rdDues['summary']['total_due_amount'] ?? 0.0);
            $totalPaidAmount = $installments->sum('paid_amount');
            $nextUnpaid = $installments->first(fn ($i) => $i->status !== 'paid');

            $rdSummary = [
                'total_count' => $totalCount,
                'paid_count' => $paidCount,
                'remaining_count' => $totalCount - $paidCount,
                'due_count' => $dueCount,
                'total_due_amount' => (float) $totalDueAmount,
                'total_paid_amount' => (float) $totalPaidAmount,
                'target_amount' => (float) ($account->maturity_amount ?? 0),
                'current_balance' => (float) $account->balance,
                'commitment' => (float) $account->monthly_commitment,
                'frequency' => $account->deposit_frequency,
                'next_installment' => $nextUnpaid ? [
                    'id' => $nextUnpaid->id,
                    'installment_no' => $nextUnpaid->installment_no,
                    'due_on' => $nextUnpaid->due_on,
                    'amount_due' => (float) $nextUnpaid->amount_due,
                    'status' => $nextUnpaid->status,
                ] : null,
            ];
        }

        return [
            'account' => $account,
            'summary' => [
                'opening_deposit' => (float) $account->principal,
                'current_balance' => (float) $account->balance,
                'total_credits' => round($totalCredits, 2),
                'total_debits' => round($totalDebits, 2),
                'transactions_count' => $transactions->count(),
            ],
            'transactions' => $transactions->reverse()->values(),
            'installments' => $installments,
            'rd_summary' => $rdSummary,
        ];
    }

    public function submitPayment(Request $request, int $id)
    {
        $data = $request->validate([
            'utr' => 'required|string|min:6|max:80',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);
        $member = $this->member($request);
        $payment = DB::table('payments')->join('accounts', 'accounts.id', '=', 'payments.account_id')
            ->where('payments.id', $id)->where('accounts.member_id', $member->id)
            ->select('payments.*')->firstOrFail();
        abort_unless(in_array($payment->status, ['requested','rejected'], true), 409, 'Payment is not awaiting submission.');
        $receiptPath = $payment->receipt_path;
        if ($request->hasFile('receipt')) {
            $receiptPath = $request->file('receipt')->store('payments/'.$member->id, 'private');
        }
        DB::transaction(function () use ($request, $data, $payment, $receiptPath) {
            DB::table('payments')->where('id', $payment->id)->update([
                'utr' => $data['utr'], 'receipt_disk' => $receiptPath ? 'private' : null, 'receipt_path' => $receiptPath,
                'status' => 'submitted', 'submitted_by' => $request->user()->id, 'submitted_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('accounts')->where('id', $payment->account_id)->update(['onboarding_status' => 'payment_submitted', 'updated_at' => now()]);
        });
        $this->audit($request, 'payment.submitted', 'payment', $payment->id, ['utr' => $data['utr']]);
        return ['message' => 'Payment submitted for verification'];
    }

    public function applyLoan(Request $request)
    {
        $data = $request->validate([
            'loan_category' => 'nullable|in:member_loan,additional_loan',
            'loan_type' => 'required|in:personal,business,emergency',
            'emi_frequency' => 'required|in:daily,weekly,monthly',
            'repayment_mode' => 'nullable|in:standard_emi,interest_only,flexible_part',
            'amount' => 'required|numeric|min:1000|max:5000000', 'monthly_income' => 'required|numeric|min:1',
            'monthly_interest_rate' => 'nullable|numeric|min:0|max:25',
            'tenure_months' => 'required|integer|min:1|max:120', 'purpose' => 'required|string|max:1000',
        ]);
        $member = $this->member($request);
        if ($member->kyc_status !== 'approved') {
            return response()->json(['message' => 'Approved KYC is required'], 422);
        }
        $hasActiveLoan = DB::table('loan_applications')->where('member_id', $member->id)
            ->whereIn('status', ['submitted', 'under_review', 'approved', 'disbursed'])->exists();
        $category = $hasActiveLoan ? 'additional_loan' : ($data['loan_category'] ?? 'member_loan');

        $totalSavings = (float) DB::table('accounts')->where('member_id', $member->id)->where('status', 'active')->sum('balance');
        $limit = round($totalSavings * .85, 2);
        if ($category === 'member_loan' && $data['loan_type'] !== 'emergency' && (float) $data['amount'] > $limit) {
            return response()->json(['message' => 'Requested amount exceeds 85% savings limit of ₹'.number_format($limit, 2)], 422);
        }
        $monthlyRate = (isset($data['monthly_interest_rate']) && $data['monthly_interest_rate'] !== '' && $data['monthly_interest_rate'] !== null)
            ? (float) $data['monthly_interest_rate']
            : \App\Services\LoanSchedule::defaultMonthlyRate($data['loan_type']);
        $score = CreditScore::recalculate($member->id);
        $insertData = [
            'loan_category' => $category,
            'loan_type' => $data['loan_type'],
            'emi_frequency' => $data['emi_frequency'],
            'repayment_mode' => $data['repayment_mode'] ?? 'standard_emi',
            'amount' => $data['amount'],
            'monthly_income' => $data['monthly_income'],
            'tenure_months' => $data['tenure_months'],
            'purpose' => $data['purpose'],
            'interest_method' => $member->interest_method ?? 'simple',
            'monthly_interest_rate' => round($monthlyRate, 3),
            'interest_rate_unit' => 'monthly',
            'annual_interest_rate' => round($monthlyRate * 12, 3),
            'application_no' => 'LN'.now()->format('ymd').str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'member_id' => $member->id, 'mcs_snapshot' => $score, 'status' => 'submitted',
            'created_at' => now(), 'updated_at' => now(),
        ];
        $id = DB::table('loan_applications')->insertGetId($insertData);
        $this->audit($request, 'loan.submitted', 'loan_application', $id, $data + ['loan_category' => $category]);
        return response()->json([
            'message' => $category === 'additional_loan'
                ? 'Additional Loan application submitted for committee review.'
                : ($data['loan_type'] === 'emergency'
                    ? 'Emergency loan submitted. Decision is due within 3 days.'
                    : 'Loan application submitted'),
            'id' => $id, 'loan_category' => $category, 'maximum_eligible' => $limit,
        ], 201);
    }

    public function respondToLoanOffer(Request $request, int $id)
    {
        $data = $request->validate(['decision' => 'required|in:accept,decline']);
        $member = $this->member($request);
        $loan = DB::table('loan_applications')->where('id', $id)->where('member_id', $member->id)
            ->where('is_offer', true)->where('status', 'submitted')->firstOrFail();
        abort_if($loan->offer_expires_at && now()->isAfter($loan->offer_expires_at), 409, 'This offer has expired.');
        DB::table('loan_applications')->where('id', $id)->update([
            'status' => $data['decision'] === 'accept' ? 'under_review' : 'rejected',
            'decision_note' => $data['decision'] === 'decline' ? 'Declined by member' : 'Offer accepted by member',
            'updated_at' => now(),
        ]);
        $this->audit($request, 'loan.offer_'.$data['decision'], 'loan_application', $id);
        return ['message' => 'Loan offer '.$data['decision'].'ed'];
    }

    public function submitLoanRepayment(Request $request, int $id)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:1',
            'utr' => 'required|string|min:6|max:80',
            'payment_type' => 'nullable|in:regular_emi,interest_only,part_payment',
        ]);
        $paymentType = $data['payment_type'] ?? 'regular_emi';
        $member = $this->member($request);
        $loan = DB::table('loan_applications')->where('id',$id)->where('member_id',$member->id)
            ->whereIn('status',['approved','disbursed'])->firstOrFail();
        $openDue = (float) DB::table('loan_installments')->where('loan_id',$loan->id)
            ->selectRaw('COALESCE(SUM(principal_due + interest_due + penalty_due - paid_amount),0) due')->value('due');
        $todayStr = today()->toDateString();
        $dueInterestAndPenalty = (float) DB::table('loan_installments')->where('loan_id', $loan->id)
            ->where('status', '!=', 'paid')
            ->where(fn($q) => $q->where('due_on', '<=', $todayStr)->orWhereIn('status', ['due', 'overdue', 'partial']))
            ->selectRaw('COALESCE(SUM(GREATEST(0, interest_due + penalty_due - paid_amount)),0) d')->value('d');
        $maxAllowed = $paymentType === 'part_payment'
            ? round((float) ($loan->outstanding_principal ?? 0) + $dueInterestAndPenalty, 2)
            : $openDue;

        abort_if($maxAllowed <= 0, 409, 'This loan has no outstanding installments or principal.');
        abort_if((float)$data['amount'] > $maxAllowed + .01, 422, 'Repayment exceeds the eligible payable amount (₹' . number_format($maxAllowed, 2) . ').');
        abort_if(DB::table('loan_repayments')->where('utr',$data['utr'])->whereIn('status',['submitted','accepted'])->exists(),422,'This UTR is already in use.');
        $repaymentId = DB::table('loan_repayments')->insertGetId([
            'reference'=>'LR'.now()->format('ymd').str_pad((string)random_int(1,999999),6,'0',STR_PAD_LEFT),
            'loan_id'=>$loan->id,'amount'=>$data['amount'],'payment_type'=>$paymentType,'utr'=>$data['utr'],'status'=>'submitted',
            'submitted_by'=>$request->user()->id,'submitted_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->audit($request,'loan.repayment_submitted','loan_repayment',$repaymentId,$data);
        return response()->json(['message'=>'Repayment submitted for staff verification','id'=>$repaymentId,'payment_type'=>$paymentType],201);
    }

    public function markNotificationRead(Request $request, int $id)
    {
        DB::table('member_notifications')->where('id',$id)->where('user_id',$request->user()->id)
            ->update(['read_at'=>now(),'updated_at'=>now()]);
        return response()->noContent();
    }

    public function submitKyc(Request $request)
    {
        $data = $request->validate(['type' => 'required|in:aadhaar,pan,photo,address_proof', 'document' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120']);
        $member = $this->member($request);
        $file = $request->file('document');
        $path = $file->store('kyc/'.$member->id, 'private');
        $id = DB::table('kyc_documents')->insertGetId([
            'member_id' => $member->id, 'type' => $data['type'], 'disk' => 'private', 'path' => $path,
            'sha256' => hash_file('sha256', $file->getRealPath()), 'mime' => $file->getMimeType(),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('members')->where('id', $member->id)->update(['kyc_status' => 'pending', 'updated_at' => now()]);
        $this->audit($request, 'kyc.uploaded', 'kyc_document', $id);
        return response()->json(['message' => 'Document uploaded for review', 'id' => $id], 201);
    }
}
