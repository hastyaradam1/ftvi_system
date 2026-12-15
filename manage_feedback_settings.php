<?php
session_start();

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role_id']) || !in_array((int) $_SESSION['role_id'], [4, 6, 7], true)) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

function settings_column_exists(mysqli $conn, string $column_name): bool
{
    $escaped_column = $conn->real_escape_string($column_name);
    $check_result = $conn->query("SHOW COLUMNS FROM settings LIKE '{$escaped_column}'");
    if (!$check_result) {
        return false;
    }

    $column_exists = $check_result->num_rows > 0;
    $check_result->close();

    return $column_exists;
}

function ensure_feedback_stage_columns(mysqli $conn): void
{
    $required_columns = [
        'student_feedback_stage1_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_feedback_stage1_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'student_feedback_stage2_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_feedback_stage2_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'student_certificate_stage1_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_certificate_stage1_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => 'student_feedback_results_stage1_visible'
        ],
        'student_certificate_stage2_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_certificate_stage2_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => 'student_feedback_results_stage2_visible'
        ],
        'student_conditional_pass_stage1_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_conditional_pass_stage1_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'student_conditional_pass_stage2_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_conditional_pass_stage2_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'show_rank_1st_attempt' => [
            'alter' => "ALTER TABLE settings ADD COLUMN show_rank_1st_attempt TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'show_rank_2nd_attempt' => [
            'alter' => "ALTER TABLE settings ADD COLUMN show_rank_2nd_attempt TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'dean_name' => [
            'alter' => "ALTER TABLE settings ADD COLUMN dean_name VARCHAR(255) DEFAULT ''",
            'legacy' => null
        ],
        'registrar_name' => [
            'alter' => "ALTER TABLE settings ADD COLUMN registrar_name VARCHAR(255) DEFAULT ''",
            'legacy' => null
        ],
        'dean_title' => [
            'alter' => "ALTER TABLE settings ADD COLUMN dean_title VARCHAR(255) DEFAULT ''",
            'legacy' => null
        ],
        'registrar_title' => [
            'alter' => "ALTER TABLE settings ADD COLUMN registrar_title VARCHAR(255) DEFAULT ''",
            'legacy' => null
        ]
    ];

    foreach ($required_columns as $column_name => $config) {
        if (!settings_column_exists($conn, $column_name)) {
            $conn->query($config['alter']);

            if (!empty($config['legacy']) && settings_column_exists($conn, $config['legacy'])) {
                $conn->query("UPDATE settings SET `{$column_name}` = `{$config['legacy']}`");
            }
        }
    }
}

ensure_feedback_stage_columns($conn);

$role_id = (int) $_SESSION['role_id'];
$dashboard_map = [
    4 => 'supervisor_dashboard.php',
    6 => 'grades_admin_dashboard.php',
    7 => 'quality_assurance.php'
];
$back_link = $dashboard_map[$role_id] ?? 'index.php';

$user_name = 'User';
$user_stmt = $conn->prepare("SELECT username FROM users WHERE user_id = ?");
if ($user_stmt) {
    $user_stmt->bind_param("i", $_SESSION['user_id']);
    $user_stmt->execute();
    $user_row = $user_stmt->get_result()->fetch_assoc();
    if ($user_row && !empty($user_row['username'])) {
        $user_name = $user_row['username'];
    }
    $user_stmt->close();
}

$success = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $teacher_feedback_visibility = isset($_POST['is_teacher_show_feedback']) ? (int) $_POST['is_teacher_show_feedback'] : 0;
    $teacher_feedback_visibility = $teacher_feedback_visibility === 1 ? 1 : 0;
    $student_feedback_stage1_visible = isset($_POST['student_feedback_stage1_visible']) ? (int) $_POST['student_feedback_stage1_visible'] : 1;
    $student_feedback_stage1_visible = $student_feedback_stage1_visible === 0 ? 0 : 1;
    $student_feedback_stage2_visible = isset($_POST['student_feedback_stage2_visible']) ? (int) $_POST['student_feedback_stage2_visible'] : 1;
    $student_feedback_stage2_visible = $student_feedback_stage2_visible === 0 ? 0 : 1;
    $student_certificate_stage1_visible = isset($_POST['student_certificate_stage1_visible']) ? (int) $_POST['student_certificate_stage1_visible'] : 1;
    $student_certificate_stage1_visible = $student_certificate_stage1_visible === 0 ? 0 : 1;
    $student_certificate_stage2_visible = isset($_POST['student_certificate_stage2_visible']) ? (int) $_POST['student_certificate_stage2_visible'] : 1;
    $student_certificate_stage2_visible = $student_certificate_stage2_visible === 0 ? 0 : 1;
    $student_conditional_pass_stage1_visible = isset($_POST['student_conditional_pass_stage1_visible']) ? (int) $_POST['student_conditional_pass_stage1_visible'] : 1;
    $student_conditional_pass_stage1_visible = $student_conditional_pass_stage1_visible === 0 ? 0 : 1;
    $student_conditional_pass_stage2_visible = isset($_POST['student_conditional_pass_stage2_visible']) ? (int) $_POST['student_conditional_pass_stage2_visible'] : 1;
    $student_conditional_pass_stage2_visible = $student_conditional_pass_stage2_visible === 0 ? 0 : 1;
    $show_rank_1st_attempt = isset($_POST['show_rank_1st_attempt']) ? (int) $_POST['show_rank_1st_attempt'] : 1;
    $show_rank_1st_attempt = $show_rank_1st_attempt === 0 ? 0 : 1;
    $show_rank_2nd_attempt = isset($_POST['show_rank_2nd_attempt']) ? (int) $_POST['show_rank_2nd_attempt'] : 1;
    $show_rank_2nd_attempt = $show_rank_2nd_attempt === 0 ? 0 : 1;
    $dean_name = isset($_POST['dean_name']) ? $_POST['dean_name'] : '';
    $registrar_name = isset($_POST['registrar_name']) ? $_POST['registrar_name'] : '';
    $dean_title = isset($_POST['dean_title']) ? $_POST['dean_title'] : '';
    $registrar_title = isset($_POST['registrar_title']) ? $_POST['registrar_title'] : '';

    try {
        $count_result = $conn->query("SELECT COUNT(*) AS total FROM settings");
        $count_row = $count_result ? $count_result->fetch_assoc() : null;
        $settings_count = $count_row ? (int) $count_row['total'] : 0;

        if ($settings_count > 0) {
            $update_stmt = $conn->prepare("UPDATE settings SET is_teacher_show_feedback = ?, student_feedback_stage1_visible = ?, student_feedback_stage2_visible = ?, student_certificate_stage1_visible = ?, student_certificate_stage2_visible = ?, student_conditional_pass_stage1_visible = ?, student_conditional_pass_stage2_visible = ?, show_rank_1st_attempt = ?, show_rank_2nd_attempt = ?, dean_name = ?, registrar_name = ?, dean_title = ?, registrar_title = ?");
            if ($update_stmt) {
                $update_stmt->bind_param("iiiiiiiiissss", $teacher_feedback_visibility, $student_feedback_stage1_visible, $student_feedback_stage2_visible, $student_certificate_stage1_visible, $student_certificate_stage2_visible, $student_conditional_pass_stage1_visible, $student_conditional_pass_stage2_visible, $show_rank_1st_attempt, $show_rank_2nd_attempt, $dean_name, $registrar_name, $dean_title, $registrar_title);
                $success = $update_stmt->execute();
                if (!$success) {
                    $error = $update_stmt->error;
                }
                $update_stmt->close();
            } else {
                $error = $conn->error;
            }
        } else {
            $insert_stmt = $conn->prepare("INSERT INTO settings (is_teacher_show_feedback, student_feedback_stage1_visible, student_feedback_stage2_visible, student_certificate_stage1_visible, student_certificate_stage2_visible, student_conditional_pass_stage1_visible, student_conditional_pass_stage2_visible, show_rank_1st_attempt, show_rank_2nd_attempt, dean_name, registrar_name, dean_title, registrar_title) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            if ($insert_stmt) {
                $insert_stmt->bind_param("iiiiiiiiissss", $teacher_feedback_visibility, $student_feedback_stage1_visible, $student_feedback_stage2_visible, $student_certificate_stage1_visible, $student_certificate_stage2_visible, $student_conditional_pass_stage1_visible, $student_conditional_pass_stage2_visible, $show_rank_1st_attempt, $show_rank_2nd_attempt, $dean_name, $registrar_name, $dean_title, $registrar_title);
                $success = $insert_stmt->execute();
                if (!$success) {
                    $error = $insert_stmt->error;
                }
                $insert_stmt->close();
            } else {
                $error = $conn->error;
            }
        }
    } catch (mysqli_sql_exception $e) {
        $error = $e->getMessage();
    }

    if (isset($_POST['calendar_academic_year'])) {
        $cal_year = $_POST['calendar_academic_year'];
        $start_from = $_POST['start_from'];
        $end_to = $_POST['end_to'];
        if (!empty($cal_year) && !empty($start_from) && !empty($end_to)) {
            $cal_stmt = $conn->prepare("UPDATE qa_calendar SET start_from = ?, end_to = ? WHERE academic_year = ?");
            $cal_stmt->bind_param("sss", $start_from, $end_to, $cal_year);
            $cal_stmt->execute();
            $cal_stmt->close();
        }
    }
}

$current_settings = [
    'is_teacher_show_feedback' => 0,
    'student_feedback_stage1_visible' => 1,
    'student_feedback_stage2_visible' => 1,
    'student_certificate_stage1_visible' => 1,
    'student_certificate_stage2_visible' => 1,
    'student_conditional_pass_stage1_visible' => 1,
    'student_conditional_pass_stage2_visible' => 1,
    'show_rank_1st_attempt' => 1,
    'show_rank_2nd_attempt' => 1,
    'dean_name' => '',
    'registrar_name' => '',
    'dean_title' => '',
    'registrar_title' => ''
];
$settings_stmt = $conn->prepare("SELECT is_teacher_show_feedback, student_feedback_stage1_visible, student_feedback_stage2_visible, student_certificate_stage1_visible, student_certificate_stage2_visible, student_conditional_pass_stage1_visible, student_conditional_pass_stage2_visible, show_rank_1st_attempt, show_rank_2nd_attempt, dean_name, registrar_name, dean_title, registrar_title FROM settings LIMIT 1");
if ($settings_stmt) {
    $settings_stmt->execute();
    $settings_row = $settings_stmt->get_result()->fetch_assoc();
    if ($settings_row) {
        $current_settings['is_teacher_show_feedback'] = isset($settings_row['is_teacher_show_feedback']) ? (int) $settings_row['is_teacher_show_feedback'] : 0;
        $current_settings['student_feedback_stage1_visible'] = isset($settings_row['student_feedback_stage1_visible']) ? (int) $settings_row['student_feedback_stage1_visible'] : 1;
        $current_settings['student_feedback_stage2_visible'] = isset($settings_row['student_feedback_stage2_visible']) ? (int) $settings_row['student_feedback_stage2_visible'] : 1;
        $current_settings['student_certificate_stage1_visible'] = isset($settings_row['student_certificate_stage1_visible']) ? (int) $settings_row['student_certificate_stage1_visible'] : 1;
        $current_settings['student_certificate_stage2_visible'] = isset($settings_row['student_certificate_stage2_visible']) ? (int) $settings_row['student_certificate_stage2_visible'] : 1;
        $current_settings['student_conditional_pass_stage1_visible'] = isset($settings_row['student_conditional_pass_stage1_visible']) ? (int) $settings_row['student_conditional_pass_stage1_visible'] : 1;
        $current_settings['student_conditional_pass_stage2_visible'] = isset($settings_row['student_conditional_pass_stage2_visible']) ? (int) $settings_row['student_conditional_pass_stage2_visible'] : 1;
        $current_settings['show_rank_1st_attempt'] = isset($settings_row['show_rank_1st_attempt']) ? (int) $settings_row['show_rank_1st_attempt'] : 1;
        $current_settings['show_rank_2nd_attempt'] = isset($settings_row['show_rank_2nd_attempt']) ? (int) $settings_row['show_rank_2nd_attempt'] : 1;
        $current_settings['dean_name'] = isset($settings_row['dean_name']) ? $settings_row['dean_name'] : '';
        $current_settings['registrar_name'] = isset($settings_row['registrar_name']) ? $settings_row['registrar_name'] : '';
        $current_settings['dean_title'] = isset($settings_row['dean_title']) ? $settings_row['dean_title'] : '';
        $current_settings['registrar_title'] = isset($settings_row['registrar_title']) ? $settings_row['registrar_title'] : '';
    }
    $settings_stmt->close();
}

$calendar_data = [];
$cal_result = $conn->query("SELECT * FROM qa_calendar ORDER BY academic_year ASC");
if ($cal_result) {
    while ($cal_row = $cal_result->fetch_assoc()) {
        $calendar_data[] = $cal_row;
    }
}

$current_calendar = $calendar_data[0] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Feedback Settings</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-[linear-gradient(135deg,#eef2ff_0%,#f8fafc_45%,#ecfeff_100%)] text-slate-800">
    <div class="mx-auto max-w-5xl px-4 py-10 sm:px-6 lg:px-8">
        <div class="overflow-hidden rounded-[30px] border border-white/70 bg-slate-900 text-white shadow-2xl shadow-slate-300/60">
            <div class="bg-[radial-gradient(circle_at_top_right,rgba(56,189,248,0.35),transparent_35%),radial-gradient(circle_at_bottom_left,rgba(251,191,36,0.28),transparent_30%)] px-8 py-10">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p class="mb-3 inline-flex rounded-full border border-white/20 bg-white/10 px-3 py-1 text-xs font-semibold uppercase tracking-[0.28em] text-cyan-200">System Settings</p>
                        <h1 class="text-3xl font-black tracking-tight sm:text-4xl">Manage Feedback Visibility</h1>
                        <p class="mt-3 max-w-2xl text-sm leading-6 text-slate-200 sm:text-base">Control feedback access, student feedback cards, and stage-based visibility settings from one place.</p>
                    </div>
                    <div class="rounded-3xl border border-white/15 bg-white/10 px-5 py-4 backdrop-blur">
                        <p class="text-xs uppercase tracking-[0.25em] text-slate-300">Signed in</p>
                        <p class="mt-1 text-xl font-bold"><?= htmlspecialchars($user_name) ?></p>
                    </div>
                </div>
            </div>
        </div>

        <div class="mt-8">
            <div class="rounded-[28px] border border-slate-200 bg-white/90 p-6 shadow-xl shadow-slate-200/70 backdrop-blur">
                <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-2xl font-bold text-slate-900">Feedback Access</h2>
                        <p class="text-sm text-slate-500">Choose whether teachers should see the feedback results feature.</p>
                    </div>
                    <a href="<?= htmlspecialchars($back_link) ?>" class="rounded-full border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-600 transition hover:border-slate-400 hover:bg-slate-50">Back</a>
                </div>

                <?php if ($success): ?>
                    <div class="mb-5 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">
                        Settings updated successfully.
                    </div>
                <?php elseif ($error !== ''): ?>
                    <div class="mb-5 rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">
                        Unable to save settings: <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" class="space-y-5">
                    <div class="rounded-[24px] border border-slate-200 bg-slate-50 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Show Teacher Feedback Results</h3>
                                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">When enabled, teachers can see the `Feedback Results` option and open the results page. When disabled, the option is hidden and direct access is blocked.</p>
                            </div>
                            <div class="rounded-full px-4 py-2 text-sm font-bold <?= $current_settings['is_teacher_show_feedback'] === 1 ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600' ?>">
                                <?= $current_settings['is_teacher_show_feedback'] === 1 ? 'Currently Enabled' : 'Currently Disabled' ?>
                            </div>
                        </div>

                        <div class="mt-5 grid gap-4 sm:grid-cols-2">
                            <label data-setting-card="1" class="cursor-pointer rounded-[22px] border p-4 transition <?= $current_settings['is_teacher_show_feedback'] === 1 ? 'border-emerald-400 bg-emerald-50' : 'border-slate-200 bg-white hover:border-slate-300' ?>">
                                <input type="radio" name="is_teacher_show_feedback" value="1" class="sr-only" <?= $current_settings['is_teacher_show_feedback'] === 1 ? 'checked' : '' ?>>
                                <span class="block text-sm font-semibold uppercase tracking-[0.2em] text-emerald-600">Enabled</span>
                                <span class="mt-2 block text-lg font-bold text-slate-900">Teachers can view feedback results</span>
                                <span class="mt-2 block text-sm text-slate-500">Shows the dashboard option and allows access to the results page.</span>
                            </label>

                            <label data-setting-card="0" class="cursor-pointer rounded-[22px] border p-4 transition <?= $current_settings['is_teacher_show_feedback'] === 0 ? 'border-rose-400 bg-rose-50' : 'border-slate-200 bg-white hover:border-slate-300' ?>">
                                <input type="radio" name="is_teacher_show_feedback" value="0" class="sr-only" <?= $current_settings['is_teacher_show_feedback'] === 0 ? 'checked' : '' ?>>
                                <span class="block text-sm font-semibold uppercase tracking-[0.2em] text-rose-600">Disabled</span>
                                <span class="mt-2 block text-lg font-bold text-slate-900">Teachers cannot view feedback results</span>
                                <span class="mt-2 block text-sm text-slate-500">Hides the dashboard option and redirects direct page visits.</span>
                            </label>
                        </div>
                    </div>

                    <div class="rounded-[24px] border border-slate-200 bg-slate-50 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Student Feedback Card Visibility</h3>
                                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">Choose whether the student feedback card should appear for Stage 1 and Stage 2 students. Hidden stages are also blocked from opening the feedback page directly.</p>
                            </div>
                        </div>

                        <div class="mt-5 grid gap-4 md:grid-cols-2">
                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="student_feedback_stage1_visible" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Stage 1</label>
                                <select id="student_feedback_stage1_visible" name="student_feedback_stage1_visible" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <option value="1" <?= $current_settings['student_feedback_stage1_visible'] === 1 ? 'selected' : '' ?>>Visible</option>
                                    <option value="0" <?= $current_settings['student_feedback_stage1_visible'] === 0 ? 'selected' : '' ?>>Hidden</option>
                                </select>
                            </div>

                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="student_feedback_stage2_visible" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Stage 2</label>
                                <select id="student_feedback_stage2_visible" name="student_feedback_stage2_visible" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <option value="1" <?= $current_settings['student_feedback_stage2_visible'] === 1 ? 'selected' : '' ?>>Visible</option>
                                    <option value="0" <?= $current_settings['student_feedback_stage2_visible'] === 0 ? 'selected' : '' ?>>Hidden</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-[24px] border border-slate-200 bg-slate-50 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Student Certificate Card Visibility</h3>
                                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">Control whether the `My Certificate` card should appear on the student dashboard for Stage 1 and Stage 2 students. Hidden stages are also blocked from opening the certificate page directly.</p>
                            </div>
                        </div>

                        <div class="mt-5 grid gap-4 md:grid-cols-2">
                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="student_certificate_stage1_visible" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Stage 1</label>
                                <select id="student_certificate_stage1_visible" name="student_certificate_stage1_visible" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <option value="1" <?= $current_settings['student_certificate_stage1_visible'] === 1 ? 'selected' : '' ?>>Visible</option>
                                    <option value="0" <?= $current_settings['student_certificate_stage1_visible'] === 0 ? 'selected' : '' ?>>Hidden</option>
                                </select>
                            </div>

                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="student_certificate_stage2_visible" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Stage 2</label>
                                <select id="student_certificate_stage2_visible" name="student_certificate_stage2_visible" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <option value="1" <?= $current_settings['student_certificate_stage2_visible'] === 1 ? 'selected' : '' ?>>Visible</option>
                                    <option value="0" <?= $current_settings['student_certificate_stage2_visible'] === 0 ? 'selected' : '' ?>>Hidden</option>
                                </select>
                            </div>
                        </div>
                    
                    <div class="rounded-[24px] border border-slate-200 bg-slate-50 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Conditional Pass</h3>
                                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">Control whether the `Conditional Pass` card should appear on the student dashboard for Stage 1 and Stage 2 students. Hidden stages are also blocked from opening the conditional pass page directly.</p>
                            </div>
                        </div>

                        <div class="mt-5 grid gap-4 md:grid-cols-2">
                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="student_conditional_pass_stage1_visible" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Stage 1</label>
                                <select id="student_conditional_pass_stage1_visible" name="student_conditional_pass_stage1_visible" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <option value="1" <?= $current_settings['student_conditional_pass_stage1_visible'] === 1 ? 'selected' : '' ?>>Visible</option>
                                    <option value="0" <?= $current_settings['student_conditional_pass_stage1_visible'] === 0 ? 'selected' : '' ?>>Hidden</option>
                                </select>
                            </div>

                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="student_conditional_pass_stage2_visible" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Stage 2</label>
                                <select id="student_conditional_pass_stage2_visible" name="student_conditional_pass_stage2_visible" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <option value="1" <?= $current_settings['student_conditional_pass_stage2_visible'] === 1 ? 'selected' : '' ?>>Visible</option>
                                    <option value="0" <?= $current_settings['student_conditional_pass_stage2_visible'] === 0 ? 'selected' : '' ?>>Hidden</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    
                    <div class="rounded-[24px] border border-slate-200 bg-slate-50 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Rank Visibility</h3>
                                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">Control whether the student rank should be displayed on their certificate for 1st and 2nd attempts.</p>
                            </div>
                        </div>

                        <div class="mt-5 grid gap-4 md:grid-cols-2">
                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="show_rank_1st_attempt" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Show Rank 1st Attempt</label>
                                <select id="show_rank_1st_attempt" name="show_rank_1st_attempt" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <option value="1" <?= $current_settings['show_rank_1st_attempt'] === 1 ? 'selected' : '' ?>>Show</option>
                                    <option value="0" <?= $current_settings['show_rank_1st_attempt'] === 0 ? 'selected' : '' ?>>Hide</option>
                                </select>
                            </div>

                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="show_rank_2nd_attempt" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Show Rank 2nd Attempt</label>
                                <select id="show_rank_2nd_attempt" name="show_rank_2nd_attempt" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <option value="1" <?= $current_settings['show_rank_2nd_attempt'] === 1 ? 'selected' : '' ?>>Show</option>
                                    <option value="0" <?= $current_settings['show_rank_2nd_attempt'] === 0 ? 'selected' : '' ?>>Hide</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    </div>

                    <div class="rounded-[24px] border border-slate-200 bg-slate-50 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Certificate Signatures</h3>
                                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">Configure the names of the Dean and General Registrar to be printed on transcripts and certificates.</p>
                            </div>
                        </div>

                        <div class="mt-5 grid gap-4 md:grid-cols-2">
                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="dean_name" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Dean Name</label>
                                <input type="text" id="dean_name" name="dean_name" value="<?= htmlspecialchars($current_settings['dean_name']) ?>" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white" placeholder="e.g. Dr. John Doe">
                                
                                <label for="dean_title" class="mt-4 block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Dean Title</label>
                                <input type="text" id="dean_title" name="dean_title" value="<?= htmlspecialchars($current_settings['dean_title']) ?>" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white" placeholder="e.g. Dean of Institute">
                            </div>

                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="registrar_name" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">General Registrar Name</label>
                                <input type="text" id="registrar_name" name="registrar_name" value="<?= htmlspecialchars($current_settings['registrar_name']) ?>" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white" placeholder="e.g. Jane Smith">

                                <label for="registrar_title" class="mt-4 block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Registrar Title</label>
                                <input type="text" id="registrar_title" name="registrar_title" value="<?= htmlspecialchars($current_settings['registrar_title']) ?>" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white" placeholder="e.g. General Registrar">
                            </div>
                        </div>
                    </div>

                    <div class="rounded-[24px] border border-slate-200 bg-slate-50 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Academic Calendar</h3>
                                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">Set the start and end dates for each academic year.</p>
                            </div>
                        </div>

                        <div class="mt-5 grid gap-4 md:grid-cols-3">
                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="calendar_academic_year" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Academic Year</label>
                                <select id="calendar_academic_year" name="calendar_academic_year" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                                    <?php foreach ($calendar_data as $cal): ?>
                                        <option value="<?= htmlspecialchars($cal['academic_year']) ?>"><?= htmlspecialchars($cal['academic_year']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="start_from" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">Start From</label>
                                <input type="date" id="start_from" name="start_from" value="<?= htmlspecialchars($current_calendar['start_from'] ?? '') ?>" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                            </div>

                            <div class="rounded-[22px] border border-slate-200 bg-white p-4">
                                <label for="end_to" class="block text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">End To</label>
                                <input type="date" id="end_to" name="end_to" value="<?= htmlspecialchars($current_calendar['end_to'] ?? '') ?>" class="mt-3 w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 outline-none transition focus:border-sky-400 focus:bg-white">
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap justify-end gap-3">
                        <a href="<?= htmlspecialchars($back_link) ?>" class="rounded-full border border-slate-300 px-5 py-3 text-sm font-semibold text-slate-600 transition hover:border-slate-400 hover:bg-slate-50">Cancel</a>
                        <button type="submit" class="rounded-full bg-slate-900 px-6 py-3 text-sm font-semibold text-white shadow-lg shadow-slate-300 transition hover:-translate-y-0.5 hover:bg-slate-800">Save settings</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        const settingCards = document.querySelectorAll('[data-setting-card]');
        const settingInputs = document.querySelectorAll('input[name="is_teacher_show_feedback"]');

        function updateSettingCardStyles() {
            settingCards.forEach((card) => {
                const value = card.getAttribute('data-setting-card');
                const isSelected = [...settingInputs].some((input) => input.value === value && input.checked);

                card.classList.remove('border-emerald-400', 'bg-emerald-50', 'border-rose-400', 'bg-rose-50', 'border-slate-200', 'bg-white', 'hover:border-slate-300');

                if (value === '1' && isSelected) {
                    card.classList.add('border-emerald-400', 'bg-emerald-50');
                } else if (value === '0' && isSelected) {
                    card.classList.add('border-rose-400', 'bg-rose-50');
                } else {
                    card.classList.add('border-slate-200', 'bg-white', 'hover:border-slate-300');
                }
            });
        }

        settingInputs.forEach((input) => {
            input.addEventListener('change', updateSettingCardStyles);
        });

        updateSettingCardStyles();

        const calYearSelect = document.getElementById('calendar_academic_year');
        const startFromInput = document.getElementById('start_from');
        const endToInput = document.getElementById('end_to');

        const calendarData = <?= json_encode($calendar_data) ?>;

        function updateCalendarDates() {
            const selected = calendarData.find(c => c.academic_year === calYearSelect.value);
            if (selected) {
                startFromInput.value = selected.start_from;
                endToInput.value = selected.end_to;
            }
        }

        if (calYearSelect) {
            calYearSelect.addEventListener('change', updateCalendarDates);
        }
    </script>
</body>
</html>
