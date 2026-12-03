<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Re-key tabel siswa: PK shared `id` (== pengguna.id) → PK `nisn`.
 *
 * - `siswa.pengguna_id` menjadi penghubung baru ke `pengguna.id` (cascade).
 * - `student_enrollments.student_id` berubah int → varchar(20) berisi nisn,
 *   dengan FK baru ke `siswa.nisn` (cascade).
 * - View `v_scan_lookup` direkonstruksi: join via `siswa.pengguna_id`, tanpa
 *   kolom `siswa_id` yang sudah tidak ada.
 *
 * Migration lama tidak disentuh; semua perubahan bentuk tabel dilakukan di sini.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_scan_lookup');

        // 1. Lepas FK enrollments → siswa.id, ubah student_id jadi string,
        //    lalu backfill dengan nisn memakai relasi lama (siswa.id).
        Schema::table('student_enrollments', function (Blueprint $t) {
            $t->dropForeign('student_enrollments_student_id_foreign');
        });

        Schema::table('student_enrollments', function (Blueprint $t) {
            $t->string('student_id', 20)->change();
        });

        DB::statement('
            UPDATE student_enrollments se
            JOIN siswa s ON s.id = CAST(se.student_id AS UNSIGNED)
            SET se.student_id = s.nisn
        ');

        // 2. Tambah pengguna_id pada siswa dan backfill dari id lama (shared PK).
        Schema::table('siswa', function (Blueprint $t) {
            $t->integer('pengguna_id')->nullable()->after('id');
        });

        DB::statement('UPDATE siswa SET pengguna_id = id');

        Schema::table('siswa', function (Blueprint $t) {
            $t->integer('pengguna_id')->nullable(false)->change();
        });

        // 3. Bongkar PK lama: lepas FK ke pengguna.id, unique nisn, PK id.
        Schema::table('siswa', function (Blueprint $t) {
            $t->dropForeign('siswa_id_foreign');
        });

        Schema::table('siswa', function (Blueprint $t) {
            $t->dropUnique('siswa_nisn_unique');
        });

        Schema::table('siswa', function (Blueprint $t) {
            $t->string('nisn', 20)->change();
        });

        Schema::table('siswa', function (Blueprint $t) {
            $t->dropPrimary();
        });

        Schema::table('siswa', function (Blueprint $t) {
            $t->dropColumn('id');
        });

        // 4. PK baru nisn + FK pengguna_id.
        Schema::table('siswa', function (Blueprint $t) {
            $t->primary('nisn');
            $t->foreign('pengguna_id')
                ->references('id')->on('pengguna')
                ->cascadeOnDelete();
        });

        // 5. FK enrollments ke siswa.nisn (index sudah ada dari unique lama).
        Schema::table('student_enrollments', function (Blueprint $t) {
            $t->foreign('student_id')
                ->references('nisn')->on('siswa')
                ->cascadeOnDelete();
        });

        // 6. Rekonstruksi view tanpa siswa_id, join via pengguna_id.
        DB::statement('CREATE VIEW v_scan_lookup AS
            SELECT
                p.id AS pengguna_id,
                p.tipe,
                p.nama,
                p.foto_path,
                p.status_aktif,
                s.kelas_id,
                k.nama_kelas,
                k.tingkat,
                s.nisn,
                g.id AS guru_id,
                g.nip,
                g.jabatan,
                r.uid
            FROM pengguna p
            LEFT JOIN rfid_card r ON r.pengguna_id = p.id
            LEFT JOIN siswa s ON s.pengguna_id = p.id
            LEFT JOIN kelas k ON k.id = s.kelas_id
            LEFT JOIN guru g ON g.id = p.id');
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_scan_lookup');

        // 1. Lepas FK enrollments → siswa.nisn.
        Schema::table('student_enrollments', function (Blueprint $t) {
            $t->dropForeign('student_enrollments_student_id_foreign');
        });

        // 2. Pulihkan kolom id pada siswa dari pengguna_id (shared PK).
        Schema::table('siswa', function (Blueprint $t) {
            $t->integer('id')->nullable()->after('pengguna_id');
        });

        DB::statement('UPDATE siswa SET id = pengguna_id');

        // 3. Bongkar bentuk baru: FK pengguna_id, PK nisn.
        Schema::table('siswa', function (Blueprint $t) {
            $t->dropForeign('siswa_pengguna_id_foreign');
        });

        Schema::table('siswa', function (Blueprint $t) {
            $t->dropPrimary();
        });

        Schema::table('siswa', function (Blueprint $t) {
            $t->text('nisn')->change();
        });

        Schema::table('siswa', function (Blueprint $t) {
            $t->integer('id')->nullable(false)->change();
        });

        Schema::table('siswa', function (Blueprint $t) {
            $t->dropColumn('pengguna_id');
        });

        // 4. PK id + FK shared ke pengguna + unique nisn seperti semula.
        //    PK id harus ada sebelum FK enrollments bisa menunjuk ke siswa.id.
        Schema::table('siswa', function (Blueprint $t) {
            $t->primary('id');
            $t->unique('nisn');
            $t->foreign('id')
                ->references('id')->on('pengguna')
                ->cascadeOnDelete();
        });

        // 5. Backfill student_id dengan id lama melalui nisn, lalu ubah ke int.
        DB::statement('
            UPDATE student_enrollments se
            JOIN siswa s ON s.nisn = se.student_id
            SET se.student_id = s.id
        ');

        Schema::table('student_enrollments', function (Blueprint $t) {
            $t->integer('student_id')->change();
        });

        Schema::table('student_enrollments', function (Blueprint $t) {
            $t->foreign('student_id')
                ->references('id')->on('siswa')
                ->cascadeOnDelete();
        });

        // 6. View kembali ke bentuk shared-PK.
        DB::statement('CREATE VIEW v_scan_lookup AS
            SELECT
                p.id AS pengguna_id,
                p.tipe,
                p.nama,
                p.foto_path,
                p.status_aktif,
                s.kelas_id,
                k.nama_kelas,
                k.tingkat,
                s.id AS siswa_id,
                s.nisn,
                g.id AS guru_id,
                g.nip,
                g.jabatan,
                r.uid
            FROM pengguna p
            LEFT JOIN rfid_card r ON r.pengguna_id = p.id
            LEFT JOIN siswa s ON s.id = p.id
            LEFT JOIN kelas k ON k.id = s.kelas_id
            LEFT JOIN guru g ON g.id = p.id');
    }
};
