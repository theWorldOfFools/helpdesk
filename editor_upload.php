<?php
// Endpoint upload media untuk editor markdown (komentar, deskripsi tiket/CR,
// todo, agenda meeting). Menerima gambar (maks 5MB) dan video MP4 (maks 50MB).
// Wajib login + CSRF. Gambar disimpan ke uploads/editor/, video ke
// uploads/editor/videos/ agar terpisah dan mudah dibersihkan.
require_once 'config.php';

if (!isLoggedIn()) {
    jsonResponse(['error' => ['message' => 'Sesi login tidak valid. Silakan login ulang.']], 401);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(['error' => ['message' => 'Metode tidak diizinkan.']], 405);
}

if (!verifyCsrf()) {
    jsonResponse(['error' => ['message' => 'Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.']], 419);
}

if (!isset($_FILES['upload']) || !is_array($_FILES['upload'])) {
    jsonResponse(['error' => ['message' => 'Tidak ada file yang diunggah.']], 400);
}

$f = $_FILES['upload'];
if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    jsonResponse(['error' => ['message' => 'Tidak ada file yang dipilih.']], 400);
}
$uploadError = (int)($f['error'] ?? 0);
if ($uploadError !== UPLOAD_ERR_OK) {
    if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
        jsonResponse(['error' => ['message' => 'Ukuran file melebihi batas server.']], 413);
    }
    jsonResponse(['error' => ['message' => 'Upload file gagal (kode ' . $uploadError . ').']], 400);
}

$tmpPath = $f['tmp_name'] ?? '';
if (!is_uploaded_file($tmpPath)) {
    jsonResponse(['error' => ['message' => 'File upload tidak valid.']], 400);
}

$size = @filesize($tmpPath);
if ($size === false || $size <= 0) {
    jsonResponse(['error' => ['message' => 'File kosong.']], 400);
}

$originalName = basename((string)($f['name'] ?? 'file'));

// --- Gambar: JPG/PNG/GIF/WEBP, maksimal 5MB ---
$info = @getimagesize($tmpPath);
if ($info !== false) {
    $typeToExt = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];
    if (!isset($typeToExt[$info[2]])) {
        jsonResponse(['error' => ['message' => 'File bukan gambar yang didukung. Gunakan JPG, PNG, GIF, atau WEBP.']], 415);
    }

    $allowedMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, $allowedMime, true)) {
        jsonResponse(['error' => ['message' => 'Tipe gambar tidak didukung.']], 415);
    }

    if ($size > HELPDESK_EDITOR_IMAGE_MAX_BYTES) {
        jsonResponse(['error' => ['message' => 'Ukuran gambar maksimal 5MB.']], 413);
    }

    $bytes = @file_get_contents($tmpPath);
    if ($bytes === false) {
        jsonResponse(['error' => ['message' => 'Gagal membaca file gambar.']], 500);
    }

    $url = editor_store_image_bytes($bytes, $storeError);
    if (!$url) {
        jsonResponse(['error' => ['message' => $storeError ?: 'Gagal menyimpan gambar.']], 500);
    }

    jsonResponse(['url' => $url, 'type' => 'image', 'name' => $originalName]);
}

// --- Video: hanya MP4, maksimal 50MB ---
if ($size > HELPDESK_EDITOR_VIDEO_MAX_BYTES) {
    jsonResponse(['error' => ['message' => 'Ukuran video maksimal 50MB.']], 413);
}

if (!editor_video_is_mp4($tmpPath)) {
    jsonResponse(['error' => ['message' => 'File bukan gambar/video yang didukung. Gunakan gambar JPG/PNG/GIF/WEBP atau video MP4.']], 415);
}

$url = editor_store_video_upload($tmpPath, $storeError);
if (!$url) {
    jsonResponse(['error' => ['message' => $storeError ?: 'Gagal menyimpan video.']], 500);
}

jsonResponse(['url' => $url, 'type' => 'video', 'name' => $originalName]);
