<?php
/** Form Tambah Kategori untuk satu divisi — hanya superadmin. Halaman ini tidak muncul di sidebar. */
requireSuperadmin();

$idDivisi = (int)($_GET['divisi'] ?? 0);
$d = row('SELECT * FROM divisi WHERE id_divisi = ?', [$idDivisi]);
if (!$d) {
    echo '<p class="notice">Divisi tidak ditemukan.</p><p><a class="btn" href="?page=kelola-divisi">← Kembali ke Kelola Divisi</a></p>';
    return;
}
$punya = rows('SELECT id_kategori, label_kategori, warna_tema FROM kategori WHERE id_kategori = ? OR dinas_penanggung_jawab = ? ORDER BY label_kategori',
              [(string)($d['id_kategori'] ?? ''), $d['nama_divisi']]);
?>
<p style="margin-bottom:16px"><a class="btn" href="?page=kelola-divisi">← Kembali ke Kelola Divisi</a></p>

<section class="sub-panel">
  <h3>Tambah Kategori untuk <?= e($d['nama_divisi']) ?></h3>
  <p class="small muted">Kategori baru langsung menjadi pilihan pada formulir aduan dan filter laporan.</p>
  <?php if ($punya): ?>
    <p class="small muted" style="margin-top:12px">Kategori yang sudah ada:</p>
    <p style="margin-top:6px">
      <?php foreach ($punya as $k): ?><span class="category-chip" style="--category-color:<?= e($k['warna_tema'] ?: '#2563eb') ?>;margin-right:6px"><?= e($k['label_kategori']) ?></span><?php endforeach; ?>
    </p>
  <?php endif; ?>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="action" value="save_kategori">
    <input type="hidden" name="id_divisi" value="<?= (int)$d['id_divisi'] ?>">
    <input type="hidden" name="error_page" value="form-kategori&divisi=<?= (int)$d['id_divisi'] ?>">
    <div class="field wide"><label for="label_kategori">Nama kategori</label>
      <input id="label_kategori" name="label_kategori" type="text" maxlength="80" required placeholder="Contoh: Taman & Ruang Terbuka"></div>
    <div class="field"><label for="warna_tema">Warna kategori</label>
      <input id="warna_tema" name="warna_tema" type="color" value="#2563eb"></div>
    <div class="field wide actions">
      <button class="btn primary" type="submit">+ Tambah Kategori</button>
      <a class="btn" href="?page=kelola-divisi">Batal</a>
    </div>
  </form>
</section>
