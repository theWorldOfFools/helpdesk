<?php
// Transfer Tiket -> Change Request (admin/teknisi).
// Form prefilled dari tiket; setelah sukses tiket asal ditutup (closed),
// CR baru ditautkan via change_requests.source_ticket_id.
require_once 'config.php';
require_once 'includes/cr_auth.php';
require_once 'includes/transfer.php';
require_once __DIR__ . '/includes/telegram.php';
requireLogin();

$user = getCurrentUser();
$pageTitle = 'Transfer Tiket ke Change Request';

$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if ($id <= 0) {
    header('Location: index.php');
    exit;
}

$conn = getDBConnection();
$result = pg_query_params(
    $conn,
    "SELECT t.*, u.name AS reporter_name, u.username AS reporter_username, u.role AS reporter_role, a.name AS assignee_name FROM tickets t LEFT JOIN users u ON u.id = t.user_id LEFT JOIN users a ON a.id = t.assigned_to WHERE t.id = $1",
    [$id]
);
if (!$result || pg_num_rows($result) === 0) {
    if ($result) pg_free_result($result);
    pg_close($conn);
    header('Location: index.php');
    exit;
}
$ticket = pg_fetch_assoc($result);
pg_free_result($result);

if (!canViewTicket($ticket, $user) || !canTransferTicket($ticket, $user)) {
    http_response_code(403);
    pg_close($conn);
    require_once 'includes/header.php';
    ?>
    <div class="alert alert-danger text-center py-5">
        <h2 class="h5 text-danger">Akses Ditolak (403)</h2>
        <p>Hanya admin/teknisi yang boleh mentransfer tiket menjadi Change Request.</p>
        <a href="view_ticket.php?id=<?php echo (int)$id; ?>" class="btn btn-primary">Kembali ke Tiket</a>
    </div>
    <?php
    require_once 'includes/footer.php';
    exit;
}

// Cegah transfer ganda: satu tiket hanya boleh punya satu CR hasil transfer.
$existingTarget = getTransferTargetForTicket($conn, $id);
if ($existingTarget) {
    $_SESSION['flash_error'] = 'Tiket ini sudah ditransfer ke ' . $existingTarget['cr_number'] . '.';
    pg_close($conn);
    header('Location: view_cr.php?id=' . (int)$existingTarget['id']);
    exit;
}

$canPickUser = in_array($user['role'], ['admin', 'teknisi'], true);
$userOptions = [];
if ($canPickUser) {
    $ur = pg_query($conn, "SELECT id, name, username, role FROM users WHERE is_active = TRUE ORDER BY name ASC");
    while ($row = pg_fetch_assoc($ur)) $userOptions[] = $row;
    pg_free_result($ur);
    // Pelapor asli bisa saja sudah nonaktif; tetap tampilkan agar tidak
    // tergantikan diam-diam oleh opsi aktif pertama saat form dikirim.
    $reporterId = (int)$ticket['user_id'];
    $hasReporter = false;
    foreach ($userOptions as $uo) {
        if ((int)$uo['id'] === $reporterId) { $hasReporter = true; break; }
    }
    if (!$hasReporter && $reporterId > 0) {
        $userOptions[] = [
            'id' => $reporterId,
            'name' => $ticket['reporter_name'] ?? ('User #' . $reporterId),
            'username' => $ticket['reporter_username'] ?? '-',
            'role' => trim(($ticket['reporter_role'] ?? 'pelapor') . ' · nonaktif'),
        ];
    }
}

$divisions = getActiveDivisions($conn);
// Divisi tiket lama yang sudah nonaktif tetap boleh dipakai ulang.
if (!empty($ticket['division']) && !in_array($ticket['division'], $divisions, true)) {
    $divisions[] = $ticket['division'];
}
$priorities = ['low', 'medium', 'high', 'critical'];
$allowedJenis = ['Penambahan', 'Perubahan', 'Design'];

$hasAttachment = !empty($ticket['attachment_path']) && is_file(__DIR__ . '/' . $ticket['attachment_path']);

$defaultUraian = trim((string)$ticket['title']);
if (mb_strlen($defaultUraian) < 10) {
    $defaultUraian .= ' — transfer dari tiket ' . $ticket['ticket_number'];
}

$old = [
    'aplikasi' => '',
    'unit' => (string)$ticket['division'],
    'modul' => '',
    'fitur' => (string)$ticket['title'],
    'url' => '',
    'waktu' => '',
    'keterangan' => (string)$ticket['description'],
    'priority' => in_array($ticket['priority'], $priorities, true) ? $ticket['priority'] : 'medium',
    'report_for' => (int)$ticket['user_id'],
    'copy_attachment' => $hasAttachment ? 1 : 0,
];
$oldItems = [[
    'jenis' => 'Perubahan',
    'uraian' => $defaultUraian,
    'alasan' => 'Transfer dari tiket ' . $ticket['ticket_number'] . '.',
]];

$message = '';
$messageType = '';
$todayMin = date('Y-m-d') . 'T00:00';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $old['aplikasi'] = trim($_POST['aplikasi'] ?? '');
    $old['unit'] = trim($_POST['unit'] ?? '');
    $old['modul'] = trim($_POST['modul'] ?? '');
    $old['fitur'] = trim($_POST['fitur'] ?? '');
    $old['url'] = trim($_POST['url'] ?? '');
    $old['waktu'] = trim($_POST['waktu'] ?? '');
    $old['keterangan'] = trim($_POST['keterangan'] ?? '');
    $old['priority'] = trim($_POST['priority'] ?? 'medium');
    $old['report_for'] = (int)($_POST['report_for'] ?? $ticket['user_id']);
    $old['copy_attachment'] = isset($_POST['copy_attachment']) && $_POST['copy_attachment'] === '1' ? 1 : 0;

    $postJenis = $_POST['jenis'] ?? [];
    $postUraian = $_POST['uraian'] ?? [];
    $postAlasan = $_POST['alasan'] ?? [];
    if (!is_array($postJenis)) $postJenis = [$postJenis];
    if (!is_array($postUraian)) $postUraian = [$postUraian];
    if (!is_array($postAlasan)) $postAlasan = [$postAlasan];
    $nRows = max(count($postJenis), count($postUraian), count($postAlasan));
    $oldItems = [];
    for ($i = 0; $i < $nRows; $i++) {
        $oldItems[] = [
            'jenis' => trim((string)($postJenis[$i] ?? '')),
            'uraian' => trim((string)($postUraian[$i] ?? '')),
            'alasan' => trim((string)($postAlasan[$i] ?? '')),
        ];
    }

    $reportFor = (int)$ticket['user_id'];
    if ($canPickUser && $old['report_for'] > 0) {
        $chk = pg_query_params($conn, "SELECT id FROM users WHERE id = $1 AND is_active = TRUE", [$old['report_for']]);
        if ($chk && pg_num_rows($chk) > 0) $reportFor = $old['report_for'];
        if ($chk) pg_free_result($chk);
    }

    $err = null;
    if ($old['aplikasi'] === '' || $old['unit'] === '' || $old['modul'] === '' || $old['fitur'] === '' || $old['keterangan'] === '' || $old['priority'] === '') {
        $err = 'Aplikasi, Unit, Modul, Fitur, Keterangan, dan Prioritas wajib diisi!';
    } elseif (mb_strlen($old['aplikasi']) > 150) {
        $err = 'Nama aplikasi maksimal 150 karakter.';
    } elseif (mb_strlen($old['modul']) > 150) {
        $err = 'Modul maksimal 150 karakter.';
    } elseif (mb_strlen($old['fitur']) > 255) {
        $err = 'Fitur maksimal 255 karakter.';
    } elseif (!in_array($old['unit'], $divisions, true)) {
        $err = 'Unit tidak valid. Pilih dari daftar yang tersedia.';
    } elseif (!in_array($old['priority'], $priorities, true)) {
        $err = 'Prioritas tidak valid.';
    } elseif (mb_strlen($old['url']) > 500) {
        $err = 'URL maksimal 500 karakter.';
    }

    if (!$err && $old['url'] !== '') {
        if (!preg_match('#^https?://#i', $old['url']) || !filter_var($old['url'], FILTER_VALIDATE_URL)) {
            $err = 'URL tidak valid. Contoh: https://aplikasi/contoh-halaman';
        }
    }

    $waktuDb = null;
    if (!$err && $old['waktu'] !== '') {
        $ts = strtotime(str_replace('T', ' ', $old['waktu']));
        if ($ts === false) {
            $err = 'Format waktu dibutuhkan tidak valid.';
        } else {
            $todayStart = strtotime(date('Y-m-d 00:00:00'));
            if ($ts < $todayStart) {
                $err = 'Waktu dibutuhkan minimal hari ini.';
            } else {
                $waktuDb = date('Y-m-d H:i:s', $ts);
            }
        }
    }

    $validItems = [];
    if (!$err) {
        if (count($oldItems) < 1) {
            $err = 'Minimal 1 baris Jenis Perubahan wajib diisi.';
        } elseif (count($oldItems) > 20) {
            $err = 'Maksimal 20 baris Jenis Perubahan.';
        } else {
            foreach ($oldItems as $idx => $row) {
                $no = $idx + 1;
                if ($row['jenis'] === '' || $row['uraian'] === '' || $row['alasan'] === '') {
                    $err = 'Baris ' . $no . ': Jenis, Uraian, dan Alasan/Manfaat wajib diisi.';
                    break;
                }
                if (!in_array($row['jenis'], $allowedJenis, true)) {
                    $err = 'Baris ' . $no . ': Jenis tidak valid. Pilih Penambahan, Perubahan, atau Design.';
                    break;
                }
                if (mb_strlen($row['uraian']) < 10) {
                    $err = 'Baris ' . $no . ': Uraian minimal 10 karakter.';
                    break;
                }
                if (mb_strlen($row['jenis']) > 20 || mb_strlen($row['uraian']) > 5000 || mb_strlen($row['alasan']) > 5000) {
                    $err = 'Baris ' . $no . ': isian terlalu panjang.';
                    break;
                }
                $validItems[] = $row;
            }
            if (!$err && count($validItems) < 1) {
                $err = 'Minimal 1 baris Jenis Perubahan wajib diisi.';
            }
        }
    }

    $upPath = null;
    $upOriginal = null;
    if (!$err && $old['copy_attachment'] === 1 && $hasAttachment) {
        [$upPath, $upOriginal] = transferCopyAttachment(
            $ticket['attachment_path'],
            $ticket['attachment_original'],
            'uploads/change_requests',
            $copyErr
        );
        if ($upPath === false) {
            $err = $copyErr ?: 'Gagal menyalin lampiran tiket.';
            $upPath = null;
            $upOriginal = null;
        }
    }

    if ($err) {
        $message = $err;
        $messageType = 'danger';
    } else {
        $keterangan = prepareRichTextForStorage($old['keterangan'], $imgFailed);
        pg_query($conn, 'BEGIN');
        try {
            // Urutan lock sama dengan transfer_cr.php untuk menghindari deadlock.
            if (!pg_query($conn, 'LOCK TABLE tickets IN SHARE ROW EXCLUSIVE MODE')) {
                throw new Exception('Gagal mengunci tabel tiket.');
            }
            if (!pg_query($conn, 'LOCK TABLE change_requests IN SHARE ROW EXCLUSIVE MODE')) {
                throw new Exception('Gagal mengunci tabel CR.');
            }

            $chk = pg_query_params($conn, "SELECT id, cr_number FROM change_requests WHERE source_ticket_id = $1 LIMIT 1", [$id]);
            if ($chk && pg_num_rows($chk) > 0) {
                $ex = pg_fetch_assoc($chk);
                pg_free_result($chk);
                throw new Exception('Tiket ini sudah ditransfer ke ' . $ex['cr_number'] . '.');
            }
            if ($chk) pg_free_result($chk);

            $lk = pg_query_params($conn, "SELECT * FROM tickets WHERE id = $1", [$id]);
            if (!$lk || pg_num_rows($lk) === 0) throw new Exception('Tiket sumber tidak ditemukan.');
            $lockedTicket = pg_fetch_assoc($lk);
            pg_free_result($lk);

            $crNumber = generateCrNumber($conn);
            $slaDue = slaDueForPriority($old['priority']);

            $ins = pg_query_params(
                $conn,
                "INSERT INTO change_requests (cr_number, aplikasi, unit, user_id, created_by, waktu_dibutuhkan, modul, fitur, url, keterangan, status, priority, sla_due_at, attachment_path, attachment_original, source_ticket_id) VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,'open',$11,$12,$13,$14,$15) RETURNING id",
                [$crNumber, $old['aplikasi'], $old['unit'], $reportFor, $user['id'], $waktuDb, $old['modul'], $old['fitur'], ($old['url'] !== '' ? $old['url'] : null), $keterangan, $old['priority'], $slaDue, $upPath, $upOriginal, $id]
            );
            if (!$ins || pg_num_rows($ins) === 0) {
                throw new Exception('Gagal membuat Change Request: ' . pg_last_error($conn));
            }
            $crId = (int)pg_fetch_result($ins, 0, 0);
            pg_free_result($ins);

            foreach ($validItems as $vrow) {
                $it = pg_query_params(
                    $conn,
                    "INSERT INTO change_request_items (cr_id, jenis, uraian, alasan) VALUES ($1,$2,$3,$4)",
                    [$crId, $vrow['jenis'], $vrow['uraian'], $vrow['alasan']]
                );
                if (!$it) throw new Exception('Gagal menyimpan rincian CR: ' . pg_last_error($conn));
            }

            $hi = pg_query_params(
                $conn,
                "INSERT INTO change_request_history (cr_id, actor_id, from_status, to_status, note) VALUES ($1,$2,NULL,'open',$3)",
                [$crId, $user['id'], 'Dibuat dari transfer tiket ' . $ticket['ticket_number'] . ' oleh ' . $user['name'] . '.']
            );
            if (!$hi) throw new Exception('Gagal menyimpan riwayat CR.');

            [$closedOk, $closeErr] = markTicketTransferred($conn, $lockedTicket, $crNumber, $user['id'], $user['name']);
            if (!$closedOk) throw new Exception($closeErr ?: 'Gagal menutup tiket asal.');

            if (!pg_query($conn, 'COMMIT')) {
                throw new Exception('Gagal menyimpan transfer: ' . pg_last_error($conn));
            }
        } catch (Exception $ex) {
            pg_query($conn, 'ROLLBACK');
            if ($upPath && file_exists(__DIR__ . '/' . $upPath)) @unlink(__DIR__ . '/' . $upPath);
            $message = $ex->getMessage();
            $messageType = 'danger';
            $crId = 0;
        }

        if (!empty($crId)) {
            // Notifikasi staf (kecuali aktor) — mirror create_cr.php.
            $sr = pg_query($conn, "SELECT id FROM users WHERE role IN ('admin','teknisi') AND is_active = TRUE AND id <> " . (int)$user['id']);
            if ($sr) {
                while ($srow = pg_fetch_assoc($sr)) {
                    notifyUser($conn, $srow['id'], 'CR baru (transfer) ' . $crNumber . ' (' . $old['priority'] . ')', $old['aplikasi'] . ' — ' . $old['fitur'], 'view_cr.php?id=' . $crId);
                }
                pg_free_result($sr);
            }
            if ((int)$reportFor !== (int)$user['id']) {
                notifyUser($conn, $reportFor, 'Tiket ' . $ticket['ticket_number'] . ' ditransfer ke ' . $crNumber, $user['name'] . ' memindahkan tiket Anda menjadi Change Request.', 'view_cr.php?id=' . $crId);
            }
            if (!empty($lockedTicket['assigned_to']) && (int)$lockedTicket['assigned_to'] !== (int)$user['id'] && (int)$lockedTicket['assigned_to'] !== (int)$reportFor) {
                notifyUser($conn, $lockedTicket['assigned_to'], 'Tiket ' . $ticket['ticket_number'] . ' ditransfer ke ' . $crNumber, $user['name'] . ' mentransfer tiket yang Anda tangani.', 'view_cr.php?id=' . $crId);
            }
            tgNotifyEvent("🔀 <b>Transfer tiket → CR</b>\n" . e($ticket['ticket_number']) . " → " . e($crNumber) . "\n" . e($old['fitur']) . "\n👤 " . e($user['name']));
            $_SESSION['flash_ok'] = 'Tiket ' . $ticket['ticket_number'] . ' berhasil ditransfer menjadi CR ' . $crNumber . '.'
                . ($imgFailed > 0 ? ' ' . $imgFailed . ' gambar gagal diimpor dari sumbernya.' : '');
            pg_close($conn);
            header('Location: view_cr.php?id=' . $crId);
            exit;
        }
    }
}

$todayMin = date('Y-m-d') . 'T00:00';
require_once 'includes/header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-3 mb-4">
    <div>
        <p class="text-danger fw-bold text-uppercase small mb-1">Transfer Tiket → Change Request</p>
        <h2 class="h4 mb-1"><?php echo e($ticket['ticket_number']); ?> — <?php echo e($ticket['title']); ?></h2>
        <p class="text-secondary mb-0">Lengkapi field CR di bawah. Setelah disimpan, tiket asal otomatis ditutup dan tetap tersimpan sebagai arsip.</p>
    </div>
    <a href="view_ticket.php?id=<?php echo (int)$ticket['id']; ?>" class="btn btn-outline-secondary btn-sm flex-shrink-0">← Kembali ke Tiket</a>
</div>

<?php if ($message): ?>
    <div class="alert alert-<?php echo $messageType; ?>"><?php echo e($message); ?></div>
<?php endif; ?>

<div class="alert alert-warning d-flex gap-2">
    <i class="bi bi-exclamation-triangle-fill"></i>
    <div><strong>Tiket asal akan ditutup (closed).</strong> Komentar, riwayat, dan lampiran tiket tetap tersimpan. CR baru akan tertaut ke tiket ini dan nomor tiket tidak berubah.</div>
</div>

<div class="card mb-3"><div class="card-body py-2">
    <div class="row g-2 small">
        <div class="col-md-3"><span class="text-secondary">Pelapor:</span> <strong><?php echo e($ticket['reporter_name'] ?? '-'); ?></strong></div>
        <div class="col-md-2"><span class="text-secondary">Divisi:</span> <strong><?php echo e($ticket['division']); ?></strong></div>
        <div class="col-md-2"><span class="text-secondary">Kategori:</span> <strong><?php echo e($ticket['category']); ?></strong></div>
        <div class="col-md-2"><span class="text-secondary">Status:</span> <span class="status-badge status-<?php echo e($ticket['status']); ?>"><?php echo e($ticket['status']); ?></span></div>
        <div class="col-md-3"><span class="text-secondary">Lampiran:</span> <strong><?php echo $hasAttachment ? e($ticket['attachment_original'] ?: basename($ticket['attachment_path'])) : 'Tidak ada'; ?></strong></div>
    </div>
</div></div>

<form method="POST" enctype="multipart/form-data" id="transferCrForm" novalidate>
    <?php echo csrf_field(); ?>
    <input type="hidden" name="id" value="<?php echo (int)$ticket['id']; ?>">
    <div class="row g-3 align-items-start">
        <div class="col-lg-8">
            <div class="card"><div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="aplikasi" class="form-label">Aplikasi <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="aplikasi" name="aplikasi" required maxlength="150" placeholder="cth: SIMRS / ERP / Absensi" value="<?php echo e($old['aplikasi']); ?>">
                        <div class="form-text">Tidak ada padanan langsung dari tiket — wajib diisi.</div>
                    </div>
                    <div class="col-md-6">
                        <label for="modul" class="form-label">Modul <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="modul" name="modul" required maxlength="150" placeholder="cth: Rekam Medis / Billing" value="<?php echo e($old['modul']); ?>">
                        <div class="form-text">Tidak ada padanan langsung dari tiket — wajib diisi.</div>
                    </div>
                </div>

                <div class="mt-3">
                    <label for="fitur" class="form-label">Fitur</label>
                    <input type="text" class="form-control" id="fitur" name="fitur" required maxlength="255" value="<?php echo e($old['fitur']); ?>">
                    <div class="form-text">Diisi otomatis dari judul tiket — silakan sesuaikan.</div>
                </div>

                <div class="row g-3 mt-0">
                    <div class="col-md-6 mt-3">
                        <label for="url" class="form-label">URL <span class="text-secondary fw-normal">(opsional)</span></label>
                        <input type="url" class="form-control" id="url" name="url" maxlength="500" placeholder="https://aplikasi/contoh-halaman" value="<?php echo e($old['url']); ?>">
                    </div>
                    <div class="col-md-6 mt-3">
                        <label for="waktu" class="form-label">Waktu Dibutuhkan <span class="text-secondary fw-normal">(opsional)</span></label>
                        <input type="datetime-local" class="form-control" id="waktu" name="waktu" min="<?php echo $todayMin; ?>" value="<?php echo e($old['waktu']); ?>">
                    </div>
                </div>

                <div class="mt-3">
                    <label for="keterangan" class="form-label">Keterangan</label>
                    <textarea id="keterangan" class="form-control" name="keterangan" rows="8" placeholder="Jelaskan kebutuhan perubahan…"><?php echo e($old['keterangan']); ?></textarea>
                    <div class="form-text">Diisi otomatis dari deskripsi tiket. Bisa format bold, list, heading, link, dan gambar.</div>
                </div>

                <?php if ($hasAttachment): ?>
                <div class="mt-3">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="copy_attachment" name="copy_attachment" value="1" <?php echo $old['copy_attachment'] === 1 ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="copy_attachment">
                            Salin lampiran tiket ke CR: <strong><?php echo e($ticket['attachment_original'] ?: basename($ticket['attachment_path'])); ?></strong>
                        </label>
                    </div>
                    <div class="form-text">File disalin, bukan dipindahkan. Lampiran tiket tetap utuh.</div>
                </div>
                <?php endif; ?>
            </div></div>

            <div class="card mt-3"><div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h3 class="h6 mb-0">Jenis Perubahan</h3>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="btnAddRow">[+ Tambah Baris]</button>
                </div>
                <p class="text-secondary small mb-2">Minimal 1 baris. Uraian minimal 10 karakter. Baris awal diisi dari judul tiket dan bisa diubah.</p>
                <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0" id="jenisTable">
                    <thead class="table-light">
                        <tr>
                            <th style="width:48px;" class="text-center">No</th>
                            <th style="width:170px;">Jenis</th>
                            <th>Uraian</th>
                            <th>Alasan / Manfaat</th>
                            <th style="width:64px;" class="text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="jenisBody">
                        <?php foreach ($oldItems as $ri => $rit): ?>
                        <tr class="jenis-row">
                            <td class="row-no text-center"><?php echo $ri + 1; ?></td>
                            <td>
                                <select name="jenis[]" class="form-select form-select-sm jenis-sel" required>
                                    <option value="">Pilih</option>
                                    <?php foreach ($allowedJenis as $aj): ?>
                                        <option value="<?php echo $aj; ?>" <?php echo ($rit['jenis'] === $aj) ? 'selected' : ''; ?>><?php echo $aj; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><textarea name="uraian[]" class="form-control form-control-sm uraian-txt" rows="2" required minlength="10" placeholder="Uraian perubahan (min. 10 karakter)"><?php echo e($rit['uraian']); ?></textarea></td>
                            <td><textarea name="alasan[]" class="form-control form-control-sm alasan-txt" rows="2" required placeholder="Alasan / manfaat"><?php echo e($rit['alasan']); ?></textarea></td>
                            <td class="text-center"><button type="button" class="btn btn-outline-danger btn-sm btn-del-row" title="Hapus baris" aria-label="Hapus baris"><i class="bi bi-trash"></i></button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div></div>
        </div>

        <div class="col-lg-4">
            <div class="card mb-3"><div class="card-body">
                <h3 class="h6 mb-3">Ringkasan CR</h3>
                <div class="mb-3">
                    <label for="report_for" class="form-label">User (Dilaporkan Untuk)</label>
                    <select id="report_for" name="report_for" class="form-select">
                        <?php foreach ($userOptions as $uo): ?>
                            <option value="<?php echo (int)$uo['id']; ?>" <?php echo (int)$old['report_for'] === (int)$uo['id'] ? 'selected' : ''; ?>>
                                <?php echo e($uo['name']); ?> · @<?php echo e($uo['username']); ?> (<?php echo e($uo['role']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Diisi dari pelapor tiket; admin/teknisi boleh mengubah.</div>
                </div>

                <div class="mb-3">
                    <label for="unit" class="form-label">Unit</label>
                    <select id="unit" name="unit" class="form-select" required>
                        <option value="">Pilih unit</option>
                        <?php foreach ($divisions as $div): ?>
                            <option value="<?php echo e($div); ?>" <?php echo $old['unit'] === $div ? 'selected' : ''; ?>><?php echo e($div); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Diisi dari divisi tiket.</div>
                </div>

                <div class="mb-0">
                    <label for="priority" class="form-label">Prioritas</label>
                    <select id="priority" name="priority" class="form-select" required>
                        <?php foreach ($priorities as $pr): ?>
                            <option value="<?php echo $pr; ?>" <?php echo $old['priority'] === $pr ? 'selected' : ''; ?>><?php echo ucfirst($pr); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">SLA CR baru dihitung ulang dari prioritas ini.</div>
                </div>
            </div></div>

            <div class="card mb-3"><div class="card-body">
                <h3 class="h6">Setelah transfer</h3>
                <ul class="mb-0 ps-3 small text-secondary">
                    <li>Tiket asal menjadi <strong>closed</strong>.</li>
                    <li>CR baru berstatus <strong>open</strong> & masuk antrean.</li>
                    <li>Keduanya saling tertaut di halaman detail.</li>
                    <li>Riwayat transfer tercatat di kedua record.</li>
                </ul>
            </div></div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-danger">Transfer &amp; Tutup Tiket</button>
                <a href="view_ticket.php?id=<?php echo (int)$ticket['id']; ?>" class="btn btn-outline-secondary">Batal</a>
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

    var ket = document.getElementById('keterangan');
    var form = document.getElementById('transferCrForm');
    var editorInstance = null;

    if (window.createHelpdeskEditor && ket) {
        window.createHelpdeskEditor(ket).then(function (editor) {
            editorInstance = editor;
        }).catch(function () { /* fallback ke textarea biasa */ });
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            var text = '';
            if (editorInstance) {
                text = editorInstance.getMarkdown().trim();
            } else if (ket) {
                text = ket.value.trim();
            }
            if (!text) {
                e.preventDefault();
                if (window.Notiflix) Notiflix.Notify.warning('Keterangan wajib diisi — jelaskan kebutuhan perubahannya dulu ya.');
                if (editorInstance) editorInstance.focus();
                else if (ket) ket.focus();
                return;
            }
            var wajib = ['aplikasi', 'modul', 'fitur', 'unit', 'priority'];
            for (var w = 0; w < wajib.length; w++) {
                var el = document.getElementById(wajib[w]);
                if (!el || !el.value.trim()) {
                    e.preventDefault();
                    if (window.Notiflix) Notiflix.Notify.warning('Aplikasi, Unit, Modul, Fitur, dan Prioritas wajib diisi.');
                    if (el) el.focus();
                    return;
                }
            }
            var url = document.getElementById('url');
            if (url && url.value.trim() !== '') {
                try {
                    var u = new URL(url.value.trim());
                    if (!/^https?:$/.test(u.protocol)) throw new Error('bad scheme');
                } catch (err) {
                    e.preventDefault();
                    if (window.Notiflix) Notiflix.Notify.failure('URL tidak valid. Contoh: https://aplikasi/contoh-halaman');
                    url.focus();
                    return;
                }
            }
            var waktu = document.getElementById('waktu');
            if (waktu && waktu.value) {
                var picked = new Date(waktu.value);
                var today = new Date();
                today.setHours(0, 0, 0, 0);
                if (isNaN(picked.getTime()) || picked < today) {
                    e.preventDefault();
                    if (window.Notiflix) Notiflix.Notify.failure('Waktu dibutuhkan minimal hari ini.');
                    waktu.focus();
                    return;
                }
            }
            var allowed = ['Penambahan', 'Perubahan', 'Design'];
            var rows = form.querySelectorAll('#jenisBody tr.jenis-row');
            if (rows.length < 1) {
                e.preventDefault();
                if (window.Notiflix) Notiflix.Notify.warning('Minimal 1 baris Jenis Perubahan wajib diisi.');
                return;
            }
            if (rows.length > 20) {
                e.preventDefault();
                if (window.Notiflix) Notiflix.Notify.failure('Maksimal 20 baris Jenis Perubahan.');
                return;
            }
            for (var i = 0; i < rows.length; i++) {
                var r = rows[i];
                var js = r.querySelector('.jenis-sel');
                var ur = r.querySelector('.uraian-txt');
                var al = r.querySelector('.alasan-txt');
                var no = i + 1;
                var jv = js ? js.value.trim() : '';
                var uv = ur ? ur.value.trim() : '';
                var av = al ? al.value.trim() : '';
                if (!jv || !uv || !av) {
                    e.preventDefault();
                    if (window.Notiflix) Notiflix.Notify.warning('Baris ' + no + ': Jenis, Uraian, dan Alasan/Manfaat wajib diisi.');
                    if (js && !jv) js.focus(); else if (ur && !uv) ur.focus(); else if (al) al.focus();
                    return;
                }
                if (allowed.indexOf(jv) === -1) {
                    e.preventDefault();
                    if (window.Notiflix) Notiflix.Notify.failure('Baris ' + no + ': Jenis tidak valid.');
                    js.focus();
                    return;
                }
                if (uv.length < 10) {
                    e.preventDefault();
                    if (window.Notiflix) Notiflix.Notify.warning('Baris ' + no + ': Uraian minimal 10 karakter.');
                    ur.focus();
                    return;
                }
            }
            if (window.Notiflix) Notiflix.Loading.pulse('Mentransfer tiket…');
        });
    }

    var tbody = document.getElementById('jenisBody');
    var btnAdd = document.getElementById('btnAddRow');
    function renumber() {
        if (!tbody) return;
        var nos = tbody.querySelectorAll('tr.jenis-row .row-no');
        for (var i = 0; i < nos.length; i++) nos[i].textContent = (i + 1);
    }
    function bindDelete(btn) {
        btn.addEventListener('click', function () {
            var rows = tbody.querySelectorAll('tr.jenis-row');
            if (rows.length <= 1) {
                if (window.Notiflix) Notiflix.Notify.warning('Minimal 1 baris harus tersisa.');
                return;
            }
            btn.closest('tr.jenis-row').remove();
            renumber();
        });
    }
    if (tbody) {
        tbody.querySelectorAll('.btn-del-row').forEach(bindDelete);
    }
    if (btnAdd && tbody) {
        btnAdd.addEventListener('click', function () {
            var rows = tbody.querySelectorAll('tr.jenis-row');
            if (rows.length >= 20) {
                if (window.Notiflix) Notiflix.Notify.warning('Maksimal 20 baris.');
                return;
            }
            var first = tbody.querySelector('tr.jenis-row');
            var clone = first.cloneNode(true);
            clone.querySelector('.jenis-sel').value = '';
            clone.querySelector('.uraian-txt').value = '';
            clone.querySelector('.alasan-txt').value = '';
            tbody.appendChild(clone);
            bindDelete(clone.querySelector('.btn-del-row'));
            renumber();
            clone.querySelector('.jenis-sel').focus();
        });
    }
})();
</script>

<?php pg_close($conn); ?>
<?php require_once 'includes/footer.php'; ?>
