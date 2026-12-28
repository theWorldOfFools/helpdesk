<?php
// Helper visibilitas artikel Basis Solusi.
// visibility: 'all' = semua user login; 'division' = hanya user pada divisi target.
// Butuh fungsi dari config.php — jangan panggil sebelum config.php dimuat.

if (!function_exists('kbVisibilityOptions')) {
    function kbVisibilityOptions()
    {
        return ['all' => 'Semua User', 'division' => 'Tim Divisi'];
    }
}

if (!function_exists('kbVisibilityBadgeClass')) {
    function kbVisibilityBadgeClass($visibility)
    {
        return ($visibility === 'division') ? 'text-bg-warning' : 'text-bg-success';
    }
}

if (!function_exists('kbVisibilityLabel')) {
    function kbVisibilityLabel($article)
    {
        $vis = $article['visibility'] ?? 'all';
        if ($vis === 'division') {
            $div = trim((string)($article['division'] ?? ''));
            return 'Tim Divisi' . ($div !== '' ? ': ' . $div : '');
        }
        return 'Semua User';
    }
}

if (!function_exists('canViewKbArticle')) {
    function canViewKbArticle($article, $user)
    {
        if (!$article) return false;
        $vis = $article['visibility'] ?? 'all';
        if ($vis !== 'division') return true;
        // Admin tetap bisa melihat/mengelola seluruh artikel.
        if (($user['role'] ?? '') === 'admin') return true;
        $userDiv = trim((string)($user['division'] ?? ''));
        $targetDiv = trim((string)($article['division'] ?? ''));
        return $userDiv !== '' && $targetDiv !== '' && $userDiv === $targetDiv;
    }
}

if (!function_exists('kbVisibilityFilterSql')) {
    // Kondisi WHERE visibilitas artikel untuk daftar/pencarian (alias opsional).
    // Placeholder param ditambahkan ke $params agar bisa digabung dengan filter lain.
    function kbVisibilityFilterSql($user, array &$params, $alias = '')
    {
        if (($user['role'] ?? '') === 'admin') return '1=1';
        $col = $alias !== '' ? $alias . '.' : '';
        $conds = ["({$col}visibility = 'all' OR {$col}visibility IS NULL)"];
        $userDiv = trim((string)($user['division'] ?? ''));
        if ($userDiv !== '') {
            $params[] = $userDiv;
            $conds[] = "({$col}visibility = 'division' AND btrim(COALESCE({$col}division, '')) = $" . count($params) . ')';
        }
        return '(' . implode(' OR ', $conds) . ')';
    }
}
