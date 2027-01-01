<?php
/**
 * Panel Manajemen HRD (Admin & Bendahara):
 * - Absensi Karyawan & Rekap CSV
 * - Kontrak Kerja PKWT / PKWTT sesuai UU Ketenagakerjaan & PP 35/2021
 * - Persetujuan & Pencairan Reimbursement (terintegrasi Kas & Pengeluaran)
 * - Pengaturan HRD (Admin only)
 */
if (app_scope_role() !== 'admin') {
    echo "<div class='ui-card p-10 text-center'><h2 class='m-0 text-xl font-bold'>Akses ditolak</h2></div>";
    return;
}

$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);
$u_id = (int)($_SESSION['user_id'] ?? 0);
$raw_role = (string)($_SESSION['user_role'] ?? 'admin');
$is_super_hrd = ($raw_role === 'admin');

$action = (string)($_GET['action'] ?? '');
$allowed_tabs = $is_super_hrd
    ? ['employees', 'kasbon', 'overtime', 'attendance', 'leaves', 'contracts', 'jobdesks', 'reimbursements', 'settings']
    : ['employees', 'kasbon', 'overtime', 'attendance', 'leaves', 'contracts', 'jobdesks', 'reimbursements'];
$tab = in_array($_GET['tab'] ?? '', $allowed_tabs, true) ? $_GET['tab'] : 'attendance';

$att_dir_fs = __DIR__ . '/../../public/uploads/hrd/attendance';
$reimb_dir_fs = __DIR__ . '/../../public/uploads/hrd/reimbursements';
$hrd_cfg = hrd_settings_get($db, $tenant_id);

// ---------------------------------------------------------------------
// CSV Export (must run before any HTML output)
// ---------------------------------------------------------------------
if ($action === 'export_attendance_csv') {
    $df = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date_from'] ?? '') ? $_GET['date_from'] : date('Y-m-01');
    $dt = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date_to'] ?? '') ? $_GET['date_to'] : date('Y-m-d');
    $f_uid = intval($_GET['user_id'] ?? 0);
    $f_st = trim((string)($_GET['status'] ?? ''));
    $f_field = trim((string)($_GET['field_filter'] ?? ''));

    $sql = "
        SELECT a.work_date, u.name, u.role, a.status, a.clock_in_at, a.clock_out_at,
               a.late_minutes, a.work_minutes, a.clock_in_lat, a.clock_in_lng, a.clock_in_note,
               a.is_field_duty, a.field_location, a.field_verify_status, a.field_verify_note
        FROM hrd_attendances a
        JOIN users u ON u.id = a.user_id
        WHERE a.tenant_id = ? AND a.work_date BETWEEN ? AND ?
    ";
    $params = [$tenant_id, $df, $dt];
    if ($f_uid > 0) { $sql .= " AND a.user_id = ?"; $params[] = $f_uid; }
    if ($f_st !== '') { $sql .= " AND a.status = ?"; $params[] = $f_st; }
    if ($f_field === 'pending') { $sql .= " AND a.is_field_duty = 1 AND a.field_verify_status = 'Menunggu'"; }
    elseif ($f_field === 'field') { $sql .= " AND a.is_field_duty = 1"; }
    elseif ($f_field === 'office') { $sql .= " AND COALESCE(a.is_field_duty, 0) = 0"; }
    $sql .= " ORDER BY a.work_date DESC, u.name ASC";
    $st = $db->prepare($sql);
    $st->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Rekap_Absensi_' . $df . '_sd_' . $dt . '.csv"');
    $out = fopen('php://output', 'w');
    fputs($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Tanggal', 'Nama Karyawan', 'Role', 'Status', 'Mode Absen', 'Lokasi Lapangan', 'Verifikasi Lapangan', 'Jam Masuk', 'Jam Pulang', 'Telat (Menit)', 'Durasi Kerja (Menit)', 'Koordinat Masuk', 'Catatan']);
    while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        $coord = ($row['clock_in_lat'] && $row['clock_in_lng']) ? ($row['clock_in_lat'] . ',' . $row['clock_in_lng']) : '-';
        $mode_label = !empty($row['is_field_duty']) ? 'Tugas Lapangan' : 'Normal / Kantor';
        $ver_label = !empty($row['is_field_duty']) ? ($row['field_verify_status'] ?: 'Menunggu') : '-';
        if (!empty($row['is_field_duty']) && !empty($row['field_verify_note'])) {
            $ver_label .= ' (' . $row['field_verify_note'] . ')';
        }
        fputcsv($out, [
            $row['work_date'],
            $row['name'],
            $row['role'],
            $row['status'],
            $mode_label,
            $row['field_location'] ?: '-',
            $ver_label,
            $row['clock_in_at'] ? date('H:i:s', strtotime($row['clock_in_at'])) : '-',
            $row['clock_out_at'] ? date('H:i:s', strtotime($row['clock_out_at'])) : '-',
            (int)$row['late_minutes'],
            (int)$row['work_minutes'],
            $coord,
            $row['clock_in_note'] ?: '-',
        ]);
    }
    fclose($out);
    exit;
}

// ---------------------------------------------------------------------
// POST Handlers
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_settings') {
    $redir = 'index.php?page=admin_hrd&tab=settings';
    if (!$is_super_hrd) {
        header('Location: index.php?page=admin_hrd&msg=forbidden_role');
        exit;
    }
    $err = hrd_settings_save($db, $tenant_id, $_POST);
    header('Location: ' . $redir . ($err ? '&err=' . urlencode($err) : '&msg=hrd_settings_saved'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'manual_attendance') {
    $redir = 'index.php?page=admin_hrd&tab=attendance';
    $emp_id = intval($_POST['user_id'] ?? 0);
    $work_date = trim((string)($_POST['work_date'] ?? date('Y-m-d')));
    $status = trim((string)($_POST['status'] ?? 'Hadir'));
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 250);
    $in_time = trim((string)($_POST['clock_in_time'] ?? ''));
    $out_time = trim((string)($_POST['clock_out_time'] ?? ''));

    $st_u = $db->prepare("SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role IN ('teknisi', 'collector') LIMIT 1");
    $st_u->execute([$emp_id, $tenant_id]);
    if (!$st_u->fetchColumn()) {
        header('Location: ' . $redir . '&err=' . urlencode('Karyawan teknisi/penagih tidak ditemukan pada tenant ini.'));
        exit;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $work_date)) {
        header('Location: ' . $redir . '&err=' . urlencode('Tanggal absensi tidak valid.'));
        exit;
    }
    if (!in_array($status, ['Hadir', 'Terlambat', 'Libur', 'Izin', 'Sakit', 'Cuti', 'Alpha'], true)) {
        $status = 'Hadir';
    }

    $clock_in_at = preg_match('/^\d{2}:\d{2}$/', $in_time) ? ($work_date . ' ' . $in_time . ':00') : null;
    $clock_out_at = preg_match('/^\d{2}:\d{2}$/', $out_time) ? ($work_date . ' ' . $out_time . ':00') : null;
    $late_min = 0;
    if ($clock_in_at && in_array($status, ['Hadir', 'Terlambat'], true)) {
        $sched = strtotime($work_date . ' ' . ($hrd_cfg['work_start'] ?? '08:00') . ':00');
        $tol = max(0, (int)($hrd_cfg['late_tolerance_minutes'] ?? 15)) * 60;
        if (strtotime($clock_in_at) > ($sched + $tol)) {
            $late_min = (int)ceil((strtotime($clock_in_at) - $sched) / 60);
        }
    }
    $work_min = ($clock_in_at && $clock_out_at) ? max(0, (int)round((strtotime($clock_out_at) - strtotime($clock_in_at)) / 60)) : 0;

    $db->prepare("
        INSERT INTO hrd_attendances (
            tenant_id, user_id, work_date, clock_in_at, clock_out_at,
            clock_in_note, status, late_minutes, work_minutes, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(tenant_id, user_id, work_date) DO UPDATE SET
            clock_in_at = COALESCE(excluded.clock_in_at, hrd_attendances.clock_in_at),
            clock_out_at = COALESCE(excluded.clock_out_at, hrd_attendances.clock_out_at),
            clock_in_note = excluded.clock_in_note,
            status = excluded.status,
            late_minutes = excluded.late_minutes,
            work_minutes = CASE WHEN excluded.work_minutes > 0 THEN excluded.work_minutes ELSE hrd_attendances.work_minutes END
    ")->execute([$tenant_id, $emp_id, $work_date, $clock_in_at, $clock_out_at, $note, $status, $late_min, $work_min, date('Y-m-d H:i:s')]);

    header('Location: ' . $redir . '&msg=attendance_saved');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'verify_field_attendance') {
    $redir = 'index.php?page=admin_hrd&tab=attendance';
    $aid = intval($_POST['id'] ?? 0);
    $decision = trim((string)($_POST['decision'] ?? ''));
    $verify_note = mb_substr(trim((string)($_POST['verify_note'] ?? '')), 0, 250);
    $mark_alpha = !empty($_POST['mark_alpha']) ? 1 : 0;

    $st_row = $db->prepare("SELECT * FROM hrd_attendances WHERE id = ? AND tenant_id = ? AND is_field_duty = 1 LIMIT 1");
    $st_row->execute([$aid, $tenant_id]);
    $att_row = $st_row->fetch(PDO::FETCH_ASSOC);
    if (!$att_row) {
        header('Location: ' . $redir . '&err=' . urlencode('Data absensi tugas lapangan tidak ditemukan.'));
        exit;
    }

    $now_str = date('Y-m-d H:i:s');
    if ($decision === 'approve') {
        $db->prepare("
            UPDATE hrd_attendances
            SET field_verify_status = 'Disetujui', field_verified_by = ?, field_verified_at = ?, field_verify_note = ?
            WHERE id = ? AND tenant_id = ?
        ")->execute([$u_id, $now_str, $verify_note, $aid, $tenant_id]);
        header('Location: ' . $redir . '&msg=field_att_approved');
        exit;
    }

    if ($decision === 'reject') {
        if ($verify_note === '') {
            header('Location: ' . $redir . '&err=' . urlencode('Alasan penolakan absensi tugas lapangan wajib diisi.'));
            exit;
        }
        if ($mark_alpha === 1) {
            $db->prepare("
                UPDATE hrd_attendances
                SET field_verify_status = 'Ditolak', field_verified_by = ?, field_verified_at = ?, field_verify_note = ?,
                    status = 'Alpha', late_minutes = 0
                WHERE id = ? AND tenant_id = ?
            ")->execute([$u_id, $now_str, $verify_note, $aid, $tenant_id]);
        } else {
            $db->prepare("
                UPDATE hrd_attendances
                SET field_verify_status = 'Ditolak', field_verified_by = ?, field_verified_at = ?, field_verify_note = ?
                WHERE id = ? AND tenant_id = ?
            ")->execute([$u_id, $now_str, $verify_note, $aid, $tenant_id]);
        }
        header('Location: ' . $redir . '&msg=field_att_rejected');
        exit;
    }

    header('Location: ' . $redir . '&err=' . urlencode('Keputusan verifikasi tidak valid.'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_attendance') {
    $redir = 'index.php?page=admin_hrd&tab=attendance';
    if (!$is_super_hrd) {
        header('Location: ' . $redir . '&msg=forbidden_role');
        exit;
    }
    $aid = intval($_POST['id'] ?? 0);
    if ($aid > 0) {
        $st = $db->prepare("SELECT clock_in_photo, clock_out_photo FROM hrd_attendances WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$aid, $tenant_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            hrd_unlink_upload($row['clock_in_photo'] ?? null, 'attendance');
            hrd_unlink_upload($row['clock_out_photo'] ?? null, 'attendance');
            $db->prepare("DELETE FROM hrd_attendances WHERE id = ? AND tenant_id = ?")->execute([$aid, $tenant_id]);
        }
    }
    header('Location: ' . $redir . '&msg=deleted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_contract') {
    $redir = 'index.php?page=admin_hrd&tab=contracts';
    $cid = intval($_POST['id'] ?? 0);
    $res = hrd_contract_validate($_POST);
    if (!$res['ok']) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error']));
        exit;
    }
    $c = $res['clean'];
    if ($c['user_id']) {
        $st_u = $db->prepare("SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role IN ('teknisi', 'collector') LIMIT 1");
        $st_u->execute([$c['user_id'], $tenant_id]);
        if (!$st_u->fetchColumn()) {
            $c['user_id'] = null;
        }
    }
    if ($c['contract_number'] === '') {
        $c['contract_number'] = hrd_contract_next_number($db, $tenant_id, $c['contract_type']);
    }
    if ($c['signer_name'] === '') {
        $c['signer_name'] = $hrd_cfg['signer_name'] ?: ($_SESSION['user_name'] ?? 'Pimpinan');
    }
    $now_str = date('Y-m-d H:i:s');

    if ($cid > 0) {
        $st_own = $db->prepare("SELECT id FROM hrd_contracts WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st_own->execute([$cid, $tenant_id]);
        if (!$st_own->fetchColumn()) {
            header('Location: ' . $redir . '&err=' . urlencode('Kontrak tidak ditemukan.'));
            exit;
        }
        $db->prepare("
            UPDATE hrd_contracts SET
                user_id=?, contract_number=?, contract_type=?, employee_name=?, employee_nik=?,
                employee_birth_place=?, employee_birth_date=?, employee_gender=?, employee_address=?, employee_phone=?,
                job_title=?, department=?, work_location=?, start_date=?, end_date=?,
                duration_months=?, probation_months=?, base_salary=?, allowances=?, allowance_detail=?,
                wage_items_json=?, weekly_off_days=?, annual_leave_days=?,
                pkwt_basis=?, pkwt_project_name=?, jobdesk_id=?, business_field=?, work_days_system=?,
                meal_allowance_daily=?, transport_allowance_daily=?, pay_day=?,
                late_tolerance_minutes=?, late_penalty_amount=?, late_cut_meal=?, nda_years=?, overtime_eligible=?,
                work_hours=?, job_scope=?, bpjs_kesehatan=?, bpjs_ketenagakerjaan=?,
                pkwt_compensation_note=?, custom_clauses=?, signer_name=?, signer_title=?,
                signed_place=?, signed_date=?, status=?, updated_at=?
            WHERE id=? AND tenant_id=?
        ")->execute([
            $c['user_id'], $c['contract_number'], $c['contract_type'], $c['employee_name'], $c['employee_nik'],
            $c['employee_birth_place'], $c['employee_birth_date'], $c['employee_gender'], $c['employee_address'], $c['employee_phone'],
            $c['job_title'], $c['department'], $c['work_location'], $c['start_date'], $c['end_date'],
            $c['duration_months'], $c['probation_months'], $c['base_salary'], $c['allowances'], $c['allowance_detail'],
            $c['wage_items_json'], $c['weekly_off_days'], $c['annual_leave_days'],
            $c['pkwt_basis'], $c['pkwt_project_name'], $c['jobdesk_id'], $c['business_field'], $c['work_days_system'],
            $c['meal_allowance_daily'], $c['transport_allowance_daily'], $c['pay_day'],
            $c['late_tolerance_minutes'], $c['late_penalty_amount'], $c['late_cut_meal'], $c['nda_years'], $c['overtime_eligible'],
            $c['work_hours'], $c['job_scope'], $c['bpjs_kesehatan'], $c['bpjs_ketenagakerjaan'],
            $c['pkwt_compensation_note'], $c['custom_clauses'], $c['signer_name'], $c['signer_title'],
            $c['signed_place'], $c['signed_date'], $c['status'], $now_str,
            $cid, $tenant_id,
        ]);
        $saved_id = $cid;
    } else {
        $db->prepare("
            INSERT INTO hrd_contracts (
                tenant_id, user_id, contract_number, contract_type, employee_name, employee_nik,
                employee_birth_place, employee_birth_date, employee_gender, employee_address, employee_phone,
                job_title, department, work_location, start_date, end_date,
                duration_months, probation_months, base_salary, allowances, allowance_detail,
                wage_items_json, weekly_off_days, annual_leave_days,
                pkwt_basis, pkwt_project_name, jobdesk_id, business_field, work_days_system,
                meal_allowance_daily, transport_allowance_daily, pay_day,
                late_tolerance_minutes, late_penalty_amount, late_cut_meal, nda_years, overtime_eligible,
                work_hours, job_scope, bpjs_kesehatan, bpjs_ketenagakerjaan,
                pkwt_compensation_note, custom_clauses, signer_name, signer_title,
                signed_place, signed_date, status, created_by, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $tenant_id, $c['user_id'], $c['contract_number'], $c['contract_type'], $c['employee_name'], $c['employee_nik'],
            $c['employee_birth_place'], $c['employee_birth_date'], $c['employee_gender'], $c['employee_address'], $c['employee_phone'],
            $c['job_title'], $c['department'], $c['work_location'], $c['start_date'], $c['end_date'],
            $c['duration_months'], $c['probation_months'], $c['base_salary'], $c['allowances'], $c['allowance_detail'],
            $c['wage_items_json'], $c['weekly_off_days'], $c['annual_leave_days'],
            $c['pkwt_basis'], $c['pkwt_project_name'], $c['jobdesk_id'], $c['business_field'], $c['work_days_system'],
            $c['meal_allowance_daily'], $c['transport_allowance_daily'], $c['pay_day'],
            $c['late_tolerance_minutes'], $c['late_penalty_amount'], $c['late_cut_meal'], $c['nda_years'], $c['overtime_eligible'],
            $c['work_hours'], $c['job_scope'], $c['bpjs_kesehatan'], $c['bpjs_ketenagakerjaan'],
            $c['pkwt_compensation_note'], $c['custom_clauses'], $c['signer_name'], $c['signer_title'],
            $c['signed_place'], $c['signed_date'], $c['status'], $u_id, $now_str, $now_str,
        ]);
        $saved_id = (int)$db->lastInsertId();
    }

    audit_log(
        $db,
        'hrd_contract_save',
        'hrd_contracts',
        $saved_id,
        'Menyimpan kontrak ' . $c['contract_type'] . ' (' . $c['contract_number'] . ') untuk ' . $c['employee_name'] . ' - ' . $c['job_title'],
        ['contract_type' => $c['contract_type'], 'start_date' => $c['start_date'], 'end_date' => $c['end_date'], 'base_salary' => $c['base_salary']]
    );

    if (($_POST['after_save'] ?? '') === 'review') {
        header('Location: index.php?page=hrd_contract_print&id=' . $saved_id . '&mode=review&back=' . rawurlencode('index.php?page=admin_hrd&tab=contracts'));
        exit;
    }

    header('Location: ' . $redir . '&msg=contract_saved');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_jobdesk') {
    $redir = 'index.php?page=admin_hrd&tab=jobdesks';
    $res = hrd_jobdesk_save($db, $tenant_id, $_POST);
    if (!$res['ok']) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error']));
        exit;
    }
    audit_log($db, 'hrd_jobdesk_save', 'hrd_contract_jobdesks', $res['id'], 'Menyimpan template jobdesk kontrak: ' . trim((string)($_POST['name'] ?? '')), ['mode' => $res['mode']]);
    header('Location: ' . $redir . '&msg=jobdesk_saved');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_jobdesk') {
    $redir = 'index.php?page=admin_hrd&tab=jobdesks';
    if (!$is_super_hrd) {
        header('Location: ' . $redir . '&msg=forbidden_role');
        exit;
    }
    $jid = intval($_POST['id'] ?? 0);
    if ($jid > 0) {
        hrd_jobdesk_delete($db, $tenant_id, $jid);
        audit_log($db, 'hrd_jobdesk_delete', 'hrd_contract_jobdesks', $jid, "Menghapus template jobdesk kontrak #$jid");
    }
    header('Location: ' . $redir . '&msg=deleted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_employee') {
    $redir = 'index.php?page=admin_hrd&tab=employees';
    $res = hrd_employee_save($db, $tenant_id, $_POST);
    if (empty($res['ok'])) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error'] ?? 'Gagal menyimpan data karyawan.'));
        exit;
    }
    audit_log($db, 'hrd_employee_save', 'hrd_employees', $res['id'], 'Menyimpan data karyawan: ' . trim((string)($_POST['full_name'] ?? '')), ['mode' => $res['mode']]);
    header('Location: ' . $redir . '&msg=employee_saved');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_employee') {
    $redir = 'index.php?page=admin_hrd&tab=employees';
    if (!$is_super_hrd) {
        header('Location: ' . $redir . '&msg=forbidden_role');
        exit;
    }
    $eid = intval($_POST['id'] ?? 0);
    if ($eid > 0) {
        hrd_employee_delete($db, $tenant_id, $eid);
        audit_log($db, 'hrd_employee_delete', 'hrd_employees', $eid, "Menghapus data karyawan #$eid");
    }
    header('Location: ' . $redir . '&msg=deleted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create_kasbon') {
    $redir = 'index.php?page=admin_hrd&tab=kasbon';
    $auto_disburse = !empty($_POST['disburse_now']);
    $res = hrd_kasbon_create($db, $tenant_id, $_POST, $u_id, $auto_disburse);
    if (empty($res['ok'])) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error'] ?? 'Gagal mencatat kasbon.'));
        exit;
    }
    audit_log($db, 'hrd_kasbon_create', 'hrd_cash_advances', $res['id'], 'Mencatat kasbon baru Rp ' . number_format((float)($_POST['amount'] ?? 0), 0, ',', '.') . ($auto_disburse ? ' (langsung dicairkan)' : ''));
    header('Location: ' . $redir . '&msg=' . ($auto_disburse ? 'kasbon_disbursed' : 'kasbon_created'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'approve_kasbon') {
    $redir = 'index.php?page=admin_hrd&tab=kasbon';
    $kid = intval($_POST['id'] ?? 0);
    if ($kid > 0) {
        $now = date('Y-m-d H:i:s');
        $db->prepare("UPDATE hrd_cash_advances SET status = 'Disetujui', approved_by = ?, approved_at = ?, updated_at = ? WHERE id = ? AND tenant_id = ? AND status = 'Menunggu'")
           ->execute([$u_id, $now, $now, $kid, $tenant_id]);
        audit_log($db, 'hrd_kasbon_approve', 'hrd_cash_advances', $kid, "Menyetujui kasbon #$kid");
    }
    header('Location: ' . $redir . '&msg=kasbon_approved');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'reject_kasbon') {
    $redir = 'index.php?page=admin_hrd&tab=kasbon';
    $kid = intval($_POST['id'] ?? 0);
    $reason = mb_substr(trim((string)($_POST['reject_reason'] ?? '')), 0, 500);
    if ($reason === '') {
        header('Location: ' . $redir . '&err=' . urlencode('Alasan penolakan kasbon wajib diisi.'));
        exit;
    }
    $now = date('Y-m-d H:i:s');
    $db->prepare("UPDATE hrd_cash_advances SET status = 'Ditolak', approved_by = ?, approved_at = ?, reject_reason = ?, updated_at = ? WHERE id = ? AND tenant_id = ? AND status IN ('Menunggu', 'Disetujui')")
       ->execute([$u_id, $now, $reason, $now, $kid, $tenant_id]);
    audit_log($db, 'hrd_kasbon_reject', 'hrd_cash_advances', $kid, "Menolak kasbon #$kid: $reason");
    header('Location: ' . $redir . '&msg=kasbon_rejected');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'disburse_kasbon') {
    $redir = 'index.php?page=admin_hrd&tab=kasbon';
    $kid = intval($_POST['id'] ?? 0);
    $res = hrd_kasbon_disburse($db, $tenant_id, $kid, $u_id, $_POST);
    if (empty($res['ok'])) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error'] ?? 'Gagal mencairkan kasbon.'));
        exit;
    }
    audit_log($db, 'hrd_kasbon_disburse', 'hrd_cash_advances', $kid, "Mencairkan kasbon #$kid");
    header('Location: ' . $redir . '&msg=kasbon_disbursed');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'repay_kasbon') {
    $redir = 'index.php?page=admin_hrd&tab=kasbon';
    $kid = intval($_POST['id'] ?? 0);
    $res = hrd_kasbon_repay($db, $tenant_id, $kid, $u_id, $_POST);
    if (empty($res['ok'])) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error'] ?? 'Gagal mencatat cicilan kasbon.'));
        exit;
    }
    audit_log($db, 'hrd_kasbon_repay', 'hrd_cash_advances', $kid, "Mencatat cicilan kasbon #$kid Rp " . number_format((float)($_POST['amount'] ?? 0), 0, ',', '.') . ' (' . $res['status'] . ')');
    header('Location: ' . $redir . '&msg=' . ($res['status'] === 'Lunas' ? 'kasbon_paid_off' : 'kasbon_repaid'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_kasbon') {
    $redir = 'index.php?page=admin_hrd&tab=kasbon';
    if (!$is_super_hrd) {
        header('Location: ' . $redir . '&msg=forbidden_role');
        exit;
    }
    $kid = intval($_POST['id'] ?? 0);
    if ($kid > 0) {
        $db->prepare("DELETE FROM hrd_cash_advances WHERE id = ? AND tenant_id = ?")->execute([$kid, $tenant_id]);
        audit_log($db, 'hrd_kasbon_delete', 'hrd_cash_advances', $kid, "Menghapus data kasbon #$kid");
    }
    header('Location: ' . $redir . '&msg=deleted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create_overtime') {
    $redir = 'index.php?page=admin_hrd&tab=overtime';
    $auto_app = !empty($_POST['approve_now']);
    $res = hrd_overtime_create($db, $tenant_id, $_POST, $u_id, $auto_app);
    if (empty($res['ok'])) {
        header('Location: ' . $redir . '&err=' . urlencode($res['error'] ?? 'Gagal mencatat lembur.'));
        exit;
    }
    audit_log($db, 'hrd_overtime_create', 'hrd_overtimes', $res['id'], 'Mencatat lembur ' . ($_POST['hours'] ?: ($_POST['start_time'] . '-' . $_POST['end_time'])) . ($auto_app ? ' (disetujui)' : ''));
    header('Location: ' . $redir . '&msg=' . ($auto_app ? 'ot_approved' : 'ot_created'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'approve_overtime') {
    $redir = 'index.php?page=admin_hrd&tab=overtime';
    $oid = intval($_POST['id'] ?? 0);
    if ($oid > 0) {
        $now = date('Y-m-d H:i:s');
        $db->prepare("UPDATE hrd_overtimes SET status = 'Disetujui', approved_by = ?, approved_at = ?, reject_reason = NULL, updated_at = ? WHERE id = ? AND tenant_id = ? AND status = 'Menunggu'")
           ->execute([$u_id, $now, $now, $oid, $tenant_id]);
        audit_log($db, 'hrd_overtime_approve', 'hrd_overtimes', $oid, "Menyetujui lembur #$oid");
    }
    header('Location: ' . $redir . '&msg=ot_approved');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'reject_overtime') {
    $redir = 'index.php?page=admin_hrd&tab=overtime';
    $oid = intval($_POST['id'] ?? 0);
    $reason = mb_substr(trim((string)($_POST['reject_reason'] ?? '')), 0, 500);
    if ($reason === '') {
        header('Location: ' . $redir . '&err=' . urlencode('Alasan penolakan lembur wajib diisi.'));
        exit;
    }
    $now = date('Y-m-d H:i:s');
    $db->prepare("UPDATE hrd_overtimes SET status = 'Ditolak', approved_by = ?, approved_at = ?, reject_reason = ?, updated_at = ? WHERE id = ? AND tenant_id = ? AND status = 'Menunggu'")
       ->execute([$u_id, $now, $reason, $now, $oid, $tenant_id]);
    audit_log($db, 'hrd_overtime_reject', 'hrd_overtimes', $oid, "Menolak lembur #$oid: $reason");
    header('Location: ' . $redir . '&msg=ot_rejected');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_overtime') {
    $redir = 'index.php?page=admin_hrd&tab=overtime';
    if (!$is_super_hrd) {
        header('Location: ' . $redir . '&msg=forbidden_role');
        exit;
    }
    $oid = intval($_POST['id'] ?? 0);
    if ($oid > 0) {
        $db->prepare("DELETE FROM hrd_overtimes WHERE id = ? AND tenant_id = ?")->execute([$oid, $tenant_id]);
        audit_log($db, 'hrd_overtime_delete', 'hrd_overtimes', $oid, "Menghapus data lembur #$oid");
    }
    header('Location: ' . $redir . '&msg=deleted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'update_contract_status') {
    $redir = 'index.php?page=admin_hrd&tab=contracts';
    $cid = intval($_POST['id'] ?? 0);
    $new_status = trim((string)($_POST['status'] ?? 'Aktif'));
    if (in_array($new_status, ['Aktif', 'Berakhir', 'Dibatalkan'], true) && $cid > 0) {
        $db->prepare("UPDATE hrd_contracts SET status = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
           ->execute([$new_status, date('Y-m-d H:i:s'), $cid, $tenant_id]);
    }
    header('Location: ' . $redir . '&msg=contract_saved');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_contract') {
    $redir = 'index.php?page=admin_hrd&tab=contracts';
    if (!$is_super_hrd) {
        header('Location: ' . $redir . '&msg=forbidden_role');
        exit;
    }
    $cid = intval($_POST['id'] ?? 0);
    if ($cid > 0) {
        $st = $db->prepare("SELECT contract_number, contract_type, employee_name FROM hrd_contracts WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$cid, $tenant_id]);
        $before = $st->fetch(PDO::FETCH_ASSOC);
        if ($before) {
            $db->prepare("DELETE FROM hrd_contracts WHERE id = ? AND tenant_id = ?")->execute([$cid, $tenant_id]);
            audit_log($db, 'hrd_contract_delete', 'hrd_contracts', $cid, 'Menghapus kontrak ' . $before['contract_type'] . ' (' . $before['contract_number'] . ') atas nama ' . $before['employee_name'], $before);
        }
    }
    header('Location: ' . $redir . '&msg=contract_deleted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'approve_reimbursement') {
    $redir = 'index.php?page=admin_hrd&tab=reimbursements';
    $rid = intval($_POST['id'] ?? 0);
    $st = $db->prepare("SELECT r.*, u.name AS emp_name FROM hrd_reimbursements r JOIN users u ON u.id = r.user_id WHERE r.id = ? AND r.tenant_id = ? LIMIT 1");
    $st->execute([$rid, $tenant_id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if ($r && $r['status'] === 'Menunggu') {
        $now_str = date('Y-m-d H:i:s');
        $db->prepare("UPDATE hrd_reimbursements SET status = 'Disetujui', reviewed_by = ?, reviewed_at = ?, reject_reason = NULL, updated_at = ? WHERE id = ? AND tenant_id = ?")
           ->execute([$u_id, $now_str, $now_str, $rid, $tenant_id]);
        audit_log($db, 'hrd_reimb_approve', 'hrd_reimbursements', $rid, 'Menyetujui reimbursement Rp ' . number_format((float)$r['amount'], 0, ',', '.') . ' dari ' . $r['emp_name'] . ' (' . $r['category'] . ')', ['amount' => (float)$r['amount']]);
        header('Location: ' . $redir . '&msg=reimb_approved');
        exit;
    }
    header('Location: ' . $redir . '&err=' . urlencode('Pengajuan tidak dapat disetujui.'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'reject_reimbursement') {
    $redir = 'index.php?page=admin_hrd&tab=reimbursements';
    $rid = intval($_POST['id'] ?? 0);
    $reason = mb_substr(trim((string)($_POST['reject_reason'] ?? '')), 0, 500);
    if ($reason === '') {
        header('Location: ' . $redir . '&err=' . urlencode('Alasan penolakan wajib diisi.'));
        exit;
    }
    $st = $db->prepare("SELECT r.*, u.name AS emp_name FROM hrd_reimbursements r JOIN users u ON u.id = r.user_id WHERE r.id = ? AND r.tenant_id = ? LIMIT 1");
    $st->execute([$rid, $tenant_id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if ($r && in_array($r['status'], ['Menunggu', 'Disetujui'], true)) {
        $now_str = date('Y-m-d H:i:s');
        $db->prepare("UPDATE hrd_reimbursements SET status = 'Ditolak', reviewed_by = ?, reviewed_at = ?, reject_reason = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
           ->execute([$u_id, $now_str, $reason, $now_str, $rid, $tenant_id]);
        audit_log($db, 'hrd_reimb_reject', 'hrd_reimbursements', $rid, 'Menolak reimbursement Rp ' . number_format((float)$r['amount'], 0, ',', '.') . ' dari ' . $r['emp_name'] . ': ' . $reason, ['amount' => (float)$r['amount'], 'reason' => $reason]);
        header('Location: ' . $redir . '&msg=reimb_rejected');
        exit;
    }
    header('Location: ' . $redir . '&err=' . urlencode('Status pengajuan tidak dapat ditolak.'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'pay_reimbursement') {
    $redir = 'index.php?page=admin_hrd&tab=reimbursements';
    $rid = intval($_POST['id'] ?? 0);
    $paid_date = trim((string)($_POST['paid_date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paid_date)) {
        $paid_date = date('Y-m-d');
    }
    $paid_at_str = $paid_date . ' ' . date('H:i:s');
    $account_id = intval($_POST['account_id'] ?? 0);
    $record_expense = !empty($_POST['record_expense']);

    $proof_rel = null;
    if (isset($_FILES['payment_proof']) && $_FILES['payment_proof']['error'] !== UPLOAD_ERR_NO_FILE) {
        $up = save_uploaded_image($_FILES['payment_proof'], $reimb_dir_fs, 'pay_' . $rid, 1400);
        if (!$up['ok']) {
            header('Location: ' . $redir . '&err=' . urlencode('Bukti transfer: ' . $up['error']));
            exit;
        }
        $proof_rel = 'public/uploads/hrd/reimbursements/' . $up['filename'];
    }

    cash_accounts_ensure($db, $tenant_id);
    if ($account_id > 0) {
        $chk_acc = $db->prepare("SELECT id FROM cash_accounts WHERE id = ? AND tenant_id = ? LIMIT 1");
        $chk_acc->execute([$account_id, $tenant_id]);
        if (!$chk_acc->fetchColumn()) $account_id = 0;
    }
    if ($account_id <= 0) {
        $account_id = cash_default_account_id($db, $tenant_id);
    }

    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT r.*, u.name AS emp_name FROM hrd_reimbursements r JOIN users u ON u.id = r.user_id WHERE r.id = ? AND r.tenant_id = ? LIMIT 1");
        $st->execute([$rid, $tenant_id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || !in_array($r['status'], ['Menunggu', 'Disetujui'], true)) {
            $db->rollBack();
            hrd_unlink_upload($proof_rel, 'reimbursements');
            header('Location: ' . $redir . '&err=' . urlencode('Pengajuan sudah diproses atau tidak ditemukan.'));
            exit;
        }

        $expense_id = null;
        if ($record_expense) {
            $exp_cat = 'Reimbursement - ' . $r['category'];
            $exp_desc = '[Reimbursement #' . $rid . ' - ' . $r['emp_name'] . '] ' . $r['description'];
            $db->prepare("INSERT INTO expenses (category, amount, description, date, created_by, tenant_id, receipt_path, account_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
               ->execute([$exp_cat, (float)$r['amount'], $exp_desc, $paid_date, $u_id, $tenant_id, $r['receipt_path'] ?: $proof_rel, $account_id ?: null]);
            $expense_id = (int)$db->lastInsertId();
        }

        $now_str = date('Y-m-d H:i:s');
        $rev_by = $r['reviewed_by'] ?: $u_id;
        $rev_at = $r['reviewed_at'] ?: $now_str;

        $db->prepare("
            UPDATE hrd_reimbursements
            SET status = 'Dibayar', reviewed_by = ?, reviewed_at = ?,
                paid_by = ?, paid_at = ?, payment_account_id = ?,
                payment_proof_path = COALESCE(?, payment_proof_path),
                expense_id = ?, updated_at = ?
            WHERE id = ? AND tenant_id = ?
        ")->execute([$rev_by, $rev_at, $u_id, $paid_at_str, $account_id ?: null, $proof_rel, $expense_id, $now_str, $rid, $tenant_id]);

        $db->commit();
        if (function_exists('cash_balances_flush')) {
            cash_balances_flush();
        }

        audit_log(
            $db,
            'hrd_reimb_pay',
            'hrd_reimbursements',
            $rid,
            'Membayar reimbursement Rp ' . number_format((float)$r['amount'], 0, ',', '.') . ' ke ' . $r['emp_name'] . ' (' . $r['category'] . ')',
            ['amount' => (float)$r['amount'], 'account_id' => $account_id, 'expense_id' => $expense_id]
        );
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        hrd_unlink_upload($proof_rel, 'reimbursements');
        header('Location: ' . $redir . '&err=' . urlencode('Gagal memproses pembayaran reimbursement.'));
        exit;
    }

    header('Location: ' . $redir . '&msg=reimb_paid');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_reimbursement') {
    $redir = 'index.php?page=admin_hrd&tab=reimbursements';
    if (!$is_super_hrd) {
        header('Location: ' . $redir . '&msg=forbidden_role');
        exit;
    }
    $rid = intval($_POST['id'] ?? 0);
    $st = $db->prepare("SELECT r.*, u.name AS emp_name FROM hrd_reimbursements r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ? AND r.tenant_id = ? LIMIT 1");
    $st->execute([$rid, $tenant_id]);
    $before = $st->fetch(PDO::FETCH_ASSOC);
    if ($before) {
        hrd_unlink_upload($before['receipt_path'] ?? null, 'reimbursements');
        hrd_unlink_upload($before['payment_proof_path'] ?? null, 'reimbursements');
        $db->prepare("DELETE FROM hrd_reimbursements WHERE id = ? AND tenant_id = ?")->execute([$rid, $tenant_id]);
        audit_log($db, 'hrd_reimb_delete', 'hrd_reimbursements', $rid, 'Menghapus pengajuan reimbursement Rp ' . number_format((float)$before['amount'], 0, ',', '.') . ' dari ' . ($before['emp_name'] ?? '-'), $before);
    }
    header('Location: ' . $redir . '&msg=deleted');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'approve_leave_request') {
    $redir = 'index.php?page=admin_hrd&tab=leaves';
    $lid = intval($_POST['id'] ?? 0);
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT l.*, u.name AS emp_name FROM hrd_leave_requests l JOIN users u ON u.id = l.user_id WHERE l.id = ? AND l.tenant_id = ? LIMIT 1");
        $st->execute([$lid, $tenant_id]);
        $lr = $st->fetch(PDO::FETCH_ASSOC);
        if (!$lr || $lr['status'] !== 'Menunggu') {
            $db->rollBack();
            header('Location: ' . $redir . '&err=' . urlencode('Pengajuan tidak ditemukan atau sudah diproses.'));
            exit;
        }

        $now_str = date('Y-m-d H:i:s');
        $db->prepare("UPDATE hrd_leave_requests SET status = 'Disetujui', reviewed_by = ?, reviewed_at = ?, reject_reason = NULL, updated_at = ? WHERE id = ? AND tenant_id = ?")
           ->execute([$u_id, $now_str, $now_str, $lid, $tenant_id]);

        $s_dt = new DateTimeImmutable($lr['start_date']);
        $e_dt = new DateTimeImmutable($lr['end_date']);
        $att_note = mb_substr('[Disetujui] ' . $lr['reason'], 0, 250);
        $st_ins = $db->prepare("
            INSERT INTO hrd_attendances (tenant_id, user_id, work_date, clock_in_note, status, late_minutes, work_minutes, created_at)
            VALUES (?, ?, ?, ?, ?, 0, 0, ?)
            ON CONFLICT(tenant_id, user_id, work_date) DO UPDATE SET
                status = excluded.status,
                clock_in_note = excluded.clock_in_note,
                late_minutes = 0
        ");
        for ($cur = $s_dt; $cur <= $e_dt; $cur = $cur->modify('+1 day')) {
            $st_ins->execute([$tenant_id, (int)$lr['user_id'], $cur->format('Y-m-d'), $att_note, $lr['leave_type'], $now_str]);
        }

        $db->commit();
        audit_log($db, 'hrd_leave_approve', 'hrd_leave_requests', $lid, 'Menyetujui ' . $lr['leave_type'] . ' (' . $lr['total_days'] . ' hari) untuk ' . $lr['emp_name'] . ' (' . $lr['start_date'] . ' s/d ' . $lr['end_date'] . ')', ['leave_type' => $lr['leave_type'], 'days' => (int)$lr['total_days']]);
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        header('Location: ' . $redir . '&err=' . urlencode('Gagal menyetujui pengajuan libur/cuti.'));
        exit;
    }

    header('Location: ' . $redir . '&msg=leave_approved');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'reject_leave_request') {
    $redir = 'index.php?page=admin_hrd&tab=leaves';
    $lid = intval($_POST['id'] ?? 0);
    $reason = mb_substr(trim((string)($_POST['reject_reason'] ?? '')), 0, 500);
    if ($reason === '') {
        header('Location: ' . $redir . '&err=' . urlencode('Alasan penolakan wajib diisi.'));
        exit;
    }
    $st = $db->prepare("SELECT l.*, u.name AS emp_name FROM hrd_leave_requests l JOIN users u ON u.id = l.user_id WHERE l.id = ? AND l.tenant_id = ? LIMIT 1");
    $st->execute([$lid, $tenant_id]);
    $lr = $st->fetch(PDO::FETCH_ASSOC);
    if ($lr && $lr['status'] === 'Menunggu') {
        $now_str = date('Y-m-d H:i:s');
        $db->prepare("UPDATE hrd_leave_requests SET status = 'Ditolak', reviewed_by = ?, reviewed_at = ?, reject_reason = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
           ->execute([$u_id, $now_str, $reason, $now_str, $lid, $tenant_id]);
        audit_log($db, 'hrd_leave_reject', 'hrd_leave_requests', $lid, 'Menolak ' . $lr['leave_type'] . ' untuk ' . $lr['emp_name'] . ': ' . $reason, ['reason' => $reason]);
        header('Location: ' . $redir . '&msg=leave_rejected');
        exit;
    }
    header('Location: ' . $redir . '&err=' . urlencode('Pengajuan tidak dapat ditolak.'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_leave_request') {
    $redir = 'index.php?page=admin_hrd&tab=leaves';
    if (!$is_super_hrd) {
        header('Location: ' . $redir . '&msg=forbidden_role');
        exit;
    }
    $lid = intval($_POST['id'] ?? 0);
    $st = $db->prepare("SELECT l.*, u.name AS emp_name FROM hrd_leave_requests l LEFT JOIN users u ON u.id = l.user_id WHERE l.id = ? AND l.tenant_id = ? LIMIT 1");
    $st->execute([$lid, $tenant_id]);
    $before = $st->fetch(PDO::FETCH_ASSOC);
    if ($before) {
        $db->prepare("DELETE FROM hrd_leave_requests WHERE id = ? AND tenant_id = ?")->execute([$lid, $tenant_id]);
        audit_log($db, 'hrd_leave_delete', 'hrd_leave_requests', $lid, 'Menghapus pengajuan ' . $before['leave_type'] . ' atas nama ' . ($before['emp_name'] ?? '-'), $before);
    }
    header('Location: ' . $redir . '&msg=deleted');
    exit;
}

// ---------------------------------------------------------------------
// View Queries
// ---------------------------------------------------------------------
$flash_err = trim((string)($_GET['err'] ?? ''));
$employees = $db->query("SELECT id, name, username, role FROM users WHERE tenant_id = $tenant_id AND role IN ('teknisi', 'collector') ORDER BY CASE role WHEN 'teknisi' THEN 0 ELSE 1 END, name ASC")->fetchAll(PDO::FETCH_ASSOC);
$staff_only_count = count($employees);

$pending_reimb_count = hrd_pending_reimbursement_count($db, $tenant_id);
$pending_leave_count = hrd_pending_leave_count($db, $tenant_id);
$pending_kasbon_count = hrd_pending_kasbon_count($db, $tenant_id);
$pending_ot_count = hrd_pending_overtime_count($db, $tenant_id);
$pending_field_att_count = hrd_pending_field_attendance_count($db, $tenant_id);
$tab_active = 'rounded-sm bg-card px-3 py-1.5 text-sm font-semibold text-foreground shadow-card no-underline';
$tab_idle = 'rounded-sm px-3 py-1.5 text-sm font-medium text-muted-foreground hover:text-foreground no-underline';
?>

<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="m-0 text-xl font-bold sm:text-2xl">HRD &amp; Manajemen Karyawan</h2>
            <p class="m-0 mt-1 text-sm text-muted-foreground">Absensi wajah teknisi/staff, jatah libur &amp; cuti, kontrak kerja PKWT/PKWTT, dan pencairan reimbursement.</p>
        </div>
    </div>

    <div class="mb-5 flex w-fit flex-wrap gap-1 rounded-md bg-muted p-1" role="tablist">
        <a href="index.php?page=admin_hrd&tab=employees" class="<?= $tab === 'employees' ? $tab_active : $tab_idle ?>"><i class="fas fa-id-card mr-1"></i> Data Karyawan &amp; Gaji</a>
        <a href="index.php?page=admin_hrd&tab=kasbon" class="<?= $tab === 'kasbon' ? $tab_active : $tab_idle ?> inline-flex items-center gap-1.5">
            <i class="fas fa-hand-holding-usd"></i> Kasbon
            <?php if ($pending_kasbon_count > 0): ?>
                <span class="rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"><?= $pending_kasbon_count ?></span>
            <?php endif; ?>
        </a>
        <a href="index.php?page=admin_hrd&tab=overtime" class="<?= $tab === 'overtime' ? $tab_active : $tab_idle ?> inline-flex items-center gap-1.5">
            <i class="fas fa-clock"></i> Lembur
            <?php if ($pending_ot_count > 0): ?>
                <span class="rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"><?= $pending_ot_count ?></span>
            <?php endif; ?>
        </a>
        <a href="index.php?page=admin_hrd&tab=attendance" class="<?= $tab === 'attendance' ? $tab_active : $tab_idle ?> inline-flex items-center gap-1.5">
            <i class="fas fa-user-check"></i> Absensi
            <?php if ($pending_field_att_count > 0): ?>
                <span class="rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"><?= $pending_field_att_count ?></span>
            <?php endif; ?>
        </a>
        <a href="index.php?page=admin_hrd&tab=leaves" class="<?= $tab === 'leaves' ? $tab_active : $tab_idle ?> inline-flex items-center gap-1.5">
            <i class="fas fa-calendar-check"></i> Libur &amp; Cuti
            <?php if ($pending_leave_count > 0): ?>
                <span class="rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"><?= $pending_leave_count ?></span>
            <?php endif; ?>
        </a>
        <a href="index.php?page=admin_hrd&tab=contracts" class="<?= $tab === 'contracts' ? $tab_active : $tab_idle ?>"><i class="fas fa-file-signature mr-1"></i> Kontrak PKWT / PKWTT</a>
        <a href="index.php?page=admin_hrd&tab=jobdesks" class="<?= $tab === 'jobdesks' ? $tab_active : $tab_idle ?>"><i class="fas fa-briefcase mr-1"></i> Jobdesk Kontrak</a>
        <a href="index.php?page=admin_hrd&tab=reimbursements" class="<?= $tab === 'reimbursements' ? $tab_active : $tab_idle ?> inline-flex items-center gap-1.5">
            <i class="fas fa-receipt"></i> Reimbursement
            <?php if ($pending_reimb_count > 0): ?>
                <span class="rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"><?= $pending_reimb_count ?></span>
            <?php endif; ?>
        </a>
        <?php if ($is_super_hrd): ?>
            <a href="index.php?page=admin_hrd&tab=settings" class="<?= $tab === 'settings' ? $tab_active : $tab_idle ?>"><i class="fas fa-cog mr-1"></i> Pengaturan HRD</a>
        <?php endif; ?>
    </div>

    <?php if ($flash_err !== ''): ?>
        <div class="ui-card mb-5 border-danger/40 p-4 text-sm"><span class="font-semibold text-danger">Gagal:</span> <?= htmlspecialchars($flash_err) ?></div>
    <?php endif; ?>

    <?php if ($tab === 'employees'): ?>
        <?php
            $emp_status_filter = trim((string)($_GET['emp_status'] ?? ''));
            $hrd_employees_rows = hrd_employees_list($db, $tenant_id, $emp_status_filter);
            $hrd_jd_list = hrd_jobdesks_list($db, $tenant_id);
            $all_emp_users = $db->query("SELECT id, name, username, role FROM users WHERE tenant_id = $tenant_id AND role IN ('teknisi', 'collector') ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            $site_co_emp = $db->query("SELECT company_address FROM settings WHERE tenant_id = $tenant_id LIMIT 1")->fetchColumn() ?: '';
            $kpi_emp_active = 0; $kpi_payroll = 0.0; $kpi_kasbon_rem = 0.0; $kpi_net_est = 0.0;
            foreach ($hrd_employees_rows as $er) {
                if (($er['employment_status'] ?? 'Aktif') === 'Aktif') {
                    $kpi_emp_active++;
                    $kpi_payroll += (float)$er['total_fixed_wage'];
                    $kpi_kasbon_rem += (float)$er['active_kasbon_remaining'];
                    $kpi_net_est += (float)$er['net_salary_est'];
                }
            }
            $hrd_rp = fn($n): string => 'Rp ' . number_format((float)$n, 0, ',', '.');
        ?>
        <?php if (($_GET['msg'] ?? '') === 'employee_saved'): ?>
            <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Tersimpan.</span> Data karyawan &amp; rincian gaji berhasil disimpan.</div>
        <?php elseif (($_GET['msg'] ?? '') === 'deleted'): ?>
            <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold">Terhapus.</span> Data karyawan berhasil dihapus.</div>
        <?php endif; ?>

        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Karyawan Aktif</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-primary"><?= $kpi_emp_active ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Total Gaji Tetap / Bulan</div>
                <div class="mt-1 text-xl font-extrabold tabular-nums"><?= $hrd_rp($kpi_payroll) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Total Sisa Kasbon Aktif</div>
                <div class="mt-1 text-xl font-extrabold tabular-nums <?= $kpi_kasbon_rem > 0 ? 'text-danger' : '' ?>"><?= $hrd_rp($kpi_kasbon_rem) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Est. Gaji Bersih Bulan Ini</div>
                <div class="mt-1 text-xl font-extrabold tabular-nums text-signal"><?= $hrd_rp($kpi_net_est) ?></div>
            </div>
        </div>

        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Data Master Karyawan &amp; Struktur Gaji</h3>
                    <p class="m-0 text-xs text-muted-foreground">Akun teknisi/penagih otomatis tersinkron. Anda juga bisa menambah staf tanpa akun login (misal Finance, NOC, CS, Maintenance).</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <form method="GET" class="flex items-center gap-1.5">
                        <input type="hidden" name="page" value="admin_hrd">
                        <input type="hidden" name="tab" value="employees">
                        <select name="emp_status" class="form-control h-9 text-xs" onchange="this.form.submit()">
                            <option value="">Semua Status</option>
                            <option value="Aktif" <?= $emp_status_filter === 'Aktif' ? 'selected' : '' ?>>Aktif</option>
                            <option value="Cuti/Nonaktif" <?= $emp_status_filter === 'Cuti/Nonaktif' ? 'selected' : '' ?>>Cuti/Nonaktif</option>
                            <option value="Resign" <?= $emp_status_filter === 'Resign' ? 'selected' : '' ?>>Resign</option>
                        </select>
                    </form>
                    <button type="button" onclick="openEmployeeModal(null)" class="ui-btn ui-btn-primary">
                        <i class="fas fa-plus"></i> Tambah Karyawan
                    </button>
                </div>
            </div>

            <?php if (empty($hrd_employees_rows)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada data karyawan. Klik <strong>Tambah Karyawan</strong> untuk mulai mengisi profil dan gaji masing-masing karyawan.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                                <th class="px-4 py-2.5 sm:px-5">Karyawan</th>
                                <th class="px-3 py-2.5">Jabatan &amp; Status</th>
                                <th class="px-3 py-2.5 text-right">Struktur Gaji</th>
                                <th class="px-3 py-2.5 text-right">Kasbon &amp; Cicilan</th>
                                <th class="px-3 py-2.5 text-right">Est. Gaji Bersih</th>
                                <th class="px-4 py-2.5 text-right sm:px-5">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($hrd_employees_rows as $er):
                                $fixed = (float)$er['total_fixed_wage'];
                                $mon_kb = (float)$er['active_kasbon_monthly'];
                                $over_50 = ($fixed > 0 && $mon_kb > ($fixed * 0.5));
                                $st_badge = $er['employment_status'] === 'Aktif' ? 'ui-badge-signal' : ($er['employment_status'] === 'Resign' ? 'ui-badge-danger' : 'ui-badge-muted');
                            ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="font-semibold"><?= htmlspecialchars($er['full_name']) ?></div>
                                    <div class="text-[11px] font-mono text-muted-foreground"><?= htmlspecialchars($er['employee_code'] ?: '-') ?><?= !empty($er['nik']) ? ' · NIK ' . htmlspecialchars($er['nik']) : '' ?></div>
                                    <?php if (!empty($er['username'])): ?>
                                        <div class="text-[11px] text-primary">Akun: <?= htmlspecialchars($er['username']) ?> (<?= htmlspecialchars($er['user_role']) ?>)</div>
                                    <?php endif; ?>
                                    <?php if (!empty($er['bank_name']) || !empty($er['bank_account'])): ?>
                                        <div class="text-[11px] text-muted-foreground"><?= htmlspecialchars(trim(($er['bank_name'] ?? '') . ' ' . ($er['bank_account'] ?? ''))) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 text-xs">
                                    <div class="font-semibold text-foreground"><?= htmlspecialchars($er['job_title']) ?></div>
                                    <?php if (!empty($er['department'])): ?><div class="text-muted-foreground"><?= htmlspecialchars($er['department']) ?></div><?php endif; ?>
                                    <div class="mt-1 flex flex-wrap gap-1">
                                        <span class="ui-badge <?= $st_badge ?>"><?= htmlspecialchars($er['employment_status']) ?></span>
                                        <span class="ui-badge ui-badge-muted"><?= (int)$er['work_days_system'] === 5 ? '5 hr (÷21)' : '6 hr (÷25)' ?></span>
                                    </div>
                                </td>
                                <td class="px-3 py-3 text-right text-xs tabular-nums whitespace-nowrap">
                                    <div class="font-bold text-foreground"><?= $hrd_rp($fixed) ?>/bln</div>
                                    <div class="text-muted-foreground">Pokok <?= $hrd_rp($er['base_salary']) ?><?= (float)$er['fixed_allowances'] > 0 ? ' + Tunj ' . $hrd_rp($er['fixed_allowances']) : '' ?></div>
                                    <?php if ((float)$er['meal_allowance_daily'] > 0 || (float)$er['transport_allowance_daily'] > 0): ?>
                                        <div class="text-[10.5px] text-muted-foreground">Harian: Mkn <?= $hrd_rp($er['meal_allowance_daily']) ?> · Tr <?= $hrd_rp($er['transport_allowance_daily']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 text-right text-xs tabular-nums whitespace-nowrap">
                                    <?php if ((float)$er['active_kasbon_remaining'] > 0): ?>
                                        <div class="font-bold text-danger">Sisa <?= $hrd_rp($er['active_kasbon_remaining']) ?></div>
                                        <div class="text-muted-foreground">Cicilan <?= $hrd_rp($mon_kb) ?>/bln</div>
                                        <?php if ($over_50): ?>
                                            <span class="mt-0.5 inline-block ui-badge ui-badge-danger" title="Melebihi batas 50% upah Pasal 65 PP 36/2021">&gt; 50% Upah!</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted-foreground">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 text-right font-extrabold tabular-nums whitespace-nowrap text-signal">
                                    <div><?= $hrd_rp($er['net_salary_est']) ?></div>
                                    <?php $ep = $er['payslip_est'] ?? []; ?>
                                    <?php if ((float)($er['month_overtime_pay'] ?? 0) > 0): ?>
                                        <div class="text-[10.5px] font-semibold text-primary">+Lembur <?= (float)$er['month_overtime_hours'] ?>j: <?= $hrd_rp($er['month_overtime_pay']) ?></div>
                                    <?php endif; ?>
                                    <?php if ((float)($ep['total_deductions'] ?? 0) > 0): ?>
                                        <div class="text-[10.5px] font-semibold text-danger">-Potongan: <?= $hrd_rp($ep['total_deductions']) ?></div>
                                    <?php endif; ?>
                                    <button type="button" onclick='openEmpPayslipModal(<?= json_encode(["name" => $er["full_name"], "job" => $er["job_title"], "ps" => $ep], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="mt-1 inline-flex items-center gap-1 rounded border border-solid border-border bg-card px-2 py-0.5 text-[10.5px] font-semibold text-foreground hover:bg-muted cursor-pointer"><i class="fas fa-receipt text-primary"></i> Rincian</button>
                                </td>
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="flex flex-wrap justify-end gap-1.5">
                                        <button type="button" onclick='openEmployeeModal(<?= json_encode($er, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline" title="Edit Data &amp; Gaji"><i class="fas fa-edit"></i> Edit</button>
                                        <a href="index.php?page=admin_hrd&tab=kasbon&new_emp=<?= (int)$er['id'] ?>" class="ui-btn ui-btn-sm ui-btn-outline" title="Catat Kasbon"><i class="fas fa-hand-holding-usd"></i></a>
                                        <a href="index.php?page=admin_hrd&tab=contracts&emp_id=<?= (int)$er['id'] ?>" class="ui-btn ui-btn-sm ui-btn-primary" title="Buat Kontrak PKWT/PKWTT"><i class="fas fa-file-signature"></i> Kontrak</a>
                                        <?php if ($is_super_hrd): ?>
                                            <form action="index.php?page=admin_hrd&tab=employees&action=delete_employee" method="POST" onsubmit="return confirm('Hapus data karyawan ini?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$er['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Employee Add/Edit Modal -->
        <div id="employeeModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card max-h-[92vh] w-full max-w-3xl overflow-y-auto p-5 sm:p-6">
                <div class="mb-4 flex items-start justify-between gap-3">
                    <div>
                        <h3 id="empModalTitle" class="m-0 text-lg font-bold">Tambah Data Karyawan &amp; Gaji</h3>
                        <p class="m-0 mt-0.5 text-xs text-muted-foreground">Data ini langsung terhubung ke pembuatan kontrak PKWT/PKWTT, absensi, dan kasbon.</p>
                    </div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('employeeModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=employees&action=save_employee" method="POST" class="grid gap-3.5">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="emId" value="0">

                    <div class="rounded-md border border-solid border-primary/30 bg-primary-soft/40 p-3">
                        <span class="mb-1 block text-xs font-bold text-primary">Isi Cepat Jabatan dari Template Jobdesk (opsional)</span>
                        <select id="emJobdeskPicker" class="form-control" onchange="applyEmpJobdesk(this.value)">
                            <option value="">-- Pilih template (Finance, Kolektor, Teknisi, NOC, Maintenance, CS) --</option>
                            <?php foreach ($hrd_jd_list as $jd): ?>
                                <option value="<?= (int)$jd['id'] ?>"><?= htmlspecialchars($jd['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Kode Karyawan (auto)</span>
                            <input type="text" name="employee_code" id="emCode" class="form-control font-mono" placeholder="Otomatis EMP-XXX">
                        </label>
                        <label class="block sm:col-span-2">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tautkan Akun Login (opsional)</span>
                            <select name="user_id" id="emUserId" class="form-control">
                                <option value="">-- Tanpa akun login --</option>
                                <?php foreach ($all_emp_users as $eu): ?>
                                    <option value="<?= (int)$eu['id'] ?>"><?= htmlspecialchars($eu['name']) ?> (<?= htmlspecialchars($eu['username']) ?> · <?= htmlspecialchars($eu['role']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Lengkap (sesuai KTP) *</span>
                            <input type="text" name="full_name" id="emName" class="form-control" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">NIK KTP</span>
                            <input type="text" name="nik" id="emNik" class="form-control font-mono" maxlength="32">
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tempat Lahir</span>
                            <input type="text" name="birth_place" id="emBirthPlace" class="form-control">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Lahir</span>
                            <input type="date" name="birth_date" id="emBirthDate" class="form-control">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jenis Kelamin</span>
                            <select name="gender" id="emGender" class="form-control">
                                <option value="Laki-laki">Laki-laki</option>
                                <option value="Perempuan">Perempuan</option>
                            </select>
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">No. HP / WhatsApp</span>
                            <input type="text" name="phone" id="emPhone" class="form-control">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Alamat Sesuai KTP</span>
                            <input type="text" name="address" id="emAddress" class="form-control">
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jabatan *</span>
                            <input type="text" name="job_title" id="emJobTitle" class="form-control" required placeholder="Finance / Teknisi / NOC">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Divisi / Departemen</span>
                            <input type="text" name="department" id="emDept" class="form-control">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Lokasi Penempatan</span>
                            <input type="text" name="work_location" id="emLocation" class="form-control" value="<?= htmlspecialchars($site_co_emp) ?>">
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Bergabung</span>
                            <input type="date" name="join_date" id="emJoinDate" class="form-control" value="<?= date('Y-m-d') ?>">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Status Kerja</span>
                            <select name="employment_status" id="emStatus" class="form-control">
                                <option value="Aktif">Aktif</option>
                                <option value="Cuti/Nonaktif">Cuti/Nonaktif</option>
                                <option value="Resign">Resign</option>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Sistem Hari Kerja</span>
                            <select name="work_days_system" id="emWorkDays" class="form-control">
                                <option value="6">6 hari (Senin–Sabtu, ÷ 25)</option>
                                <option value="5">5 hari (Senin–Jumat, ÷ 21)</option>
                            </select>
                        </label>
                    </div>

                    <div class="rounded-md border border-solid border-border bg-muted/30 p-3.5">
                        <div class="mb-2 text-xs font-bold text-foreground">Struktur Gaji &amp; Tunjangan</div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Gaji Pokok / Bulan (Rp)</span>
                                <input type="number" name="base_salary" id="emBase" class="form-control font-bold tabular-nums" min="0" step="1000" value="0">
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Tunjangan Tetap / Bulan (Rp)</span>
                                <input type="number" name="fixed_allowances" id="emAllow" class="form-control tabular-nums" min="0" step="1000" value="0">
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Rincian Tunjangan Tetap</span>
                                <input type="text" name="allowance_detail" id="emAllowDetail" class="form-control" placeholder="Tunjangan jabatan, pulsa">
                            </label>
                        </div>
                        <div class="mt-3 grid gap-3 sm:grid-cols-3">
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Uang Makan / Hari Hadir (Rp)</span>
                                <input type="number" name="meal_allowance_daily" id="emMeal" class="form-control tabular-nums" min="0" step="500" value="0">
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Uang Transport / Hari Hadir (Rp)</span>
                                <input type="number" name="transport_allowance_daily" id="emTrans" class="form-control tabular-nums" min="0" step="500" value="0">
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Tanggal Pembayaran Gaji</span>
                                <select name="pay_day" id="emPayDay" class="form-control">
                                    <?php foreach ([1, 5, 10, 15, 20, 25, 26, 27, 28, 30] as $pd): ?>
                                        <option value="<?= $pd ?>" <?= $pd === 25 ? 'selected' : '' ?>>Tanggal <?= $pd ?></option>
                                    <?php endforeach; ?>
                                    <option value="31">Akhir bulan</option>
                                </select>
                            </label>
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Bank Gaji</span>
                            <input type="text" name="bank_name" id="emBank" class="form-control" placeholder="BCA / BRI / Mandiri">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Nomor Rekening</span>
                            <input type="text" name="bank_account" id="emBankAcc" class="form-control font-mono">
                        </label>
                    </div>

                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Catatan</span>
                        <textarea name="notes" id="emNotes" rows="2" class="form-control"></textarea>
                    </label>

                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('employeeModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Simpan Data Karyawan</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
        const HRD_EMP_JDS = <?= json_encode($hrd_jd_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        function applyEmpJobdesk(jid) {
            const jd = HRD_EMP_JDS.find(i => String(i.id) === String(jid));
            if (!jd) return;
            document.getElementById('emJobTitle').value = jd.job_title || '';
            document.getElementById('emDept').value = jd.department || '';
            document.getElementById('emWorkDays').value = String(jd.work_days_system) === '5' ? '5' : '6';
        }
        function openEmployeeModal(data) {
            const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v ?? ''; };
            set('emJobdeskPicker', '');
            if (data) {
                document.getElementById('empModalTitle').textContent = 'Edit Data Karyawan — ' + (data.full_name || '');
                set('emId', data.id || 0);
                set('emCode', data.employee_code || '');
                set('emUserId', data.user_id || '');
                set('emName', data.full_name || '');
                set('emNik', data.nik || '');
                set('emBirthPlace', data.birth_place || '');
                set('emBirthDate', data.birth_date || '');
                set('emGender', data.gender || 'Laki-laki');
                set('emPhone', data.phone || '');
                set('emAddress', data.address || '');
                set('emJobTitle', data.job_title || '');
                set('emDept', data.department || '');
                set('emLocation', data.work_location || '');
                set('emJoinDate', data.join_date || '<?= date('Y-m-d') ?>');
                set('emStatus', data.employment_status || 'Aktif');
                set('emWorkDays', String(data.work_days_system || 6) === '5' ? '5' : '6');
                set('emBase', data.base_salary ?? 0);
                set('emAllow', data.fixed_allowances ?? 0);
                set('emAllowDetail', data.allowance_detail || '');
                set('emMeal', data.meal_allowance_daily ?? 0);
                set('emTrans', data.transport_allowance_daily ?? 0);
                set('emPayDay', data.pay_day || 25);
                set('emBank', data.bank_name || '');
                set('emBankAcc', data.bank_account || '');
                set('emNotes', data.notes || '');
            } else {
                document.getElementById('empModalTitle').textContent = 'Tambah Data Karyawan & Gaji';
                set('emId', 0); set('emCode', ''); set('emUserId', ''); set('emName', '');
                set('emNik', ''); set('emBirthPlace', ''); set('emBirthDate', ''); set('emGender', 'Laki-laki');
                set('emPhone', ''); set('emAddress', ''); set('emJobTitle', ''); set('emDept', '');
                set('emLocation', <?= json_encode($site_co_emp) ?>); set('emJoinDate', '<?= date('Y-m-d') ?>');
                set('emStatus', 'Aktif'); set('emWorkDays', '6'); set('emBase', 0); set('emAllow', 0);
                set('emAllowDetail', ''); set('emMeal', 0); set('emTrans', 0); set('emPayDay', 25);
                set('emBank', ''); set('emBankAcc', ''); set('emNotes', '');
            }
            document.getElementById('employeeModal').style.display = 'flex';
        }
        function openEmpPayslipModal(payload) {
            const rp = v => 'Rp ' + new Intl.NumberFormat('id-ID').format(Math.round(Number(v) || 0));
            const ps = payload.ps || {};
            document.getElementById('epModalName').textContent = (payload.name || '') + (payload.job ? ' — ' + payload.job : '');
            document.getElementById('epModalPeriod').textContent = 'Periode ' + (ps.month || '') + ' · Sistem ' + (ps.work_days_system || 6) + ' hari kerja (÷ ' + (ps.absent_divisor || 25) + ') · Toleransi telat ' + (ps.late_tolerance_minutes ?? 15) + ' mnt';
            const row = (lbl, val, cls = '') => '<div class="flex items-center justify-between gap-3 py-1 text-sm"><span>' + lbl + '</span><span class="font-semibold tabular-nums ' + cls + '">' + val + '</span></div>';
            let h = '';
            h += '<div class="mb-3 border-b border-solid border-border pb-2.5">';
            h += '<div class="mb-1 text-xs font-bold uppercase tracking-wide text-primary">A. Penghasilan &amp; Tambahan</div>';
            h += row('Gaji Pokok', rp(ps.base_salary));
            if (Number(ps.fixed_allowances) > 0) h += row('Tunjangan Tetap', rp(ps.fixed_allowances));
            if (Number(ps.meal_daily) > 0) {
                h += row('Uang Makan (' + (ps.meal_eligible_days || 0) + ' hr × ' + rp(ps.meal_daily) + ')', rp(ps.meal_total));
                if (Number(ps.meal_cut_days) > 0) {
                    h += '<div class="text-[11px] text-danger -mt-0.5 mb-1">' + ps.meal_cut_days + ' hari uang makan hangus karena terlambat (-' + rp(ps.meal_cut_value) + ')</div>';
                }
            }
            if (Number(ps.transport_daily) > 0) h += row('Uang Transport (' + (ps.present_days || 0) + ' hr × ' + rp(ps.transport_daily) + ')', rp(ps.transport_total));
            h += row('Upah Lembur Disetujui (' + (ps.overtime_hours || 0) + ' jam)', (Number(ps.overtime_pay) > 0 ? '+' : '') + rp(ps.overtime_pay), Number(ps.overtime_pay) > 0 ? 'text-signal' : 'text-muted-foreground');
            h += '<div class="mt-1 flex items-center justify-between border-t border-solid border-border pt-1.5 text-sm font-bold"><span>Subtotal Penghasilan Bruto</span><span class="tabular-nums">' + rp(ps.gross_earnings) + '</span></div>';
            h += '</div>';

            h += '<div class="mb-3 border-b border-solid border-border pb-2.5">';
            h += '<div class="mb-1 text-xs font-bold uppercase tracking-wide text-danger">B. Potongan Kehadiran, Disiplin &amp; Kasbon</div>';
            h += row('Mangkir / Alpha (' + (ps.alpha_days || 0) + ' hr × ' + rp(ps.absent_rate_per_day) + ')', (Number(ps.absent_deduction) > 0 ? '-' : '') + rp(ps.absent_deduction), Number(ps.absent_deduction) > 0 ? 'text-danger' : 'text-muted-foreground');
            h += row('Denda Telat (' + (ps.late_days || 0) + '× / ' + (ps.late_minutes_total || 0) + ' mnt)', (Number(ps.late_penalty_total) > 0 ? '-' : '') + rp(ps.late_penalty_total), Number(ps.late_penalty_total) > 0 ? 'text-danger' : 'text-muted-foreground');
            h += row('Cicilan Kasbon Aktif', (Number(ps.kasbon_monthly) > 0 ? '-' : '') + rp(ps.kasbon_monthly), Number(ps.kasbon_monthly) > 0 ? 'text-danger' : 'text-muted-foreground');
            if (ps.cap_50_exceeded) {
                h += '<div class="mt-1 rounded-md border border-danger/40 bg-danger/5 px-2.5 py-1.5 text-xs text-danger"><strong>Batas 50% (Pasal 65 PP 36/2021):</strong> Denda + kasbon (' + rp(ps.capped_raw) + ') melebihi 50% upah tetap (' + rp(ps.cap_50_limit) + '). Dipotong <strong>' + rp(ps.capped_applied) + '</strong>, selisih <strong>' + rp(ps.cap_50_carryover) + '</strong> dialihkan ke bulan berikutnya.</div>';
            }
            h += '</div>';

            h += '<div class="mb-3 border-b border-solid border-border pb-2.5">';
            h += '<div class="mb-1 text-xs font-bold uppercase tracking-wide text-muted-foreground">C. Potongan Wajib BPJS (Porsi Karyawan)</div>';
            if (ps.bpjs_kesehatan || ps.bpjs_ketenagakerjaan) {
                h += row('BPJS Kesehatan (1% / 4% PT)', (Number(ps.bpjs_kes_emp) > 0 ? '-' : '') + rp(ps.bpjs_kes_emp), Number(ps.bpjs_kes_emp) > 0 ? 'text-danger' : 'text-muted-foreground');
                h += row('BPJS TK — JHT (2% / 3,7% PT)', (Number(ps.bpjs_jht_emp) > 0 ? '-' : '') + rp(ps.bpjs_jht_emp), Number(ps.bpjs_jht_emp) > 0 ? 'text-danger' : 'text-muted-foreground');
                h += row('BPJS TK — JP (1% / 2% PT)', (Number(ps.bpjs_jp_emp) > 0 ? '-' : '') + rp(ps.bpjs_jp_emp), Number(ps.bpjs_jp_emp) > 0 ? 'text-danger' : 'text-muted-foreground');
            } else {
                h += '<div class="text-xs text-muted-foreground">Belum terdaftar BPJS pada kontrak kerja aktif (Rp 0).</div>';
            }
            h += '</div>';

            h += '<div class="rounded-md bg-muted/50 p-3">';
            h += row('Total Potongan', (Number(ps.total_deductions) > 0 ? '-' : '') + rp(ps.total_deductions), Number(ps.total_deductions) > 0 ? 'text-danger' : 'text-muted-foreground');
            h += '<div class="mt-1.5 flex items-center justify-between border-t border-solid border-border pt-2 text-base font-extrabold"><span>Estimasi Gaji Bersih</span><span class="tabular-nums text-signal">' + rp(ps.net_take_home) + '</span></div>';
            h += '</div>';

            document.getElementById('epModalBody').innerHTML = h;
            document.getElementById('empPayslipModal').style.display = 'flex';
        }
        </script>

        <!-- Employee Payslip Breakdown Modal -->
        <div id="empPayslipModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card max-h-[90vh] w-full max-w-lg overflow-y-auto p-5 sm:p-6">
                <div class="mb-3 flex items-start justify-between gap-3">
                    <div>
                        <h3 class="m-0 text-lg font-bold">Rincian Estimasi Slip Gaji</h3>
                        <div id="epModalName" class="mt-0.5 text-sm font-semibold text-primary"></div>
                        <div id="epModalPeriod" class="text-xs text-muted-foreground"></div>
                    </div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('empPayslipModal').style.display='none'">&times;</button>
                </div>
                <div id="epModalBody"></div>
                <div class="mt-4 flex justify-end">
                    <button type="button" class="ui-btn ui-btn-primary" onclick="document.getElementById('empPayslipModal').style.display='none'">Tutup</button>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'kasbon'): ?>
        <?php
            $kb_employees = hrd_employees_list($db, $tenant_id);
            $kb_filter = trim((string)($_GET['status'] ?? ''));
            $cash_accs_kb = [];
            try {
                if (function_exists('cash_accounts_ensure')) cash_accounts_ensure($db, $tenant_id);
                $cash_accs_kb = $db->query("SELECT id, name, type FROM cash_accounts WHERE tenant_id = $tenant_id AND is_active = 1 ORDER BY is_default DESC, name ASC")->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {}

            $kb_sql = "
                SELECT k.*, e.job_title, e.base_salary, e.fixed_allowances, ca.name AS account_name
                FROM hrd_cash_advances k
                LEFT JOIN hrd_employees e ON e.id = k.employee_id
                LEFT JOIN cash_accounts ca ON ca.id = k.payment_account_id
                WHERE k.tenant_id = ?
            ";
            $kb_params = [$tenant_id];
            if (in_array($kb_filter, ['Menunggu', 'Disetujui', 'Dicairkan', 'Lunas', 'Ditolak'], true)) {
                $kb_sql .= " AND k.status = ?";
                $kb_params[] = $kb_filter;
            }
            $kb_sql .= " ORDER BY CASE k.status WHEN 'Menunggu' THEN 0 WHEN 'Disetujui' THEN 1 WHEN 'Dicairkan' THEN 2 WHEN 'Lunas' THEN 3 ELSE 4 END, k.request_date DESC, k.id DESC LIMIT 200";
            $st_kbl = $db->prepare($kb_sql);
            $st_kbl->execute($kb_params);
            $kasbon_rows = $st_kbl->fetchAll(PDO::FETCH_ASSOC);

            $kb_reps = [];
            if (!empty($kasbon_rows)) {
                $kids = array_map('intval', array_column($kasbon_rows, 'id'));
                $kph = implode(',', array_fill(0, count($kids), '?'));
                $st_kr = $db->prepare("SELECT * FROM hrd_cash_advance_repayments WHERE tenant_id = ? AND cash_advance_id IN ($kph) ORDER BY payment_date DESC, id DESC");
                $st_kr->execute(array_merge([$tenant_id], $kids));
                foreach ($st_kr->fetchAll(PDO::FETCH_ASSOC) as $kr) {
                    $kb_reps[(int)$kr['cash_advance_id']][] = $kr;
                }
            }

            $m_like_kb = date('Y-m') . '%';
            $kb_kpi_rem = (float)$db->query("SELECT COALESCE(SUM(remaining_amount), 0) FROM hrd_cash_advances WHERE tenant_id = $tenant_id AND status = 'Dicairkan'")->fetchColumn();
            $kb_kpi_wait = (int)$db->query("SELECT COUNT(*) FROM hrd_cash_advances WHERE tenant_id = $tenant_id AND status = 'Menunggu'")->fetchColumn();
            $kb_kpi_disb_m = (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM hrd_cash_advances WHERE tenant_id = $tenant_id AND status IN ('Dicairkan','Lunas') AND disbursed_at LIKE '$m_like_kb'")->fetchColumn();
            $kb_kpi_rep_m = (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM hrd_cash_advance_repayments WHERE tenant_id = $tenant_id AND payment_date LIKE '$m_like_kb'")->fetchColumn();
            $kb_rp = fn($n): string => 'Rp ' . number_format((float)$n, 0, ',', '.');
            $auto_new_emp = intval($_GET['new_emp'] ?? 0);
        ?>
        <?php if (in_array($_GET['msg'] ?? '', ['kasbon_created','kasbon_approved','kasbon_disbursed','kasbon_repaid','kasbon_paid_off','kasbon_rejected','deleted'], true)):
            $kmsgs = [
                'kasbon_created' => 'Pengajuan kasbon berhasil dicatat.',
                'kasbon_approved' => 'Kasbon disetujui, siap dicairkan.',
                'kasbon_disbursed' => 'Kasbon berhasil dicairkan dan status aktif berjalan.',
                'kasbon_repaid' => 'Cicilan kasbon berhasil dicatat.',
                'kasbon_paid_off' => 'Cicilan terakhir dicatat — kasbon dinyatakan LUNAS.',
                'kasbon_rejected' => 'Pengajuan kasbon ditolak.',
                'deleted' => 'Data kasbon berhasil dihapus.',
            ];
        ?>
            <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Berhasil.</span> <?= htmlspecialchars($kmsgs[$_GET['msg']]) ?></div>
        <?php endif; ?>

        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Total Sisa Kasbon Aktif</div>
                <div class="mt-1 text-xl font-extrabold tabular-nums text-danger"><?= $kb_rp($kb_kpi_rem) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Menunggu Persetujuan</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= $kb_kpi_wait ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Dicairkan Bulan Ini</div>
                <div class="mt-1 text-xl font-extrabold tabular-nums"><?= $kb_rp($kb_kpi_disb_m) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Cicilan Masuk Bulan Ini</div>
                <div class="mt-1 text-xl font-extrabold tabular-nums text-signal"><?= $kb_rp($kb_kpi_rep_m) ?></div>
            </div>
        </div>

        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div class="flex flex-wrap items-center gap-1.5">
                    <?php foreach (['' => 'Semua', 'Menunggu' => 'Menunggu', 'Disetujui' => 'Disetujui', 'Dicairkan' => 'Aktif', 'Lunas' => 'Lunas', 'Ditolak' => 'Ditolak'] as $fk => $fl): ?>
                        <a href="index.php?page=admin_hrd&tab=kasbon<?= $fk !== '' ? '&status=' . urlencode($fk) : '' ?>" class="ui-btn ui-btn-sm <?= $kb_filter === $fk ? 'ui-btn-primary' : 'ui-btn-outline' ?>"><?= $fl ?></a>
                    <?php endforeach; ?>
                </div>
                <button type="button" onclick="openKasbonModal(0)" class="ui-btn ui-btn-primary"><i class="fas fa-plus"></i> Catat Kasbon Baru</button>
            </div>

            <?php if (empty($kasbon_rows)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada catatan kasbon karyawan.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                                <th class="px-4 py-2.5 sm:px-5">Tanggal &amp; Karyawan</th>
                                <th class="px-3 py-2.5 text-right">Nominal &amp; Cicilan</th>
                                <th class="px-3 py-2.5">Terbayar &amp; Sisa</th>
                                <th class="px-3 py-2.5">Keperluan &amp; Sumber Kas</th>
                                <th class="px-3 py-2.5">Status</th>
                                <th class="px-4 py-2.5 text-right sm:px-5">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($kasbon_rows as $kb):
                                $km = hrd_kasbon_status_meta((string)$kb['status']);
                                $emp_fixed = (float)($kb['base_salary'] ?? 0) + (float)($kb['fixed_allowances'] ?? 0);
                                $over_50 = ($emp_fixed > 0 && (float)$kb['monthly_deduction'] > ($emp_fixed * 0.5));
                                $pct_paid = (float)$kb['amount'] > 0 ? min(100, round(((float)$kb['paid_amount'] / (float)$kb['amount']) * 100)) : 0;
                                $reps = $kb_reps[(int)$kb['id']] ?? [];
                            ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="font-semibold"><?= htmlspecialchars($kb['employee_name']) ?></div>
                                    <div class="text-xs text-muted-foreground"><?= htmlspecialchars($kb['job_title'] ?: 'Karyawan') ?> · <?= date('d/m/Y', strtotime($kb['request_date'])) ?></div>
                                </td>
                                <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap">
                                    <div class="font-extrabold"><?= $kb_rp($kb['amount']) ?></div>
                                    <div class="text-xs text-muted-foreground"><?= (int)$kb['installment_months'] ?> bln × <?= $kb_rp($kb['monthly_deduction']) ?></div>
                                    <?php if ($over_50): ?>
                                        <span class="mt-0.5 inline-block ui-badge ui-badge-danger" title="Melebihi batas 50% upah Pasal 65 PP 36/2021">&gt; 50% Upah</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 min-w-[160px] text-xs">
                                    <div class="flex justify-between tabular-nums">
                                        <span class="text-signal">Lunas <?= $kb_rp($kb['paid_amount']) ?></span>
                                        <span class="font-bold <?= (float)$kb['remaining_amount'] > 0 ? 'text-danger' : 'text-muted-foreground' ?>">Sisa <?= $kb_rp($kb['remaining_amount']) ?></span>
                                    </div>
                                    <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                        <div class="h-full rounded-full bg-signal" style="width: <?= $pct_paid ?>%;"></div>
                                    </div>
                                    <?php if (!empty($reps)): ?>
                                        <div class="mt-1 text-[10.5px] text-muted-foreground">Terakhir: <?= date('d/m/Y', strtotime($reps[0]['payment_date'])) ?> (<?= htmlspecialchars($reps[0]['method']) ?>)</div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 text-xs max-w-xs">
                                    <div><?= htmlspecialchars($kb['reason']) ?></div>
                                    <?php if (!empty($kb['account_name'])): ?>
                                        <div class="mt-0.5 text-muted-foreground">Kas: <?= htmlspecialchars($kb['account_name']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($kb['status'] === 'Ditolak' && !empty($kb['reject_reason'])): ?>
                                        <div class="mt-0.5 text-danger">Tolak: <?= htmlspecialchars($kb['reject_reason']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <span class="ui-badge <?= $km['badge'] ?>"><?= htmlspecialchars($km['label']) ?></span>
                                </td>
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="flex flex-wrap justify-end gap-1">
                                        <?php if ($kb['status'] === 'Menunggu'): ?>
                                            <form action="index.php?page=admin_hrd&tab=kasbon&action=approve_kasbon" method="POST">
                                                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$kb['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline">Setujui</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (in_array($kb['status'], ['Menunggu', 'Disetujui'], true)): ?>
                                            <button type="button" onclick='openDisburseKasbonModal(<?= json_encode(["id" => (int)$kb["id"], "name" => $kb["employee_name"], "amount" => (float)$kb["amount"]], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-primary">Cairkan</button>
                                            <button type="button" onclick='openRejectKasbonModal(<?= json_encode(["id" => (int)$kb["id"], "name" => $kb["employee_name"]], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline text-danger">Tolak</button>
                                        <?php elseif ($kb['status'] === 'Dicairkan'): ?>
                                            <button type="button" onclick='openRepayKasbonModal(<?= json_encode(["id" => (int)$kb["id"], "name" => $kb["employee_name"], "remaining" => (float)$kb["remaining_amount"], "suggested" => min((float)$kb["monthly_deduction"], (float)$kb["remaining_amount"])], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-primary">Catat Cicilan</button>
                                        <?php endif; ?>
                                        <?php if ($is_super_hrd): ?>
                                            <form action="index.php?page=admin_hrd&tab=kasbon&action=delete_kasbon" method="POST" onsubmit="return confirm('Hapus catatan kasbon ini?')">
                                                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$kb['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Create Kasbon Modal -->
        <div id="kasbonModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-lg p-5 sm:p-6">
                <div class="mb-4 flex items-start justify-between">
                    <h3 class="m-0 text-lg font-bold">Catat Kasbon Karyawan</h3>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('kasbonModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=kasbon&action=create_kasbon" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Karyawan *</span>
                        <select name="employee_id" id="kbEmpId" class="form-control" required onchange="updateKasbonPreview()">
                            <option value="">-- Pilih Karyawan --</option>
                            <?php foreach ($kb_employees as $ke): ?>
                                <option value="<?= (int)$ke['id'] ?>" data-wage="<?= (float)$ke['total_fixed_wage'] ?>"><?= htmlspecialchars($ke['full_name']) ?> (<?= htmlspecialchars($ke['job_title']) ?> · Upah Rp <?= number_format((float)$ke['total_fixed_wage'], 0, ',', '.') ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal</span>
                            <input type="date" name="request_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Nominal (Rp) *</span>
                            <input type="number" name="amount" id="kbAmount" class="form-control font-bold tabular-nums" min="1000" step="1000" required oninput="updateKasbonPreview()">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tenor (Bulan)</span>
                            <input type="number" name="installment_months" id="kbTenor" class="form-control tabular-nums" min="1" max="24" value="1" oninput="updateKasbonPreview()">
                        </label>
                    </div>
                    <div id="kbPreviewBox" class="rounded-md bg-muted/50 px-3 py-2 text-xs text-muted-foreground">Pilih karyawan dan nominal untuk melihat simulasi cicilan per bulan.</div>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Keperluan *</span>
                        <textarea name="reason" rows="2" class="form-control" required placeholder="Alasan / keperluan kasbon"></textarea>
                    </label>
                    <div class="rounded-md border border-solid border-border bg-muted/30 p-3">
                        <label class="flex items-center gap-2 text-xs font-semibold cursor-pointer">
                            <input type="checkbox" name="disburse_now" id="kbDisbNow" value="1" checked onchange="document.getElementById('kbDisbOpts').style.display = this.checked ? 'grid' : 'none'">
                            <span>Langsung cairkan sekarang</span>
                        </label>
                        <div id="kbDisbOpts" class="mt-2 grid gap-2 sm:grid-cols-2">
                            <select name="payment_account_id" class="form-control text-xs">
                                <?php foreach ($cash_accs_kb as $ca): ?>
                                    <option value="<?= (int)$ca['id'] ?>"><?= htmlspecialchars($ca['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <label class="flex items-center gap-1.5 text-xs text-muted-foreground cursor-pointer">
                                <input type="checkbox" name="record_expense" value="1" checked> Catat ke Pengeluaran
                            </label>
                        </div>
                    </div>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('kasbonModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Simpan Kasbon</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Disburse Kasbon Modal -->
        <div id="disburseKasbonModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5">
                <h3 class="m-0 mb-1 text-lg font-bold">Cairkan Kasbon</h3>
                <p id="disbKbInfo" class="m-0 mb-3 text-xs text-muted-foreground"></p>
                <form action="index.php?page=admin_hrd&tab=kasbon&action=disburse_kasbon" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="disbKbId" value="0">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Pencairan</span>
                        <input type="date" name="disburse_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Sumber Akun Kas / Bank</span>
                        <select name="account_id" class="form-control">
                            <?php foreach ($cash_accs_kb as $ca): ?>
                                <option value="<?= (int)$ca['id'] ?>"><?= htmlspecialchars($ca['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="flex items-center gap-2 text-xs text-muted-foreground cursor-pointer">
                        <input type="checkbox" name="record_expense" value="1" checked> Catat kas keluar otomatis di Pengeluaran (Kasbon Karyawan)
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('disburseKasbonModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Konfirmasi Pencairan</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Repay Kasbon Modal -->
        <div id="repayKasbonModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5">
                <h3 class="m-0 mb-1 text-lg font-bold">Catat Cicilan / Potong Gaji</h3>
                <p id="repKbInfo" class="m-0 mb-3 text-xs text-muted-foreground"></p>
                <form action="index.php?page=admin_hrd&tab=kasbon&action=repay_kasbon" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="repKbId" value="0">
                    <div class="grid grid-cols-2 gap-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Bayar</span>
                            <input type="date" name="payment_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Periode Gaji</span>
                            <input type="month" name="period_ym" class="form-control" value="<?= date('Y-m') ?>">
                        </label>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Nominal Cicilan (Rp)</span>
                            <input type="number" name="amount" id="repKbAmount" class="form-control font-bold tabular-nums" min="1" step="1000" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Metode</span>
                            <select name="method" class="form-control">
                                <option value="Potong Gaji">Potong Gaji</option>
                                <option value="Bayar Tunai">Bayar Tunai</option>
                                <option value="Transfer">Transfer</option>
                            </select>
                        </label>
                    </div>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Catatan (opsional)</span>
                        <input type="text" name="notes" class="form-control" placeholder="Contoh: Potong gaji bulan ini">
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('repayKasbonModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Simpan Cicilan</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Reject Kasbon Modal -->
        <div id="rejectKasbonModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5">
                <h3 class="m-0 mb-1 text-lg font-bold text-danger">Tolak Pengajuan Kasbon</h3>
                <p id="rejKbInfo" class="m-0 mb-3 text-xs text-muted-foreground"></p>
                <form action="index.php?page=admin_hrd&tab=kasbon&action=reject_kasbon" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="rejKbId" value="0">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Alasan Penolakan *</span>
                        <textarea name="reject_reason" rows="3" class="form-control" required></textarea>
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('rejectKasbonModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Konfirmasi Tolak</button>
                    </div>
                </form>
            </div>
        </div>

        <script>
        function openKasbonModal(empId) {
            document.getElementById('kbEmpId').value = empId > 0 ? String(empId) : '';
            document.getElementById('kbAmount').value = '';
            document.getElementById('kbTenor').value = '1';
            updateKasbonPreview();
            document.getElementById('kasbonModal').style.display = 'flex';
        }
        function updateKasbonPreview() {
            const sel = document.getElementById('kbEmpId');
            const opt = sel && sel.options[sel.selectedIndex];
            const wage = parseFloat(opt && opt.dataset ? opt.dataset.wage : 0) || 0;
            const amt = parseFloat(document.getElementById('kbAmount').value) || 0;
            const tenor = Math.max(1, parseInt(document.getElementById('kbTenor').value, 10) || 1);
            const box = document.getElementById('kbPreviewBox');
            if (!amt || !box) { if (box) box.textContent = 'Pilih karyawan dan nominal untuk melihat simulasi cicilan per bulan.'; return; }
            const cicil = Math.ceil(amt / tenor);
            let txt = 'Estimasi cicilan: <strong>Rp ' + new Intl.NumberFormat('id-ID').format(cicil) + ' / bulan</strong> (' + tenor + 'x).';
            if (wage > 0) {
                const max50 = Math.round(wage * 0.5);
                if (cicil > max50) {
                    txt += ' <span class="text-danger font-bold">Melebihi batas 50% upah Pasal 65 PP 36/2021 (maks Rp ' + new Intl.NumberFormat('id-ID').format(max50) + '/bln)!</span>';
                } else {
                    txt += ' <span class="text-signal font-semibold">Aman (&le; 50% upah tetap).</span>';
                }
            }
            box.innerHTML = txt;
        }
        function openDisburseKasbonModal(info) {
            document.getElementById('disbKbId').value = info.id;
            document.getElementById('disbKbInfo').textContent = info.name + ' · Rp ' + new Intl.NumberFormat('id-ID').format(info.amount);
            document.getElementById('disburseKasbonModal').style.display = 'flex';
        }
        function openRepayKasbonModal(info) {
            document.getElementById('repKbId').value = info.id;
            document.getElementById('repKbAmount').value = Math.round(info.suggested);
            document.getElementById('repKbAmount').max = Math.round(info.remaining);
            document.getElementById('repKbInfo').textContent = info.name + ' · Sisa kasbon: Rp ' + new Intl.NumberFormat('id-ID').format(info.remaining);
            document.getElementById('repayKasbonModal').style.display = 'flex';
        }
        function openRejectKasbonModal(info) {
            document.getElementById('rejKbId').value = info.id;
            document.getElementById('rejKbInfo').textContent = 'Atas nama: ' + info.name;
            document.getElementById('rejectKasbonModal').style.display = 'flex';
        }
        (function () {
            const ne = <?= (int)$auto_new_emp ?>;
            if (ne > 0) openKasbonModal(ne);
        })();
        </script>

    <?php elseif ($tab === 'overtime'): ?>
        <?php
            $ot_employees = hrd_employees_list($db, $tenant_id);
            $ot_month = preg_match('/^\d{4}-\d{2}$/', $_GET['month'] ?? '') ? $_GET['month'] : date('Y-m');
            $ot_filter = trim((string)($_GET['status'] ?? ''));
            $ot_like = $ot_month . '%';

            $ot_sql = "SELECT * FROM hrd_overtimes WHERE tenant_id = ? AND work_date LIKE ?";
            $ot_params = [$tenant_id, $ot_like];
            if (in_array($ot_filter, ['Menunggu', 'Disetujui', 'Ditolak'], true)) {
                $ot_sql .= " AND status = ?";
                $ot_params[] = $ot_filter;
            }
            $ot_sql .= " ORDER BY CASE status WHEN 'Menunggu' THEN 0 WHEN 'Disetujui' THEN 1 ELSE 2 END, work_date DESC, id DESC LIMIT 200";
            $st_otl = $db->prepare($ot_sql);
            $st_otl->execute($ot_params);
            $ot_rows = $st_otl->fetchAll(PDO::FETCH_ASSOC);

            $st_okpi = $db->prepare("
                SELECT
                    SUM(CASE WHEN status = 'Menunggu' THEN 1 ELSE 0 END) AS wait_n,
                    COALESCE(SUM(CASE WHEN status = 'Disetujui' THEN hours ELSE 0 END), 0) AS app_hrs,
                    COALESCE(SUM(CASE WHEN status = 'Disetujui' THEN overtime_pay ELSE 0 END), 0) AS app_pay,
                    SUM(CASE WHEN status IN ('Menunggu','Disetujui') AND meal_required = 1 THEN 1 ELSE 0 END) AS meal_n
                FROM hrd_overtimes
                WHERE tenant_id = ? AND work_date LIKE ?
            ");
            $st_okpi->execute([$tenant_id, $ot_like]);
            $ot_kpi = $st_okpi->fetch(PDO::FETCH_ASSOC) ?: [];
            $ot_rp = fn($n): string => 'Rp ' . number_format((float)$n, 0, ',', '.');
        ?>
        <?php if (in_array($_GET['msg'] ?? '', ['ot_created','ot_approved','ot_rejected','deleted'], true)):
            $omsgs = [
                'ot_created' => 'Pengajuan lembur berhasil dicatat.',
                'ot_approved' => 'Lembur disetujui dan otomatis masuk ke estimasi gaji bersih bulan berjalan.',
                'ot_rejected' => 'Pengajuan lembur ditolak.',
                'deleted' => 'Data lembur berhasil dihapus.',
            ];
        ?>
            <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Berhasil.</span> <?= htmlspecialchars($omsgs[$_GET['msg']]) ?></div>
        <?php endif; ?>

        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Menunggu Persetujuan</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= (int)($ot_kpi['wait_n'] ?? 0) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Jam Lembur Disetujui</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-primary"><?= str_replace('.', ',', (string)round((float)($ot_kpi['app_hrs'] ?? 0), 2)) ?> jam</div>
                <div class="text-[11px] text-muted-foreground">Periode <?= htmlspecialchars($ot_month) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Total Upah Lembur</div>
                <div class="mt-1 text-xl font-extrabold tabular-nums text-signal"><?= $ot_rp($ot_kpi['app_pay'] ?? 0) ?></div>
                <div class="text-[11px] text-muted-foreground">Rumus 1/173 PP 35/2021</div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Lembur &ge; 4 Jam</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= (int)($ot_kpi['meal_n'] ?? 0) ?></div>
                <div class="text-[11px] text-muted-foreground">Wajib makan 1.400 kkal</div>
            </div>
        </div>

        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <form method="GET" class="flex flex-wrap items-center gap-2">
                    <input type="hidden" name="page" value="admin_hrd">
                    <input type="hidden" name="tab" value="overtime">
                    <input type="month" name="month" class="form-control h-9 text-xs" value="<?= htmlspecialchars($ot_month) ?>" onchange="this.form.submit()">
                    <select name="status" class="form-control h-9 text-xs" onchange="this.form.submit()">
                        <option value="">Semua Status</option>
                        <option value="Menunggu" <?= $ot_filter === 'Menunggu' ? 'selected' : '' ?>>Menunggu</option>
                        <option value="Disetujui" <?= $ot_filter === 'Disetujui' ? 'selected' : '' ?>>Disetujui</option>
                        <option value="Ditolak" <?= $ot_filter === 'Ditolak' ? 'selected' : '' ?>>Ditolak</option>
                    </select>
                </form>
                <button type="button" onclick="openOvertimeModal()" class="ui-btn ui-btn-primary"><i class="fas fa-plus"></i> Catat / Perintah Lembur</button>
            </div>

            <?php if (empty($ot_rows)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada catatan lembur pada periode <?= htmlspecialchars($ot_month) ?>.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                                <th class="px-4 py-2.5 sm:px-5">Tanggal &amp; Karyawan</th>
                                <th class="px-3 py-2.5">Jenis Hari &amp; Durasi</th>
                                <th class="px-3 py-2.5 text-right">Perhitungan (1/173)</th>
                                <th class="px-3 py-2.5 text-right">Upah Lembur</th>
                                <th class="px-3 py-2.5">Uraian</th>
                                <th class="px-3 py-2.5">Status</th>
                                <th class="px-4 py-2.5 text-right sm:px-5">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ot_rows as $ot):
                                $om = hrd_overtime_status_meta((string)$ot['status']);
                            ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="font-semibold"><?= htmlspecialchars($ot['employee_name']) ?></div>
                                    <div class="text-xs text-muted-foreground tabular-nums"><?= date('d/m/Y', strtotime($ot['work_date'])) ?><?= (!empty($ot['start_time']) && !empty($ot['end_time'])) ? ' · ' . htmlspecialchars($ot['start_time']) . '–' . htmlspecialchars($ot['end_time']) : '' ?></div>
                                </td>
                                <td class="px-3 py-3 text-xs">
                                    <div class="font-semibold"><?= $ot['day_type'] === 'weekday' ? 'Hari Kerja Biasa' : ($ot['day_type'] === 'holiday_short' ? 'Libur (Sabtu/Pendek)' : 'Hari Libur / Mingguan') ?></div>
                                    <div class="text-muted-foreground"><?= (float)$ot['hours'] ?> jam · Sistem <?= (int)$ot['work_days_system'] ?> hr</div>
                                    <?php if (!empty($ot['meal_required'])): ?>
                                        <span class="mt-0.5 inline-block ui-badge ui-badge-accent">Wajib Makan 1.400 kkal</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 text-right text-xs tabular-nums whitespace-nowrap text-muted-foreground">
                                    <div><?= $ot_rp($ot['hourly_rate']) ?>/jam</div>
                                    <div>&times; <?= str_replace('.', ',', (string)$ot['multiplier_points']) ?> poin</div>
                                </td>
                                <td class="px-3 py-3 text-right font-extrabold tabular-nums whitespace-nowrap text-signal">
                                    <?= $ot_rp($ot['overtime_pay']) ?>
                                </td>
                                <td class="px-3 py-3 text-xs max-w-xs">
                                    <div><?= htmlspecialchars($ot['reason']) ?></div>
                                    <?php if ($ot['status'] === 'Ditolak' && !empty($ot['reject_reason'])): ?>
                                        <div class="mt-0.5 text-danger">Tolak: <?= htmlspecialchars($ot['reject_reason']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <span class="ui-badge <?= $om['badge'] ?>"><?= htmlspecialchars($om['label']) ?></span>
                                </td>
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="flex flex-wrap justify-end gap-1">
                                        <?php if ($ot['status'] === 'Menunggu'): ?>
                                            <form action="index.php?page=admin_hrd&tab=overtime&action=approve_overtime" method="POST">
                                                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$ot['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary">Setujui</button>
                                            </form>
                                            <button type="button" onclick='openRejectOtModal(<?= json_encode(["id" => (int)$ot["id"], "name" => $ot["employee_name"]], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline text-danger">Tolak</button>
                                        <?php endif; ?>
                                        <?php if ($is_super_hrd): ?>
                                            <form action="index.php?page=admin_hrd&tab=overtime&action=delete_overtime" method="POST" onsubmit="return confirm('Hapus catatan lembur ini?')">
                                                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$ot['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Create Overtime Modal -->
        <div id="overtimeModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-lg p-5 sm:p-6">
                <div class="mb-4 flex items-start justify-between">
                    <div>
                        <h3 class="m-0 text-lg font-bold">Catat / Perintah Lembur</h3>
                        <p class="m-0 mt-0.5 text-xs text-muted-foreground">Otomatis dihitung menggunakan rumus 1/173 PP No. 35/2021.</p>
                    </div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('overtimeModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=overtime&action=create_overtime" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Karyawan *</span>
                        <select name="employee_id" id="otEmpId" class="form-control" required onchange="updateOtPreview()">
                            <option value="">-- Pilih Karyawan --</option>
                            <?php foreach ($ot_employees as $oe): ?>
                                <option value="<?= (int)$oe['id'] ?>" data-wage="<?= (float)$oe['total_fixed_wage'] ?>" data-sys="<?= (int)$oe['work_days_system'] ?>"><?= htmlspecialchars($oe['full_name']) ?> (<?= htmlspecialchars($oe['job_title']) ?> · Upah Rp <?= number_format((float)$oe['total_fixed_wage'], 0, ',', '.') ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Lembur</span>
                            <input type="date" name="work_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jenis Hari</span>
                            <select name="day_type" id="otDayType" class="form-control" onchange="updateOtPreview()">
                                <option value="weekday">Hari Kerja Biasa (j1=1,5×, j2+=2×)</option>
                                <option value="holiday">Hari Libur / Mingguan (2×/3×/4×)</option>
                                <option value="holiday_short">Libur Hari Terpendek / Sabtu</option>
                            </select>
                        </label>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam Mulai</span>
                            <input type="time" name="start_time" id="otStart" class="form-control" value="17:00" oninput="updateOtPreview()">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam Selesai</span>
                            <input type="time" name="end_time" id="otEnd" class="form-control" value="20:00" oninput="updateOtPreview()">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Durasi Jam (auto/override)</span>
                            <input type="number" name="hours" id="otHours" step="0.5" min="0.5" max="12" class="form-control tabular-nums" placeholder="Auto" oninput="updateOtPreview()">
                        </label>
                    </div>
                    <div id="otPreviewBox" class="rounded-md bg-muted/50 px-3 py-2 text-xs text-muted-foreground">Pilih karyawan untuk melihat simulasi upah lembur PP 35/2021.</div>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Uraian Pekerjaan Lembur *</span>
                        <textarea name="reason" rows="2" class="form-control" required placeholder="Contoh: Perbaikan gangguan massal ODC Utara"></textarea>
                    </label>
                    <label class="flex items-center gap-2 text-xs font-semibold cursor-pointer">
                        <input type="checkbox" name="approve_now" value="1" checked> Langsung setujui (perintah lembur resmi)
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('overtimeModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Simpan Lembur</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Reject Overtime Modal -->
        <div id="rejectOtModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5">
                <h3 class="m-0 mb-1 text-lg font-bold text-danger">Tolak Pengajuan Lembur</h3>
                <p id="rejOtInfo" class="m-0 mb-3 text-xs text-muted-foreground"></p>
                <form action="index.php?page=admin_hrd&tab=overtime&action=reject_overtime" method="POST" class="grid gap-3">
                    <?= csrf_field() ?><input type="hidden" name="id" id="rejOtId" value="0">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Alasan Penolakan *</span>
                        <textarea name="reject_reason" rows="3" class="form-control" required></textarea>
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('rejectOtModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Konfirmasi Tolak</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
        function openOvertimeModal() {
            document.getElementById('overtimeModal').style.display = 'flex';
            updateOtPreview();
        }
        function openRejectOtModal(info) {
            document.getElementById('rejOtId').value = info.id;
            document.getElementById('rejOtInfo').textContent = 'Atas nama: ' + info.name;
            document.getElementById('rejectOtModal').style.display = 'flex';
        }
        function updateOtPreview() {
            const sel = document.getElementById('otEmpId');
            const opt = sel && sel.options[sel.selectedIndex];
            const wage = parseFloat(opt && opt.dataset ? opt.dataset.wage : 0) || 0;
            const sys = parseInt(opt && opt.dataset ? opt.dataset.sys : 6, 10) === 5 ? 5 : 6;
            const day = document.getElementById('otDayType').value;
            let hrs = parseFloat(document.getElementById('otHours').value) || 0;
            if (!hrs) {
                const s = document.getElementById('otStart').value;
                const e = document.getElementById('otEnd').value;
                if (s && e) {
                    const [sh, sm] = s.split(':').map(Number);
                    const [eh, em] = e.split(':').map(Number);
                    let m = (eh * 60 + em) - (sh * 60 + sm);
                    if (m <= 0) m += 1440;
                    hrs = Math.round((m / 60) * 100) / 100;
                }
            }
            const box = document.getElementById('otPreviewBox');
            if (!box || hrs <= 0) return;
            let rem = hrs, pts = 0;
            if (day === 'holiday_short') {
                let t = Math.min(rem, 5); pts += t * 2; rem -= t;
                t = Math.min(rem, 1); pts += t * 3; rem -= t;
                if (rem > 0) pts += rem * 4;
            } else if (day === 'holiday') {
                const cap = sys === 5 ? 8 : 7;
                let t = Math.min(rem, cap); pts += t * 2; rem -= t;
                t = Math.min(rem, 1); pts += t * 3; rem -= t;
                if (rem > 0) pts += rem * 4;
            } else {
                let t = Math.min(rem, 1); pts += t * 1.5; rem -= t;
                if (rem > 0) pts += rem * 2;
            }
            pts = Math.round(pts * 100) / 100;
            const rate = wage > 0 ? wage / 173 : 0;
            const pay = Math.round(rate * pts);
            let html = 'Durasi: <strong>' + hrs + ' jam</strong> · Pengali: <strong>' + pts + '×</strong>';
            if (wage > 0) {
                html += ' · Tarif 1/173: <strong>Rp ' + new Intl.NumberFormat('id-ID').format(Math.round(rate)) + '/jam</strong> · Estimasi: <strong class="text-signal">Rp ' + new Intl.NumberFormat('id-ID').format(pay) + '</strong>';
            }
            if (day === 'weekday' && hrs > 4) html += '<br><span class="text-danger font-bold">Melebihi batas 4 jam/hari (Pasal 26 PP 35/2021)!</span>';
            if (hrs >= 4) html += '<br><span class="text-accent-ink font-semibold">Wajib makan &amp; minum minimal 1.400 kkal (Pasal 29 PP 35/2021).</span>';
            box.innerHTML = html;
        }
        </script>

    <?php elseif ($tab === 'attendance'): ?>
        <?php
            $att_from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date_from'] ?? '') ? $_GET['date_from'] : date('Y-m-01');
            $att_to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date_to'] ?? '') ? $_GET['date_to'] : date('Y-m-d');
            $att_uid = intval($_GET['user_id'] ?? 0);
            $att_status = trim((string)($_GET['status'] ?? ''));
            $att_field_filter = trim((string)($_GET['field_filter'] ?? ''));

            $today_str = date('Y-m-d');
            $st_kpi = $db->prepare("
                SELECT
                    SUM(CASE WHEN status = 'Hadir' THEN 1 ELSE 0 END) AS hadir_cnt,
                    SUM(CASE WHEN status = 'Terlambat' THEN 1 ELSE 0 END) AS late_cnt,
                    SUM(CASE WHEN status IN ('Izin','Sakit','Cuti') THEN 1 ELSE 0 END) AS leave_cnt,
                    COUNT(DISTINCT user_id) AS total_today
                FROM hrd_attendances
                WHERE tenant_id = ? AND work_date = ?
            ");
            $st_kpi->execute([$tenant_id, $today_str]);
            $kpi_today = $st_kpi->fetch(PDO::FETCH_ASSOC) ?: [];
            $not_yet_today = max(0, $staff_only_count - (int)($kpi_today['total_today'] ?? 0));

            $sql_att = "
                SELECT a.*, u.name AS emp_name, u.role AS emp_role
                FROM hrd_attendances a
                JOIN users u ON u.id = a.user_id
                WHERE a.tenant_id = ? AND a.work_date BETWEEN ? AND ?
            ";
            $att_params = [$tenant_id, $att_from, $att_to];
            if ($att_uid > 0) { $sql_att .= " AND a.user_id = ?"; $att_params[] = $att_uid; }
            if ($att_status !== '') { $sql_att .= " AND a.status = ?"; $att_params[] = $att_status; }
            if ($att_field_filter === 'pending') { $sql_att .= " AND a.is_field_duty = 1 AND a.field_verify_status = 'Menunggu'"; }
            elseif ($att_field_filter === 'field') { $sql_att .= " AND a.is_field_duty = 1"; }
            elseif ($att_field_filter === 'office') { $sql_att .= " AND COALESCE(a.is_field_duty, 0) = 0"; }
            $sql_att .= " ORDER BY a.work_date DESC, a.clock_in_at DESC, a.id DESC LIMIT 200";
            $st_att = $db->prepare($sql_att);
            $st_att->execute($att_params);
            $att_rows = $st_att->fetchAll(PDO::FETCH_ASSOC);
        ?>
        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Hadir tepat waktu (hari ini)</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal"><?= (int)($kpi_today['hadir_cnt'] ?? 0) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Terlambat (hari ini)</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= (int)($kpi_today['late_cnt'] ?? 0) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Izin / Sakit / Cuti</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= (int)($kpi_today['leave_cnt'] ?? 0) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Teknisi/Penagih belum absen</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-danger"><?= $not_yet_today ?></div>
            </div>
        </div>

        <?php if ($pending_field_att_count > 0): ?>
            <div class="ui-card mb-5 flex flex-wrap items-center justify-between gap-3 border-primary/30 bg-primary/5 p-4 text-sm">
                <div><i class="fas fa-tools mr-1.5 text-primary"></i> Ada <strong><?= $pending_field_att_count ?></strong> absensi tugas lapangan menunggu verifikasi.</div>
                <a href="index.php?page=admin_hrd&tab=attendance&field_filter=pending&date_from=<?= urlencode($att_from) ?>&date_to=<?= urlencode($att_to) ?>" class="ui-btn ui-btn-sm ui-btn-primary">Tampilkan Menunggu Verifikasi</a>
            </div>
        <?php endif; ?>

        <form method="GET" class="ui-card mb-5 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-[1fr_160px_140px_180px_auto] lg:items-end">
            <input type="hidden" name="page" value="admin_hrd">
            <input type="hidden" name="tab" value="attendance">
            <div class="sm:col-span-2 lg:col-span-1">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Rentang tanggal</span>
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <input type="date" name="date_from" class="form-control" value="<?= htmlspecialchars($att_from) ?>">
                    <span class="text-xs text-muted-foreground">s/d</span>
                    <input type="date" name="date_to" class="form-control" value="<?= htmlspecialchars($att_to) ?>">
                </div>
            </div>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Karyawan</span>
                <select name="user_id" class="form-control">
                    <option value="0">Semua karyawan</option>
                    <?php foreach ($employees as $emp): ?>
                        <option value="<?= (int)$emp['id'] ?>" <?= $att_uid === (int)$emp['id'] ? 'selected' : '' ?>><?= htmlspecialchars($emp['name']) ?> (<?= htmlspecialchars($emp['role']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Status</span>
                <select name="status" class="form-control">
                    <option value="">Semua</option>
                    <?php foreach (['Hadir', 'Terlambat', 'Libur', 'Izin', 'Sakit', 'Cuti', 'Alpha'] as $st_opt): ?>
                        <option value="<?= $st_opt ?>" <?= $att_status === $st_opt ? 'selected' : '' ?>><?= $st_opt ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Mode Absen</span>
                <select name="field_filter" class="form-control">
                    <option value="">Semua Mode</option>
                    <option value="pending" <?= $att_field_filter === 'pending' ? 'selected' : '' ?>>Menunggu Verifikasi Lapangan</option>
                    <option value="field" <?= $att_field_filter === 'field' ? 'selected' : '' ?>>Tugas Lapangan Saja</option>
                    <option value="office" <?= $att_field_filter === 'office' ? 'selected' : '' ?>>Absen Kantor / Normal</option>
                </select>
            </label>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="ui-btn ui-btn-primary">Filter</button>
                <a href="index.php?page=admin_hrd&action=export_attendance_csv&date_from=<?= urlencode($att_from) ?>&date_to=<?= urlencode($att_to) ?>&user_id=<?= $att_uid ?>&status=<?= urlencode($att_status) ?>&field_filter=<?= urlencode($att_field_filter) ?>" class="ui-btn ui-btn-outline"><i class="fas fa-file-csv"></i> CSV</a>
                <button type="button" onclick="document.getElementById('manualAttModal').style.display='flex'" class="ui-btn ui-btn-outline"><i class="fas fa-plus"></i> Catat Manual</button>
            </div>
        </form>

        <section class="ui-card overflow-hidden">
            <div class="flex items-center justify-between border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Data Absensi Karyawan</h3>
                <span class="ui-badge ui-badge-muted"><?= count($att_rows) ?> catatan</span>
            </div>

            <?php if (empty($att_rows)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada data absensi pada periode ini.</div>
            <?php else: ?>
                <!-- Mobile Cards -->
                <div class="divide-y divide-border md:hidden">
                    <?php foreach ($att_rows as $ar): $am = hrd_attendance_status_meta((string)$ar['status']); ?>
                    <div class="p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-3 min-w-0">
                                <?php if (!empty($ar['clock_in_photo'])): ?>
                                    <img src="<?= htmlspecialchars($ar['clock_in_photo']) ?>" alt="Wajah masuk" onclick="openImagePreview(this.src)" class="h-12 w-12 shrink-0 cursor-pointer rounded-md object-cover border border-solid border-border">
                                <?php endif; ?>
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-bold"><?= htmlspecialchars($ar['emp_name']) ?></div>
                                    <div class="text-xs text-muted-foreground"><?= hrd_format_date_id($ar['work_date']) ?> · <?= htmlspecialchars($ar['emp_role']) ?></div>
                                </div>
                            </div>
                            <span class="ui-badge <?= $am['badge'] ?>"><?= htmlspecialchars($am['label']) ?></span>
                        </div>
                        <div class="mt-2 grid grid-cols-2 gap-2 rounded-md bg-muted p-2.5 text-xs tabular-nums">
                            <div>Masuk: <strong><?= !empty($ar['clock_in_at']) ? date('H:i', strtotime($ar['clock_in_at'])) : '-' ?></strong></div>
                            <div>Pulang: <strong><?= !empty($ar['clock_out_at']) ? date('H:i', strtotime($ar['clock_out_at'])) : '-' ?></strong></div>
                        </div>
                        <?php if (!empty($ar['is_field_duty'])):
                            $fv_m = hrd_field_verify_status_meta((string)($ar['field_verify_status'] ?? 'Menunggu'));
                        ?>
                            <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                <span class="ui-badge ui-badge-muted"><i class="fas fa-tools mr-1"></i>Tugas Lapangan</span>
                                <span class="ui-badge <?= $fv_m['badge'] ?>"><?= htmlspecialchars($fv_m['label']) ?></span>
                            </div>
                            <?php if (!empty($ar['field_location'])): ?>
                                <div class="mt-1 text-xs font-medium"><i class="fas fa-map-pin mr-1 text-primary"></i><?= htmlspecialchars($ar['field_location']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($ar['field_verify_note'])): ?>
                                <div class="mt-0.5 text-xs <?= ($ar['field_verify_status'] ?? '') === 'Ditolak' ? 'text-danger' : 'text-muted-foreground' ?>">Verifikasi: <?= htmlspecialchars($ar['field_verify_note']) ?></div>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if (!empty($ar['clock_in_note'])): ?>
                            <div class="mt-1.5 text-xs text-muted-foreground"><?= htmlspecialchars($ar['clock_in_note']) ?></div>
                        <?php endif; ?>
                        <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap gap-2">
                                <?php if (!empty($ar['clock_out_photo'])): ?>
                                    <button type="button" onclick="openImagePreview('<?= htmlspecialchars($ar['clock_out_photo'], ENT_QUOTES) ?>')" class="ui-btn ui-btn-sm ui-btn-outline text-xs">Foto Pulang</button>
                                <?php endif; ?>
                                <?php if (!empty($ar['clock_in_lat']) && !empty($ar['clock_in_lng'])): ?>
                                    <a href="https://maps.google.com/?q=<?= urlencode($ar['clock_in_lat'] . ',' . $ar['clock_in_lng']) ?>" target="_blank" rel="noopener" class="ui-btn ui-btn-sm ui-btn-outline text-xs"><i class="fas fa-map-marker-alt"></i> Peta</a>
                                <?php endif; ?>
                                <?php if (!empty($ar['is_field_duty']) && ($ar['field_verify_status'] ?? '') === 'Menunggu'): ?>
                                    <form action="index.php?page=admin_hrd&tab=attendance&action=verify_field_attendance" method="POST">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$ar['id'] ?>">
                                        <input type="hidden" name="decision" value="approve">
                                        <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary text-xs">Setujui</button>
                                    </form>
                                    <button type="button" onclick='openRejectFieldAttModal(<?= json_encode(["id" => (int)$ar["id"], "name" => $ar["emp_name"], "location" => $ar["field_location"] ?? ""], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline text-xs text-danger">Tolak</button>
                                <?php endif; ?>
                            </div>
                            <?php if ($is_super_hrd): ?>
                                <form action="index.php?page=admin_hrd&tab=attendance&action=delete_attendance" method="POST" onsubmit="return confirm('Hapus data absensi ini?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$ar['id'] ?>">
                                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger"><i class="fas fa-trash"></i></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Desktop Table -->
                <div class="hidden overflow-x-auto md:block">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                                <th class="px-4 py-2.5 sm:px-5">Tanggal</th>
                                <th class="px-3 py-2.5">Karyawan</th>
                                <th class="px-3 py-2.5">Foto Wajah</th>
                                <th class="px-3 py-2.5">Masuk / Pulang</th>
                                <th class="px-3 py-2.5">Lokasi &amp; Catatan</th>
                                <th class="px-3 py-2.5">Status</th>
                                <th class="px-4 py-2.5 text-right sm:px-5">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($att_rows as $ar): $am = hrd_attendance_status_meta((string)$ar['status']); ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 whitespace-nowrap tabular-nums sm:px-5"><?= date('d/m/Y', strtotime($ar['work_date'])) ?></td>
                                <td class="px-3 py-3">
                                    <div class="font-semibold"><?= htmlspecialchars($ar['emp_name']) ?></div>
                                    <div class="text-xs text-muted-foreground capitalize"><?= htmlspecialchars($ar['emp_role']) ?></div>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center gap-1.5">
                                        <?php if (!empty($ar['clock_in_photo'])): ?>
                                            <img src="<?= htmlspecialchars($ar['clock_in_photo']) ?>" alt="Masuk" title="Foto masuk" onclick="openImagePreview(this.src)" class="h-10 w-10 cursor-pointer rounded object-cover border border-solid border-border">
                                        <?php endif; ?>
                                        <?php if (!empty($ar['clock_out_photo'])): ?>
                                            <img src="<?= htmlspecialchars($ar['clock_out_photo']) ?>" alt="Pulang" title="Foto pulang" onclick="openImagePreview(this.src)" class="h-10 w-10 cursor-pointer rounded object-cover border border-solid border-border">
                                        <?php endif; ?>
                                        <?php if (empty($ar['clock_in_photo']) && empty($ar['clock_out_photo'])): ?>
                                            <span class="text-xs text-muted-foreground">—</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-3 py-3 tabular-nums whitespace-nowrap">
                                    <div>Masuk: <strong><?= !empty($ar['clock_in_at']) ? date('H:i', strtotime($ar['clock_in_at'])) : '-' ?></strong></div>
                                    <div class="text-xs text-muted-foreground">
                                        Pulang: <?= !empty($ar['clock_out_at']) ? date('H:i', strtotime($ar['clock_out_at'])) : '-' ?>
                                        <?php if (!empty($ar['work_minutes'])): ?>
                                            (<?= intdiv((int)$ar['work_minutes'], 60) ?>j <?= (int)$ar['work_minutes'] % 60 ?>m)
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-3 py-3 text-xs">
                                    <?php if (!empty($ar['is_field_duty'])): ?>
                                        <div class="mb-0.5 font-semibold text-foreground"><i class="fas fa-tools mr-1 text-primary"></i><?= htmlspecialchars($ar['field_location'] ?: 'Tugas Lapangan') ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($ar['clock_in_lat']) && !empty($ar['clock_in_lng'])): ?>
                                        <a href="https://maps.google.com/?q=<?= urlencode($ar['clock_in_lat'] . ',' . $ar['clock_in_lng']) ?>" target="_blank" rel="noopener" class="text-primary hover:underline">
                                            <i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($ar['clock_in_lat'] . ', ' . $ar['clock_in_lng']) ?>
                                        </a>
                                        <?php if ($ar['clock_in_distance_m'] !== null): ?>
                                            <span class="text-muted-foreground">(<?= round((float)$ar['clock_in_distance_m']) ?> m)</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (!empty($ar['clock_in_note'])): ?>
                                        <div class="text-muted-foreground"><?= htmlspecialchars($ar['clock_in_note']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($ar['field_verify_note'])): ?>
                                        <div class="mt-0.5 <?= ($ar['field_verify_status'] ?? '') === 'Ditolak' ? 'text-danger' : 'text-muted-foreground' ?>">Verifikasi: <?= htmlspecialchars($ar['field_verify_note']) ?></div>
                                    <?php endif; ?>
                                    <?php if (empty($ar['is_field_duty']) && empty($ar['clock_in_lat']) && empty($ar['clock_in_note'])): ?>
                                        <span class="text-muted-foreground">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <div class="flex flex-col items-start gap-1">
                                        <span class="ui-badge <?= $am['badge'] ?>"><?= htmlspecialchars($am['label']) ?></span>
                                        <?php if (!empty($ar['is_field_duty'])):
                                            $fv_m = hrd_field_verify_status_meta((string)($ar['field_verify_status'] ?? 'Menunggu'));
                                        ?>
                                            <span class="ui-badge ui-badge-muted">Tugas Lapangan</span>
                                            <span class="ui-badge <?= $fv_m['badge'] ?>"><?= htmlspecialchars($fv_m['label']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ((int)($ar['late_minutes'] ?? 0) > 0): ?>
                                        <div class="mt-0.5 text-[11px] text-danger">Telat <?= (int)$ar['late_minutes'] ?> mnt</div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3 text-right sm:px-5">
                                    <div class="flex flex-wrap justify-end gap-1">
                                        <?php if (!empty($ar['is_field_duty']) && ($ar['field_verify_status'] ?? '') === 'Menunggu'): ?>
                                            <form action="index.php?page=admin_hrd&tab=attendance&action=verify_field_attendance" method="POST">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$ar['id'] ?>">
                                                <input type="hidden" name="decision" value="approve">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary">Setujui</button>
                                            </form>
                                            <button type="button" onclick='openRejectFieldAttModal(<?= json_encode(["id" => (int)$ar["id"], "name" => $ar["emp_name"], "location" => $ar["field_location"] ?? ""], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline text-danger">Tolak</button>
                                        <?php endif; ?>
                                        <?php if ($is_super_hrd): ?>
                                            <form action="index.php?page=admin_hrd&tab=attendance&action=delete_attendance" method="POST" onsubmit="return confirm('Hapus catatan absensi ini?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$ar['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Manual Attendance Modal -->
        <div id="manualAttModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5 sm:p-6">
                <div class="mb-4 flex items-start justify-between">
                    <h3 class="m-0 text-lg font-bold">Catat Absensi Manual</h3>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('manualAttModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=attendance&action=manual_attendance" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Karyawan</span>
                        <select name="user_id" class="form-control" required>
                            <?php foreach ($employees as $emp): ?>
                                <option value="<?= (int)$emp['id'] ?>"><?= htmlspecialchars($emp['name']) ?> (<?= htmlspecialchars($emp['role']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal</span>
                            <input type="date" name="work_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Status</span>
                            <select name="status" class="form-control" required>
                                <option value="Hadir">Hadir</option>
                                <option value="Terlambat">Terlambat</option>
                                <option value="Libur">Libur (Jatah 1x/minggu)</option>
                                <option value="Izin">Izin</option>
                                <option value="Sakit">Sakit</option>
                                <option value="Cuti">Cuti (Potong jatah tahunan)</option>
                                <option value="Alpha">Alpha</option>
                            </select>
                        </label>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam masuk (opsional)</span>
                            <input type="time" name="clock_in_time" class="form-control">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam pulang (opsional)</span>
                            <input type="time" name="clock_out_time" class="form-control">
                        </label>
                    </div>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Catatan</span>
                        <input type="text" name="note" class="form-control" maxlength="250" placeholder="Keterangan izin/sakit/koreksi">
                    </label>
                    <div class="mt-2 flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('manualAttModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Simpan</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Reject Field Duty Attendance Modal -->
        <div id="rejectFieldAttModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5 sm:p-6">
                <div class="mb-3 flex items-start justify-between">
                    <div>
                        <h3 class="m-0 text-lg font-bold text-danger">Tolak Absen Tugas Lapangan</h3>
                        <p id="rejectFieldAttInfo" class="m-0 mt-1 text-xs text-muted-foreground"></p>
                    </div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('rejectFieldAttModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=attendance&action=verify_field_attendance" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="rejectFieldAttId" value="0">
                    <input type="hidden" name="decision" value="reject">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Alasan penolakan (tampil ke karyawan) *</span>
                        <textarea name="verify_note" rows="3" class="form-control" maxlength="250" placeholder="Misal: Titik GPS tidak sesuai lokasi pelanggan / foto tidak jelas" required></textarea>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-medium cursor-pointer">
                        <input type="checkbox" name="mark_alpha" value="1" checked>
                        Ubah status kehadiran menjadi Alpha
                    </label>
                    <div class="mt-2 flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('rejectFieldAttModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Konfirmasi Tolak</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
        function openRejectFieldAttModal(info) {
            document.getElementById('rejectFieldAttId').value = info.id;
            document.getElementById('rejectFieldAttInfo').textContent = info.name + (info.location ? ' · ' + info.location : '');
            document.getElementById('rejectFieldAttModal').style.display = 'flex';
        }
        </script>

    <?php elseif ($tab === 'leaves'): ?>
        <?php
            $wk = hrd_iso_week_bounds(date('Y-m-d'));
            $month_like_lv = date('Y-m') . '%';
            $lv_wait = (int)$db->query("SELECT COUNT(*) FROM hrd_leave_requests WHERE tenant_id = $tenant_id AND status = 'Menunggu'")->fetchColumn();
            $lv_app_m = (int)$db->query("SELECT COUNT(*) FROM hrd_leave_requests WHERE tenant_id = $tenant_id AND status = 'Disetujui' AND reviewed_at LIKE '$month_like_lv'")->fetchColumn();
            $lv_rej = (int)$db->query("SELECT COUNT(*) FROM hrd_leave_requests WHERE tenant_id = $tenant_id AND status = 'Ditolak'")->fetchColumn();
            $st_wk_off = $db->prepare("SELECT COUNT(*) FROM hrd_attendances WHERE tenant_id = ? AND status = 'Libur' AND work_date BETWEEN ? AND ?");
            $st_wk_off->execute([$tenant_id, $wk['start'], $wk['end']]);
            $lv_wk_off = (int)$st_wk_off->fetchColumn();

            $leave_rows = $db->query("
                SELECT l.*, u.name AS emp_name, u.role AS emp_role, u_rev.name AS reviewer_name
                FROM hrd_leave_requests l
                JOIN users u ON u.id = l.user_id
                LEFT JOIN users u_rev ON u_rev.id = l.reviewed_by
                WHERE l.tenant_id = $tenant_id
                ORDER BY CASE l.status WHEN 'Menunggu' THEN 0 WHEN 'Disetujui' THEN 1 ELSE 2 END, l.created_at DESC, l.id DESC
                LIMIT 150
            ")->fetchAll(PDO::FETCH_ASSOC);
        ?>
        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Menunggu Persetujuan</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= $lv_wait ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Disetujui Bulan Ini</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal"><?= $lv_app_m ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Libur Mingguan Terpakai</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= $lv_wk_off ?></div>
                <div class="text-[11px] text-muted-foreground"><?= date('d/m', strtotime($wk['start'])) ?> – <?= date('d/m', strtotime($wk['end'])) ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Ditolak</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-danger"><?= $lv_rej ?></div>
            </div>
        </div>

        <!-- Leave Requests List -->
        <section class="ui-card mb-6 overflow-hidden">
            <div class="flex items-center justify-between border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Daftar Pengajuan Libur, Cuti &amp; Izin</h3>
                <span class="ui-badge ui-badge-muted"><?= count($leave_rows) ?> pengajuan</span>
            </div>
            <?php if (empty($leave_rows)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada pengajuan libur atau cuti dari karyawan.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                                <th class="px-4 py-2.5 sm:px-5">Karyawan</th>
                                <th class="px-3 py-2.5">Jenis &amp; Tanggal</th>
                                <th class="px-3 py-2.5">Alasan</th>
                                <th class="px-3 py-2.5">Status</th>
                                <th class="px-4 py-2.5 text-right sm:px-5">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($leave_rows as $lr): $lm = hrd_leave_status_meta((string)$lr['status']); ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="font-semibold"><?= htmlspecialchars($lr['emp_name']) ?></div>
                                    <div class="text-xs text-muted-foreground capitalize"><?= htmlspecialchars($lr['emp_role']) ?></div>
                                </td>
                                <td class="px-3 py-3">
                                    <span class="ui-badge ui-badge-muted"><?= htmlspecialchars($lr['leave_type']) ?> · <?= (int)$lr['total_days'] ?> hari</span>
                                    <div class="mt-1 text-xs tabular-nums"><?= hrd_format_date_id($lr['start_date']) ?><?= $lr['end_date'] !== $lr['start_date'] ? ' s/d ' . hrd_format_date_id($lr['end_date']) : '' ?></div>
                                </td>
                                <td class="px-3 py-3 max-w-xs">
                                    <div><?= htmlspecialchars($lr['reason']) ?></div>
                                    <?php if ($lr['status'] === 'Ditolak' && !empty($lr['reject_reason'])): ?>
                                        <div class="mt-1 text-xs text-danger">Alasan tolak: <?= htmlspecialchars($lr['reject_reason']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <span class="ui-badge <?= $lm['badge'] ?>"><?= htmlspecialchars($lm['label']) ?></span>
                                </td>
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="flex flex-wrap justify-end gap-1.5">
                                        <?php if ($lr['status'] === 'Menunggu'): ?>
                                            <form action="index.php?page=admin_hrd&tab=leaves&action=approve_leave_request" method="POST" onsubmit="return confirm('Setujui pengajuan ini dan catat ke absensi?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$lr['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary"><i class="fas fa-check"></i> Setujui</button>
                                            </form>
                                            <button type="button" onclick='openRejectLeaveModal(<?= json_encode(["id" => (int)$lr["id"], "name" => $lr["emp_name"], "type" => $lr["leave_type"]], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline text-danger"><i class="fas fa-times"></i> Tolak</button>
                                        <?php endif; ?>
                                        <?php if ($is_super_hrd): ?>
                                            <form action="index.php?page=admin_hrd&tab=leaves&action=delete_leave_request" method="POST" onsubmit="return confirm('Hapus pengajuan ini?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$lr['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Employee Leave Quota & Wage Summary Table -->
        <section class="ui-card overflow-hidden">
            <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Ringkasan Jatah Libur, Cuti &amp; Upah Karyawan</h3>
                <p class="m-0 mt-0.5 text-xs text-muted-foreground">Jatah libur mingguan (<?= date('d/m', strtotime($wk['start'])) ?>–<?= date('d/m/Y', strtotime($wk['end'])) ?>), jatah cuti tahun <?= date('Y') ?>, dan upah tetap berdasarkan kontrak aktif.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                            <th class="px-4 py-2.5 sm:px-5">Karyawan</th>
                            <th class="px-3 py-2.5">Jatah Libur Minggu Ini</th>
                            <th class="px-3 py-2.5">Jatah Cuti Tahun <?= date('Y') ?></th>
                            <th class="px-4 py-2.5 text-right sm:px-5">Total Upah / Bulan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($employees)): ?>
                            <tr><td colspan="4" class="px-5 py-8 text-center text-sm text-muted-foreground">Belum ada akun teknisi atau penagih pada organisasi ini.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($employees as $emp):
                            $esum = hrd_employee_leave_summary($db, $tenant_id, (int)$emp['id']);
                            $ect = hrd_employee_active_contract($db, $tenant_id, (int)$emp['id']);
                            $ewage = $ect ? ((float)$ect['base_salary'] + (float)$ect['allowances']) : null;
                        ?>
                        <tr class="border-t border-solid border-border">
                            <td class="px-4 py-3 sm:px-5">
                                <div class="font-semibold"><?= htmlspecialchars($emp['name']) ?></div>
                                <div class="text-xs text-muted-foreground capitalize"><?= htmlspecialchars($emp['role']) ?><?= $ect ? ' · ' . htmlspecialchars($ect['job_title']) : '' ?></div>
                            </td>
                            <td class="px-3 py-3 tabular-nums">
                                <span class="ui-badge <?= $esum['weekly_off_remaining'] > 0 ? 'ui-badge-signal' : 'ui-badge-muted' ?>">Sisa <?= (int)$esum['weekly_off_remaining'] ?> / <?= (int)$esum['weekly_off_quota'] ?></span>
                                <span class="ml-1 text-xs text-muted-foreground">(terpakai <?= (int)$esum['weekly_off_used'] ?>)</span>
                            </td>
                            <td class="px-3 py-3 tabular-nums">
                                <span class="ui-badge <?= $esum['annual_leave_remaining'] > 0 ? 'ui-badge-signal' : 'ui-badge-danger' ?>">Sisa <?= (int)$esum['annual_leave_remaining'] ?> / <?= (int)$esum['annual_leave_quota'] ?></span>
                                <span class="ml-1 text-xs text-muted-foreground">(terpakai <?= (int)$esum['annual_leave_used'] ?>)</span>
                            </td>
                            <td class="px-4 py-3 text-right font-bold tabular-nums sm:px-5">
                                <?php if ($ewage !== null): ?>
                                    <div>Rp <?= number_format($ewage, 0, ',', '.') ?></div>
                                    <div class="text-[11px] font-normal text-muted-foreground">Pokok Rp <?= number_format((float)$ect['base_salary'], 0, ',', '.') ?> + Tunj. Rp <?= number_format((float)$ect['allowances'], 0, ',', '.') ?></div>
                                <?php else: ?>
                                    <span class="text-xs font-normal text-muted-foreground">Belum ada kontrak</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Reject Leave Modal -->
        <div id="rejectLeaveModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5 sm:p-6">
                <div class="mb-3 flex items-start justify-between">
                    <div>
                        <h3 class="m-0 text-lg font-bold">Tolak Pengajuan Libur / Cuti</h3>
                        <p id="rejectLeaveInfo" class="m-0 mt-1 text-xs text-muted-foreground"></p>
                    </div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('rejectLeaveModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=leaves&action=reject_leave_request" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="rejectLeaveId" value="0">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Alasan penolakan *</span>
                        <textarea name="reject_reason" rows="3" class="form-control" maxlength="500" placeholder="Misal: Jadwal padat / bentrok dengan rekan teknisi lain" required></textarea>
                    </label>
                    <div class="mt-2 flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('rejectLeaveModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Tolak Pengajuan</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
        function openRejectLeaveModal(info) {
            document.getElementById('rejectLeaveId').value = info.id;
            document.getElementById('rejectLeaveInfo').textContent = info.name + ' · ' + info.type;
            document.getElementById('rejectLeaveModal').style.display = 'flex';
        }
        </script>

    <?php elseif ($tab === 'contracts'): ?>
        <?php
            $contracts = $db->query("
                SELECT c.*, u.username, u.role AS user_role
                FROM hrd_contracts c
                LEFT JOIN users u ON u.id = c.user_id
                WHERE c.tenant_id = $tenant_id
                ORDER BY c.id DESC
            ")->fetchAll(PDO::FETCH_ASSOC);

            $today_ts = strtotime(date('Y-m-d'));
            $cnt_active = 0; $cnt_expiring = 0; $cnt_pkwtt = 0;
            foreach ($contracts as $ct) {
                if ($ct['status'] === 'Aktif') {
                    $cnt_active++;
                    if ($ct['contract_type'] === 'PKWTT') $cnt_pkwtt++;
                    if ($ct['contract_type'] === 'PKWT' && !empty($ct['end_date'])) {
                        $days_left = (int)floor((strtotime($ct['end_date']) - $today_ts) / 86400);
                        if ($days_left >= 0 && $days_left <= 30) $cnt_expiring++;
                    }
                }
            }
            $site_co = $db->query("SELECT company_address FROM settings WHERE tenant_id = $tenant_id LIMIT 1")->fetchColumn() ?: '';
            $jobdesks = hrd_jobdesks_list($db, $tenant_id);
            $contract_emp_list = hrd_employees_list($db, $tenant_id);
            $auto_edit_id = intval($_GET['edit_id'] ?? 0);
            $auto_jobdesk_id = intval($_GET['jobdesk_id'] ?? 0);
            $auto_emp_id = intval($_GET['emp_id'] ?? 0);
        ?>
        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Kontrak Aktif</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal"><?= $cnt_active ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">PKWT Berakhir &le; 30 Hari</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums <?= $cnt_expiring > 0 ? 'text-danger' : '' ?>"><?= $cnt_expiring ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Karyawan Tetap (PKWTT)</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= $cnt_pkwtt ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Total Dokumen Kontrak</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= count($contracts) ?></div>
            </div>
        </div>

        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Daftar Kontrak Kerja PKWT &amp; PKWTT</h3>
                    <p class="m-0 text-xs text-muted-foreground">Standar 15 Pasal sesuai UU Cipta Kerja 6/2023, PP 35/2021, dan PP 36/2021 tentang Pengupahan.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="index.php?page=admin_hrd&tab=jobdesks" class="ui-btn ui-btn-outline">
                        <i class="fas fa-briefcase"></i> Kelola Jobdesk
                    </a>
                    <button type="button" onclick="openContractModal(null)" class="ui-btn ui-btn-primary">
                        <i class="fas fa-plus"></i> Buat Kontrak Baru
                    </button>
                </div>
            </div>

            <?php if (empty($contracts)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada kontrak kerja yang dibuat.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                                <th class="px-4 py-2.5 sm:px-5">Nomor &amp; Jenis</th>
                                <th class="px-3 py-2.5">Pekerja &amp; Jabatan</th>
                                <th class="px-3 py-2.5">Masa Berlaku</th>
                                <th class="px-3 py-2.5 text-right">Upah / Bulan</th>
                                <th class="px-3 py-2.5">Status</th>
                                <th class="px-4 py-2.5 text-right sm:px-5">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($contracts as $ct):
                                $total_wage = (float)$ct['base_salary'] + (float)$ct['allowances'];
                                $est_comp = $ct['contract_type'] === 'PKWT' ? hrd_contract_calc_compensation((float)$ct['base_salary'], (float)$ct['allowances'], (int)$ct['duration_months']) : 0;
                                $days_left = (!empty($ct['end_date'])) ? (int)floor((strtotime($ct['end_date']) - $today_ts) / 86400) : null;
                            ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 sm:px-5">
                                    <span class="ui-badge <?= $ct['contract_type'] === 'PKWTT' ? 'ui-badge-signal' : 'ui-badge-accent' ?>"><?= htmlspecialchars($ct['contract_type']) ?></span>
                                    <div class="mt-1 font-mono text-xs font-semibold"><?= htmlspecialchars($ct['contract_number']) ?></div>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="font-semibold"><?= htmlspecialchars($ct['employee_name']) ?></div>
                                    <div class="text-xs text-muted-foreground"><?= htmlspecialchars($ct['job_title']) ?><?= !empty($ct['department']) ? ' · ' . htmlspecialchars($ct['department']) : '' ?></div>
                                    <?php if (!empty($ct['username'])): ?>
                                        <div class="text-[11px] text-primary">Akun: <?= htmlspecialchars($ct['username']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 text-xs">
                                    <div>Mulai: <?= hrd_format_date_id($ct['start_date']) ?></div>
                                    <?php if ($ct['contract_type'] === 'PKWT'): ?>
                                        <div>Berakhir: <?= hrd_format_date_id($ct['end_date']) ?> (<?= (int)$ct['duration_months'] ?> bln)</div>
                                        <?php if ($ct['status'] === 'Aktif' && $days_left !== null && $days_left <= 30): ?>
                                            <span class="mt-1 inline-block ui-badge ui-badge-danger"><?= $days_left < 0 ? 'Sudah lewat batas' : 'Sisa ' . $days_left . ' hari' ?></span>
                                        <?php endif; ?>
                                        <div class="mt-0.5 text-[11px] text-muted-foreground">Est. kompensasi: Rp <?= number_format($est_comp, 0, ',', '.') ?></div>
                                    <?php else: ?>
                                        <div class="text-muted-foreground">Tidak tertentu <?= (int)$ct['probation_months'] > 0 ? '(Percobaan ' . (int)$ct['probation_months'] . ' bln)' : '(Tanpa percobaan)' ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 text-right font-bold tabular-nums whitespace-nowrap">
                                    Rp <?= number_format($total_wage, 0, ',', '.') ?>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <span class="ui-badge <?= $ct['status'] === 'Aktif' ? 'ui-badge-signal' : ($ct['status'] === 'Berakhir' ? 'ui-badge-muted' : 'ui-badge-danger') ?>"><?= htmlspecialchars($ct['status']) ?></span>
                                </td>
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="flex flex-wrap justify-end gap-1.5">
                                        <a href="index.php?page=hrd_contract_print&id=<?= (int)$ct['id'] ?>&mode=review&back=<?= rawurlencode('index.php?page=admin_hrd&tab=contracts') ?>" class="ui-btn ui-btn-sm ui-btn-primary" title="Review &amp; Cetak PDF"><i class="fas fa-eye"></i> Review &amp; Cetak</a>
                                        <button type="button" onclick='openContractModal(<?= json_encode($ct, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline" title="Edit"><i class="fas fa-edit"></i></button>
                                        <?php if ($is_super_hrd): ?>
                                            <form action="index.php?page=admin_hrd&tab=contracts&action=delete_contract" method="POST" onsubmit="return confirm('Hapus kontrak ini secara permanen?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$ct['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Contract Create / Edit Modal -->
        <div id="contractModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card max-h-[92vh] w-full max-w-3xl overflow-y-auto p-5 sm:p-6">
                <div class="mb-4 flex items-start justify-between gap-3">
                    <div>
                        <h3 id="contractModalTitle" class="m-0 text-lg font-bold">Buat Kontrak Kerja PKWT / PKWTT</h3>
                        <p class="m-0 mt-0.5 text-xs text-muted-foreground">Mengacu pada UU No. 13/2003, UU Cipta Kerja No. 6/2023, dan PP No. 35/2021.</p>
                    </div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('contractModal').style.display='none'">&times;</button>
                </div>

                <form action="index.php?page=admin_hrd&tab=contracts&action=save_contract" method="POST" class="grid gap-4">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="ctId" value="0">

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jenis Kontrak *</span>
                            <select name="contract_type" id="ctType" class="form-control font-semibold" onchange="toggleContractTypeFields()">
                                <option value="PKWT">PKWT (Waktu Tertentu / Kontrak)</option>
                                <option value="PKWTT">PKWTT (Waktu Tidak Tertentu / Tetap)</option>
                            </select>
                        </label>
                        <label class="block" id="ctPkwtBasisWrap">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Dasar PKWT</span>
                            <select name="pkwt_basis" id="ctPkwtBasis" class="form-control" onchange="toggleContractTypeFields()">
                                <option value="duration">Berdasarkan Jangka Waktu (Bulan)</option>
                                <option value="project">Berdasarkan Selesainya Pekerjaan</option>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Status Kontrak</span>
                            <select name="status" id="ctStatus" class="form-control">
                                <option value="Aktif">Aktif</option>
                                <option value="Berakhir">Berakhir</option>
                                <option value="Dibatalkan">Dibatalkan</option>
                            </select>
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Nomor Kontrak (kosong = otomatis)</span>
                            <input type="text" name="contract_number" id="ctNumber" class="form-control font-mono" placeholder="Otomatis jika dikosongkan">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Bidang Usaha Perusahaan</span>
                            <input type="text" name="business_field" id="ctBusinessField" class="form-control" value="Penyelenggara Jasa Akses Internet (ISP) &amp; Jaringan Telekomunikasi">
                        </label>
                    </div>

                    <label class="block" id="ctProjectNameWrap" style="display:none;">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Proyek / Pekerjaan Tertentu (untuk PKWT Proyek)</span>
                        <input type="text" name="pkwt_project_name" id="ctProjectName" class="form-control" placeholder="Contoh: Proyek Penarikan Backbone FO Kecamatan X">
                    </label>

                    <div id="ctLawBanner" class="rounded-md border border-solid border-border bg-muted/50 px-3.5 py-2.5 text-xs text-muted-foreground"></div>

                    <!-- Template Jobdesk Kontrak Picker -->
                    <div class="rounded-md border border-solid border-primary/30 bg-primary-soft/40 p-3">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                            <span class="text-xs font-bold text-primary"><i class="fas fa-briefcase mr-1"></i> Pilih Template Jobdesk Kontrak (Isi Otomatis)</span>
                            <a href="index.php?page=admin_hrd&tab=jobdesks" class="text-[11px] font-semibold text-primary no-underline hover:underline">Kelola Template &rarr;</a>
                        </div>
                        <select name="jobdesk_id" id="ctJobdeskId" class="form-control" onchange="applyJobdeskTemplate(this.value)">
                            <option value="">-- Pilih posisi (Finance, Kolektor, Teknisi, NOC, Maintenance, CS) --</option>
                            <?php foreach ($jobdesks as $jd): ?>
                                <option value="<?= (int)$jd['id'] ?>"><?= htmlspecialchars($jd['name']) ?> (<?= (int)$jd['work_days_system'] ?> hari kerja)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tautkan Akun Login Karyawan (opsional)</span>
                            <select name="user_id" id="ctUserId" class="form-control" onchange="autoFillEmployeeFromUser()">
                                <option value="">-- Tidak ditautkan / pilih akun --</option>
                                <?php foreach ($employees as $emp): ?>
                                    <option value="<?= (int)$emp['id'] ?>" data-name="<?= htmlspecialchars($emp['name']) ?>"><?= htmlspecialchars($emp['name']) ?> (<?= htmlspecialchars($emp['username']) ?> · <?= htmlspecialchars($emp['role']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Lengkap Pekerja (sesuai KTP) *</span>
                            <input type="text" name="employee_name" id="ctEmpName" class="form-control" required>
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">NIK KTP</span>
                            <input type="text" name="employee_nik" id="ctEmpNik" class="form-control font-mono" maxlength="32">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tempat Lahir</span>
                            <input type="text" name="employee_birth_place" id="ctBirthPlace" class="form-control">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Lahir</span>
                            <input type="date" name="employee_birth_date" id="ctBirthDate" class="form-control">
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jenis Kelamin</span>
                            <select name="employee_gender" id="ctGender" class="form-control">
                                <option value="Laki-laki">Laki-laki</option>
                                <option value="Perempuan">Perempuan</option>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">No. HP / WhatsApp</span>
                            <input type="text" name="employee_phone" id="ctPhone" class="form-control">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Alamat Sesuai KTP</span>
                            <input type="text" name="employee_address" id="ctAddress" class="form-control">
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jabatan / Posisi *</span>
                            <input type="text" name="job_title" id="ctJobTitle" class="form-control" placeholder="Teknisi Jaringan / NOC" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Divisi / Departemen</span>
                            <input type="text" name="department" id="ctDept" class="form-control" placeholder="Operasional Lapangan">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Lokasi Penempatan</span>
                            <input type="text" name="work_location" id="ctLocation" class="form-control" value="<?= htmlspecialchars($site_co) ?>">
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Mulai *</span>
                            <input type="date" name="start_date" id="ctStartDate" class="form-control" value="<?= date('Y-m-d') ?>" required oninput="updatePkwtCalc()">
                        </label>
                        <label class="block" id="ctEndDateWrap">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Berakhir (PKWT, maks 5 thn) *</span>
                            <input type="date" name="end_date" id="ctEndDate" class="form-control" oninput="updatePkwtCalc()">
                            <div class="mt-1 flex flex-wrap items-center gap-1 text-[10.5px]">
                                <span class="text-muted-foreground mr-0.5">Set cepat:</span>
                                <button type="button" onclick="setPkwtDurationMonths(3)" class="rounded border border-solid border-border bg-card px-1.5 py-0.5 font-medium text-foreground hover:bg-muted cursor-pointer">3 bln</button>
                                <button type="button" onclick="setPkwtDurationMonths(6)" class="rounded border border-solid border-border bg-card px-1.5 py-0.5 font-medium text-foreground hover:bg-muted cursor-pointer">6 bln</button>
                                <button type="button" onclick="setPkwtDurationMonths(12)" class="rounded border border-solid border-border bg-card px-1.5 py-0.5 font-medium text-foreground hover:bg-muted cursor-pointer">12 bln</button>
                                <button type="button" onclick="setPkwtDurationMonths(24)" class="rounded border border-solid border-border bg-card px-1.5 py-0.5 font-medium text-foreground hover:bg-muted cursor-pointer">24 bln</button>
                            </div>
                        </label>
                        <label class="block" id="ctProbationWrap" style="display:none;">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Masa Percobaan PKWTT (0–3 bulan)</span>
                            <input type="number" name="probation_months" id="ctProbation" class="form-control" min="0" max="3" value="3">
                        </label>
                        <div class="flex items-end" id="ctCalcBox">
                            <div class="w-full rounded-md bg-muted px-3 py-2 text-xs">
                                <div class="text-muted-foreground">Estimasi kompensasi PKWT</div>
                                <div class="font-bold tabular-nums text-primary" id="ctEstComp">Rp 0</div>
                            </div>
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Gaji Pokok / Bulan (Rp)</span>
                            <input type="number" name="base_salary" id="ctBaseSalary" class="form-control font-bold tabular-nums" min="0" step="any" value="0" oninput="updatePkwtCalc()">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Total Tunjangan Tetap / Bulan (Rp)</span>
                            <input type="number" name="allowances" id="ctAllowances" class="form-control tabular-nums" min="0" step="any" value="0" oninput="updatePkwtCalc()">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Ringkasan Tunjangan</span>
                            <input type="text" name="allowance_detail" id="ctAllowanceDetail" class="form-control" placeholder="Makan, transport, pulsa">
                        </label>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Uang Makan Harian (Tidak Tetap)</span>
                            <input type="number" name="meal_allowance_daily" id="ctMealDaily" class="form-control tabular-nums" min="0" step="500" value="0" placeholder="Rp / hari hadir">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Uang Transport Harian (Tidak Tetap)</span>
                            <input type="number" name="transport_allowance_daily" id="ctTransportDaily" class="form-control tabular-nums" min="0" step="500" value="0" placeholder="Rp / hari hadir">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Pembayaran Gaji</span>
                            <select name="pay_day" id="ctPayDay" class="form-control">
                                <?php foreach ([1, 5, 10, 15, 20, 25, 26, 27, 28, 30] as $pd): ?>
                                    <option value="<?= $pd ?>" <?= $pd === 25 ? 'selected' : '' ?>>Setiap tanggal <?= $pd ?></option>
                                <?php endforeach; ?>
                                <option value="31">Akhir bulan</option>
                            </select>
                        </label>
                    </div>

                    <div class="rounded-md border border-solid border-border bg-muted/30 p-3.5">
                        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                            <span class="text-xs font-semibold">Rincian Komponen Tunjangan Tetap (opsional, otomatis dijumlah)</span>
                            <button type="button" onclick="addWageItemRow('', '')" class="ui-btn ui-btn-sm ui-btn-outline text-xs"><i class="fas fa-plus"></i> Tambah Komponen</button>
                        </div>
                        <div id="ctWageItemsList" class="grid gap-2"></div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Sistem Hari Kerja (Pasal 4 &amp; 6)</span>
                            <select name="work_days_system" id="ctWorkDaysSys" class="form-control font-medium" onchange="onWorkDaysSystemChange()">
                                <option value="6">6 hari kerja (Senin–Sabtu, ÷ 25)</option>
                                <option value="5">5 hari kerja (Senin–Jumat, ÷ 21)</option>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jatah Libur Mingguan (hari/minggu)</span>
                            <input type="number" name="weekly_off_days" id="ctWeeklyOff" class="form-control tabular-nums" min="0" max="3" value="<?= (int)($hrd_cfg['default_weekly_off'] ?? 1) ?>">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jatah Cuti Tahunan (hari/tahun)</span>
                            <input type="number" name="annual_leave_days" id="ctAnnualLeave" class="form-control tabular-nums" min="0" max="30" value="<?= (int)($hrd_cfg['default_annual_leave'] ?? 12) ?>">
                        </label>
                    </div>

                    <!-- Aturan Potongan Upah, Denda & NDA (PP 36/2021) -->
                    <div class="rounded-md border border-solid border-border bg-muted/40 p-3.5">
                        <div class="mb-2 text-xs font-bold text-foreground">Aturan Potongan Upah, Denda, Disiplin &amp; NDA (PP 36/2021)</div>
                        <div class="grid gap-3 sm:grid-cols-4">
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Toleransi Telat (menit)</span>
                                <input type="number" name="late_tolerance_minutes" id="ctLateTol" class="form-control tabular-nums" min="0" max="180" value="<?= (int)($hrd_cfg['late_tolerance_minutes'] ?? 15) ?>">
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Denda Telat / Kejadian (Rp)</span>
                                <input type="number" name="late_penalty_amount" id="ctLatePenalty" class="form-control tabular-nums" min="0" step="1000" value="15000">
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Masa Kerahasiaan / NDA (thn)</span>
                                <input type="number" name="nda_years" id="ctNdaYears" class="form-control tabular-nums" min="1" max="10" value="3">
                            </label>
                            <div class="flex items-end pb-2">
                                <label class="inline-flex items-center gap-2 text-xs cursor-pointer">
                                    <input type="checkbox" name="late_cut_meal" id="ctLateCutMeal" value="1" checked>
                                    <span>Potong uang makan bila telat</span>
                                </label>
                            </div>
                        </div>
                        <div class="mt-3">
                            <label class="block">
                                <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Ketentuan Upah Lembur (Pasal 26–32 PP 35/2021)</span>
                                <select name="overtime_eligible" id="ctOvertimeEligible" class="form-control text-xs">
                                    <option value="1">Berhak Upah Lembur (Rumus 1/173 &times; Upah Tetap, maks 4j/hr &amp; 18j/mgg)</option>
                                    <option value="0">Pengecualian Jabatan Manajerial Tertentu (Pasal 27 ayat (3) PP 35/2021)</option>
                                </select>
                            </label>
                        </div>
                        <div id="ctDeductionPreview" class="mt-2 text-[11px] text-muted-foreground"></div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam Kerja</span>
                            <input type="text" name="work_hours" id="ctWorkHours" class="form-control" value="Senin – Jumat pukul 08.00 – 16.00 WIB (istirahat 1 jam) dan Sabtu pukul 08.00 – 13.00 WIB (total 40 jam/minggu)">
                        </label>
                        <div class="pt-4">
                            <div class="flex flex-wrap items-center gap-4 text-sm">
                                <label class="inline-flex items-center gap-2 cursor-pointer">
                                    <input type="checkbox" name="bpjs_kesehatan" id="ctBpjsKes" value="1" checked> BPJS Kesehatan
                                </label>
                                <label class="inline-flex items-center gap-2 cursor-pointer">
                                    <input type="checkbox" name="bpjs_ketenagakerjaan" id="ctBpjsTk" value="1" checked> BPJS Ketenagakerjaan
                                </label>
                            </div>
                            <p class="m-0 mt-1 text-[10.5px] text-muted-foreground">Wajib untuk badan usaha PT. Kesehatan: 4% PT / 1% karyawan; TK: JKK+JKM PT, JHT 3,7%/2%, JP 2%/1%.</p>
                        </div>
                    </div>

                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Uraian Tugas &amp; Tanggung Jawab</span>
                        <textarea name="job_scope" id="ctJobScope" rows="2" class="form-control" placeholder="Instalasi, pemeliharaan jaringan FTTH, penanganan gangguan pelanggan..."></textarea>
                    </label>

                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Klausul Tambahan (opsional)</span>
                        <textarea name="custom_clauses" id="ctCustomClauses" rows="2" class="form-control" placeholder="Aturan khusus alat kerja, kerahasiaan data pelanggan, dll."></textarea>
                    </label>

                    <div class="grid gap-3 sm:grid-cols-4">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Penandatangan Perusahaan</span>
                            <input type="text" name="signer_name" id="ctSignerName" class="form-control" value="<?= htmlspecialchars($hrd_cfg['signer_name'] ?: ($_SESSION['user_name'] ?? '')) ?>">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jabatan Penandatangan</span>
                            <input type="text" name="signer_title" id="ctSignerTitle" class="form-control" value="<?= htmlspecialchars($hrd_cfg['signer_title'] ?: 'Direktur / Pimpinan') ?>">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tempat Tanda Tangan</span>
                            <input type="text" name="signed_place" id="ctSignedPlace" class="form-control" placeholder="Kota">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Tanda Tangan</span>
                            <input type="date" name="signed_date" id="ctSignedDate" class="form-control" value="<?= date('Y-m-d') ?>">
                        </label>
                    </div>

                    <div class="mt-2 flex flex-wrap justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('contractModal').style.display='none'">Batal</button>
                        <button type="submit" name="after_save" value="list" class="ui-btn ui-btn-outline"><i class="fas fa-save"></i> Simpan Saja</button>
                        <button type="submit" name="after_save" value="review" class="ui-btn ui-btn-primary"><i class="fas fa-eye"></i> Simpan &amp; Review Sebelum Cetak</button>
                    </div>
                </form>
            </div>
        </div>

        <script>
        const HRD_JOBDESKS = <?= json_encode($jobdesks, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const HRD_CONTRACTS = <?= json_encode($contracts, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

        function applyJobdeskTemplate(jid) {
            if (!jid) return;
            const jd = HRD_JOBDESKS.find(item => String(item.id) === String(jid));
            if (!jd) return;
            document.getElementById('ctJobTitle').value = jd.job_title || '';
            document.getElementById('ctDept').value = jd.department || '';
            document.getElementById('ctJobScope').value = jd.job_scope || '';
            const sys = String(jd.work_days_system) === '5' ? '5' : '6';
            document.getElementById('ctWorkDaysSys').value = sys;
            onWorkDaysSystemChange();
        }
        function setPkwtDurationMonths(months) {
            const s = document.getElementById('ctStartDate').value;
            if (!s) return;
            const [y, m, d] = s.split('-').map(Number);
            if (!y || !m || !d) return;
            // Start + months - 1 calendar day (e.g., 2027-01-01 + 12 bln -> 2027-12-31)
            const targetMonthIdx = (m - 1) + months;
            const ty = y + Math.floor(targetMonthIdx / 12);
            const tm = targetMonthIdx % 12;
            const lastDay = new Date(ty, tm + 1, 0).getDate();
            const td = Math.min(d, lastDay);
            const end = new Date(ty, tm, td - 1);
            const fmt = n => String(n).padStart(2, '0');
            document.getElementById('ctEndDate').value = end.getFullYear() + '-' + fmt(end.getMonth() + 1) + '-' + fmt(end.getDate());
            updatePkwtCalc();
        }
        function onWorkDaysSystemChange() {
            const sys = document.getElementById('ctWorkDaysSys').value;
            const wh = document.getElementById('ctWorkHours');
            const woff = document.getElementById('ctWeeklyOff');
            if (sys === '5') {
                if (wh) wh.value = 'Senin – Jumat pukul 08.00 – 17.00 WIB (istirahat 1 jam, total 40 jam/minggu)';
                if (woff) woff.value = '2';
            } else {
                if (wh) wh.value = 'Senin – Jumat pukul 08.00 – 16.00 WIB (istirahat 1 jam) dan Sabtu pukul 08.00 – 13.00 WIB (total 40 jam/minggu)';
                if (woff) woff.value = '1';
            }
            updatePkwtCalc();
        }
        function autoFillEmployeeFromUser() {
            const sel = document.getElementById('ctUserId');
            const opt = sel && sel.options[sel.selectedIndex];
            const nameIn = document.getElementById('ctEmpName');
            if (opt && opt.dataset.name && nameIn && !nameIn.value.trim()) {
                nameIn.value = opt.dataset.name;
            }
        }
        function toggleContractTypeFields() {
            const type = document.getElementById('ctType').value;
            const basisWrap = document.getElementById('ctPkwtBasisWrap');
            const projWrap = document.getElementById('ctProjectNameWrap');
            const basis = document.getElementById('ctPkwtBasis').value;
            const endWrap = document.getElementById('ctEndDateWrap');
            const endIn = document.getElementById('ctEndDate');
            const probWrap = document.getElementById('ctProbationWrap');
            const calcBox = document.getElementById('ctCalcBox');
            const banner = document.getElementById('ctLawBanner');
            if (type === 'PKWT') {
                if (basisWrap) basisWrap.style.display = 'block';
                if (projWrap) projWrap.style.display = (basis === 'project') ? 'block' : 'none';
                endWrap.style.display = 'block';
                endIn.required = true;
                probWrap.style.display = 'none';
                calcBox.style.display = 'flex';
                banner.innerHTML = '<strong>Aturan PKWT (PP 35/2021 &amp; PP 36/2021):</strong> Maksimal total durasi 5 tahun (60 bulan), <u>tidak boleh</u> mensyaratkan masa percobaan (Pasal 12), wajib uang kompensasi saat berakhir (Pasal 15–17), dan batas total potongan upah maksimal 50% (Pasal 65 PP 36/2021).';
            } else {
                if (basisWrap) basisWrap.style.display = 'none';
                if (projWrap) projWrap.style.display = 'none';
                endWrap.style.display = 'none';
                endIn.required = false;
                probWrap.style.display = 'block';
                calcBox.style.display = 'none';
                banner.innerHTML = '<strong>Aturan PKWTT (UU 13/2003, UU 6/2023 &amp; PP 36/2021):</strong> Karyawan tetap tanpa batas tanggal akhir; dapat mensyaratkan masa percobaan maksimal 3 bulan (Pasal 60) dan batas total potongan upah maksimal 50% (Pasal 65 PP 36/2021).';
            }
            updatePkwtCalc();
        }
        function updatePkwtCalc() {
            const type = document.getElementById('ctType').value;
            const out = document.getElementById('ctEstComp');
            const base = parseFloat(document.getElementById('ctBaseSalary').value) || 0;
            const allow = parseFloat(document.getElementById('ctAllowances').value) || 0;
            const sys = document.getElementById('ctWorkDaysSys') ? document.getElementById('ctWorkDaysSys').value : '6';
            const div = (sys === '5') ? 21 : 25;
            const dedEl = document.getElementById('ctDeductionPreview');
            if (dedEl) {
                const perDay = base > 0 ? Math.round(base / div) : 0;
                const maxDed = Math.round((base + allow) * 0.5);
                dedEl.innerHTML = 'Potongan mangkir (No Work No Pay): <strong>Gaji Pokok &divide; ' + div + ' = Rp ' + new Intl.NumberFormat('id-ID').format(perDay) + '/hari</strong> + hangus tunjangan harian. Batas total potongan (Pasal 65 PP 36/2021): <strong>maks. 50% (Rp ' + new Intl.NumberFormat('id-ID').format(maxDed) + '/bln)</strong>.';
            }
            if (!out || type !== 'PKWT') return;
            const s = document.getElementById('ctStartDate').value;
            const e = document.getElementById('ctEndDate').value;
            if (!s || !e || e <= s) { out.textContent = 'Rp 0'; return; }
            const [sy, sm, sdDay] = s.split('-').map(Number);
            const [ey, em, edDay] = e.split('-').map(Number);
            // Inclusive end date (+1 day) so 2027-01-01..2027-12-31 = exact 12 months
            const edInc = new Date(ey, em - 1, edDay + 1);
            let months = (edInc.getFullYear() - sy) * 12 + (edInc.getMonth() - (sm - 1));
            let remDays = edInc.getDate() - sdDay;
            if (remDays < 0) {
                months -= 1;
                const prevLast = new Date(edInc.getFullYear(), edInc.getMonth(), 0).getDate();
                remDays += prevLast;
            }
            if (!(months > 0 && remDays <= 1) && remDays > 0) months += 1;
            months = Math.max(1, Math.min(60, months));
            const est = Math.round((months / 12) * (base + allow));
            out.textContent = 'Rp ' + new Intl.NumberFormat('id-ID').format(est) + ' (' + months + ' bln)';
        }
        function addWageItemRow(label, amount) {
            const box = document.getElementById('ctWageItemsList');
            if (!box) return;
            const row = document.createElement('div');
            row.className = 'grid grid-cols-[minmax(0,1fr)_140px_36px] items-center gap-2';
            row.innerHTML =
                '<input type="text" name="wage_item_label[]" class="form-control text-sm" placeholder="Contoh: Tunjangan Makan / Transport">' +
                '<input type="number" name="wage_item_amount[]" class="form-control text-sm tabular-nums" min="0" step="any" placeholder="Rp" oninput="syncWageItemsTotal()">' +
                '<button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-danger" onclick="this.parentElement.remove(); syncWageItemsTotal();" title="Hapus">&times;</button>';
            row.querySelector('input[name="wage_item_label[]"]').value = label || '';
            row.querySelector('input[name="wage_item_amount[]"]').value = (amount !== undefined && amount !== null && amount !== '') ? amount : '';
            box.appendChild(row);
        }
        function syncWageItemsTotal() {
            const rows = document.querySelectorAll('#ctWageItemsList > div');
            if (!rows.length) { updatePkwtCalc(); return; }
            let sum = 0;
            const labels = [];
            rows.forEach(function (r) {
                const lbl = (r.querySelector('input[name="wage_item_label[]"]').value || '').trim();
                const amt = parseFloat(r.querySelector('input[name="wage_item_amount[]"]').value) || 0;
                if (lbl !== '' && amt > 0) {
                    sum += amt;
                    labels.push(lbl);
                }
            });
            if (sum > 0) {
                document.getElementById('ctAllowances').value = Math.round(sum);
                if (labels.length) document.getElementById('ctAllowanceDetail').value = labels.join(', ');
            }
            updatePkwtCalc();
        }
        function openContractModal(data) {
            const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v ?? ''; };
            const wageBox = document.getElementById('ctWageItemsList');
            if (wageBox) wageBox.innerHTML = '';
            if (data) {
                document.getElementById('contractModalTitle').textContent = 'Edit Kontrak ' + (data.contract_number || '');
                set('ctId', data.id || 0);
                set('ctType', data.contract_type || 'PKWT');
                set('ctPkwtBasis', data.pkwt_basis || 'duration');
                set('ctProjectName', data.pkwt_project_name || '');
                set('ctBusinessField', data.business_field || 'Penyelenggara Jasa Akses Internet (ISP) & Jaringan Telekomunikasi');
                set('ctJobdeskId', data.jobdesk_id || '');
                set('ctNumber', data.contract_number || '');
                set('ctStatus', data.status || 'Aktif');
                set('ctUserId', data.user_id || '');
                set('ctEmpName', data.employee_name || '');
                set('ctEmpNik', data.employee_nik || '');
                set('ctBirthPlace', data.employee_birth_place || '');
                set('ctBirthDate', data.employee_birth_date || '');
                set('ctGender', data.employee_gender || 'Laki-laki');
                set('ctPhone', data.employee_phone || '');
                set('ctAddress', data.employee_address || '');
                set('ctJobTitle', data.job_title || '');
                set('ctDept', data.department || '');
                set('ctLocation', data.work_location || '');
                set('ctStartDate', data.start_date || '<?= date('Y-m-d') ?>');
                set('ctEndDate', data.end_date || '');
                set('ctProbation', data.probation_months ?? 0);
                set('ctBaseSalary', data.base_salary ?? 0);
                set('ctAllowances', data.allowances ?? 0);
                set('ctAllowanceDetail', data.allowance_detail || '');
                set('ctMealDaily', data.meal_allowance_daily ?? 0);
                set('ctTransportDaily', data.transport_allowance_daily ?? 0);
                set('ctPayDay', data.pay_day || 25);
                set('ctWorkDaysSys', String(data.work_days_system || 6) === '5' ? '5' : '6');
                set('ctLateTol', data.late_tolerance_minutes ?? <?= (int)($hrd_cfg['late_tolerance_minutes'] ?? 15) ?>);
                set('ctLatePenalty', data.late_penalty_amount ?? 15000);
                set('ctNdaYears', data.nda_years ?? 3);
                set('ctOvertimeEligible', String(data.overtime_eligible ?? 1) === '0' ? '0' : '1');
                document.getElementById('ctLateCutMeal').checked = parseInt(data.late_cut_meal ?? 1, 10) !== 0;
                set('ctWeeklyOff', data.weekly_off_days ?? <?= (int)($hrd_cfg['default_weekly_off'] ?? 1) ?>);
                set('ctAnnualLeave', data.annual_leave_days ?? <?= (int)($hrd_cfg['default_annual_leave'] ?? 12) ?>);
                try {
                    const items = data.wage_items_json ? JSON.parse(data.wage_items_json) : [];
                    if (Array.isArray(items)) items.forEach(it => addWageItemRow(it.label || '', it.amount || ''));
                } catch (e) {}
                set('ctWorkHours', data.work_hours || '');
                document.getElementById('ctBpjsKes').checked = !!parseInt(data.bpjs_kesehatan ?? 1, 10);
                document.getElementById('ctBpjsTk').checked = !!parseInt(data.bpjs_ketenagakerjaan ?? 1, 10);
                set('ctJobScope', data.job_scope || '');
                set('ctCustomClauses', data.custom_clauses || '');
                set('ctSignerName', data.signer_name || '');
                set('ctSignerTitle', data.signer_title || '');
                set('ctSignedPlace', data.signed_place || '');
                set('ctSignedDate', data.signed_date || data.start_date || '<?= date('Y-m-d') ?>');
            } else {
                document.getElementById('contractModalTitle').textContent = 'Buat Kontrak Kerja PKWT / PKWTT';
                set('ctId', 0);
                set('ctType', 'PKWT');
                set('ctPkwtBasis', 'duration');
                set('ctProjectName', '');
                set('ctBusinessField', 'Penyelenggara Jasa Akses Internet (ISP) & Jaringan Telekomunikasi');
                set('ctJobdeskId', '');
                set('ctNumber', '');
                set('ctStatus', 'Aktif');
                set('ctUserId', '');
                set('ctEmpName', '');
                set('ctEmpNik', '');
                set('ctBirthPlace', '');
                set('ctBirthDate', '');
                set('ctGender', 'Laki-laki');
                set('ctPhone', '');
                set('ctAddress', '');
                set('ctJobTitle', '');
                set('ctDept', 'Operasional Lapangan');
                set('ctLocation', <?= json_encode($site_co) ?>);
                set('ctStartDate', '<?= date('Y-m-d') ?>');
                set('ctEndDate', '<?= date('Y-m-d', strtotime('+1 year -1 day')) ?>');
                set('ctProbation', 3);
                set('ctBaseSalary', 0);
                set('ctAllowances', 0);
                set('ctAllowanceDetail', '');
                set('ctMealDaily', 0);
                set('ctTransportDaily', 0);
                set('ctPayDay', 25);
                set('ctWorkDaysSys', '6');
                set('ctLateTol', <?= (int)($hrd_cfg['late_tolerance_minutes'] ?? 15) ?>);
                set('ctLatePenalty', 15000);
                set('ctNdaYears', 3);
                set('ctOvertimeEligible', '1');
                document.getElementById('ctLateCutMeal').checked = true;
                set('ctWeeklyOff', <?= (int)($hrd_cfg['default_weekly_off'] ?? 1) ?>);
                set('ctAnnualLeave', <?= (int)($hrd_cfg['default_annual_leave'] ?? 12) ?>);
                set('ctWorkHours', 'Senin – Jumat pukul 08.00 – 16.00 WIB (istirahat 1 jam) dan Sabtu pukul 08.00 – 13.00 WIB (total 40 jam/minggu)');
                document.getElementById('ctBpjsKes').checked = true;
                document.getElementById('ctBpjsTk').checked = true;
                set('ctJobScope', '');
                set('ctCustomClauses', '');
                set('ctSignerName', <?= json_encode($hrd_cfg['signer_name'] ?: ($_SESSION['user_name'] ?? '')) ?>);
                set('ctSignerTitle', <?= json_encode($hrd_cfg['signer_title'] ?: 'Direktur / Pimpinan') ?>);
                set('ctSignedPlace', '');
                set('ctSignedDate', '<?= date('Y-m-d') ?>');
            }
            toggleContractTypeFields();
            document.getElementById('contractModal').style.display = 'flex';
        }
        (function () {
            const editId = <?= (int)$auto_edit_id ?>;
            const jobdeskId = <?= (int)$auto_jobdesk_id ?>;
            const empId = <?= (int)$auto_emp_id ?>;
            const empRows = <?= json_encode($contract_emp_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
            if (editId > 0) {
                const found = HRD_CONTRACTS.find(c => parseInt(c.id, 10) === editId);
                if (found) openContractModal(found);
            } else if (empId > 0) {
                const emp = empRows.find(e => parseInt(e.id, 10) === empId);
                if (emp) {
                    openContractModal(null);
                    const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v ?? ''; };
                    set('ctUserId', emp.user_id || '');
                    set('ctEmpName', emp.full_name || '');
                    set('ctEmpNik', emp.nik || '');
                    set('ctBirthPlace', emp.birth_place || '');
                    set('ctBirthDate', emp.birth_date || '');
                    set('ctGender', emp.gender || 'Laki-laki');
                    set('ctPhone', emp.phone || '');
                    set('ctAddress', emp.address || '');
                    set('ctJobTitle', emp.job_title || '');
                    set('ctDept', emp.department || '');
                    set('ctLocation', emp.work_location || <?= json_encode($site_co) ?>);
                    set('ctBaseSalary', emp.base_salary ?? 0);
                    set('ctAllowances', emp.fixed_allowances ?? 0);
                    set('ctAllowanceDetail', emp.allowance_detail || '');
                    set('ctMealDaily', emp.meal_allowance_daily ?? 0);
                    set('ctTransportDaily', emp.transport_allowance_daily ?? 0);
                    set('ctPayDay', emp.pay_day || 25);
                    set('ctWorkDaysSys', String(emp.work_days_system || 6) === '5' ? '5' : '6');
                    onWorkDaysSystemChange();
                }
            } else if (jobdeskId > 0) {
                openContractModal(null);
                document.getElementById('ctJobdeskId').value = String(jobdeskId);
                applyJobdeskTemplate(jobdeskId);
            }
        })();
        </script>

    <?php elseif ($tab === 'jobdesks'): ?>
        <?php $jobdesks = hrd_jobdesks_list($db, $tenant_id); ?>
        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Master Jobdesk Kontrak Kerja</h3>
                    <p class="m-0 text-xs text-muted-foreground">Template uraian tugas untuk Finance, Kolektor, Teknisi, NOC, Maintenance Infrastruktur, CS, atau posisi lain. Dipilih 1-klik saat membuat kontrak.</p>
                </div>
                <button type="button" onclick="openJobdeskModal(null)" class="ui-btn ui-btn-primary">
                    <i class="fas fa-plus"></i> Tambah Jobdesk
                </button>
            </div>

            <div class="grid gap-4 p-4 sm:p-5 md:grid-cols-2">
                <?php foreach ($jobdesks as $jd):
                    $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)$jd['job_scope']))));
                ?>
                <div class="flex flex-col justify-between rounded-lg border border-solid border-border bg-card p-4">
                    <div>
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <div class="text-sm font-bold text-foreground"><?= htmlspecialchars($jd['name']) ?></div>
                                <div class="mt-0.5 text-xs text-muted-foreground">
                                    Jabatan: <strong class="text-foreground"><?= htmlspecialchars($jd['job_title']) ?></strong>
                                    <?= !empty($jd['department']) ? ' · ' . htmlspecialchars($jd['department']) : '' ?>
                                </div>
                            </div>
                            <span class="ui-badge ui-badge-muted"><?= (int)$jd['work_days_system'] === 5 ? '5 hari kerja (÷21)' : '6 hari kerja (÷25)' ?></span>
                        </div>
                        <ul class="m-0 mt-3 space-y-1 pl-4 text-xs text-muted-foreground">
                            <?php foreach ($lines as $ln): ?>
                                <li><?= htmlspecialchars($ln) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <div class="mt-4 flex flex-wrap justify-end gap-1.5 border-t border-solid border-border pt-3">
                        <a href="index.php?page=admin_hrd&tab=contracts&jobdesk_id=<?= (int)$jd['id'] ?>" class="ui-btn ui-btn-sm ui-btn-primary"><i class="fas fa-file-signature"></i> Pakai di Kontrak</a>
                        <button type="button" onclick='openJobdeskModal(<?= json_encode($jd, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline"><i class="fas fa-edit"></i> Edit</button>
                        <?php if ($is_super_hrd): ?>
                            <form action="index.php?page=admin_hrd&tab=jobdesks&action=delete_jobdesk" method="POST" onsubmit="return confirm('Hapus template jobdesk ini?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$jd['id'] ?>">
                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Jobdesk Create / Edit Modal -->
        <div id="jobdeskModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card max-h-[90vh] w-full max-w-xl overflow-y-auto p-5 sm:p-6">
                <div class="mb-4 flex items-start justify-between gap-3">
                    <h3 id="jdModalTitle" class="m-0 text-lg font-bold">Tambah Template Jobdesk Kontrak</h3>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('jobdeskModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=jobdesks&action=save_jobdesk" method="POST" class="grid gap-3.5">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="jdId" value="0">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Template *</span>
                        <input type="text" name="name" id="jdName" class="form-control" required placeholder="Contoh: Maintenance Infrastruktur Jaringan">
                    </label>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Jabatan Default *</span>
                            <input type="text" name="job_title" id="jdJobTitle" class="form-control" required placeholder="Contoh: Teknisi Maintenance">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Divisi / Departemen</span>
                            <input type="text" name="department" id="jdDept" class="form-control" placeholder="Contoh: Infrastruktur & OSP">
                        </label>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Sistem Hari Kerja Default</span>
                            <select name="work_days_system" id="jdWorkDays" class="form-control">
                                <option value="6">6 hari kerja (Senin–Sabtu, ÷ 25)</option>
                                <option value="5">5 hari kerja (Senin–Jumat, ÷ 21)</option>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Urutan Tampil</span>
                            <input type="number" name="sort_order" id="jdSort" class="form-control tabular-nums" min="0" value="10">
                        </label>
                    </div>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Uraian Tugas / Job Description * (1 poin per baris)</span>
                        <textarea name="job_scope" id="jdScope" rows="6" class="form-control" required placeholder="Tulis satu poin tugas utama per baris..."></textarea>
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('jobdeskModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Simpan Template</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
        function openJobdeskModal(jd) {
            const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v ?? ''; };
            if (jd) {
                document.getElementById('jdModalTitle').textContent = 'Edit Template Jobdesk';
                set('jdId', jd.id || 0);
                set('jdName', jd.name || '');
                set('jdJobTitle', jd.job_title || '');
                set('jdDept', jd.department || '');
                set('jdWorkDays', String(jd.work_days_system || 6) === '5' ? '5' : '6');
                set('jdSort', jd.sort_order ?? 10);
                set('jdScope', jd.job_scope || '');
            } else {
                document.getElementById('jdModalTitle').textContent = 'Tambah Template Jobdesk Kontrak';
                set('jdId', 0);
                set('jdName', '');
                set('jdJobTitle', '');
                set('jdDept', '');
                set('jdWorkDays', '6');
                set('jdSort', 10);
                set('jdScope', '');
            }
            document.getElementById('jobdeskModal').style.display = 'flex';
        }
        </script>

    <?php elseif ($tab === 'reimbursements'): ?>
        <?php
            $r_status = trim((string)($_GET['status'] ?? ''));
            $r_uid = intval($_GET['user_id'] ?? 0);
            $month_like = date('Y-m') . '%';

            $st_rkpi = $db->prepare("
                SELECT
                    SUM(CASE WHEN status = 'Menunggu' THEN 1 ELSE 0 END) AS wait_n,
                    COALESCE(SUM(CASE WHEN status = 'Menunggu' THEN amount ELSE 0 END), 0) AS wait_amt,
                    SUM(CASE WHEN status = 'Disetujui' THEN 1 ELSE 0 END) AS app_n,
                    COALESCE(SUM(CASE WHEN status = 'Disetujui' THEN amount ELSE 0 END), 0) AS app_amt,
                    SUM(CASE WHEN status = 'Dibayar' AND paid_at LIKE ? THEN 1 ELSE 0 END) AS paid_n,
                    COALESCE(SUM(CASE WHEN status = 'Dibayar' AND paid_at LIKE ? THEN amount ELSE 0 END), 0) AS paid_amt,
                    SUM(CASE WHEN status = 'Ditolak' THEN 1 ELSE 0 END) AS rej_n
                FROM hrd_reimbursements
                WHERE tenant_id = ?
            ");
            $st_rkpi->execute([$month_like, $month_like, $tenant_id]);
            $rkpi = $st_rkpi->fetch(PDO::FETCH_ASSOC) ?: [];

            $sql_r = "
                SELECT r.*, u.name AS emp_name, u.role AS emp_role,
                       u_rev.name AS reviewer_name, u_pay.name AS payer_name, ca.name AS account_name
                FROM hrd_reimbursements r
                JOIN users u ON u.id = r.user_id
                LEFT JOIN users u_rev ON u_rev.id = r.reviewed_by
                LEFT JOIN users u_pay ON u_pay.id = r.paid_by
                LEFT JOIN cash_accounts ca ON ca.id = r.payment_account_id
                WHERE r.tenant_id = ?
            ";
            $r_params = [$tenant_id];
            if (in_array($r_status, ['Menunggu', 'Disetujui', 'Dibayar', 'Ditolak'], true)) {
                $sql_r .= " AND r.status = ?";
                $r_params[] = $r_status;
            }
            if ($r_uid > 0) {
                $sql_r .= " AND r.user_id = ?";
                $r_params[] = $r_uid;
            }
            $sql_r .= " ORDER BY CASE r.status WHEN 'Menunggu' THEN 0 WHEN 'Disetujui' THEN 1 WHEN 'Dibayar' THEN 2 ELSE 3 END, r.created_at DESC, r.id DESC LIMIT 200";
            $st_rl = $db->prepare($sql_r);
            $st_rl->execute($r_params);
            $reimb_rows = $st_rl->fetchAll(PDO::FETCH_ASSOC);

            cash_accounts_ensure($db, $tenant_id);
            $pay_accounts = cash_company_accounts($db, $tenant_id);
        ?>
        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Menunggu Persetujuan</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= (int)($rkpi['wait_n'] ?? 0) ?></div>
                <div class="text-xs text-muted-foreground tabular-nums">Rp <?= number_format((float)($rkpi['wait_amt'] ?? 0), 0, ',', '.') ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Disetujui (Belum Dibayar)</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= (int)($rkpi['app_n'] ?? 0) ?></div>
                <div class="text-xs text-muted-foreground tabular-nums">Rp <?= number_format((float)($rkpi['app_amt'] ?? 0), 0, ',', '.') ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Dibayar Bulan Ini</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal"><?= (int)($rkpi['paid_n'] ?? 0) ?></div>
                <div class="text-xs font-semibold text-signal tabular-nums">Rp <?= number_format((float)($rkpi['paid_amt'] ?? 0), 0, ',', '.') ?></div>
            </div>
            <div class="ui-card p-4">
                <div class="text-xs font-medium text-muted-foreground">Ditolak</div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-danger"><?= (int)($rkpi['rej_n'] ?? 0) ?></div>
            </div>
        </div>

        <form method="GET" class="ui-card mb-5 grid gap-3 p-4 sm:grid-cols-3 lg:items-end">
            <input type="hidden" name="page" value="admin_hrd">
            <input type="hidden" name="tab" value="reimbursements">
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Status</span>
                <select name="status" class="form-control">
                    <option value="">Semua status</option>
                    <?php foreach (['Menunggu', 'Disetujui', 'Dibayar', 'Ditolak'] as $st_o): ?>
                        <option value="<?= $st_o ?>" <?= $r_status === $st_o ? 'selected' : '' ?>><?= $st_o ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Karyawan</span>
                <select name="user_id" class="form-control">
                    <option value="0">Semua karyawan</option>
                    <?php foreach ($employees as $emp): ?>
                        <option value="<?= (int)$emp['id'] ?>" <?= $r_uid === (int)$emp['id'] ? 'selected' : '' ?>><?= htmlspecialchars($emp['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="flex gap-2">
                <button type="submit" class="ui-btn ui-btn-primary">Terapkan</button>
                <a href="index.php?page=admin_hrd&tab=reimbursements" class="ui-btn ui-btn-outline">Reset</a>
            </div>
        </form>

        <section class="ui-card overflow-hidden">
            <div class="flex items-center justify-between border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Daftar Pengajuan Reimbursement</h3>
                <span class="ui-badge ui-badge-muted"><?= count($reimb_rows) ?> pengajuan</span>
            </div>

            <?php if (empty($reimb_rows)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada pengajuan reimbursement.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                                <th class="px-4 py-2.5 sm:px-5">Tanggal &amp; Pemohon</th>
                                <th class="px-3 py-2.5">Kategori &amp; Keterangan</th>
                                <th class="px-3 py-2.5">Struk</th>
                                <th class="px-3 py-2.5 text-right">Nominal</th>
                                <th class="px-3 py-2.5">Status</th>
                                <th class="px-4 py-2.5 text-right sm:px-5">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reimb_rows as $rr): $rm = hrd_reimbursement_status_meta((string)$rr['status']); ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="font-semibold"><?= htmlspecialchars($rr['emp_name']) ?></div>
                                    <div class="text-xs text-muted-foreground tabular-nums"><?= date('d/m/Y', strtotime($rr['expense_date'])) ?> · <?= htmlspecialchars($rr['emp_role']) ?></div>
                                </td>
                                <td class="px-3 py-3 max-w-xs">
                                    <div class="text-xs font-semibold text-primary"><?= htmlspecialchars($rr['category']) ?></div>
                                    <div class="text-sm"><?= htmlspecialchars($rr['description']) ?></div>
                                    <?php if ($rr['status'] === 'Ditolak' && !empty($rr['reject_reason'])): ?>
                                        <div class="mt-1 text-xs text-danger">Alasan: <?= htmlspecialchars($rr['reject_reason']) ?></div>
                                    <?php elseif ($rr['status'] === 'Dibayar'): ?>
                                        <div class="mt-1 text-xs text-signal">
                                            Dibayar <?= !empty($rr['paid_at']) ? date('d/m/Y', strtotime($rr['paid_at'])) : '' ?><?= !empty($rr['account_name']) ? ' · ' . htmlspecialchars($rr['account_name']) : '' ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center gap-1.5">
                                        <?php if (!empty($rr['receipt_path'])): ?>
                                            <img src="<?= htmlspecialchars($rr['receipt_path']) ?>" alt="Struk" onclick="openImagePreview(this.src)" class="h-10 w-10 cursor-pointer rounded object-cover border border-solid border-border" title="Foto struk">
                                        <?php endif; ?>
                                        <?php if (!empty($rr['payment_proof_path'])): ?>
                                            <img src="<?= htmlspecialchars($rr['payment_proof_path']) ?>" alt="Bukti bayar" onclick="openImagePreview(this.src)" class="h-10 w-10 cursor-pointer rounded object-cover border border-solid border-signal" title="Bukti transfer">
                                        <?php endif; ?>
                                        <?php if (empty($rr['receipt_path']) && empty($rr['payment_proof_path'])): ?>
                                            <span class="text-xs text-muted-foreground">—</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-3 py-3 text-right font-bold tabular-nums whitespace-nowrap">Rp <?= number_format((float)$rr['amount'], 0, ',', '.') ?></td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <span class="ui-badge <?= $rm['badge'] ?>"><?= htmlspecialchars($rm['label']) ?></span>
                                </td>
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="flex flex-wrap justify-end gap-1.5">
                                        <?php if ($rr['status'] === 'Menunggu'): ?>
                                            <form action="index.php?page=admin_hrd&tab=reimbursements&action=approve_reimbursement" method="POST">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$rr['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline" title="Setujui pengajuan"><i class="fas fa-check"></i> Setujui</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (in_array($rr['status'], ['Menunggu', 'Disetujui'], true)): ?>
                                            <button type="button" onclick='openPayReimbModal(<?= json_encode(["id" => (int)$rr["id"], "name" => $rr["emp_name"], "amount" => (float)$rr["amount"], "category" => $rr["category"]], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-primary" title="Bayar &amp; catat pengeluaran"><i class="fas fa-money-bill-wave"></i> Bayar</button>
                                            <button type="button" onclick='openRejectReimbModal(<?= json_encode(["id" => (int)$rr["id"], "name" => $rr["emp_name"], "amount" => (float)$rr["amount"]], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Tolak pengajuan"><i class="fas fa-times"></i> Tolak</button>
                                        <?php endif; ?>
                                        <?php if ($is_super_hrd): ?>
                                            <form action="index.php?page=admin_hrd&tab=reimbursements&action=delete_reimbursement" method="POST" onsubmit="return confirm('Hapus pengajuan reimbursement ini?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$rr['id'] ?>">
                                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Pay Reimbursement Modal -->
        <div id="payReimbModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5 sm:p-6">
                <div class="mb-3 flex items-start justify-between">
                    <div>
                        <h3 class="m-0 text-lg font-bold">Bayar Reimbursement</h3>
                        <p id="payReimbInfo" class="m-0 mt-1 text-xs text-muted-foreground"></p>
                    </div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('payReimbModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=reimbursements&action=pay_reimbursement" method="POST" enctype="multipart/form-data" class="grid gap-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="payReimbId" value="0">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Sumber akun kas / bank</span>
                        <select name="account_id" class="form-control">
                            <?php foreach ($pay_accounts as $pa): ?>
                                <option value="<?= (int)$pa['id'] ?>" <?= !empty($pa['is_default']) ? 'selected' : '' ?>><?= htmlspecialchars($pa['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal pembayaran</span>
                        <input type="date" name="paid_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Bukti transfer / bayar (opsional)</span>
                        <input type="file" name="payment_proof" accept="image/*" class="form-control text-sm">
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs cursor-pointer">
                        <input type="checkbox" name="record_expense" value="1" checked>
                        Catat otomatis ke Pengeluaran &amp; potong saldo Kas/Bank
                    </label>
                    <div class="mt-2 flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('payReimbModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Konfirmasi Bayar</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Reject Reimbursement Modal -->
        <div id="rejectReimbModal" class="fixed inset-0 z-[1050] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
            <div class="ui-card w-full max-w-md p-5 sm:p-6">
                <div class="mb-3 flex items-start justify-between">
                    <div>
                        <h3 class="m-0 text-lg font-bold">Tolak Reimbursement</h3>
                        <p id="rejectReimbInfo" class="m-0 mt-1 text-xs text-muted-foreground"></p>
                    </div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('rejectReimbModal').style.display='none'">&times;</button>
                </div>
                <form action="index.php?page=admin_hrd&tab=reimbursements&action=reject_reimbursement" method="POST" class="grid gap-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" id="rejectReimbId" value="0">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Alasan penolakan (tampil ke karyawan) *</span>
                        <textarea name="reject_reason" rows="3" class="form-control" maxlength="500" placeholder="Misal: Foto struk buram / pengeluaran tidak sesuai tugas lapangan" required></textarea>
                    </label>
                    <div class="mt-2 flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('rejectReimbModal').style.display='none'">Batal</button>
                        <button type="submit" class="ui-btn ui-btn-primary">Tolak Pengajuan</button>
                    </div>
                </form>
            </div>
        </div>

        <script>
        function openPayReimbModal(info) {
            document.getElementById('payReimbId').value = info.id;
            document.getElementById('payReimbInfo').textContent = info.name + ' · ' + info.category + ' · Rp ' + new Intl.NumberFormat('id-ID').format(info.amount);
            document.getElementById('payReimbModal').style.display = 'flex';
        }
        function openRejectReimbModal(info) {
            document.getElementById('rejectReimbId').value = info.id;
            document.getElementById('rejectReimbInfo').textContent = info.name + ' · Rp ' + new Intl.NumberFormat('id-ID').format(info.amount);
            document.getElementById('rejectReimbModal').style.display = 'flex';
        }
        </script>

    <?php elseif ($tab === 'settings' && $is_super_hrd): ?>
        <?php $active_days = explode(',', (string)($hrd_cfg['work_days'] ?? '1,2,3,4,5,6')); ?>
        <section class="ui-card max-w-2xl p-5 sm:p-6">
            <h3 class="m-0 mb-1 text-base font-bold">Pengaturan Absensi &amp; Kontrak HRD</h3>
            <p class="m-0 mb-4 text-xs text-muted-foreground">Atur jam kerja, aturan foto wajah &amp; GPS, serta penandatangan default kontrak kerja.</p>

            <form action="index.php?page=admin_hrd&tab=settings&action=save_settings" method="POST" class="grid gap-4">
                <?= csrf_field() ?>
                <div class="grid gap-3 sm:grid-cols-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam Masuk</span>
                        <input type="time" name="work_start" class="form-control" value="<?= htmlspecialchars($hrd_cfg['work_start']) ?>" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam Pulang</span>
                        <input type="time" name="work_end" class="form-control" value="<?= htmlspecialchars($hrd_cfg['work_end']) ?>" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Toleransi Telat (menit)</span>
                        <input type="number" name="late_tolerance_minutes" class="form-control" min="0" max="180" value="<?= (int)$hrd_cfg['late_tolerance_minutes'] ?>">
                    </label>
                </div>

                <div>
                    <span class="mb-1.5 block text-xs font-medium text-muted-foreground">Hari Kerja</span>
                    <div class="flex flex-wrap gap-3 text-sm">
                        <?php foreach ([1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'] as $dnum => $dname): ?>
                            <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                <input type="checkbox" name="work_days[]" value="<?= $dnum ?>" <?= in_array((string)$dnum, $active_days, true) ? 'checked' : '' ?>>
                                <?= $dname ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="grid gap-2 sm:grid-cols-2">
                    <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" name="require_face_photo" value="1" <?= !empty($hrd_cfg['require_face_photo']) ? 'checked' : '' ?>>
                        Wajib foto wajah saat absen masuk/pulang
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" name="require_gps" value="1" <?= !empty($hrd_cfg['require_gps']) ? 'checked' : '' ?>>
                        Wajib GPS aktif saat absen
                    </label>
                    <label class="inline-flex items-start gap-2 text-sm cursor-pointer sm:col-span-2">
                        <input type="checkbox" name="allow_field_attendance" value="1" class="mt-1" <?= !empty($hrd_cfg['allow_field_attendance']) ? 'checked' : '' ?>>
                        <span>Izinkan Absen Tugas Lapangan / Urgent Lokasi User <span class="text-xs text-muted-foreground">(bypass radius kantor dengan wajib foto wajah, GPS, lokasi &amp; verifikasi HRD)</span></span>
                    </label>
                </div>

                <div class="rounded-md border border-solid border-border bg-muted/40 p-4">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <span class="text-xs font-semibold">Geofence Kantor / Titik Kumpul (opsional)</span>
                        <button type="button" onclick="pickOfficeGps()" class="ui-btn ui-btn-sm ui-btn-outline text-xs"><i class="fas fa-crosshairs"></i> Ambil Lokasi Saat Ini</button>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Latitude</span>
                            <input type="text" name="office_lat" id="setOfficeLat" class="form-control font-mono text-xs" value="<?= htmlspecialchars((string)$hrd_cfg['office_lat']) ?>" placeholder="-6.200000">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Longitude</span>
                            <input type="text" name="office_lng" id="setOfficeLng" class="form-control font-mono text-xs" value="<?= htmlspecialchars((string)$hrd_cfg['office_lng']) ?>" placeholder="106.816666">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Radius Maks (meter, 0 = bebas)</span>
                            <input type="number" name="office_radius_m" class="form-control" min="0" max="50000" value="<?= (int)$hrd_cfg['office_radius_m'] ?>">
                        </label>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jatah Libur Default (hari / minggu)</span>
                        <input type="number" name="default_weekly_off" class="form-control" min="0" max="3" value="<?= (int)($hrd_cfg['default_weekly_off'] ?? 1) ?>">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jatah Cuti Default (hari / tahun)</span>
                        <input type="number" name="default_annual_leave" class="form-control" min="0" max="30" value="<?= (int)($hrd_cfg['default_annual_leave'] ?? 12) ?>">
                    </label>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Penandatangan Kontrak</span>
                        <input type="text" name="signer_name" class="form-control" value="<?= htmlspecialchars((string)$hrd_cfg['signer_name']) ?>" placeholder="Nama Direktur / HRD">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jabatan Penandatangan</span>
                        <input type="text" name="signer_title" class="form-control" value="<?= htmlspecialchars((string)$hrd_cfg['signer_title']) ?>">
                    </label>
                </div>

                <div class="flex justify-end">
                    <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Simpan Pengaturan</button>
                </div>
            </form>
        </section>

        <script>
        function pickOfficeGps() {
            if (!navigator.geolocation) { alert('Browser tidak mendukung GPS.'); return; }
            navigator.geolocation.getCurrentPosition(
                function (pos) {
                    document.getElementById('setOfficeLat').value = pos.coords.latitude.toFixed(6);
                    document.getElementById('setOfficeLng').value = pos.coords.longitude.toFixed(6);
                },
                function () { alert('Gagal mengambil koordinat GPS. Pastikan izin lokasi diaktifkan.'); },
                { enableHighAccuracy: true, timeout: 10000 }
            );
        }
        </script>
    <?php endif; ?>
</div>
