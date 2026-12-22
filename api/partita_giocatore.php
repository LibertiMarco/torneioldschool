<?php
require_once __DIR__ . "/../includi/tournament_completion.php";
require_once __DIR__ . '/../includi/db.php';
require_once __DIR__ . '/../includi/security.php';
require_once __DIR__ . '/../includi/user_features.php';
require_once __DIR__ . '/../includi/push_notifications.php';
require_once __DIR__ . '/../includi/partite_schema.php';
require_once __DIR__ . '/../includi/diffidati.php';
require_once __DIR__ . '/../includi/torneo_phase_rules.php';
require_once __DIR__ . '/crud/partita.php';
require_once __DIR__ . '/../includi/all_in_one_semifinals.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function partita_giocatore_json_error(string $message, int $status = 400): void {
    http_response_code($status);
    echo json_encode(["error" => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function partita_giocatore_diffidato(mysqli $conn, int $giocatoreId, int $squadraId, int $partitaId): bool {
    $stmt = $conn->prepare("SELECT torneo FROM partite WHERE id = ?");
    if (!$stmt) return false;
    $stmt->bind_param('i', $partitaId);
    if (!$stmt->execute()) { $stmt->close(); return false; }
    $partita = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$partita) return false;
    return count(diffidati_fetch($conn, (string)$partita['torneo'], $giocatoreId, $squadraId)) > 0;
}

if (!isset($_SESSION['user_id'])) {
    partita_giocatore_json_error('Non autenticato', 401);
}

if (!user_has_admin_access((string)($_SESSION['ruolo'] ?? ''))) {
    partita_giocatore_json_error('Accesso negato', 403);
}

$azione = $_GET['azione'] ?? $_POST['azione'] ?? '';
$writeActions = ['add', 'edit', 'delete', 'save_bulk'];
if (in_array($azione, $writeActions, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        partita_giocatore_json_error('Metodo non consentito', 405);
    }
    if (!tos_request_is_same_origin()) {
        partita_giocatore_json_error('Richiesta non autorizzata', 400);
    }
}

/* ==========================================================
   ASSICURA COLONNA AUTOGOL
========================================================== */
function ensure_autogol_column(mysqli $conn): void {
    $col = $conn->query("SHOW COLUMNS FROM partita_giocatore LIKE 'autogol'");
    if ($col && $col->num_rows === 0) {
        $conn->query("ALTER TABLE partita_giocatore ADD COLUMN autogol INT UNSIGNED NOT NULL DEFAULT 0 AFTER goal");
    }
}
ensure_autogol_column($conn);
ensure_partita_giocatore_team_schema($conn);
if (!function_exists('partita_giocatore_resolved_team_expr')) {
    partita_giocatore_json_error("Helper squadra partita non disponibile", 500);
}

/* ==========================================================
   LISTA STATISTICHE DELLA PARTITA
========================================================== */
if ($azione === 'list') {

    if (empty($_GET['partita_id'])) { echo json_encode([]); exit; }

    $partita_id = (int)$_GET['partita_id'];
    $teamIdExpr = partita_giocatore_team_id_expr($conn, 'pg.squadra_id');
    $resolvedTeamExpr = partita_giocatore_resolved_team_expr('pg.giocatore_id', $teamIdExpr, 'p.torneo', 'p.squadra_casa', 'p.squadra_ospite');

    $sql = "SELECT 
                pg.id,
                pg.partita_id,
                pg.giocatore_id,
                {$resolvedTeamExpr} AS squadra_id,
                g.nome,
                g.cognome,
                s.nome AS squadra,
                sg.ruolo,
                COALESCE(sg.is_captain, 0) AS is_captain,
                pg.goal,
                pg.autogol,
                pg.assist,
                pg.cartellino_giallo,
                pg.cartellino_rosso,
                pg.voto
            FROM partita_giocatore pg
            JOIN giocatori g ON g.id = pg.giocatore_id
            JOIN partite p ON p.id = pg.partita_id
            LEFT JOIN squadre s ON s.id = {$resolvedTeamExpr}
            LEFT JOIN squadre_giocatori sg ON sg.squadra_id = s.id AND sg.giocatore_id = g.id
            WHERE pg.partita_id = ?
            ORDER BY g.cognome, g.nome";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(["error" => "Errore query statistiche partita"]);
        exit;
    }
    $stmt->bind_param("i", $partita_id);
    $stmt->execute();

    $res = $stmt->get_result();
    $out = [];

    while ($row = $res->fetch_assoc()) { $out[] = $row; }

    echo json_encode($out);
    exit;
}

function aggiornaGiocatoreGlobale(mysqli $conn, int $giocatoreId): void {
    torneo_stats_rebuild_player_global_aggregate($conn, $giocatoreId);
}

function aggiornaGiocatoreSquadra(mysqli $conn, int $giocatoreId, int $squadraId): void {
    torneo_stats_rebuild_player_team_aggregate($conn, $giocatoreId, $squadraId);
}

function squadrePerPartitaGiocatore(mysqli $conn, int $partitaId, int $giocatoreId): array {
    $q = $conn->prepare("SELECT p.torneo, p.squadra_casa, p.squadra_ospite FROM partite p WHERE p.id=?");
    $q->bind_param("i", $partitaId);
    $q->execute();
    $p = $q->get_result()->fetch_assoc();
    if (!$p) return [];

    $sq = $conn->prepare("SELECT sg.squadra_id FROM squadre_giocatori sg JOIN squadre s ON s.id = sg.squadra_id WHERE sg.giocatore_id=? AND s.torneo=? AND s.nome IN (?, ?)");
    $sq->bind_param("isss", $giocatoreId, $p['torneo'], $p['squadra_casa'], $p['squadra_ospite']);
    $sq->execute();
    $res = $sq->get_result();
    $ids = [];
    while ($row = $res->fetch_assoc()) {
        $ids[] = (int)($row['squadra_id'] ?? 0);
    }
    return array_values(array_unique(array_filter($ids)));
}

function ricalcolaStatistiche(mysqli $conn, int $partitaId, int $giocatoreId): void {
    aggiornaGiocatoreGlobale($conn, $giocatoreId);
    foreach (squadrePerPartitaGiocatore($conn, $partitaId, $giocatoreId) as $squadraId) {
      aggiornaGiocatoreSquadra($conn, $giocatoreId, $squadraId);
    }
}

function resolveSquadraIdForPartitaGiocatore(mysqli $conn, int $partitaId, int $giocatoreId, int $requestedSquadraId = 0): ?int {
    $sql = "
        SELECT s.id
        FROM partite p
        JOIN squadre s
          ON s.torneo = p.torneo
         AND s.nome IN (p.squadra_casa, p.squadra_ospite)
        JOIN squadre_giocatori sg
          ON sg.squadra_id = s.id
         AND sg.giocatore_id = ?
        WHERE p.id = ?
    ";
    $types = "ii";
    $params = [$giocatoreId, $partitaId];

    if ($requestedSquadraId > 0) {
        $sql .= " AND s.id = ?";
        $types .= "i";
        $params[] = $requestedSquadraId;
    }

    $sql .= " ORDER BY CASE WHEN s.nome = p.squadra_casa THEN 0 ELSE 1 END, s.id ASC";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) {
        $stmt->close();
        return null;
    }

    $ids = [];
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $ids[] = (int)($row['id'] ?? 0);
    }
    $stmt->close();
    $ids = array_values(array_unique(array_filter($ids)));

    if ($requestedSquadraId > 0) {
        return $ids[0] ?? null;
    }

    return count($ids) === 1 ? $ids[0] : null;
}

/**
 * Aggiorna automaticamente i gol della partita sommando quelli inseriti nelle statistiche.
 * Somma i goal per squadra (casa/ospite) e li scrive su partite.gol_casa / partite.gol_ospite.
 */
function aggiornaGolPartita(mysqli $conn, int $partitaId, bool $markAsPlayed = false): ?array {
    $partInfo = $conn->prepare("SELECT torneo, fase, squadra_casa, squadra_ospite, giocata AS old_giocata, gol_casa AS old_gol_casa, gol_ospite AS old_gol_ospite FROM partite WHERE id=?");
    $partInfo->bind_param("i", $partitaId);
    $partInfo->execute();
    $p = $partInfo->get_result()->fetch_assoc();
    if (!$p) return null;

    // Somma i gol per squadra aggregando per nome squadra (evita duplicazioni per giocatori trasferiti)
    // e aggiunge gli autogol alla squadra avversaria
    $teamIdExpr = partita_giocatore_team_id_expr($conn, 'pg.squadra_id');
    $resolvedTeamExpr = partita_giocatore_resolved_team_expr('pg.giocatore_id', $teamIdExpr, 'pp.torneo', 'pp.squadra_casa', 'pp.squadra_ospite');
    $sumSql = $conn->prepare("
        SELECT 
          SUM(CASE WHEN agg.squadra = p.squadra_casa THEN agg.gol ELSE 0 END) AS gol_casa,
          SUM(CASE WHEN agg.squadra = p.squadra_ospite THEN agg.gol ELSE 0 END) AS gol_osp,
          SUM(CASE WHEN agg.squadra = p.squadra_casa THEN agg.autogol ELSE 0 END) AS autogol_casa,
          SUM(CASE WHEN agg.squadra = p.squadra_ospite THEN agg.autogol ELSE 0 END) AS autogol_osp
        FROM partite p
        LEFT JOIN (
          SELECT pg.partita_id, s.nome AS squadra, SUM(pg.goal) AS gol, SUM(pg.autogol) AS autogol
          FROM partita_giocatore pg
          JOIN partite pp ON pp.id = pg.partita_id
          JOIN squadre s ON s.id = {$resolvedTeamExpr}
          WHERE pg.partita_id = ?
            AND s.torneo = pp.torneo
            AND s.nome IN (pp.squadra_casa, pp.squadra_ospite)
          GROUP BY pg.partita_id, s.nome
        ) AS agg ON agg.partita_id = p.id
        WHERE p.id = ?
    ");
    $sumSql->bind_param("ii", $partitaId, $partitaId);
    $sumSql->execute();
    $res = $sumSql->get_result()->fetch_assoc() ?: [];

    $golCasa = (int)($res['gol_casa'] ?? 0) + (int)($res['autogol_osp'] ?? 0);
    $golOsp = (int)($res['gol_osp'] ?? 0) + (int)($res['autogol_casa'] ?? 0);

    $upd = $conn->prepare("UPDATE partite SET gol_casa = ?, gol_ospite = ? WHERE id = ?");
    $upd->bind_param("iii", $golCasa, $golOsp, $partitaId);
    $upd->execute();
    $upd->close();

    if ($markAsPlayed) {
        $setPlayed = $conn->prepare("UPDATE partite SET giocata = 1 WHERE id = ?");
        if ($setPlayed) {
            $setPlayed->bind_param("i", $partitaId);
            $setPlayed->execute();
            $setPlayed->close();
        }
    }

    return [
        'partita_id' => $partitaId,
        'torneo' => $p['torneo'],
        'fase' => $p['fase'] ?? 'REGULAR',
        'squadra_casa' => $p['squadra_casa'],
        'squadra_ospite' => $p['squadra_ospite'],
        'gol_casa' => $golCasa,
        'gol_ospite' => $golOsp,
        'old_giocata' => (int)($p['old_giocata'] ?? 0),
        'old_gol_casa' => (int)($p['old_gol_casa'] ?? 0),
        'old_gol_ospite' => (int)($p['old_gol_ospite'] ?? 0)
    ];
}

function aggiornaClassificaDaInfo(mysqli $conn, ?array $info): void {
    if (!$info) return;
    // Usa la stessa connessione del salvataggio: durante la finalizzazione siamo
    // dentro una transazione e una seconda connessione non vedrebbe ancora
    // giocata=1, facendo saltare l'aggiornamento della classifica.
    $partitaModel = new Partita($conn);
    $vecchi = [
        'torneo' => $info['torneo'],
        'squadra_casa' => $info['squadra_casa'],
        'squadra_ospite' => $info['squadra_ospite'],
        'gol_casa' => $info['old_gol_casa'] ?? 0,
        'gol_ospite' => $info['old_gol_ospite'] ?? 0,
        'fase' => $info['fase'] ?? 'REGULAR',
        'era_giocata' => (int)($info['old_giocata'] ?? 0) === 1
    ];
    $partitaModel->aggiornaClassifica(
        $info['torneo'],
        $info['squadra_casa'],
        $info['squadra_ospite'],
        $info['gol_casa'],
        $info['gol_ospite'],
        $vecchi,
        $info['fase'] ?? 'REGULAR',
        $info['partita_id'] ?? null
    );
}

/* ==========================================================
   NOTIFICHE RISULTATO FINALE
========================================================== */
function ensure_notifiche_table(mysqli $conn): void {
    $conn->query("
        CREATE TABLE IF NOT EXISTS notifiche (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            utente_id INT UNSIGNED NOT NULL,
            tipo VARCHAR(50) NOT NULL DEFAULT 'generic',
            titolo VARCHAR(255) NOT NULL,
            testo TEXT NULL,
            link VARCHAR(255) DEFAULT NULL,
            letto TINYINT(1) NOT NULL DEFAULT 0,
            creato_il DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_notifiche_user (utente_id, letto, creato_il),
            CONSTRAINT fk_notifiche_user FOREIGN KEY (utente_id) REFERENCES utenti(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
}

function ensure_follow_table(mysqli $conn): void {
    $conn->query("
        CREATE TABLE IF NOT EXISTS seguiti (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            utente_id INT UNSIGNED NOT NULL,
            tipo ENUM('torneo','squadra') NOT NULL,
            torneo_slug VARCHAR(255) NOT NULL,
            squadra_nome VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_follow (utente_id, tipo, torneo_slug, squadra_nome),
            INDEX idx_follow_user (utente_id, tipo),
            INDEX idx_follow_torneo (torneo_slug, tipo),
            CONSTRAINT fk_follow_user FOREIGN KEY (utente_id) REFERENCES utenti(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
}

function ensure_partite_notifica_flag(mysqli $conn): void {
    $col = $conn->query("SHOW COLUMNS FROM partite LIKE 'notifica_esito_inviata'");
    if ($col && $col->num_rows === 0) {
        $conn->query("ALTER TABLE partite ADD COLUMN notifica_esito_inviata TINYINT(1) NOT NULL DEFAULT 0");
    }
}

function push_notifica_users(mysqli $conn, array $userIds, string $tipo, string $titolo, string $testo, string $link = ''): void {
    tos_push_store_notifications_for_users(
        $conn,
        $userIds,
        $tipo,
        $titolo,
        $testo,
        $link,
        ['tag' => 'match-' . preg_replace('/[^a-z0-9_-]/i', '-', $tipo)]
    );
}

function get_followers_torneo(mysqli $conn, string $torneo): array {
    ensure_follow_table($conn);
    $stmt = $conn->prepare("SELECT utente_id FROM seguiti WHERE tipo = 'torneo' AND torneo_slug = ?");
    if (!$stmt) return [];
    $stmt->bind_param('s', $torneo);
    $ids = [];
    if ($stmt->execute()) {
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $ids[] = (int)$row['utente_id'];
    }
    $stmt->close();
    return $ids;
}

function get_followers_squadre(mysqli $conn, string $torneo, array $squadre): array {
    if (empty($squadre)) return [];
    ensure_follow_table($conn);
    $place = implode(',', array_fill(0, count($squadre), '?'));
    $types = 's' . str_repeat('s', count($squadre));
    $sql = "
        SELECT utente_id FROM seguiti
        WHERE tipo = 'squadra' AND torneo_slug = ? AND squadra_nome IN ($place)
    ";
    $params = array_merge([$torneo], $squadre);
    $stmt = $conn->prepare($sql);
    if (!$stmt) return [];
    $stmt->bind_param($types, ...$params);
    $ids = [];
    if ($stmt->execute()) {
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $ids[] = (int)$row['utente_id'];
    }
    $stmt->close();
    return $ids;
}

function get_utenti_per_squadre(mysqli $conn, string $torneo, array $squadre): array {
  if (empty($squadre)) return [];
  $place = implode(',', array_fill(0, count($squadre), '?'));
  $types = str_repeat('s', count($squadre) + 1); // squadre + torneo
  $sql = "
      SELECT DISTINCT g.utente_id
      FROM squadre s
      JOIN squadre_giocatori sg ON sg.squadra_id = s.id
      JOIN giocatori g ON g.id = sg.giocatore_id
      WHERE s.torneo = ? AND s.nome IN ($place) AND g.utente_id IS NOT NULL
    ";
    $params = array_merge([$torneo], $squadre);
    $stmt = $conn->prepare($sql);
    if (!$stmt) return [];
    $stmt->bind_param($types, ...$params);
    $ids = [];
    if ($stmt->execute()) {
      $res = $stmt->get_result();
      while ($row = $res->fetch_assoc()) {
        $ids[] = (int)$row['utente_id'];
      }
    }
  $stmt->close();
  return array_values(array_unique($ids));
}

function inviaNotificaEsito(mysqli $conn, int $partitaId, ?array $info = null): void {
    // Corrections to an already finalized report must never send another result.
    if ($info !== null && (int)($info['old_giocata'] ?? 0) === 1) return;
    ensure_partite_notifica_flag($conn);

    $meta = $conn->prepare("SELECT torneo, fase, squadra_casa, squadra_ospite, gol_casa, gol_ospite, giocata, notifica_esito_inviata, data_partita, ora_partita FROM partite WHERE id=?");
    if (!$meta) return;
    $meta->bind_param('i', $partitaId);
    $meta->execute();
    $row = $meta->get_result()->fetch_assoc();
    $meta->close();
    if (!$row) return;

    $giocata = (int)($row['giocata'] ?? 0) === 1;
    $giaNotificata = (int)($row['notifica_esito_inviata'] ?? 0) === 1;
    if (!$giocata || $giaNotificata) return;

    $torneo = $info['torneo'] ?? $row['torneo'];
    $casa = $info['squadra_casa'] ?? $row['squadra_casa'];
    $osp = $info['squadra_ospite'] ?? $row['squadra_ospite'];
    $golCasa = $info['gol_casa'] ?? (int)($row['gol_casa'] ?? 0);
    $golOsp = $info['gol_ospite'] ?? (int)($row['gol_ospite'] ?? 0);
    $matchLabel = 'Risultato finale';
    $scoreLabel = $casa . ' ' . $golCasa . ' - ' . $golOsp . ' ' . $osp . "\nScopri i marcatori e la classifica.";
    $matchLink = '/tornei/partita_eventi.php?id=' . $partitaId . '&torneo=' . rawurlencode($torneo);

    $uids = array_unique(array_merge(
        get_utenti_per_squadre($conn, $torneo, [$casa, $osp]),
        get_followers_torneo($conn, $torneo),
        get_followers_squadre($conn, $torneo, [$casa, $osp])
    ));

    if (!empty($uids)) {
        push_notifica_users(
            $conn,
            $uids,
            'match_finale',
            $matchLabel,
            $scoreLabel,
            $matchLink
        );
    }

    $upd = $conn->prepare("UPDATE partite SET notifica_esito_inviata = 1 WHERE id = ?");
    if ($upd) {
        $upd->bind_param('i', $partitaId);
        $upd->execute();
        $upd->close();
    }
}

// assicura setup tabelle/colonne all'import del file
ensure_notifiche_table($conn);
ensure_follow_table($conn);
ensure_partite_notifica_flag($conn);

/* ==========================================================
   LISTA GIOCATORI DISPONIBILI PER LA PARTITA
   (solo squadre in campo E NON giÃ  inseriti)
========================================================== */
if ($azione === 'list_giocatori') {

    if (empty($_GET['partita_id'])) { echo json_encode([]); exit; }

    $partita_id = (int)$_GET['partita_id'];

    // Recupero info partita (torneo, squadre)
    $q = $conn->prepare("SELECT torneo, squadra_casa, squadra_ospite FROM partite WHERE id=?");
    if (!$q) { echo json_encode([]); exit; }
    $q->bind_param("i", $partita_id);
    $q->execute();
    $p = $q->get_result()->fetch_assoc();

    if (!$p) { echo json_encode([]); exit; }

    // Giocatori delle due squadre, esclusi quelli giÃ  inseriti per questa partita
    $sql = "SELECT DISTINCT g.id, g.nome, g.cognome, s.id AS squadra_id, s.nome AS squadra, sg.ruolo, COALESCE(sg.is_captain, 0) AS is_captain
            FROM squadre s
            JOIN squadre_giocatori sg ON sg.squadra_id = s.id
            JOIN giocatori g ON g.id = sg.giocatore_id
            WHERE s.torneo = ?
              AND s.nome IN (?, ?)
              AND NOT EXISTS (
                  SELECT 1 FROM partita_giocatore pg
                  WHERE pg.partita_id = ? AND pg.giocatore_id = g.id AND pg.squadra_id = s.id
              )
            ORDER BY g.cognome, g.nome";

    $stmt = $conn->prepare($sql);
    if (!$stmt) { echo json_encode([]); exit; }
    $stmt->bind_param("sssi", $p['torneo'], $p['squadra_casa'], $p['squadra_ospite'], $partita_id);
    $stmt->execute();

    $res = $stmt->get_result();
    $out = [];

    while ($row = $res->fetch_assoc()) { $out[] = $row; }

    echo json_encode($out);
    exit;
}

/* ==========================================================
   DISTINTA COMPLETA: rose e statistiche già salvate
========================================================== */
if ($azione === 'lineup') {
    if (empty($_GET['partita_id'])) { echo json_encode([]); exit; }

    $partitaId = (int)$_GET['partita_id'];
    $stmt = $conn->prepare("
        SELECT DISTINCT
            g.id AS giocatore_id,
            g.nome,
            g.cognome,
            s.id AS squadra_id,
            s.nome AS squadra,
            CASE WHEN s.nome = p.squadra_casa THEN 'casa' ELSE 'ospite' END AS lato,
            sg.ruolo,
            COALESCE(sg.is_captain, 0) AS is_captain,
            pg.id AS statistica_id,
            COALESCE(pg.presenza, 0) AS presenza,
            COALESCE(pg.goal, 0) AS goal,
            COALESCE(pg.autogol, 0) AS autogol,
            COALESCE(pg.assist, 0) AS assist,
            COALESCE(pg.cartellino_giallo, 0) AS cartellino_giallo,
            COALESCE(pg.cartellino_rosso, 0) AS cartellino_rosso,
            pg.voto
        FROM partite p
        JOIN squadre s
          ON s.torneo = p.torneo
         AND s.nome IN (p.squadra_casa, p.squadra_ospite)
        JOIN squadre_giocatori sg ON sg.squadra_id = s.id
        JOIN giocatori g ON g.id = sg.giocatore_id
        LEFT JOIN partita_giocatore pg
          ON pg.partita_id = p.id
         AND pg.giocatore_id = g.id
         AND pg.squadra_id = s.id
        WHERE p.id = ?
        ORDER BY lato, s.nome, g.cognome, g.nome
    ");
    if (!$stmt) { partita_giocatore_json_error('Errore caricamento distinta', 500); }
    $stmt->bind_param('i', $partitaId);
    $stmt->execute();
    $rows = $stmt->get_result();
    $out = [];
    while ($row = $rows->fetch_assoc()) {
        $row['diffidato'] = partita_giocatore_diffidato($conn, (int)$row['giocatore_id'], (int)$row['squadra_id'], $partitaId) ? 1 : 0;
        $out[] = $row;
    }
    $stmt->close();
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ==========================================================
   SALVATAGGIO COLLETTIVO DELLA DISTINTA
========================================================== */
if ($azione === 'save_bulk') {
    ensure_partite_phase_schema($conn);
    if (!partita_giocatore_has_squadra_column($conn)) {
        ensure_partita_giocatore_team_schema($conn);
    }

    $partitaId = (int)($_POST['partita_id'] ?? 0);
    $finalizza = (string)($_POST['finalizza'] ?? '0') === '1';
    $righe = json_decode((string)($_POST['stats'] ?? ''), true);
    if ($partitaId <= 0 || !is_array($righe)) {
        partita_giocatore_json_error('Dati distinta non validi');
    }

    $existingStmt = $conn->prepare('SELECT giocatore_id FROM partita_giocatore WHERE partita_id = ?');
    $existingStmt->bind_param('i', $partitaId);
    $existingStmt->execute();
    $coinvolti = [];
    $existingRows = $existingStmt->get_result();
    while ($row = $existingRows->fetch_assoc()) { $coinvolti[(int)$row['giocatore_id']] = true; }
    $existingStmt->close();

    $upsert = $conn->prepare("
        INSERT INTO partita_giocatore
            (partita_id, giocatore_id, squadra_id, presenza, goal, autogol, assist, cartellino_giallo, cartellino_rosso, voto)
        VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            squadra_id = VALUES(squadra_id), presenza = 1, goal = VALUES(goal),
            autogol = VALUES(autogol), assist = VALUES(assist),
            cartellino_giallo = VALUES(cartellino_giallo),
            cartellino_rosso = VALUES(cartellino_rosso), voto = VALUES(voto)
    ");
    $delete = $conn->prepare('DELETE FROM partita_giocatore WHERE partita_id = ? AND giocatore_id = ? AND squadra_id = ?');
    if (!$upsert || !$delete) { partita_giocatore_json_error('Errore preparazione salvataggio', 500); }

    $conn->begin_transaction();
    try {
        foreach ($righe as $riga) {
            $giocatoreId = (int)($riga['giocatore_id'] ?? 0);
            $squadraRichiesta = (int)($riga['squadra_id'] ?? 0);
            if ($giocatoreId <= 0) { throw new RuntimeException('Giocatore non valido'); }
            $coinvolti[$giocatoreId] = true;

            $squadraId = resolveSquadraIdForPartitaGiocatore($conn, $partitaId, $giocatoreId, $squadraRichiesta);
            if ($squadraId === null) { throw new RuntimeException('Squadra non valida per un giocatore'); }

            if (empty($riga['presenza'])) {
                $delete->bind_param('iii', $partitaId, $giocatoreId, $squadraId);
                if (!$delete->execute()) { throw new RuntimeException($delete->error); }
                continue;
            }

            $goal = max(0, (int)($riga['goal'] ?? 0));
            $autogol = max(0, (int)($riga['autogol'] ?? 0));
            $assist = max(0, (int)($riga['assist'] ?? 0));
            $giallo = !empty($riga['cartellino_giallo']) ? 1 : 0;
            $rosso = !empty($riga['cartellino_rosso']) ? 1 : 0;
            $voto = ($riga['voto'] ?? '') === '' || $riga['voto'] === null ? null : (float)$riga['voto'];
            if ($voto !== null && ($voto < 0 || $voto > 10)) { throw new RuntimeException('Voto non valido'); }

            $upsert->bind_param('iiiiiiiid', $partitaId, $giocatoreId, $squadraId, $goal, $autogol, $assist, $giallo, $rosso, $voto);
            if (!$upsert->execute()) { throw new RuntimeException($upsert->error); }
        }

        foreach (array_keys($coinvolti) as $giocatoreId) {
            ricalcolaStatistiche($conn, $partitaId, (int)$giocatoreId);
        }
        $infoClassifica = aggiornaGolPartita($conn, $partitaId, $finalizza);
        aggiornaClassificaDaInfo($conn, $infoClassifica);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Salvataggio distinta fallito: ' . $e->getMessage());
        partita_giocatore_json_error('Impossibile salvare la distinta', 500);
    } finally {
        $upsert->close();
        $delete->close();
    }

    $semifinaliMessage = all_in_one_after_result($conn, $partitaId);
    tournament_sync_after_match($conn, $partitaId);
    inviaNotificaEsito($conn, $partitaId, $infoClassifica ?? null);
    echo json_encode(['success' => true, 'message' => trim(($finalizza ? 'Partita finalizzata. ' : 'Distinta salvata. ') . $semifinaliMessage)]);
    exit;
}

/* ==========================================================
   AGGIUNTA STATISTICA
========================================================== */
if ($azione === 'add') {
    ensure_partite_phase_schema($conn);
    if (!partita_giocatore_has_squadra_column($conn)) {
        ensure_partita_giocatore_team_schema($conn);
    }

    $partita_id = (int)$_POST['partita_id'];
    $giocatore  = (int)$_POST['giocatore_id'];
    $squadraId  = (int)($_POST['squadra_id'] ?? 0);
    $ultimaStatistica = isset($_POST['ultima_statistica']) && (string)$_POST['ultima_statistica'] === '1';
    $goal       = (int)$_POST['goal'];
    $assist     = (int)$_POST['assist'];
    $autogol    = (int)($_POST['autogol'] ?? 0);
    $giallo     = (int)$_POST['cartellino_giallo'];
    $rosso      = (int)$_POST['cartellino_rosso'];
    $voto       = $_POST['voto'] === "" ? null : (float)$_POST['voto'];
    $squadraId = resolveSquadraIdForPartitaGiocatore($conn, $partita_id, $giocatore, $squadraId);

    if ($squadraId === null) {
        echo json_encode(["error" => "invalid_team"]);
        exit;
    }

    /* ðŸ”¥ CONTROLLO DUPLICATO */
    $check = $conn->prepare("SELECT id FROM partita_giocatore WHERE partita_id = ? AND giocatore_id = ? AND squadra_id = ?");
    $check->bind_param("iii", $partita_id, $giocatore, $squadraId);
    $check->execute();
    $exists = $check->get_result()->fetch_assoc();

    if ($exists) {
        echo json_encode(["error" => "exists"]);
        exit;
    }

    /* âž• INSERIMENTO */
    if (partita_giocatore_has_squadra_column($conn, true)) {
        $sql = "INSERT INTO partita_giocatore
                (partita_id, giocatore_id, squadra_id, presenza, goal, autogol, assist, cartellino_giallo, cartellino_rosso, voto)
                VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            http_response_code(500);
            echo json_encode(["error" => "insert_failed"]);
            exit;
        }
        $stmt->bind_param("iiiiiiiid", $partita_id, $giocatore, $squadraId, $goal, $autogol, $assist, $giallo, $rosso, $voto);
    } else {
        $sql = "INSERT INTO partita_giocatore
                (partita_id, giocatore_id, presenza, goal, autogol, assist, cartellino_giallo, cartellino_rosso, voto)
                VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            http_response_code(500);
            echo json_encode(["error" => "insert_failed"]);
            exit;
        }
        $stmt->bind_param("iiiiiid", $partita_id, $giocatore, $goal, $autogol, $assist, $giallo, $rosso, $voto);
    }
    $stmt->execute();

    ricalcolaStatistiche($conn, $partita_id, $giocatore);
    $infoClassifica = aggiornaGolPartita($conn, $partita_id, $ultimaStatistica);
    aggiornaClassificaDaInfo($conn, $infoClassifica);
    all_in_one_after_result($conn, $partita_id);
    tournament_sync_after_match($conn, $partita_id);
    inviaNotificaEsito($conn, $partita_id, $infoClassifica);

    echo json_encode(["success" => true, "message" => "Statistica aggiunta"]);
    exit;
}

/* ==========================================================
   MODIFICA
========================================================== */
if ($azione === 'edit') {
    ensure_partite_phase_schema($conn);

    $id     = (int)$_POST['id'];
    $goal   = (int)$_POST['goal'];
    $assist = (int)$_POST['assist'];
    $autogol = (int)($_POST['autogol'] ?? 0);
    $giallo = (int)$_POST['cartellino_giallo'];
    $rosso  = (int)$_POST['cartellino_rosso'];
    $voto   = $_POST['voto'] === "" ? null : (float)$_POST['voto'];

    if ($voto === null) {
        $sql = "UPDATE partita_giocatore 
                SET goal=?, autogol=?, assist=?, cartellino_giallo=?, cartellino_rosso=?, voto=NULL
                WHERE id=?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("iiiiii", $goal, $autogol, $assist, $giallo, $rosso, $id);
    } else {
        $sql = "UPDATE partita_giocatore 
                SET goal=?, autogol=?, assist=?, cartellino_giallo=?, cartellino_rosso=?, voto=?
                WHERE id=?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("iiiiidi", $goal, $autogol, $assist, $giallo, $rosso, $voto, $id);
    }

    $stmt->execute();

    $partita_id_q = $conn->prepare("SELECT partita_id, giocatore_id FROM partita_giocatore WHERE id=?");
    $partita_id_q->bind_param("i", $id);
    $partita_id_q->execute();
    $rPrev = $partita_id_q->get_result()->fetch_assoc();

    echo json_encode(["success" => true, "message" => "Statistica aggiornata"]);

    if ($rPrev) {
      ricalcolaStatistiche($conn, (int)$rPrev['partita_id'], (int)$rPrev['giocatore_id']);
      $infoClassifica = aggiornaGolPartita($conn, (int)$rPrev['partita_id']);
      aggiornaClassificaDaInfo($conn, $infoClassifica);
      all_in_one_after_result($conn, (int)$rPrev['partita_id']);
      tournament_sync_after_match($conn, (int)$rPrev['partita_id']);
      inviaNotificaEsito($conn, (int)$rPrev['partita_id'], $infoClassifica);
    }
    exit;
}

/* ==========================================================
   ELIMINA
========================================================== */
if ($azione === 'delete') {
    ensure_partite_phase_schema($conn);
    $id = (int)($_POST['id'] ?? 0);
    $requestedPartitaId = (int)($_POST['partita_id'] ?? 0);
    if ($id <= 0) partita_giocatore_json_error('Statistica non valida');

    $conn->begin_transaction();
    try {
        $query = $conn->prepare("SELECT partita_id, giocatore_id, squadra_id FROM partita_giocatore WHERE id=? FOR UPDATE");
        $query->bind_param('i', $id);
        $query->execute();
        $previous = $query->get_result()->fetch_assoc();
        $query->close();
        if (!$previous || ($requestedPartitaId > 0 && $requestedPartitaId !== (int)$previous['partita_id'])) {
            $conn->rollback();
            partita_giocatore_json_error('Statistica non trovata in questa partita', 404);
        }
        $stmt = $conn->prepare("DELETE FROM partita_giocatore WHERE id=? AND partita_id=?");
        $partitaId = (int)$previous['partita_id'];
        $giocatoreId = (int)$previous['giocatore_id'];
        $stmt->bind_param('ii', $id, $partitaId);
        if (!$stmt->execute()) throw new RuntimeException('Eliminazione non riuscita');
        $stmt->close();
        ricalcolaStatistiche($conn, $partitaId, $giocatoreId);
        // Ricalcola anche la squadra storica se il giocatore è stato disassociato.
        if ((int)$previous['squadra_id'] > 0) {
            aggiornaGiocatoreSquadra($conn, $giocatoreId, (int)$previous['squadra_id']);
        }
        $infoClassifica = aggiornaGolPartita($conn, $partitaId);
        aggiornaClassificaDaInfo($conn, $infoClassifica);
        all_in_one_after_result($conn, $partitaId);
        tournament_sync_after_match($conn, $partitaId);
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        partita_giocatore_json_error('Impossibile eliminare le statistiche della partita', 500);
    }
    echo json_encode(["success" => true, "message" => "Statistiche eliminate da questa partita"]);
    exit;
}

/* ========================================================== */
echo json_encode(["error" => "Azione non valida"]);


