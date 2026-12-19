<?php
require_once '../main/db.php'; 
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// 1. SECURITY & ROLE ACCESS
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Finance') {
    header("Location: ../main/login.php"); exit;
}

$user_id = $_SESSION['user_id'];
$view = $_GET['view'] ?? 'dashboard';

$status_check = mysqli_query($conn, "SELECT status, full_name, profile_pic FROM users WHERE id = '$user_id'");
$me = mysqli_fetch_assoc($status_check);
if ($me['status'] !== 'Active') { session_destroy(); header("Location: ../main/login.php?error=inactive"); exit; }
// 1. Get the User ID from Session
$user_id = $_SESSION['user_id'] ?? 0;

// 2. Fetch User Data (for Profile & Sidebar)
$me_query = mysqli_query($conn, "SELECT * FROM users WHERE id = '$user_id'");
$me = mysqli_fetch_assoc($me_query);
$user = $me; // Setting both for compatibility with your code

$update_error = "";
$update_success = "";

// 3. SAFE REPORT COUNT (Fix for Line 63)
$count_query = mysqli_query($conn, "SELECT id FROM staff_reports WHERE user_id = '$user_id'");
if ($count_query) {
    $report_count = mysqli_num_rows($count_query);
} else {
    $report_count = 0; // If query fails, set to 0 instead of crashing
}

// 4. HANDLE INFORMATION UPDATE
if (isset($_POST['update_profile'])) {
    $full_name = mysqli_real_escape_string($conn, $_POST['full_name']);
    $email = mysqli_real_escape_string($conn, $_POST['email']);
    $phone = mysqli_real_escape_string($conn, $_POST['phone']);

    $profile_pic_sql = '';
    if (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] !== UPLOAD_ERR_NO_FILE) {
        $image = $_FILES['profile_image'];
        $allowed_types = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp'
        ];
        $image_type = (new finfo(FILEINFO_MIME_TYPE))->file($image['tmp_name']);

        if ($image['error'] !== UPLOAD_ERR_OK || !isset($allowed_types[$image_type])) {
            $update_error = "Please upload a valid JPG, PNG, GIF, or WEBP image.";
        } elseif ($image['size'] > 5 * 1024 * 1024) {
            $update_error = "Profile images must be 5 MB or smaller.";
        } else {
            $upload_dir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }
            $file_name = 'finance_' . $user_id . '_' . time() . '.' . $allowed_types[$image_type];
            if (move_uploaded_file($image['tmp_name'], $upload_dir . $file_name)) {
                $profile_pic = 'uploads/' . $file_name;
                $profile_pic_sql = ", profile_pic = '" . mysqli_real_escape_string($conn, $profile_pic) . "'";
            } else {
                $update_error = "The profile image could not be saved.";
            }
        }
    }

    $update = "UPDATE users SET full_name = '$full_name', email = '$email', phone = '$phone'$profile_pic_sql WHERE id = '$user_id'";
    if (!$update_error && mysqli_query($conn, $update)) {
        $update_success = "Profile updated successfully!";
        header("Refresh:1"); 
    } elseif (!$update_error) {
        $update_error = "Profile could not be updated.";
    }
}

// 5. HANDLE PASSWORD CHANGE
if (isset($_POST['change_password'])) {
    $current_pass = $_POST['current_password'];
    $new_pass = $_POST['new_password'];
    $confirm_pass = $_POST['confirm_password'];

    if (password_verify($current_pass, $user['password'])) {
        if ($new_pass === $confirm_pass) {
            $hashed_pass = password_hash($new_pass, PASSWORD_DEFAULT);
            mysqli_query($conn, "UPDATE users SET password = '$hashed_pass' WHERE id = '$user_id'");
            $update_success = "Password changed successfully!";
        } else {
            $update_error = "New passwords do not match.";
        }
    } else {
        $update_error = "Current password is incorrect.";
    }
}

// 6. ACTION: SEND REPORT TO ADMIN
if (isset($_POST['send_staff_report'])) {
    $result = save_staff_report($conn, $user_id, $_POST['report_title'] ?? '', $_POST['message'] ?? '', $_FILES['report_files'] ?? []);
    header("Location: finance.php?view=reports&msg=$result");
    exit;
}

// 7. ACTION: HIDE REPORT (Soft Delete)
if (isset($_POST['hide_report'])) {
    $r_id = mysqli_real_escape_string($conn, $_POST['report_id']);
    mysqli_query($conn, "UPDATE staff_reports SET hidden_by_user = 1 WHERE id = '$r_id' AND user_id = '$user_id'");
}

// 8. FETCH NON-HIDDEN REPORTS
$my_reports_query = "SELECT * FROM staff_reports 
                     WHERE user_id = '$user_id' AND hidden_by_user = 0 
                     ORDER BY created_at DESC";
$my_reports = mysqli_query($conn, $my_reports_query);

// ==========================================
// 2. LOGIC: FINANCE ACTIONS
// ==========================================

// --- UNIFIED BILL PAYMENT (FINANCIAL & PHARMACY SYNC) ---
if (isset($_POST['action']) && ($_POST['action'] === 'pay_bill' || $_POST['action'] === 'pay_lab_bill')) {
    $bid = (int)$_POST['bill_id']; // This is the ID used for the receipt
    $redirect = ($_POST['action'] === 'pay_lab_bill') ? 'lab_fees' : 'billing';
    
    // 1. Fetch Bill details to see if it's linked to a prescription
    $bill_info = mysqli_fetch_assoc(mysqli_query($conn, "SELECT reference_id, bill_type FROM billing WHERE id = '$bid'"));
    $rid = $bill_info['reference_id'];

    // 2. Update the Billing record to Paid
    mysqli_query($conn, "UPDATE billing SET payment_status = 'Paid' WHERE id = '$bid'");

    // 3. CRITICAL SYNC: If this is a Pharmacy/Medical bill, update the prescription status
    if ($rid && ($bill_info['bill_type'] === 'Pharmacy' || $bill_info['bill_type'] === 'Medical')) {
        mysqli_query($conn, "UPDATE prescriptions SET status = 'Paid' WHERE id = '$rid'");
    }

    // 4. REDIRECT: Added &print_id=$bid to allow the receipt to print
    header("Location: finance.php?view=$redirect&msg=paid&print_id=$bid");
    exit;
}

// --- ACTIVATE PATIENT & COLLECT REGISTRATION FEE ---
if (isset($_POST['action']) && $_POST['action'] === 'activate_patient') {
    $pid = (int)($_POST['pid'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    if ($amount <= 0) { header("Location: finance.php?view=registrations&msg=error_amount"); exit; }
    $patient = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id FROM users WHERE id = '$pid' AND role = 'Patient'"));
    if (!$patient) { header("Location: finance.php?view=registrations&msg=invalid_patient"); exit; }
    mysqli_query($conn, "UPDATE users SET status = 'Active' WHERE id = '$pid' AND role = 'Patient'");
    mysqli_query($conn, "INSERT INTO billing (patient_id, amount, bill_type, payment_status) VALUES ('$pid', '$amount', 'Registration', 'Paid')");
    $new_bill_id = mysqli_insert_id($conn); 
    header("Location: finance.php?view=registrations&msg=activated&print_id=$new_bill_id"); 
    exit;
}

// --- APPROVE LAB TEST PAYMENT ---
if (isset($_POST['action']) && $_POST['action'] === 'approve_lab_payment') {
    $request_id = (int)$_POST['request_id'];
    mysqli_query($conn, "UPDATE lab_requests SET status = 'Paid' WHERE id = '$request_id'");
    header("Location: finance.php?view=lab_fees&msg=paid");
    exit;
}
// ==========================================
// 3. DATA FETCHING (PRESERVED)
// ==========================================
$pendingPatients = mysqli_query($conn, "SELECT * FROM users WHERE role = 'Patient' AND status = 'Pending' ORDER BY emergency_priority DESC, id DESC");
$unpaidBills = mysqli_query($conn, "SELECT b.*, u.full_name, u.emergency_priority FROM billing b JOIN users u ON b.patient_id = u.id WHERE b.payment_status = 'Unpaid' AND b.bill_type IN ('Pharmacy', 'Medical') ORDER BY u.emergency_priority DESC, b.created_at DESC");
$labBills = mysqli_query($conn, "SELECT b.*, u.full_name, u.username, u.emergency_priority FROM billing b JOIN users u ON b.patient_id = u.id WHERE b.bill_type = 'Laboratory' AND b.payment_status = 'Unpaid' ORDER BY u.emergency_priority DESC, b.created_at DESC");

$count_pending_activation = ($pendingPatients) ? mysqli_num_rows($pendingPatients) : 0;
$count_unpaid_bills = ($unpaidBills) ? mysqli_num_rows($unpaidBills) : 0;
$count_lab_payments = mysqli_num_rows(mysqli_query($conn, "SELECT id FROM lab_requests WHERE status = 'Pending Payment'"));

$rev_data = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(amount) as total FROM billing WHERE payment_status = 'Paid'"));
$reg_rev = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(amount) as total FROM billing WHERE payment_status = 'Paid' AND bill_type = 'Registration'"))['total'] ?? 0;
$med_rev = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(amount) as total FROM billing WHERE payment_status = 'Paid' AND bill_type != 'Registration'"))['total'] ?? 0;
$lab_rev = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(billed_amount) as total FROM lab_requests WHERE status = 'Paid'"))['total'] ?? 0;
$revenue = $reg_rev + $med_rev + $lab_rev;
$total_rev = $revenue;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Finance | MediCare CMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --navy: #0f172a; --money: #10b981; --light: #f8fafc; }
        body { background: var(--light); font-family: 'Segoe UI', sans-serif; display: flex; min-height: 100vh;}
        
        .sidebar { width: 280px; background: var(--navy); color: white; position: fixed; height: 100vh; }
        .sidebar-profile-box { padding: 40px 20px; text-align: center; border-bottom: 1px solid rgba(255,255,255,0.1); }
        .sidebar-img { width: 90px; height: 90px; border-radius: 50%; border: 3px solid var(--money); object-fit: cover; }
        .sidebar .nav-link { color: #94a3b8; padding: 12px 25px; margin: 5px 15px; border-radius: 12px; }
        .sidebar .nav-link.active { background: rgba(16, 185, 129, 0.1); color: white; border-left: 4px solid var(--money); }
        .sidebar { 
    width: 280px; 
    background: var(--navy); 
    color: white; 
    position: fixed; 
    height: 100vh; 
    /* --- Add these lines --- */
    overflow-y: auto; 
    overflow-x: hidden;
}

/* Custom Scrollbar for Sidebar (Webkit browsers like Chrome/Edge) */
.sidebar::-webkit-scrollbar {
    width: 6px;
}
.sidebar::-webkit-scrollbar-track {
    background: rgba(255, 255, 255, 0.05);
}
.sidebar::-webkit-scrollbar-thumb {
    background: rgba(16, 185, 129, 0.3); /* Matches your green theme */
    border-radius: 10px;
}
.sidebar::-webkit-scrollbar-thumb:hover {
    background: var(--money);
}


        .main-wrapper { margin-left: 280px; width: 100%; padding: 40px; }
        .card-stat { border: none; border-radius: 20px; box-shadow: 0 4px 20px rgba(0,0,0,0.02); }
        .hero-finance { 
            background: linear-gradient(45deg, #064e3b, #065f46), url('https://images.unsplash.com/photo-1554224155-6726b3ff858f?auto=format&fit=crop&w=1200&q=80');
            height: 250px; background-size: cover; background-blend-mode: overlay; border-radius: 25px; color: white; display: flex; align-items: center; padding-left: 40px; margin-bottom: 40px;
        }
        .btn-money { background: var(--money); color: white; border: none; }
        .btn-money:hover { background: #059669; color: white; }
        @media print { .sidebar, .btn, .no-print { display: none !important; } .main-wrapper { margin-left: 0; } #receipt { display: block !important; } }
    </style>
</head>
<body>

    <aside class="sidebar d-flex flex-column">
    <div class="sidebar-profile-box">
        <img src="<?= !empty($me['profile_pic']) ? $me['profile_pic'] : 'https://ui-avatars.com/api/?name='.urlencode($me['full_name']).'&background=10b981&color=fff' ?>" class="sidebar-img mb-3">
        <h6 class="fw-bold mb-1"><?= $me['full_name'] ?></h6>
        <div class="small opacity-50 mb-2">Finance Department</div>
        <span class="badge bg-success rounded-pill">Status: Online</span>
    </div>

    <nav class="nav flex-column mt-3 flex-grow-1">
        <a href="finance.php?view=dashboard" class="nav-link <?= $view=='dashboard'?'active':'' ?>">
            <i class="fa fa-chart-line me-2"></i> overview
        </a>
        
        <a href="finance.php?view=registrations" class="nav-link <?= $view=='registrations'?'active':'' ?>">
            <i class="fa fa-user-check me-2"></i> Account Activations
        </a>

        <a href="finance.php?view=lab_fees" class="nav-link <?= $view=='lab_fees'?'active':'' ?>">
            <i class="fa fa-flask me-2"></i> Lab Payments
        </a>

        <a href="finance.php?view=billing" class="nav-link <?= $view=='billing'?'active':'' ?>">
            <i class="fa fa-file-invoice-dollar me-2"></i> medical Fee
        </a>

        <a href="finance.php?view=revenue" class="nav-link <?= $view=='revenue'?'active':'' ?>">
            <i class="fa fa-chart-pie me-2"></i> Revenue Report
        </a>

        <!-- NEW: Reports to Admin -->
        <a href="finance.php?view=reports" class="nav-link <?= $view=='reports'?'active':'' ?>">
            <i class="fa fa-bullhorn me-2"></i> Admin Reports
        </a>

        <!-- NEW: My Profile -->
        <a href="finance.php?view=profile" class="nav-link <?= $view=='profile'?'active':'' ?>">
            <i class="fa fa-user-cog me-2"></i> My Profile
        </a>

        <hr class="mx-4 opacity-10"> 
        
        <a href="../main/logout.php" class="nav-link text-danger">
            <i class="fa fa-power-off me-2"></i> Sign Out
        </a>
    </nav>
</aside>

    <main class="main-wrapper">

      <?php if ($view === 'dashboard'): ?>
    <div class="hero-finance shadow">
        <div>
            <h1 class="fw-bold">Total Managed Revenue</h1>
            <h2 class="display-4 fw-bold">ETB <?= number_format($revenue, 2) ?></h2>
        </div>
    </div>
    
    <div class="row g-4">
        <!-- Card 1: Account Activations -->
        <div class="col-md-4">
            <div class="card card-stat p-4 bg-white border-start border-4 border-warning h-100">
                <h6 class="text-muted fw-bold small text-uppercase">Pending Activations</h6>
                <h2 class="fw-bold mb-0"><?= $count_pending_activation ?></h2>
                <small class="text-muted">New registrations</small>
            </div>
        </div>

        <!-- Card 2: Medical Bills (Pharmacy/General) -->
        <div class="col-md-4">
            <div class="card card-stat p-4 bg-white border-start border-4 border-primary h-100">
                <h6 class="text-muted fw-bold small text-uppercase">Pending Medical Bills</h6>
                <h2 class="fw-bold mb-0"><?= $count_unpaid_bills ?></h2>
                <small class="text-muted">Pharmacy & General</small>
            </div>
        </div>

        <!-- NEW Card 3: Pending Lab Payments -->
        <div class="col-md-4">
            <div class="card card-stat p-4 bg-white border-start border-4 border-info h-100">
                <h6 class="text-muted fw-bold small text-uppercase">Pending Lab Fees</h6>
                <h2 class="fw-bold mb-0"><?= $count_lab_payments ?></h2>
                <small class="text-muted">Waiting for payment confirmation</small>
            </div>
        </div>
    </div>

        <?php elseif ($view === 'registrations'): ?>
    <?php if(isset($_GET['print_id'])): 
        $bid = (int)$_GET['print_id'];
        $bill_data = mysqli_fetch_assoc(mysqli_query($conn, "SELECT b.*, u.full_name FROM billing b JOIN users u ON b.patient_id = u.id WHERE b.id = '$bid'"));
    ?>
        <div class="alert alert-success d-flex justify-content-between align-items-center rounded-4 shadow-sm mb-4">
            <div>
                <i class="fa fa-check-circle me-2"></i> 
                <strong>Payment Successful!</strong> Registration fee for <?= htmlspecialchars($bill_data['full_name']) ?> collected.
            </div>

            <button class="btn btn-dark btn-sm rounded-pill px-3" 
               onclick="executePrint('<?= $bill_data['id'] ?>', '<?= addslashes($bill_data['full_name']) ?>', 'Registration Fee', '<?= $bill_data['amount'] ?>')">
                <i class="fa fa-print me-2"></i> Print Receipt
           </button>
        </div>
    <?php endif; ?>

    <?php if (mysqli_num_rows($pendingPatients) > 0): ?>
        <!-- Show this if there ARE users -->
        <h3 class="fw-bold mb-4">Account Activations</h3> 
        
        <div class="card card-stat overflow-hidden shadow-sm">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr><th>Patient Name</th><th>Username</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php while($p = mysqli_fetch_assoc($pendingPatients)): ?>
                    <tr>
                        <td>
                            <strong><?= htmlspecialchars($p['full_name']) ?></strong>
                            <?php if (!empty($p['emergency_priority'])): ?>
                                <span class="badge bg-danger rounded-pill ms-1">EMERGENCY</span>
                            <?php endif; ?>
                        </td>
                        <td><code><?= $p['username'] ?></code></td>
                        <td>
                            <button type="button" class="btn btn-sm btn-success rounded-pill px-3" 
                                    data-bs-toggle="modal" 
                                    data-bs-target="#activationModal"
                                    onclick="prepareModal(<?= $p['id'] ?>, '<?= htmlspecialchars($p['full_name']) ?>')">
                                <i class="fa fa-hand-holding-dollar me-1"></i> Collect Fee & Activate
                            </button>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>

    <?php else: ?>
        <!-- Show this if there are NO users (Full Screen Message) -->
        <div class="d-flex flex-column justify-content-center align-items-center text-center" style="min-height: 70vh;">
            <div class="display-1 text-muted mb-4">
                <i class="fa fa-users-slash"></i>
            </div>
            <h2 class="fw-bold text-secondary">There is no user to activate account</h2>
            <p class="text-muted">All pending registrations have been processed.</p>
            <a href="finance.php" class="btn btn-primary rounded-pill px-4 mt-3">Refresh </a>
        </div>
    <?php endif; ?>

      
<?php elseif ($view === 'billing'): ?>

    <!-- SUCCESS MESSAGE ALERT WITH PRINT OPTION -->
    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'paid'): ?>
        <?php 
            // Fetch the details of the bill just paid to populate the receipt
            $print_id = isset($_GET['print_id']) ? (int)$_GET['print_id'] : 0;
            $bill_data = mysqli_fetch_assoc(mysqli_query($conn, "SELECT b.*, u.full_name FROM billing b JOIN users u ON b.patient_id = u.id WHERE b.id = '$print_id'"));
        ?>
        <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm mb-4 border-0 p-3" role="alert">
            <div class="d-flex align-items-center justify-content-between">
                <div class="d-flex align-items-center">
                    <div class="bg-success text-white rounded-circle p-2 me-3">
                        <i class="fa fa-check"></i>
                    </div>
                    <div>
                        <h6 class="mb-0 fw-bold">Payment Confirmed!</h6>
                        <small>Transaction ID: #INV-<?= $print_id ?></small>
                    </div>
                </div>
                
                <?php if ($bill_data): ?>
                <button class="btn btn-dark btn-sm rounded-pill px-4" 
                        onclick="executePrint('<?= $bill_data['id'] ?>', '<?= addslashes($bill_data['full_name']) ?>', '<?= $bill_data['bill_type'] ?> Fee', '<?= $bill_data['amount'] ?>')">
                    <i class="fa fa-print me-2"></i> Print Receipt
                </button>
                <?php endif; ?>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

<h3 class="fw-bold mb-4">Unpaid medical Fees</h3>

<div class="row g-4">
    <?php if (mysqli_num_rows($unpaidBills) > 0): ?>
        <?php while($b = mysqli_fetch_assoc($unpaidBills)): 
            // DETECT TYPE: Is this from Lab or Pharmacy?
            $is_lab = ($b['bill_type'] === 'Laboratory');
            $fee_label = $is_lab ? 'Lab Fee' : 'Medical Fee';
            $badge_color = $is_lab ? 'bg-info' : 'bg-success';
            $icon = $is_lab ? 'fa-flask' : 'fa-pills';
        ?>
            <div class="col-md-6">
                <div class="card card-stat p-4 bg-white border-0 shadow-sm h-100 border-start border-4 <?= $is_lab ? 'border-info' : 'border-success' ?>">
                    <div class="d-flex justify-content-between mb-2">
                        <!-- Dynamic Badge -->
                        <span class="badge <?= $badge_color ?> rounded-pill">
                            <i class="fa <?= $icon ?> me-1"></i> <?= strtoupper($b['bill_type']) ?>
                        </span>
                        <small class="text-muted">ID: #INV-<?= $b['id'] ?></small>
                    </div>
                    
                    <h5 class="fw-bold mb-1">
                        <?= htmlspecialchars($b['full_name']) ?>
                        <?php if (!empty($b['emergency_priority'])): ?>
                            <span class="badge bg-danger rounded-pill ms-1">EMERGENCY</span>
                        <?php endif; ?>
                    </h5>
                    
                    <div class="bg-light p-3 rounded my-3 d-flex justify-content-between align-items-center">
                        <!-- DYNAMIC SCREEN LABEL -->
                        <span class="small fw-bold text-uppercase text-muted"><?= $fee_label ?></span>
                        <h4 class="fw-bold mb-0">ETB <?= number_format($b['amount'], 2) ?></h4>
                    </div>
                    
                    <form method="POST">
                        <!-- If it's lab, use pay_lab_bill to trigger the sync to lab technician -->
                        <input type="hidden" name="action" value="<?= $is_lab ? 'pay_lab_bill' : 'pay_bill' ?>">
                        <input type="hidden" name="bill_id" value="<?= $b['id'] ?>">
                        <button type="submit" class="btn btn-success w-100 rounded-pill py-2 fw-bold">
                            <i class="fa fa-check-circle me-2"></i> Confirm <?= $fee_label ?> Payment
                        </button>
                    </form>
                </div>
            </div>
        <?php endwhile; ?>
    <?php else: ?>
        <!-- Full screen message if nothing is pending -->
        <div class="col-12">
            <div class="d-flex flex-column justify-content-center align-items-center text-center" style="min-height: 60vh;">
                <div class="display-1 text-muted mb-4" style="opacity: 0.3;">
                    <i class="fa fa-receipt"></i>
                </div>
                <h2 class="fw-bold text-secondary">All Clear!</h2>
                <p class="text-muted">There are currently no unpaid Medical fees.</p>
                <a href="?view=billing" class="btn btn-outline-secondary rounded-pill px-4 mt-3">refresh</a>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php elseif ($view === 'lab_fees'): ?>
    <h3 class="fw-bold mb-4">Laboratory Fee Approvals</h3>

   <?php if (isset($_GET['msg']) && $_GET['msg'] === 'paid'): ?>
        <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm mb-4 border-0 p-3" role="alert">
            <div class="d-flex align-items-center">
                <i class="fa fa-check-circle fa-2x me-3"></i>
                <div>
                    <h6 class="mb-0 fw-bold">Payment Successfully Confirmed!</h6>
                    <small>The laboratory technician can now proceed with the test results.</small>
                </div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php 
    // FIXED QUERY: Joining with 'users' table to get the 'full_name' column
    $labQueue = mysqli_query($conn, "SELECT lr.*, u.full_name, u.emergency_priority
                                    FROM lab_requests lr 
                                    JOIN users u ON lr.patient_id = u.id 
                                    WHERE lr.status = 'Pending Payment' 
                                    ORDER BY u.emergency_priority DESC, lr.id DESC"); 
    ?>

    <div class="row g-4">
        <?php if ($labQueue && mysqli_num_rows($labQueue) > 0): ?>
            <?php while($f = mysqli_fetch_assoc($labQueue)): ?>
                <div class="col-md-6">
                    <div class="card card-stat p-4 bg-white border-0 shadow-sm border-start border-4 border-warning">
                        <div class="d-flex justify-content-between mb-2">
                            <span class="badge bg-warning text-dark rounded-pill">PAYMENT PENDING</span>
                            <small class="text-muted">Req #<?= $f['id'] ?></small>
                        </div>
                        
                        <h5 class="fw-bold mb-1">
                            <?= htmlspecialchars($f['full_name']) ?>
                            <?php if (!empty($f['emergency_priority'])): ?>
                                <span class="badge bg-danger rounded-pill ms-1">EMERGENCY</span>
                            <?php endif; ?>
                        </h5>
                        <p class="text-muted small">Test: <strong><?= $f['test_name'] ?></strong></p>
                        
                        <div class="bg-light p-3 rounded mb-3 d-flex justify-content-between align-items-center">
                            <span class="small fw-bold text-muted">COLLECT AMOUNT:</span>
                            <h4 class="fw-bold text-primary mb-0">ETB <?= number_format($f['billed_amount'], 2) ?></h4>
                        </div>
                        
                        <form method="POST">
                            <input type="hidden" name="action" value="approve_lab_payment">
                            <input type="hidden" name="request_id" value="<?= $f['id'] ?>">
                            <button type="submit" class="btn btn-success w-100 rounded-pill py-2 fw-bold shadow-sm">
                                <i class="fa fa-check-circle me-2"></i> Confirm Payment Received
                            </button>
                        </form>
                    </div>
                </div>
            <?php endwhile; ?>
        <?php else: ?>
            <div class="col-12 text-center py-5">
                <div class="display-1 text-muted mb-3" style="opacity:0.2"><i class="fa fa-check-double"></i></div>
                <h4 class="text-muted">No pending lab payments at the moment.</h4>
            </div>
        <?php endif; ?>
    </div>

  <?php elseif ($view === 'revenue'): ?>
    <h3 class="fw-bold mb-4">Financial Revenue Overview</h3>

    <!-- Summary Cards -->
    <div class="row g-4 mb-5">
        <!-- Total Revenue Card (Main) -->
        <div class="col-12">
            <div class="card card-stat border-0 shadow-sm overflow-hidden" style="background: linear-gradient(to right, #064e3b, #10b981); color: white;">
                <div class="card-body p-5 d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-uppercase opacity-75 mb-1">Gross Total Revenue (All Departments)</h6>
                        <h1 class="display-3 fw-bold mb-0">ETB <?= number_format($total_rev, 2) ?></h1>
                    </div>
                    <div class="display-1 opacity-25">
                        <i class="fa fa-wallet"></i>
                    </div>
                </div>
            </div>
        </div>

        <!-- Registration Fees Card -->
        <div class="col-md-4">
            <div class="card card-stat p-4 bg-white border-start border-4 border-success h-100 shadow-sm">
                <div class="d-flex align-items-center mb-3">
                    <div class="bg-success bg-opacity-10 text-success p-3 rounded-circle me-3">
                        <i class="fa fa-user-plus"></i>
                    </div>
                    <h6 class="mb-0 fw-bold text-muted">REGISTRATION</h6>
                </div>
                <h3 class="fw-bold">ETB <?= number_format($reg_rev, 2) ?></h3>
                <small class="text-muted">From account activations</small>
            </div>
        </div>

        <!-- Laboratory Fees Card -->
        <div class="col-md-4">
            <div class="card card-stat p-4 bg-white border-start border-4 border-info h-100 shadow-sm">
                <div class="d-flex align-items-center mb-3">
                    <div class="bg-info bg-opacity-10 text-info p-3 rounded-circle me-3">
                        <i class="fa fa-flask"></i>
                    </div>
                    <h6 class="mb-0 fw-bold text-muted">LABORATORY</h6>
                </div>
                <h3 class="fw-bold">ETB <?= number_format($lab_rev, 2) ?></h3>
                <small class="text-muted">From confirmed lab tests</small>
            </div>
        </div>

        <!-- Medical Fees Card -->
        <div class="col-md-4">
            <div class="card card-stat p-4 bg-white border-start border-4 border-primary h-100 shadow-sm">
                <div class="d-flex align-items-center mb-3">
                    <div class="bg-primary bg-opacity-10 text-primary p-3 rounded-circle me-3">
                        <i class="fa fa-stethoscope"></i>
                    </div>
                    <h6 class="mb-0 fw-bold text-muted">MEDICAL/GENERAL</h6>
                </div>
                <h3 class="fw-bold">ETB <?= number_format($med_rev, 2) ?></h3>
                <small class="text-muted">From pharmacy & consultation</small>
            </div>
        </div>
    </div>

    <!-- Revenue Contribution Percentage -->
    <div class="card card-stat p-4 bg-white shadow-sm border-0">
        <h6 class="fw-bold mb-4">Revenue Contribution Percentage</h6>
        <?php 
            $p_reg = ($total_rev > 0) ? ($reg_rev / $total_rev) * 100 : 0;
            $p_lab = ($total_rev > 0) ? ($lab_rev / $total_rev) * 100 : 0;
            $p_med = ($total_rev > 0) ? ($med_rev / $total_rev) * 100 : 0;
        ?>
        <div class="progress rounded-pill mb-3" style="height: 30px;">
            <div class="progress-bar bg-success" style="width: <?= $p_reg ?>%"><?= round($p_reg) ?>% Reg</div>
            <div class="progress-bar bg-info" style="width: <?= $p_lab ?>%"><?= round($p_lab) ?>% Lab</div>
            <div class="progress-bar bg-primary" style="width: <?= $p_med ?>%"><?= round($p_med) ?>% Med</div>
        </div>
        <div class="d-flex justify-content-center gap-4 small text-muted">
            <span><i class="fa fa-circle text-success me-1"></i> Registration</span>
            <span><i class="fa fa-circle text-info me-1"></i> Laboratory</span>
            <span><i class="fa fa-circle text-primary me-1"></i> Medical</span>
        </div>
    </div>

<?php elseif ($view === 'reports'): ?>
<div class="container-fluid p-4">
    <?= staff_report_status_alert($_GET['msg'] ?? '') ?>
    <div class="row g-4">
        
        <!-- LEFT COLUMN: Compose -->
        <div class="col-md-5">
            <div class="card border-0 shadow-sm rounded-4 p-4">
                <div class="d-flex align-items-center mb-4">
                    <div class="bg-primary bg-opacity-10 p-2 rounded-3 me-3 text-primary">
                        <i class="fa fa-paper-plane fs-4"></i>
                    </div>
                    <h5 class="fw-bold mb-0">Compose New Report</h5>
                </div>

                <form method="POST" enctype="multipart/form-data">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted text-uppercase">Subject / Title</label>
                        <input type="text" name="report_title" class="form-control bg-light border-0 py-2" placeholder="e.g., Request for New Ledger Access" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted text-uppercase">Detailed Message</label>
                        <textarea name="message" class="form-control bg-light border-0" rows="6" placeholder="Provide full details for the admin..."></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted text-uppercase">Attach files</label>
                        <input type="file" name="report_files[]" class="form-control" multiple
                            accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp">
                        <small class="form-text text-muted">Up to 10 PDF, Word, Excel, or image files, 10 MB each.</small>
                    </div>

                    <button type="submit" name="send_staff_report" class="btn btn-primary w-100 py-2 fw-bold rounded-3 shadow-sm">
                        Submit to Admin
                    </button>
                </form>
            </div>
        </div>

        <!-- RIGHT COLUMN: History -->
        <div class="col-md-7">
            <div class="card border-0 shadow-sm rounded-4 p-4 bg-white">
                <h5 class="fw-bold mb-4">Report History</h5>
                
                <div class="report-scroll-area" style="max-height: 600px; overflow-y: auto; padding-right: 8px;">
                    <?php if($my_reports && mysqli_num_rows($my_reports) > 0): ?>
                        <?php while($row = mysqli_fetch_assoc($my_reports)): ?>
                            <?php 
                                $status = strtolower($row['status']);
                                $is_resolved = ($status == 'resolved');
                                $badge_class = $is_resolved ? 'bg-success' : 'bg-warning text-dark';
                            ?>
                            
                            <div class="card border-0 bg-light rounded-4 mb-3 overflow-hidden border-start border-4 <?= $is_resolved ? 'border-success' : 'border-warning' ?>">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                        <div>
                                            <span class="badge rounded-pill <?= $badge_class ?> mb-2" style="font-size: 0.65rem;">
                                                <?= strtoupper($status) ?>
                                            </span>
                                            <h6 class="fw-bold text-dark mb-0"><?= htmlspecialchars($row['report_title']) ?></h6>
                                            <small class="text-muted" style="font-size: 0.7rem;">
                                                <i class="fa fa-calendar-alt me-1"></i> <?= date('d M, Y | h:i A', strtotime($row['created_at'])) ?>
                                            </small>
                                        </div>
                                        
                                        <!-- HIDE/DELETE BUTTON -->
                                        <form method="POST" onsubmit="return confirm('Hide this report from your view?');">
                                            <input type="hidden" name="report_id" value="<?= $row['id'] ?>">
                                            <button type="submit" name="hide_report" class="btn btn-sm btn-link text-danger p-0" title="Hide Report">
                                                <i class="fa fa-trash-alt"></i>
                                            </button>
                                        </form>
                                    </div>

                                    <div class="p-2 bg-white rounded-3 small text-secondary mb-3">
                                        <?= staff_report_message_html($row['message']) ?>
                                    </div>
                                    <?php [, $report_attachments] = split_staff_report_attachments($row['message']); ?>
                                    <?= staff_report_attachments_html($row['id'], $report_attachments) ?>

                                    <!-- ADMIN RESPONSE -->
                                    <?php if (!empty($row['admin_response'])): ?>
                                        <div class="p-3 rounded-3" style="background-color: #eef4ff; border: 1px dashed #0d6efd;">
                                            <div class="d-flex align-items-center mb-1">
                                                <i class="fa fa-reply text-primary me-2" style="transform: scaleX(-1);"></i>
                                                <strong class="text-primary small">Admin Feedback:</strong>
                                            </div>
                                            <p class="small mb-0 text-dark italic">
                                                "<?= nl2br(htmlspecialchars($row['admin_response'])) ?>"
                                            </p>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-center py-1">
                                            <small class="text-muted fst-italic" style="font-size: 0.75rem;">
                                                <i class="fa fa-hourglass-half me-1"></i> Awaiting admin review...
                                            </small>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="text-center py-5">
                            <i class="fa fa-inbox text-muted mb-3" style="font-size: 3rem; opacity: 0.2;"></i>
                            <p class="text-muted">No messages found in your history.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
    </div>
</div>


    <?php elseif ($view === 'profile'): ?>
<div class="container-fluid p-4">
    
    <!-- Profile Header -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                <div class="card-body p-0">
                    <div style="height: 120px; background: linear-gradient(135deg, #198754 0%, #0d6efd 100%);"></div>
                    <div class="p-4 d-flex align-items-end justify-content-between" style="margin-top: -60px;">
                        <div class="d-flex align-items-end">
                            <div class="rounded-circle border border-5 border-white bg-white shadow-sm overflow-hidden" style="width: 120px; height: 120px;">
                                <img src="<?= !empty($user['profile_pic']) ? htmlspecialchars($user['profile_pic']) : 'https://ui-avatars.com/api/?name=' . urlencode($user['full_name']) . '&background=random&size=128' ?>" class="img-fluid">
                            </div>
                            <div class="ms-3 mb-2">
                                <h3 class="fw-bold mb-1"><?= $user['full_name'] ?></h3>
                                <span class="badge bg-success rounded-pill px-3">Finance Department</span>
                            </div>
                        </div>
                        <div class="mb-2 d-none d-md-block">
                            <span class="text-muted small">Employee ID: #FIN-<?= $user['id'] ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- LEFT COLUMN: Profile Info -->
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm p-4 rounded-4 mb-4">
                <h5 class="fw-bold mb-4">Personal Information</h5>
                
                <?php if($update_success): ?>
                    <div class="alert alert-success border-0 small py-2"><?= $update_success ?></div>
                <?php endif; ?>
                <?php if($update_error): ?>
                    <div class="alert alert-danger border-0 small py-2"><?= $update_error ?></div>
                <?php endif; ?>

                <form method="POST" enctype="multipart/form-data">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-secondary text-uppercase">Full Name</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="bi bi-person text-muted"></i></span>
                                <input type="text" name="full_name" class="form-control bg-light border-0" value="<?= $user['full_name'] ?>" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-secondary text-uppercase">Email Address</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="bi bi-envelope text-muted"></i></span>
                                <input type="email" name="email" class="form-control bg-light border-0" value="<?= $user['email'] ?>" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-secondary text-uppercase">Phone Number</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="bi bi-telephone text-muted"></i></span>
                                <input type="text" name="phone" class="form-control bg-light border-0" value="<?= $user['phone'] ?? 'N/A' ?>">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-secondary text-uppercase">Username</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="bi bi-at text-muted"></i></span>
                                <input type="text" class="form-control bg-light border-0" value="<?= $user['username'] ?>" disabled>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-secondary text-uppercase">Profile Image</label>
                            <input type="file" name="profile_image" class="form-control bg-light border-0" accept="image/jpeg,image/png,image/gif,image/webp">
                            <small class="text-muted">JPG, PNG, GIF, or WEBP up to 5 MB.</small>
                        </div>
                    </div>
                    <div class="mt-4">
                        <button type="submit" name="update_profile" class="btn btn-primary px-4 fw-bold rounded-3">Save Changes</button>
                    </div>
                </form>
            </div>

            <!-- Dashboard Stats Card -->
            <div class="row">
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm p-3 rounded-4 bg-white text-center">
                        <div class="text-primary h2 mb-1"><i class="bi bi-file-earmark-text"></i></div>
                        <div class="h5 fw-bold mb-0"><?= $report_count ?></div>
                        <small class="text-muted">Reports Sent</small>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm p-3 rounded-4 bg-white text-center">
                        <div class="text-success h2 mb-1"><i class="bi bi-check2-circle"></i></div>
                        <div class="h5 fw-bold mb-0">Active</div>
                        <small class="text-muted">Account Status</small>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm p-3 rounded-4 bg-white text-center">
                        <div class="text-warning h2 mb-1"><i class="bi bi-shield-lock"></i></div>
                        <div class="h5 fw-bold mb-0">High</div>
                        <small class="text-muted">Security Level</small>
                    </div>
                </div>
            </div>
        </div>

        <!-- RIGHT COLUMN: Security -->
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm p-4 rounded-4 mb-4">
                <h5 class="fw-bold mb-4">Security Settings</h5>
                
                <?php if($update_error): ?>
                    <div class="alert alert-danger border-0 small py-2"><?= $update_error ?></div>
                <?php endif; ?>

                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary text-uppercase">Current Password</label>
                        <input type="password" name="current_password" class="form-control border-0 bg-light" required>
                    </div>
                    <hr class="my-4">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary text-uppercase">New Password</label>
                        <input type="password" name="new_password" class="form-control border-0 bg-light" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary text-uppercase">Confirm New Password</label>
                        <input type="password" name="confirm_password" class="form-control border-0 bg-light" required>
                    </div>
                    <button type="submit" name="change_password" class="btn btn-outline-danger w-100 fw-bold rounded-3">Update Password</button>
                </form>
            </div>

            <!-- Login Activity Tip -->
            <div class="card border-0 shadow-sm p-4 rounded-4 bg-dark text-white">
                <div class="d-flex align-items-center mb-2">
                    <i class="bi bi-info-circle me-2 text-warning"></i>
                    <h6 class="mb-0 fw-bold">Security Tip</h6>
                </div>
                <p class="small opacity-75 mb-0">As a Finance member, you are handling sensitive data. Ensure your password is at least 8 characters long and changed every 90 days.</p>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>
    </main>

    <div id="receipt" style="display:none; padding: 40px; font-family: 'Courier New', monospace;">
        <center><h2>MEDICARE CLINIC</h2><p>Official Receipt</p></center>
        <hr>
        <p>PATIENT: <span id="r_name"></span></p>
        <p>SERVICE: <span id="r_type"></span></p>
        <p>DATE: <?= date('Y-m-d H:i') ?></p>
        <hr>
        <h3 style="text-align:right">PAID: ETB <span id="r_amount"></span></h3>
    </div>
 <!-- 1. PLACED HERE: THE ACTIVATION MODAL -->
    <div class="modal fade" id="activationModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content border-0 shadow-lg rounded-4" method="POST">
                <div class="modal-header bg-success text-white border-0 py-3">
                    <h5 class="modal-title fw-bold">Registration Payment</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="activate_patient">
                    <input type="hidden" name="pid" id="modal_pid">
                    <p class="mb-1 text-muted small">Patient Name</p>
                    <h5 id="modal_pname" class="fw-bold mb-4"></h5>
                    <div class="mb-3">
    <label class="form-label fw-bold">Registration Fee Amount (ETB)</label>
    <div class="input-group">
        <span class="input-group-text bg-light border-0">ETB</span>
        <!-- Added min="0.01" here -->
        <input type="number" name="amount" 
               class="form-control form-control-lg bg-light border-0" 
               step="0.01" min="0.01" value="50.00" required autofocus>
    </div>
</div>
                </div>
                <div class="modal-footer border-0 p-4 pt-0">
                    <button type="submit" class="btn btn-success w-100 py-3 rounded-pill fw-bold shadow-sm">Confirm Payment & Activate Account</button>
                </div>
            </form>
        </div>
    </div>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    function prepareModal(pid, pname) {
        // This function simply fills the hidden fields before the modal pops up
        document.getElementById('modal_pid').value = pid;
        document.getElementById('modal_pname').innerText = pname;
    }

    // Optional: Print Logic
    function printInvoice(data) {
        if(!data) return;
        document.getElementById('r_name').innerText = data.full_name;
        document.getElementById('r_amount').innerText = parseFloat(data.amount).toFixed(2);
        window.print();
    }

   function executePrint(id, name, type, amount) {
    // Check if elements exist before filling them
    if(document.getElementById('r_id')) document.getElementById('r_id').innerText = id;
    if(document.getElementById('r_name')) document.getElementById('r_name').innerText = name;
    if(document.getElementById('r_type')) document.getElementById('r_type').innerText = type;
    if(document.getElementById('r_amount')) document.getElementById('r_amount').innerText = amount;
    
    window.print();
}
</script>
</body>
</html>