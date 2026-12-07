<?php
/** Halaman Kelola Divisi — hanya untuk superadmin. Terhubung ke Kelola Admin lewat users.id_divisi. */
requireSuperadmin();

$divisi   = rows('SELECT d.*, k.label_kategori FROM divisi d LEFT JOIN kategori k ON k.id_kategori = d.id_kategori ORDER BY d.nama_divisi');

// Kategori aduan tiap divisi: kategori utama (divisi.id_kategori) + semua kategori yang dinasnya = nama divisi.
$kategoriDivisi = [];
foreach (rows('SELECT d.id_divisi, k.id_kategori, k.label_kategori, k.warna_tema
               FROM divisi d JOIN kategori k ON k.id_kategori = d.id_kategori OR k.dinas_penanggung_jawab = d.nama_divisi
               ORDER BY k.label_kategori') as $kd) {
    $kategoriDivisi[(int)$kd['id_divisi']][$kd['id_kategori']] = $kd;
}

// Admin yang tergabung di tiap divisi: [id_divisi => [nama, ...]]
$anggota = [];
foreach (rows('SELECT id_divisi, nama_lengkap FROM users WHERE id_divisi IS NOT NULL ORDER BY nama_lengkap COLLATE NOCASE') as $a) {
    $anggota[(int)$a['id_divisi']][] = $a['nama_lengkap'];
}

$total     = count($divisi);
$aktif     = count(array_filter($divisi, fn($d) => (int)$d['status_aktif'] === 1));
$terhubung = array_sum(array_map('count', $anggota));
$kosong    = count(array_filter($divisi, fn($d) => empty($anggota[(int)$d['id_divisi']])));

// Mode ubah: ?page=kelola-divisi&edit=ID
$edit = isset($_GET['edit']) ? row('SELECT * FROM divisi WHERE id_divisi = ?', [(int)$_GET['edit']]) : null;
?>
<div class="stats">
  <?= statCard('Total Divisi', nf($total), 'Unit kerja terdaftar') ?>
  <?= statCard('Divisi Aktif', nf($aktif), 'Bisa dipilih di Kelola Admin', 'green') ?>
  <?= statCard('Admin Terhubung', nf($terhubung), 'Akun yang sudah punya divisi', 'blue') ?>
  <?= statCard('Divisi Kosong', nf($kosong), 'Belum ada admin', 'amber') ?>
</div>

<section class="sub-panel">
  <h3><?= $edit ? 'Ubah Divisi' : 'Tambah Divisi Baru' ?></h3>
  <p class="small muted"><?= $edit ? 'Perubahan nama otomatis ikut ke akun admin yang terhubung.' : 'Divisi aktif akan muncul sebagai pilihan Unit kerja di Kelola Admin.' ?></p>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="action" value="save_divisi">
    <input type="hidden" name="id_divisi" value="<?= $edit ? (int)$edit['id_divisi'] : 0 ?>">
    <input type="hidden" name="error_page" value="kelola-divisi">
    <div class="field wide"><label for="nama_divisi">Nama divisi</label>
      <input id="nama_divisi" name="nama_divisi" type="text" maxlength="120" required value="<?= e($edit['nama_divisi'] ?? '') ?>" placeholder="Dinas Pekerjaan Umum (PU)"></div>
    <div class="field wide actions">
      <button class="btn primary" type="submit"><?= $edit ? 'Simpan Perubahan' : '+ Tambah Divisi' ?></button>
      <?php if ($edit): ?><a class="btn" href="?page=kelola-divisi">Batal</a><?php endif; ?>
    </div>
  </form>
</section>

<div class="table-wrap" style="margin-top:24px">
  <table class="accounts-table">
    <thead><tr>
      <th scope="col">Divisi</th><th scope="col">Kategori Aduan</th><th scope="col">Admin Terhubung</th>
      <th scope="col">Status</th><th scope="col">Aksi</th>
    </tr></thead>
    <tbody>
    <?php foreach ($divisi as $d): $id = (int)$d['id_divisi']; $nama = $anggota[$id] ?? []; ?>
      <tr>
        <td><strong><?= e($d['nama_divisi']) ?></strong></td>
        <td>
          <?php if (!empty($kategoriDivisi[$id])): foreach ($kategoriDivisi[$id] as $kd): ?>
            <span class="category-chip" style="--category-color:<?= e($kd['warna_tema'] ?: '#2563eb') ?>;margin-right:6px"><?= e($kd['label_kategori']) ?></span>
          <?php endforeach; else: ?><span class="muted">—</span><?php endif; ?>
        </td>
        <td>
          <?php if ($nama): ?>
            <span class="role-chip"><?= count($nama) ?> admin</span>
            <p class="small muted" style="margin-top:6px"><?= e(implode(', ', $nama)) ?></p>
          <?php else: ?>
            <span class="small muted">Belum ada</span>
          <?php endif; ?>
        </td>
        <td><span class="status <?= (int)$d['status_aktif'] ? 'done' : 'verify' ?>"><?= (int)$d['status_aktif'] ? 'Aktif' : 'Nonaktif' ?></span></td>
        <td>
          <div class="row-actions">
            <a class="btn" href="?page=form-kategori&amp;divisi=<?= $id ?>">Tambah Kategori</a>
            <form method="post">
              <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
              <input type="hidden" name="action" value="toggle_divisi">
              <input type="hidden" name="id_divisi" value="<?= $id ?>">
              <input type="hidden" name="error_page" value="kelola-divisi">
              <button class="btn" type="submit"><?= (int)$d['status_aktif'] ? 'Nonaktifkan' : 'Aktifkan' ?></button>
            </form>
            <form method="post" data-confirm="Hapus divisi <?= e($d['nama_divisi']) ?>?">
              <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
              <input type="hidden" name="action" value="delete_divisi">
              <input type="hidden" name="id_divisi" value="<?= $id ?>">
              <input type="hidden" name="error_page" value="kelola-divisi">
              <button class="btn danger" type="submit">Hapus</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$divisi): ?><tr><td colspan="5" class="empty">Belum ada divisi.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<p class="notice">Divisi dipakai sebagai pilihan Unit kerja pada akun admin. Semua data pada halaman ini merupakan data simulasi.</p>
