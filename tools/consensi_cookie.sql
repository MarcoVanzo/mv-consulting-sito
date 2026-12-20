-- Registro dei consensi cookie (uno per titolare). MySQL 5.7+ / MariaDB 10.3+.
-- Nessun dato riconducibile alla persona: niente IP, niente user-agent.
-- Registro che si scrive e non si modifica: niente updated_at/deleted_at. Orari in UTC
-- (nelle query a mano usare UTC_TIMESTAMP(), non NOW()).
CREATE TABLE IF NOT EXISTS consensi_cookie (
    n               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    id_casuale      CHAR(32) CHARACTER SET ascii NOT NULL COMMENT 'stesso identificativo del cookie tecnico «consenso»',
    ts              DATETIME     NOT NULL COMMENT 'UTC, dal server',
    sito            VARCHAR(80)  NOT NULL,
    versione_config VARCHAR(40)  NOT NULL,
    versione_informativa VARCHAR(40) NOT NULL,
    statistiche     TINYINT(1)   NOT NULL,
    marketing       TINYINT(1)   NOT NULL,
    azione          ENUM('accetta','rifiuta','chiudi','personalizza','revoca') NOT NULL,
    KEY idx_id (id_casuale),
    KEY idx_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Prova del consenso cookie; conservazione 24 mesi, pulizia automatica dall endpoint';
