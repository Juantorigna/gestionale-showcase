-- ============================================================
--  billing_dryrun.sql - Minimal test data for the 3 tariff models
--  Location : dev/billing_dryrun.sql
--  Usage    : mariadb gestionale_dev < dev/billing_dryrun.sql
--             (run AFTER dev/setup.sh; DEV database only)
--
--  What it does:
--    1. EMPTIES `registrati` and `prenotazioni` (and the engine's
--       bookkeeping table `auto_assignments`) so the lists are quiet.
--       Stanziali, rimessaggi and usciti are not touched.
--    2. Inserts 4 registrati and 4 prenotazioni: two created BEFORE
--       the 20/11/2026 cutoff and two ON/AFTER it. `Timestamp`
--       (creation date) decides the tariff model:
--
--         Timestamp <  2026-10-01  -> legacy  18/15 cycle, old electricity
--         2026-10-01 .. 2026-11-19 -> flat 18, old electricity
--         Timestamp >= 2026-11-20  -> flat 20, new electricity
--
--  Registrati guests arrived 52 h 30 min before you run this file
--  (2 full days + 4 h 30 min, billed as 5 extra hours). The totals
--  below hold for 30 minutes; re-run the file to reset the clock.
--
--  Expected "Da pagare" in interfaccia.php / at checkout:
--    TEST reg PRIMA legacy 7A auto   2026-09-30 -> 84.00
--    TEST reg PRIMA flat18 10A       2026-11-19 -> 81.00
--    TEST reg DOPO flat20 7A auto    2026-11-20 -> 85.00
--    TEST reg DOPO flat20 10A        2026-11-20 -> 85.00
--
--  Expected "Total Charge" in edit_prenotati.php / fai_entrare.php
--  with arrival 01/12/2026 10:00, departure 04/12/2026 15:00:
--    TEST pren PRIMA 7A auto         2026-11-15 -> 113.00 (7A label 6)
--    TEST pren PRIMA 10A             2026-11-19 -> 109.00 (10A label 10)
--    TEST pren DOPO 7A auto          2026-11-20 -> 115.00 (7A label 5)
--    TEST pren DOPO 10A              2026-11-21 -> 115.00 (10A label 10)
--
--  Safety: every statement is limited to databases whose name ends
--  in _dev (the condition `DATABASE() LIKE '%\_dev'`).
-- ============================================================

DELETE FROM registrati        WHERE DATABASE() LIKE '%\_dev';
DELETE FROM prenotazioni      WHERE DATABASE() LIKE '%\_dev';
DELETE FROM auto_assignments  WHERE DATABASE() LIKE '%\_dev';

-- Registrati. Column order below is the same in the INSERT list and in
-- every SELECT of the UNION ALL: code, name, nationality, guests, category,
-- length, plate, pitch, key (Chiavetta, registrati only), amperes,
-- has car, arrival, departure, creation date (Timestamp).
-- The first SELECT carries column aliases (c1..c14): a derived table needs
-- unique column names. The outer SELECT ... WHERE adds the _dev safety condition.
INSERT INTO registrati
    (`Registration Code`, `Name`, `Nationality`, `Quanti`, `Category`, `Lunghezza`,
     `Plate`, `Piazzola`, `Chiavetta`, `Corrente`, `Has Car`,
     `Arrival DateTime`, `Departure DateTime`, `Timestamp`)
SELECT * FROM (
    SELECT 'DEV-TEST-R1' AS c1, 'TEST reg PRIMA legacy 7A auto' AS c2, 'IT' AS c3, 2 AS c4,
           'Camper/Van' AS c5, 6.5 AS c6, 'TESTR01' AS c7, 1 AS c8, '1' AS c9, '7' AS c10, 'Y' AS c11,
           NOW() - INTERVAL 52 HOUR - INTERVAL 30 MINUTE AS c12, NOW() + INTERVAL 3 DAY AS c13,
           '2026-09-30' AS c14
    UNION ALL
    SELECT 'DEV-TEST-R2', 'TEST reg PRIMA flat18 10A', 'IT', 2, 'Camper/Van', 6.5,
           'TESTR02', 2, '2', '10', 'N',
           NOW() - INTERVAL 52 HOUR - INTERVAL 30 MINUTE, NOW() + INTERVAL 3 DAY, '2026-11-19'
    UNION ALL
    SELECT 'DEV-TEST-R3', 'TEST reg DOPO flat20 7A auto', 'IT', 2, 'Camper/Van', 6.5,
           'TESTR03', 3, '3', '7',  'Y',
           NOW() - INTERVAL 52 HOUR - INTERVAL 30 MINUTE, NOW() + INTERVAL 3 DAY, '2026-11-20'
    UNION ALL
    SELECT 'DEV-TEST-R4', 'TEST reg DOPO flat20 10A', 'IT', 2, 'Camper/Van', 6.5,
           'TESTR04', 4, '4', '10', 'N',
           NOW() - INTERVAL 52 HOUR - INTERVAL 30 MINUTE, NOW() + INTERVAL 3 DAY, '2026-11-20'
) t
WHERE DATABASE() LIKE '%\_dev';

-- Prenotazioni, all arriving today so they show in prenotati_interfaccia.php's
-- default view (it lists today's arrivals only). Same column order, no key.
INSERT INTO prenotazioni
    (`Registration Code`, `Name`, `Nationality`, `Quanti`, `Category`, `Lunghezza`,
     `Plate`, `Piazzola`, `Corrente`, `Has Car`,
     `Arrival DateTime`, `Departure DateTime`, `Timestamp`)
SELECT * FROM (
    SELECT 'DEV-TEST-P1' AS c1, 'TEST pren PRIMA 7A auto' AS c2, 'IT' AS c3, 2 AS c4,
           'Camper/Van' AS c5, 6.5 AS c6, 'TESTP01' AS c7, 5 AS c8, '7' AS c9, 'Y' AS c10,
           CURDATE() + INTERVAL 18 HOUR AS c11,
           CURDATE() + INTERVAL 3 DAY + INTERVAL 10 HOUR AS c12, '2026-11-15' AS c13
    UNION ALL
    SELECT 'DEV-TEST-P2', 'TEST pren PRIMA 10A', 'IT', 2, 'Camper/Van', 6.5,
           'TESTP02', 6, '10', 'N',
           CURDATE() + INTERVAL 18 HOUR, CURDATE() + INTERVAL 3 DAY + INTERVAL 10 HOUR, '2026-11-19'
    UNION ALL
    SELECT 'DEV-TEST-P3', 'TEST pren DOPO 7A auto', 'IT', 2, 'Camper/Van', 6.5,
           'TESTP03', 7, '7',  'Y',
           CURDATE() + INTERVAL 18 HOUR, CURDATE() + INTERVAL 3 DAY + INTERVAL 10 HOUR, '2026-11-20'
    UNION ALL
    SELECT 'DEV-TEST-P4', 'TEST pren DOPO 10A', 'IT', 2, 'Camper/Van', 6.5,
           'TESTP04', 8, '10', 'N',
           CURDATE() + INTERVAL 18 HOUR, CURDATE() + INTERVAL 3 DAY + INTERVAL 10 HOUR, '2026-11-21'
) t
WHERE DATABASE() LIKE '%\_dev';

SELECT `Name`, `Timestamp`, `Corrente`, `Has Car`, `Arrival DateTime`
FROM registrati ORDER BY id_registrato;
SELECT `Name`, `Timestamp`, `Corrente`, `Has Car`, `Arrival DateTime`
FROM prenotazioni ORDER BY id_prenotazione;
