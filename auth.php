<?php
declare(strict_types=1);


const LOGIN_MAX_ATTEMPT = 5;   
const LOGIN_LOCK_TIME   = 60;  

/** Akun yang sedang login (null bila belum masuk). */
function currentUser(): ?array
{
    $user = $_SESSION['user'] ?? null;
    return is_array($user) ? $user : null;
}

function isLoggedIn(): bool
{
    return currentUser() !== null;
}

function isSuperadmin(): bool
{
    return (currentUser()['role'] ?? '') === 'superadmin';
}

/** Nama peran untuk ditampilkan. */
function roleLabel(?string $role): string
{
    if ($role === 'superadmin') return 'Superadmin';
    if ($role === 'admin') return 'Admin';
    return $role ? ucfirst((string)$role) : 'Pengguna';
}

/** Validasi format username untuk registrasi/login. */
function validUsername(string $username): bool
{
    return (bool)preg_match('/^[a-z0-9._-]{3,60}$/', $username);
}

/** Validasi kekuatan kata sandi. */
function validatePassword(string $password): string
{
    if (strlen($password) < 8) return 'Kata sandi minimal 8 karakter.';
    return '';
}

/**
 * Verifikasi kredensial lalu isi sesi. Mengembalikan false bila nama pengguna
 * tidak dikenal, kata sandi salah, atau akun sedang dinonaktifkan.
 */
function loginUser(string $username, string $password): bool
{
    $user = row('SELECT * FROM users WHERE username = ?', [$username]);
    if (!$user || !(int)$user['status_aktif']) return false;
    if (!password_verify($password, $user['password_hash'])) return false;

    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET password_hash = ? WHERE id_user = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id_user']]);
    }

    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id_user'  => (int)$user['id_user'],
        'username' => $user['username'],
        'nama'     => $user['nama_lengkap'],
        'role'     => $user['role'],
        'dinas'    => $user['dinas'] ?? '',
    ];

    db()->prepare('UPDATE users SET terakhir_masuk = ? WHERE id_user = ?')
        ->execute([date('Y-m-d H:i:s'), $user['id_user']]);

    return true;
}

/** Akhiri sesi login secara penuh. */
function logoutUser(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
    }
    session_destroy();
}

/* ---------- Pembatasan percobaan login sederhana ---------- */

function loginLockedFor(): int
{
    $lock = (int)($_SESSION['login_lock'] ?? 0);
    return $lock > time() ? $lock - time() : 0;
}

function registerLoginFail(): void
{
    $fail = (int)($_SESSION['login_fail'] ?? 0) + 1;
    $_SESSION['login_fail'] = $fail;
    if ($fail >= LOGIN_MAX_ATTEMPT) {
        $_SESSION['login_fail'] = 0;
        $_SESSION['login_lock'] = time() + LOGIN_LOCK_TIME;
    }
}

function clearLoginFails(): void
{
    unset($_SESSION['login_fail'], $_SESSION['login_lock']);
}

/* ---------- Gerbang akses ---------- */

function requireLogin(): void
{
    if (!isLoggedIn()) {
        header('Location: ?page=login');
        exit;
    }
}

function requireSuperadmin(): void
{
    requireLogin();
    if (!isSuperadmin()) {
        flash('Halaman tersebut hanya dapat diakses oleh superadmin.');
        header('Location: ?page=' . homePage());
        exit;
    }
}

/* ---------- Peran & isolasi divisi ---------- */

/** Admin divisi (bukan superadmin): hanya melihat dan mengelola aduan divisinya sendiri. */
function isAdminDivisi(): bool
{
    return (currentUser()['role'] ?? '') === 'admin';
}

function requireAdminDivisi(): void
{
    requireLogin();
    if (!isAdminDivisi()) {
        throw new RuntimeException('Hanya admin divisi yang dapat mengubah aduan dan progress. Superadmin hanya dapat memantau.');
    }
}

/** Halaman awal setelah masuk: admin langsung ke dashboard divisinya, superadmin ke distribusi. */
function homePage(): string
{
    return isAdminDivisi() ? 'dashboard-divisi' : 'distribusi';
}

/** Halaman yang boleh dibuka admin divisi. Selain ini hanya untuk superadmin. */
const ADMIN_PAGES = ['dashboard-divisi', 'laporan', 'form-aduan', 'form-progress', 'kelola-pengadu', 'form-pengadu', 'cctv', 'kepuasan', 'akun'];
/** Halaman yang khusus admin divisi (superadmin hanya memantau, tidak mengubah). */
const ADMIN_ONLY_PAGES = ['dashboard-divisi', 'form-aduan', 'form-progress'];

function pageAllowed(string $page): bool
{
    if (isAdminDivisi()) return in_array($page, ADMIN_PAGES, true);
    return !in_array($page, ADMIN_ONLY_PAGES, true);
}

/** Divisi milik akun yang sedang login (dibaca dari database, bukan sesi, agar perubahan langsung berlaku). */
function currentDivisi(): ?array
{
    $u = currentUser();
    if (!$u) return null;
    return row('SELECT d.* FROM users u JOIN divisi d ON d.id_divisi = u.id_divisi WHERE u.id_user = ?', [$u['id_user']]);
}

/**
 * Daftar id_kategori yang boleh dilihat akun ini.
 * null = semua kategori (superadmin); array kosong = admin tanpa divisi (tidak melihat apa pun).
 */
function scopeKategoriIds(): ?array
{
    if (!isAdminDivisi()) return null;
    $d = currentDivisi();
    if (!$d) return [];
    return array_column(rows('SELECT id_kategori FROM kategori WHERE id_kategori = ? OR dinas_penanggung_jawab = ?',
        [(string)($d['id_kategori'] ?? ''), $d['nama_divisi']]), 'id_kategori');
}

/** Potongan WHERE + parameter untuk membatasi kolom kategori sesuai divisi. Superadmin: tanpa batas. */
function scopeFilter(string $col = 'a.id_kategori'): array
{
    $ids = scopeKategoriIds();
    if ($ids === null) return ['1 = 1', []];
    if (!$ids) return ['0 = 1', []];
    return ["{$col} IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
}

/** Apakah aduan ini termasuk divisi akun yang sedang login. */
function aduanInScope(string $idAduan): bool
{
    [$sql, $par] = scopeFilter('a.id_kategori');
    return (bool)row("SELECT 1 FROM aduan a WHERE a.id_aduan = ? AND {$sql}", [$idAduan, ...$par]);
}
