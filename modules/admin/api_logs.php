<?php
session_start();
require_once '../../config/db.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}
if (($_SESSION['role'] ?? '') !== 'admin') {
    die("Access denied");
}

$source = trim($_GET['source'] ?? '');
$keyword = trim($_GET['keyword'] ?? '');
$page = max(1, intval($_GET['page'] ?? 1));
$perPage = 30;

$where = [];
$types = '';
$params = [];

if ($source !== '') {
    $where[] = "source = ?";
    $types .= 's';
    $params[] = $source;
}

if ($keyword !== '') {
    $where[] = "(payload LIKE ? OR response LIKE ?)";
    $types .= 'ss';
    $like = '%' . $keyword . '%';
    $params[] = $like;
    $params[] = $like;
}

$whereSql = count($where) ? (' WHERE ' . implode(' AND ', $where)) : '';

$countSql = "SELECT COUNT(*) AS total FROM emslss_api_logs" . $whereSql;
$countStmt = $conn->prepare($countSql);
if ($types !== '') {
    $countStmt->bind_param($types, ...$params);
}
$countStmt->execute();
$total = intval(($countStmt->get_result()->fetch_assoc()['total'] ?? 0));
$totalPages = max(1, (int)ceil($total / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$listSql = "
    SELECT id, source, payload, response, created_at
    FROM emslss_api_logs
    $whereSql
    ORDER BY id DESC
    LIMIT ? OFFSET ?
";
$listStmt = $conn->prepare($listSql);
$listTypes = $types . 'ii';
$listParams = $params;
$listParams[] = $perPage;
$listParams[] = $offset;
$listStmt->bind_param($listTypes, ...$listParams);
$listStmt->execute();
$logs = $listStmt->get_result();

$sourceRes = $conn->query("
    SELECT source, COUNT(*) AS c
    FROM emslss_api_logs
    GROUP BY source
    ORDER BY c DESC, source ASC
");

function admin_api_log_page_url(int $pageNum, string $source, string $keyword): string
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

function admin_api_log_badge_class(string $src): string
{
    if (in_array($src, ['EMS_PUSH_ERROR', 'EMS_CANCEL_ERROR', 'SYSTEM_ERROR', 'CALLBACK_FAIL', 'CALLBACK_DEAD'], true)) {
        return 'bg-danger';
    }
    if ($src === 'EMS_PUSH_DUPLICATE') {
        return 'bg-warning text-dark';
    }
    return 'bg-dark';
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
<title>API Logs</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
body { background: #f5f7fa; }
.card-box { border-radius: 14px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); border: none; }
pre { white-space: pre-wrap; word-break: break-word; font-size: 12px; margin: 0; }
</style>
</head>
<body>

<?php include __DIR__ . '/../../templates/admin_topbar.php'; ?>

<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="mb-0">API Logs</h4>
    </div>

    <div class="card card-box p-3 mb-3">
        <form method="GET" class="row g-2">
            <div class="col-md-3">
                <label class="form-label">Source</label>
                <select name="source" class="form-select">
                    <option value="">-- tất cả --</option>
                    <?php while ($s = $sourceRes->fetch_assoc()): ?>
                        <option value="<?= htmlspecialchars($s['source']) ?>" <?= $source === $s['source'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s['source']) ?> (<?= intval($s['c']) ?>)
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="col-md-7">
                <label class="form-label">Keyword (ems_code / status / nội dung)</label>
                <input name="keyword" value="<?= htmlspecialchars($keyword) ?>" class="form-control" placeholder="EE123..., callback_fail, delivered...">
            </div>
            <div class="col-md-2 d-grid">
                <label class="form-label">&nbsp;</label>
                <button class="btn btn-primary">Lọc</button>
            </div>
        </form>
        <div class="small text-muted mt-2">Tổng: <?= $total ?> logs</div>
    </div>

    <div class="card card-box">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width:80px;">ID</th>
                        <th style="width:180px;">Source</th>
                        <th>Payload</th>
                        <th>Response</th>
                        <th style="width:170px;">Created</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($logs->num_rows === 0): ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">Không có dữ liệu</td></tr>
                    <?php else: ?>
                    <?php while($row = $logs->fetch_assoc()): ?>
                    <tr>
                        <td><?= intval($row['id']) ?></td>
                        <td><span class="badge <?= admin_api_log_badge_class((string)$row['source']) ?>"><?= htmlspecialchars($row['source']) ?></span></td>
                        <td><pre><?= htmlspecialchars($row['payload']) ?></pre></td>
                        <td><pre><?= htmlspecialchars($row['response']) ?></pre></td>
                        <td><?= htmlspecialchars($row['created_at']) ?></td>
                    </tr>
                    <?php endwhile; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($totalPages > 1): ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
        <small class="text-muted">
            Hiển thị <?= $rangeStart ?>–<?= $rangeEnd ?> / <?= $total ?> logs (Trang <?= $page ?> / <?= $totalPages ?>)
        </small>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <nav aria-label="Phân trang API Logs">
                <ul class="pagination pagination-sm mb-0 flex-wrap">
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= htmlspecialchars(admin_api_log_page_url(1, $source, $keyword)) ?>" title="Trang đầu">«</a>
                    </li>
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= htmlspecialchars(admin_api_log_page_url(max(1, $page - 1), $source, $keyword)) ?>" title="Trang trước">‹</a>
                    </li>

                    <?php if ($winStart > 1): ?>
                        <li class="page-item">
                            <a class="page-link" href="<?= htmlspecialchars(admin_api_log_page_url(1, $source, $keyword)) ?>">1</a>
                        </li>
                        <?php if ($winStart > 2): ?>
                            <li class="page-item disabled"><span class="page-link">…</span></li>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php for ($p = $winStart; $p <= $winEnd; $p++): ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= htmlspecialchars(admin_api_log_page_url($p, $source, $keyword)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>

                    <?php if ($winEnd < $totalPages): ?>
                        <?php if ($winEnd < $totalPages - 1): ?>
                            <li class="page-item disabled"><span class="page-link">…</span></li>
                        <?php endif; ?>
                        <li class="page-item">
                            <a class="page-link" href="<?= htmlspecialchars(admin_api_log_page_url($totalPages, $source, $keyword)) ?>"><?= $totalPages ?></a>
                        </li>
                    <?php endif; ?>

                    <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= htmlspecialchars(admin_api_log_page_url(min($totalPages, $page + 1), $source, $keyword)) ?>" title="Trang sau">›</a>
                    </li>
                    <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= htmlspecialchars(admin_api_log_page_url($totalPages, $source, $keyword)) ?>" title="Trang cuối">»</a>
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
    </div>
    <?php endif; ?>
</div>

</body>
</html>
