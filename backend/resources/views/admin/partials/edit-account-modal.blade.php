<!-- ================= SHARED EDIT FD / RD / ACCOUNT MODAL ================= -->
<div id="editAccountModal" style="display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.72); backdrop-filter: blur(3px); z-index: 999999; justify-content: center; align-items: center; padding: 20px;">
    <div style="background: white; border-radius: 12px; width: 100%; max-width: 700px; max-height: 92vh; overflow-y: auto; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35); border: 1px solid #e2e8f0; display: flex; flex-direction: column;">
        <div style="background: linear-gradient(135deg, #0284c7, #0369a1); padding: 15px 20px; color: white; display: flex; justify-content: space-between; align-items: center; border-top-left-radius: 12px; border-top-right-radius: 12px;">
            <div>
                <h3 id="editAccModalTitle" style="margin: 0; font-size: 16px; font-weight: 800; color: white;">Edit Account / FD / RD Terms</h3>
                <span id="editAccModalSubtitle" style="font-size: 11.5px; color: #e0f2fe;">Update scheme, rate of interest, method, principal, commitment, dates, maturity, or status</span>
            </div>
            <button type="button" onclick="closeEditAccountModal()" style="background: none; border: none; color: white; font-size: 24px; cursor: pointer; line-height: 1;">&times;</button>
        </div>

        <form id="editAccountForm" method="post" action="" style="padding: 18px 20px; margin: 0;">
            @csrf

            <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; font-size: 12px;">
                <div>
                    <span class="muted" style="font-size: 10.5px; display: block;">Member</span>
                    <b id="editAccMemberDisplay" style="color: #0f172a;">--</b>
                </div>
                <div>
                    <span class="muted" style="font-size: 10.5px; display: block;">Account Type</span>
                    <span id="editAccTypeBadge" class="badge" style="font-weight: 700;">--</span>
                </div>
                <div>
                    <span class="muted" style="font-size: 10.5px; display: block;">Current Balance (Ledger)</span>
                    <b id="editAccBalanceDisplay" style="color: #059669;">₹0.00</b>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Account Number <span style="color:#dc2626">*</span>
                    </label>
                    <input type="text" name="account_no" id="editAccNo" required maxlength="40" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; font-weight: 700; box-sizing: border-box;">
                </div>
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Status <span style="color:#dc2626">*</span>
                    </label>
                    <select name="status" id="editAccStatus" required style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                        <option value="active">Active</option>
                        <option value="pending">Pending</option>
                        <option value="matured">Matured</option>
                        <option value="closed">Closed</option>
                        <option value="rejected">Rejected</option>
                    </select>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Deposit Scheme <span style="color:#dc2626">*</span>
                    </label>
                    <select name="scheme_id" id="editAccScheme" required onchange="onEditAccSchemeChange(); previewEditAccountMaturity();" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                        @foreach($schemes as $s)
                        <option value="{{ $s->id }}" data-code="{{ $s->code ?? '' }}" data-type="{{ strtolower($s->type) }}" data-rate="{{ $s->annual_rate }}" data-freq="{{ $s->deposit_frequency ?? 'monthly' }}">{{ $s->name }} ({{ strtoupper($s->type) }} · {{ $s->annual_rate }}%)</option>
                        @endforeach
                    </select>
                </div>
                <div id="editAccCertWrap">
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Certificate Number (FD)
                    </label>
                    <input type="text" name="certificate_no" id="editAccCertNo" maxlength="60" placeholder="e.g. FD-000012" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Custom Rate of Interest (% p.a.)
                    </label>
                    <input type="number" name="custom_interest_rate" id="editAccRate" step="0.001" min="0" max="30" oninput="previewEditAccountMaturity()" placeholder="Leave blank to use scheme rate" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; font-weight: 700; box-sizing: border-box;">
                    <small id="editAccSchemeRateHint" class="muted" style="font-size: 10.5px;">Scheme default: --</small>
                </div>
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Interest Calculation Method <span style="color:#dc2626">*</span>
                    </label>
                    <select name="interest_method" id="editAccMethod" required onchange="previewEditAccountMaturity()" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                        <option value="simple">Simple Interest</option>
                        <option value="compound">Compound Interest</option>
                    </select>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Principal / Opening Amount (₹) <span style="color:#dc2626">*</span>
                    </label>
                    <input type="number" name="principal" id="editAccPrincipal" step="0.01" min="0" required oninput="previewEditAccountMaturity()" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; font-weight: 700; box-sizing: border-box;">
                </div>
                <div id="editAccCommitmentWrap">
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        RD Installment Commitment (₹/period)
                    </label>
                    <input type="number" name="monthly_commitment" id="editAccCommitment" step="0.01" min="0" oninput="previewEditAccountMaturity()" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; font-weight: 700; box-sizing: border-box;">
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Opening Date
                    </label>
                    <input type="date" name="opened_on" id="editAccOpenedOn" onchange="previewEditAccountMaturity()" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                </div>
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Maturity Date
                    </label>
                    <input type="date" name="matures_on" id="editAccMaturesOn" onchange="previewEditAccountMaturity()" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Maturity Amount / Target (₹)
                    </label>
                    <div style="display: flex; gap: 6px;">
                        <input type="number" name="maturity_amount" id="editAccMaturityAmount" step="0.01" min="0" oninput="document.getElementById('editAccRecalcChk').checked = false;" style="flex: 1; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; font-weight: 700; box-sizing: border-box;">
                        <button type="button" onclick="previewEditAccountMaturity()" class="button secondary" style="padding: 6px 10px; font-size: 11px; font-weight: 700; white-space: nowrap;" title="Preview recalculated maturity from current fields">Calc</button>
                    </div>
                </div>
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Allotted Shares
                    </label>
                    <input type="number" name="share_count" id="editAccShareCount" min="0" max="500" oninput="onEditAccSharesChange()" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                    <small id="editAccShareHint" class="muted" style="font-size: 10.5px;">0 for Fixed Deposit accounts</small>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Last Interest Posted Date
                    </label>
                    <input type="date" name="last_interest_posted_on" id="editAccLastIntDate" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                </div>
                <div>
                    <label style="font-size: 11.5px; font-weight: 700; color: #334155; display: block; margin-bottom: 4px;">
                        Audit Note / Remarks
                    </label>
                    <input type="text" name="decision_note" id="editAccNote" maxlength="1000" placeholder="Optional reason for editing" style="width: 100%; padding: 7px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font-size: 13px; box-sizing: border-box;">
                </div>
            </div>

            <div style="background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 8px; padding: 10px 12px; margin-bottom: 14px; font-size: 12px; color: #0369a1;">
                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 600;">
                    <input type="checkbox" name="recalculate_maturity" id="editAccRecalcChk" value="1">
                    Auto-recalculate Maturity Amount on Save from Rate, Method, Principal &amp; Dates
                </label>
                <label id="editAccSyncRdWrap" style="display: none; align-items: center; gap: 8px; cursor: pointer; font-weight: 600; margin-top: 6px; color: #0f766e;">
                    <input type="checkbox" name="sync_unpaid_installments" id="editAccSyncRdChk" value="1">
                    Sync new RD installment commitment to remaining unpaid RD schedule rows (if schedule exists)
                </label>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid #e2e8f0; padding-top: 12px;">
                <button type="button" onclick="closeEditAccountModal()" class="button secondary" style="padding: 8px 16px; font-size: 13px;">Cancel</button>
                <button type="submit" class="button" style="padding: 8px 20px; font-size: 13px; background: #0284c7; color: white; font-weight: 800; border: none; border-radius: 6px; cursor: pointer;">
                    ✓ Save Account Changes
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    function openEditAccountModal(btn) {
        let data = {};
        if (btn instanceof HTMLElement && btn.dataset.account) {
            try {
                data = JSON.parse(btn.dataset.account);
            } catch (e) {
                console.error('Failed to parse account JSON:', e);
                return;
            }
        } else if (typeof btn === 'object' && btn !== null) {
            data = btn;
        }
        if (!data || !data.id) return;

        const modal = document.getElementById('editAccountModal');
        const form = document.getElementById('editAccountForm');
        if (!modal || !form) return;

        form.action = '/admin/accounts/' + data.id + '/update';

        document.getElementById('editAccModalTitle').textContent = 'Edit ' + ((data.scheme_type || 'account').toUpperCase()) + ' Account · ' + (data.account_no || '');
        document.getElementById('editAccMemberDisplay').textContent = (data.member_name || '--') + (data.member_no ? ' (' + data.member_no + ')' : '');
        document.getElementById('editAccTypeBadge').textContent = (data.scheme_type || 'DEPOSIT').toUpperCase();
        document.getElementById('editAccBalanceDisplay').textContent = '₹' + Number(data.balance || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        document.getElementById('editAccNo').value = data.account_no || '';
        document.getElementById('editAccStatus').value = data.status || 'active';

        const schemeSel = document.getElementById('editAccScheme');
        if (data.scheme_id) {
            const exists = Array.from(schemeSel.options).some(o => String(o.value) === String(data.scheme_id));
            if (!exists) {
                const opt = document.createElement('option');
                opt.value = data.scheme_id;
                opt.textContent = (data.scheme_name || 'Scheme #' + data.scheme_id) + ' (' + String(data.scheme_type || '').toUpperCase() + ' · ' + (data.scheme_rate || 0) + '%)';
                opt.dataset.code = data.scheme_code || '';
                opt.dataset.type = String(data.scheme_type || '').toLowerCase();
                opt.dataset.rate = data.scheme_rate || 0;
                opt.dataset.freq = data.deposit_frequency || 'monthly';
                schemeSel.appendChild(opt);
            }
            schemeSel.value = String(data.scheme_id);
        }

        document.getElementById('editAccCertNo').value = data.certificate_no || '';
        document.getElementById('editAccRate').value = (data.custom_interest_rate !== null && data.custom_interest_rate !== undefined && data.custom_interest_rate !== '') ? data.custom_interest_rate : '';
        document.getElementById('editAccMethod').value = data.interest_method === 'compound' ? 'compound' : 'simple';
        document.getElementById('editAccPrincipal').value = data.principal !== null && data.principal !== undefined ? data.principal : 0;
        document.getElementById('editAccCommitment').value = data.monthly_commitment !== null && data.monthly_commitment !== undefined ? data.monthly_commitment : 0;
        document.getElementById('editAccOpenedOn').value = data.opened_on ? String(data.opened_on).slice(0, 10) : '';
        document.getElementById('editAccMaturesOn').value = data.matures_on ? String(data.matures_on).slice(0, 10) : '';
        document.getElementById('editAccMaturityAmount').value = data.maturity_amount !== null && data.maturity_amount !== undefined ? data.maturity_amount : '';
        document.getElementById('editAccShareCount').value = data.share_count !== null && data.share_count !== undefined ? data.share_count : 0;
        document.getElementById('editAccLastIntDate').value = data.last_interest_posted_on ? String(data.last_interest_posted_on).slice(0, 10) : '';
        document.getElementById('editAccNote').value = data.decision_note || '';
        document.getElementById('editAccRecalcChk').checked = false;
        document.getElementById('editAccSyncRdChk').checked = false;

        onEditAccSchemeChange();
        modal.style.display = 'flex';
    }

    function onEditAccSchemeChange() {
        const schemeSel = document.getElementById('editAccScheme');
        const opt = schemeSel.options[schemeSel.selectedIndex];
        const sType = opt ? (opt.dataset.type || '') : '';
        const sRate = opt ? (opt.dataset.rate || '0') : '0';
        const sFreq = opt ? (opt.dataset.freq || 'monthly') : 'monthly';
        const sCode = opt ? (opt.dataset.code || '').toUpperCase() : '';
        const isDailyRd = (sType === 'rd' && (sFreq === 'daily' || sCode === 'RD-DAILY'));

        document.getElementById('editAccSchemeRateHint').textContent = 'Scheme default: ' + sRate + '% p.a. (leave rate blank to inherit)';
        document.getElementById('editAccTypeBadge').textContent = (sType || 'DEPOSIT').toUpperCase();

        const certWrap = document.getElementById('editAccCertWrap');
        const commWrap = document.getElementById('editAccCommitmentWrap');
        const syncRdWrap = document.getElementById('editAccSyncRdWrap');
        const shareInput = document.getElementById('editAccShareCount');
        const shareHint = document.getElementById('editAccShareHint');
        const sharesVal = Math.max(0, parseInt(shareInput.value, 10) || 0);

        if (sType === 'fd') {
            certWrap.style.opacity = '1';
            document.getElementById('editAccCertNo').disabled = false;
            commWrap.style.opacity = '0.55';
            syncRdWrap.style.display = 'none';
            shareInput.value = 0;
            shareInput.readOnly = true;
            shareInput.style.background = '#f1f5f9';
            shareHint.textContent = 'Disabled for Fixed Deposits (always 0 shares)';
        } else if (sType === 'rd') {
            certWrap.style.opacity = '0.55';
            document.getElementById('editAccCertNo').disabled = true;
            commWrap.style.opacity = '1';
            syncRdWrap.style.display = 'flex';
            shareInput.readOnly = false;
            shareInput.style.background = '#ffffff';
            const perShare = isDailyRd ? 50 : 500;
            const unitLabel = isDailyRd ? 'Daily RD' : 'Monthly RD';
            shareHint.textContent = isDailyRd
                ? (sharesVal > 0 ? `${unitLabel}: ₹50/share = ₹${(sharesVal * 50).toLocaleString('en-IN')}/day` : 'Daily RD: ₹50 per share (updates installment)')
                : (sharesVal > 0 ? `${unitLabel}: ₹500/share = ₹${(sharesVal * 500).toLocaleString('en-IN')}/mo` : 'Monthly RD: ₹500 per share (updates installment)');
        } else {
            certWrap.style.opacity = '0.55';
            document.getElementById('editAccCertNo').disabled = true;
            commWrap.style.opacity = '0.7';
            syncRdWrap.style.display = 'none';
            shareInput.readOnly = false;
            shareInput.style.background = '#ffffff';
            shareHint.textContent = 'Editable for Savings/Deposit accounts';
        }
    }

    function onEditAccSharesChange() {
        const schemeSel = document.getElementById('editAccScheme');
        const opt = schemeSel.options[schemeSel.selectedIndex];
        const sType = opt ? (opt.dataset.type || '') : '';
        const sFreq = opt ? (opt.dataset.freq || 'monthly') : 'monthly';
        const sCode = opt ? (opt.dataset.code || '').toUpperCase() : '';
        const shares = Math.max(0, parseInt(document.getElementById('editAccShareCount').value, 10) || 0);
        const shareHint = document.getElementById('editAccShareHint');

        if (sType === 'rd') {
            const isDaily = (sFreq === 'daily' || sCode === 'RD-DAILY');
            const perShare = isDaily ? 50 : 500;
            if (shares > 0) {
                const newComm = shares * perShare;
                document.getElementById('editAccCommitment').value = newComm.toFixed(2);
                shareHint.textContent = isDaily
                    ? `Daily RD: ${shares} × ₹50 = ₹${newComm.toLocaleString('en-IN')}/day`
                    : `Monthly RD: ${shares} × ₹500 = ₹${newComm.toLocaleString('en-IN')}/mo`;
            } else {
                shareHint.textContent = isDaily ? 'Daily RD: ₹50 per share' : 'Monthly RD: ₹500 per share';
            }
            previewEditAccountMaturity();
        }
    }

    function previewEditAccountMaturity() {
        const schemeSel = document.getElementById('editAccScheme');
        const opt = schemeSel.options[schemeSel.selectedIndex];
        const sType = opt ? (opt.dataset.type || '') : '';
        const sRate = parseFloat(opt ? (opt.dataset.rate || '0') : '0') || 0;
        const sFreq = opt ? (opt.dataset.freq || 'monthly') : 'monthly';
        const sCode = opt ? (opt.dataset.code || '').toUpperCase() : '';

        const customRateStr = document.getElementById('editAccRate').value;
        const rate = customRateStr !== '' ? (parseFloat(customRateStr) || 0) : sRate;
        const method = document.getElementById('editAccMethod').value || 'simple';
        const principal = parseFloat(document.getElementById('editAccPrincipal').value) || 0;
        const commitment = parseFloat(document.getElementById('editAccCommitment').value) || 0;
        const shares = Math.max(0, parseInt(document.getElementById('editAccShareCount').value, 10) || 0);
        const openedStr = document.getElementById('editAccOpenedOn').value;
        const maturesStr = document.getElementById('editAccMaturesOn').value;

        let diffDays = 365;
        let months = 12;
        if (openedStr && maturesStr) {
            const d1 = new Date(openedStr + 'T00:00:00');
            const d2 = new Date(maturesStr + 'T00:00:00');
            diffDays = Math.max(1, Math.round((d2 - d1) / (1000 * 60 * 60 * 24)));
            months = Math.max(1, Math.round(diffDays / 30.4375));
        }

        let maturity = null;
        if (sType === 'fd' && principal > 0) {
            const t = months / 12;
            if (method === 'compound') {
                maturity = principal * Math.pow(1 + rate / 400, 4 * t);
            } else {
                maturity = principal + (principal * (rate / 100) * t);
            }
        } else if (sType === 'rd') {
            const isDailyScheme = (sFreq === 'daily' || sCode === 'RD-DAILY');
            const effComm = commitment > 0 ? commitment : ((shares > 0 && principal <= 0) ? (shares * (isDailyScheme ? 50 : 500)) : 0);
            const inst = effComm > 0 ? effComm : principal;
            if (inst > 0) {
                const isDaily = isDailyScheme && effComm > 0;
                const n = isDaily ? diffDays : months;
                const totalPrincipal = inst * n;
                if (method === 'compound') {
                    let mv = 0;
                    const qRate = rate / 400;
                    for (let i = 1; i <= n; i++) {
                        const qRem = isDaily ? (4 * ((n - i + 1) / 365)) : ((n - i + 1) / 3);
                        mv += inst * Math.pow(1 + qRate, qRem);
                    }
                    maturity = mv;
                } else if (isDaily) {
                    maturity = totalPrincipal + (inst * ((n * (n + 1)) / 730) * (rate / 100));
                } else {
                    maturity = totalPrincipal + (inst * ((n * (n + 1)) / 24) * (rate / 100));
                }
            }
        }

        if (maturity !== null) {
            document.getElementById('editAccMaturityAmount').value = maturity.toFixed(2);
            document.getElementById('editAccRecalcChk').checked = true;
        }
    }

    function closeEditAccountModal() {
        const modal = document.getElementById('editAccountModal');
        if (modal) modal.style.display = 'none';
    }

    document.getElementById('editAccountModal')?.addEventListener('click', function(e) {
        if (e.target === this) closeEditAccountModal();
    });

    window.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') closeEditAccountModal();
    });
</script>
