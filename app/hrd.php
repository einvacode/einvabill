<?php
/**
 * HRD Module Helpers:
 * - Attendance settings, GPS distance calculation, base64 face-photo storage
 * - PKWT / PKWTT contract validation (UU 13/2003, UU Cipta Kerja 6/2023, PP 35/2021)
 * - Contract numbering, Indonesian date & terbilang formatting
 * - Reimbursement categories, status badges, and pending counters
 */

/** Return default HRD settings merged with tenant row from `hrd_settings`. */
function hrd_settings_get(PDO $db, int $tenant_id): array {
    $defaults = [
        'tenant_id' => $tenant_id,
        'work_start' => '08:00',
        'work_end' => '17:00',
        'late_tolerance_minutes' => 15,
        'require_face_photo' => 1,
        'require_gps' => 0,
        'office_lat' => '',
        'office_lng' => '',
        'office_radius_m' => 0,
        'work_days' => '1,2,3,4,5,6',
        'signer_name' => '',
        'signer_title' => 'Direktur / Pimpinan',
        'default_weekly_off' => 1,
        'default_annual_leave' => 12,
        'allow_field_attendance' => 1,
    ];
    try {
        $st = $db->prepare("SELECT * FROM hrd_settings WHERE tenant_id = ? LIMIT 1");
        $st->execute([$tenant_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return array_merge($defaults, $row);
        }
    } catch (Exception $e) {}
    return $defaults;
}

/** Validate and persist HRD settings for a tenant; returns '' on success or an error message. */
function hrd_settings_save(PDO $db, int $tenant_id, array $post): string {
    $work_start = trim((string)($post['work_start'] ?? '08:00'));
    $work_end = trim((string)($post['work_end'] ?? '17:00'));
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $work_start)) {
        return 'Format jam masuk tidak valid (gunakan HH:MM).';
    }
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $work_end)) {
        return 'Format jam pulang tidak valid (gunakan HH:MM).';
    }

    $tolerance = max(0, min(180, intval($post['late_tolerance_minutes'] ?? 15)));
    $require_face = !empty($post['require_face_photo']) ? 1 : 0;
    $require_gps = !empty($post['require_gps']) ? 1 : 0;
    $office_lat = trim((string)($post['office_lat'] ?? ''));
    $office_lng = trim((string)($post['office_lng'] ?? ''));
    $office_radius = max(0, min(50000, intval($post['office_radius_m'] ?? 0)));

    if ($office_lat !== '' || $office_lng !== '') {
        if (!is_numeric($office_lat) || !is_numeric($office_lng)
            || (float)$office_lat < -90 || (float)$office_lat > 90
            || (float)$office_lng < -180 || (float)$office_lng > 180) {
            return 'Koordinat lokasi kantor tidak valid.';
        }
    }

    $days_arr = $post['work_days'] ?? ['1', '2', '3', '4', '5', '6'];
    if (!is_array($days_arr)) {
        $days_arr = explode(',', (string)$days_arr);
    }
    $valid_days = array_values(array_unique(array_filter(array_map('strval', $days_arr), fn($d) => in_array($d, ['1', '2', '3', '4', '5', '6', '7'], true))));
    sort($valid_days);
    $work_days = $valid_days ? implode(',', $valid_days) : '1,2,3,4,5,6';

    $signer_name = mb_substr(trim((string)($post['signer_name'] ?? '')), 0, 120);
    $signer_title = mb_substr(trim((string)($post['signer_title'] ?? 'Direktur / Pimpinan')), 0, 120) ?: 'Direktur / Pimpinan';
    $default_weekly_off = max(0, min(3, intval($post['default_weekly_off'] ?? 1)));
    $default_annual_leave = max(0, min(30, intval($post['default_annual_leave'] ?? 12)));
    $allow_field_attendance = !empty($post['allow_field_attendance']) ? 1 : 0;
    $now = date('Y-m-d H:i:s');

    try {
        $st = $db->prepare("
            INSERT INTO hrd_settings (
                tenant_id, work_start, work_end, late_tolerance_minutes,
                require_face_photo, require_gps, office_lat, office_lng,
                office_radius_m, work_days, signer_name, signer_title,
                default_weekly_off, default_annual_leave, allow_field_attendance, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(tenant_id) DO UPDATE SET
                work_start = excluded.work_start,
                work_end = excluded.work_end,
                late_tolerance_minutes = excluded.late_tolerance_minutes,
                require_face_photo = excluded.require_face_photo,
                require_gps = excluded.require_gps,
                office_lat = excluded.office_lat,
                office_lng = excluded.office_lng,
                office_radius_m = excluded.office_radius_m,
                work_days = excluded.work_days,
                signer_name = excluded.signer_name,
                signer_title = excluded.signer_title,
                default_weekly_off = excluded.default_weekly_off,
                default_annual_leave = excluded.default_annual_leave,
                allow_field_attendance = excluded.allow_field_attendance,
                updated_at = excluded.updated_at
        ");
        $st->execute([
            $tenant_id, $work_start, $work_end, $tolerance,
            $require_face, $require_gps, $office_lat, $office_lng,
            $office_radius, $work_days, $signer_name, $signer_title,
            $default_weekly_off, $default_annual_leave, $allow_field_attendance, $now,
        ]);
        return '';
    } catch (Exception $e) {
        return 'Gagal menyimpan pengaturan HRD.';
    }
}

/** Calculate great-circle distance in meters between two GPS coordinates. */
function hrd_haversine_meters(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $earth = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) * sin($dLat / 2)
       + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
    $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    return round($earth * $c, 1);
}

/** Validate and save a base64 data-URL image (from webcam/canvas) to disk. */
function hrd_save_base64_photo(string $data_url, string $dir_fs, string $prefix = 'face', int $max_side = 800): array {
    $data_url = trim($data_url);
    if (!preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,(.+)$/is', $data_url, $m)) {
        return ['ok' => false, 'error' => 'Format foto wajah tidak valid.'];
    }
    $b64 = preg_replace('/\s+/', '', $m[2]);
    $raw = base64_decode($b64, true);
    if ($raw === false || $raw === '') {
        return ['ok' => false, 'error' => 'Data foto wajah rusak atau kosong.'];
    }
    if (strlen($raw) > 3 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Ukuran foto wajah maksimal 3 MB.'];
    }
    $info = @getimagesizefromstring($raw);
    if ($info === false) {
        return ['ok' => false, 'error' => 'Isi foto bukan gambar yang valid.'];
    }
    $type_map = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!isset($type_map[$info[2]])) {
        return ['ok' => false, 'error' => 'Format gambar harus JPG, PNG, atau WebP.'];
    }
    $ext = $type_map[$info[2]];

    $dir_fs = rtrim($dir_fs, '/\\');
    if (!is_dir($dir_fs) && !@mkdir($dir_fs, 0755, true)) {
        return ['ok' => false, 'error' => 'Folder penyimpanan foto tidak bisa dibuat.'];
    }
    $prefix = preg_replace('/[^a-z0-9_-]/i', '', $prefix) ?: 'face';
    $filename = $prefix . '_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $fullpath = $dir_fs . '/' . $filename;
    if (@file_put_contents($fullpath, $raw) === false) {
        return ['ok' => false, 'error' => 'Gagal menyimpan file foto wajah.'];
    }
    @chmod($fullpath, 0644);
    if (function_exists('image_downscale')) {
        image_downscale($fullpath, $max_side, 82);
    }
    return ['ok' => true, 'filename' => $filename];
}

/** Safely unlink a relative upload path inside public/uploads/hrd/<subdir>. */
function hrd_unlink_upload(?string $rel_path, string $subdir): void {
    $subdir = trim($subdir, '/');
    if (!$rel_path) return;
    if (preg_match('~^public/uploads/hrd/' . preg_quote($subdir, '~') . '/[A-Za-z0-9_.-]+$~', $rel_path)) {
        @unlink(dirname(__DIR__) . '/' . $rel_path);
    }
}

/** Default categories for technician/employee reimbursement claims. */
function hrd_reimbursement_categories(): array {
    return [
        'BBM / Bensin',
        'Material & Kabel',
        'Perangkat / Sparepart',
        'Makan & Konsumsi Lapangan',
        'Tol & Parkir',
        'Transportasi',
        'Lainnya',
    ];
}

/** Return Monday..Sunday ISO week bounds ['start' => 'YYYY-MM-DD', 'end' => 'YYYY-MM-DD']. */
function hrd_iso_week_bounds(?string $ref_date = null): array {
    try {
        $dt = new DateTimeImmutable($ref_date ?: date('Y-m-d'));
    } catch (Exception $e) {
        $dt = new DateTimeImmutable(date('Y-m-d'));
    }
    $dow = (int)$dt->format('N'); // 1 (Mon) .. 7 (Sun)
    $start = $dt->modify('-' . ($dow - 1) . ' days');
    $end = $start->modify('+6 days');
    return ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
}

/** Parse and normalize wage allowance line items from JSON string or array. */
function hrd_parse_wage_items($json_or_array): array {
    $raw = [];
    if (is_string($json_or_array)) {
        $trim = trim($json_or_array);
        if ($trim !== '') {
            $decoded = json_decode($trim, true);
            if (is_array($decoded)) $raw = $decoded;
        }
    } elseif (is_array($json_or_array)) {
        $raw = $json_or_array;
    }
    $out = [];
    foreach ($raw as $item) {
        if (!is_array($item)) continue;
        $label = mb_substr(trim((string)($item['label'] ?? '')), 0, 100);
        $amount = max(0.0, (float)preg_replace('/[^0-9.]/', '', (string)($item['amount'] ?? 0)));
        if ($label !== '' && $amount > 0) {
            $out[] = ['label' => $label, 'amount' => round($amount, 2)];
        }
    }
    return $out;
}

/** Default legal work-hours label per PP 35/2021 (40 hours/week). */
function hrd_contract_default_work_hours(int $work_days_system): string {
    if ($work_days_system === 5) {
        return 'Senin – Jumat pukul 08.00 – 17.00 WIB (istirahat 1 jam, total 40 jam/minggu)';
    }
    return 'Senin – Jumat pukul 08.00 – 16.00 WIB (istirahat 1 jam) dan Sabtu pukul 08.00 – 13.00 WIB (total 40 jam/minggu)';
}

/** Role-aware asset examples and cash-handling flag for Pasal 6 Ayat 3. */
function hrd_contract_asset_clause_context(string $job_title, string $department = '', string $role_key = ''): array {
    $rk = strtolower(trim($role_key));
    $hay = strtolower(trim($job_title . ' ' . $department));

    if ($rk === 'collector' || preg_match('/kolektor|collector|penagih|tagih/', $hay)) {
        return [
            'profile' => 'collector',
            'cash_handling' => true,
            'examples' => 'uang tunai hasil penagihan, mesin EDC/printer struk portabel, buku kuitansi resmi, tablet/handphone operasional perusahaan, dan inventaris lainnya',
        ];
    }
    if ($rk === 'finance' || preg_match('/finance|keuangan|kasir|akuntan|bendahara/', $hay)) {
        return [
            'profile' => 'finance',
            'cash_handling' => true,
            'examples' => 'uang kas/petty cash perusahaan, komputer/laptop kerja, dokumen/arsip keuangan, token/akses perbankan, dan inventaris kantor lainnya',
        ];
    }
    if ($rk === 'noc' || preg_match('/\bnoc\b|network operation|server|mikrotik|\bolt\b/', $hay)) {
        return [
            'profile' => 'noc',
            'cash_handling' => false,
            'examples' => 'perangkat server/router/OLT, komputer monitoring, akun dan kredensial akses jaringan, serta inventaris teknis lainnya',
        ];
    }
    if ($rk === 'cs' || preg_match('/customer service|\bcs\b|layanan pelanggan|sales|marketing/', $hay)) {
        return [
            'profile' => 'cs',
            'cash_handling' => false,
            'examples' => 'komputer/laptop operasional, handphone/perangkat WhatsApp resmi perusahaan, dokumen pelanggan, dan inventaris kantor lainnya',
        ];
    }
    return [
        'profile' => 'teknisi',
        'cash_handling' => false,
        'examples' => 'fusion splicer, OPM/OTDR, tangga, ONT/CPE, router, kabel/material lapangan, kendaraan operasional, dan inventaris lainnya',
    ];
}

/** Calculate PKWT end-of-contract compensation per Pasal 15-16 PP 35/2021. */
function hrd_contract_calc_compensation(float $base_salary, float $allowances, int $duration_months): float {
    if ($duration_months <= 0) return 0.0;
    return round(($duration_months / 12.0) * max(0.0, $base_salary + $allowances));
}

/**
 * Validate PKWT / PKWTT contract input against Indonesian labor rules
 * (UU No. 13/2003, UU Cipta Kerja No. 6/2023, PP No. 35/2021).
 */
function hrd_contract_validate(array $data): array {
    $type = strtoupper(trim((string)($data['contract_type'] ?? '')));
    if (!in_array($type, ['PKWT', 'PKWTT'], true)) {
        return ['ok' => false, 'error' => 'Jenis kontrak harus PKWT atau PKWTT.', 'clean' => []];
    }

    $employee_name = trim((string)($data['employee_name'] ?? ''));
    $job_title = trim((string)($data['job_title'] ?? ''));
    if ($employee_name === '' || $job_title === '') {
        return ['ok' => false, 'error' => 'Nama pekerja dan jabatan wajib diisi.', 'clean' => []];
    }

    $start_date = trim((string)($data['start_date'] ?? ''));
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $start_date, $sm) || !checkdate((int)$sm[2], (int)$sm[3], (int)$sm[1])) {
        return ['ok' => false, 'error' => 'Tanggal mulai kontrak tidak valid.', 'clean' => []];
    }

    $base_salary = max(0.0, (float)preg_replace('/[^0-9.]/', '', (string)($data['base_salary'] ?? 0)));
    $allowances = max(0.0, (float)preg_replace('/[^0-9.]/', '', (string)($data['allowances'] ?? 0)));
    $allowance_detail = trim((string)($data['allowance_detail'] ?? ''));

    $wage_items = [];
    if (isset($data['wage_item_label']) && is_array($data['wage_item_label'])) {
        $amounts_arr = is_array($data['wage_item_amount'] ?? null) ? $data['wage_item_amount'] : [];
        $combined = [];
        foreach ($data['wage_item_label'] as $idx => $lbl) {
            $combined[] = ['label' => $lbl, 'amount' => $amounts_arr[$idx] ?? 0];
        }
        $wage_items = hrd_parse_wage_items($combined);
    } elseif (!empty($data['wage_items_json'])) {
        $wage_items = hrd_parse_wage_items($data['wage_items_json']);
    }

    if (!empty($wage_items)) {
        $allowances = (float)array_sum(array_column($wage_items, 'amount'));
        if ($allowance_detail === '') {
            $allowance_detail = implode(', ', array_column($wage_items, 'label'));
        }
    }
    $wage_items_json = !empty($wage_items) ? json_encode($wage_items, JSON_UNESCAPED_UNICODE) : null;

    $weekly_off_days = max(0, min(3, intval($data['weekly_off_days'] ?? 1)));
    $annual_leave_days = max(0, min(30, intval($data['annual_leave_days'] ?? 12)));

    $pkwt_basis = (($data['pkwt_basis'] ?? 'duration') === 'project') ? 'project' : 'duration';
    $pkwt_project_name = mb_substr(trim((string)($data['pkwt_project_name'] ?? '')), 0, 200);
    $jobdesk_id = !empty($data['jobdesk_id']) ? max(0, intval($data['jobdesk_id'])) : null;
    $business_field = mb_substr(trim((string)($data['business_field'] ?? '')), 0, 180);
    $work_days_system = (intval($data['work_days_system'] ?? 6) === 5) ? 5 : 6;
    $meal_allowance_daily = max(0.0, (float)preg_replace('/[^0-9.]/', '', (string)($data['meal_allowance_daily'] ?? 0)));
    $transport_allowance_daily = max(0.0, (float)preg_replace('/[^0-9.]/', '', (string)($data['transport_allowance_daily'] ?? 0)));
    $pay_day = max(1, min(31, intval($data['pay_day'] ?? 25)));
    $late_tolerance_minutes = max(0, min(180, intval($data['late_tolerance_minutes'] ?? 15)));
    $late_penalty_amount = max(0.0, (float)preg_replace('/[^0-9.]/', '', (string)($data['late_penalty_amount'] ?? 15000)));
    $late_cut_meal = isset($data['late_cut_meal']) ? (!empty($data['late_cut_meal']) ? 1 : 0) : 1;
    $nda_years = max(1, min(10, intval($data['nda_years'] ?? 3)));

    $start_dt = new DateTimeImmutable($start_date);
    $end_date = null;
    $duration_months = 0;
    $probation_months = max(0, intval($data['probation_months'] ?? 0));

    if ($type === 'PKWT') {
        $raw_end = trim((string)($data['end_date'] ?? ''));
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw_end, $em) || !checkdate((int)$em[2], (int)$em[3], (int)$em[1])) {
            return ['ok' => false, 'error' => 'Tanggal berakhir wajib diisi dan valid untuk kontrak PKWT.', 'clean' => []];
        }
        $end_dt = new DateTimeImmutable($raw_end);
        if ($end_dt <= $start_dt) {
            return ['ok' => false, 'error' => 'Tanggal berakhir PKWT harus lebih besar dari tanggal mulai.', 'clean' => []];
        }
        $max_end_dt = $start_dt->modify('+5 years');
        if ($end_dt > $max_end_dt) {
            return ['ok' => false, 'error' => 'Durasi PKWT beserta perpanjangan tidak boleh melebihi 5 tahun (60 bulan) sesuai Pasal 8 PP No. 35/2021.', 'clean' => []];
        }
        $end_inclusive = $end_dt->modify('+1 day');
        $diff = $start_dt->diff($end_inclusive);
        $base_months = ($diff->y * 12) + $diff->m;
        $duration_months = ($base_months > 0 && $diff->d <= 1) ? $base_months : ($base_months + ($diff->d > 0 ? 1 : 0));
        $duration_months = max(1, min(60, $duration_months));
        $end_date = $raw_end;
        // Pasal 12 PP 35/2021: PKWT cannot impose a probationary period.
        $probation_months = 0;
    } else {
        // PKWTT: Pasal 60 UU 13/2003 caps probation at 3 months.
        if ($probation_months > 3) {
            return ['ok' => false, 'error' => 'Masa percobaan PKWTT maksimal 3 bulan sesuai Pasal 60 UU No. 13/2003.', 'clean' => []];
        }
        $end_date = null;
        $duration_months = 0;
    }

    $signed_date = trim((string)($data['signed_date'] ?? ''));
    if ($signed_date === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $signed_date, $sgm) || !checkdate((int)$sgm[2], (int)$sgm[3], (int)$sgm[1])) {
        $signed_date = $start_date;
    }

    $birth_date = trim((string)($data['employee_birth_date'] ?? ''));
    if ($birth_date !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birth_date, $bm) || !checkdate((int)$bm[2], (int)$bm[3], (int)$bm[1]))) {
        return ['ok' => false, 'error' => 'Tanggal lahir pekerja tidak valid.', 'clean' => []];
    }

    $status = trim((string)($data['status'] ?? 'Aktif'));
    if (!in_array($status, ['Aktif', 'Berakhir', 'Dibatalkan'], true)) {
        $status = 'Aktif';
    }

    $gender = trim((string)($data['employee_gender'] ?? 'Laki-laki'));
    if (!in_array($gender, ['Laki-laki', 'Perempuan'], true)) {
        $gender = 'Laki-laki';
    }

    $est_comp = $type === 'PKWT' ? hrd_contract_calc_compensation($base_salary, $allowances, $duration_months) : 0.0;
    $comp_note = trim((string)($data['pkwt_compensation_note'] ?? ''));
    if ($type === 'PKWT' && $comp_note === '') {
        $comp_note = 'Sesuai Pasal 15 & 16 PP No. 35/2021, pekerja berhak atas uang kompensasi sebesar (masa kerja / 12) x 1 bulan upah (estimasi Rp ' . number_format($est_comp, 0, ',', '.') . ') pada saat berakhirnya jangka waktu PKWT.';
    }

    return [
        'ok' => true,
        'error' => '',
        'clean' => [
            'user_id' => !empty($data['user_id']) ? intval($data['user_id']) : null,
            'contract_number' => trim((string)($data['contract_number'] ?? '')),
            'contract_type' => $type,
            'employee_name' => $employee_name,
            'employee_nik' => mb_substr(trim((string)($data['employee_nik'] ?? '')), 0, 32),
            'employee_birth_place' => mb_substr(trim((string)($data['employee_birth_place'] ?? '')), 0, 80),
            'employee_birth_date' => $birth_date ?: null,
            'employee_gender' => $gender,
            'employee_address' => trim((string)($data['employee_address'] ?? '')),
            'employee_phone' => mb_substr(trim((string)($data['employee_phone'] ?? '')), 0, 40),
            'job_title' => $job_title,
            'department' => mb_substr(trim((string)($data['department'] ?? '')), 0, 80),
            'work_location' => mb_substr(trim((string)($data['work_location'] ?? '')), 0, 150),
            'start_date' => $start_date,
            'end_date' => $end_date,
            'duration_months' => $duration_months,
            'probation_months' => $probation_months,
            'base_salary' => $base_salary,
            'allowances' => $allowances,
            'allowance_detail' => $allowance_detail,
            'wage_items_json' => $wage_items_json,
            'weekly_off_days' => $weekly_off_days,
            'annual_leave_days' => $annual_leave_days,
            'pkwt_basis' => $pkwt_basis,
            'pkwt_project_name' => $pkwt_project_name,
            'jobdesk_id' => $jobdesk_id ?: null,
            'business_field' => $business_field,
            'work_days_system' => $work_days_system,
            'meal_allowance_daily' => $meal_allowance_daily,
            'transport_allowance_daily' => $transport_allowance_daily,
            'pay_day' => $pay_day,
            'late_tolerance_minutes' => $late_tolerance_minutes,
            'late_penalty_amount' => $late_penalty_amount,
            'late_cut_meal' => $late_cut_meal,
            'nda_years' => $nda_years,
            'overtime_eligible' => isset($data['overtime_eligible']) ? (!empty($data['overtime_eligible']) ? 1 : 0) : 1,
            'work_hours' => trim((string)($data['work_hours'] ?? '')) ?: hrd_contract_default_work_hours($work_days_system),
            'job_scope' => trim((string)($data['job_scope'] ?? '')),
            'bpjs_kesehatan' => !empty($data['bpjs_kesehatan']) ? 1 : 0,
            'bpjs_ketenagakerjaan' => !empty($data['bpjs_ketenagakerjaan']) ? 1 : 0,
            'pkwt_compensation_note' => $comp_note,
            'custom_clauses' => trim((string)($data['custom_clauses'] ?? '')),
            'signer_name' => trim((string)($data['signer_name'] ?? '')),
            'signer_title' => trim((string)($data['signer_title'] ?? '')) ?: 'Direktur / Pimpinan',
            'signed_place' => trim((string)($data['signed_place'] ?? '')),
            'signed_date' => $signed_date,
            'status' => $status,
            'estimated_compensation' => $est_comp,
        ],
    ];
}

/** Generate sequential contract number, e.g. 001/PKWT/HRD/XII/2026. */
function hrd_contract_next_number(PDO $db, int $tenant_id, string $type): string {
    $type = strtoupper($type) === 'PKWTT' ? 'PKWTT' : 'PKWT';
    $year = date('Y');
    $romans = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'];
    $roman = $romans[(int)date('n')] ?? 'I';
    $seq = 1;
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM hrd_contracts WHERE tenant_id = ? AND contract_type = ? AND strftime('%Y', created_at) = ?");
        $st->execute([$tenant_id, $type, $year]);
        $seq = ((int)$st->fetchColumn()) + 1;
    } catch (Exception $e) {}
    return str_pad((string)$seq, 3, '0', STR_PAD_LEFT) . '/' . $type . '/HRD/' . $roman . '/' . $year;
}

/** Format YYYY-MM-DD into Indonesian date string, e.g. "18 Desember 2026". */
function hrd_format_date_id(?string $ymd): string {
    if (!$ymd) return '-';
    $ts = strtotime($ymd);
    if ($ts === false) return $ymd;
    $months = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    return date('j', $ts) . ' ' . ($months[(int)date('n', $ts)] ?? '') . ' ' . date('Y', $ts);
}

/** Convert integer to Indonesian words (terbilang). */
function hrd_terbilang(int $n): string {
    if ($n === 0) return 'nol';
    if ($n < 0) return 'minus ' . hrd_terbilang(abs($n));
    $units = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    if ($n < 12) return $units[$n];
    if ($n < 20) return hrd_terbilang($n - 10) . ' belas';
    if ($n < 100) return trim(hrd_terbilang(intdiv($n, 10)) . ' puluh ' . ($n % 10 ? hrd_terbilang($n % 10) : ''));
    if ($n < 200) return trim('seratus ' . ($n % 100 ? hrd_terbilang($n % 100) : ''));
    if ($n < 1000) return trim(hrd_terbilang(intdiv($n, 100)) . ' ratus ' . ($n % 100 ? hrd_terbilang($n % 100) : ''));
    if ($n < 2000) return trim('seribu ' . ($n % 1000 ? hrd_terbilang($n % 1000) : ''));
    if ($n < 1000000) return trim(hrd_terbilang(intdiv($n, 1000)) . ' ribu ' . ($n % 1000 ? hrd_terbilang($n % 1000) : ''));
    if ($n < 1000000000) return trim(hrd_terbilang(intdiv($n, 1000000)) . ' juta ' . ($n % 1000000 ? hrd_terbilang($n % 1000000) : ''));
    if ($n < 1000000000000) return trim(hrd_terbilang(intdiv($n, 1000000000)) . ' miliar ' . ($n % 1000000000 ? hrd_terbilang($n % 1000000000) : ''));
    return trim(hrd_terbilang(intdiv($n, 1000000000000)) . ' triliun ' . ($n % 1000000000000 ? hrd_terbilang($n % 1000000000000) : ''));
}

/** Count pending reimbursement requests for sidebar badges. */
function hrd_pending_reimbursement_count(PDO $db, int $tenant_id): int {
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM hrd_reimbursements WHERE tenant_id = ? AND status = 'Menunggu'");
        $st->execute([$tenant_id]);
        return (int)$st->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/** Badge label and UI class for reimbursement statuses. */
function hrd_reimbursement_status_meta(string $status): array {
    return [
        'Menunggu'  => ['label' => 'Menunggu',  'badge' => 'ui-badge-accent'],
        'Disetujui' => ['label' => 'Disetujui', 'badge' => 'ui-badge-muted'],
        'Dibayar'   => ['label' => 'Sudah Dibayar', 'badge' => 'ui-badge-signal'],
        'Ditolak'   => ['label' => 'Ditolak',   'badge' => 'ui-badge-danger'],
    ][$status] ?? ['label' => $status, 'badge' => 'ui-badge-muted'];
}

/** Fetch the most relevant contract (preferring Aktif) for an employee. */
function hrd_employee_active_contract(PDO $db, int $tenant_id, int $user_id): ?array {
    try {
        $st = $db->prepare("
            SELECT * FROM hrd_contracts
            WHERE tenant_id = ? AND user_id = ?
            ORDER BY CASE status WHEN 'Aktif' THEN 0 ELSE 1 END, start_date DESC, id DESC
            LIMIT 1
        ");
        $st->execute([$tenant_id, $user_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Compute weekly off (1x/week default) and annual leave (12x/year default)
 * quotas, usage, pending requests, and remaining balances for an employee.
 */
function hrd_employee_leave_summary(PDO $db, int $tenant_id, int $user_id, ?string $ref_date = null): array {
    $ref_date = $ref_date ?: date('Y-m-d');
    $wk = hrd_iso_week_bounds($ref_date);
    $year = substr($ref_date, 0, 4);
    $ym = substr($ref_date, 0, 7);

    $cfg = hrd_settings_get($db, $tenant_id);
    $weekly_quota = max(0, (int)($cfg['default_weekly_off'] ?? 1));
    $annual_quota = max(0, (int)($cfg['default_annual_leave'] ?? 12));

    $contract = hrd_employee_active_contract($db, $tenant_id, $user_id);
    if ($contract) {
        if (isset($contract['weekly_off_days']) && $contract['weekly_off_days'] !== null && $contract['weekly_off_days'] !== '') {
            $weekly_quota = max(0, (int)$contract['weekly_off_days']);
        }
        if (isset($contract['annual_leave_days']) && $contract['annual_leave_days'] !== null && $contract['annual_leave_days'] !== '') {
            $annual_quota = max(0, (int)$contract['annual_leave_days']);
        }
    }

    $weekly_used = 0;
    $monthly_off_used = 0;
    $annual_used = 0;
    $weekly_pending = 0;
    $annual_pending = 0;

    try {
        $st_w = $db->prepare("SELECT COUNT(*) FROM hrd_attendances WHERE tenant_id = ? AND user_id = ? AND status = 'Libur' AND work_date BETWEEN ? AND ?");
        $st_w->execute([$tenant_id, $user_id, $wk['start'], $wk['end']]);
        $weekly_used = (int)$st_w->fetchColumn();

        $st_m = $db->prepare("SELECT COUNT(*) FROM hrd_attendances WHERE tenant_id = ? AND user_id = ? AND status = 'Libur' AND work_date LIKE ?");
        $st_m->execute([$tenant_id, $user_id, $ym . '%']);
        $monthly_off_used = (int)$st_m->fetchColumn();

        $st_y = $db->prepare("SELECT COUNT(*) FROM hrd_attendances WHERE tenant_id = ? AND user_id = ? AND status = 'Cuti' AND work_date BETWEEN ? AND ?");
        $st_y->execute([$tenant_id, $user_id, $year . '-01-01', $year . '-12-31']);
        $annual_used = (int)$st_y->fetchColumn();

        $st_pw = $db->prepare("SELECT COALESCE(SUM(total_days), 0) FROM hrd_leave_requests WHERE tenant_id = ? AND user_id = ? AND leave_type = 'Libur' AND status = 'Menunggu' AND start_date <= ? AND end_date >= ?");
        $st_pw->execute([$tenant_id, $user_id, $wk['end'], $wk['start']]);
        $weekly_pending = (int)$st_pw->fetchColumn();

        $st_py = $db->prepare("SELECT COALESCE(SUM(total_days), 0) FROM hrd_leave_requests WHERE tenant_id = ? AND user_id = ? AND leave_type = 'Cuti' AND status = 'Menunggu' AND start_date BETWEEN ? AND ?");
        $st_py->execute([$tenant_id, $user_id, $year . '-01-01', $year . '-12-31']);
        $annual_pending = (int)$st_py->fetchColumn();
    } catch (Exception $e) {}

    return [
        'week_start' => $wk['start'],
        'week_end' => $wk['end'],
        'year' => $year,
        'weekly_off_quota' => $weekly_quota,
        'weekly_off_used' => $weekly_used,
        'weekly_off_pending' => $weekly_pending,
        'weekly_off_remaining' => max(0, $weekly_quota - $weekly_used),
        'monthly_off_used' => $monthly_off_used,
        'annual_leave_quota' => $annual_quota,
        'annual_leave_used' => $annual_used,
        'annual_leave_pending' => $annual_pending,
        'annual_leave_remaining' => max(0, $annual_quota - $annual_used),
    ];
}

/** Count pending leave/off requests for sidebar & tab badges. */
function hrd_pending_leave_count(PDO $db, int $tenant_id): int {
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM hrd_leave_requests WHERE tenant_id = ? AND status = 'Menunggu'");
        $st->execute([$tenant_id]);
        return (int)$st->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/** Badge label and UI class for leave request statuses. */
function hrd_leave_status_meta(string $status): array {
    return [
        'Menunggu'  => ['label' => 'Menunggu',  'badge' => 'ui-badge-accent'],
        'Disetujui' => ['label' => 'Disetujui', 'badge' => 'ui-badge-signal'],
        'Ditolak'   => ['label' => 'Ditolak',   'badge' => 'ui-badge-danger'],
    ][$status] ?? ['label' => $status, 'badge' => 'ui-badge-muted'];
}

/** Badge label and UI class for attendance statuses. */
function hrd_attendance_status_meta(string $status): array {
    return [
        'Hadir'     => ['label' => 'Hadir',     'badge' => 'ui-badge-signal'],
        'Terlambat' => ['label' => 'Terlambat', 'badge' => 'ui-badge-accent'],
        'Libur'     => ['label' => 'Libur',     'badge' => 'ui-badge-muted'],
        'Izin'      => ['label' => 'Izin',      'badge' => 'ui-badge-muted'],
        'Sakit'     => ['label' => 'Sakit',     'badge' => 'ui-badge-muted'],
        'Cuti'      => ['label' => 'Cuti',      'badge' => 'ui-badge-muted'],
        'Alpha'     => ['label' => 'Alpha',     'badge' => 'ui-badge-danger'],
    ][$status] ?? ['label' => $status, 'badge' => 'ui-badge-muted'];
}

/**
 * Default ISP Jobdesk Kontrak templates (auto-seeded per tenant on first access).
 */
function hrd_default_jobdesk_templates(): array {
    return [
        [
            'role_key' => 'finance',
            'name' => 'Finance & Administrasi Keuangan',
            'job_title' => 'Finance',
            'department' => 'Keuangan & Administrasi',
            'work_days_system' => 5,
            'sort_order' => 1,
            'job_scope' => implode("\n", [
                'Mengelola pencatatan arus kas masuk/keluar, rekonsiliasi bank, dan pelaporan keuangan harian, mingguan, serta bulanan perusahaan.',
                'Memverifikasi pembayaran tagihan pelanggan, setoran kolektor, tagihan mitra/POP, serta pengajuan reimbursement operasional.',
                'Menyusun invoice, faktur, rekap piutang, dan pengarsipan bukti transaksi secara rapi, akurat, dan tepat waktu.',
                'Membantu perhitungan pajak, kewajiban regulasi (BHP/USO), serta koordinasi pembayaran gaji/tunjangan karyawan.',
                'Menjaga kerahasiaan penuh data keuangan, rekening perusahaan, dan basis data pelanggan.',
            ]),
        ],
        [
            'role_key' => 'collector',
            'name' => 'Kolektor / Penagih Lapangan',
            'job_title' => 'Kolektor / Penagih Lapangan',
            'department' => 'Penagihan & Keuangan',
            'work_days_system' => 6,
            'sort_order' => 2,
            'job_scope' => implode("\n", [
                'Melaksanakan kunjungan penagihan tagihan internet bulanan kepada pelanggan sesuai jadwal siklus tagih dan area kerja yang ditetapkan.',
                'Mencatat setiap penerimaan pembayaran pelanggan secara real-time melalui aplikasi billing perusahaan dan menerbitkan bukti bayar resmi.',
                'Menyetorkan seluruh uang hasil penagihan secara penuh, jujur, dan tepat waktu kepada kasir/rekening resmi perusahaan tanpa selisih.',
                'Melaporkan kendala pembayaran, permintaan pindah paket, keluhan pelanggan, maupun rencana pemutusan layanan kepada tim admin/operasional.',
                'Menjaga sikap sopan, profesional, dan nama baik perusahaan di hadapan seluruh pelanggan.',
            ]),
        ],
        [
            'role_key' => 'teknisi',
            'name' => 'Teknisi Jaringan & PSB',
            'job_title' => 'Teknisi Jaringan & PSB',
            'department' => 'Operasional Lapangan',
            'work_days_system' => 6,
            'sort_order' => 3,
            'job_scope' => implode("\n", [
                'Melaksanakan instalasi baru (PSB), penarikan kabel dropcore fiber optik, terminasi, pemasangan ONT/CPE, dan aktivasi layanan pelanggan.',
                'Melakukan penanganan gangguan (troubleshooting) di lokasi pelanggan sesuai target SLA dan tiket gangguan dari tim NOC/CS.',
                'Mencatat penggunaan material instalasi, nomor seri perangkat CPE/ONT, foto hasil kerja, dan laporan penyelesaian tiket pada sistem perusahaan.',
                'Merawat serta menjaga kelengkapan alat kerja (splicer, OPM, tangga, toolkit, dan kendaraan dinas) sesuai standar K3.',
                'Memberikan edukasi singkat penggunaan perangkat kepada pelanggan dan menjaga kualitas layanan serta nama baik perusahaan.',
            ]),
        ],
        [
            'role_key' => 'noc',
            'name' => 'NOC (Network Operations Center)',
            'job_title' => 'NOC Engineer',
            'department' => 'Network & Infrastruktur',
            'work_days_system' => 6,
            'sort_order' => 4,
            'job_scope' => implode("\n", [
                'Memantau kinerja jaringan inti (core router, OLT, server, upstream/NAP, link distribusi, dan trafik pelanggan) secara berkala sesuai jadwal shift.',
                'Melakukan konfigurasi, provisioning PPPoE/VLAN/ONT, isolir/aktivasi otomatis, serta penanganan awal gangguan jaringan tingkat L1–L2.',
                'Menganalisis akar masalah gangguan (root cause analysis), membuat tiket eskalasi ke tim lapangan/vendor upstream, dan mendokumentasikan riwayat insiden.',
                'Menjaga keamanan serta kerahasiaan kredensial perangkat jaringan, topologi, IP address, dan backup konfigurasi secara rutin.',
                'Menyusun laporan uptime jaringan, utilisasi bandwidth, dan SLA harian/bulanan untuk manajemen.',
            ]),
        ],
        [
            'role_key' => 'maintenance',
            'name' => 'Maintenance Infrastruktur Jaringan',
            'job_title' => 'Teknisi Maintenance Infrastruktur',
            'department' => 'Infrastruktur & OSP',
            'work_days_system' => 6,
            'sort_order' => 5,
            'job_scope' => implode("\n", [
                'Melaksanakan pemeliharaan preventif dan korektif pada infrastruktur jaringan backbone/distribusi (tiang, ODC, ODP, joint closure, dan kabel FO udara/tanah).',
                'Melakukan penyambungan kabel fiber optik (splicing), pengukuran redaman menggunakan OTDR/OPM, serta penataan ulang kabel agar sesuai standar teknis.',
                'Memetakan jalur jaringan, titik ODP, dan dokumentasi perubahan aset lapangan untuk memperbarui database infrastruktur perusahaan.',
                'Merawat perangkat aktif di POP/BTS (OLT, switch, UPS, baterai, grounding, dan pendingin ruangan) serta merespons cepat kondisi darurat/gangguan massal.',
                'Mematuhi prosedur keselamatan dan kesehatan kerja (K3), termasuk penggunaan APD lengkap saat bekerja di ketinggian maupun jalur listrik.',
            ]),
        ],
        [
            'role_key' => 'cs',
            'name' => 'Customer Service & Admin Billing',
            'job_title' => 'Customer Service & Admin Billing',
            'department' => 'Layanan Pelanggan',
            'work_days_system' => 6,
            'sort_order' => 6,
            'job_scope' => implode("\n", [
                'Melayani pertanyaan, pendaftaran pelanggan baru, permintaan upgrade/downgrade paket, dan keluhan layanan melalui WhatsApp, telepon, maupun tatap muka.',
                'Membuat dan mendistribusikan pengingat tagihan bulanan, memverifikasi bukti transfer pelanggan, serta mengoordinasikan tiket gangguan kepada tim NOC/Teknisi.',
                'Memastikan data pelanggan, status layanan (aktif/isolir/putus), dan riwayat komunikasi tercatat rapi dan akurat di aplikasi billing.',
                'Melakukan tindak lanjut kepuasan pelanggan (follow-up) setelah instalasi maupun perbaikan gangguan selesai dilakukan.',
                'Menjaga etika komunikasi, kerahasiaan data pelanggan, dan citra profesional perusahaan.',
            ]),
        ],
    ];
}

/** Auto-seed default jobdesk templates if a tenant has none yet. */
function hrd_jobdesks_ensure_defaults(PDO $db, int $tenant_id): void {
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM hrd_contract_jobdesks WHERE tenant_id = ?");
        $st->execute([$tenant_id]);
        if ((int)$st->fetchColumn() > 0) return;

        $ins = $db->prepare("
            INSERT INTO hrd_contract_jobdesks (tenant_id, role_key, name, job_title, department, work_days_system, job_scope, is_active, sort_order, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
        ");
        $now = date('Y-m-d H:i:s');
        foreach (hrd_default_jobdesk_templates() as $tpl) {
            $ins->execute([
                $tenant_id,
                $tpl['role_key'],
                $tpl['name'],
                $tpl['job_title'],
                $tpl['department'],
                (int)$tpl['work_days_system'],
                $tpl['job_scope'],
                (int)$tpl['sort_order'],
                $now,
            ]);
        }
    } catch (Exception $e) {}
}

/** List jobdesk templates for a tenant (auto-seeding defaults once). */
function hrd_jobdesks_list(PDO $db, int $tenant_id): array {
    hrd_jobdesks_ensure_defaults($db, $tenant_id);
    try {
        $st = $db->prepare("SELECT * FROM hrd_contract_jobdesks WHERE tenant_id = ? ORDER BY sort_order ASC, name ASC");
        $st->execute([$tenant_id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

/** Create or update a contract jobdesk template. */
function hrd_jobdesk_save(PDO $db, int $tenant_id, array $post): array {
    $id = max(0, intval($post['id'] ?? 0));
    $name = mb_substr(trim((string)($post['name'] ?? '')), 0, 120);
    $job_title = mb_substr(trim((string)($post['job_title'] ?? '')), 0, 120);
    $department = mb_substr(trim((string)($post['department'] ?? '')), 0, 100);
    $work_days = (intval($post['work_days_system'] ?? 6) === 5) ? 5 : 6;
    $job_scope = trim((string)($post['job_scope'] ?? ''));
    $sort_order = max(0, intval($post['sort_order'] ?? 0));
    $now = date('Y-m-d H:i:s');

    if ($name === '' || $job_title === '' || $job_scope === '') {
        return ['ok' => false, 'error' => 'Nama template, jabatan, dan uraian tugas (jobdesk) wajib diisi.'];
    }

    try {
        if ($id > 0) {
            $chk = $db->prepare("SELECT id FROM hrd_contract_jobdesks WHERE id = ? AND tenant_id = ? LIMIT 1");
            $chk->execute([$id, $tenant_id]);
            if (!$chk->fetchColumn()) {
                return ['ok' => false, 'error' => 'Template jobdesk tidak ditemukan.'];
            }
            $db->prepare("
                UPDATE hrd_contract_jobdesks
                SET name = ?, job_title = ?, department = ?, work_days_system = ?, job_scope = ?, sort_order = ?, updated_at = ?
                WHERE id = ? AND tenant_id = ?
            ")->execute([$name, $job_title, $department, $work_days, $job_scope, $sort_order, $now, $id, $tenant_id]);
            return ['ok' => true, 'id' => $id, 'mode' => 'updated'];
        }
        $role_key = strtolower(preg_replace('/[^a-z0-9_]+/', '_', $job_title));
        $db->prepare("
            INSERT INTO hrd_contract_jobdesks (tenant_id, role_key, name, job_title, department, work_days_system, job_scope, is_active, sort_order, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
        ")->execute([$tenant_id, $role_key, $name, $job_title, $department, $work_days, $job_scope, $sort_order, $now, $now]);
        return ['ok' => true, 'id' => (int)$db->lastInsertId(), 'mode' => 'created'];
    } catch (Exception $e) {
        return ['ok' => false, 'error' => 'Gagal menyimpan template jobdesk.'];
    }
}

/** Delete a contract jobdesk template. */
function hrd_jobdesk_delete(PDO $db, int $tenant_id, int $id): void {
    try {
        $db->prepare("DELETE FROM hrd_contract_jobdesks WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
    } catch (Exception $e) {}
}

// =====================================================================
// MASTER DATA KARYAWAN & GAJI (v46)
// =====================================================================

/** Generate sequential employee code: EMP-001, EMP-002, ... */
function hrd_employee_next_code(PDO $db, int $tenant_id): string {
    $max = 0;
    try {
        $st = $db->prepare("SELECT employee_code FROM hrd_employees WHERE tenant_id = ? AND employee_code LIKE 'EMP-%'");
        $st->execute([$tenant_id]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $code) {
            if (preg_match('/^EMP-(\d+)$/i', (string)$code, $m)) {
                $n = (int)$m[1];
                if ($n > $max) $max = $n;
            }
        }
    } catch (Exception $e) {}
    return 'EMP-' . str_pad((string)($max + 1), 3, '0', STR_PAD_LEFT);
}

/**
 * Automatically ensure every teknisi/collector user has a linked hrd_employees record,
 * pulling initial profile and wage values from their latest contract if present.
 */
function hrd_employees_sync_from_users(PDO $db, int $tenant_id): void {
    try {
        $st = $db->prepare("
            SELECT u.id, u.name, u.username, u.role, u.area
            FROM users u
            WHERE u.tenant_id = ? AND u.role IN ('teknisi', 'collector')
              AND NOT EXISTS (
                  SELECT 1 FROM hrd_employees e WHERE e.tenant_id = ? AND e.user_id = u.id
              )
            ORDER BY u.id ASC
        ");
        $st->execute([$tenant_id, $tenant_id]);
        $missing = $st->fetchAll(PDO::FETCH_ASSOC);
        if (empty($missing)) return;

        $ins = $db->prepare("
            INSERT INTO hrd_employees (
                tenant_id, user_id, employee_code, full_name, nik, birth_place, birth_date,
                gender, phone, address, job_title, department, work_location, join_date,
                employment_status, work_days_system, base_salary, fixed_allowances,
                allowance_detail, meal_allowance_daily, transport_allowance_daily,
                pay_day, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Aktif', ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $now = date('Y-m-d H:i:s');
        foreach ($missing as $u) {
            $ct = hrd_employee_active_contract($db, $tenant_id, (int)$u['id']);
            $role_lbl = $u['role'] === 'collector' ? 'Kolektor / Penagih Lapangan' : 'Teknisi Jaringan & PSB';
            $dept_lbl = $u['role'] === 'collector' ? 'Penagihan & Keuangan' : 'Operasional Lapangan';
            $code = hrd_employee_next_code($db, $tenant_id);
            $ins->execute([
                $tenant_id,
                (int)$u['id'],
                $code,
                $ct['employee_name'] ?? $u['name'],
                $ct['employee_nik'] ?? null,
                $ct['employee_birth_place'] ?? null,
                $ct['employee_birth_date'] ?? null,
                $ct['employee_gender'] ?? 'Laki-laki',
                $ct['employee_phone'] ?? null,
                $ct['employee_address'] ?? null,
                ($ct['job_title'] ?? '') !== '' ? $ct['job_title'] : $role_lbl,
                ($ct['department'] ?? '') !== '' ? $ct['department'] : $dept_lbl,
                ($ct['work_location'] ?? '') !== '' ? $ct['work_location'] : ($u['area'] ?? ''),
                ($ct['start_date'] ?? '') !== '' ? $ct['start_date'] : date('Y-m-d'),
                (int)($ct['work_days_system'] ?? 6) === 5 ? 5 : 6,
                (float)($ct['base_salary'] ?? 0),
                (float)($ct['allowances'] ?? 0),
                $ct['allowance_detail'] ?? '',
                (float)($ct['meal_allowance_daily'] ?? 0),
                (float)($ct['transport_allowance_daily'] ?? 0),
                (int)($ct['pay_day'] ?? 25) ?: 25,
                $now,
                $now,
            ]);
        }
    } catch (Exception $e) {}
}

/** Find linked employee record by login user_id. */
function hrd_employee_find_by_user(PDO $db, int $tenant_id, int $user_id): ?array {
    if ($user_id <= 0) return null;
    try {
        hrd_employees_sync_from_users($db, $tenant_id);
        $st = $db->prepare("SELECT * FROM hrd_employees WHERE tenant_id = ? AND user_id = ? LIMIT 1");
        $st->execute([$tenant_id, $user_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Exception $e) {
        return null;
    }
}

/** List all employees for a tenant with live kasbon & active contract summaries. */
function hrd_employees_list(PDO $db, int $tenant_id, string $status_filter = ''): array {
    hrd_employees_sync_from_users($db, $tenant_id);
    try {
        $sql = "
            SELECT e.*, u.username, u.role AS user_role
            FROM hrd_employees e
            LEFT JOIN users u ON u.id = e.user_id
            WHERE e.tenant_id = ?
        ";
        $params = [$tenant_id];
        if (in_array($status_filter, ['Aktif', 'Cuti/Nonaktif', 'Resign'], true)) {
            $sql .= " AND e.employment_status = ?";
            $params[] = $status_filter;
        }
        $sql .= " ORDER BY CASE e.employment_status WHEN 'Aktif' THEN 0 WHEN 'Cuti/Nonaktif' THEN 1 ELSE 2 END, e.full_name ASC";
        $st = $db->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $ks = hrd_kasbon_employee_summary($db, $tenant_id, (int)$r['id'], !empty($r['user_id']) ? (int)$r['user_id'] : null);
            $ot = hrd_overtime_month_summary($db, $tenant_id, (int)$r['id'], !empty($r['user_id']) ? (int)$r['user_id'] : null);
            $active_ct = !empty($r['user_id']) ? hrd_employee_active_contract($db, $tenant_id, (int)$r['user_id']) : null;
            $r['active_contract'] = $active_ct;
            $ps = hrd_employee_monthly_payslip_estimate($db, $tenant_id, (int)$r['id'], !empty($r['user_id']) ? (int)$r['user_id'] : null, date('Y-m'), $r, $active_ct);
            $r['payslip_est'] = $ps;
            $r['active_kasbon_count'] = $ks['active_count'];
            $r['active_kasbon_remaining'] = $ks['total_remaining'];
            $r['active_kasbon_monthly'] = $ks['monthly_deduction'];
            $r['pending_kasbon_count'] = $ks['pending_count'];
            $r['month_overtime_hours'] = $ot['approved_hours'];
            $r['month_overtime_pay'] = $ot['approved_pay'];
            $r['month_overtime_count'] = $ot['approved_count'];
            $r['total_fixed_wage'] = $ps['total_fixed_wage'];
            $r['net_salary_est'] = $ps['net_take_home'];
        }
        unset($r);
        return $rows;
    } catch (Exception $e) {
        return [];
    }
}

/** Save (create or update) an employee record in hrd_employees. */
function hrd_employee_save(PDO $db, int $tenant_id, array $post): array {
    $id = max(0, intval($post['id'] ?? 0));
    $full_name = mb_substr(trim((string)($post['full_name'] ?? '')), 0, 120);
    $job_title = mb_substr(trim((string)($post['job_title'] ?? '')), 0, 120);
    if ($full_name === '' || $job_title === '') {
        return ['ok' => false, 'error' => 'Nama lengkap dan jabatan karyawan wajib diisi.'];
    }

    $user_id = !empty($post['user_id']) ? max(0, intval($post['user_id'])) : null;
    if ($user_id) {
        $st_u = $db->prepare("SELECT id FROM users WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st_u->execute([$user_id, $tenant_id]);
        if (!$st_u->fetchColumn()) $user_id = null;
        if ($user_id) {
            $st_dup = $db->prepare("SELECT id FROM hrd_employees WHERE tenant_id = ? AND user_id = ? AND id <> ? LIMIT 1");
            $st_dup->execute([$tenant_id, $user_id, $id]);
            if ($st_dup->fetchColumn()) {
                return ['ok' => false, 'error' => 'Akun login tersebut sudah tertaut ke data karyawan lain.'];
            }
        }
    }

    $emp_code = mb_substr(trim((string)($post['employee_code'] ?? '')), 0, 32);
    if ($emp_code === '') $emp_code = hrd_employee_next_code($db, $tenant_id);

    $nik = mb_substr(trim((string)($post['nik'] ?? '')), 0, 32);
    $birth_place = mb_substr(trim((string)($post['birth_place'] ?? '')), 0, 80);
    $birth_date = trim((string)($post['birth_date'] ?? ''));
    if ($birth_date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $birth_date)) $birth_date = '';
    $gender = in_array($post['gender'] ?? '', ['Laki-laki', 'Perempuan'], true) ? $post['gender'] : 'Laki-laki';
    $phone = mb_substr(trim((string)($post['phone'] ?? '')), 0, 40);
    $address = trim((string)($post['address'] ?? ''));
    $department = mb_substr(trim((string)($post['department'] ?? '')), 0, 100);
    $work_location = mb_substr(trim((string)($post['work_location'] ?? '')), 0, 150);
    $join_date = trim((string)($post['join_date'] ?? ''));
    if ($join_date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $join_date)) $join_date = date('Y-m-d');
    $emp_status = in_array($post['employment_status'] ?? '', ['Aktif', 'Cuti/Nonaktif', 'Resign'], true) ? $post['employment_status'] : 'Aktif';
    $work_days = (intval($post['work_days_system'] ?? 6) === 5) ? 5 : 6;
    $num = fn($v) => max(0.0, (float)preg_replace('/[^0-9.]/', '', str_replace(',', '.', (string)$v)));
    $base_salary = $num($post['base_salary'] ?? 0);
    $fixed_allow = $num($post['fixed_allowances'] ?? 0);
    $allow_detail = mb_substr(trim((string)($post['allowance_detail'] ?? '')), 0, 200);
    $meal_daily = $num($post['meal_allowance_daily'] ?? 0);
    $trans_daily = $num($post['transport_allowance_daily'] ?? 0);
    $pay_day = max(1, min(31, intval($post['pay_day'] ?? 25)));
    $bank_name = mb_substr(trim((string)($post['bank_name'] ?? '')), 0, 60);
    $bank_acc = mb_substr(trim((string)($post['bank_account'] ?? '')), 0, 60);
    $notes = trim((string)($post['notes'] ?? ''));
    $now = date('Y-m-d H:i:s');

    try {
        if ($id > 0) {
            $chk = $db->prepare("SELECT id FROM hrd_employees WHERE id = ? AND tenant_id = ? LIMIT 1");
            $chk->execute([$id, $tenant_id]);
            if (!$chk->fetchColumn()) return ['ok' => false, 'error' => 'Data karyawan tidak ditemukan.'];
            $db->prepare("
                UPDATE hrd_employees SET
                    user_id=?, employee_code=?, full_name=?, nik=?, birth_place=?, birth_date=?,
                    gender=?, phone=?, address=?, job_title=?, department=?, work_location=?,
                    join_date=?, employment_status=?, work_days_system=?, base_salary=?,
                    fixed_allowances=?, allowance_detail=?, meal_allowance_daily=?,
                    transport_allowance_daily=?, pay_day=?, bank_name=?, bank_account=?,
                    notes=?, updated_at=?
                WHERE id=? AND tenant_id=?
            ")->execute([
                $user_id, $emp_code, $full_name, $nik, $birth_place, $birth_date ?: null,
                $gender, $phone, $address, $job_title, $department, $work_location,
                $join_date ?: null, $emp_status, $work_days, $base_salary,
                $fixed_allow, $allow_detail, $meal_daily, $trans_daily,
                $pay_day, $bank_name, $bank_acc, $notes, $now, $id, $tenant_id,
            ]);
            return ['ok' => true, 'id' => $id, 'mode' => 'updated'];
        }
        $db->prepare("
            INSERT INTO hrd_employees (
                tenant_id, user_id, employee_code, full_name, nik, birth_place, birth_date,
                gender, phone, address, job_title, department, work_location, join_date,
                employment_status, work_days_system, base_salary, fixed_allowances,
                allowance_detail, meal_allowance_daily, transport_allowance_daily,
                pay_day, bank_name, bank_account, notes, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $tenant_id, $user_id, $emp_code, $full_name, $nik, $birth_place, $birth_date ?: null,
            $gender, $phone, $address, $job_title, $department, $work_location, $join_date ?: date('Y-m-d'),
            $emp_status, $work_days, $base_salary, $fixed_allow, $allow_detail,
            $meal_daily, $trans_daily, $pay_day, $bank_name, $bank_acc, $notes, $now, $now,
        ]);
        return ['ok' => true, 'id' => (int)$db->lastInsertId(), 'mode' => 'created'];
    } catch (Exception $e) {
        return ['ok' => false, 'error' => 'Gagal menyimpan data karyawan: ' . $e->getMessage()];
    }
}

/** Delete an employee record. */
function hrd_employee_delete(PDO $db, int $tenant_id, int $id): void {
    try {
        $db->prepare("DELETE FROM hrd_employees WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
    } catch (Exception $e) {}
}

// =====================================================================
// KASBON KARYAWAN & CICILAN POTONG GAJI (v46)
// =====================================================================

/** Badge label & CSS class for kasbon statuses. */
function hrd_kasbon_status_meta(string $status): array {
    return [
        'Menunggu'  => ['label' => 'Menunggu',  'badge' => 'ui-badge-accent'],
        'Disetujui' => ['label' => 'Disetujui', 'badge' => 'ui-badge-muted'],
        'Dicairkan' => ['label' => 'Aktif / Dicairkan', 'badge' => 'ui-badge-danger'],
        'Lunas'     => ['label' => 'Lunas',     'badge' => 'ui-badge-signal'],
        'Ditolak'   => ['label' => 'Ditolak',   'badge' => 'ui-badge-muted'],
    ][$status] ?? ['label' => $status, 'badge' => 'ui-badge-muted'];
}

/** Count pending kasbon requests for sidebar/tab badges. */
function hrd_pending_kasbon_count(PDO $db, int $tenant_id): int {
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM hrd_cash_advances WHERE tenant_id = ? AND status = 'Menunggu'");
        $st->execute([$tenant_id]);
        return (int)$st->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/** Aggregate active/pending kasbon totals for an employee. */
function hrd_kasbon_employee_summary(PDO $db, int $tenant_id, ?int $employee_id, ?int $user_id = null): array {
    $out = ['active_count' => 0, 'total_remaining' => 0.0, 'monthly_deduction' => 0.0, 'pending_count' => 0];
    $conds = [];
    $params = [$tenant_id];
    if ($employee_id && $employee_id > 0) { $conds[] = 'employee_id = ?'; $params[] = $employee_id; }
    if ($user_id && $user_id > 0) { $conds[] = 'user_id = ?'; $params[] = $user_id; }
    if (empty($conds)) return $out;
    try {
        $st = $db->prepare("
            SELECT
                SUM(CASE WHEN status = 'Dicairkan' AND remaining_amount > 0 THEN 1 ELSE 0 END) AS active_cnt,
                COALESCE(SUM(CASE WHEN status = 'Dicairkan' AND remaining_amount > 0 THEN remaining_amount ELSE 0 END), 0) AS rem_sum,
                COALESCE(SUM(CASE WHEN status = 'Dicairkan' AND remaining_amount > 0 THEN CASE WHEN monthly_deduction < remaining_amount THEN monthly_deduction ELSE remaining_amount END ELSE 0 END), 0) AS mon_sum,
                SUM(CASE WHEN status = 'Menunggu' THEN 1 ELSE 0 END) AS pend_cnt
            FROM hrd_cash_advances
            WHERE tenant_id = ? AND (" . implode(' OR ', $conds) . ")
        ");
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['active_count'] = (int)($row['active_cnt'] ?? 0);
        $out['total_remaining'] = (float)($row['rem_sum'] ?? 0);
        $out['monthly_deduction'] = (float)($row['mon_sum'] ?? 0);
        $out['pending_count'] = (int)($row['pend_cnt'] ?? 0);
    } catch (Exception $e) {}
    return $out;
}

/** Create a kasbon record; optionally disburse immediately into expenses/cash account. */
function hrd_kasbon_create(PDO $db, int $tenant_id, array $data, int $actor_id, bool $auto_disburse = false): array {
    $emp_id = !empty($data['employee_id']) ? max(0, intval($data['employee_id'])) : null;
    $user_id = !empty($data['user_id']) ? max(0, intval($data['user_id'])) : null;
    $emp_name = trim((string)($data['employee_name'] ?? ''));

    if ($emp_id) {
        $st_e = $db->prepare("SELECT id, user_id, full_name FROM hrd_employees WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st_e->execute([$emp_id, $tenant_id]);
        $emp = $st_e->fetch(PDO::FETCH_ASSOC);
        if (!$emp) return ['ok' => false, 'error' => 'Karyawan tidak ditemukan.'];
        $emp_name = $emp['full_name'];
        if (!$user_id && !empty($emp['user_id'])) $user_id = (int)$emp['user_id'];
    } elseif ($user_id) {
        $emp = hrd_employee_find_by_user($db, $tenant_id, $user_id);
        if ($emp) {
            $emp_id = (int)$emp['id'];
            $emp_name = $emp['full_name'];
        } else {
            $st_u = $db->prepare("SELECT name FROM users WHERE id = ? AND tenant_id = ? LIMIT 1");
            $st_u->execute([$user_id, $tenant_id]);
            $emp_name = (string)($st_u->fetchColumn() ?: 'Karyawan');
        }
    }
    if ($emp_name === '') return ['ok' => false, 'error' => 'Pilih karyawan terlebih dahulu.'];

    $amount = max(0.0, (float)preg_replace('/[^0-9.]/', '', str_replace(',', '.', (string)($data['amount'] ?? 0))));
    if ($amount <= 0) return ['ok' => false, 'error' => 'Nominal kasbon wajib lebih dari Rp 0.'];

    $tenor = max(1, min(24, intval($data['installment_months'] ?? 1)));
    $monthly_deduction = !empty($data['monthly_deduction'])
        ? max(1.0, min($amount, (float)preg_replace('/[^0-9.]/', '', str_replace(',', '.', (string)$data['monthly_deduction']))))
        : (float)ceil($amount / $tenor);

    $req_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($data['request_date'] ?? ''))) ? trim((string)$data['request_date']) : date('Y-m-d');
    $reason = mb_substr(trim((string)($data['reason'] ?? '')), 0, 500);
    if ($reason === '') return ['ok' => false, 'error' => 'Keperluan / alasan kasbon wajib diisi.'];
    $notes = mb_substr(trim((string)($data['notes'] ?? '')), 0, 500);
    $now = date('Y-m-d H:i:s');

    try {
        $db->prepare("
            INSERT INTO hrd_cash_advances (
                tenant_id, employee_id, user_id, employee_name, request_date,
                amount, installment_months, monthly_deduction, paid_amount, remaining_amount,
                reason, status, notes, created_by, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 'Menunggu', ?, ?, ?, ?)
        ")->execute([
            $tenant_id, $emp_id, $user_id, $emp_name, $req_date,
            $amount, $tenor, $monthly_deduction, $amount,
            $reason, $notes, $actor_id, $now, $now,
        ]);
        $kasbon_id = (int)$db->lastInsertId();

        if ($auto_disburse) {
            $dres = hrd_kasbon_disburse($db, $tenant_id, $kasbon_id, $actor_id, [
                'disburse_date' => $req_date,
                'account_id' => $data['payment_account_id'] ?? 0,
                'record_expense' => !empty($data['record_expense']) ? 1 : 0,
            ]);
            if (empty($dres['ok'])) return $dres;
        }
        return ['ok' => true, 'id' => $kasbon_id];
    } catch (Exception $e) {
        return ['ok' => false, 'error' => 'Gagal mencatat kasbon: ' . $e->getMessage()];
    }
}

/** Disburse a kasbon (status -> Dicairkan) and optionally record cash outflow in expenses. */
function hrd_kasbon_disburse(PDO $db, int $tenant_id, int $kasbon_id, int $actor_id, array $post): array {
    $disburse_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($post['disburse_date'] ?? ''))) ? trim((string)$post['disburse_date']) : date('Y-m-d');
    $account_id = intval($post['account_id'] ?? 0);
    $record_expense = !empty($post['record_expense']);

    if (function_exists('cash_accounts_ensure')) cash_accounts_ensure($db, $tenant_id);
    if ($account_id > 0) {
        $chk = $db->prepare("SELECT id FROM cash_accounts WHERE id = ? AND tenant_id = ? LIMIT 1");
        $chk->execute([$account_id, $tenant_id]);
        if (!$chk->fetchColumn()) $account_id = 0;
    }
    if ($account_id <= 0 && function_exists('cash_default_account_id')) {
        $account_id = cash_default_account_id($db, $tenant_id);
    }

    $in_tx = !$db->inTransaction();
    if ($in_tx) $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM hrd_cash_advances WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$kasbon_id, $tenant_id]);
        $k = $st->fetch(PDO::FETCH_ASSOC);
        if (!$k || !in_array($k['status'], ['Menunggu', 'Disetujui'], true)) {
            if ($in_tx) $db->rollBack();
            return ['ok' => false, 'error' => 'Kasbon tidak ditemukan atau sudah diproses.'];
        }

        $expense_id = null;
        if ($record_expense) {
            $desc = '[Kasbon #' . $kasbon_id . ' - ' . $k['employee_name'] . '] ' . $k['reason'];
            $db->prepare("INSERT INTO expenses (category, amount, description, date, created_by, tenant_id, account_id) VALUES (?, ?, ?, ?, ?, ?, ?)")
               ->execute(['Kasbon Karyawan', (float)$k['amount'], $desc, $disburse_date, $actor_id, $tenant_id, $account_id ?: null]);
            $expense_id = (int)$db->lastInsertId();
        }

        $now = date('Y-m-d H:i:s');
        $db->prepare("
            UPDATE hrd_cash_advances
            SET status = 'Dicairkan',
                approved_by = COALESCE(approved_by, ?),
                approved_at = COALESCE(approved_at, ?),
                disbursed_at = ?,
                payment_account_id = ?,
                expense_id = COALESCE(?, expense_id),
                updated_at = ?
            WHERE id = ? AND tenant_id = ?
        ")->execute([
            $actor_id, $now, $disburse_date . ' ' . date('H:i:s'),
            $account_id ?: null, $expense_id, $now, $kasbon_id, $tenant_id,
        ]);

        if ($in_tx) $db->commit();
        if (function_exists('cash_balances_flush')) cash_balances_flush();
        return ['ok' => true, 'expense_id' => $expense_id];
    } catch (Exception $e) {
        if ($in_tx && $db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'Gagal mencairkan kasbon: ' . $e->getMessage()];
    }
}

/** Record a repayment / salary deduction installment against an active kasbon. */
function hrd_kasbon_repay(PDO $db, int $tenant_id, int $kasbon_id, int $actor_id, array $post): array {
    $pay_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($post['payment_date'] ?? ''))) ? trim((string)$post['payment_date']) : date('Y-m-d');
    $amount = max(0.0, (float)preg_replace('/[^0-9.]/', '', str_replace(',', '.', (string)($post['amount'] ?? 0))));
    $method = in_array($post['method'] ?? '', ['Potong Gaji', 'Bayar Tunai', 'Transfer'], true) ? $post['method'] : 'Potong Gaji';
    $period_ym = preg_match('/^\d{4}-\d{2}$/', trim((string)($post['period_ym'] ?? ''))) ? trim((string)$post['period_ym']) : substr($pay_date, 0, 7);
    $notes = mb_substr(trim((string)($post['notes'] ?? '')), 0, 250);

    if ($amount <= 0) return ['ok' => false, 'error' => 'Nominal cicilan harus lebih dari Rp 0.'];

    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM hrd_cash_advances WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$kasbon_id, $tenant_id]);
        $k = $st->fetch(PDO::FETCH_ASSOC);
        if (!$k || $k['status'] !== 'Dicairkan') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'Kasbon belum dicairkan atau sudah lunas.'];
        }
        $rem = (float)$k['remaining_amount'];
        if ($amount > $rem + 0.01) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'Nominal cicilan melebihi sisa kasbon (Rp ' . number_format($rem, 0, ',', '.') . ').'];
        }
        if ($amount > $rem) $amount = $rem;

        $now = date('Y-m-d H:i:s');
        $db->prepare("
            INSERT INTO hrd_cash_advance_repayments (tenant_id, cash_advance_id, payment_date, amount, method, period_ym, notes, recorded_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$tenant_id, $kasbon_id, $pay_date, $amount, $method, $period_ym, $notes, $actor_id, $now]);

        $new_paid = round((float)$k['paid_amount'] + $amount, 2);
        $new_rem = max(0.0, round((float)$k['amount'] - $new_paid, 2));
        $new_status = ($new_rem <= 0.01) ? 'Lunas' : 'Dicairkan';
        if ($new_status === 'Lunas') $new_rem = 0.0;

        $db->prepare("
            UPDATE hrd_cash_advances
            SET paid_amount = ?, remaining_amount = ?, status = ?, updated_at = ?
            WHERE id = ? AND tenant_id = ?
        ")->execute([$new_paid, $new_rem, $new_status, $now, $kasbon_id, $tenant_id]);

        $db->commit();
        return ['ok' => true, 'paid_amount' => $new_paid, 'remaining_amount' => $new_rem, 'status' => $new_status];
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'Gagal mencatat cicilan kasbon: ' . $e->getMessage()];
    }
}

// =====================================================================
// LEMBUR KARYAWAN — PP NOMOR 35 TAHUN 2021 (PASAL 26–32) (v47)
// =====================================================================

/**
 * Calculate Indonesian statutory overtime pay per Pasal 31–32 PP 35/2021.
 * Base hourly rate = 1/173 × (Gaji Pokok + Tunjangan Tetap).
 * $day_type: 'weekday' | 'holiday' | 'holiday_short' (Sabtu/hari terpendek 5 jam pada sistem 6 hari kerja).
 */
function hrd_overtime_calc(float $monthly_fixed_wage, float $hours, string $day_type = 'weekday', int $work_days_system = 6): array {
    $hours = max(0.0, round($hours, 2));
    $monthly_fixed_wage = max(0.0, $monthly_fixed_wage);
    $work_days_system = ($work_days_system === 5) ? 5 : 6;
    $hourly_rate = $monthly_fixed_wage > 0 ? ($monthly_fixed_wage / 173.0) : 0.0;

    $points = 0.0;
    $rem = $hours;
    if ($day_type === 'holiday_short') {
        // Sistem 6 hari kerja, jatuh pada hari kerja terpendek (Sabtu): 5j×2, j6×3, j7-9×4
        $t1 = min($rem, 5.0); $points += $t1 * 2.0; $rem -= $t1;
        $t2 = min($rem, 1.0); $points += $t2 * 3.0; $rem -= $t2;
        if ($rem > 0) $points += $rem * 4.0;
        $day_label = 'Libur Resmi (Hari Terpendek / Sabtu)';
    } elseif ($day_type === 'holiday') {
        $first_cap = ($work_days_system === 5) ? 8.0 : 7.0;
        $t1 = min($rem, $first_cap); $points += $t1 * 2.0; $rem -= $t1;
        $t2 = min($rem, 1.0); $points += $t2 * 3.0; $rem -= $t2;
        if ($rem > 0) $points += $rem * 4.0;
        $day_label = 'Hari Libur / Istirahat Mingguan';
    } else {
        $day_type = 'weekday';
        $t1 = min($rem, 1.0); $points += $t1 * 1.5; $rem -= $t1;
        if ($rem > 0) $points += $rem * 2.0;
        $day_label = 'Hari Kerja Biasa';
    }

    $points = round($points, 2);
    $pay = round($hourly_rate * $points);
    return [
        'day_type' => $day_type,
        'day_label' => $day_label,
        'hourly_rate' => round($hourly_rate, 2),
        'multiplier_points' => $points,
        'overtime_pay' => $pay,
        'meal_required' => ($hours >= 4.0) ? 1 : 0,
    ];
}

/** Status badge metadata for overtime records. */
function hrd_overtime_status_meta(string $status): array {
    return [
        'Menunggu'  => ['label' => 'Menunggu',  'badge' => 'ui-badge-accent'],
        'Disetujui' => ['label' => 'Disetujui', 'badge' => 'ui-badge-signal'],
        'Ditolak'   => ['label' => 'Ditolak',   'badge' => 'ui-badge-danger'],
    ][$status] ?? ['label' => $status, 'badge' => 'ui-badge-muted'];
}

/** Count pending overtime requests for sidebar & tab badges. */
function hrd_pending_overtime_count(PDO $db, int $tenant_id): int {
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM hrd_overtimes WHERE tenant_id = ? AND status = 'Menunggu'");
        $st->execute([$tenant_id]);
        return (int)$st->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/** Sum weekday overtime hours in the ISO week containing $work_date (for 18h/week cap check). */
function hrd_overtime_weekly_weekday_hours(PDO $db, int $tenant_id, ?int $employee_id, ?int $user_id, string $work_date): float {
    $conds = [];
    $params = [$tenant_id];
    if ($employee_id && $employee_id > 0) { $conds[] = 'employee_id = ?'; $params[] = $employee_id; }
    if ($user_id && $user_id > 0) { $conds[] = 'user_id = ?'; $params[] = $user_id; }
    if (empty($conds)) return 0.0;
    $wk = hrd_iso_week_bounds($work_date);
    $params[] = $wk['start'];
    $params[] = $wk['end'];
    try {
        $st = $db->prepare("
            SELECT COALESCE(SUM(hours), 0) FROM hrd_overtimes
            WHERE tenant_id = ? AND (" . implode(' OR ', $conds) . ")
              AND day_type = 'weekday'
              AND status IN ('Menunggu', 'Disetujui')
              AND work_date BETWEEN ? AND ?
        ");
        $st->execute($params);
        return (float)$st->fetchColumn();
    } catch (Exception $e) {
        return 0.0;
    }
}

/** Monthly approved/pending overtime summary for one employee. */
function hrd_overtime_month_summary(PDO $db, int $tenant_id, ?int $employee_id, ?int $user_id = null, ?string $ym = null): array {
    $out = ['approved_count' => 0, 'approved_hours' => 0.0, 'approved_pay' => 0.0, 'pending_count' => 0];
    $conds = [];
    $params = [$tenant_id];
    if ($employee_id && $employee_id > 0) { $conds[] = 'employee_id = ?'; $params[] = $employee_id; }
    if ($user_id && $user_id > 0) { $conds[] = 'user_id = ?'; $params[] = $user_id; }
    if (empty($conds)) return $out;
    $ym = ($ym && preg_match('/^\d{4}-\d{2}$/', $ym)) ? $ym : date('Y-m');
    $params[] = $ym . '%';
    try {
        $st = $db->prepare("
            SELECT
                SUM(CASE WHEN status = 'Disetujui' THEN 1 ELSE 0 END) AS app_cnt,
                COALESCE(SUM(CASE WHEN status = 'Disetujui' THEN hours ELSE 0 END), 0) AS app_hrs,
                COALESCE(SUM(CASE WHEN status = 'Disetujui' THEN overtime_pay ELSE 0 END), 0) AS app_pay,
                SUM(CASE WHEN status = 'Menunggu' THEN 1 ELSE 0 END) AS pend_cnt
            FROM hrd_overtimes
            WHERE tenant_id = ? AND (" . implode(' OR ', $conds) . ") AND work_date LIKE ?
        ");
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['approved_count'] = (int)($row['app_cnt'] ?? 0);
        $out['approved_hours'] = round((float)($row['app_hrs'] ?? 0), 2);
        $out['approved_pay'] = (float)($row['app_pay'] ?? 0);
        $out['pending_count'] = (int)($row['pend_cnt'] ?? 0);
    } catch (Exception $e) {}
    return $out;
}

/** Create an overtime request/order validated against PP 35/2021 limits (4h/day, 18h/week). */
function hrd_overtime_create(PDO $db, int $tenant_id, array $data, int $actor_id, bool $auto_approve = false): array {
    $emp_id = !empty($data['employee_id']) ? max(0, intval($data['employee_id'])) : null;
    $user_id = !empty($data['user_id']) ? max(0, intval($data['user_id'])) : null;
    $emp_name = '';
    $wage_base = 0.0;
    $work_days_sys = 6;

    if ($emp_id) {
        $st = $db->prepare("SELECT * FROM hrd_employees WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$emp_id, $tenant_id]);
        $emp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$emp) return ['ok' => false, 'error' => 'Karyawan tidak ditemukan.'];
        $emp_name = (string)$emp['full_name'];
        if (!$user_id && !empty($emp['user_id'])) $user_id = (int)$emp['user_id'];
        $wage_base = (float)$emp['base_salary'] + (float)$emp['fixed_allowances'];
        $work_days_sys = ((int)($emp['work_days_system'] ?? 6) === 5) ? 5 : 6;
    } elseif ($user_id) {
        $emp = hrd_employee_find_by_user($db, $tenant_id, $user_id);
        if ($emp) {
            $emp_id = (int)$emp['id'];
            $emp_name = (string)$emp['full_name'];
            $wage_base = (float)$emp['base_salary'] + (float)$emp['fixed_allowances'];
            $work_days_sys = ((int)($emp['work_days_system'] ?? 6) === 5) ? 5 : 6;
        }
        if ($wage_base <= 0) {
            $ct = hrd_employee_active_contract($db, $tenant_id, $user_id);
            if ($ct) {
                $wage_base = (float)$ct['base_salary'] + (float)$ct['allowances'];
                $work_days_sys = ((int)($ct['work_days_system'] ?? 6) === 5) ? 5 : 6;
                if ($emp_name === '') $emp_name = (string)$ct['employee_name'];
            }
        }
    }
    if ($emp_name === '') return ['ok' => false, 'error' => 'Pilih karyawan terlebih dahulu.'];

    $work_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($data['work_date'] ?? ''))) ? trim((string)$data['work_date']) : date('Y-m-d');
    $day_type = in_array($data['day_type'] ?? '', ['weekday', 'holiday', 'holiday_short'], true) ? $data['day_type'] : 'weekday';
    $start_time = preg_match('/^\d{2}:\d{2}$/', trim((string)($data['start_time'] ?? ''))) ? trim((string)$data['start_time']) : '';
    $end_time = preg_match('/^\d{2}:\d{2}$/', trim((string)($data['end_time'] ?? ''))) ? trim((string)$data['end_time']) : '';

    $hours = 0.0;
    if (!empty($data['hours']) && is_numeric($data['hours'])) {
        $hours = round((float)$data['hours'], 2);
    } elseif ($start_time !== '' && $end_time !== '') {
        [$sh, $sm] = array_map('intval', explode(':', $start_time));
        [$eh, $em] = array_map('intval', explode(':', $end_time));
        $mins = ($eh * 60 + $em) - ($sh * 60 + $sm);
        if ($mins <= 0) $mins += 24 * 60; // overnight shift crossing midnight
        $hours = round($mins / 60.0, 2);
    }

    if ($hours < 0.5) return ['ok' => false, 'error' => 'Durasi lembur minimal 0,5 jam (30 menit).'];

    if ($day_type === 'weekday') {
        if ($hours > 4.0) {
            return ['ok' => false, 'error' => 'Sesuai Pasal 26 PP No. 35/2021, lembur pada hari kerja biasa maksimal 4 jam per hari.'];
        }
        $wk_hrs = hrd_overtime_weekly_weekday_hours($db, $tenant_id, $emp_id, $user_id, $work_date);
        if (($wk_hrs + $hours) > 18.0) {
            return ['ok' => false, 'error' => 'Total lembur hari kerja minggu ini akan melebihi batas 18 jam/minggu sesuai Pasal 26 PP No. 35/2021 (tercatat ' . $wk_hrs . ' jam).'];
        }
    } elseif ($day_type === 'holiday_short' && $hours > 9.0) {
        return ['ok' => false, 'error' => 'Lembur hari libur pada hari kerja terpendek maksimal 9 jam.'];
    } elseif ($day_type === 'holiday') {
        $max_h = ($work_days_sys === 5) ? 12.0 : 11.0;
        if ($hours > $max_h) {
            return ['ok' => false, 'error' => "Lembur hari libur maksimal $max_h jam sesuai sistem $work_days_sys hari kerja PP No. 35/2021."];
        }
    }

    $reason = mb_substr(trim((string)($data['reason'] ?? '')), 0, 500);
    if ($reason === '') return ['ok' => false, 'error' => 'Uraian pekerjaan / alasan lembur wajib diisi.'];
    $notes = mb_substr(trim((string)($data['notes'] ?? '')), 0, 250);

    $calc = hrd_overtime_calc($wage_base, $hours, $day_type, $work_days_sys);
    $status = $auto_approve ? 'Disetujui' : 'Menunggu';
    $now = date('Y-m-d H:i:s');

    try {
        $db->prepare("
            INSERT INTO hrd_overtimes (
                tenant_id, employee_id, user_id, employee_name, work_date, day_type,
                work_days_system, start_time, end_time, hours, monthly_wage_base,
                hourly_rate, multiplier_points, overtime_pay, meal_required,
                reason, status, approved_by, approved_at, notes, created_by, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $tenant_id, $emp_id, $user_id, $emp_name, $work_date, $calc['day_type'],
            $work_days_sys, $start_time ?: null, $end_time ?: null, $hours, $wage_base,
            $calc['hourly_rate'], $calc['multiplier_points'], $calc['overtime_pay'], $calc['meal_required'],
            $reason, $status, $auto_approve ? $actor_id : null, $auto_approve ? $now : null, $notes, $actor_id, $now, $now,
        ]);
        return ['ok' => true, 'id' => (int)$db->lastInsertId(), 'calc' => $calc];
    } catch (Exception $e) {
        return ['ok' => false, 'error' => 'Gagal menyimpan data lembur: ' . $e->getMessage()];
    }
}

/**
 * Single-source-of-truth monthly payslip & deduction estimator for an employee.
 * Combines fixed wage, attendance-based daily meal/transport, approved overtime,
 * Alpha (No Work, No Pay), lateness penalty & meal-cut, active kasbon (with
 * Pasal 65 PP 36/2021 50% cap), and statutory employee BPJS contributions.
 */
function hrd_employee_monthly_payslip_estimate(
    PDO $db,
    int $tenant_id,
    ?int $employee_id,
    ?int $user_id = null,
    ?string $ym = null,
    ?array $employee = null,
    ?array $contract = null
): array {
    $ym = ($ym && preg_match('/^\d{4}-\d{2}$/', $ym)) ? $ym : date('Y-m');
    $like = $ym . '%';

    if ($employee === null) {
        if ($employee_id && $employee_id > 0) {
            try {
                $st = $db->prepare("SELECT * FROM hrd_employees WHERE tenant_id = ? AND id = ? LIMIT 1");
                $st->execute([$tenant_id, $employee_id]);
                $employee = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Exception $e) {}
        } elseif ($user_id && $user_id > 0) {
            $employee = hrd_employee_find_by_user($db, $tenant_id, $user_id);
        }
    }
    if ($employee_id === null && $employee && !empty($employee['id'])) {
        $employee_id = (int)$employee['id'];
    }
    if ($user_id === null && $employee && !empty($employee['user_id'])) {
        $user_id = (int)$employee['user_id'];
    }
    if ($contract === null && $user_id && $user_id > 0) {
        $contract = hrd_employee_active_contract($db, $tenant_id, $user_id);
    }

    $hrd_cfg = hrd_settings_get($db, $tenant_id);
    $ct_has_wage = $contract !== null && ((float)($contract['base_salary'] ?? 0) > 0 || (float)($contract['allowances'] ?? 0) > 0);
    $emp_has_wage = $employee !== null && ((float)($employee['base_salary'] ?? 0) > 0 || (float)($employee['fixed_allowances'] ?? 0) > 0);

    if ($ct_has_wage) {
        $source = 'contract';
        $base_salary = (float)($contract['base_salary'] ?? 0);
        $fixed_allowances = (float)($contract['allowances'] ?? 0);
    } elseif ($emp_has_wage) {
        $source = 'employee';
        $base_salary = (float)($employee['base_salary'] ?? 0);
        $fixed_allowances = (float)($employee['fixed_allowances'] ?? 0);
    } else {
        $source = $contract !== null ? 'contract' : ($employee !== null ? 'employee' : 'none');
        $base_salary = 0.0;
        $fixed_allowances = 0.0;
    }

    $total_fixed_wage = round($base_salary + $fixed_allowances);

    $ct_meal = $contract !== null ? (float)($contract['meal_allowance_daily'] ?? 0) : 0.0;
    $emp_meal = $employee !== null ? (float)($employee['meal_allowance_daily'] ?? 0) : 0.0;
    $meal_daily = $ct_meal > 0 ? $ct_meal : $emp_meal;

    $ct_trans = $contract !== null ? (float)($contract['transport_allowance_daily'] ?? 0) : 0.0;
    $emp_trans = $employee !== null ? (float)($employee['transport_allowance_daily'] ?? 0) : 0.0;
    $transport_daily = $ct_trans > 0 ? $ct_trans : $emp_trans;

    $wds_raw = $contract !== null && isset($contract['work_days_system'])
        ? (int)$contract['work_days_system']
        : ($employee !== null && isset($employee['work_days_system']) ? (int)$employee['work_days_system'] : 6);
    $work_days_system = ($wds_raw === 5) ? 5 : 6;
    $absent_divisor = ($work_days_system === 5) ? 21 : 25;

    $late_tolerance_minutes = ($contract !== null && isset($contract['late_tolerance_minutes']) && $contract['late_tolerance_minutes'] !== null && $contract['late_tolerance_minutes'] !== '')
        ? (int)$contract['late_tolerance_minutes']
        : (int)($hrd_cfg['late_tolerance_minutes'] ?? 15);
    $late_penalty_amount = ($contract !== null && isset($contract['late_penalty_amount']) && $contract['late_penalty_amount'] !== null && $contract['late_penalty_amount'] !== '')
        ? max(0.0, (float)$contract['late_penalty_amount'])
        : 15000.0;
    $late_cut_meal = ($contract !== null && isset($contract['late_cut_meal']) && $contract['late_cut_meal'] !== null && $contract['late_cut_meal'] !== '')
        ? ((int)$contract['late_cut_meal'] !== 0)
        : true;

    $bpjs_kesehatan = $contract !== null && !empty($contract['bpjs_kesehatan']);
    $bpjs_ketenagakerjaan = $contract !== null && !empty($contract['bpjs_ketenagakerjaan']);

    // Monthly attendance breakdown
    $hadir_days = 0;
    $late_days = 0;
    $late_minutes_total = 0;
    $alpha_days = 0;
    $libur_days = 0;
    $cuti_days = 0;
    $izin_sakit_days = 0;
    $field_pending_days = 0;

    if ($user_id && $user_id > 0) {
        try {
            $st_a = $db->prepare("
                SELECT
                    SUM(CASE WHEN status = 'Hadir' THEN 1 ELSE 0 END) AS hadir_n,
                    SUM(CASE WHEN status = 'Terlambat' THEN 1 ELSE 0 END) AS late_n,
                    COALESCE(SUM(late_minutes), 0) AS late_min,
                    SUM(CASE WHEN status = 'Alpha' THEN 1 ELSE 0 END) AS alpha_n,
                    SUM(CASE WHEN status = 'Libur' THEN 1 ELSE 0 END) AS libur_n,
                    SUM(CASE WHEN status = 'Cuti' THEN 1 ELSE 0 END) AS cuti_n,
                    SUM(CASE WHEN status IN ('Izin','Sakit') THEN 1 ELSE 0 END) AS izin_n,
                    SUM(CASE WHEN is_field_duty = 1 AND field_verify_status = 'Menunggu' THEN 1 ELSE 0 END) AS field_pend_n
                FROM hrd_attendances
                WHERE tenant_id = ? AND user_id = ? AND work_date LIKE ?
            ");
            $st_a->execute([$tenant_id, $user_id, $like]);
            $arow = $st_a->fetch(PDO::FETCH_ASSOC) ?: [];
            $hadir_days = (int)($arow['hadir_n'] ?? 0);
            $late_days = (int)($arow['late_n'] ?? 0);
            $late_minutes_total = (int)($arow['late_min'] ?? 0);
            $alpha_days = (int)($arow['alpha_n'] ?? 0);
            $libur_days = (int)($arow['libur_n'] ?? 0);
            $cuti_days = (int)($arow['cuti_n'] ?? 0);
            $izin_sakit_days = (int)($arow['izin_n'] ?? 0);
            $field_pending_days = (int)($arow['field_pend_n'] ?? 0);
        } catch (Exception $e) {}
    }

    $present_days = $hadir_days + $late_days;

    // 1. Earnings
    $meal_eligible_days = $late_cut_meal ? $hadir_days : $present_days;
    $meal_cut_days = $late_cut_meal ? $late_days : 0;
    $meal_total = round($meal_daily * $meal_eligible_days);
    $meal_cut_value = round($meal_daily * $meal_cut_days);
    $transport_total = round($transport_daily * $present_days);

    $ot_sum = hrd_overtime_month_summary($db, $tenant_id, $employee_id, $user_id, $ym);
    $overtime_hours = (float)$ot_sum['approved_hours'];
    $overtime_pay = round((float)$ot_sum['approved_pay']);
    $overtime_count = (int)$ot_sum['approved_count'];
    $overtime_pending_count = (int)$ot_sum['pending_count'];

    $gross_earnings = round($total_fixed_wage + $meal_total + $transport_total + $overtime_pay);

    // 2. Deductions
    // 2a. No Work, No Pay (Alpha / Mangkir)
    $absent_rate_per_day = $base_salary > 0 ? round($base_salary / $absent_divisor) : 0.0;
    $absent_deduction = round($absent_rate_per_day * $alpha_days);

    // 2b. Disiplin (late fines) & Kasbon — subject to 50% cap (Pasal 65 PP 36/2021)
    $late_penalty_total = round($late_penalty_amount * $late_days);
    $kb_sum = hrd_kasbon_employee_summary($db, $tenant_id, $employee_id, $user_id);
    $kasbon_monthly = round((float)$kb_sum['monthly_deduction']);
    $kasbon_remaining = round((float)$kb_sum['total_remaining']);

    $capped_raw = round($late_penalty_total + $kasbon_monthly);
    $cap_50_limit = round($total_fixed_wage * 0.5);
    $cap_50_exceeded = ($cap_50_limit > 0 && $capped_raw > $cap_50_limit);
    $capped_applied = $cap_50_exceeded ? $cap_50_limit : $capped_raw;
    $cap_50_carryover = $cap_50_exceeded ? round($capped_raw - $cap_50_limit) : 0.0;

    // 2c. Statutory employee BPJS deductions (outside Pasal 65 50% cap)
    $bpjs_kes_emp = ($bpjs_kesehatan && $total_fixed_wage > 0) ? round(min($total_fixed_wage, 12000000.0) * 0.01) : 0.0;
    $bpjs_jht_emp = ($bpjs_ketenagakerjaan && $total_fixed_wage > 0) ? round($total_fixed_wage * 0.02) : 0.0;
    $bpjs_jp_emp = ($bpjs_ketenagakerjaan && $total_fixed_wage > 0) ? round(min($total_fixed_wage, 10547400.0) * 0.01) : 0.0;
    $bpjs_total_emp = round($bpjs_kes_emp + $bpjs_jht_emp + $bpjs_jp_emp);

    $total_deductions = round($absent_deduction + $capped_applied + $bpjs_total_emp);
    $net_take_home = max(0.0, round($gross_earnings - $total_deductions));

    return [
        'month' => $ym,
        'source' => $source,
        'base_salary' => $base_salary,
        'fixed_allowances' => $fixed_allowances,
        'total_fixed_wage' => $total_fixed_wage,
        'work_days_system' => $work_days_system,
        'absent_divisor' => $absent_divisor,
        'meal_daily' => $meal_daily,
        'transport_daily' => $transport_daily,
        'late_tolerance_minutes' => $late_tolerance_minutes,
        'late_penalty_amount' => $late_penalty_amount,
        'late_cut_meal' => $late_cut_meal,
        'hadir_days' => $hadir_days,
        'late_days' => $late_days,
        'late_minutes_total' => $late_minutes_total,
        'present_days' => $present_days,
        'alpha_days' => $alpha_days,
        'libur_days' => $libur_days,
        'cuti_days' => $cuti_days,
        'izin_sakit_days' => $izin_sakit_days,
        'field_pending_days' => $field_pending_days,
        'meal_eligible_days' => $meal_eligible_days,
        'meal_cut_days' => $meal_cut_days,
        'meal_cut_value' => $meal_cut_value,
        'meal_total' => $meal_total,
        'transport_total' => $transport_total,
        'overtime_hours' => $overtime_hours,
        'overtime_pay' => $overtime_pay,
        'overtime_count' => $overtime_count,
        'overtime_pending_count' => $overtime_pending_count,
        'gross_earnings' => $gross_earnings,
        'absent_rate_per_day' => $absent_rate_per_day,
        'absent_deduction' => $absent_deduction,
        'late_penalty_total' => $late_penalty_total,
        'kasbon_monthly' => $kasbon_monthly,
        'kasbon_remaining' => $kasbon_remaining,
        'capped_raw' => $capped_raw,
        'cap_50_limit' => $cap_50_limit,
        'cap_50_exceeded' => $cap_50_exceeded,
        'capped_applied' => $capped_applied,
        'cap_50_carryover' => $cap_50_carryover,
        'bpjs_kesehatan' => $bpjs_kesehatan,
        'bpjs_ketenagakerjaan' => $bpjs_ketenagakerjaan,
        'bpjs_kes_emp' => $bpjs_kes_emp,
        'bpjs_jht_emp' => $bpjs_jht_emp,
        'bpjs_jp_emp' => $bpjs_jp_emp,
        'bpjs_total_emp' => $bpjs_total_emp,
        'total_deductions' => $total_deductions,
        'net_take_home' => $net_take_home,
    ];
}

/** Count pending field-duty attendance records awaiting HRD verification. */
function hrd_pending_field_attendance_count(PDO $db, int $tenant_id): int {
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM hrd_attendances WHERE tenant_id = ? AND is_field_duty = 1 AND field_verify_status = 'Menunggu'");
        $st->execute([$tenant_id]);
        return (int)$st->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/** Badge label and UI class for field-duty attendance verification status. */
function hrd_field_verify_status_meta(string $status): array {
    return [
        'Menunggu'  => ['label' => 'Menunggu Verifikasi', 'badge' => 'ui-badge-accent'],
        'Disetujui' => ['label' => 'Terverifikasi',       'badge' => 'ui-badge-signal'],
        'Ditolak'   => ['label' => 'Ditolak',             'badge' => 'ui-badge-danger'],
    ][$status] ?? ['label' => $status, 'badge' => 'ui-badge-muted'];
}
