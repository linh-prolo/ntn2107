<?php
/**
 * Dịch vụ chấm công dùng chung cho API của app di động.
 * Quy tắc giống trang mobile/index.php: bắt buộc GPS + ảnh, kiểm tra phạm vi theo
 * phòng ban hoặc cấu hình chung, tính trễ / về sớm theo ca, cảnh báo dùng chung thiết bị.
 *
 * Mọi hàm trả về mảng ['ok' => bool, 'msg' => string, ...] và không in ra gì.
 */

function attSvcShiftAtDate(PDO $pdo, int $userId, string $date): ?array {
    try {
        $st = $pdo->prepare("
            SELECT ws.* FROM employee_shifts es
            JOIN work_shifts ws ON es.shift_id = ws.id
            WHERE es.user_id = ? AND es.effective_date <= ?
              AND (es.end_date IS NULL OR es.end_date >= ?)
            ORDER BY es.effective_date DESC LIMIT 1
        ");
        $st->execute([$userId, $date, $date]);
        $shift = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$shift) {
            $def = $pdo->query("SELECT * FROM work_shifts WHERE shift_code = 'HANHCHINH' AND is_active = 1 LIMIT 1");
            $shift = $def ? ($def->fetch(PDO::FETCH_ASSOC) ?: null) : null;
        }
        return $shift;
    } catch (Throwable $e) {
        return null;
    }
}

/** Mốc thời gian (Unix) sau đó một lượt vào chưa có giờ ra bị coi là quên chấm công ra. */
function attSvcResetThreshold(?array $shift, string $workDate): int {
    if ((int)($shift['is_night_shift'] ?? 0) === 1) {
        $endTime = $shift['end_time'] ?? null;
        if ($endTime) {
            $baseTs = strtotime($workDate . ' +1 day ' . $endTime);
            if ($baseTs !== false && $baseTs > 0) {
                return (int)($baseTs + 7200);
            }
        }
        return (int)strtotime($workDate . ' +1 day 08:00:00');
    }
    return (int)strtotime($workDate . ' 23:59:59');
}

function attSvcMarkMissingCheckout(PDO $pdo, int $logId): void {
    try {
        $pdo->prepare("
            UPDATE attendance_logs
            SET missing_checkout = 1,
                missing_checkout_note = 'Quên chấm công ra (tự động đánh dấu)',
                auto_closed_at = NOW()
            WHERE id = ? AND check_out IS NULL
        ")->execute([$logId]);
    } catch (Throwable $e) {
        error_log('attSvcMarkMissingCheckout failed: ' . $e->getMessage());
    }
}

function attSvcDistanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $r    = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * Lượt chấm công đang áp dụng cho "hôm nay": log của hôm nay, hoặc ca đêm hôm qua còn mở.
 */
function attSvcCurrentLog(PDO $pdo, int $userId): ?array {
    $today = date('Y-m-d');
    $st = $pdo->prepare("SELECT * FROM attendance_logs WHERE user_id = ? AND work_date = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$userId, $today]);
    $log = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($log) {
        return $log;
    }

    $st = $pdo->prepare("
        SELECT * FROM attendance_logs
        WHERE user_id = ?
          AND work_date = DATE_SUB(?, INTERVAL 1 DAY)
          AND check_in IS NOT NULL AND check_out IS NULL
          AND (missing_checkout = 0 OR missing_checkout IS NULL)
        ORDER BY id DESC LIMIT 1
    ");
    $st->execute([$userId, $today]);
    $yest = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$yest) {
        return null;
    }

    $shift = attSvcShiftAtDate($pdo, $userId, $yest['work_date']);
    if (time() <= attSvcResetThreshold($shift, $yest['work_date'])) {
        return $yest;
    }
    attSvcMarkMissingCheckout($pdo, (int)$yest['id']);
    return null;
}

/**
 * Kiểm tra vị trí có được phép chấm công không.
 * Trả về ['ok' => bool, 'msg' => string].
 */
function attSvcCheckLocation(PDO $pdo, array $user, float $lat, float $lng): array {
    try {
        $st = $pdo->query("SELECT * FROM attendance_location_settings LIMIT 1");
        $global = $st ? ($st->fetch(PDO::FETCH_ASSOC) ?: null) : null;
    } catch (Throwable $e) {
        $global = null;
    }

    $policy = null;
    $deptId = (int)($user['department_id'] ?? 0);
    if ($deptId > 0) {
        try {
            $st = $pdo->prepare("SELECT * FROM attendance_department_policies WHERE department_id = ? AND is_active = 1 LIMIT 1");
            $st->execute([$deptId]);
            $policy = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $policy = null;
        }
    }

    if ($policy) {
        if (($policy['location_mode'] ?? '') !== 'strict') {
            return ['ok' => true, 'msg' => ''];
        }
        $cLat   = $policy['latitude']      !== null ? (float)$policy['latitude']      : (float)($global['latitude']      ?? 0);
        $cLng   = $policy['longitude']     !== null ? (float)$policy['longitude']     : (float)($global['longitude']     ?? 0);
        $radius = $policy['radius_meters'] !== null ? (int)$policy['radius_meters']   : (int)($global['radius_meters']   ?? 200);
        $name   = ($policy['policy_name'] ?? '') !== '' ? $policy['policy_name'] : ($global['location_name'] ?? 'Công ty');
        $dist   = attSvcDistanceMeters($cLat, $cLng, $lat, $lng);
        if ($dist > $radius) {
            return ['ok' => false, 'msg' => "Phòng ban của bạn yêu cầu chấm công tại {$name}. Khoảng cách hiện tại: " . round($dist) . "m (cho phép trong {$radius}m)."];
        }
        return ['ok' => true, 'msg' => ''];
    }

    if ($global && (int)$global['is_enabled'] === 1) {
        $dist   = attSvcDistanceMeters((float)$global['latitude'], (float)$global['longitude'], $lat, $lng);
        $radius = (int)$global['radius_meters'];
        if ($dist > $radius) {
            return ['ok' => false, 'msg' => "Bạn chưa có mặt tại vị trí {$global['location_name']}. Khoảng cách hiện tại: " . round($dist) . "m (cho phép trong {$radius}m)."];
        }
    }
    return ['ok' => true, 'msg' => ''];
}

/** Nhãn vị trí lưu kèm lượt chấm công: verified / outside / unknown. */
function attSvcLocationFlag(PDO $pdo, float $lat, float $lng): string {
    try {
        $cfg = [];
        foreach ($pdo->query("SELECT config_key, config_value FROM company_location_config")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cfg[$row['config_key']] = $row['config_value'];
        }
        if (!isset($cfg['lat'], $cfg['lng'])) {
            return 'unknown';
        }
        $dist = attSvcDistanceMeters((float)$cfg['lat'], (float)$cfg['lng'], $lat, $lng);
        return $dist <= (float)($cfg['radius_meters'] ?? 500) ? 'verified' : 'outside';
    } catch (Throwable $e) {
        return 'unknown';
    }
}

/**
 * Chuẩn hóa ảnh chấm công: xoay theo EXIF, thu nhỏ cạnh dài còn tối đa 640px, nén JPEG.
 * Trả về dữ liệu JPEG hoặc null nếu ảnh không hợp lệ.
 */
function attSvcNormalizePhoto(string $binary): ?string {
    if (strlen($binary) < 1000 || strlen($binary) > 8_000_000) {
        return null;
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
        return null;
    }
    $info = @getimagesizefromstring($binary);
    if ($info === false || ($info['mime'] ?? '') !== 'image/jpeg') {
        return null;
    }
    $img = @imagecreatefromstring($binary);
    if ($img === false) {
        return null;
    }

    if (function_exists('exif_read_data')) {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($binary));
        $angle = match ((int)($exif['Orientation'] ?? 1)) { 3 => 180, 6 => -90, 8 => 90, default => 0 };
        if ($angle !== 0) {
            $rotated = imagerotate($img, $angle, 0);
            if ($rotated !== false) {
                imagedestroy($img);
                $img = $rotated;
            }
        }
    }

    $w = imagesx($img);
    $h = imagesy($img);
    $max = 640;
    if (max($w, $h) > $max) {
        $scale = $max / max($w, $h);
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $small = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($small, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img);
        $img = $small;
    }

    ob_start();
    imagejpeg($img, null, 80);
    $out = ob_get_clean();
    imagedestroy($img);

    return ($out === false || strlen($out) < 1000) ? null : $out;
}

/**
 * Ghi nhận chấm công vào / ra.
 *
 * @param array  $user     ['id','full_name','employee_code','department_id']
 * @param string $action   'check_in' | 'check_out'
 * @param string $photoJpeg Dữ liệu ảnh JPEG gốc (chưa xử lý)
 * @return array ['ok' => bool, 'msg' => string, 'warning' => bool]
 */
function attSvcPunch(PDO $pdo, array $user, string $action, ?float $lat, ?float $lng, string $photoJpeg, ?string $deviceId, string $ip): array {
    $fail = static fn(string $msg): array => ['ok' => false, 'msg' => $msg, 'warning' => false];

    if (!in_array($action, ['check_in', 'check_out'], true)) {
        return $fail('Yêu cầu chấm công không hợp lệ.');
    }
    if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        return $fail('Không thể chấm công: vui lòng bật định vị (GPS) và cho phép ứng dụng truy cập vị trí.');
    }

    $userId = (int)$user['id'];
    $today  = date('Y-m-d');
    $now    = date('Y-m-d H:i:s');

    $loc = attSvcCheckLocation($pdo, $user, $lat, $lng);
    if (!$loc['ok']) {
        return $fail($loc['msg']);
    }

    if ($deviceId !== null && !preg_match('/^[0-9a-f]{64}$/', $deviceId)) {
        $deviceId = null;
    }

    // ── Xác định trạng thái trước khi lưu ảnh, để không tạo ảnh thừa ──────────
    $existing = null;
    $openLog  = null;
    if ($action === 'check_in') {
        $st = $pdo->prepare("
            SELECT * FROM attendance_logs
            WHERE user_id = ? AND check_in IS NOT NULL AND check_out IS NULL
              AND (missing_checkout = 0 OR missing_checkout IS NULL)
              AND work_date < ?
            ORDER BY work_date DESC LIMIT 1
        ");
        $st->execute([$userId, $today]);
        $prior = $st->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            $priorShift = attSvcShiftAtDate($pdo, $userId, $prior['work_date']);
            if (time() <= attSvcResetThreshold($priorShift, $prior['work_date'])) {
                $name = $priorShift['shift_name'] ?? 'ca trước';
                return $fail("Bạn chưa chấm công ra {$name} ngày " . date('d/m/Y', strtotime($prior['work_date'])) . '. Vui lòng chấm công ra trước.');
            }
            attSvcMarkMissingCheckout($pdo, (int)$prior['id']);
        }

        $st = $pdo->prepare("SELECT id, check_in FROM attendance_logs WHERE user_id = ? AND work_date = ?");
        $st->execute([$userId, $today]);
        $existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($existing && !empty($existing['check_in'])) {
            return $fail('Bạn đã chấm công vào hôm nay lúc ' . date('H:i', strtotime($existing['check_in'])) . '.');
        }
    } else {
        $st = $pdo->prepare("
            SELECT id, check_in, work_date FROM attendance_logs
            WHERE user_id = ? AND check_in IS NOT NULL AND check_out IS NULL
              AND work_date >= DATE_SUB(?, INTERVAL 1 DAY) AND work_date <= ?
            ORDER BY check_in DESC LIMIT 1
        ");
        $st->execute([$userId, $today, $today]);
        $openLog = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$openLog) {
            return $fail('Không tìm thấy lượt chấm công vào đang mở nên chưa ghi nhận giờ ra. Vui lòng báo quản lý để bổ sung công.');
        }
    }

    // ── Ảnh ───────────────────────────────────────────────────────────────────
    $jpeg = attSvcNormalizePhoto($photoJpeg);
    if ($jpeg === null) {
        return $fail('Ảnh chụp không hợp lệ. Vui lòng chụp lại.');
    }
    $root      = dirname(__DIR__);
    $uploadDir = $root . '/uploads/attendance/' . $today . '/';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        return $fail('Không thể tạo thư mục lưu ảnh. Liên hệ quản trị viên.');
    }
    $filename = $userId . '_' . ($action === 'check_in' ? 'in' : 'out') . '_' . date('Ymd_His') . '.jpg';
    if (file_put_contents($uploadDir . $filename, $jpeg) === false) {
        return $fail('Không thể lưu ảnh. Liên hệ quản trị viên.');
    }
    $photoPath = '/erp/uploads/attendance/' . $today . '/' . $filename;

    $flag    = attSvcLocationFlag($pdo, $lat, $lng);
    $flagMsg = match ($flag) { 'verified' => ' Vị trí đã xác minh.', 'outside' => ' Ngoài phạm vi công ty.', default => '' };

    if ($action === 'check_in') {
        // Thiết bị đã được nhân viên khác dùng trong ngày?
        $sameDeviceUsers = [];
        if ($deviceId) {
            try {
                $st = $pdo->prepare("
                    SELECT al.user_id, u.full_name, u.employee_code
                    FROM attendance_logs al JOIN users u ON u.id = al.user_id
                    WHERE al.device_id = ? AND al.work_date = ? AND al.user_id != ? AND al.check_in IS NOT NULL
                ");
                $st->execute([$deviceId, $today, $userId]);
                $sameDeviceUsers = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                error_log('attSvc device check: ' . $e->getMessage());
            }
        }
        $sameDeviceAlert = empty($sameDeviceUsers) ? 0 : 1;

        $isLate = 0;
        $lateMinutes = 0;
        $shift = attSvcShiftAtDate($pdo, $userId, $today);
        if ($shift) {
            $shiftStart = strtotime($today . ' ' . $shift['start_time']);
            $threshold  = $shiftStart + ((int)($shift['late_threshold'] ?? 0)) * 60;
            if (strtotime($now) > $threshold) {
                $isLate = 1;
                $lateMinutes = (int)((strtotime($now) - $shiftStart) / 60);
            }
        }

        try {
            if ($existing) {
                $pdo->prepare("UPDATE attendance_logs
                    SET check_in = ?, source = 'mobile', check_in_ip = ?, check_in_lat = ?, check_in_lng = ?,
                        check_in_location_flag = ?, device_id = ?, same_device_alert = ?, check_in_photo = ?,
                        is_late = ?, late_minutes = ?
                    WHERE id = ? AND check_in IS NULL")
                    ->execute([$now, $ip, $lat, $lng, $flag, $deviceId, $sameDeviceAlert, $photoPath, $isLate, $lateMinutes, $existing['id']]);
            } else {
                $pdo->prepare("INSERT INTO attendance_logs
                    (user_id, check_in, work_date, source, check_in_ip, check_in_lat, check_in_lng,
                     check_in_location_flag, device_id, same_device_alert, check_in_photo, is_late, late_minutes)
                    VALUES (?, ?, ?, 'mobile', ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$userId, $now, $today, $ip, $lat, $lng, $flag, $deviceId, $sameDeviceAlert, $photoPath, $isLate, $lateMinutes]);
            }
        } catch (Throwable $e) {
            error_log('attSvc check_in failed: ' . $e->getMessage());
            @unlink($uploadDir . $filename);
            return $fail('Chấm công vào ca KHÔNG thành công do lỗi hệ thống. Vui lòng thử lại hoặc báo quản lý.');
        }

        if ($sameDeviceAlert) {
            try {
                $others = implode(', ', array_map(static fn($u) => $u['full_name'] . ' (' . $u['employee_code'] . ')', $sameDeviceUsers));
                $msg = 'Cảnh báo chấm công hộ: ' . $user['full_name'] . ' (' . ($user['employee_code'] ?? '') . ") dùng cùng thiết bị với {$others} ngày " . date('d/m/Y') . '.';
                $mgrs = $pdo->query("
                    SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
                    WHERE r.name IN ('director', 'manager', 'accountant') AND u.is_active = 1
                ")->fetchAll(PDO::FETCH_COLUMN);
                $ins = $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, reference_id, created_at)
                    VALUES (?, '⚠️ Nghi vấn chấm công hộ', ?, 'same_device_alert', ?, NOW())");
                foreach ($mgrs as $mgr) {
                    $ins->execute([$mgr, $msg, $userId]);
                }
                $ids = array_column($sameDeviceUsers, 'user_id');
                $ph  = implode(',', array_fill(0, count($ids), '?'));
                $pdo->prepare("UPDATE attendance_logs SET same_device_alert = 1 WHERE work_date = ? AND user_id IN ($ph)")
                    ->execute(array_merge([$today], $ids));
            } catch (Throwable $e) {
                error_log('attSvc same_device_alert: ' . $e->getMessage());
            }
            return ['ok' => true, 'warning' => true,
                'msg' => 'Đã chấm công vào lúc ' . date('H:i') . '. Cảnh báo: thiết bị này đã được nhân viên khác dùng để chấm công hôm nay, quản lý đã được thông báo.'];
        }

        $lateMsg = $isLate ? " Trễ {$lateMinutes} phút." : '';
        return ['ok' => true, 'warning' => (bool)$isLate, 'msg' => 'Chấm công vào ca thành công lúc ' . date('H:i') . '.' . $lateMsg . $flagMsg];
    }

    // ── check_out ─────────────────────────────────────────────────────────────
    $earlyLeave = 0;
    $earlyMinutes = 0;
    $shift = attSvcShiftAtDate($pdo, $userId, $openLog['work_date']);
    if ($shift && !empty($shift['start_time']) && !empty($shift['end_time'])) {
        $shiftEnd = strtotime($openLog['work_date'] . ' ' . $shift['end_time']);
        if ($shift['end_time'] < $shift['start_time']) {
            $shiftEnd += 86400;
        }
        $diff = $shiftEnd - strtotime($now);
        if ($diff >= 60) {
            $earlyLeave = 1;
            $earlyMinutes = (int)($diff / 60);
        }
    }

    try {
        $st = $pdo->prepare("UPDATE attendance_logs
            SET check_out = ?, work_hours = ROUND(TIMESTAMPDIFF(MINUTE, check_in, ?) / 60, 2),
                early_leave = ?, early_leave_minutes = ?,
                check_out_ip = ?, check_out_lat = ?, check_out_lng = ?, check_out_location_flag = ?, check_out_photo = ?
            WHERE id = ? AND check_out IS NULL");
        $st->execute([$now, $now, $earlyLeave, $earlyMinutes, $ip, $lat, $lng, $flag, $photoPath, $openLog['id']]);
        if ($st->rowCount() === 0) {
            @unlink($uploadDir . $filename);
            return $fail('Lượt chấm công này đã có giờ ra.');
        }
    } catch (Throwable $e) {
        error_log('attSvc check_out failed: ' . $e->getMessage());
        @unlink($uploadDir . $filename);
        return $fail('Chấm công ra ca KHÔNG thành công do lỗi hệ thống. Vui lòng thử lại hoặc báo quản lý.');
    }

    $earlyMsg = $earlyLeave ? " Về sớm {$earlyMinutes} phút." : '';
    return ['ok' => true, 'warning' => (bool)$earlyLeave, 'msg' => 'Chấm công ra ca thành công lúc ' . date('H:i') . '.' . $earlyMsg . $flagMsg];
}
