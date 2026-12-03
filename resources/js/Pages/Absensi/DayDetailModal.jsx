import Modal from '@/Components/Modal';
import Mso from './Mso';

export default function DayDetailModal({ show, onClose, data }) {
  if (!data) return null;

  const { date, masuk = [], keluar = [], schedules = [] } = data;

  // Format tanggal YYYY-MM-DD ke "DD MMM YYYY" (Indonesian)
  const formatDate = (dateStr) => {
    if (!dateStr) return '-';
    const d = new Date(dateStr + 'T00:00:00'); // force local timezone
    return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
  };

  return (
    <Modal show={show} onClose={onClose} maxWidth="2xl">
      <div className="bg-surface-container-low rounded-xl p-space-lg flex flex-col gap-space-md max-h-[80vh] overflow-y-auto">
        {/* Header */}
        <div className="flex items-center justify-between border-b border-outline-variant pb-space-sm">
          <div>
            <h2 className="font-headline-md text-headline-md text-on-surface font-bold">
              Detail Hari
            </h2>
            <p className="font-body-sm text-body-sm text-on-surface-variant">
              {formatDate(date)}
            </p>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="w-8 h-8 rounded-full flex items-center justify-center text-on-surface-variant hover:bg-surface-container-high transition-colors"
            aria-label="Tutup"
          >
            <Mso name="close" size={20} />
          </button>
        </div>

        {/* Section Siswa Masuk */}
        <section>
          <div className="flex items-center gap-space-xs mb-space-sm">
            <Mso name="login" className="text-primary" size={18} />
            <h3 className="font-label-lg text-label-lg font-bold text-on-surface">
              Siswa Masuk ({masuk.length})
            </h3>
          </div>
          {masuk.length === 0 ? (
            <p className="font-body-sm text-body-sm text-on-surface-variant">
              Tidak ada siswa masuk pada hari ini.
            </p>
          ) : (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-space-sm">
              {masuk.map((s) => (
                <article
                  key={`masuk-${s.id}`}
                  className="rounded-lg bg-surface-container border border-outline-variant p-space-sm flex items-center gap-space-sm"
                >
                  <img
                    src={s.foto_path || 'https://ui-avatars.com/api/?background=15803d&color=fff&name=' + encodeURIComponent(s.nama)}
                    alt={s.nama}
                    className="w-12 h-12 rounded-full object-cover"
                  />
                  <div className="flex-1">
                    <p className="font-label-md text-label-md font-bold text-on-surface">
                      {s.nama}
                    </p>
                    <p className="font-body-sm text-body-sm text-on-surface-variant">
                      {s.nisn} · {s.kelas}
                    </p>
                    <p className="font-label-sm text-label-sm text-primary">
                      {s.waktu_label} · {s.lokasi}
                    </p>
                  </div>
                </article>
              ))}
            </div>
          )}
        </section>

        {/* Section Siswa Keluar */}
        <section>
          <div className="flex items-center gap-space-xs mb-space-sm">
            <Mso name="logout" className="text-error" size={18} />
            <h3 className="font-label-lg text-label-lg font-bold text-on-surface">
              Siswa Keluar ({keluar.length})
            </h3>
          </div>
          {keluar.length === 0 ? (
            <p className="font-body-sm text-body-sm text-on-surface-variant">
              Tidak ada siswa keluar pada hari ini.
            </p>
          ) : (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-space-sm">
              {keluar.map((s) => (
                <article
                  key={`keluar-${s.id}`}
                  className="rounded-lg bg-surface-container border border-outline-variant p-space-sm flex items-center gap-space-sm"
                >
                  <img
                    src={s.foto_path || 'https://ui-avatars.com/api/?background=ba1a1a&color=fff&name=' + encodeURIComponent(s.nama)}
                    alt={s.nama}
                    className="w-12 h-12 rounded-full object-cover"
                  />
                  <div className="flex-1">
                    <p className="font-label-md text-label-md font-bold text-on-surface">
                      {s.nama}
                    </p>
                    <p className="font-body-sm text-body-sm text-on-surface-variant">
                      {s.nisn} · {s.kelas}
                    </p>
                    <p className="font-label-sm text-label-sm text-error">
                      {s.waktu_label} · {s.lokasi}
                    </p>
                  </div>
                </article>
              ))}
            </div>
          )}
        </section>

        {/* Section Jadwal Lab */}
        <section>
          <div className="flex items-center gap-space-xs mb-space-sm">
            <Mso name="event" className="text-primary" size={18} />
            <h3 className="font-label-lg text-label-lg font-bold text-on-surface">
              Jadwal Lab ({schedules.length})
            </h3>
          </div>
          {schedules.length === 0 ? (
            <p className="font-body-sm text-body-sm text-on-surface-variant">
              Tidak ada jadwal lab pada hari ini.
            </p>
          ) : (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-space-sm">
              {schedules.map((sch) => (
                <article
                  key={`${sch.type}-${sch.id}`}
                  className="rounded-lg bg-surface-container border border-outline-variant p-space-sm flex flex-col gap-space-xs"
                >
                  <div className="flex items-center justify-between gap-space-xs">
                    <span className="font-label-md text-label-md font-bold text-on-surface">
                      {sch.jam_mulai || '--:--'}–{sch.jam_selesai || '--:--'}
                    </span>
                    <span
                      className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${
                        sch.type === 'recurring'
                          ? 'bg-primary-fixed text-on-primary-fixed-variant'
                          : 'bg-secondary-fixed text-on-secondary-fixed-variant'
                      }`}
                    >
                      {sch.tipe_label || (sch.type === 'recurring' ? 'Berulang' : 'Pinjaman')}
                    </span>
                  </div>

                  <p className="font-body-md text-body-md text-on-surface font-semibold">
                    {sch.kelas || '-'}
                    {sch.mapel ? ` — ${sch.mapel}` : ''}
                  </p>

                  <div className="flex flex-wrap items-center gap-x-space-md gap-y-1 font-body-sm text-body-sm text-on-surface-variant">
                    <span className="flex items-center gap-1">
                      <Mso name="person" size={14} /> {sch.pj || '-'}
                    </span>
                    <span className="flex items-center gap-1">
                      <Mso name="meeting_room" size={14} /> {sch.ruangan || '-'}
                    </span>
                  </div>

                  {sch.keterangan && (
                    <p className="font-body-sm text-body-sm text-on-surface-variant italic">
                      {sch.keterangan}
                    </p>
                  )}
                </article>
              ))}
            </div>
          )}
        </section>
      </div>
    </Modal>
  );
}
