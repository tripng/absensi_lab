import { chromium } from 'playwright-core';

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8000';
const EMAIL = process.env.MASTER_DATA_EMAIL || 'admin@absensi.com';
const PASSWORD = process.env.MASTER_DATA_PASSWORD || 'password';

const failures = [];
const pageErrors = [];
const consoleErrors = [];
const guruPostStatuses = [];

function check(condition, label, detail = '') {
  if (condition) {
    console.log(`PASS: ${label}`);
  } else {
    failures.push(label);
    console.log(`FAIL: ${label}${detail ? ` — ${detail}` : ''}`);
  }
}

const stamp = Date.now();
const guruNames = [`Guru E2E ${stamp} A`, `Guru E2E ${stamp} B`];

const browser = await chromium.launch({
  headless: true,
  executablePath: '/usr/bin/chromium',
  args: ['--no-sandbox', '--disable-gpu'],
});
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });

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
page.on('dialog', async (dialog) => {
  console.log('DIALOG:', dialog.type(), dialog.message());
  await dialog.accept();
});
page.on('response', (response) => {
  if (response.request().method() === 'POST' && response.url().includes('/master-data/guru')) {
    guruPostStatuses.push(response.status());
  }
});

try {
  // Login fresh — sesi/cookie baru, skenario yang sama dengan setelah migrate:fresh.
  await page.goto(`${BASE_URL}/login`, { waitUntil: 'networkidle' });
  await page.fill('#email', EMAIL);
  await page.fill('#password', PASSWORD);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 15000 }),
    page.getByRole('button', { name: 'Log in' }).click(),
  ]);
  console.log('PASS: login fresh berhasil');

  await page.goto(`${BASE_URL}/master-data/guru`, { waitUntil: 'networkidle' });
  await page.getByRole('heading', { name: 'Data Guru' }).waitFor({ state: 'visible' });
  console.log('PASS: halaman /master-data/guru terbuka');

  // ------------------------------------------------------------------
  // Dua guru berturut-turut tanpa NIP + uji 419 pada POST pertama
  // setelah login fresh. Keduanya harus tampil dengan NIP kosong.
  // ------------------------------------------------------------------
  async function createGuruWithoutNip(nama) {
    await page.getByRole('button', { name: 'Tambah Guru', exact: true }).click();
    const form = page.locator('#modal form');
    await form.waitFor({ state: 'visible' });
    await page.fill('#modal input[name="nama"]', nama);
    await page.fill('#modal input[name="jabatan"]', 'Verifikasi');
    // NIP sengaja dikosongkan.

    await form.locator('button[type="submit"]').click();
    await page.locator('#modal').waitFor({ state: 'detached', timeout: 15000 });
    await page.waitForFunction(
      () => document.querySelector('[role="status"]')?.innerText.includes('berhasil ditambahkan'),
      { timeout: 15000 },
    );
  }

  for (const nama of guruNames) {
    await createGuruWithoutNip(nama);
    console.log(`PASS: create guru NIP kosong (${nama})`);
  }
  console.log('PASS: flash create tampil untuk kedua guru');

  check(guruPostStatuses.length === guruNames.length, 'POST /master-data/guru terkirim untuk setiap guru', JSON.stringify(guruPostStatuses));
  check(!guruPostStatuses.includes(419), 'no-419', `status=${JSON.stringify(guruPostStatuses)}`);
  check(
    guruPostStatuses.every((status) => status !== 419) && guruPostStatuses.every((status) => status === 200 || status === 302),
    'POST guru 200/302',
    `status=${JSON.stringify(guruPostStatuses)}`,
  );

  for (const [index, nama] of guruNames.entries()) {
    const row = page.locator('tbody tr').filter({ hasText: nama }).first();
    await row.waitFor({ state: 'visible', timeout: 15000 });
    check((await page.locator('tbody tr').filter({ hasText: nama }).count()) === 1, `guru tanpa NIP #${index + 1} tampil di tabel`);

    const nipText = (await row.locator('td').nth(1).innerText()).trim();
    check(nipText === '-', `nip-empty #${index + 1}`, `nip="${nipText}"`);
  }

  // Form edit tidak boleh mengekspos sentinel internal.
  await page.locator('tbody tr').filter({ hasText: guruNames[0] }).first().locator('button[title="Edit"]').click();
  await page.locator('#modal form').waitFor({ state: 'visible' });
  const editNip = await page.locator('#modal input[name="nip"]').inputValue();
  check(editNip === '', 'form edit menampilkan NIP kosong', `nip="${editNip}"`);
  await page.getByRole('button', { name: 'Batal' }).click();
  await page.locator('#modal').waitFor({ state: 'detached' });

  // ------------------------------------------------------------------
  // Search nama + NIP (URL-driven, preserveState).
  // ------------------------------------------------------------------
  const searchInput = page.locator('#guru-search');
  await searchInput.waitFor({ state: 'visible' });

  await searchInput.fill('Budi');
  await page.waitForFunction(
    () => new URL(window.location.href).searchParams.get('search') === 'Budi',
    { timeout: 15000 },
  );
  await page.waitForFunction(
    () => {
      const rows = Array.from(document.querySelectorAll('tbody tr'));
      return rows.length === 1 && rows[0].innerText.includes('Budi Santoso');
    },
    { timeout: 15000 },
  );
  check((await page.locator('tbody tr').count()) === 1, 'search nama');
  check((await searchInput.inputValue()) === 'Budi', 'search nama: input tetap terisi');

  await searchInput.fill('19850303');
  await page.waitForFunction(
    () => new URL(window.location.href).searchParams.get('search') === '19850303',
    { timeout: 15000 },
  );
  await page.waitForFunction(
    () => {
      const rows = Array.from(document.querySelectorAll('tbody tr'));
      return rows.length === 1 && rows[0].innerText.includes('Dewi Lestari');
    },
    { timeout: 15000 },
  );
  check((await page.locator('tbody tr').count()) === 1, 'search nip');
} catch (error) {
  failures.push('exception');
  console.log('EXCEPTION:', error.message);
} finally {
  try {
    await page.goto(`${BASE_URL}/master-data/guru?search=${encodeURIComponent(`Guru E2E ${stamp}`)}`, { waitUntil: 'networkidle' });
    for (let i = 0; i < guruNames.length + 1; i++) {
      const leftover = page.locator('tbody tr').filter({ hasText: `Guru E2E ${stamp}` });
      if ((await leftover.count()) === 0) break;
      await leftover.first().locator('button[title="Hapus"]').click();
      await page.waitForTimeout(1500);
    }
  } catch {
    // cleanup best-effort
  }

  check(pageErrors.length === 0, 'tidak ada pageerror', pageErrors.join(' | '));
  check(consoleErrors.length === 0, 'tidak ada console.error', consoleErrors.join(' | '));

  console.log(`\nOVERALL: ${failures.length === 0 ? 'PASS' : 'FAIL'}`);
  await browser.close();
  process.exit(failures.length === 0 ? 0 : 1);
}
