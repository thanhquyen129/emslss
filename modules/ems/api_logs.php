<?php
require_once __DIR__ . '/init.php';
ems_require_role();

$source = trim($_GET['source'] ?? '');
$keyword = trim($_GET['keyword'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 30;

$emsSources = ems_ems_api_sources();
$placeholders = implode(',', array_fill(0, count($emsSources), '?'));

$where = ["source IN ($placeholders)"];
$types = str_repeat('s', count($emsSources));
$params = $emsSources;

if ($source !== '' && in_array($source, $emsSources, true)) {
    $where = ['source = ?'];
    $types = 's';
    $params = [$source];
}

if ($keyword !== '') {
    $where[] = '(payload LIKE ? OR response LIKE ?)';
    $types .= 'ss';
    $like = '%' . $keyword . '%';
    $params[] = $like;
    $params[] = $like;
}

$whereSql = ' WHERE ' . implode(' AND ', $where);

$countStmt = $conn->prepare('SELECT COUNT(*) AS total FROM emslss_api_logs' . $whereSql);
$countStmt->bind_param($types, ...$params);
$countStmt->execute();
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$totalPages = max(1, (int) ceil($total / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$listStmt = $conn->prepare("
    SELECT id, source, payload, response, created_at
    FROM emslss_api_logs
    $whereSql
    ORDER BY id DESC
    LIMIT ? OFFSET ?
");
$listTypes = $types . 'ii';
$listParams = array_merge($params, [$perPage, $offset]);
$listStmt->bind_param($listTypes, ...$listParams);
$listStmt->execute();
$logs = $listStmt->get_result();

$inList = "'" . implode("','", array_map('addslashes', $emsSources)) . "'";
$sourceStats = $conn->query("
    SELECT source, COUNT(*) AS c FROM emslss_api_logs
    WHERE source IN ($inList)
    GROUP BY source ORDER BY c DESC
");

function ems_api_log_page_url(int $pageNum, string $source, string $keyword): string
{
    $qs = [];
    if ($source !== '') {
        $qs['source'] = $source;
    }
    if ($keyword !== '') {
        $qs['keyword'] = $keyword;
    }
    $qs['page'] = $pageNum;
    return '?' . http_build_query($qs);
}

function ems_api_log_badge_class(string $src): string
{
    if (in_array($src, ['EMS_PUSH_ERROR', 'EMS_CANCEL_ERROR', 'SYSTEM_ERROR', 'CALLBACK_FAIL', 'CALLBACK_DEAD'], true)) {
        return 'bg-danger';
    }
    if ($src === 'EMS_PUSH_DUPLICATE') {
        return 'bg-warning text-dark';
    }
    return 'bg-info';
}

$rangeStart = $total > 0 ? ($offset + 1) : 0;
$rangeEnd = min($offset + $perPage, $total);
$winStart = max(1, $page - 2);
$winEnd = min($totalPages, $page + 2);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>EMS API Logs</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
body { background: #f0f4f8; }
.log-payload { font-size: 11px; max-height: 120px; overflow: auto; white-space: pre-wrap; word-break: break-word; }
</style>
</head>
<body>
<?php include __DIR__ . '/../../templates/ems_topbar.php'; ?>

<div class="container-fluid py-4">
    <h4 class="mb-3">API Logs (EMS)</h4>
    <p class="text-muted small">Push đơn, lỗi push, hủy đơn, callback trả trạng thái về EMS</p>

    <div class="d-flex flex-wrap gap-2 mb-3">
        <a href="api_logs.php" class="badge <?= $source === '' ? 'bg-primary' : 'bg-secondary' ?> text-decoration-none">
            Tất cả
        </a>
        <?php while ($s = $sourceStats->fetch_assoc()):
            $isErrorSrc = in_array($s['source'], ['EMS_PUSH_ERROR', 'EMS_CANCEL_ERROR', 'SYSTEM_ERROR', 'CALLBACK_FAIL', 'CALLBACK_DEAD'], true);
            $badgeBg = $source === $s['source'] ? 'bg-primary' : ($isErrorSrc ? 'bg-danger' : 'bg-secondary');
        ?>
            <a href="?source=<?= urlencode($s['source']) ?>" class="badge <?= $badgeBg ?> text-decoration-none">
                <?= htmlspecialchars($s['source']) ?>: <?= (int) $s['c'] ?>
            </a>
        <?php endwhile; ?>
    </div>

    <form method="GET" class="row g-2 mb-3">
        <div class="col-md-3">
            <select name="source" class="form-select form-select-sm">
                <option value="">Tất cả nguồn</option>
                <?php foreach ($emsSources as $src): ?>
                <option value="<?= htmlspecialchars($src) ?>" <?= $source === $src ? 'selected' : '' ?>><?= htmlspecialchars($src) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <input type="text" name="keyword" class="form-control form-control-sm" placeholder="Tìm trong payload/response (mã EMS...)"
                   value="<?= htmlspecialchars($keyword) ?>">
        </div>
        <div class="col-md-auto d-flex gap-1">
            <button type="submit" class="btn btn-primary btn-sm">Lọc</button>
            <?php if ($source !== '' || $keyword !== ''): ?>
                <a href="api_logs.php" class="btn btn-outline-secondary btn-sm">Xóa lọc</a>
            <?php endif; ?>
        </div>
    </form>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="table-light">
                    <tr><th>ID</th><th>Source</th><th>Thời gian</th><th>Payload</th><th>Response</th></tr>
                </thead>
                <tbody>
                <?php if ($logs->num_rows === 0): ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">Không có bản ghi phù hợp</td></tr>
                <?php endif; ?>
                <?php while ($log = $logs->fetch_assoc()): ?>
                <tr>
                    <td><?= (int) $log['id'] ?></td>
                    <td><span class="badge <?= ems_api_log_badge_class((string) $log['source']) ?>"><?= htmlspecialchars($log['source']) ?></span></td>
                    <td><small><?= htmlspecialchars($log['created_at']) ?></small></td>
                    <td><pre class="log-payload mb-0"><?= htmlspecialchars($log['payload']) ?></pre></td>
                    <td><pre class="log-payload mb-0 text-muted"><?= htmlspecialchars($log['response']) ?></pre></td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
            <small class="text-muted">
                <?php if ($total > 0): ?>
                    Hiển thị <?= $rangeStart ?>–<?= $rangeEnd ?> / <?= $total ?> bản ghi (Trang <?= $page ?> / <?= $totalPages ?>)
                <?php else: ?>
                    0 bản ghi
                <?php endif; ?>
            </small>

            <?php if ($totalPages > 1): ?>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <nav aria-label="Phân trang API Logs">
                    <ul class="pagination pagination-sm mb-0 flex-wrap">
                        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                            <a class="page-link" href="<?= htmlspecialchars(ems_api_log_page_url(1, $source, $keyword)) ?>" title="Trang đầu">«</a>
                        </li>
                        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                            <a class="page-link" href="<?= htmlspecialchars(ems_api_log_page_url(max(1, $page - 1), $source, $keyword)) ?>" title="Trang trước">‹</a>
                        </li>

                        <?php if ($winStart > 1): ?>
                            <li class="page-item">
                                <a class="page-link" href="<?= htmlspecialchars(ems_api_log_page_url(1, $source, $keyword)) ?>">1</a>
                            </li>
                            <?php if ($winStart > 2): ?>
                                <li class="page-item disabled"><span class="page-link">…</span></li>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php for ($p = $winStart; $p <= $winEnd; $p++): ?>
                            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                <a class="page-link" href="<?= htmlspecialchars(ems_api_log_page_url($p, $source, $keyword)) ?>"><?= $p ?></a>
                            </li>
                        <?php endfor; ?>

                        <?php if ($winEnd < $totalPages): ?>
                            <?php if ($winEnd < $totalPages - 1): ?>
                                <li class="page-item disabled"><span class="page-link">…</span></li>
                            <?php endif; ?>
                            <li class="page-item">
                                <a class="page-link" href="<?= htmlspecialchars(ems_api_log_page_url($totalPages, $source, $keyword)) ?>"><?= $totalPages ?></a>
                            </li>
                        <?php endif; ?>

                        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                            <a class="page-link" href="<?= htmlspecialchars(ems_api_log_page_url(min($totalPages, $page + 1), $source, $keyword)) ?>" title="Trang sau">›</a>
                        </li>
                        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                            <a class="page-link" href="<?= htmlspecialchars(ems_api_log_page_url($totalPages, $source, $keyword)) ?>" title="Trang cuối">»</a>
                        </li>
                    </ul>
                </nav>

                <form method="GET" class="d-flex align-items-center gap-1">
                    <?php if ($source !== ''): ?>
                        <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                    <?php endif; ?>
                    <?php if ($keyword !== ''): ?>
                        <input type="hidden" name="keyword" value="<?= htmlspecialchars($keyword) ?>">
                    <?php endif; ?>
                    <input type="number" name="page" min="1" max="<?= $totalPages ?>" value="<?= $page ?>"
                           class="form-control form-control-sm" style="width:76px" aria-label="Đến trang">
                    <button type="submit" class="btn btn-outline-secondary btn-sm">Đi</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
