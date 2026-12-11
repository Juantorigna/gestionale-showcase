-- ============================================================
--  GESTIONALE — DB SCHEMA (reconstructed from source)
-- ============================================================

-- ── 1. registrati (ospiti presenti) ──────────────────────────
CREATE TABLE `registrati` (
  `id_registrato`        INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `Registration Code`    VARCHAR(50)      NOT NULL,
  `Name`                 VARCHAR(255)     NOT NULL,
  `Nationality`          VARCHAR(100)     DEFAULT NULL,
  `Telefono`             VARCHAR(50)      DEFAULT NULL,
  `Mail`                 VARCHAR(255)     DEFAULT NULL,
  `Quanti`               INT UNSIGNED     DEFAULT NULL,
  `Category`             VARCHAR(50)      DEFAULT NULL,
  `Caravan Confirmation` VARCHAR(50)      DEFAULT NULL,
  `Lunghezza`            FLOAT            DEFAULT NULL,
  `Plate`                VARCHAR(50)      DEFAULT NULL,
  `Piazzola`             TINYINT UNSIGNED DEFAULT NULL,   -- 1–49
  `Chiavetta`            VARCHAR(3)       DEFAULT NULL,   -- solo registrati
  `Corrente`             VARCHAR(50)      DEFAULT NULL,
  `Notes`                TEXT             DEFAULT NULL,
  `Paid`                 VARCHAR(50)      DEFAULT NULL,
  `Amount`               DECIMAL(10,2)    DEFAULT NULL,
  `PaidInAdvance`        VARCHAR(50)      DEFAULT NULL,
  `AmountAdvance`        DECIMAL(10,2)    DEFAULT NULL,
  `Has Car`              VARCHAR(10)      DEFAULT NULL,
  `Arrival DateTime`     DATETIME         DEFAULT NULL,
  `Departure DateTime`   DATETIME         DEFAULT NULL,
  `Total Charge`         DECIMAL(10,2)    DEFAULT NULL,
  `Timestamp`            DATE             DEFAULT NULL,
  `Data Consent`         VARCHAR(10)      DEFAULT NULL,
  `Mail Sent`            VARCHAR(10)      DEFAULT NULL,
  `Today Mail`           VARCHAR(10)      DEFAULT NULL,
  `Active`               CHAR(1)          NOT NULL DEFAULT 'Y',
  PRIMARY KEY (`id_registrato`),
  UNIQUE KEY `uq_registration_code` (`Registration Code`)
);

-- ── 2. prenotazioni (prenotazioni non ancora arrivate) ────────
--    Stessa struttura di registrati, NO Chiavetta
CREATE TABLE `prenotazioni` (
  `id_prenotazione`      INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `Registration Code`    VARCHAR(50)      NOT NULL,
  `Name`                 VARCHAR(255)     NOT NULL,
  `Nationality`          VARCHAR(100)     DEFAULT NULL,
  `Telefono`             VARCHAR(50)      DEFAULT NULL,
  `Mail`                 VARCHAR(255)     DEFAULT NULL,
  `Quanti`               INT UNSIGNED     DEFAULT NULL,
  `Category`             VARCHAR(50)      DEFAULT NULL,
  `Caravan Confirmation` VARCHAR(50)      DEFAULT NULL,
  `Lunghezza`            FLOAT            DEFAULT NULL,
  `Plate`                VARCHAR(50)      DEFAULT NULL,
  `Piazzola`             TINYINT UNSIGNED DEFAULT NULL,
  `Corrente`             VARCHAR(50)      DEFAULT NULL,
  `Notes`                TEXT             DEFAULT NULL,
  `Paid`                 VARCHAR(50)      DEFAULT NULL,
  `Amount`               DECIMAL(10,2)    DEFAULT NULL,
  `PaidInAdvance`        VARCHAR(50)      DEFAULT NULL,
  `AmountAdvance`        DECIMAL(10,2)    DEFAULT NULL,
  `Has Car`              VARCHAR(10)      DEFAULT NULL,
  `Arrival DateTime`     DATETIME         DEFAULT NULL,
  `Departure DateTime`   DATETIME         DEFAULT NULL,
  `Total Charge`         DECIMAL(10,2)    DEFAULT NULL,
  `Timestamp`            DATE             DEFAULT NULL,
  `Data Consent`         VARCHAR(10)      DEFAULT NULL,
  `Mail Sent`            VARCHAR(10)      DEFAULT NULL,
  `Today Mail`           VARCHAR(10)      DEFAULT NULL,
  `Active`               CHAR(1)          NOT NULL DEFAULT 'Y',
  -- 'Y' = staff locked this reservation on its pitch: the pitch engine never moves it
  -- (checkbox "Non spostare da questa piazzola" in prenota.php / edit_prenotati.php). Added with:
  --   ALTER TABLE `prenotazioni` ADD COLUMN `Pitch Locked` CHAR(1) NOT NULL DEFAULT 'N';
  `Pitch Locked`         CHAR(1)          NOT NULL DEFAULT 'N',
  PRIMARY KEY (`id_prenotazione`),
  UNIQUE KEY `uq_registration_code` (`Registration Code`)
);

-- ── 3. stanziali (ospiti a lungo termine) ─────────────────────
--    Come registrati, ma NO Chiavetta
CREATE TABLE `stanziali` (
  `id_stanziale`         INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `Registration Code`    VARCHAR(50)      NOT NULL,
  `Name`                 VARCHAR(255)     NOT NULL,
  `Nationality`          VARCHAR(100)     DEFAULT NULL,
  `Telefono`             VARCHAR(50)      DEFAULT NULL,
  `Mail`                 VARCHAR(255)     DEFAULT NULL,
  `Quanti`               INT UNSIGNED     DEFAULT NULL,
  `Category`             VARCHAR(50)      DEFAULT NULL,
  `Caravan Confirmation` VARCHAR(50)      DEFAULT NULL,
  `Lunghezza`            FLOAT            DEFAULT NULL,
  `Plate`                VARCHAR(50)      DEFAULT NULL,
  `Piazzola`             TINYINT UNSIGNED DEFAULT NULL,
  `Corrente`             VARCHAR(50)      DEFAULT NULL,
  `Notes`                TEXT             DEFAULT NULL,
  `Paid`                 VARCHAR(50)      DEFAULT NULL,
  `Amount`               DECIMAL(10,2)    DEFAULT NULL,
  `PaidInAdvance`        VARCHAR(50)      DEFAULT NULL,
  `AmountAdvance`        DECIMAL(10,2)    DEFAULT NULL,
  `Has Car`              VARCHAR(10)      DEFAULT NULL,
  `Arrival DateTime`     DATETIME         DEFAULT NULL,
  `Departure DateTime`   DATETIME         DEFAULT NULL,
  `Total Charge`         DECIMAL(10,2)    DEFAULT NULL,
  `Timestamp`            DATE             DEFAULT NULL,
  `Data Consent`         VARCHAR(10)      DEFAULT NULL,
  `Mail Sent`            VARCHAR(10)      DEFAULT NULL,
  `Today Mail`           VARCHAR(10)      DEFAULT NULL,
  `Active`               CHAR(1)          NOT NULL DEFAULT 'Y',
  PRIMARY KEY (`id_stanziale`),
  UNIQUE KEY `uq_registration_code` (`Registration Code`)
);

-- ── 4. rimessaggi (deposito veicoli) ─────────────────────────
--    Subset ridotto: no Quanti, Lunghezza, Caravan Confirmation,
--    Chiavetta, Data Consent, Mail Sent, Today Mail
CREATE TABLE `rimessaggi` (
  `id_rimessaggio`       INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `Registration Code`    VARCHAR(50)      NOT NULL,
  `Name`                 VARCHAR(255)     NOT NULL,
  `Nationality`          VARCHAR(100)     DEFAULT NULL,
  `Telefono`             VARCHAR(50)      DEFAULT NULL,
  `Mail`                 VARCHAR(255)     DEFAULT NULL,
  `Category`             VARCHAR(50)      DEFAULT NULL,
  `Plate`                VARCHAR(50)      DEFAULT NULL,
  `Piazzola`             TINYINT UNSIGNED DEFAULT NULL,
  `Corrente`             VARCHAR(50)      DEFAULT NULL,
  `Notes`                TEXT             DEFAULT NULL,
  `Paid`                 VARCHAR(50)      DEFAULT NULL,
  `Amount`               DECIMAL(10,2)    DEFAULT NULL,
  `PaidInAdvance`        VARCHAR(50)      DEFAULT NULL,
  `AmountAdvance`        DECIMAL(10,2)    DEFAULT NULL,
  `Has Car`              VARCHAR(10)      DEFAULT NULL,
  `Arrival DateTime`     DATETIME         DEFAULT NULL,
  `Departure DateTime`   DATETIME         DEFAULT NULL,
  `Total Charge`         DECIMAL(10,2)    DEFAULT NULL,
  `Timestamp`            DATE             DEFAULT NULL,
  `Active`               CHAR(1)          NOT NULL DEFAULT 'Y',
  PRIMARY KEY (`id_rimessaggio`),
  UNIQUE KEY `uq_registration_code` (`Registration Code`)
);

-- ── 5. usciti (ospiti usciti / archivio) ──────────────────────
--    Come registrati + Entry Timestamp + Payment Method
--    id_registrato è AUTO_INCREMENT indipendente (fonti miste)
CREATE TABLE `usciti` (
  `id_registrato`        INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `Registration Code`    VARCHAR(50)      NOT NULL,
  `Name`                 VARCHAR(255)     NOT NULL,
  `Nationality`          VARCHAR(100)     DEFAULT NULL,
  `Telefono`             VARCHAR(50)      DEFAULT NULL,
  `Mail`                 VARCHAR(255)     DEFAULT NULL,
  `Quanti`               INT UNSIGNED     DEFAULT NULL,
  `Category`             VARCHAR(50)      DEFAULT NULL,
  `Caravan Confirmation` VARCHAR(50)      DEFAULT NULL,
  `Lunghezza`            FLOAT            DEFAULT NULL,
  `Plate`                VARCHAR(50)      DEFAULT NULL,
  `Piazzola`             TINYINT UNSIGNED DEFAULT NULL,
  `Chiavetta`            VARCHAR(3)       DEFAULT NULL,   -- NULL se da stanziali/rimessaggi
  `Corrente`             VARCHAR(50)      DEFAULT NULL,
  `Notes`                TEXT             DEFAULT NULL,
  `Paid`                 VARCHAR(50)      DEFAULT NULL,
  `Amount`               DECIMAL(10,2)    DEFAULT NULL,
  `PaidInAdvance`        VARCHAR(50)      DEFAULT NULL,
  `AmountAdvance`        DECIMAL(10,2)    DEFAULT NULL,
  `Has Car`              VARCHAR(10)      DEFAULT NULL,
  `Arrival DateTime`     DATETIME         DEFAULT NULL,
  `Departure DateTime`   DATETIME         DEFAULT NULL,
  `Total Charge`         DECIMAL(10,2)    DEFAULT NULL,
  `Timestamp`            DATE             DEFAULT NULL,
  `Data Consent`         VARCHAR(10)      DEFAULT NULL,
  `Mail Sent`            VARCHAR(10)      DEFAULT NULL,
  `Today Mail`           VARCHAR(10)      DEFAULT NULL,
  `Active`               CHAR(1)          NOT NULL DEFAULT 'Y',
  `Entry Timestamp`      DATETIME         DEFAULT NULL,   -- usciti-only
  `Payment Method`       VARCHAR(50)      DEFAULT NULL,   -- usciti-only
  PRIMARY KEY (`id_registrato`)
);

-- ── 7. auto_assignments (bookkeeping of the pitch engine) ─────
--    Which pitch the engine itself wrote for which reservation. Used by --undo
--    (restores only the pitches the engine wrote, never a pitch set by staff)
--    and by the legacy --keep-manual mode. Under the current policy every
--    active reservation is movable whoever set its pitch, unless staff
--    locked it (prenotazioni.`Pitch Locked` = 'Y'). A frozen pitch
--    (pitch_freezes.json) is different: it EMPTIES the pitch.
CREATE TABLE `auto_assignments` (
  `registration_code` VARCHAR(50)      NOT NULL,
  `piazzola`          TINYINT UNSIGNED NOT NULL,
  `assigned_at`       DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`registration_code`)
);

-- ── 8. auto_assign_nonce / auto_assign_log (Apps Script endpoint) ─────
--    main/api/auto_assign.php creates these two tables itself if they are missing, but only when the
--    database user has the CREATE privilege. With a restricted user (README, "Production trigger"),
--    run these statements once by hand.
--    auto_assign_nonce: one-time ids already seen, so a captured request cannot be replayed.
--    auto_assign_log  : one row per accepted request (status, dry run, JSON summary with the
--                       pitch changes and their reasons). Rows older than 90 days are deleted by the endpoint.
CREATE TABLE `auto_assign_nonce` (
  `nonce`      VARCHAR(64) NOT NULL,
  `created_at` DATETIME    NOT NULL,
  PRIMARY KEY (`nonce`),
  KEY `idx_created` (`created_at`)
);

CREATE TABLE `auto_assign_log` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`  DATETIME     NOT NULL,
  `finished_at` DATETIME     DEFAULT NULL,
  `status`      VARCHAR(20)  NOT NULL,   -- started | ok | busy | integrity | availability_error | error
  `dry_run`     TINYINT(1)   NOT NULL DEFAULT 0,
  `summary`     MEDIUMTEXT   DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_started` (`started_at`)
);
