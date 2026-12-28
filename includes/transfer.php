<?php
// Helper transfer dua arah Tiket <-> Change Request.
// Dipakai oleh transfer_ticket.php, transfer_cr.php, view_ticket.php,
// view_cr.php, ticket_action.php, dan cr_action.php.
// Butuh config.php (koneksi + e()) sudah dimuat lebih dulu.

if (!function_exists('canTransferTicket')) {
    /**
     * Transfer tiket = staf (admin/teknisi), sejalan dengan tindak lanjut operasional.
     */
    function canTransferTicket($ticket, $user)
    {
        return in_array($user['role'] ?? null, ['admin', 'teknisi'], true);
    }
}

if (!function_exists('canTransferCr')) {
    /**
     * Transfer CR = staf (admin/teknisi).
     */
    function canTransferCr($cr, $user)
    {
        return in_array($user['role'] ?? null, ['admin', 'teknisi'], true);
    }
}

if (!function_exists('getTransferTargetForTicket')) {
    /**
     * CR hasil transfer dari tiket, atau null bila belum pernah ditransfer.
     */
    function getTransferTargetForTicket($conn, $ticketId)
    {
        $ticketId = (int)$ticketId;
        if ($ticketId <= 0) return null;
        $r = pg_query_params(
            $conn,
            "SELECT id, cr_number, status, created_at FROM change_requests WHERE source_ticket_id = $1 ORDER BY id ASC LIMIT 1",
            [$ticketId]
        );
        if (!$r || pg_num_rows($r) === 0) {
            if ($r) pg_free_result($r);
            return null;
        }
        $row = pg_fetch_assoc($r);
        pg_free_result($r);
        return $row;
    }
}

if (!function_exists('getTransferTargetForCr')) {
    /**
     * Tiket hasil transfer dari CR, atau null bila belum pernah ditransfer.
     */
    function getTransferTargetForCr($conn, $crId)
    {
        $crId = (int)$crId;
        if ($crId <= 0) return null;
        $r = pg_query_params(
            $conn,
            "SELECT id, ticket_number, status, created_at FROM tickets WHERE source_cr_id = $1 ORDER BY id ASC LIMIT 1",
            [$crId]
        );
        if (!$r || pg_num_rows($r) === 0) {
            if ($r) pg_free_result($r);
            return null;
        }
        $row = pg_fetch_assoc($r);
        pg_free_result($r);
        return $row;
    }
}

if (!function_exists('getTransferSourceCr')) {
    /**
     * Ringkasan CR asal untuk tiket hasil transfer.
     */
    function getTransferSourceCr($conn, $crId)
    {
        $crId = (int)$crId;
        if ($crId <= 0) return null;
        $r = pg_query_params($conn, "SELECT id, cr_number, status FROM change_requests WHERE id = $1", [$crId]);
        if (!$r || pg_num_rows($r) === 0) {
            if ($r) pg_free_result($r);
            return null;
        }
        $row = pg_fetch_assoc($r);
        pg_free_result($r);
        return $row;
    }
}

if (!function_exists('getTransferSourceTicket')) {
    /**
     * Ringkasan tiket asal untuk CR hasil transfer.
     */
    function getTransferSourceTicket($conn, $ticketId)
    {
        $ticketId = (int)$ticketId;
        if ($ticketId <= 0) return null;
        $r = pg_query_params($conn, "SELECT id, ticket_number, status FROM tickets WHERE id = $1", [$ticketId]);
        if (!$r || pg_num_rows($r) === 0) {
            if ($r) pg_free_result($r);
            return null;
        }
        $row = pg_fetch_assoc($r);
        pg_free_result($r);
        return $row;
    }
}

if (!function_exists('transferCopyAttachment')) {
    /**
     * Salin lampiran dari record sumber ke folder record target.
     * File asal TIDAK dipindahkan/dihapus.
     * Return [pathRelatif, namaAsli] atau [null, null] bila tidak ada sumber.
     * Return [false, false] + $error bila gagal.
     */
    function transferCopyAttachment($srcPath, $srcOriginal, $destDirRel = 'uploads/change_requests', &$error = null)
    {
        $error = null;
        $srcPath = trim((string)$srcPath);
        if ($srcPath === '') return [null, null];

        $root = realpath(__DIR__ . '/..');
        if ($root === false) {
            $error = 'Folder aplikasi tidak ditemukan.';
            return [false, false];
        }

        $srcAbs = realpath($root . '/' . ltrim(str_replace('\\', '/', $srcPath), '/'));
        $uploadsRoot = realpath($root . '/uploads');
        if ($srcAbs === false || !is_file($srcAbs)) {
            $error = 'Lampiran sumber tidak ditemukan.';
            return [false, false];
        }
        if ($uploadsRoot === false || strpos($srcAbs, $uploadsRoot . DIRECTORY_SEPARATOR) !== 0) {
            $error = 'Path lampiran sumber tidak valid.';
            return [false, false];
        }

        $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'zip', 'rar'];
        $ext = strtolower(pathinfo($srcAbs, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            $error = 'Jenis file lampiran tidak diizinkan.';
            return [false, false];
        }

        $destDirRel = trim(str_replace('\\', '/', (string)$destDirRel), '/');
        if (!in_array($destDirRel, ['uploads/tickets', 'uploads/change_requests'], true)) {
            $error = 'Folder tujuan lampiran tidak valid.';
            return [false, false];
        }

        $dir = $root . '/' . $destDirRel;
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            $error = 'Folder upload tidak bisa dibuat.';
            return [false, false];
        }

        $original = trim((string)$srcOriginal);
        if ($original === '') $original = basename($srcAbs);
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($original, PATHINFO_FILENAME));
        $safe = substr($safe !== '' ? $safe : 'lampiran', 0, 60);
        $stored = date('Ym') . '_' . bin2hex(random_bytes(6)) . '_' . $safe . '.' . $ext;
        $dest = $dir . '/' . $stored;

        if (!@copy($srcAbs, $dest)) {
            $error = 'Gagal menyalin lampiran.';
            return [false, false];
        }
        @chmod($dest, 0644);

        return [$destDirRel . '/' . $stored, $original];
    }
}

if (!function_exists('markTicketTransferred')) {
    /**
     * Tutup tiket asal + catat riwayat transfer. Harus dipanggil dalam transaksi.
     * Return [true, null] atau [false, 'pesan error'].
     */
    function markTicketTransferred($conn, $ticket, $crNumber, $actorId, $actorName)
    {
        $id = (int)($ticket['id'] ?? 0);
        if ($id <= 0) return [false, 'Tiket tidak valid.'];
        $from = (string)($ticket['status'] ?? 'open');

        $u = pg_query_params(
            $conn,
            "UPDATE tickets SET status='closed', resolved_at=COALESCE(resolved_at, NOW()), closed_at=NOW(), updated_at=NOW() WHERE id=$1",
            [$id]
        );
        if (!$u) return [false, 'Gagal menutup tiket asal: ' . pg_last_error($conn)];

        $note = 'Ditransfer menjadi CR ' . $crNumber . ' oleh ' . $actorName . '.';
        $h = pg_query_params(
            $conn,
            "INSERT INTO ticket_history (ticket_id, actor_id, from_status, to_status, note) VALUES ($1,$2,$3,'closed',$4)",
            [$id, (int)$actorId, $from, $note]
        );
        if (!$h) return [false, 'Gagal menyimpan riwayat transfer tiket: ' . pg_last_error($conn)];

        return [true, null];
    }
}

if (!function_exists('markCrTransferred')) {
    /**
     * Tutup CR asal + catat riwayat transfer. Harus dipanggil dalam transaksi.
     * Return [true, null] atau [false, 'pesan error'].
     */
    function markCrTransferred($conn, $cr, $ticketNumber, $actorId, $actorName)
    {
        $id = (int)($cr['id'] ?? 0);
        if ($id <= 0) return [false, 'CR tidak valid.'];
        $from = (string)($cr['status'] ?? 'open');

        $u = pg_query_params(
            $conn,
            "UPDATE change_requests SET status='closed', resolved_at=COALESCE(resolved_at, NOW()), closed_at=NOW(), updated_at=NOW() WHERE id=$1",
            [$id]
        );
        if (!$u) return [false, 'Gagal menutup CR asal: ' . pg_last_error($conn)];

        $note = 'Ditransfer menjadi tiket ' . $ticketNumber . ' oleh ' . $actorName . '.';
        $h = pg_query_params(
            $conn,
            "INSERT INTO change_request_history (cr_id, actor_id, from_status, to_status, note) VALUES ($1,$2,$3,'closed',$4)",
            [$id, (int)$actorId, $from, $note]
        );
        if (!$h) return [false, 'Gagal menyimpan riwayat transfer CR: ' . pg_last_error($conn)];

        return [true, null];
    }
}

if (!function_exists('buildTicketDescriptionFromCr')) {
    /**
     * Gabungkan keterangan CR + rincian item menjadi HTML siap editor tiket.
     */
    function buildTicketDescriptionFromCr($cr, $items)
    {
        $base = (string)($cr['keterangan'] ?? '');
        if ($base !== '' && strip_tags($base) === $base) {
            $base = nl2br(htmlspecialchars($base, ENT_QUOTES, 'UTF-8'));
        }

        if (!empty($items)) {
            $base .= '<h3>Rincian Perubahan</h3><ul>';
            foreach ($items as $it) {
                $base .= '<li><strong>' . e($it['jenis'] ?? '-') . ':</strong> ' . nl2br(e($it['uraian'] ?? '-'));
                if (trim((string)($it['alasan'] ?? '')) !== '') {
                    $base .= '<br><em>Alasan / Manfaat:</em> ' . nl2br(e($it['alasan']));
                }
                $base .= '</li>';
            }
            $base .= '</ul>';
        }

        return $base;
    }
}
