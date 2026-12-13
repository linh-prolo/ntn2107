<?php
/**
 * Bot báo cáo: tự kiểm tra dữ liệu ERP theo các quy tắc cố định và lập báo cáo
 * (chấm công & nhân sự, lương, hóa đơn & công nợ, kho & sản xuất).
 *
 * - botBuildReport(): thu thập số liệu, trả về cấu trúc báo cáo.
 * - botRun(): lập báo cáo, lưu vào bảng bot_reports và gửi email nếu được bật.
 * - Xem báo cáo tại modules/reports/bot.php; chạy định kỳ bằng cron/report_bot.php.
 *
 * Mỗi phép kiểm tra chạy độc lập: một truy vấn lỗi không làm hỏng cả báo cáo.
 */

function botEnsureSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS bot_reports (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            report_type  VARCHAR(20) NOT NULL,
            period_from  DATE NOT NULL,
            period_to    DATE NOT NULL,
            title        VARCHAR(200) NOT NULL,
            alert_count  INT NOT NULL DEFAULT 0,
            data         LONGTEXT NOT NULL,
            created_by   INT NULL,
            created_at   DATETIME NOT NULL,
            emailed_at   DATETIME NULL,
            email_error  VARCHAR(255) NULL,
            KEY idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS bot_settings (
            setting_key   VARCHAR(50) PRIMARY KEY,
            setting_value TEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function botDefaults(): array {
    return [
        'email_enabled'    => '0',
        'email_recipients' => '',
        'email_mode'       => 'always',   // always | alerts_only
        'email_from'       => '',
        'late_alert_times' => '3',        // số lần trễ trong kỳ để đưa vào cảnh báo
        'payroll_change_pct' => '15',     // % thay đổi tổng lương so với kỳ trước để cảnh báo
        'pending_days'     => '2',        // đơn chờ duyệt quá số ngày này thì cảnh báo
    ];
}

function botSettings(PDO $pdo): array {
    $out = botDefaults();
    foreach ($pdo->query("SELECT setting_key, setting_value FROM bot_settings")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (array_key_exists($row['setting_key'], $out)) {
            $out[$row['setting_key']] = (string)$row['setting_value'];
        }
    }
    return $out;
}

function botSaveSettings(PDO $pdo, array $values): void {
    $st = $pdo->prepare("INSERT INTO bot_settings (setting_key, setting_value) VALUES (?, ?)
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    foreach (botDefaults() as $key => $_) {
        if (array_key_exists($key, $values)) {
            $st->execute([$key, (string)$values[$key]]);
        }
    }
}

/** Chạy một phép kiểm tra; lỗi được ghi log và trả về giá trị mặc định. */
function botSafe(callable $fn, $default = null) {
    try {
        return $fn();
    } catch (Throwable $e) {
        error_log('report bot check failed: ' . $e->getMessage());
        return $default;
    }
}

function botMoney($v): string {
    return number_format((float)$v, 0, ',', '.') . ' ₫';
}

function botNum($v): string {
    $f = (float)$v;
    return rtrim(rtrim(number_format($f, 1, ',', '.'), '0'), ',');
}

function botDate(?string $d): string {
    return $d ? date('d/m/Y', strtotime($d)) : '';
}

/**
 * Lập báo cáo.
 * @param string $type 'daily' (ngày hôm qua + tình trạng hiện tại) hoặc 'weekly' (7 ngày gần nhất)
 */
function botBuildReport(PDO $pdo, string $type, ?string $today = null): array {
    $today = $today ?: date('Y-m-d');
    $cfg   = botSettings($pdo);
    if ($type === 'weekly') {
        $from  = date('Y-m-d', strtotime($today . ' -7 days'));
        $to    = date('Y-m-d', strtotime($today . ' -1 day'));
        $title = 'Báo cáo tuần ' . botDate($from) . ' – ' . botDate($to);
    } else {
        $type  = 'daily';
        $from  = $to = date('Y-m-d', strtotime($today . ' -1 day'));
        $title = 'Báo cáo ngày ' . botDate($to);
    }

    $sections = [
        botSectionAttendance($pdo, $from, $to, $today, $cfg),
        botSectionPayroll($pdo, $today, $cfg),
        botSectionInvoices($pdo, $from, $to, $today),
        botSectionStockProduction($pdo, $today),
    ];

    $alertCount = 0;
    foreach ($sections as $s) {
        $alertCount += count($s['alerts']);
    }

    return [
        'type'        => $type,
        'title'       => $title,
        'period_from' => $from,
        'period_to'   => $to,
        'generated'   => date('Y-m-d H:i:s'),
        'alert_count' => $alertCount,
        'sections'    => $sections,
    ];
}

function botNewSection(string $key, string $title): array {
    return ['key' => $key, 'title' => $title, 'metrics' => [], 'alerts' => [], 'tables' => []];
}

// ── 1. Chấm công & nhân sự ──────────────────────────────────────────────────
function botSectionAttendance(PDO $pdo, string $from, string $to, string $today, array $cfg): array {
    $s = botNewSection('attendance', 'Chấm công & nhân sự');
    $isRange = $from !== $to;

    $active = (int)botSafe(fn() => $pdo->query("SELECT COUNT(*) FROM users WHERE is_active = 1")->fetchColumn(), 0);
    $s['metrics'][] = ['label' => 'Nhân viên đang làm việc', 'value' => (string)$active];

    $agg = botSafe(function () use ($pdo, $from, $to) {
        $st = $pdo->prepare("
            SELECT COUNT(DISTINCT user_id) AS people,
                   COUNT(*) AS logs,
                   SUM(is_late = 1) AS late_logs,
                   SUM(check_in IS NOT NULL AND check_out IS NULL) AS missing_out,
                   SUM(same_device_alert = 1) AS same_device
            FROM attendance_logs WHERE work_date BETWEEN ? AND ?
        ");
        $st->execute([$from, $to]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }, []);
    if ($agg) {
        $s['metrics'][] = ['label' => $isRange ? 'Lượt chấm công trong kỳ' : 'Số người chấm công', 'value' => (string)(int)($isRange ? $agg['logs'] : $agg['people'])];
        $s['metrics'][] = ['label' => 'Lượt đi trễ', 'value' => (string)(int)$agg['late_logs']];
        $s['metrics'][] = ['label' => 'Lượt quên chấm công ra', 'value' => (string)(int)$agg['missing_out']];
        if ((int)$agg['missing_out'] > 0) {
            $s['alerts'][] = ['level' => 'warning', 'text' => (int)$agg['missing_out'] . ' lượt quên chấm công ra: các ngày này đang tính 0 công cho tới khi được bổ sung giờ ra.'];
        }
        if ((int)$agg['same_device'] > 0) {
            $s['alerts'][] = ['level' => 'danger', 'text' => (int)$agg['same_device'] . ' lượt chấm công bị nghi chấm hộ (nhiều nhân viên dùng chung một thiết bị).'];
        }
    }

    // Vắng mặt không phép (chỉ tính cho báo cáo ngày, bỏ Chủ nhật và ngày lễ)
    if (!$isRange) {
        $absent = botSafe(function () use ($pdo, $to) {
            if ((int)date('w', strtotime($to)) === 0) return null;
            $h = $pdo->prepare("SELECT COUNT(*) FROM holidays WHERE holiday_date = ?");
            $h->execute([$to]);
            if ((int)$h->fetchColumn() > 0) return null;
            $st = $pdo->prepare("
                SELECT u.full_name, u.employee_code, d.name AS dept
                FROM users u
                LEFT JOIN departments d ON d.id = u.department_id
                WHERE u.is_active = 1
                  AND NOT EXISTS (SELECT 1 FROM attendance_logs al WHERE al.user_id = u.id AND al.work_date = ?)
                  AND NOT EXISTS (SELECT 1 FROM leave_requests lr WHERE lr.user_id = u.id AND lr.status = 'approved' AND ? BETWEEN lr.start_date AND lr.end_date)
                ORDER BY d.name, u.full_name
            ");
            $st->execute([$to, $to]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        });
        if (is_array($absent)) {
            $s['metrics'][] = ['label' => 'Không chấm công, không có đơn nghỉ', 'value' => (string)count($absent)];
            if ($absent) {
                $s['tables'][] = [
                    'title'   => 'Không chấm công ngày ' . botDate($to) . ' và không có đơn nghỉ được duyệt',
                    'columns' => ['Mã NV', 'Họ tên', 'Phòng ban'],
                    'rows'    => array_map(fn($r) => [$r['employee_code'], $r['full_name'], $r['dept'] ?? ''], array_slice($absent, 0, 40)),
                    'more'    => max(0, count($absent) - 40),
                ];
            }
        }
    }

    // Người đi trễ nhiều
    $late = botSafe(function () use ($pdo, $from, $to) {
        $st = $pdo->prepare("
            SELECT u.employee_code, u.full_name, COUNT(*) AS times, SUM(al.late_minutes) AS minutes
            FROM attendance_logs al JOIN users u ON u.id = al.user_id
            WHERE al.work_date BETWEEN ? AND ? AND al.is_late = 1
            GROUP BY u.id ORDER BY times DESC, minutes DESC LIMIT 10
        ");
        $st->execute([$from, $to]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }, []);
    if ($late) {
        $s['tables'][] = [
            'title'   => 'Đi trễ nhiều nhất',
            'columns' => ['Mã NV', 'Họ tên', 'Số lần', 'Tổng phút'],
            'rows'    => array_map(fn($r) => [$r['employee_code'], $r['full_name'], (int)$r['times'], (int)$r['minutes']], $late),
        ];
        if ($isRange) {
            $limit = max(1, (int)$cfg['late_alert_times']);
            $many  = array_filter($late, fn($r) => (int)$r['times'] >= $limit);
            if ($many) {
                $s['alerts'][] = ['level' => 'warning', 'text' => count($many) . " nhân viên đi trễ từ {$limit} lần trở lên trong kỳ."];
            }
        }
    }

    // Đơn chờ duyệt
    $days = max(0, (int)$cfg['pending_days']);
    foreach ([['leave_requests', 'đơn nghỉ phép'], ['overtime_requests', 'đơn tăng ca']] as [$table, $label]) {
        $row = botSafe(function () use ($pdo, $table, $days) {
            $st = $pdo->prepare("SELECT COUNT(*) AS total, SUM(created_at < DATE_SUB(NOW(), INTERVAL ? DAY)) AS old FROM {$table} WHERE status = 'pending'");
            $st->execute([$days]);
            return $st->fetch(PDO::FETCH_ASSOC);
        }, null);
        if ($row) {
            $s['metrics'][] = ['label' => ucfirst($label) . ' chờ duyệt', 'value' => (string)(int)$row['total']];
            if ((int)$row['old'] > 0) {
                $s['alerts'][] = ['level' => 'warning', 'text' => (int)$row['old'] . " {$label} đã chờ duyệt quá {$days} ngày."];
            }
        }
    }
    return $s;
}

// ── 2. Lương ────────────────────────────────────────────────────────────────
function botSectionPayroll(PDO $pdo, string $today, array $cfg): array {
    $s = botNewSection('payroll', 'Lương');
    $statusLabel = ['draft' => 'Nháp', 'submitted' => 'Chờ duyệt', 'approved' => 'Đã duyệt', 'locked' => 'Đã khóa'];

    $periods = botSafe(fn() => $pdo->query("
        SELECT pp.id, pp.period_month, pp.period_year, pp.status,
               COUNT(ps.id) AS slips, COALESCE(SUM(ps.net_salary), 0) AS net, COALESCE(SUM(ps.gross_salary), 0) AS gross,
               SUM(ps.net_salary <= 0) AS non_positive
        FROM payroll_periods pp LEFT JOIN payroll_slips ps ON ps.period_id = pp.id
        GROUP BY pp.id ORDER BY pp.period_year DESC, pp.period_month DESC LIMIT 3
    ")->fetchAll(PDO::FETCH_ASSOC), []);

    if (!$periods) {
        $s['metrics'][] = ['label' => 'Kỳ lương', 'value' => 'Chưa có dữ liệu'];
        return $s;
    }

    $cur = $periods[0];
    $name = 'Tháng ' . (int)$cur['period_month'] . '/' . (int)$cur['period_year'];
    $s['metrics'][] = ['label' => 'Kỳ lương mới nhất', 'value' => $name . ' (' . ($statusLabel[$cur['status']] ?? $cur['status']) . ')'];
    $s['metrics'][] = ['label' => 'Số phiếu lương', 'value' => (string)(int)$cur['slips']];
    $s['metrics'][] = ['label' => 'Tổng thực nhận', 'value' => botMoney($cur['net'])];

    // Tháng trước chưa chốt sau ngày 5
    $prevMonth = (int)date('n', strtotime($today . ' first day of last month'));
    $prevYear  = (int)date('Y', strtotime($today . ' first day of last month'));
    $prev = null;
    foreach ($periods as $p) {
        if ((int)$p['period_month'] === $prevMonth && (int)$p['period_year'] === $prevYear) $prev = $p;
    }
    if ((int)date('j', strtotime($today)) > 5) {
        if (!$prev) {
            $s['alerts'][] = ['level' => 'warning', 'text' => "Chưa tạo kỳ lương tháng {$prevMonth}/{$prevYear}."];
        } elseif (!in_array($prev['status'], ['approved', 'locked'], true)) {
            $s['alerts'][] = ['level' => 'warning', 'text' => "Kỳ lương tháng {$prevMonth}/{$prevYear} vẫn ở trạng thái " . ($statusLabel[$prev['status']] ?? $prev['status']) . ', chưa được duyệt.'];
        }
    }

    if ((int)$cur['non_positive'] > 0) {
        $s['alerts'][] = ['level' => 'warning', 'text' => (int)$cur['non_positive'] . " phiếu lương {$name} có thực nhận bằng 0 hoặc âm."];
    }

    $missing = (int)botSafe(function () use ($pdo, $cur) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE u.is_active = 1 AND NOT EXISTS (SELECT 1 FROM payroll_slips ps WHERE ps.period_id = ? AND ps.user_id = u.id)");
        $st->execute([$cur['id']]);
        return $st->fetchColumn();
    }, 0);
    if ($missing > 0 && (int)$cur['slips'] > 0) {
        $s['alerts'][] = ['level' => 'info', 'text' => "{$missing} nhân viên đang làm việc chưa có phiếu lương trong kỳ {$name}."];
    }

    // So với kỳ liền trước
    if (isset($periods[1]) && (float)$periods[1]['net'] > 0 && (int)$cur['slips'] > 0) {
        $old = (float)$periods[1]['net'];
        $pct = ((float)$cur['net'] - $old) / $old * 100;
        $s['metrics'][] = ['label' => 'So với kỳ trước', 'value' => ($pct >= 0 ? '+' : '') . number_format($pct, 1, ',', '.') . '%'];
        if (abs($pct) >= max(1, (float)$cfg['payroll_change_pct'])) {
            $s['alerts'][] = ['level' => 'warning', 'text' => 'Tổng thực nhận ' . $name . ' thay đổi ' . number_format($pct, 1, ',', '.') . '% so với kỳ trước (' . botMoney($old) . ' → ' . botMoney($cur['net']) . ').'];
        }
    }
    return $s;
}

// ── 3. Hóa đơn & công nợ ────────────────────────────────────────────────────
function botSectionInvoices(PDO $pdo, string $from, string $to, string $today): array {
    $s = botNewSection('invoices', 'Hóa đơn & công nợ');

    $rev = botSafe(function () use ($pdo, $from, $to) {
        $st = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(total_amount), 0) AS total FROM invoices WHERE invoice_date BETWEEN ? AND ? AND status NOT IN ('draft', 'cancelled')");
        $st->execute([$from, $to]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }, null);
    if ($rev) {
        $s['metrics'][] = ['label' => 'Hóa đơn phát sinh trong kỳ', 'value' => (int)$rev['n'] . ' hóa đơn, ' . botMoney($rev['total'])];
    }

    $paid = botSafe(function () use ($pdo, $from, $to) {
        $st = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date BETWEEN ? AND ?");
        $st->execute([$from, $to]);
        return $st->fetchColumn();
    }, null);
    if ($paid !== null) {
        $s['metrics'][] = ['label' => 'Tiền thu được trong kỳ', 'value' => botMoney($paid)];
    }

    $open = botSafe(fn() => $pdo->query("
        SELECT i.invoice_no, i.invoice_date, i.due_date, c.customer_name,
               i.total_amount - COALESCE(p.paid, 0) AS outstanding
        FROM invoices i
        LEFT JOIN customers c ON c.id = i.customer_id
        LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid FROM payments GROUP BY invoice_id) p ON p.invoice_id = i.id
        WHERE i.status IN ('unpaid', 'partial')
        HAVING outstanding > 0
        ORDER BY outstanding DESC
    ")->fetchAll(PDO::FETCH_ASSOC), null);

    if (is_array($open)) {
        $totalOut = array_sum(array_column($open, 'outstanding'));
        $s['metrics'][] = ['label' => 'Công nợ phải thu', 'value' => count($open) . ' hóa đơn, ' . botMoney($totalOut)];

        $overdue = array_values(array_filter($open, fn($r) => !empty($r['due_date']) && $r['due_date'] < $today));
        $overdueSum = array_sum(array_column($overdue, 'outstanding'));
        $s['metrics'][] = ['label' => 'Trong đó quá hạn', 'value' => count($overdue) . ' hóa đơn, ' . botMoney($overdueSum)];
        if ($overdue) {
            $s['alerts'][] = ['level' => 'danger', 'text' => count($overdue) . ' hóa đơn quá hạn thanh toán, tổng ' . botMoney($overdueSum) . '.'];
            usort($overdue, fn($a, $b) => strcmp($a['due_date'], $b['due_date']));
            $s['tables'][] = [
                'title'   => 'Hóa đơn quá hạn (lâu nhất trước)',
                'columns' => ['Số HĐ', 'Khách hàng', 'Hạn TT', 'Quá hạn', 'Còn phải thu'],
                'rows'    => array_map(fn($r) => [
                    $r['invoice_no'], $r['customer_name'] ?? '', botDate($r['due_date']),
                    (int)((strtotime($today) - strtotime($r['due_date'])) / 86400) . ' ngày', botMoney($r['outstanding']),
                ], array_slice($overdue, 0, 15)),
                'more'    => max(0, count($overdue) - 15),
            ];
        }

        // Công nợ theo khách hàng
        $byCustomer = [];
        foreach ($open as $r) {
            $k = $r['customer_name'] ?? '(không rõ)';
            $byCustomer[$k] = ($byCustomer[$k] ?? 0) + (float)$r['outstanding'];
        }
        arsort($byCustomer);
        if ($byCustomer) {
            $rows = [];
            foreach (array_slice($byCustomer, 0, 8, true) as $k => $v) $rows[] = [$k, botMoney($v)];
            $s['tables'][] = ['title' => 'Khách hàng nợ nhiều nhất', 'columns' => ['Khách hàng', 'Còn phải thu'], 'rows' => $rows];
        }
    }

    $notInvoiced = botSafe(function () use ($pdo) {
        return $pdo->query("SELECT COUNT(*) FROM delivery_notes WHERE status = 'confirmed' AND delivery_date < DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
    }, null);
    if ($notInvoiced !== null && (int)$notInvoiced > 0) {
        $s['alerts'][] = ['level' => 'warning', 'text' => (int)$notInvoiced . ' phiếu giao hàng đã xác nhận quá 7 ngày nhưng chưa lập hóa đơn.'];
    }
    return $s;
}

// ── 4. Kho & sản xuất ───────────────────────────────────────────────────────
function botSectionStockProduction(PDO $pdo, string $today): array {
    $s = botNewSection('stock', 'Kho & sản xuất');

    $items = botSafe(fn() => $pdo->query("
        SELECT wi.item_code, wi.item_name, wi.unit, wi.min_stock,
               COALESCE(t.qty, 0) AS stock
        FROM wa_items wi
        LEFT JOIN (
            SELECT item_id, SUM(CASE WHEN type = 'import' THEN qty ELSE -qty END) AS qty
            FROM wa_transactions GROUP BY item_id
        ) t ON t.item_id = wi.id
        WHERE wi.is_active = 1
    ")->fetchAll(PDO::FETCH_ASSOC), null);

    if (is_array($items)) {
        $out = array_filter($items, fn($r) => (float)$r['stock'] <= 0);
        $low = array_values(array_filter($items, fn($r) => (float)$r['stock'] > 0 && (float)$r['min_stock'] > 0 && (float)$r['stock'] < (float)$r['min_stock']));
        $s['metrics'][] = ['label' => 'Mặt hàng vật tư', 'value' => (string)count($items)];
        $s['metrics'][] = ['label' => 'Hết hàng (tồn = 0)', 'value' => (string)count($out)];
        $s['metrics'][] = ['label' => 'Dưới mức tồn tối thiểu', 'value' => (string)count($low)];
        if ($low) {
            $s['alerts'][] = ['level' => 'warning', 'text' => count($low) . ' mặt hàng còn hàng nhưng dưới mức tồn tối thiểu, cần đặt thêm.'];
            $s['tables'][] = [
                'title'   => 'Vật tư dưới mức tồn tối thiểu',
                'columns' => ['Mã', 'Tên hàng', 'Tồn', 'Tối thiểu'],
                'rows'    => array_map(fn($r) => [$r['item_code'], $r['item_name'], botNum($r['stock']) . ' ' . $r['unit'], botNum($r['min_stock'])], array_slice($low, 0, 15)),
                'more'    => max(0, count($low) - 15),
            ];
        }
        $outWithMin = array_filter($out, fn($r) => (float)$r['min_stock'] > 0);
        if ($outWithMin) {
            $s['alerts'][] = ['level' => 'danger', 'text' => count($outWithMin) . ' mặt hàng có đặt mức tồn tối thiểu nhưng đã hết hàng.'];
        }
    }

    $prod = botSafe(fn() => $pdo->query("SELECT status, COUNT(*) AS n FROM production_orders GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR), null);
    if (is_array($prod)) {
        $s['metrics'][] = ['label' => 'Đơn sản xuất đang gia công', 'value' => (string)(int)($prod['in_progress'] ?? 0)];
        $s['metrics'][] = ['label' => 'Đơn sản xuất chờ xử lý', 'value' => (string)(int)($prod['pending'] ?? 0)];
    }

    $lateOrders = botSafe(function () use ($pdo, $today) {
        $st = $pdo->prepare("
            SELECT po.order_no, po.expected_delivery_date, po.status, c.customer_name
            FROM production_orders po
            LEFT JOIN iqc_receipts ir ON ir.id = po.iqc_receipt_id
            LEFT JOIN customers c ON c.id = ir.customer_id
            WHERE po.status != 'done' AND po.expected_delivery_date IS NOT NULL AND po.expected_delivery_date < ?
            ORDER BY po.expected_delivery_date ASC
        ");
        $st->execute([$today]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }, []);
    if ($lateOrders) {
        $s['alerts'][] = ['level' => 'danger', 'text' => count($lateOrders) . ' đơn sản xuất đã quá ngày giao dự kiến mà chưa hoàn thành.'];
        $s['tables'][] = [
            'title'   => 'Đơn sản xuất trễ hạn',
            'columns' => ['Số đơn', 'Khách hàng', 'Ngày giao dự kiến', 'Trễ'],
            'rows'    => array_map(fn($r) => [
                $r['order_no'], $r['customer_name'] ?? '', botDate($r['expected_delivery_date']),
                (int)((strtotime($today) - strtotime($r['expected_delivery_date'])) / 86400) . ' ngày',
            ], array_slice($lateOrders, 0, 15)),
            'more'    => max(0, count($lateOrders) - 15),
        ];
    }

    $oldIqc = botSafe(fn() => $pdo->query("SELECT COUNT(*) FROM iqc_receipts WHERE status = 'open' AND received_date < DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn(), null);
    if ($oldIqc !== null && (int)$oldIqc > 0) {
        $s['alerts'][] = ['level' => 'warning', 'text' => (int)$oldIqc . ' phiếu nhận hàng (IQC) đã nhận quá 7 ngày nhưng chưa đưa vào sản xuất.'];
    }
    return $s;
}

/** Dựng HTML của báo cáo, dùng chung cho trang web và email. */
function botRenderHtml(array $report, bool $forEmail = false): string {
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $colors = ['danger' => ['#fee2e2', '#b91c1c'], 'warning' => ['#fef3c7', '#92400e'], 'info' => ['#e0f2fe', '#075985']];

    $out = '<div style="font-family:Arial,Helvetica,sans-serif;color:#1f2937;font-size:14px;line-height:1.5;max-width:860px">';
    if ($forEmail) {
        $out .= '<h2 style="margin:0 0 4px">' . $h($report['title']) . '</h2>';
        $out .= '<div style="color:#6b7280;margin-bottom:12px">Lập lúc ' . $h(date('H:i d/m/Y', strtotime($report['generated']))) . ' · ' . (int)$report['alert_count'] . ' cảnh báo</div>';
    }

    // Tóm tắt cảnh báo ở đầu
    $allAlerts = [];
    foreach ($report['sections'] as $s) {
        foreach ($s['alerts'] as $a) $allAlerts[] = [$s['title'], $a];
    }
    if ($allAlerts) {
        $out .= '<h3 style="margin:14px 0 6px">Cần chú ý</h3>';
        foreach ($allAlerts as [$sec, $a]) {
            [$bg, $fg] = $colors[$a['level']] ?? $colors['info'];
            $out .= '<div style="background:' . $bg . ';color:' . $fg . ';padding:8px 12px;border-radius:6px;margin-bottom:6px"><strong>' . $h($sec) . ':</strong> ' . $h($a['text']) . '</div>';
        }
    } else {
        $out .= '<div style="background:#dcfce7;color:#166534;padding:8px 12px;border-radius:6px;margin:10px 0">Không phát hiện vấn đề nào cần chú ý.</div>';
    }

    foreach ($report['sections'] as $s) {
        $out .= '<h3 style="margin:20px 0 6px;border-bottom:2px solid #1565c0;padding-bottom:4px">' . $h($s['title']) . '</h3>';
        if ($s['metrics']) {
            $out .= '<table style="border-collapse:collapse;width:100%;margin-bottom:8px">';
            foreach ($s['metrics'] as $m) {
                $out .= '<tr><td style="padding:4px 8px 4px 0;color:#4b5563">' . $h($m['label']) . '</td><td style="padding:4px 0;text-align:right;font-weight:bold">' . $h($m['value']) . '</td></tr>';
            }
            $out .= '</table>';
        }
        foreach ($s['tables'] as $t) {
            $out .= '<div style="font-weight:bold;margin:10px 0 4px">' . $h($t['title']) . '</div>';
            $out .= '<table style="border-collapse:collapse;width:100%;font-size:13px"><tr>';
            foreach ($t['columns'] as $c) {
                $out .= '<th style="border:1px solid #d1d5db;background:#f3f4f6;padding:5px 8px;text-align:left">' . $h($c) . '</th>';
            }
            $out .= '</tr>';
            foreach ($t['rows'] as $row) {
                $out .= '<tr>';
                foreach ($row as $cell) {
                    $out .= '<td style="border:1px solid #d1d5db;padding:5px 8px">' . $h($cell) . '</td>';
                }
                $out .= '</tr>';
            }
            $out .= '</table>';
            if (!empty($t['more'])) {
                $out .= '<div style="color:#6b7280;font-size:12px;margin-top:2px">… và ' . (int)$t['more'] . ' dòng khác.</div>';
            }
        }
    }
    return $out . '</div>';
}

/** Gửi báo cáo qua email bằng hàm mail() của máy chủ. Trả về chuỗi lỗi, hoặc '' nếu gửi được. */
function botSendEmail(array $report, array $cfg): string {
    $recipients = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string)$cfg['email_recipients'])),
        static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
    if (!$recipients) {
        return 'Chưa có địa chỉ email nhận hợp lệ.';
    }
    $from = filter_var($cfg['email_from'], FILTER_VALIDATE_EMAIL) ?: ('erp-bot@' . preg_replace('/^www\./', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
    $subject = '[NTN ERP] ' . $report['title'] . ($report['alert_count'] > 0 ? ' – ' . $report['alert_count'] . ' cảnh báo' : '');

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: NTN ERP Bot <' . $from . '>',
    ];
    $body = '<html><body>' . botRenderHtml($report, true) . '</body></html>';
    $ok = @mail(implode(', ', $recipients), '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
    return $ok ? '' : 'Máy chủ không gửi được email (hàm mail() trả về lỗi).';
}

/**
 * Lập báo cáo, lưu lại và gửi email theo cấu hình. Trả về id báo cáo.
 */
function botRun(PDO $pdo, string $type, ?int $userId = null): int {
    botEnsureSchema($pdo);
    $report = botBuildReport($pdo, $type);
    $cfg    = botSettings($pdo);

    $pdo->prepare("INSERT INTO bot_reports (report_type, period_from, period_to, title, alert_count, data, created_by, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")
        ->execute([$report['type'], $report['period_from'], $report['period_to'], $report['title'], $report['alert_count'],
                   json_encode($report, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $userId]);
    $id = (int)$pdo->lastInsertId();

    $shouldEmail = $cfg['email_enabled'] === '1' && ($cfg['email_mode'] !== 'alerts_only' || $report['alert_count'] > 0);
    if ($shouldEmail) {
        $err = botSendEmail($report, $cfg);
        if ($err === '') {
            $pdo->prepare("UPDATE bot_reports SET emailed_at = NOW() WHERE id = ?")->execute([$id]);
        } else {
            $pdo->prepare("UPDATE bot_reports SET email_error = ? WHERE id = ?")->execute([mb_substr($err, 0, 250), $id]);
        }
    }
    return $id;
}
