-- ============================================================
--  BazarSlot API — skema basis data
--  MySQL / MariaDB pada XAMPP
--  Impor lewat phpMyAdmin atau:
--    D:\xampp\mysql\bin\mysql.exe -u root < sql/schema.sql
-- ============================================================

CREATE DATABASE IF NOT EXISTS bazarslot
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE bazarslot;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS qris;
DROP TABLE IF EXISTS dokumen;
DROP TABLE IF EXISTS produk;
DROP TABLE IF EXISTS pembayaran;
DROP TABLE IF EXISTS pendaftaran;
DROP TABLE IF EXISTS lapak;
DROP TABLE IF EXISTS events;
DROP TABLE IF EXISTS refresh_tokens;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

-- ------------------------------------------------------------
-- users
-- ------------------------------------------------------------
CREATE TABLE users (
    id_user       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nama          VARCHAR(100) NOT NULL,
    email         VARCHAR(150) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('ADMIN', 'TENANT') NOT NULL DEFAULT 'TENANT',
    no_hp         VARCHAR(20)  NULL,
    nama_usaha    VARCHAR(150) NULL,
    status_aktif  TINYINT(1)   NOT NULL DEFAULT 1,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_user),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role (role)
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- refresh_tokens (sesi login; dicabut saat logout)
-- ------------------------------------------------------------
CREATE TABLE refresh_tokens (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_user    INT UNSIGNED NOT NULL,
    token_hash CHAR(64)     NOT NULL,
    revoked_at DATETIME     NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_refresh_token (token_hash),
    KEY idx_refresh_user (id_user),
    CONSTRAINT fk_refresh_user FOREIGN KEY (id_user)
        REFERENCES users (id_user) ON DELETE CASCADE
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- events
-- ------------------------------------------------------------
CREATE TABLE events (
    id_event    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nama_event  VARCHAR(150) NOT NULL,
    deskripsi   TEXT         NULL,
    tgl_mulai   DATE         NOT NULL,
    tgl_selesai DATE         NOT NULL,
    lokasi      VARCHAR(200) NOT NULL,
    kuota       INT UNSIGNED NOT NULL DEFAULT 0,
    biaya_sewa  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    status      ENUM('DRAFT', 'PUBLISHED', 'CLOSED') NOT NULL DEFAULT 'DRAFT',
    banner      VARCHAR(255) NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_event),
    KEY idx_events_status (status),
    KEY idx_events_tanggal (tgl_mulai)
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- lapak
-- ------------------------------------------------------------
CREATE TABLE lapak (
    id_lapak    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_event    INT UNSIGNED NOT NULL,
    kode_lapak  VARCHAR(20)  NOT NULL,
    blok        VARCHAR(10)  NULL,
    ukuran      VARCHAR(30)  NULL,
    biaya_sewa  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    fasilitas   VARCHAR(255) NULL,
    status      ENUM('TERSEDIA', 'DIPESAN', 'DIBAYAR', 'NONAKTIF') NOT NULL DEFAULT 'TERSEDIA',
    gambar      VARCHAR(255) NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_lapak),
    UNIQUE KEY uq_lapak_event_kode (id_event, kode_lapak),
    KEY idx_lapak_status (status),
    CONSTRAINT fk_lapak_event FOREIGN KEY (id_event)
        REFERENCES events (id_event) ON DELETE CASCADE
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- pendaftaran
-- ------------------------------------------------------------
CREATE TABLE pendaftaran (
    id_pendaftaran INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_user        INT UNSIGNED NOT NULL,
    id_event       INT UNSIGNED NOT NULL,
    id_lapak       INT UNSIGNED NOT NULL,
    nama_usaha     VARCHAR(150) NOT NULL,
    jenis_usaha    VARCHAR(100) NOT NULL,
    deskripsi      TEXT         NULL,
    dokumen        VARCHAR(255) NULL,
    status         ENUM('MENUNGGU', 'DITERIMA', 'DITOLAK', 'DIBATALKAN') NOT NULL DEFAULT 'MENUNGGU',
    catatan_admin  TEXT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_pendaftaran),
    KEY idx_pendaftaran_user (id_user),
    KEY idx_pendaftaran_event (id_event),
    KEY idx_pendaftaran_status (status),
    CONSTRAINT fk_pendaftaran_user FOREIGN KEY (id_user)
        REFERENCES users (id_user) ON DELETE CASCADE,
    CONSTRAINT fk_pendaftaran_event FOREIGN KEY (id_event)
        REFERENCES events (id_event) ON DELETE RESTRICT,
    CONSTRAINT fk_pendaftaran_lapak FOREIGN KEY (id_lapak)
        REFERENCES lapak (id_lapak) ON DELETE RESTRICT
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- pembayaran
-- ------------------------------------------------------------
CREATE TABLE pembayaran (
    id_pembayaran  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_pendaftaran INT UNSIGNED NOT NULL,
    jumlah         BIGINT UNSIGNED NOT NULL DEFAULT 0,
    kode_qris      VARCHAR(255) NULL,
    bukti_bayar    VARCHAR(255) NULL,
    tgl_bayar      DATE NULL,
    status         ENUM('BELUM_BAYAR', 'MENUNGGU_VERIFIKASI', 'LUNAS', 'DITOLAK') NOT NULL DEFAULT 'BELUM_BAYAR',
    verified_by    INT UNSIGNED NULL,
    verified_at    DATETIME NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_pembayaran),
    UNIQUE KEY uq_pembayaran_pendaftaran (id_pendaftaran),
    KEY idx_pembayaran_status (status),
    CONSTRAINT fk_pembayaran_pendaftaran FOREIGN KEY (id_pendaftaran)
        REFERENCES pendaftaran (id_pendaftaran) ON DELETE CASCADE,
    CONSTRAINT fk_pembayaran_verifier FOREIGN KEY (verified_by)
        REFERENCES users (id_user) ON DELETE SET NULL
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- produk
-- ------------------------------------------------------------
CREATE TABLE produk (
    id_produk      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_pendaftaran INT UNSIGNED NOT NULL,
    nama_produk    VARCHAR(150) NOT NULL,
    kategori       VARCHAR(60)  NULL,
    deskripsi      TEXT         NULL,
    harga          BIGINT UNSIGNED NOT NULL DEFAULT 0,
    stok           INT UNSIGNED NOT NULL DEFAULT 0,
    gambar         VARCHAR(255) NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_produk),
    KEY idx_produk_pendaftaran (id_pendaftaran),
    CONSTRAINT fk_produk_pendaftaran FOREIGN KEY (id_pendaftaran)
        REFERENCES pendaftaran (id_pendaftaran) ON DELETE CASCADE
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- dokumen
-- ------------------------------------------------------------
CREATE TABLE dokumen (
    id_dokumen     INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_pembayaran  INT UNSIGNED NOT NULL,
    jenis          ENUM('ASLI', 'TERBIT_ULANG') NOT NULL DEFAULT 'ASLI',
    nomor_dokumen  VARCHAR(50) NOT NULL,
    tgl_terbit     DATE NOT NULL,
    file_path      VARCHAR(255) NOT NULL,
    konten_hash    CHAR(64) NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_dokumen),
    UNIQUE KEY uq_dokumen_nomor (nomor_dokumen),
    UNIQUE KEY uq_dokumen_pembayaran (id_pembayaran),
    KEY idx_dokumen_pembayaran (id_pembayaran),
    CONSTRAINT fk_dokumen_pembayaran FOREIGN KEY (id_pembayaran)
        REFERENCES pembayaran (id_pembayaran) ON DELETE RESTRICT
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- qris (gambar QRIS aktif yang diunggah Admin)
-- ------------------------------------------------------------
CREATE TABLE qris (
    id_qris     INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kode_qris   VARCHAR(100) NOT NULL,
    gambar      VARCHAR(255) NOT NULL,
    aktif       TINYINT(1) NOT NULL DEFAULT 1,
    updated_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_qris),
    KEY idx_qris_aktif (aktif),
    CONSTRAINT fk_qris_user FOREIGN KEY (updated_by)
        REFERENCES users (id_user) ON DELETE SET NULL
) ENGINE = InnoDB;
