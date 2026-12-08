<?php
/**
 * Simulasi Ujian Teori (CBT) — bahan belajar peserta, khusus skema Kemnaker (lembaga SKL = KEMNAKER RI)
 * yang programnya sudah punya bank soal. Tidak masuk nilai resmi maupun laporan.
 *
 * - Bank soal per program (Admin): import dari file Word (.docx) — nomor soal, pilihan A–D, kunci (tabel kunci / huruf tebal /
 *   "Jawaban X" di pembahasan), topik (judul bagian "A. …"), dan pembahasan. Kunci TIDAK pernah dikirim ke peserta sebelum selesai.
 * - Satu percobaan: soal & urutan pilihan diacak, waktu dihitung di server (bisa dilanjutkan bila halaman tertutup),
 *   jawaban & tanda ragu-ragu disimpan otomatis. Waktu habis → dinilai dengan jawaban yang tersimpan.
 * - PIC mendapat pemberitahuan skor di Dashboard.
 */

const SIM_BAWAAN = ['jumlah' => 100, 'durasi' => 120, 'batas' => 70, 'aktif' => true];
const SIM_TENGGANG = 60; // detik toleransi setelah waktu habis (jaringan lambat)

// ================================================================ Pengaturan & bank soal

function sim_atur(string $idProgram): array {
  $a = json_decode(pengaturan('simulasi') ?: '{}', true);
  $x = is_array($a) && isset($a[$idProgram]) && is_array($a[$idProgram]) ? $a[$idProgram] : [];
  return ['jumlah' => max(1, (int)($x['jumlah'] ?? SIM_BAWAAN['jumlah'])), 'durasi' => max(1, (int)($x['durasi'] ?? SIM_BAWAAN['durasi'])),
    'batas' => max(0, min(100, (int)($x['batas'] ?? SIM_BAWAAN['batas']))), 'aktif' => (bool)($x['aktif'] ?? SIM_BAWAAN['aktif'])];
}

function jumlah_soal(string $idProgram): int {
  return (int)row("SELECT COUNT(*) AS n FROM soal_bank WHERE id_program = ? AND aktif <> 'tidak'", [$idProgram])['n'];
}

/** Batch peserta boleh simulasi? (skema Kemnaker, program punya soal & aktif, batch sudah dimulai) */
function sim_untuk_batch(array $b): ?array {
  if ($b['id_program'] === '' || lembaga_skl($b) !== 'KEMNAKER RI') return null;
  $p = row('SELECT * FROM program WHERE id_program = ?', [$b['id_program']]);
  if (!$p) return null;
  $atur = sim_atur($p['id_program']);
  $n = jumlah_soal($p['id_program']);
  if (!$atur['aktif'] || $n === 0) return null;
  return ['program' => $p, 'atur' => $atur, 'jumlah' => min($atur['jumlah'], $n)];
}

// ---------------------------------------------------------------- Pembaca file Word (.docx)

/** Mengurai file Word kumpulan soal. Hasil: ['soal' => [...], 'masalah' => [...]]. */
function baca_soal_docx(string $bytes): array {
  if (!class_exists('ZipArchive')) throw new LmsError('Server tidak mendukung file Word (ZipArchive). Hubungi pengelola hosting.');
  $tmp = tempnam(sys_get_temp_dir(), 'soal');
  file_put_contents($tmp, $bytes);
  $z = new ZipArchive();
  if ($z->open($tmp) !== true) { @unlink($tmp); throw new LmsError('File bukan dokumen Word (.docx) yang valid.'); }
  $xml = $z->getFromName('word/document.xml');
  $z->close();
  @unlink($tmp);
  if ($xml === false) throw new LmsError('Isi dokumen Word tidak ditemukan.');
  $dom = new DOMDocument();
  if (!@$dom->loadXML($xml, LIBXML_NONET)) throw new LmsError('Dokumen Word tidak terbaca.');
  $xp = new DOMXPath($dom);
  $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
  $teks = function (DOMNode $n) use ($xp): string {
    $s = '';
    foreach ($xp->query('.//w:t', $n) as $t) $s .= $t->textContent;
    return trim(preg_replace('/\s+/u', ' ', $s));
  };
  $tebal = function (DOMNode $p) use ($xp, $teks): bool {
    foreach ($xp->query('.//w:r', $p) as $r) {
      if ($teks($r) === '') continue;
      $b = $xp->query('./w:rPr/w:b', $r)->item(0);
      if ($b && !in_array($b->getAttribute('w:val'), ['0', 'false'], true)) return true;
    }
    return false;
  };
  $soal = []; $kunci = []; $bahas = []; $topik = ''; $bagian = 'soal';
  $body = $xp->query('/w:document/w:body')->item(0);
  foreach ($body->childNodes as $el) {
    if (!($el instanceof DOMElement)) continue;
    if ($el->localName === 'tbl') { // tabel kunci: pasangan No | Jawaban
      $sel = [];
      foreach ($xp->query('.//w:tc', $el) as $c) $sel[] = $teks($c);
      for ($i = 0; $i < count($sel) - 1; $i++) {
        if (ctype_digit($sel[$i]) && preg_match('/^[A-D]$/i', $sel[$i + 1])) $kunci[(int)$sel[$i]] = strtoupper($sel[$i + 1]);
      }
      continue;
    }
    if ($el->localName !== 'p') continue;
    $t = $teks($el);
    if ($t === '') continue;
    if (preg_match('/^KUNCI\s+JAWABAN/i', $t)) { $bagian = 'kunci'; continue; }
    if (preg_match('/^PEMBAHASAN/i', $t)) { $bagian = 'bahas'; continue; }
    $no = preg_match('/^(\d{1,3})\s*[.)]\s*(.+)$/u', $t, $mNo) ? $mNo : null;
    $op = preg_match('/^([A-D])\s*[.)]\s*(.+)$/u', $t, $mOp) ? $mOp : null;
    $tp = preg_match('/^([A-Z])\s*\.\s*(\D.{3,})$/u', $t, $mTp) ? $mTp : null;
    if ($bagian === 'soal') {
      $akhir = $soal ? count($soal) - 1 : -1;
      if ($no) {
        $soal[] = ['no' => (int)$no[1], 'topik' => $topik, 'soal' => trim($no[2]), 'opsi' => [], 'tebal' => ''];
      } elseif ($op && $akhir >= 0 && count($soal[$akhir]['opsi']) < 4) {
        $soal[$akhir]['opsi'][strtoupper($op[1])] = trim($op[2]);
        if ($tebal($el)) $soal[$akhir]['tebal'] = strtoupper($op[1]);
      } elseif ($tp) {
        $topik = trim($tp[2]);
      } elseif ($akhir >= 0 && !$soal[$akhir]['opsi']) {
        $soal[$akhir]['soal'] .= "\n" . $t; // lanjutan kalimat soal
      }
    } elseif ($bagian === 'kunci' && preg_match_all('/(\d{1,3})\s*[.):\-]?\s*([A-D])\b/i', $t, $mm, PREG_SET_ORDER)) {
      foreach ($mm as $m) $kunci[(int)$m[1]] = strtoupper($m[2]); // kunci berbentuk teks "1. B  2. D …"
    } elseif ($bagian === 'bahas' && $no && preg_match('/^Jawaban\s*:?\s*([A-D])\b\.?\s*(.*)$/iu', trim($no[2]), $mj)) {
      $bahas[(int)$no[1]] = [strtoupper($mj[1]), trim($mj[2])];
    }
  }
  $out = []; $masalah = [];
  foreach ($soal as $s) {
    $n = $s['no'];
    $k = $kunci[$n] ?? ''; $kb = $bahas[$n][0] ?? '';
    $sumber = array_values(array_unique(array_filter([$k, $s['tebal'], $kb])));
    if (count($s['opsi']) !== 4 || array_keys($s['opsi']) !== ['A', 'B', 'C', 'D']) { $masalah[] = "Soal $n: pilihan jawaban tidak lengkap A–D."; continue; }
    if (!$sumber) { $masalah[] = "Soal $n: kunci jawaban tidak ditemukan."; continue; }
    if (count($sumber) > 1) { $masalah[] = "Soal $n: kunci berbeda (tabel $k, huruf tebal {$s['tebal']}, pembahasan $kb) — dilewati, mohon cek."; continue; }
    $out[] = ['no' => $n, 'topik' => $s['topik'], 'soal' => $s['soal'], 'opsi' => array_values($s['opsi']), 'kunci' => $sumber[0],
      'pembahasan' => $bahas[$n][1] ?? ''];
  }
  return ['soal' => $out, 'masalah' => $masalah];
}

// ---------------------------------------------------------------- Admin

function simBank(array $data, array $user): array {
  $out = [];
  foreach (rows("SELECT * FROM program ORDER BY nama") as $p) {
    $topik = [];
    foreach (rows("SELECT topik, COUNT(*) AS n FROM soal_bank WHERE id_program = ? AND aktif <> 'tidak' GROUP BY topik", [$p['id_program']]) as $r) $topik[] = $r;
    $out[] = ['id_program' => $p['id_program'], 'nama' => $p['nama'], 'aktif_program' => $p['aktif'] !== 'tidak', 'jumlah_soal' => jumlah_soal($p['id_program']),
      'topik' => $topik, 'atur' => sim_atur($p['id_program'])];
  }
  return ['program' => $out];
}

/** Baca file Word; simpan = false → pratinjau hasil baca saja. mode: 'tambah' (lewati soal yang sama persis) | 'ganti' (kosongkan dulu). */
function simImport(array $data, array $user): array {
  $p = row('SELECT * FROM program WHERE id_program = ?', [(string)($data['id_program'] ?? '')]);
  if (!$p) throw new LmsError('Pilih program pelatihan.');
  if (!preg_match('#^data:([^;]*);base64,(.+)$#s', (string)($data['file'] ?? ''), $m)) throw new LmsError('File tidak terbaca. Pilih ulang file Word.');
  $bytes = base64_decode($m[2], true);
  if ($bytes === false || strlen($bytes) > 15 * 1048576) throw new LmsError('File Word maksimal 15 MB.');
  $hasil = baca_soal_docx($bytes);
  $topik = [];
  foreach ($hasil['soal'] as $s) $topik[$s['topik'] ?: '(tanpa topik)'] = ($topik[$s['topik'] ?: '(tanpa topik)'] ?? 0) + 1;
  $ringkas = ['terbaca' => count($hasil['soal']), 'masalah' => $hasil['masalah'], 'topik' => $topik,
    'contoh' => array_map(fn($s) => ['no' => $s['no'], 'soal' => $s['soal'], 'opsi' => $s['opsi'], 'kunci' => $s['kunci'], 'pembahasan' => $s['pembahasan']], array_slice($hasil['soal'], 0, 3))];
  if (empty($data['simpan'])) return $ringkas;
  if (!$hasil['soal']) throw new LmsError('Tidak ada soal yang terbaca dari file ini.');
  $ganti = ($data['mode'] ?? '') === 'ganti';
  $now = now_()['stamp'];
  $tambah = 0; $sama = 0;
  db()->beginTransaction();
  try {
    if ($ganti) q("UPDATE soal_bank SET aktif = 'tidak' WHERE id_program = ?", [$p['id_program']]); // soal lama dinonaktifkan (riwayat tetap terbaca)
    $ada = [];
    foreach (rows("SELECT soal FROM soal_bank WHERE id_program = ? AND aktif <> 'tidak'", [$p['id_program']]) as $r) $ada[mb_strtolower($r['soal'])] = true;
    $urut = (int)(row('SELECT COUNT(*) AS n FROM soal_bank WHERE id_program = ?', [$p['id_program']])['n']);
    foreach ($hasil['soal'] as $s) {
      if (isset($ada[mb_strtolower($s['soal'])])) { $sama++; continue; }
      $ada[mb_strtolower($s['soal'])] = true;
      insert('soal_bank', ['id_soal' => new_id('q'), 'id_program' => $p['id_program'], 'topik' => mb_substr($s['topik'], 0, 180), 'soal' => $s['soal'],
        'opsi' => json_encode($s['opsi'], JSON_UNESCAPED_UNICODE), 'kunci' => $s['kunci'], 'pembahasan' => $s['pembahasan'], 'aktif' => 'ya',
        'urutan' => (string)(++$urut), 'dibuat_pada' => $now]);
      $tambah++;
    }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  log_($user, 'simulasi_import', $p['nama'] . ': +' . $tambah . ($ganti ? ' (ganti)' : '') . ($sama ? ', ' . $sama . ' sama dilewati' : ''));
  return $ringkas + ['ditambah' => $tambah, 'sama' => $sama, 'jumlah_soal' => jumlah_soal($p['id_program'])];
}

function simAturSimpan(array $data, array $user): array {
  $p = row('SELECT * FROM program WHERE id_program = ?', [(string)($data['id_program'] ?? '')]);
  if (!$p) throw new LmsError('Program tidak ditemukan.');
  $a = json_decode(pengaturan('simulasi') ?: '{}', true);
  $a = is_array($a) ? $a : [];
  $a[$p['id_program']] = ['jumlah' => max(5, min(300, (int)($data['jumlah'] ?? 100))), 'durasi' => max(5, min(300, (int)($data['durasi'] ?? 120))),
    'batas' => max(0, min(100, (int)($data['batas'] ?? 70))), 'aktif' => !empty($data['aktif'])];
  pengaturan_simpan('simulasi', json_encode($a));
  log_($user, 'simulasi_atur', $p['nama'] . ': ' . json_encode($a[$p['id_program']]));
  return sim_atur($p['id_program']);
}

function simSoalList(array $data, array $user): array {
  $list = rows("SELECT * FROM soal_bank WHERE id_program = ? AND aktif <> 'tidak' ORDER BY urutan + 0", [(string)($data['id_program'] ?? '')]);
  return array_map(fn($s) => ['id_soal' => $s['id_soal'], 'topik' => $s['topik'], 'soal' => $s['soal'], 'opsi' => json_decode($s['opsi'], true),
    'kunci' => $s['kunci'], 'pembahasan' => $s['pembahasan']], $list);
}

/** Hapus = nonaktifkan (percobaan lama tetap bisa dibahas). id_soal kosong + semua = kosongkan bank program. */
function simSoalHapus(array $data, array $user): array {
  $idp = (string)($data['id_program'] ?? '');
  if (!empty($data['semua'])) q("UPDATE soal_bank SET aktif = 'tidak' WHERE id_program = ?", [$idp]);
  else q("UPDATE soal_bank SET aktif = 'tidak' WHERE id_soal = ? AND id_program = ?", [(string)($data['id_soal'] ?? ''), $idp]);
  log_($user, 'simulasi_soal_hapus', $idp . (!empty($data['semua']) ? ' semua' : ' ' . ($data['id_soal'] ?? '')));
  return ['jumlah_soal' => jumlah_soal($idp)];
}

// ================================================================ Peserta

function sim_peserta(array $user): array {
  wajib_peserta($user);
  $b = get_batch($user['id_batch']);
  $s = sim_untuk_batch($b);
  if (!$s) throw new LmsError('Simulasi ujian tidak tersedia untuk pelatihan Anda.');
  if (now_()['date'] < $b['tgl_mulai']) throw new LmsError('Simulasi ujian bisa dikerjakan mulai hari pertama pelatihan.');
  return [$b, $s];
}

/** Percobaan yang masih berjalan; yang sudah lewat waktu langsung dinilai. */
function sim_berjalan(array $user): ?array {
  $r = row("SELECT * FROM simulasi WHERE id_user = ? AND selesai = '' ORDER BY mulai DESC LIMIT 1", [$user['id_user']]);
  if ($r && lms_time() > (float)$r['batas_waktu'] + SIM_TENGGANG) { sim_nilai($r); return null; }
  return $r;
}

function simulasiInfo(array $data, array $user): array {
  wajib_peserta($user);
  $b = get_batch($user['id_batch']);
  $s = sim_untuk_batch($b);
  if (!$s) return ['aktif' => false];
  $jalan = sim_berjalan($user);
  $riwayat = rows("SELECT * FROM simulasi WHERE id_user = ? AND selesai <> '' ORDER BY percobaan_ke + 0 DESC", [$user['id_user']]);
  return ['aktif' => true, 'buka' => now_()['date'] >= $b['tgl_mulai'], 'mulai_batch' => $b['tgl_mulai'], 'program' => $s['program']['nama'],
    'jumlah' => $s['jumlah'], 'durasi' => $s['atur']['durasi'], 'batas' => $s['atur']['batas'], 'berjalan' => $jalan ? $jalan['id_sim'] : null,
    'terbaik' => $riwayat ? max(array_map(fn($r) => (int)$r['skor'], $riwayat)) : null,
    'riwayat' => array_map(fn($r) => ['id_sim' => $r['id_sim'], 'ke' => (int)$r['percobaan_ke'], 'mulai' => $r['mulai'], 'skor' => (int)$r['skor'],
      'benar' => (int)$r['benar'], 'jumlah' => count(json_decode($r['soal'], true) ?: []), 'durasi' => (int)$r['durasi_detik']], $riwayat)];
}

/** Ambil soal merata per topik (proporsional), lalu diacak. */
function pilih_soal(string $idProgram, int $n): array {
  $per = [];
  foreach (rows("SELECT id_soal, topik FROM soal_bank WHERE id_program = ? AND aktif <> 'tidak'", [$idProgram]) as $r) $per[$r['topik']][] = $r['id_soal'];
  $total = array_sum(array_map('count', $per));
  $pilih = [];
  if ($total <= $n) { foreach ($per as $l) $pilih = array_merge($pilih, $l); }
  else {
    $sisa = [];
    foreach ($per as $t => $l) {
      shuffle($l);
      $k = (int)floor(count($l) / $total * $n);
      $pilih = array_merge($pilih, array_slice($l, 0, $k));
      $sisa = array_merge($sisa, array_slice($l, $k));
    }
    shuffle($sisa);
    $pilih = array_merge($pilih, array_slice($sisa, 0, $n - count($pilih)));
  }
  shuffle($pilih);
  return $pilih;
}

/** Soal untuk ditampilkan (tanpa kunci). */
function sim_soal_tampil(array $r): array {
  $daftar = json_decode($r['soal'], true) ?: [];
  $bank = [];
  $ids = array_column($daftar, 0);
  if ($ids) foreach (rows('SELECT * FROM soal_bank WHERE id_soal IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $s) $bank[$s['id_soal']] = $s;
  return array_map(function ($x) use ($bank) {
    $s = $bank[$x[0]] ?? null;
    $opsi = $s ? json_decode($s['opsi'], true) : ['', '', '', ''];
    return ['soal' => $s ? $s['soal'] : '(soal dihapus)', 'topik' => $s ? $s['topik'] : '', 'opsi' => array_map(fn($k) => $opsi[$k] ?? '', $x[1]),
      '_s' => $s, '_perm' => $x[1]];
  }, $daftar);
}

function sim_payload(array $r): array {
  return ['id_sim' => $r['id_sim'], 'ke' => (int)$r['percobaan_ke'], 'batas_ms' => (int)round((float)$r['batas_waktu'] * 1000), 'server_ms' => lms_ms(),
    'soal' => array_map(fn($x) => ['soal' => $x['soal'], 'topik' => $x['topik'], 'opsi' => $x['opsi']], sim_soal_tampil($r)),
    'jawaban' => json_decode($r['jawaban'], true) ?: [], 'ragu' => json_decode($r['ragu'], true) ?: []];
}

function simulasiMulai(array $data, array $user): array {
  [$b, $s] = sim_peserta($user);
  $jalan = sim_berjalan($user);
  if ($jalan) return sim_payload($jalan); // lanjutkan percobaan yang belum selesai
  $ids = pilih_soal($s['program']['id_program'], $s['jumlah']);
  $daftar = array_map(function ($id) { $p = [0, 1, 2, 3]; shuffle($p); return [$id, $p]; }, $ids);
  $ke = (int)row('SELECT COUNT(*) AS n FROM simulasi WHERE id_user = ?', [$user['id_user']])['n'] + 1;
  $now = lms_time();
  $r = insert('simulasi', ['id_sim' => new_id('x'), 'id_user' => $user['id_user'], 'id_batch' => $b['id_batch'], 'id_program' => $s['program']['id_program'],
    'mulai' => now_()['stamp'], 'mulai_detik' => (string)round($now, 3), 'batas_waktu' => (string)round($now + $s['atur']['durasi'] * 60, 3), 'selesai' => '', 'soal' => json_encode($daftar),
    'jawaban' => json_encode(array_fill(0, count($daftar), null)), 'ragu' => json_encode(array_fill(0, count($daftar), false)), 'benar' => '', 'skor' => '',
    'durasi_detik' => '', 'percobaan_ke' => (string)$ke, 'batas_lulus' => (string)$s['atur']['batas']]);
  return sim_payload($r);
}

function sim_milik(array $user, string $id): array {
  $r = row('SELECT * FROM simulasi WHERE id_sim = ? AND id_user = ?', [$id, $user['id_user']]);
  if (!$r) throw new LmsError('Percobaan simulasi tidak ditemukan.');
  return $r;
}

function sim_rapikan(array $r, $jawaban, $ragu): array {
  $n = count(json_decode($r['soal'], true) ?: []);
  $j = []; $g = [];
  for ($i = 0; $i < $n; $i++) {
    $v = is_array($jawaban) ? ($jawaban[$i] ?? null) : null;
    $j[] = $v === null || $v === '' ? null : max(0, min(3, (int)$v));
    $g[] = is_array($ragu) && !empty($ragu[$i]);
  }
  return [$j, $g];
}

/** Simpan jawaban & tanda ragu-ragu (otomatis dari browser). */
function simulasiSimpan(array $data, array $user): array {
  wajib_peserta($user);
  $r = sim_milik($user, (string)($data['id_sim'] ?? ''));
  if ($r['selesai'] !== '') throw new LmsError('Simulasi ini sudah selesai.');
  if (lms_time() > (float)$r['batas_waktu'] + SIM_TENGGANG) { sim_nilai($r); throw new LmsError('Waktu simulasi sudah habis. Jawaban terakhir yang tersimpan sudah dinilai.'); }
  [$j, $g] = sim_rapikan($r, $data['jawaban'] ?? [], $data['ragu'] ?? []);
  update('simulasi', $r, ['jawaban' => json_encode($j), 'ragu' => json_encode($g)]);
  return ['ok' => true, 'server_ms' => lms_ms()];
}

/** Menilai percobaan (dipakai saat dikumpulkan atau saat waktu sudah lewat). */
function sim_nilai(array $r): array {
  if ($r['selesai'] !== '') return $r;
  $daftar = sim_soal_tampil($r);
  $jawab = json_decode($r['jawaban'], true) ?: [];
  $benar = 0;
  foreach ($daftar as $i => $x) {
    if (!$x['_s'] || !isset($jawab[$i]) || $jawab[$i] === null) continue;
    if ($x['_perm'][(int)$jawab[$i]] === ord($x['_s']['kunci']) - 65) $benar++;
  }
  $mulai = (float)$r['mulai_detik'];
  $durasiMax = (int)round((float)$r['batas_waktu'] - $mulai);
  $pakai = max(0, min($durasiMax, (int)round(lms_time() - $mulai)));
  $n = max(1, count($daftar));
  return update('simulasi', $r, ['selesai' => now_()['stamp'], 'benar' => (string)$benar, 'skor' => (string)(int)round($benar / $n * 100), 'durasi_detik' => (string)$pakai]);
}

function simulasiKumpul(array $data, array $user): array {
  wajib_peserta($user);
  $r = sim_milik($user, (string)($data['id_sim'] ?? ''));
  if ($r['selesai'] === '') {
    if (lms_time() <= (float)$r['batas_waktu'] + SIM_TENGGANG && array_key_exists('jawaban', $data)) { // jawaban terakhir dari browser
      [$j, $g] = sim_rapikan($r, $data['jawaban'], $data['ragu'] ?? []);
      $r = update('simulasi', $r, ['jawaban' => json_encode($j), 'ragu' => json_encode($g)]);
    }
    $r = sim_nilai($r);
    log_($user, 'simulasi_selesai', 'percobaan ' . $r['percobaan_ke'] . ': skor ' . $r['skor']);
  }
  return sim_hasil($r);
}

function simulasiHasil(array $data, array $user): array {
  wajib_peserta($user);
  $r = sim_milik($user, (string)($data['id_sim'] ?? ''));
  if ($r['selesai'] === '') throw new LmsError('Simulasi ini belum selesai.');
  return sim_hasil($r);
}

/** Skor, rincian per topik, dan pembahasan (kunci baru dikirim setelah selesai). */
function sim_hasil(array $r): array {
  $daftar = sim_soal_tampil($r);
  $jawab = json_decode($r['jawaban'], true) ?: [];
  $ragu = json_decode($r['ragu'], true) ?: [];
  $topik = []; $soal = []; $kosong = 0;
  foreach ($daftar as $i => $x) {
    $kunci = $x['_s'] ? array_search(ord($x['_s']['kunci']) - 65, $x['_perm'], true) : null;
    $j = $jawab[$i] ?? null;
    $ok = $j !== null && $kunci !== false && (int)$j === $kunci;
    if ($j === null) $kosong++;
    $t = $x['topik'] ?: 'Lainnya';
    $topik[$t] = $topik[$t] ?? ['topik' => $t, 'benar' => 0, 'jumlah' => 0];
    $topik[$t]['jumlah']++;
    if ($ok) $topik[$t]['benar']++;
    $soal[] = ['soal' => $x['soal'], 'topik' => $x['topik'], 'opsi' => $x['opsi'], 'kunci' => $kunci === false ? null : $kunci, 'jawab' => $j,
      'ragu' => !empty($ragu[$i]), 'benar' => $ok, 'pembahasan' => $x['_s'] ? $x['_s']['pembahasan'] : ''];
  }
  $n = count($daftar);
  return ['id_sim' => $r['id_sim'], 'ke' => (int)$r['percobaan_ke'], 'mulai' => $r['mulai'], 'skor' => (int)$r['skor'], 'benar' => (int)$r['benar'],
    'salah' => $n - (int)$r['benar'] - $kosong, 'kosong' => $kosong, 'jumlah' => $n, 'durasi' => (int)$r['durasi_detik'],
    'batas' => (int)($r['batas_lulus'] !== '' ? $r['batas_lulus'] : SIM_BAWAAN['batas']), 'habis' => (int)$r['durasi_detik'] >= (int)round((float)$r['batas_waktu'] - (float)$r['mulai_detik']) - 1,
    'topik' => array_values($topik), 'soal' => $soal];
}

// ================================================================ Pemberitahuan untuk PIC

/** Pemberitahuan di Dashboard PIC: simulasi yang selesai 3 hari terakhir (maks. 8 terbaru per batch). */
function pengingat_simulasi(array $b): array {
  try {
    $sejak = date('Y-m-d H:i:s', (int)lms_time() - 3 * 86400);
    $list = rows("SELECT s.skor, s.percobaan_ke, s.batas_lulus, s.selesai, p.nama FROM simulasi s JOIN pengguna p ON p.id_user = s.id_user
      WHERE s.id_batch = ? AND s.selesai <> '' AND s.selesai >= ? ORDER BY s.selesai DESC LIMIT 8", [$b['id_batch'], $sejak]);
  } catch (Throwable $e) {
    return [];
  }
  return array_map(fn($r) => pengingat_((int)$r['skor'] < (int)($r['batas_lulus'] ?: 70) ? 'warn' : 'info',
    $r['nama'] . ' menyelesaikan simulasi ujian teori (percobaan ke-' . $r['percobaan_ke'] . ') — skor ' . $r['skor'] .
    ((int)$r['skor'] < (int)($r['batas_lulus'] ?: 70) ? ', di bawah batas aman ' . ($r['batas_lulus'] ?: 70) : '') . ' · ' . substr($r['selesai'], 5, 11) . '.', 'peserta'), $list);
}
