<?php
// Transfer Change Request -> Tiket (admin/teknisi).
// Form prefilled dari CR; setelah sukses CR asal ditutup (closed),
// tiket baru ditautkan via tickets.source_cr_id.
require_once 'config.php';
require_once 'includes/cr_auth.php';
require_once 'includes/transfer.php';
require_once __DIR__ . '/includes/telegram.php';
requireLogin();

$user = getCurrentUser();
$pageTitle = 'Transfer Change Request ke Tiket';

$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if ($id <= 0) {
    header('Location: cr_list.php');
    exit;
}

$conn = getDBConnection();
$result = pg_query_params(
    $conn,
    "SELECT cr.*, u.name AS reporter_name, u.username AS reporter_username, u.role AS reporter_role, a.name AS assignee_name FROM change_requests cr LEFT JOIN users u ON u.id = cr.user_id LEFT JOIN users a ON a.id = cr.assigned_to WHERE cr.id = $1",
    [$id]
);
if (!$result || pg_num_rows($result) === 0) {
    if ($result) pg_free_result($result);
    pg_close($conn);
    header('Location: cr_list.php');
    exit;
}
$cr = pg_fetch_assoc($result);
pg_free_result($result);

if (!canViewCr($cr, $user) || !canTransferCr($cr, $user)) {
    http_response_code(403);
    pg_close($conn);
    require_once 'includes/header.php';
    ?>
    <div class="alert alert-danger text-center py-5">
        <h2 class="h5 text-danger">Akses Ditolak (403)</h2>
        <p>Hanya admin/teknisi yang boleh mentransfer Change Request menjadi tiket.</p>
        <a href="view_cr.php?id=<?php echo (int)$id; ?>" class="btn btn-primary">Kembali ke CR</a>
    </div>
    <?php
    require_once 'includes/footer.php';
    exit;
}

// Cegah transfer ganda: satu CR hanya boleh punya satu tiket hasil transfer.
$existingTarget = getTransferTargetForCr($conn, $id);
if ($existingTarget) {
    $_SESSION['flash_error'] = 'CR ini sudah ditransfer ke tiket ' . $existingTarget['ticket_number'] . '.';
    pg_close($conn);
    header('Location: view_ticket.php?id=' . (int)$existingTarget['id']);
    exit;
}

$items = [];
$ir = pg_query_params($conn, "SELECT * FROM change_request_items WHERE cr_id = $1 ORDER BY id ASC", [$id]);
if ($ir) {
    while ($row = pg_fetch_assoc($ir)) $items[] = $row;
    pg_free_result($ir);
}

$canPickUser = in_array($user['role'], ['admin', 'teknisi'], true);
$userOptions = [];
if ($canPickUser) {
    $ur = pg_query($conn, "SELECT id, name, username, role FROM users WHERE is_active = TRUE ORDER BY name ASC");
    while ($row = pg_fetch_assoc($ur)) $userOptions[] = $row;
    pg_free_result($ur);
    // Pelapor asli bisa saja sudah nonaktif; tetap tampilkan agar tidak
    // tergantikan diam-diam oleh opsi aktif pertama saat form dikirim.
    $reporterId = (int)$cr['user_id'];
    $hasReporter = false;
    foreach ($userOptions as $uo) {
        if ((int)$uo['id'] === $reporterId) { $hasReporter = true; break; }
    }
    if (!$hasReporter && $reporterId > 0) {
        $userOptions[] = [
            'id' => $reporterId,
            'name' => $cr['reporter_name'] ?? ('User #' . $reporterId),
            'username' => $cr['reporter_username'] ?? '-',
            'role' => trim(($cr['reporter_role'] ?? 'pelapor') . ' · nonaktif'),
        ];
    }
}

$divisions = getActiveDivisions($conn);
// Unit CR lama yang sudah nonaktif tetap boleh dipakai ulang.
if (!empty($cr['unit']) && !in_array($cr['unit'], $divisions, true)) {
    $divisions[] = $cr['unit'];
}
$categories = ['Hardware', 'Software', 'Jaringan', 'Lainnya'];
$priorities = ['low', 'medium', 'high', 'critical'];

$hasAttachment = !empty($cr['attachment_path']) && is_file(__DIR__ . '/' . $cr['attachment_path']);

$old = [
    'title' => mb_substr((string)$cr['fitur'], 0, 255),
    'description' => buildTicketDescriptionFromCr($cr, $items),
    'category' => 'Software',
    'priority' => in_array($cr['priority'], $priorities, true) ? $cr['priority'] : 'medium',
    'division' => (string)$cr['unit'],
    'report_for' => (int)$cr['user_id'],
    'copy_attachment' => $hasAttachment ? 1 : 0,
];

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $old['title'] = trim($_POST['title'] ?? '');
    $old['description'] = trim($_POST['description'] ?? '');
    $old['category'] = trim($_POST['category'] ?? '');
    $old['priority'] = trim($_POST['priority'] ?? '');
    $old['division'] = trim($_POST['division'] ?? '');
    $old['report_for'] = (int)($_POST['report_for'] ?? $cr['user_id']);
    $old['copy_attachment'] = isset($_POST['copy_attachment']) && $_POST['copy_attachment'] === '1' ? 1 : 0;

    $reportFor = (int)$cr['user_id'];
    if ($canPickUser && $old['report_for'] > 0) {
        $chk = pg_query_params($conn, "SELECT id FROM users WHERE id = $1 AND is_active = TRUE", [$old['report_for']]);
        if ($chk && pg_num_rows($chk) > 0) $reportFor = $old['report_for'];
        if ($chk) pg_free_result($chk);
    }

    $err = null;
    if ($old['title'] === '' || $old['description'] === '' || $old['category'] === '' || $old['priority'] === '' || $old['division'] === '') {
        $err = 'Judul, deskripsi, kategori, prioritas, dan divisi wajib diisi!';
    } elseif (mb_strlen($old['title']) > 255) {
        $err = 'Judul maksimal 255 karakter.';
    } elseif (!in_array($old['category'], $categories, true)) {
        $err = 'Kategori tidak valid.';
    } elseif (!in_array($old['priority'], $priorities, true)) {
        $err = 'Prioritas tidak valid.';
    } elseif (!in_array($old['division'], $divisions, true)) {
        $err = 'Divisi tidak valid. Pilih dari daftar yang tersedia.';
    }

    $upPath = null;
    $upOriginal = null;
    if (!$err && $old['copy_attachment'] === 1 && $hasAttachment) {
        [$upPath, $upOriginal] = transferCopyAttachment(
            $cr['attachment_path'],
            $cr['attachment_original'],
            'uploads/tickets',
            $copyErr
        );
        if ($upPath === false) {
            $err = $copyErr ?: 'Gagal menyalin lampiran CR.';
            $upPath = null;
            $upOriginal = null;
        }
    }

    if ($err) {
        $message = $err;
        $messageType = 'danger';
    } else {
        $description = prepareRichTextForStorage($old['description'], $imgFailed);
        pg_query($conn, 'BEGIN');
        try {
            // Urutan lock sama dengan transfer_ticket.php untuk menghindari deadlock.
            if (!pg_query($conn, 'LOCK TABLE tickets IN SHARE ROW EXCLUSIVE MODE')) {
                throw new Exception('Gagal mengunci tabel tiket.');
            }
            if (!pg_query($conn, 'LOCK TABLE change_requests IN SHARE ROW EXCLUSIVE MODE')) {
                throw new Exception('Gagal mengunci tabel CR.');
            }

            $chk = pg_query_params($conn, "SELECT id, ticket_number FROM tickets WHERE source_cr_id = $1 LIMIT 1", [$id]);
            if ($chk && pg_num_rows($chk) > 0) {
                $ex = pg_fetch_assoc($chk);
                pg_free_result($chk);
                throw new Exception('CR ini sudah ditransfer ke tiket ' . $ex['ticket_number'] . '.');
            }
            if ($chk) pg_free_result($chk);

            $lk = pg_query_params($conn, "SELECT * FROM change_requests WHERE id = $1", [$id]);
            if (!$lk || pg_num_rows($lk) === 0) throw new Exception('CR sumber tidak ditemukan.');
            $lockedCr = pg_fetch_assoc($lk);
            pg_free_result($lk);

            $ticketNumber = generateTicketNumber($conn);
            $slaDue = slaDueForPriority($old['priority']);

            $ins = pg_query_params(
                $conn,
                "INSERT INTO tickets (ticket_number, title, description, category, priority, status, division, user_id, created_by, attachment_path, attachment_original, sla_due_at, source_cr_id) VALUES ($1,$2,$3,$4,$5,'open',$6,$7,$8,$9,$10,$11,$12) RETURNING id",
                [$ticketNumber, $old['title'], $description, $old['category'], $old['priority'], $old['division'], $reportFor, $user['id'], $upPath, $upOriginal, $slaDue, $id]
            );
            if (!$ins || pg_num_rows($ins) === 0) {
                throw new Exception('Gagal membuat tiket: ' . pg_last_error($conn));
            }
            $newTicketId = (int)pg_fetch_result($ins, 0, 0);
            pg_free_result($ins);

            $hi = pg_query_params(
                $conn,
                "INSERT INTO ticket_history (ticket_id, actor_id, from_status, to_status, note) VALUES ($1,$2,NULL,'open',$3)",
                [$newTicketId, $user['id'], 'Dibuat dari transfer CR ' . $cr['cr_number'] . ' oleh ' . $user['name'] . '.']
            );
            if (!$hi) throw new Exception('Gagal menyimpan riwayat tiket.');

            [$closedOk, $closeErr] = markCrTransferred($conn, $lockedCr, $ticketNumber, $user['id'], $user['name']);
            if (!$closedOk) throw new Exception($closeErr ?: 'Gagal menutup CR asal.');

            if (!pg_query($conn, 'COMMIT')) {
                throw new Exception('Gagal menyimpan transfer: ' . pg_last_error($conn));
            }
        } catch (Exception $ex) {
            pg_query($conn, 'ROLLBACK');
            if ($upPath && file_exists(__DIR__ . '/' . $upPath)) @unlink(__DIR__ . '/' . $upPath);
            $message = $ex->getMessage();
            $messageType = 'danger';
            $newTicketId = 0;
        }

        if (!empty($newTicketId)) {
            // Notifikasi staf (kecuali aktor) — mirror create_ticket.php.
            $sr = pg_query($conn, "SELECT id FROM users WHERE role IN ('admin','teknisi') AND is_active = TRUE AND id <> " . (int)$user['id']);
            if ($sr) {
                while ($srow = pg_fetch_assoc($sr)) {
                    notifyUser($conn, $srow['id'], 'Tiket baru (transfer) ' . $ticketNumber . ' (' . $old['priority'] . ')', $old['title'], 'view_ticket.php?id=' . $newTicketId);
                }
                pg_free_result($sr);
            }
            if ((int)$reportFor !== (int)$user['id']) {
                notifyUser($conn, $reportFor, 'CR ' . $cr['cr_number'] . ' ditransfer ke tiket ' . $ticketNumber, $user['name'] . ' memindahkan CR Anda menjadi tiket.', 'view_ticket.php?id=' . $newTicketId);
            }
            $pics = getCrPics($conn, $id);
            foreach ($pics as $pic) {
                $picId = (int)$pic['id'];
                if ($picId !== (int)$user['id'] && $picId !== (int)$reportFor) {
                    notifyUser($conn, $picId, 'CR ' . $cr['cr_number'] . ' ditransfer ke tiket ' . $ticketNumber, $user['name'] . ' mentransfer CR yang Anda tangani.', 'view_ticket.php?id=' . $newTicketId);
                }
            }
            tgNotifyEvent("🔀 <b>Transfer CR → tiket</b>\n" . e($cr['cr_number']) . " → " . e($ticketNumber) . "\n" . e($old['title']) . "\n👤 " . e($user['name']));
            $_SESSION['flash_ok'] = 'CR ' . $cr['cr_number'] . ' berhasil ditransfer menjadi tiket ' . $ticketNumber . '.'
                . ($imgFailed > 0 ? ' ' . $imgFailed . ' gambar gagal diimpor dari sumbernya.' : '');
            pg_close($conn);
            header('Location: view_ticket.php?id=' . $newTicketId);
            exit;
        }
    }
}

require_once 'includes/header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-3 mb-4">
    <div>
        <p class="text-danger fw-bold text-uppercase small mb-1">Transfer Change Request → Tiket</p>
        <h2 class="h4 mb-1"><?php echo e($cr['cr_number']); ?> — <?php echo e($cr['aplikasi']); ?></h2>
        <p class="text-secondary mb-0">Lengkapi field tiket di bawah. Setelah disimpan, CR asal otomatis ditutup dan tetap tersimpan sebagai arsip.</p>
    </div>
    <a href="view_cr.php?id=<?php echo (int)$cr['id']; ?>" class="btn btn-outline-secondary btn-sm flex-shrink-0">← Kembali ke CR</a>
</div>

<?php if ($message): ?>
    <div class="alert alert-<?php echo $messageType; ?>"><?php echo e($message); ?></div>
<?php endif; ?>

<div class="alert alert-warning d-flex gap-2">
    <i class="bi bi-exclamation-triangle-fill"></i>
    <div><strong>CR asal akan ditutup (closed).</strong> Komentar, riwayat, dan lampiran CR tetap tersimpan. Tiket baru akan tertaut ke CR ini dan nomor CR tidak berubah.</div>
</div>

<div class="card mb-3"><div class="card-body py-2">
    <div class="row g-2 small">
        <div class="col-md-3"><span class="text-secondary">Pelapor:</span> <strong><?php echo e($cr['reporter_name'] ?? '-'); ?></strong></div>
        <div class="col-md-2"><span class="text-secondary">Unit:</span> <strong><?php echo e($cr['unit']); ?></strong></div>
        <div class="col-md-2"><span class="text-secondary">Modul:</span> <strong><?php echo e($cr['modul']); ?></strong></div>
        <div class="col-md-2"><span class="text-secondary">Status:</span> <span class="status-badge status-<?php echo e($cr['status']); ?>"><?php echo e($cr['status']); ?></span></div>
        <div class="col-md-3"><span class="text-secondary">Lampiran:</span> <strong><?php echo $hasAttachment ? e($cr['attachment_original'] ?: basename($cr['attachment_path'])) : 'Tidak ada'; ?></strong></div>
    </div>
</div></div>

<form method="POST" enctype="multipart/form-data" id="transferTicketForm" novalidate>
    <?php echo csrf_field(); ?>
    <input type="hidden" name="id" value="<?php echo (int)$cr['id']; ?>">
    <div class="row g-3 align-items-start">
        <div class="col-lg-8">
            <div class="card"><div class="card-body">
                <div class="mb-3">
                    <label for="title" class="form-label">Judul Tiket</label>
                    <input type="text" class="form-control" id="title" name="title" required maxlength="255" value="<?php echo e($old['title']); ?>">
                    <div class="form-text">Diisi otomatis dari fitur CR — silakan sesuaikan.</div>
                </div>

                <div class="mb-3">
                    <label for="description" class="form-label">Deskripsi Lengkap</label>
                    <textarea id="description" class="form-control" name="description" rows="10" placeholder="Jelaskan masalah/kebutuhan secara detail…"><?php echo e($old['description']); ?></textarea>
                    <div class="form-text">Diisi otomatis dari keterangan + rincian perubahan CR. Bisa format bold, list, heading, link, dan gambar.</div>
                </div>

                <?php if ($hasAttachment): ?>
                <div class="mb-0">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="copy_attachment" name="copy_attachment" value="1" <?php echo $old['copy_attachment'] === 1 ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="copy_attachment">
                            Salin lampiran CR ke tiket: <strong><?php echo e($cr['attachment_original'] ?: basename($cr['attachment_path'])); ?></strong>
                        </label>
                    </div>
                    <div class="form-text">File disalin, bukan dipindahkan. Lampiran CR tetap utuh.</div>
                </div>
                <?php endif; ?>
            </div></div>

            <?php if (!empty($items)): ?>
            <div class="card mt-3"><div class="card-body">
                <h3 class="h6">Rincian Perubahan CR (ikut masuk ke deskripsi)</h3>
                <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0">
                    <thead class="table-light">
                        <tr><th style="width:48px;" class="text-center">No</th><th style="width:140px;">Jenis</th><th>Uraian</th><th>Alasan / Manfaat</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $idx => $it): ?>
                        <tr>
                            <td class="text-center"><?php echo $idx + 1; ?></td>
                            <td><span class="badge text-bg-secondary"><?php echo e($it['jenis']); ?></span></td>
                            <td><?php echo nl2br(e($it['uraian'])); ?></td>
                            <td><?php echo nl2br(e($it['alasan'] ?? '-')); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div></div>
            <?php endif; ?>
        </div>

        <div class="col-lg-4">
            <div class="card mb-3"><div class="card-body">
                <h3 class="h6 mb-3">Ringkasan Tiket</h3>
                <div class="mb-3">
                    <label for="report_for" class="form-label">Dilaporkan Untuk (Pengguna)</label>
                    <select id="report_for" name="report_for" class="form-select">
                        <?php foreach ($userOptions as $uo): ?>
                            <option value="<?php echo (int)$uo['id']; ?>" <?php echo (int)$old['report_for'] === (int)$uo['id'] ? 'selected' : ''; ?>>
                                <?php echo e($uo['name']); ?> · @<?php echo e($uo['username']); ?> (<?php echo e($uo['role']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Diisi dari pelapor CR; admin/teknisi boleh mengubah.</div>
                </div>

                <div class="mb-3">
                    <label for="category" class="form-label">Kategori</label>
                    <select id="category" name="category" class="form-select" required>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo $cat; ?>" <?php echo $old['category'] === $cat ? 'selected' : ''; ?>><?php echo $cat; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Default Software; CR tidak punya kategori yang sama.</div>
                </div>

                <div class="mb-3">
                    <label for="priority" class="form-label">Prioritas</label>
                    <select id="priority" name="priority" class="form-select" required>
                        <?php foreach ($priorities as $pr): ?>
                            <option value="<?php echo $pr; ?>" <?php echo $old['priority'] === $pr ? 'selected' : ''; ?>><?php echo ucfirst($pr); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">SLA tiket baru dihitung ulang dari prioritas ini.</div>
                </div>

                <div class="mb-0">
                    <label for="division" class="form-label">Divisi Tujuan</label>
                    <select id="division" name="division" class="form-select" required>
                        <option value="">Pilih divisi</option>
                        <?php foreach ($divisions as $div): ?>
                            <option value="<?php echo e($div); ?>" <?php echo $old['division'] === $div ? 'selected' : ''; ?>><?php echo e($div); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Diisi dari unit CR.</div>
                </div>
            </div></div>

            <div class="card mb-3"><div class="card-body">
                <h3 class="h6">Setelah transfer</h3>
                <ul class="mb-0 ps-3 small text-secondary">
                    <li>CR asal menjadi <strong>closed</strong>.</li>
                    <li>Tiket baru berstatus <strong>open</strong> & masuk antrean.</li>
                    <li>Keduanya saling tertaut di halaman detail.</li>
                    <li>Riwayat transfer tercatat di kedua record.</li>
                </ul>
            </div></div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-danger">Transfer &amp; Tutup CR</button>
                <a href="view_cr.php?id=<?php echo (int)$cr['id']; ?>" class="btn btn-outline-secondary">Batal</a>
            </div>
        </div>
    </div>
</form>

<script src="assets/vendor/toastui/toastui-editor-all.min.js"></script>
<script src="assets/js/helpdesk-markdown-editor.js"></script>
<script src="https://cdn.jsdelivr.net/npm/notiflix@3.2.7/dist/notiflix-aio-3.2.7.min.js"></script>
<script>
(function () {
    if (window.Notiflix) {
        Notiflix.Notify.init({ position: 'right-top', timeout: 4200, showOnlyTheLastOne: true });
        Notiflix.Loading.init({ svgColor: '#e94560' });
    }
    <?php if ($message): ?>
    document.addEventListener('DOMContentLoaded', function () {
        if (window.Notiflix) Notiflix.Notify.failure(<?php echo json_encode(strip_tags($message)); ?>);
    });
    <?php endif; ?>

    var desc = document.getElementById('description');
    var form = document.getElementById('transferTicketForm');
    var editorInstance = null;

    if (window.createHelpdeskEditor && desc) {
        window.createHelpdeskEditor(desc).then(function (editor) {
            editorInstance = editor;
        }).catch(function () { /* fallback ke textarea biasa */ });
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            var text = '';
            if (editorInstance) {
                text = editorInstance.getMarkdown().trim();
            } else if (desc) {
                text = desc.value.trim();
            }
            if (!text) {
                e.preventDefault();
                if (window.Notiflix) Notiflix.Notify.warning('Deskripsi wajib diisi — jelaskan masalahnya dulu ya.');
                if (editorInstance) editorInstance.focus();
                else if (desc) desc.focus();
                return;
            }
            var wajib = ['title', 'category', 'priority', 'division'];
            for (var w = 0; w < wajib.length; w++) {
                var el = document.getElementById(wajib[w]);
                if (!el || !el.value.trim()) {
                    e.preventDefault();
                    if (window.Notiflix) Notiflix.Notify.warning('Judul, Kategori, Prioritas, dan Divisi wajib diisi.');
                    if (el) el.focus();
                    return;
                }
            }
            if (window.Notiflix) Notiflix.Loading.pulse('Mentransfer CR…');
        });
    }
})();
</script>

<?php pg_close($conn); ?>
<?php require_once 'includes/footer.php'; ?>
