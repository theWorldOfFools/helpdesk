<?php
// Pusat transfer dua arah tiket <-> Change Request.
// Halaman ini hanya untuk admin/teknisi; pelapor tidak boleh mentransfer.
require_once 'config.php';
require_once 'includes/transfer.php';
requireLogin();

$user = getCurrentUser();
$role = $user['role'] ?? '';
$pageTitle = 'Transfer Tiket ↔ Change Request';

if (!in_array($role, ['admin', 'teknisi'], true)) {
    http_response_code(403);
    require_once 'includes/header.php';
    ?>
    <div class="alert alert-danger text-center py-5">
        <h2 class="h5 text-danger">Akses Ditolak (403)</h2>
        <p>Hanya admin/teknisi yang boleh melakukan transfer tiket ↔ Change Request.</p>
        <a href="index.php" class="btn btn-primary">Kembali ke Tiket</a>
    </div>
    <?php
    require_once 'includes/footer.php';
    exit;
}

require_once 'includes/header.php';

$conn = getDBConnection();
$q = trim($_GET['q'] ?? '');
$like = $q !== '' ? '%' . $q . '%' : null;

// Tiket yang belum pernah menjadi sumber transfer.
$tickets = [];
if ($like !== null) {
    $tr = pg_query_params(
        $conn,
        "SELECT t.id, t.ticket_number, t.title, t.status, t.priority, t.division, t.created_at, u.name AS reporter_name
         FROM tickets t LEFT JOIN users u ON u.id = t.user_id
         WHERE NOT EXISTS (SELECT 1 FROM change_requests cr WHERE cr.source_ticket_id = t.id)
           AND (t.ticket_number ILIKE $1 OR t.title ILIKE $1 OR t.division ILIKE $1)
         ORDER BY t.created_at DESC LIMIT 101",
        [$like]
    );
} else {
    $tr = pg_query(
        $conn,
        "SELECT t.id, t.ticket_number, t.title, t.status, t.priority, t.division, t.created_at, u.name AS reporter_name
         FROM tickets t LEFT JOIN users u ON u.id = t.user_id
         WHERE NOT EXISTS (SELECT 1 FROM change_requests cr WHERE cr.source_ticket_id = t.id)
         ORDER BY t.created_at DESC LIMIT 101"
    );
}
if ($tr) {
    while ($row = pg_fetch_assoc($tr)) $tickets[] = $row;
    pg_free_result($tr);
}

// CR yang belum pernah menjadi sumber transfer.
$crs = [];
if ($like !== null) {
    $cr = pg_query_params(
        $conn,
        "SELECT c.id, c.cr_number, c.aplikasi, c.modul, c.fitur, c.status, c.priority, c.unit, c.created_at, u.name AS reporter_name
         FROM change_requests c LEFT JOIN users u ON u.id = c.user_id
         WHERE NOT EXISTS (SELECT 1 FROM tickets t WHERE t.source_cr_id = c.id)
           AND (c.cr_number ILIKE $1 OR c.aplikasi ILIKE $1 OR c.modul ILIKE $1 OR c.fitur ILIKE $1 OR c.unit ILIKE $1)
         ORDER BY c.created_at DESC LIMIT 101",
        [$like]
    );
} else {
    $cr = pg_query(
        $conn,
        "SELECT c.id, c.cr_number, c.aplikasi, c.modul, c.fitur, c.status, c.priority, c.unit, c.created_at, u.name AS reporter_name
         FROM change_requests c LEFT JOIN users u ON u.id = c.user_id
         WHERE NOT EXISTS (SELECT 1 FROM tickets t WHERE t.source_cr_id = c.id)
         ORDER BY c.created_at DESC LIMIT 101"
    );
}
if ($cr) {
    while ($row = pg_fetch_assoc($cr)) $crs[] = $row;
    pg_free_result($cr);
}

$ticketLimit = count($tickets) > 100;
$crLimit = count($crs) > 100;
if ($ticketLimit) $tickets = array_slice($tickets, 0, 100);
if ($crLimit) $crs = array_slice($crs, 0, 100);
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-3 mb-4">
    <div>
        <p class="text-danger fw-bold text-uppercase small mb-1">Transfer Dua Arah</p>
        <h2 class="h4 mb-1">Tiket ↔ Change Request</h2>
        <p class="text-secondary mb-0">Pilih record yang ingin dipindahkan. Form transfer akan terisi otomatis dan tetap bisa diedit.</p>
    </div>
    <div class="d-flex gap-2 flex-shrink-0">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">Daftar Tiket</a>
        <a href="cr_list.php" class="btn btn-outline-secondary btn-sm">Daftar CR</a>
    </div>
</div>

<div class="alert alert-warning d-flex gap-2">
    <i class="bi bi-exclamation-triangle-fill"></i>
    <div><strong>Record asal akan ditutup (closed), bukan dihapus.</strong> Komentar, riwayat, dan lampiran tetap tersimpan. Lampiran bisa disalin ke record tujuan, dan kedua record akan saling tertaut.</div>
</div>

<div class="card mb-4"><div class="card-body">
    <form method="GET" class="row g-2 align-items-center">
        <div class="col-12 col-lg-6">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="text" class="form-control" name="q" placeholder="Cari nomor tiket/CR, judul, aplikasi, modul, fitur, atau divisi…" value="<?php echo e($q); ?>">
            </div>
        </div>
        <div class="col-auto d-flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm">Cari</button>
            <?php if ($q !== ''): ?><a href="transfers.php" class="btn btn-outline-secondary btn-sm">Reset</a><?php endif; ?>
        </div>
    </form>
</div></div>

<div class="row g-3">
    <div class="col-xl-6">
        <div class="card h-100">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <h3 class="h6 mb-0"><i class="bi bi-ticket-detailed text-danger"></i> Tiket → Change Request</h3>
                <span class="badge text-bg-secondary"><?php echo count($tickets); ?><?php echo $ticketLimit ? '+' : ''; ?></span>
            </div>
            <div class="card-body pt-2">
                <?php if (empty($tickets)): ?>
                    <p class="text-secondary small mb-0 py-3 text-center">Tidak ada tiket yang bisa ditransfer<?php echo $q !== '' ? ' untuk pencarian ini' : ''; ?>.</p>
                <?php else: ?>
                <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Tiket</th>
                            <th>Status</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tickets as $t): ?>
                        <tr>
                            <td>
                                <strong><?php echo e($t['ticket_number']); ?></strong><br>
                                <span class="small"><?php echo e(mb_strimwidth($t['title'], 0, 60, '…')); ?></span><br>
                                <small class="text-secondary"><?php echo e($t['division']); ?> · <?php echo e($t['reporter_name'] ?? '-'); ?></small>
                            </td>
                            <td>
                                <span class="status-badge status-<?php echo e($t['status']); ?>"><?php echo e($t['status']); ?></span><br>
                                <span class="priority-badge priority-<?php echo strtolower($t['priority']); ?> mt-1"><?php echo e($t['priority']); ?></span>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="transfer_ticket.php?id=<?php echo (int)$t['id']; ?>" class="btn btn-outline-danger btn-sm">Transfer → CR</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php if ($ticketLimit): ?><p class="small text-secondary mb-0 mt-2">Menampilkan 100 tiket terbaru. Gunakan pencarian untuk mempersempit.</p><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="card h-100">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <h3 class="h6 mb-0"><i class="bi bi-arrow-repeat text-primary"></i> Change Request → Tiket</h3>
                <span class="badge text-bg-secondary"><?php echo count($crs); ?><?php echo $crLimit ? '+' : ''; ?></span>
            </div>
            <div class="card-body pt-2">
                <?php if (empty($crs)): ?>
                    <p class="text-secondary small mb-0 py-3 text-center">Tidak ada CR yang bisa ditransfer<?php echo $q !== '' ? ' untuk pencarian ini' : ''; ?>.</p>
                <?php else: ?>
                <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Change Request</th>
                            <th>Status</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($crs as $c): ?>
                        <tr>
                            <td>
                                <strong><?php echo e($c['cr_number']); ?></strong><br>
                                <span class="small"><?php echo e(mb_strimwidth($c['aplikasi'] . ' — ' . $c['fitur'], 0, 70, '…')); ?></span><br>
                                <small class="text-secondary"><?php echo e($c['unit']); ?> · <?php echo e($c['reporter_name'] ?? '-'); ?></small>
                            </td>
                            <td>
                                <span class="status-badge status-<?php echo e($c['status']); ?>"><?php echo e($c['status']); ?></span><br>
                                <span class="priority-badge priority-<?php echo strtolower($c['priority']); ?> mt-1"><?php echo e($c['priority']); ?></span>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="transfer_cr.php?id=<?php echo (int)$c['id']; ?>" class="btn btn-outline-danger btn-sm">Transfer → Tiket</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php if ($crLimit): ?><p class="small text-secondary mb-0 mt-2">Menampilkan 100 CR terbaru. Gunakan pencarian untuk mempersempit.</p><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php pg_close($conn); ?>
<?php require_once 'includes/footer.php'; ?>
