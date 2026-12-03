import { chromium } from 'playwright-core';
import { execFileSync } from 'node:child_process';

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8000';
const MONTHS = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];

const stamp = Date.now();
const marker = `E2E-SCHEDULE-${stamp}`;
const failures = [];
const pageErrors = [];
const consoleErrors = [];

function check(condition, label, detail = '') {
  if (condition) {
    console.log(`PASS: ${label}`);
  } else {
    failures.push(label);
    console.log(`FAIL: ${label}${detail ? ` — ${detail}` : ''}`);
  }
}

function tinker(code) {
  return execFileSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: process.cwd(),
    encoding: 'utf8',
  }).trim();
}

// Tanggal target: hari ini + 1 (atau -1 bila hari ini tanggal terakhir bulan).
const today = new Date();
const target = new Date(today.getFullYear(), today.getMonth(), today.getDate());
const lastDay = new Date(today.getFullYear(), today.getMonth() + 1, 0).getDate();
target.setDate(today.getDate() === lastDay ? today.getDate() - 1 : today.getDate() + 1);
const targetDate = `${target.getFullYear()}-${String(target.getMonth() + 1).padStart(2, '0')}-${String(target.getDate()).padStart(2, '0')}`;
const targetLabel = `${target.getDate()} ${MONTHS[target.getMonth()]} ${target.getFullYear()}`;

// Fixture: pastikan master data ada, lalu buat 1 jadwal berulang (hari ini)
// dan 1 pinjaman (tanggal target) dengan marker unik untuk cleanup.
const fixture = JSON.parse(tinker(`
if (DB::table('kelas')->count() === 0) {
    Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\MasterTablesSeeder', '--force' => true]);
}
$kelas = DB::table('kelas')->orderBy('id')->first();
$mapel = DB::table('mapel')->where('kode_mapel', 'PDP')->first();
$mapel2 = DB::table('mapel')->where('kode_mapel', 'MTK')->first();
$ruang = DB::table('ruang_ajaran')->orderBy('id')->first();
$user = DB::table('users')->orderBy('id')->first();
$hari = strtolower(now()->locale('id')->translatedFormat('l'));
DB::table('jadwal_ajaran')->insert([
    'hari' => $hari, 'jam_mulai' => '07:00', 'jam_selesai' => '08:30',
    'mapel_id' => $mapel->id, 'ruang_ajaran_id' => $ruang->id, 'kelas_id' => $kelas->id,
    'guru_id' => $mapel->guru_id, 'jumlah_siswa' => 30, 'keterangan' => '${marker}',
    'created_at' => now(), 'updated_at' => now(),
]);
DB::table('jadwal_pinjaman')->insert([
    'mapel_id' => $mapel2->id, 'peminjam_user_id' => $user->id, 'ruang_ajaran_id' => $ruang->id,
    'kelas_id' => $kelas->id, 'tanggal' => '${targetDate}', 'jam_mulai' => '09:00', 'jam_selesai' => '10:00',
    'jumlah_siswa' => 25, 'keterangan' => '${marker}', 'created_at' => now(), 'updated_at' => now(),
]);
echo json_encode([
    'hari' => $hari,
    'kelas' => $kelas->nama_kelas,
    'mapel' => $mapel->nama_mapel,
    'mapel2' => $mapel2->nama_mapel,
    'ruang' => $ruang->nama_ruangan,
    'pj' => $user->name,
    'pj_recurring' => DB::table('pengguna')->where('id', $mapel->guru_id)->value('nama'),
]);
`));

const browser = await chromium.launch({
  headless: true,
  executablePath: '/usr/bin/chromium',
  args: ['--no-sandbox', '--disable-gpu'],
});
const page = await browser.newPage({ viewport: { width: 1600, height: 1000 } });

page.on('pageerror', (err) => {
  pageErrors.push(err.message);
  console.log('PAGEERR:', err.message.slice(0, 300));
});
page.on('console', (msg) => {
  if (msg.type() === 'error') {
    consoleErrors.push(msg.text());
    console.log('CONSOLE ERR:', msg.text().slice(0, 300));
  }
});

try {
  await page.goto(`${BASE_URL}/absensi`, { waitUntil: 'networkidle' });
  await page.getByRole('heading', { name: 'Grid Absensi Bulanan' }).waitFor({ state: 'visible' });
  console.log(`PASS: /absensi terbuka (recurring ${fixture.hari}, pinjaman ${targetDate})`);

  const badgeDays = await page.evaluate(() =>
    [...document.querySelectorAll('[title$="jadwal lab"]')].map((badge) => {
      // Badge ada di baris bawah sel; baris atasnya memuat nomor tanggal.
      const header = badge.parentElement?.previousElementSibling;
      const parts = (header?.innerText ?? '').trim().split(/\s+/);
      return parts[parts.length - 1];
    })
  );
  check(badgeDays.includes(String(today.getDate())), 'badge jadwal tampil pada sel hari ini', badgeDays.join(','));
  check(badgeDays.includes(String(target.getDate())), 'badge jadwal tampil pada sel tanggal target', badgeDays.join(','));

  const panel = page.locator('section', { hasText: 'Jadwal Lab Tanggal Terpilih' }).first();
  await panel.waitFor({ state: 'visible' });

  const initialText = (await panel.innerText()).replace(/\s+/g, ' ');
  check(initialText.includes(`${today.getDate()} ${MONTHS[today.getMonth()]} ${today.getFullYear()}`), 'panel menampilkan tanggal hari ini');
  check(initialText.includes('07:00') && initialText.includes('08:30'), 'rincian jadwal berulang tampil (jam)');
  check(initialText.includes(fixture.kelas) && initialText.includes(fixture.mapel), 'rincian kelas & mapel berulang tampil');
  check(initialText.includes(fixture.pj_recurring) && initialText.includes(fixture.ruang), 'rincian PJ & ruangan berulang tampil');
  check(initialText.includes('Berulang'), 'badge tipe Berulang tampil');

  // Klik sel tanggal target (yang hanya punya jadwal pinjaman).
  const clicked = await page.evaluate(({ day, title }) => {
    for (const badge of document.querySelectorAll(`[title="${title}"]`)) {
      const cell = badge.closest('div[class*="cursor-pointer"]');
      if (!cell) continue;
      const spans = [...cell.querySelectorAll('span')];
      if (spans.some((s) => s.textContent.trim() === String(day))) {
        cell.click();
        return true;
      }
    }
    return false;
  }, { day: target.getDate(), title: '1 jadwal lab' });
  check(clicked, 'sel tanggal target dengan badge 1 jadwal dapat diklik');

  await page.waitForFunction(
    (label) => {
      const section = [...document.querySelectorAll('section')]
        .find((el) => el.textContent.includes('Jadwal Lab Tanggal Terpilih'));
      return section ? section.innerText.replace(/\s+/g, ' ').includes(label) : false;
    },
    targetLabel,
    { timeout: 15000 },
  );

  const targetText = (await panel.innerText()).replace(/\s+/g, ' ');
  check(targetText.includes(targetLabel), 'panel beralih ke tanggal terpilih', targetLabel);
  check(targetText.includes('09:00') && targetText.includes('10:00'), 'rincian jadwal pinjaman tampil (jam)');
  check(targetText.includes(fixture.kelas) && targetText.includes(fixture.mapel2), 'rincian kelas & mapel pinjaman tampil');
  check(targetText.includes('Pinjaman'), 'badge tipe Pinjaman tampil');

  const link = panel.getByRole('link', { name: /Kelola \/ Tambah Jadwal/ });
  check((await link.getAttribute('href')) === '/management-schedule', 'tautan kelola menuju /management-schedule');

  check(pageErrors.length === 0, 'tidak ada pageerror', pageErrors.join(' | '));
  check(consoleErrors.length === 0, 'tidak ada console.error', consoleErrors.join(' | '));
} catch (error) {
  failures.push('exception');
  console.log('EXCEPTION:', error.message);
} finally {
  try {
    tinker(`DB::table('jadwal_ajaran')->where('keterangan', '${marker}')->delete(); DB::table('jadwal_pinjaman')->where('keterangan', '${marker}')->delete(); echo 'cleanup ok';`);
  } catch {
    console.log('WARN: cleanup fixture gagal');
  }

  console.log(`\nOVERALL: ${failures.length === 0 ? 'PASS' : 'FAIL'}`);
  await browser.close();
  process.exit(failures.length === 0 ? 0 : 1);
}
