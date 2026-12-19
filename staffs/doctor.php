<?php
require_once '../main/db.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// 1. SECURITY & AUTHORIZATION
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Doctor') {
    header("Location: ../main/login.php"); exit;
}

$user_id = $_SESSION['user_id'];
$view = $_GET['view'] ?? 'dashboard';

// ==========================================
// PROFILE & SECURITY HANDLERS
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'update_doctor_profile') {
        $full_name = mysqli_real_escape_string($conn, trim($_POST['full_name'] ?? ''));
        $email = mysqli_real_escape_string($conn, trim($_POST['email'] ?? ''));
        $update_sql = "UPDATE users SET full_name='$full_name', email='$email'";

        if (!empty($_FILES['profile_image']['name'])) {
            $extension = strtolower(pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION));
            $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp'];
            if (in_array($extension, $allowed_extensions, true)) {
                $upload_dir = 'uploads/';
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }
                $filename = 'doctor_' . $user_id . '_' . time() . '.' . $extension;
                if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $upload_dir . $filename)) {
                    $safe_filename = mysqli_real_escape_string($conn, $filename);
                    $update_sql .= ", profile_pic='$safe_filename'";
                }
            }
        }

        mysqli_query($conn, $update_sql . " WHERE id='$user_id'");
        $_SESSION['fullname'] = $full_name;
        header('Location: doctor.php?view=profile&msg=updated');
        exit;
    }

    if ($_POST['action'] === 'change_password') {
        $current_password = $_POST['current_pass'] ?? '';
        $new_password = $_POST['new_pass'] ?? '';
        $user_record = mysqli_fetch_assoc(mysqli_query($conn, "SELECT password FROM users WHERE id='$user_id'"));

        if (!$user_record || !password_verify($current_password, $user_record['password'])) {
            header('Location: doctor.php?view=profile&msg=pass_error');
            exit;
        }
        if (strlen($new_password) < 6) {
            header('Location: doctor.php?view=profile&msg=pass_short');
            exit;
        }

        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
        mysqli_query($conn, "UPDATE users SET password='$hashed_password' WHERE id='$user_id'");
        header('Location: doctor.php?view=profile&msg=pass_success');
        exit;
    }
}

// ==========================================
// 2. ACTION HANDLERS (POST REQUESTS)
// ==========================================

// --- FINALIZE VISIT & SEND TO PHARMACIST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'finalize_visit') {
    
    // 1. Capture Main Data
    $pid       = mysqli_real_escape_string($conn, $_POST['patient_id']);
    $aid       = mysqli_real_escape_string($conn, $_POST['appointment_id']); 
    $doctor_id = $_SESSION['user_id'];
    $diagnosis = mysqli_real_escape_string($conn, $_POST['diagnosis']);
    $special   = mysqli_real_escape_string($conn, $_POST['special_instructions']);
    $advice    = mysqli_real_escape_string($conn, $_POST['advice']);

    mysqli_begin_transaction($conn);

    // 2. Insert into 'prescriptions' table
    $sql_rx = "INSERT INTO prescriptions (patient_id, doctor_id, diagnosis, special_instructions, advice, status) 
               VALUES ('$pid', '$doctor_id', '$diagnosis', '$special', '$advice', 'New')";

    if (mysqli_query($conn, $sql_rx)) {
        $rx_id = mysqli_insert_id($conn); 

        // 3. Process Medicine Arrays
        $names     = $_POST['med_name'];
        $strengths = $_POST['med_strength'];
        $dosages   = $_POST['med_dosage'];
        $freqs     = $_POST['med_freq'];
        $routes    = $_POST['med_route'];
        $durations = $_POST['med_duration'];
        $qtys      = $_POST['med_qty'];

        $treatment_items = [];
        $save_succeeded = true;
        for ($i = 0; $i < count($names); $i++) {
            if (!empty($names[$i])) {
                $m_name = mysqli_real_escape_string($conn, $names[$i]);
                $m_str  = mysqli_real_escape_string($conn, $strengths[$i]);
                $m_dose = mysqli_real_escape_string($conn, $dosages[$i]);
                $m_freq = mysqli_real_escape_string($conn, $freqs[$i]);
                $m_rout = mysqli_real_escape_string($conn, $routes[$i]);
                $m_dur  = mysqli_real_escape_string($conn, $durations[$i]);
                $m_qty  = mysqli_real_escape_string($conn, $qtys[$i]);

                if (!mysqli_query($conn, "INSERT INTO prescription_items 
                    (prescription_id, medicine_name, strength, dosage, frequency, route, duration, qty) 
                    VALUES ('$rx_id', '$m_name', '$m_str', '$m_dose', '$m_freq', '$m_rout', '$m_dur', '$m_qty')")) {
                    $save_succeeded = false;
                    break;
                }

                $item_details = ['Medicine: ' . trim($names[$i])];
                foreach ([
                    'Strength' => $strengths[$i],
                    'Dosage' => $dosages[$i],
                    'Frequency' => $freqs[$i],
                    'Route' => $routes[$i],
                    'Duration' => $durations[$i],
                    'Quantity' => $qtys[$i],
                ] as $label => $value) {
                    if (trim((string)$value) !== '') {
                        $item_details[] = $label . ': ' . trim((string)$value);
                    }
                }
                $treatment_items[] = implode("\n", $item_details);
            }
        }

        if ($save_succeeded) {
            $treatment_notes = mysqli_real_escape_string($conn, implode("\n\n", $treatment_items));
            $visit_notes = array_filter([
                trim($_POST['special_instructions'] ?? '') !== ''
                    ? 'Special instructions: ' . trim($_POST['special_instructions'])
                    : '',
                trim($_POST['advice'] ?? '') !== ''
                    ? 'Advice: ' . trim($_POST['advice'])
                    : '',
            ]);
            $notes = mysqli_real_escape_string($conn, implode("\n", $visit_notes));
            $save_succeeded = mysqli_query($conn, "INSERT INTO medical_history
                (patient_id, doctor_id, diagnosis, treatment_notes, notes)
                VALUES ('$pid', '$doctor_id', '$diagnosis', '$treatment_notes', '$notes')");
        }

        if ($save_succeeded) {
            $save_succeeded = mysqli_query($conn, "UPDATE appointments SET status = 'Completed' WHERE id = '$aid'");
        }

        if ($save_succeeded && mysqli_commit($conn)) {
            header("Location: doctor.php?view=success");
            exit();
        }

        $save_error = mysqli_error($conn);
        mysqli_rollback($conn);
        error_log("Failed to save patient treatment record: " . $save_error);
        header("Location: doctor.php?view=queue&msg=treatment_save_error");
        exit();
    }

    $save_error = mysqli_error($conn);
    mysqli_rollback($conn);
    error_log("Failed to create patient prescription: " . $save_error);
    header("Location: doctor.php?view=queue&msg=treatment_save_error");
    exit();
}
// --- SEND TO LABORATORY ---
if (isset($_POST['action']) && $_POST['action'] === 'send_to_lab') {
    $pid = $_POST['patient_id'];
    $apt_id = $_POST['appointment_id'];
    $testName = mysqli_real_escape_string($conn, $_POST['test_name']);

    // FIXED: Added appointment_id to the insert statement
    mysqli_query($conn, "INSERT INTO lab_requests (patient_id, appointment_id, doctor_id, test_name, status) 
                         VALUES ('$pid', '$apt_id', '$user_id', '$testName', 'Pending')");
    
    mysqli_query($conn, "UPDATE appointments SET status = 'Waiting for Lab' WHERE id = '$apt_id'");
    header("Location: doctor.php?view=queue&msg=sent_to_lab"); exit;
}

// --- SCHEDULE FOLLOW-UP ---
if (isset($_POST['action']) && $_POST['action'] === 'order_followup') {
    $pid = (int)($_POST['patient_id'] ?? 0);
    $date_input = trim($_POST['followup_date'] ?? '');
    $followup_date = DateTime::createFromFormat('!Y-m-d\TH:i', $date_input);
    $date_errors = DateTime::getLastErrors();
    $valid_date = $followup_date
        && $followup_date->format('Y-m-d\TH:i') === $date_input
        && ($date_errors === false || ($date_errors['warning_count'] === 0 && $date_errors['error_count'] === 0))
        && $followup_date > new DateTime();

    if ($pid <= 0 || !$valid_date) {
        header("Location: doctor.php?view=queue&msg=followup_invalid");
        exit;
    }

    $patient_check = mysqli_prepare($conn, "SELECT id FROM users WHERE id = ? AND role = 'Patient'");
    mysqli_stmt_bind_param($patient_check, "i", $pid);
    mysqli_stmt_execute($patient_check);
    $patient_exists = mysqli_stmt_get_result($patient_check);
    if (!$patient_exists || mysqli_num_rows($patient_exists) === 0) {
        header("Location: doctor.php?view=queue&msg=followup_invalid");
        exit;
    }

    $f_date = $followup_date->format('Y-m-d H:i:s');
    $insert_followup = mysqli_prepare($conn, "INSERT INTO appointments (patient_id, doctor_id, appointment_date, status) VALUES (?, ?, ?, 'Scheduled')");
    mysqli_stmt_bind_param($insert_followup, "iis", $pid, $user_id, $f_date);
    if (mysqli_stmt_execute($insert_followup)) {
        header("Location: doctor.php?view=queue&msg=followup_set");
    } else {
        error_log("Failed to schedule patient appointment: " . mysqli_stmt_error($insert_followup));
        header("Location: doctor.php?view=queue&msg=followup_error");
    }
    exit;
}

// --- SUBMIT STAFF REPORT ---
if (isset($_POST['submit_staff_report'])) {
    $result = save_staff_report($conn, $user_id, $_POST['report_title'] ?? '', $_POST['message'] ?? '', $_FILES['report_files'] ?? []);
    header("Location: doctor.php?view=reports&msg=$result"); exit;
}

// --- DELETE OWN REPORT (Doctor Only) ---
if (isset($_GET['action']) && $_GET['action'] === 'delete_my_report') {
    $report_id = (int)$_GET['id'];
    $my_id = $_SESSION['user_id'];
    $sql = "DELETE FROM staff_reports WHERE id = $report_id AND user_id = $my_id";
    if (mysqli_query($conn, $sql)) {
        header("Location: doctor.php?view=reports&msg=deleted");
        exit;
    }
}

// ==========================================
// 3. DATA FETCHING (UPDATED TO PREVENT OLD LAB RESULTS)
// ==========================================

// 1. Current User Details (Preserved)
$me = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM users WHERE id = '$user_id'"));

// 2. Doctor's Report History (Preserved)
$my_reports = mysqli_query($conn, "SELECT * FROM staff_reports WHERE user_id = '$user_id' ORDER BY created_at DESC");

// 3. Patient Queue (Preserved)
$queue = mysqli_query($conn, "SELECT a.id as apt_id, a.status as apt_status, u.*
    FROM appointments a
    JOIN users u ON a.patient_id = u.id
    WHERE a.doctor_id = '$user_id'
    AND a.status IN ('Vitals Taken', 'Waiting for Lab')
    ORDER BY u.emergency_priority DESC, FIELD(a.status, 'Waiting for Lab', 'Vitals Taken'), a.appointment_date ASC");


// Handle Report Deletion
if (isset($_POST['delete_report'])) {
    $report_id = mysqli_real_escape_string($conn, $_POST['report_id']);
    $staff_id = $_SESSION['staff_id']; // Ensure this matches your session variable name

    // Security: Only delete if the report belongs to this specific doctor
    $delete_query = "DELETE FROM reports WHERE id = '$report_id' AND staff_id = '$staff_id'";
    
    if (mysqli_query($conn, $delete_query)) {
        echo "<script>alert('Report deleted successfully'); window.location.href='?view=reports';</script>";
        exit();
    }
}

// 4. FETCH COMPLETED LAB RESULTS FOR THE ACTIVE PATIENT
$current_lab_results = [];
if (isset($_GET['treat_id'])) {
    $active_pid = (int)$_GET['treat_id'];

    $lab_q = mysqli_query($conn, "SELECT * FROM lab_requests 
                                  WHERE patient_id = '$active_pid' 
                                  AND status = 'Completed' 
                                  ORDER BY created_at DESC");
    
    if ($lab_q) {
        while($row = mysqli_fetch_assoc($lab_q)) {
            $current_lab_results[] = $row;
        }
    }
}

// 5. Load saved treatment prescriptions for this doctor, including today's visits.
$all_history = mysqli_query($conn, "SELECT p.id, p.patient_id, p.doctor_id, p.diagnosis,
                                           CONCAT_WS(CHAR(10), NULLIF(p.special_instructions, ''), NULLIF(p.advice, '')) AS advice,
                                           COALESCE((
                                               SELECT GROUP_CONCAT(
                                                   CONCAT_WS(' | ',
                                                       CONCAT('Medicine: ', pi.medicine_name),
                                                       IF(NULLIF(pi.strength, '') IS NULL, NULL, CONCAT('Strength: ', pi.strength)),
                                                       IF(NULLIF(pi.dosage, '') IS NULL, NULL, CONCAT('Dosage: ', pi.dosage)),
                                                       IF(NULLIF(pi.frequency, '') IS NULL, NULL, CONCAT('Frequency: ', pi.frequency)),
                                                       IF(NULLIF(pi.route, '') IS NULL, NULL, CONCAT('Route: ', pi.route)),
                                                       IF(NULLIF(pi.duration, '') IS NULL, NULL, CONCAT('Duration: ', pi.duration)),
                                                       IF(NULLIF(pi.qty, '') IS NULL, NULL, CONCAT('Quantity: ', pi.qty))
                                                   )
                                                   SEPARATOR '; '
                                               )
                                               FROM prescription_items pi
                                               WHERE pi.prescription_id = p.id
                                           ), '') AS prescription,
                                           p.id AS prescription_id, p.created_at, u.full_name, u.emergency_priority
                                    FROM prescriptions p
                                    JOIN users u ON p.patient_id = u.id
                                    WHERE p.doctor_id = '$user_id'
                                    ORDER BY p.created_at DESC");

$pending_count = mysqli_num_rows($queue);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Physician Portal | MediCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --navy: #0f172a; --doctor: #0076fe; --light: #f8fafc; }
        body { background: var(--light); font-family: 'Segoe UI', sans-serif; display: flex; min-height: 100vh;}
        .sidebar { width: 280px; background: var(--navy); color: white; position: fixed; height: 100vh; }
        .sidebar-profile { padding: 40px 20px; text-align: center; border-bottom: 1px solid rgba(255,255,255,0.1); }
        .sidebar-img { width: 90px; height: 90px; border-radius: 50%; border: 3px solid var(--doctor); object-fit: cover; }
        .sidebar .nav-link { color: #94a3b8; padding: 12px 25px; margin: 5px 15px; border-radius: 12px; }
        .sidebar .nav-link.active { background: rgba(0, 118, 254, 0.1); color: white; border-left: 4px solid var(--doctor); }
        /* 1. Make the sidebar scrollable */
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
        .card-room { border: none; border-radius: 25px; box-shadow: 0 10px 30px rgba(0,0,0,0.03); border-left: 5px solid transparent; transition: 0.3s; }
        .card-room.result-ready { border-left-color: #10b981; animation: pulse-border 2s infinite; }
        @keyframes pulse-border { 0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.2); } 70% { box-shadow: 0 0 0 10px rgba(16, 185, 129, 0); } 100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); } }
        .vitals-box { background: #f1f5f9; padding: 12px; border-radius: 15px; font-size: 0.85rem; font-weight: 600; color: #475569; }
    </style>

<style>
    /* Full screen navy color variable */
    .text-navy { color: #0f172a; }

    /* Animation for the success icon */
    .animate__zoomIn {
        animation: zoomIn 0.5s both;
    }

    @keyframes zoomIn {
        from { opacity: 0; transform: scale3d(0.3, 0.3, 0.3); }
        50% { opacity: 1; }
    }

    /* Make sure standard layout elements don't peek through */
    .position-fixed {
        left: 0 !important;
        top: 0 !important;
        width: 100vw !important;
        height: 100vh !important;
    }
</style>
    <style>
    /* Zoom effect on hover */
    .hero-container {
        position: relative;
        overflow: hidden;
        border-radius: 20px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.1);
    }
    .hero-image {
        transition: transform 0.6s ease;
        object-fit: cover;
    }
    .hero-container:hover .hero-image {
        transform: scale(1.05);
    }

    /* Glassmorphism Card Overlay */
    .glass-overlay {
        position: absolute;
        bottom: 20px;
        left: 20px;
        right: 20px;
        background: rgba(255, 255, 255, 0.15);
        backdrop-filter: blur(10px);
        -webkit-backdrop-filter: blur(10px);
        border: 1px solid rgba(255, 255, 255, 0.2);
        border-radius: 15px;
        padding: 20px;
        color: white;
    }



    /* Highlights the text while typing */
.patient-name {
    transition: color 0.3s ease;
}

/* Optional: Fade out hidden rows nicely */
tr.history-row {
    transition: all 0.2s ease;
}

.nav-link-dark-bg {
    color: rgba(255, 255, 255, 0.7); /* Faded white */
    font-weight: 500;
    padding: 12px 15px;
}

.nav-link-dark-bg:hover {
    color: white;
    background-color: rgba(255, 255, 255, 0.1);
}

.nav-link-dark-bg.active {
    color: white !important;
    background-color: #0d6efd !important; /* Bright blue for visibility */
}
</style>
</head>
<body>

<aside class="sidebar">
    <!-- Profile Box -->
    <div class="sidebar-profile p-4 text-center border-bottom border-secondary border-opacity-10">
        <?php
            $sidebar_photo = (!empty($me['profile_pic']) && file_exists('uploads/' . $me['profile_pic']))
                ? 'uploads/' . $me['profile_pic']
                : 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=0076fe&color=fff';
        ?>
        <img src="<?= htmlspecialchars($sidebar_photo) ?>?v=<?= time() ?>" class="sidebar-img rounded-circle mb-3" style="width: 80px; height: 80px; object-fit: cover; border: 3px solid #0076fe;">
        <h6 class="fw-bold mb-0">Dr. <?= explode(' ', $me['full_name'])[0] ?></h6>
        <span class="badge bg-success rounded-pill px-3 mt-2 small">In-Office</span>
    </div>
<hr class="mx-3 opacity-10 my-3">
    <!-- Navigation -->
    <nav class="nav flex-column mt-3 flex-grow-1 px-2">
        <a href="doctor.php?view=dashboard" class="nav-link <?= $view=='dashboard'?'active':'' ?> mb-1 rounded-3 p-3">
            <i class="fa fa-home me-2"></i> Home        </a>       
        <a href="doctor.php?view=queue" class="nav-link <?= $view=='queue'?'active':'' ?> mb-1 rounded-3 p-3 d-flex align-items-center">
            <i class="fa fa-stethoscope me-2"></i> Clinical Queue 
            <?php if($pending_count > 0): ?>
                <span class="badge bg-danger ms-auto rounded-pill"><?= $pending_count ?></span>
            <?php endif; ?>        </a>

        <a href="doctor.php?view=history" class="nav-link <?= $view=='history'?'active':'' ?> mb-1 rounded-3 p-3">
            <i class="fa fa-history me-2"></i> Treatment Records        </a>
        <a href="doctor.php?view=reports" class="nav-link <?= $view === 'reports' ? 'active' : '' ?> mb-1 rounded-3 p-3">
            <i class="fa fa-megaphone me-2"></i> Reports        </a>
        <a href="doctor.php?view=profile" class="nav-link <?= $view=='profile'?'active':'' ?> mb-1 rounded-3 p-3">
            <i class="fa fa-user-circle me-2"></i> My Profile
        </a>
        <hr class="mx-3 opacity-10 my-3">
        <div class="px-3 pb-5">
            <a href="../main/logout.php" class="nav-link text-danger p-3 rounded-3">
                <i class="fa fa-power-off me-2"></i> Sign Out
            </a>
        </div>
    </nav>
</aside>

<main class="main-wrapper">
    <?php if ($view === 'dashboard'): ?>

        <?php
// Determine time of day
$hour = date('H');
if ($hour < 12) {
    $greeting = "Good Morning, Doctor";
    $bg_img = "https://images.unsplash.com/photo-1527613426441-4da17471b66d?auto=format&fit=crop&w=1200"; // Morning clinic
} elseif ($hour < 18) {
    $greeting = "Good Afternoon, Doctor";
    $bg_img = "https://images.unsplash.com/photo-1519494026892-80bbd2d6fd0d?auto=format&fit=crop&w=1200"; // General hospital
} else {
    $greeting = "Good Evening, Doctor";
    $bg_img = "https://images.unsplash.com/photo-1551076805-e1869033e561?auto=format&fit=crop&w=1200"; // Calm night shift
}
?>
      <div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="fw-bold m-0">Physician Control Panel</h1>
    <span class="badge bg-light text-dark border p-2"><?= date('l, F jS') ?></span>
</div>

<div class="row">
    <!-- Main Hero Image Section -->
    <div class="col-12">
        <div class="hero-container shadow mt-2" style="height: 400px;">
            <!-- Dynamic Background Image -->
            <img src="<?= $bg_img ?>" class="hero-image w-100 h-100" style="filter: brightness(0.7);">

            <!-- Glass Overlay with Greeting and Stats -->
            <div class="glass-overlay">
                <div class="row align-items-center">
                    <div class="col-md-8">
                        <h1 class="fw-bold mb-0"><?= $greeting ?></h1>
                        <p class="mb-0 opacity-75">Welcome back to your workstation. Here is your status for today.</p>
                    </div>
                    <div class="col-md-4 text-md-end mt-3 mt-md-0">
                        <div class="d-inline-block p-3 bg-primary rounded-3 text-center shadow" style="min-width: 150px;">
                            <small class="d-block opacity-75 text-uppercase" style="font-size: 10px;">Awaiting Visit</small>
                            <h2 class="fw-bold mb-0"><?= $pending_count ?></h2>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
  <?php elseif ($view === 'queue'): ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="fw-bold m-0">Live Consultation Queue</h2>
        <span class="badge bg-white text-dark border px-3 py-2 rounded-pill shadow-sm">
            <i class="fa fa-users me-1 text-primary"></i> <?= $pending_count ?> Patients Waiting
        </span>
    </div>

    <?php if (($_GET['msg'] ?? '') === 'followup_set'): ?>
        <div class="alert alert-success border-0 shadow-sm rounded-4">Appointment scheduled and added to the patient's appointment list.</div>
    <?php elseif (($_GET['msg'] ?? '') === 'followup_invalid'): ?>
        <div class="alert alert-warning border-0 shadow-sm rounded-4">Choose a valid patient and a future appointment date and time.</div>
    <?php elseif (($_GET['msg'] ?? '') === 'followup_error'): ?>
        <div class="alert alert-danger border-0 shadow-sm rounded-4">The appointment could not be scheduled. Please try again.</div>
    <?php elseif (($_GET['msg'] ?? '') === 'treatment_save_error'): ?>
        <div class="alert alert-danger border-0 shadow-sm rounded-4">The treatment record could not be saved. Please try again.</div>
    <?php endif; ?>

    <!-- 1. SUCCESS MESSAGE: Displayed after doctor finalizes a visit -->
    <?php if(isset($_GET['msg']) && $_GET['msg'] === 'rx_sent'): ?>
        <div class="alert alert-success border-0 shadow-sm rounded-4 p-3 mb-4 d-flex align-items-center animate__animated animate__fadeIn">
            <div class="bg-white rounded-circle p-2 me-3 shadow-sm">
                <i class="fa fa-check-circle fa-2x text-success"></i>
            </div>
            <div>
                <h6 class="mb-0 fw-bold">Prescription Sent Successfully!</h6>
                <small class="text-secondary">The data has been synced to the Pharmacist workstation.</small>
            </div>
            <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- 2. CLINICAL QUEUE LOGIC -->
    <?php if (mysqli_num_rows($queue) > 0): ?>
        <div class="row g-4">
        <?php while($p = mysqli_fetch_assoc($queue)): 
    $vid = $p['id'];
    $current_apt_id = $p['apt_id'];

    // 1. Fetch latest vitals
    $vitals = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM vitals WHERE patient_id = '$vid' ORDER BY recorded_at DESC LIMIT 1"));

    // 2. Check for completed lab results for THIS specific appointment
    $lab = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lab_requests 
                                                    WHERE appointment_id = '$current_apt_id' 
                                                    AND status = 'Completed' 
                                                    LIMIT 1"));
    
    // NEW LOGIC FLAGS:
    // 1. Returning: Sent to lab AND results are finished.
    $isReturning = ($p['apt_status'] == 'Waiting for Lab' && $lab);
    
    // 2. Locked: Sent to lab BUT status is still 'Pending' (Technician hasn't finished).
    $isLocked = ($p['apt_status'] == 'Waiting for Lab' && !$lab);
?>
            <div class="col-12">
                <!-- Card look changes if results are ready -->
                <div class="card card-room p-4 bg-white shadow-sm border-0 <?= ($isReturning)?'result-ready':'' ?>">
                    <div class="row align-items-center">
                        <!-- Patient Info Section -->
                        <div class="col-md-3">
                            <h5 class="fw-bold mb-1"><?= $p['full_name'] ?></h5>
                            <?php if (!empty($p['emergency_priority'])): ?>
                                <span class="badge bg-danger rounded-pill mb-2">
                                    <i class="fa fa-triangle-exclamation me-1"></i>EMERGENCY PRIORITY
                                </span><br>
                            <?php endif; ?>
                            <?php if($isReturning): ?>
                                <span class="badge bg-success rounded-pill mb-2 animate__animated animate__flash animate__infinite">
                                    <i class="fa fa-flask me-1"></i> LAB RESULTS READY
                                </span>
                            <?php else: ?>
                                <span class="badge bg-info text-white rounded-pill mb-2">1st Visit: Pre-Exam</span>
                            <?php endif; ?>
                            <p class="small text-muted mb-0">Pat-ID: #0<?= $p['id'] ?> | <?= $p['gender'] ?></p>
                        </div>

                        <!-- Vitals & Findings Section -->
                        <div class="col-md-6">
                            <div class="row g-2 mb-2">
                        
Temp: <?= htmlspecialchars($vitals['temp'] ?? '--') ?>°C <br>
BP: <?= htmlspecialchars($vitals['bp'] ?? '--') ?> <br>
Wt: <?= htmlspecialchars($vitals['weight'] ?? '--') ?> kg <br>
Pls: <?= htmlspecialchars($vitals['pulse'] ?? '--') ?> bpm
                            </div>
                            
                            <?php if($isReturning): ?>
                                <div class="mt-2 p-2 bg-success bg-opacity-10 rounded small border border-success border-opacity-25">
                                    <strong class="text-success"><i class="fa fa-microscope me-1"></i>Lab Finding:</strong> 
                                    <?= htmlspecialchars($lab['result_summary']) ?>
                                    <?php if (!empty($lab['result_file'])): ?>
                                        <?php $lab_file = basename($lab['result_file']); ?>
                                        <div class="mt-2">
                                            <a href="uploads/lab_results/<?= rawurlencode($lab_file) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-success">
                                                <i class="fa fa-file-arrow-down me-1"></i> View Lab Attachment
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Actions Section -->
<div class="col-md-3 text-end">
    
    <?php if($isLocked): ?>
        <!-- LOCKED STATE: Doctor cannot click -->
        <button class="btn btn-secondary w-100 rounded-pill mb-2 fw-bold opacity-75" disabled>
            <i class="fa fa-hourglass-half me-2"></i> Pending Lab Result
        </button>
        <div class="text-center">
            <small class="text-danger fw-bold" style="font-size: 10px;">LOCKED: Awaiting Lab Upload</small>
        </div>
    <?php else: ?>
        <!-- ACTIVE STATE: Either Vitals Taken or Lab is Completed -->
        <button class="btn btn-primary w-100 rounded-pill mb-2 fw-bold shadow-sm" 
                onclick='openExamine(<?= json_encode($p) ?>, <?= json_encode($vitals) ?>)'>
            <i class="fa fa-user-md me-2"></i>
            <?= ($isReturning) ? "Finalize & Prescribe" : "Begin Examination" ?>
        </button>
    <?php endif; ?>
    
    <!-- Hide the "Order Lab" button if the patient is already at the lab or returning -->
    <?php if($p['apt_status'] === 'Vitals Taken'): ?>
        <button class="btn btn-outline-primary w-100 rounded-pill mb-2 small" 
                onclick='openLab(<?= $p['id'] ?>, <?= $p['apt_id'] ?>)'>
            <i class="fa fa-flask me-1"></i> Order Lab Test
        </button>
    <?php endif; ?>
    
    <button class="btn btn-warning w-100 rounded-pill small fw-bold text-dark" 
            onclick='openFollowUp(<?= $p['id'] ?>, "<?= $p['full_name'] ?>")'>
        <i class="fa fa-calendar-plus me-1"></i> Schedule Appointment
    </button>
</div>
                    </div>
                </div>
            </div>
            <?php endwhile; ?>
        </div>

    <?php else: ?>
        <!-- EMPTY STATE: Displays when the queue is clear -->
        <div class="d-flex flex-column justify-content-center align-items-center text-center" style="min-height: 60vh;">
            <div class="display-1 text-muted mb-4 opacity-25">
                <i class="fa fa-user-slash"></i>
            </div>
            <h2 class="fw-bold text-secondary">All caught up!</h2>
            <p class="text-muted">There are currently no patients waiting for clinical consultation.</p>
            <a href="doctor.php?view=queue" class="btn btn-primary rounded-pill px-5 mt-3 shadow">
                <i class="fa fa-sync me-2"></i>Refresh Queue
            </a>
        </div>
    <?php endif; ?>

<?php elseif ($view === 'success'): ?>
    <!-- FULL SCREEN SUCCESS OVERLAY -->
    <div class="position-fixed top-0 start-0 w-100 h-100 bg-white d-flex align-items-center justify-content-center" style="z-index: 9999;">
        <div class="text-center animate__animated animate__zoomIn">
            <!-- Animated Icon -->
            <div class="mb-4">
                <div class="success-checkmark">
                    <div class="check-icon">
                        <span class="icon-line line-tip"></span>
                        <span class="icon-line line-long"></span>
                        <div class="icon-circle"></div>
                        <div class="icon-fix"></div>
                    </div>
                </div>
                <i class="fa fa-check-circle text-success" style="font-size: 100px;"></i>
            </div>

            <h1 class="fw-bold text-navy mb-2">Prescription Sent!</h1>
            <p class="text-muted fs-5 mb-4">The pharmacist has received the order for processing.<br>The patient record has been moved to history.</p>
            
            <div class="d-flex gap-3 justify-content-center">
                <a href="doctor.php?view=queue" class="btn btn-primary rounded-pill px-5 py-3 fw-bold shadow">
                    <i class="fa fa-users me-2"></i> Return to Queue
                </a>
                <a href="doctor.php?view=dashboard" class="btn btn-light rounded-pill px-5 py-3 fw-bold border">
                    <i class="fa fa-home me-2"></i> Dashboard
                </a>
            </div>
        </div>
    </div>

    <!-- Optional: Auto-redirect back to queue after 5 seconds -->
    <script>
        setTimeout(function(){
            window.location.href = "doctor.php?view=queue";
        }, 5000);
    </script>




    <?php elseif ($view === 'history'): ?>
    <div class="card card-room p-4 shadow-sm border-0 
    <?= ($isReturning) ? 'result-ready' : '' ?> 
    <?= ($isLocked) ? 'bg-light border-start border-warning' : 'bg-white' ?>" 
    style="<?= ($isLocked) ? 'opacity: 0.8;' : '' ?>">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h4 class="fw-bold m-0 text-navy"><i class="fa fa-archive me-2 text-primary"></i>Patient Medical Archives</h4>
                <p class="text-muted small mb-0">Saved diagnoses, medication orders, and advice for your patients.</p>
            </div>
            
            <div class="input-group" style="width: 350px;">
                <span class="input-group-text bg-white border-end-0 rounded-start-pill"><i class="fa fa-search text-muted"></i></span>
                <input type="text" id="patientSearch" class="form-control border-start-0 rounded-end-pill" placeholder="Search patient name..." onkeyup="filterHistory()">
            </div>
        </div>

        <?php 
        $grouped = [];
        while($h = mysqli_fetch_assoc($all_history)) {
            $grouped[$h['full_name']][] = $h;
        }
        ?>

        <div class="accordion accordion-flush" id="historyAccordion">
            <?php 
            $i = 0;
            foreach($grouped as $patientName => $visits): 
                $i++;
                $patientId = "pat_" . $i;
            ?>
            <div class="accordion-item border rounded-4 mb-3 overflow-hidden patient-group" data-name="<?= strtolower($patientName) ?>">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed bg-white py-3" type="button" data-bs-toggle="collapse" data-bs-target="#<?= $patientId ?>">
                        <div class="d-flex justify-content-between w-100 align-items-center pe-3">
                            <div>
                                <i class="fa fa-user-md me-2 text-primary"></i>
                                <span class="fw-bold text-dark fs-5"><?= htmlspecialchars($patientName) ?></span>
                                <?php if (!empty($visits[0]['emergency_priority'])): ?>
                                    <span class="badge bg-danger rounded-pill ms-2">EMERGENCY PRIORITY</span>
                                <?php endif; ?>
                            </div>
                            <span class="badge bg-primary rounded-pill"><?= count($visits) ?> Record(s)</span>
                        </div>
                    </button>
                </h2>
                
                <div id="<?= $patientId ?>" class="accordion-collapse collapse" data-bs-parent="#historyAccordion">
                    <div class="accordion-body bg-light p-0">
                        <table class="table table-hover align-middle mb-0 bg-white">
                            <thead class="table-light small text-uppercase">
                                <tr>
                                    <th class="ps-4">Date</th>
                                    <th>Diagnosis</th>
                                    <th>Prescription Summary</th>
                                    <th class="text-end pe-4">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($visits as $visit): ?>
                                <tr id="row_<?= $visit['id'] ?>">
                                    <td class="ps-4">
                                        <div class="fw-bold"><?= date('d M, Y', strtotime($visit['created_at'])) ?></div>
                                    </td>
                                    <td>
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2"><?= htmlspecialchars($visit['diagnosis']) ?></span>
                                    </td>
                                    <td>
                                        <div class="text-truncate" style="max-width: 250px;">
                                            <i class="fa fa-pills text-muted me-1"></i> <?= htmlspecialchars($visit['prescription']) ?>
                                        </div>
                                    </td>
                                    <td class="text-end pe-4">
                                        <!-- View Button: Pass all data to Javascript -->
                                        <button class="btn btn-sm btn-primary rounded-pill px-3 me-2" 
                                                onclick="viewPrescription(<?= htmlspecialchars(json_encode($visit)) ?>)">
                                            <i class="fa fa-eye me-1"></i> View Prescription
                                        </button>
                                        <button class="btn btn-sm btn-outline-danger border-0 rounded-circle" onclick="hideRecord(<?= $visit['id'] ?>)">
                                            <i class="fa fa-eye-slash"></i>
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- MODAL TO DISPLAY FULL PRESCRIPTION -->
    <div class="modal fade" id="historyViewModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4">
                <div class="modal-header border-0 bg-light rounded-top-4 p-4">
                    <h5 class="fw-bold mb-0 text-navy"><i class="fa fa-file-medical me-2"></i>Prescription Record</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4" id="presc_pad">
                    <div class="text-center mb-4 border-bottom pb-3">
                        <h4 class="fw-bold text-uppercase mb-0">Medical Center</h4>
                        <p class="small text-muted mb-0">Treatment Date: <span id="view_date" class="fw-bold text-dark"></span></p>
                    </div>
                    
                    <div class="mb-3">
                        <label class="small text-muted fw-bold text-uppercase">Patient Name:</label>
                        <div id="view_patient" class="fw-bold border-bottom pb-1"></div>
                    </div>

                    <div class="mb-3">
                        <label class="small text-muted fw-bold text-uppercase">Diagnosis:</label>
                        <div id="view_diagnosis" class="p-2 bg-light rounded text-danger fw-bold"></div>
                    </div>

                    <div class="mb-4">
                        <label class="small text-muted fw-bold text-uppercase">Prescription / Medication:</label>
                        <div id="view_meds" class="p-3 border rounded bg-white" style="white-space: pre-line; min-height: 100px;"></div>
                    </div>

                    <div class="mb-2">
                        <label class="small text-muted fw-bold text-uppercase">Doctor's Advice:</label>
                        <div id="view_advice" class="small italic text-secondary"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

<script>
// Function to show the modal with detailed prescription
function viewPrescription(data) {
    document.getElementById('view_date').innerText = new Date(data.created_at).toLocaleDateString('en-GB', { day:'numeric', month:'short', year:'numeric' });
    document.getElementById('view_patient').innerText = data.full_name;
    document.getElementById('view_diagnosis').innerText = data.diagnosis;
    document.getElementById('view_meds').innerText = data.prescription;
    document.getElementById('view_advice').innerText = data.advice || 'No specific advice recorded.';
    
    // Show Modal
    const myModal = new bootstrap.Modal(document.getElementById('historyViewModal'));
    myModal.show();
}

// Function to print the content inside the prescription pad
function printHistoryPrescription() {
    const printContent = document.getElementById('presc_pad').innerHTML;
    const originalContent = document.body.innerHTML;
    document.body.innerHTML = printContent;
    window.print();
    document.body.innerHTML = originalContent;
    window.location.reload(); // Reload to restore events
}

function filterHistory() {
    let input = document.getElementById('patientSearch').value.toLowerCase();
    let groups = document.getElementsByClassName('patient-group');
    for (let i = 0; i < groups.length; i++) {
        let name = groups[i].getAttribute('data-name');
        groups[i].style.display = name.includes(input) ? "" : "none";
    }
}
</script>

<style>
    .text-navy { color: #0f172a; }
    .accordion-button:not(.collapsed) { background-color: #f8fafc; color: #0076fe; box-shadow: none; }
    .italic { font-style: italic; }
</style>

<?php elseif ($view === 'reports'): ?>
<?= staff_report_status_alert($_GET['msg'] ?? '') ?>
<div class="row">
    <!-- LEFT SIDE: Compose Report -->
    <div class="col-md-5">
        <div class="card border-0 shadow-sm p-4 rounded-4">
            <h4 class="fw-bold mb-4">Compose Report</h4>
            
            <form method="POST" enctype="multipart/form-data">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-secondary">REPORT TITLE</label>
                    <input type="text" name="report_title" class="form-control" placeholder="Brief subject of the report" required>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold text-secondary">DETAILED MESSAGE</label>
                    <textarea name="message" class="form-control" rows="6" placeholder="Describe the issue or update for the admin..."></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold text-secondary">ATTACH FILES</label>
                    <input type="file" name="report_files[]" class="form-control" multiple
                        accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp">
                    <small class="form-text text-muted">Up to 10 PDF, Word, Excel, or image files, 10 MB each.</small>
                </div>

                <button type="submit" name="submit_staff_report" class="btn btn-primary w-100 py-2 fw-bold shadow-sm">
                    <i class="bi bi-send-fill me-2"></i> Send to Admin
                </button>
            </form>
        </div>
    </div>

    <!-- RIGHT SIDE: Report History -->
    <div class="col-md-7">
        <div class="card border-0 shadow-sm p-4 rounded-4" style="background: #f8f9fa;">
            <h4 class="fw-bold mb-4">Your Report History</h4>
            
            <div class="report-list" style="max-height: 600px; overflow-y: auto; padding-right: 10px;">
                <?php if(mysqli_num_rows($my_reports) > 0): ?>
                    <?php while($r = mysqli_fetch_assoc($my_reports)): ?>
                        <?php 
                            $report_id = $r['id'];
                            $status = strtolower($r['status']);
                            $is_resolved = ($status == 'resolved');
                            $badge_class = $is_resolved ? 'bg-success' : 'bg-warning text-dark';
                            $admin_reply = $r['admin_response'] ?? ''; 
                        ?>
                        
                        <!-- Report Item Card -->
                        <div class="card border-0 shadow-sm mb-3 rounded-4 overflow-hidden">
                            <div class="card-header bg-white border-0 p-3" 
                                 style="cursor: pointer;" 
                                 data-bs-toggle="collapse" 
                                 data-bs-target="#myReport_<?= $report_id ?>">
                                
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <span class="badge rounded-pill <?= $badge_class ?> mb-1" style="font-size: 0.7rem;">
                                            <?= strtoupper($status) ?>
                                        </span>
                                        <h6 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($r['report_title']) ?></h6>
                                        <small class="text-muted" style="font-size: 0.7rem;"><?= date('d M, Y', strtotime($r['created_at'])) ?></small>
                                    </div>
                                    <i class="bi bi-chevron-down text-muted"></i>
                                </div>
                            </div>

                            <div class="collapse" id="myReport_<?= $report_id ?>">
                                <div class="card-body p-3 pt-0 border-top-0">
                                    <hr class="mt-0 opacity-10">
                                    
                                    <div class="mb-3">
                                        <label class="text-uppercase fw-bold text-muted" style="font-size: 0.65rem;">My Message:</label>
                                        <p class="small text-secondary mb-0"><?= staff_report_message_html($r['message']) ?></p>
                                    </div>
                                    <?php [, $report_attachments] = split_staff_report_attachments($r['message']); ?>
                                    <?= staff_report_attachments_html($r['id'], $report_attachments) ?>

                                    <!-- ADMIN RESPONSE BOX -->
                                    <?php if (!empty($admin_reply)): ?>
                                        <div class="p-3 rounded-3 mb-3" style="background-color: #e7f3ff; border-left: 4px solid #0d6efd;">
                                            <div class="d-flex align-items-center mb-1">
                                                <i class="bi bi-reply-fill text-primary me-2"></i>
                                                <strong class="text-primary small">Admin Feedback:</strong>
                                            </div>
                                            <p class="small mb-0 text-dark fw-medium">
                                                "<?= nl2br(htmlspecialchars($admin_reply)) ?>"
                                            </p>
                                        </div>
                                    <?php else: ?>
                                        <div class="py-2 border-top">
                                            <small class="text-muted fst-italic">
                                                <i class="bi bi-hourglass-split me-1"></i> Awaiting admin review...
                                            </small>
                                        </div>
                                    <?php endif; ?>

                                    <!-- DELETE ACTION -->
                                    <div class="d-flex justify-content-end border-top pt-2 mt-2">
                                        <form method="POST" onsubmit="return confirm('Are you sure you want to delete this report history?');">
                                            <input type="hidden" name="report_id" value="<?= $report_id ?>">
                                            <button type="submit" name="delete_report" class="btn btn-link text-danger p-0 small text-decoration-none">
                                                <i class="bi bi-trash3 me-1"></i> Delete Report
                                            </button>
                                        </form>
                                    </div>

                                </div>
                            </div>
                        </div>

                    <?php endwhile; ?>
                <?php else: ?>
                    <div class="text-center py-5">
                        <img src="https://cdn-icons-png.flaticon.com/512/7486/7486744.png" style="width: 80px; opacity: 0.3;" class="mb-3">
                        <p class="text-muted">You haven't submitted any reports yet.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>


<?php elseif ($view === 'profile'): ?>
    <?php
        $doctor_photo = (!empty($me['profile_pic']) && file_exists('uploads/' . $me['profile_pic']))
            ? 'uploads/' . $me['profile_pic']
            : 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=0076fe&color=fff&size=256';
        $profile_message = $_GET['msg'] ?? '';
    ?>
    <div class="doctor-profile-hero mb-4">
        <div class="card-body d-flex align-items-center position-relative p-4 p-lg-5">
            <div style="z-index: 2;">
                <span class="doctor-profile-eyebrow"><i class="fa fa-stethoscope me-2"></i>PHYSICIAN ACCOUNT CENTER</span>
                <h1 class="fw-bold mb-2">Your clinical profile</h1>
                <p class="opacity-75 mb-0">Manage your identity, specialization, preferences, and security.</p>
            </div>
            <i class="fa fa-user-doctor doctor-profile-mark"></i>
        </div>
    </div>

    <!-- Messages -->
    <?php if($profile_message): ?>
        <div class="alert <?= in_array($profile_message, ['pass_error', 'pass_short'], true) ? 'alert-danger' : 'alert-success' ?> border-0 shadow-sm rounded-4 mb-4 d-flex align-items-center">
            <i class="fa <?= in_array($profile_message, ['pass_error', 'pass_short'], true) ? 'fa-circle-exclamation' : 'fa-circle-check' ?> me-3"></i>
            <div>
                <?php
                    if($profile_message == 'updated') echo 'Clinical profile details updated successfully.';
                    if($profile_message == 'pass_success') echo 'Security password changed successfully.';
                    if($profile_message == 'pass_error') echo 'Verification failed: incorrect current password.';
                    if($profile_message == 'pass_short') echo 'New password must contain at least 6 characters.';
                ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-xl-4">
        <div class="doctor-summary-card h-100">
        <div class="position-relative d-inline-block mx-auto mb-3">
    <?php 
        // 1. Define the path
        $pic_filename = $me['profile_pic'];
        $pic_path = 'uploads/' . $pic_filename;

        // 2. Check if filename exists in DB AND file exists in folder
        if (!empty($pic_filename) && file_exists($pic_path)) {
            $display_pic = $pic_path;
        } else {
            // Fallback to initials if no image is found
            $display_pic = 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=0d6efd&color=fff';
        }
    ?>
    <img src="<?= htmlspecialchars($doctor_photo) ?>?v=<?= time() ?>" 
         class="doctor-profile-avatar" 
         style="width: 130px; height: 130px; object-fit: cover;">
</div>
        <h3 class="fw-bold mb-1"><?= htmlspecialchars($me['full_name']) ?></h3>
        <p class="text-muted mb-3"><?= htmlspecialchars($me['email'] ?? 'No email configured') ?></p>
        <span class="doctor-role-pill"><i class="fa fa-user-doctor me-2"></i><?= htmlspecialchars($me['role']) ?></span>
        <div class="doctor-summary-meta mt-4">
            <div><span>Department</span><strong><?= htmlspecialchars($me['department'] ?: 'Not set') ?></strong></div>
            <div><span>Workspace</span><strong>MediCare CMS</strong></div>
            <div><span>Access status</span><strong class="text-success">Verified</strong></div>
        </div>
        </div>
        </div>

        <!-- Right Column: Settings Tabs -->
        <div class="col-xl-8">
            <div class="doctor-settings-card h-100">
                <ul class="nav nav-tabs nav-tabs-custom mb-4 border-bottom-0 bg-light p-1 rounded-3" id="doctorTabs">
                    <li class="nav-item flex-fill">
                        <button class="nav-link active w-100 border-0 fw-bold py-2 rounded-3" data-bs-toggle="tab" data-bs-target="#tab-details">Details</button>
                    </li>
                    <li class="nav-item flex-fill">
                        <button class="nav-link w-100 border-0 fw-bold py-2 rounded-3" data-bs-toggle="tab" data-bs-target="#tab-security">Security</button>
                    </li>
                    <li class="nav-item flex-fill">
                        <button class="nav-link w-100 border-0 fw-bold py-2 rounded-3" data-bs-toggle="tab" data-bs-target="#tab-prefs">Preferences</button>
                    </li>
                </ul>

                <div class="tab-content">
                   <!-- Tab 1: Clinical Details -->
<div class="tab-pane fade show active" id="tab-details">
    <!-- IMPORTANT: enctype="multipart/form-data" added below -->
    <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" value="update_doctor_profile">
        
        <div class="row g-3">
            <!-- PROFILE IMAGE UPLOAD FIELD -->
            <div class="col-12 mb-3">
                <label class="small fw-bold text-muted mb-1 d-block">Update Profile Photo</label>
                <div class="d-flex align-items-center gap-3">
                    <img src="<?= !empty($me['profile_pic']) ? 'uploads/'.$me['profile_pic'] : 'https://ui-avatars.com/api/?name='.urlencode($me['full_name']) ?>" 
                         class="rounded-circle border" style="width: 60px; height: 60px; object-fit: cover;">
                            <input type="file" name="profile_image" class="form-control form-control-sm modern-doctor-input" accept=".jpg,.jpeg,.png,.webp">
                </div>
                <small class="text-muted">Allowed: JPG, PNG, WEBP</small>
            </div>

            <div class="col-md-6">
                <label class="small fw-bold text-muted mb-1">Professional Name</label>
                <input type="text" name="full_name" class="form-control rounded-3" value="<?= htmlspecialchars($me['full_name']) ?>" required>
            </div>
            <div class="col-md-6">
                <label class="small fw-bold text-muted mb-1">Email Address</label>
                <input type="email" name="email" class="form-control rounded-3" value="<?= htmlspecialchars($me['email']) ?>" required>
            </div>
            <div class="col-12">
                <label class="small fw-bold text-muted mb-1">Department</label>
                <input type="text" class="form-control rounded-3 bg-light"
                       value="<?= htmlspecialchars($me['department'] ?: 'Not set') ?>" readonly>
                <small class="text-muted">Department can only be changed by an administrator.</small>
            </div>
        </div>
        <button type="submit" class="btn btn-primary rounded-pill px-4 mt-4 fw-bold shadow-sm">Save All Changes</button>
    </form>
</div>

                    <!-- Tab 2: Security -->
                    <div class="tab-pane fade" id="tab-security">
                        <form method="POST">
                            <input type="hidden" name="action" value="change_password">
                            <div class="mb-3">
                                <label class="small fw-bold text-muted mb-1">Verify Current Password</label>
                                <input type="password" name="current_pass" class="form-control rounded-3 modern-doctor-input" required>
                            </div>
                            <div class="mb-4">
                                <label class="small fw-bold text-muted mb-1">New Secure Password</label>
                                <input type="password" name="new_pass" class="form-control rounded-3 modern-doctor-input" required minlength="6">
                                <small class="text-muted">Min. 6 characters recommended.</small>
                            </div>
                            <button type="submit" class="btn btn-dark rounded-pill px-4 fw-bold">Update Security Key</button>
                        </form>
                    </div>

                    <!-- Tab 3: System Preferences -->
                    <div class="tab-pane fade" id="tab-prefs">
                        <div class="list-group list-group-flush">
                            <div class="list-group-item d-flex justify-content-between align-items-center border-0 px-0 mb-3">
                                <div>
                                    <div class="fw-bold text-dark">Appointment Alerts</div>
                                    <small class="text-muted">Notify me when a patient enters the queue.</small>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" checked>
                                </div>
                            </div>
                            <div class="list-group-item d-flex justify-content-between align-items-center border-0 px-0">
                                <div>
                                    <div class="fw-bold text-dark">Lab Results Notification</div>
                                    <small class="text-muted">Receive alerts for completed lab requests.</small>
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
    .doctor-profile-hero { background: linear-gradient(120deg, #0f172a, #0076fe); color: white; border-radius: 24px; overflow: hidden; min-height: 190px; box-shadow: 0 18px 35px rgba(0,118,254,.16); }
    .doctor-profile-eyebrow { font-size:.72rem; letter-spacing:1.5px; font-weight:800; opacity:.8; }
    .doctor-profile-mark { position:absolute; right:30px; bottom:-25px; font-size:10rem; opacity:.13; }
    .doctor-summary-card, .doctor-settings-card { background:#fff; border:1px solid #e2e8f0; border-radius:24px; box-shadow:0 12px 30px rgba(15,23,42,.06); }
    .doctor-summary-card { padding:32px 24px; text-align:center; background:linear-gradient(180deg,#eff6ff,#fff 45%); }
    .doctor-profile-avatar { display:block; margin:18px auto 18px; border-radius:50%; border:5px solid white; box-shadow:0 8px 24px rgba(0,118,254,.22); }
    .doctor-role-pill { display:inline-block; color:#0757b8; background:#dbeafe; border-radius:999px; padding:8px 14px; font-size:.78rem; font-weight:700; }
    .doctor-summary-meta { text-align:left; }
    .doctor-summary-meta div { display:flex; justify-content:space-between; gap:16px; border-bottom:1px solid #e2e8f0; padding:12px 0; font-size:.82rem; }
    .doctor-summary-meta div:last-child { border-bottom:0; }
    .doctor-summary-meta span { color:#94a3b8; }
    .doctor-settings-card { padding:24px; }
    .modern-doctor-input { border-color:#dbe4ef; background:#f8fafc; }
    .modern-doctor-input:focus { border-color:#0076fe; box-shadow:0 0 0 4px rgba(0,118,254,.12); background:#fff; }
    .nav-tabs-custom .nav-link.active { background:#0076fe !important; color:white !important; box-shadow:0 5px 12px rgba(0,118,254,.18); }
    @media (max-width:575px) { .doctor-profile-mark { display:none; } .doctor-settings-card { padding:16px; } }
</style>
<?php elseif ($view === 'success'): ?>
    <style>
        .full-screen-success {
            position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
            background: #ffffff; z-index: 9999; display: flex;
            align-items: center; justify-content: center; text-align: center;
        }
        .success-circle {
            width: 120px; height: 120px; background: #10b981;
            border-radius: 50%; display: flex; align-items: center;
            justify-content: center; margin: 0 auto 25px;
            box-shadow: 0 10px 20px rgba(16, 185, 129, 0.2);
            animation: scaleIn 0.5s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes scaleIn { from { transform: scale(0); } to { transform: scale(1); } }
    </style>

    <div class="full-screen-success">
        <div>
            <div class="success-circle">
                <i class="fa fa-check text-white" style="font-size: 60px;"></i>
            </div>
            <h1 class="fw-bold text-dark mb-2">Prescription Sent Successfully!</h1>
            <p class="text-muted fs-5 mb-5">The Pharmacist has received the orders for the patient.<br>Record archived in patient history.</p>
            
            <div class="d-flex gap-3 justify-content-center">
                <a href="doctor.php?view=queue" class="btn btn-primary rounded-pill px-5 py-3 fw-bold shadow">
                    <i class="fa fa-stethoscope me-2"></i> Next Patient
                </a>
                <a href="doctor.php?view=dashboard" class="btn btn-outline-secondary rounded-pill px-5 py-3 fw-bold">
                    Go to Dashboard
                </a>
            </div>
        </div>
    </div>
    
    <script>
        // Auto-redirect back to queue after 6 seconds if doctor doesn't click
        setTimeout(() => { window.location.href = "doctor.php?view=queue"; }, 6000);
    </script>

    <?php endif; ?>
</main>

<!-- EXAMINATION MODAL -->
<div class="modal fade" id="exModal" tabindex="-1">
    <div class="modal-dialog modal-xl"> <!-- Changed to modal-xl for more space for the table -->
        <form class="modal-content border-0 rounded-4 shadow-lg" method="POST">
            <input type="hidden" name="action" value="finalize_visit">
            <input type="hidden" name="patient_id" id="f_pid">
            <input type="hidden" name="appointment_id" id="f_aid">
            
            <div class="modal-header bg-dark text-white p-4">
                <h5 class="fw-bold mb-0"><i class="fa fa-file-prescription me-2"></i>Official Prescription Form: <span id="f_pname" class="text-info"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            
            <div class="modal-body p-4 bg-light">
                <!-- 1. Diagnosis Section -->
                <div class="card border-0 shadow-sm rounded-3 mb-4">
                    <div class="card-body">
                        <label class="small fw-bold text-primary mb-2 text-uppercase">Diagnosis / Medical Condition</label>
                        <textarea name="diagnosis" class="form-control border-0 bg-light" rows="2" placeholder="Describe the medical condition here..." required></textarea>
                    </div>
                </div>

                <!-- 2. Structured Prescription Table -->
                <div class="card border-0 shadow-sm rounded-3 mb-4">
                    <div class="card-header bg-white border-0 pt-3">
                        <label class="small fw-bold text-primary text-uppercase">Medicine Details</label>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-bordered align-middle" id="prescriptionTable">
                                <thead class="table-dark small">
                                    <tr>
                                        <th style="width: 25%;">Medicine Name</th>
                                        <th>Strength</th>
                                        <th>Dosage</th>
                                        <th>Frequency</th>
                                        <th>Route</th>
                                        <th>Duration</th>
                                        <th>Qty</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <!-- Row 1 -->
                                    <tr>
                                        <td><input type="text" name="med_name[]" class="form-control form-control-sm border-0 shadow-none" placeholder="e.g. Amoxicillin" required></td>
                                        <td><input type="text" name="med_strength[]" class="form-control form-control-sm border-0 shadow-none" placeholder="500mg"></td>
                                        <td><input type="text" name="med_dosage[]" class="form-control form-control-sm border-0 shadow-none" placeholder="1 Tab"></td>
                                        <td><input type="text" name="med_freq[]" class="form-control form-control-sm border-0 shadow-none" placeholder="Twice daily"></td>
                                        <td><input type="text" name="med_route[]" class="form-control form-control-sm border-0 shadow-none" placeholder="Oral"></td>
                                        <td><input type="text" name="med_duration[]" class="form-control form-control-sm border-0 shadow-none" placeholder="5 days"></td>
                                        <td><input type="text" name="med_qty[]" class="form-control form-control-sm border-0 shadow-none" placeholder="10"></td>
                                    </tr>
                                    <!-- Row 2 -->
                                    <tr>
                                        <td><input type="text" name="med_name[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_strength[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_dosage[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_freq[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_route[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_duration[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_qty[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                    </tr>
                                    <!-- Row 3 -->
                                    <tr>
                                        <td><input type="text" name="med_name[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_strength[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_dosage[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_freq[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_route[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_duration[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                        <td><input type="text" name="med_qty[]" class="form-control form-control-sm border-0 shadow-none"></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- 3. Special Instructions & Advice Section -->
                <div class="row">
                    <div class="col-md-6">
                        <div class="card border-0 shadow-sm rounded-3">
                            <div class="card-body">
                                <label class="small fw-bold text-primary mb-2 text-uppercase">Special Instructions</label>
                                <textarea name="special_instructions" class="form-control border-0 bg-light" rows="3" placeholder="Take after meals, avoid alcohol, etc..."></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card border-0 shadow-sm rounded-3">
                            <div class="card-body">
                                <label class="small fw-bold text-primary mb-2 text-uppercase">Patient Advice / Lifestyle</label>
                                <textarea name="advice" class="form-control border-0 bg-light" rows="3" placeholder="Rest, drink plenty of water..."></textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-footer border-0 p-4 bg-white">
                <button type="submit" class="btn btn-primary w-100 rounded-pill py-3 fw-bold shadow-lg">
                    <i class="fa fa-paper-plane me-2"></i> Finalize Prescription & Send to Pharmacist
                </button>

                <div class="modal-footer border-0 p-4 bg-white d-flex gap-2">
    <!-- Secondary Print Button -->
    <button type="button" class="btn btn-outline-dark rounded-pill py-3 px-4 fw-bold shadow-sm" onclick="printPrescription()">
        <i class="fa fa-print me-2"></i> Print Preview
    </button>
    
</div>
            </div>
        </form>
    </div>
</div>


<div id="printablePrescription" class="d-none d-print-block p-5" style="font-family: 'Times New Roman', serif; color: black;">
    <div class="text-center mb-4">
        <h2 class="fw-bold mb-0">MEDICARE CMS</h2>
        <p class="mb-0">, Debre Tabor, Ethiopia</p>
        <p>Phone: +251 943 284 967</p>
        <hr style="border: 2px solid black;">
        <h4 class="fw-bold text-uppercase mt-2">Medical Prescription</h4>
    </div>

    <div class="row mb-4">
        <div class="col-6"><strong>Patient Name:</strong> <span id="p_name"></span></div>
        <div class="col-6"><strong>Date:</strong> <?= date('d / m / Y') ?></div>
    </div>

    <div class="mb-4">
        <h6 class="fw-bold border-bottom pb-1">DIAGNOSIS</h6>
        <p id="p_diagnosis" style="min-height: 50px;"></p>
    </div>

    <table class="table table-bordered border-dark text-center">
        <thead>
            <tr>
                <th>No.</th>
                <th>Medicine Name</th>
                <th>Strength</th>
                <th>Dosage</th>
                <th>Frequency</th>
                <th>Duration</th>
                <th>Qty</th>
            </tr>
        </thead>
        <tbody id="p_meds">
            <!-- Filled by JS -->
        </tbody>
    </table>

    <div class="mt-4">
        <h6 class="fw-bold border-bottom pb-1">SPECIAL INSTRUCTIONS / ADVICE</h6>
        <p id="p_advice" style="min-height: 80px;"></p>
    </div>

    <div class="mt-5 pt-5 row">
        <div class="col-7"></div>
        <div class="col-5 text-center">
            <hr class="border-dark mb-1">
            <p class="fw-bold mb-0">Doctor's Signature</p>
            <p class="small">Dr. <?= $me['full_name'] ?></p>
        </div>
    </div>
</div>



<!-- LAB REQUEST MODAL -->
<div class="modal fade" id="labModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 rounded-4 shadow-lg" method="POST">
            <input type="hidden" name="action" value="send_to_lab">
            <input type="hidden" name="patient_id" id="l_pid">
            <input type="hidden" name="appointment_id" id="l_aid">
            
            <div class="modal-header bg-primary text-white p-4">
                <h5 class="fw-bold mb-0"><i class="fa fa-microscope me-2"></i>Order Lab Test</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="small fw-bold text-muted mb-2 text-uppercase">Specify Test(s) Required</label>
                    <!-- Changed from SELECT to TEXTAREA so doctor can write anything -->
                    <textarea 
                        name="test_name" 
                        class="form-control bg-light border-0" 
                        rows="4" 
                        placeholder="Write specific tests here (e.g. CBC, Lipid Profile, Blood Grouping...)" 
                        required
                    ></textarea>
                </div>
                <p class="small text-muted mb-0">
                    <i class="fa fa-info-circle me-1"></i> This request will appear immediately on the laboratory technician's worklist.
                </p>
            </div>
            
            <div class="modal-footer border-0 p-4 pt-0">
                <button type="submit" class="btn btn-primary w-100 rounded-pill py-2 fw-bold shadow">
                    <i class="fa fa-paper-plane me-2"></i> Send Request to Lab
                </button>
            </div>
        </form>
    </div>
</div>

<!-- FOLLOW-UP MODAL -->
<div class="modal fade" id="followupModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content border-0 rounded-4 shadow-lg" method="POST">
            <input type="hidden" name="action" value="order_followup">
            <input type="hidden" name="patient_id" id="fup_pid">
            <div class="modal-header bg-warning text-dark p-4">
                <h5 class="fw-bold mb-0">Schedule Appointment: <span id="fup_pname"></span></h5>
            </div>
            <div class="modal-body p-4">
                <label class="small fw-bold text-muted mb-2">Appointment Date &amp; Time</label>
                <input type="datetime-local" name="followup_date" id="followup_date"
                    class="form-control bg-light py-3 border-0" required>
            </div>
            <div class="modal-footer border-0 p-4">
                <button type="submit" class="btn btn-dark w-100 rounded-pill py-3 fw-bold">Schedule Appointment</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const exModal = new bootstrap.Modal(document.getElementById('exModal'));
    function openExamine(p, vitals) {
        document.getElementById('f_pid').value = p.id;
        document.getElementById('f_aid').value = p.apt_id;
        document.getElementById('f_pname').innerText = p.full_name;
        exModal.show();
    }

    const lModal = new bootstrap.Modal(document.getElementById('labModal'));
    function openLab(pid, aid) {
        document.getElementById('l_pid').value = pid;
        document.getElementById('l_aid').value = aid;
        lModal.show();
    }

    const fModal = new bootstrap.Modal(document.getElementById('followupModal'));
    function openFollowUp(pid, name) {
        document.getElementById('fup_pid').value = pid;
        document.getElementById('fup_pname').innerText = name;
        const minimum = new Date(Date.now() + 60000);
        minimum.setSeconds(0, 0);
        const localMinimum = new Date(minimum.getTime() - minimum.getTimezoneOffset() * 60000)
            .toISOString().slice(0, 16);
        document.getElementById('followup_date').min = localMinimum;
        fModal.show();
    }
</script>

<script>
document.getElementById('patientSearch').addEventListener('keyup', function() {
    // 1. Get the text typed into the search box and convert to lowercase
    let filter = this.value.toLowerCase();
    
    // 2. Get all the table rows in the history table
    let rows = document.querySelectorAll('#historyTable tbody tr');

    rows.forEach(row => {
        // 3. Find the Patient Name cell (the second <td>)
        let nameCell = row.querySelector('.patient-name');
        
        if (nameCell) {
            let nameText = nameCell.textContent || nameCell.innerText;
            
            // 4. If the name contains the search text, show the row; otherwise, hide it
            if (nameText.toLowerCase().indexOf(filter) > -1) {
                row.style.display = "";
            } else {
                row.style.display = "none";
            }
        }
    });
});
</script>




<script>
// --- PART 1: Run this as soon as the page loads ---
document.addEventListener("DOMContentLoaded", function() {
    applyHiddenRecords();
});

// --- PART 2: Hide a record and save to Browser Memory ---
function hideRecord(id) {
    if (confirm("Hide this record? It will stay hidden even if you refresh.")) {
        // Get the list of already hidden IDs from memory
        let hiddenList = JSON.parse(localStorage.getItem('doctor_hidden_rows')) || [];
        
        // Add the new ID to the list
        if (!hiddenList.includes(id)) {
            hiddenList.push(id);
        }
        
        // Save the updated list back to memory
        localStorage.setItem('doctor_hidden_rows', JSON.stringify(hiddenList));
        
        // Refresh the table view
        applyHiddenRecords();
    }
}

// --- PART 3: Apply the memory to the table rows ---
function applyHiddenRecords() {
    let hiddenList = JSON.parse(localStorage.getItem('doctor_hidden_rows')) || [];
    let rows = document.querySelectorAll('.history-row');
    
    rows.forEach(row => {
        let rowId = parseInt(row.getAttribute('data-record-id'));
        if (hiddenList.includes(rowId)) {
            row.style.display = "none"; // Hide it
        } else {
            row.style.display = "";    // Show it
        }
    });
}

// --- PART 4: Show All (Clear Memory) ---
function showAllRecords() {
    if (confirm("Show all hidden records?")) {
        localStorage.removeItem('doctor_hidden_rows');
        applyHiddenRecords();
    }
}

// --- PART 5: Search Logic (Combined with Hidden logic) ---
document.getElementById('patientSearch').addEventListener('keyup', function() {
    let filter = this.value.toLowerCase();
    let hiddenList = JSON.parse(localStorage.getItem('doctor_hidden_rows')) || [];
    let rows = document.querySelectorAll('.history-row');

    rows.forEach(row => {
        let rowId = parseInt(row.getAttribute('data-record-id'));
        let name = row.querySelector('.patient-name').textContent.toLowerCase();
        
        // Only show if: 1. It's not in the hidden list AND 2. It matches the search
        if (!hiddenList.includes(rowId) && name.includes(filter)) {
            row.style.display = "";
        } else {
            row.style.display = "none";
        }
    });
});


function printPrescription() {
    // 1. Get Values from Modal
    const patientName = document.getElementById('f_pname').innerText;
    const diagnosis = document.querySelector('textarea[name="diagnosis"]').value;
    const advice = document.querySelector('textarea[name="advice"]').value;
    const instructions = document.querySelector('textarea[name="special_instructions"]').value;

    // 2. Fill Template Headers
    document.getElementById('p_name').innerText = patientName;
    document.getElementById('p_diagnosis').innerText = diagnosis;
    document.getElementById('p_advice').innerText = instructions + "\n" + advice;

    // 3. Fill Medicine Table
    const tableBody = document.getElementById('p_meds');
    tableBody.innerHTML = ''; // Clear old rows

    // Get all medicine input rows from the modal
    const medNames = document.getElementsByName('med_name[]');
    const medStrengths = document.getElementsByName('med_strength[]');
    const medDosages = document.getElementsByName('med_dosage[]');
    const medFreqs = document.getElementsByName('med_freq[]');
    const medDurations = document.getElementsByName('med_duration[]');
    const medQtys = document.getElementsByName('med_qty[]');

    let count = 1;
    for (let i = 0; i < medNames.length; i++) {
        if (medNames[i].value.trim() !== "") {
            const row = `<tr>
                <td>${count++}</td>
                <td>${medNames[i].value}</td>
                <td>${medStrengths[i].value}</td>
                <td>${medDosages[i].value}</td>
                <td>${medFreqs[i].value}</td>
                <td>${medDurations[i].value}</td>
                <td>${medQtys[i].value}</td>
            </tr>`;
            tableBody.innerHTML += row;
        }
    }

    // 4. Trigger Print
    window.print();
}



function savePrescription() {
    const data = {
        patient_id: document.getElementById('patient_select').value, 
        diagnosis: document.getElementById('diagnosis_input').value,
        advice: document.getElementById('advice_input').value,
        medicines: [] // Array of medicine objects collected from your table
    };

    // Send to backend
    fetch('save_prescription.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data)
    })
    .then(res => res.json())
    .then(result => {
        alert("Prescription Synced to Pharmacist!");
        window.print(); // Now print
    });
}


function viewPrescription(visit) {
    document.getElementById('view_date').innerText = visit.created_at;
    document.getElementById('view_patient').innerText = visit.full_name;
    document.getElementById('view_diagnosis').innerText = visit.diagnosis;
    document.getElementById('view_advice').innerText = visit.advice;
    
    // Clear old rows
    const medsContainer = document.getElementById('view_meds');
    medsContainer.innerHTML = "Loading medicines...";

    // Fetch the medicines for this prescription via AJAX
    fetch('get_prescription_items.php?id=' + visit.prescription_id)
        .then(response => response.json())
        .then(data => {
            let html = '<table class="table table-sm small"><thead><tr><th>Med</th><th>Dose</th><th>Freq</th><th>Qty</th></tr></thead><tbody>';
            data.forEach(item => {
                html += `<tr>
                    <td><b>${item.medicine_name}</b><br><small>${item.strength}</small></td>
                    <td>${item.dosage}</td>
                    <td>${item.frequency}</td>
                    <td>${item.qty}</td>
                </tr>`;
            });
            html += '</tbody></table>';
            medsContainer.innerHTML = html;
        });

    new bootstrap.Modal(document.getElementById('historyViewModal')).show();
}

function openExamine(p, vitals) {
    // 1. Fill hidden inputs so PHP knows which patient/appointment this is
    document.getElementById('f_pid').value = p.id; // Patient ID
    document.getElementById('f_aid').value = p.apt_id; // Appointment ID
    
    // 2. Fill the Patient Name in the modal header
    document.getElementById('f_pname').innerText = p.full_name;

    // 3. Optional: Pre-fill diagnosis if there are lab findings
    if(p.apt_status === 'Waiting for Lab') {
        // You can auto-fill suggestions here if needed
    }

    // 4. Show the modal
    var myModal = new bootstrap.Modal(document.getElementById('exModal'));
    myModal.show();
}



function openExamine(patient, vitals) {
    // Fill the hidden fields
    document.getElementById('f_pid').value = patient.id;
    document.getElementById('f_aid').value = patient.apt_id;
    
    // Fill the patient name in the header
    document.getElementById('f_pname').innerText = patient.full_name;
    
    // Show the modal
    var myModal = new bootstrap.Modal(document.getElementById('exModal'));
    myModal.show();
}
</script>

<script>
function openExamine(p, v) {
    // These must match the IDs in your modal's hidden inputs
    document.getElementById('f_pid').value = p.id;     // patient_id
    document.getElementById('f_aid').value = p.apt_id; // appointment_id
    document.getElementById('f_pname').innerText = p.full_name;

    var exModal = new bootstrap.Modal(document.getElementById('exModal'));
    exModal.show();
}
</script>
</body>
</html>