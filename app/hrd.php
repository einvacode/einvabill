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
    $now = date('Y-m-d H:i:s');

    try {
        $st = $db->prepare("
            INSERT INTO hrd_settings (
                tenant_id, work_start, work_end, late_tolerance_minutes,
                require_face_photo, require_gps, office_lat, office_lng,
                office_radius_m, work_days, signer_name, signer_title,
                default_weekly_off, default_annual_leave, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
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
                updated_at = excluded.updated_at
        ");
        $st->execute([
            $tenant_id, $work_start, $work_end, $tolerance,
            $require_face, $require_gps, $office_lat, $office_lng,
            $office_radius, $work_days, $signer_name, $signer_title,
            $default_weekly_off, $default_annual_leave, $now,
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
        $diff = $start_dt->diff($end_dt);
        $duration_months = ($diff->y * 12) + $diff->m + ($diff->d > 0 ? 1 : 0);
        if ($duration_months > 60) {
            $duration_months = 60;
        }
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
            'work_hours' => trim((string)($data['work_hours'] ?? '')) ?: 'Senin - Sabtu, 08:00 - 17:00 WIB (40 jam/minggu sesuai PP 35/2021)',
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
