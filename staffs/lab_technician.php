<?php
require_once '../main/db.php'; 
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// 1. SECURITY & ACCESS CONTROL
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Lab Technician') {
    header("Location: ../main/login.php"); exit;
}

$user_id = $_SESSION['user_id'];
$view = $_GET['view'] ?? 'dashboard';

$me = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM users WHERE id = '$user_id'"));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'update_profile') {
        $name = mysqli_real_escape_string($conn, trim($_POST['fullname'] ?? ''));
        $email = mysqli_real_escape_string($conn, trim($_POST['email'] ?? ''));
        $update_sql = "UPDATE users SET full_name = '$name', email = '$email'";

        if (!empty($_FILES['profile_image']['name'])) {
            $target_dir = 'uploads/';
            if (!is_dir($target_dir)) {
                mkdir($target_dir, 0777, true);
            }

            $extension = strtolower(pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION));
            $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp'];
            if (in_array($extension, $allowed_extensions, true)) {
                $filename = 'lab_tech_' . $user_id . '_' . time() . '.' . $extension;
                if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $target_dir . $filename)) {
                    $safe_filename = mysqli_real_escape_string($conn, $filename);
                    $update_sql .= ", profile_pic = '$safe_filename'";
                }
            }
        }

        mysqli_query($conn, $update_sql . " WHERE id = '$user_id'");
        $_SESSION['fullname'] = $name;
        header('Location: lab_technician.php?view=profile&msg=profile_updated');
        exit;
    }

    if ($_POST['action'] === 'change_password') {
        $current_password = $_POST['current_pass'] ?? '';
        $new_password = $_POST['new_pass'] ?? '';
        $user_result = mysqli_query($conn, "SELECT password FROM users WHERE id = '$user_id'");
        $user_record = mysqli_fetch_assoc($user_result);

        if ($user_record && password_verify($current_password, $user_record['password'])) {
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            mysqli_query($conn, "UPDATE users SET password = '$hashed_password' WHERE id = '$user_id'");
            header('Location: lab_technician.php?view=profile&msg=pass_success');
        } else {
            header('Location: lab_technician.php?view=profile&msg=pass_error');
        }
        exit;
    }

    if ($_POST['action'] === 'submit_report') {
        $result = save_staff_report($conn, $user_id, $_POST['title'] ?? '', $_POST['message'] ?? '', $_FILES['report_files'] ?? []);
        header("Location: lab_technician.php?view=reports&msg=$result");
        exit;
    }

    if ($_POST['action'] === 'hide_report') {
        $report_id = (int)($_POST['report_id'] ?? 0);
        mysqli_query($conn, "UPDATE staff_reports SET hidden_by_user = 1
                             WHERE id = '$report_id' AND user_id = '$user_id'");
        header("Location: lab_technician.php?view=reports&msg=hidden");
        exit;
    }
}

// ==========================================
// 2. ACTION HANDLERS
// ==========================================


if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $request_id = $_POST['request_id'];

    // 1. Logic: Technician submits fee
    if (isset($_POST['action']) && $_POST['action'] === 'set_lab_fee') {
        $amount = $_POST['amount'];
        $sql = "UPDATE lab_requests SET billed_amount = '$amount', status = 'Pending Payment' WHERE id = '$request_id'";
        if (mysqli_query($conn, $sql)) {
            header("Location: lab_technician.php?view=queue&msg=fee_sent");
        } else {
            error_log("Failed to set laboratory fee: " . mysqli_error($conn));
            header("Location: lab_technician.php?view=queue&msg=fee_error");
        }
        exit;
    }

    // 2. Logic: Finance approves payment
    if (isset($_POST['action']) && $_POST['action'] === 'approve_payment') {
        $sql = "UPDATE lab_requests SET status = 'Paid' WHERE id = '$request_id'";
        mysqli_query($conn, $sql);
        echo "<script>window.location.href='finance.php';</script>";
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    if ($_POST['action'] === 'submit_lab_result') {
        $request_id = mysqli_real_escape_string($conn, $_POST['request_id']);
        $result_summary = mysqli_real_escape_string($conn, $_POST['result_summary']);
        $file_db_name = ""; // Default empty if no file is uploaded

        // 1. Handle File Upload Logic
        if (!empty($_FILES['lab_attachment']['name'])) {
            $target_dir = "uploads/lab_results/";
            
            // Create folder if it doesn't exist
            if (!is_dir($target_dir)) {
                mkdir($target_dir, 0777, true);
            }

            $file_extension = pathinfo($_FILES["lab_attachment"]["name"], PATHINFO_EXTENSION);
            // Create a unique name: LAB_ID_TIMESTAMP.extension
            $file_db_name = "LAB_" . $request_id . "_" . time() . "." . $file_extension;
            $target_file = $target_dir . $file_db_name;

            // Move the file to the uploads folder
            move_uploaded_file($_FILES["lab_attachment"]["tmp_name"], $target_file);
        }

        // 2. Update Database: Status to 'Completed', save summary and file path
        // We use result_file = '$file_db_name' which will be empty string if no file was uploaded
        $sql = "UPDATE lab_requests SET 
                status = 'Completed', 
                result_summary = '$result_summary', 
                result_file = '$file_db_name' 
                WHERE id = '$request_id'";

        if (mysqli_query($conn, $sql)) {
            // 3. Redirect back to the queue view with the success flag
            // This triggers the green "Sent Successfully" alert we added to your UI
            header("Location: lab_technician.php?view=queue&msg=sent");
            exit();
        } else {
            // Optional: Handle error
            die("Database Error: " . mysqli_error($conn));
        }
    }
}

// ==========================================
// 3. DATA PREPARATION
// ==========================================

$sql_pending = "SELECT lr.*, u.full_name, u.gender, u.emergency_priority, d.full_name as doctor_name 
                FROM lab_requests lr 
                JOIN users u ON lr.patient_id = u.id 
                JOIN users d ON lr.doctor_id = d.id 
                WHERE lr.status = 'Pending' 
                ORDER BY u.emergency_priority DESC, lr.created_at ASC";
// Change your query to include 'Pending Payment' and 'Paid'
// 1. CORRECTED: Worklist Query (Fixed the "full_name" error and keeps cards visible)
$pendingQueue = mysqli_query($conn, "
    SELECT lr.*, u.full_name, u.gender, u.emergency_priority
    FROM lab_requests lr
    JOIN users u ON lr.patient_id = u.id 
    WHERE lr.status IN ('Pending', 'Pending Payment', 'Paid') 
    ORDER BY u.emergency_priority DESC, lr.created_at DESC
");

// Update the count 
$pending_count = ($pendingQueue) ? mysqli_num_rows($pendingQueue) : 0;

$my_reports = null;
if ($view === 'reports') {
    $my_reports = mysqli_query($conn, "SELECT * FROM staff_reports
                                       WHERE user_id = '$user_id'
                                       AND (hidden_by_user = 0 OR hidden_by_user IS NULL)
                                       ORDER BY created_at DESC");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lab Tech Portal | MediCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --navy: #0f172a; --lab: #06b6d4; --light: #f8fafc; }
        body { background: var(--light); font-family: 'Segoe UI', sans-serif; display: flex; min-height: 100vh;}
        .sidebar { width: 280px; background: var(--navy); color: white; position: fixed; height: 100vh; z-index: 1000; }
        .sidebar-profile { padding: 40px 20px; text-align: center; border-bottom: 1px solid rgba(255,255,255,0.1); }
        .sidebar-img { width: 90px; height: 90px; border-radius: 50%; border: 3px solid var(--lab); object-fit: cover; margin-bottom: 15px; }
        .sidebar .nav-link { color: #94a3b8; padding: 12px 25px; margin: 5px 15px; border-radius: 12px; }
        .sidebar .nav-link.active { background: rgba(6, 182, 212, 0.1); color: white; border-left: 4px solid var(--lab); }
        .main-wrapper { margin-left: 280px; width: 100%; padding: 40px; }
        .card-lab { border: none; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.02); }
        .hero-lab { 
            background: linear-gradient(to right, #083344, #155e75), url('https://images.unsplash.com/photo-1579152276506-5d5ef7ac732e?auto=format&fit=crop&w=1200');
            height: 200px; background-size: cover; background-blend-mode: overlay; border-radius: 25px; color: white; display: flex; align-items: center; padding-left: 40px; margin-bottom: 40px;
        }
        .locked-card { opacity: 0.7; border-left: 4px solid #64748b !important; background: #f1f5f9 !important; }

/* --- ADD THESE TO YOUR <style> SECTION --- */
        .hero-lab { 
            background: linear-gradient(45deg, rgba(15, 23, 42, 0.8), rgba(6, 182, 212, 0.4)), 
                        url('https://images.unsplash.com/photo-1579152276506-5d5ef7ac732e?auto=format&fit=crop&w=1200');
            height: 260px; background-size: cover; background-position: center; border-radius: 30px; 
            color: white; display: flex; align-items: center; padding: 0 50px; margin-bottom: 40px;
            position: relative; overflow: hidden;
        }
        .hero-lab::after {
            content: ''; position: absolute; right: -50px; bottom: -50px; width: 300px; height: 300px;
            background: url('https://www.transparenttextures.com/patterns/carbon-fibre.png'); opacity: 0.1;
        }
        .card-stat-img {
            position: relative; overflow: hidden; color: white; border: none; border-radius: 25px;
            transition: transform 0.3s ease;
        }
        .card-stat-img:hover { transform: translateY(-5px); }
        .card-bg-overlay {
            position: absolute; top: 0; left: 0; width: 100%; height: 100%;
            background: linear-gradient(135deg, rgba(0,0,0,0.7) 0%, rgba(0,0,0,0.2) 100%);
            z-index: 1;
        }
        .card-stat-content { position: relative; z-index: 2; }
        
        /* Specific Backgrounds for Stats */
        .bg-pending { background: url('https://images.unsplash.com/photo-1581093588401-fbb62a02f120?auto=format&fit=crop&w=400'); background-size: cover; }
        .bg-history { background: url('https://images.unsplash.com/photo-1532187875460-1e00ddec7142?auto=format&fit=crop&w=400'); background-size: cover; }
        .bg-system { background: url('https://images.unsplash.com/photo-1576086213369-97a306d36557?auto=format&fit=crop&w=400'); background-size: cover; }




        /* Enhanced Dashboard Styles */
.hero-lab { 
    background: linear-gradient(45deg, rgba(15, 23, 42, 0.8), rgba(6, 182, 212, 0.5)), 
                url('https://images.unsplash.com/photo-1582719202047-76d3432ee323?auto=format&fit=crop&w=1200'); /* Professional Lab Bench */
    height: 250px; background-size: cover; background-position: center; border-radius: 30px; 
    color: white; display: flex; align-items: center; padding: 40px; margin-bottom: 30px;
}

.tool-card {
    position: relative; overflow: hidden; border: none; border-radius: 25px; height: 180px;
    transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
}
.tool-card:hover { transform: translateY(-10px); box-shadow: 0 15px 30px rgba(0,0,0,0.2); }

.tool-overlay {
    position: absolute; top: 0; left: 0; width: 100%; height: 100%;
    background: linear-gradient(to bottom, rgba(15, 23, 42, 0.6), rgba(15, 23, 42, 0.9));
    z-index: 1;
}

.tool-content { position: relative; z-index: 2; color: white; height: 100%; display: flex; flex-direction: column; justify-content: space-between; }

/* Tool Specific Backgrounds */
.bg-microscope { background: url('https://images.unsplash.com/photo-1576086213369-97a306d36557?auto=format&fit=crop&w=500'); background-size: cover; }
.bg-vials { background: url('https://images.unsplash.com/photo-1579152396654-9d801518e4f0?auto=format&fit=crop&w=500'); background-size: cover; }
.bg-dna { background: url('https://images.unsplash.com/photo-1530026339112-2884161bbac8?auto=format&fit=crop&w=500'); background-size: cover; }
.bg-centrifuge { background: url('https://images.unsplash.com/photo-1614935151651-0bea6508db6b?auto=format&fit=crop&w=500'); background-size: cover; }

.icon-glass {
    width: 50px; height: 50px; background: rgba(255,255,255,0.1); 
    backdrop-filter: blur(5px); border-radius: 12px; display: flex; align-items: center; justify-content: center;
}

    </style>
</head>
<body>

    <aside class="sidebar d-flex flex-column">
        <div class="sidebar-profile">
            <?php
                $sidebar_photo = (!empty($me['profile_pic']) && file_exists('uploads/' . $me['profile_pic']))
                    ? 'uploads/' . $me['profile_pic']
                    : 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=06b6d4&color=fff';
            ?>
            <img src="<?= htmlspecialchars($sidebar_photo) ?>?v=<?= time() ?>" class="sidebar-img" alt="Profile photo">
            <h6 class="fw-bold mb-0"><?= $me['full_name'] ?></h6>
            <div class="small opacity-50 mb-3">Diagnostic Specialist</div>
            <span class="badge bg-info text-white rounded-pill px-3 py-1">Lab Authorized</span>
        </div>

        <nav class="nav flex-column mt-3 flex-grow-1">
            <a href="lab_technician.php?view=dashboard" class="nav-link <?= $view=='dashboard'?'active':'' ?>"><i class="fa fa-th-large me-2"></i> Dashboard</a>
            <a href="lab_technician.php?view=queue" class="nav-link <?= $view=='queue'?'active':'' ?>"><i class="fa fa-flask-vial me-2"></i> Test Requests 
                <?php if($pending_count > 0): ?><span class="badge bg-danger ms-auto rounded-pill"><?= $pending_count ?></span><?php endif; ?>
            </a>
            <a href="lab_technician.php?view=reports" class="nav-link <?= $view=='reports'?'active':'' ?>"><i class="fa fa-comments me-2"></i> Chat with Admin</a>
            <a href="lab_technician.php?view=profile" class="nav-link <?= $view=='profile'?'active':'' ?>"><i class="fa fa-user-cog me-2"></i> Profile</a>
            <hr class="mx-4 opacity-10">
            <a href="../main/logout.php" class="nav-link text-danger"><i class="fa fa-power-off me-2"></i> Logout</a>
        </nav>
    </aside>

    <main class="main-wrapper">
        
       <?php if ($view === 'dashboard'): ?>
    <!-- 1. THE HERO SECTION -->
    <div class="hero-lab shadow-lg mb-5">
        <div>
            <div class="badge bg-info mb-2 text-uppercase fw-bold">Lab Operational</div>
            <h1 class="fw-bold display-5">Diagnostic Portal</h1>
            <p class="opacity-75 fs-5">Welcome back, <?= explode(' ', $me['full_name'])[0] ?>. Monitor and process patient samples.</p>
        </div>
    </div>

    <!-- 2. THE TOOL-THEMED STAT CARDS -->
    <div class="row g-4">
        
        <!-- CARD: PENDING (Microscope Theme) -->
        <div class="col-md-4">
            <div class="card tool-card bg-microscope shadow">
                <div class="tool-overlay"></div>
                <div class="tool-content p-4">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="icon-glass"><i class="fa fa-microscope text-info fs-4"></i></div>
                        <span class="badge bg-danger rounded-pill">Active</span>
                    </div>
                    <div>
                        <small class="text-uppercase opacity-75 fw-bold">Analysis Pending</small>
                        <h2 class="fw-bold mb-0"><?= $pending_count ?> Requests</h2>
                    </div>
                </div>
            </div>
        </div>

        <!-- CARD: HISTORY (Test Tube Theme) -->
        <div class="col-md-4">
            <div class="card tool-card bg-vials shadow">
                <div class="tool-overlay"></div>
                <div class="tool-content p-4">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="icon-glass"><i class="fa fa-vials text-info fs-4"></i></div>
                    </div>
                    <div>
                        <small class="text-uppercase opacity-75 fw-bold">Samples Processed</small>
                        <?php 
                            $processed = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM lab_requests WHERE technician_id = '$user_id' AND status='Completed'"));
                        ?>
                        <h2 class="fw-bold mb-0"><?= $processed['total'] ?> Results</h2>
                    </div>
                </div>
            </div>
        </div>

        <!-- CARD: SYSTEM STATUS (DNA/Genetics Theme) -->
        <div class="col-md-4">
            <div class="card tool-card bg-dna shadow">
                <div class="tool-overlay"></div>
                <div class="tool-content p-4">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="icon-glass"><i class="fa fa-dna text-info fs-4"></i></div>
                    </div>
                    <div>
                        <small class="text-uppercase opacity-75 fw-bold">Database Integrity</small>
                        <h2 class="fw-bold mb-0">Secure</h2>
                    </div>
                </div>
            </div>
        </div>

        <!-- CARD: EFFICIENCY (Centrifuge Theme) -->
        <div class="col-md-12">
            <div class="card tool-card bg-centrifuge shadow" style="height: 120px;">
                <div class="tool-overlay" style="background: linear-gradient(to right, rgba(15,23,42,0.9), rgba(6,182,212,0.2)); border-radius: 25px;"></div>
                <div class="tool-content p-4 flex-row align-items-center justify-content-between">
                    <div class="d-flex align-items-center">
                        <div class="icon-glass me-3"><i class="fa fa-bolt text-warning fs-4"></i></div>
                        <div>
                            <h5 class="fw-bold mb-0">Rapid Turnaround Protocol</h5>
                            <small class="opacity-75">All high-priority results are transmitted via secure sync.</small>
                        </div>
                    </div>
                    <a href="lab_technician.php?view=queue" class="btn btn-info text-white rounded-pill px-4 fw-bold shadow">Open Worklist</a>
                </div>
            </div>
        </div>

    </div>

   <?php elseif ($view === 'queue'): ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="fw-bold m-0">Laboratory Worklist</h2>
        <span class="badge bg-white text-dark border px-3 py-2 rounded-pill shadow-sm">
            <i class="fa fa-flask text-primary me-2"></i>Active Tasks
        </span>
    </div>

    <!-- SUCCESS ALERT: Displays after result is sent -->
    <?php if(isset($_GET['msg']) && $_GET['msg'] === 'fee_sent'): ?>
        <div class="alert alert-success border-0 shadow-sm rounded-4 p-3 mb-4 d-flex align-items-center animate__animated animate__fadeIn">
            <div class="bg-white rounded-circle p-2 me-3 shadow-sm">
                <i class="fa fa-check-circle fa-2x text-success"></i>
            </div>
            <div>
                <h6 class="mb-0 fw-bold">Lab Fee Sent Successfully!</h6>
                <small class="text-secondary">The request is now waiting for finance approval.</small>
            </div>
            <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['msg']) && $_GET['msg'] === 'fee_error'): ?>
        <div class="alert alert-danger border-0 shadow-sm rounded-4 p-3 mb-4" role="alert">
            The lab fee could not be saved. Please try again.
            <button type="button" class="btn-close float-end" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['msg']) && $_GET['msg'] === 'sent'): ?>
        <div class="alert alert-success border-0 shadow-sm rounded-4 p-3 mb-4 d-flex align-items-center animate__animated animate__fadeIn">
            <div class="bg-white rounded-circle p-2 me-3 shadow-sm">
                <i class="fa fa-check-circle fa-2x text-success"></i>
            </div>
            <div>
                <h6 class="mb-0 fw-bold">Lab Results Sent Successfully!</h6>
                <small class="text-secondary">The findings have been delivered to the doctor's workstation.</small>
            </div>
            <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <?php if($pending_count > 0): ?>
            <?php while($r = mysqli_fetch_assoc($pendingQueue)): 
                $status = $r['status']; 
            ?>
            <div class="col-md-6">
                <!-- Visual state depends on status -->
                <?php 
                    $cardClass = 'border-info';
                    if($status == 'Pending Payment') $cardClass = 'border-warning opacity-75'; 
                    if($status == 'Paid') $cardClass = 'border-success shadow'; 
                ?>
                
                <div class="card card-lab p-4 bg-white shadow-sm border-0 h-100 border-start border-4 <?= $cardClass ?>">
                    
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <?php if($status == 'Paid'): ?>
                            <span class="badge bg-success rounded-pill"><i class="fa fa-check-circle me-1"></i> READY FOR TEST</span>
                        <?php elseif($status == 'Pending Payment'): ?>
                            <span class="badge bg-warning text-dark rounded-pill"><i class="fa fa-hourglass-start me-1"></i> AWAITING FINANCE</span>
                        <?php else: ?>
                            <span class="badge bg-info text-white rounded-pill">NEW REQUEST</span>
                        <?php endif; ?>
                        <small class="text-muted"><?= date('h:i A', strtotime($r['created_at'])) ?></small>
                    </div>

                    <h5 class="fw-bold mb-1">
                        <?= htmlspecialchars($r['full_name']) ?>
                        <?php if (!empty($r['emergency_priority'])): ?>
                            <span class="badge bg-danger rounded-pill ms-1">EMERGENCY</span>
                        <?php endif; ?>
                    </h5>
                    <p class="text-muted small mb-3">ID: #PAT-<?= $r['patient_id'] ?> • Test: <strong><?= $r['test_name'] ?></strong></p>
                    
                    <div class="mt-auto">
                        <?php if ($status == 'Pending'): ?>
                            <!-- STEP 1: Set Fee -->
                            <div class="p-2 bg-light rounded border border-info">
                                <small class="fw-bold text-info">Step 1: Set Lab Fee</small>
                                <form method="POST" class="d-flex gap-2 mt-1">
                                    <input type="hidden" name="action" value="set_lab_fee">
                                    <input type="hidden" name="request_id" value="<?= $r['id'] ?>">
                                    <input type="number" name="amount" class="form-control form-control-sm" placeholder="Amount (ETB)" required>
                                    <button type="submit" class="btn btn-info btn-sm text-white px-3">Send</button>
                                </form>
                            </div>

                        <?php elseif ($status == 'Pending Payment'): ?>
                            <!-- STEP 2: Waiting -->
                            <div class="alert alert-warning py-3 mb-0 text-center border-0 shadow-sm">
                                <div class="spinner-border spinner-border-sm text-warning mb-1" role="status"></div><br>
                                <strong class="small">Waiting for Finance Approval</strong><br>
                                <span class="badge bg-white text-dark mt-1">ETB <?= number_format($r['billed_amount'], 2) ?></span>
                            </div>

                        <?php elseif ($status == 'Paid'): ?>
                            <!-- STEP 3: Send Results -->
                            <div class="alert alert-success py-2 mb-2 text-center small border-0 shadow-sm">
                                <i class="fa fa-check-circle"></i> Payment Confirmed
                            </div>
                            <button class="btn btn-primary w-100 rounded-pill py-2 fw-bold shadow-sm" 
                                    onclick='openResultModal(<?= json_encode($r) ?>)'>
                                <i class="fa fa-flask me-2"></i> Record & Send Results
                            </button>
                        <?php endif; ?> 
                    </div>
                </div>
            </div>
            <?php endwhile; ?> 
        <?php else: ?>
            <div class="col-12 text-center py-5">
                <i class="fa fa-clipboard-check fa-3x text-muted mb-3" style="opacity:0.3"></i>
                <h5 class="text-muted">No pending test requests.</h5>
            </div>
        <?php endif; ?>
    </div>

        <?php elseif ($view === 'reports'): ?>
            <?= staff_report_status_alert($_GET['msg'] ?? '') ?>
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h2 class="fw-bold mb-1">Chat with Admin</h2>
                    <p class="text-muted mb-0">Send operational questions, incidents, or requests to the administrator.</p>
                </div>
                <button class="btn btn-primary rounded-pill px-4 shadow-sm" data-bs-toggle="modal" data-bs-target="#newReportModal">
                    <i class="fa fa-plus me-2"></i> New Message
                </button>
            </div>

            <?php if ($my_reports && mysqli_num_rows($my_reports) > 0): ?>
                <?php while ($report = mysqli_fetch_assoc($my_reports)): ?>
                    <?php $status = strtolower($report['status'] ?? 'sent'); ?>
                    <div class="card card-lab border-0 shadow-sm mb-3 overflow-hidden">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-start mb-3">
                                <div>
                                    <span class="badge rounded-pill <?= $status === 'resolved' ? 'bg-success' : ($status === 'delivered' ? 'bg-primary' : 'bg-warning text-dark') ?> mb-2">
                                        <?= strtoupper(htmlspecialchars($status)) ?>
                                    </span>
                                    <h5 class="fw-bold text-primary mb-1"><?= htmlspecialchars($report['report_title']) ?></h5>
                                    <small class="text-muted"><?= date('D, M d, Y - h:i A', strtotime($report['created_at'])) ?></small>
                                </div>
                                <form method="POST" onsubmit="return confirm('Hide this conversation from your view?');">
                                    <input type="hidden" name="action" value="hide_report">
                                    <input type="hidden" name="report_id" value="<?= (int)$report['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger border-0" title="Hide conversation">
                                        <i class="fa fa-trash-can"></i>
                                    </button>
                                </form>
                            </div>

                            <div class="p-3 bg-light rounded-3 mb-3">
                                <div class="small fw-bold text-muted mb-1">You</div>
                                <?= staff_report_message_html($report['message']) ?>
                            </div>
                            <?php [, $report_attachments] = split_staff_report_attachments($report['message']); ?>
                            <?= staff_report_attachments_html($report['id'], $report_attachments) ?>

                            <?php if (!empty($report['admin_response'])): ?>
                                <div class="p-3 rounded-3 border-start border-4 border-primary" style="background:#eff6ff;">
                                    <div class="small fw-bold text-primary mb-1"><i class="fa fa-user-shield me-2"></i>Admin</div>
                                    <?= nl2br(htmlspecialchars($report['admin_response'])) ?>
                                </div>
                            <?php else: ?>
                                <div class="small text-muted"><i class="fa fa-hourglass-half me-1"></i> Awaiting admin feedback...</div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endwhile; ?>
            <?php else: ?>
                <div class="text-center py-5">
                    <i class="fa fa-comments text-muted mb-3" style="font-size:3rem; opacity:.25;"></i>
                    <h5 class="fw-bold text-secondary">No conversations yet</h5>
                    <p class="text-muted">Start a conversation when you need help from the admin.</p>
                </div>
            <?php endif; ?>
        <?php elseif ($view === 'profile'): ?>
            <div class="mb-4">
                <h2 class="fw-bold mb-1">Profile & Security</h2>
                <p class="text-muted mb-0">Manage your laboratory account details and password.</p>
            </div>

            <?php if (isset($_GET['msg'])): ?>
                <div class="alert alert-info border-0 shadow-sm rounded-4">
                    <?php if ($_GET['msg'] === 'profile_updated'): ?>
                        <i class="fa fa-check-circle me-2"></i> Profile information updated successfully.
                    <?php elseif ($_GET['msg'] === 'pass_success'): ?>
                        <i class="fa fa-shield-check me-2"></i> Password changed successfully.
                    <?php elseif ($_GET['msg'] === 'pass_error'): ?>
                        <i class="fa fa-times-circle me-2"></i> Current password does not match.
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="row g-4">
                <div class="col-lg-4">
                    <div class="card card-lab border-0 p-4 text-center h-100">
                        <?php
                            $profile_picture = (!empty($me['profile_pic']) && file_exists('uploads/' . $me['profile_pic']))
                                ? 'uploads/' . $me['profile_pic']
                                : 'https://ui-avatars.com/api/?name=' . urlencode($me['full_name']) . '&background=06b6d4&color=fff';
                        ?>
                        <img src="<?= htmlspecialchars($profile_picture) ?>" class="rounded-circle mx-auto mb-3 border border-3 border-info" style="width:120px;height:120px;object-fit:cover;">
                        <h4 class="fw-bold mb-1"><?= htmlspecialchars($me['full_name']) ?></h4>
                        <span class="badge bg-info text-white rounded-pill align-self-center">Lab Technician</span>
                        <p class="text-muted small mt-3 mb-0"><?= htmlspecialchars($me['email'] ?? '') ?></p>
                    </div>
                </div>
                <div class="col-lg-8">
                    <div class="card card-lab border-0 p-4 mb-4">
                        <h5 class="fw-bold mb-4"><i class="fa fa-id-card text-info me-2"></i>Personal Information</h5>
                        <form method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="update_profile">
                            <div class="mb-3">
                                <label class="small fw-bold text-muted">PROFILE PHOTO</label>
                                <input type="file" name="profile_image" class="form-control" accept=".jpg,.jpeg,.png,.webp">
                                <small class="text-muted">JPG, PNG, or WEBP</small>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="small fw-bold text-muted">FULL NAME</label>
                                    <input type="text" name="fullname" class="form-control" value="<?= htmlspecialchars($me['full_name']) ?>" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="small fw-bold text-muted">EMAIL</label>
                                    <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($me['email'] ?? '') ?>" required>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-info text-white rounded-pill px-4 mt-4 fw-bold"><i class="fa fa-save me-2"></i>Save Profile</button>
                        </form>
                    </div>
                    <div class="card card-lab border-0 p-4">
                        <h5 class="fw-bold mb-4"><i class="fa fa-lock text-info me-2"></i>Change Password</h5>
                        <form method="POST">
                            <input type="hidden" name="action" value="change_password">
                            <div class="mb-3">
                                <label class="small fw-bold text-muted">CURRENT PASSWORD</label>
                                <input type="password" name="current_pass" class="form-control" required>
                            </div>
                            <div class="mb-3">
                                <label class="small fw-bold text-muted">NEW PASSWORD</label>
                                <input type="password" name="new_pass" class="form-control" minlength="6" required>
                            </div>
                            <button type="submit" class="btn btn-dark rounded-pill px-4 fw-bold"><i class="fa fa-key me-2"></i>Change Password</button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>

    </main>

    <?php if ($view === 'reports'): ?>
    <div class="modal fade" id="newReportModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content border-0 shadow-lg rounded-4" method="POST" enctype="multipart/form-data">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title fw-bold"><i class="fa fa-comments me-2"></i>Message Admin</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="submit_report">
                    <div class="mb-3">
                        <label class="small fw-bold text-muted">SUBJECT</label>
                        <input type="text" name="title" class="form-control" placeholder="e.g. Equipment issue or workflow question" required>
                    </div>
                    <div>
                        <label class="small fw-bold text-muted">MESSAGE</label>
                        <textarea name="message" class="form-control" rows="5" placeholder="Write your message to the admin..."></textarea>
                    </div>
                    <div class="mb-0">
                        <label class="small fw-bold text-muted">ATTACH FILES</label>
                        <input type="file" name="report_files[]" class="form-control" multiple
                            accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp">
                        <small class="form-text text-muted">Up to 10 PDF, Word, Excel, or image files, 10 MB each.</small>
                    </div>
                </div>
                <div class="modal-footer border-0 p-4 pt-0">
                    <button type="submit" class="btn btn-primary w-100 py-2 rounded-pill fw-bold">
                        <i class="fa fa-paper-plane me-2"></i> Send Message
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Result Entry Modal -->
<div class="modal fade" id="resultModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <!-- IMPORTANT: enctype added for file uploads -->
        <form class="modal-content border-0 shadow-lg rounded-4" method="POST" enctype="multipart/form-data">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold"><i class="fa fa-flask me-2"></i> Record & Upload Results</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" name="action" value="submit_lab_result">
                <input type="hidden" name="request_id" id="modal_request_id">
                
                <div class="mb-3">
                    <label class="small fw-bold text-muted">PATIENT NAME</label>
                    <h5 id="modal_patient_name" class="fw-bold text-primary"></h5>
                </div>

                <div class="mb-3">
                    <label class="small fw-bold text-primary">LAB FINDINGS (TEXT SUMMARY)</label>
                    <textarea name="result_summary" class="form-control" rows="4" placeholder="Enter findings for the doctor..." required></textarea>
                </div>

                <div class="mb-3">
                    <label class="small fw-bold text-primary">ATTACHMENT / SCAN (OPTIONAL)</label>
                    <div class="input-group">
                        <input type="file" name="lab_attachment" class="form-control" id="inputGroupFile02">
                        <label class="input-group-text" for="inputGroupFile02 text-muted small"><i class="fa fa-upload"></i></label>
                    </div>
                    <small class="text-muted" style="font-size: 11px;">Upload PDF, JPG, or PNG (Max 5MB)</small>
                </div>
            </div>
            <div class="modal-footer border-0 p-4 pt-0">
                <button type="submit" class="btn btn-primary w-100 py-3 fw-bold rounded-pill shadow">
                    <i class="fa fa-paper-plane me-2"></i> Finalize & Send to Doctor
                </button>
            </div>
        </form>
    </div>
</div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const resModal = new bootstrap.Modal(document.getElementById('resultModal'));
        function openResultModal(data) {
            document.getElementById('res_pat_name').innerText = data.full_name;
            document.getElementById('res_req_id').value = data.id;
            document.getElementById('res_pid').value = data.patient_id;
            resModal.show();
        }
    </script>

    <script>
function openResultModal(data) {
    document.getElementById('modal_request_id').value = data.id;
    document.getElementById('modal_patient_name').innerText = data.full_name;
    
    var myModal = new bootstrap.Modal(document.getElementById('resultModal'));
    myModal.show();
}
</script>
</body>
</html>