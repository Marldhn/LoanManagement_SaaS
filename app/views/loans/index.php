<?php

$user=$user??Auth::user();
$business=$business??Auth::business();
$tenantRole=$tenantRole??Auth::tenantRole();
$currentUrl='loans';
$loans=$loans??[];
$borrowers=$borrowers??[];
$categories=$categories??[];
$accounts=$accounts??[];
$success=$success??($_SESSION['loan_success']??'');
$error=$error??($_SESSION['loan_error']??'');

if(!function_exists('formatPaymentMethod')){
    function formatPaymentMethod($value):string{
        return match(strtolower(trim((string)$value))){
            'full_payment'=>'Full Payment',
            'installment',''=>'Installment',
            default=>ucwords(str_replace('_',' ',$value))
        };
    }
}

if(!function_exists('addLoanPaymentPeriod')){
    function addLoanPaymentPeriod(DateTime $date,$period,$amount=1):DateTime{
        $date=clone $date;
        $amount=max((int)$amount,1);
        $period=strtolower((string)$period);

        if($period==='days'){
            $date->modify("+{$amount} days");
        }elseif($period==='weeks'){
            $date->modify("+".($amount*7)." days");
        }elseif($period==='every_15_days'){
            $date->modify("+".($amount*15)." days");
        }elseif($period==='years'){
            $date->modify("+{$amount} years");
        }else{
            $day=(int)$date->format('j');
            $date->modify('first day of this month');
            $date->modify("+{$amount} months");
            $lastDay=(int)$date->format('t');
            $date->setDate(
                (int)$date->format('Y'),
                (int)$date->format('n'),
                min($day,$lastDay)
            );
        }

        return $date;
    }
}

if(!function_exists('calculateLoanDueDate')){
    function calculateLoanDueDate($firstDate,$releaseDate,$term,$termPeriod):?string{
        try{
            $firstDate=$firstDate?:'';

            if(!$firstDate&&$releaseDate){
                $release=new DateTime($releaseDate);
                $firstDate=addLoanPaymentPeriod($release,$termPeriod,1)->format('Y-m-d');
            }

            if(!$firstDate)return null;

            $date=new DateTime($firstDate);
            $amount=max((int)$term,1)-1;

            if($amount>0)
                $date=addLoanPaymentPeriod($date,$termPeriod,$amount);

            return $date->format('Y-m-d');
        }catch(Throwable $e){
            return null;
        }
    }
}

/* LOAD PENALTIES */

$loanPenalties=[];

if(!empty($loans)){
    try{
        $db=Database::getInstance();
        $loanIds=array_values(array_filter(array_map(
            fn($loan)=>(int)($loan['id']??0),
            $loans
        )));

        if($loanIds){
            $placeholders=implode(',',array_fill(0,count($loanIds),'?'));

            $stmt=$db->prepare("
                SELECT
                    id,
                    loan_id,
                    schedule_id,
                    penalty_type,
                    penalty_base,
                    rate,
                    base_amount,
                    penalty_amount,
                    reason,
                    created_at
                FROM loan_penalties
                WHERE business_id=?
                AND loan_id IN ($placeholders)
                ORDER BY created_at DESC,id DESC
            ");

            $stmt->execute(array_merge([Auth::businessId()],$loanIds));

            while($penalty=$stmt->fetch(PDO::FETCH_ASSOC)){
                $loanId=(int)$penalty['loan_id'];

                if(!isset($loanPenalties[$loanId]))
                    $loanPenalties[$loanId]=[];

                $loanPenalties[$loanId][]=$penalty;
            }
        }
    }catch(Throwable $e){
        $loanPenalties=[];
    }
}

$loanPenaltyTotals=[];

foreach($loanPenalties as $loanId=>$penalties){
    $total=0;

    foreach($penalties as $penalty)
        $total+=(float)($penalty['penalty_amount']??0);

    $loanPenaltyTotals[$loanId]=$total;
}

$totalLoans=count($loans);
$activeLoans=$pendingLoans=0;
$totalPrincipal=$totalPayable=0;
$loanPaymentTotals=[];

foreach($loans as $loan){
    $id=(int)($loan['id']??0);
    if(!$id)continue;

    if(array_key_exists('total_paid',$loan))
        $loanPaymentTotals[$id]=(float)$loan['total_paid'];
    elseif(array_key_exists('paid_amount',$loan))
        $loanPaymentTotals[$id]=(float)$loan['paid_amount'];
    else
        $loanPaymentTotals[$id]=0;

    if(!empty($loan['payments'])&&is_array($loan['payments'])){
        $total=0;

        foreach($loan['payments'] as $payment)
            $total+=(float)($payment['amount']??$payment['payment_amount']??$payment['paid_amount']??$payment['total_amount']??0);

        $loanPaymentTotals[$id]=$total;
    }
}

foreach($loans as $loan){
    $status=strtolower($loan['status']??'pending');
    $activeLoans+=($status==='active');
    $pendingLoans+=($status==='pending');
    $totalPrincipal+=(float)($loan['principal_amount']??0);

    $id=(int)($loan['id']??0);
    $payable=(float)($loan['total_payable']??0);
    $paid=(float)($loanPaymentTotals[$id]??0);
    $penalty=(float)($loanPenaltyTotals[$id]??0);

    $totalPayable+=max(0,$payable-$paid)+$penalty;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Loans | Loan Management</title>
<link rel="stylesheet" href="assets/css/style.css">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600&family=Public+Sans:wght@400;500;600;700;800&display=swap">
<style>
:root{
    --lm-ink-900:#16211D;
    --lm-ink-700:#33413B;
    --lm-ink-500:#6B7670;
    --lm-ink-300:#9CA69F;
    --lm-line:#E7E2D6;
    --lm-line-soft:#F0EDE4;
    --lm-surface:#FFFFFF;
    --lm-surface-tint:#FAF8F2;
    --lm-brass:#B8860F;
    --lm-brass-ink:#8A6608;
    --lm-brass-soft:#F7EFD9;
    --lm-forest:#1F7A52;
    --lm-forest-soft:#E7F3EC;
    --lm-rust:#B5451C;
    --lm-rust-soft:#FBEAE2;
    --lm-danger:#B0392E;
    --lm-danger-soft:#FBEBE8;
    --lm-info:#2E5C8A;
    --lm-info-soft:#E9F0F7;
    --lm-font-serif:'Fraunces',Georgia,'Iowan Old Style',serif;
    --lm-font-sans:'Public Sans',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;
}
.container{font-family:var(--lm-font-sans)}
.page-header h1{font-family:var(--lm-font-serif);font-weight:600}
.loan-decision-section{margin-top:25px;padding:18px;background:var(--lm-surface-tint);border:1px solid var(--lm-line);border-radius:12px}
.loan-decision-title{font-size:14px;font-weight:700;color:var(--lm-ink-700);margin-bottom:12px}
.loan-decision-actions{display:flex;gap:12px;align-items:center}
.loan-decision-actions form,.loan-action-form{margin:0;padding:0}
.loan-decision-button{min-width:155px;display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:11px 18px;border-radius:9px;font-size:14px;font-weight:700;cursor:pointer;transition:background .15s ease,transform .15s ease,border-color .15s ease}
.loan-decision-approve{background:var(--lm-forest-soft);color:var(--lm-forest);border:1px solid rgba(31,122,82,.3)}
.loan-decision-approve:hover{background:#DBEEE3;border-color:rgba(31,122,82,.5);transform:translateY(-1px)}
.loan-decision-reject{background:var(--lm-danger-soft);color:var(--lm-danger);border:1px solid rgba(176,57,46,.3)}
.loan-decision-reject:hover{background:#F6DAD6;border-color:rgba(176,57,46,.5);transform:translateY(-1px)}
.loan-decision-button.disabled,.loan-decision-button:disabled{background:var(--lm-line-soft);color:var(--lm-ink-300);border-color:var(--lm-line);box-shadow:none;cursor:not-allowed;opacity:.8;transform:none}
.modal-overlay{position:fixed;inset:0;width:100%;height:100%;background:rgba(22,33,29,.55);display:none;align-items:center;justify-content:center;z-index:9999;padding:20px;box-sizing:border-box}
.modal-overlay.active{display:flex}
.modal{width:100%;max-width:700px;max-height:92vh;overflow-y:auto;background:var(--lm-surface);border-radius:14px;padding:25px;box-sizing:border-box;box-shadow:0 24px 60px rgba(22,33,29,.28);font-family:var(--lm-font-sans)}
.modal-small{max-width:550px}
.modal-header{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:25px}
.modal-header h2{margin:0 0 5px;color:var(--lm-ink-900);font-family:var(--lm-font-serif);font-weight:600}
.modal-header p{margin:0;color:var(--lm-ink-500)}
.modal-close{border:0;background:transparent;font-size:28px;line-height:1;cursor:pointer;color:var(--lm-ink-500)}
.modal-close:hover{color:var(--lm-ink-900)}
.modal-footer{display:flex;justify-content:flex-end;gap:10px;margin-top:25px;flex-wrap:wrap}
.loan-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}
.loan-form-full{grid-column:1/-1}
.form-group{margin-bottom:0}
.form-group label{display:block;margin-bottom:7px;font-weight:600;color:var(--lm-ink-700)}
.form-group input,.form-group select,.form-group textarea{width:100%;box-sizing:border-box}
.account-balance-hint,.penalty-calculation-hint{display:block;margin-top:5px;font-size:12px;color:var(--lm-ink-500)}
.loan-summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin-bottom:25px}
.loan-summary-card{background:var(--lm-surface);border:1px solid var(--lm-line);border-top:3px solid var(--lm-ink-300);border-radius:12px;padding:20px}
.loan-summary-card:nth-child(2){border-top-color:var(--lm-forest)}
.loan-summary-card:nth-child(3){border-top-color:var(--lm-forest)}
.loan-summary-card:nth-child(4){border-top-color:var(--lm-brass)}
.loan-summary-title{font-size:12px;font-weight:600;color:var(--lm-ink-500);margin-bottom:8px}
.loan-summary-value{font-size:25px;font-weight:700;color:var(--lm-ink-900);letter-spacing:-.01em}
.loan-details-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}
.loan-detail-item{padding:14px;background:var(--lm-surface-tint);border-radius:10px;border:1px solid var(--lm-line-soft)}
.loan-detail-label{display:block;font-size:12px;color:var(--lm-ink-500);margin-bottom:5px}
.loan-detail-value{font-weight:600;color:var(--lm-ink-900)}
.loan-detail-full{grid-column:1/-1}
.loan-due-date{display:inline-block;padding:5px 10px;border-radius:7px;background:var(--lm-brass-soft);color:var(--lm-brass-ink);font-size:12px;font-weight:600}
.loan-payment-schedule{margin-top:5px}
.loan-payment-schedule-title{font-size:13px;font-weight:700;color:var(--lm-ink-700);margin-bottom:10px}
.loan-payment-schedule-list{margin:0;padding-left:20px;color:var(--lm-ink-700)}
.loan-payment-schedule-list li{margin-bottom:7px;line-height:1.5}
.loan-payment-schedule-empty{color:var(--lm-ink-300)}
.loan-status{display:inline-block;padding:5px 10px;border-radius:999px;font-size:12px;font-weight:600;text-transform:capitalize}
.loan-status-pending{background:var(--lm-brass-soft);color:var(--lm-brass-ink)}
.loan-status-approved{background:var(--lm-info-soft);color:var(--lm-info)}
.loan-status-active{background:var(--lm-forest-soft);color:var(--lm-forest)}
.loan-status-completed{background:var(--lm-forest-soft);color:var(--lm-forest)}
.loan-status-overdue{background:var(--lm-rust-soft);color:var(--lm-rust)}
.loan-status-cancelled,.loan-status-rejected{background:var(--lm-danger-soft);color:var(--lm-danger)}
.payment-method{display:inline-block;padding:5px 9px;border-radius:7px;font-size:12px;font-weight:600;background:var(--lm-line-soft);color:var(--lm-ink-700)}
.loan-number{font-weight:700;color:var(--lm-ink-900)}
.loan-actions{display:flex;gap:6px;flex-wrap:wrap}
.loan-action-menu{position:relative;display:inline-block}
.loan-action-button{width:36px;height:36px;border:1px solid var(--lm-line);background:var(--lm-surface);border-radius:9px;font-size:22px;line-height:1;cursor:pointer;color:var(--lm-ink-500);display:flex;align-items:center;justify-content:center;padding:0;position:relative;z-index:2;transition:background .15s ease,border-color .15s ease,color .15s ease}
.loan-action-button:hover{background:var(--lm-surface-tint);border-color:var(--lm-ink-300);color:var(--lm-ink-900)}
.loan-action-button:focus-visible{outline:2px solid var(--lm-brass);outline-offset:2px}
.loan-action-dropdown{position:absolute;right:0;top:calc(100% + 6px);min-width:180px;background:var(--lm-surface);border:1px solid var(--lm-line);border-radius:11px;box-shadow:0 16px 34px rgba(22,33,29,.16);padding:6px;z-index:10000;display:none;box-sizing:border-box}
.loan-action-dropdown.active{display:block}
.loan-action-item{width:100%;display:flex;align-items:center;gap:10px;padding:10px 12px;border:0;background:transparent;color:var(--lm-ink-700);text-decoration:none;font-size:14px;font-weight:500;border-radius:8px;cursor:pointer;box-sizing:border-box;text-align:left;transition:background .15s ease,color .15s ease}
.loan-action-item:hover{background:var(--lm-surface-tint);color:var(--lm-ink-900)}
.loan-action-approve{color:var(--lm-forest)}
.loan-action-approve:hover{background:var(--lm-forest-soft)}
.loan-action-danger{color:var(--lm-danger)}
.loan-action-danger:hover{background:var(--lm-danger-soft)}
.loan-action-penalty{color:var(--lm-brass-ink)}
.loan-action-penalty:hover{background:var(--lm-brass-soft)}
.penalty-summary{padding:15px;background:var(--lm-brass-soft);border:1px solid rgba(184,134,15,.3);border-radius:11px;margin-bottom:20px}
.penalty-summary-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.penalty-summary-item{padding:10px;background:var(--lm-surface);border-radius:8px;border:1px solid var(--lm-line-soft)}
.penalty-summary-label{display:block;font-size:12px;color:var(--lm-ink-500);margin-bottom:4px}
.penalty-summary-value{font-weight:700;color:var(--lm-ink-900)}
.penalty-total-box{margin-top:18px;padding:15px;background:var(--lm-surface-tint);border:1px solid var(--lm-line);border-radius:11px}
.penalty-total-row{display:flex;justify-content:space-between;align-items:center;gap:15px}
.penalty-total-label{font-weight:600;color:var(--lm-ink-700)}
.penalty-total-value{font-size:20px;font-weight:800;color:var(--lm-brass-ink)}
.loan-penalty-list{margin:0;padding-left:20px;color:var(--lm-ink-700)}
.loan-penalty-list li{margin-bottom:8px;line-height:1.45}
.loan-penalty-amount{font-weight:700;color:var(--lm-brass-ink)}
.loan-penalty-reason{display:block;font-size:12px;color:var(--lm-ink-500);margin-top:2px}

/* FILTER BAR */
.loan-filter-card{background:var(--lm-surface);border:1px solid var(--lm-line);border-radius:12px;padding:18px 20px;margin-top:20px}
.loan-filter-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
.loan-filter-search{grid-column:span 2}
.loan-filter-group{min-width:0}
.loan-filter-label{display:block;margin-bottom:6px;color:var(--lm-ink-700);font-size:12px;font-weight:600}
.loan-filter-input,.loan-filter-select{width:100%;height:40px;box-sizing:border-box;padding:0 12px;border:1px solid var(--lm-line);border-radius:8px;background:var(--lm-surface);color:var(--lm-ink-900);font-family:inherit;font-size:13px;outline:none;transition:border-color .15s ease,box-shadow .15s ease}
.loan-filter-input:focus,.loan-filter-select:focus{border-color:var(--lm-brass);box-shadow:0 0 0 3px rgba(184,134,15,.14)}
.loan-filter-footer{display:flex;align-items:center;justify-content:space-between;gap:15px;margin-top:16px;padding-top:14px;border-top:1px solid var(--lm-line-soft)}
.loan-filter-count{color:var(--lm-ink-500);font-size:13px}
.loan-filter-count strong{color:var(--lm-ink-900)}
.loan-filter-reset{height:36px;padding:0 14px;border:1px solid var(--lm-line);border-radius:8px;background:var(--lm-surface);color:var(--lm-ink-700);font-family:inherit;font-size:13px;font-weight:600;cursor:pointer;transition:background .15s ease}
.loan-filter-reset:hover{background:var(--lm-surface-tint)}
.loan-filter-empty{display:none;margin-top:20px;padding:45px 20px;background:var(--lm-surface);border:1px solid var(--lm-line);border-radius:12px;text-align:center}
.loan-filter-empty h3{margin:0 0 6px;color:var(--lm-ink-900);font-size:16px}
.loan-filter-empty p{margin:0;color:var(--lm-ink-500);font-size:13px}

@media(max-width:1100px){
    .loan-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
    .loan-filter-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:700px){
    .loan-form-grid,.loan-details-grid,.penalty-summary-grid{grid-template-columns:1fr}
    .loan-form-full,.loan-detail-full{grid-column:auto}
    .loan-summary-grid{grid-template-columns:1fr}
    .loan-decision-actions{flex-direction:column;align-items:stretch}
    .loan-decision-actions form{width:100%}
    .loan-decision-button{width:100%}
    .modal-footer{justify-content:stretch}
    .loan-filter-grid{grid-template-columns:1fr}
    .loan-filter-search{grid-column:auto}
    .loan-filter-footer{flex-direction:column;align-items:stretch}
    .loan-filter-reset{width:100%}
}
@media(prefers-reduced-motion:reduce){
    .loan-decision-button,.loan-action-button,.loan-action-item,.loan-filter-input,.loan-filter-select,.loan-filter-reset{transition:none}
}
</style>
</head>
<body>

<?php require APP_PATH.'/views/layouts/sidebar.php'; ?>

<div class="main-content">

<nav class="navbar">
<div class="page-title">Loans</div>
<div class="user-info">
<span class="user-name"><?=htmlspecialchars($user['full_name']??$user['username']??'User')?></span>
<span class="badge"><?=htmlspecialchars($tenantRole??'User')?></span>
</div>
</nav>

<div class="container">

<div class="page-header">
<div>
<h1>Loans</h1>
<p>Manage borrower loans, payments and loan status.</p>
</div>
<button type="button" class="btn btn-primary" onclick="openCreateLoanModal()">+ Create Loan</button>
</div>

<?php if($success): ?>
<div class="alert alert-success" style="margin-bottom:20px"><?=htmlspecialchars($success)?></div>
<?php endif; ?>

<?php if($error): ?>
<div class="alert alert-danger" style="margin-bottom:20px"><?=htmlspecialchars($error)?></div>
<?php endif; ?>

<div class="loan-summary-grid">

<div class="loan-summary-card">
<div class="loan-summary-title">Total Loans</div>
<div class="loan-summary-value"><?=number_format($totalLoans)?></div>
</div>

<div class="loan-summary-card">
<div class="loan-summary-title">Active Loans</div>
<div class="loan-summary-value"><?=number_format($activeLoans)?></div>
</div>

<div class="loan-summary-card">
<div class="loan-summary-title">Total Principal</div>
<div class="loan-summary-value">₱<?=number_format($totalPrincipal,2)?></div>
</div>

<div class="loan-summary-card">
<div class="loan-summary-title">Total Payable</div>
<div class="loan-summary-value">₱<?=number_format($totalPayable,2)?></div>
</div>

</div>

<?php if(empty($loans)): ?>

<div class="form-card" style="margin-top:20px">
<div class="empty-state">
<h3>No Loans Found</h3>
<p>You haven't created any loans yet.</p>
<br>
<button type="button" class="btn btn-primary" onclick="openCreateLoanModal()">Create Your First Loan</button>
</div>
</div>

<?php else: ?>

<!-- FILTER BAR -->

<div class="loan-filter-card">

<div class="loan-filter-grid">

<div class="loan-filter-group loan-filter-search">
<label class="loan-filter-label" for="loanFilterSearch">Search</label>
<input type="text" id="loanFilterSearch" class="loan-filter-input" placeholder="Loan number or borrower name..." autocomplete="off">
</div>

<div class="loan-filter-group">
<label class="loan-filter-label" for="loanFilterStatus">Status</label>
<select id="loanFilterStatus" class="loan-filter-select">
<option value="">All Statuses</option>
<option value="pending">Pending</option>
<option value="approved">Approved</option>
<option value="active">Active</option>
<option value="overdue">Overdue</option>
<option value="completed">Completed</option>
<option value="rejected">Rejected</option>
<option value="cancelled">Cancelled</option>
</select>
</div>

<div class="loan-filter-group">
<label class="loan-filter-label" for="loanFilterPayment">Payment Method</label>
<select id="loanFilterPayment" class="loan-filter-select">
<option value="">All Methods</option>
<option value="installment">Installment</option>
<option value="full_payment">Full Payment</option>
</select>
</div>

<div class="loan-filter-group">
<label class="loan-filter-label" for="loanFilterCategory">Category</label>
<select id="loanFilterCategory" class="loan-filter-select">
<option value="">All Categories</option>
<?php foreach($categories as $filterCategory):
$filterCategoryName=trim((string)($filterCategory['name']??$filterCategory['category_name']??''));
if($filterCategoryName==='')continue;
?>
<option value="<?=htmlspecialchars(strtolower($filterCategoryName),ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars($filterCategoryName)?></option>
<?php endforeach; ?>
</select>
</div>

<div class="loan-filter-group">
<label class="loan-filter-label" for="loanFilterDueFrom">Due Date From</label>
<input type="date" id="loanFilterDueFrom" class="loan-filter-input">
</div>

<div class="loan-filter-group">
<label class="loan-filter-label" for="loanFilterDueTo">Due Date To</label>
<input type="date" id="loanFilterDueTo" class="loan-filter-input">
</div>

<div class="loan-filter-group loan-filter-search">
<label class="loan-filter-label" for="loanFilterSort">Sort By</label>
<select id="loanFilterSort" class="loan-filter-select">
<option value="default">Default order</option>
<option value="due_asc">Due date — soonest first</option>
<option value="due_desc">Due date — latest first</option>
<option value="principal_desc">Principal — highest first</option>
<option value="principal_asc">Principal — lowest first</option>
<option value="payable_desc">Total payable — highest first</option>
<option value="payable_asc">Total payable — lowest first</option>
<option value="borrower_asc">Borrower name — A to Z</option>
<option value="borrower_desc">Borrower name — Z to A</option>
</select>
</div>

</div>

<div class="loan-filter-footer">
<div class="loan-filter-count" id="loanFilterCount">Showing <strong><?=number_format($totalLoans)?></strong> of <strong><?=number_format($totalLoans)?></strong> loans</div>
<button type="button" class="loan-filter-reset" id="loanFilterReset">Reset Filters</button>
</div>

</div>

<div class="table-container" style="margin-top:20px" id="loansTableContainer">

<table id="loansTable">

<thead>
<tr>
<th>Loan Number</th>
<th>Borrower</th>
<th>Principal</th>
<th>Interest</th>
<th>Total Payable</th>
<th>Payment Method</th>
<th>Term</th>
<th>Due Date</th>
<th>Status</th>
<th>Actions</th>
</tr>
</thead>

<tbody>

<?php
$js=fn($v)=>htmlspecialchars(json_encode($v,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT),ENT_QUOTES,'UTF-8');
$attr=fn($v)=>htmlspecialchars(strtolower(trim((string)$v)),ENT_QUOTES,'UTF-8');
?>

<?php foreach($loans as $rowIndex=>$loan): ?>

<?php

$loanId=(int)($loan['id']??0);
$loanNumber=$loan['loan_number']??'';
$borrowerName=$loan['borrower_name']??$loan['full_name']??$loan['borrower']??'Unknown Borrower';
$principal=(float)($loan['principal_amount']??0);
$interest=(float)($loan['total_interest']??0);
$originalPayable=(float)($loan['total_payable']??0);
$paidAmount=(float)($loanPaymentTotals[$loanId]??0);
$penaltyTotal=(float)($loanPenaltyTotals[$loanId]??0);
$payable=max(0,$originalPayable-$paidAmount)+$penaltyTotal;
$rate=(float)($loan['interest_rate']??0);
$interestType=$loan['interest_type']??'flat';
$term=(int)($loan['term']??1);
$termPeriod=$loan['term_period']??'months';
$paymentType=$loan['payment_type']??'installment';
$fee=(float)($loan['processing_fee']??0);
$releaseDate=$loan['release_date']??'';
$firstDate=$loan['first_payment_date']??'';
$status=strtolower($loan['status']??'pending');
$purpose=$loan['purpose']??'';
$notes=$loan['notes']??'';
$category=$loan['category_name']??'';
$scheduleId=(int)($loan['schedule_id']??0);

$systemDueDate=$loan['due_date']??'';

if(!$systemDueDate)
    $systemDueDate=calculateLoanDueDate($firstDate,$releaseDate,$term,$termPeriod);

$displayStatus=$status;

if(
    $systemDueDate&&
    $payable>0&&
    $systemDueDate<date('Y-m-d')&&
    in_array($status,['active','approved','pending'],true)
){
    $displayStatus='overdue';
}

$rowPaymentKey=strtolower(trim((string)$paymentType));

if($rowPaymentKey==='')
    $rowPaymentKey='installment';

?>

<tr
    data-order="<?=(int)$rowIndex?>"
    data-loan-number="<?=$attr($loanNumber)?>"
    data-borrower="<?=$attr($borrowerName)?>"
    data-status="<?=$attr($displayStatus)?>"
    data-payment="<?=$attr($rowPaymentKey)?>"
    data-category="<?=$attr($category)?>"
    data-due="<?=$systemDueDate?htmlspecialchars(substr((string)$systemDueDate,0,10),ENT_QUOTES,'UTF-8'):''?>"
    data-principal="<?=$principal?>"
    data-payable="<?=$payable?>"
>

<td><span class="loan-number"><?=htmlspecialchars($loanNumber)?></span></td>

<td><?=htmlspecialchars($borrowerName)?></td>

<td><strong>₱<?=number_format($principal,2)?></strong></td>

<td>₱<?=number_format($interest,2)?></td>

<td><strong>₱<?=number_format($payable,2)?></strong></td>

<td><span class="payment-method"><?=htmlspecialchars(formatPaymentMethod($paymentType))?></span></td>

<td><?=$term?></td>

<td>
<?php if($systemDueDate): ?>
<span class="loan-due-date"><?=htmlspecialchars((new DateTime($systemDueDate))->format('F j, Y'))?></span>
<?php else: ?>
-
<?php endif; ?>
</td>

<td>
<span class="loan-status loan-status-<?=htmlspecialchars($displayStatus)?>">
<?=htmlspecialchars(ucfirst($displayStatus))?>
</span>
</td>

<td>

<div class="loan-action-menu">

<button type="button" class="loan-action-button" onclick="toggleLoanActions(<?=$loanId?>)" aria-expanded="false" data-loan-id="<?=$loanId?>">⋮</button>

<div class="loan-action-dropdown" id="loan-actions-<?=$loanId?>">

<button type="button" class="loan-action-item" onclick="closeLoanActions();openLoanDetails(
<?=$loanId?>,
<?=$js($loanNumber)?>,
<?=$js($borrowerName)?>,
<?=$js($category)?>,
<?=$js($principal)?>,
<?=$js($rate)?>,
<?=$js($interestType)?>,
<?=$js($term)?>,
<?=$js($termPeriod)?>,
<?=$js($paymentType)?>,
<?=$js($fee)?>,
<?=$js($interest)?>,
<?=$js($payable)?>,
<?=$js($releaseDate)?>,
<?=$js($firstDate)?>,
<?=$js($displayStatus)?>,
<?=$js($purpose)?>,
<?=$js($notes)?>,
<?=$js($penaltyTotal)?>,
<?=$js($loanPenalties[$loanId]??[])?>
)">
<span>👁</span> View Details
</button>

<button type="button" class="loan-action-item" onclick="closeLoanActions();openLoanEdit(
<?=$loanId?>,
<?=$js($borrowerName)?>,
<?=$js($category)?>,
<?=$js($principal)?>,
<?=$js($rate)?>,
<?=$js($interestType)?>,
<?=$js($term)?>,
<?=$js($termPeriod)?>,
<?=$js($paymentType)?>,
<?=$js($fee)?>,
<?=$js($releaseDate)?>,
<?=$js($firstDate)?>,
<?=$js($purpose)?>,
<?=$js($notes)?>
)">
<span>✏️</span> Edit
</button>

<a href="index.php?url=loans/payment&id=<?=$loanId?>" class="loan-action-item" onclick="closeLoanActions()">
<span>💵</span> Payment
</a>

<button type="button" class="loan-action-item loan-action-penalty" onclick="closeLoanActions();openPenaltyModal(
<?=$loanId?>,
<?=$js($loanNumber)?>,
<?=$js($borrowerName)?>,
0,
<?=$js($payable)?>
)">
<span>⚠️</span> Penalty
</button>

<form method="POST" action="index.php?url=loans/delete" onsubmit="return confirm('Are you sure you want to permanently delete this loan? This action cannot be undone.')">
<input type="hidden" name="id" value="<?=$loanId?>">
<button type="submit" class="loan-action-item loan-action-danger">
<span>🗑</span> Delete
</button>
</form>

</div>
</div>

</td>

</tr>

<?php endforeach; ?>

</tbody>
</table>

</div>

<div class="loan-filter-empty" id="loanFilterEmpty">
<h3>No loans match your filters</h3>
<p>Try changing or resetting the filters above.</p>
</div>

<?php endif; ?>

</div>
</div>

<!-- EDIT LOAN MODAL -->

<div class="modal-overlay" id="editLoanModal" onclick="closeEditLoanModal(event)">
<div class="modal" onclick="event.stopPropagation()">

<div class="modal-header">
<div>
<h2>Edit Loan</h2>
<p>Update the loan information.</p>
</div>
<button type="button" class="modal-close" onclick="closeEditLoanModal()">&times;</button>
</div>

<form method="POST" action="index.php?url=loans/update" id="editLoanForm">

<input type="hidden" name="id" id="edit_loan_id">

<div class="loan-form-grid">

<div class="form-group">
<label>Borrower</label>
<input type="text" id="edit_borrower" readonly>
</div>

<div class="form-group">
<label>Loan Category</label>
<input type="text" id="edit_category" readonly>
</div>

<div class="form-group">
<label>Principal Amount</label>
<input type="number" id="edit_principal_amount" name="principal_amount" min=".01" step=".01" required>
</div>

<div class="form-group">
<label>Interest Rate (%)</label>
<input type="number" id="edit_interest_rate" name="interest_rate" min="0" step=".01" required>
</div>

<div class="form-group">
<label>Interest Type</label>
<select id="edit_interest_type" name="interest_type" required>
<option value="flat">Flat</option>
<option value="reducing_balance">Reducing Balance</option>
</select>
</div>

<div class="form-group">
<label>Payment Type</label>
<select id="edit_payment_type" name="payment_type" required>
<option value="installment">Installment</option>
<option value="full_payment">Full Payment</option>
</select>
</div>

<div class="form-group">
<label>Term</label>
<input type="number" id="edit_term" name="term" min="1" required>
</div>

<div class="form-group">
<label>Term Period</label>
<select id="edit_term_period" name="term_period" required>
<option value="every_15_days">Every 15 Days</option>
<option value="days">Days</option>
<option value="weeks">Weeks</option>
<option value="months">Months</option>
<option value="years">Years</option>
</select>
</div>

<div class="form-group">
<label>Processing Fee</label>
<input type="number" id="edit_processing_fee" name="processing_fee" min="0" step=".01">
</div>

<div class="form-group">
<label>Release Date</label>
<input type="date" id="edit_release_date" name="release_date">
</div>

<div class="form-group">
<label>First Payment Date</label>
<input type="date" id="edit_first_payment_date" name="first_payment_date">
</div>

<div class="form-group loan-form-full">
<label>Purpose</label>
<input type="text" id="edit_purpose" name="purpose" maxlength="255">
</div>

<div class="form-group loan-form-full">
<label>Notes</label>
<textarea id="edit_notes" name="notes" rows="4"></textarea>
</div>

</div>

<div class="modal-footer">
<button type="button" class="btn btn-secondary" onclick="closeEditLoanModal()">Cancel</button>
<button type="submit" class="btn btn-primary">Save Changes</button>
</div>

</form>
</div>
</div>

<!-- CREATE LOAN MODAL -->

<div class="modal-overlay" id="createLoanModal" onclick="closeCreateLoanModal(event)">
<div class="modal" onclick="event.stopPropagation()">

<div class="modal-header">
<div>
<h2>Create Loan</h2>
<p>Create a new borrower loan.</p>
</div>
<button type="button" class="modal-close" onclick="closeCreateLoanModal()">&times;</button>
</div>

<form method="POST" action="index.php?url=loans/store" id="createLoanForm">

<div class="loan-form-grid">

<div class="form-group">
<label>Borrower</label>
<select id="borrower_id" name="borrower_id" required>
<option value="">Select Borrower</option>

<?php foreach($borrowers as $borrower):
$id=(int)($borrower['id']??0);
$name=$borrower['full_name']??trim(($borrower['first_name']??'').' '.($borrower['middle_name']??'').' '.($borrower['last_name']??''));
$name=$name?:($borrower['name']??'Borrower');
?>

<option value="<?=$id?>"><?=htmlspecialchars($name)?></option>

<?php endforeach; ?>

</select>
</div>

<div class="form-group">
<label>Loan Category</label>
<select id="category_id" name="category_id">
<option value="">Select Category</option>

<?php foreach($categories as $category):
$id=(int)($category['id']??0);
$name=$category['name']??$category['category_name']??'Category';
?>

<option value="<?=$id?>"><?=htmlspecialchars($name)?></option>

<?php endforeach; ?>

</select>
</div>

<div class="form-group">
<label>Account</label>
<select id="account_id" name="account_id" required>
<option value="">Select Account</option>

<?php foreach($accounts as $account):
$id=(int)($account['id']??0);
$name=$account['account_name']??'Account';
$balance=(float)($account['balance']??0);
?>

<option value="<?=$id?>" data-balance="<?=$balance?>"><?=htmlspecialchars($name)?> - ₱<?=number_format($balance,2)?></option>

<?php endforeach; ?>

</select>

<span class="account-balance-hint" id="accountBalanceHint">Select an account.</span>
</div>

<div class="form-group">
<label>Principal Amount</label>
<input type="number" id="principal_amount" name="principal_amount" min=".01" step=".01" required>
</div>

<div class="form-group">
<label>Interest Rate (%)</label>
<input type="number" id="interest_rate" name="interest_rate" min="0" step=".01" value="0.00" required>
</div>

<div class="form-group">
<label>Interest Type</label>
<select id="interest_type" name="interest_type" required>
<option value="flat">Flat</option>
<option value="reducing_balance">Reducing Balance</option>
</select>
</div>

<div class="form-group">
<label>Payment Type</label>
<select id="payment_type" name="payment_type" required>
<option value="installment">Installment</option>
<option value="full_payment">Full Payment</option>
</select>
</div>

<div class="form-group">
<label>Term</label>
<input type="number" id="term" name="term" min="1" value="1" required>
</div>

<div class="form-group">
<label>Term Period</label>
<select id="term_period" name="term_period" required>
<option value="every_15_days">Every 15 Days</option>
<option value="days">Days</option>
<option value="weeks">Weeks</option>
<option value="months" selected>Months</option>
<option value="years">Years</option>
</select>
</div>

<div class="form-group">
<label>Processing Fee</label>
<input type="number" id="processing_fee" name="processing_fee" min="0" step=".01" value="0.00">
</div>

<div class="form-group">
<label>Release Date</label>
<input type="date" id="release_date" name="release_date">
</div>

<div class="form-group">
<label>First Payment Date</label>
<input type="date" id="first_payment_date" name="first_payment_date">
<span class="account-balance-hint">Leave blank to calculate automatically.</span>
</div>

<div class="form-group loan-form-full">
<label>Purpose</label>
<input type="text" id="purpose" name="purpose" maxlength="255" placeholder="Example: Business capital">
</div>

<div class="form-group loan-form-full">
<label>Notes</label>
<textarea id="notes" name="notes" rows="4" placeholder="Additional notes..."></textarea>
</div>

</div>

<div class="modal-footer">
<button type="button" class="btn btn-secondary" onclick="closeCreateLoanModal()">Cancel</button>
<button type="submit" class="btn btn-primary">Create Loan</button>
</div>

</form>
</div>
</div>

<!-- LOAN DETAILS MODAL -->

<div class="modal-overlay" id="loanDetailsModal" onclick="closeLoanDetails(event)">
<div class="modal" onclick="event.stopPropagation()">

<div class="modal-header">
<div>
<h2>Loan Details</h2>
<p>Complete information about this loan.</p>
</div>
<button type="button" class="modal-close" onclick="closeLoanDetails()">&times;</button>
</div>

<div class="loan-details-grid">

<?php

$details=[
    'loan_number'=>'Loan Number',
    'borrower'=>'Borrower',
    'category'=>'Category',
    'payment_method'=>'Payment Type',
    'status'=>'Status',
    'principal'=>'Principal Amount',
    'interest_rate'=>'Interest Rate',
    'interest_type'=>'Interest Type',
    'term'=>'Term',
    'due_date'=>'Due Date',
    'processing_fee'=>'Processing Fee',
    'total_interest'=>'Total Interest',
    'penalty'=>'Penalty Amount',
    'total_payable'=>'Total Payable',
    'release_date'=>'Release Date',
    'first_payment_date'=>'First Payment Date',
    'purpose'=>'Purpose',
    'notes'=>'Notes'
];

foreach($details as $id=>$label):
?>

<div class="loan-detail-item <?=$id==='notes'?'loan-detail-full':''?>">
<span class="loan-detail-label"><?=$label?></span>
<span class="loan-detail-value" id="detail_<?=$id?>">-</span>
</div>

<?php endforeach; ?>

<div class="loan-detail-item loan-detail-full">
<span class="loan-detail-label">Applied Penalties</span>
<div id="detail_penalties">
<span class="loan-payment-schedule-empty">No penalties applied.</span>
</div>
</div>

<div class="loan-detail-item loan-detail-full">
<span class="loan-detail-label">Payment Schedule</span>
<div class="loan-payment-schedule" id="detail_payment_schedule">
<span class="loan-payment-schedule-empty">No payment schedule available.</span>
</div>
</div>

</div>

<div class="modal-footer">

<form method="POST" action="index.php?url=loans/approve" id="approveLoanForm">
<input type="hidden" name="id" id="approve_loan_id">
<button type="submit" id="approveLoanButton" class="loan-decision-button loan-decision-approve">✓ Approve Loan</button>
</form>

<form method="POST" action="index.php?url=loans/reject" id="rejectLoanForm">
<input type="hidden" name="id" id="reject_loan_id">
<button type="submit" id="rejectLoanButton" class="loan-decision-button loan-decision-reject">✕ Reject Loan</button>
</form>

<button type="button" class="btn btn-secondary" onclick="closeLoanDetails()">Close</button>

</div>
</div>
</div>

<!-- PENALTY MODAL -->

<div class="modal-overlay" id="penaltyModal" onclick="closePenaltyModal(event)">
<div class="modal modal-small" onclick="event.stopPropagation()">

<div class="modal-header">
<div>
<h2>Apply Penalty</h2>
<p>Apply a penalty to this loan.</p>
</div>
<button type="button" class="modal-close" onclick="closePenaltyModal()">&times;</button>
</div>

<div class="penalty-summary">

<div class="penalty-summary-grid">

<div class="penalty-summary-item">
<span class="penalty-summary-label">Loan Number</span>
<span class="penalty-summary-value" id="penalty_loan_number">-</span>
</div>

<div class="penalty-summary-item">
<span class="penalty-summary-label">Borrower</span>
<span class="penalty-summary-value" id="penalty_borrower">-</span>
</div>

<div class="penalty-summary-item">
<span class="penalty-summary-label">Loan Payable</span>
<span class="penalty-summary-value" id="penalty_loan_payable">₱0.00</span>
</div>

<div class="penalty-summary-item">
<span class="penalty-summary-label">Schedule</span>
<span class="penalty-summary-value" id="penalty_schedule_display">Finding schedule...</span>
</div>

</div>
</div>

<form method="POST" action="index.php?url=loans/penalty/store" id="penaltyForm">

<input type="hidden" name="loan_id" id="penalty_loan_id">
<input type="hidden" name="schedule_id" id="penalty_schedule_id">

<div class="loan-form-grid">

<div class="form-group">
<label>Penalty Type</label>
<select name="penalty_type" id="penalty_type" required>
<option value="fixed">Fixed Amount</option>
<option value="percentage">Percentage</option>
</select>
</div>

<div class="form-group">
<label>Rate / Amount</label>
<input type="number" name="penalty_base_rate" id="penalty_rate" min="0" step=".01" value="0" required>
<span class="penalty-calculation-hint" id="penaltyRateHint">Enter the fixed penalty amount.</span>
</div>

<div class="form-group">
<label>Base Amount</label>
<input type="number" name="base_amount" id="penalty_base_amount" min="0" step=".01" readonly>
</div>

<div class="form-group">
<label>Penalty Amount</label>
<input type="number" name="penalty_amount" id="penalty_amount" min=".01" step=".01" required>
</div>

<div class="form-group loan-form-full">
<label>Reason</label>
<textarea name="reason" id="penalty_reason" rows="3" required placeholder="Enter reason for penalty..."></textarea>
</div>

</div>

<div class="penalty-total-box">

<div class="penalty-total-row">
<span class="penalty-total-label">Calculated Penalty</span>
<span class="penalty-total-value" id="penalty_total_display">₱0.00</span>
</div>

</div>

<div class="modal-footer">
<button type="button" class="btn btn-secondary" onclick="closePenaltyModal()">Cancel</button>
<button type="submit" class="btn btn-primary">Apply Penalty</button>
</div>

</form>

</div>
</div>

<script>

function formatPaymentMethod(v){
    v=String(v||'installment').toLowerCase();
    return v==='full_payment'?'Full Payment':v==='installment'?'Installment':formatText(v);
}

function formatMoney(v){
    return '₱'+Number(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
}

function formatText(v){
    if(!v)return'-';
    return String(v).replace(/_/g,' ').replace(/\b\w/g,x=>x.toUpperCase());
}

function escapeHtml(v){
    return String(v??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

function createStatusBadge(v){
    v=String(v||'pending').toLowerCase().trim();
    return `<span class="loan-status loan-status-${escapeHtml(v)}">${escapeHtml(formatText(v))}</span>`;
}

/*
|--------------------------------------------------------------------------
| FIRST PAYMENT DATE — AUTO-CALCULATION STATE
|--------------------------------------------------------------------------
| true  = the user typed in the First Payment Date field themselves,
|         so auto-calculation must NOT overwrite it.
| false = the field is still "automatic" and keeps updating whenever
|         Release Date or Term Period changes.
|--------------------------------------------------------------------------
*/

let firstPaymentManuallySet=false;

function openCreateLoanModal(){

    /* Start every new loan with a fresh, automatic First Payment Date. */

    firstPaymentManuallySet=false;

    const firstPaymentField=document.getElementById('first_payment_date');

    if(firstPaymentField)
        firstPaymentField.value='';

    document.getElementById('createLoanModal')?.classList.add('active');

    updateAutomaticFirstPaymentDate();
}

function closeCreateLoanModal(e){
    if(e&&e.target!==e.currentTarget)return;
    document.getElementById('createLoanModal')?.classList.remove('active');
}

function closeEditLoanModal(e){
    if(e&&e.target!==e.currentTarget)return;
    document.getElementById('editLoanModal')?.classList.remove('active');
}

function closeLoanDetails(e){
    if(e&&e.target!==e.currentTarget)return;
    document.getElementById('loanDetailsModal')?.classList.remove('active');
}

function closePenaltyModal(e){
    if(e&&e.target!==e.currentTarget)return;
    document.getElementById('penaltyModal')?.classList.remove('active');
}

function toggleLoanActions(id){
    const dropdown=document.getElementById('loan-actions-'+id);
    if(!dropdown)return;

    const menu=dropdown.closest('.loan-action-menu');
    const button=menu?.querySelector('.loan-action-button');
    const open=dropdown.classList.contains('active');

    closeLoanActions();

    if(!open){
        dropdown.classList.add('active');
        button?.setAttribute('aria-expanded','true');
    }
}

function closeLoanActions(){
    document.querySelectorAll('.loan-action-dropdown.active').forEach(d=>{
        d.classList.remove('active');
        d.closest('.loan-action-menu')?.querySelector('.loan-action-button')?.setAttribute('aria-expanded','false');
    });
}

document.addEventListener('click',e=>{
    if(!e.target.closest('.loan-action-menu'))closeLoanActions();
});

function openLoanEdit(id,borrower,category,principal,rate,interestType,term,termPeriod,paymentType,fee,releaseDate,firstDate,purpose,notes){
    const modal=document.getElementById('editLoanModal');

    if(!modal)return;

    const set=(id,v)=>{
        const e=document.getElementById(id);
        if(e)e.value=v??'';
    };

    set('edit_loan_id',id);
    set('edit_borrower',borrower);
    set('edit_category',category);
    set('edit_principal_amount',principal);
    set('edit_interest_rate',rate);
    set('edit_interest_type',interestType||'flat');
    set('edit_payment_type',paymentType||'installment');
    set('edit_term',term||1);
    set('edit_term_period',termPeriod||'months');
    set('edit_processing_fee',fee||0);
    set('edit_release_date',releaseDate);
    set('edit_first_payment_date',firstDate);
    set('edit_purpose',purpose);
    set('edit_notes',notes);

    modal.classList.add('active');
}

document.getElementById('editLoanForm')?.addEventListener('submit',e=>{
    if(!document.getElementById('edit_loan_id')?.value){
        e.preventDefault();
        alert('No loan selected.');
    }else if(!confirm('Are you sure you want to save these changes?')){
        e.preventDefault();
    }
});

const accountSelect=document.getElementById('account_id');
const principalInput=document.getElementById('principal_amount');
const accountBalanceHint=document.getElementById('accountBalanceHint');

function updateAccountBalanceHint(){
    if(!accountSelect||!accountBalanceHint)return;

    const option=accountSelect.options[accountSelect.selectedIndex];

    if(!option?.value){
        accountBalanceHint.textContent='Select an account to see its available balance.';
        return;
    }

    accountBalanceHint.textContent='Available balance: '+formatMoney(option.dataset.balance);
}

accountSelect?.addEventListener('change',updateAccountBalanceHint);

document.getElementById('createLoanForm')?.addEventListener('submit',e=>{
    const option=accountSelect?.options[accountSelect.selectedIndex];

    if(!option?.value){
        e.preventDefault();
        alert('Please select a disbursement account.');
        accountSelect?.focus();
        return;
    }

    const balance=Number(option.dataset.balance||0);
    const principal=Number(principalInput?.value||0);

    if(principal<=0){
        e.preventDefault();
        alert('Principal amount must be greater than zero.');
        principalInput?.focus();
    }else if(principal>balance){
        e.preventDefault();
        alert('Insufficient balance in the selected account.\n\nAvailable balance: '+formatMoney(balance)+'\nPrincipal amount: '+formatMoney(principal));
        principalInput?.focus();
    }
});

const releaseDateInput=document.getElementById('release_date');
const firstPaymentInput=document.getElementById('first_payment_date');
const termPeriodInput=document.getElementById('term_period');

function formatDateForInput(d){
    return [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');
}

function parseLocalDate(v){
    if(!v)return null;

    const p=String(v).split('-');

    if(p.length!==3)return null;

    const d=new Date(Number(p[0]),Number(p[1])-1,Number(p[2]));

    return isNaN(d.getTime())?null:d;
}

function addPaymentPeriod(date,period,amount=1){
    const d=new Date(date.getTime());
    amount=Math.max(Number(amount)||1,1);
    period=String(period||'months').toLowerCase();

    if(period==='days'){
        d.setDate(d.getDate()+amount);
    }else if(period==='every_15_days'){
        d.setDate(d.getDate()+amount*15);
    }else if(period==='weeks'){
        d.setDate(d.getDate()+amount*7);
    }else if(period==='years'){
        d.setFullYear(d.getFullYear()+amount);
    }else{
        const day=d.getDate();
        d.setDate(1);
        d.setMonth(d.getMonth()+amount);
        d.setDate(Math.min(day,new Date(d.getFullYear(),d.getMonth()+1,0).getDate()));
    }

    return d;
}

function formatDisplayDate(d){
    return d?d.toLocaleDateString('en-PH',{year:'numeric',month:'long',day:'numeric'}):'-';
}

/*
|--------------------------------------------------------------------------
| AUTO-CALCULATE FIRST PAYMENT DATE
|--------------------------------------------------------------------------
| First payment = Release Date + 1 Term Period.
| (The Term number only affects the FINAL due date, not the first one.)
|
| Keeps recalculating whenever Release Date or Term Period changes,
| until the user types into the First Payment Date field themselves.
|--------------------------------------------------------------------------
*/

function updateAutomaticFirstPaymentDate(){

    if(!releaseDateInput||!firstPaymentInput||!termPeriodInput)return;

    if(firstPaymentManuallySet)return;

    if(!releaseDateInput.value){
        firstPaymentInput.value='';
        return;
    }

    const d=parseLocalDate(releaseDateInput.value);

    if(d)
        firstPaymentInput.value=formatDateForInput(addPaymentPeriod(d,termPeriodInput.value,1));
}

/*
| Setting .value from JavaScript does NOT fire an "input" event, so this
| only runs when the USER types or picks a date themselves. If they clear
| the field it goes back to automatic mode.
*/

firstPaymentInput?.addEventListener('input',()=>{
    firstPaymentManuallySet=firstPaymentInput.value!=='';
});

releaseDateInput?.addEventListener('change',updateAutomaticFirstPaymentDate);
releaseDateInput?.addEventListener('input',updateAutomaticFirstPaymentDate);
termPeriodInput?.addEventListener('change',updateAutomaticFirstPaymentDate);

function calculateFinalDueDate(firstPaymentDateValue,term,termPeriod){
    if(!firstPaymentDateValue)return null;

    const firstDate=parseLocalDate(firstPaymentDateValue);

    if(!firstDate)return null;

    return addPaymentPeriod(firstDate,termPeriod,Math.max(Number(term||1),1)-1);
}

function generatePaymentSchedule(releaseDateValue,firstPaymentDateValue,term,termPeriod,paymentType,totalPayable){

    const container=document.getElementById('detail_payment_schedule');

    if(!container)return;

    let firstDue=firstPaymentDateValue?parseLocalDate(firstPaymentDateValue):null;

    if(!firstDue&&releaseDateValue){
        const release=parseLocalDate(releaseDateValue);
        if(release)firstDue=addPaymentPeriod(release,termPeriod,1);
    }

    if(!firstDue){
        container.innerHTML='<span class="loan-payment-schedule-empty">Release date is required to calculate the due date.</span>';
        return;
    }

    if(String(paymentType).toLowerCase()==='full_payment'){
        container.innerHTML='<div class="loan-payment-schedule-title">Full Payment Due Date</div><ol class="loan-payment-schedule-list"><li><strong>'+escapeHtml(formatDisplayDate(firstDue))+'</strong> — '+formatMoney(totalPayable)+'</li></ol>';
        return;
    }

    const count=Math.max(Number(term||1),1);
    const amount=Number(totalPayable||0)/count;

    let html='<div class="loan-payment-schedule-title">'+count+' Installment Payment'+(count!==1?'s':'')+'</div><ol class="loan-payment-schedule-list">';

    for(let i=1;i<=count;i++){
        const due=i===1?new Date(firstDue):addPaymentPeriod(firstDue,termPeriod,i-1);
        html+='<li><strong>'+escapeHtml(formatDisplayDate(due))+'</strong> — '+formatMoney(amount)+'</li>';
    }

    container.innerHTML=html+'</ol>';
}

function renderLoanPenalties(penalties,totalPenalty){

    const container=document.getElementById('detail_penalties');

    if(!container)return;

    if(!Array.isArray(penalties)||!penalties.length){
        container.innerHTML='<span class="loan-payment-schedule-empty">No penalties applied.</span>';
        return;
    }

    let html='<ol class="loan-penalty-list">';

    penalties.forEach(penalty=>{
        const amount=Number(penalty.penalty_amount||0);
        const type=String(penalty.penalty_type||'fixed');
        const reason=String(penalty.reason||'No reason provided');
        const created=penalty.created_at?parseLocalDate(String(penalty.created_at).substring(0,10)):null;

        html+='<li>';
        html+='<span class="loan-penalty-amount">'+formatMoney(amount)+'</span> — '+escapeHtml(formatText(type));

        if(created)
            html+='<span class="loan-penalty-reason">Applied '+escapeHtml(formatDisplayDate(created))+'</span>';

        html+='<span class="loan-penalty-reason">'+escapeHtml(reason)+'</span>';
        html+='</li>';
    });

    html+='</ol>';
    html+='<div style="margin-top:12px;font-weight:700;color:var(--lm-brass-ink)">Total Penalties: '+formatMoney(totalPenalty)+'</div>';

    container.innerHTML=html;
}

function openLoanDetails(id,loanNumber,borrower,category,principal,interestRate,interestType,term,termPeriod,paymentType,fee,totalInterest,totalPayable,releaseDate,firstPaymentDate,status,purpose,notes,penaltyTotal,penalties){

    const set=(id,v)=>{
        const e=document.getElementById(id);
        if(e)e.textContent=v;
    };

    penaltyTotal=Number(penaltyTotal||0);
    totalPayable=Number(totalPayable||0);
    const loanPayableWithoutPenalty=totalPayable-penaltyTotal;

    set('detail_loan_number',loanNumber||'-');
    set('detail_borrower',borrower||'-');
    set('detail_category',category||'-');
    set('detail_payment_method',formatPaymentMethod(paymentType));
    set('detail_principal',formatMoney(principal));
    set('detail_interest_rate',Number(interestRate||0).toFixed(2)+'%');
    set('detail_interest_type',formatText(interestType));
    set('detail_term',Number(term||0)+' '+formatText(termPeriod));
    set('detail_processing_fee',formatMoney(fee));
    set('detail_total_interest',formatMoney(totalInterest));
    set('detail_penalty',formatMoney(penaltyTotal));
    set('detail_total_payable',formatMoney(totalPayable));
    set('detail_purpose',purpose||'-');
    set('detail_notes',notes||'-');

    let firstDue=firstPaymentDate?parseLocalDate(firstPaymentDate):null;

    if(!firstDue&&releaseDate){
        const release=parseLocalDate(releaseDate);
        if(release)firstDue=addPaymentPeriod(release,termPeriod,1);
    }

    const due=firstDue?calculateFinalDueDate(firstPaymentDate||formatDateForInput(firstDue),term,termPeriod):null;

    const dueElement=document.getElementById('detail_due_date');

    if(dueElement){
        dueElement.innerHTML=due?'<span class="loan-due-date">'+escapeHtml(formatDisplayDate(due))+'</span>':'-';
    }

    set('detail_release_date',releaseDate?formatDisplayDate(parseLocalDate(releaseDate)):'-');
    set('detail_first_payment_date',firstDue?formatDisplayDate(firstDue):'-');

    const statusElement=document.getElementById('detail_status');

    if(statusElement)
        statusElement.innerHTML=createStatusBadge(status);

    renderLoanPenalties(penalties,penaltyTotal);

    generatePaymentSchedule(
        releaseDate,
        firstPaymentDate,
        term,
        termPeriod,
        paymentType,
        totalPayable
    );

    document.getElementById('approve_loan_id').value=id;
    document.getElementById('reject_loan_id').value=id;

    const canApprove=String(status||'pending').toLowerCase().trim()==='pending';

    ['approveLoanButton','rejectLoanButton'].forEach(buttonId=>{
        const button=document.getElementById(buttonId);

        if(button){
            button.disabled=!canApprove;
            button.classList.toggle('disabled',!canApprove);
        }
    });

    document.getElementById('loanDetailsModal')?.classList.add('active');
}

/* AUTOMATED PENALTY */

async function openPenaltyModal(loanId,loanNumber,borrower,scheduleId,loanPayable){

    const modal=document.getElementById('penaltyModal');

    if(!modal)return;

    document.getElementById('penalty_loan_id').value=loanId||'';
    document.getElementById('penalty_loan_number').textContent=loanNumber||'-';
    document.getElementById('penalty_borrower').textContent=borrower||'-';
    document.getElementById('penalty_loan_payable').textContent=formatMoney(loanPayable);

    const scheduleInput=document.getElementById('penalty_schedule_id');
    const scheduleDisplay=document.getElementById('penalty_schedule_display');
    const baseInput=document.getElementById('penalty_base_amount');

    if(scheduleInput)scheduleInput.value='';
    if(scheduleDisplay)scheduleDisplay.textContent='Finding overdue schedule...';
    if(baseInput)baseInput.value='0.00';

    document.getElementById('penalty_amount').value='0.00';
    document.getElementById('penalty_total_display').textContent='₱0.00';

    modal.classList.add('active');

    try{

        const response=await fetch('index.php?url=loans/penalty&loan_id='+encodeURIComponent(loanId),{
            headers:{'Accept':'application/json'}
        });

        const data=await response.json();

        if(!data.success)
            throw new Error(data.message||'Unable to find an eligible loan schedule.');

        const schedule=data.recommended_schedule;

        if(!schedule){
            if(scheduleDisplay)scheduleDisplay.textContent='No overdue schedule';
            alert('No overdue unpaid schedule is available for this loan.');
            return;
        }

        const selectedId=Number(schedule.id||0);
        const totalDue=Number(schedule.total_due||0);
        const paidAmount=Number(schedule.paid_amount||0);
        const remaining=Math.max(0,totalDue-paidAmount);

        if(!selectedId||remaining<=0){
            if(scheduleDisplay)scheduleDisplay.textContent='No unpaid overdue schedule';
            alert('No overdue unpaid schedule is available for this loan.');
            return;
        }

        if(scheduleInput)scheduleInput.value=selectedId;

        if(scheduleDisplay){
            const dueDate=schedule.due_date?formatDisplayDate(parseLocalDate(schedule.due_date)):'';
            scheduleDisplay.textContent='Schedule #'+selectedId+(dueDate?' — Due '+dueDate:'');
        }

        if(baseInput)baseInput.value=remaining.toFixed(2);

        updatePenaltyCalculation();

    }catch(error){

        if(scheduleDisplay)scheduleDisplay.textContent='Unable to find schedule';

        if(baseInput)baseInput.value='0.00';

        document.getElementById('penalty_amount').value='0.00';
        document.getElementById('penalty_total_display').textContent='₱0.00';

        alert(error.message||'Unable to find an eligible loan schedule.');
    }
}

const penaltyTypeInput=document.getElementById('penalty_type');
const penaltyRateInput=document.getElementById('penalty_rate');
const penaltyBaseInput=document.getElementById('penalty_base_amount');
const penaltyAmountInput=document.getElementById('penalty_amount');
const penaltyTotalDisplay=document.getElementById('penalty_total_display');
const penaltyRateHint=document.getElementById('penaltyRateHint');

function updatePenaltyCalculation(){

    if(!penaltyTypeInput||!penaltyRateInput||!penaltyBaseInput||!penaltyAmountInput)return;

    const type=String(penaltyTypeInput.value||'fixed').toLowerCase();
    const rate=Number(penaltyRateInput.value||0);
    const base=Number(penaltyBaseInput.value||0);

    let amount=0;

    if(type==='percentage'){
        amount=base*(rate/100);
        penaltyRateHint.textContent='Percentage applied to the base amount.';
    }else if(type==='daily_percentage'){
        amount=base*(rate/100);
        penaltyRateHint.textContent='Percentage penalty. Days overdue can be handled by the backend.';
    }else if(type==='daily_fixed'){
        amount=rate;
        penaltyRateHint.textContent='Fixed penalty amount per overdue day.';
    }else{
        amount=rate;
        penaltyRateHint.textContent='Enter the fixed penalty amount.';
    }

    amount=Math.max(Number.isFinite(amount)?amount:0,0);

    penaltyAmountInput.value=amount.toFixed(2);

    if(penaltyTotalDisplay)
        penaltyTotalDisplay.textContent=formatMoney(amount);
}

penaltyTypeInput?.addEventListener('change',updatePenaltyCalculation);
penaltyRateInput?.addEventListener('input',updatePenaltyCalculation);
penaltyBaseInput?.addEventListener('input',updatePenaltyCalculation);

document.getElementById('penaltyForm')?.addEventListener('submit',e=>{

    const loanId=document.getElementById('penalty_loan_id');
    const scheduleId=document.getElementById('penalty_schedule_id');
    const reason=document.getElementById('penalty_reason');
    const amount=document.getElementById('penalty_amount');

    if(!loanId?.value){
        e.preventDefault();
        alert('No loan selected.');
        return;
    }

    if(!scheduleId?.value){
        e.preventDefault();
        alert('No eligible overdue schedule was found for this loan.');
        return;
    }

    if(!reason?.value.trim()){
        e.preventDefault();
        alert('Please enter the reason for the penalty.');
        reason?.focus();
        return;
    }

    if(!amount?.value||Number(amount.value)<=0){
        e.preventDefault();
        alert('Penalty amount must be greater than zero.');
        return;
    }

    if(!confirm('Are you sure you want to apply this penalty?'))
        e.preventDefault();
});

document.getElementById('approveLoanForm')?.addEventListener('submit',e=>{

    if(!document.getElementById('approve_loan_id')?.value){
        e.preventDefault();
        alert('No loan selected.');
    }else if(!confirm('Are you sure you want to approve this loan?\n\nOnce approved, the loan will proceed to the next stage.')){
        e.preventDefault();
    }
});

document.getElementById('rejectLoanForm')?.addEventListener('submit',e=>{

    if(!document.getElementById('reject_loan_id')?.value){
        e.preventDefault();
        alert('No loan selected.');
    }else if(!confirm('Are you sure you want to reject this loan?\n\nThis action cannot be easily undone.')){
        e.preventDefault();
    }
});

document.addEventListener('keydown',e=>{

    if(e.key==='Escape'){
        closeCreateLoanModal();
        closeEditLoanModal();
        closeLoanDetails();
        closePenaltyModal();
        closeLoanActions();
    }
});

/*
|--------------------------------------------------------------------------
| LOAN FILTERS AND SORTING
|--------------------------------------------------------------------------
| Works on the rows already on the page. Each <tr> carries data-* values
| (loan number, borrower, status, payment method, category, due date,
| principal, payable) that are compared here.
|--------------------------------------------------------------------------
*/

const loanTableBody=document.querySelector('#loansTable tbody');
const loanRows=loanTableBody?Array.from(loanTableBody.querySelectorAll('tr')):[];

const loanFilters={
    search:document.getElementById('loanFilterSearch'),
    status:document.getElementById('loanFilterStatus'),
    payment:document.getElementById('loanFilterPayment'),
    category:document.getElementById('loanFilterCategory'),
    dueFrom:document.getElementById('loanFilterDueFrom'),
    dueTo:document.getElementById('loanFilterDueTo'),
    sort:document.getElementById('loanFilterSort')
};

function compareLoanRows(a,b,mode){

    const num=(row,key)=>Number(row.dataset[key]||0);

    switch(mode){

        case 'due_asc':
        case 'due_desc':{
            const da=a.dataset.due||'';
            const db=b.dataset.due||'';

            if(da&&!db)return -1;
            if(!da&&db)return 1;

            if(da!==db)
                return mode==='due_asc'?da.localeCompare(db):db.localeCompare(da);

            break;
        }

        case 'principal_desc':
            if(num(a,'principal')!==num(b,'principal'))
                return num(b,'principal')-num(a,'principal');
            break;

        case 'principal_asc':
            if(num(a,'principal')!==num(b,'principal'))
                return num(a,'principal')-num(b,'principal');
            break;

        case 'payable_desc':
            if(num(a,'payable')!==num(b,'payable'))
                return num(b,'payable')-num(a,'payable');
            break;

        case 'payable_asc':
            if(num(a,'payable')!==num(b,'payable'))
                return num(a,'payable')-num(b,'payable');
            break;

        case 'borrower_asc':
        case 'borrower_desc':{
            const c=(a.dataset.borrower||'').localeCompare(b.dataset.borrower||'');

            if(c!==0)
                return mode==='borrower_asc'?c:-c;

            break;
        }
    }

    return num(a,'order')-num(b,'order');
}

function applyLoanFilters(){

    if(!loanTableBody)return;

    const search=(loanFilters.search?.value||'').trim().toLowerCase();
    const status=loanFilters.status?.value||'';
    const payment=loanFilters.payment?.value||'';
    const category=loanFilters.category?.value||'';
    const dueFrom=loanFilters.dueFrom?.value||'';
    const dueTo=loanFilters.dueTo?.value||'';
    const sortMode=loanFilters.sort?.value||'default';

    let visible=0;

    loanRows.forEach(row=>{

        const d=row.dataset;
        let show=true;

        if(search&&!(d.loanNumber.includes(search)||d.borrower.includes(search)))
            show=false;

        if(show&&status&&d.status!==status)
            show=false;

        if(show&&payment&&d.payment!==payment)
            show=false;

        if(show&&category&&d.category!==category)
            show=false;

        if(show&&(dueFrom||dueTo)){

            /* Loans without a due date can't match a date range. */

            if(!d.due){
                show=false;
            }else{
                if(dueFrom&&d.due<dueFrom)show=false;
                if(dueTo&&d.due>dueTo)show=false;
            }
        }

        row.style.display=show?'':'none';

        if(show)visible++;
    });

    /* Re-order rows according to the chosen sort. */

    loanRows
        .slice()
        .sort((a,b)=>compareLoanRows(a,b,sortMode))
        .forEach(row=>loanTableBody.appendChild(row));

    /* Count + empty state. */

    const total=loanRows.length;
    const countEl=document.getElementById('loanFilterCount');
    const emptyEl=document.getElementById('loanFilterEmpty');
    const tableBox=document.getElementById('loansTableContainer');

    if(countEl)
        countEl.innerHTML='Showing <strong>'+visible.toLocaleString()+'</strong> of <strong>'+total.toLocaleString()+'</strong> loan'+(total!==1?'s':'');

    if(emptyEl)
        emptyEl.style.display=visible===0?'block':'none';

    if(tableBox)
        tableBox.style.display=visible===0?'none':'';
}

function resetLoanFilters(){

    if(loanFilters.search)loanFilters.search.value='';
    if(loanFilters.status)loanFilters.status.value='';
    if(loanFilters.payment)loanFilters.payment.value='';
    if(loanFilters.category)loanFilters.category.value='';
    if(loanFilters.dueFrom)loanFilters.dueFrom.value='';
    if(loanFilters.dueTo)loanFilters.dueTo.value='';
    if(loanFilters.sort)loanFilters.sort.value='default';

    applyLoanFilters();
}

loanFilters.search?.addEventListener('input',applyLoanFilters);

['status','payment','category','dueFrom','dueTo','sort'].forEach(key=>{
    loanFilters[key]?.addEventListener('change',applyLoanFilters);
});

document.getElementById('loanFilterReset')?.addEventListener('click',resetLoanFilters);

updateAutomaticFirstPaymentDate();
updateAccountBalanceHint();

</script>

</body>
</html>