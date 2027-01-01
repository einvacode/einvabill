<?php
/**
 * Portal Karyawan & Teknisi (PWA Mobile-First):
 * - Absensi Wajah (kamera live + fallback file capture, GPS opsional)
 * - Pengajuan & pelacakan status Reimbursement (Menunggu / Disetujui / Dibayar / Ditolak)
 * - Daftar Kontrak Kerja PKWT / PKWTT pribadi
 */
$u_id = (int)($_SESSION['user_id'] ?? 0);
$u_role = (string)($_SESSION['user_role'] ?? 'guest');
$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);

if ($u_id <= 0 || !in_array($u_role, ['teknisi', 'collector'], true)) {
    echo "<div class='ui-card p-10 text-center'><h2 class='m-0 text-xl font-bold'>Akses ditolak</h2></div>";
    return;
}

$action = (string)($_GET['action'] ?? '');
$tab = in_array($_GET['tab'] ?? '', ['attendance', 'leave', 'wage', 'kasbon', 'overtime', 'reimbursement', 'contract'], true) ? $_GET['tab'] : 'attendance';
$hrd_cfg = hrd_settings_get($db, $tenant_id);
$today = date('Y-m-d');
$att_dir_fs = __DIR__ . '/../../public/uploads/hrd/attendance';
$reimb_dir_fs = __DIR__ . '/../../public/uploads/hrd/reimbursements';

// ---------------------------------------------------------------------
// POST Handlers (before HTML output)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'clock_in') {
    $redir = 'index.php?page=staff_portal&tab=attendance';
    $st_chk = $db->prepare("SELECT * FROM hrd_attendances WHERE tenant_id = ? AND user_id = ? AND work_date = ? LIMIT 1");
    $st_chk->execute([$tenant_id, $u_id, $today]);
    $existing = $st_chk->fetch(PDO::FETCH_ASSOC);
    if ($existing && !empty($existing['clock_in_at'])) {
        header('Location: ' . $redir . '&err=' . urlencode('Anda sudah melakukan absen masuk hari ini.'));
        exit;
    }

    $is_field_duty = (!empty($hrd_cfg['allow_field_attendance']) && !empty($_POST['is_field_duty'])) ? 1 : 0;
    $field_location = mb_substr(trim((string)($_POST['field_location'] ?? '')), 0, 180);
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 250);

    $photo_rel = null;
    $face_b64 = trim((string)($_POST['face_photo_data'] ?? ''));
    if ($face_b64 !== '') {
        $up = hrd_save_base64_photo($face_b64, $att_dir_fs, 'in_' . $u_id);
        if (!$up['ok']) {
            header('Location: ' . $redir . '&err=' . urlencode($up['error']));
            exit;
        }
        $photo_rel = 'public/uploads/hrd/attendance/' . $up['filename'];
    } elseif (isset($_FILES['face_photo']) && $_FILES['face_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $up = save_uploaded_image($_FILES['face_photo'], $att_dir_fs, 'in_' . $u_id, 800);
        if (!$up['ok']) {
            header('Location: ' . $redir . '&err=' . urlencode('Foto wajah: ' . $up['error']));
            exit;
        }
        $photo_rel = 'public/uploads/hrd/attendance/' . $up['filename'];
    } elseif (!empty($hrd_cfg['require_face_photo']) || $is_field_duty === 1) {
        $msg_photo = $is_field_duty === 1
            ? 'Absen tugas lapangan wajib mengambil foto wajah di lokasi.'
            : 'Foto wajah wajib diambil sebelum absen masuk.';
        header('Location: ' . $redir . '&err=' . urlencode($msg_photo));
        exit;
    }

    $lat = trim((string)($_POST['lat'] ?? ''));
    $lng = trim((string)($_POST['lng'] ?? ''));
    $acc = is_numeric($_POST['accuracy'] ?? null) ? (float)$_POST['accuracy'] : null;
    $has_gps = ($lat !== '' && $lng !== '' && is_numeric($lat) && is_numeric($lng));

    if ((!$has_gps) && (!empty($hrd_cfg['require_gps']) || $is_field_duty === 1)) {
        hrd_unlink_upload($photo_rel, 'attendance');
        $msg_gps = $is_field_duty === 1
            ? 'Absen tugas lapangan wajib mengaktifkan lokasi GPS agar titik pelanggan terekam.'
            : 'Lokasi GPS wajib aktif untuk melakukan absensi.';
        header('Location: ' . $redir . '&err=' . urlencode($msg_gps));
        exit;
    }

    if ($is_field_duty === 1) {
        if (mb_strlen($field_location) < 3) {
            hrd_unlink_upload($photo_rel, 'attendance');
            header('Location: ' . $redir . '&err=' . urlencode('Isi nama pelanggan / lokasi tugas lapangan terlebih dahulu.'));
            exit;
        }
        if (mb_strlen($note) < 5) {
            hrd_unlink_upload($photo_rel, 'attendance');
            header('Location: ' . $redir . '&err=' . urlencode('Isi keterangan gangguan / alasan tugas lapangan minimal 5 karakter.'));
            exit;
        }
    }

    $distance_m = null;
    $office_lat = trim((string)($hrd_cfg['office_lat'] ?? ''));
    $office_lng = trim((string)($hrd_cfg['office_lng'] ?? ''));
    $office_radius = (int)($hrd_cfg['office_radius_m'] ?? 0);
    if ($has_gps && $office_lat !== '' && $office_lng !== '' && is_numeric($office_lat) && is_numeric($office_lng)) {
        $distance_m = hrd_haversine_meters((float)$lat, (float)$lng, (float)$office_lat, (float)$office_lng);
        if (!$is_field_duty && $office_radius > 0 && $distance_m > $office_radius) {
            hrd_unlink_upload($photo_rel, 'attendance');
            header('Location: ' . $redir . '&err=' . urlencode('Jarak Anda ' . round($distance_m) . ' m dari titik kantor (batas maksimal ' . $office_radius . ' m).'));
            exit;
        }
    }

    $now_str = date('Y-m-d H:i:s');
    $now_ts = strtotime($now_str);
    $sched_ts = strtotime($today . ' ' . ($hrd_cfg['work_start'] ?? '08:00') . ':00');
    $tol_sec = max(0, (int)($hrd_cfg['late_tolerance_minutes'] ?? 15)) * 60;
    $late_minutes = ($now_ts > ($sched_ts + $tol_sec)) ? (int)ceil(($now_ts - $sched_ts) / 60) : 0;
    $status = $late_minutes > 0 ? 'Terlambat' : 'Hadir';
    $field_verify_status = $is_field_duty ? 'Menunggu' : '';

    if ($existing) {
        $db->prepare("
            UPDATE hrd_attendances
            SET clock_in_at = ?, clock_in_photo = ?, clock_in_lat = ?, clock_in_lng = ?,
                clock_in_accuracy = ?, clock_in_distance_m = ?, clock_in_note = ?,
                status = ?, late_minutes = ?,
                is_field_duty = ?, field_location = ?, field_verify_status = ?,
                field_verified_by = NULL, field_verified_at = NULL, field_verify_note = NULL
            WHERE id = ? AND tenant_id = ? AND user_id = ?
        ")->execute([
            $now_str, $photo_rel, $has_gps ? $lat : null, $has_gps ? $lng : null,
            $acc, $distance_m, $note, $status, $late_minutes,
            $is_field_duty, $is_field_duty ? $field_location : null, $field_verify_status,
            (int)$existing['id'], $tenant_id, $u_id,
        ]);
    } else {
        $db->prepare("
            INSERT INTO hrd_attendances (
                tenant_id, user_id, work_date, clock_in_at, clock_in_photo,
                clock_in_lat, clock_in_lng, clock_in_accuracy, clock_in_distance_m,
                clock_in_note, status, late_minutes,
                is_field_duty, field_location, field_verify_status,
                field_verified_by, field_verified_at, field_verify_note,
                created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?)
        ")->execute([
            $tenant_id, $u_id, $today, $now_str, $photo_rel,
            $has_gps ? $lat : null, $has_gps ? $lng : null, $acc, $distance_m,
            $note, $status, $late_minutes,
            $is_field_duty, $is_field_duty ? $field_location : null, $field_verify_status,
            $now_str,
        ]);
    }

    header('Location: ' . $redir . '&msg=' . ($is_field_duty ? 'clock_in_field_ok' : 'clock_in_ok'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'clock_out') {
    $redir = 'index.php?page=staff_portal&tab=attendance';
    $st_chk = $db->prepare("SELECT * FROM hrd_attendances WHERE tenant_id = ? AND user_id = ? AND work_date = ? LIMIT 1");
    $st_chk->execute([$tenant_id, $u_id, $today]);
    $existing = $st_chk->fetch(PDO::FETCH_ASSOC);

    if (!$existing || empty($existing['clock_in_at'])) {
        header('Location: ' . $redir . '&err=' . urlencode('Anda belum melakukan absen masuk hari ini.'));
        exit;
    }
    if (!empty($existing['clock_out_at'])) {
        header('Location: ' . $redir . '&err=' . urlencode('Anda sudah melakukan absen pulang hari ini.'));
        exit;
    }

    $photo_rel = null;
    $face_b64 = trim((string)($_POST['face_photo_data'] ?? ''));
    if ($face_b64 !== '') {
        $up = hrd_save_base64_photo($face_b64, $att_dir_fs, 'out_' . $u_id);
        if (!$up['ok']) {
            header('Location: ' . $redir . '&err=' . urlencode($up['error']));
            exit;
        }
        $photo_rel = 'public/uploads/hrd/attendance/' . $up['filename'];
    } elseif (isset($_FILES['face_photo']) && $_FILES['face_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $up = save_uploaded_image($_FILES['face_photo'], $att_dir_fs, 'out_' . $u_id, 800);
        if (!$up['ok']) {
            header('Location: ' . $redir . '&err=' . urlencode('Foto wajah: ' . $up['error']));
            exit;
        }
        $photo_rel = 'public/uploads/hrd/attendance/' . $up['filename'];
    } elseif (!empty($hrd_cfg['require_face_photo'])) {
        header('Location: ' . $redir . '&err=' . urlencode('Foto wajah wajib diambil sebelum absen pulang.'));
        exit;
    }

    $lat = trim((string)($_POST['lat'] ?? ''));
    $lng = trim((string)($_POST['lng'] ?? ''));
    $has_gps = ($lat !== '' && $lng !== '' && is_numeric($lat) && is_numeric($lng));
    if (!empty($hrd_cfg['require_gps']) && !$has_gps) {
        hrd_unlink_upload($photo_rel, 'attendance');
        header('Location: ' . $redir . '&err=' . urlencode('Lokasi GPS wajib aktif untuk melakukan absen pulang.'));
        exit;
    }

    $now_str = date('Y-m-d H:i:s');
    $work_minutes = max(0, (int)round((strtotime($now_str) - strtotime($existing['clock_in_at'])) / 60));
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 250);

    $db->prepare("
        UPDATE hrd_attendances
        SET clock_out_at = ?, clock_out_photo = ?, clock_out_lat = ?, clock_out_lng = ?,
            clock_out_note = ?, work_minutes = ?
        WHERE id = ? AND tenant_id = ? AND user_id = ?
    ")->execute([
        $now_str, $photo_rel, $has_gps ? $lat : null, $has_gps ? $lng : null,
        $note, $work_minutes, (int)$existing['id'], $tenant_id, $u_id,
    ]);

    header('Location: ' . $redir . '&msg=clock_out_ok');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'submit_reimbursement') {
    $redir = 'index.php?page=staff_portal&tab=reimbursement';
    $expense_date = trim((string)($_POST['expense_date'] ?? $today));
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $expense_date, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) {
        header('Location: ' . $redir . '&err=' . urlencode('Tanggal pengeluaran tidak valid.'));
        exit;
    }

    $category = mb_substr(trim((string)($_POST['category'] ?? '')), 0, 80);
    if ($category === '') $category = 'Lainnya';

    $amount = (float)preg_replace('/[^0-9.]/', '', (string)($_POST['amount'] ?? 0));
    if ($amount <= 0) {
        header('Location: ' . $redir . '&err=' . urlencode('Nominal reimbursement harus lebih dari 0.'));
        exit;
    }

    $description = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 500);
    if ($description === '') {
        header('Location: ' . $redir . '&err=' . urlencode('Keterangan pengeluaran wajib diisi.'));
        exit;
    }

    $receipt_rel = null;
    if (isset($_FILES['receipt']) && $_FILES['receipt']['error'] !== UPLOAD_ERR_NO_FILE) {
        $up = save_uploaded_image($_FILES['receipt'], $reimb_dir_fs, 'reimb_' . $u_id, 1400);
        if (!$up['ok']) {
            header('Location: ' . $redir . '&err=' . urlencode('Foto struk: ' . $up['error']));
            exit;
        }
        $receipt_rel = 'public/uploads/hrd/reimbursements/' . $up['filename'];
    }

    $now_str = date('Y-m-d H:i:s');
    $db->prepare("
        INSERT INTO hrd_reimbursements (
            tenant_id, user_id, expense_date, category, amount, description,
            receipt_path, status, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, 'Menunggu', ?, ?)
    ")->execute([$tenant_id, $u_id, $expense_date, $category, $amount, $description, $receipt_rel, $now_str, $now_str]);

    header('Location: ' . $redir . '&msg=reimb_submitted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'cancel_reimbursement') {
    $redir = 'index.php?page=staff_portal&tab=reimbursement';
    $rid = intval($_POST['id'] ?? 0);
    if ($rid > 0) {
        $st_r = $db->prepare("SELECT id, status, receipt_path FROM hrd_reimbursements WHERE id = ? AND tenant_id = ? AND user_id = ? LIMIT 1");
        $st_r->execute([$rid, $tenant_id, $u_id]);
        $row_r = $st_r->fetch(PDO::FETCH_ASSOC);
        if ($row_r && $row_r['status'] === 'Menunggu') {
            hrd_unlink_upload($row_r['receipt_path'] ?? null, 'reimbursements');
            $db->prepare("DELETE FROM hrd_reimbursements WHERE id = ? AND tenant_id = ? AND user_id = ?")->execute([$rid, $tenant_id, $u_id]);
            header('Location: ' . $redir . '&msg=reimb_cancelled');
            exit;
        }
    }
    header('Location: ' . $redir . '&err=' . urlencode('Pengajuan tidak dapat dibatalkan karena sudah diproses.'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'submit_leave_request') {
    $redir = 'index.php?page=staff_portal&tab=leave';
    $leave_type = trim((string)($_POST['leave_type'] ?? 'Libur'));
    if (!in_array($leave_type, ['Libur', 'Cuti', 'Izin', 'Sakit'], true)) {
        header('Location: ' . $redir . '&err=' . urlencode('Jenis pengajuan tidak valid.'));
        exit;
    }

    $start_date = trim((string)($_POST['start_date'] ?? ''));
    $end_date = trim((string)($_POST['end_date'] ?? ''));
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $start_date, $sm) || !checkdate((int)$sm[2], (int)$sm[3], (int)$sm[1])
        || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $end_date, $em) || !checkdate((int)$em[2], (int)$em[3], (int)$em[1])) {
        header('Location: ' . $redir . '&err=' . urlencode('Tanggal mulai atau selesai tidak valid.'));
        exit;
    }
    if ($end_date < $start_date) {
        header('Location: ' . $redir . '&err=' . urlencode('Tanggal selesai harus sama atau lebih besar dari tanggal mulai.'));
        exit;
    }

    $s_dt = new DateTimeImmutable($start_date);
    $e_dt = new DateTimeImmutable($end_date);
    $total_days = ((int)$s_dt->diff($e_dt)->days) + 1;
    if ($total_days > 14) {
        header('Location: ' . $redir . '&err=' . urlencode('Maksimal 14 hari per satu kali pengajuan.'));
        exit;
    }

    $reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 500);
    if ($reason === '') {
        header('Location: ' . $redir . '&err=' . urlencode('Alasan pengajuan wajib diisi.'));
        exit;
    }

    if ($leave_type === 'Libur') {
        $weeks_count = [];
        for ($cur = $s_dt; $cur <= $e_dt; $cur = $cur->modify('+1 day')) {
            $d_str = $cur->format('Y-m-d');
            $wk = hrd_iso_week_bounds($d_str);
            $wk_key = $wk['start'];
            $weeks_count[$wk_key] = ($weeks_count[$wk_key] ?? 0) + 1;
        }
        foreach ($weeks_count as $wk_start => $req_days) {
            $sum_wk = hrd_employee_leave_summary($db, $tenant_id, $u_id, $wk_start);
            $used_plus_pending = $sum_wk['weekly_off_used'] + $sum_wk['weekly_off_pending'];
            if (($used_plus_pending + $req_days) > $sum_wk['weekly_off_quota']) {
                header('Location: ' . $redir . '&err=' . urlencode('Jatah libur minggu ' . hrd_format_date_id($sum_wk['week_start']) . ' s/d ' . hrd_format_date_id($sum_wk['week_end']) . ' hanya ' . $sum_wk['weekly_off_quota'] . 'x/minggu (terpakai ' . $sum_wk['weekly_off_used'] . ', menunggu ' . $sum_wk['weekly_off_pending'] . ').'));
                exit;
            }
        }
    } elseif ($leave_type === 'Cuti') {
        $years_count = [];
        for ($cur = $s_dt; $cur <= $e_dt; $cur = $cur->modify('+1 day')) {
            $yr = $cur->format('Y');
            $years_count[$yr] = ($years_count[$yr] ?? 0) + 1;
        }
        foreach ($years_count as $yr => $req_days) {
            $sum_yr = hrd_employee_leave_summary($db, $tenant_id, $u_id, $yr . '-01-01');
            $used_plus_pending = $sum_yr['annual_leave_used'] + $sum_yr['annual_leave_pending'];
            if (($used_plus_pending + $req_days) > $sum_yr['annual_leave_quota']) {
                header('Location: ' . $redir . '&err=' . urlencode('Jatah cuti tahun ' . $yr . ' tersisa ' . max(0, $sum_yr['annual_leave_quota'] - $used_plus_pending) . ' hari dari kuota ' . $sum_yr['annual_leave_quota'] . ' hari/tahun.'));
                exit;
            }
        }
    }

    $now_str = date('Y-m-d H:i:s');
    $db->prepare("
        INSERT INTO hrd_leave_requests (
            tenant_id, user_id, leave_type, start_date, end_date, total_days,
            reason, status, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, 'Menunggu', ?, ?)
    ")->execute([$tenant_id, $u_id, $leave_type, $start_date, $end_date, $total_days, $reason, $now_str, $now_str]);

    header('Location: ' . $redir . '&msg=leave_submitted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'cancel_leave_request') {
    $redir = 'index.php?page=staff_portal&tab=leave';
    $lid = intval($_POST['id'] ?? 0);
    if ($lid > 0) {
        $st_l = $db->prepare("SELECT id, status FROM hrd_leave_requests WHERE id = ? AND tenant_id = ? AND user_id = ? LIMIT 1");
        $st_l->execute([$lid, $tenant_id, $u_id]);
        $row_l = $st_l->fetch(PDO::FETCH_ASSOC);
        if ($row_l && $row_l['status'] === 'Menunggu') {
            $db->prepare("DELETE FROM hrd_leave_requests WHERE id = ? AND tenant_id = ? AND user_id = ?")->execute([$lid, $tenant_id, $u_id]);
            header('Location: ' . $redir . '&msg=leave_cancelled');
            exit;
        }
    }
    header('Location: ' . $redir . '&err=' . urlencode('Pengajuan tidak dapat dibatalkan.'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'submit_kasbon') {
    $redir = 'index.php?page=staff_portal&tab=kasbon';
    $res = hrd_kasbon_create($db, $tenant_id, [
        'user_id' => $u_id,
        'request_date' => date('Y-m-d'),
        'amount' => $_POST['amount'] ?? 0,
        'installment_months' => $_POST['installment_months'] ?? 1,
        'reason' => $_POST['reason'] ?? '',
    ], $u_id, false);
    if (empty($res['ok'])) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error'] ?? 'Gagal mengajukan kasbon.'));
        exit;
    }
    header('Location: ' . $redir . '&msg=kasbon_submitted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'cancel_kasbon') {
    $redir = 'index.php?page=staff_portal&tab=kasbon';
    $kid = intval($_POST['id'] ?? 0);
    if ($kid > 0) {
        $st_k = $db->prepare("SELECT id, status FROM hrd_cash_advances WHERE id = ? AND tenant_id = ? AND user_id = ? LIMIT 1");
        $st_k->execute([$kid, $tenant_id, $u_id]);
        $row_k = $st_k->fetch(PDO::FETCH_ASSOC);
        if ($row_k && $row_k['status'] === 'Menunggu') {
            $db->prepare("DELETE FROM hrd_cash_advances WHERE id = ? AND tenant_id = ? AND user_id = ?")->execute([$kid, $tenant_id, $u_id]);
            header('Location: ' . $redir . '&msg=kasbon_cancelled');
            exit;
        }
    }
    header('Location: ' . $redir . '&err=' . urlencode('Pengajuan kasbon tidak dapat dibatalkan.'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'submit_overtime') {
    $redir = 'index.php?page=staff_portal&tab=overtime';
    $res = hrd_overtime_create($db, $tenant_id, [
        'user_id' => $u_id,
        'work_date' => $_POST['work_date'] ?? date('Y-m-d'),
        'day_type' => $_POST['day_type'] ?? 'weekday',
        'start_time' => $_POST['start_time'] ?? '',
        'end_time' => $_POST['end_time'] ?? '',
        'hours' => $_POST['hours'] ?? '',
        'reason' => $_POST['reason'] ?? '',
    ], $u_id, false);
    if (empty($res['ok'])) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error'] ?? 'Gagal mengajukan lembur.'));
        exit;
    }
    header('Location: ' . $redir . '&msg=ot_submitted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'cancel_overtime') {
    $redir = 'index.php?page=staff_portal&tab=overtime';
    $oid = intval($_POST['id'] ?? 0);
    if ($oid > 0) {
        $st_o = $db->prepare("SELECT id, status FROM hrd_overtimes WHERE id = ? AND tenant_id = ? AND user_id = ? LIMIT 1");
        $st_o->execute([$oid, $tenant_id, $u_id]);
        $row_o = $st_o->fetch(PDO::FETCH_ASSOC);
        if ($row_o && $row_o['status'] === 'Menunggu') {
            $db->prepare("DELETE FROM hrd_overtimes WHERE id = ? AND tenant_id = ? AND user_id = ?")->execute([$oid, $tenant_id, $u_id]);
            header('Location: ' . $redir . '&msg=ot_cancelled');
            exit;
        }
    }
    header('Location: ' . $redir . '&err=' . urlencode('Pengajuan lembur tidak dapat dibatalkan.'));
    exit;
}

// ---------------------------------------------------------------------
// View Data Loading
// ---------------------------------------------------------------------
$flash_err = trim((string)($_GET['err'] ?? ''));

$st_today = $db->prepare("SELECT * FROM hrd_attendances WHERE tenant_id = ? AND user_id = ? AND work_date = ? LIMIT 1");
$st_today->execute([$tenant_id, $u_id, $today]);
$today_att = $st_today->fetch(PDO::FETCH_ASSOC) ?: null;

$month_prefix = date('Y-m') . '%';
$st_att_hist = $db->prepare("SELECT * FROM hrd_attendances WHERE tenant_id = ? AND user_id = ? AND work_date LIKE ? ORDER BY work_date DESC LIMIT 31");
$st_att_hist->execute([$tenant_id, $u_id, $month_prefix]);
$att_history = $st_att_hist->fetchAll(PDO::FETCH_ASSOC);

$reimb_filter = trim((string)($_GET['status'] ?? ''));
$reimb_sql = "
    SELECT r.*, u_rev.name AS reviewer_name, u_pay.name AS payer_name, ca.name AS account_name
    FROM hrd_reimbursements r
    LEFT JOIN users u_rev ON u_rev.id = r.reviewed_by
    LEFT JOIN users u_pay ON u_pay.id = r.paid_by
    LEFT JOIN cash_accounts ca ON ca.id = r.payment_account_id
    WHERE r.tenant_id = ? AND r.user_id = ?
";
$reimb_params = [$tenant_id, $u_id];
if (in_array($reimb_filter, ['Menunggu', 'Disetujui', 'Dibayar', 'Ditolak'], true)) {
    $reimb_sql .= " AND r.status = ?";
    $reimb_params[] = $reimb_filter;
}
$reimb_sql .= " ORDER BY r.created_at DESC, r.id DESC LIMIT 100";
$st_reimb = $db->prepare($reimb_sql);
$st_reimb->execute($reimb_params);
$my_reimbursements = $st_reimb->fetchAll(PDO::FETCH_ASSOC);

$st_reimb_sum = $db->prepare("
    SELECT
        SUM(CASE WHEN status = 'Menunggu' THEN 1 ELSE 0 END) AS wait_cnt,
        COALESCE(SUM(CASE WHEN status = 'Menunggu' THEN amount ELSE 0 END), 0) AS wait_amt,
        SUM(CASE WHEN status = 'Disetujui' THEN 1 ELSE 0 END) AS app_cnt,
        COALESCE(SUM(CASE WHEN status = 'Disetujui' THEN amount ELSE 0 END), 0) AS app_amt,
        SUM(CASE WHEN status = 'Dibayar' THEN 1 ELSE 0 END) AS paid_cnt,
        COALESCE(SUM(CASE WHEN status = 'Dibayar' THEN amount ELSE 0 END), 0) AS paid_amt,
        SUM(CASE WHEN status = 'Ditolak' THEN 1 ELSE 0 END) AS rej_cnt
    FROM hrd_reimbursements
    WHERE tenant_id = ? AND user_id = ?
");
$st_reimb_sum->execute([$tenant_id, $u_id]);
$reimb_sum = $st_reimb_sum->fetch(PDO::FETCH_ASSOC) ?: [];

$st_contracts = $db->prepare("SELECT * FROM hrd_contracts WHERE tenant_id = ? AND user_id = ? ORDER BY start_date DESC, id DESC");
$st_contracts->execute([$tenant_id, $u_id]);
$my_contracts = $st_contracts->fetchAll(PDO::FETCH_ASSOC);

$leave_sum = hrd_employee_leave_summary($db, $tenant_id, $u_id);
$active_contract = hrd_employee_active_contract($db, $tenant_id, $u_id);
$my_employee = function_exists('hrd_employee_find_by_user') ? hrd_employee_find_by_user($db, $tenant_id, $u_id) : null;
$my_kasbon_sum = function_exists('hrd_kasbon_employee_summary') ? hrd_kasbon_employee_summary($db, $tenant_id, $my_employee ? (int)$my_employee['id'] : null, $u_id) : ['active_count' => 0, 'total_remaining' => 0.0, 'monthly_deduction' => 0.0, 'pending_count' => 0];
$my_kasbons = [];
$my_kasbon_reps = [];
try {
    $st_kb = $db->prepare("SELECT * FROM hrd_cash_advances WHERE tenant_id = ? AND (user_id = ?" . ($my_employee ? " OR employee_id = " . (int)$my_employee['id'] : "") . ") ORDER BY created_at DESC, id DESC LIMIT 50");
    $st_kb->execute([$tenant_id, $u_id]);
    $my_kasbons = $st_kb->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($my_kasbons)) {
        $kids = array_map('intval', array_column($my_kasbons, 'id'));
        $kph = implode(',', array_fill(0, count($kids), '?'));
        $st_kr = $db->prepare("SELECT * FROM hrd_cash_advance_repayments WHERE tenant_id = ? AND cash_advance_id IN ($kph) ORDER BY payment_date DESC, id DESC");
        $st_kr->execute(array_merge([$tenant_id], $kids));
        foreach ($st_kr->fetchAll(PDO::FETCH_ASSOC) as $kr) {
            $my_kasbon_reps[(int)$kr['cash_advance_id']][] = $kr;
        }
    }
} catch (Exception $e) {}

$my_ot_sum = function_exists('hrd_overtime_month_summary')
    ? hrd_overtime_month_summary($db, $tenant_id, $my_employee ? (int)$my_employee['id'] : null, $u_id)
    : ['approved_count' => 0, 'approved_hours' => 0.0, 'approved_pay' => 0.0, 'pending_count' => 0];
$my_overtimes = [];
try {
    $st_ot = $db->prepare("SELECT * FROM hrd_overtimes WHERE tenant_id = ? AND (user_id = ?" . ($my_employee ? " OR employee_id = " . (int)$my_employee['id'] : "") . ") ORDER BY work_date DESC, id DESC LIMIT 50");
    $st_ot->execute([$tenant_id, $u_id]);
    $my_overtimes = $st_ot->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$st_my_leaves = $db->prepare("
    SELECT l.*, u_rev.name AS reviewer_name
    FROM hrd_leave_requests l
    LEFT JOIN users u_rev ON u_rev.id = l.reviewed_by
    WHERE l.tenant_id = ? AND l.user_id = ?
    ORDER BY l.created_at DESC, l.id DESC
    LIMIT 60
");
$st_my_leaves->execute([$tenant_id, $u_id]);
$my_leaves = $st_my_leaves->fetchAll(PDO::FETCH_ASSOC);

$wage_month = preg_match('/^\d{4}-\d{2}$/', $_GET['month'] ?? '') ? $_GET['month'] : date('Y-m');
$wage_month_prefix = $wage_month . '%';
$my_payslip = hrd_employee_monthly_payslip_estimate(
    $db,
    $tenant_id,
    $my_employee ? (int)$my_employee['id'] : null,
    $u_id,
    $wage_month,
    $my_employee,
    $active_contract
);

$st_month_att = $db->prepare("
    SELECT
        SUM(CASE WHEN status = 'Hadir' THEN 1 ELSE 0 END) AS hadir_n,
        SUM(CASE WHEN status = 'Terlambat' THEN 1 ELSE 0 END) AS telat_n,
        COALESCE(SUM(late_minutes), 0) AS telat_min,
        SUM(CASE WHEN status = 'Libur' THEN 1 ELSE 0 END) AS libur_n,
        SUM(CASE WHEN status = 'Cuti' THEN 1 ELSE 0 END) AS cuti_n,
        SUM(CASE WHEN status IN ('Izin','Sakit') THEN 1 ELSE 0 END) AS izin_n,
        SUM(CASE WHEN status = 'Alpha' THEN 1 ELSE 0 END) AS alpha_n
    FROM hrd_attendances
    WHERE tenant_id = ? AND user_id = ? AND work_date LIKE ?
");
$st_month_att->execute([$tenant_id, $u_id, $wage_month_prefix]);
$month_att_sum = $st_month_att->fetch(PDO::FETCH_ASSOC) ?: [];

$st_month_reimb = $db->prepare("
    SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS amt
    FROM hrd_reimbursements
    WHERE tenant_id = ? AND user_id = ? AND status = 'Dibayar' AND paid_at LIKE ?
");
$st_month_reimb->execute([$tenant_id, $u_id, $wage_month_prefix]);
$month_reimb_paid = $st_month_reimb->fetch(PDO::FETCH_ASSOC) ?: ['cnt' => 0, 'amt' => 0];

$tab_active = 'rounded-sm bg-card px-3 py-1.5 text-sm font-semibold text-foreground shadow-card no-underline';
$tab_idle = 'rounded-sm px-3 py-1.5 text-sm font-medium text-muted-foreground hover:text-foreground no-underline';
?>

<div class="mx-auto max-w-4xl">
    <!-- Header + PWA Install Prompt -->
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="m-0 text-xl font-bold sm:text-2xl">Halo, <?= htmlspecialchars($_SESSION['user_name'] ?? 'Karyawan') ?></h2>
            <p class="m-0 mt-0.5 text-xs text-muted-foreground sm:text-sm">Absensi wajah, pengajuan reimbursement, dan kontrak kerja Anda.</p>
        </div>
        <button type="button" data-pwa-install hidden onclick="pwaInstall()" class="ui-btn ui-btn-sm ui-btn-primary">
            <i class="fas fa-download"></i> Pasang Aplikasi PWA
        </button>
    </div>

    <!-- Navigation tabs -->
    <div class="mb-5 flex w-full flex-wrap gap-1 rounded-md bg-muted p-1 sm:w-fit" role="tablist">
        <a href="index.php?page=staff_portal&tab=attendance" class="flex-1 text-center sm:flex-initial <?= $tab === 'attendance' ? $tab_active : $tab_idle ?>"><i class="fas fa-camera mr-1"></i> Absensi</a>
        <a href="index.php?page=staff_portal&tab=leave" class="flex-1 text-center sm:flex-initial <?= $tab === 'leave' ? $tab_active : $tab_idle ?>"><i class="fas fa-calendar-check mr-1"></i> Libur &amp; Cuti</a>
        <a href="index.php?page=staff_portal&tab=wage" class="flex-1 text-center sm:flex-initial <?= $tab === 'wage' ? $tab_active : $tab_idle ?>"><i class="fas fa-money-bill-wave mr-1"></i> Upah</a>
        <a href="index.php?page=staff_portal&tab=kasbon" class="flex-1 text-center sm:flex-initial <?= $tab === 'kasbon' ? $tab_active : $tab_idle ?>"><i class="fas fa-hand-holding-usd mr-1"></i> Kasbon</a>
        <a href="index.php?page=staff_portal&tab=overtime" class="flex-1 text-center sm:flex-initial <?= $tab === 'overtime' ? $tab_active : $tab_idle ?>"><i class="fas fa-clock mr-1"></i> Lembur</a>
        <a href="index.php?page=staff_portal&tab=reimbursement" class="flex-1 text-center sm:flex-initial <?= $tab === 'reimbursement' ? $tab_active : $tab_idle ?>"><i class="fas fa-receipt mr-1"></i> Reimbursement</a>
        <a href="index.php?page=staff_portal&tab=contract" class="flex-1 text-center sm:flex-initial <?= $tab === 'contract' ? $tab_active : $tab_idle ?>"><i class="fas fa-file-contract mr-1"></i> Kontrak</a>
    </div>

    <?php if ($flash_err !== ''): ?>
        <div class="ui-card mb-5 border-danger/40 p-4 text-sm">
            <span class="font-semibold text-danger">Perhatian:</span> <?= htmlspecialchars($flash_err) ?>
        </div>
    <?php endif; ?>

    <?php if ($tab === 'attendance'): ?>
        <?php
            $need_clock_in = !$today_att || empty($today_att['clock_in_at']);
            $need_clock_out = $today_att && !empty($today_att['clock_in_at']) && empty($today_att['clock_out_at']);
            $done_today = $today_att && !empty($today_att['clock_in_at']) && !empty($today_att['clock_out_at']);
            $att_action = $need_clock_in ? 'clock_in' : 'clock_out';
        ?>
        <!-- Quick leave & off quota summary -->
        <div class="mb-5 grid grid-cols-2 gap-3">
            <a href="index.php?page=staff_portal&tab=leave" class="ui-card block p-3.5 no-underline text-foreground hover:border-primary/40">
                <div class="text-xs font-medium text-muted-foreground">Jatah Libur Minggu Ini</div>
                <div class="mt-1 flex items-baseline justify-between gap-2">
                    <span class="text-lg font-extrabold tabular-nums text-primary"><?= (int)$leave_sum['weekly_off_remaining'] ?> / <?= (int)$leave_sum['weekly_off_quota'] ?> <span class="text-xs font-normal text-muted-foreground">hari</span></span>
                    <span class="text-[11px] text-muted-foreground">Terpakai <?= (int)$leave_sum['weekly_off_used'] ?></span>
                </div>
            </a>
            <a href="index.php?page=staff_portal&tab=leave" class="ui-card block p-3.5 no-underline text-foreground hover:border-primary/40">
                <div class="text-xs font-medium text-muted-foreground">Jatah Cuti Tahun <?= htmlspecialchars($leave_sum['year']) ?></div>
                <div class="mt-1 flex items-baseline justify-between gap-2">
                    <span class="text-lg font-extrabold tabular-nums text-signal"><?= (int)$leave_sum['annual_leave_remaining'] ?> / <?= (int)$leave_sum['annual_leave_quota'] ?> <span class="text-xs font-normal text-muted-foreground">hari</span></span>
                    <span class="text-[11px] text-muted-foreground">Terpakai <?= (int)$leave_sum['annual_leave_used'] ?></span>
                </div>
            </a>
        </div>

        <!-- Today summary card -->
        <section class="ui-card mb-5 p-4 sm:p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div class="text-xs font-medium text-muted-foreground"><?= hrd_format_date_id($today) ?></div>
                    <div class="mt-0.5 text-2xl font-extrabold tabular-nums" id="liveClockWib"><?= date('H:i:s') ?> <span class="text-xs font-semibold text-muted-foreground">WIB</span></div>
                </div>
                <div class="text-right">
                    <div class="text-xs text-muted-foreground">Jadwal kerja</div>
                    <div class="text-sm font-bold tabular-nums"><?= htmlspecialchars($hrd_cfg['work_start']) ?> – <?= htmlspecialchars($hrd_cfg['work_end']) ?></div>
                    <div class="text-[11px] text-muted-foreground">Toleransi telat <?= (int)$hrd_cfg['late_tolerance_minutes'] ?> mnt</div>
                </div>
            </div>

            <?php if ($today_att && !empty($today_att['clock_in_at'])): ?>
                <?php $t_meta = hrd_attendance_status_meta((string)$today_att['status']); ?>
                <div class="mt-4 grid grid-cols-2 gap-3 rounded-lg border border-solid border-border bg-muted/40 p-3 sm:grid-cols-3">
                    <div>
                        <div class="text-[11px] text-muted-foreground">Absen masuk</div>
                        <div class="text-sm font-bold tabular-nums text-signal"><?= date('H:i', strtotime($today_att['clock_in_at'])) ?> WIB</div>
                        <div class="mt-1 flex flex-wrap gap-1">
                            <span class="ui-badge <?= $t_meta['badge'] ?>"><?= htmlspecialchars($t_meta['label']) ?></span>
                            <?php if (!empty($today_att['is_field_duty'])):
                                $fv_meta = hrd_field_verify_status_meta((string)($today_att['field_verify_status'] ?? 'Menunggu'));
                            ?>
                                <span class="ui-badge ui-badge-muted"><i class="fas fa-tools mr-1"></i>Tugas Lapangan</span>
                                <span class="ui-badge <?= $fv_meta['badge'] ?>"><?= htmlspecialchars($fv_meta['label']) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($today_att['is_field_duty']) && !empty($today_att['field_location'])): ?>
                            <div class="mt-1 text-[11px] text-muted-foreground"><i class="fas fa-map-pin mr-1"></i><?= htmlspecialchars($today_att['field_location']) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($today_att['is_field_duty']) && ($today_att['field_verify_status'] ?? '') === 'Ditolak' && !empty($today_att['field_verify_note'])): ?>
                            <div class="mt-0.5 text-[11px] text-danger">Catatan HRD: <?= htmlspecialchars($today_att['field_verify_note']) ?></div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="text-[11px] text-muted-foreground">Absen pulang</div>
                        <div class="text-sm font-bold tabular-nums"><?= !empty($today_att['clock_out_at']) ? date('H:i', strtotime($today_att['clock_out_at'])) . ' WIB' : 'Belum absen' ?></div>
                        <?php if (!empty($today_att['work_minutes'])): ?>
                            <div class="mt-1 text-[11px] text-muted-foreground">Durasi: <?= intdiv((int)$today_att['work_minutes'], 60) ?>j <?= (int)$today_att['work_minutes'] % 60 ?>m</div>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($today_att['clock_in_photo'])): ?>
                        <div class="col-span-2 flex items-center gap-2 sm:col-span-1 sm:justify-end">
                            <img src="<?= htmlspecialchars($today_att['clock_in_photo']) ?>" alt="Selfie masuk" onclick="openImagePreview(this.src)" class="h-12 w-12 cursor-pointer rounded-md object-cover border border-solid border-border">
                            <?php if (!empty($today_att['clock_out_photo'])): ?>
                                <img src="<?= htmlspecialchars($today_att['clock_out_photo']) ?>" alt="Selfie pulang" onclick="openImagePreview(this.src)" class="h-12 w-12 cursor-pointer rounded-md object-cover border border-solid border-border">
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($done_today): ?>
            <div class="ui-card mb-5 p-6 text-center">
                <div class="mx-auto mb-2 grid h-12 w-12 place-items-center rounded-full bg-signal-soft text-xl text-signal"><i class="fas fa-check"></i></div>
                <h3 class="m-0 text-base font-bold">Absensi hari ini lengkap</h3>
                <p class="m-0 mt-1 text-sm text-muted-foreground">Terima kasih, absen masuk dan pulang Anda sudah tercatat.</p>
            </div>
        <?php else: ?>
            <!-- Face Attendance Camera Widget -->
            <section class="ui-card mb-5 p-4 sm:p-5">
                <div class="mb-3 flex items-center justify-between gap-2">
                    <h3 class="m-0 text-base font-bold"><?= $need_clock_in ? 'Absen Masuk (Verifikasi Wajah)' : 'Absen Pulang (Verifikasi Wajah)' ?></h3>
                    <span class="ui-badge <?= $need_clock_in ? 'ui-badge-signal' : 'ui-badge-accent' ?>"><?= $need_clock_in ? 'Masuk' : 'Pulang' ?></span>
                </div>

                <form id="faceAttendanceForm" action="index.php?page=staff_portal&tab=attendance&action=<?= $att_action ?>" method="POST" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="face_photo_data" id="facePhotoData" value="">
                    <input type="hidden" name="lat" id="attLat" value="">
                    <input type="hidden" name="lng" id="attLng" value="">
                    <input type="hidden" name="accuracy" id="attAccuracy" value="">

                    <!-- Live Camera Preview -->
                    <div id="liveCameraBox">
                        <div class="relative mx-auto aspect-square w-full max-w-[300px] overflow-hidden rounded-xl bg-black border border-solid border-border">
                            <video id="faceVideo" playsinline autoplay muted class="h-full w-full object-cover" style="transform: scaleX(-1);"></video>
                            <img id="facePreviewImg" src="" alt="Preview wajah" class="hidden h-full w-full object-cover">
                            <!-- Oval face guide -->
                            <div id="faceGuideOverlay" class="pointer-events-none absolute inset-0 flex items-center justify-center">
                                <div class="h-[68%] w-[56%] rounded-full border-2 border-dashed border-white/80 shadow-[0_0_0_9999px_rgba(0,0,0,0.32)]"></div>
                            </div>
                            <div id="faceDetectorBadge" class="pointer-events-none absolute bottom-2 left-1/2 -translate-x-1/2 rounded-full bg-black/70 px-3 py-1 text-[11px] font-medium text-white whitespace-nowrap">
                                Posisikan wajah di dalam oval
                            </div>
                        </div>

                        <div class="mt-3 flex flex-wrap justify-center gap-2">
                            <button type="button" id="btnCaptureFace" class="ui-btn ui-btn-primary">
                                <i class="fas fa-camera"></i> Ambil Foto Wajah
                            </button>
                            <button type="button" id="btnRetakeFace" class="ui-btn ui-btn-outline hidden">
                                <i class="fas fa-redo"></i> Foto Ulang
                            </button>
                        </div>
                    </div>

                    <!-- Automatic Fallback when getUserMedia is unavailable (e.g. non-HTTPS LAN) -->
                    <div id="fallbackCameraBox" class="hidden rounded-lg border border-dashed border-border bg-muted/40 p-4 text-center">
                        <p class="m-0 mb-2 text-xs text-muted-foreground">Kamera live tidak tersedia pada koneksi ini. Gunakan kamera perangkat langsung:</p>
                        <input type="file" name="face_photo" id="faceFileFallback" accept="image/*" capture="user" class="form-control mx-auto max-w-xs text-sm">
                        <img id="faceFallbackPreview" src="" alt="Preview foto wajah" class="mx-auto mt-3 hidden h-44 w-44 rounded-xl object-cover border border-solid border-border">
                    </div>

                    <?php if ($need_clock_in && !empty($hrd_cfg['allow_field_attendance'])): ?>
                        <div class="mt-4 rounded-lg border border-solid border-primary/30 bg-primary/5 p-3.5">
                            <label class="flex items-start gap-2.5 cursor-pointer">
                                <input type="checkbox" name="is_field_duty" id="chkFieldDuty" value="1" class="mt-0.5 h-4 w-4 accent-primary">
                                <span class="text-xs leading-relaxed">
                                    <strong class="block text-sm text-foreground">Langsung ke Lokasi User / Tugas Lapangan (Urgent)</strong>
                                    <span class="text-muted-foreground">Centang jika tidak sempat ke kantor. Melewati batas radius kantor dengan syarat wajib: foto selfie di lokasi, GPS aktif, nama user/lokasi, dan keterangan urgent (akan diverifikasi HRD).</span>
                                </span>
                            </label>
                            <div id="fieldDutyBox" class="mt-3 hidden border-t border-solid border-primary/20 pt-3">
                                <label class="block">
                                    <span class="mb-1 block text-xs font-semibold text-foreground">Nama Pelanggan / Lokasi Tujuan *</span>
                                    <input type="text" name="field_location" id="fieldLocationInput" maxlength="180" class="form-control" placeholder="Misal: Rumah Pak Budi - Jl. Melati / ODP-04">
                                </label>
                                <p class="m-0 mt-1.5 text-[11px] text-muted-foreground"><i class="fas fa-info-circle mr-1"></i> Pastikan foto wajah di lokasi, izin GPS aktif, dan keterangan gangguan diisi lengkap sebelum mengirim.</p>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="mt-4 grid gap-3 sm:grid-cols-2">
                        <div class="rounded-md border border-solid border-border bg-muted/40 px-3 py-2 text-xs">
                            <div class="flex items-center justify-between gap-2">
                                <div class="font-semibold text-foreground"><i class="fas fa-map-marker-alt mr-1 text-primary"></i> Lokasi GPS <span id="gpsLabelText"><?= !empty($hrd_cfg['require_gps']) ? '(Wajib)' : '(Opsional)' ?></span></div>
                                <button type="button" id="btnRefreshGps" class="rounded border border-solid border-border bg-card px-2 py-0.5 text-[10.5px] font-medium text-foreground hover:bg-muted cursor-pointer"><i class="fas fa-sync-alt mr-0.5"></i> Deteksi Ulang</button>
                            </div>
                            <div id="gpsStatusText" class="mt-0.5 text-muted-foreground">Mendeteksi lokasi...</div>
                        </div>
                        <label class="block">
                            <span id="attNoteLabel" class="mb-1 block text-xs font-medium text-muted-foreground">Catatan (opsional)</span>
                            <input type="text" name="note" id="attNoteInput" class="form-control" maxlength="250" placeholder="Misal: Tugas pemasangan area Utara">
                        </label>
                    </div>

                    <div class="mt-4">
                        <button type="submit" id="btnSubmitAttendance" class="ui-btn w-full py-3 text-base font-bold <?= $need_clock_in ? 'ui-btn-primary' : 'ui-btn-outline' ?>">
                            <i class="fas <?= $need_clock_in ? 'fa-sign-in-alt' : 'fa-sign-out-alt' ?>"></i>
                            <?= $need_clock_in ? 'Absen Masuk Sekarang' : 'Absen Pulang Sekarang' ?>
                        </button>
                    </div>
                </form>
            </section>
        <?php endif; ?>

        <!-- Monthly Attendance History -->
        <section class="ui-card overflow-hidden">
            <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Riwayat Absensi Bulan Ini</h3>
            </div>
            <?php if (empty($att_history)): ?>
                <div class="px-5 py-8 text-center text-sm text-muted-foreground">Belum ada catatan absensi di bulan ini.</div>
            <?php else: ?>
                <div class="divide-y divide-border">
                    <?php foreach ($att_history as $ah): $am = hrd_attendance_status_meta((string)$ah['status']); ?>
                    <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
                        <div class="flex items-center gap-3 min-w-0">
                            <?php if (!empty($ah['clock_in_photo'])): ?>
                                <img src="<?= htmlspecialchars($ah['clock_in_photo']) ?>" alt="Selfie" onclick="openImagePreview(this.src)" class="h-10 w-10 shrink-0 cursor-pointer rounded-md object-cover border border-solid border-border">
                            <?php else: ?>
                                <div class="grid h-10 w-10 shrink-0 place-items-center rounded-md bg-muted text-muted-foreground"><i class="fas fa-user"></i></div>
                            <?php endif; ?>
                            <div class="min-w-0">
                                <div class="text-sm font-semibold"><?= hrd_format_date_id($ah['work_date']) ?></div>
                                <div class="text-xs text-muted-foreground tabular-nums">
                                    Masuk: <?= !empty($ah['clock_in_at']) ? date('H:i', strtotime($ah['clock_in_at'])) : '-' ?>
                                    · Pulang: <?= !empty($ah['clock_out_at']) ? date('H:i', strtotime($ah['clock_out_at'])) : '-' ?>
                                    <?php if (!empty($ah['work_minutes'])): ?>
                                        · <?= intdiv((int)$ah['work_minutes'], 60) ?>j <?= (int)$ah['work_minutes'] % 60 ?>m
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($ah['is_field_duty']) && !empty($ah['field_location'])): ?>
                                    <div class="mt-0.5 text-[11px] text-muted-foreground"><i class="fas fa-map-pin mr-1"></i><?= htmlspecialchars($ah['field_location']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($ah['is_field_duty']) && ($ah['field_verify_status'] ?? '') === 'Ditolak' && !empty($ah['field_verify_note'])): ?>
                                    <div class="mt-0.5 text-[11px] text-danger">Catatan HRD: <?= htmlspecialchars($ah['field_verify_note']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="text-right">
                            <div class="flex flex-wrap justify-end gap-1">
                                <span class="ui-badge <?= $am['badge'] ?>"><?= htmlspecialchars($am['label']) ?></span>
                                <?php if (!empty($ah['is_field_duty'])):
                                    $ah_fv = hrd_field_verify_status_meta((string)($ah['field_verify_status'] ?? 'Menunggu'));
                                ?>
                                    <span class="ui-badge ui-badge-muted">Tugas Lapangan</span>
                                    <span class="ui-badge <?= $ah_fv['badge'] ?>"><?= htmlspecialchars($ah_fv['label']) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if ((int)($ah['late_minutes'] ?? 0) > 0): ?>
                                <div class="mt-0.5 text-[11px] text-danger">Telat <?= (int)$ah['late_minutes'] ?> mnt</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

    <?php elseif ($tab === 'leave'): ?>
        <?php
            $wk_pct = $leave_sum['weekly_off_quota'] > 0 ? min(100, (int)round(($leave_sum['weekly_off_used'] / $leave_sum['weekly_off_quota']) * 100)) : 0;
            $yr_pct = $leave_sum['annual_leave_quota'] > 0 ? min(100, (int)round(($leave_sum['annual_leave_used'] / $leave_sum['annual_leave_quota']) * 100)) : 0;
        ?>
        <!-- Quota Cards -->
        <div class="mb-5 grid gap-4 sm:grid-cols-2">
            <div class="ui-card p-4 sm:p-5">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <div class="text-xs font-medium text-muted-foreground">Jatah Libur Mingguan (<?= (int)$leave_sum['weekly_off_quota'] ?>x / minggu)</div>
                        <div class="mt-1 text-2xl font-extrabold tabular-nums text-primary">Sisa <?= (int)$leave_sum['weekly_off_remaining'] ?> <span class="text-sm font-medium text-muted-foreground">dari <?= (int)$leave_sum['weekly_off_quota'] ?> hari</span></div>
                    </div>
                    <span class="ui-badge ui-badge-muted">Minggu ini</span>
                </div>
                <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-muted">
                    <div class="h-full rounded-full bg-primary" style="width: <?= $wk_pct ?>%;"></div>
                </div>
                <div class="mt-2 flex flex-wrap justify-between gap-2 text-xs text-muted-foreground">
                    <span>Periode: <?= date('d/m', strtotime($leave_sum['week_start'])) ?> – <?= date('d/m/Y', strtotime($leave_sum['week_end'])) ?></span>
                    <span>Terpakai: <strong><?= (int)$leave_sum['weekly_off_used'] ?></strong> · Menunggu: <strong><?= (int)$leave_sum['weekly_off_pending'] ?></strong> · Bulan ini: <strong><?= (int)$leave_sum['monthly_off_used'] ?></strong></span>
                </div>
            </div>

            <div class="ui-card p-4 sm:p-5">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <div class="text-xs font-medium text-muted-foreground">Jatah Cuti Tahunan (<?= (int)$leave_sum['annual_leave_quota'] ?>x / tahun)</div>
                        <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal">Sisa <?= (int)$leave_sum['annual_leave_remaining'] ?> <span class="text-sm font-medium text-muted-foreground">dari <?= (int)$leave_sum['annual_leave_quota'] ?> hari</span></div>
                    </div>
                    <span class="ui-badge ui-badge-signal">Tahun <?= htmlspecialchars($leave_sum['year']) ?></span>
                </div>
                <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-muted">
                    <div class="h-full rounded-full bg-signal" style="width: <?= $yr_pct ?>%;"></div>
                </div>
                <div class="mt-2 flex flex-wrap justify-between gap-2 text-xs text-muted-foreground">
                    <span>Kuota tahun <?= htmlspecialchars($leave_sum['year']) ?>: <strong><?= (int)$leave_sum['annual_leave_quota'] ?> hari</strong></span>
                    <span>Terpakai: <strong><?= (int)$leave_sum['annual_leave_used'] ?></strong> · Menunggu: <strong><?= (int)$leave_sum['annual_leave_pending'] ?></strong></span>
                </div>
            </div>
        </div>

        <!-- Leave Request Form -->
        <section class="ui-card mb-5 p-4 sm:p-5">
            <h3 class="m-0 mb-3 text-base font-bold">Ajukan Libur / Cuti / Izin</h3>
            <form action="index.php?page=staff_portal&tab=leave&action=submit_leave_request" method="POST" class="grid gap-3">
                <?= csrf_field() ?>
                <div class="grid gap-3 sm:grid-cols-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jenis pengajuan</span>
                        <select name="leave_type" class="form-control" required>
                            <option value="Libur">Libur Mingguan (jatah <?= (int)$leave_sum['weekly_off_quota'] ?>x/minggu)</option>
                            <option value="Cuti">Cuti Tahunan (sisa <?= (int)$leave_sum['annual_leave_remaining'] ?> hari)</option>
                            <option value="Izin">Izin</option>
                            <option value="Sakit">Sakit</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Dari tanggal</span>
                        <input type="date" name="start_date" class="form-control" value="<?= $today ?>" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Sampai tanggal</span>
                        <input type="date" name="end_date" class="form-control" value="<?= $today ?>" required>
                    </label>
                </div>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Keterangan / alasan</span>
                    <textarea name="reason" rows="2" class="form-control" maxlength="500" placeholder="Misal: Libur mingguan rutin hari Minggu / Cuti keperluan keluarga" required></textarea>
                </label>
                <div class="flex justify-end">
                    <button type="submit" class="ui-btn ui-btn-primary w-full sm:w-auto"><i class="fas fa-paper-plane"></i> Kirim Pengajuan</button>
                </div>
            </form>
        </section>

        <!-- Leave Request History -->
        <section class="ui-card overflow-hidden">
            <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Riwayat Pengajuan Libur &amp; Cuti</h3>
            </div>
            <?php if (empty($my_leaves)): ?>
                <div class="px-5 py-8 text-center text-sm text-muted-foreground">Belum ada pengajuan libur atau cuti.</div>
            <?php else: ?>
                <div class="divide-y divide-border">
                    <?php foreach ($my_leaves as $lv): $lm = hrd_leave_status_meta((string)$lv['status']); ?>
                    <div class="p-4 sm:p-5">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="ui-badge <?= $lm['badge'] ?>"><?= htmlspecialchars($lm['label']) ?></span>
                                    <span class="ui-badge ui-badge-muted"><?= htmlspecialchars($lv['leave_type']) ?> (<?= (int)$lv['total_days'] ?> hari)</span>
                                </div>
                                <div class="mt-1.5 text-sm font-semibold">
                                    <?= hrd_format_date_id($lv['start_date']) ?><?= $lv['end_date'] !== $lv['start_date'] ? ' s/d ' . hrd_format_date_id($lv['end_date']) : '' ?>
                                </div>
                                <div class="mt-0.5 text-xs text-muted-foreground"><?= htmlspecialchars($lv['reason']) ?></div>
                            </div>
                            <?php if ($lv['status'] === 'Menunggu'): ?>
                                <form action="index.php?page=staff_portal&tab=leave&action=cancel_leave_request" method="POST" onsubmit="return confirm('Batalkan pengajuan ini?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$lv['id'] ?>">
                                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger">Batalkan</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <?php if ($lv['status'] === 'Ditolak' && !empty($lv['reject_reason'])): ?>
                            <div class="mt-2 rounded-md border border-danger/40 bg-danger/5 px-3 py-2 text-xs text-danger">
                                <strong>Alasan Penolakan:</strong> <?= htmlspecialchars($lv['reject_reason']) ?>
                            </div>
                        <?php elseif ($lv['status'] === 'Disetujui' && !empty($lv['reviewer_name'])): ?>
                            <div class="mt-1.5 text-xs text-signal">Disetujui oleh <?= htmlspecialchars($lv['reviewer_name']) ?> dan tercatat di absensi.</div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

    <?php elseif ($tab === 'wage'): ?>
        <?php
            $ps = $my_payslip;
            $ps_rp = fn($n): string => 'Rp ' . number_format((float)$n, 0, ',', '.');
        ?>
        <!-- Month Filter for Payslip Estimate -->
        <form method="GET" class="ui-card mb-4 flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
            <input type="hidden" name="page" value="staff_portal">
            <input type="hidden" name="tab" value="wage">
            <div>
                <div class="text-sm font-bold">Periode Slip &amp; Rekap Upah</div>
                <div class="text-[11px] text-muted-foreground">Transparansi kehadiran, lembur, denda keterlambatan, kasbon, dan potongan BPJS.</div>
            </div>
            <input type="month" name="month" class="form-control h-9 w-auto text-sm font-semibold" value="<?= htmlspecialchars($wage_month) ?>" onchange="this.form.submit()">
        </form>

        <?php if ($ps['total_fixed_wage'] > 0 || $ps['gross_earnings'] > 0 || $ps['total_deductions'] > 0): ?>
            <!-- Estimasi Slip Gaji & Rincian Potongan Bulan Berjalan -->
            <section class="ui-card mb-5 overflow-hidden border-primary/30">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-solid border-border bg-primary/5 px-4 py-3 sm:px-5">
                    <div>
                        <h3 class="m-0 text-[15px] font-bold">Estimasi Slip Gaji &amp; Rincian Potongan</h3>
                        <div class="text-xs text-muted-foreground">Periode <?= htmlspecialchars($wage_month) ?> · Sistem <?= (int)$ps['work_days_system'] ?> hari kerja (&divide; <?= (int)$ps['absent_divisor'] ?>) · Toleransi telat <?= (int)$ps['late_tolerance_minutes'] ?> mnt</div>
                    </div>
                    <div class="text-right">
                        <div class="text-[11px] font-medium text-muted-foreground">Est. Take-Home Pay</div>
                        <div class="text-xl font-extrabold tabular-nums text-signal"><?= $ps_rp($ps['net_take_home']) ?></div>
                    </div>
                </div>

                <!-- A. Penghasilan & Tambahan -->
                <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                    <div class="mb-2 text-xs font-bold uppercase tracking-wide text-primary">A. Penghasilan &amp; Tambahan</div>
                    <div class="grid gap-1.5 text-sm">
                        <div class="flex items-center justify-between gap-2">
                            <span>Gaji Pokok</span>
                            <span class="font-semibold tabular-nums"><?= $ps_rp($ps['base_salary']) ?></span>
                        </div>
                        <?php if ($ps['fixed_allowances'] > 0): ?>
                        <div class="flex items-center justify-between gap-2">
                            <span>Tunjangan Tetap</span>
                            <span class="font-semibold tabular-nums"><?= $ps_rp($ps['fixed_allowances']) ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if ($ps['meal_daily'] > 0): ?>
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <span>Uang Makan Harian <span class="text-xs text-muted-foreground">(<?= (int)$ps['meal_eligible_days'] ?> hr &times; <?= $ps_rp($ps['meal_daily']) ?>)</span></span>
                                <?php if ((int)$ps['meal_cut_days'] > 0): ?>
                                    <div class="text-[11px] text-danger"><?= (int)$ps['meal_cut_days'] ?> hari uang makan hangus karena terlambat (-<?= $ps_rp($ps['meal_cut_value']) ?>)</div>
                                <?php endif; ?>
                            </div>
                            <span class="font-semibold tabular-nums"><?= $ps_rp($ps['meal_total']) ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if ($ps['transport_daily'] > 0): ?>
                        <div class="flex items-center justify-between gap-2">
                            <span>Uang Transport Harian <span class="text-xs text-muted-foreground">(<?= (int)$ps['present_days'] ?> hr &times; <?= $ps_rp($ps['transport_daily']) ?>)</span></span>
                            <span class="font-semibold tabular-nums"><?= $ps_rp($ps['transport_total']) ?></span>
                        </div>
                        <?php endif; ?>
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <span>Upah Lembur Disetujui <span class="text-xs text-muted-foreground">(<?= str_replace('.', ',', (string)$ps['overtime_hours']) ?> jam)</span></span>
                                <?php if ((int)$ps['overtime_pending_count'] > 0): ?>
                                    <div class="text-[11px] text-accent-ink"><?= (int)$ps['overtime_pending_count'] ?> pengajuan lembur masih menunggu persetujuan</div>
                                <?php endif; ?>
                            </div>
                            <span class="font-semibold tabular-nums <?= $ps['overtime_pay'] > 0 ? 'text-signal' : 'text-muted-foreground' ?>"><?= $ps['overtime_pay'] > 0 ? '+' : '' ?><?= $ps_rp($ps['overtime_pay']) ?></span>
                        </div>
                        <div class="mt-1 flex items-center justify-between border-t border-solid border-border pt-2 font-bold">
                            <span>Subtotal Penghasilan Bruto</span>
                            <span class="tabular-nums text-foreground"><?= $ps_rp($ps['gross_earnings']) ?></span>
                        </div>
                    </div>
                </div>

                <!-- B. Potongan Kehadiran, Disiplin & Kasbon -->
                <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                    <div class="mb-2 text-xs font-bold uppercase tracking-wide text-danger">B. Potongan Kehadiran, Disiplin &amp; Kasbon</div>
                    <div class="grid gap-1.5 text-sm">
                        <div class="flex items-center justify-between gap-2">
                            <span>Mangkir / Alpha <span class="text-xs text-muted-foreground">(<?= (int)$ps['alpha_days'] ?> hr &times; <?= $ps_rp($ps['absent_rate_per_day']) ?>)</span></span>
                            <span class="font-semibold tabular-nums <?= $ps['absent_deduction'] > 0 ? 'text-danger' : 'text-muted-foreground' ?>"><?= $ps['absent_deduction'] > 0 ? '-' : '' ?><?= $ps_rp($ps['absent_deduction']) ?></span>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <span>Denda Keterlambatan <span class="text-xs text-muted-foreground">(<?= (int)$ps['late_days'] ?>&times; telat, <?= (int)$ps['late_minutes_total'] ?> mnt &times; <?= $ps_rp($ps['late_penalty_amount']) ?>)</span></span>
                            <span class="font-semibold tabular-nums <?= $ps['late_penalty_total'] > 0 ? 'text-danger' : 'text-muted-foreground' ?>"><?= $ps['late_penalty_total'] > 0 ? '-' : '' ?><?= $ps_rp($ps['late_penalty_total']) ?></span>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <span>Cicilan Kasbon Aktif <span class="text-xs text-muted-foreground"><?= $ps['kasbon_remaining'] > 0 ? '(sisa ' . $ps_rp($ps['kasbon_remaining']) . ')' : '(tidak ada)' ?></span></span>
                            <span class="font-semibold tabular-nums <?= $ps['kasbon_monthly'] > 0 ? 'text-danger' : 'text-muted-foreground' ?>"><?= $ps['kasbon_monthly'] > 0 ? '-' : '' ?><?= $ps_rp($ps['kasbon_monthly']) ?></span>
                        </div>
                        <?php if ($ps['cap_50_exceeded']): ?>
                        <div class="mt-1 rounded-md border border-danger/40 bg-danger/5 px-3 py-2 text-xs text-danger">
                            <strong>Batas 50% (Pasal 65 PP 36/2021):</strong> Total denda + cicilan kasbon (<?= $ps_rp($ps['capped_raw']) ?>) melebihi 50% upah tetap (<?= $ps_rp($ps['cap_50_limit']) ?>). Potongan bulan ini dibatasi <strong><?= $ps_rp($ps['capped_applied']) ?></strong> dan selisih <strong><?= $ps_rp($ps['cap_50_carryover']) ?></strong> dialihkan ke bulan berikutnya.
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- C. Potongan Wajib BPJS -->
                <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                    <div class="mb-2 text-xs font-bold uppercase tracking-wide text-muted-foreground">C. Potongan Wajib BPJS (Porsi Karyawan)</div>
                    <?php if ($ps['bpjs_kesehatan'] || $ps['bpjs_ketenagakerjaan']): ?>
                    <div class="grid gap-1.5 text-sm">
                        <div class="flex items-center justify-between gap-2">
                            <span>BPJS Kesehatan <span class="text-xs text-muted-foreground">(<?= $ps['bpjs_kesehatan'] ? '1% karyawan, 4% PT; maks. basis Rp 12 jt' : 'belum terdaftar' ?>)</span></span>
                            <span class="font-semibold tabular-nums <?= $ps['bpjs_kes_emp'] > 0 ? 'text-danger' : 'text-muted-foreground' ?>"><?= $ps['bpjs_kes_emp'] > 0 ? '-' : '' ?><?= $ps_rp($ps['bpjs_kes_emp']) ?></span>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <span>BPJS TK &mdash; JHT <span class="text-xs text-muted-foreground">(<?= $ps['bpjs_ketenagakerjaan'] ? '2% karyawan, 3,7% PT' : 'belum terdaftar' ?>)</span></span>
                            <span class="font-semibold tabular-nums <?= $ps['bpjs_jht_emp'] > 0 ? 'text-danger' : 'text-muted-foreground' ?>"><?= $ps['bpjs_jht_emp'] > 0 ? '-' : '' ?><?= $ps_rp($ps['bpjs_jht_emp']) ?></span>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <span>BPJS TK &mdash; JP <span class="text-xs text-muted-foreground">(<?= $ps['bpjs_ketenagakerjaan'] ? '1% karyawan, 2% PT; JKK/JKM/JKP 0%' : 'belum terdaftar' ?>)</span></span>
                            <span class="font-semibold tabular-nums <?= $ps['bpjs_jp_emp'] > 0 ? 'text-danger' : 'text-muted-foreground' ?>"><?= $ps['bpjs_jp_emp'] > 0 ? '-' : '' ?><?= $ps_rp($ps['bpjs_jp_emp']) ?></span>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="flex items-center justify-between text-xs text-muted-foreground">
                        <span>Belum terdaftar BPJS di kontrak kerja aktif</span>
                        <span class="tabular-nums font-semibold">Rp 0</span>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Totals -->
                <div class="bg-muted/40 px-4 py-3.5 sm:px-5">
                    <div class="flex items-center justify-between text-sm">
                        <span class="font-semibold text-muted-foreground">Total Potongan Bulan Ini</span>
                        <span class="font-bold tabular-nums <?= $ps['total_deductions'] > 0 ? 'text-danger' : 'text-muted-foreground' ?>"><?= $ps['total_deductions'] > 0 ? '-' : '' ?><?= $ps_rp($ps['total_deductions']) ?></span>
                    </div>
                    <div class="mt-2 flex items-center justify-between border-t border-solid border-border pt-2">
                        <span class="text-base font-bold">Estimasi Gaji Bersih (Take-Home Pay)</span>
                        <span class="text-xl font-extrabold tabular-nums text-signal"><?= $ps_rp($ps['net_take_home']) ?></span>
                    </div>
                    <p class="m-0 mt-1.5 text-[11px] text-muted-foreground">Estimasi berjalan berdasarkan absensi, lembur disetujui, kasbon aktif, dan aturan kontrak (belum termasuk PPh Pasal 21 jika berlaku).</p>
                    <?php if ((int)$ps['field_pending_days'] > 0): ?>
                        <p class="m-0 mt-1 text-[11px] text-accent-ink">Catatan: ada <?= (int)$ps['field_pending_days'] ?> absensi tugas lapangan masih menunggu verifikasi HRD.</p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($active_contract):
            $w_base = (float)$active_contract['base_salary'];
            $w_allow = (float)$active_contract['allowances'];
            $w_total = $w_base + $w_allow;
            $wage_items = hrd_parse_wage_items($active_contract['wage_items_json'] ?? '');
            $est_comp_w = ($active_contract['contract_type'] === 'PKWT')
                ? hrd_contract_calc_compensation($w_base, $w_allow, (int)$active_contract['duration_months'])
                : 0.0;
        ?>
            <!-- Total Wage Banner -->
            <section class="ui-card mb-5 p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="ui-badge <?= $active_contract['contract_type'] === 'PKWTT' ? 'ui-badge-signal' : 'ui-badge-accent' ?>"><?= htmlspecialchars($active_contract['contract_type']) ?></span>
                            <span class="font-mono text-xs text-muted-foreground"><?= htmlspecialchars($active_contract['contract_number']) ?></span>
                        </div>
                        <div class="mt-2 text-xs font-medium text-muted-foreground">Total Upah Tetap per Bulan</div>
                        <div class="mt-0.5 text-3xl font-extrabold tabular-nums text-primary">Rp <?= number_format($w_total, 0, ',', '.') ?></div>
                        <div class="mt-0.5 text-xs italic text-muted-foreground">(<?= htmlspecialchars(ucfirst(hrd_terbilang((int)round($w_total)))) ?> rupiah)</div>
                    </div>
                    <div class="text-right">
                        <div class="text-sm font-bold"><?= htmlspecialchars($active_contract['job_title']) ?></div>
                        <?php if (!empty($active_contract['department'])): ?>
                            <div class="text-xs text-muted-foreground"><?= htmlspecialchars($active_contract['department']) ?></div>
                        <?php endif; ?>
                        <a href="index.php?page=hrd_contract_print&id=<?= (int)$active_contract['id'] ?>" class="ui-btn ui-btn-sm ui-btn-outline mt-2"><i class="fas fa-print"></i> Cetak Kontrak</a>
                    </div>
                </div>
            </section>

            <!-- Wage Breakdown Table -->
            <section class="ui-card mb-5 overflow-hidden">
                <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                    <h3 class="m-0 text-[15px] font-bold">Rincian Komponen Upah</h3>
                </div>
                <table class="w-full border-collapse text-sm">
                    <tbody>
                        <tr class="border-t border-solid border-border">
                            <td class="px-4 py-3 font-medium sm:px-5">Gaji Pokok</td>
                            <td class="px-4 py-3 text-right font-bold tabular-nums sm:px-5">Rp <?= number_format($w_base, 0, ',', '.') ?></td>
                        </tr>
                        <?php if (!empty($wage_items)): ?>
                            <?php foreach ($wage_items as $wi): ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 sm:px-5"><?= htmlspecialchars($wi['label']) ?></td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums sm:px-5">Rp <?= number_format((float)$wi['amount'], 0, ',', '.') ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php elseif ($w_allow > 0): ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 sm:px-5">
                                    Tunjangan Tetap
                                    <?php if (!empty($active_contract['allowance_detail'])): ?>
                                        <div class="text-xs text-muted-foreground"><?= htmlspecialchars($active_contract['allowance_detail']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums sm:px-5">Rp <?= number_format($w_allow, 0, ',', '.') ?></td>
                            </tr>
                        <?php else: ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 text-muted-foreground sm:px-5">Tunjangan Tetap</td>
                                <td class="px-4 py-3 text-right tabular-nums text-muted-foreground sm:px-5">Rp 0</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-solid border-border bg-muted/60 font-bold">
                            <td class="px-4 py-3 sm:px-5">Total Upah Bulanan</td>
                            <td class="px-4 py-3 text-right text-base tabular-nums text-primary sm:px-5">Rp <?= number_format($w_total, 0, ',', '.') ?></td>
                        </tr>
                    </tfoot>
                </table>
            </section>
        <?php else: ?>
            <?php if ($my_employee && ((float)$my_employee['base_salary'] > 0 || (float)$my_employee['fixed_allowances'] > 0)):
                $ew_base = (float)$my_employee['base_salary'];
                $ew_allow = (float)$my_employee['fixed_allowances'];
                $ew_total = $ew_base + $ew_allow;
                $ew_net = max(0.0, $ew_total - (float)$my_kasbon_sum['monthly_deduction']);
            ?>
            <section class="ui-card mb-5 p-5">
                <div class="text-xs font-medium text-muted-foreground">Total Upah Tetap per Bulan (Data Karyawan <?= htmlspecialchars($my_employee['employee_code'] ?: '') ?>)</div>
                <div class="mt-0.5 text-3xl font-extrabold tabular-nums text-primary">Rp <?= number_format($ew_total, 0, ',', '.') ?></div>
                <div class="mt-2 grid gap-2 text-xs text-muted-foreground sm:grid-cols-3">
                    <div>Gaji Pokok: <strong class="text-foreground">Rp <?= number_format($ew_base, 0, ',', '.') ?></strong></div>
                    <div>Tunjangan Tetap: <strong class="text-foreground">Rp <?= number_format($ew_allow, 0, ',', '.') ?></strong></div>
                    <div>Estimasi Bersih: <strong class="text-signal">Rp <?= number_format($ew_net, 0, ',', '.') ?></strong></div>
                </div>
                <?php if ((float)$my_employee['meal_allowance_daily'] > 0 || (float)$my_employee['transport_allowance_daily'] > 0): ?>
                    <div class="mt-2 text-xs text-muted-foreground">
                        Tunjangan Harian: Makan <strong>Rp <?= number_format((float)$my_employee['meal_allowance_daily'], 0, ',', '.') ?>/hari</strong> · Transport <strong>Rp <?= number_format((float)$my_employee['transport_allowance_daily'], 0, ',', '.') ?>/hari</strong>
                    </div>
                <?php endif; ?>
            </section>
            <?php else: ?>
            <div class="ui-card mb-5 p-6 text-center">
                <h3 class="m-0 text-base font-bold">Rincian Upah Belum Tersedia</h3>
                <p class="m-0 mt-1 text-sm text-muted-foreground">Belum ada data gaji atau kontrak kerja yang ditautkan ke akun Anda. Hubungi Admin/HRD.</p>
            </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($my_ot_sum['approved_pay'] > 0): ?>
        <section class="ui-card mb-5 flex flex-wrap items-center justify-between gap-3 border-signal/40 bg-signal-soft/30 p-4">
            <div class="text-sm">
                <div class="font-bold text-foreground">Upah Lembur Bulan Ini (PP 35/2021)</div>
                <div class="text-xs text-muted-foreground">
                    <?= (float)$my_ot_sum['approved_hours'] ?> jam disetujui · Total tambahan: <strong class="text-signal">+Rp <?= number_format((float)$my_ot_sum['approved_pay'], 0, ',', '.') ?></strong>
                </div>
            </div>
            <a href="index.php?page=staff_portal&tab=overtime" class="ui-btn ui-btn-sm ui-btn-outline">Lihat Lembur &rarr;</a>
        </section>
        <?php endif; ?>

        <?php if ($my_kasbon_sum['total_remaining'] > 0 || $my_kasbon_sum['pending_count'] > 0): ?>
        <section class="ui-card mb-5 flex flex-wrap items-center justify-between gap-3 border-accent/40 bg-accent-soft/30 p-4">
            <div class="text-sm">
                <div class="font-bold text-foreground">Potongan Kasbon Aktif</div>
                <div class="text-xs text-muted-foreground">
                    Sisa kasbon: <strong class="text-danger">Rp <?= number_format((float)$my_kasbon_sum['total_remaining'], 0, ',', '.') ?></strong>
                    · Cicilan / bulan: <strong class="text-foreground">Rp <?= number_format((float)$my_kasbon_sum['monthly_deduction'], 0, ',', '.') ?></strong>
                </div>
            </div>
            <a href="index.php?page=staff_portal&tab=kasbon" class="ui-btn ui-btn-sm ui-btn-outline">Lihat Kasbon &rarr;</a>
        </section>
        <?php endif; ?>

        <!-- Entitlements, Benefits & Monthly Attendance/Reimbursement Summary -->
        <div class="grid gap-4 sm:grid-cols-2">
            <section class="ui-card p-4 sm:p-5">
                <h3 class="m-0 mb-3 text-[15px] font-bold">Hak Libur, Cuti &amp; Fasilitas</h3>
                <div class="grid gap-2.5 text-sm">
                    <div class="flex items-center justify-between border-b border-solid border-border pb-2">
                        <span class="text-muted-foreground">Jatah Libur Mingguan</span>
                        <strong><?= (int)$leave_sum['weekly_off_quota'] ?>x / minggu <span class="text-xs font-normal text-muted-foreground">(sisa <?= (int)$leave_sum['weekly_off_remaining'] ?>)</span></strong>
                    </div>
                    <div class="flex items-center justify-between border-b border-solid border-border pb-2">
                        <span class="text-muted-foreground">Jatah Cuti Tahunan</span>
                        <strong><?= (int)$leave_sum['annual_leave_quota'] ?>x / tahun <span class="text-xs font-normal text-muted-foreground">(sisa <?= (int)$leave_sum['annual_leave_remaining'] ?>)</span></strong>
                    </div>
                    <?php if ($active_contract): ?>
                    <div class="flex items-center justify-between border-b border-solid border-border pb-2">
                        <span class="text-muted-foreground">BPJS Kesehatan</span>
                        <span class="ui-badge <?= !empty($active_contract['bpjs_kesehatan']) ? 'ui-badge-signal' : 'ui-badge-muted' ?>"><?= !empty($active_contract['bpjs_kesehatan']) ? 'Ditanggung / Terdaftar' : 'Tidak Terdaftar' ?></span>
                    </div>
                    <div class="flex items-center justify-between <?= ($active_contract['contract_type'] === 'PKWT') ? 'border-b border-solid border-border pb-2' : '' ?>">
                        <span class="text-muted-foreground">BPJS Ketenagakerjaan</span>
                        <span class="ui-badge <?= !empty($active_contract['bpjs_ketenagakerjaan']) ? 'ui-badge-signal' : 'ui-badge-muted' ?>"><?= !empty($active_contract['bpjs_ketenagakerjaan']) ? 'Ditanggung / Terdaftar' : 'Tidak Terdaftar' ?></span>
                    </div>
                    <?php if ($active_contract['contract_type'] === 'PKWT'): ?>
                    <div class="flex items-center justify-between pt-1">
                        <span class="text-muted-foreground">Est. Kompensasi Akhir PKWT</span>
                        <strong class="tabular-nums text-primary">Rp <?= number_format($est_comp_w, 0, ',', '.') ?></strong>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </section>

            <section class="ui-card p-4 sm:p-5">
                <h3 class="m-0 mb-3 text-[15px] font-bold">Rekap Bulan <?= htmlspecialchars(date('m/Y', strtotime($wage_month . '-01'))) ?></h3>
                <div class="grid grid-cols-2 gap-2.5 text-sm">
                    <div class="rounded-md bg-muted/50 p-2.5">
                        <div class="text-xs text-muted-foreground">Hadir</div>
                        <div class="text-lg font-bold tabular-nums text-signal"><?= (int)($month_att_sum['hadir_n'] ?? 0) ?> <span class="text-xs font-normal text-muted-foreground">hari</span></div>
                    </div>
                    <div class="rounded-md bg-muted/50 p-2.5">
                        <div class="text-xs text-muted-foreground">Terlambat</div>
                        <div class="text-lg font-bold tabular-nums text-accent-ink"><?= (int)($month_att_sum['telat_n'] ?? 0) ?> <span class="text-xs font-normal text-muted-foreground">(<?= (int)($month_att_sum['telat_min'] ?? 0) ?> mnt)</span></div>
                    </div>
                    <div class="rounded-md bg-muted/50 p-2.5">
                        <div class="text-xs text-muted-foreground">Alpha / Mangkir</div>
                        <div class="text-lg font-bold tabular-nums <?= (int)($month_att_sum['alpha_n'] ?? 0) > 0 ? 'text-danger' : '' ?>"><?= (int)($month_att_sum['alpha_n'] ?? 0) ?> <span class="text-xs font-normal text-muted-foreground">hari</span></div>
                    </div>
                    <div class="rounded-md bg-muted/50 p-2.5">
                        <div class="text-xs text-muted-foreground">Libur / Cuti</div>
                        <div class="text-lg font-bold tabular-nums"><?= (int)($month_att_sum['libur_n'] ?? 0) ?> / <?= (int)($month_att_sum['cuti_n'] ?? 0) ?></div>
                    </div>
                    <div class="col-span-2 rounded-md bg-muted/50 p-2.5">
                        <div class="text-xs text-muted-foreground">Reimburse Dibayar</div>
                        <div class="text-base font-bold tabular-nums text-signal">Rp <?= number_format((float)($month_reimb_paid['amt'] ?? 0), 0, ',', '.') ?></div>
                    </div>
                </div>
            </section>
        </div>

    <?php elseif ($tab === 'reimbursement'): ?>
        <!-- Reimbursement Summary Cards -->
        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="ui-card p-3.5">
                <div class="text-xs font-medium text-muted-foreground">Menunggu</div>
                <div class="mt-1 text-lg font-extrabold tabular-nums"><?= (int)($reimb_sum['wait_cnt'] ?? 0) ?></div>
                <div class="text-[11px] text-muted-foreground tabular-nums">Rp <?= number_format((float)($reimb_sum['wait_amt'] ?? 0), 0, ',', '.') ?></div>
            </div>
            <div class="ui-card p-3.5">
                <div class="text-xs font-medium text-muted-foreground">Disetujui</div>
                <div class="mt-1 text-lg font-extrabold tabular-nums"><?= (int)($reimb_sum['app_cnt'] ?? 0) ?></div>
                <div class="text-[11px] text-muted-foreground tabular-nums">Rp <?= number_format((float)($reimb_sum['app_amt'] ?? 0), 0, ',', '.') ?></div>
            </div>
            <div class="ui-card p-3.5">
                <div class="text-xs font-medium text-muted-foreground">Sudah Dibayar</div>
                <div class="mt-1 text-lg font-extrabold tabular-nums text-signal"><?= (int)($reimb_sum['paid_cnt'] ?? 0) ?></div>
                <div class="text-[11px] text-signal font-semibold tabular-nums">Rp <?= number_format((float)($reimb_sum['paid_amt'] ?? 0), 0, ',', '.') ?></div>
            </div>
            <div class="ui-card p-3.5">
                <div class="text-xs font-medium text-muted-foreground">Ditolak</div>
                <div class="mt-1 text-lg font-extrabold tabular-nums text-danger"><?= (int)($reimb_sum['rej_cnt'] ?? 0) ?></div>
                <div class="text-[11px] text-muted-foreground">Lihat alasan di kartu</div>
            </div>
        </div>

        <!-- Submit Reimbursement Form -->
        <section class="ui-card mb-5 p-4 sm:p-5">
            <h3 class="m-0 mb-3 text-base font-bold">Ajukan Reimbursement Baru</h3>
            <form action="index.php?page=staff_portal&tab=reimbursement&action=submit_reimbursement" method="POST" enctype="multipart/form-data" class="grid gap-3">
                <?= csrf_field() ?>
                <div class="grid gap-3 sm:grid-cols-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal belanja</span>
                        <input type="date" name="expense_date" class="form-control" value="<?= $today ?>" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Kategori</span>
                        <select name="category" class="form-control" required>
                            <?php foreach (hrd_reimbursement_categories() as $cat): ?>
                                <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Nominal (Rp)</span>
                        <input type="number" name="amount" class="form-control font-bold tabular-nums" min="1000" step="any" placeholder="50000" required>
                    </label>
                </div>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Keterangan / keperluan lapangan</span>
                    <textarea name="description" rows="2" class="form-control" maxlength="500" placeholder="Contoh: Beli BBM motor dinas untuk perbaikan ODP Blok C" required></textarea>
                </label>
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <label class="block flex-1 min-w-[220px]">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Foto struk / nota (opsional, maks 5 MB)</span>
                        <input type="file" name="receipt" id="reimbReceiptInput" accept="image/*" class="form-control text-sm">
                    </label>
                    <button type="submit" class="ui-btn ui-btn-primary w-full sm:w-auto">
                        <i class="fas fa-paper-plane"></i> Kirim Pengajuan
                    </button>
                </div>
                <img id="reimbReceiptPreview" src="" alt="Preview struk" class="hidden h-32 w-auto rounded-md border border-solid border-border object-contain">
            </form>
        </section>

        <!-- Reimbursement List & Status -->
        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Riwayat Pengajuan Saya</h3>
                <div class="flex flex-wrap gap-1">
                    <?php foreach (['' => 'Semua', 'Menunggu' => 'Menunggu', 'Disetujui' => 'Disetujui', 'Dibayar' => 'Dibayar', 'Ditolak' => 'Ditolak'] as $fval => $flab): ?>
                        <a href="index.php?page=staff_portal&tab=reimbursement<?= $fval !== '' ? '&status=' . urlencode($fval) : '' ?>" class="ui-btn ui-btn-sm <?= $reimb_filter === $fval ? 'ui-btn-primary' : 'ui-btn-outline' ?>"><?= $flab ?></a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if (empty($my_reimbursements)): ?>
                <div class="px-5 py-8 text-center text-sm text-muted-foreground">Belum ada pengajuan reimbursement<?= $reimb_filter ? ' dengan status ' . htmlspecialchars($reimb_filter) : '' ?>.</div>
            <?php else: ?>
                <div class="divide-y divide-border">
                    <?php foreach ($my_reimbursements as $r): $rm = hrd_reimbursement_status_meta((string)$r['status']); ?>
                    <div class="p-4 sm:p-5">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="ui-badge <?= $rm['badge'] ?>"><?= htmlspecialchars($rm['label']) ?></span>
                                    <span class="text-xs font-medium text-muted-foreground"><?= hrd_format_date_id($r['expense_date']) ?> · <?= htmlspecialchars($r['category']) ?></span>
                                </div>
                                <div class="mt-1.5 text-sm font-semibold"><?= htmlspecialchars($r['description']) ?></div>
                            </div>
                            <div class="text-right">
                                <div class="text-base font-extrabold tabular-nums">Rp <?= number_format((float)$r['amount'], 0, ',', '.') ?></div>
                            </div>
                        </div>

                        <?php if ($r['status'] === 'Ditolak'): ?>
                            <div class="mt-3 rounded-md border border-danger/40 bg-danger/5 px-3 py-2 text-xs text-danger">
                                <strong>Alasan Penolakan:</strong> <?= htmlspecialchars($r['reject_reason'] ?: 'Tidak ada keterangan.') ?>
                                <?php if (!empty($r['reviewer_name'])): ?>
                                    <span class="block mt-0.5 text-[11px] opacity-80">Oleh <?= htmlspecialchars($r['reviewer_name']) ?> · <?= !empty($r['reviewed_at']) ? date('d/m/Y H:i', strtotime($r['reviewed_at'])) : '' ?></span>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($r['status'] === 'Disetujui'): ?>
                            <div class="mt-2 text-xs text-muted-foreground">
                                Disetujui oleh <?= htmlspecialchars($r['reviewer_name'] ?: 'Admin') ?>, menunggu pencairan pembayaran.
                            </div>
                        <?php elseif ($r['status'] === 'Dibayar'): ?>
                            <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-signal font-medium">
                                <span><i class="fas fa-check-circle"></i> Sudah dibayar <?= !empty($r['paid_at']) ? date('d/m/Y H:i', strtotime($r['paid_at'])) : '' ?><?= !empty($r['account_name']) ? ' (' . htmlspecialchars($r['account_name']) . ')' : '' ?></span>
                                <?php if (!empty($r['payment_proof_path'])): ?>
                                    <button type="button" onclick="openImagePreview('<?= htmlspecialchars($r['payment_proof_path'], ENT_QUOTES) ?>')" class="ui-btn ui-btn-sm ui-btn-outline text-xs">Lihat bukti transfer</button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <?php if (!empty($r['receipt_path'])): ?>
                                    <button type="button" onclick="openImagePreview('<?= htmlspecialchars($r['receipt_path'], ENT_QUOTES) ?>')" class="ui-btn ui-btn-sm ui-btn-outline text-xs">
                                        <i class="fas fa-image"></i> Lihat Struk
                                    </button>
                                <?php endif; ?>
                            </div>
                            <?php if ($r['status'] === 'Menunggu'): ?>
                                <form action="index.php?page=staff_portal&tab=reimbursement&action=cancel_reimbursement" method="POST" onsubmit="return confirm('Batalkan pengajuan reimbursement ini?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger">Batalkan</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

    <?php elseif ($tab === 'kasbon'): ?>
        <?php if (($_GET['msg'] ?? '') === 'kasbon_submitted'): ?>
            <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Terkirim.</span> Pengajuan kasbon Anda menunggu persetujuan Admin/Bendahara.</div>
        <?php elseif (($_GET['msg'] ?? '') === 'kasbon_cancelled'): ?>
            <div class="ui-card mb-5 p-4 text-sm">Pengajuan kasbon dibatalkan.</div>
        <?php endif; ?>

        <div class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Sisa Kasbon Aktif</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-danger">Rp <?= number_format((float)$my_kasbon_sum['total_remaining'], 0, ',', '.') ?></div>
                <div class="text-xs text-muted-foreground"><?= (int)$my_kasbon_sum['active_count'] ?> kasbon berjalan</div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Cicilan Potong Gaji / Bulan</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums">Rp <?= number_format((float)$my_kasbon_sum['monthly_deduction'], 0, ',', '.') ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Pengajuan Menunggu</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= (int)$my_kasbon_sum['pending_count'] ?></div>
            </div>
        </div>

        <section class="ui-card mb-5 p-4 sm:p-5">
            <h3 class="m-0 mb-3 text-base font-bold">Ajukan Kasbon Baru</h3>
            <form action="index.php?page=staff_portal&tab=kasbon&action=submit_kasbon" method="POST" class="grid gap-3">
                <?= csrf_field() ?>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Nominal Kasbon (Rp)</span>
                        <input type="number" name="amount" min="10000" step="1000" class="form-control font-bold tabular-nums" required placeholder="500000">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Rencana Cicilan (Bulan)</span>
                        <select name="installment_months" class="form-control">
                            <?php foreach ([1, 2, 3, 4, 6, 12] as $tm): ?>
                                <option value="<?= $tm ?>"><?= $tm ?> bulan</option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Keperluan / Alasan</span>
                    <textarea name="reason" rows="2" class="form-control" maxlength="500" required placeholder="Contoh: Keperluan mendesak keluarga / biaya sekolah"></textarea>
                </label>
                <div class="flex justify-end">
                    <button type="submit" class="ui-btn ui-btn-primary w-full sm:w-auto"><i class="fas fa-paper-plane"></i> Kirim Pengajuan Kasbon</button>
                </div>
            </form>
        </section>

        <section class="ui-card overflow-hidden">
            <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Riwayat Kasbon &amp; Cicilan Saya</h3>
            </div>
            <?php if (empty($my_kasbons)): ?>
                <div class="px-5 py-8 text-center text-sm text-muted-foreground">Belum ada pengajuan kasbon.</div>
            <?php else: ?>
                <div class="divide-y divide-border">
                    <?php foreach ($my_kasbons as $kb):
                        $km = hrd_kasbon_status_meta((string)$kb['status']);
                        $reps = $my_kasbon_reps[(int)$kb['id']] ?? [];
                    ?>
                    <div class="p-4 sm:p-5">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="ui-badge <?= $km['badge'] ?>"><?= htmlspecialchars($km['label']) ?></span>
                                    <span class="text-xs text-muted-foreground"><?= hrd_format_date_id($kb['request_date']) ?> · Tenor <?= (int)$kb['installment_months'] ?> bln</span>
                                </div>
                                <div class="mt-1 text-sm font-semibold"><?= htmlspecialchars($kb['reason']) ?></div>
                                <div class="mt-0.5 text-xs text-muted-foreground">
                                    Cicilan: Rp <?= number_format((float)$kb['monthly_deduction'], 0, ',', '.') ?>/bln
                                    · Terbayar: Rp <?= number_format((float)$kb['paid_amount'], 0, ',', '.') ?>
                                    · Sisa: <strong class="<?= (float)$kb['remaining_amount'] > 0 ? 'text-danger' : 'text-signal' ?>">Rp <?= number_format((float)$kb['remaining_amount'], 0, ',', '.') ?></strong>
                                </div>
                            </div>
                            <div class="text-right">
                                <div class="text-base font-extrabold tabular-nums">Rp <?= number_format((float)$kb['amount'], 0, ',', '.') ?></div>
                                <?php if ($kb['status'] === 'Menunggu'): ?>
                                    <form action="index.php?page=staff_portal&tab=kasbon&action=cancel_kasbon" method="POST" class="mt-1" onsubmit="return confirm('Batalkan pengajuan kasbon ini?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$kb['id'] ?>">
                                        <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger">Batalkan</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($kb['status'] === 'Ditolak' && !empty($kb['reject_reason'])): ?>
                            <div class="mt-2 rounded-md border border-danger/40 bg-danger/5 px-3 py-2 text-xs text-danger">
                                <strong>Alasan Penolakan:</strong> <?= htmlspecialchars($kb['reject_reason']) ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($reps)): ?>
                            <div class="mt-2 rounded-md bg-muted/40 p-2.5 text-xs">
                                <div class="mb-1 font-semibold text-foreground">Riwayat Cicilan:</div>
                                <?php foreach ($reps as $rp_row): ?>
                                    <div class="flex justify-between py-0.5 text-muted-foreground">
                                        <span><?= date('d/m/Y', strtotime($rp_row['payment_date'])) ?> · <?= htmlspecialchars($rp_row['method']) ?><?= !empty($rp_row['period_ym']) ? ' (' . htmlspecialchars($rp_row['period_ym']) . ')' : '' ?></span>
                                        <strong class="tabular-nums text-signal">-Rp <?= number_format((float)$rp_row['amount'], 0, ',', '.') ?></strong>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

    <?php elseif ($tab === 'overtime'): ?>
        <?php
            $my_fixed_ot = $active_contract
                ? ((float)$active_contract['base_salary'] + (float)$active_contract['allowances'])
                : ($my_employee ? ((float)$my_employee['base_salary'] + (float)$my_employee['fixed_allowances']) : 0.0);
            $my_hourly_ot = $my_fixed_ot > 0 ? round($my_fixed_ot / 173.0) : 0;
        ?>
        <?php if (($_GET['msg'] ?? '') === 'ot_submitted'): ?>
            <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Terkirim.</span> Pengajuan lembur Anda menunggu persetujuan Admin/HRD.</div>
        <?php elseif (($_GET['msg'] ?? '') === 'ot_cancelled'): ?>
            <div class="ui-card mb-5 p-4 text-sm">Pengajuan lembur dibatalkan.</div>
        <?php endif; ?>

        <div class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Jam Lembur Disetujui (Bulan Ini)</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-primary"><?= str_replace('.', ',', (string)$my_ot_sum['approved_hours']) ?> jam</div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Upah Lembur (1/173 &times; Upah)</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal">Rp <?= number_format((float)$my_ot_sum['approved_pay'], 0, ',', '.') ?></div>
                <div class="text-xs text-muted-foreground">Tarif dasar: Rp <?= number_format($my_hourly_ot, 0, ',', '.') ?>/jam</div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Menunggu Persetujuan</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= (int)$my_ot_sum['pending_count'] ?></div>
            </div>
        </div>

        <section class="ui-card mb-5 p-4 sm:p-5">
            <h3 class="m-0 mb-1 text-base font-bold">Ajukan Lembur</h3>
            <p class="m-0 mb-3 text-xs text-muted-foreground">Sesuai PP No. 35/2021: hari kerja biasa maks. 4 jam/hari &amp; 18 jam/minggu. Lembur &ge; 4 jam wajib konsumsi min. 1.400 kkal.</p>
            <form action="index.php?page=staff_portal&tab=overtime&action=submit_overtime" method="POST" class="grid gap-3">
                <?= csrf_field() ?>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Lembur</span>
                        <input type="date" name="work_date" class="form-control" value="<?= $today ?>" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jenis Hari</span>
                        <select name="day_type" class="form-control">
                            <option value="weekday">Hari Kerja Biasa (j1=1,5×, j2+=2×)</option>
                            <option value="holiday">Hari Libur / Istirahat Mingguan (2×/3×/4×)</option>
                            <option value="holiday_short">Libur di Hari Terpendek / Sabtu (2×/3×/4×)</option>
                        </select>
                    </label>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam Mulai</span>
                        <input type="time" name="start_time" class="form-control" value="17:00">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam Selesai</span>
                        <input type="time" name="end_time" class="form-control" value="20:00">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Durasi Jam (opsional override)</span>
                        <input type="number" name="hours" step="0.5" min="0.5" max="12" class="form-control tabular-nums" placeholder="Auto dari jam">
                    </label>
                </div>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Uraian Pekerjaan Lembur *</span>
                    <textarea name="reason" rows="2" class="form-control" maxlength="500" required placeholder="Contoh: Perbaikan kabel FO putus akibat pohon tumbang di ODP Blok B"></textarea>
                </label>
                <div class="flex justify-end">
                    <button type="submit" class="ui-btn ui-btn-primary w-full sm:w-auto"><i class="fas fa-paper-plane"></i> Kirim Pengajuan Lembur</button>
                </div>
            </form>
        </section>

        <section class="ui-card overflow-hidden">
            <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Riwayat Lembur Saya</h3>
            </div>
            <?php if (empty($my_overtimes)): ?>
                <div class="px-5 py-8 text-center text-sm text-muted-foreground">Belum ada pengajuan lembur.</div>
            <?php else: ?>
                <div class="divide-y divide-border">
                    <?php foreach ($my_overtimes as $ot):
                        $om = hrd_overtime_status_meta((string)$ot['status']);
                    ?>
                    <div class="p-4 sm:p-5">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="ui-badge <?= $om['badge'] ?>"><?= htmlspecialchars($om['label']) ?></span>
                                    <span class="text-xs text-muted-foreground"><?= hrd_format_date_id($ot['work_date']) ?> · <?= (float)$ot['hours'] ?> jam</span>
                                    <?php if (!empty($ot['meal_required'])): ?>
                                        <span class="ui-badge ui-badge-accent">Hak Makan 1.400 kkal</span>
                                    <?php endif; ?>
                                </div>
                                <div class="mt-1 text-sm font-semibold"><?= htmlspecialchars($ot['reason']) ?></div>
                                <div class="mt-0.5 text-xs text-muted-foreground">
                                    <?= $ot['day_type'] === 'weekday' ? 'Hari kerja biasa' : 'Hari libur/mingguan' ?>
                                    <?= (!empty($ot['start_time']) && !empty($ot['end_time'])) ? ' · ' . htmlspecialchars($ot['start_time']) . '–' . htmlspecialchars($ot['end_time']) : '' ?>
                                    · Pengali <?= str_replace('.', ',', (string)$ot['multiplier_points']) ?>×
                                </div>
                            </div>
                            <div class="text-right">
                                <div class="text-base font-extrabold tabular-nums text-signal">Rp <?= number_format((float)$ot['overtime_pay'], 0, ',', '.') ?></div>
                                <?php if ($ot['status'] === 'Menunggu'): ?>
                                    <form action="index.php?page=staff_portal&tab=overtime&action=cancel_overtime" method="POST" class="mt-1" onsubmit="return confirm('Batalkan pengajuan lembur ini?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$ot['id'] ?>">
                                        <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger">Batalkan</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($ot['status'] === 'Ditolak' && !empty($ot['reject_reason'])): ?>
                            <div class="mt-2 rounded-md border border-danger/40 bg-danger/5 px-3 py-2 text-xs text-danger">
                                <strong>Alasan Penolakan:</strong> <?= htmlspecialchars($ot['reject_reason']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

    <?php elseif ($tab === 'contract'): ?>
        <section class="ui-card overflow-hidden">
            <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Kontrak Kerja Saya (PKWT / PKWTT)</h3>
            </div>
            <?php if (empty($my_contracts)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada kontrak kerja yang ditautkan ke akun Anda. Hubungi HRD/Admin bila diperlukan.</div>
            <?php else: ?>
                <div class="divide-y divide-border">
                    <?php foreach ($my_contracts as $ct): ?>
                    <div class="flex flex-wrap items-center justify-between gap-3 p-4 sm:p-5">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="ui-badge <?= $ct['contract_type'] === 'PKWTT' ? 'ui-badge-signal' : 'ui-badge-accent' ?>"><?= htmlspecialchars($ct['contract_type']) ?></span>
                                <span class="ui-badge <?= $ct['status'] === 'Aktif' ? 'ui-badge-signal' : 'ui-badge-muted' ?>"><?= htmlspecialchars($ct['status']) ?></span>
                                <span class="font-mono text-xs text-muted-foreground"><?= htmlspecialchars($ct['contract_number']) ?></span>
                            </div>
                            <div class="mt-1.5 text-sm font-bold"><?= htmlspecialchars($ct['job_title']) ?><?= !empty($ct['department']) ? ' · ' . htmlspecialchars($ct['department']) : '' ?></div>
                            <div class="mt-0.5 text-xs text-muted-foreground">
                                Mulai: <?= hrd_format_date_id($ct['start_date']) ?>
                                <?php if ($ct['contract_type'] === 'PKWT' && !empty($ct['end_date'])): ?>
                                    · Berakhir: <?= hrd_format_date_id($ct['end_date']) ?> (<?= (int)$ct['duration_months'] ?> bulan)
                                <?php else: ?>
                                    · Perjanjian Kerja Waktu Tidak Tertentu (Tetap)
                                <?php endif; ?>
                            </div>
                        </div>
                        <a href="index.php?page=hrd_contract_print&id=<?= (int)$ct['id'] ?>" class="ui-btn ui-btn-sm ui-btn-primary">
                            <i class="fas fa-print"></i> Lihat / Cetak Kontrak
                        </a>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>

<script>
(function () {
    // Live WIB clock
    const clockEl = document.getElementById('liveClockWib');
    if (clockEl) {
        setInterval(function () {
            const d = new Date();
            const hh = String(d.getHours()).padStart(2, '0');
            const mm = String(d.getMinutes()).padStart(2, '0');
            const ss = String(d.getSeconds()).padStart(2, '0');
            clockEl.innerHTML = hh + ':' + mm + ':' + ss + ' <span class="text-xs font-semibold text-muted-foreground">WIB</span>';
        }, 1000);
    }

    // Reimbursement receipt preview
    const receiptIn = document.getElementById('reimbReceiptInput');
    const receiptPrev = document.getElementById('reimbReceiptPreview');
    if (receiptIn && receiptPrev) {
        receiptIn.addEventListener('change', function () {
            const f = this.files && this.files[0];
            if (!f) { receiptPrev.classList.add('hidden'); return; }
            const r = new FileReader();
            r.onload = function (ev) {
                receiptPrev.src = ev.target.result;
                receiptPrev.classList.remove('hidden');
            };
            r.readAsDataURL(f);
        });
    }

    // Face attendance camera & GPS widget
    const form = document.getElementById('faceAttendanceForm');
    if (!form) return;

    const requirePhoto = <?= !empty($hrd_cfg['require_face_photo']) ? 'true' : 'false' ?>;
    const requireGps = <?= !empty($hrd_cfg['require_gps']) ? 'true' : 'false' ?>;
    const video = document.getElementById('faceVideo');
    const previewImg = document.getElementById('facePreviewImg');
    const guide = document.getElementById('faceGuideOverlay');
    const badge = document.getElementById('faceDetectorBadge');
    const btnCapture = document.getElementById('btnCaptureFace');
    const btnRetake = document.getElementById('btnRetakeFace');
    const dataInput = document.getElementById('facePhotoData');
    const liveBox = document.getElementById('liveCameraBox');
    const fallbackBox = document.getElementById('fallbackCameraBox');
    const fileInput = document.getElementById('faceFileFallback');
    const fallbackPrev = document.getElementById('faceFallbackPreview');
    const gpsText = document.getElementById('gpsStatusText');
    const gpsLabelText = document.getElementById('gpsLabelText');
    const btnRefreshGps = document.getElementById('btnRefreshGps');
    const latEl = document.getElementById('attLat');
    const lngEl = document.getElementById('attLng');
    const accEl = document.getElementById('attAccuracy');
    const chkFieldDuty = document.getElementById('chkFieldDuty');
    const fieldDutyBox = document.getElementById('fieldDutyBox');
    const fieldLocationInput = document.getElementById('fieldLocationInput');
    const attNoteLabel = document.getElementById('attNoteLabel');
    const attNoteInput = document.getElementById('attNoteInput');

    function syncFieldDutyUI() {
        const active = !!(chkFieldDuty && chkFieldDuty.checked);
        if (fieldDutyBox) fieldDutyBox.classList.toggle('hidden', !active);
        if (fieldLocationInput) fieldLocationInput.required = active;
        if (attNoteInput) {
            attNoteInput.required = active;
            attNoteInput.placeholder = active ? 'Misal: Urgent kabel FO putus rumah Pak Budi' : 'Misal: Tugas pemasangan area Utara';
        }
        if (attNoteLabel) {
            attNoteLabel.textContent = active ? 'Keterangan Urgent / Tugas Lapangan (Wajib)' : 'Catatan (opsional)';
            attNoteLabel.classList.toggle('font-semibold', active);
            attNoteLabel.classList.toggle('text-foreground', active);
            attNoteLabel.classList.toggle('text-muted-foreground', !active);
        }
        if (gpsLabelText) {
            gpsLabelText.textContent = (requireGps || active) ? '(Wajib)' : '(Opsional)';
        }
    }

    if (chkFieldDuty) {
        chkFieldDuty.addEventListener('change', function () {
            syncFieldDutyUI();
            if (chkFieldDuty.checked && (!latEl.value || !lngEl.value)) {
                detectGps();
            }
        });
        syncFieldDutyUI();
    }

    let stream = null;
    let detectorTimer = null;

    function switchToFallback(reason) {
        if (liveBox) liveBox.classList.add('hidden');
        if (fallbackBox) fallbackBox.classList.remove('hidden');
        if (reason && badge) badge.textContent = reason;
    }

    async function startCamera() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            switchToFallback();
            return;
        }
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: { ideal: 'user' }, width: { ideal: 720 }, height: { ideal: 720 } },
                audio: false
            });
            video.srcObject = stream;
            await video.play();

            // Progressive enhancement: use browser FaceDetector API when available
            if ('FaceDetector' in window) {
                try {
                    const detector = new window.FaceDetector({ fastMode: true, maxDetectedFaces: 1 });
                    detectorTimer = setInterval(async function () {
                        if (!video || video.readyState < 2 || !previewImg.classList.contains('hidden')) return;
                        try {
                            const faces = await detector.detect(video);
                            if (faces && faces.length > 0) {
                                badge.textContent = 'Wajah terdeteksi — siap foto';
                                badge.style.background = 'rgba(16, 185, 129, 0.85)';
                            } else {
                                badge.textContent = 'Posisikan wajah di dalam oval';
                                badge.style.background = 'rgba(0, 0, 0, 0.7)';
                            }
                        } catch (e) { clearInterval(detectorTimer); }
                    }, 600);
                } catch (e) {}
            }
        } catch (err) {
            switchToFallback();
        }
    }

    startCamera();

    if (btnCapture) {
        btnCapture.addEventListener('click', function () {
            if (!video || !video.videoWidth) return;
            const size = 640;
            const vw = video.videoWidth;
            const vh = video.videoHeight;
            const side = Math.min(vw, vh);
            const sx = (vw - side) / 2;
            const sy = (vh - side) / 2;

            const canvas = document.createElement('canvas');
            canvas.width = size;
            canvas.height = size;
            const ctx = canvas.getContext('2d');
            // Mirror horizontally to match preview
            ctx.translate(size, 0);
            ctx.scale(-1, 1);
            ctx.drawImage(video, sx, sy, side, side, 0, 0, size, size);

            const dataUrl = canvas.toDataURL('image/jpeg', 0.82);
            dataInput.value = dataUrl;
            previewImg.src = dataUrl;
            previewImg.classList.remove('hidden');
            video.classList.add('hidden');
            if (guide) guide.classList.add('hidden');
            badge.textContent = 'Foto wajah siap dikirim';
            badge.style.background = 'rgba(16, 185, 129, 0.9)';
            btnCapture.classList.add('hidden');
            btnRetake.classList.remove('hidden');
        });
    }

    if (btnRetake) {
        btnRetake.addEventListener('click', function () {
            dataInput.value = '';
            previewImg.src = '';
            previewImg.classList.add('hidden');
            video.classList.remove('hidden');
            if (guide) guide.classList.remove('hidden');
            badge.textContent = 'Posisikan wajah di dalam oval';
            badge.style.background = 'rgba(0, 0, 0, 0.7)';
            btnRetake.classList.add('hidden');
            btnCapture.classList.remove('hidden');
        });
    }

    if (fileInput) {
        fileInput.addEventListener('change', function () {
            const f = this.files && this.files[0];
            if (!f) { fallbackPrev.classList.add('hidden'); return; }
            const r = new FileReader();
            r.onload = function (ev) {
                fallbackPrev.src = ev.target.result;
                fallbackPrev.classList.remove('hidden');
            };
            r.readAsDataURL(f);
        });
    }

    function detectGps() {
        if (!gpsText) return;
        if (!navigator.geolocation) {
            gpsText.textContent = 'Browser tidak mendukung GPS.';
            return;
        }
        gpsText.textContent = 'Mendeteksi lokasi...';
        navigator.geolocation.getCurrentPosition(
            function (pos) {
                latEl.value = pos.coords.latitude.toFixed(6);
                lngEl.value = pos.coords.longitude.toFixed(6);
                accEl.value = Math.round(pos.coords.accuracy || 0);
                gpsText.textContent = latEl.value + ', ' + lngEl.value + ' (akurasi ±' + accEl.value + ' m)';
            },
            function () {
                const needGps = requireGps || !!(chkFieldDuty && chkFieldDuty.checked);
                gpsText.textContent = needGps ? 'GPS gagal dideteksi — aktifkan izin lokasi browser.' : 'GPS tidak aktif (opsional).';
            },
            { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 }
        );
    }

    detectGps();
    if (btnRefreshGps) {
        btnRefreshGps.addEventListener('click', detectGps);
    }

    form.addEventListener('submit', function (e) {
        const isFieldDuty = !!(chkFieldDuty && chkFieldDuty.checked);
        const hasLivePhoto = dataInput && dataInput.value.trim() !== '';
        const hasFilePhoto = fileInput && fileInput.files && fileInput.files.length > 0;
        if ((requirePhoto || isFieldDuty) && !hasLivePhoto && !hasFilePhoto) {
            e.preventDefault();
            alert(isFieldDuty
                ? 'Absen tugas lapangan wajib mengambil foto wajah di lokasi terlebih dahulu.'
                : 'Silakan ambil foto wajah terlebih dahulu sebelum mengirim absensi.');
            return;
        }
        if ((requireGps || isFieldDuty) && (!latEl.value || !lngEl.value)) {
            e.preventDefault();
            alert(isFieldDuty
                ? 'Absen tugas lapangan wajib mengaktifkan lokasi GPS agar titik pelanggan terekam.'
                : 'Lokasi GPS wajib aktif sebelum mengirim absensi.');
            return;
        }
        if (isFieldDuty) {
            if (!fieldLocationInput || fieldLocationInput.value.trim().length < 3) {
                e.preventDefault();
                alert('Isi nama pelanggan / lokasi tugas lapangan terlebih dahulu.');
                if (fieldLocationInput) fieldLocationInput.focus();
                return;
            }
            if (!attNoteInput || attNoteInput.value.trim().length < 5) {
                e.preventDefault();
                alert('Isi keterangan gangguan / alasan tugas lapangan minimal 5 karakter.');
                if (attNoteInput) attNoteInput.focus();
                return;
            }
        }
    });

    window.addEventListener('beforeunload', function () {
        if (detectorTimer) clearInterval(detectorTimer);
        if (stream) stream.getTracks().forEach(t => t.stop());
    });
})();
</script>
