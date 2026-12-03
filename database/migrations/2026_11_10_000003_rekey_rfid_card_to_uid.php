<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Re-key tabel rfid_card: PK `id` int → PK `uid` varchar(50).
 *
 * - `rfid_card.id` dihapus; `uid` menjadi PK (unique lama dilepas).
 * - `rfid_card.pengguna_id` diganti `nisn` (pemilik kartu): berisi `siswa.nisn`
 *   atau `guru.nip`, di-backfill via `COALESCE(siswa.nisn, guru.nip)` dari
 *   relasi `pengguna_id` lama. Nullable untuk kartu yang belum terdaftar.
 * - `log_akses.rfid_id` (int) diganti `uid` varchar(50) yang FK ke
 *   `rfid_card.uid` (cascade); unique `scan_unik` memakai `uid`.
 * - View `v_scan_lookup` direkonstruksi: kartu dicocokkan lewat
 *   `rfid_card.nisn = COALESCE(siswa.nisn, guru.nip)`, kolom keluaran tetap.
 *
 * Migration lama tidak disentuh; semua perubahan bentuk tabel dilakukan di sini.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_scan_lookup');

        // 1. Lepas FK log_akses → rfid_card.id sebelum id dibongkar.
        Schema::table('log_akses', function (Blueprint $t) {
            $t->dropForeign('log_akses_rfid_id_foreign');
        });

        // 2. Tambah kolom pemilik nisn pada rfid_card dan backfill dari
        //    pengguna_id lama: siswa.nisn atau guru.nip.
        Schema::table('rfid_card', function (Blueprint $t) {
            $t->string('nisn', 20)->nullable()->after('uid');
        });

        DB::statement('
            UPDATE rfid_card r
            LEFT JOIN siswa s ON s.pengguna_id = r.pengguna_id
            LEFT JOIN guru g ON g.id = r.pengguna_id
            SET r.nisn = COALESCE(s.nisn, g.nip)
        ');

        // 3. Tambah log_akses.uid dan backfill dari rfid_card.uid lewat id lama.
        Schema::table('log_akses', function (Blueprint $t) {
            $t->string('uid', 50)->nullable()->after('id');
        });

        DB::statement('
            UPDATE log_akses la
            JOIN rfid_card r ON r.id = la.rfid_id
            SET la.uid = r.uid
        ');

        // 4. Bongkar kunci lama log_akses (unique, index, kolom rfid_id).
        Schema::table('log_akses', function (Blueprint $t) {
            $t->dropUnique('scan_unik');
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->dropIndex('log_akses_rfid_id_index');
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->dropColumn('rfid_id');
        });

        // 5. Bongkar identitas lama rfid_card: FK/index pengguna_id, unique uid,
        //    PK id (matikan auto_increment dulu agar id bisa dihapus).
        Schema::table('rfid_card', function (Blueprint $t) {
            $t->dropForeign('rfid_card_pengguna_id_foreign');
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->dropUnique('rfid_card_uid_unique');
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->integer('id')->change();
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->dropPrimary();
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->dropColumn('id');
        });

        // 6. uid menjadi varchar(50) NOT NULL + PK baru; pengguna_id dibuang.
        Schema::table('rfid_card', function (Blueprint $t) {
            $t->string('uid', 50)->change();
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->dropIndex('rfid_card_pengguna_id_index');
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->dropColumn('pengguna_id');
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->primary('uid');
        });

        // 7. Kunci baru log_akses: uid NOT NULL, unique scan_unik, index, FK.
        Schema::table('log_akses', function (Blueprint $t) {
            $t->string('uid', 50)->nullable(false)->change();
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->index('uid');
            $t->unique(['uid', 'lokasi_id', 'waktu_scan'], 'scan_unik');
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->foreign('uid')
                ->references('uid')->on('rfid_card')
                ->cascadeOnDelete();
        });

        // 8. Rekonstruksi view: kartu dicocokkan lewat nisn-or-nip.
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
            LEFT JOIN siswa s ON s.pengguna_id = p.id
            LEFT JOIN guru g ON g.id = p.id
            LEFT JOIN kelas k ON k.id = s.kelas_id
            LEFT JOIN rfid_card r ON r.nisn = COALESCE(s.nisn, g.nip)');
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_scan_lookup');

        // 1. Lepas kunci baru log_akses (FK, unique, index).
        Schema::table('log_akses', function (Blueprint $t) {
            $t->dropForeign('log_akses_uid_foreign');
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->dropUnique('scan_unik');
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->dropIndex('log_akses_uid_index');
        });

        // 2. Bongkar PK uid, pulihkan uid text + unique lama.
        Schema::table('rfid_card', function (Blueprint $t) {
            $t->dropPrimary();
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->text('uid')->change();
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->integer('id', true)->first();
        });

        // 3. Pulihkan pengguna_id dari pemilik (siswa.pengguna_id / guru.id).
        //    Nullable: kartu tanpa pemilik tidak punya padanan id lama.
        Schema::table('rfid_card', function (Blueprint $t) {
            $t->integer('pengguna_id')->nullable()->after('uid');
        });

        DB::statement('
            UPDATE rfid_card r
            LEFT JOIN siswa s ON s.nisn = r.nisn
            LEFT JOIN guru g ON g.nip = r.nisn
            SET r.pengguna_id = COALESCE(s.pengguna_id, g.id)
        ');

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->index('pengguna_id');
            $t->unique('uid');
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->foreign('pengguna_id')
                ->references('id')->on('pengguna')
                ->cascadeOnDelete();
        });

        Schema::table('rfid_card', function (Blueprint $t) {
            $t->dropColumn('nisn');
        });

        // 4. Pulihkan log_akses.rfid_id int dari uid, lalu kunci lamanya.
        Schema::table('log_akses', function (Blueprint $t) {
            $t->integer('rfid_id')->nullable()->after('id');
        });

        DB::statement('
            UPDATE log_akses la
            JOIN rfid_card r ON r.uid = la.uid
            SET la.rfid_id = r.id
        ');

        Schema::table('log_akses', function (Blueprint $t) {
            $t->integer('rfid_id')->nullable(false)->change();
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->index('rfid_id');
            $t->unique(['rfid_id', 'lokasi_id', 'waktu_scan'], 'scan_unik');
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->foreign('rfid_id')
                ->references('id')->on('rfid_card')
                ->cascadeOnDelete();
        });

        Schema::table('log_akses', function (Blueprint $t) {
            $t->dropColumn('uid');
        });

        // 5. View kembali ke bentuk pemilik via pengguna_id.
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
};
