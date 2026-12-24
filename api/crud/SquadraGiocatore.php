<?php
require_once __DIR__ . '/../../includi/torneo_phase_rules.php';

class SquadraGiocatore {
    private $conn;
    private $table = "squadre_giocatori";

    public function __construct(?mysqli $connection = null) {
        if ($connection) { $this->conn = $connection; return; }
        require __DIR__ . '/../../includi/db.php';
        $this->conn = $conn;
    }

    // Import: insert only, without resetting statistics or any existing captain.
    public function aggiungiDaImport(int $giocatoreId, int $squadraId, bool $portiere, bool $capitano): bool {
        $stmt = $this->conn->prepare('INSERT INTO squadre_giocatori (giocatore_id, squadra_id, ruolo, is_captain) VALUES (?, ?, ?, ?)');
        $ruolo = $portiere ? 'Portiere' : '';
        $captain = $capitano ? 1 : 0;
        $stmt->bind_param('iisi', $giocatoreId, $squadraId, $ruolo, $captain);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    public function assegna($giocatoreId, $squadraId, $foto = null, array $stats = [], $forzaRimozioneFoto = false, $isCaptain = false) {
        $defaults = [
            'ruolo' => null,
            'presenze' => 0,
            'reti' => 0,
            'assist' => 0,
            'gialli' => 0,
            'rossi' => 0,
            'media_voti' => null,
        ];
        $stats = array_merge($defaults, $stats);
        $media = $stats['media_voti'];
        $media = ($media === '' || $media === null) ? null : (float)$media;
        $fotoUpdateSql = $forzaRimozioneFoto ? "foto = NULL" : "foto = IFNULL(VALUES(foto), foto)";
        if ($forzaRimozioneFoto) {
            $foto = null;
        }
        if ($isCaptain) {
            $reset = $this->conn->prepare("UPDATE {$this->table} SET is_captain = 0 WHERE squadra_id = ?");
            $reset->bind_param("i", $squadraId);
            $reset->execute();
            $reset->close();
        }

        $sql = "
            INSERT INTO {$this->table}
                (squadra_id, giocatore_id, foto, ruolo, presenze, reti, assist, gialli, rossi, media_voti, is_captain)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                {$fotoUpdateSql},
                ruolo = VALUES(ruolo),
                presenze = VALUES(presenze),
                reti = VALUES(reti),
                assist = VALUES(assist),
                gialli = VALUES(gialli),
                rossi = VALUES(rossi),
                media_voti = VALUES(media_voti),
                is_captain = VALUES(is_captain)
        ";

        $stmt = $this->conn->prepare($sql);
        $foto = $foto !== '' ? $foto : null;
        $ruolo = $stats['ruolo'] ?? null;
        $nightTeam = torneo_stats_is_night_expr('torneo');
        $nightStmt = $this->conn->prepare("SELECT $nightTeam AS night FROM squadre WHERE id = ?");
        $nightStmt->bind_param('i', $squadraId);
        $nightStmt->execute();
        $isNight = (bool)($nightStmt->get_result()->fetch_assoc()['night'] ?? false);
        $nightStmt->close();
        $presenze = $isNight ? 1 : (int)$stats['presenze'];
        $reti = (int)$stats['reti'];
        $assist = (int)$stats['assist'];
        $gialli = (int)$stats['gialli'];
        $rossi = (int)$stats['rossi'];
        $mediaVal = $media;
        $isCaptainVal = $isCaptain ? 1 : 0;
        $stmt->bind_param(
            "iissiiiiidi",
            $squadraId,
            $giocatoreId,
            $foto,
            $ruolo,
            $presenze,
            $reti,
            $assist,
            $gialli,
            $rossi,
            $mediaVal,
            $isCaptainVal
        );
        $result = $stmt->execute();
        $stmt->close();
        $this->aggiornaTotaliGiocatore($giocatoreId);
        return $result;
    }

    public function dissocia($giocatoreId, $squadraId) {
        $foto = null;
        $stmt = $this->conn->prepare("SELECT foto FROM {$this->table} WHERE giocatore_id = ? AND squadra_id = ? LIMIT 1");
        $stmt->bind_param("ii", $giocatoreId, $squadraId);
        $stmt->execute();
        $stmt->bind_result($fotoDb);
        if ($stmt->fetch()) {
            $foto = $fotoDb;
        }
        $stmt->close();

        $deleteStmt = $this->conn->prepare("DELETE FROM {$this->table} WHERE giocatore_id = ? AND squadra_id = ?");
        $deleteStmt->bind_param("ii", $giocatoreId, $squadraId);
        $result = $deleteStmt->execute();
        $deleteStmt->close();

        if ($result && $foto) {
            $this->cancellaFotoAssociazione($foto);
        }

        $this->aggiornaTotaliGiocatore($giocatoreId);
        return $result;
    }

    public function getSquadrePerGiocatore($giocatoreId) {
        $sql = "
            SELECT s.id, s.nome, s.torneo, sg.foto, sg.ruolo
            FROM {$this->table} sg
            JOIN squadre s ON s.id = sg.squadra_id
            WHERE sg.giocatore_id = ?
            ORDER BY s.torneo, s.nome
        ";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("i", $giocatoreId);
        $stmt->execute();
        return $stmt->get_result();
    }

    public function getGiocatoriPerSquadraId($squadraId) {
        $sql = "
            SELECT g.*, s.nome AS squadra_nome, s.torneo,
                   COALESCE(sg.foto, g.foto) AS foto_squadra,
                   sg.ruolo AS ruolo_squadra,
                   sg.presenze AS presenze_squadra,
                   sg.reti AS reti_squadra,
                   sg.assist AS assist_squadra,
                   sg.gialli AS gialli_squadra,
                   sg.rossi AS rossi_squadra,
                   sg.media_voti AS media_squadra,
                   sg.is_captain
            FROM {$this->table} sg
            JOIN giocatori g ON g.id = sg.giocatore_id
            JOIN squadre s ON s.id = sg.squadra_id
            WHERE s.id = ?
            ORDER BY g.cognome, g.nome
        ";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("i", $squadraId);
        $stmt->execute();
        return $stmt->get_result();
    }


    /** Only outfield roles in both teams conflict within the same tournament. */
    public function squadreInConflitto($giocatoreId, $squadraId, $ruolo): array {
        if (strcasecmp(trim((string)$ruolo), 'Portiere') === 0) return [];
        $stmt = $this->conn->prepare("
            SELECT DISTINCT s.nome
            FROM squadre_giocatori sg
            JOIN squadre s ON s.id = sg.squadra_id
            JOIN squadre destinazione ON destinazione.id = ?
                AND destinazione.torneo = s.torneo
            WHERE sg.giocatore_id = ? AND s.id <> destinazione.id
              AND LOWER(TRIM(COALESCE(sg.ruolo, ''))) <> 'portiere'
            ORDER BY s.nome
        ");
        $stmt->bind_param('ii', $squadraId, $giocatoreId);
        $stmt->execute();
        $names = [];
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) $names[] = $row['nome'];
        $stmt->close();
        return $names;
    }

    public function esisteAssociazione($giocatoreId, $squadraId) {
        $stmt = $this->conn->prepare("SELECT 1 FROM {$this->table} WHERE giocatore_id = ? AND squadra_id = ? LIMIT 1");
        $stmt->bind_param("ii", $giocatoreId, $squadraId);
        $stmt->execute();
        $stmt->store_result();
        $exists = $stmt->num_rows > 0;
        $stmt->close();
        return $exists;
    }

    public function getAssociazione($giocatoreId, $squadraId) {
        $stmt = $this->conn->prepare("SELECT * FROM {$this->table} WHERE giocatore_id = ? AND squadra_id = ? LIMIT 1");
        $stmt->bind_param("ii", $giocatoreId, $squadraId);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $result;
    }

    public function aggiornaTotaliGiocatore($giocatoreId) {
        $goalExtraGlobal = giocatore_goal_extra_fetch_global_total($this->conn, (int)$giocatoreId);
        $nightTeam = torneo_stats_is_night_expr('s.torneo');
        $globalMediaTournamentCondition = torneo_stats_global_media_tournament_condition($this->conn, 's.torneo');
        $sql = "
            UPDATE giocatori g
            LEFT JOIN (
                SELECT 
                    sg.giocatore_id,
                    SUM(CASE WHEN NOT $nightTeam THEN sg.presenze ELSE 0 END) + COUNT(DISTINCT CASE WHEN $nightTeam THEN s.torneo END) AS sum_presenze,
                    SUM(sg.reti) AS sum_reti,
                    SUM(sg.assist) AS sum_assist,
                    SUM(sg.gialli) AS sum_gialli,
                    SUM(sg.rossi) AS sum_rossi,
                    SUM(CASE WHEN sg.media_voti IS NOT NULL AND $globalMediaTournamentCondition THEN sg.media_voti ELSE 0 END) AS somma_media,
                    SUM(CASE WHEN sg.media_voti IS NOT NULL AND $globalMediaTournamentCondition THEN 1 ELSE 0 END) AS count_media
                FROM {$this->table} sg
                JOIN squadre s ON s.id = sg.squadra_id
                WHERE sg.giocatore_id = ?
            ) agg ON agg.giocatore_id = g.id
            SET 
                g.presenze = COALESCE(agg.sum_presenze, 0),
                g.reti = COALESCE(agg.sum_reti, 0) + ?,
                g.assist = COALESCE(agg.sum_assist, 0),
                g.gialli = COALESCE(agg.sum_gialli, 0),
                g.rossi = COALESCE(agg.sum_rossi, 0),
                g.media_voti = CASE 
                    WHEN agg.count_media IS NOT NULL AND agg.count_media > 0 
                        THEN ROUND(agg.somma_media / agg.count_media, 2)
                    ELSE NULL
                END
            WHERE g.id = ?
        ";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("iii", $giocatoreId, $goalExtraGlobal, $giocatoreId);
        $stmt->execute();
        $stmt->close();
    }

    private function cancellaFotoAssociazione($fotoPath) {
        if (!$fotoPath) {
            return;
        }
        $fotoPath = str_replace('\\', '/', $fotoPath);
        $defaultFoto = '/img/giocatori/unknown.jpg';
        if ($fotoPath === $defaultFoto) {
            return;
        }
        if (strpos($fotoPath, '/img/giocatori/') !== 0) {
            return;
        }

        $uploadsDir = realpath(__DIR__ . '/../../img/giocatori');
        if (!$uploadsDir) {
            return;
        }

        $filename = basename($fotoPath);
        $absolutePath = $uploadsDir . DIRECTORY_SEPARATOR . $filename;

        if (is_file($absolutePath)) {
            @unlink($absolutePath);
        }
    }
}
