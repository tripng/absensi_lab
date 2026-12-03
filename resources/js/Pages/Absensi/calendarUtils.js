// Utility functions for CalendarGrid — separated from static data to avoid
// Vite production build tree-shaking issues when dynamic + shared modules
// get inlined. Keeping calendar generation logic in its own file ensures
// CalendarGrid imports it as a proper module dependency.

// Nama hari Indonesia (Sen -> Minggu), Minggu di akhir untuk alignment grid 7 kolom.
export const dayHeaders = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

// Month names — index 0-based dipakai new Date(year, monthIndex).
export const monthLabels = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];

/**
 * Hitung jumlah hari pada sebuah bulan.
 */
function daysInMonth(year, monthIndex) {
  return new Date(year, monthIndex + 1, 0).getDate();
}

/**
 * Bangun lookup Map dari data log_akses yang dikirim backend.
 * logAkses: array of { date: 'YYYY-MM-DD', masuk: Number, keluar: Number }
 * Hasil: Map 'YYYY-MM-DD' -> { masuk, keluar }
 */
function buildLogLookup(logAkses = []) {
  const map = new Map();
  for (const entry of logAkses) {
    if (!entry || !entry.date) continue;
    const prev = map.get(entry.date);
    if (prev) {
      prev.masuk += entry.masuk || 0;
      prev.keluar += entry.keluar || 0;
    } else {
      map.set(entry.date, { masuk: entry.masuk || 0, keluar: entry.keluar || 0 });
    }
  }
  return map;
}

/**
 * Format tanggal ke 'YYYY-MM-DD' pakai leading zero agar cocok dengan key di lookup.
 */
function padDate(year, monthIndex, day) {
  const mm = String(monthIndex + 1).padStart(2, '0');
  const dd = String(day).padStart(2, '0');
  return `${year}-${mm}-${dd}`;
}

// Nama hari Indonesia; index = Date.getDay() (0 = Minggu).
const dayNames = ['minggu', 'senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu'];

/**
 * Bangun lookup jadwal dari prop `schedules` backend (issue #30):
 *  - recurring: Map hari ('senin'..'minggu') -> [jadwal berulang]
 *  - pinjaman: Map tanggal 'YYYY-MM-DD' -> [jadwal pinjaman]
 */
function buildScheduleLookups(schedules = {}) {
  const recurring = new Map();
  const pinjaman = new Map();

  for (const item of schedules?.recurring ?? []) {
    const key = String(item?.hari ?? '').toLowerCase();
    if (!key) continue;
    if (!recurring.has(key)) recurring.set(key, []);
    recurring.get(key).push(item);
  }

  for (const item of schedules?.pinjaman ?? []) {
    const key = item?.tanggal;
    if (!key) continue;
    if (!pinjaman.has(key)) pinjaman.set(key, []);
    pinjaman.get(key).push(item);
  }

  return { recurring, pinjaman };
}

/** Urutkan jadwal dalam satu hari berdasarkan jam_mulai. */
function byStartTime(a, b) {
  return String(a?.jam_mulai ?? '').localeCompare(String(b?.jam_mulai ?? ''));
}

/** Ubah 'HH:MM' / 'HH:MM:SS' menjadi jumlah menit sejak tengah malam. */
function toMinutes(value) {
  const match = /^(\d{1,2}):(\d{2})/.exec(String(value ?? ''));
  if (!match) return null;
  const hours = Number(match[1]);
  const minutes = Number(match[2]);
  if (hours > 23 || minutes > 59) return null;
  return hours * 60 + minutes;
}

/** Apakah dua jadwal memakai ruangan yang sama atau kelas yang sama. */
function sharesRoomOrClass(a, b) {
  const aId = a?.ruang_ajaran_id;
  const bId = b?.ruang_ajaran_id;
  if (aId != null && bId != null && String(aId) === String(bId)) return true;

  const aKelas = a?.kelas_id;
  const bKelas = b?.kelas_id;
  if (aKelas != null && bKelas != null && String(aKelas) === String(bKelas)) return true;

  // Fallback untuk data ringkas tanpa id: bandingkan nama ruangan.
  const aName = String(a?.ruangan ?? '').trim().toLowerCase();
  const bName = String(b?.ruangan ?? '').trim().toLowerCase();
  return aName !== '' && aName === bName;
}

/**
 * Apakah jadwal berulang bertabrakan dengan salah satu jadwal pinjaman pada
 * tanggal yang sama (ruangan/kelas sama + rentang waktu tumpang tindih).
 */
function collidesWithPinjaman(recurring, pinjamanList) {
  const mulai = toMinutes(recurring?.jam_mulai);
  const selesai = toMinutes(recurring?.jam_selesai);
  if (mulai === null || selesai === null || mulai >= selesai) {
    return false;
  }

  for (const pinjaman of pinjamanList) {
    if (!sharesRoomOrClass(recurring, pinjaman)) {
      continue;
    }

    const pinjamMulai = toMinutes(pinjaman?.jam_mulai);
    const pinjamSelesi = toMinutes(pinjaman?.jam_selesai);
    if (pinjamMulai === null || pinjamSelesi === null) {
      continue;
    }

    if (mulai < pinjamSelesi && selesai > pinjamMulai) {
      return true;
    }
  }

  return false;
}

/**
 * Hasilkan array 35 sel kalendar (5 minggu x 7 hari) untuk sebuah
 * bulan/tahun. Logika:
 *  - spillover: hari dari bulan sebelumnya/berikutnya (grid awal/akhir kosong)
 *  - selected: default ke hari ini jika di bulan yang sama,
 *    atau null jika kalendar dipindah ke bulan lain
 *  - status tiap hari aktif didapat dari data log_akses (kolom waktu_scan):
 *      * 'masuk'  — ada setidaknya satu scan masuk pada tanggal itu
 *      * 'keluar' — tidak ada scan masuk tapi ada scan keluar
 *      * 'present' — hari aktif tanpa data log (hari kerja normal)
 *  - jadwal: hari aktif memuat jadwal berulang yang `hari`-nya cocok dan
 *    jadwal pinjaman yang `tanggal`-nya sama; hasilnya di `schedules` dan
 *    jumlahnya di `scheduleCount`.
 *  - Prioritas pinjaman (issue #32): jadwal berulang yang ruangannya sama dan
 *    rentang waktunya tumpang tindih dengan pinjaman pada tanggal tersebut
 *    disaring keluar, sehingga kalender hanya menampilkan pinjaman aktif.
 *
 * @param {number} year
 * @param {number} monthIndex 0-based
 * @param {number|null} selectedDay tanggal yang dipilih (default hari ini jika di bulan ini)
 * @param {Array<{date:string,masuk:number,keluar:number}>} logAkses data dari backend
 * @param {{recurring?: Array<object>, pinjaman?: Array<object>}} schedules prop jadwal dari backend
 */
export function generateCalendarDays(year, monthIndex, selectedDay = null, logAkses = [], schedules = {}) {
  const first = new Date(year, monthIndex, 1);
  const firstDay = first.getDay();
  const total = daysInMonth(year, monthIndex);
  const logLookup = buildLogLookup(logAkses);
  const scheduleLookup = buildScheduleLookups(schedules);

  const days = [];

  // spillover awal (hari kosong sebelum tanggal 1)
  const prevMonth = monthIndex === 0 ? 11 : monthIndex - 1;
  const prevYear = monthIndex === 0 ? year - 1 : year;
  const prevTotal = daysInMonth(prevYear, prevMonth);
  const leadingBlanks = firstDay === 0 ? 6 : firstDay - 1;

  for (let i = leadingBlanks; i > 0; i--) {
    const d = prevTotal - i + 1;
    days.push({ day: d, month: monthLabels[prevMonth].slice(0, 3), status: 'spillover' });
  }

  // hari aktif bulan ini — semua hari (termasuk Sab/Minggu) dianggap hari kerja
  for (let d = 1; d <= total; d++) {
    const key = padDate(year, monthIndex, d);
    const log = logLookup.get(key);
    const hari = dayNames[new Date(year, monthIndex, d).getDay()];

    // Gabungkan jadwal berulang (cocok `hari`) + pinjaman (cocok `tanggal`).
    // Berulang yang bertabrakan ruangan + waktu dengan pinjaman disaring.
    const pinjamanHariIni = scheduleLookup.pinjaman.get(key) ?? [];
    const recurringHariIni = (scheduleLookup.recurring.get(hari) ?? []).filter(
      (item) => !collidesWithPinjaman(item, pinjamanHariIni)
    );
    const daySchedules = [
      ...recurringHariIni,
      ...pinjamanHariIni,
    ].sort(byStartTime);

    let status = 'present';
    let counts = undefined;
    if (log) {
      // 2 status utama: masuk dan keluar, ditentukan dari kolom jenis
      if (log.masuk > 0) {
        status = 'masuk';
        counts = { masuk: log.masuk, keluar: log.keluar };
      } else if (log.keluar > 0) {
        status = 'keluar';
        counts = { keluar: log.keluar };
      }
    }

    days.push({
      day: d,
      status,
      counts,
      schedules: daySchedules,
      scheduleCount: daySchedules.length,
    });
  }

  // spillover akhir (melengkapi hingga 35 sel)
  let trailing = 35 - days.length;
  const nextMonth = monthIndex === 11 ? 0 : monthIndex + 1;
  for (let d = 1; d <= trailing; d++) {
    days.push({ day: d, month: monthLabels[nextMonth].slice(0, 3), status: 'spillover' });
  }

  // mark selected day: default hari ini jika di bulan ini, else null
  const today = new Date();
  let sel = selectedDay;
  if (sel == null) {
    if (today.getMonth() === monthIndex && today.getFullYear() === year) {
      sel = today.getDate();
    } else {
      sel = null;
    }
  }
  if (sel != null) {
    const idx = days.findIndex(
      (x) => x.status !== 'weekend' && x.status !== 'spillover' && x.day === sel
    );
    if (idx >= 0) days[idx].status = 'selected';
  }

  return days;
}

// Backward-compat static calendarDays — data demo sampai Oktober 2024 dihapus;
// kini generateCalendarDays memakai parameter default [].
export const calendarDays = generateCalendarDays(new Date().getFullYear(), new Date().getMonth(), new Date().getDate(), []);
