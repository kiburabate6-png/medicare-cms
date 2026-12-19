<?php
require_once '../main/db.php'; 
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// 1. SECURITY & ROLE ACCESS
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Nurse') {
    header("Location: ../main/login.php"); exit;
}

$user_id = $_SESSION['user_id'];
$view = $_GET['view'] ?? 'dashboard';

// Check database for 'Active' status
// Change line 14 to:
$status_check = mysqli_query($conn, "SELECT * FROM users WHERE id = '$user_id'");
$me = mysqli_fetch_assoc($status_check);
if ($me['status'] !== 'Active') { session_destroy(); header("Location: ../main/login.php?error=inactive"); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'update_nurse_profile') {
        $full_name = mysqli_real_escape_string($conn, trim($_POST['full_name'] ?? ''));
        $email = mysqli_real_escape_string($conn, trim($_POST['email'] ?? ''));
        $update_sql = "UPDATE users SET full_name='$full_name', email='$email'";

        if (!empty($_FILES['profile_image']['name'])) {
            $extension = strtolower(pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION));
            if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $upload_dir = 'uploads/';
                if (!is_dir($upload_dir)) { mkdir($upload_dir, 0777, true); }
                $filename = 'nurse_' . $user_id . '_' . time() . '.' . $extension;
                if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $upload_dir . $filename)) {
                    $safe_filename = mysqli_real_escape_string($conn, $filename);
                    $update_sql .= ", profile_pic='$safe_filename'";
                }
            }
        }

        mysqli_query($conn, $update_sql . " WHERE id='$user_id'");
        $_SESSION['fullname'] = $full_name;
        header('Location: nurse.php?view=profile&msg=updated');
        exit;
    }

    if ($_POST['action'] === 'change_password') {
        $current_password = $_POST['current_pass'] ?? '';
        $new_password = $_POST['new_pass'] ?? '';
        $user_record = mysqli_fetch_assoc(mysqli_query($conn, "SELECT password FROM users WHERE id='$user_id'"));

        if (!$user_record || !password_verify($current_password, $user_record['password'])) {
            header('Location: nurse.php?view=profile&msg=pass_error'); exit;
        }
        if (strlen($new_password) < 6) {
            header('Location: nurse.php?view=profile&msg=pass_short'); exit;
        }

        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
        mysqli_query($conn, "UPDATE users SET password='$hashed_password' WHERE id='$user_id'");
        header('Location: nurse.php?view=profile&msg=pass_success');
        exit;
    }
}

// ==========================================
// 2. LOGIC: NURSE ACTIONS
// ==========================================
// --- RECORD VITALS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_vitals') {
    $pid      = $_POST['patient_id'];
    $apt_id   = $_POST['appointment_id'];
    $temp     = mysqli_real_escape_string($conn, $_POST['temp']);
    $bp       = mysqli_real_escape_string($conn, $_POST['bp']);
    $weight   = mysqli_real_escape_string($conn, $_POST['weight']);
    $height   = mysqli_real_escape_string($conn, $_POST['height']);
    $pulse    = mysqli_real_escape_string($conn, $_POST['pulse']);
  
    // FIXED: Removed the extra "?" and the extra "s" in bind_param
    $sql_vitals = "INSERT INTO vitals (patient_id, nurse_id, temp, bp, weight, height, pulse) VALUES (?, ?, ?, ?, ?, ?, ?)";
    $stmt = mysqli_prepare($conn, $sql_vitals);
    
    mysqli_stmt_bind_param($stmt, "iisssss", $pid, $user_id, $temp, $bp, $weight, $height, $pulse);
    
    if (mysqli_stmt_execute($stmt)) {
        // Update Appointment status
        mysqli_query($conn, "UPDATE appointments SET status = 'Vitals Taken' WHERE id = '$apt_id'");
        header("Location: nurse.php?view=queue&msg=recorded"); 
        exit;
    }
}

// --- SEND REPORT TO ADMIN ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_admin_report') {
    $result = save_staff_report($conn, $user_id, $_POST['report_title'] ?? '', $_POST['message'] ?? '', $_FILES['report_files'] ?? []);
    header("Location: nurse.php?view=reports&msg=$result");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_vitals') {
    // ... your existing code ...
    if (mysqli_stmt_execute($stmt)) {
        mysqli_query($conn, "UPDATE appointments SET status = 'Vitals Taken' WHERE id = '$apt_id'");
        header("Location: nurse.php?view=queue&msg=recorded"); exit;
    }
}

// --- PASTE THE NEW CODE HERE ---
// --- DISMISS LOG FROM VIEW (Session based, not DB) ---
if (isset($_GET['action']) && $_GET['action'] === 'dismiss_log') {
    $log_id = (int)$_GET['id'];
    if (!isset($_SESSION['dismissed_logs'])) {
        $_SESSION['dismissed_logs'] = [];
    }
    // Only add if it's not already in the array
    if (!in_array($log_id, $_SESSION['dismissed_logs'])) {
        $_SESSION['dismissed_logs'][] = $log_id;
    }
    header("Location: nurse.php?view=logs"); 
    exit;
}




// ==========================================
// 3. DATA FETCHING
// ==========================================
// A. Fetch Checked-in Patients (Waiting for Nurse)
$nurse_department = mysqli_real_escape_string($conn, trim($me['department'] ?? ''));
$waitingList = mysqli_query($conn, "SELECT a.id as apt_id, a.appointment_date, u.* 
                                    FROM appointments a 
                                    JOIN users u ON a.patient_id = u.id 
                                    JOIN users d ON a.doctor_id = d.id
                                    WHERE a.status = 'Checked In'
                                    AND '$nurse_department' <> ''
                                    AND TRIM(d.department) <> ''
                                    AND LOWER(TRIM(d.department)) = LOWER('$nurse_department')
                                    ORDER BY u.emergency_priority DESC, a.appointment_date ASC");

// B. History of Vitals recorded today
$today = date('Y-m-d');
$history = mysqli_query($conn, "SELECT v.*, u.full_name, u.emergency_priority FROM vitals v JOIN users u ON v.patient_id = u.id WHERE DATE(v.recorded_at) = '$today' ORDER BY v.recorded_at DESC");

// Stats
$pending_count = mysqli_num_rows($waitingList);
$finished_count = mysqli_num_rows($history);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nurse Portal | MediCare CMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --navy: #0f172a; --nurse: #6366f1; --light: #f8fafc; }
        body { background: var(--light); font-family: 'Segoe UI', sans-serif; display: flex; min-height: 100vh;}
        
        .sidebar { width: 280px; background: var(--navy); color: white; position: fixed; height: 100vh; transition: 0.3s; z-index: 1000; }
        .sidebar-profile { padding: 40px 20px; text-align: center; border-bottom: 1px solid rgba(255,255,255,0.1); }
        .sidebar-img { width: 90px; height: 90px; border-radius: 50%; border: 3px solid var(--nurse); object-fit: cover; }
        .sidebar .nav-link { color: #94a3b8; padding: 12px 25px; margin: 5px 15px; border-radius: 12px; }
        .sidebar .nav-link:hover, .sidebar .nav-link.active { background: rgba(99, 102, 241, 0.1); color: white; border-left: 4px solid var(--nurse); }
        
        .main-wrapper { margin-left: 280px; width: 100%; padding: 40px; }
        .hero-nurse { 
            background: linear-gradient(to right, #312e81, #4338ca), url('https://images.unsplash.com/photo-1576091160550-2173dba999ef?auto=format&fit=crop&w=1200&q=80');
            height: 250px; background-size: cover; background-blend-mode: overlay; border-radius: 25px; color: white; display: flex; align-items: center; padding-left: 40px; margin-bottom: 40px;
        }
        .stat-card { border: none; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.02); }
        .form-control { border-radius: 10px; background: #f1f5f9; border: none; padding: 12px; }
        .form-control:focus { background: #fff; box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.1); }


        




        /* --- Hero Section & ECG Pulse Animation --- */
.hero-nurse {
    position: relative;
    background: linear-gradient(135deg, #0d6efd 0%, #003366 100%);
    padding: 4rem 3rem;
    border-radius: 20px;
    color: white;
    overflow: hidden;
}

/* This image moves/brightens when you hover over the hero section */
.hero-overlay-image {
    position: absolute;
    top: 0;
    right: 0;
    width: 100%;
    height: 100%;
    opacity: 0.2;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='1'%3E%3Cpath d='M22 12h-4l-3 9L9 3l-3 9H2'/%3E%3C/svg%3E");
    background-repeat: repeat-x;
    background-size: 400px;
    background-position: center;
    transition: all 0.5s ease;
}

.hero-nurse:hover .hero-overlay-image {
    opacity: 0.5;
    transform: scale(1.1);
    filter: drop-shadow(0 0 10px #fff);
}

/* --- Stat Card Image Interactivity --- */
.stat-card {
    position: relative;
    transition: transform 0.3s ease;
    border: none !important;
    box-shadow: 0 5px 15px rgba(0,0,0,0.05);
}

.stat-card:hover {
    transform: translateY(-5px);
}

/* Background Icons */
.card-icon-bg {
    position: absolute;
    right: -10px;
    bottom: -10px;
    width: 120px;
    height: 120px;
    opacity: 0.1;
    transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
    background-repeat: no-repeat;
    background-size: contain;
}

/* Stethoscope Image Reaction */
.stethoscope-icon {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='%23dc3545' viewBox='0 0 16 16'%3E%3Cpath d='M14 11a1 1 0 1 1-2 0 1 1 0 0 1 2 0zM7 7.5a.5.5 0 0 1 .5-.5h3a.5.5 0 0 1 .5.5v2a.5.5 0 0 1-.5.5h-3a.5.5 0 0 1-.5-.5v-2z'/%3E%3Cpath d='M13 12h-1v.75c0 .414-.336.75-.75.75h-9.5A.75.75 0 0 1 1 12.75V12h-1v1c0 .552.448 1 1 1h12c.552 0 1-.448 1-1v-1z'/%3E%3Cpath d='M2 1a1 1 0 0 0-1 1v9h11V2a1 1 0 0 0-1-1H2z'/%3E%3C/svg%3E");
}

/* Clipboard Image Reaction */
.clipboard-icon {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='%23198754' viewBox='0 0 16 16'%3E%3Cpath d='M10.854 7.146a.5.5 0 0 1 0 .708l-3 3a.5.5 0 0 1-.708 0l-1.5-1.5a.5.5 0 1 1 .708-.708L7.5 9.793l2.646-2.647a.5.5 0 0 1 .708 0z'/%3E%3Cpath d='M4 1.5H3a2 2 0 0 0-2 2V14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V3.5a2 2 0 0 0-2-2h-1v1h1a1 1 0 0 1 1 1V14a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V3.5a1 1 0 0 1 1-1h1v-1z'/%3E%3Cpath d='M9.5 1a.5.5 0 0 1 .5.5v1a.5.5 0 0 1-.5.5h-3a.5.5 0 0 1-.5-.5v-1a.5.5 0 0 1 .5-.5h3z'/%3E%3C/svg%3E");
}

/* Hover effects for images */
.stat-card:hover .card-icon-bg {
    opacity: 0.3;
    transform: scale(1.2) rotate(-10deg);
}



/* --- Report Hero with Moving Chart Background --- */
.report-bg {
    background: linear-gradient(135deg, #2c3e50 0%, #000000 100%);
}

.hero-overlay-image-graph {
    position: absolute;
    top: 0;
    right: 0;
    width: 100%;
    height: 100%;
    opacity: 0.15;
    /* An abstract medical grid/graph pattern */
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='100' height='100' viewBox='0 0 100 100'%3E%3Cpath d='M0 50 L20 50 L30 10 L45 90 L60 50 L100 50' fill='none' stroke='white' stroke-width='2'/%3E%3C/svg%3E");
    background-size: 250px;
    transition: background-position 1s ease-out;
}

.hero-nurse:hover .hero-overlay-image-graph {
    background-position: 100px 0; /* Moves the graph line on hover */
}

/* --- Interactive Report Icons --- */
.report-icon {
    position: absolute;
    right: 15px;
    top: 50%;
    transform: translateY(-50%);
    width: 60px;
    height: 60px;
    opacity: 0.1;
    transition: all 0.4s ease;
    background-size: contain;
    background-repeat: no-repeat;
}

/* 1. Heartbeat Icon (Danger) */
.pulse-icon {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='%23dc3545' viewBox='0 0 16 16'%3E%3Cpath d='m8 2.748-.717-.737C5.6.281 2.514.878 1.4 3.053c-.523 1.023-.641 2.5.314 4.385.92 1.815 2.834 3.989 6.286 6.357 3.452-2.368 5.365-4.542 6.286-6.357.955-1.886.838-3.362.314-4.385C13.486.878 10.4.28 8.717 2.01L8 2.748zM8 15C-7.333 4.868 3.279-3.04 7.824 1.143c.06.055.119.112.176.171a3.12 3.12 0 0 1 .176-.17C12.72-3.042 23.333 4.867 8 15z'/%3E%3C/svg%3E");
}

/* 2. Shield Icon (Primary) */
.shield-icon {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='%230d6efd' viewBox='0 0 16 16'%3E%3Cpath d='M5.072.5a.5.5 0 0 1 .43.247c.13.232.322.487.562.731.516.52 1.183.923 2.031 1.204v7.907c-.516-.215-1.073-.593-1.464-1.014a5.032 5.032 0 0 1-1.262-2.437.5.5 0 0 0-.956.146 6.027 6.027 0 0 0 1.563 3.063C6.012 11.239 6.892 11.77 8 12c1.108-.23 1.988-.761 2.626-1.453a6.027 6.027 0 0 0 1.563-3.063.5.5 0 0 0-.956-.146 5.032 5.032 0 0 1-1.262 2.437c-.391.421-.948.799-1.464 1.014V2.682c.848-.281 1.515-.684 2.031-1.204.24-.244.43-.499.562-.731a.5.5 0 0 1 .43-.247H11a1 1 0 0 1 1 1v10.14a1 1 0 0 1-.625.929l-4 1.5a1 1 0 0 1-.75 0l-4-1.5A1 1 0 0 1 1 12.14V2.5a1 1 0 0 1 1-1h3.072z'/%3E%3C/svg%3E");
}

/* 3. Analytics Chart Icon (Success) */
.chart-icon {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='%23198754' viewBox='0 0 16 16'%3E%3Cpath d='M11 2a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v12h.5a.5.5 0 0 1 0 1H.5a.5.5 0 0 1 0-1H1v-3a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v3h1V7a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v7h1V2z'/%3E%3C/svg%3E");
}

/* Interactions */
.report-card:hover .report-icon {
    opacity: 0.4;
    transform: translateY(-50%) scale(1.3);
}

.report-card:hover .pulse-icon {
    filter: drop-shadow(0 0 8px #dc3545);
    animation: simple-pulse 1s infinite;
}

@keyframes simple-pulse {
    0% { transform: translateY(-50%) scale(1.3); }
    50% { transform: translateY(-50%) scale(1.4); }
    100% { transform: translateY(-50%) scale(1.3); }
}

/* Soft Badge Colors */
.bg-success-subtle { background-color: #e8fadf; }
.bg-danger-subtle { background-color: #ffeef0; }





.btn-dismiss {
    position: absolute;
    top: 10px;
    right: 10px;
    color: #cbd5e1; /* Subtle gray */
    font-size: 1.2rem;
    transition: all 0.2s ease;
    text-decoration: none;
    z-index: 5;
}

.btn-dismiss:hover {
    color: #ef4444; /* Soft red on hover */
    transform: scale(1.1);
}

/* Optional: Add a slight fade-out effect when hovering the whole card */
.stat-card:hover .btn-dismiss {
    opacity: 1;
}




    </style>
</head>
<body>

    <!-- FEATURED PROFILE SIDEBAR -->
    <aside class="sidebar d-flex flex-column">
        <div class="sidebar-profile">
            <?php $sidebar_photo = (!empty($me['profile_pic']) && file_exists('uploads/' . $me['profile_pic'])) ? 'uploads/' . $me['profile_pic'] : 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=6366f1&color=fff'; ?>
            <img src="<?= htmlspecialchars($sidebar_photo) ?>?v=<?= time() ?>" class="sidebar-img mb-3 shadow" alt="Profile photo">
            <h6 class="fw-bold mb-1"><?= $me['full_name'] ?></h6>
           
  <hr class="mx-4 opacity-10">
        <nav class="nav flex-column mt-3 flex-grow-1">
            <a href="nurse.php?view=dashboard" class="nav-link <?= $view=='dashboard'?'active':'' ?>"><i class="fa fa-th-large me-2"></i> overview</a>
            <a href="nurse.php?view=queue" class="nav-link <?= $view=='queue'?'active':'' ?>"><i class="fa fa-user-clock me-2"></i> Waiting Queue 
                <?php if($pending_count > 0): ?><span class="badge bg-danger ms-auto rounded-pill"><?= $pending_count ?></span><?php endif; ?>
            </a>
            <a href="nurse.php?view=logs" class="nav-link <?= $view=='logs'?'active':'' ?>"><i class="fa fa-book-medical me-2"></i> Recent Vitals</a>
            
            <a href="nurse.php?view=reports" class="nav-link <?= $view=='reports'?'active':'' ?>"><i class="fa fa-chart-line me-2"></i> Clinical Reports</a>
            <a href="nurse.php?view=profile" class="nav-link <?= $view=='profile'?'active':'' ?>">
    <i class="fa fa-user-circle me-2"></i> My Account  </a>
            
              <hr class="mx-4 opacity-10">
            <a href="../main/logout.php" class="nav-link text-danger"><i class="fa fa-power-off me-2"></i> Sign Out</a>
        </nav>
    </aside>

    <main class="main-wrapper">
        <!-- DASHBOARD VIEW -->
<?php if ($view === 'dashboard'): ?>
    <!-- Hero Section with Interactive ECG/Pulse Image -->
    <div class="hero-nurse shadow-lg mb-4">
        <div class="hero-overlay-image"></div> <!-- Interactive ECG Background -->
        <div class="position-relative" style="z-index: 2;">
            <h1 class="fw-bold display-5">Nursing Station</h1>
            <p class="fs-5 opacity-75">Vital signs recording and initial symptoms intake.</p>
        </div>
    </div>

    <div class="row g-4">
        <!-- Pending Patients Card with Interactive Stethoscope -->
        <div class="col-md-6">
            <div class="card stat-card p-4 bg-white border-start border-4 border-danger h-100 overflow-hidden">
                <div class="card-icon-bg stethoscope-icon"></div> <!-- Interactive Image -->
                <div class="position-relative">
                    <small class="text-muted fw-bold">PENDING PATIENTS</small>
                    <h2 class="fw-bold display-4"><?= $pending_count ?></h2>
                </div>
            </div>
        </div>

        <!-- Finished Today Card with Interactive Clipboard -->
        <div class="col-md-6">
            <div class="card stat-card p-4 bg-white border-start border-4 border-success h-100 overflow-hidden">
                <div class="card-icon-bg clipboard-icon"></div> <!-- Interactive Image -->
                <div class="position-relative">
                    <small class="text-muted fw-bold">FINISHED TODAY</small>
                    <h2 class="fw-bold display-4"><?= $finished_count ?></h2>
                </div>
            </div>
        </div>
    </div>


        <!-- WAITING QUEUE -->
        <?php elseif ($view === 'queue'): ?>
            <?php if (isset($_GET['msg']) && $_GET['msg'] === 'recorded'): ?>
                <div class="alert alert-success rounded-4 border-0 shadow-sm" role="status">
                    Vitals recorded successfully.
                </div>
            <?php endif; ?>

            <div class="d-flex justify-content-between align-items-center mb-4">
                <h2 class="fw-bold">Ready for Examination</h2>
                <span class="text-muted small">Only checked-in patients appear here.</span>
            </div>

            <div class="card stat-card overflow-hidden">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr><th>Check-in Time</th><th>Patient Name</th><th>Clinical Priority</th><th>Phone</th><th>Gender</th><th>Action</th></tr>
                    </thead>
                   <tbody>
    <?php if(mysqli_num_rows($waitingList) > 0): ?>
        <?php while($p = mysqli_fetch_assoc($waitingList)): ?>
        <tr>
            <td class="small"><?= date('h:i A', strtotime($p['appointment_date'])) ?></td>
            <td><strong><?= htmlspecialchars($p['full_name']) ?></strong></td>
            <td>
                <?php if (!empty($p['emergency_priority'])): ?>
                    <span class="badge bg-danger rounded-pill"><i class="fa fa-triangle-exclamation me-1"></i>EMERGENCY</span>
                <?php else: ?>
                    <span class="badge bg-secondary-subtle text-secondary rounded-pill">Standard</span>
                <?php endif; ?>
            </td>
            <td><?= $p['phone'] ?></td>
            <!-- The FIX: Added '??' fallback to handle missing gender data -->
            <td><?= htmlspecialchars($p['gender'] ?? 'N/A') ?></td>
            <td>
                <button class="btn btn-nurse text-white rounded-pill px-4" 
                        style="background:var(--nurse)" 
                        onclick='openVitalModal(<?= json_encode($p) ?>)'>
                    Record Vitals
                </button>
            </td>
        </tr>
        <?php endwhile; ?>
    <?php else: ?>
        <tr><td colspan="6" class="text-center py-5 text-muted">The queue is currently empty.</td></tr>
    <?php endif; ?>
</tbody>
                </table>
            </div>

      <!-- VITALS LOGS -->
<?php elseif ($view === 'logs'): ?>
    <h2 class="fw-bold mb-4">Daily Activity Logs</h2>
    <div class="row g-4">
        <?php while($v = mysqli_fetch_assoc($history)): ?>
            <?php 
                // Skip this log if the Nurse has dismissed it in this session
                if (isset($_SESSION['dismissed_logs']) && in_array($v['id'], $_SESSION['dismissed_logs'])) continue; 
            ?>
            <div class="col-md-6" id="log-card-<?= $v['id'] ?>">
                <div class="card stat-card p-4 bg-white border-0 shadow-sm position-relative overflow-hidden">
                    
                    <!-- The "Delete" Button -->
                    <a href="nurse.php?view=logs&action=dismiss_log&id=<?= $v['id'] ?>" 
                       class="btn-dismiss" 
                       title="Remove from my view">
                        <i class="fa fa-times-circle"></i>
                    </a>

                    <div class="d-flex justify-content-between border-bottom pb-2 mb-3">
                        <h6 class="fw-bold mb-0 text-primary">
                            <?= htmlspecialchars($v['full_name']) ?>
                            <?php if (!empty($v['emergency_priority'])): ?>
                                <span class="badge bg-danger rounded-pill ms-1">EMERGENCY</span>
                            <?php endif; ?>
                        </h6>
                        <small class="text-muted"><?= date('h:i A', strtotime($v['recorded_at'])) ?></small>
                    </div>
                    
                    <div class="row text-center mb-3">
                        <div class="col-4 border-end small"><strong>BP</strong><br><?= $v['bp'] ?></div>
                        <div class="col-4 border-end small"><strong>TEMP</strong><br><?= $v['temp'] ?>°C</div>
                        <div class="col-4 small"><strong>PULSE</strong><br><?= $v['pulse'] ?> bpm</div>
                    </div>
                    <div class="bg-light p-2 rounded small">
                        <strong>Symptoms:</strong> <?= htmlspecialchars($v['symptoms'] ?? 'Not recorded') ?>
                    </div>
                </div>
            </div>
        <?php endwhile; ?>
    </div>

       <!-- REPORT VIEW -->
        <?php elseif ($view === 'reports'): ?>
            <?= staff_report_status_alert($_GET['msg'] ?? '') ?>
            <div class="hero-nurse report-bg shadow-lg mb-4">
                <div class="hero-overlay-image-graph"></div>
                <div class="position-relative" style="z-index: 2;">
                    <h1 class="fw-bold display-5">Clinical Reports</h1>
                    <p class="fs-5 opacity-75">Submit official staff reports to the administration.</p>
                </div>
            </div>

            <div class="row g-4">
                <!-- Right Side: Interactive "Send to Admin" Form -->
                <div class="col-md-8">
                    <div class="card stat-card p-4 border-0 shadow-lg h-100 overflow-hidden">
                        <!-- Interactive Background Image -->
                        <div class="report-icon pulse-icon" style="opacity:0.05; width:200px; height:200px; right:-50px; top:0;"></div>
                        
                        <div class="position-relative">
                            <h5 class="fw-bold mb-3"><i class="fa fa-paper-plane me-2 text-primary"></i>Send Official Staff Report</h5>
                            <form method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="send_admin_report">
                                <div class="mb-3">
                                    <label class="small fw-bold text-muted">Report Subject</label>
                                    <input type="text" name="report_title" class="form-control" placeholder="e.g., Equipment Maintenance, Shift Summary..." required>
                                </div>
                                <div class="mb-3">
                                    <label class="small fw-bold text-muted">Report Content</label>
                                    <textarea name="message" class="form-control" rows="5" placeholder="Type your detailed report to admin here..."></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="small fw-bold text-muted">Attach files</label>
                                    <input type="file" name="report_files[]" class="form-control" multiple
                                        accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp">
                                    <small class="form-text text-muted">Up to 10 PDF, Word, Excel, or image files, 10 MB each.</small>
                                </div>
                                <button type="submit" class="btn btn-primary w-100 py-3 rounded-pill fw-bold shadow-sm">
                                    Submit to Admin
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>



<?php elseif ($view === 'profile'): ?>
    <?php
        $profile_photo = (!empty($me['profile_pic']) && file_exists('uploads/' . $me['profile_pic']))
            ? 'uploads/' . $me['profile_pic']
            : 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=6366f1&color=fff&size=256';
        $profile_message = $_GET['msg'] ?? '';
    ?>
    <div class="hero-nurse report-bg shadow-lg mb-4" style="height: 200px;">
        <div class="hero-overlay-image-graph" style="opacity: 0.1;"></div>
        <div class="position-relative" style="z-index: 2;">
            <span class="nurse-profile-eyebrow"><i class="fa fa-heart-pulse me-2"></i>NURSING ACCOUNT CENTER</span>
            <h1 class="fw-bold">Your professional profile</h1>
            <p class="opacity-75">Manage your identity, specialization, preferences, and account security.</p>
        </div>
    </div>

    <?php if($profile_message): ?>
        <div class="alert <?= in_array($profile_message, ['pass_error', 'pass_short'], true) ? 'alert-danger' : 'alert-success' ?> border-0 shadow-sm rounded-4 mb-4">
            <i class="fa <?= in_array($profile_message, ['pass_error', 'pass_short'], true) ? 'fa-circle-exclamation' : 'fa-circle-check' ?> me-2"></i>
            <?= $profile_message === 'updated' ? 'Profile updated successfully.' : ($profile_message === 'pass_success' ? 'Password changed successfully.' : ($profile_message === 'pass_short' ? 'New password must contain at least 6 characters.' : 'Incorrect current password.')) ?>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Left: Basic Info -->
        <div class="col-lg-4">
            <div class="card stat-card border-0 p-4 text-center nurse-profile-summary">
                <div class="position-relative d-inline-block mx-auto mb-3">
                    <img src="<?= htmlspecialchars($profile_photo) ?>?v=<?= time() ?>" class="rounded-circle shadow nurse-profile-avatar" alt="Profile photo">
                    <span class="position-absolute bottom-0 end-0 bg-primary text-white p-2 rounded-circle shadow-sm" style="cursor:pointer">
                        <i class="fa fa-camera"></i>
                    </span>
                </div>
                <h4 class="fw-bold mb-1"><?= $me['full_name'] ?></h4>
                <p class="text-muted small">Registered Nurse (RN)</p>
                <span class="nurse-role-pill"><i class="fa fa-user-nurse me-2"></i>Clinical staff</span>
                <div class="bg-light rounded-4 p-3 mt-2 text-start">
                    <div class="d-flex justify-content-between small mb-2">
                        <span class="text-muted">Staff ID:</span>
                        <span class="fw-bold">#NR-<?= $user_id ?></span>
                    </div>
                    <div class="d-flex justify-content-between small">
                        <span class="text-muted">Joined:</span>
                        <span class="fw-bold">Jan 2024</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right: Settings Tabs -->
        <div class="col-lg-8">
            <div class="card stat-card border-0 p-4 nurse-settings-card">
                <ul class="nav nav-pills mb-4 bg-light p-2 rounded-3" id="profileTabs">
                    <li class="nav-item flex-fill">
                        <button class="nav-link active w-100 fw-bold" data-bs-toggle="pill" data-bs-target="#edit-profile">Details</button>
                    </li>
                    <li class="nav-item flex-fill">
                        <button class="nav-link w-100 fw-bold" data-bs-toggle="pill" data-bs-target="#security">Security</button>
                    </li>
                    <li class="nav-item flex-fill">
                        <button class="nav-link w-100 fw-bold" data-bs-toggle="pill" data-bs-target="#preferences">Settings</button>
                    </li>
                </ul>

                <div class="tab-content">
                   <!-- Tab 1: Edit Profile -->
<div class="tab-pane fade show active" id="edit-profile">
    <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" value="update_nurse_profile">
        <div class="nurse-upload-strip mb-4">
            <img src="<?= htmlspecialchars($profile_photo) ?>" class="nurse-upload-avatar" alt="Current profile photo">
            <div class="flex-grow-1"><strong>Profile photo</strong><small class="d-block text-muted">JPG, PNG, or WEBP image</small></div>
            <label class="btn btn-outline-primary rounded-pill"> <i class="fa fa-camera me-2"></i>Choose photo<input type="file" name="profile_image" accept=".jpg,.jpeg,.png,.webp" hidden></label>
        </div>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="small fw-bold text-muted">Full Name</label>
                <!-- Added ?? '' to prevent the error -->
                <input type="text" name="full_name" class="form-control nurse-modern-input" value="<?= htmlspecialchars($me['full_name'] ?? '') ?>" required>
            </div>
            <div class="col-md-6">
                <label class="small fw-bold text-muted">Email Address</label>
                <!-- Added ?? '' to prevent the error -->
                <input type="email" name="email" class="form-control nurse-modern-input" value="<?= htmlspecialchars($me['email'] ?? '') ?>" required>
            </div>
            <div class="col-md-12">
                <label class="small fw-bold text-muted">Department</label>
                <input type="text" class="form-control nurse-modern-input bg-light"
                       value="<?= htmlspecialchars($me['department'] ?? 'Not set') ?>" readonly>
                <small class="text-muted">Department can only be changed by an administrator.</small>
            </div>
        </div>
        <button type="submit" class="btn btn-primary rounded-pill px-4 mt-4 fw-bold">Save Changes</button>
    </form>
</div>

                    <!-- Tab 2: Security -->
                    <div class="tab-pane fade" id="security">
                        <form method="POST">
                            <input type="hidden" name="action" value="change_password">
                            <div class="mb-3">
                                <label class="small fw-bold text-muted">Current Password</label>
                                <input type="password" name="current_pass" class="form-control nurse-modern-input" required>
                            </div>
                            <div class="mb-3">
                                <label class="small fw-bold text-muted">New Password</label>
                                <input type="password" name="new_pass" class="form-control nurse-modern-input" minlength="6" required>
                            </div>
                            <div class="form-check form-switch mb-4">
                                <input class="form-check-input" type="checkbox" id="2fa">
                                <label class="form-check-label small fw-bold" for="2fa">Enable Two-Factor Authentication</label>
                            </div>
                            <button type="submit" class="btn btn-dark rounded-pill px-4 fw-bold">Update Password</button>
                        </form>
                    </div>

                    <!-- Tab 3: Preferences -->
                    <div class="tab-pane fade" id="preferences">
                        <h6 class="fw-bold mb-3">Notification Preferences</h6>
                        <div class="list-group list-group-flush">
                            <div class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <div>
                                    <div class="fw-bold">Email Notifications</div>
                                    <small class="text-muted">Receive reports via email</small>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" checked>
                                </div>
                            </div>
                            <div class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <div>
                                    <div class="fw-bold">Queue Alerts</div>
                                    <small class="text-muted">Notify me when new patients check in</small>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" checked>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

<style>
    .nurse-profile-eyebrow { font-size:.72rem; letter-spacing:1.5px; font-weight:800; }
    .nurse-profile-summary { background:linear-gradient(180deg,#eef2ff,#fff 48%); border-radius:24px; }
    .nurse-profile-avatar { width:120px; height:120px; object-fit:cover; border:5px solid white; }
    .nurse-role-pill { display:inline-block; color:#4338ca; background:#e0e7ff; border-radius:999px; padding:8px 14px; font-size:.78rem; font-weight:700; }
    .nurse-settings-card { border-radius:24px; }
    .nurse-settings-card .nav-pills .nav-link.active { background:#6366f1; box-shadow:0 5px 14px rgba(99,102,241,.2); }
    .nurse-settings-card .nav-pills .nav-link { color:#475569; }
    .nurse-upload-strip { display:flex; align-items:center; gap:14px; padding:14px; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:16px; }
    .nurse-upload-avatar { width:54px; height:54px; object-fit:cover; border-radius:15px; }
    .nurse-modern-input { border-color:#dbe4ef; background:#f8fafc; border-radius:12px; }
    .nurse-modern-input:focus { border-color:#6366f1; box-shadow:0 0 0 4px rgba(99,102,241,.12); background:#fff; }
    @media (max-width:575px) { .nurse-upload-strip { flex-wrap:wrap; align-items:flex-start; } }
</style>

        <?php endif; ?>

    </main>

    <!-- MODAL: RECORD VITALS FORM -->
    <div class="modal fade" id="vitalModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <form class="modal-content border-0 rounded-4 shadow-lg" method="POST">
                <div class="modal-header bg-primary text-white p-4">
                    <h5 class="fw-bold mb-0">Record Vitals: <span id="v_name"></span></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="save_vitals">
                    <input type="hidden" name="patient_id" id="v_pid">
                    <input type="hidden" name="appointment_id" id="v_aid">
                    
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="small fw-bold">Temperature (°C)</label>
                            <input type="text" name="temp" class="form-control" placeholder="36.5" required>
                        </div>
                        <div class="col-md-4">
                            <label class="small fw-bold">Blood Pressure (mmHg)</label>
                            <input type="text" name="bp" class="form-control" placeholder="120/80" required>
                        </div>
                        <div class="col-md-4">
                            <label class="small fw-bold">Pulse Rate (BPM)</label>
                            <input type="text" name="pulse" class="form-control" placeholder="72" required>
                        </div>
                        <div class="col-md-4">
                            <label class="small fw-bold">Body Weight (kg)</label>
                            <input type="text" name="weight" class="form-control" placeholder="70" required>
                        </div>
                        <div class="col-md-4">
                            <label class="small fw-bold">Height (cm)</label>
                            <input type="text" name="height" class="form-control" placeholder="175" required>
                        </div>
                        
                    </div>
                </div>
                <div class="modal-footer border-0 p-4">
                    <button type="submit" class="btn btn-primary px-5 py-3 rounded-pill fw-bold shadow w-100">Finish and Forward to Doctor</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const vModal = new bootstrap.Modal(document.getElementById('vitalModal'));
        function openVitalModal(data) {
            document.getElementById('v_name').innerText = data.full_name;
            document.getElementById('v_pid').value = data.id;
            document.getElementById('v_aid').value = data.apt_id;
            vModal.show();
        }
    </script>
</body>
</html>