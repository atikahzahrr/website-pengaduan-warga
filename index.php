<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

$views = require __DIR__ . '/views.php';
$page  = $_GET['page'] ?? '';

/* Autentikasi (login/logout/registrasi) diproses lebih dulu, sebelum gerbang akses. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['login', 'logout', 'register', 'cari_admin'], true)) {
    require __DIR__ . '/actions.php';   // selalu berakhir dengan redirect
    exit;
}

/* Halaman login & registrasi berdiri sendiri (tanpa sidebar dashboard). */
if ($page === 'login') {
    if (isLoggedIn()) {
        header('Location: ?page=' . homePage());
        exit;
    }
    require __DIR__ . '/pages/login.php';
    exit;
}

/* Aktivasi akun admin: hanya untuk nama yang sudah didaftarkan superadmin (tabel admin_terdaftar). */
if ($page === 'register') {
    if (isLoggedIn()) {
        header('Location: ?page=' . homePage());
        exit;
    }
    require __DIR__ . '/pages/register.php';
    exit;
}

/* Semua halaman lain butuh sesi login yang valid. */
requireLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require __DIR__ . '/actions.php';   // selalu berakhir dengan redirect
}

/* Halaman awal: admin langsung ke dashboard divisinya, superadmin ke distribusi. */
if ($page === '' || !isset($views[$page])) {
    header('Location: ?page=' . homePage());
    exit;
}

/* Isolasi per peran: admin divisi hanya boleh membuka halaman divisinya; superadmin hanya memantau. */
if (!pageAllowed($page)) {
    flash(isAdminDivisi() ? 'Halaman tersebut tidak tersedia untuk admin divisi.' : 'Halaman tersebut khusus admin divisi. Superadmin hanya dapat memantau.');
    header('Location: ?page=' . homePage());
    exit;
}
[$title, $description, $file] = $views[$page];

if (in_array($page, ['admin', 'kelola-divisi', 'form-kategori'], true)) requireSuperadmin();

require __DIR__ . '/partials/header.php';
require __DIR__ . "/pages/{$file}.php";
require __DIR__ . '/partials/footer.php';
