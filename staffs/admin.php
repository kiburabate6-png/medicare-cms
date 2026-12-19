<?php
require_once '../main/db.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. SECURITY & AUTHORIZATION
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Admin') {
    header("Location: ../main/login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

$view = $_GET['view'] ?? 'dashboard';

// FETCH DATA FOR REPORTS
$admin_staff_reports = null;
if ($view === 'reports') {
    $query = "SELECT r.*, u.full_name, u.role 
              FROM staff_reports r 
              LEFT JOIN users u ON r.user_id = u.id 
              ORDER BY r.created_at DESC";
    $admin_staff_reports = mysqli_query($conn, $query);
}



// --- GET HOURLY SALES FOR TODAY ONLY ---
$today_sales_query = "
    SELECT HOUR(created_at) as sale_hour, SUM(amount) as hourly_total 
    FROM billing 
    WHERE bill_type = 'Pharmacy' 
      AND payment_status = 'Paid' 
      AND DATE(created_at) = CURDATE() 
    GROUP BY HOUR(created_at) 
    ORDER BY sale_hour ASC";

$result = mysqli_query($conn, $today_sales_query);

// Initialize all 24 hours of the day with 0 sales
$hourly_labels = ["12AM", "1AM", "2AM", "3AM", "4AM", "5AM", "6AM", "7AM", "8AM", "9AM", "10AM", "11AM", "12PM", "1PM", "2PM", "3PM", "4PM", "5PM", "6PM", "7PM", "8PM", "9PM", "10PM", "11PM"];
$hourly_values = array_fill(0, 24, 0);

while ($row = mysqli_fetch_assoc($result)) {
    $hour = (int) $row['sale_hour'];
    $hourly_values[$hour] = $row['hourly_total'];
}

// Convert for JavaScript
$js_labels = json_encode($hourly_labels);
$js_data = json_encode($hourly_values);

// Also get Today's Total for the badge
$today_sum_res = mysqli_query($conn, "SELECT SUM(amount) as total FROM billing WHERE bill_type='Pharmacy' AND payment_status='Paid' AND DATE(created_at)=CURDATE()");
$today_total = mysqli_fetch_assoc($today_sum_res)['total'] ?? 0;




// --- HANDLE ADMIN RESPONSE ---
if (isset($_POST['submit_admin_response'])) {
    $report_id = (int) $_POST['report_id'];
    $response = mysqli_real_escape_string($conn, $_POST['admin_response']);

    // Status is updated to 'Delivered'
    $sql = "UPDATE staff_reports SET admin_response = '$response', status = 'Delivered' WHERE id = $report_id";

    if (mysqli_query($conn, $sql)) {
        // Redirect with msg=sent to show the success notification
        header("Location: admin.php?view=reports&msg=sent");
        exit;
    }
}

// --- UPDATE REPORT STATUS (Mark as Resolved) ---
if (isset($_POST['update_report_status'])) {
    $report_id = (int) $_POST['report_id'];
    $new_status = mysqli_real_escape_string($conn, $_POST['new_status']);
    mysqli_query($conn, "UPDATE staff_reports SET status = '$new_status' WHERE id = $report_id");
    header("Location: admin.php?view=reports&msg=updated");
    exit;
}

// --- DELETE REPORT ---
if (isset($_GET['action']) && $_GET['action'] === 'delete_report') {
    $report_id = (int) $_GET['id'];
    mysqli_query($conn, "DELETE FROM staff_reports WHERE id = $report_id");
    header("Location: admin.php?view=reports&msg=deleted");
    exit;
}


if (isset($_POST['action']) && $_POST['action'] === 'save_user') {
    $id = $_POST['target_id'];
    $name = mysqli_real_escape_string($conn, $_POST['fullname']);
    $email = mysqli_real_escape_string($conn, $_POST['email']);
    $phone = mysqli_real_escape_string($conn, trim($_POST['phone'] ?? ''));
    $address = mysqli_real_escape_string($conn, trim($_POST['address'] ?? ''));
    $user = mysqli_real_escape_string($conn, $_POST['username']);
    $role = $_POST['role'];
    $status = $_POST['status']; // This handles Active/Blocked
    $dept = ($role === 'Doctor' || $role === 'Nurse')
        ? mysqli_real_escape_string($conn, trim($_POST['department'] ?? ''))
        : NULL;
    $emergency_contact = mysqli_real_escape_string($conn, trim($_POST['emergency_name'] ?? ''));
    $pass = $_POST['password'];

    if (!empty($id)) {
        // UPDATE EXISTING USER (matching the actual users table schema)
        $query = "UPDATE users SET full_name='$name', email='$email', phone='$phone', address='$address', username='$user', role='$role', status='$status', department='$dept', emergency_contact='$emergency_contact'";
        if (!empty($pass)) {
            $hashed = password_hash($pass, PASSWORD_DEFAULT);
            $query .= ", password='$hashed'";
        }
        $query .= " WHERE id = '$id'";
    } else {
        // INSERT NEW USER (matching the actual users table schema)
        $hashed = password_hash($pass, PASSWORD_DEFAULT);
        $query = "INSERT INTO users (full_name, email, phone, address, username, password, role, status, department, emergency_contact)
              VALUES ('$name', '$email', '$phone', '$address', '$user', '$hashed', '$role', '$status', '$dept', '$emergency_contact')";
    }

    if (mysqli_query($conn, $query)) {
        header("Location: admin.php?view=staff&msg=" . (!empty($id) ? "updated" : "success"));
    } else {
        die("Error: " . mysqli_error($conn));
    }
    exit;
}

// --- DELETE USER ---
if (isset($_GET['action']) && $_GET['action'] === 'delete_user') {
    $id = (int) $_GET['id'];
    mysqli_query($conn, "DELETE FROM users WHERE id = $id");
    header("Location: admin.php?view=staff&msg=deleted");
    exit;
}

// --- UPDATE REPORT STATUS (POST version for "Resolve" button) ---
if (isset($_POST['update_status'])) {
    $report_id = (int) $_POST['report_id'];
    $new_status = mysqli_real_escape_string($conn, $_POST['new_status']);
    mysqli_query($conn, "UPDATE staff_reports SET status = '$new_status' WHERE id = '$report_id'");
    header("Location: admin.php?view=reports&msg=updated");
    exit;
}



// --- DELETE REPORT HANDLER ---
if (isset($_GET['action']) && $_GET['action'] === 'delete_report') {
    $report_id = (int) $_GET['id'];

    // Perform the deletion
    $delete_query = "DELETE FROM staff_reports WHERE id = $report_id";
    if (mysqli_query($conn, $delete_query)) {
        header("Location: admin.php?view=reports&msg=deleted");
        exit;
    }
}



// 1. Count how many reports are unread (is_read = 0)
$unread_query = mysqli_query($conn, "SELECT COUNT(*) as total FROM staff_reports WHERE is_read = 0");
$unread_count = mysqli_fetch_assoc($unread_query)['total'] ?? 0;

// 2. IMPORTANT: If the admin is currently LOOKING at the reports page, 
// we should mark all reports as read so the bullet disappears on the next load.
if ($view === 'reports') {
    mysqli_query($conn, "UPDATE staff_reports SET is_read = 1 WHERE is_read = 0");
    // Reset count for the current page load so sidebar bullet disappears immediately
    $unread_count = 0;
}

// --- UPDATE ADMIN PROFILE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_profile') {
    $name = mysqli_real_escape_string($conn, $_POST['fullname']);
    $email = mysqli_real_escape_string($conn, $_POST['email']);
    $new_user = mysqli_real_escape_string($conn, $_POST['username']);

    $update_sql = "UPDATE users SET full_name='$name', email='$email', username='$new_user'";

    if (!empty($_FILES['profile_image']['name'])) {
        $target_dir = "uploads/";
        $file_ext = strtolower(pathinfo($_FILES["profile_image"]["name"], PATHINFO_EXTENSION));
        $new_filename = "admin_" . time() . "." . $file_ext;
        if (move_uploaded_file($_FILES["profile_image"]["tmp_name"], $target_dir . $new_filename)) {
            $update_sql .= ", profile_pic='$new_filename'";
        }
    }
    $update_sql .= " WHERE id = '$user_id'";
    mysqli_query($conn, $update_sql);
    $_SESSION['username'] = $new_user;
    $_SESSION['fullname'] = $name;
    header("Location: admin.php?view=profile&msg=profile_updated");
    exit;
}

// --- UPDATE PASSWORD ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_password') {
    $current = $_POST['current_pass'];
    $new_plain = $_POST['new_pass'];
    if ($user_id == 0) {
        header("Location: admin.php?view=profile&msg=bypass_error");
        exit;
    }

    $check = mysqli_query($conn, "SELECT password FROM users WHERE id = '$user_id'");
    $user_data = mysqli_fetch_assoc($check);

    if ($user_data && password_verify($current, $user_data['password'])) {
        $new_hashed = password_hash($new_plain, PASSWORD_DEFAULT);
        mysqli_query($conn, "UPDATE users SET password='$new_hashed' WHERE id = '$user_id'");
        header("Location: admin.php?view=profile&msg=pass_success");
        exit;
    } else {
        header("Location: admin.php?view=profile&msg=pass_error");
        exit;
    }
}

// ==========================================
// 3. DATA PREPARATION (SAFE FETCHING)
// ==========================================

// Safe Staff Count
$res_staff = mysqli_query($conn, "SELECT COUNT(*) as c FROM users WHERE role != 'Patient'");
$count_staff = ($res_staff) ? mysqli_fetch_assoc($res_staff)['c'] : 0;

// Safe Patient Count
$res_pat = mysqli_query($conn, "SELECT COUNT(*) as c FROM users WHERE role = 'Patient'");
$count_patients = ($res_pat) ? mysqli_fetch_assoc($res_pat)['c'] : 0;

// 1. Get Billing Table Revenue (Registration + General Medical)
$billing_total = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(amount) as total FROM billing WHERE payment_status = 'Paid'"))['total'] ?? 0;

// 2. Get Lab Request Revenue (New logic)
$lab_total = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(billed_amount) as total FROM lab_requests WHERE status = 'Paid'"))['total'] ?? 0;

// 3. Set the final variable used in your card
$revenue = $billing_total + $lab_total;

// User List (Filtered by view)
$filter = ($view == 'patients') ? "WHERE role = 'Patient'" : "WHERE role != 'Patient'";
$role_search = isset($_GET['role_filter']) ? " AND role = '" . $_GET['role_filter'] . "'" : "";


$user_list = mysqli_query($conn, "SELECT * FROM users $filter $role_search ORDER BY id DESC");

// Current Admin Info - CRITICAL FIX FOR BYPASS USER (ID 0)
if ($user_id == 0) {
    $me = ['full_name' => 'System Administrator']; // Bypass info
} else {
    $me_res = mysqli_query($conn, "SELECT * FROM users WHERE id = '$user_id'");
    $me = ($me_res) ? mysqli_fetch_assoc($me_res) : ['full_name' => 'Unknown Admin'];
}



// --- AJAX HANDLER: MARK REPORT AS READ ---
if (isset($_GET['mark_read_id'])) {
    $rid = (int) $_GET['mark_read_id'];
    mysqli_query($conn, "UPDATE staff_reports SET is_read = 1 WHERE id = $rid");
    exit; // Stop execution here for background requests
}


// --- SYNCED REVENUE CALCULATIONS FOR ADMIN ---
// 1. Registration Revenue (from billing table)
$reg_rev = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(amount) as total FROM billing WHERE payment_status = 'Paid' AND bill_type = 'Registration'"))['total'] ?? 0;

// 2. Medical/General Revenue (from billing table - excludes registration)
$med_rev = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(amount) as total FROM billing WHERE payment_status = 'Paid' AND bill_type != 'Registration'"))['total'] ?? 0;

// 3. Laboratory Revenue (NOW FROM lab_requests table based on our new system)
$lab_rev = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(billed_amount) as total FROM lab_requests WHERE status = 'Paid'"))['total'] ?? 0;

// 4. Calculate Gross Total
$total_rev = $reg_rev + $med_rev + $lab_rev;

// --- RESET FINANCIAL RECORDS ---
if (isset($_POST['action']) && $_POST['action'] === 'clear_all_revenue') {
    // Only clear confirmed revenue; unpaid bills and staff reports remain intact.
    mysqli_begin_transaction($conn);
    $clear_billing = mysqli_query($conn, "DELETE FROM billing WHERE payment_status = 'Paid'");
    $clear_lab = mysqli_query($conn, "DELETE FROM lab_requests WHERE status = 'Paid'");

    if ($clear_billing && $clear_lab) {
        mysqli_commit($conn);
        header("Location: admin.php?view=revenue&msg=finance_cleared");
        exit;
    }

    mysqli_rollback($conn);
    header("Location: admin.php?view=revenue&msg=finance_clear_failed");
    exit;
}

$admin_reports = mysqli_query($conn, "SELECT r.*, u.full_name FROM staff_reports r JOIN users u ON r.user_id = u.id ORDER BY r.created_at DESC");

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Admin Dashboard | MediCare CMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --admin-navy: #0f172a;
            --admin-blue: #0ea5e9;
            --admin-bg: #f8fafc;
        }

        body {
            background: var(--admin-bg);
            font-family: 'Segoe UI', sans-serif;
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 280px;
            background: var(--admin-navy);
            color: white;
            position: fixed;
            height: 100vh;
            transition: 0.3s;
            z-index: 1000;
        }

        .sidebar-brand {
            padding: 30px;
            text-align: center;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        }

        .nav-label {
            font-size: 0.7rem;
            text-transform: uppercase;
            color: #475569;
            font-weight: 800;
            padding: 20px 25px 5px;
        }

        .sidebar .nav-link {
            color: #94a3b8;
            padding: 12px 25px;
            margin: 2px 15px;
            border-radius: 10px;
            font-size: 0.9rem;
        }

        .sidebar .nav-link:hover,
        .sidebar .nav-link.active {
            background: rgba(14, 165, 233, 0.1);
            color: white;
            border-left: 4px solid var(--admin-blue);
        }

        /* 1. Make the sidebar scrollable */
        .sidebar {
            width: 280px;
            background: #0f172a;
            /* Assuming your dark navy color */
            color: white;
            position: fixed;
            height: 100vh;
            overflow-y: auto;
            /* Enable vertical scroll */
            overflow-x: hidden;
            /* Hide horizontal scroll */
        }

        /* 2. Custom Scrollbar Styling (Chrome, Edge, Safari) */
        .sidebar::-webkit-scrollbar {
            width: 6px;
        }

        .sidebar::-webkit-scrollbar-track {
            background: rgba(255, 255, 255, 0.05);
        }

        .sidebar::-webkit-scrollbar-thumb {
            background: rgba(20, 184, 166, 0.3);
            /* Transparent Teal (#14b8a6) */
            border-radius: 10px;
        }

        .sidebar::-webkit-scrollbar-thumb:hover {
            background: #14b8a6;
            /* Solid Teal on hover */
        }


        .main-wrapper {
            margin-left: 280px;
            width: 100%;
            padding: 40px;
        }

        .card-stat {
            border: none;
            border-radius: 20px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.02);
        }

        .table-box {
            background: white;
            border-radius: 20px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.02);
        }

        /* Dashboard Hero Banner */
        .dashboard-hero {
            background: linear-gradient(135deg, rgba(15, 23, 42, 0.9) 0%, rgba(14, 165, 233, 0.4) 100%),
                url('https://images.unsplash.com/photo-1551076805-e1869033e561?auto=format&fit=crop&w=1600&q=80');
            background-size: cover;
            background-position: center;
            padding: 60px 40px;
            border-radius: 40px;
            margin-bottom: 40px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            position: relative;
            overflow: hidden;
        }

        /* Glassmorphism Stat Cards */
        .card-glass {
            background: rgba(255, 255, 255, 0.1) !important;
            backdrop-filter: blur(15px);
            border: 1px solid rgba(255, 255, 255, 0.2) !important;
            border-radius: 24px !important;
            transition: 0.3s ease;
        }

        .card-glass:hover {
            background: rgba(255, 255, 255, 0.2) !important;
            transform: translateY(-5px);
        }

        .hero-title {
            font-size: 2.2rem;
            letter-spacing: -1px;
        }


        /* Styling the reports list */
        .border-success {
            border-color: #198754 !important;
        }

        .border-warning {
            border-color: #ffc107 !important;
        }

        .card {
            transition: transform 0.2s ease;
        }

        .card:hover {
            transform: scale(1.01);
        }

        .bg-light {
            background-color: #f8f9fa !important;
        }
    </style>
</head>

<body>

    <!-- 1. NAVIGATION SIDEBAR -->
    <aside class="sidebar d-flex flex-column">
        <div class="sidebar-brand">
            <h4 class="fw-bold mb-0 text-white"><i class="fa fa-shield-halved text-info me-2"></i>CMS Admin</h4>
            <small class="opacity-50">Control Panel v2.0</small>
        </div>



        <nav class="nav flex-column mt-2 flex-grow-1">
            <a href="admin.php?view=dashboard" class="nav-link <?= $view == 'dashboard' ? 'active' : '' ?>"><i
                    class="fa fa-grid-horizontal me-2"></i> Overview</a>

            <div class="nav-label">Resources Management</div>
            <a href="admin.php?view=staff" class="nav-link <?= $view == 'staff' ? 'active' : '' ?>"><i
                    class="fa fa-users-gear me-2"></i> Staff Directory</a>
            <a href="admin.php?view=patients" class="nav-link <?= $view == 'patients' ? 'active' : '' ?>"><i
                    class="fa fa-hospital-user me-2"></i> Patient Database</a>

            <div class="nav-label">System Audit</div>
            <!-- Inside your Sidebar -->

            <a href="admin.php?view=revenue" class="nav-link <?= $view == 'revenue' ? 'active' : '' ?>">
                <i class="fa fa-chart-line me-2"></i> Financial Analytics
            </a>

            <a href="admin.php?view=reports"
                class="nav-link <?= $view == 'reports' ? 'active' : '' ?> d-flex align-items-center justify-content-between">
                <div>
                    <i class="fa fa-file-earmark-text me-2"></i>
                    <span>Reports</span>
                </div>

                <!-- Red Bullet Logic -->
                <?php if ($unread_count > 0): ?>
                    <span class="bg-danger border border-2 border-white rounded-circle shadow-sm"
                        style="width: 10px; height: 10px; display: inline-block;" title="New Reports Available">
                    </span>
                <?php endif; ?>
            </a>


            <a href="admin.php?view=profile" class="nav-link <?= $view == 'profile' ? 'active' : '' ?>"><i
                    class="fa fa-gears me-2"></i> Settings & Profile</a>

            <hr class="mx-4 opacity-10">
            <a href="../main/logout.php" class="nav-link text-danger"><i class="fa fa-power-off me-2"></i> Logout</a>
        </nav>

        <div class="p-4 mt-auto">
            <div class="bg-dark p-3 rounded-4 d-flex align-items-center gap-3">
                <?php
                $pic = (!empty($me['profile_pic']) && file_exists("uploads/" . $me['profile_pic'])) ? "uploads/" . $me['profile_pic'] : "https://ui-avatars.com/api/?name=" . $me['full_name'];
                ?>
                <img src="<?= $pic ?>" class="rounded-circle" style="width: 40px; height: 40px; object-fit: cover;">
                <div class="overflow-hidden">
                    <p class="mb-0 fw-bold text-white small text-truncate"><?= $me['full_name'] ?></p>
                    <p class="mb-0 text-muted" style="font-size:0.7rem;">Administrator</p>
                </div>
            </div>
        </div>
    </aside>

    <main class="main-wrapper">

        <!-- 1. DASHBOARD VIEW -->
        <?php if ($view === 'dashboard'): ?>
            <div class="dashboard-hero">
                <div class="d-flex justify-content-between align-items-center mb-5">
                    <div>
                        <span class="badge bg-info mb-2 px-3 py-2 rounded-pill shadow-sm" style="font-size:0.7rem;">
                            <i class="fa fa-signal me-2"></i> SYSTEM STABLE
                        </span>
                        <h1 class="fw-bold text-white hero-title">CMS Operations Summary</h1>
                        <p class="text-white opacity-75">MediCare Management Network Hub</p>
                    </div>
                    <div class="text-end">
                        <div class="bg-white bg-opacity-10 p-3 rounded-4 backdrop-blur text-white shadow-sm">
                            <small class="d-block opacity-75 fw-bold mb-1">LOCAL WORKSTATION DATE</small>
                            <span class="fw-bold"><?= date('M d, Y') ?></span>
                        </div>
                    </div>
                </div>

                <div class="row g-4">
                    <div class="col-md-3">
                        <div class="card card-stat card-glass p-4 text-white">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <p class="small fw-bold opacity-75 mb-1 text-uppercase">Staff</p>
                                    <h2 class="fw-bold mb-0"><?= $count_staff ?></h2>
                                </div>
                                <i class="fa fa-user-doctor fs-3 opacity-50"></i>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card card-stat card-glass p-4 text-white">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <p class="small fw-bold opacity-75 mb-1 text-uppercase">Patients</p>
                                    <h2 class="fw-bold mb-0"><?= $count_patients ?></h2>
                                </div>
                                <i class="fa fa-hospital-user fs-3 opacity-50"></i>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card card-stat card-glass p-4 text-white"
                            style="background: linear-gradient(45deg, #0f172a, #334155); border: none; border-radius: 15px;">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <p class="small fw-bold opacity-75 mb-1 text-uppercase">Total Managed Revenue</p>
                                    <!-- Displaying combined revenue from Billing + Lab -->
                                    <h2 class="fw-bold mb-0">ETB <?= number_format($revenue, 2) ?></h2>
                                    <small class="opacity-50" style="font-size: 0.7rem;">Combined: card , medical &
                                        Laboratory</small>
                                </div>
                                <div class="bg-white bg-opacity-10 p-2 rounded">
                                    <i class="fa fa-wallet fs-3 text-success"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card card-stat card-glass p-4 text-white">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <p class="small fw-bold opacity-75 mb-1 text-uppercase">System Health</p>
                                    <h2 class="fw-bold mb-0">99%</h2>
                                </div>
                                <i class="fa fa-heart-pulse fs-3 opacity-50"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>



            <!-- Inside admin.php Dashboard View -->
            <div class="row mt-4">
                <div class="col-md-12">
                    <div class="card border-0 shadow-sm rounded-4 p-4">
                        <div class="d-flex justify-content-between align-items-center mb-4">
                            <div>
                                <h5 class="fw-bold mb-0 text-navy">Live Pharmacy Sales (Today)</h5>
                                <small class="text-muted">Real-time hourly revenue tracking</small>
                            </div>
                            <div class="text-end">
                                <span class="badge bg-success px-3 py-2 rounded-pill">Today Total: ETB
                                    <?= number_format($today_total, 2) ?></span>
                            </div>
                        </div>

                        <div style="height: 300px;">
                            <canvas id="todaySalesChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. USER MANAGEMENT VIEW (STAFF & PATIENTS) -->
        <?php elseif ($view === 'staff' || $view === 'patients'): ?>
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h2 class="fw-bold"><?= ($view == 'staff') ? 'Official Staff Directory' : 'Registered Patient Database' ?>
                </h2>

                <!-- Show "Add Staff" button ONLY if view is staff -->
                <?php if ($view === 'staff'): ?>
                    <button class="btn btn-dark rounded-pill" onclick="prepareUserModal()" data-bs-toggle="modal"
                        data-bs-target="#userModal">
                        <i class="fa fa-plus me-2"></i> Add New Staff
                    </button>
                <?php endif; ?>
            </div>

            <?php if (isset($_GET['msg']) && $_GET['msg'] === 'success'): ?>
                <div class="alert alert-success border-0 shadow-sm rounded-4 mb-4 d-flex align-items-center"
                    role="alert" id="staffSuccessAlert">
                    <i class="fa fa-check-circle fs-4 me-3"></i>
                    <div><strong>Staff registered successfully!</strong> The new staff account is now in the directory.</div>
                    <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert"
                        aria-label="Close"></button>
                </div>
            <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'updated'): ?>
                <div class="alert alert-success border-0 shadow-sm rounded-4 mb-4 d-flex align-items-center"
                    role="alert" id="staffUpdatedAlert">
                    <i class="fa fa-check-circle fs-4 me-3"></i>
                    <div><strong>Staff account updated successfully!</strong></div>
                    <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert"
                        aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Full Name / Username</th>
                            <!-- Only show this header for Staff -->
                            <?php if ($view === 'staff'): ?>
                                <th>Role / Dept</th>
                            <?php endif; ?>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        // FILTER QUERY BASED ON VIEW
                        $query = ($view === 'staff') ? "SELECT * FROM users WHERE role != 'Patient' ORDER BY id DESC" : "SELECT * FROM users WHERE role = 'Patient' ORDER BY emergency_priority DESC, id DESC";
                        $res = mysqli_query($conn, $query);

                        if (mysqli_num_rows($res) > 0):
                            while ($u = mysqli_fetch_assoc($res)):
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold"><?= htmlspecialchars($u['full_name']) ?></div>
                                        <?php if ($view === 'patients' && !empty($u['emergency_priority'])): ?>
                                            <span class="badge bg-danger rounded-pill"><i class="fa fa-triangle-exclamation me-1"></i>EMERGENCY</span>
                                        <?php endif; ?>
                                        <code class="text-primary small">@<?= htmlspecialchars($u['username']) ?></code>
                                    </td>

                                    <!-- Only show this data cell for Staff -->
                                    <?php if ($view === 'staff'): ?>
                                        <td>
                                            <span class="badge bg-secondary"><?= $u['role'] ?></span>
                                            <?php if (!empty($u['department'])): ?>
                                                <div class="small text-primary mt-1"><i class="fa fa-building small"></i>
                                                    <?= $u['department'] ?></div>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>

                                    <td>
                                        <span class="badge <?= $u['status'] == 'Active' ? 'bg-success' : 'bg-danger' ?> rounded-pill">
                                            <?= $u['status'] ?>
                                        </span>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-outline-dark rounded-pill px-3"
                                            onclick='prepareUserModal(<?= json_encode($u) ?>)' data-bs-toggle="modal"
                                            data-bs-target="#userModal">
                                            <i class="fa fa-edit"></i> Manage
                                        </button>
                                        <a href="admin.php?view=<?= $view ?>&action=delete_user&id=<?= $u['id'] ?>"
                                            class="btn btn-sm btn-outline-danger border-0 rounded-circle ms-2"
                                            onclick="return confirm('Delete this user permanently?')">
                                            <i class="fa fa-trash"></i>
                                        </a>
                                    </td>
                                </tr>
                            <?php
                            endwhile;
                        else:
                            $cols = ($view === 'staff') ? 4 : 3; // Adjust colspan based on columns shown
                            echo "<tr><td colspan='$cols' class='text-center py-4 text-muted'>No entries found.</td></tr>";
                        endif;
                        ?>
                    </tbody>
                </table>
            </div>
        <?php elseif ($view === 'revenue'): ?>
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h3 class="fw-bold mb-0">Clinic Revenue Report</h3>
                <span class="badge bg-success rounded-pill px-3 py-2">
                    <i class="fa fa-sync fa-spin me-2"></i> Live Finance Sync
                </span>
            </div>

            <!-- Summary Cards -->
            <div class="row g-4 mb-5">
                <div class="col-12">
                    <div class="card border-0 shadow-sm overflow-hidden"
                        style="background: linear-gradient(to right, #0f172a, #1e293b); color: white; border-radius: 20px;">
                        <div class="card-body p-5 d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="text-uppercase opacity-75 mb-1">Gross Total Revenue (All Departments)</h6>
                                <h1 class="display-3 fw-bold mb-0">ETB <?= number_format($total_rev, 2) ?></h1>
                            </div>
                            <i class="fa fa-university display-1 opacity-25"></i>
                        </div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="card card-stat p-4 bg-white border-start border-4 border-success h-100 shadow-sm">
                        <div class="d-flex justify-content-between">
                            <h6 class="text-muted fw-bold small">REGISTRATION FEES</h6>
                            <i class="fa fa-user-plus text-success"></i>
                        </div>
                        <h3 class="fw-bold mt-2">ETB <?= number_format($reg_rev, 2) ?></h3>
                        <div class="progress mt-2" style="height: 5px;">
                            <div class="progress-bar bg-success" style="width: 100%"></div>
                        </div>
                        <small class="text-muted mt-2 d-block small">Patient account activations</small>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="card card-stat p-4 bg-white border-start border-4 border-info h-100 shadow-sm">
                        <div class="d-flex justify-content-between">
                            <h6 class="text-muted fw-bold small">LABORATORY FEES</h6>
                            <i class="fa fa-flask text-info"></i>
                        </div>
                        <h3 class="fw-bold mt-2">ETB <?= number_format($lab_rev, 2) ?></h3>
                        <div class="progress mt-2" style="height: 5px;">
                            <div class="progress-bar bg-info" style="width: 100%"></div>
                        </div>
                        <small class="text-muted mt-2 d-block small">Confirmed medical lab tests</small>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="card card-stat p-4 bg-white border-start border-4 border-primary h-100 shadow-sm">
                        <div class="d-flex justify-content-between">
                            <h6 class="text-muted fw-bold small">MEDICAL FEES</h6>
                            <i class="fa fa-stethoscope text-primary"></i>
                        </div>
                        <h3 class="fw-bold mt-2">ETB <?= number_format($med_rev, 2) ?></h3>
                        <div class="progress mt-2" style="height: 5px;">
                            <div class="progress-bar bg-primary" style="width: 100%"></div>
                        </div>
                        <small class="text-muted mt-2 d-block small">Consultation & Pharmacy</small>
                    </div>
                </div>
            </div>

            <!-- Visual Breakdown -->
            <div class="card border-0 shadow-sm p-4" style="border-radius: 20px;">
                <h6 class="fw-bold mb-4">Department Contribution Breakdown</h6>
                <?php
                $p_reg = ($total_rev > 0) ? ($reg_rev / $total_rev) * 100 : 0;
                $p_lab = ($total_rev > 0) ? ($lab_rev / $total_rev) * 100 : 0;
                $p_med = ($total_rev > 0) ? ($med_rev / $total_rev) * 100 : 0;
                ?>
                <div class="progress rounded-pill mb-4" style="height: 40px; font-size: 14px; font-weight: bold;">
                    <div class="progress-bar bg-success" style="width: <?= $p_reg ?>%"><?= round($p_reg) ?>% Reg</div>
                    <div class="progress-bar bg-info" style="width: <?= $p_lab ?>%"><?= round($p_lab) ?>% Lab</div>
                    <div class="progress-bar bg-primary" style="width: <?= $p_med ?>%"><?= round($p_med) ?>% Med</div>
                </div>

                <div class="row text-center small text-muted">
                    <div class="col border-end"><strong>Registration:</strong> ETB <?= number_format($reg_rev, 2) ?></div>
                    <div class="col border-end"><strong>Laboratory:</strong> ETB <?= number_format($lab_rev, 2) ?></div>
                    <div class="col"><strong>Medical:</strong> ETB <?= number_format($med_rev, 2) ?></div>
                </div>
            </div>

            <!-- DANGER ZONE: CLEAR RECORDS -->
            <div class="mt-5 pt-4 border-top">
                <div class="card border-0 shadow-sm bg-light" style="border-radius: 20px;">
                    <div class="card-body p-4 d-flex justify-content-between align-items-center">
                        <div>
                            <h5 class="fw-bold text-danger mb-1"><i class="fa fa-exclamation-triangle me-2"></i> Financial
                                Danger Zone</h5>
                            <p class="mb-0 text-muted small">Clearing reports will reset all confirmed payment records
                                across billing and lab modules.</p>
                        </div>
                        <form method="POST"
                            onsubmit="return confirm('CRITICAL WARNING: This will permanently delete all financial history. Are you absolutely sure you want to proceed?');">
                            <input type="hidden" name="action" value="clear_all_revenue">
                            <button type="submit" class="btn btn-danger px-4 rounded-pill fw-bold shadow-sm">
                                <i class="fa fa-trash-alt me-2"></i> Clear All Financial Reports
                            </button>
                        </form>
                    </div>
                </div>
            </div>




        <?php elseif ($view === 'reports'): ?>
            <h2 class="fw-bold mb-4">Official Staff Reports</h2>

            <!-- SUCCESS NOTIFICATION: Says 'Sent' -->
            <?php if (isset($_GET['msg']) && $_GET['msg'] === 'sent'): ?>
                <div class="alert alert-success border-0 shadow-sm rounded-4 mb-4 d-flex align-items-center">
                    <i class="fa fa-check-circle fs-4 me-3"></i>
                    <div>
                        <strong>Response Sent!</strong> The staff member can now view your feedback in their portal.
                    </div>
                    <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="row">
                <?php if ($admin_staff_reports && mysqli_num_rows($admin_staff_reports) > 0): ?>
                    <?php while ($row = mysqli_fetch_assoc($admin_staff_reports)): ?>
                        <?php
                        $report_id = $row['id'];
                        $status = $row['status'] ?? 'Sent'; // e.g., 'Sent', 'Delivered'
            
                        $is_delivered = (strtolower($status) == 'delivered');
                        $is_unread = ($row['is_read'] == 0);

                        $border_color = $is_delivered ? 'border-success' : 'border-warning';
                        $status_badge = $is_delivered ? 'bg-success' : 'bg-warning text-dark';
                        $admin_reply = $row['admin_response'] ?? '';
                        ?>
                        <div class="col-12 mb-3">
                            <div
                                class="card shadow-sm border-0 border-start border-4 <?= $border_color ?> rounded-4 overflow-hidden">

                                <!-- HEADER -->
                                <div class="card-header bg-white p-4 border-0" style="cursor: pointer;" data-bs-toggle="collapse"
                                    data-bs-target="#reportContent_<?= $report_id ?>" onclick="markReportAsRead(<?= $report_id ?>)">

                                    <div class="d-flex justify-content-between align-items-center">
                                        <div class="d-flex align-items-center gap-3">
                                            <?php if ($is_unread): ?>
                                                <span id="bullet_<?= $report_id ?>" class="bg-danger rounded-circle shadow-sm"
                                                    style="width: 10px; height: 10px; display: inline-block;"></span>
                                            <?php endif; ?>

                                            <!-- This badge will show "Delivered" in Green once sent -->
                                            <span class="badge <?= $status_badge ?>"><?= ucfirst($status) ?></span>
                                            <h5 class="fw-bold text-primary mb-0"><?= htmlspecialchars($row['report_title']) ?></h5>
                                        </div>

                                        <div class="d-flex align-items-center gap-3">
                                            <div class="text-end text-muted small">
                                                <i class="fa fa-user me-1"></i> <?= htmlspecialchars($row['full_name']) ?> |
                                                <?= date('M d', strtotime($row['created_at'])) ?>
                                            </div>
                                            <a href="admin.php?view=reports&action=delete_report&id=<?= $report_id ?>"
                                                class="btn btn-sm btn-outline-danger border-0 rounded-circle"
                                                onclick="event.stopPropagation(); return confirm('Delete this report?');">
                                                <i class="fa fa-trash"></i>
                                            </a>
                                        </div>
                                    </div>
                                </div>

                                <!-- COLLAPSIBLE BODY -->
                                <div class="collapse" id="reportContent_<?= $report_id ?>">
                                    <div class="card-body p-4 pt-0">
                                        <hr class="mt-0">
                                        <div class="mb-4">
                                            <label class="badge bg-light text-dark mb-2">Staff Message:</label>
                                            <?php [$report_message, $report_attachments] = split_staff_report_attachments($row['message']); ?>
                                            <?php if ($report_message !== ''): ?>
                                                <p class="text-secondary p-3 bg-light rounded-3">
                                                    <?= nl2br(htmlspecialchars($report_message)) ?></p>
                                            <?php endif; ?>
                                            <?php if ($report_attachments): ?>
                                                <div class="p-3 bg-light rounded-3">
                                                    <strong class="small text-muted">Attachments</strong>
                                                    <ul class="list-unstyled mb-0 mt-2">
                                                        <?php foreach ($report_attachments as $attachment_index => $attachment): ?>
                                                            <li>
                                                                <a href="download_report_attachment.php?report_id=<?= (int)$report_id ?>&amp;index=<?= (int)$attachment_index ?>">
                                                                    <i class="fa fa-paperclip me-1"></i><?= htmlspecialchars($attachment['name']) ?>
                                                                </a>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                </div>
                                            <?php endif; ?>
                                        </div>

                                        <div class="bg-primary bg-opacity-10 p-4 rounded-4 border border-primary border-opacity-25">
                                            <h6 class="fw-bold text-primary mb-3"><i class="fa fa-reply me-2"></i>Admin Response
                                            </h6>
                                            <form method="POST">
                                                <input type="hidden" name="report_id" value="<?= $report_id ?>">
                                                <textarea name="admin_response" class="form-control mb-3" rows="3"
                                                    placeholder="Type response..."
                                                    required><?= htmlspecialchars($admin_reply) ?></textarea>
                                                <div class="d-flex justify-content-between align-items-center">
                                                    <span class="small text-muted">Current Status:
                                                        <strong><?= ucfirst($status) ?></strong></span>
                                                    <button type="submit" name="submit_admin_response"
                                                        class="btn btn-primary btn-sm rounded-pill px-4">
                                                        <?= empty($admin_reply) ? 'Send Response' : 'Update Response' ?>
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div>
                    <?php endwhile; ?>
                <?php else: ?>
                    <div class="col-12 text-center py-5 bg-white rounded-4 shadow-sm">
                        <p class="text-muted">No reports found.</p>
                    </div>
                <?php endif; ?>
            </div>


            <!-- 4. SETTINGS & PROFILE MODULE -->
        <?php elseif ($view === 'profile'): ?>
            <div class="mb-4">
                <h2 class="fw-bold">System Configuration</h2>
                <p class="text-muted">Manage your personal account and core system environment.</p>
            </div>

            <div class="row g-4">
                <!-- Left Side: Navigation Tabs -->
                <div class="col-md-3">
                    <div class="card border-0 shadow-sm rounded-4 p-2">
                        <div class="nav flex-column nav-pills" id="settingsTabs">
                            <button class="nav-link active text-start mb-2 rounded-3" data-bs-toggle="pill"
                                data-bs-target="#tab-account">
                                <i class="fa fa-user-circle me-2"></i> Account Profile
                            </button>
                            <button class="nav-link text-start mb-2 rounded-3" data-bs-toggle="pill"
                                data-bs-target="#tab-security">
                                <i class="fa fa-shield-check me-2"></i> Security & Privacy
                            </button>
                            <button class="nav-link text-start mb-2 rounded-3" data-bs-toggle="pill"
                                data-bs-target="#tab-system">
                                <i class="fa fa-sliders me-2"></i> System Preferences
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Right Side: Content Area -->
                <div class="col-md-9">
                    <div class="tab-content shadow-sm border-0 card rounded-4 p-4 bg-white">



                        <!-- TAB 1: ACCOUNT INFO -->
                        <div class="tab-pane fade show active" id="tab-account">
                            <h5 class="fw-bold mb-4">Personal Information</h5>

                            <!-- IMPORTANT: enctype="multipart/form-data" is required for file uploads -->
                            <form method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="update_profile">

                                <div class="row g-4 align-items-center mb-4">
                                    <!-- Image Display -->
                                    <div class="col-auto">
                                        <?php
                                        $pic = (!empty($me['profile_pic']) && file_exists("uploads/" . $me['profile_pic'])) ? "uploads/" . $me['profile_pic'] : "https://ui-avatars.com/api/?name=" . $me['full_name'];
                                        ?>
                                        <img src="<?= $pic ?>" class="rounded-circle border shadow-sm"
                                            style="width: 100px; height: 100px; object-fit: cover; border: 3px solid var(--admin-blue) !important;">
                                    </div>

                                    <!-- File Input -->
                                    <div class="col">
                                        <label class="small fw-bold d-block mb-1">Change Profile Photo</label>
                                        <input type="file" name="profile_image" class="form-control form-control-sm w-50"
                                            accept="image/*">
                                        <small class="text-muted">Accepted: JPG, PNG, WEBP (Max 2MB)</small>
                                    </div>
                                </div>

                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted">Full Name</label>
                                        <input type="text" name="fullname" class="form-control"
                                            value="<?= htmlspecialchars($me['full_name']) ?>" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted">Official Email Address</label>
                                        <input type="email" name="email" class="form-control"
                                            value="<?= htmlspecialchars($me['email'] ?? '') ?>" required>
                                    </div>
                                    <div class="col-12 mt-4">
                                        <button type="submit" class="btn btn-primary px-5 rounded-pill shadow-sm">
                                            <i class="fa fa-save me-2"></i> Save Changes
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                        <!-- TAB 2: SECURITY -->
                        <div class="tab-pane fade" id="tab-security">
                            <h5 class="fw-bold mb-4 text-danger">Security Credentials</h5>
                            <form method="POST">
                                <input type="hidden" name="action" value="change_password">
                                <div class="mb-3">
                                    <label class="small fw-bold text-muted">Current Password</label>
                                    <input type="password" name="current_pass" class="form-control" required>
                                </div>
                                <div class="mb-3">
                                    <label class="small fw-bold text-muted">New Secure Password</label>
                                    <input type="password" name="new_pass" class="form-control" required>
                                </div>
                                <button type="submit" class="btn btn-dark px-4 rounded-pill">Update Security Key</button>
                            </form>

                            <hr class="my-4 opacity-10">
                            <h6 class="fw-bold small text-uppercase text-muted mb-3">Recent Login Activity</h6>
                            <div class="bg-light p-3 rounded-3 small">
                                <div class="d-flex justify-content-between">
                                    <span><i class="fa fa-desktop me-2"></i> Chrome on Windows (Current)</span>
                                    <span class="text-success fw-bold">Active Now</span>
                                </div>
                            </div>
                        </div>

                        <!-- TAB 3: SYSTEM PREFERENCES -->
                        <div class="tab-pane fade" id="tab-system">
                            <h5 class="fw-bold mb-4 text-primary">Global Environment Settings</h5>

                            <div class="mb-4 p-3 bg-light rounded-4">
                                <div class="form-check form-switch d-flex justify-content-between align-items-center ps-0">
                                    <div>
                                        <label class="fw-bold mb-0">Maintenance Mode</label><br>
                                        <small class="text-muted">Only Admins can log in while this is active.</small>
                                    </div>
                                    <input class="form-check-input" type="checkbox" style="width: 50px; height: 25px;">
                                </div>
                            </div>

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="small fw-bold text-muted">System Instance Name</label>
                                    <input type="text" class="form-control" placeholder="MediCare CMS v2">




                                </div>
                                <div class="col-md-6">
                                    <label class="small fw-bold text-muted">Default Currency</label>
                                    <select class="form-select">
                                        <option>ETB (Ethiopian Birr)</option>
                                        <option>USD (US Dollar)</option>
                                    </select>
                                </div>
                                <div class="col-12 mt-4">
                                    <button type="button" class="btn btn-primary px-4 rounded-pill"
                                        onclick="alert('System preferences saved locally.')">Apply Global Changes</button>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>

        <?php endif; ?>
    </main>

    <div class="modal fade" id="userModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <form class="modal-content border-0 rounded-4 shadow-lg" method="POST">
                <div class="modal-header bg-dark text-white p-4">
                    <h5 class="fw-bold mb-0" id="m_title">System User Registration</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="save_user">
                    <input type="hidden" name="target_id" id="m_id">

                    <div class="mb-3">
                        <label class="small fw-bold mb-1">Full Legal Name</label>
                        <input type="text" name="fullname" id="m_name" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="small fw-bold mb-1">Email Address</label>
                        <input type="email" name="email" id="m_email" class="form-control" required>
                    </div>
                    <h6 class="text-uppercase text-muted fw-bold small border-bottom pb-2 mt-4">Part I: Personal &amp;
                        Emergency Information</h6>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="small fw-bold mb-1">Phone Number</label>
                            <input type="text" name="phone" id="m_phone" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="small fw-bold mb-1">Residential Address</label>
                            <input type="text" name="address" id="m_address" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="small fw-bold mb-1">Emergency Contact Name</label>
                            <input type="text" name="emergency_name" id="m_emergency_name" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="small fw-bold mb-1">Relationship</label>
                            <input type="text" name="emergency_relationship" id="m_emergency_relationship"
                                class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="small fw-bold mb-1">Emergency Phone</label>
                            <input type="text" name="emergency_phone" id="m_emergency_phone" class="form-control">
                        </div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label class="small fw-bold mb-1">Login Username</label>
                            <input type="text" name="username" id="m_user" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="small fw-bold mb-1">User Role</label>

                            <!-- This div shows for Staff (Selectable) -->
                            <div id="role_select_container">
                                <select name="role" id="m_role" class="form-select" onchange="toggleDeptField()">
                                    <option value="Admin">Admin</option>
                                    <option value="Doctor">Doctor</option>
                                    <option value="Nurse">Nurse</option>
                                    <option value="Receptionist">Receptionist</option>
                                    <option value="Pharmacist">Pharmacist</option>
                                    <option value="Lab Technician">Lab Technician</option>
                                    <option value="Finance">Finance</option>
                                </select>
                            </div>

                            <!-- This div shows for Patients (Locked) -->
                            <div id="role_patient_container" style="display:none;">
                                <input type="text" class="form-control bg-light" value="Patient" readonly>
                                <!-- Hidden input ensures the 'Patient' role is still sent to PHP -->
                                <input type="hidden" name="role_fixed" id="m_role_fixed" value="Patient">
                            </div>
                        </div>
                    </div>

                    <div class="mb-3" id="dept_container" style="display: none;">
                        <label class="small fw-bold mb-1 text-primary">Specialization / Department</label>
                        <textarea name="department" id="m_dept" class="form-control border-primary" rows="3"
                            placeholder="Enter the department or specialization"></textarea>
                    </div>

                    <h6 class="text-uppercase text-muted fw-bold small border-bottom pb-2 mt-4">Part II: Professional
                        Credentials &amp; Licensing</h6>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="small fw-bold mb-1">Professional License Number</label>
                            <input type="text" name="professional_license_number" id="m_license_number"
                                class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="small fw-bold mb-1">Issuing Board / Authority</label>
                            <input type="text" name="issuing_authority" id="m_issuing_authority" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="small fw-bold mb-1">License Expiry Date</label>
                            <input type="date" name="license_expiry_date" id="m_license_expiry" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="small fw-bold mb-2 d-block">Required Certifications</label>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="bls_cpr" id="m_bls_cpr" value="1">
                                <label class="form-check-label small" for="m_bls_cpr">BLS / CPR</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="acls_pals" id="m_acls_pals"
                                    value="1">
                                <label class="form-check-label small" for="m_acls_pals">ACLS / PALS</label>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="small fw-bold mb-1">Specialized Clinical Certifications</label>
                            <textarea name="specialized_certifications" id="m_specialized_certifications"
                                class="form-control" rows="2" placeholder="e.g., Phlebotomy, Radiology"></textarea>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="small fw-bold mb-1">Login Password</label>
                        <input type="password" name="password" id="m_pass" class="form-control" placeholder="••••••••">
                    </div>
                    <div class="mb-0">
                        <label class="small fw-bold mb-1">Access Status</label>
                        <select name="status" id="m_status" class="form-select">
                            <option value="Active">Active</option>
                            <option value="Pending">Pending</option>
                            <option value="Blocked">Blocked</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer border-0 p-4 pt-0">
                    <button type="submit" class="btn btn-dark w-100 py-3 rounded-pill fw-bold">Commit Changes to Core
                        System</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const uModal = new bootstrap.Modal(document.getElementById('userModal'));
        const userForm = document.querySelector('#userModal form');

        // 1. Logic for clicking "Add New Staff"
        function prepareAddStaff() {
            userForm.reset(); // Clear all fields
            document.getElementById('m_title').innerText = "System User Registration";
            document.getElementById('m_id').value = ""; // Clear hidden ID
            document.getElementById('m_pass').required = true; // Password MUST be set for new staff
            document.getElementById('m_pass').placeholder = "Set initial password";
        }

        // 2. Logic for clicking "Edit" icon
        function editUser(user) {
            userForm.reset(); // Clear old data first
            document.getElementById('m_title').innerText = "Update: " + user.full_name;
            document.getElementById('m_id').value = user.id;
            document.getElementById('m_name').value = user.full_name;
            document.getElementById('m_user').value = user.username;
            document.getElementById('m_email').value = user.email;
            document.getElementById('m_role').value = user.role;
            document.getElementById('m_status').value = user.status;

            // IMPORTANT: Prevent password corruption
            document.getElementById('m_pass').required = false;
            document.getElementById('m_pass').value = ""; // Force clear auto-fill
            document.getElementById('m_pass').placeholder = "Leave blank to keep old password";

            uModal.show();
        }


        <script>
            function markReportAsRead(reportId) {
                // This calls your AJAX handler in the background
                fetch('admin.php?mark_read_id=' + reportId);

            // This removes the red bullet from the card header instantly
            const bullet = document.getElementById('bullet_' + reportId);
            if (bullet) {
                bullet.style.transition = "0.3s";
            bullet.style.opacity = "0";
        setTimeout(() => {bullet.remove(); }, 300);
    }
}
    </script>


    <!-- Properly formatted script tags -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
     // Only run if the element exists
     const chartElement = document.getElementById('todaySalesChart');
     if (chartElement) {
        const ctx = chartElement.getContext('2d');
     new Chart(ctx, {
         type: 'line',
     data: {
         labels: <?= $js_labels ?>,
     datasets: [{
         label: 'Sales (ETB)',
     data: <?= $js_data ?>,
     borderColor: '#10b981',
     backgroundColor: 'rgba(16, 185, 129, 0.1)',
     borderWidth: 3,
     fill: true,
     tension: 0.4,
     pointRadius: 3
                }]
            },
     options: {
         responsive: true,
     maintainAspectRatio: false,
     plugins: {legend: {display: false } },
     scales: {
         y: {beginAtZero: true, grid: {color: '#f1f5f9' } },
     x: {grid: {display: false } }
                }
            }
        });
    }
    </script>

    <script> function toggleDeptField() {
    const role = document.getElementById('m_role').value;
     const deptContainer = document.getElementById('dept_container');
     const deptField = document.getElementById('m_dept');

     // Show department only for Doctor or Nurse
     if (role === 'Doctor' || role === 'Nurse') {
         deptContainer.style.display = 'block';
     deptField.setAttribute('required', 'required');
    } else {
         deptContainer.style.display = 'none';
     deptField.removeAttribute('required');
     deptField.value = ""; // Clear value if hidden
    }
}

     function prepareUserModal(data = null) {
    const form = document.querySelector('#userModal form');
     form.reset();

     const roleSelectDiv = document.getElementById('role_select_container');
     const rolePatientDiv = document.getElementById('role_patient_container');
     const roleSelect = document.getElementById('m_role');

     if (data) {
         // --- EDIT MODE ---
         document.getElementById('m_title').innerText = "Edit Account: " + data.full_name;
     document.getElementById('m_id').value = data.id;
     document.getElementById('m_name').value = data.full_name;
     document.getElementById('m_email').value = data.email;
     document.getElementById('m_phone').value = data.phone || "";
     document.getElementById('m_address').value = data.address || "";
     document.getElementById('m_emergency_name').value = data.emergency_name || "";
     document.getElementById('m_emergency_relationship').value = data.emergency_relationship || "";
     document.getElementById('m_emergency_phone').value = data.emergency_phone || "";
     document.getElementById('m_user').value = data.username;
     document.getElementById('m_status').value = data.status;
     document.getElementById('m_dept').value = data.department || "";
     document.getElementById('m_license_number').value = data.professional_license_number || "";
     document.getElementById('m_issuing_authority').value = data.issuing_authority || "";
     document.getElementById('m_license_expiry').value = data.license_expiry_date || "";
     document.getElementById('m_bls_cpr').checked = Number(data.bls_cpr) === 1;
     document.getElementById('m_acls_pals').checked = Number(data.acls_pals) === 1;
     document.getElementById('m_specialized_certifications').value = data.specialized_certifications || "";
     document.getElementById('m_pass').required = false;

     if (data.role === 'Patient') {
         // It's a patient: Hide dropdown, show "Patient" text
         roleSelectDiv.style.display = 'none';
     rolePatientDiv.style.display = 'block';
     roleSelect.disabled = true; // Disable select so it doesn't send wrong data
     document.getElementById('m_role_fixed').disabled = false; // Enable hidden field
        } else {
         // It's staff: Show dropdown
         roleSelectDiv.style.display = 'block';
     rolePatientDiv.style.display = 'none';
     roleSelect.disabled = false;
     roleSelect.value = data.role;
     document.getElementById('m_role_fixed').disabled = true; // Disable hidden field
        }
    } else {
         // --- ADD NEW MODE (Staff only) ---
         document.getElementById('m_title').innerText = "System User Registration";
     document.getElementById('m_id').value = "";
     document.getElementById('m_pass').required = true;

     roleSelectDiv.style.display = 'block';
     rolePatientDiv.style.display = 'none';
     roleSelect.disabled = false;
     document.getElementById('m_role_fixed').disabled = true;
    }

     toggleDeptField(); // Update department visibility
}
    </script>
</body>

</html>
</body>

</html>