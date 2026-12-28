<?php
// Basis Solusi — baca untuk semua role login.
require_once 'config.php';
require_once 'includes/kb_auth.php';
requireLogin();

$user = getCurrentUser();
$flashOk = $_SESSION['flash_ok'] ?? null;
$flashErr = $_SESSION['flash_error'] ?? flash_error();
unset($_SESSION['flash_ok'], $_SESSION['flash_error']);
$pageTitle = 'Basis Solusi';
require_once 'includes/header.php';

$conn = getDBConnection();
$search = trim($_GET['search'] ?? '');
$cats = [];
$catParams = [];
$catVisSql = kbVisibilityFilterSql($user, $catParams);
$cr = pg_query_params($conn, "SELECT DISTINCT kategori FROM kb_articles WHERE $catVisSql ORDER BY kategori", $catParams);
if ($cr) {
    while ($row = pg_fetch_assoc($cr)) $cats[] = $row['kategori'];
    pg_free_result($cr);
}
$fCat = trim($_GET['kategori'] ?? '');

$params = [];
$conds = [kbVisibilityFilterSql($user, $params, 'k')];
if ($search !== '') {
    $params[] = '%' . $search . '%';
    $conds[] = '(k.judul ILIKE $' . count($params) . ' OR k.isi ILIKE $' . count($params) . ')';
}
if ($fCat !== '') {
    $params[] = $fCat;
    $conds[] = 'k.kategori = $' . count($params);
}
$where = implode(' AND ', $conds);
$r = pg_query_params($conn, "SELECT k.*, u.name AS author FROM kb_articles k LEFT JOIN users u ON u.id = k.created_by WHERE $where ORDER BY k.updated_at DESC", $params);
$arts = [];
if ($r) {
    while ($row = pg_fetch_assoc($r)) $arts[] = $row;
    pg_free_result($r);
}
$view = null;
$kbDenied = false;
if (!empty($_GET['id'])) {
    $vr = pg_query_params($conn, "SELECT k.*, u.name AS author FROM kb_articles k LEFT JOIN users u ON u.id = k.created_by WHERE k.id = $1", [(int)$_GET['id']]);
    if ($vr && pg_num_rows($vr) > 0) {
        $candidate = pg_fetch_assoc($vr);
        if (canViewKbArticle($candidate, $user)) $view = $candidate;
        else $kbDenied = true;
    }
    if ($vr) pg_free_result($vr);
}
$shareUrl = '';
if ($view && ($view['visibility'] ?? 'all') === 'all' && !empty($view['share_token'])) {
    $base = rtrim((string)env('APP_URL', ''), '/');
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    $shareUrl = $base . '/kb_share.php?token=' . rawurlencode($view['share_token']);
}
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
    <div>
        <h2 class="h4 mb-1">Basis Solusi</h2>
        <p class="text-secondary mb-0">Kumpulan solusi kendala berulang. Cari dulu sebelum buat/kerjakan tiket.</p>
    </div>
    <?php if (in_array($user['role'], ['admin', 'teknisi'], true)): ?>
    <a href="kb_manage.php" class="btn btn-primary flex-shrink-0">Kelola Artikel</a>
    <?php endif; ?>
</div>

<?php if ($flashOk): ?><div class="alert alert-success py-2"><?php echo e($flashOk); ?></div><?php endif; ?>
<?php if ($flashErr): ?><div class="alert alert-danger py-2"><?php echo e($flashErr); ?></div><?php endif; ?>
<?php if ($kbDenied): ?><div class="alert alert-warning py-2">Artikel tidak ditemukan atau Anda tidak memiliki akses ke artikel ini.</div><?php endif; ?>

<?php if ($view): ?>
<div class="card mb-4"><div class="card-body">
    <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap mb-2">
        <div><span class="badge text-bg-info"><?php echo e($view['kategori']); ?></span>
        <span class="badge <?php echo kbVisibilityBadgeClass($view['visibility'] ?? 'all'); ?>"><?php echo e(kbVisibilityLabel($view)); ?></span>
        <h3 class="h5 mt-2 mb-1"><?php echo e($view['judul']); ?></h3>
        <small class="text-secondary">Oleh <?php echo e($view['author'] ?? '-'); ?> · <?php echo date('d M Y H:i', strtotime($view['updated_at'])); ?></small></div>
        <a href="kb.php" class="btn btn-sm btn-outline-secondary">← Kembali</a>
    </div>
    <div class="rich-content"><?php echo renderTicketDescription($view['isi']); ?></div>
    <?php if (in_array($user['role'], ['admin', 'teknisi'], true)): ?>
    <hr class="my-3">
    <?php if (($view['visibility'] ?? 'all') === 'all'): ?>
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2">
        <div class="small text-secondary"><i class="bi bi-share me-1"></i><strong>Bagikan solusi:</strong> link bisa dibaca tanpa login (hanya-lihat).</div>
        <?php if ($shareUrl !== ''): ?>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <input type="text" id="kbShareUrl" class="form-control form-control-sm" style="min-width:240px;max-width:380px;" readonly value="<?php echo e($shareUrl); ?>">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="kbShareCopy"><i class="bi bi-clipboard"></i> Salin</button>
            <button type="button" class="btn btn-sm btn-primary" id="kbShareNative"><i class="bi bi-share"></i> Bagikan</button>
            <form method="POST" action="kb_manage.php" class="d-inline" onsubmit="return confirm('Cabut link bagikan? Link yang sudah tersebar tidak bisa dipakai lagi.')">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="act" value="share_revoke">
                <input type="hidden" name="id" value="<?php echo (int)$view['id']; ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger">Cabut</button>
            </form>
        </div>
        <?php else: ?>
        <form method="POST" action="kb_manage.php">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="act" value="share_create">
            <input type="hidden" name="id" value="<?php echo (int)$view['id']; ?>">
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-share me-1"></i>Buat link bagikan</button>
        </form>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="small text-secondary"><i class="bi bi-lock me-1"></i><strong>Bagikan solusi:</strong> artikel Tim Divisi tidak dapat dibagikan lewat link publik.</div>
    <?php endif; ?>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<div class="card mb-4"><div class="card-body">
    <form method="GET" class="row g-2">
        <div class="col-12 col-lg-6"><input type="text" name="search" class="form-control" placeholder="Cari solusi…" value="<?php echo e($search); ?>"></div>
        <div class="col-6 col-lg-4"><select name="kategori" class="form-select"><option value="">Semua Kategori</option><?php foreach ($cats as $c): ?><option value="<?php echo e($c); ?>" <?php echo $fCat === $c ? 'selected' : ''; ?>><?php echo e($c); ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-lg-2"><button class="btn btn-primary w-100" type="submit">Cari</button></div>
    </form>
</div></div>

<div class="row g-3">
<?php foreach ($arts as $a): ?>
    <div class="col-md-6 col-xl-4"><div class="card h-100"><div class="card-body d-flex flex-column">
        <div class="d-flex flex-wrap gap-1 align-self-start mb-2">
            <span class="badge text-bg-info"><?php echo e($a['kategori']); ?></span>
            <span class="badge <?php echo kbVisibilityBadgeClass($a['visibility'] ?? 'all'); ?>"><?php echo e(kbVisibilityLabel($a)); ?></span>
        </div>
        <h3 class="h6"><?php echo e($a['judul']); ?></h3>
        <p class="small text-secondary flex-grow-1"><?php echo e(mb_strimwidth(strip_tags($a['isi']), 0, 140, '…')); ?></p>
        <a href="kb.php?id=<?php echo $a['id']; ?>" class="btn btn-sm btn-outline-primary align-self-start">Baca solusi →</a>
    </div></div></div>
<?php endforeach; ?>
<?php if (empty($arts)): ?><div class="col-12"><div class="alert alert-light border text-center text-secondary">Belum ada artikel. <?php if (in_array($user['role'], ['admin', 'teknisi'], true)): ?><a href="kb_manage.php">Tulis yang pertama →</a><?php endif; ?></div></div><?php endif; ?>
</div>

<?php if ($view && ($view['visibility'] ?? 'all') === 'all' && $shareUrl !== '' && in_array($user['role'], ['admin', 'teknisi'], true)): ?>
<script>
(function () {
    var input = document.getElementById('kbShareUrl');
    var copyBtn = document.getElementById('kbShareCopy');
    var nativeBtn = document.getElementById('kbShareNative');
    if (!input || !copyBtn || !nativeBtn) return;
    function flashCopied() {
        var old = copyBtn.innerHTML;
        copyBtn.innerHTML = '<i class="bi bi-check2"></i> Tersalin';
        setTimeout(function () { copyBtn.innerHTML = old; }, 1500);
    }
    function copyLink() {
        input.select();
        input.setSelectionRange(0, input.value.length);
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(input.value).then(flashCopied).catch(function () { document.execCommand('copy'); flashCopied(); });
        } else {
            document.execCommand('copy');
            flashCopied();
        }
    }
    copyBtn.addEventListener('click', copyLink);
    nativeBtn.addEventListener('click', function () {
        if (navigator.share) {
            navigator.share({ title: <?php echo json_encode($view['judul'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, url: input.value }).catch(function () {});
        } else {
            copyLink();
        }
    });
})();
</script>
<?php endif; ?>
<?php pg_close($conn); ?>
<?php require_once 'includes/footer.php'; ?>
