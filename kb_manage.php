<?php
// Kelola artikel & template jawaban — admin + teknisi.
require_once 'config.php';
require_once 'includes/kb_auth.php';
$user = requireRole(['admin', 'teknisi']);

// Aksi bagikan mengarah balik ke halaman baca → proses SEBELUM output header (agar redirect valid).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['act'] ?? '', ['share_create', 'share_revoke'], true)) {
    requireCsrf();
    $conn = getDBConnection();
    $id = (int)($_POST['id'] ?? 0);
    $r = pg_query_params($conn, "SELECT id, share_token, visibility, division FROM kb_articles WHERE id = $1", [$id]);
    $row = ($r && pg_num_rows($r) > 0) ? pg_fetch_assoc($r) : null;
    if ($r) pg_free_result($r);
    if (!$row || !canViewKbArticle($row, $user)) {
        $_SESSION['flash_error'] = 'Artikel tidak ditemukan.';
    } elseif ($_POST['act'] === 'share_create') {
        if (($row['visibility'] ?? 'all') === 'division') {
            $_SESSION['flash_error'] = 'Link bagikan publik hanya untuk artikel Semua User.';
        } else {
            if (empty($row['share_token'])) {
                pg_query_params($conn, "UPDATE kb_articles SET share_token = $1, share_created_at = NOW(), share_created_by = $2 WHERE id = $3", [bin2hex(random_bytes(16)), $user['id'], $id]);
                logActivity($conn, $user['id'], 'kb_share_create', 'Link bagikan publik dibuat untuk artikel #' . $id);
            }
            $_SESSION['flash_ok'] = 'Link bagikan aktif. Salin dan kirimkan ke penerima.';
        }
    } else {
        pg_query_params($conn, "UPDATE kb_articles SET share_token = NULL, share_created_at = NULL, share_created_by = NULL WHERE id = $1", [$id]);
        logActivity($conn, $user['id'], 'kb_share_revoke', 'Link bagikan artikel #' . $id . ' dicabut');
        $_SESSION['flash_ok'] = 'Link bagikan dicabut.';
    }
    pg_close($conn);
    header('Location: kb.php?id=' . $id);
    exit;
}

$pageTitle = 'Kelola Basis Solusi';
require_once 'includes/header.php';

$conn = getDBConnection();
$message = '';
$messageType = '';
$formJudul = '';
$formKat = '';
$formIsi = '';
$preserveArticleForm = false;
$isAdmin = (($user['role'] ?? '') === 'admin');
$userDivision = trim((string)($user['division'] ?? ''));
$formVisibility = 'all';
$formDivision = $userDivision;

// Ambil artikel edit lebih awal agar daftar divisi & validasi form konsisten.
$edit = null;
if (!empty($_GET['edit'])) {
    $er = pg_query_params($conn, "SELECT * FROM kb_articles WHERE id = $1", [(int)$_GET['edit']]);
    if ($er && pg_num_rows($er) > 0) $edit = pg_fetch_assoc($er);
    if ($er) pg_free_result($er);
    if ($edit && !canViewKbArticle($edit, $user)) {
        $edit = null;
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $message = 'Artikel tidak ditemukan atau Anda tidak memiliki akses.';
            $messageType = 'danger';
        }
    }
}

// Admin bisa memilih semua divisi; teknisi hanya divisi sendiri.
$divisionOptions = [];
if ($isAdmin) {
    $divisionOptions = getActiveDivisions($conn);
    if ($userDivision !== '' && !in_array($userDivision, $divisionOptions, true)) $divisionOptions[] = $userDivision;
    if ($edit) {
        $editDiv = trim((string)($edit['division'] ?? ''));
        if ($editDiv !== '' && !in_array($editDiv, $divisionOptions, true)) $divisionOptions[] = $editDiv;
    }
} elseif ($userDivision !== '') {
    $divisionOptions[] = $userDivision;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $act = $_POST['act'] ?? '';
    if ($act === 'art_add' || $act === 'art_edit') {
        $judul = trim($_POST['judul'] ?? '');
        $kat = trim($_POST['kategori'] ?? 'Lainnya');
        $isiRaw = trim($_POST['isi'] ?? '');
        $visibility = trim((string)($_POST['visibility'] ?? 'all'));
        if (!array_key_exists($visibility, kbVisibilityOptions())) $visibility = 'all';
        $divisionInput = trim((string)($_POST['division'] ?? ''));
        $formJudul = $judul;
        $formKat = $kat;
        $formIsi = $isiRaw;
        $formVisibility = $visibility;
        $formDivision = $divisionInput !== '' ? $divisionInput : ($visibility === 'all' ? $userDivision : '');
        $preserveArticleForm = true;
        $divisionDb = ($visibility === 'division') ? $divisionInput : null;
        $editTarget = null;
        if ($act === 'art_edit') {
            $tr = pg_query_params($conn, "SELECT * FROM kb_articles WHERE id = $1", [(int)($_POST['id'] ?? 0)]);
            if ($tr && pg_num_rows($tr) > 0) $editTarget = pg_fetch_assoc($tr);
            if ($tr) pg_free_result($tr);
        }

        if ($act === 'art_edit' && (!$editTarget || !canViewKbArticle($editTarget, $user))) {
            $message = 'Artikel tidak ditemukan atau Anda tidak memiliki akses.';
            $messageType = 'danger';
        } elseif ($judul === '' || $isiRaw === '') {
            $message = 'Judul dan isi wajib diisi.';
            $messageType = 'danger';
        } elseif ($visibility === 'division' && $divisionInput === '') {
            $message = 'Divisi tujuan wajib dipilih untuk akses Tim Divisi.';
            $messageType = 'danger';
        } elseif ($visibility === 'division' && !in_array($divisionInput, $divisionOptions, true)) {
            $message = 'Divisi tujuan tidak valid.';
            $messageType = 'danger';
        } else {
            $isiClean = prepareRichTextForStorage($isiRaw, $imgFailed);
            $plainRaw = trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', html_entity_decode(strip_tags($isiRaw), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
            $plain = trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', html_entity_decode(strip_tags($isiClean), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));

            if ($plainRaw === '' && $imgFailed > 0) {
                $message = 'Gambar pada isi artikel gagal diimpor. Silakan unggah ulang gambar.';
                $messageType = 'danger';
            } elseif ($plain === '' && !preg_match('/<(?:img|video)\b/i', $isiClean)) {
                $message = 'Isi artikel tidak valid atau kosong.';
                $messageType = 'danger';
            } elseif ($act === 'art_add') {
                $r = pg_query_params($conn, "INSERT INTO kb_articles (judul, kategori, isi, visibility, division, created_by) VALUES ($1,$2,$3,$4,$5,$6)", [$judul, $kat, $isiClean, $visibility, $divisionDb, $user['id']]);
                $message = $r ? 'Artikel ditambahkan.' : 'Gagal: ' . pg_last_error($conn);
                $messageType = $r ? 'success' : 'danger';
                if ($r && $imgFailed > 0) $message .= ' ' . $imgFailed . ' gambar gagal diimpor dari sumbernya.';
                if ($r) $preserveArticleForm = false;
            } else {
                $id = (int)($editTarget['id'] ?? 0);
                if ($id <= 0 || !$editTarget) {
                    $message = 'Artikel tidak ditemukan atau Anda tidak memiliki akses.';
                    $messageType = 'danger';
                } elseif ($visibility === 'division') {
                    // Artikel Tim Divisi tidak boleh menyisakan link bagikan publik lama.
                    $r = pg_query_params($conn, "UPDATE kb_articles SET judul=$1, kategori=$2, isi=$3, visibility=$4, division=$5, share_token=NULL, share_created_at=NULL, share_created_by=NULL, updated_at=NOW() WHERE id=$6", [$judul, $kat, $isiClean, $visibility, $divisionDb, $id]);
                } else {
                    $r = pg_query_params($conn, "UPDATE kb_articles SET judul=$1, kategori=$2, isi=$3, visibility=$4, division=$5, updated_at=NOW() WHERE id=$6", [$judul, $kat, $isiClean, $visibility, $divisionDb, $id]);
                }
                if ($id > 0 && $editTarget) {
                    $message = $r ? 'Artikel diperbarui.' : 'Gagal: ' . pg_last_error($conn);
                    $messageType = $r ? 'success' : 'danger';
                    if ($r && $imgFailed > 0) $message .= ' ' . $imgFailed . ' gambar gagal diimpor dari sumbernya.';
                    if ($r) {
                        $preserveArticleForm = false;
                        if ($edit) {
                            $edit['judul'] = $judul;
                            $edit['kategori'] = $kat;
                            $edit['isi'] = $isiClean;
                            $edit['visibility'] = $visibility;
                            $edit['division'] = $divisionDb;
                            if ($visibility === 'division') {
                                $edit['share_token'] = null;
                                $edit['share_created_at'] = null;
                                $edit['share_created_by'] = null;
                            }
                        }
                    }
                }
            }
        }
    } elseif ($act === 'art_del') {
        $delId = (int)($_POST['id'] ?? 0);
        $dr = pg_query_params($conn, "SELECT * FROM kb_articles WHERE id = $1", [$delId]);
        $delRow = ($dr && pg_num_rows($dr) > 0) ? pg_fetch_assoc($dr) : null;
        if ($dr) pg_free_result($dr);
        if (!$delRow || !canViewKbArticle($delRow, $user)) {
            $message = 'Artikel tidak ditemukan atau Anda tidak memiliki akses.';
            $messageType = 'danger';
        } else {
            pg_query_params($conn, "DELETE FROM kb_articles WHERE id = $1", [$delId]);
            if ($edit && (int)$edit['id'] === $delId) $edit = null;
            $message = 'Artikel dihapus.';
            $messageType = 'success';
        }
    } elseif ($act === 'tpl_add') {
        $judul = trim($_POST['judul'] ?? '');
        $isi = trim($_POST['isi'] ?? '');
        if ($judul === '' || $isi === '') {
            $message = 'Judul dan isi template wajib diisi.';
            $messageType = 'danger';
        } else {
            $r = pg_query_params($conn, "INSERT INTO kb_templates (judul, isi, created_by) VALUES ($1,$2,$3)", [$judul, $isi, $user['id']]);
            $message = $r ? 'Template ditambahkan.' : 'Gagal: ' . pg_last_error($conn);
            $messageType = $r ? 'success' : 'danger';
        }
    } elseif ($act === 'tpl_del') {
        pg_query_params($conn, "DELETE FROM kb_templates WHERE id = $1", [(int)($_POST['id'] ?? 0)]);
        $message = 'Template dihapus.';
        $messageType = 'success';
    }
}

$arts = [];
$listParams = [];
$listWhere = kbVisibilityFilterSql($user, $listParams);
$ar = pg_query_params($conn, "SELECT * FROM kb_articles WHERE $listWhere ORDER BY updated_at DESC", $listParams);
if ($ar) {
    while ($row = pg_fetch_assoc($ar)) $arts[] = $row;
    pg_free_result($ar);
}
$tpls = [];
$tr = pg_query($conn, "SELECT t.*, u.name AS author FROM kb_templates t LEFT JOIN users u ON u.id = t.created_by ORDER BY t.id");
while ($row = pg_fetch_assoc($tr)) $tpls[] = $row;
pg_free_result($tr);
if (!$preserveArticleForm) {
    if ($edit) {
        $formJudul = $edit['judul'] ?? '';
        $formKat = $edit['kategori'] ?? '';
        $formIsi = $edit['isi'] ?? '';
        $formVisibility = $edit['visibility'] ?? 'all';
        $formDivision = trim((string)($edit['division'] ?? ''));
        if ($formDivision === '') $formDivision = $userDivision;
    } else {
        $formJudul = '';
        $formKat = '';
        $formIsi = '';
        $formVisibility = 'all';
        $formDivision = $userDivision;
    }
}
?>

<h1 class="h4 mb-3">Kelola Basis Solusi</h1>
<?php if ($message): ?><div class="alert alert-<?php echo $messageType; ?>"><?php echo e($message); ?></div><?php endif; ?>

<div class="card mb-4"><div class="card-body">
    <h3 class="h6"><?php echo $edit ? 'Edit Artikel' : 'Tulis Artikel Baru'; ?></h3>
    <form method="POST">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="act" value="<?php echo $edit ? 'art_edit' : 'art_add'; ?>">
        <?php if ($edit): ?><input type="hidden" name="id" value="<?php echo $edit['id']; ?>"><?php endif; ?>
        <div class="row g-2">
            <div class="col-lg-8"><input type="text" name="judul" class="form-control" required maxlength="255" placeholder="Judul solusi" value="<?php echo e($formJudul); ?>"></div>
            <div class="col-lg-4"><input type="text" name="kategori" class="form-control" required maxlength="100" placeholder="Kategori" value="<?php echo e($formKat); ?>"></div>
        </div>
        <div class="row g-2 mt-1">
            <div class="col-lg-4">
                <label for="visibility" class="form-label small mb-1">Akses Artikel</label>
                <select id="visibility" name="visibility" class="form-select">
                    <?php foreach (kbVisibilityOptions() as $vk => $vl): ?>
                    <option value="<?php echo e($vk); ?>"<?php echo $formVisibility === $vk ? ' selected' : ''; ?>><?php echo e($vl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-8" id="divisionWrap">
                <label for="division" class="form-label small mb-1">Divisi Tujuan <span class="text-danger">*</span></label>
                <select id="division" name="division" class="form-select">
                    <option value="">— Pilih divisi —</option>
                    <?php foreach ($divisionOptions as $div): ?>
                    <option value="<?php echo e($div); ?>"<?php echo $formDivision === $div ? ' selected' : ''; ?>><?php echo e($div); ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Hanya user dengan divisi ini (dan admin) yang dapat melihat artikel.</div>
            </div>
        </div>
        <label for="isi" class="form-label mt-3">Isi Artikel <span class="text-danger">*</span></label>
        <textarea id="isi" name="isi" class="form-control" rows="8" placeholder="Langkah solusi…"><?php echo e($formIsi); ?></textarea>
        <div class="form-text">Mendukung format bold, list, link, gambar, dan video MP4. Artikel tampil di Basis Solusi sesuai akses yang dipilih.</div>
        <div class="mt-2 d-flex gap-2">
            <button class="btn btn-primary btn-sm" type="submit"><?php echo $edit ? 'Simpan' : 'Tambah'; ?></button>
            <?php if ($edit): ?><a href="kb_manage.php" class="btn btn-sm btn-secondary">Batal</a><?php endif; ?>
        </div>
    </form>
</div></div>

<div class="card mb-4"><div class="card-body p-0">
    <h3 class="h6 p-3 pb-0">Daftar Artikel (<?php echo count($arts); ?>)</h3>
    <div class="table-responsive"><table class="table table-sm table-hover mb-0">
        <thead class="table-dark"><tr><th>Judul</th><th>Kategori</th><th>Akses</th><th>Update</th><th>Aksi</th></tr></thead>
        <tbody>
            <?php foreach ($arts as $a): ?><tr><td><strong><?php echo e($a['judul']); ?></strong></td><td><?php echo e($a['kategori']); ?></td><td><span class="badge <?php echo kbVisibilityBadgeClass($a['visibility'] ?? 'all'); ?>"><?php echo e(kbVisibilityLabel($a)); ?></span></td><td class="text-nowrap"><?php echo date('d M Y', strtotime($a['updated_at'])); ?></td>
            <td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="kb.php?id=<?php echo $a['id']; ?>">Lihat</a> <a class="btn btn-sm btn-warning" href="kb_manage.php?edit=<?php echo $a['id']; ?>">Edit</a>
            <form method="POST" class="d-inline" onsubmit="return confirm('Hapus artikel ini?')"><?php echo csrf_field(); ?><input type="hidden" name="act" value="art_del"><input type="hidden" name="id" value="<?php echo $a['id']; ?>"><button class="btn btn-sm btn-outline-danger">Hapus</button></form></td></tr><?php endforeach; ?>
        </tbody>
    </table></div>
</div></div>

<div class="card mb-4"><div class="card-body">
    <h3 class="h6">Template Jawaban Cepat (dipakai di modal Tindak Lanjut)</h3>
    <form method="POST" class="row g-2 mb-3">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="act" value="tpl_add">
        <div class="col-lg-4"><input type="text" name="judul" class="form-control" required maxlength="255" placeholder="Judul template"></div>
        <div class="col-lg-6"><input type="text" name="isi" class="form-control" required placeholder="Isi pesan…"></div>
        <div class="col-lg-2"><button class="btn btn-primary w-100" type="submit">Tambah</button></div>
    </form>
    <ul class="list-group list-group-flush">
        <?php foreach ($tpls as $t): ?><li class="list-group-item px-0 d-flex justify-content-between gap-2 align-items-start">
            <span><strong><?php echo e($t['judul']); ?></strong><br><small class="text-secondary"><?php echo e(mb_strimwidth($t['isi'], 0, 160, '…')); ?></small></span>
            <form method="POST" class="d-inline" onsubmit="return confirm('Hapus template ini?')"><?php echo csrf_field(); ?><input type="hidden" name="act" value="tpl_del"><input type="hidden" name="id" value="<?php echo $t['id']; ?>"><button class="btn btn-sm btn-outline-danger">Hapus</button></form>
        </li><?php endforeach; ?>
    </ul>
</div></div>

<?php pg_close($conn); ?>

<script src="assets/vendor/toastui/toastui-editor-all.min.js"></script>
<script src="assets/js/helpdesk-markdown-editor.js"></script>
<script>
(function () {
    var isi = document.getElementById('isi');
    if (window.createHelpdeskEditor && isi) {
        window.createHelpdeskEditor(isi).catch(function () { /* fallback ke textarea biasa */ });
    }

    var vis = document.getElementById('visibility');
    var divWrap = document.getElementById('divisionWrap');
    if (vis && divWrap) {
        var syncVisibility = function () {
            if (vis.value === 'division') divWrap.classList.remove('d-none');
            else divWrap.classList.add('d-none');
        };
        vis.addEventListener('change', syncVisibility);
        syncVisibility();
    }
})();
</script>

<?php require_once 'includes/footer.php'; ?>
