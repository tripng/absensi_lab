// Direct unit test of generateCalendarDays logic — no browser needed.
// Modul aplikasi memakai ESM sedangkan file uji ini CJS → impor dinamis.
(async () => {
  const { generateCalendarDays, monthLabels, dayHeaders } = await import(
    '../resources/js/Pages/Absensi/calendarUtils.js'
  );

  let failed = 0;

  function check(condition, label, detail = '') {
    if (condition) {
      console.log(`PASS: ${label}`);
    } else {
      failed++;
      console.log(`FAIL: ${label}${detail ? ` — ${detail}` : ''}`);
    }
  }

  // ------------------------------------------------------------------
  // Ekspor & grid dasar
  // ------------------------------------------------------------------
  check(monthLabels.length === 12, 'monthLabels berisi 12 bulan');
  check(dayHeaders.join(',') === 'Sen,Sel,Rab,Kam,Jum,Sab,Min', 'dayHeaders dimulai Senin');

  console.log('\n=== OKTOBER 2026 ===');
  const okt = generateCalendarDays(2026, 9, null);
  check(okt.length === 35, 'total sel 35', `actual=${okt.length}`);
  check(okt.filter((d) => d.status === 'spillover').length === 4, 'spillover Oktober = 4 sel (3 awal + 1 akhir)');
  check(okt.filter((d) => d.status === 'weekend').length === 0, 'tidak ada weekend (semua hari kerja)');
  const day3 = okt.find((d) => d.day === 3 && !d.month);
  const day10 = okt.find((d) => d.day === 10 && !d.month);
  check(day3?.status === 'present', '3 Okt (Minggu) tetap hari kerja');
  check(day10?.status === 'present', '10 Okt (Minggu) tetap hari kerja');

  console.log('\n=== OKTOBER 2024 ===');
  const oct24 = generateCalendarDays(2024, 9, 24);
  const selected24 = oct24.filter((d) => d.status === 'selected');
  check(selected24.length === 1, 'tepat 1 sel selected');
  check(selected24[0]?.day === 24, 'selected day = 24', `actual=${selected24[0]?.day}`);

  // ------------------------------------------------------------------
  // Pemetaan jadwal ke sel kalender (issue #30)
  // ------------------------------------------------------------------
  console.log('\n=== NOVEMBER 2026 — PEMETAAN JADWAL ===');
  const schedules = {
    recurring: [
      { id: 101, type: 'recurring', hari: 'senin', jam_mulai: '07:00', jam_selesai: '08:30' },
      { id: 102, type: 'recurring', hari: 'senin', jam_mulai: '10:00', jam_selesai: '11:30' },
    ],
    pinjaman: [
      { id: 201, type: 'one-time', hari: null, tanggal: '2026-11-02', jam_mulai: '06:00', jam_selesai: '07:00' },
      { id: 202, type: 'one-time', hari: null, tanggal: '2026-11-20', jam_mulai: '09:00', jam_selesai: '10:00' },
    ],
  };

  const nov = generateCalendarDays(2026, 10, null, [], schedules);
  const active = nov.filter((d) => d.status !== 'spillover');
  check(nov.length === 36, 'November 2026 menghasilkan 36 sel (6 leading + 30)', `actual=${nov.length}`);
  check(nov.filter((d) => d.status === 'spillover').length === 6, 'spillover November = 6 sel awal');
  check(active.length === 30, 'November punya 30 hari aktif', `actual=${active.length}`);
  check(active.every((d) => Array.isArray(d.schedules)), 'semua hari aktif punya array schedules');
  check(
    active.every((d) => d.scheduleCount === d.schedules.length),
    'scheduleCount sinkron dengan isi schedules'
  );

  const mondays = active.filter((d) => new Date(2026, 10, d.day).getDay() === 1);
  check(mondays.length === 5, 'November 2026 punya 5 hari Senin', `actual=${mondays.length}`);
  check(
    mondays.every((d) => d.schedules.filter((s) => s.type === 'recurring').length === 2),
    'semua Senin memuat 2 jadwal berulang'
  );

  const nov2 = active.find((d) => d.day === 2);
  check(nov2?.scheduleCount === 3, '2 Nov memuat 2 berulang + 1 pinjaman', `actual=${nov2?.scheduleCount}`);
  check(
    nov2?.schedules.map((s) => s.id).join(',') === '201,101,102',
    'jadwal dalam satu hari terurut jam_mulai',
    `actual=${nov2?.schedules.map((s) => s.id).join(',')}`
  );

  const nov20 = active.find((d) => d.day === 20);
  check(nov20?.scheduleCount === 1 && nov20.schedules[0].id === 202, '20 Nov hanya memuat jadwal pinjaman');

  const nov21 = active.find((d) => d.day === 21);
  check(nov21?.scheduleCount === 0 && nov21.schedules.length === 0, '21 Nov tanpa jadwal');

  const spillover = nov.find((d) => d.status === 'spillover');
  check(spillover.schedules === undefined, 'spillover tidak diberi jadwal');

  // ------------------------------------------------------------------
  // Pemetaan jadwal ke sel kalender — collision dengan jadwal pinjaman (issue #32)
  // ------------------------------------------------------------------
  console.log('\n=== NOVEMBER 2026 — TABSAN KELOMPOK JADWAL PINJAMAN ===');
  const schedulesCollision = {
    recurring: [
      { id: 101, type: 'recurring', hari: 'senin', jam_mulai: '07:00', jam_selesai: '08:30', ruang_ajaran_id: 7 },
    ],
    pinjaman: [
      { id: 203, type: 'one-time', hari: null, tanggal: '2026-11-16', jam_mulai: '07:00', jam_selesai: '08:30', ruang_ajaran_id: 7 },
    ],
  };

  const nov16 = generateCalendarDays(2026, 10, null, [], schedulesCollision).find((d) => d.day === 16);
  check(nov16?.scheduleCount === 1, '16 Nov hanya memuat 1 jadwal (pinjaman) karena bertabrakan', `actual=${nov16?.scheduleCount}`);
  check(
    nov16?.schedules.map((s) => s.id).join(',') === '203',
    'day.schedules hanya memuat jadwal pinjaman, tanpa duplikasi jadwal berulang',
    `actual=${nov16?.schedules.map((s) => s.id).join(',')}`
  );
  check(
    nov16?.schedules.every((s) => s.type === 'one-time'),
    'sel tanggal bertabrakan hanya memuat jadwal pinjaman'
  );

  if (failed > 0) {
    console.log(`\n${failed} CHECK(S) FAILED`);
    process.exit(1);
  }

  console.log('\n=== ALL TESTS PASSED ===');
})().catch((error) => {
  console.error('EXCEPTION:', error.message);
  process.exit(1);
});
