<?php
session_start();
date_default_timezone_set('Asia/Baghdad');
require_once 'db_connection.php';

// Check if user is admin (role_id = 7)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

// Handle Update/Delete Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    
    if ($action === 'update' && isset($_POST['guest_id'])) {
        $guest_id = intval($_POST['guest_id']);
        $full_name = trim($_POST['full_name']);
        $place_working = trim($_POST['place_working']);
        $email = trim($_POST['email']);
        $scientifi_title = isset($_POST['scientifi_title']) ? 1 : 0;
        $academic_rank = $scientifi_title ? trim($_POST['academic_rank']) : '';
        
        // Get type_id for points calculation
        $type_stmt = $conn->prepare("SELECT type_id FROM guest_qa WHERE id = ?");
        $type_stmt->bind_param("i", $guest_id);
        $type_stmt->execute();
        $type_result = $type_stmt->get_result();
        $type_row = $type_result->fetch_assoc();
        $type_stmt->close();
        
        if ($type_row) {
            $type_id = $type_row['type_id'];
            
            // Get default points
            $points_stmt = $conn->prepare("SELECT default_points FROM qa_activity_types WHERE type_id = ?");
            $points_stmt->bind_param("i", $type_id);
            $points_stmt->execute();
            $points_result = $points_stmt->get_result();
            $points_data = $points_result->fetch_assoc();
            $points_stmt->close();
            
            $default_points = floatval($points_data['default_points'] ?? 0);
            $point = $scientifi_title ? $default_points : 0;
            
            $update_stmt = $conn->prepare("UPDATE guest_qa SET guest_name = ?, place_working = ?, email = ?, scientifi_title = ?, academic_rank = ?, point = ? WHERE id = ?");
            $update_stmt->bind_param("sssissi", $full_name, $place_working, $email, $scientifi_title, $academic_rank, $point, $guest_id);
            
            if ($update_stmt->execute()) {
                $_SESSION['success_message'] = 'Guest registration updated successfully!';
            } else {
                $_SESSION['error_message'] = 'Failed to update guest registration.';
            }
            $update_stmt->close();
        }
        
        header("Location: " . $_SERVER['PHP_SELF'] . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
        exit();
    }
    
    if ($action === 'delete' && isset($_POST['guest_id'])) {
        $guest_id = intval($_POST['guest_id']);
        
        // Get the file path before deleting the record
        $select_file_stmt = $conn->prepare("SELECT scientific_title_file FROM guest_qa WHERE id = ?");
        $select_file_stmt->bind_param("i", $guest_id);
        $select_file_stmt->execute();
        $file_result = $select_file_stmt->get_result();
        $file_row = $file_result->fetch_assoc();
        $select_file_stmt->close();
        
        // Delete the file if it exists
        if ($file_row && $file_row['scientific_title_file'] && file_exists($file_row['scientific_title_file'])) {
            unlink($file_row['scientific_title_file']);
        }
        
        $delete_stmt = $conn->prepare("DELETE FROM guest_qa WHERE id = ?");
        $delete_stmt->bind_param("i", $guest_id);
        
        if ($delete_stmt->execute()) {
            $_SESSION['success_message'] = 'Guest registration deleted successfully!';
        } else {
            $_SESSION['error_message'] = 'Failed to delete guest registration.';
        }
        $delete_stmt->close();
        
        header("Location: " . $_SERVER['PHP_SELF'] . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
        exit();
    }

    if ($action === 'send_certificates') {
        $subject_tpl = trim($_POST['subject'] ?? '');
        $message_tpl = trim($_POST['message'] ?? '');
        $email_activity_id = isset($_POST['activity_profile_id']) ? intval($_POST['activity_profile_id']) : 0;
        $single_guest_id = isset($_POST['guest_id']) ? intval($_POST['guest_id']) : 0;

        if ($subject_tpl === '' || $message_tpl === '') {
            $_SESSION['error_message'] = 'Subject and message are required to send certificates.';
            header("Location: " . $_SERVER['PHP_SELF'] . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
            exit();
        }

        require_once 'vendor/autoload.php';
        @set_time_limit(0);

        $query = "
            SELECT 
                g.id,
                g.guest_name AS full_name,
                g.place_working,
                g.email,
                g.scientifi_title,
                g.academic_rank,
                g.role,
                g.point,
                qap.title AS activity_title,
                qap.event_date,
                qap.start_time,
                qap.end_time,
                qap.location,
                qap.academic_year,
                qat.type_name
            FROM guest_qa g
            JOIN qa_activity_profiles qap ON g.activity_profile_id = qap.activity_profile_id
            LEFT JOIN qa_activity_types qat ON g.type_id = qat.type_id
            WHERE 1=1
        ";

        $params = [];
        $types = "";

        if ($single_guest_id > 0) {
            $query .= " AND g.id = ?";
            $params[] = $single_guest_id;
            $types .= "i";
        } elseif ($email_activity_id > 0) {
            $query .= " AND g.activity_profile_id = ?";
            $params[] = $email_activity_id;
            $types .= "i";
        }

        $stmt = $conn->prepare($query);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();

        $sent_count = 0;
        $failed_count = 0;
        $skipped_count = 0;
        $email_results = [];

        // Cache remote certificate images locally once so mPDF doesn't re-download per guest
        $cache_dir = __DIR__ . '/qrcodes';
        if (!is_dir($cache_dir)) {
            mkdir($cache_dir, 0777, true);
        }
        $bg_local = $cache_dir . '/cert_bg.jpg';
        $sig_local = $cache_dir . '/cert_sig.png';
        if (!file_exists($bg_local)) {
            $bg_data = @file_get_contents('https://re.ftvi.edu.iq/background.JPG');
            if ($bg_data !== false) file_put_contents($bg_local, $bg_data);
        }
        if (!file_exists($sig_local)) {
            $sig_data = @file_get_contents('https://re.ftvi.edu.iq/signitureShwan.png');
            if ($sig_data !== false) file_put_contents($sig_local, $sig_data);
        }
        $bg_src = file_exists($bg_local) ? $bg_local : 'https://re.ftvi.edu.iq/background.JPG';
        $sig_src = file_exists($sig_local) ? $sig_local : 'https://re.ftvi.edu.iq/signitureShwan.png';

        $mail_cfg = file_exists(__DIR__ . '/mail_config.php') ? require __DIR__ . '/mail_config.php' : [];
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->SMTPKeepAlive = true;
        $mail->Host       = $mail_cfg['host'] ?? 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $mail_cfg['username'] ?? '';
        $mail->Password   = $mail_cfg['password'] ?? '';
        $mail->SMTPSecure = ($mail_cfg['encryption'] ?? 'tls') === 'ssl'
            ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = intval($mail_cfg['port'] ?? 587);
        $mail->CharSet    = 'UTF-8';
        $from_email = $mail_cfg['from_email'] ?? $mail->Username;
        $from_name  = $mail_cfg['from_name'] ?? 'Quality Assurance Unit';
        $mail->setFrom($from_email, $from_name);
        $mail->isHTML(true);

        while ($guest = $res->fetch_assoc()) {
            $to = trim($guest['email'] ?? '');
            $guest_name = $guest['full_name'];
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $skipped_count++;
                $email_results[] = [
                    'name' => $guest_name,
                    'email' => $to ?: 'N/A',
                    'status' => 'skipped',
                    'reason' => 'Invalid or missing email address',
                ];
                continue;
            }

            $guest_id = intval($guest['id']);
            $activity_title = $guest['activity_title'];

            $subject = str_replace(
                ['{guest_name}', '{activity_title}'],
                [$guest_name, $activity_title],
                $subject_tpl
            );
            $body_text = str_replace(
                ['{guest_name}', '{activity_title}'],
                [$guest_name, $activity_title],
                $message_tpl
            );
            $body_html = nl2br(htmlspecialchars($body_text, ENT_QUOTES, 'UTF-8'));

            // Generate PDF certificate with mPDF
            $pdf_content = null;
            try {
                $mpdf = new \Mpdf\Mpdf([
                    'mode' => 'utf-8',
                    'format' => 'A4-L',
                    'margin_left' => 0,
                    'margin_right' => 0,
                    'margin_top' => 0,
                    'margin_bottom' => 0,
                ]);

                $cert_html = '
                <div style="width: 100%; height: 100%; background: url(\'' . $bg_src . '\') no-repeat center center; background-size: cover; padding: 265px 90px 30px 90px; box-sizing: border-box; font-family: Arial, sans-serif; color: #000; text-align: center;">
                    <h1 style="font-size: 32px; margin: 0 0 8px 0;">Certificate of Attendance</h1>
                    <p style="font-size: 18px; margin: 4px 0;">Awarded to</p>
                    <h2 style="margin: 8px 0 12px 0; font-size: 26px;">' . htmlspecialchars($guest_name) . '</h2>
                    <p style="font-size: 19px; line-height: 1.5; margin: 10px 0;">
                        In recognition of your participation in the 1st Scientific and Medical Forum, jointly organized by Fam Technical and Vocational Institute (FTVI) and the General Health Directorate of Raparin, which was held at the FTVI Activity Hall on 6 December 2026. Your presence and engagement contributed significantly to the success of this forum.
                    </p>
                    <div style="margin-top: 25px; text-align: left;">
                        <img src="' . $sig_src . '" alt="Signature" style="width: 280px;" />
                        <p style="font-size: 15px; margin: 4px 0;">Directorate of Scientific Affairs &amp; Quality Assurance</p>
                    </div>
                </div>';

                $mpdf->WriteHTML($cert_html);
                $pdf_content = $mpdf->Output('', 'S');
            } catch (Exception $e) {
                $pdf_content = null;
            }

            $last_error = '';
            try {
                $mail->clearAddresses();
                $mail->clearAttachments();
                $mail->addAddress($to, $guest_name);
                $mail->Subject = $subject;
                $mail->Body    = "<html><body style=\"font-family: Arial, sans-serif; line-height: 1.6;\">{$body_html}</body></html>";
                $mail->AltBody = $body_text;

                if ($pdf_content !== null) {
                    $safe_name = preg_replace('/[^A-Za-z0-9_\-]/', '_', $guest_name);
                    $filename = "Certificate_{$safe_name}_{$guest_id}.pdf";
                    $mail->addStringAttachment($pdf_content, $filename, 'base64', 'application/pdf');
                }

                $mail->send();
                $sent_count++;
                $email_results[] = [
                    'name' => $guest_name,
                    'email' => $to,
                    'status' => 'sent',
                    'reason' => 'Certificate delivered',
                ];
            } catch (\PHPMailer\PHPMailer\Exception $e) {
                $failed_count++;
                $last_error = $mail->ErrorInfo;
                $email_results[] = [
                    'name' => $guest_name,
                    'email' => $to,
                    'status' => 'failed',
                    'reason' => $last_error ?: 'SMTP send failed',
                ];
            }
        }
        $mail->smtpClose();
        $stmt->close();

        $_SESSION['email_results'] = $email_results;

        if ($sent_count > 0) {
            $msg = "Certificates sent to {$sent_count} guest(s).";
            if ($skipped_count > 0) $msg .= " Skipped {$skipped_count} without valid email.";
            if ($failed_count > 0) $msg .= " Failed {$failed_count}: {$last_error}";
            $_SESSION['success_message'] = $msg;
        } elseif ($skipped_count > 0 && $failed_count === 0) {
            $_SESSION['error_message'] = "No certificates sent: {$skipped_count} guest(s) had no valid email address.";
        } else {
            $_SESSION['error_message'] = "Failed to send certificates ({$failed_count} failed, {$skipped_count} skipped). Error: " . ($last_error ?: 'Check mail_config.php SMTP settings.');
        }

        header("Location: " . $_SERVER['PHP_SELF'] . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
        exit();
    }
}

// Academic year filter
$selected_year = isset($_GET['year']) ? trim($_GET['year']) : '';
if (!preg_match('/^(\d{4})-(\d{4})$/', $selected_year) && $selected_year !== '') {
    $selected_year = '';
}

// Activity filter
$selected_activity = isset($_GET['activity']) ? intval($_GET['activity']) : 0;

// Get available academic years
$years_query = "SELECT DISTINCT academic_year FROM qa_activity_profiles WHERE academic_year IS NOT NULL AND academic_year != '' ORDER BY academic_year DESC";
$years_result = $conn->query($years_query);
$available_years = [];
if ($years_result) {
    while ($yr = $years_result->fetch_assoc()) {
        $available_years[] = $yr['academic_year'];
    }
}

// Get activities for dropdown
$activities_query = "SELECT activity_profile_id, title, event_date FROM qa_activity_profiles";
if ($selected_year) {
    $activities_query .= " WHERE academic_year = '" . $conn->real_escape_string($selected_year) . "'";
}
$activities_query .= " ORDER BY event_date DESC, activity_profile_id DESC";
$activities_result = $conn->query($activities_query);
$activities_list = [];
if ($activities_result) {
    while ($act_row = $activities_result->fetch_assoc()) {
        $activities_list[] = $act_row;
    }
}

include 'header.php';
include 'navbar.php';
?>

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">

<style>
    :root {
        --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        --success-gradient: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        --science-blue: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%);
    }
    
    body {
        background: linear-gradient(to bottom, #f8f9fa 0%, #e9ecef 50%, #f0f4f8 100%);
        min-height: 100vh;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        display: flex;
        flex-direction: column;
    }
    
    .container-fluid {
        flex: 1;
    }
    
    .page-header {
        background: var(--science-blue);
        border-radius: 12px;
        padding: 1rem 1.5rem;
        margin-bottom: 1.5rem;
        box-shadow: 0 8px 20px rgba(30, 60, 114, 0.25);
        color: white;
    }
    
    .page-header h3 {
        color: white;
        font-weight: 700;
        margin: 0;
        font-size: 1.4rem;
    }
    
    .filter-box {
        background: rgba(255, 255, 255, 0.15);
        backdrop-filter: blur(10px);
        border-radius: 8px;
        padding: 0.75rem;
        border: 1px solid rgba(255, 255, 255, 0.2);
    }
    
    .stats-container {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 1rem;
        margin-bottom: 1.5rem;
    }
    
    .stat-card {
        background: white;
        border-radius: 12px;
        padding: 1rem;
        box-shadow: 0 4px 15px rgba(0,0,0,0.08);
        transition: all 0.3s ease;
    }
    
    .stat-card:hover {
        transform: translateY(-5px);
        box-shadow: 0 10px 30px rgba(0,0,0,0.12);
    }
    
    .stat-icon {
        font-size: 2rem;
        margin-bottom: 0.5rem;
    }
    
    .stat-value {
        font-size: 1.5rem;
        font-weight: 700;
        color: #2c3e50;
    }
    
    .stat-label {
        color: #6c757d;
        font-size: 0.8rem;
        font-weight: 600;
        text-transform: uppercase;
    }
    
    .table-container {
        background: white;
        border-radius: 12px;
        padding: 1rem;
        box-shadow: 0 4px 15px rgba(0,0,0,0.08);
    }
    
    #guestsTable thead {
        background: var(--primary-gradient);
        color: white;
    }
    
    #guestsTable thead th {
        border: none;
        padding: 0.75rem;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.8rem;
    }
    
    #guestsTable tbody tr {
        transition: all 0.2s ease;
    }
    
    #guestsTable tbody tr:hover {
        background: linear-gradient(to right, #f8f9ff 0%, #ffffff 100%);
        transform: scale(1.01);
    }
    
    .badge {
        padding: 0.35rem 0.6rem;
        font-weight: 600;
        border-radius: 6px;
        font-size: 0.75rem;
    }
    
    .form-select, .form-control {
        border-radius: 8px;
        border: 2px solid #e0e0e0;
        transition: all 0.3s ease;
        padding: 0.4rem 0.75rem;
        font-size: 0.9rem;
    }
    
    .form-select:focus, .form-control:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.25rem rgba(102, 126, 234, 0.25);
    }
    
    .action-btns {
        display: flex;
        gap: 0.5rem;
        justify-content: center;
    }
    
    .btn-action {
        padding: 0.35rem 0.75rem;
        border: none;
        border-radius: 6px;
        cursor: pointer;
        font-size: 0.85rem;
        font-weight: 600;
        transition: all 0.3s ease;
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
    }
    
    .btn-edit {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }
    
    .btn-edit:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.4);
    }
    
    .btn-delete {
        background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
        color: white;
    }
    
    .btn-delete:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(235, 51, 73, 0.4);
    }
    
    .btn-action:hover {
        transform: translateY(-2px);
    }
    
    .modal {
        display: none;
        position: fixed;
        z-index: 9999;
        left: 0;
        top: 0;
        width: 100%;
        height: 100%;
        overflow: auto;
        background-color: rgba(0, 0, 0, 0.5);
        backdrop-filter: blur(5px);
        animation: fadeIn 0.3s ease;
    }
    
    @keyframes fadeIn {
        from { opacity: 0; }
        to { opacity: 1; }
    }
    
    .modal-content {
        background: white;
        margin: 3% auto;
        padding: 0;
        border-radius: 15px;
        width: 90%;
        max-width: 600px;
        box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
        animation: slideDown 0.3s ease;
    }
    
    @keyframes slideDown {
        from { transform: translateY(-50px); opacity: 0; }
        to { transform: translateY(0); opacity: 1; }
    }
    
    .modal-header {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        padding: 1.5rem;
        border-radius: 15px 15px 0 0;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }
    
    .modal-header h3 {
        margin: 0;
        font-size: 1.4rem;
        font-weight: 700;
    }
    
    .modal-close {
        color: white;
        font-size: 2rem;
        font-weight: bold;
        cursor: pointer;
        background: none;
        border: none;
        line-height: 1;
        opacity: 0.8;
        transition: opacity 0.3s;
    }
    
    .modal-close:hover {
        opacity: 1;
    }
    
    .modal-body {
        padding: 2rem;
    }
    
    .form-group-modal {
        margin-bottom: 1.25rem;
    }
    
    .form-label-modal {
        display: block;
        font-weight: 600;
        color: #2c3e50;
        margin-bottom: 0.5rem;
        font-size: 0.9rem;
    }
    
    .form-control-modal, .form-select-modal {
        width: 100%;
        padding: 0.65rem 1rem;
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        font-size: 0.95rem;
        transition: all 0.3s ease;
    }
    
    .form-control-modal:focus, .form-select-modal:focus {
        outline: none;
        border-color: #667eea;
        box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
    }
    
    .checkbox-group-modal {
        display: flex;
        align-items: center;
        margin-bottom: 1rem;
    }
    
    .checkbox-group-modal input[type="checkbox"] {
        width: 18px;
        height: 18px;
        margin-right: 0.5rem;
        cursor: pointer;
        accent-color: #667eea;
    }
    
    .checkbox-group-modal label {
        font-weight: 600;
        color: #2c3e50;
        cursor: pointer;
        margin: 0;
    }
    
    .modal-footer {
        padding: 1.5rem 2rem;
        border-top: 1px solid #e0e0e0;
        display: flex;
        justify-content: flex-end;
        gap: 1rem;
    }
    
    .btn-modal {
        padding: 0.65rem 1.5rem;
        border: none;
        border-radius: 8px;
        cursor: pointer;
        font-size: 1rem;
        font-weight: 600;
        transition: all 0.3s ease;
    }
    
    .btn-save {
        background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        color: white;
    }
    
    .btn-save:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(17, 153, 142, 0.4);
    }
    
    .btn-cancel {
        background: #e0e0e0;
        color: #2c3e50;
    }
    
    .btn-cancel:hover {
        background: #d0d0d0;
    }
</style>

<div class="container-fluid px-5 py-3">
    <?php if (isset($_SESSION['success_message'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_SESSION['success_message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['success_message']); ?>
    <?php endif; ?>
    
    <?php if (isset($_SESSION['error_message'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_SESSION['error_message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['error_message']); ?>
    <?php endif; ?>

    <?php if (!empty($_SESSION['email_results'])): ?>
        <div class="card mb-3 shadow-sm border-0">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center py-2">
                <span><i class="bi bi-envelope-check me-2"></i>Email Sending Report</span>
                <button type="button" class="btn-close btn-close-white" onclick="this.closest('.card').remove()"></button>
            </div>
            <div class="card-body p-0" style="max-height: 260px; overflow-y: auto;">
                <table class="table table-sm table-striped mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Guest</th>
                            <th>Email</th>
                            <th>Status</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($_SESSION['email_results'] as $er): ?>
                            <tr>
                                <td><?= htmlspecialchars($er['name']) ?></td>
                                <td><?= htmlspecialchars($er['email']) ?></td>
                                <td>
                                    <?php if ($er['status'] === 'sent'): ?>
                                        <span class="badge bg-success">Sent</span>
                                    <?php elseif ($er['status'] === 'skipped'): ?>
                                        <span class="badge bg-warning text-dark">Skipped</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger">Failed</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-muted"><?= htmlspecialchars($er['reason']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php unset($_SESSION['email_results']); ?>
    <?php endif; ?>
    
    <div class="page-header">
        <div class="d-flex flex-wrap justify-content-between align-items-center">
            <h3 class="mb-0"><i class="bi bi-people-fill me-2"></i>Guest Registrations</h3>
            <form method="get" class="filter-box d-flex gap-2 align-items-center flex-wrap">
                <label for="year" class="form-label mb-0 text-white"><i class="bi bi-calendar3 me-1"></i>Year</label>
                <select id="year" name="year" class="form-select" style="min-width: 190px;" onchange="this.form.submit()">
                    <option value="">All Years</option>
                    <?php foreach ($available_years as $year): ?>
                        <option value="<?= htmlspecialchars($year) ?>" <?= $selected_year === $year ? 'selected' : '' ?>>
                            <?= htmlspecialchars($year) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <label for="activity" class="form-label mb-0 text-white ms-3"><i class="bi bi-bookmark-fill me-1"></i>Activity</label>
                <select id="activity" name="activity" class="form-select" style="min-width: 250px;" onchange="this.form.submit()">
                    <option value="0">All Activities</option>
                    <?php foreach ($activities_list as $act): ?>
                        <option value="<?= $act['activity_profile_id'] ?>" <?= $selected_activity === intval($act['activity_profile_id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($act['title']) ?> (<?= date('M j, Y', strtotime($act['event_date'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <?php if ($selected_year || $selected_activity): ?>
                    <a href="view_guest_registrations.php" class="btn btn-light btn-sm ms-2">
                        <i class="bi bi-x-circle me-1"></i>Clear
                    </a>
                <?php endif; ?>

                <button type="button" class="btn btn-success btn-sm ms-2" onclick="openSendEmailModal(0, '', <?= $selected_activity ?>)">
                    <i class="bi bi-envelope-fill me-1"></i>Send Certificates by Email
                </button>
            </form>
        </div>
    </div>
    
    <?php
    // Build query for guests from guest_qa table
    $guests_query = "
        SELECT 
            g.id,
            g.guest_name,
            g.place_working,
            g.email,
            g.scientifi_title,
            g.academic_rank,
            g.scientific_title_file,
            g.type_id,
            g.role,
            g.point,
            ap.title AS activity_title,
            ap.event_date,
            ap.academic_year,
            t.type_name
        FROM guest_qa g
        JOIN qa_activity_profiles ap ON g.activity_profile_id = ap.activity_profile_id
        LEFT JOIN qa_activity_types t ON g.type_id = t.type_id
        WHERE 1=1
    ";
    
    if ($selected_year) {
        $guests_query .= " AND ap.academic_year = '" . $conn->real_escape_string($selected_year) . "'";
    }
    
    if ($selected_activity > 0) {
        $guests_query .= " AND g.activity_profile_id = " . intval($selected_activity);
    }
    
    $guests_query .= " ORDER BY g.id DESC";
    
    $guests_result = $conn->query($guests_query);
    
    // Calculate statistics
    $total_guests = $guests_result->num_rows;
    $with_title = 0;
    $without_title = 0;
    
    $guests_data = [];
    while ($row = $guests_result->fetch_assoc()) {
        // Use the new column structure directly
        $row['full_name'] = $row['guest_name'];
        $row['place_of_working'] = $row['place_working'];
        $row['has_scientific_title'] = intval($row['scientifi_title'] ?? 0);
        
        $guests_data[] = $row;
        
        if ($row['has_scientific_title']) {
            $with_title++;
        } else {
            $without_title++;
        }
    }
    ?>
    
    <div class="stats-container">
        <div class="stat-card">
            <div class="stat-icon" style="color: #667eea;"><i class="bi bi-people-fill"></i></div>
            <div class="stat-value"><?= $total_guests ?></div>
            <div class="stat-label">Total Guests</div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon" style="color: #11998e;"><i class="bi bi-mortarboard-fill"></i></div>
            <div class="stat-value"><?= $with_title ?></div>
            <div class="stat-label">With Scientific Title</div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon" style="color: #f093fb;"><i class="bi bi-person-fill"></i></div>
            <div class="stat-value"><?= $without_title ?></div>
            <div class="stat-label">Without Scientific Title</div>
        </div>
    </div>
    
    <div class="table-container">
        <h4 class="mb-2" style="font-weight: 700; color: #2c3e50; font-size: 1.1rem;">
            <i class="bi bi-table me-2"></i>Guest List
            <?php if ($selected_year): ?>
                <span class="badge bg-info ms-2"><?= htmlspecialchars($selected_year) ?></span>
            <?php endif; ?>
        </h4>
        
        <div class="table-responsive">
            <table class="table table-bordered table-striped w-100" id="guestsTable">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Full Name</th>
                        <th>Place of Working</th>
                        <th>Email</th>
                        <th>Scientific Title</th>
                        <th>Academic Rank</th>
                        <th>Document</th>
                        <th>Activity</th>
                        <th>Event Date</th>
                        <th>Type</th>
                        <th>Role</th>
                        <th>Points</th>
                        <th>Certificate</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($guests_data as $guest): ?>
                        <tr>
                            <td><?= $guest['id'] ?></td>
                            <td><strong><?= htmlspecialchars($guest['full_name']) ?></strong></td>
                            <td><?= htmlspecialchars($guest['place_of_working']) ?></td>
                            <td>
                                <?php if ($guest['email']): ?>
                                    <a href="mailto:<?= htmlspecialchars($guest['email']) ?>"><?= htmlspecialchars($guest['email']) ?></a>
                                <?php else: ?>
                                    <span class="text-muted">N/A</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($guest['has_scientific_title']): ?>
                                    <span class="badge bg-success">Yes</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">No</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($guest['academic_rank']): ?>
                                    <span class="badge bg-primary"><?= htmlspecialchars($guest['academic_rank']) ?></span>
                                <?php else: ?>
                                    <span class="text-muted">N/A</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($guest['scientific_title_file'] && file_exists($guest['scientific_title_file'])): ?>
                                    <a href="<?= htmlspecialchars($guest['scientific_title_file']) ?>" target="_blank" class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-file-earmark-arrow-down"></i> View
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted">No file</span>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($guest['activity_title']) ?></td>
                            <td><?= date('M j, Y', strtotime($guest['event_date'])) ?></td>
                            <td><span class="badge bg-info"><?= htmlspecialchars($guest['type_name'] ?? 'N/A') ?></span></td>
                            <td><span class="badge bg-<?= $guest['role'] === 'active' ? 'success' : 'secondary' ?>"><?= ucfirst($guest['role']) ?></span></td>
                            <td><strong><?= $guest['point'] ?></strong></td>
                            <td>
                                <div class="action-btns">
                                    <button class="btn-action" style="background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); color: white;" onclick="window.open('generate_guest_certificate.php?id=<?= $guest['id'] ?>', '_blank')">
                                        <i class="bi bi-printer-fill"></i> Print
                                    </button>
                                    <?php if (!empty($guest['email'])): ?>
                                        <button class="btn-action" style="background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); color: white;" onclick="openSendEmailModal(<?= $guest['id'] ?>, '<?= htmlspecialchars($guest['full_name'], ENT_QUOTES) ?>', 0)">
                                            <i class="bi bi-envelope-fill"></i> Email
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <div class="action-btns">
                                    <button class="btn-action btn-edit" onclick="editGuest(<?= htmlspecialchars(json_encode($guest), ENT_QUOTES, 'UTF-8') ?>)">
                                        <i class="bi bi-pencil-square"></i> Edit
                                    </button>
                                    <button class="btn-action btn-delete" onclick="deleteGuest(<?= $guest['id'] ?>, '<?= htmlspecialchars($guest['full_name'], ENT_QUOTES) ?>')">
                                        <i class="bi bi-trash-fill"></i> Delete
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div id="editModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3><i class="bi bi-pencil-square me-2"></i>Edit Guest Registration</h3>
            <button class="modal-close" onclick="closeModal()">&times;</button>
        </div>
        <form id="editForm" method="POST">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="guest_id" id="edit_guest_id">
            
            <div class="modal-body">
                <div class="form-group-modal">
                    <label class="form-label-modal">Full Name</label>
                    <input type="text" name="full_name" id="edit_full_name" class="form-control-modal" required>
                </div>
                
                <div class="form-group-modal">
                    <label class="form-label-modal">Place of Working</label>
                    <input type="text" name="place_working" id="edit_place_working" class="form-control-modal" required>
                </div>
                
                <div class="form-group-modal">
                    <label class="form-label-modal">Email</label>
                    <input type="email" name="email" id="edit_email" class="form-control-modal" required>
                </div>
                
                <div class="form-group-modal">
                    <div class="checkbox-group-modal">
                        <input type="checkbox" name="scientifi_title" id="edit_scientifi_title" value="1">
                        <label for="edit_scientifi_title">Has Scientific Title</label>
                    </div>
                    
                    <div id="edit_academic_rank_group" style="display: none;">
                        <label class="form-label-modal">Academic Rank</label>
                        <select name="academic_rank" id="edit_academic_rank" class="form-select-modal">
                            <option value="">-- Select Rank --</option>
                            <option value="Assist Lecturer">Assist Lecturer</option>
                            <option value="Lecturer">Lecturer</option>
                            <option value="Assist Prof">Assist Prof</option>
                            <option value="Prof">Prof</option>
                        </select>
                    </div>
                </div>
            </div>
            
            <div class="modal-footer">
                <button type="button" class="btn-modal btn-cancel" onclick="closeModal()">Cancel</button>
                <button type="submit" class="btn-modal btn-save">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Send Certificates by Email Modal -->
<div id="sendEmailModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3><i class="bi bi-envelope-fill me-2"></i><span id="sendEmailModalTitle">Send Certificates by Email</span></h3>
            <button class="modal-close" onclick="closeSendEmailModal()">&times;</button>
        </div>
        <form id="sendEmailForm" method="POST">
            <input type="hidden" name="action" value="send_certificates">
            <input type="hidden" name="guest_id" id="email_guest_id" value="0">

            <div class="modal-body">
                <div class="form-group-modal" id="email_activity_group">
                    <label class="form-label-modal">Activity</label>
                    <select name="activity_profile_id" id="email_activity_id" class="form-select-modal">
                        <option value="0">All Activities</option>
                        <?php foreach ($activities_list as $act): ?>
                            <option value="<?= $act['activity_profile_id'] ?>">
                                <?= htmlspecialchars($act['title']) ?> (<?= date('M j, Y', strtotime($act['event_date'])) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group-modal">
                    <label class="form-label-modal">Subject</label>
                    <input type="text" name="subject" id="email_subject" class="form-control-modal" value="Certificate of Participation - 1st Scientific and Medical Forum" required>
                </div>

                <div class="form-group-modal">
                    <label class="form-label-modal">Message</label>
                    <textarea name="message" id="email_message" class="form-control-modal" rows="7" required>Dear Participant,

Thank you for your participation in the 1st Scientific and Medical Forum of FTVI. Please find attached your Certificate of Attendance.

Sincerely,
Directorate of Scientific Affairs & Quality Assurance
Fam Technical and Vocational Institute (FTVI)</textarea>
                    <small class="text-muted">You can use <code>{guest_name}</code> and <code>{activity_title}</code> placeholders.</small>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-modal btn-cancel" onclick="closeSendEmailModal()">Cancel</button>
                <button type="submit" class="btn-modal btn-save" id="sendEmailSubmitBtn">
                    <i class="bi bi-send-fill me-1"></i>Send Certificates
                </button>
            </div>
        </form>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>

<script>
// Edit Guest Function
function editGuest(guest) {
    document.getElementById('edit_guest_id').value = guest.id;
    document.getElementById('edit_full_name').value = guest.full_name;
    document.getElementById('edit_place_working').value = guest.place_of_working;
    document.getElementById('edit_email').value = guest.email;
    
    const scientifiTitle = document.getElementById('edit_scientifi_title');
    const academicRankGroup = document.getElementById('edit_academic_rank_group');
    const academicRankSelect = document.getElementById('edit_academic_rank');
    
    if (guest.has_scientific_title) {
        scientifiTitle.checked = true;
        academicRankGroup.style.display = 'block';
        academicRankSelect.value = guest.academic_rank || '';
    } else {
        scientifiTitle.checked = false;
        academicRankGroup.style.display = 'none';
        academicRankSelect.value = '';
    }
    
    document.getElementById('editModal').style.display = 'block';
}

// Delete Guest Function
function deleteGuest(id, name) {
    if (confirm('Are you sure you want to delete the registration for "' + name + '"?\n\nThis action cannot be undone.')) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.innerHTML = '<input type="hidden" name="action" value="delete"><input type="hidden" name="guest_id" value="' + id + '">';
        document.body.appendChild(form);
        form.submit();
    }
}

// Close Modal Function
function closeModal() {
    document.getElementById('editModal').style.display = 'none';
}

// Open Send Email Modal
function openSendEmailModal(guestId, guestName, activityId) {
    document.getElementById('email_guest_id').value = guestId || 0;
    const activityGroup = document.getElementById('email_activity_group');
    const activitySelect = document.getElementById('email_activity_id');
    const modalTitle = document.getElementById('sendEmailModalTitle');

    if (guestId > 0) {
        activityGroup.style.display = 'none';
        modalTitle.textContent = 'Send Certificate to ' + guestName;
    } else {
        activityGroup.style.display = 'block';
        activitySelect.value = activityId || 0;
        modalTitle.textContent = 'Send Certificates by Email';
    }

    document.getElementById('sendEmailModal').style.display = 'block';
}

// Close Send Email Modal
function closeSendEmailModal() {
    document.getElementById('sendEmailModal').style.display = 'none';
}

// Toggle academic rank field in edit modal
document.getElementById('edit_scientifi_title').addEventListener('change', function() {
    const academicRankGroup = document.getElementById('edit_academic_rank_group');
    const academicRankSelect = document.getElementById('edit_academic_rank');
    
    if (this.checked) {
        academicRankGroup.style.display = 'block';
    } else {
        academicRankGroup.style.display = 'none';
        academicRankSelect.value = '';
    }
});

// Close modal when clicking outside
window.onclick = function(event) {
    const editModal = document.getElementById('editModal');
    const sendEmailModal = document.getElementById('sendEmailModal');
    if (event.target == editModal) {
        closeModal();
    }
    if (event.target == sendEmailModal) {
        closeSendEmailModal();
    }
}

$(document).ready(function() {
    const exportTitle = 'Guest Registrations<?= $selected_year ? " - " . $selected_year : "" ?>';
    
    $('#guestsTable').DataTable({
        responsive: true,
        ordering: true,
        searching: true,
        paging: true,
        lengthChange: true,
        pageLength: 25,
        dom: 'Bfrtip',
        buttons: [
            { extend: 'copy', className: 'btn btn-light btn-sm', title: exportTitle },
            { extend: 'csv', className: 'btn btn-light btn-sm', title: exportTitle },
            { extend: 'excel', className: 'btn btn-light btn-sm', title: exportTitle },
            { extend: 'pdf', className: 'btn btn-light btn-sm', title: exportTitle, orientation: 'landscape', pageSize: 'A4' },
            { extend: 'print', className: 'btn btn-light btn-sm', title: exportTitle }
        ],
        language: {
            search: "Search:",
            lengthMenu: "Show _MENU_ entries",
            info: "Showing _START_ to _END_ of _TOTAL_ guests",
            infoEmpty: "No guests to show",
            infoFiltered: "(filtered from _MAX_ total guests)"
        },
        order: [[0, 'desc']] // Sort by ID descending (most recent first)
    });
});
</script>

<?php include 'footer.php'; ?>
