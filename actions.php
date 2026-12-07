<?php
declare(strict_types=1);
/** Handler POST: login/logout, simpan/arsip aduan, update progress, simpan pengadu, kelola admin. */

if (!hash_equals(csrfToken(), $_POST['csrf'] ?? '')) {
    http_response_code(400);
    exit('Token keamanan tidak valid.');
}

$pdo    = db();
$action = $_POST['action'] ?? '';
$back   = $_POST['back'] ?? 'laporan';

function field(string $key, int $max = 255): string
{
    return mb_substr(trim((string)($_POST[$key] ?? '')), 0, $max);
}

/**
 * Baca divisi dari POST (`id_divisi`). Mengembalikan [id|null, namaDivisi].
 * Kosong = tanpa divisi. Divisi harus ada dan aktif, kecuali id yang boleh tetap ($bolehTetap).
 */
function postDivisi(string $key = 'id_divisi', int $bolehTetap = 0): array
{
    $id = (int)($_POST[$key] ?? 0);
    if ($id <= 0) return [null, ''];
    $d = row('SELECT id_divisi, nama_divisi, status_aktif FROM divisi WHERE id_divisi = ?', [$id]);
    if (!$d || ((int)$d['status_aktif'] !== 1 && $id !== $bolehTetap)) {
        throw new RuntimeException('Divisi tidak valid atau tidak aktif. Pilih dari daftar.');
    }
    return [(int)$d['id_divisi'], (string)$d['nama_divisi']];
}

/** Validasi kata sandi baru (minimal 8 karakter). */
function passwordStrength(string $password): string
{
    if (strlen($password) < 8) return 'Kata sandi minimal 8 karakter.';
    return '';
}

try {
    switch ($action) {
        case 'cari_admin':
            // Langkah 1 aktivasi: admin memanggil namanya; divisi diambil dari daftar yang diisi superadmin.
            $kunci = loginLockedFor();
            if ($kunci > 0) { flash("Terlalu banyak percobaan. Coba lagi dalam {$kunci} detik."); $back = 'register'; break; }
            $nama = field('nama_lengkap', 100);
            $t = $nama === '' ? null : row('SELECT t.id_terdaftar FROM admin_terdaftar t WHERE t.nama_lengkap = ? AND t.id_user IS NULL', [$nama]);
            if (!$t) {
                registerLoginFail();
                flash('Nama tidak ditemukan di daftar admin atau sudah diaktivasi. Periksa penulisan nama, atau hubungi superadmin.');
                $back = 'register';
                break;
            }
            clearLoginFails();
            $_SESSION['reg_terdaftar'] = (int)$t['id_terdaftar'];
            $back = 'register';
            break;

        case 'register':
            // Langkah 2: nama, divisi, dan peran dikunci dari daftar superadmin; admin hanya memilih username & sandi.
            $idT = (int)($_SESSION['reg_terdaftar'] ?? 0);
            $t = $idT ? row('SELECT t.*, d.nama_divisi, d.status_aktif AS divisi_aktif FROM admin_terdaftar t JOIN divisi d ON d.id_divisi = t.id_divisi WHERE t.id_terdaftar = ? AND t.id_user IS NULL', [$idT]) : null;
            if (!$t) { unset($_SESSION['reg_terdaftar']); throw new RuntimeException('Sesi aktivasi berakhir. Panggil nama Anda sekali lagi.'); }
            $username = mb_strtolower(field('username', 60));
            $password = (string)($_POST['password'] ?? '');
            $konfirm  = (string)($_POST['password2'] ?? '');
            if (!validUsername($username)) {
                throw new RuntimeException('Nama pengguna 3–60 karakter: huruf kecil, angka, titik, garis, atau garis bawah.');
            }
            $err = validatePassword($password);
            if ($err !== '') throw new RuntimeException($err);
            if ($password !== $konfirm) throw new RuntimeException('Konfirmasi kata sandi tidak sama.');
            if (row('SELECT id_user FROM users WHERE username = ?', [$username])) {
                throw new RuntimeException('Nama pengguna sudah digunakan.');
            }
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO users (username,nama_lengkap,password_hash,role,dinas,id_divisi,status_aktif) VALUES (?,?,?,?,?,?,1)')
                    ->execute([$username, $t['nama_lengkap'], password_hash($password, PASSWORD_DEFAULT), 'admin', $t['nama_divisi'], (int)$t['id_divisi']]);
                $klaim = $pdo->prepare('UPDATE admin_terdaftar SET id_user = ?, diaktifkan_at = ? WHERE id_terdaftar = ? AND id_user IS NULL');
                $klaim->execute([(int)$pdo->lastInsertId(), date('Y-m-d H:i:s'), $idT]);
                if ($klaim->rowCount() !== 1) throw new RuntimeException('Nama ini baru saja diaktivasi. Hubungi superadmin.');
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $ex;
            }
            unset($_SESSION['reg_terdaftar']);
            $_SESSION['old_username'] = $username;
            flash('Akun aktif untuk divisi ' . $t['nama_divisi'] . '. Silakan masuk.');
            $back = 'login';
            break;

        case 'save_admin_terdaftar':
            requireSuperadmin();
            $nama = field('nama_lengkap', 100);
            [$idDivisi] = postDivisi();
            if ($nama === '' || !$idDivisi) throw new RuntimeException('Nama lengkap dan divisi wajib diisi.');
            if (row('SELECT 1 FROM admin_terdaftar WHERE nama_lengkap = ?', [$nama])) throw new RuntimeException('Nama tersebut sudah ada di daftar admin.');
            if (row('SELECT 1 FROM users WHERE nama_lengkap = ? COLLATE NOCASE', [$nama])) throw new RuntimeException('Sudah ada akun dengan nama tersebut.');
            $pdo->prepare('INSERT INTO admin_terdaftar (nama_lengkap, id_divisi) VALUES (?, ?)')->execute([$nama, $idDivisi]);
            flash("{$nama} masuk daftar admin. Beri tahu yang bersangkutan untuk aktivasi di halaman Daftar.");
            $back = 'admin';
            break;

        case 'delete_admin_terdaftar':
            requireSuperadmin();
            $n = $pdo->prepare('DELETE FROM admin_terdaftar WHERE id_terdaftar = ? AND id_user IS NULL');
            $n->execute([(int)($_POST['id_terdaftar'] ?? 0)]);
            flash($n->rowCount() ? 'Nama dihapus dari daftar admin.' : 'Hanya nama yang belum diaktivasi yang bisa dihapus.');
            $back = 'admin';
            break;

        case 'login':
            $username = field('username', 60);
            $password = (string)($_POST['password'] ?? '');
            $kunci = loginLockedFor();
            if ($kunci > 0) {
                flash("Terlalu banyak percobaan login. Coba lagi dalam {$kunci} detik.");
                $_SESSION['old_username'] = $username;
                $back = 'login';
                break;
            }
            if ($username === '' || $password === '') {
                flash('Nama pengguna dan kata sandi wajib diisi.');
                $_SESSION['old_username'] = $username;
                $back = 'login';
                break;
            }
            if (loginUser($username, $password)) {
                clearLoginFails();
                unset($_SESSION['old_username']);
                flash('Selamat datang di Dashboard Aduan Masyarakat.');
                $back = homePage();
            } else {
                registerLoginFail();
                flash('Nama pengguna atau kata sandi salah.');
                $_SESSION['old_username'] = $username;
                $back = 'login';
            }
            break;

        case 'logout':
            logoutUser();
            header('Location: ?page=login');
            exit;

        case 'save_admin':
            requireSuperadmin();
            $username = mb_strtolower(field('username', 60));
            $nama     = field('nama_lengkap', 100);
            [$idDivisi, $dinas] = postDivisi();
            $role     = ($_POST['role'] ?? 'admin') === 'superadmin' ? 'superadmin' : 'admin';
            $password = (string)($_POST['password'] ?? '');
            $konfirm  = (string)($_POST['password2'] ?? '');
            if (!validUsername($username)) {
                throw new RuntimeException('Nama pengguna 3–60 karakter: huruf kecil, angka, titik, garis, atau garis bawah.');
            }
            if ($nama === '') throw new RuntimeException('Nama lengkap wajib diisi.');
            $err = validatePassword($password);
            if ($err !== '') throw new RuntimeException($err);
            if ($password !== $konfirm) throw new RuntimeException('Konfirmasi kata sandi tidak sama.');
            if (row('SELECT id_user FROM users WHERE username = ?', [$username])) {
                throw new RuntimeException('Nama pengguna sudah digunakan akun lain.');
            }
            $pdo->prepare('INSERT INTO users (username,nama_lengkap,password_hash,role,dinas,id_divisi,status_aktif) VALUES (?,?,?,?,?,?,1)')
                ->execute([$username, $nama, password_hash($password, PASSWORD_DEFAULT), $role, $dinas, $idDivisi]);
            flash("Akun admin {$username} berhasil dibuat.");
            $back = 'admin';
            break;

        case 'toggle_admin':
            requireSuperadmin();
            $id = (int)($_POST['id_user'] ?? 0);
            $u  = row('SELECT * FROM users WHERE id_user = ?', [$id]);
            if (!$u) throw new RuntimeException('Akun tidak ditemukan.');
            if ($u['role'] === 'superadmin' && (int)$u['status_aktif']) {
                $aktifSuper = (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'superadmin' AND status_aktif = 1");
                if ($aktifSuper <= 1) throw new RuntimeException('Superadmin aktif terakhir tidak dapat dinonaktifkan.');
            }
            $pdo->prepare('UPDATE users SET status_aktif = 1 - status_aktif WHERE id_user = ?')->execute([$id]);
            flash('Status akun ' . $u['username'] . ' diperbarui.');
            $back = 'admin';
            break;

        case 'reset_admin_password':
            requireSuperadmin();
            $id       = (int)($_POST['id_user'] ?? 0);
            $password = (string)($_POST['password'] ?? '');
            $konfirm  = (string)($_POST['password2'] ?? '');
            $u        = row('SELECT username FROM users WHERE id_user = ?', [$id]);
            if (!$u) throw new RuntimeException('Akun tidak ditemukan.');
            $err = validatePassword($password);
            if ($err !== '') throw new RuntimeException($err);
            if ($password !== $konfirm) throw new RuntimeException('Konfirmasi kata sandi tidak sama.');
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id_user = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
            flash('Kata sandi ' . $u['username'] . ' berhasil diperbarui.');
            $back = 'admin';
            break;

        case 'delete_admin':
            requireSuperadmin();
            $id = (int)($_POST['id_user'] ?? 0);
            $u  = row('SELECT * FROM users WHERE id_user = ?', [$id]);
            if (!$u) throw new RuntimeException('Akun tidak ditemukan.');
            if ($id === (int)(currentUser()['id_user'] ?? 0)) throw new RuntimeException('Akun yang sedang digunakan tidak dapat dihapus.');
            if ($u['role'] === 'superadmin') {
                $jumlahSuper = (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'superadmin'");
                if ($jumlahSuper <= 1) throw new RuntimeException('Superadmin terakhir tidak dapat dihapus.');
            }
            $pdo->prepare('DELETE FROM users WHERE id_user = ?')->execute([$id]);
            flash('Akun ' . $u['username'] . ' dihapus.');
            $back = 'admin';
            break;

        case 'set_admin_divisi':
            requireSuperadmin();
            $id = (int)($_POST['id_user'] ?? 0);
            $u  = row('SELECT username, id_divisi FROM users WHERE id_user = ?', [$id]);
            if (!$u) throw new RuntimeException('Akun tidak ditemukan.');
            [$idDivisi, $dinas] = postDivisi('id_divisi', (int)($u['id_divisi'] ?? 0));
            $pdo->prepare('UPDATE users SET id_divisi = ?, dinas = ? WHERE id_user = ?')->execute([$idDivisi, $dinas, $id]);
            if ($id === (int)(currentUser()['id_user'] ?? 0)) $_SESSION['user']['dinas'] = $dinas;
            flash('Divisi akun ' . $u['username'] . ' diperbarui.');
            $back = 'admin';
            break;

        case 'save_divisi':
            requireSuperadmin();
            $id   = (int)($_POST['id_divisi'] ?? 0);
            $nama = field('nama_divisi', 120);
            if ($nama === '') throw new RuntimeException('Nama divisi wajib diisi.');
            if (row('SELECT id_divisi FROM divisi WHERE nama_divisi = ? AND id_divisi != ?', [$nama, $id])) {
                throw new RuntimeException('Nama divisi sudah digunakan.');
            }
            if ($id > 0) {
                $lama = row('SELECT nama_divisi FROM divisi WHERE id_divisi = ?', [$id]);
                if (!$lama) throw new RuntimeException('Divisi tidak ditemukan.');
                // Kategori divisi (id_kategori) tidak diubah di sini; hanya nama yang diperbarui.
                $pdo->prepare('UPDATE divisi SET nama_divisi = ? WHERE id_divisi = ?')->execute([$nama, $id]);
                // Nama divisi disalin di users.dinas dan kategori.dinas_penanggung_jawab, jadi ikut diperbarui.
                $pdo->prepare('UPDATE users SET dinas = ? WHERE id_divisi = ?')->execute([$nama, $id]);
                $pdo->prepare('UPDATE kategori SET dinas_penanggung_jawab = ? WHERE dinas_penanggung_jawab = ?')->execute([$nama, $lama['nama_divisi']]);
                flash("Divisi {$nama} berhasil diperbarui.");
            } else {
                $pdo->prepare('INSERT INTO divisi (nama_divisi) VALUES (?)')->execute([$nama]);
                flash("Divisi {$nama} berhasil ditambahkan.");
            }
            $back = 'kelola-divisi';
            break;

        case 'save_kategori':
            requireSuperadmin();
            $d = row('SELECT id_divisi, nama_divisi, id_kategori FROM divisi WHERE id_divisi = ?', [(int)($_POST['id_divisi'] ?? 0)]);
            if (!$d) throw new RuntimeException('Divisi tidak ditemukan.');
            $label = field('label_kategori', 80);
            $warna = field('warna_tema', 7);
            if ($label === '') throw new RuntimeException('Nama kategori wajib diisi.');
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $warna)) $warna = '#2563eb';
            if (row('SELECT 1 FROM kategori WHERE label_kategori = ? COLLATE NOCASE', [$label])) {
                throw new RuntimeException('Nama kategori sudah digunakan.');
            }
            // ID kategori dibuat dari nama (huruf kecil, tanda hubung) dan dijamin unik.
            $slug = substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($label)), '-'), 0, 40) ?: 'kategori';
            $idKat = $slug;
            for ($n = 2; row('SELECT 1 FROM kategori WHERE id_kategori = ?', [$idKat]); $n++) $idKat = $slug . '-' . $n;
            $pdo->prepare('INSERT INTO kategori (id_kategori, label_kategori, dinas_penanggung_jawab, warna_tema) VALUES (?,?,?,?)')
                ->execute([$idKat, $label, $d['nama_divisi'], $warna]);
            if (empty($d['id_kategori'])) {   // kategori pertama menjadi kategori utama divisi
                $pdo->prepare('UPDATE divisi SET id_kategori = ? WHERE id_divisi = ?')->execute([$idKat, $d['id_divisi']]);
            }
            flash("Kategori {$label} ditambahkan ke divisi {$d['nama_divisi']}.");
            $back = 'kelola-divisi';
            break;

        case 'toggle_divisi':
            requireSuperadmin();
            $id = (int)($_POST['id_divisi'] ?? 0);
            $d  = row('SELECT nama_divisi FROM divisi WHERE id_divisi = ?', [$id]);
            if (!$d) throw new RuntimeException('Divisi tidak ditemukan.');
            $pdo->prepare('UPDATE divisi SET status_aktif = 1 - status_aktif WHERE id_divisi = ?')->execute([$id]);
            flash('Status divisi ' . $d['nama_divisi'] . ' diperbarui.');
            $back = 'kelola-divisi';
            break;

        case 'delete_divisi':
            requireSuperadmin();
            $id = (int)($_POST['id_divisi'] ?? 0);
            $d  = row('SELECT nama_divisi FROM divisi WHERE id_divisi = ?', [$id]);
            if (!$d) throw new RuntimeException('Divisi tidak ditemukan.');
            $dipakai = (int)scalar('SELECT COUNT(*) FROM users WHERE id_divisi = ?', [$id]);
            if ($dipakai > 0) {
                throw new RuntimeException("Divisi {$d['nama_divisi']} masih dipakai {$dipakai} akun admin. Pindahkan akunnya dulu di Kelola Admin.");
            }
            $pdo->prepare('DELETE FROM divisi WHERE id_divisi = ?')->execute([$id]);
            flash('Divisi ' . $d['nama_divisi'] . ' dihapus.');
            $back = 'kelola-divisi';
            break;

        case 'change_password':
            $u = currentUser();
            if (!$u) throw new RuntimeException('Silakan masuk kembali.');
            $lama  = (string)($_POST['password_lama'] ?? '');
            $baru  = (string)($_POST['password_baru'] ?? '');
            $kunci = (string)($_POST['password_konfirmasi'] ?? '');
            $rowUser = row('SELECT * FROM users WHERE id_user = ?', [$u['id_user']]);
            if (!$rowUser || !password_verify($lama, $rowUser['password_hash'])) throw new RuntimeException('Kata sandi lama tidak sesuai.');
            $err = validatePassword($baru);
            if ($err !== '') throw new RuntimeException($err);
            if ($baru !== $kunci) throw new RuntimeException('Konfirmasi kata sandi baru tidak sama.');
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id_user = ?')
                ->execute([password_hash($baru, PASSWORD_DEFAULT), $u['id_user']]);
            flash('Kata sandi berhasil diperbarui.');
            $back = 'akun';
            break;

        case 'save_aduan':
            requireAdminDivisi();   // superadmin hanya memantau
            $id = field('id_aduan');
            $data = [field('id_pelapor'), field('id_kategori'), field('topik', 180), field('deskripsi', 1000), field('lokasi_kejadian', 180)];
            if (in_array('', [$data[0], $data[1], $data[2], $data[4]], true)) throw new RuntimeException('Lengkapi pengadu, kategori, topik, dan lokasi.');
            // Isolasi divisi: aduan dan kategori yang dipilih harus milik divisi admin ini.
            [$scopeSql, $scopePar] = scopeFilter('id_kategori');
            if (!row("SELECT 1 FROM kategori WHERE id_kategori = ? AND {$scopeSql}", [$data[1], ...$scopePar])) {
                throw new RuntimeException('Kategori tersebut bukan bagian dari divisi Anda.');
            }
            if ($id !== '' && !aduanInScope($id)) throw new RuntimeException('Aduan tersebut bukan bagian dari divisi Anda.');

            if ($id !== '') {
                $pdo->prepare('UPDATE aduan SET id_pelapor=?, id_kategori=?, topik=?, deskripsi=?, lokasi_kejadian=? WHERE id_aduan=?')
                    ->execute([...$data, $id]);
            } else {
                $next = (int)scalar("SELECT COALESCE(MAX(CAST(SUBSTR(id_aduan,5) AS INTEGER)),9000)+1 FROM aduan");
                $id = 'ADR-' . $next;
                $pdo->prepare('INSERT INTO aduan (id_aduan,id_pelapor,id_kategori,topik,deskripsi,lokasi_kejadian) VALUES (?,?,?,?,?,?)')
                    ->execute([$id, ...$data]);
                $pdo->prepare("INSERT INTO progres_aduan (id_aduan,status_tahapan,persentase_progres,catatan_petugas) VALUES (?,'Verifikasi',0,'Aduan dibuat.')")
                    ->execute([$id]);
            }
            saveUpload('foto', $id, 'foto_sebelum');
            flash("Aduan {$id} berhasil disimpan.");
            break;

        case 'toggle_arsip':
            requireAdminDivisi();
            if (!aduanInScope(field('id_aduan'))) throw new RuntimeException('Aduan tersebut bukan bagian dari divisi Anda.');
            $pdo->prepare('UPDATE aduan SET is_arsip = 1 - is_arsip WHERE id_aduan=?')->execute([field('id_aduan')]);
            flash('Status arsip aduan diperbarui.');
            break;

        case 'save_progress':
            requireAdminDivisi();   // superadmin hanya memantau progress, tidak dapat mengubahnya
            $id = field('id_aduan');
            if (!aduanInScope($id)) throw new RuntimeException('Aduan tersebut bukan bagian dari divisi Anda.');
            $status = field('status');
            $persen = (int)($_POST['persen'] ?? -1);
            $catatan = field('catatan', 1000);
            // Status dan persentase saling mengunci: Selesai selalu 100%, dan progress 100% otomatis Selesai.
            if ($status === 'Selesai') $persen = 100;
            if ($persen >= 100) { $persen = 100; $status = 'Selesai'; }
            if (!in_array($status, STATUSES, true) || $persen < 0) throw new RuntimeException('Status dan progress (0–100) wajib diisi.');
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO progres_aduan (id_aduan,status_tahapan,persentase_progres,catatan_petugas) VALUES (?,?,?,?)')
                    ->execute([$id, $status, $persen, $catatan !== '' ? $catatan : null]);
                $pdo->prepare('UPDATE aduan SET status=? WHERE id_aduan=?')->execute([$status, $id]);
                saveUpload('foto', $id, 'foto_sesudah');   // foto otomatis dikompres
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $ex;
            }
            flash($status === 'Selesai' ? "Progress {$id} mencapai 100%: aduan otomatis berstatus Selesai." : "Progress {$id} diperbarui menjadi {$persen}%.");
            $back = 'laporan';
            break;

        case 'save_pelapor':
            requireLogin();
            $id = (int)($_POST['id_pelapor'] ?? 0);
            $nik = field('nik', 16);
            $lat = (float)($_POST['latitude'] ?? 0);
            $lng = (float)($_POST['longitude'] ?? 0);
            if (!preg_match('/^\d{16}$/', $nik)) throw new RuntimeException('NIK harus terdiri dari 16 digit.');
            if (field('nama', 100) === '' || abs($lat) > 90 || abs($lng) > 180) throw new RuntimeException('Nama, latitude (-90..90), dan longitude (-180..180) harus valid.');
            $values = [$nik, field('nama', 100), field('avatar_tone', 7) ?: '#2563eb', field('alamat', 180), $lat, $lng, isset($_POST['status_aktif']) ? 1 : 0];
            if ($id) {
                $pdo->prepare('UPDATE pelapor SET nik=?, nama=?, avatar_tone=?, alamat=?, latitude=?, longitude=?, status_aktif=? WHERE id_pelapor=?')->execute([...$values, $id]);
            } else {
                $pdo->prepare('INSERT INTO pelapor (nik,nama,avatar_tone,alamat,latitude,longitude,status_aktif) VALUES (?,?,?,?,?,?,?)')->execute($values);
            }
            flash('Data pengadu berhasil disimpan.');
            $back = 'kelola-pengadu';
            break;
    }
} catch (PDOException $ex) {
    flash(str_contains($ex->getMessage(), 'UNIQUE') ? 'NIK sudah digunakan pengadu lain.' : 'Kesalahan database: ' . $ex->getMessage());
    $back = $_POST['error_page'] ?? $back;
} catch (RuntimeException $ex) {
    flash($ex->getMessage());
    $back = $_POST['error_page'] ?? $back;
}

// Tujuan redirect: "halaman" atau "halaman&param=nilai" (mis. form-kategori&divisi=3); selain itu ke halaman awal sesuai peran.
if (preg_match('/^([a-z-]+)((?:&[a-z_]+=[A-Za-z0-9._-]+)*)$/', (string)$back, $mb)) {
    header('Location: ?page=' . $mb[1] . $mb[2]);
} else {
    header('Location: ?page=' . (isLoggedIn() ? homePage() : 'login'));
}
exit;
