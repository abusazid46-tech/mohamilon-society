<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Loan Document #{{ $loan->application_no }} - {{ $societyName }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root{--navy:#092f6d;--navy2:#061f49;--line:#dfe6f0;--muted:#64748b;--green:#087443;--red:#d71920}
        *{box-sizing:border-box}
        body{margin:0;font:13px/1.45 'Plus Jakarta Sans',system-ui,sans-serif;background:#f3f6fb;color:#15213a;padding:24px 16px}
        .actions{max-width:880px;margin:0 auto 14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
        .btn{border:0;padding:8px 16px;border-radius:7px;background:var(--navy);color:white;font-weight:700;text-decoration:none;cursor:pointer;font-size:12.5px;display:inline-flex;align-items:center;gap:6px}
        .btn-secondary{background:#64748b}
        .paper{max-width:880px;margin:0 auto;background:white;border:1px solid var(--line);border-radius:10px;box-shadow:0 4px 20px rgba(0,0,0,0.06);overflow:hidden;position:relative}
        .header{background:linear-gradient(135deg,var(--navy2),var(--navy));color:white;padding:18px 26px;display:flex;justify-content:space-between;align-items:center}
        .header-brand{display:flex;align-items:center;gap:14px}
        .header h1{margin:0;font-size:20px;font-weight:800}
        .header p{margin:3px 0 0;font-size:11.5px;color:#bcd0f0}
        .cat-pill{background:rgba(255,255,255,0.16);border:1px solid rgba(255,255,255,0.35);padding:5px 12px;border-radius:999px;font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:0.6px}
        .content{padding:24px 26px;position:relative}
        .watermark{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;opacity:0.055;z-index:0}
        .content > *:not(.watermark){position:relative;z-index:1}
        .kpi-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:18px}
        .kpi{background:#f8fafc;border:1px solid var(--line);border-radius:8px;padding:11px 12px;text-align:center}
        .kpi label{display:block;font-size:10px;text-transform:uppercase;color:var(--muted);font-weight:700;margin-bottom:3px}
        .kpi strong{font-size:15px;color:var(--navy);font-weight:800}
        .sec-title{font-size:12px;font-weight:800;color:var(--navy);text-transform:uppercase;letter-spacing:0.5px;border-bottom:1.5px solid var(--navy);padding-bottom:4px;margin:16px 0 10px}
        .info-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px 18px;background:#f8fafc;border:1px solid var(--line);border-radius:8px;padding:12px 14px}
        .info-row{display:flex;justify-content:space-between;font-size:12px;border-bottom:1px dashed #e2e8f0;padding:3px 0}
        .info-row label{color:var(--muted);font-weight:600}
        .info-row b{color:#0f172a;text-align:right}
        table{width:100%;border-collapse:collapse;font-size:11.5px;margin-top:8px}
        th{background:#f1f5f9;color:#334155;font-weight:700;padding:7px 6px;text-align:left;border-bottom:2px solid var(--line);font-size:10.5px;text-transform:uppercase}
        td{padding:6px;border-bottom:1px solid #e2e8f0}
        .signs{display:grid;grid-template-columns:repeat(3,1fr);gap:24px;margin-top:34px;text-align:center}
        .sign-box{border-top:1px solid #334155;margin-top:38px;padding-top:5px;font-size:11px;font-weight:700;color:#334155}
        @media print{
            @page{size:A4 portrait;margin:10mm}
            body{background:white;padding:0}
            .actions{display:none !important}
            .paper{border:none;box-shadow:none;max-width:100%}
            .watermark{-webkit-print-color-adjust:exact;print-color-adjust:exact}
        }
    </style>
</head>
<body>
    <div class="actions">
        <a href="/admin#loan-report" class="btn btn-secondary"><i class="bi bi-arrow-left"></i> Back to Loan Report</a>
        <button type="button" onclick="window.print()" class="btn"><i class="bi bi-printer-fill"></i> Print Loan Document</button>
    </div>

    @php
        $catLabel = match ($loan->loan_category ?? 'member_loan') {
            'additional_loan' => 'Additional Member Loan',
            'non_member_loan' => 'Non-Member External Loan',
            default => 'Standard Member Loan',
        };
    @endphp

    <div class="paper">
        <div class="header">
            <div class="header-brand">
                @include('partials.society-logo', ['size' => 50])
                <div>
                    <h1>{{ $societyName }}</h1>
                    <p>Official Loan Sanction, Verification & EMI Repayment Document</p>
                </div>
            </div>
            <div class="cat-pill">{{ $catLabel }}</div>
        </div>

        <div class="content">
            <div class="watermark">
                @include('partials.society-logo', ['size' => 360, 'watermark' => true])
            </div>

            <div class="kpi-grid">
                <div class="kpi"><label>Loan Application No</label><strong>{{ $loan->application_no }}</strong></div>
                <div class="kpi"><label>Requested / Sanctioned</label><strong>₹{{ number_format((float) ($loan->sanctioned_amount ?: $loan->amount), 2) }}</strong></div>
                <div class="kpi"><label>Interest Rate & Method</label><strong>{{ number_format(\App\Services\LoanSchedule::effectiveMonthlyRate($loan), 2) }}% p.m. ({{ ucfirst($loan->interest_method ?? 'simple') }})</strong></div>
                <div class="kpi"><label>Current Status</label><strong style="text-transform:uppercase">{{ str_replace('_', ' ', $loan->status) }}</strong></div>
            </div>

            <div class="sec-title">1. Borrower & Loan Particulars</div>
            <div class="info-grid">
                <div class="info-row"><label>Borrower Name:</label><b>{{ $loan->borrower_display_name }}</b></div>
                <div class="info-row"><label>Membership / Type:</label><b>{{ $loan->member_no === 'NON-MEMBER' ? 'Non-Member Borrower' : $loan->member_no }}</b></div>
                <div class="info-row"><label>Mobile Phone:</label><b>{{ $loan->borrower_display_phone ?: '—' }}</b></div>
                <div class="info-row"><label>Occupation:</label><b>{{ $loan->borrower_display_occupation ?: '—' }}</b></div>
                <div class="info-row"><label>Loan Type / Repayment:</label><b>{{ ucfirst($loan->loan_type) }} · {{ \App\Services\LoanSchedule::repaymentModeLabel($loan->repayment_mode ?? 'standard_emi') }} ({{ ucfirst($loan->emi_frequency) }})</b></div>
                <div class="info-row"><label>Tenure / Outstanding:</label><b>{{ $loan->tenure_months }} Months · Bal ₹{{ number_format((float) ($loan->outstanding_principal ?? 0), 2) }}</b></div>
                <div class="info-row"><label>Guarantor:</label><b>{{ $loan->guarantor_name ?: 'None' }} {{ $loan->guarantor_phone ? '(' . $loan->guarantor_phone . ')' : '' }}</b></div>
                <div class="info-row"><label>Applied On:</label><b>{{ \Carbon\Carbon::parse($loan->created_at)->format('d M Y') }}</b></div>
            </div>
            <div style="margin-top:8px;padding:8px 12px;background:#f8fafc;border:1px solid var(--line);border-radius:6px;font-size:12px;">
                <b>Address:</b> {{ $loan->borrower_display_address ?: 'On Society Record' }} &nbsp;|&nbsp; <b>Loan Purpose:</b> {{ $loan->purpose }}
            </div>

            @if($installments->isNotEmpty())
                <div class="sec-title">2. Scheduled EMI Repayment Table ({{ $installments->count() }} Installments)</div>
                <table>
                    <thead>
                        <tr><th>#</th><th>Due Date</th><th>Principal</th><th>Interest</th><th>Penalty</th><th>Total Due</th><th>Paid</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                        @foreach($installments->take(24) as $inst)
                        @php $tot = (float)$inst->principal_due + (float)$inst->interest_due + (float)$inst->penalty_due; @endphp
                        <tr>
                            <td>#{{ $inst->installment_no }}</td>
                            <td>{{ \Carbon\Carbon::parse($inst->due_on)->format('d M Y') }}</td>
                            <td>₹{{ number_format($inst->principal_due, 2) }}</td>
                            <td>₹{{ number_format($inst->interest_due, 2) }}</td>
                            <td>₹{{ number_format($inst->penalty_due, 2) }}</td>
                            <td><b>₹{{ number_format($tot, 2) }}</b></td>
                            <td>₹{{ number_format($inst->paid_amount, 2) }}</td>
                            <td>{{ strtoupper($inst->status) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            <div class="signs">
                <div><div class="sign-box">Borrower Signature</div></div>
                <div><div class="sign-box">Guarantor / Verifier Signature</div></div>
                <div><div class="sign-box">Authorized Signatory ({{ $societyName }})</div></div>
            </div>
        </div>
    </div>
</body>
</html>
