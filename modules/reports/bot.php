<?php
/**
 * Trang "Bot báo cáo": xem các báo cáo bot đã lập, chạy báo cáo ngay và cấu hình gửi email.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/erp/config/database.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/erp/config/auth.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/erp/config/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/erp/includes/report_bot.php';
requireLogin();
requireRole('director', 'accountant');

$pdo  = getDBConnection();
$user = currentUser();
botEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRF($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Phiên làm việc hết hạn. Vui lòng tải lại trang.');
        header('Location: /erp/modules/reports/bot.php');
        exit();
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'run') {
        $type = ($_POST['type'] ?? '') === 'weekly' ? 'weekly' : 'daily';
        $id   = botRun($pdo, $type, (int)$user['id']);
        setFlash('success', 'Đã lập ' . ($type === 'weekly' ? 'báo cáo tuần' : 'báo cáo ngày') . '.');
        header('Location: /erp/modules/reports/bot.php?id=' . $id);
        exit();
    }

    if ($action === 'settings' && hasRole('director')) {
        $recipients = trim((string)($_POST['email_recipients'] ?? ''));
        $invalid = array_filter(array_map('trim', preg_split('/[,;\s]+/', $recipients, -1, PREG_SPLIT_NO_EMPTY)),
            static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL) === false);
        if ($invalid) {
            setFlash('danger', 'Địa chỉ email không hợp lệ: ' . implode(', ', $invalid));
        } else {
            botSaveSettings($pdo, [
                'email_enabled'      => isset($_POST['email_enabled']) ? '1' : '0',
                'email_recipients'   => $recipients,
                'email_mode'         => ($_POST['email_mode'] ?? '') === 'alerts_only' ? 'alerts_only' : 'always',
                'email_from'         => trim((string)($_POST['email_from'] ?? '')),
                'late_alert_times'   => (string)max(1, (int)($_POST['late_alert_times'] ?? 3)),
                'payroll_change_pct' => (string)max(1, (int)($_POST['payroll_change_pct'] ?? 15)),
                'pending_days'       => (string)max(0, (int)($_POST['pending_days'] ?? 2)),
            ]);
            setFlash('success', 'Đã lưu cấu hình bot.');
        }
        header('Location: /erp/modules/reports/bot.php');
        exit();
    }
}

$cfg  = botSettings($pdo);
$list = $pdo->query("SELECT id, report_type, title, alert_count, created_at, emailed_at, email_error FROM bot_reports ORDER BY id DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);

$selectedId = (int)($_GET['id'] ?? ($list[0]['id'] ?? 0));
$selected   = null;
if ($selectedId > 0) {
    $st = $pdo->prepare("SELECT * FROM bot_reports WHERE id = ?");
    $st->execute([$selectedId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $selected = $row;
        $selected['report'] = json_decode($row['data'], true) ?: null;
    }
}

$csrf = generateCSRF();
include $_SERVER['DOCUMENT_ROOT'] . '/erp/includes/header.php';
include $_SERVER['DOCUMENT_ROOT'] . '/erp/includes/sidebar.php';
?>
<div class="main-content">
<div class="container-fluid py-4">

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="mb-0"><i class="fas fa-robot me-2"></i>Bot báo cáo</h4>
            <div class="text-muted small">Tự kiểm tra chấm công, lương, công nợ, kho và sản xuất theo các quy tắc cố định.</div>
        </div>
        <form method="post" class="d-flex gap-2">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="run">
            <button name="type" value="daily" class="btn btn-primary btn-sm"><i class="fas fa-play me-1"></i>Lập báo cáo ngày</button>
            <button name="type" value="weekly" class="btn btn-outline-primary btn-sm"><i class="fas fa-calendar-week me-1"></i>Lập báo cáo tuần</button>
        </form>
    </div>

    <?php showFlash(); ?>

    <div class="row g-3">
        <div class="col-lg-3">
            <div class="card">
                <div class="card-header fw-bold">Báo cáo đã lập</div>
                <div class="list-group list-group-flush" style="max-height:520px;overflow:auto">
                    <?php if (!$list): ?>
                        <div class="list-group-item text-muted small">Chưa có báo cáo nào. Bấm "Lập báo cáo ngày" để thử.</div>
                    <?php endif; ?>
                    <?php foreach ($list as $r): ?>
                        <a href="?id=<?= (int)$r['id'] ?>" class="list-group-item list-group-item-action <?= (int)$r['id'] === $selectedId ? 'active' : '' ?>">
                            <div class="d-flex justify-content-between align-items-start">
                                <span class="small fw-bold"><?= e($r['title']) ?></span>
                                <?php if ((int)$r['alert_count'] > 0): ?>
                                    <span class="badge bg-danger ms-1"><?= (int)$r['alert_count'] ?></span>
                                <?php else: ?>
                                    <span class="badge bg-success ms-1">OK</span>
                                <?php endif; ?>
                            </div>
                            <div class="small <?= (int)$r['id'] === $selectedId ? '' : 'text-muted' ?>">
                                <?= e(date('H:i d/m/Y', strtotime($r['created_at']))) ?>
                                <?php if ($r['emailed_at']): ?> · đã gửi email<?php elseif ($r['email_error']): ?> · lỗi email<?php endif; ?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if (hasRole('director')): ?>
            <div class="card mt-3">
                <div class="card-header fw-bold">Cấu hình</div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="settings">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" id="email_enabled" name="email_enabled" <?= $cfg['email_enabled'] === '1' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="email_enabled">Gửi báo cáo qua email</label>
                        </div>
                        <label class="form-label small mb-1">Email nhận (cách nhau bằng dấu phẩy)</label>
                        <textarea name="email_recipients" class="form-control form-control-sm mb-2" rows="2"><?= e($cfg['email_recipients']) ?></textarea>
                        <label class="form-label small mb-1">Khi nào gửi</label>
                        <select name="email_mode" class="form-select form-select-sm mb-2">
                            <option value="always" <?= $cfg['email_mode'] === 'always' ? 'selected' : '' ?>>Mỗi lần lập báo cáo</option>
                            <option value="alerts_only" <?= $cfg['email_mode'] === 'alerts_only' ? 'selected' : '' ?>>Chỉ khi có cảnh báo</option>
                        </select>
                        <label class="form-label small mb-1">Email gửi đi (để trống = mặc định)</label>
                        <input type="email" name="email_from" class="form-control form-control-sm mb-3" value="<?= e($cfg['email_from']) ?>">

                        <div class="small fw-bold mb-1">Ngưỡng cảnh báo</div>
                        <label class="form-label small mb-1">Đi trễ từ (lần/tuần)</label>
                        <input type="number" min="1" name="late_alert_times" class="form-control form-control-sm mb-2" value="<?= e($cfg['late_alert_times']) ?>">
                        <label class="form-label small mb-1">Tổng lương thay đổi từ (%)</label>
                        <input type="number" min="1" name="payroll_change_pct" class="form-control form-control-sm mb-2" value="<?= e($cfg['payroll_change_pct']) ?>">
                        <label class="form-label small mb-1">Đơn chờ duyệt quá (ngày)</label>
                        <input type="number" min="0" name="pending_days" class="form-control form-control-sm mb-3" value="<?= e($cfg['pending_days']) ?>">
                        <button class="btn btn-primary btn-sm w-100">Lưu cấu hình</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-9">
            <div class="card">
                <?php if ($selected && $selected['report']): ?>
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span class="fw-bold"><?= e($selected['title']) ?></span>
                        <span class="text-muted small">
                            Lập lúc <?= e(date('H:i d/m/Y', strtotime($selected['created_at']))) ?>
                            <?php if ($selected['email_error']): ?> · <span class="text-danger"><?= e($selected['email_error']) ?></span><?php endif; ?>
                        </span>
                    </div>
                    <div class="card-body">
                        <?= botRenderHtml($selected['report']) ?>
                    </div>
                <?php else: ?>
                    <div class="card-body text-muted">Chọn một báo cáo ở danh sách bên trái, hoặc lập báo cáo mới.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>
</div>
<?php include $_SERVER['DOCUMENT_ROOT'] . '/erp/includes/footer.php'; ?>
