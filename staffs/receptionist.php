<?php
require_once '../main/db.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. SECURITY & ROLE ACCESS
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Receptionist') {
    header("Location: ../main/login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$view = $_GET['view'] ?? 'dashboard';

// ==========================================
// 2. ACTION LOGIC
// ==========================================


// --- LOGIC: REGISTER PATIENT ---
if (isset($_POST['action']) && $_POST['action'] === 'reg_patient') {
    // 1. Get data from the form
    $f_name = mysqli_real_escape_string($conn, $_POST['first_name']);
    $m_name = mysqli_real_escape_string($conn, $_POST['middle_name']);
    $l_name = mysqli_real_escape_string($conn, $_POST['last_name']);
    $age = (int) $_POST['age'];
    $phone = mysqli_real_escape_string($conn, $_POST['phone']);
    $address = mysqli_real_escape_string($conn, $_POST['address']);
    $emergency = mysqli_real_escape_string($conn, $_POST['emergency']);
    $emergency_priority = isset($_POST['emergency_priority']) && $_POST['emergency_priority'] === '1' ? 1 : 0;
    $user = mysqli_real_escape_string($conn, $_POST['username']);
    $pass = password_hash($_POST['password'], PASSWORD_DEFAULT); // Encrypt password

    // Combine names for the full_name search column
    $fullname = "$f_name $m_name $l_name";

    // 2. Check if username or phone already exists
    $check = mysqli_query($conn, "SELECT id FROM users WHERE username = '$user' OR phone = '$phone'");

    if (mysqli_num_rows($check) > 0) {
        header("Location: receptionist.php?view=register&msg=already_exists");
        exit;
    } else {
        // 3. THE SAVE COMMAND
        // Notice: We don't insert 'id' or 'created_at' because MySQL generates them automatically
        $sql = "INSERT INTO users (first_name, middle_name, last_name, full_name, age, phone, address, emergency_contact, emergency_priority, username, password, role, status, created_at) 
            VALUES ('$f_name', '$m_name', '$l_name', '$fullname', '$age', '$phone', '$address', '$emergency', '$emergency_priority', '$user', '$pass', 'Patient', 'Pending', NOW())";

        if (mysqli_query($conn, $sql)) {
            // Success: Redirect to search view
            header("Location: receptionist.php?view=search&msg=registered");
        } else {
            // Error: Show what went wrong
            echo "Error: " . mysqli_error($conn);
        }
        exit;
    }
}

if (isset($_POST['action']) && $_POST['action'] === 'toggle_emergency_priority') {
    $patient_id = (int)($_POST['patient_id'] ?? 0);
    $emergency_priority = filter_var($_POST['emergency_priority'] ?? null, FILTER_VALIDATE_INT);

    if ($patient_id <= 0 || !in_array($emergency_priority, [0, 1], true)) {
        header("Location: receptionist.php?view=search&msg=invalid_patient");
        exit;
    }

    $updated = mysqli_query($conn, "UPDATE users
        SET emergency_priority = '$emergency_priority'
        WHERE id = '$patient_id' AND role = 'Patient'");

    if ($updated) {
        header("Location: receptionist.php?view=search&msg=emergency_updated");
    } else {
        error_log("Failed to update patient emergency priority: " . mysqli_error($conn));
        header("Location: receptionist.php?view=search&msg=emergency_update_failed");
    }
    exit;
}


// --- LOGIC: ASSIGN DOCTOR (Check-In) ---
if (isset($_POST['action']) && $_POST['action'] === 'assign_doctor') {
    $pid = (int) ($_POST['patient_id'] ?? 0);
    $did = (int) ($_POST['doctor_id'] ?? 0);

    if ($pid <= 0 || $did <= 0) {
        header("Location: receptionist.php?view=search&msg=invalid_patient");
        exit;
    }

    // A registration/card fee is valid for 30 days from the latest paid fee.
    $valid_fee_result = mysqli_query($conn, "SELECT id FROM billing
        WHERE patient_id = '$pid' AND bill_type = 'Registration' AND payment_status = 'Paid'
        AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        ORDER BY created_at DESC LIMIT 1");
    $fee_expired = !$valid_fee_result || mysqli_num_rows($valid_fee_result) === 0;

    if ($fee_expired) {
        mysqli_query($conn, "UPDATE users SET status = 'Pending' WHERE id = '$pid' AND role = 'Patient'");
        header("Location: receptionist.php?view=search&msg=card_fee_due");
        exit;
    }

    // Create check-in record
    $sql = "INSERT INTO appointments (patient_id, doctor_id, status, appointment_date) VALUES ('$pid', '$did', 'Checked In', NOW())";
    if (mysqli_query($conn, $sql)) {
        header("Location: receptionist.php?view=search&msg=checkedin");
    } else {
        header("Location: receptionist.php?view=search&msg=checkin_failed");
    }
    exit;
}

// --- HANDLE REPORT SUBMISSION ---
if (isset($_POST['action']) && $_POST['action'] === 'submit_report') {
    $result = save_staff_report($conn, $_SESSION['user_id'], $_POST['title'] ?? '', $_POST['message'] ?? '', $_FILES['report_files'] ?? []);
    header("Location: receptionist.php?view=reports&msg=$result");
    exit;
}
// Handle "Hiding" Logic (instead of actual delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_reports') {
    if (!empty($_POST['report_ids'])) {
        $ids = array_map('intval', $_POST['report_ids']);
        $id_list = implode(',', $ids);

        $current_user_id = $_SESSION['user_id'];

        // Use UPDATE instead of DELETE
        $sql = "UPDATE staff_reports SET hidden_by_user = 1 
                WHERE id IN ($id_list) AND user_id = '$current_user_id'";

        if (mysqli_query($conn, $sql)) {
            header("Location: receptionist.php?view=reports&msg=deleted");
            exit;
        }
    }
}
// --- DATA FETCHING ---
if ($view === 'reports') {
    $my_id = $_SESSION['user_id'];

    // ADDED: AND hidden_by_user = 0
    $query = "SELECT * FROM staff_reports 
              WHERE user_id = '$my_id' 
              AND hidden_by_user = 0 
              ORDER BY created_at DESC";

    $my_reports = mysqli_query($conn, $query);
}

// --- LOGIC: PROFILE & SETTINGS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_profile') {
    $new_name = mysqli_real_escape_string($conn, $_POST['fullname']);
    $new_phone = mysqli_real_escape_string($conn, $_POST['phone']);
    $new_email = mysqli_real_escape_string($conn, $_POST['email']);
    $new_pass = $_POST['new_pass'];

    $sql_up = "UPDATE users SET full_name='$new_name', phone='$new_phone', email='$new_email'";
    if (!empty($new_pass)) {
        $hashed = password_hash($new_pass, PASSWORD_DEFAULT);
        $sql_up .= ", password='$hashed'";
    }
    if (!empty($_FILES['profile_image']['name'])) {
        $target_dir = "uploads/";
        if (!is_dir($target_dir))
            mkdir($target_dir, 0777, true);
        $filename = "staff_" . $user_id . "_" . time() . ".jpg";
        if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $target_dir . $filename)) {
            $sql_up .= ", profile_pic='$target_dir$filename'";
        }
    }
    $sql_up .= " WHERE id = '$user_id'";
    mysqli_query($conn, $sql_up);
    header("Location: receptionist.php?view=profile&msg=success");
    exit;
}

// ==========================================
// 3. DATA FETCHING
// ==========================================
// Get Receptionist Info
$me = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM users WHERE id = '$user_id'"));

// Get Stats
$count_pat = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM users WHERE role = 'Patient'"))['c'];
$count_pen = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM users WHERE status = 'Pending'"))['c'];

// Get Doctors for Assigning
// Fetch only Active Doctors and include their department for the dropdown
$doctorQuery = mysqli_query($conn, "SELECT id, full_name, department FROM users 
              WHERE role = 'Doctor' AND status = 'Active' 
              ORDER BY department ASC");

// Manage Patients / Search Logic
$q = isset($_GET['q']) ? mysqli_real_escape_string($conn, $_GET['q']) : '';
$searchResult = mysqli_query($conn, "SELECT id, full_name, phone, status, emergency_priority FROM users WHERE role = 'Patient' AND (full_name LIKE '%$q%' OR phone LIKE '%$q%') ORDER BY emergency_priority DESC, id DESC LIMIT 15");

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Receptionist | MediCare CMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --navy: #0f172a;
            --teal: #14b8a6;
            --light: #f8fafc;
        }

        body {
            background: var(--light);
            font-family: 'Segoe UI', sans-serif;
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 280px;
            background: var(--navy);
            color: white;
            position: fixed;
            height: 100vh;
            transition: 0.3s;
        }

        .sidebar-profile-box {
            padding: 40px 20px;
            text-align: center;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
        }

        .sidebar-img {
            width: 90px;
            height: 90px;
            border-radius: 50%;
            border: 3px solid var(--teal);
            object-fit: cover;
            margin-bottom: 15px;
        }

        .sidebar .nav-link {
            color: #94a3b8;
            padding: 12px 25px;
            margin: 5px 15px;
            border-radius: 12px;
            font-size: 0.95rem;
        }

        .sidebar .nav-link:hover,
        .sidebar .nav-link.active {
            background: rgba(20, 184, 166, 0.1);
            color: white;
            border-left: 4px solid var(--teal);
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

        .stat-card {
            border: none;
            border-radius: 20px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.02);
            transition: 0.3s;
        }

        /* Printer Logic */
        @media print {

            .sidebar,
            .btn,
            .navbar,
            .form-control,
            h2 {
                display: none !important;
            }

            .main-wrapper {
                margin-left: 0;
            }

            #printArea {
                display: block !important;
            }
        }

        .hero-dashboard {
            /* High-quality Medical Reception Image */
            background: linear-gradient(to right, rgba(15, 23, 42, 0.9), rgba(20, 184, 166, 0.5)),
                url('https://images.unsplash.com/photo-1519494026892-80bbd2d6fd0d?auto=format&fit=crop&w=1200&q=80');
            height: 320px;
            background-size: cover;
            background-position: center;
            border-radius: 30px;
            display: flex;
            align-items: center;
            padding: 0 50px;
            color: white;
            margin-bottom: 40px;
            box-shadow: 0 15px 35px rgba(15, 23, 42, 0.2);
        }

        .hero-stat-card {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            padding: 20px 30px;
            min-width: 200px;
            transition: 0.3s;
        }

        .hero-stat-card:hover {
            background: rgba(255, 255, 255, 0.2);
            transform: translateY(-5px);
        }
    </style>
</head>

<body>

    <!-- SIDEBAR -->
    <aside class="sidebar d-flex flex-column">
        <!-- Profile Section (Fixed at top of scroll) -->
        <div class="sidebar-profile-box text-center p-4 border-bottom border-secondary border-opacity-10">
            <?php $my_pic = !empty($me['profile_pic']) ? $me['profile_pic'] : 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=14b8a6&color=fff'; ?>
            <img src="<?= $my_pic ?>" class="sidebar-img rounded-circle mb-3"
                style="width: 80px; height: 80px; object-fit: cover; border: 3px solid #14b8a6;">
            <h6 class="fw-bold mb-1"><?= htmlspecialchars($me['full_name']) ?></h6>
            <div class="small opacity-50"><?= $me['role'] ?></div>
        </div>

        <!-- Navigation Links (The scrollable part) -->
        <nav class="nav flex-column mt-3 flex-grow-1 px-2">
            <a href="receptionist.php?view=dashboard"
                class="nav-link <?= $view == 'dashboard' ? 'active' : '' ?> mb-2 rounded-3">
                <i class="fa fa-tachometer-alt me-2"></i> Dashboard
            </a>
            <a href="receptionist.php?view=register"
                class="nav-link <?= $view == 'register' ? 'active' : '' ?> mb-2 rounded-3">
                <i class="fa fa-user-plus me-2"></i> Register Patient
            </a>
            <a href="receptionist.php?view=search" class="nav-link <?= $view == 'search' ? 'active' : '' ?> mb-2 rounded-3">
                <i class="fa fa-magnifying-glass me-2"></i> Manage Patients
            </a>
            <a href="receptionist.php?view=reports" class="nav-link <?= $view == 'reports' ? 'active' : '' ?> mb-2 rounded-3">
                <i class="fa fa-paper-plane me-2"></i> Reports
            </a>
            <a href="receptionist.php?view=profile" class="nav-link <?= $view == 'profile' ? 'active' : '' ?> mb-2 rounded-3">
                <i class="fa fa-user-gear me-2"></i> Profile & Security
            </a>

            <!-- Extra spacing divider -->
            <hr class="mx-3 opacity-10 my-3">
            <div class="px-3 pb-4">
                <a href="../main/logout.php" class="btn btn-danger w-100 rounded-pill shadow-sm">
                    <i class="fa fa-power-off me-2"></i> Logout
                </a>
            </div>
        </nav>
    </aside>

    <main class="main-wrapper">

        <!-- 1. START WITH IF CONDITION FOR DASHBOARD -->
        <?php if ($view === 'dashboard'): ?>

            <!-- FEATURED DASHBOARD HEADER -->
            <div class="hero-dashboard animate__animated animate__fadeIn">
                <div class="w-100">
                    <div class="row align-items-center">
                        <div class="col-md-7">
                            <span class="badge bg-teal mb-3 px-3 py-2 rounded-pill shadow-sm" style="background:#14b8a6">
                                <i class="fa fa-calendar-check me-2"></i> <?= date('l, F j, Y') ?>
                            </span>
                            <h1 class="display-4 fw-bold mb-2">Welcome,
                                <?= explode(' ', $_SESSION['fullname'] ?? 'User')[0] ?>!</h1>
                            <p class="fs-5 opacity-75 mb-0">You are currently managing the <strong>Front Desk
                                    Workstation</strong>.</p>
                            <div class="mt-4 d-flex gap-2">
                                <!-- <a href="receptionist.php?view=register" class="btn btn-teal rounded-pill px-4 py-2 fw-bold shadow-sm" style="background:#14b8a6; color:white">
                                <i class="fa fa-user-plus me-2"></i> Register New
                            </a> -->
                            </div>
                        </div>
                        <div class="col-md-5">
                            <div class="d-flex flex-column gap-3">
                                <div class="hero-stat-card">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <small class="text-uppercase opacity-75 fw-bold"
                                                style="font-size: 0.7rem; letter-spacing: 1px;">Registered Patients</small>
                                            <h2 class="fw-bold mb-0"><?= $count_pat ?></h2>
                                        </div>
                                        <i class="fa fa-users fa-2x opacity-50"></i>
                                    </div>
                                </div>
                                <div class="hero-stat-card">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <small class="text-uppercase opacity-75 fw-bold"
                                                style="font-size: 0.7rem; letter-spacing: 1px;">Unpaid Fee Alerts</small>
                                            <h2 class="fw-bold mb-0 text-warning"><?= $count_pen ?></h2>
                                        </div>
                                        <i class="fa fa-hand-holding-dollar fa-2x opacity-50 text-warning"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. NOW THE ELSEIF FOR REGISTER WORKS CORRECTLY -->
        <?php elseif ($view === 'register'): ?>

            <!-- Display Error Message if Patient Exists -->
            <?php if (isset($_GET['msg'])): ?>
                <div class="alert alert-danger mx-auto mb-4 rounded-pill text-center shadow-sm" style="max-width: 600px;">
                    <i class="fa fa-exclamation-triangle me-2"></i>
                    <?php
                    if ($_GET['msg'] === 'already_exists')
                        echo "Username or Phone already exists!";
                    if ($_GET['msg'] === 'invalid_name')
                        echo "Names cannot contain numbers!";
                    if ($_GET['msg'] === 'invalid_age')
                        echo "Age cannot be negative!";
                    if ($_GET['msg'] === 'invalid_phone')
                        echo "Invalid Ethiopian Phone format!";
                    ?>
                </div>
            <?php endif; ?>

            <div class="card stat-card p-5 mx-auto" style="max-width: 600px;">
                <!-- ... existing form code stays here ... -->



                <div class="card stat-card p-5 mx-auto" style="max-width: 700px;">
                    <h4 class="fw-bold mb-4">New Patient Enrolment</h4>
                    <form method="POST">
                        <input type="hidden" name="action" value="reg_patient">

                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="small fw-bold">First Name </label>
                                <input type="text" name="first_name" class="form-control" pattern="[A-Za-z\s]+"
                                    title="Letters only" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="small fw-bold">Middle Name </label>
                                <input type="text" name="middle_name" class="form-control" pattern="[A-Za-z\s]+"
                                    title="Letters only" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="small fw-bold">Last Name </label>
                                <input type="text" name="last_name" class="form-control" pattern="[A-Za-z\s]+"
                                    title="Letters only" required>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="small fw-bold">Age </label>
                                <input type="number" name="age" class="form-control" min="0" max="120" required>
                            </div>
                            <div class="col-md-8 mb-3">
                                <label class="small fw-bold">Phone Number </label>
                                <input type="text" name="phone" class="form-control" pattern="(?:\+251|0)[79]\d{8}"
                                    title="Valid Ethiopian format (09.. or +251..)" required>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="small fw-bold">Home Address </label>
                            <textarea name="address" class="form-control" rows="2" required></textarea>
                        </div>

                        <div class="mb-3">
                            <label class="small fw-bold">Emergency Contact (Name & Phone)</label>
                            <input type="text" name="emergency" class="form-control" placeholder="Recommended">
                        </div>

                        <div class="form-check border border-danger-subtle bg-danger bg-opacity-10 rounded-3 p-3 ps-5 mb-3">
                            <input class="form-check-input" type="checkbox" name="emergency_priority" value="1"
                                id="emergencyPriority">
                            <label class="form-check-label fw-bold text-danger" for="emergencyPriority">
                                <i class="fa fa-triangle-exclamation me-1"></i> Mark as Emergency Priority
                            </label>
                            <div class="form-text">This profile stays prioritized in doctor and nurse queues until changed. Standard registration fee rules still apply.</div>
                        </div>

                        <div class="row bg-light p-3 rounded-4 mb-4">
                            <div class="col-md-6">
                                <label class="small fw-bold">Username</label>
                                <input type="text" name="username" class="form-control" required>
                            </div>
                            <div class="col-md-6">
                                <label class="small fw-bold">Password</label>
                                <input type="text" name="password" class="form-control" value="123456" required>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 py-3 rounded-pill shadow">Complete
                            Registration</button>
                    </form>
                </div>

                <!-- MANAGE PATIENTS VIEW -->
            <?php elseif ($view === 'search'): ?>
                <?php if (($_GET['msg'] ?? '') === 'card_fee_due'): ?>
                    <div class="alert alert-warning rounded-4 shadow-sm">
                        <i class="fa fa-credit-card me-2"></i>
                        This patient's card fee expired after 30 days. The account was sent to Finance for renewal before
                        check-in.
                    </div>
                <?php elseif (($_GET['msg'] ?? '') === 'invalid_patient'): ?>
                    <div class="alert alert-danger rounded-4 shadow-sm">Invalid patient or doctor selection.</div>
                <?php elseif (($_GET['msg'] ?? '') === 'checkedin'): ?>
                    <div class="alert alert-success rounded-4 shadow-sm" role="status">
                        <i class="fa fa-check-circle me-2"></i>Patient checked in successfully.
                    </div>
                <?php elseif (($_GET['msg'] ?? '') === 'checkin_failed'): ?>
                    <div class="alert alert-danger rounded-4 shadow-sm" role="alert">
                        Patient check-in could not be completed. Please try again.
                    </div>
                <?php elseif (($_GET['msg'] ?? '') === 'emergency_updated'): ?>
                    <div class="alert alert-success rounded-4 shadow-sm" role="status">
                        Emergency priority updated. Clinical queues will reflect the change.
                    </div>
                <?php elseif (($_GET['msg'] ?? '') === 'emergency_update_failed'): ?>
                    <div class="alert alert-danger rounded-4 shadow-sm" role="alert">
                        Emergency priority could not be updated. Please try again.
                    </div>
                <?php endif; ?>
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h3 class="fw-bold mb-0">Patient Management</h3>
                    <div class="d-flex gap-2 w-50">
                        <!-- Added id="patientSearch" -->
                        <input type="text" id="patientSearch" class="form-control rounded-pill border-0 shadow-sm"
                            placeholder="Type to filter by name or phone...">
                    </div>
                </div>

                <div class="card stat-card p-0 overflow-hidden">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Name</th>
                                <th>Contact</th>
                                <th>Clinical Priority</th>
                                <th>Account Status</th>
                                <th class="text-center">Action</th>
                            </tr>
                        </thead>
                        <!-- Added id="patientTable" -->
                        <tbody id="patientTable">
                            <?php while ($row = mysqli_fetch_assoc($searchResult)): ?>
                                <tr class="patient-row">
                                    <td class="ps-4">
                                        <div class="fw-bold text-dark search-name"><?= htmlspecialchars($row['full_name']) ?>
                                        </div>
                                    </td>
                                    <td class="search-phone"><?= $row['phone'] ?></td>
                                    <td>
                                        <?php if (!empty($row['emergency_priority'])): ?>
                                            <span class="badge bg-danger rounded-pill"><i class="fa fa-triangle-exclamation me-1"></i>EMERGENCY</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary-subtle text-secondary rounded-pill">Standard</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($row['status'] == 'Active'): ?>
                                            <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">Active /
                                                Paid</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning bg-opacity-10 text-warning rounded-pill px-3">Pending
                                                Finance</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="action" value="toggle_emergency_priority">
                                            <input type="hidden" name="patient_id" value="<?= (int)$row['id'] ?>">
                                            <input type="hidden" name="emergency_priority"
                                                value="<?= !empty($row['emergency_priority']) ? 0 : 1 ?>">
                                            <button type="submit"
                                                class="btn btn-sm <?= !empty($row['emergency_priority']) ? 'btn-outline-danger' : 'btn-outline-secondary' ?> rounded-pill px-3">
                                                <?= !empty($row['emergency_priority']) ? 'Remove Priority' : 'Mark Emergency' ?>
                                            </button>
                                        </form>
                                        <?php if ($row['status'] == 'Active'): ?>
                                            <button class="btn btn-sm btn-outline-primary rounded-pill px-3"
                                                onclick='openAssignModal(<?= (int)$row['id'] ?>, <?= json_encode($row['full_name']) ?>)'>Check-In</button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>

                            <!-- "Not Found" Row (Hidden by default) -->
                            <tr id="noResultRow" style="display: none;">
                                <td colspan="5" class="text-center py-5">
                                    <i class="fa fa-user-slash fa-3x mb-3 text-muted"></i>
                                    <h5 class="text-muted">Patient not found</h5>
                                    <p class="small">Try searching with a different name or phone number.</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

            <?php elseif ($view === 'reports'): ?>
                <form id="reportForm" method="POST">
                    <input type="hidden" name="action" value="delete_reports">

                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h3 class="fw-bold mb-0">Staff Reporting</h3>
                        <div>
                            <!-- Bulk Delete Button (Hidden by default) -->
                            <button type="submit" id="deleteBtn" class="btn btn-danger rounded-pill px-4 shadow-sm me-2"
                                style="display:none;" onclick="return confirm('Delete selected reports?')">
                                <i class="fa fa-trash me-2"></i> Delete Selected
                            </button>
                            <button type="button" class="btn btn-primary rounded-pill px-4 shadow-sm" data-bs-toggle="modal"
                                data-bs-target="#newReportModal">
                                <i class="fa fa-plus me-2"></i> Create New Report
                            </button>
                        </div>
                    </div>

                    <?php if (isset($_GET['msg'])): ?>
                        <?php if (in_array($_GET['msg'], ['sent', 'report_sent'], true)): ?>
                            <div class="alert alert-success border-0 shadow-sm rounded-4 mb-4">
                                <i class="fa fa-check-circle me-2"></i> Your report has been sent to the Admin successfully.
                            </div>
                        <?php elseif ($_GET['msg'] === 'invalid_report'): ?>
                            <div class="alert alert-warning border-0 shadow-sm rounded-4 mb-4">
                                Enter a report title and either a message or at least one attachment.
                            </div>
                        <?php elseif ($_GET['msg'] === 'invalid_upload'): ?>
                            <div class="alert alert-danger border-0 shadow-sm rounded-4 mb-4">
                                Attach up to 10 valid PDF, Word, Excel, or image files, each no larger than 10 MB.
                            </div>
                        <?php elseif ($_GET['msg'] === 'upload_error' || $_GET['msg'] === 'error'): ?>
                            <div class="alert alert-danger border-0 shadow-sm rounded-4 mb-4">
                                The report could not be saved. Please try again.
                            </div>
                        <?php elseif ($_GET['msg'] === 'deleted'): ?>
                            <div class="alert alert-info border-0 shadow-sm rounded-4 mb-4">
                                <i class="fa fa-trash me-2"></i> Selected reports have been deleted.
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="row">
                        <?php if (mysqli_num_rows($my_reports) > 0): ?>
                            <!-- Select All Checkbox -->
                            <div class="col-12 mb-3">
                                <div class="form-check ms-2">
                                    <input class="form-check-input" type="checkbox" id="selectAll">
                                    <label class="form-check-label text-muted small" for="selectAll">Select All Reports</label>
                                </div>
                            </div>

                            <?php while ($r = mysqli_fetch_assoc($my_reports)): ?>
                                <div class="col-12 mb-3">
                                    <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                                        <div class="card-body p-4">
                                            <div class="d-flex justify-content-between align-items-start mb-3">
                                                <div class="d-flex">
                                                    <!-- Individual Checkbox -->
                                                    <div class="form-check me-3">
                                                        <input class="form-check-input report-checkbox" type="checkbox"
                                                            name="report_ids[]" value="<?= $r['id'] ?>">
                                                    </div>
                                                    <div>
                                                        <h5 class="fw-bold mb-1 text-navy">
                                                            <?= htmlspecialchars($r['report_title']) ?></h5>
                                                        <small class="text-muted"><i class="fa fa-calendar-alt me-1"></i> Sent on
                                                            <?= date('M d, Y | h:i A', strtotime($r['created_at'])) ?></small>
                                                    </div>
                                                </div>
                                                <span
                                                    class="badge rounded-pill <?= $r['status'] == 'Sent' ? 'bg-warning text-dark' : 'bg-success' ?> px-3 py-2">
                                                    <i
                                                        class="fa <?= $r['status'] == 'Sent' ? 'fa-clock' : 'fa-check-double' ?> me-1"></i>
                                                    <?= $r['status'] ?>
                                                </span>
                                            </div>

                                            <?php [$report_message, $report_attachments] = split_staff_report_attachments($r['message']); ?>
                                            <?php if ($report_message !== ''): ?>
                                                <p class="text-secondary bg-light p-3 rounded-3 mb-3">
                                                    <?= nl2br(htmlspecialchars($report_message)) ?>
                                                </p>
                                            <?php endif; ?>
                                            <?php if ($report_attachments): ?>
                                                <div class="mb-3">
                                                    <strong class="small text-muted">Attachments</strong>
                                                    <ul class="list-unstyled mb-0 mt-2">
                                                        <?php foreach ($report_attachments as $attachment_index => $attachment): ?>
                                                            <li>
                                                                <a href="download_report_attachment.php?report_id=<?= (int)$r['id'] ?>&amp;index=<?= (int)$attachment_index ?>">
                                                                    <i class="fa fa-paperclip me-1"></i><?= htmlspecialchars($attachment['name']) ?>
                                                                </a>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                </div>
                                            <?php endif; ?>

                                            <?php if (!empty($r['admin_response'])): ?>
                                                <div
                                                    class="bg-primary bg-opacity-10 p-3 rounded-4 border-start border-4 border-primary mt-3">
                                                    <h6 class="fw-bold text-primary mb-1"><i class="fa fa-reply me-2"></i>Admin
                                                        Feedback:</h6>
                                                    <p class="mb-0 text-dark"><?= nl2br(htmlspecialchars($r['admin_response'])) ?></p>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="col-12 text-center py-5">
                                <div class="display-1 text-muted opacity-25 mb-3"><i class="fa fa-envelope-open"></i></div>
                                <h4 class="text-muted">No reports submitted yet.</h4>
                            </div>
                        <?php endif; ?>
                    </div>
                </form>

                <!-- JavaScript for Select All and Delete Button Visibility -->
                <script>
                    const selectAll = document.getElementById('selectAll');
                    const checkboxes = document.querySelectorAll('.report-checkbox');
                    const deleteBtn = document.getElementById('deleteBtn');

                    function toggleDeleteButton() {
                        const anyChecked = Array.from(checkboxes).some(cb => cb.checked);
                        deleteBtn.style.display = anyChecked ? 'inline-block' : 'none';
                    }

                    if (selectAll) {
                        selectAll.addEventListener('change', function () {
                            checkboxes.forEach(cb => cb.checked = this.checked);
                            toggleDeleteButton();
                        });
                    }

                    checkboxes.forEach(cb => {
                        cb.addEventListener('change', toggleDeleteButton);
                    });
                </script>

                <!-- 4. ENHANCED PROFILE & SECURITY VIEW -->
            <?php elseif ($view === 'profile'): ?>
                <div class="card stat-card p-5 mx-auto shadow-lg border-0" style="max-width: 950px;">
                    <div class="d-flex justify-content-between align-items-center mb-4 border-bottom pb-3">
                        <div>
                            <h3 class="fw-bold mb-0">Profile & Security</h3>
                            <p class="text-muted small mb-0">Manage your system identity and account protection.</p>
                        </div>
                        <?php if (isset($_GET['msg']))
                            echo '<span class="badge bg-success px-4 py-2 rounded-pill shadow-sm animate__animated animate__bounceIn"><i class="fa fa-check-circle me-2"></i>Changes Saved</span>'; ?>
                    </div>

                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="update_profile">

                        <div class="row">
                            <!-- LEFT COLUMN: PHOTO & STATUS -->
                            <div class="col-md-4 text-center border-end">
                                <div class="position-relative d-inline-block mb-3">
                                    <img src="<?= $my_pic ?>" class="rounded-circle shadow-sm border border-4 border-white"
                                        id="preview" style="width: 170px; height: 170px; object-fit: cover;">
                                    <label for="profile_image_input"
                                        class="btn btn-teal position-absolute bottom-0 end-0 rounded-circle text-white shadow-sm p-0 d-flex align-items-center justify-content-center"
                                        style="width: 45px; height: 45px; background:var(--teal)">
                                        <i class="fa fa-camera"></i>
                                    </label>
                                    <input type="file" name="profile_image" id="profile_image_input" class="d-none"
                                        onchange="loadFile(event)">
                                </div>

                                <h5 class="fw-bold text-navy mb-0"><?= $me['full_name'] ?></h5>
                                <span class="text-teal small fw-bold">Front Desk Receptionist</span>

                                <hr class="my-4 mx-4 opacity-10">

                                <div class="text-start px-3">
                                    <div class="mb-3 d-flex justify-content-between align-items-center">
                                        <small class="fw-bold text-muted">ACCOUNT STATUS</small>
                                        <span class="badge bg-success rounded-pill px-3">Verified Active</span>
                                    </div>
                                    <div class="mb-3 d-flex justify-content-between align-items-center">
                                        <small class="fw-bold text-muted">MEMBER SINCE</small>
                                        <span
                                            class="small fw-bold"><?= date('M Y', strtotime($me['created_at'] ?? 'now')) ?></span>
                                    </div>
                                </div>
                            </div>

                            <!-- RIGHT COLUMN: INFORMATION FIELDS -->
                            <div class="col-md-8 ps-md-5 pt-4 pt-md-0">

                                <h6 class="fw-bold text-secondary mb-4 small"><i class="fa fa-user me-2"></i>PERSONAL
                                    INFORMATION</h6>
                                <div class="row g-3 mb-5">
                                    <div class="col-md-12">
                                        <label class="small fw-bold text-muted">Full Professional Name</label>
                                        <input type="text" name="fullname" class="form-control bg-light py-2"
                                            value="<?= $me['full_name'] ?>" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted">Email Address</label>
                                        <input type="email" name="email" class="form-control bg-light py-2"
                                            value="<?= $me['email'] ?? '' ?>" placeholder="reception@hospital.com">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted">Contact Phone</label>
                                        <input type="text" name="phone" class="form-control bg-light py-2"
                                            value="<?= $me['phone'] ?>" placeholder="+251...">
                                    </div>
                                </div>

                                <h6 class="fw-bold text-danger mt-4 mb-4 small border-top pt-4"><i
                                        class="fa fa-lock me-2"></i>SYSTEM ACCESS & SECURITY</h6>
                                <div class="row g-3">
                                    <div class="col-md-12">
                                        <label class="small fw-bold text-muted">Login Username</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-white"><i
                                                    class="fa fa-at text-muted"></i></span>
                                            <input type="text" name="username" class="form-control bg-light py-2"
                                                value="<?= $me['username'] ?>" required>
                                        </div>
                                        <small class="text-muted extra-small">Your unique identity to enter this
                                            workstation.</small>
                                    </div>
                                    <div class="col-md-12">
                                        <label class="small fw-bold text-muted">Reset Secure Password</label>
                                        <input type="password" name="new_pass" class="form-control bg-light py-2"
                                            placeholder="Leave empty if not changing">
                                        <small class="text-muted extra-small">Keep this confidential for your
                                            security.</small>
                                    </div>
                                </div>

                                <div class="mt-5 text-end">
                                    <button type="submit"
                                        class="btn btn-navy text-white px-5 py-3 rounded-pill fw-bold shadow-sm"
                                        style="background: var(--navy)">
                                        <i class="fa fa-save me-2"></i> Update Security Credentials
                                    </button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            <?php endif; ?>
    </main>




    <!-- MODAL: ASSIGN TO DOCTOR -->
    <div class="modal fade" id="assignModal" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content border-0 rounded-4 shadow" method="POST">
                <div class="modal-header bg-navy text-white p-4" style="background:var(--navy)">
                    <h5 class="fw-bold mb-0">Doctor Assignment: <span id="targetPat"></span></h5>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="assign_doctor">
                    <input type="hidden" name="patient_id" id="targetId">
                    <label class="small fw-bold mb-2">Select Attending Doctor</label>
                    <label class="small fw-bold mb-2">Select Attending Specialist</label>
                    <select name="doctor_id" class="form-select bg-light" required>
                        <option value="">-- Choose Specialist --</option>
                        <?php
                        // Reset pointer to start of results in case the query was used elsewhere
                        mysqli_data_seek($doctorQuery, 0);
                        while ($doc = mysqli_fetch_assoc($doctorQuery)):
                            ?>
                            <option value="<?= $doc['id'] ?>">
                                Dr. <?= htmlspecialchars($doc['full_name']) ?>
                                (<?= htmlspecialchars($doc['department'] ?? 'General') ?>)
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="modal-footer border-0 p-4"><button type="submit"
                        class="btn btn-teal text-white w-100 py-2 rounded-pill shadow"
                        style="background:var(--teal)">Start Patient Check-In</button></div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="newReportModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <form class="modal-content border-0 rounded-4 shadow" method="POST" enctype="multipart/form-data">
                <div class="modal-header text-white" style="background:var(--navy)">
                    <h5 class="modal-title fw-bold"><i class="fa fa-file-alt me-2"></i>Send Report to Admin</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="submit_report">
                    <div class="mb-3">
                        <label for="reportTitle" class="form-label fw-bold">Report title</label>
                        <input type="text" class="form-control" id="reportTitle" name="title" maxlength="255" required>
                    </div>
                    <div class="mb-3">
                        <label for="reportMessage" class="form-label fw-bold">Message</label>
                        <textarea class="form-control" id="reportMessage" name="message" rows="5"
                            placeholder="Describe the report or leave blank when sending attachments only."></textarea>
                    </div>
                    <div class="mb-2">
                        <label for="reportFiles" class="form-label fw-bold">Attach files</label>
                        <input type="file" class="form-control" id="reportFiles" name="report_files[]" multiple
                            accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp">
                        <div class="form-text">Up to 10 files, 10 MB each. PDF, Word, Excel, JPG, PNG, GIF, or WEBP.</div>
                    </div>
                </div>
                <div class="modal-footer border-0 px-4 pb-4">
                    <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="fa fa-paper-plane me-2"></i>Send Report</button>
                </div>
            </form>
        </div>
    </div>


    <!-- SECTION: HIDDEN MEDICAL CARD FOR PRINTING -->
    <div id="printArea" style="display:none; padding: 40px; font-family: sans-serif;">
        <div style="border: 2px solid #0f172a; padding: 30px; width: 350px; text-align: center; border-radius: 20px">
            <h2 style="color: #14b8a6; margin:0">MediCare</h2>
            <p style="margin-top:0">Official Medical Card</p>
            <hr>
            <div style="text-align: left; padding: 10px">
                <p><strong>NAME:</strong> <span id="cardName"></span></p>
                <p><strong>CARD NO:</strong> #CMS-0<span id="cardId"></span></p>
                <p><strong>PHONE:</strong> <span id="cardPhone"></span></p>
            </div>
            <hr>
            <p style="font-size: 10px; color: #666">Visit: receptionist.medicare.com for portal access</p>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Modal Control
        const aMod = new bootstrap.Modal(document.getElementById('assignModal'));
        function openAssignModal(id, name) {
            document.getElementById('targetId').value = id;
            document.getElementById('targetPat').innerText = name;
            aMod.show();
        }

        // Print Logic
        function printMedicalCard(user) {
            document.getElementById('cardName').innerText = user.full_name;
            document.getElementById('cardId').innerText = user.id;
            document.getElementById('cardPhone').innerText = user.phone;
            window.print();
        }

        // Profile image preview
        var loadFile = function (event) {
            var output = document.getElementById('preview');
            output.src = URL.createObjectURL(event.target.files[0]);
        };


        document.getElementById('patientSearch').addEventListener('input', function () {
            const filter = this.value.toLowerCase();
            const rows = document.querySelectorAll('.patient-row');
            let found = false;

            rows.forEach(row => {
                // Search inside Name and Phone columns
                const name = row.querySelector('.search-name').innerText.toLowerCase();
                const phone = row.querySelector('.search-phone').innerText.toLowerCase();

                if (name.includes(filter) || phone.includes(filter)) {
                    row.style.display = ""; // Show row
                    found = true;
                } else {
                    row.style.display = "none"; // Hide row
                }
            });

            // Show or Hide the "Not Found" row
            const noResultRow = document.getElementById('noResultRow');
            if (found) {
                noResultRow.style.display = "none";
            } else {
                noResultRow.style.display = "";
            }
        });




    </script>
</body>

</html>