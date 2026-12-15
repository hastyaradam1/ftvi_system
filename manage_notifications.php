<?php
// Manage Notifications - CRUD for admins and managers

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Restrict access to roles: 1,4,6,7
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1,4,6,7])) {
    header('Location: index.php');
    exit();
}

require_once 'db_connection.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];

function post($k) { return isset($_POST[$k]) ? trim($_POST[$k]) : null; }

// Handle actions: create, edit, delete
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $errors[] = 'Invalid CSRF token.';
    } else {
        $action = post('action');

        if ($action === 'delete' && isset($_POST['notification_id'])) {
            $nid = (int)$_POST['notification_id'];
            $d = $conn->prepare('DELETE FROM notifications WHERE notification_id = ?');
            if ($d) { $d->bind_param('i', $nid); $d->execute(); $d->close(); }
            header('Location: manage_notifications.php'); exit();
        }

        // collect common fields
        $title = post('title');
        $message = post('message');
        $link = post('link') !== '' ? post('link') : null;
        $type = post('type') !== '' ? post('type') : 'info';
        // user_id should be the currently logged-in user (creator)
        $user_id = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $department_id = ($v = post('department_id')) === null || $v === '' ? null : (int)$v;
        $stage_id = ($v = post('stage_id')) === null || $v === '' ? null : (int)$v;
        $priority = ($v = post('priority')) === null || $v === '' ? 0 : (int)$v;
        // `is_read` column removed from schema; per-user reads are tracked in `notification_reads`
        // Convert HTML5 datetime-local (YYYY-MM-DDTHH:MM) to SQL DATETIME (YYYY-MM-DD HH:MM:SS)
        $expires_at = post('expires_at') !== '' ? str_replace('T', ' ', post('expires_at')) . ':00' : null;

        if (empty($title) || empty($message)) {
            $errors[] = 'Title and message are required.';
        }

        if (empty($errors)) {
            if ($action === 'edit' && !empty($_POST['notification_id'])) {
                $nid = (int)$_POST['notification_id'];
                // Do not overwrite original creator or the read-count; update other fields only
                $u = $conn->prepare('UPDATE notifications SET title = ?, message = ?, link = ?, type = ?, department_id = ?, stage_id = ?, priority = ?, expires_at = ? WHERE notification_id = ?');
                if ($u) {
                    $u->bind_param('ssssiiisi', $title, $message, $link, $type, $department_id, $stage_id, $priority, $expires_at, $nid);
                    $u->execute();
                    $u->close();
                }
                header('Location: manage_notifications.php'); exit();
            }

            // create
            // create: set is_read = 0 (no students have read it yet)
                $i = $conn->prepare('INSERT INTO notifications (user_id, type, title, message, link, department_id, stage_id, priority, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
            if ($i) {
                $i->bind_param('issssiiis', $user_id, $type, $title, $message, $link, $department_id, $stage_id, $priority, $expires_at);
                $i->execute();
                $i->close();
            }
            header('Location: manage_notifications.php'); exit();
        }
    }
}

// Fetch notifications
$notifications = [];
// include per-notification read counts from notification_reads
$s = $conn->prepare('SELECT n.notification_id, n.user_id, n.type, n.title, n.message, n.link, n.department_id, n.stage_id, n.priority, n.expires_at, n.created_at,
                 (SELECT COUNT(*) FROM notification_reads nr WHERE nr.notification_id = n.notification_id) AS read_count
             FROM notifications n
             ORDER BY n.priority DESC, n.created_at DESC');
if ($s) { $s->execute(); $res = $s->get_result(); $notifications = $res->fetch_all(MYSQLI_ASSOC); $s->close(); }

// Fetch departments for dropdowns
$departments = [];
$dept_rs = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
if ($dept_rs) {
    while ($r = $dept_rs->fetch_assoc()) { $departments[] = $r; }
}

// build quick lookup map for department names
$dept_map = [];
foreach ($departments as $d) { $dept_map[$d['department_id']] = $d['department_name']; }

include 'header.php';
include 'navbar.php';
?>

<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manage Notifications</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="p-3">
<div class="container">
    <h1 class="mb-3">Manage Notifications</h1>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
            <?php foreach ($errors as $e) echo htmlspecialchars($e) . '<br>'; ?>
        </div>
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-body">
            <h5 class="card-title">Create Notification</h5>
            <form method="post" class="row g-2">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="create">
                <div class="col-md-6">
                    <label class="form-label">Title</label>
                    <input name="title" class="form-control" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Type</label>
                    <input name="type" class="form-control" value="info">
                </div>
                <div class="col-12">
                    <label class="form-label">Message</label>
                    <textarea name="message" class="form-control" rows="3" required></textarea>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Link (optional)</label>
                    <input name="link" class="form-control">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Department</label>
                    <select name="department_id" class="form-select">
                        <option value="">-- All Departments --</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo $dept['department_id']; ?>"><?php echo htmlspecialchars($dept['department_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Stage</label>
                    <select name="stage_id" class="form-select">
                        <option value="">-- All Stages --</option>
                        <option value="1">1</option>
                        <option value="2">2</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Priority</label>
                    <input name="priority" type="number" value="0" class="form-control">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Expires At</label>
                    <input type="datetime-local" name="expires_at" class="form-control">
                </div>
                <div class="col-12">
                    <button class="btn btn-primary">Create</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <h5 class="card-title">Notifications</h5>
            <div class="table-responsive">
                <table class="table table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Title</th>
                            <th>Type</th>
                            <th>Department</th>
                            <th>Stage</th>
                            <th>Priority</th>
                            <th>Read</th>
                            <th>Expires At</th>
                            <th>Created At</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($notifications)): ?>
                        <tr>
                            <td colspan="10" class="text-center">There is not any notification to show</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($notifications as $n): ?>
                        <tr>
                            <td><?php echo (int)$n['notification_id']; ?></td>
                            <td><?php echo htmlspecialchars($n['title']); ?></td>
                            <td><?php echo htmlspecialchars($n['type']); ?></td>
                            <td><?php
                                if (!empty($n['department_id']) && isset($dept_map[$n['department_id']])) echo htmlspecialchars($dept_map[$n['department_id']]);
                                elseif (!empty($n['department_id'])) echo 'Dept: ' . (int)$n['department_id'];
                                else echo 'All';
                                ?></td>
                            <td><?php echo !empty($n['stage_id']) ? htmlspecialchars((string)$n['stage_id']) : 'All'; ?></td>
                            <td><?php echo (int)$n['priority']; ?></td>
                            <td><?php echo isset($n['read_count']) ? (int)$n['read_count'] : 0; ?></td>
                            <td><?php echo htmlspecialchars($n['expires_at']); ?></td>
                            <td><?php echo htmlspecialchars($n['created_at']); ?></td>
                            <td>
                                <button class="btn btn-sm btn-secondary" data-bs-toggle="modal" data-bs-target="#editModal<?php echo (int)$n['notification_id']; ?>">Edit</button>
                                <form method="post" style="display:inline-block" onsubmit="return confirm('Delete this notification?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="notification_id" value="<?php echo (int)$n['notification_id']; ?>">
                                    <button class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </td>
                        </tr>

                        <!-- Edit Modal -->
                        <div class="modal fade" id="editModal<?php echo (int)$n['notification_id']; ?>" tabindex="-1" aria-hidden="true">
                          <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                              <div class="modal-header">
                                <h5 class="modal-title">Edit Notification #<?php echo (int)$n['notification_id']; ?></h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                              </div>
                              <form method="post">
                              <div class="modal-body">
                                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                  <input type="hidden" name="action" value="edit">
                                  <input type="hidden" name="notification_id" value="<?php echo (int)$n['notification_id']; ?>">
                                  <div class="mb-2">
                                      <label class="form-label">Title</label>
                                      <input name="title" class="form-control" value="<?php echo htmlspecialchars($n['title']); ?>" required>
                                  </div>
                                  <div class="mb-2">
                                      <label class="form-label">Message</label>
                                      <textarea name="message" class="form-control" rows="3" required><?php echo htmlspecialchars($n['message']); ?></textarea>
                                  </div>
                                  <div class="row">
                                    <div class="col-md-3 mb-2"><label class="form-label">Type</label><input name="type" class="form-control" value="<?php echo htmlspecialchars($n['type']); ?>"></div>
                                    <div class="col-md-3 mb-2"><label class="form-label">Link</label><input name="link" class="form-control" value="<?php echo htmlspecialchars($n['link']); ?>"></div>
                                    <div class="col-md-2 mb-2"><label class="form-label">Priority</label><input name="priority" type="number" class="form-control" value="<?php echo (int)$n['priority']; ?>"></div>
                                    <div class="col-md-4 mb-2"><label class="form-label">Related Table</label><input name="related_table" class="form-control" value="<?php echo htmlspecialchars($n['related_table']); ?>"></div>
                                    <div class="col-md-3 mb-2">
                                        <label class="form-label">Department</label>
                                        <select name="department_id" class="form-select">
                                            <option value="">-- All Departments --</option>
                                            <?php foreach ($departments as $dept): ?>
                                                <option value="<?php echo $dept['department_id']; ?>" <?php echo ($n['department_id'] == $dept['department_id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($dept['department_name']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3 mb-2">
                                        <label class="form-label">Stage</label>
                                        <select name="stage_id" class="form-select">
                                            <option value="">-- All Stages --</option>
                                            <option value="1" <?php echo ($n['stage_id'] == '1') ? 'selected' : ''; ?>>1</option>
                                            <option value="2" <?php echo ($n['stage_id'] == '2') ? 'selected' : ''; ?>>2</option>
                                        </select>
                                    </div>
                                    <div class="col-12 mb-2"><label class="form-label">Expires At</label><input type="datetime-local" name="expires_at" class="form-control" value="<?php echo ($n['expires_at']) ? date('Y-m-d\\TH:i', strtotime($n['expires_at'])) : ''; ?>"></div>
                                  </div>
                              </div>
                              <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                <button class="btn btn-primary">Save changes</button>
                              </div>
                              </form>
                            </div>
                          </div>
                        </div>

                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
