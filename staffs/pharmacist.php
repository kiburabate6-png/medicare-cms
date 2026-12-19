<?php
require_once '../main/db.php'; 
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// 1. SECURITY & ACCESS CONTROL
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Pharmacist') {
    header("Location: ../main/login.php"); exit;
}

// 2. DEFINE GLOBAL VARIABLES
$user_id = $_SESSION['user_id']; 
$view = $_GET['view'] ?? 'dashboard';

// ==========================================
// 3. ACTION HANDLERS
// ==========================================

// --- HANDLE FINAL DISPENSING ---
if (isset($_POST['action']) && $_POST['action'] === 'final_dispense') {
    $rid = (int)$_POST['record_id'];
    mysqli_query($conn, "UPDATE prescriptions SET status = 'Dispensed' WHERE id = '$rid'");
    header("Location: pharmacist.php?view=prescriptions&msg=dispensed");
    exit;
}

// --- HANDLE SENDING TO FINANCE ---
if (isset($_POST['action']) && $_POST['action'] === 'request_payment') {
    $rid = $_POST['record_id'];  
    $pid = $_POST['patient_id']; 
    $amount = $_POST['med_cost'];
    mysqli_query($conn, "UPDATE prescriptions SET status = 'Pending Payment', billed_amount = '$amount' WHERE id = '$rid'");
    mysqli_query($conn, "INSERT INTO billing (patient_id, amount, bill_type, payment_status, reference_id) 
                         VALUES ('$pid', '$amount', 'Pharmacy', 'Unpaid', '$rid')");
    header("Location: pharmacist.php?view=prescriptions&msg=sent");
    exit;
}

// --- DELETE NEW OR WAITING ORDERS ---
if (isset($_POST['action']) && $_POST['action'] === 'delete_order') {
    $rid = (int)($_POST['record_id'] ?? 0);

    mysqli_begin_transaction($conn);
    $order = mysqli_fetch_assoc(mysqli_query($conn, "SELECT status FROM prescriptions WHERE id = '$rid'"));
    $allowed_statuses = ['New', 'Pending Payment'];

    if ($order && in_array($order['status'], $allowed_statuses, true)) {
        $delete_items = mysqli_query($conn, "DELETE FROM prescription_items WHERE prescription_id = '$rid'");
        $delete_bill = mysqli_query($conn, "DELETE FROM billing WHERE reference_id = '$rid' AND bill_type = 'Pharmacy' AND payment_status = 'Unpaid'");
        $delete_order = mysqli_query($conn, "DELETE FROM prescriptions WHERE id = '$rid' AND status IN ('New', 'Pending Payment')");

        if ($delete_items && $delete_bill && $delete_order) {
            mysqli_commit($conn);
            header("Location: pharmacist.php?view=prescriptions&msg=order_deleted");
            exit;
        }
    }

    mysqli_rollback($conn);
    header("Location: pharmacist.php?view=prescriptions&msg=order_not_deleted");
    exit;
}

// --- HANDLE REPORTS (PRESERVED) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_report') {
    $result = save_staff_report($conn, $user_id, $_POST['title'] ?? '', $_POST['message'] ?? '', $_FILES['report_files'] ?? []);
    header("Location: pharmacist.php?view=reports&msg=$result"); exit;
}

// ==========================================
// 4. DATA FETCHING
// ==========================================

// FETCH ACTIVE PRESCRIPTIONS
// This query now monitors for 'Paid' status which triggers the Success UI
$prescriptions = mysqli_query($conn, "SELECT p.*, u.full_name, u.emergency_priority FROM prescriptions p 
                                     JOIN users u ON p.patient_id = u.id 
                                     WHERE p.status IN ('New', 'Pending Payment', 'Paid') 
                                     ORDER BY u.emergency_priority DESC, p.created_at DESC");

$pending_rx_count = ($prescriptions) ? mysqli_num_rows($prescriptions) : 0;

// PAID NOTIFICATIONS FOR DASHBOARD
$paid_notifications = mysqli_query($conn, "SELECT p.*, u.full_name, u.emergency_priority FROM prescriptions p 
                      JOIN users u ON p.patient_id = u.id 
                      WHERE p.status = 'Paid'
                      ORDER BY u.emergency_priority DESC, p.created_at DESC");

// ALL OTHER FETCHING (PRESERVED)
$me = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM users WHERE id = '$user_id'"));
if ($view === 'reports') { $my_reports = mysqli_query($conn, "SELECT * FROM staff_reports WHERE user_id = '$user_id' ORDER BY id DESC"); }

$chart_res = mysqli_query($conn, "SELECT HOUR(created_at) as hr, SUM(amount) as total FROM billing WHERE bill_type='Pharmacy' AND payment_status='Paid' AND DATE(created_at)=CURDATE() GROUP BY HOUR(created_at) ORDER BY hr ASC");
$hourly_values = array_fill(0, 24, 0); 
if ($chart_res) { while($r = mysqli_fetch_assoc($chart_res)) { $hourly_values[(int)$r['hr']] = $r['total']; } }

// PROFILE & PASSWORD (PRESERVED)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_profile') {
    $name = mysqli_real_escape_string($conn, trim($_POST['fullname'] ?? ''));
    $email = mysqli_real_escape_string($conn, trim($_POST['email'] ?? ''));
    $update_sql = "UPDATE users SET full_name='$name', email='$email'";

    if (!empty($_FILES['profile_image']['name'])) {
        $extension = strtolower(pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION));
        $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp'];
        if (in_array($extension, $allowed_extensions, true)) {
            $upload_dir = 'uploads/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            $filename = 'pharmacist_' . $user_id . '_' . time() . '.' . $extension;
            if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $upload_dir . $filename)) {
                $safe_filename = mysqli_real_escape_string($conn, $filename);
                $update_sql .= ", profile_pic='$safe_filename'";
            }
        }
    }

    mysqli_query($conn, $update_sql . " WHERE id = '$user_id'");
    $_SESSION['fullname'] = $name;
    header("Location: pharmacist.php?view=profile&msg=profile_updated"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_password') {
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $password_result = mysqli_query($conn, "SELECT password FROM users WHERE id = '$user_id'");
    $password_user = mysqli_fetch_assoc($password_result);

    if (!$password_user || !password_verify($current_password, $password_user['password'])) {
        header("Location: pharmacist.php?view=profile&msg=pass_error"); exit;
    }
    if ($new_password !== $confirm_password || strlen($new_password) < 6) {
        header("Location: pharmacist.php?view=profile&msg=pass_mismatch"); exit;
    }

    $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
    mysqli_query($conn, "UPDATE users SET password='$hashed_password' WHERE id = '$user_id'");
    header("Location: pharmacist.php?view=profile&msg=pass_success"); exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Pharmacist Portal | MediCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>

        .glass-overlay {
    backdrop-filter: blur(15px);
    -webkit-backdrop-filter: blur(15px);
    border-top: 1px solid rgba(255,255,255,0.1);
}
        :root { --navy: #0f172a; --pharmacy: #10b981; --light: #f8fafc; }
        body { background: var(--light); font-family: 'Segoe UI', sans-serif; display: flex; }
        .sidebar { width: 280px; background: var(--navy); color: white; position: fixed; height: 100vh; overflow-y: auto; }
        .sidebar .nav-link { color: #94a3b8; padding: 12px 25px; margin: 5px 15px; border-radius: 12px; }
        .sidebar .nav-link.active { background: rgba(16, 185, 129, 0.1); color: white; border-left: 4px solid var(--pharmacy); }
        .sidebar { 
    width: 280px; 
    background: #0f172a; /* Dark navy background */
    color: white; 
    position: fixed; 
    height: 100vh; 
    display: flex;
    flex-direction: column;
    /* --- Add these lines --- */
    overflow-y: auto; 
    overflow-x: hidden;
}

/* 2. Custom Scrollbar Styling (Webkit browsers like Chrome/Edge) */
.sidebar::-webkit-scrollbar {
    width: 6px;
}

.sidebar::-webkit-scrollbar-track {
    background: rgba(255, 255, 255, 0.05);
}

.sidebar::-webkit-scrollbar-thumb {
    background: rgba(0, 118, 254, 0.3); /* Matches your Dr. Blue color #0076fe */
    border-radius: 10px;
}

.sidebar::-webkit-scrollbar-thumb:hover {
    background: #0076fe; /* Solid blue on hover */
}

/* Ensure the nav takes up space but allows scrolling */
.sidebar nav {
    flex: 1 0 auto;
}
        
        .main-wrapper { margin-left: 280px; width: 100%; padding: 40px; }
        .hero-pharm { background: linear-gradient(to right, #064e3b, #059669); border-radius: 25px; color: white; padding: 40px; margin-bottom: 40px; }
    </style>
</head>
<body>

    <aside class="sidebar d-flex flex-column">
        <div class="sidebar-profile text-center p-4">
            <img src="<?= !empty($me['profile_pic']) ? $me['profile_pic'] : 'https://ui-avatars.com/api/?name='.urlencode($me['full_name']) ?>" class="rounded-circle mb-3 border border-3 border-success" style="width: 80px; height:80px; object-fit:cover;">
            <h6 class="fw-bold mb-0 text-white"><?= $me['full_name'] ?></h6>
            <span class="badge bg-success rounded-pill mt-2">Pharmacist Online</span>
        </div>
        <hr class="mx-4 opacity-10">
        <nav class="nav flex-column flex-grow-1">
            <a href="pharmacist.php?view=dashboard" class="nav-link <?= $view=='dashboard'?'active':'' ?>"><i class="fa fa-th-large me-2"></i> Overview</a>
            <a href="pharmacist.php?view=prescriptions" class="nav-link <?= $view=='prescriptions'?'active':'' ?>">
                <i class="fa fa-prescription me-2"></i> Orders 
                <span class="badge bg-danger ms-auto"><?= $pending_rx_count ?></span>
            </a>

            <a href="pharmacist.php?view=reports" class="nav-link <?= $view=='reports'?'active':'' ?>">
    <i class="fa fa-envelope-open-text me-2"></i> Reports
</a>
<a href="pharmacist.php?view=profile" class="nav-link <?= $view=='profile'?'active':'' ?>">
    <i class="fa fa-user-cog me-2"></i> My Profile
</a>
            <hr class="mx-4 opacity-10">
            <a href="../main/logout.php" class="nav-link text-danger mt-auto mb-4"><i class="fa fa-power-off me-2"></i> Logout</a>
        </nav>
    </aside>

    <main class="main-wrapper">
    <?php if ($view === 'dashboard'): ?>
    <?php
    // FIX: Initialize the variable to 0 to prevent the "Undefined variable" error
    $today_total = 0; 
    
    // Determine time of day and set pharmacy-specific visuals
    $hour = date('H');
    $p_name = explode(' ', $me['full_name'])[0]; // Gets first name

    if ($hour < 12) {
        $greeting = "Good Morning, $p_name";
        $bg_img = "https://images.unsplash.com/photo-1576602976047-174e57a47881?q=80&w=2070&auto=format&fit=crop"; 
    } elseif ($hour < 18) {
        $greeting = "Good Afternoon, $p_name";
        $bg_img = "https://images.unsplash.com/photo-1586015555751-63bb77f4322a?q=80&w=2070&auto=format&fit=crop"; 
    } else {
        $greeting = "Good Evening, $p_name";
        $bg_img = "https://images.unsplash.com/photo-1631549916768-4119b295f78b?q=80&w=2070&auto=format&fit=crop"; 
    }
    ?>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="fw-bold m-0 text-navy">Pharmacy Control Center</h1>
            <p class="text-muted small mb-0">Managing drug dispensing and inventory tracking.</p>
        </div>
        <span class="badge bg-white text-dark border p-2 rounded-3 shadow-sm">
            <i class="fa fa-clock me-2 text-success"></i><?= date('l, F jS') ?>
        </span>
    </div>

    <div class="row">
        <!-- Main Hero Section -->
        <div class="col-12">
            <div class="hero-container shadow-lg rounded-4 overflow-hidden position-relative" style="height: 400px; border: 1px solid rgba(255,255,255,0.1);">
                <!-- Dynamic Background Image -->
                <img src="<?= $bg_img ?>" class="hero-image w-100 h-100" style="object-fit: cover; filter: brightness(0.6);">

                <!-- Glass Overlay with Greeting and Stats -->
                <div class="glass-overlay position-absolute bottom-0 start-0 w-100 p-5" 
                     style="background: rgba(15, 23, 42, 0.4); backdrop-filter: blur(15px); color: white;">
                    <div class="row align-items-center">
                        <div class="col-md-8">
                            <h6 class="text-uppercase fw-bold mb-1" style="letter-spacing: 2px; color: #10b981;">Department of Pharmaceuticals</h6>
                            <h1 class="fw-bold mb-1 display-4"><?= $greeting ?></h1>
                            <p class="mb-0 opacity-75 fs-5">System status: All pharmacy modules are synchronized with Doctor & Finance.</p>
                        </div>
                        <div class="col-md-4 text-md-end mt-3 mt-md-0">
                            <!-- Statistics Card inside Glass -->
                            <div class="d-inline-block p-4 bg-success bg-opacity-75 rounded-4 text-center shadow-lg" style="min-width: 200px; border: 1px solid rgba(255,255,255,0.2);">
                                <small class="d-block opacity-75 text-uppercase fw-bold mb-1" style="font-size: 11px; letter-spacing: 1px;">Pending Dispense</small>
                                <h1 class="fw-bold mb-0 display-5"><?= $pending_rx_count ?></h1>
                                <a href="pharmacist.php?view=prescriptions" class="btn btn-sm btn-light rounded-pill mt-2 fw-bold px-3">Process Now</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Quick Stats Row -->
    <div class="row mt-4 g-4">
        <div class="col-md-4">
            <div class="card p-3 border-0 shadow-sm rounded-4">
                <div class="d-flex align-items-center">
                    <div class="p-3 bg-primary bg-opacity-10 rounded-3 me-3 text-primary"><i class="fa fa-boxes-stacked fa-2x"></i></div>
                    <div>
                        <small class="text-muted text-uppercase fw-bold" style="font-size: 10px;">Stock Levels</small>
                        <h4 class="fw-bold mb-0">94% Healthy</h4>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card p-3 border-0 shadow-sm rounded-4 text-white bg-dark">
                <div class="d-flex align-items-center">
                    <div class="p-3 bg-success bg-opacity-10 rounded-3 me-3 text-success"><i class="fa fa-receipt fa-2x"></i></div>
                    <div>
                        <small class="text-white-50 text-uppercase fw-bold" style="font-size: 10px;">Today's Revenue</small>
                        <!-- Error disappears because $today_total is now defined above -->
                        <h4 class="fw-bold mb-0">ETB <?= number_format($today_total, 2) ?></h4>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card p-3 border-0 shadow-sm rounded-4">
                <div class="d-flex align-items-center">
                    <div class="p-3 bg-danger bg-opacity-10 rounded-3 me-3 text-danger"><i class="fa fa-calendar-times fa-2x"></i></div>
                    <div>
                        <small class="text-muted text-uppercase fw-bold" style="font-size: 10px;">Expiring Soon</small>
                        <h4 class="fw-bold mb-0">3 Items</h4>
                    </div>
                </div>
            </div>
        </div>
    </div>


      <?php elseif ($view === 'prescriptions'): ?>
    <?php 
    // 1. UPDATE THE QUERY: Fetch only active prescriptions (Hide 'Dispensed' ones)
    $prescriptions = mysqli_query($conn, "SELECT p.*, u.full_name, u.emergency_priority FROM prescriptions p 
        JOIN users u ON p.patient_id = u.id 
        WHERE p.status != 'Dispensed' 
        ORDER BY u.emergency_priority DESC, p.created_at DESC"); 
    ?>

    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'order_deleted'): ?>
        <div class="alert alert-success border-0 shadow-sm rounded-4">
            <i class="fa fa-check-circle me-2"></i> Order deleted successfully.
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'order_not_deleted'): ?>
        <div class="alert alert-danger border-0 shadow-sm rounded-4">
            <i class="fa fa-lock me-2"></i> Only new or waiting orders can be deleted.
        </div>
    <?php endif; ?>

    <!-- Check if there are any active orders -->
    <?php if ($prescriptions && mysqli_num_rows($prescriptions) > 0): ?>
        
        <h2 class="fw-bold mb-4">Active Orders</h2>
        <div class="row g-4">
            <?php while($rx = mysqli_fetch_assoc($prescriptions)): ?>
                <div class="col-md-12">
                    <div class="card p-4 border-0 shadow-sm rounded-4 bg-white h-100">
                        <!-- HEADER: Patient Name & Status Badge -->
                        <div class="d-flex justify-content-between align-items-start mb-3 border-bottom pb-2">
                            <div>
                                <h5 class="fw-bold mb-0 text-primary">
                                    <?= htmlspecialchars($rx['full_name']) ?>
                                    <?php if (!empty($rx['emergency_priority'])): ?>
                                        <span class="badge bg-danger rounded-pill ms-1">EMERGENCY</span>
                                    <?php endif; ?>
                                </h5>
                                <small class="text-muted"><i class="fa fa-clock me-1"></i><?= date('d M, h:i A', strtotime($rx['created_at'])) ?></small>
                            </div>
                            <!-- Badge logic -->
                            <?php 
                                $badgeClass = 'bg-info';
                                if($rx['status'] == 'Pending Payment') $badgeClass = 'bg-warning text-dark';
                                if($rx['status'] == 'Paid') $badgeClass = 'bg-success';
                            ?>
                            <span class="badge rounded-pill <?= $badgeClass ?>">
                                <?= strtoupper($rx['status']) ?>
                            </span>
                        </div>

                        <!-- DIAGNOSIS -->
                        <div class="mb-3">
                            <label class="small fw-bold text-uppercase text-muted">Diagnosis</label>
                            <p class="small fw-bold text-danger mb-0"><?= htmlspecialchars($rx['diagnosis']) ?></p>
                        </div>

                        <!-- MEDICINE TABLE -->
                        <div class="table-responsive bg-light p-2 rounded-3 border">
                            <table class="table table-sm align-middle mb-0" style="font-size: 0.85rem;">
                                <thead class="table-dark">
                                    <tr>
                                        <th>Medicine Name</th>
                                        <th>Strength</th>
                                        <th>Dosage</th>
                                        <th>Frequency</th>
                                        <th>Route</th>
                                        <th>Duration</th>
                                        <th class="text-center">Qty</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    $rid = $rx['id'];
                                    $items = mysqli_query($conn, "SELECT * FROM prescription_items WHERE prescription_id = '$rid'");
                                    while($it = mysqli_fetch_assoc($items)): ?>
                                    <tr>
                                        <td class="fw-bold text-dark"><?= $it['medicine_name'] ?></td>
                                        <td><?= $it['strength'] ?></td>
                                        <td><?= $it['dosage'] ?></td>
                                        <td><?= $it['frequency'] ?></td>
                                        <td><span class="badge bg-secondary opacity-75"><?= $it['route'] ?></span></td>
                                        <td><?= $it['duration'] ?></td>
                                        <td class="text-center text-success fw-bold fs-6"><?= $it['qty'] ?></td>
                                    </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- INSTRUCTIONS & ADVICE -->
                        <div class="row mt-3 g-3">
                            <div class="col-md-6">
                                <div class="p-3 rounded-3 border-start border-4 border-info bg-light h-100">
                                    <label class="small fw-bold text-info text-uppercase mb-1 d-block">Special Instructions</label>
                                    <p class="small mb-0 text-dark fst-italic"><?= htmlspecialchars($rx['special_instructions']) ?></p>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="p-3 rounded-3 border-start border-4 border-primary bg-light h-100">
                                    <label class="small fw-bold text-primary text-uppercase mb-1 d-block">Doctor's Advice</label>
                                    <p class="small mb-0 text-dark"><?= htmlspecialchars($rx['advice']) ?></p>
                                </div>
                            </div>
                        </div>

                        <!-- FOOTER ACTIONS: THIS IS THE STATUS FLOW -->
                        <div class="mt-4">
    <?php if ($rx['status'] == 'New'): ?>
        <!-- STAGE 1: Pharmacist sets price -->
        <button class="btn btn-primary w-100 rounded-pill fw-bold py-2 shadow-sm" 
                onclick='openDispenseModal(<?= json_encode($rx) ?>)'>
            <i class="fa fa-tag me-2"></i> Set Price & Send to Finance
        </button>

    <?php elseif ($rx['status'] == 'Pending Payment'): ?>
        <!-- STAGE 2: Waiting for Finance (The user is stuck here) -->
        <div class="alert alert-warning py-3 mb-0 text-center border-0 shadow-sm rounded-4">
            <div class="spinner-border spinner-border-sm text-warning mb-2" role="status"></div><br>
            <strong class="d-block small text-uppercase">Awaiting Finance Approval</strong>
            <span class="badge bg-white text-dark mt-1 border">
                ETB <?= number_format($rx['billed_amount'], 2) ?>
            </span>
            <p class="text-muted small mb-0 mt-2">Cannot dispense until payment is confirmed.</p>
        </div>

  <?php elseif ($rx['status'] == 'Paid'): ?>
    <div class="alert alert-success fw-bold">PAYMENT VERIFIED</div>
    <form method="POST">
        <input type="hidden" name="action" value="final_dispense">
        <input type="hidden" name="record_id" value="<?= $rx['id'] ?>"> <!-- Add this line -->
        <button type="submit" class="btn btn-success w-100 rounded-pill py-2">
            <i class="fa fa-check-double me-2"></i> Confirm Final Dispensing
        </button>
    </form>
<?php endif; ?>

<?php if (in_array($rx['status'], ['New', 'Pending Payment'], true)): ?>
    <form method="POST" class="mt-2" onsubmit="return confirm('Delete this order? This action cannot be undone.');">
        <input type="hidden" name="action" value="delete_order">
        <input type="hidden" name="record_id" value="<?= (int)$rx['id'] ?>">
        <button type="submit" class="btn btn-outline-danger w-100 rounded-pill py-2">
            <i class="fa fa-trash-can me-2"></i> Delete Order
        </button>
    </form>
<?php endif; ?>

</div>
                    </div>
                </div>
            <?php endwhile; ?>
        </div>

    <?php else: ?>
        <!-- EMPTY STATE -->
        <div class="d-flex flex-column justify-content-center align-items-center text-center" style="min-height: 75vh;">
            <div class="display-1 text-muted mb-4 opacity-25"><i class="fa fa-prescription-bottle-medical"></i></div>
            <h2 class="fw-bold text-secondary">No Patient Orders Found</h2>
            <p class="text-muted fs-5">All prescriptions have been dispensed or are empty.</p>
        </div>
    <?php endif; ?>


<?php elseif ($view === 'reports'): ?>
    <?= staff_report_status_alert($_GET['msg'] ?? '') ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="fw-bold mb-0 text-navy">Pharmacy Communications</h3>
        <button class="btn btn-primary rounded-pill px-4 shadow-sm" data-bs-toggle="modal" data-bs-target="#newReportModal">
            <i class="fa fa-plus me-2"></i> New Admin Report
        </button>
    </div>

    <div class="row">
        <div class="col-12">
            <?php if (mysqli_num_rows($my_reports) > 0): ?>
                <?php while($r = mysqli_fetch_assoc($my_reports)): ?>
                    <div class="card border-0 shadow-sm rounded-4 mb-3 overflow-hidden">
                        <div class="card-header bg-white p-4 border-0">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <span class="badge rounded-pill <?= $r['status'] == 'Sent' ? 'bg-warning text-dark' : 'bg-success' ?> mb-2">
                                        <?= strtoupper($r['status']) ?>
                                    </span>
                                    <h5 class="fw-bold mb-0 text-primary"><?= htmlspecialchars($r['report_title']) ?></h5>
                                    <small class="text-muted"><?= date('D, M d, Y - h:i A', strtotime($r['created_at'])) ?></small>
                                </div>
                                <a href="pharmacist.php?view=reports&action=delete_report&id=<?= $r['id'] ?>" 
                                   class="btn btn-outline-danger border-0 rounded-circle"
                                   onclick="return confirm('Delete this record?')">
                                    <i class="fa fa-trash"></i>
                                </a>
                            </div>
                        </div>
                        <div class="card-body p-4 pt-0">
                            <div class="p-3 bg-light rounded-3 mb-3 text-secondary italic">
                                "<?= staff_report_message_html($r['message']) ?>"
                            </div>
                            <?php [, $report_attachments] = split_staff_report_attachments($r['message']); ?>
                            <?= staff_report_attachments_html($r['id'], $report_attachments) ?>

                            <?php if (!empty($r['admin_response'])): ?>
                                <div class="p-4 rounded-4 border-start border-4 border-primary" style="background: #eff6ff;">
                                    <h6 class="fw-bold text-primary mb-2"><i class="fa fa-reply-all me-2"></i>Admin Response:</h6>
                                    <p class="mb-0 text-dark fw-medium"><?= nl2br(htmlspecialchars($r['admin_response'])) ?></p>
                                </div>
                            <?php else: ?>
                                <div class="small text-muted"><i class="fa fa-hourglass-half me-1"></i> Awaiting Admin Feedback...</div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endwhile; ?>
            <?php else: ?>
                <!-- FULL SCREEN EMPTY STATE -->
                <div class="text-center py-5">
                    <div class="display-1 text-muted opacity-25 mb-4"><i class="fa fa-comment-slash"></i></div>
                    <h3 class="fw-bold text-secondary">No Reports Yet</h3>
                    <p class="text-muted">Need to request stock or report an issue? Send a report to the Admin.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- MODAL: NEW REPORT -->
<div class="modal fade" id="newReportModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <!-- Make sure the method is POST -->
        <form class="modal-content border-0 rounded-4 shadow-lg" method="POST" enctype="multipart/form-data" action="pharmacist.php?view=reports">
            
            <!-- This hidden input is the MOST IMPORTANT part -->
            <input type="hidden" name="action" value="submit_report">
            
            <div class="modal-header bg-primary text-white border-0 p-4">
                <h5 class="modal-title fw-bold">Compose Admin Message</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="small fw-bold mb-1">Subject / Issue Title</label>
                    <input type="text" name="title" class="form-control" placeholder="Subject..." required>
                </div>
                <div class="mb-0">
                    <label class="small fw-bold mb-1">Message Details</label>
                    <textarea name="message" class="form-control" rows="5" placeholder="Explain the issue..."></textarea>
                </div>
                <div class="mb-0">
                    <label class="small fw-bold mb-1">Attach files</label>
                    <input type="file" name="report_files[]" class="form-control" multiple
                        accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp">
                    <small class="form-text text-muted">Up to 10 PDF, Word, Excel, or image files, 10 MB each.</small>
                </div>
            </div>
            <div class="modal-footer border-0 p-4 pt-0">
                <button type="submit" class="btn btn-primary w-100 py-3 rounded-pill fw-bold">
                    <i class="fa fa-paper-plane me-2"></i> Send to Admin
                </button>
            </div>
        </form>
    </div>
</div>


<?php elseif ($view === 'profile'): ?>
    <?php
        $profile_photo = (!empty($me['profile_pic']) && file_exists('uploads/' . $me['profile_pic']))
            ? 'uploads/' . $me['profile_pic']
            : 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=10b981&color=fff&size=256';
        $profile_message = $_GET['msg'] ?? '';
    ?>
    <div class="profile-hero mb-4">
        <div>
            <span class="profile-eyebrow"><i class="fa fa-sliders me-2"></i>ACCOUNT CENTER</span>
            <h2 class="fw-bold mb-2">Your professional profile</h2>
            <p class="mb-0">Keep your identity, contact details, and access credentials up to date.</p>
        </div>
        <div class="profile-hero-mark"><i class="fa fa-user-shield"></i></div>
    </div>

    <?php if ($profile_message): ?>
        <div class="alert <?= in_array($profile_message, ['pass_error', 'pass_mismatch'], true) ? 'alert-danger' : 'alert-success' ?> border-0 shadow-sm rounded-4 d-flex align-items-center mb-4">
            <i class="fa <?= in_array($profile_message, ['pass_error', 'pass_mismatch'], true) ? 'fa-circle-exclamation' : 'fa-circle-check' ?> me-2"></i>
            <?= $profile_message === 'profile_updated' ? 'Profile details saved successfully.' : ($profile_message === 'pass_success' ? 'Password changed successfully.' : ($profile_message === 'pass_mismatch' ? 'New passwords must match and contain at least 6 characters.' : 'Current password does not match.')) ?>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-xl-4">
            <div class="profile-card profile-summary h-100">
                <div class="profile-summary-top">
                    <span class="status-dot"><i class="fa fa-circle"></i> Active account</span>
                    <img src="<?= htmlspecialchars($profile_photo) ?>" class="profile-avatar" alt="Profile photo">
                    <h3 class="fw-bold mb-1"><?= htmlspecialchars($me['full_name']) ?></h3>
                    <p class="text-muted mb-3"><?= htmlspecialchars($me['email'] ?? 'No email configured') ?></p>
                    <span class="role-pill"><i class="fa fa-prescription-bottle-medical me-2"></i>Pharmacy Professional</span>
                </div>
                <div class="profile-summary-meta">
                    <div><span>Account role</span><strong><?= htmlspecialchars($me['role']) ?></strong></div>
                    <div><span>Workspace</span><strong>MediCare CMS</strong></div>
                    <div><span>Access</span><strong class="text-success">Verified</strong></div>
                </div>
            </div>
        </div>

        <div class="col-xl-8">
            <div class="profile-card p-4 p-lg-5 mb-4">
                <div class="section-heading">
                    <div class="section-icon"><i class="fa fa-id-card"></i></div>
                    <div><h5 class="fw-bold mb-1">Personal information</h5><p class="text-muted small mb-0">Details shown across your pharmacy workspace.</p></div>
                </div>
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="update_profile">
                    <div class="upload-strip mb-4">
                        <img src="<?= htmlspecialchars($profile_photo) ?>" class="upload-avatar" alt="Current profile photo">
                        <div class="flex-grow-1"><strong>Profile photo</strong><small class="d-block text-muted">Use a clear JPG, PNG, or WEBP image.</small></div>
                        <label class="btn btn-outline-success rounded-pill px-3"><i class="fa fa-camera me-2"></i>Choose photo<input type="file" name="profile_image" accept=".jpg,.jpeg,.png,.webp" hidden></label>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6"><label class="field-label">Full name</label><input type="text" name="fullname" class="form-control modern-input" value="<?= htmlspecialchars($me['full_name']) ?>" required></div>
                        <div class="col-md-6"><label class="field-label">Professional email</label><input type="email" name="email" class="form-control modern-input" value="<?= htmlspecialchars($me['email'] ?? '') ?>" required></div>
                        <div class="col-md-6"><label class="field-label">System role</label><input type="text" class="form-control modern-input" value="<?= htmlspecialchars($me['role']) ?>" readonly></div>
                    </div>
                    <button type="submit" class="btn btn-success rounded-pill px-4 mt-4 fw-bold"><i class="fa fa-check me-2"></i>Save changes</button>
                </form>
            </div>

            <div class="profile-card p-4 p-lg-5">
                <div class="section-heading"><div class="section-icon security"><i class="fa fa-shield-halved"></i></div><div><h5 class="fw-bold mb-1">Security</h5><p class="text-muted small mb-0">Protect your account with a strong password.</p></div></div>
                <form method="POST">
                    <input type="hidden" name="action" value="change_password">
                    <div class="row g-3">
                        <div class="col-md-4"><label class="field-label">Current password</label><input type="password" name="current_password" class="form-control modern-input" required></div>
                        <div class="col-md-4"><label class="field-label">New password</label><input type="password" name="new_password" class="form-control modern-input" minlength="6" required></div>
                        <div class="col-md-4"><label class="field-label">Confirm password</label><input type="password" name="confirm_password" class="form-control modern-input" minlength="6" required></div>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mt-4"><small class="text-muted"><i class="fa fa-lock me-1"></i>Minimum 6 characters</small><button type="submit" class="btn btn-dark rounded-pill px-4 fw-bold"><i class="fa fa-key me-2"></i>Update password</button></div>
                </form>
            </div>
        </div>
    </div>

<style>
    .profile-hero { background: linear-gradient(120deg, #064e3b, #10b981); color: white; border-radius: 24px; padding: 32px 36px; display:flex; justify-content:space-between; align-items:center; overflow:hidden; }
    .profile-hero p { color: rgba(255,255,255,.76); }
    .profile-eyebrow { font-size:.72rem; letter-spacing:1.5px; font-weight:800; opacity:.8; }
    .profile-hero-mark { font-size:5rem; opacity:.16; margin-right:20px; }
    .profile-card { background:#fff; border:1px solid #e2e8f0; border-radius:24px; box-shadow:0 12px 30px rgba(15,23,42,.06); }
    .profile-summary { overflow:hidden; }
    .profile-summary-top { background:linear-gradient(180deg,#ecfdf5,#fff); text-align:center; padding:30px 24px 26px; }
    .profile-avatar { width:116px; height:116px; object-fit:cover; border-radius:50%; border:5px solid white; box-shadow:0 8px 20px rgba(16,185,129,.25); display:block; margin:18px auto 16px; }
    .status-dot { color:#047857; background:#d1fae5; border-radius:999px; padding:6px 12px; font-size:.75rem; font-weight:700; }
    .status-dot i { font-size:.5rem; vertical-align:middle; margin-right:4px; }
    .role-pill { display:inline-block; color:#047857; background:#d1fae5; border-radius:999px; padding:8px 14px; font-size:.78rem; font-weight:700; }
    .profile-summary-meta { padding:20px 24px; }
    .profile-summary-meta div { display:flex; justify-content:space-between; border-bottom:1px solid #f1f5f9; padding:11px 0; font-size:.85rem; }
    .profile-summary-meta div:last-child { border-bottom:0; }
    .profile-summary-meta span { color:#94a3b8; }
    .section-heading { display:flex; gap:14px; align-items:center; margin-bottom:26px; }
    .section-icon { width:42px; height:42px; border-radius:13px; display:flex; align-items:center; justify-content:center; color:#047857; background:#d1fae5; }
    .section-icon.security { color:#334155; background:#e2e8f0; }
    .field-label { color:#64748b; font-size:.72rem; font-weight:800; text-transform:uppercase; letter-spacing:.6px; margin-bottom:7px; }
    .modern-input { border:1px solid #e2e8f0; border-radius:12px; padding:11px 13px; background:#f8fafc; }
    .modern-input:focus { border-color:#10b981; box-shadow:0 0 0 4px rgba(16,185,129,.12); background:#fff; }
    .upload-strip { display:flex; align-items:center; gap:14px; padding:14px; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:16px; }
    .upload-avatar { width:52px; height:52px; border-radius:15px; object-fit:cover; }
    @media (max-width: 575px) { .profile-hero { padding:24px; } .profile-hero-mark { display:none; } .upload-strip { align-items:flex-start; flex-wrap:wrap; } }
</style>


<?php endif; ?>
    </main>

    <!-- DISPENSE MODAL -->
    <div class="modal fade" id="dispenseModal" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content border-0 rounded-4 shadow" method="POST">
                <input type="hidden" name="action" value="request_payment">
                <input type="hidden" name="record_id" id="ds_rid">
                <input type="hidden" name="patient_id" id="ds_pid">
                <div class="modal-header bg-dark text-white"><h5>Calculate Billing</h5></div>
                <div class="modal-body p-4">
                    <p>Enter the total cost for <strong><span id="ds_name"></span></strong>'s medications.</p>
                    <div class="input-group input-group-lg mt-3">
                        <span class="input-group-text">ETB</span>
                        <input type="number" step="0.01" name="med_cost" class="form-control" required autofocus>
                    </div>
                </div>
                <div class="modal-footer border-0">
                    <button type="submit" class="btn btn-success w-100 py-3 rounded-pill fw-bold">Send to Finance</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
    function openDispenseModal(rx) {
        document.getElementById('ds_name').innerText = rx.full_name;
        document.getElementById('ds_rid').value = rx.id;
        document.getElementById('ds_pid').value = rx.patient_id;
        new bootstrap.Modal(document.getElementById('dispenseModal')).show();
    }

    // Chart logic
    new Chart(document.getElementById('todaySalesChart'), {
        type: 'line',
        data: {
            labels: ["12AM","4AM","8AM","12PM","4PM","8PM"],
            datasets: [{ label: 'Sales', data: <?= json_encode(array_values($hourly_values)) ?>, borderColor: '#10b981', tension: 0.4 }]
        },
        options: { responsive: true, maintainAspectRatio: false }
    });
    </script>
</body>
</html>