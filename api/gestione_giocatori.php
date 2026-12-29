<?php
require_once __DIR__ . '/../includi/tournament_admin_visibility.php';
require_once __DIR__ . '/../includi/admin_guard.php';
require_once __DIR__ . '/../includi/db.php';
require_once __DIR__ . '/../includi/api_cache.php';
require_once __DIR__ . '/../includi/giocatore_goal_extra.php';

require_once __DIR__ . '/crud/giocatore.php';
require_once __DIR__ . '/crud/Squadra.php';
require_once __DIR__ . '/crud/SquadraGiocatore.php';
require_once __DIR__ . '/crud/torneo.php';
require_once __DIR__ . '/../includi/image_optimizer.php';
require_once __DIR__ . '/../includi/import_giocatori_panel.php';
require_once __DIR__ . '/../includi/sostituzione_giocatore.php';
$giocatore = new Giocatore();
$squadraModel = new Squadra();
$pivot = new SquadraGiocatore();
$torneoModel = new torneo();
$adminCsrf = csrf_get_token('admin_giocatori');
$csrfWarning = false;

ensure_giocatore_goal_extra_schema($conn);

function invalidateGoalExtraTeamCache(mysqli $conn, int $squadraId): void {
    if ($squadraId <= 0 || !function_exists('tos_api_cache_build_key') || !function_exists('tos_api_cache_delete')) {
        return;
    }

    $stmt = $conn->prepare("SELECT torneo, nome FROM squadre WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return;
    }

    $stmt->bind_param('i', $squadraId);
    if (!$stmt->execute()) {
        $stmt->close();
        return;
    }

    $team = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$team) {
        return;
    }

    $cacheKey = tos_api_cache_build_key('get_rosa', [
        'torneo' => (string)($team['torneo'] ?? ''),
        'squadra' => (string)($team['nome'] ?? ''),
    ]);
    tos_api_cache_delete($cacheKey);
}

// Se il POST supera i limiti di upload/post di PHP, $_POST e $_FILES arrivano vuoti
// e il controllo CSRF fallirebbe: intercettiamo la condizione e mostriamo un messaggio chiaro.
function tos_bytes_from_shorthand(string $val): int {
    $val = trim($val);
    if ($val === '') return 0;
    $last = strtolower($val[strlen($val) - 1]);
    $num = (float)$val;
    switch ($last) {
        case 'g': return (int)($num * 1024 * 1024 * 1024);
        case 'm': return (int)($num * 1024 * 1024);
        case 'k': return (int)($num * 1024);
        default:  return (int)$num;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && !empty($_SERVER['CONTENT_LENGTH'])) {
    $contentLength = (int)$_SERVER['CONTENT_LENGTH'];
    $postMax = tos_bytes_from_shorthand((string)ini_get('post_max_size'));
    $uploadMax = tos_bytes_from_shorthand((string)ini_get('upload_max_filesize'));
    $hardLimit = min(array_filter([$postMax, $uploadMax, $contentLength], fn($v) => $v > 0));
    http_response_code(413);
    $human = $hardLimit > 0 ? round($hardLimit / (1024 * 1024), 1) . ' MB' : 'dimensione limite';
    exit("Caricamento troppo grande. Riduci la dimensione del file (max circa {$human}) e riprova.");
}

$currentAction = $_POST['action'] ?? ($_GET['action'] ?? 'crea');
$currentAssocOp = isset($_GET['assoc_op']) ? trim($_GET['assoc_op']) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $csrfScope = $currentAction === 'import' ? 'import_giocatori' : 'admin_giocatori';
    if (!csrf_is_valid($token, $csrfScope)) {
        if ($currentAction === 'import') {
            http_response_code(400);
            exit('Sessione scaduta: ricarica Gestione Giocatori e riprova.');
        }
        if (!tos_request_is_same_origin()) {
            http_response_code(400);
            exit('Richiesta non autorizzata.');
        }
        // Se il token manca o Ã¨ scaduto ma l'admin ha comunque la sessione attiva,
        // proseguiamo (solo area admin) ma segnaliamo lato UI che Ã¨ stato rigenerato.
        $csrfWarning = true;
        $adminCsrf = csrf_get_token('admin_giocatori'); // rigenera per il prossimo submit
    }
}

$replacementError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction === 'sostituisci') {
    // La sostituzione dello storico richiede sempre un token valido.
    if (!csrf_is_valid($token, 'admin_giocatori')) {
        http_response_code(400);
        exit('Sessione scaduta: ricarica la pagina e riprova.');
    }
    try {
        sostituisci_giocatore_squadra($conn, (int)($_POST['squadra_id'] ?? 0),
            (int)($_POST['uscente_id'] ?? 0), (int)($_POST['entrante_id'] ?? 0));
        invalidateGoalExtraTeamCache($conn, (int)$_POST['squadra_id']);
        redirectGestione('sostituisci', ['replacement_saved' => 1]);
    } catch (InvalidArgumentException $e) {
        $replacementError = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Sostituzione giocatore: ' . $e->getMessage());
        $replacementError = 'Sostituzione non riuscita. Nessun dato modificato. Riprova.';
    }
}

ob_start();
render_import_giocatori_panel($conn, $adminSection);
$importPanelHtml = ob_get_clean();

// Azzera tutte le statistiche globali e per squadra
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['azzera_totali'])) {
    $okReset = $giocatore->azzeraStatisticheTotali();
    $redirectParams = $okReset ? ['reset_stats' => 1] : ['reset_stats_err' => 1];
    redirectGestione($currentAction, $redirectParams);
}

function redirectGestione($action = null, $extraParams = []) {
    $params = [];
    if ($action) {
        $params['action'] = $action;
    }
    foreach ($extraParams as $key => $value) {
        $params[$key] = $value;
    }
    $query = $params ? '?' . http_build_query($params) : '';
    // usa percorso assoluto per evitare redirect strani da percorsi relativi
    header("Location: /api/gestione_giocatori.php{$query}");
    exit;
}

function salvaFotoGiocatore($nome, $cognome, $fieldName, $fotoEsistente = null) {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return $fotoEsistente ?: '/img/giocatori/unknown.jpg';
    }
    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        return $fotoEsistente ?: '/img/giocatori/unknown.jpg';
    }

    $maxSize = 20 * 1024 * 1024; // accetta file pesanti, verranno compressi
    if ($_FILES[$fieldName]['size'] > $maxSize) {
        return $fotoEsistente ?: '/img/giocatori/unknown.jpg';
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
        'image/pjpeg' => 'jpg',
        'image/jpg' => 'jpg'
    ];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $_FILES[$fieldName]['tmp_name']) : false;
    if ($finfo instanceof finfo) {
        unset($finfo);
    }
    if (!$mime) {
        return $fotoEsistente ?: '/img/giocatori/unknown.jpg';
    }
    if (!isset($allowed[$mime])) {
        return $fotoEsistente ?: '/img/giocatori/unknown.jpg';
    }

    $baseDirPath = __DIR__ . '/../img/giocatori';
    if (!is_dir($baseDirPath)) {
        @mkdir($baseDirPath, 0775, true);
    }
    $baseDir = realpath($baseDirPath);
    if (!$baseDir) {
        return $fotoEsistente ?: '/img/giocatori/unknown.jpg';
    }

    $slugNome = strtolower(preg_replace('/[^a-z0-9]/i', '', $nome . $cognome));
    if ($slugNome === '') {
        $slugNome = 'giocatore';
    }

    $extension = $allowed[$mime];
    $filename = "{$slugNome}.{$extension}";
    $counter = 2;
    while (file_exists($baseDir . '/' . $filename)) {
        $filename = "{$slugNome}_{$counter}.{$extension}";
        $counter++;
    }

    $dest = $baseDir . '/' . $filename;
    if (!move_uploaded_file($_FILES[$fieldName]['tmp_name'], $dest)) {
        return $fotoEsistente ?: '/img/giocatori/unknown.jpg';
    }

    optimize_image_file($dest, [
        'maxWidth' => 1920,
        'maxHeight' => 1920,
        'quality' => 82,
        'maxBytes' => 8 * 1024 * 1024,
    ]);

    return '/img/giocatori/' . $filename;
}

function cancellaFotoGiocatore($fotoPath) {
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

    $uploadsDir = realpath(__DIR__ . '/../img/giocatori');
    if (!$uploadsDir) {
        return;
    }

    $filename = basename($fotoPath);
    $absolutePath = $uploadsDir . DIRECTORY_SEPARATOR . $filename;

    if (is_file($absolutePath)) {
        @unlink($absolutePath);
    }
}

function salvaFotoAssociazione($nome, $cognome, $fieldName, $fotoEsistente = null) {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        return null;
    }

    $maxSize = 20 * 1024 * 1024;
    if ($_FILES[$fieldName]['size'] > $maxSize) {
        return null;
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif'
    ];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $_FILES[$fieldName]['tmp_name']) : false;
    if ($finfo instanceof finfo) {
        unset($finfo);
    }
    if (!$mime) {
        return null;
    }
    if (!isset($allowed[$mime])) {
        return null;
    }

    $baseDir = realpath(__DIR__ . '/../img/giocatori');
    if (!$baseDir) {
        return null;
    }

    $slugBase = strtolower(preg_replace('/[^a-z0-9]/i', '', $nome . $cognome));
    if ($slugBase === '') {
        $slugBase = 'associazione';
    }
    $slugNome = "{$slugBase}_assoc";

    $extension = $allowed[$mime];
    $filename = "{$slugNome}.{$extension}";
    $counter = 2;
    while (file_exists($baseDir . '/' . $filename)) {
        $filename = "{$slugNome}_{$counter}.{$extension}";
        $counter++;
    }

    $dest = $baseDir . '/' . $filename;
    if (!move_uploaded_file($_FILES[$fieldName]['tmp_name'], $dest)) {
        return null;
    }

    optimize_image_file($dest, [
        'maxWidth' => 1920,
        'maxHeight' => 1920,
        'quality' => 82,
        'maxBytes' => 8 * 1024 * 1024,
    ]);

    if ($fotoEsistente && strpos($fotoEsistente, '/img/giocatori/') === 0 && $fotoEsistente !== '/img/giocatori/unknown.jpg') {
        cancellaFotoGiocatore($fotoEsistente);
    }

    return '/img/giocatori/' . $filename;
}

function normalizeTorneoSlugValue($value): string {
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }

    return preg_replace('/\.(php|html)$/i', '', $value);
}

$tornei = [];
$torneiResult = $squadraModel->getTornei();
if ($torneiResult) {
    if ($torneiResult instanceof mysqli_result) {
        while ($row = $torneiResult->fetch_assoc()) {
            $tornei[] = $row;
        }
    } elseif (is_array($torneiResult)) {
        $tornei = $torneiResult;
    }
}

$torneiAssociazioni = $tornei;
$torneiVisibleBySlug = [];
$torneiSectionBySlug = [];
$torneiCatalogoResult = $torneoModel->getAll();
if ($torneiCatalogoResult instanceof mysqli_result) {
    while ($row = $torneiCatalogoResult->fetch_assoc()) {
        $slug = normalizeTorneoSlugValue($row['filetorneo'] ?? '');
        if ($slug === '') {
            continue;
        }
        $torneiVisibleBySlug[$slug] = tournament_admin_visible($row);
        $torneiSectionBySlug[$slug] = strtolower(trim((string)($row['sezione'] ?? 'calcio'))) === 'esport' ? 'esport' : 'calcio';
    }
}

if (!empty($torneiVisibleBySlug)) {
    $torneiAssociazioni = array_values(array_filter(
        $tornei,
        static function (array $torneoVal) use ($torneiVisibleBySlug, $torneiSectionBySlug, $adminSection): bool {
            $slug = normalizeTorneoSlugValue($torneoVal['id'] ?? $torneoVal['torneo'] ?? $torneoVal['nome'] ?? '');
            if ($slug === '') {
                return false;
            }

            return ($torneiVisibleBySlug[$slug] ?? true)
                && ($torneiSectionBySlug[$slug] ?? 'calcio') === $adminSection;
        }
    ));
}

// --- CREA ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['crea'])) {
    $nome = Giocatore::formattaNome((string)$_POST['nome']);
    $cognome = Giocatore::formattaNome((string)$_POST['cognome']);
    $duplicato = $giocatore->esistePerNomeCognome($nome, $cognome);
    if (isset($_POST['verifica_omonimo'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['duplicate' => $duplicato]);
        exit;
    }
    if ($duplicato && ($_POST['conferma_omonimo'] ?? '') !== '1') {
        redirectGestione('crea', ['duplicate' => 1]);
    }
    $fotoPath = salvaFotoGiocatore($nome, $cognome, 'foto_upload');
    $nuovoId = $giocatore->crea(
        $nome,
        $cognome,
        '', // ruolo spostato su associazione squadra
        0,
        0,
        0,
        0,
        null,
        $fotoPath
    );

    redirectGestione('crea');
}

// --- AGGIORNA ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['aggiorna'])) {
    $id = (int)$_POST['id'];
    $record = $giocatore->getById($id);
    if (!$record) {
        redirectGestione('modifica');
    }
    $fotoEsistente = $record['foto'] ?? '/img/giocatori/unknown.jpg';
    $nome = trim($_POST['nome']);
    $cognome = trim($_POST['cognome']);
    $fotoPath = salvaFotoGiocatore($nome, $cognome, 'foto_upload_mod', $fotoEsistente);

    // preserva statistiche e ruolo esistenti
    $ruolo = $record['ruolo'] ?? '';
    $presenze = isset($record['presenze']) ? (int)$record['presenze'] : 0;
    $reti = isset($record['reti']) ? (int)$record['reti'] : 0;
    $gialli = isset($record['gialli']) ? (int)$record['gialli'] : 0;
    $rossi = isset($record['rossi']) ? (int)$record['rossi'] : 0;
    $media = isset($record['media_voti']) && $record['media_voti'] !== '' ? (float)$record['media_voti'] : null;

    $giocatore->aggiorna(
        $id,
        $nome,
        $cognome,
        $ruolo, // mantieni ruolo registrato
        $presenze,
        $reti,
        $gialli,
        $rossi,
        $media,
        $fotoPath
    );

    redirectGestione('modifica');
}

// --- ASSOCIA GIOCATORE A SQUADRA ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['associa_squadra'])) {
    $squadraAssoc = (int)($_POST['squadra_associa'] ?? 0);
    $giocatoriAssocRaw = $_POST['giocatore_associa'] ?? [];
    $giocatoriAssoc = array_filter(array_map('intval', (array)$giocatoriAssocRaw));
    $ruoliAssoc = is_array($_POST['ruolo_associa_player'] ?? null) ? $_POST['ruolo_associa_player'] : [];
    $capitanoAssocId = (int)($_POST['capitano_associa_player'] ?? 0);
    $ruoliConsentiti = ['', 'Portiere', 'Difensore', 'Centrocampista', 'Attaccante'];

    if ($squadraAssoc && !empty($giocatoriAssoc)) {

        // Check the whole selection before uploading photos or writing associations.
        $conflicts = [];
        foreach ($giocatoriAssoc as $giocatoreAssoc) {
            if ($pivot->esisteAssociazione($giocatoreAssoc, $squadraAssoc)) continue;
            $ruolo = trim((string)($ruoliAssoc[$giocatoreAssoc] ?? ''));
            $teams = $pivot->squadreInConflitto($giocatoreAssoc, $squadraAssoc, $ruolo);
            if ($teams) {
                $record = $giocatore->getById($giocatoreAssoc);
                $name = trim(($record['nome'] ?? '') . ' ' . ($record['cognome'] ?? ''));
                $conflicts[] = ($name !== '' ? $name . ': ' : '') . 'Il giocatore è già presente nella squadra: ' . implode(', ', $teams);
            }
        }
        if ($conflicts) {
            $_SESSION['player_team_conflicts'] = $conflicts;
            redirectGestione('associazioni', ['assoc_op' => 'aggiungi']);
        }

        $assocExists = false;
        $fotoAssoc = null;

        foreach ($giocatoriAssoc as $index => $giocatoreAssoc) {
            if ($pivot->esisteAssociazione($giocatoreAssoc, $squadraAssoc)) {
                $assocExists = true;
                continue;
            }

            $giocatoreRecord = $giocatore->getById($giocatoreAssoc);
            if ($fotoAssoc === null && $giocatoreRecord) {
                $associazioneAttuale = $pivot->getAssociazione($giocatoreAssoc, $squadraAssoc);
                $fotoAttuale = $associazioneAttuale['foto'] ?? null;
                $fotoUpload = salvaFotoAssociazione(
                    $giocatoreRecord['nome'] ?? '',
                    $giocatoreRecord['cognome'] ?? '',
                    'foto_associazione_upload',
                    $fotoAttuale
                );
                $fotoAssoc = $fotoUpload ?? $fotoAttuale;
            }

            $ruolo = trim((string)($ruoliAssoc[$giocatoreAssoc] ?? ''));
            if (!in_array($ruolo, $ruoliConsentiti, true)) {
                $ruolo = '';
            }
            $isCaptain = $capitanoAssocId > 0 && $capitanoAssocId === $giocatoreAssoc;

            $pivot->assegna(
                $giocatoreAssoc,
                $squadraAssoc,
                $fotoAssoc,
                ['ruolo' => $ruolo],
                false,
                $isCaptain
            );
        }

        $redirectParams = $assocExists ? ['assoc_exists' => 1] : [];
        $redirectParams['assoc_op'] = 'aggiungi';
        redirectGestione('associazioni', $redirectParams);
    }

    redirectGestione('associazioni', ['assoc_op' => 'aggiungi']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['modifica_associazione'])) {
    $giocatoreAssoc = (int)($_POST['mod_assoc_giocatore'] ?? 0);
    $squadraAssoc = (int)($_POST['mod_assoc_squadra'] ?? 0);
    if ($giocatoreAssoc && $squadraAssoc) {
        $giocatoreRecord = $giocatore->getById($giocatoreAssoc);
        $associazioneAttuale = $pivot->getAssociazione($giocatoreAssoc, $squadraAssoc);
        $fotoEsistente = $associazioneAttuale['foto'] ?? null;
        $removeFoto = isset($_POST['mod_assoc_remove_foto']) && $_POST['mod_assoc_remove_foto'] === '1';
        $mediaPost = isset($_POST['mod_assoc_media']) ? trim($_POST['mod_assoc_media']) : '';
        $stats = [
            'ruolo' => trim($_POST['mod_assoc_ruolo'] ?? ''),
            'presenze' => (int)($_POST['mod_assoc_presenze'] ?? 0),
            'reti' => (int)($_POST['mod_assoc_reti'] ?? 0),
            'assist' => (int)($_POST['mod_assoc_assist'] ?? 0),
            'gialli' => (int)($_POST['mod_assoc_gialli'] ?? 0),
            'rossi' => (int)($_POST['mod_assoc_rossi'] ?? 0),
            'media_voti' => $mediaPost === '' ? null : (float)$mediaPost
        ];
            $fotoUpload = (!$removeFoto && $giocatoreRecord)
                ? salvaFotoAssociazione($giocatoreRecord['nome'] ?? '', $giocatoreRecord['cognome'] ?? '', 'mod_assoc_foto_upload', $fotoEsistente)
                : null;
            $fotoAssoc = $removeFoto ? null : ($fotoUpload ?? $fotoEsistente);
            $isCaptain = isset($_POST['mod_assoc_capitano']) && $_POST['mod_assoc_capitano'] === '1';
            $pivot->assegna($giocatoreAssoc, $squadraAssoc, $fotoAssoc, $stats, $removeFoto, $isCaptain);
        }

        redirectGestione('associazioni', ['assoc_op' => 'modifica']);
    }

// --- DISSOCIA ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['dissocia_squadra'])) {
    $ids = $_POST['giocatori_rimozione'] ?? [$_POST['giocatore_rimozione'] ?? $_POST['giocatore_rimozione_hidden'] ?? 0];
    $ids = is_array($ids) ? array_unique(array_filter($ids, static function ($id) {
        return is_scalar($id) && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
    })) : [];
    $squadraId = (int)($_POST['squadra_rimozione'] ?? $_POST['squadra_rimozione_hidden'] ?? 0);

    $removed = 0;
    $failed = !$ids || $squadraId <= 0;
    if (!$failed) {
        foreach ($ids as $id) {
            try {
                if ($pivot->esisteAssociazione((int)$id, $squadraId) && $pivot->dissocia((int)$id, $squadraId)) {
                    $removed++;
                } else {
                    $failed = true;
                }
            } catch (Throwable $e) {
                error_log('Rimozione associazione: ' . $e->getMessage());
                $failed = true;
            }
        }
        invalidateGoalExtraTeamCache($conn, $squadraId);
    }
    $_SESSION['remove_assoc_result'] = ['removed' => $removed, 'failed' => $failed];
    redirectGestione('associazioni', ['assoc_op' => 'rimuovi']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['aggiungi_goal_extra'])) {
    $giocatoreExtraId = (int)($_POST['goal_extra_giocatore'] ?? 0);
    $squadraExtraId = (int)($_POST['goal_extra_squadra'] ?? 0);
    $goalExtraValue = max(0, (int)($_POST['goal_extra_valore'] ?? 0));
    $goalExtraNote = trim((string)($_POST['goal_extra_note'] ?? ''));

    if ($giocatoreExtraId <= 0 || $goalExtraValue <= 0) {
        redirectGestione('gol_extra', ['goal_extra_error' => 'invalid']);
    }

    if (!$giocatore->getById($giocatoreExtraId)) {
        redirectGestione('gol_extra', ['goal_extra_error' => 'player']);
    }

    if ($squadraExtraId > 0 && !$pivot->esisteAssociazione($giocatoreExtraId, $squadraExtraId)) {
        redirectGestione('gol_extra', ['goal_extra_error' => 'team']);
    }

    $createdId = giocatore_goal_extra_create(
        $conn,
        $giocatoreExtraId,
        $squadraExtraId > 0 ? $squadraExtraId : null,
        $goalExtraValue,
        $goalExtraNote,
        isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null
    );

    if ($createdId === null) {
        redirectGestione('gol_extra', ['goal_extra_error' => 'save']);
    }

    torneo_stats_rebuild_player_global_aggregate($conn, $giocatoreExtraId);
    if ($squadraExtraId > 0) {
        torneo_stats_rebuild_player_team_aggregate($conn, $giocatoreExtraId, $squadraExtraId);
        invalidateGoalExtraTeamCache($conn, $squadraExtraId);
    }

    redirectGestione('gol_extra', ['goal_extra_saved' => 1]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['elimina_goal_extra'])) {
    $goalExtraEntryId = (int)($_POST['goal_extra_id'] ?? 0);
    $deletedGoalExtra = giocatore_goal_extra_delete($conn, $goalExtraEntryId);

    if (!$deletedGoalExtra) {
        redirectGestione('gol_extra', ['goal_extra_error' => 'delete']);
    }

    $giocatoreExtraId = (int)($deletedGoalExtra['giocatore_id'] ?? 0);
    $squadraExtraId = (int)($deletedGoalExtra['squadra_id'] ?? 0);
    if ($giocatoreExtraId > 0) {
        torneo_stats_rebuild_player_global_aggregate($conn, $giocatoreExtraId);
    }
    if ($giocatoreExtraId > 0 && $squadraExtraId > 0) {
        torneo_stats_rebuild_player_team_aggregate($conn, $giocatoreExtraId, $squadraExtraId);
        invalidateGoalExtraTeamCache($conn, $squadraExtraId);
    }

    redirectGestione('gol_extra', ['goal_extra_deleted' => 1]);
}

// --- ELIMINA ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $currentAction !== 'import' && isset($_POST['elimina'])) {
    $idElimina = (int)$_POST['elimina'];
    $recordElimina = $giocatore->getById($idElimina);
    if ($giocatore->elimina($idElimina) && $recordElimina && isset($recordElimina['foto'])) {
        cancellaFotoGiocatore($recordElimina['foto']);
    }
    redirectGestione('elimina');
}

$listaResult = $giocatore->getAll();
$giocatori = [];
if ($listaResult) {
    while ($row = $listaResult->fetch_assoc()) {
        $giocatori[] = $row;
    }
}

$giocatoriElimina = array_slice(array_reverse($giocatori), 0, 10); // ultimi 10 per default
$giocatoriJson = htmlspecialchars(
    json_encode(
        $giocatori,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ),
    ENT_QUOTES,
    'UTF-8'
);

$goalExtraEntries = giocatore_goal_extra_list($conn);
$goalExtraTeamMap = [];
$goalExtraAssocSql = "
    SELECT sg.giocatore_id, s.id AS squadra_id, s.nome AS squadra_nome, s.torneo,
           g.nome AS giocatore_nome, g.cognome AS giocatore_cognome,
           COALESCE(sg.ruolo, g.ruolo) AS ruolo, sg.is_captain,
           COALESCE(NULLIF(sg.foto, ''), g.foto) AS foto
    FROM squadre_giocatori sg
    JOIN squadre s ON s.id = sg.squadra_id
    JOIN giocatori g ON g.id = sg.giocatore_id
    ORDER BY s.torneo ASC, s.nome ASC, g.cognome ASC, g.nome ASC
";
$goalExtraAssocRes = $conn->query($goalExtraAssocSql);
if ($goalExtraAssocRes instanceof mysqli_result) {
    while ($row = $goalExtraAssocRes->fetch_assoc()) {
        $playerId = (string)($row['giocatore_id'] ?? '');
        if ($playerId === '') {
            continue;
        }

        if (!isset($goalExtraTeamMap[$playerId])) {
            $goalExtraTeamMap[$playerId] = [];
        }

        $goalExtraTeamMap[$playerId][] = [
            'id' => (int)($row['squadra_id'] ?? 0),
            'label' => trim((string)($row['torneo'] ?? '')) . ' | ' . trim((string)($row['squadra_nome'] ?? '')),
            'torneo' => (string)$row['torneo'],
            'squadra' => (string)$row['squadra_nome'],
            'giocatore' => trim($row['giocatore_cognome'] . ' ' . $row['giocatore_nome']),
            'foto' => (string)($row['foto'] ?? ''),
            'portiere' => (bool)preg_match('/portiere|\\bgk\\b|^p$/i', (string)$row['ruolo']),
            'capitano' => (bool)$row['is_captain'],
        ];
    }
    $goalExtraAssocRes->free();
}

$goalExtraTeamMapJson = htmlspecialchars(
    json_encode(
        $goalExtraTeamMap,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ),
    ENT_QUOTES,
    'UTF-8'
);
?>

<!DOCTYPE html>
<html lang="it">
<head>
  <!-- Google tag (gtag.js) -->
  <script async src="https://www.googletagmanager.com/gtag/js?id=G-VZ982XSRRN"></script>
  <script>
    window.dataLayer = window.dataLayer || [];
    function gtag(){dataLayer.push(arguments);}
    gtag('js', new Date());

    gtag('config', 'G-VZ982XSRRN');
  </script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Gestione Giocatori</title>
    <link rel="stylesheet" href="/style.min.css?v=20251126">
    <link rel="stylesheet" href="/api/import_giocatori.css?v=4">
    <link rel="icon" type="image/png" href="/img/logo_old_school.png">
    <link rel="apple-touch-icon" href="/img/logo_old_school.png">
    <style>
        body {
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }
        main.admin-wrapper {
            flex: 1 0 auto;
        }
        #footer-container {
            margin-top: 40px;
        }

        .file-upload {
            display: flex;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
            padding: 10px 14px;
            border: 1px dashed #d4d9e2;
            border-radius: 10px;
            background: #f7f9fc;
        }

        .file-upload input[type="file"] {
            display: none;
        }

        .file-upload .file-btn {
            background: #15293e;
            color: #fff;
            padding: 8px 18px;
            border-radius: 999px;
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            transition: transform 0.2s ease, background 0.2s ease;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            border: none;
        }

        .file-upload .file-btn:hover {
            background: #0e1d2e;
            transform: translateY(-1px);
        }

        .file-upload .file-name {
            font-size: 0.9rem;
            color: #5f6b7b;
        }

        .admin-alert {
            margin: 1rem 0;
            padding: 1rem 1.25rem;
            border-radius: 8px;
            font-weight: 600;
        }

        .admin-alert.error {
            background: #ffe3e3;
            color: #a30000;
            border: 1px solid #ff6b6b;
        }

        .btn-secondary {
            background: #ffffff;
            color: #15293e;
            border: 1px solid #d4d9e2;
            padding: 8px 18px;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s ease, color 0.2s ease, transform 0.2s ease;
        }

        .btn-secondary:hover {
            background: #f1f3f7;
            color: #0e1d2e;
            transform: translateY(-1px);
        }

        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.65);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 2000;
        }

        .modal-overlay.hidden {
            display: none;
        }

        .modal-window {
            display: block;
            background: #fff;
            padding: 32px;
            border-radius: 16px;
            width: min(420px, 90%);
            box-shadow: 0 20px 50px rgba(15, 23, 42, 0.15);
            text-align: center;
        }

        .modal-window h3 {
            margin-top: 0;
            color: #15293e;
            font-size: 1.3rem;
        }

        .modal-window p {
            color: #5f6b7b;
            margin: 12px 0 24px;
        }

        .modal-actions {
            display: flex;
            justify-content: center;
            gap: 14px;
            flex-wrap: nowrap;
        }

        .modal-actions button {
            flex: 1 1 0;
            min-width: 120px;
        }

        .modal-actions .btn-danger {
            background: linear-gradient(135deg, #ef4444, #dc2626);
            border: none;
            color: #fff;
            font-weight: 700;
            letter-spacing: 0.02em;
            text-transform: uppercase;
        }

        .modal-actions .btn-secondary {
            background: #fff;
            border: 1px solid #d4d9e2;
            color: #1f2937;
        }

        .btn-remove-assoc {
            background: linear-gradient(135deg, #ef4444, #dc2626);
            border: none;
            color: #fff;
            padding: 0.9rem 1.8rem;
            border-radius: 14px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
            box-shadow: 0 12px 24px rgba(239, 68, 68, 0.25);
        }

        .btn-remove-assoc:hover {
            transform: translateY(-1px);
            box-shadow: 0 18px 32px rgba(239, 68, 68, 0.35);
        }

        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .toggle-control {
            display: flex;
            align-items: center;
            gap: 10px;
            cursor: pointer;
            user-select: none;
        }

        .toggle-control input {
            display: none;
        }

        .toggle-track {
            width: 46px;
            height: 24px;
            background: #d4d9e2;
            border-radius: 999px;
            position: relative;
            transition: background 0.2s ease;
            box-shadow: inset 0 1px 3px rgba(15, 23, 42, 0.2);
        }

        .toggle-thumb {
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: #ffffff;
            position: absolute;
            top: 2px;
            left: 2px;
            transition: transform 0.2s ease;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.25);
        }

        .toggle-control input:checked + .toggle-track {
            background: linear-gradient(135deg, #f87171, #dc2626);
        }

        .toggle-control input:checked + .toggle-track .toggle-thumb {
            transform: translateX(22px);
        }

        .toggle-label {
            font-weight: 600;
            color: #1f2937;
        }

        .assoc-search-results, .assoc-selected-players {
            margin-top: 10px;
            border: 1px solid #d8e0e8;
            border-radius: 12px;
            background: #fff;
            overflow: hidden;
        }
        .assoc-search-results { max-height: 288px; overflow-y: auto; }
        .assoc-player-result, .assoc-selected-player {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 11px 13px;
            border-bottom: 1px solid #edf1f5;
        }
        .assoc-player-result { min-height: 72px; }
        .assoc-player-result:last-child, .assoc-selected-player:last-child { border-bottom: 0; }
        .assoc-player-copy { min-width: 0; }
        .assoc-player-name { display: block; color: #15293e; font-weight: 750; }
        .assoc-player-meta { display: block; margin-top: 2px; color: #6b7788; font-size: .8rem; }
        .assoc-player-settings { display: flex; align-items: center; justify-content: flex-end; gap: 10px; flex-wrap: wrap; }
        .assoc-player-role { width: auto; min-width: 165px; margin: 0; padding: 8px 10px; }
        .assoc-captain-choice { display: inline-flex; align-items: center; gap: 5px; margin: 0; white-space: nowrap; font-size: .86rem; font-weight: 700; color: #394b60; }
        .assoc-captain-choice input { width: 18px; height: 18px; margin: 0; accent-color: #c8102e; }
        .assoc-add-player, .assoc-remove-player {
            flex: 0 0 auto;
            border: 0;
            border-radius: 9px;
            padding: 8px 12px;
            cursor: pointer;
            font-weight: 800;
        }
        .assoc-add-player { background: #15293e; color: #fff; }
        .assoc-remove-player { background: #fee2e2; color: #b4232f; }
        .assoc-add-player:disabled { background: #d8dee6; color: #64748b; cursor: default; }
        .assoc-basket-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-top: 20px; }
        .assoc-count { padding: 4px 9px; border-radius: 999px; background: #e7eef8; color: #15293e; font-size: .82rem; font-weight: 800; }
        .assoc-empty { margin: 0; padding: 16px; text-align: center; color: #6b7788; }

        @media (max-width: 600px) {
            .modal-window {
                padding: 24px;
            }
            .modal-actions {
                flex-wrap: nowrap;
                flex-direction: row;
            }
            .assoc-player-result, .assoc-selected-player { padding: 12px 10px; }
            .assoc-selected-player { align-items: flex-start; flex-direction: column; }
            .assoc-player-settings { width: 100%; justify-content: space-between; }
            .assoc-player-role { flex: 1 1 170px; min-width: 0; }
        }
        .replacement-roster-fieldset { min-width: 0; border: 0; padding: 0; margin: 18px 0; }
        .replacement-roster { max-height: 340px; overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; border: 1px solid #d1d5db; border-radius: 10px; }
        .replacement-roster:empty { border: 0; }
        .replacement-player { display: flex; align-items: center; gap: 10px; padding: 12px; border-bottom: 1px solid #ddd; cursor: pointer; }
        .replacement-player:last-child { border-bottom: 0; }
        .replacement-player:has(input:checked) { background: #e8f5e9; color: #152b18; }
        .replacement-player input[type="radio"] { width: 20px; height: 20px; flex: 0 0 20px; margin: 0; accent-color: #198754; }
        .replacement-player-name { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .replacement-badges { display: flex; gap: 5px; flex-wrap: wrap; }
        .replacement-badge { font-size: 12px; font-weight: 700; padding: 3px 7px; border-radius: 5px; background: #fff0b3; color: #604300; }
        .replacement-badge.goalkeeper { background: #dbeafe; color: #153f78; }

        /* Conferma omonimi: finestra centrata nel viewport, anche su mobile. */
        dialog.player-duplicate-dialog {
            position: fixed;
            inset: 0;
            margin: auto;
            width: min(460px, calc(100vw - 32px));
            max-width: none;
            max-height: calc(100vh - 32px);
            max-height: calc(100dvh - 32px);
            box-sizing: border-box;
            padding: 0;
            border: 1px solid #e4e9f0;
            border-radius: 24px;
            background: #fff;
            color: #15293e;
            box-shadow: 0 24px 80px rgba(15, 23, 42, .28);
            overflow: auto;
            text-align: center;
        }
        dialog.player-duplicate-dialog::backdrop {
            background: rgba(15, 23, 42, .58);
            backdrop-filter: blur(5px);
            -webkit-backdrop-filter: blur(5px);
        }
        .player-duplicate-dialog .player-duplicate-content {
            display: block;
            margin: 0;
            padding: 32px;
            border: 0;
            background: transparent;
            box-shadow: none;
        }
        .player-duplicate-dialog .player-duplicate-icon {
            display: grid;
            place-items: center;
            width: 60px;
            height: 60px;
            margin: 0 auto 20px;
            border-radius: 20px;
            background: #fff4e5;
            color: #b66a12;
        }
        .player-duplicate-dialog .player-duplicate-icon svg { width: 28px; height: 28px; }
        .player-duplicate-dialog h2 {
            margin: 0 0 12px;
            color: #15293e;
            font-size: 1.4rem;
            font-weight: 750;
            line-height: 1.25;
            letter-spacing: -.025em;
        }
        .player-duplicate-dialog p {
            margin: 0;
            color: #64748b;
            font-size: 1rem;
            line-height: 1.65;
            overflow-wrap: anywhere;
        }
        .player-duplicate-dialog .player-duplicate-actions {
            display: flex;
            gap: 12px;
            margin-top: 28px;
        }
        .player-duplicate-dialog .player-duplicate-actions button {
            flex: 1;
            min-width: 0;
            min-height: 48px;
            margin: 0;
            padding: 12px 18px;
            border: 1px solid #dce3ec;
            border-radius: 12px;
            background: #f8fafc;
            color: #334155;
            font: inherit;
            font-weight: 650;
            text-transform: none;
            letter-spacing: normal;
            cursor: pointer;
            transition: background .15s ease, box-shadow .15s ease;
        }
        .player-duplicate-dialog .player-duplicate-actions button:hover { background: #eef2f6; }
        .player-duplicate-dialog .player-duplicate-actions button[value="continue"] {
            border-color: #15293e;
            background: #15293e;
            color: #fff;
            box-shadow: 0 4px 10px rgba(21, 41, 62, .14);
        }
        .player-duplicate-dialog .player-duplicate-actions button[value="continue"]:hover { background: #243f59; }
        .player-duplicate-dialog .player-duplicate-actions button:focus-visible {
            outline: 3px solid #719dc7;
            outline-offset: 3px;
        }
        @media (max-width: 480px) {
            .player-duplicate-dialog .player-duplicate-content { padding: 28px 22px 24px; }
            .player-duplicate-dialog h2 { font-size: 1.25rem; }
        }
    </style>
</head>

<body>
<?php include __DIR__ . '/../includi/header.php'; ?>

  <main class="admin-wrapper">
    <section class="admin-container">
<?php if (isset($_GET['reset_stats']) && $_GET['reset_stats'] === '1'): ?>
<div class="admin-alert success" id="resetAlert">Statistiche di tutti i giocatori azzerate.</div>
<?php elseif (isset($_GET['reset_stats_err']) && $_GET['reset_stats_err'] === '1'): ?>
<div class="admin-alert error" id="resetErrAlert">Errore nell'azzeramento delle statistiche.</div>
<?php endif; ?>
<a class="admin-back-link" href="/admin_dashboard.php">Torna alla dashboard</a>
<h1 class="admin-title">Gestione Giocatori</h1>
<?php if (isset($_SESSION['remove_assoc_result'])):
    $result = $_SESSION['remove_assoc_result'];
    unset($_SESSION['remove_assoc_result']); ?>
<div class="admin-alert <?= $result['failed'] ? 'error' : 'success' ?>">
    Giocatori rimossi dalla squadra: <?= (int)$result['removed'] ?>.
    <?php if ($result['failed']): ?>Una o più rimozioni non sono riuscite. Verifica la squadra e riprova per i giocatori ancora presenti.<?php endif; ?>
</div>
<?php endif; ?>

<!--
<form method="POST" style="margin: 12px 0 6px;">
    <?= csrf_field('admin_giocatori') ?>
    <input type="hidden" name="azzera_totali" value="1">
    <button type="submit" class="btn-danger" onclick="return confirm('Azzero tutte le statistiche di giocatori e associazioni?');">
        Azzera statistiche giocatori
    </button>
</form>
-->

<?php if (isset($_GET['duplicate']) && $_GET['duplicate'] === '1'): ?>
<div class="admin-alert error" id="duplicateAlert">Giocatore già esistente</div>
<?php elseif (isset($_GET['assoc_exists']) && $_GET['assoc_exists'] === '1'): ?>
<div class="admin-alert error" id="assocAlert">Il giocatore fa già parte di questa squadra</div>
<?php endif; ?>

<?php if (isset($_GET['goal_extra_saved']) && $_GET['goal_extra_saved'] === '1'): ?>
<div class="admin-alert success" id="goalExtraSavedAlert">Gol extra salvato correttamente.</div>
<?php elseif (isset($_GET['goal_extra_deleted']) && $_GET['goal_extra_deleted'] === '1'): ?>
<div class="admin-alert success" id="goalExtraDeletedAlert">Gol extra eliminato.</div>
<?php elseif (isset($_GET['goal_extra_error'])): ?>
<div class="admin-alert error" id="goalExtraErrorAlert">Operazione gol extra non riuscita. Verifica giocatore, squadra e valore inserito.</div>
<?php endif; ?>

<!-- PICKLIST -->
<div class="admin-select-action">
    <label for="azione">Seleziona azione:</label>
        <select id="azione" class="operation-picker">
          <option value="crea" <?php if(($currentAction ?? 'crea') === 'crea') echo 'selected'; ?>>Crea giocatore</option>
          <option value="import" <?php if(($currentAction ?? '') === 'import') echo 'selected'; ?>>Importa giocatori</option>
          <option value="associazioni" <?php if(($currentAction ?? '') === 'associazioni') echo 'selected'; ?>>Associa giocatore e squadra</option>
          <option value="sostituisci" <?= $currentAction === 'sostituisci' ? 'selected' : '' ?>>Sostituisci giocatore e statistiche</option>
          <option value="gol_extra" <?php if(($currentAction ?? '') === 'gol_extra') echo 'selected'; ?>>Gol extra</option>
          <option value="modifica" <?php if(($currentAction ?? '') === 'modifica') echo 'selected'; ?>>Modifica giocatore</option>
          <option value="elimina" <?php if(($currentAction ?? '') === 'elimina') echo 'selected'; ?>>Elimina giocatore</option>
        </select>
      </div>
<input type="hidden" id="currentAction" value="<?= htmlspecialchars($currentAction) ?>">
<input type="hidden" id="assocOpParam" value="<?= htmlspecialchars($currentAssocOp) ?>">
<?= $importPanelHtml ?>
<section class="form-sostituisci hidden">
<?php if ($replacementError): ?><div class="admin-alert error" role="alert"><?= htmlspecialchars($replacementError) ?></div><?php endif; ?>
<?php if (isset($_GET['replacement_saved'])): ?><div class="admin-alert success" role="status">Giocatore sostituito. Statistiche e partite precedenti trasferite nella squadra selezionata.</div><?php endif; ?>
<form method="POST" class="admin-form" id="replacementForm">
<?= csrf_field('admin_giocatori') ?>
<input type="hidden" name="action" value="sostituisci">
<h2>Sostituisci giocatore e statistiche</h2>
<p>Seleziona la squadra e i due giocatori. Il sostituto prenderà il posto del giocatore in rosa e in tutti i referti già inseriti per questa squadra, mantenendo presenze, gol, autogol, assist, cartellini e voti. Saranno trasferiti anche i gol extra della squadra. Le altre squadre restano invariate.</p>
<div class="form-group"><label for="replacementTournament">Torneo</label>
<select id="replacementTournament" required><option value="">-- Seleziona torneo --</option></select></div>
<div class="form-group"><label for="replacementTeam">Squadra</label>
<select name="squadra_id" id="replacementTeam" required disabled><option value="">-- Seleziona squadra --</option></select></div>
<fieldset class="replacement-roster-fieldset"><legend>Giocatore da sostituire</legend>
<label for="replacementRosterSearch">Cerca nella rosa</label>
<input type="search" id="replacementRosterSearch" placeholder="Nome o cognome" disabled>
<p id="replacementRosterCount" role="status">Seleziona prima torneo e squadra.</p>
<div id="replacementRoster" class="replacement-roster" role="group" aria-label="Rosa della squadra" tabindex="0"></div>
</fieldset>
<div class="form-group"><label for="replacementSearch">Cerca il sostituto</label><input type="search" id="replacementSearch" placeholder="Nome o cognome"></div>
<div class="form-group"><label for="replacementNew">Giocatore sostituto</label>
<select name="entrante_id" id="replacementNew" required><option value="">-- Seleziona sostituto --</option>
<?php foreach ($giocatori as $g): ?><option value="<?= (int)$g['id'] ?>" data-photo="<?= htmlspecialchars((string)($g['foto'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(trim($g['cognome'] . ' ' . $g['nome'])) ?></option><?php endforeach; ?>
</select><small>Il sostituto deve essere un giocatore esistente e non deve essere già presente nella squadra.</small></div>
<button type="submit" class="btn-primary">Sostituisci e trasferisci statistiche</button>
</form>
</section>


<!-- ÃƒÂ¢Ã…â€œÃ¢â‚¬Â¦ FORM CREA -->
<form method="POST" class="admin-form form-crea" enctype="multipart/form-data">
<?= csrf_field('admin_giocatori') ?>
<input type="hidden" name="conferma_omonimo" value="0">
<h2>Crea giocatore</h2>

<div class="form-group">
    <label>Nome</label>
    <input type="text" name="nome" required>
</div>

<div class="form-group">
    <label>Cognome</label>
    <input type="text" name="cognome" required>
</div>

<div class="form-group">
    <label>Foto</label>
    <div class="file-upload">
        <input type="file" name="foto_upload" id="foto_upload" accept="image/png,image/jpeg,image/webp,image/gif">
        <button type="button" class="file-btn" data-target="foto_upload">Scegli immagine</button>
        <span class="file-name" id="foto_upload_name">Nessun file selezionato</span>
    </div>
    <small>Se non carichi un'immagine verrà usata <code>unknown.jpg</code>.</small>
</div>

<button type="submit" name="crea" class="btn-primary">Crea giocatore</button>
</form>


<!-- ÃƒÂ¢Ã…â€œÃ¢â‚¬Â¦ FORM MODIFICA -->
<form method="POST" class="admin-form form-modifica hidden" id="formModifica" enctype="multipart/form-data">
<?= csrf_field('admin_giocatori') ?>
<h2>Modifica Giocatore</h2>

<div class="form-group">
    <label>Cerca giocatore</label>
    <input type="search" id="searchGiocatore" placeholder="Digita nome o cognome" autocomplete="off">
</div>

<!-- SELEZIONE GIOCATORE -->
<div class="form-group">
    <label>Seleziona Giocatore</label>
    <select name="id" id="selectGiocatore" required>
        <option value="">-- Seleziona un giocatore --</option>
        <?php foreach ($giocatori as $g): ?>
        <?php
            $isPortiere = isset($g['ruolo']) && preg_match('/portiere|\\bgk\\b|^p$/i', $g['ruolo']);
            $label = trim(($g['cognome'] ?? '') . ' ' . ($g['nome'] ?? ''));
            if ($isPortiere) $label .= ' (GK)';
        ?>
        <option value="<?= $g['id'] ?>"><?= htmlspecialchars($label) ?></option>
        <?php endforeach; ?>
    </select>
</div>

<div class="form-group"><label>Nome</label><input type="text" name="nome" id="mod_nome"></div>
<div class="form-group"><label>Cognome</label><input type="text" name="cognome" id="mod_cognome"></div>
<div class="form-group"><label>Ruolo</label><input type="text" name="ruolo" id="mod_ruolo" disabled placeholder="Scegli ruolo in associazione"></div>
<div class="form-row">
<div class="form-group half"><label>Presenze</label><input type="number" name="presenze" id="mod_presenze" value="0" readonly></div>
<div class="form-group half"><label>Reti</label><input type="number" name="reti" id="mod_reti" value="0" readonly></div>
</div>

<div class="form-row">
<div class="form-group half"><label>Gialli</label><input type="number" name="gialli" id="mod_gialli" value="0" readonly></div>
<div class="form-group half"><label>Rossi</label><input type="number" name="rossi" id="mod_rossi" value="0" readonly></div>
</div>

<div class="form-group"><label>Media Voti</label><input type="text" name="media_voti" id="mod_media" readonly></div>
<div class="form-group">
    <label>Foto</label>
    <div class="file-upload">
        <input type="file" name="foto_upload_mod" id="foto_upload_mod" accept="image/png,image/jpeg,image/webp,image/gif">
        <button type="button" class="file-btn" data-target="foto_upload_mod">Scegli immagine</button>
        <span class="file-name" id="foto_upload_mod_name">Nessun file selezionato</span>
    </div>
    <small>Lascia vuoto per mantenere la foto corrente.</small>
</div>

<button type="submit" name="aggiorna" class="btn-primary">Aggiorna Giocatore</button>
</form>

<section class="admin-table-section form-gol-extra hidden">
<h2>Gol Extra Admin</h2>
<p>Questi gol vengono sommati alle statistiche del giocatore senza essere collegati a una partita e senza modificare risultati o tabellini.</p>

<form method="POST" class="admin-form">
<?= csrf_field('admin_giocatori') ?>
<div class="form-group">
    <label>Giocatore</label>
    <select name="goal_extra_giocatore" id="goalExtraPlayer" required>
        <option value="">-- Seleziona un giocatore --</option>
        <?php foreach ($giocatori as $g): ?>
        <option value="<?= (int)$g['id'] ?>"><?= htmlspecialchars(trim(($g['cognome'] ?? '') . ' ' . ($g['nome'] ?? ''))) ?></option>
        <?php endforeach; ?>
    </select>
</div>

<div class="form-group">
    <label>Squadra opzionale</label>
    <select name="goal_extra_squadra" id="goalExtraTeam">
        <option value="">Nessuna squadra / solo totale giocatore</option>
    </select>
    <small>La squadra serve solo per attribuire il gol al contesto corretto del giocatore; non modifica le statistiche della squadra.</small>
</div>

<div class="form-row">
    <div class="form-group half">
        <label>Gol da aggiungere</label>
        <input type="number" name="goal_extra_valore" min="1" value="1" required>
    </div>
    <div class="form-group half">
        <label>Nota</label>
        <input type="text" name="goal_extra_note" maxlength="255" placeholder="Es. rettifica admin">
    </div>
</div>

<input type="hidden" id="goalExtraTeamMap" value="<?= $goalExtraTeamMapJson ?>">
<button type="submit" name="aggiungi_goal_extra" class="btn-primary">Salva gol extra</button>
</form>

<div class="admin-table-section">
    <h3>Storico gol extra</h3>
    <table class="admin-table-squadre">
        <thead>
            <tr>
                <th>Data</th>
                <th>Giocatore</th>
                <th>Squadra</th>
                <th>Gol</th>
                <th>Nota</th>
                <th>Azioni</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!empty($goalExtraEntries)): ?>
            <?php foreach ($goalExtraEntries as $entry): ?>
            <tr>
                <td><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string)($entry['created_at'] ?? 'now')))) ?></td>
                <td><?= htmlspecialchars(trim(($entry['cognome'] ?? '') . ' ' . ($entry['nome'] ?? ''))) ?></td>
                <td><?= htmlspecialchars(trim((string)($entry['torneo_slug'] ?? '')) !== '' ? (($entry['torneo_slug'] ?? '') . ' | ' . ($entry['squadra_nome'] ?? '')) : 'Nessuna') ?></td>
                <td><?= (int)($entry['goal'] ?? 0) ?></td>
                <td><?= htmlspecialchars((string)($entry['note'] ?? '')) ?></td>
                <td>
                    <form method="POST" onsubmit="return confirm('Eliminare questo gol extra?');" style="display:inline;">
                        <?= csrf_field('admin_giocatori') ?>
                        <input type="hidden" name="goal_extra_id" value="<?= (int)($entry['id'] ?? 0) ?>">
                        <button type="submit" name="elimina_goal_extra" class="btn-danger">Elimina</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        <?php else: ?>
            <tr><td colspan="6">Nessun gol extra registrato.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
</section>

<!-- ÃƒÂ¢Ã…â€œÃ¢â‚¬Â¦ SEZIONE ELIMINA -->
<!-- GESTIONE ASSOCIAZIONI -->
<section class="admin-associazioni form-associazioni hidden">
  <h2>Associazione Calciatore-Squadra</h2>
  <div class="admin-select-action">
    <label for="assocOperation">Operazione:</label>
    <select id="assocOperation" class="operation-picker">
      <option value="aggiungi" selected>Aggiungi associazione</option>
      <option value="modifica">Modifica associazione</option>
      <option value="rimuovi">Elimina associazione</option>
    </select>
  </div>

  <form method="POST" class="admin-form assoc-form assoc-form-add" enctype="multipart/form-data">
      <?= csrf_field('admin_giocatori') ?>
      <input type="hidden" name="action" value="associazioni">
      <div class="form-group">
          <label>Seleziona Torneo</label>
          <select id="assocTorneo" required>
              <option value="">-- Seleziona un torneo --</option>
              <?php foreach ($torneiAssociazioni as $torneoVal): ?>
              <?php
                  $val = htmlspecialchars($torneoVal['id'] ?? $torneoVal['torneo'] ?? $torneoVal['nome'] ?? '');
                  $label = htmlspecialchars($torneoVal['nome'] ?? $torneoVal['torneo'] ?? 'Torneo');
              ?>
              <option value="<?= $val ?>">
                  <?= $label ?>
              </option>
              <?php endforeach; ?>
          </select>
      </div>

      <div class="form-group">
          <label>Seleziona Squadra</label>
          <select name="squadra_associa" id="assocSquadra" required disabled>
              <option value="">-- Seleziona una squadra --</option>
          </select>
      </div>

      <div class="form-group">
          <label>Giocatori</label>
          <input type="search" id="assocGiocatoreSearch" placeholder="Digita almeno 2 lettere" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" inputmode="search">
          <div id="assocSearchResults" class="assoc-search-results" aria-live="polite">
              <p class="assoc-empty">Cerca un calciatore per nome o cognome.</p>
          </div>
          <select name="giocatore_associa[]" id="assocGiocatore" required multiple hidden aria-hidden="true"></select>
          <div class="assoc-basket-head">
              <strong>Giocatori da associare</strong>
              <span id="assocSelectedCount" class="assoc-count">0 selezionati</span>
          </div>
          <div id="assocSelectedPlayers" class="assoc-selected-players">
              <p class="assoc-empty">Nessun giocatore selezionato.</p>
          </div>
          <small>Puoi effettuare pi&ugrave; ricerche: i giocatori selezionati restano nella lista fino al salvataggio.</small>
      </div>
      <div class="form-group">
          <label>Foto specifica (opzionale)</label>
          <div class="file-upload">
              <input type="file" name="foto_associazione_upload" id="foto_associazione_upload" accept="image/png,image/jpeg,image/webp,image/gif">
              <button type="button" class="file-btn" data-target="foto_associazione_upload">Scegli immagine</button>
              <span class="file-name" id="foto_associazione_upload_name">Nessun file selezionato</span>
          </div>
          <small>Se non carichi nulla verrà usata la foto del giocatore.</small>
      </div>

      <button type="submit" name="associa_squadra" id="assocSubmitButton" class="btn-primary" disabled>Associa giocatori</button>
  </form>

  <form method="POST" class="admin-form assoc-form assoc-form-edit hidden" enctype="multipart/form-data">
      <?= csrf_field('admin_giocatori') ?>
      <input type="hidden" name="action" value="associazioni">
      <div class="form-group">
          <label>Seleziona Torneo</label>
          <select id="modAssocTorneo" required>
              <option value="">-- Seleziona un torneo --</option>
              <?php foreach ($torneiAssociazioni as $torneoVal): ?>
              <?php
                  $val = htmlspecialchars($torneoVal['id'] ?? $torneoVal['torneo'] ?? $torneoVal['nome'] ?? '');
                  $label = htmlspecialchars($torneoVal['nome'] ?? $torneoVal['torneo'] ?? 'Torneo');
              ?>
              <option value="<?= $val ?>">
                  <?= $label ?>
              </option>
              <?php endforeach; ?>
          </select>
      </div>

      <div class="form-group">
          <label>Seleziona Squadra</label>
          <select id="modAssocSquadra" name="mod_assoc_squadra" required disabled>
              <option value="">-- Seleziona una squadra --</option>
          </select>
      </div>

      <div class="form-group">
          <label>Giocatore</label>
          <select id="modAssocGiocatore" name="mod_assoc_giocatore" required disabled>
              <option value="">-- Seleziona un giocatore --</option>
          </select>
      </div>
      <div class="form-group">
          <label>Ruolo in squadra</label>
          <select id="mod_assoc_ruolo" name="mod_assoc_ruolo">
              <option value="">-- Seleziona un ruolo --</option>
              <option value="Portiere">Portiere</option>
              <option value="Difensore">Difensore</option>
              <option value="Centrocampista">Centrocampista</option>
              <option value="Attaccante">Attaccante</option>
          </select>
      </div>

      <div class="form-group">
          <label><input type="checkbox" name="mod_assoc_capitano" id="mod_assoc_capitano" value="1"> Capitano della squadra</label>
          <small>Un solo capitano per squadra; un giocatore pu&ograve; essere capitano di squadre diverse.</small>
      </div>

      <div class="form-row">
          <div class="form-group half">
              <label>Presenze</label>
              <input type="number" name="mod_assoc_presenze" id="mod_assoc_presenze" min="0" value="0">
          </div>
          <div class="form-group half">
              <label>Reti</label>
              <input type="number" name="mod_assoc_reti" id="mod_assoc_reti" min="0" value="0">
          </div>
      </div>

      <div class="form-row">
          <div class="form-group half">
              <label>Assist</label>
              <input type="number" name="mod_assoc_assist" id="mod_assoc_assist" min="0" value="0">
          </div>
          <div class="form-group half">
              <label>Gialli</label>
              <input type="number" name="mod_assoc_gialli" id="mod_assoc_gialli" min="0" value="0">
          </div>
      </div>

      <div class="form-row">
          <div class="form-group half">
              <label>Rossi</label>
              <input type="number" name="mod_assoc_rossi" id="mod_assoc_rossi" min="0" value="0">
          </div>
          <div class="form-group half">
              <label>Media voti</label>
              <input type="number" name="mod_assoc_media" id="mod_assoc_media" step="0.01" min="0">
          </div>
      </div>

      <div class="form-group">
          <label>Nuova foto (opzionale)</label>
          <div class="file-upload">
              <input type="file" name="mod_assoc_foto_upload" id="mod_assoc_foto_upload" accept="image/png,image/jpeg,image/webp,image/gif">
              <button type="button" class="file-btn" data-target="mod_assoc_foto_upload">Scegli immagine</button>
              <span class="file-name" id="mod_assoc_foto_upload_name">Nessun file selezionato</span>
          </div>
          <small>Lascia vuoto per mantenere la foto attuale.</small>
      </div>

      <div class="form-group checkbox-group">
          <label class="toggle-control">
              <input type="checkbox" name="mod_assoc_remove_foto" id="mod_assoc_remove_foto" value="1">
              <span class="toggle-track">
                  <span class="toggle-thumb"></span>
              </span>
              <span class="toggle-label">Rimuovi foto dalla squadra</span>
          </label>
      </div>

      <button type="submit" name="modifica_associazione" class="btn-primary">Modifica associazione</button>
  </form>

  <form method="POST" class="admin-form assoc-form assoc-form-remove hidden">
      <?= csrf_field('admin_giocatori') ?>
      <input type="hidden" name="action" value="associazioni">
      <input type="hidden" name="dissocia_squadra" value="1">
      <div class="form-group">
          <label>Seleziona Torneo</label>
          <select id="remTorneo" required>
              <option value="">-- Seleziona un torneo --</option>
              <?php foreach ($torneiAssociazioni as $torneoVal): ?>
              <?php
                  $val = htmlspecialchars($torneoVal['id'] ?? $torneoVal['torneo'] ?? $torneoVal['nome'] ?? '');
                  $label = htmlspecialchars($torneoVal['nome'] ?? $torneoVal['torneo'] ?? 'Torneo');
              ?>
              <option value="<?= $val ?>">
                  <?= $label ?>
              </option>
              <?php endforeach; ?>
          </select>
      </div>

      <div class="form-group">
          <label>Seleziona Squadra</label>
          <select name="squadra_rimozione" id="remSquadra" required disabled>
              <option value="">-- Seleziona una squadra --</option>
          </select>
      </div>

      <div class="form-group">
          <label>Giocatori da rimuovere</label>
      </div>

      <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" id="remSelectAll" disabled style="width:auto"> Seleziona tutti</label>
      <div id="remPlayers" style="max-height:320px;overflow:auto" aria-live="polite">Seleziona una squadra.</div>
      <p id="remCount" aria-live="polite">0 giocatori selezionati</p>
      <button type="button" class="btn-danger btn-remove-assoc" disabled>Rimuovi selezionati</button>
  </form>
</section>

<section class="admin-table-section form-elimina hidden">
<h2>Elimina Giocatore</h2>
<input type="text" id="search" placeholder="Cerca (mostrati ultimi 10 creati)" class="search-input" data-all-players="<?= $giocatoriJson ?>">

<table class="admin-table-squadre" id="tabellaGiocatori">
<thead>
<tr>
    <th data-col="nome">Nome</th>
    <th data-col="cognome">Cognome</th>
    <th data-col="ruolo">Ruolo</th>
    <th>Azioni</th>
</tr>
</thead>
<tbody>
<?php if (!empty($giocatoriElimina)): ?>
    <?php foreach ($giocatoriElimina as $row): ?>
    <tr>
        <td><?= htmlspecialchars($row['nome']) ?></td>
        <td><?= htmlspecialchars($row['cognome']) ?></td>
        <td><?= htmlspecialchars($row['ruolo']) ?></td>
        <td>
            <button type="button"
                    class="btn-danger btn-delete"
                    data-id="<?= $row['id'] ?>"
                    data-name="<?= htmlspecialchars($row['nome'] . ' ' . $row['cognome']) ?>">
                Elimina
            </button>
        </td>
    </tr>
    <?php endforeach; ?>
<?php else: ?>
    <tr><td colspan="4">Nessun giocatore disponibile.</td></tr>
<?php endif; ?>
</tbody>
</table>
<small>Per altri giocatori usa la ricerca: digita il nome/cognome e scorri i risultati filtrati (max 10 mostrati).</small>
</section>

</section>
</main>


<?php
$playerTeamConflicts = $_SESSION['player_team_conflicts'] ?? [];
unset($_SESSION['player_team_conflicts']);
?>
<?php if (!empty($playerTeamConflicts)): ?>
<dialog id="playerTeamConflictDialog" aria-labelledby="playerTeamConflictTitle"
    style="border:2px solid #b91c1c;border-radius:14px;background:#fef2f2;color:#991b1b;max-width:min(520px,85vw);padding:24px;">
    <h3 id="playerTeamConflictTitle">Giocatore già presente</h3>
    <?php foreach ($playerTeamConflicts as $conflict): ?>
        <p><?= htmlspecialchars($conflict, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endforeach; ?>
    <form method="dialog"><button autofocus type="submit" class="btn-danger">Chiudi</button></form>
</dialog>
<script>document.getElementById('playerTeamConflictDialog').showModal();</script>
<?php endif; ?>

<div class="modal-overlay hidden" id="confirmModal">
    <div class="modal-window">
        <h3>Confermi eliminazione?</h3>
        <p id="confirmMessage">Sei sicuro di voler eliminare questo giocatore?</p>
        <div class="modal-actions">
            <button type="button" class="btn-secondary" id="cancelDeleteBtn">Annulla</button>
            <button type="button" class="btn-danger" id="confirmDeleteBtn">Elimina</button>
        </div>
    </div>
</div>

<form method="POST" id="deletePlayerForm" class="hidden">
    <?= csrf_field('admin_giocatori') ?>
    <input type="hidden" name="elimina" id="deletePlayerInput" value="">
</form>

<div class="modal-overlay hidden" id="removeAssocModal">
    <div class="modal-window">
        <h3>Rimuovere l'associazione?</h3>
        <p id="removeAssocMessage">Confermi di voler rimuovere il giocatore da questa squadra?</p>
        <div class="modal-actions">
            <button type="button" class="btn-secondary" id="cancelRemoveAssoc">Annulla</button>
            <button type="button" class="btn-danger" id="confirmRemoveAssoc">Rimuovi</button>
        </div>
    </div>
</div>

<div id="footer-container"></div>


<!-- ÃƒÂ¢Ã…â€œÃ¢â‚¬Â¦ SCRIPTS -->
<script>
const selectAzione = document.getElementById('azione');
const currentActionInput = document.getElementById('currentAction');
const formCrea = document.querySelector('.form-crea');
const duplicateDialog = document.createElement('dialog');
duplicateDialog.className = 'player-duplicate-dialog';
duplicateDialog.setAttribute('aria-labelledby', 'playerDuplicateTitle');
duplicateDialog.setAttribute('aria-describedby', 'playerDuplicateDescription');
duplicateDialog.innerHTML = `
    <form method="dialog" class="player-duplicate-content">
        <div class="player-duplicate-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="7" r="3"></circle><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 4a3 3 0 0 1 0 6M21 20v-2a6 6 0 0 0-3-5.2"></path>
            </svg>
        </div>
        <h2 id="playerDuplicateTitle">Giocatore già presente</h2>
        <p id="playerDuplicateDescription"></p>
        <div class="player-duplicate-actions">
            <button type="submit" value="cancel" autofocus>Annulla</button>
            <button type="submit" value="continue">Continua</button>
        </div>
    </form>
`;
document.body.appendChild(duplicateDialog);
let checkingDuplicate = false;
formCrea.addEventListener('submit', async event => {
    if (formCrea.elements.conferma_omonimo.value === '1') return;
    event.preventDefault();
    if (checkingDuplicate) return;
    checkingDuplicate = true;
    const submitter = event.submitter;
    try {
        const data = new FormData(formCrea);
        data.delete('foto_upload');
        data.set('crea', '1');
        data.set('verifica_omonimo', '1');
        const response = await fetch(formCrea.action, {method: 'POST', body: data});
        if (!response.ok) throw new Error('Verifica non disponibile');
        const result = await response.json();
        if (typeof result.duplicate !== 'boolean') throw new Error('Risposta non valida');
        if (result.duplicate) {
            duplicateDialog.querySelector('p').textContent = `Il giocatore ${formCrea.elements.nome.value.trim()} ${formCrea.elements.cognome.value.trim()} già esiste, sei sicuro di volerlo creare?`;
            const proceed = new Promise(resolve => duplicateDialog.addEventListener('close', () => resolve(duplicateDialog.returnValue === 'continue'), {once: true}));
            duplicateDialog.returnValue = 'cancel';
            duplicateDialog.showModal();
            duplicateDialog.querySelector('[value="cancel"]').focus();
            if (!await proceed) return;
        }
        formCrea.elements.conferma_omonimo.value = '1';
        formCrea.requestSubmit(submitter);
    } catch (error) {
        window.alert('Impossibile verificare gli omonimi. Riprova.');
    } finally {
        checkingDuplicate = false;
        formCrea.elements.conferma_omonimo.value = '0';
    }
});

const formModifica = document.querySelector('.form-modifica');
const formElimina = document.querySelector('.form-elimina');
const formAssociazioni = document.querySelector('.form-associazioni');
const formGolExtra = document.querySelector('.form-gol-extra');
const formSostituisci = document.querySelector('.form-sostituisci');
const formImport = document.querySelector('.form-import');
const duplicateAlert = document.getElementById('duplicateAlert');
const assocAlert = document.getElementById('assocAlert');
const goalExtraSavedAlert = document.getElementById('goalExtraSavedAlert');
const goalExtraDeletedAlert = document.getElementById('goalExtraDeletedAlert');
const goalExtraErrorAlert = document.getElementById('goalExtraErrorAlert');

function mostraSezione(val) {
    [formCrea, formModifica, formElimina, formAssociazioni, formGolExtra, formImport, formSostituisci].forEach(f => f && f.classList.add('hidden'));
    if (val === 'sostituisci' && formSostituisci) formSostituisci.classList.remove('hidden');
    if (val === 'import' && formImport) formImport.classList.remove('hidden');
    if (val === 'crea' && formCrea) formCrea.classList.remove('hidden');
    if (val === 'modifica' && formModifica) formModifica.classList.remove('hidden');
    if (val === 'elimina' && formElimina) formElimina.classList.remove('hidden');
    if (val === 'associazioni' && formAssociazioni) formAssociazioni.classList.remove('hidden');
    if (val === 'gol_extra' && formGolExtra) formGolExtra.classList.remove('hidden');
    if (currentActionInput) currentActionInput.value = val;
    if (selectAzione) selectAzione.value = val;
}

const replacementTeams = <?= json_encode($goalExtraTeamMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const replacementTournament = document.getElementById('replacementTournament');
const replacementTeam = document.getElementById('replacementTeam');
const replacementNew = document.getElementById('replacementNew');
const replacementCandidates = document.createElement('div');
replacementCandidates.className = 'replacement-roster';
replacementCandidates.setAttribute('role', 'group');
replacementCandidates.setAttribute('aria-label', 'Giocatore sostituto');
replacementNew.after(replacementCandidates);
replacementNew.hidden = true;
replacementNew.required = false;
const replacementRoster = document.getElementById('replacementRoster');
const replacementRosterSearch = document.getElementById('replacementRosterSearch');
const replacementRosterCount = document.getElementById('replacementRosterCount');
const replacementTeamCatalog = new Map();
const replacementMembers = [];
Object.entries(replacementTeams).forEach(([id, teams]) => teams.forEach(t => {
    replacementTeamCatalog.set(String(t.id), t);
    replacementMembers.push({...t, playerId: id});
}));
[...new Set([...replacementTeamCatalog.values()].map(t => t.torneo))]
    .sort((a,b) => a.localeCompare(b)).forEach(t => replacementTournament.add(new Option(t,t)));
let replacementRosterPlayers = [];
function renderReplacementRoster() {
    const query = replacementRosterSearch.value.trim().toLocaleLowerCase();
    let visible = 0;
    replacementRoster.querySelectorAll('.replacement-player').forEach(row => {
        row.hidden = !row.dataset.search.includes(query);
        row.style.display = row.hidden ? 'none' : '';
        if (!row.hidden) visible++;
    });
    replacementRosterCount.textContent = replacementTeam.value
        ? visible + ' di ' + replacementRosterPlayers.length + ' giocatori'
        : 'Seleziona prima torneo e squadra.';
}
function refreshReplacementRoster() {
    replacementRoster.replaceChildren();
    replacementRosterPlayers = replacementMembers.filter(p => String(p.id) === replacementTeam.value)
        .sort((a,b) => a.giocatore.localeCompare(b.giocatore));
    replacementRosterSearch.value = '';
    replacementRosterSearch.disabled = !replacementTeam.value;
    replacementRosterPlayers.forEach(p => {
        const row = document.createElement('label');
        row.className = 'replacement-player';
        row.dataset.search = p.giocatore.toLocaleLowerCase();
        const radio = document.createElement('input');
        radio.type = 'radio'; radio.name = 'uscente_id'; radio.value = p.playerId; radio.required = true;
        const name = document.createElement('span');
        name.className = 'replacement-player-name'; name.textContent = p.giocatore;
        const badges = document.createElement('span'); badges.className = 'replacement-badges';
        if (p.capitano) {
            const badge = document.createElement('span'); badge.className = 'replacement-badge';
            badge.textContent = 'Capitano'; badges.append(badge);
        }
        if (p.portiere) {
            const badge = document.createElement('span'); badge.className = 'replacement-badge goalkeeper';
            badge.textContent = 'Portiere'; badges.append(badge);
        }
        row.append(radio, createAssocPlayerPhoto({foto: p.foto, nome: p.giocatore, cognome: ''}), name, badges); replacementRoster.append(row);
    });
    renderReplacementRoster();
    filterReplacementPlayers();
}
function filterReplacementPlayers() {
    const query = document.getElementById('replacementSearch').value.toLocaleLowerCase();
    [...replacementNew.options].forEach(o => {
        const member = (replacementTeams[o.value] || []).some(t => String(t.id) === replacementTeam.value);
        o.disabled = !!o.value && member;
        o.hidden = !!o.value && (member || !o.text.toLocaleLowerCase().includes(query));
    });
    if (replacementNew.selectedOptions[0]?.disabled || replacementNew.selectedOptions[0]?.hidden) replacementNew.value = '';
    replacementCandidates.replaceChildren();
    [...replacementNew.options].filter(o => o.value && !o.disabled && !o.hidden).forEach(option => {
        const row = document.createElement('label');
        row.className = 'replacement-player';
        const radio = document.createElement('input');
        radio.type = 'radio';
        radio.name = 'replacement_candidate';
        radio.value = option.value;
        radio.required = true;
        radio.checked = replacementNew.value === option.value;
        radio.addEventListener('change', () => { replacementNew.value = option.value; });
        const name = document.createElement('span');
        name.className = 'replacement-player-name';
        name.textContent = option.text;
        row.append(radio, createAssocPlayerPhoto({foto: option.dataset.photo, nome: option.text, cognome: ''}), name);
        replacementCandidates.append(row);
    });
    if (!replacementCandidates.childElementCount) {
        const empty = document.createElement('p');
        empty.className = 'assoc-empty';
        empty.textContent = 'Nessun sostituto trovato.';
        replacementCandidates.append(empty);
    }
}
replacementTournament.addEventListener('change', () => {
    replacementTeam.replaceChildren(new Option('-- Seleziona squadra --', ''));
    [...replacementTeamCatalog].filter(([,t]) => t.torneo === replacementTournament.value)
        .sort((a,b) => a[1].squadra.localeCompare(b[1].squadra))
        .forEach(([id,t]) => replacementTeam.add(new Option(t.squadra,id)));
    replacementTeam.disabled = !replacementTournament.value;
    refreshReplacementRoster();
});
replacementTeam.addEventListener('change', refreshReplacementRoster);
replacementRosterSearch.addEventListener('input', renderReplacementRoster);
document.getElementById('replacementSearch').addEventListener('input', filterReplacementPlayers);
// Le funzioni per le foto vengono definite nello script successivo.
document.addEventListener('DOMContentLoaded', filterReplacementPlayers);
document.getElementById('replacementForm').addEventListener('submit', e => {
    const selected = replacementRoster.querySelector('input:checked');
    if (!selected) { e.preventDefault(); replacementRoster.focus(); return; }
    const oldName = replacementRosterPlayers.find(p => p.playerId === selected.value)?.giocatore;
    if (!replacementNew.value) { e.preventDefault(); document.getElementById('replacementSearch').focus(); return; }
    const newName = replacementNew.selectedOptions[0]?.text;
    if (!confirm(`Sostituire ${oldName} con ${newName} nella squadra selezionata e in tutti i suoi referti precedenti, mantenendo le statistiche?`)) e.preventDefault();
});

const initialAction = currentActionInput?.value || selectAzione?.value || 'crea';
mostraSezione(initialAction);
function dismissAlerts() {
    [duplicateAlert, assocAlert, goalExtraSavedAlert, goalExtraDeletedAlert, goalExtraErrorAlert].forEach(alertEl => {
        if (alertEl && alertEl.parentElement) {
            alertEl.parentElement.removeChild(alertEl);
        }
    });
}

function resetModificaGiocatoreForm() {
    if (searchGiocatoreInput) {
        searchGiocatoreInput.value = "";
    }
    if (selectGiocatore) {
        Array.from(selectGiocatore.options).forEach(opt => {
            opt.hidden = false;
        });
        selectGiocatore.value = "";
    }
    const fields = [
        "mod_nome",
        "mod_cognome",
        "mod_ruolo",
        "mod_presenze",
        "mod_reti",
        "mod_gialli",
        "mod_rossi",
        "mod_media"
    ];
    fields.forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = "";
    });
    const fotoInput = document.getElementById("foto_upload_mod");
    if (fotoInput) fotoInput.value = "";
    const fotoLabel = document.getElementById("foto_upload_mod_name");
    if (fotoLabel) fotoLabel.textContent = "Nessun file selezionato";
}

function clearAlertParam(param) {
    try {
        const url = new URL(window.location.href);
        if (url.searchParams.has(param)) {
            url.searchParams.delete(param);
            const newUrl = url.pathname + (url.search ? url.search : '') + url.hash;
            window.history.replaceState({}, document.title, newUrl);
        }
    } catch (err) {
        console.warn('Impossibile aggiornare URL:', err);
    }
}

if (duplicateAlert) {
    clearAlertParam('duplicate');
}
if (assocAlert) {
    clearAlertParam('assoc_exists');
}
if (goalExtraSavedAlert) {
    clearAlertParam('goal_extra_saved');
}
if (goalExtraDeletedAlert) {
    clearAlertParam('goal_extra_deleted');
}
if (goalExtraErrorAlert) {
    clearAlertParam('goal_extra_error');
}

selectAzione.addEventListener('change', e => {
    mostraSezione(e.target.value);
    dismissAlerts();
    resetModificaGiocatoreForm();
});
</script>

<script>
const searchGiocatoreInput = document.getElementById("searchGiocatore");
const selectGiocatore = document.getElementById("selectGiocatore");
const searchEliminaInput = document.getElementById("search");
const tabellaGiocatori = document.getElementById("tabellaGiocatori");
const confirmModal = document.getElementById("confirmModal");
const confirmMessage = document.getElementById("confirmMessage");
const confirmDeleteBtn = document.getElementById("confirmDeleteBtn");
const cancelDeleteBtn = document.getElementById("cancelDeleteBtn");
const removeAssocModal = document.getElementById("removeAssocModal");
const removeAssocMessage = document.getElementById("removeAssocMessage");
const confirmRemoveAssocBtn = document.getElementById("confirmRemoveAssoc");
const cancelRemoveAssocBtn = document.getElementById("cancelRemoveAssoc");
let pendingDeleteId = null;
let pendingDeleteName = "";

const assocTorneo = document.getElementById("assocTorneo");
const assocSquadra = document.getElementById("assocSquadra");
const assocGiocatore = document.getElementById("assocGiocatore");
const assocGiocatoreSearch = document.getElementById("assocGiocatoreSearch");
const assocSearchResults = document.getElementById("assocSearchResults");
const assocSelectedPlayers = document.getElementById("assocSelectedPlayers");
const assocSelectedCount = document.getElementById("assocSelectedCount");
const assocSubmitButton = document.getElementById("assocSubmitButton");
const assocCapitano = document.getElementById("capitano_associa");
const remTorneo = document.getElementById("remTorneo");
const remSquadra = document.getElementById("remSquadra");
const remPlayers = document.getElementById("remPlayers");
const remSelectAll = document.getElementById("remSelectAll");
let remLoadVersion = 0;
function selectedRemovalPlayers() {
    return Array.from(remPlayers.querySelectorAll('input:checked'));
}
function updateRemovalSelection() {
    const count = selectedRemovalPlayers().length;
    const total = remPlayers.querySelectorAll('input').length;
    document.getElementById('remCount').textContent = `${count} giocatori selezionati`;
    remSelectAll.disabled = total === 0;
    remSelectAll.checked = total > 0 && count === total;
    remSelectAll.indeterminate = count > 0 && count < total;
    document.querySelector('.btn-remove-assoc').disabled = count === 0;
}
function resetRemovalPlayers(message = 'Seleziona una squadra.') {
    remLoadVersion++;
    remPlayers.textContent = message;
    updateRemovalSelection();
}
remPlayers.addEventListener('change', updateRemovalSelection);
remSelectAll.addEventListener('change', () => {
    remPlayers.querySelectorAll('input').forEach(input => input.checked = remSelectAll.checked);
    updateRemovalSelection();
});
const modAssocTorneo = document.getElementById("modAssocTorneo");
const modAssocSquadra = document.getElementById("modAssocSquadra");
const modAssocGiocatore = document.getElementById("modAssocGiocatore");
const modAssocPresenze = document.getElementById("mod_assoc_presenze");
const modAssocReti = document.getElementById("mod_assoc_reti");
const modAssocAssist = document.getElementById("mod_assoc_assist");
const modAssocGialli = document.getElementById("mod_assoc_gialli");
const modAssocRossi = document.getElementById("mod_assoc_rossi");
const modAssocMedia = document.getElementById("mod_assoc_media");
const modAssocRemoveFoto = document.getElementById("mod_assoc_remove_foto");
const modAssocCapitano = document.getElementById("mod_assoc_capitano");
const modAssocRuolo = document.getElementById("mod_assoc_ruolo");
const ruoloAssocia = document.getElementById("ruolo_associa");
const assocOperationSelect = document.getElementById("assocOperation");
const assocOpParam = (document.getElementById("assocOpParam")?.value || "").trim();
const goalExtraPlayer = document.getElementById("goalExtraPlayer");
const goalExtraTeam = document.getElementById("goalExtraTeam");
const goalExtraTeamMapRaw = document.getElementById("goalExtraTeamMap")?.value || "{}";
const assocFormAdd = document.querySelector(".assoc-form-add");
const assocFormEdit = document.querySelector(".assoc-form-edit");
const assocFormRemove = document.querySelector(".assoc-form-remove");
const removeAssocButtons = document.querySelectorAll(".btn-remove-assoc");
const ASSOC_OP_KEY = "tos_assoc_op";
const ADD_ASSOC_STATE_KEYS = {
    torneo: "tos_add_assoc_torneo",
    squadra: "tos_add_assoc_squadra",
};
const MOD_ASSOC_STATE_KEYS = {
    torneo: "tos_mod_assoc_torneo",
    squadra: "tos_mod_assoc_squadra",
    giocatore: "tos_mod_assoc_giocatore",
};
const allPlayersDataEl = document.getElementById("search");
let allPlayers = [];
try {
    allPlayers = JSON.parse(allPlayersDataEl?.getAttribute("data-all-players") || "[]") || [];
} catch (e) {
    allPlayers = [];
}
let goalExtraTeamMap = {};
try {
    goalExtraTeamMap = JSON.parse(goalExtraTeamMapRaw) || {};
} catch (e) {
    goalExtraTeamMap = {};
}
let assocAvailablePlayers = [];
const assocSelectedPlayersMap = new Map();
let assocSearchTimer = null;
let assocSearchController = null;

const API_SQUADRE_TORNEO = "/api/get_squadre_torneo.php";
const API_GIOCATORI_SQUADRA = "/api/get_giocatori_squadra.php";
const API_SEARCH_GIOCATORI_ASSOC = "/api/search_giocatori_associazione.php";

function isPortiereRuolo(ruolo) {
    const r = (ruolo || "").toLowerCase().trim();
    return r.includes("portiere") || r === "gk" || r === "p";
}

function buildPlayerLabel(player = {}, order = "nome") {
    const nome = player.nome || "";
    const cognome = player.cognome || "";
    const base = order === "cognome"
        ? `${cognome} ${nome}`.trim()
        : `${nome} ${cognome}`.trim();
    const suffix = isPortiereRuolo(player.ruolo) ? " (GK)" : "";
    return `${base}${suffix}`;
}

function resetSelect(select, placeholder, disable = true) {
    if (!select) return;
    const isMultiple = !!select.multiple;
    const placeholderAttr = isMultiple ? ' value="" disabled' : ' value=""';
    select.innerHTML = placeholder ? `<option${placeholderAttr}>${placeholder}</option>` : "";
    select.disabled = disable;
    if (isMultiple) {
        select.selectedIndex = -1;
    }
}

function clearModAssocStatsFields() {
    if (!modAssocPresenze) return;
    const fields = [modAssocPresenze, modAssocReti, modAssocAssist, modAssocGialli, modAssocRossi];
    fields.forEach(field => {
        if (field) field.value = "0";
    });
    if (modAssocMedia) modAssocMedia.value = "";
    if (modAssocRemoveFoto) modAssocRemoveFoto.checked = false;
    if (modAssocCapitano) modAssocCapitano.checked = false;
    if (modAssocRuolo) modAssocRuolo.value = "";
}

function populateModAssocStatsFromOption(option) {
    if (!option || !modAssocPresenze) {
        clearModAssocStatsFields();
        return;
    }
    const ds = option.dataset;
    if (modAssocPresenze) modAssocPresenze.value = ds.presenze ?? "0";
    if (modAssocReti) modAssocReti.value = ds.reti ?? "0";
    if (modAssocAssist) modAssocAssist.value = ds.assist ?? "0";
    if (modAssocGialli) modAssocGialli.value = ds.gialli ?? "0";
    if (modAssocRossi) modAssocRossi.value = ds.rossi ?? "0";
    if (modAssocMedia) modAssocMedia.value = ds.media ?? "";
    if (modAssocRemoveFoto) modAssocRemoveFoto.checked = false;
    if (modAssocCapitano) modAssocCapitano.checked = ds.captain === "1";
    if (modAssocRuolo) modAssocRuolo.value = ds.ruolo || "";
}

function populateGoalExtraTeams() {
    if (!goalExtraTeam) return;

    const playerId = String(goalExtraPlayer?.value || "");
    goalExtraTeam.innerHTML = '<option value="">Nessuna squadra / solo totale giocatore</option>';
    goalExtraTeam.disabled = false;

    const teams = Array.isArray(goalExtraTeamMap[playerId]) ? goalExtraTeamMap[playerId] : [];
    teams.forEach(team => {
        const opt = document.createElement("option");
        opt.value = team.id;
        opt.textContent = team.label || `Squadra #${team.id}`;
        goalExtraTeam.appendChild(opt);
    });
}

async function loadSquadre(select, torneo, placeholder = "-- Seleziona una squadra --") {
    resetSelect(select, placeholder);
    if (!select || !torneo) return [];

    try {
        const res = await fetch(`${API_SQUADRE_TORNEO}?torneo=${encodeURIComponent(torneo)}`);
        const data = await res.json();
        if (!Array.isArray(data) || !data.length) return [];

        data.sort((a, b) => {
            const nameA = (a.nome || '').toLowerCase();
            const nameB = (b.nome || '').toLowerCase();
            return nameA.localeCompare(nameB);
        });

        select.disabled = false;
        select.innerHTML = placeholder ? `<option value="">${placeholder}</option>` : "";
        data.forEach(s => {
            const opt = document.createElement("option");
            opt.value = s.id;
            opt.textContent = s.nome;
            select.appendChild(opt);
        });
        return data;
    } catch (err) {
        console.error("Errore nel caricamento squadre:", err);
        return [];
    }
}

async function loadGiocatori(select, squadraId, torneo, placeholder = "-- Seleziona un giocatore --") {
    resetSelect(select, placeholder);
    if (!select || !squadraId) return [];

    try {
        const res = await fetch(`${API_GIOCATORI_SQUADRA}?squadra_id=${squadraId}&torneo=${encodeURIComponent(torneo || "")}`);
        const data = await res.json();
        if (!Array.isArray(data) || !data.length) return [];

        select.disabled = false;
        select.innerHTML = placeholder ? `<option value="">${placeholder}</option>` : "";
        data.forEach(g => {
            const opt = document.createElement("option");
            opt.value = g.id;
            opt.textContent = buildPlayerLabel(g, "nome");
            if (typeof g.presenze !== "undefined") opt.dataset.presenze = g.presenze;
            if (typeof g.reti !== "undefined") opt.dataset.reti = g.reti;
            if (typeof g.assist !== "undefined") opt.dataset.assist = g.assist;
            if (typeof g.gialli !== "undefined") opt.dataset.gialli = g.gialli;
            if (typeof g.rossi !== "undefined") opt.dataset.rossi = g.rossi;
            if (typeof g.media_voti !== "undefined" && g.media_voti !== null) {
                opt.dataset.media = g.media_voti;
            } else {
                delete opt.dataset.media;
            }
            if (typeof g.is_captain !== "undefined") {
                opt.dataset.captain = String(g.is_captain);
            }
            if (typeof g.ruolo !== "undefined") {
                opt.dataset.ruolo = g.ruolo;
            }
            select.appendChild(opt);
        });
        return data;
    } catch (err) {
        console.error("Errore nel caricamento giocatori:", err);
        return [];
    }
}

async function fetchGiocatoriAssociatiIds(squadraId) {
    if (!squadraId) return [];
    try {
        const res = await fetch(`${API_GIOCATORI_SQUADRA}?squadra_id=${squadraId}`);
        const data = await res.json();
        if (!Array.isArray(data)) return [];
        return data.map(p => String(p.id));
    } catch (err) {
        console.error("Errore nel recupero giocatori associati:", err);
        return [];
    }
}

function updateCaptainAvailability() {
    return;
}

async function aggiornaGiocatoriDisponibiliPerAssociazione() {
    assocAvailablePlayers = [];
    clearAssocSelection();
    await searchAssocGiocatori(assocGiocatoreSearch?.value || "");
}

function createAssocEmpty(text) {
    const p = document.createElement("p");
    p.className = "assoc-empty";
    p.textContent = text;
    return p;
}

function syncAssocHiddenSelect() {
    if (!assocGiocatore) return;
    assocGiocatore.innerHTML = "";
    assocSelectedPlayersMap.forEach(player => {
        const option = document.createElement("option");
        option.value = player.id;
        option.textContent = buildPlayerLabel(player, "cognome");
        option.selected = true;
        assocGiocatore.appendChild(option);
    });
    assocGiocatore.disabled = assocSelectedPlayersMap.size === 0;
    if (assocSubmitButton) {
        const count = assocSelectedPlayersMap.size;
        assocSubmitButton.disabled = count === 0 || !assocSquadra?.value;
        assocSubmitButton.textContent = count === 1 ? "Associa 1 giocatore" : `Associa ${count} giocatori`;
    }
    if (assocSelectedCount) {
        const count = assocSelectedPlayersMap.size;
        assocSelectedCount.textContent = count === 1 ? "1 selezionato" : `${count} selezionati`;
    }
    updateCaptainAvailability();
}

function createAssocPlayerPhoto(player) {
    const photo = document.createElement("img");
    photo.src = player.foto || "/img/giocatori/Unknown.jpg";
    photo.alt = "Foto di " + buildPlayerLabel(player, "cognome");
    photo.width = 44;
    photo.height = 44;
    photo.loading = "lazy";
    photo.style.cssText = "object-fit:cover;border-radius:50%;flex-shrink:0";
    photo.addEventListener("error", () => { photo.src = "/img/giocatori/Unknown.jpg"; }, {once: true});
    return photo;
}

function renderAssocSelectedPlayers() {
    if (!assocSelectedPlayers) return;
    assocSelectedPlayers.innerHTML = "";
    if (!assocSelectedPlayersMap.size) {
        assocSelectedPlayers.appendChild(createAssocEmpty("Nessun giocatore selezionato."));
        syncAssocHiddenSelect();
        return;
    }
    assocSelectedPlayersMap.forEach(player => {
        const row = document.createElement("div");
        row.className = "assoc-selected-player";
        const copy = document.createElement("div");
        copy.className = "assoc-player-copy";
        const name = document.createElement("span");
        name.className = "assoc-player-name";
        name.textContent = buildPlayerLabel(player, "cognome");
        const meta = document.createElement("span");
        meta.className = "assoc-player-meta";
        meta.textContent = player.ruolo ? `Ruolo registrato: ${player.ruolo}` : "Ruolo non impostato";
        copy.append(name, meta);
        const settings = document.createElement("div");
        settings.className = "assoc-player-settings";
        const role = document.createElement("select");
        role.className = "assoc-player-role";
        role.setAttribute("aria-label", "Ruolo in squadra");
        role.name = `ruolo_associa_player[${player.id}]`;
        role.dataset.playerRole = player.id;
        ["", "Portiere", "Difensore", "Centrocampista", "Attaccante"].forEach(value => {
            const option = document.createElement("option");
            option.value = value;
            option.textContent = value || "-- Ruolo --";
            role.appendChild(option);
        });
        role.value = player._assocRole ?? (isPortiereRuolo(player.ruolo) ? "Portiere" : "");
        const captain = document.createElement("label");
        captain.className = "assoc-captain-choice";
        const captainRadio = document.createElement("input");
        captainRadio.type = "checkbox";
        captainRadio.name = "capitano_associa_player";
        captainRadio.value = player.id;
        captainRadio.dataset.playerCaptain = player.id;
        captainRadio.checked = Boolean(player._assocCaptain);
        captain.append(captainRadio, document.createTextNode("Capitano"));
        const remove = document.createElement("button");
        remove.type = "button";
        remove.className = "assoc-remove-player";
        remove.dataset.playerId = player.id;
        remove.textContent = "Rimuovi";
        settings.append(role, captain, remove);
        row.append(createAssocPlayerPhoto(player), copy, settings);
        assocSelectedPlayers.appendChild(row);
    });
    syncAssocHiddenSelect();
}

function clearAssocSelection() {
    assocSelectedPlayersMap.clear();
    renderAssocSelectedPlayers();
}

function renderAssocGiocatori(term = "") {
    if (!assocSearchResults) return;
    const normalized = (term || "").trim().toLowerCase();
    assocSearchResults.innerHTML = "";
    if (normalized.length < 2) {
        assocSearchResults.appendChild(createAssocEmpty("Digita almeno 2 lettere per cercare."));
        return;
    }
    const filteredPlayers = assocAvailablePlayers.filter(player => {
        const label = buildPlayerLabel(player, "cognome").toLowerCase();
        return label.includes(normalized) || String(player.id) === normalized;
    }).slice(0, 30);

    filteredPlayers.forEach(player => {
        const row = document.createElement("div");
        row.className = "assoc-player-result";
        const copy = document.createElement("div");
        copy.className = "assoc-player-copy";
        const name = document.createElement("span");
        name.className = "assoc-player-name";
        name.textContent = buildPlayerLabel(player, "cognome");
        const meta = document.createElement("span");
        meta.className = "assoc-player-meta";
        meta.textContent = player.ruolo || "Ruolo non impostato";
        copy.append(name, meta);
        const add = document.createElement("button");
        add.type = "button";
        add.className = "assoc-add-player";
        add.dataset.playerId = player.id;
        add.disabled = assocSelectedPlayersMap.has(String(player.id));
        add.textContent = add.disabled ? "Aggiunto" : "+ Aggiungi";
        row.append(createAssocPlayerPhoto(player), copy, add);
        assocSearchResults.appendChild(row);
    });

    if (!filteredPlayers.length) {
        assocSearchResults.appendChild(createAssocEmpty("Nessun giocatore trovato."));
    }
}

function filterAssocGiocatori(term) {
    if (assocSearchTimer) window.clearTimeout(assocSearchTimer);
    assocSearchTimer = window.setTimeout(() => searchAssocGiocatori(term), 280);
}

async function searchAssocGiocatori(term = "") {
    const normalized = String(term || "").trim();
    if (normalized.length < 2) {
        assocAvailablePlayers = [];
        renderAssocGiocatori(normalized);
        return;
    }
    if (!assocSquadra?.value) {
        assocAvailablePlayers = [];
        if (assocSearchResults) {
            assocSearchResults.innerHTML = "";
            assocSearchResults.appendChild(createAssocEmpty("Seleziona prima una squadra."));
        }
        return;
    }
    if (assocSearchController) assocSearchController.abort();
    assocSearchController = new AbortController();
    if (assocSearchResults) {
        assocSearchResults.innerHTML = "";
        assocSearchResults.appendChild(createAssocEmpty("Ricerca in corso..."));
    }
    try {
        const url = `${API_SEARCH_GIOCATORI_ASSOC}?q=${encodeURIComponent(normalized)}&squadra_id=${encodeURIComponent(assocSquadra.value)}`;
        const response = await fetch(url, {signal: assocSearchController.signal});
        const data = await response.json();
        if (!response.ok || !Array.isArray(data)) throw new Error(data?.error || "Ricerca non disponibile");
        assocAvailablePlayers = data;
        renderAssocGiocatori(normalized);
    } catch (error) {
        if (error.name === "AbortError") return;
        assocAvailablePlayers = [];
        if (assocSearchResults) {
            assocSearchResults.innerHTML = "";
            assocSearchResults.appendChild(createAssocEmpty("Errore durante la ricerca."));
        }
    }
}

function filterGiocatori(term) {
    if (!selectGiocatore) return;
    const normalized = term.trim().toLowerCase();
    const options = Array.from(selectGiocatore.options);
    let firstVisible = "";
    options.forEach(opt => {
        if (!opt.value) {
            opt.hidden = false;
            return;
        }
        const text = opt.textContent.toLowerCase();
        const match = normalized === "" || text.includes(normalized);
        opt.hidden = !match;
        if (match && !firstVisible) {
            firstVisible = opt.value;
        }
    });
    if (normalized) {
        selectGiocatore.value = firstVisible || "";
    } else {
        selectGiocatore.value = "";
    }
}

searchGiocatoreInput?.addEventListener("input", e => filterGiocatori(e.target.value));

function saveAssocOperation(val) {
    try {
        localStorage.setItem(ASSOC_OP_KEY, val || "");
    } catch (err) {
        console.warn("Impossibile salvare operazione associazione:", err);
    }
}

function restoreAssocOperation(forced) {
    const op = (forced || "aggiungi").trim() || "aggiungi";
    if (assocOperationSelect) {
        assocOperationSelect.value = op;
    }
    return op;
}

function saveAddAssocState(torneoVal, squadraVal) {
    try {
        if (torneoVal !== undefined) localStorage.setItem(ADD_ASSOC_STATE_KEYS.torneo, torneoVal || "");
        if (squadraVal !== undefined) localStorage.setItem(ADD_ASSOC_STATE_KEYS.squadra, squadraVal || "");
    } catch (err) {
        console.warn("Impossibile salvare stato creazione associazione:", err);
    }
}

async function restoreAddAssocState() {
    if (!assocTorneo || !assocSquadra) return;

    let savedTorneo = "";
    let savedSquadra = "";
    try {
        savedTorneo = localStorage.getItem(ADD_ASSOC_STATE_KEYS.torneo) || "";
        savedSquadra = localStorage.getItem(ADD_ASSOC_STATE_KEYS.squadra) || "";
    } catch (err) {
        return;
    }

    if (!savedTorneo) return;

    const torneoExists = Array.from(assocTorneo.options || []).some(o => o.value === savedTorneo);
    if (!torneoExists) {
        saveAddAssocState("", "");
        return;
    }

    assocTorneo.value = savedTorneo;
    const squadre = await loadSquadre(assocSquadra, savedTorneo);

    if (savedSquadra && Array.isArray(squadre) && squadre.some(s => String(s.id) === String(savedSquadra))) {
        assocSquadra.value = savedSquadra;
    } else if (savedSquadra) {
        saveAddAssocState(savedTorneo, "");
    }

    if (assocGiocatoreSearch) assocGiocatoreSearch.value = "";
    await aggiornaGiocatoriDisponibiliPerAssociazione();
}

function saveModAssocState(torneoVal, squadraVal, giocatoreVal) {
    try {
        if (torneoVal !== undefined) localStorage.setItem(MOD_ASSOC_STATE_KEYS.torneo, torneoVal || "");
        if (squadraVal !== undefined) localStorage.setItem(MOD_ASSOC_STATE_KEYS.squadra, squadraVal || "");
        if (giocatoreVal !== undefined) localStorage.setItem(MOD_ASSOC_STATE_KEYS.giocatore, giocatoreVal || "");
    } catch (err) {
        console.warn("Impossibile salvare stato modifica associazione:", err);
    }
}

async function restoreModAssocState(forcedOp = "") {
    if (!modAssocTorneo || !modAssocSquadra || !modAssocGiocatore) return;
    const forced = (forcedOp || "").trim();
    if (forced !== "modifica") {
        return;
    }

    let savedTorneo = "";
    let savedSquadra = "";
    let savedGiocatore = "";
    try {
        savedTorneo = localStorage.getItem(MOD_ASSOC_STATE_KEYS.torneo) || "";
        savedSquadra = localStorage.getItem(MOD_ASSOC_STATE_KEYS.squadra) || "";
        savedGiocatore = localStorage.getItem(MOD_ASSOC_STATE_KEYS.giocatore) || "";
    } catch (err) {
        return;
    }

    if (!savedTorneo) return;

    // Se il torneo salvato non esiste piu', puliamo lo stato
    const torneoExists = Array.from(modAssocTorneo.options || []).some(o => o.value === savedTorneo);
    if (!torneoExists) {
        saveModAssocState("", "", "");
        return;
    }

    // Mostra direttamente il form di modifica
    if (assocOperationSelect) {
        assocOperationSelect.value = "modifica";
        mostraFormAssoc("modifica");
    }

    modAssocTorneo.value = savedTorneo;
    const squadre = await loadSquadre(modAssocSquadra, savedTorneo);
    if (savedSquadra && Array.isArray(squadre) && squadre.some(s => String(s.id) === String(savedSquadra))) {
        modAssocSquadra.value = savedSquadra;
        const giocatori = await loadGiocatori(modAssocGiocatore, savedSquadra, savedTorneo);
        if (savedGiocatore && Array.isArray(giocatori) && giocatori.some(g => String(g.id) === String(savedGiocatore))) {
            modAssocGiocatore.value = savedGiocatore;
            const opt = modAssocGiocatore.selectedOptions && modAssocGiocatore.selectedOptions[0];
            populateModAssocStatsFromOption(opt);
        }
    }
}

function filterTabella(term) {
    if (!tabellaGiocatori) return;
    const normalized = term.trim().toLowerCase();
    const tbody = tabellaGiocatori.querySelector("tbody");
    if (!tbody) return;

    // Se non c'ÃƒÆ’Ã‚Â¨ testo, mostra gli ultimi 10 (giÃƒÆ’Ã‚Â  popolati dal PHP)
    if (normalized === "") {
        // ripristina ultimi 10
        tbody.querySelectorAll("tr").forEach(row => row.style.display = "");
        return;
    }

    if (!Array.isArray(allPlayers) || allPlayers.length === 0) {
        // fallback: filtro sui presenti
        tbody.querySelectorAll("tr").forEach(row => {
            const testo = row.textContent.toLowerCase();
            row.style.display = testo.includes(normalized) ? "" : "none";
        });
        return;
    }

    const filtered = allPlayers.filter(p => {
        const t = `${p.nome || ""} ${p.cognome || ""} ${p.ruolo || ""}`.toLowerCase();
        return t.includes(normalized);
    });

    tbody.innerHTML = "";
    if (filtered.length === 0) {
        const tr = document.createElement("tr");
        const td = document.createElement("td");
        td.colSpan = 4;
        td.textContent = "Nessun giocatore trovato.";
        tr.appendChild(td);
        tbody.appendChild(tr);
        return;
    }

    filtered.forEach(p => {
        const tr = document.createElement("tr");
        tr.innerHTML = `
            <td>${(p.nome || "").replace(/</g,"&lt;")}</td>
            <td>${(p.cognome || "").replace(/</g,"&lt;")}</td>
            <td>${(p.ruolo || "").replace(/</g,"&lt;")}</td>
            <td>
              <button type="button"
                class="btn-danger btn-delete"
                data-id="${p.id}"
                data-name="${(p.nome || "")} ${(p.cognome || "")}">
                Elimina
              </button>
            </td>
        `;
        tbody.appendChild(tr);
    });
}

function openConfirmModal(id, name) {
    pendingDeleteId = id;
    pendingDeleteName = name || "";
    if (confirmMessage) {
        confirmMessage.textContent = pendingDeleteName
            ? `Sei sicuro di voler eliminare ${pendingDeleteName}?`
            : "Sei sicuro di voler eliminare questo giocatore?";
    }
    if (confirmModal) {
        confirmModal.classList.remove("hidden");
    }
}

function closeConfirmModal() {
    pendingDeleteId = null;
    pendingDeleteName = "";
    if (confirmModal) {
        confirmModal.classList.add("hidden");
    }
}

if (searchEliminaInput) {
    searchEliminaInput.addEventListener("input", e => filterTabella(e.target.value));
}

document.addEventListener("click", event => {
    let btn = null;
    if (typeof event.target.closest === "function") {
        btn = event.target.closest(".btn-delete");
    } else {
        let node = event.target;
        while (node && node !== document) {
            if (node.classList && node.classList.contains("btn-delete")) {
                btn = node;
                break;
            }
            node = node.parentElement;
        }
    }
    if (!btn) return;

    event.preventDefault();
    const giocatoreId = btn.getAttribute("data-id");
    const giocatoreName = btn.getAttribute("data-name");
    openConfirmModal(giocatoreId, giocatoreName);
});

if (confirmDeleteBtn) {
    confirmDeleteBtn.addEventListener("click", () => {
        if (!pendingDeleteId) return;
        const deleteForm = document.getElementById("deletePlayerForm");
        const deleteInput = document.getElementById("deletePlayerInput");
        if (!deleteForm || !deleteInput) return;
        deleteInput.value = pendingDeleteId;
        deleteForm.submit();
    });
}

if (cancelDeleteBtn) {
    cancelDeleteBtn.addEventListener("click", () => closeConfirmModal());
}

if (confirmModal) {
    confirmModal.addEventListener("click", e => {
        if (e.target === confirmModal) {
            closeConfirmModal();
        }
    });
}

function openRemoveAssocModal() {
    removeAssocModal?.classList.remove("hidden");
}

function closeRemoveAssocModal() {
    removeAssocModal?.classList.add("hidden");
}

removeAssocButtons.forEach(btn => {
    btn.addEventListener("click", () => {
        if (!remSquadra || !remPlayers) return;
        if (!remSquadra.value || !selectedRemovalPlayers().length) {
            alert("Seleziona la squadra e almeno un giocatore da rimuovere.");
            return;
        }
        const squadraName = remSquadra.selectedOptions[0]?.textContent?.trim() || "questa squadra";
        const selected = selectedRemovalPlayers();
        if (removeAssocMessage) {
            removeAssocMessage.textContent = `Vuoi rimuovere ${selected.length} giocatori da ${squadraName}? ${selected.map(input => input.dataset.label).join(', ')}`;
        }
        openRemoveAssocModal();
    });
});

if (confirmRemoveAssocBtn) {
    confirmRemoveAssocBtn.addEventListener("click", () => {
        if (!assocFormRemove) return;
        closeRemoveAssocModal();
        if (typeof assocFormRemove.requestSubmit === "function") {
            assocFormRemove.requestSubmit();
        } else {
            assocFormRemove.submit();
        }
    });
}

if (cancelRemoveAssocBtn) {
    cancelRemoveAssocBtn.addEventListener("click", () => closeRemoveAssocModal());
}

if (removeAssocModal) {
    removeAssocModal.addEventListener("click", e => {
        if (e.target === removeAssocModal) {
            closeRemoveAssocModal();
        }
    });
}

assocTorneo?.addEventListener("change", async () => {
    if (assocGiocatoreSearch) assocGiocatoreSearch.value = "";
    saveAddAssocState(assocTorneo.value, "");
    await loadSquadre(assocSquadra, assocTorneo.value);
    await aggiornaGiocatoriDisponibiliPerAssociazione();
});

remTorneo?.addEventListener("change", async () => {
    resetRemovalPlayers();
    await loadSquadre(remSquadra, remTorneo.value);
});
if (remTorneo?.value) {
    loadSquadre(remSquadra, remTorneo.value);
}

remSquadra?.addEventListener("change", async () => {
    resetRemovalPlayers(remSquadra.value ? 'Caricamento giocatori...' : 'Seleziona una squadra.');
    if (!remSquadra.value) return;
    const version = remLoadVersion;
    try {
        const res = await fetch(`${API_GIOCATORI_SQUADRA}?squadra_id=${encodeURIComponent(remSquadra.value)}&torneo=${encodeURIComponent(remTorneo.value)}`);
        if (!res.ok) throw new Error('Caricamento non riuscito');
        const players = await res.json();
        if (!Array.isArray(players)) throw new Error('Risposta non valida');
        if (version !== remLoadVersion) return;
        remPlayers.textContent = players.length ? '' : 'Nessun giocatore in questa squadra.';
        players.forEach(player => {
            const label = document.createElement('label');
            label.style.cssText = 'display:flex;align-items:center;gap:8px;padding:8px 0';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.name = 'giocatori_rimozione[]';
            input.value = player.id;
            input.dataset.label = buildPlayerLabel(player, 'nome');
            input.style.width = 'auto';
            label.append(input, document.createTextNode(input.dataset.label));
            remPlayers.appendChild(label);
        });
        updateRemovalSelection();
    } catch (err) {
        if (version === remLoadVersion) resetRemovalPlayers('Impossibile caricare i giocatori. Seleziona nuovamente la squadra per riprovare.');
    }
});

modAssocTorneo?.addEventListener("change", async () => {
    await loadSquadre(modAssocSquadra, modAssocTorneo.value);
    resetSelect(modAssocGiocatore, "-- Seleziona un giocatore --");
    clearModAssocStatsFields();
    saveModAssocState(modAssocTorneo.value, "", "");
});
if (modAssocTorneo?.value) {
    loadSquadre(modAssocSquadra, modAssocTorneo.value);
}

modAssocSquadra?.addEventListener("change", async () => {
    await loadGiocatori(modAssocGiocatore, modAssocSquadra.value, modAssocTorneo.value);
    clearModAssocStatsFields();
    saveModAssocState(modAssocTorneo.value, modAssocSquadra.value, "");
});

modAssocGiocatore?.addEventListener("change", () => {
    const opt = modAssocGiocatore.selectedOptions && modAssocGiocatore.selectedOptions[0];
    populateModAssocStatsFromOption(opt);
    saveModAssocState(modAssocTorneo.value, modAssocSquadra.value, modAssocGiocatore.value);
});

assocSquadra?.addEventListener("change", () => {
    if (assocGiocatoreSearch) assocGiocatoreSearch.value = "";
    saveAddAssocState(assocTorneo?.value || "", assocSquadra.value);
    aggiornaGiocatoriDisponibiliPerAssociazione();
});
assocGiocatoreSearch?.addEventListener("input", e => filterAssocGiocatori(e.target.value));
assocGiocatoreSearch?.addEventListener("search", e => filterAssocGiocatori(e.target.value));
assocSearchResults?.addEventListener("click", e => {
    const button = e.target.closest(".assoc-add-player");
    if (!button) return;
    const id = String(button.dataset.playerId || "");
    const player = assocAvailablePlayers.find(item => String(item.id) === id);
    if (!player || assocSelectedPlayersMap.has(id)) return;
    assocSelectedPlayersMap.set(id, player);
    renderAssocSelectedPlayers();
    renderAssocGiocatori(assocGiocatoreSearch?.value || "");
});
assocSelectedPlayers?.addEventListener("click", e => {
    const button = e.target.closest(".assoc-remove-player");
    if (!button) return;
    assocSelectedPlayersMap.delete(String(button.dataset.playerId || ""));
    renderAssocSelectedPlayers();
    renderAssocGiocatori(assocGiocatoreSearch?.value || "");
});
assocSelectedPlayers?.addEventListener("change", e => {
    const roleSelect = e.target.closest("[data-player-role]");
    if (roleSelect) {
        const player = assocSelectedPlayersMap.get(String(roleSelect.dataset.playerRole || ""));
        if (player) player._assocRole = roleSelect.value;
        return;
    }
    const captainRadio = e.target.closest("[data-player-captain]");
    if (captainRadio) {
        assocSelectedPlayersMap.forEach(player => { player._assocCaptain = false; });
        const player = assocSelectedPlayersMap.get(String(captainRadio.dataset.playerCaptain || ""));
        if (captainRadio.checked) {
            assocSelectedPlayers.querySelectorAll("[data-player-captain]").forEach(input => {
                if (input !== captainRadio) input.checked = false;
            });
            if (player) player._assocCaptain = true;
        }
    }
});
updateCaptainAvailability();
renderAssocSelectedPlayers();

function mostraFormAssoc(val) {
    [assocFormAdd, assocFormEdit, assocFormRemove].forEach(f => f && f.classList.add('hidden'));
    if (val === 'aggiungi' && assocFormAdd) assocFormAdd.classList.remove('hidden');
    if (val === 'modifica' && assocFormEdit) assocFormEdit.classList.remove('hidden');
    if (val === 'rimuovi' && assocFormRemove) assocFormRemove.classList.remove('hidden');
}

function showDefaultAssocCreation() {
    if (assocOperationSelect) {
        assocOperationSelect.value = "aggiungi";
    }
    mostraFormAssoc("aggiungi");
    restoreAddAssocState();
}

const initialAssocOp = restoreAssocOperation(assocOpParam);
if (initialAssocOp === 'aggiungi') {
    showDefaultAssocCreation();
} else {
    mostraFormAssoc(initialAssocOp);
}
if (initialAssocOp) {
    saveAssocOperation(initialAssocOp);
}
assocOperationSelect?.addEventListener('change', e => {
    mostraFormAssoc(e.target.value);
    saveAssocOperation(e.target.value);
    if (e.target.value === 'aggiungi') {
        restoreAddAssocState();
    }
});
restoreModAssocState(assocOpParam);

document.getElementById("azione")?.addEventListener("change", e => {
    if (e.target.value === "associazioni") {
        showDefaultAssocCreation();
    }
});

selectGiocatore?.addEventListener("change", async e => {
    const id = e.target.value;
    if (!id) return;

    const res = await fetch(`/api/get_giocatore.php?id=${id}`);
    const data = await res.json();
    if (!data) return;

    document.getElementById("mod_nome").value       = data.nome;
    document.getElementById("mod_cognome").value    = data.cognome;
    document.getElementById("mod_ruolo").value      = data.ruolo;
    document.getElementById("mod_presenze").value   = data.presenze;
    document.getElementById("mod_reti").value       = data.reti;
    document.getElementById("mod_gialli").value     = data.gialli;
    document.getElementById("mod_rossi").value      = data.rossi;
    document.getElementById("mod_media").value      = data.media_voti;
});
goalExtraPlayer?.addEventListener("change", populateGoalExtraTeams);
populateGoalExtraTeams();
</script>
<script>
// ÃƒÂ¢Ã…â€œÃ¢â‚¬Â¦ ORDINAMENTO TABELLA ELIMINA GIOCATORI
document.addEventListener("DOMContentLoaded", () => {
    const table = document.getElementById("tabellaGiocatori");
    const headers = table.querySelectorAll("th[data-col]");
    const tbody = table.querySelector("tbody");

    let sortDirection = {};

    headers.forEach(header => {
        header.style.cursor = "pointer";

        header.addEventListener("click", () => {
            const col = header.getAttribute("data-col");
            const colIndex = Array.from(header.parentNode.children).indexOf(header);

            // inverti direzione
            sortDirection[col] = sortDirection[col] === "asc" ? "desc" : "asc";

            // prendi tutte le righe
            const rows = Array.from(tbody.querySelectorAll("tr"));

            // ordina le righe
            rows.sort((a, b) => {
                const aText = a.children[colIndex].textContent.trim().toLowerCase();
                const bText = b.children[colIndex].textContent.trim().toLowerCase();

                if (sortDirection[col] === "asc") {
                    return aText.localeCompare(bText);
                } else {
                    return bText.localeCompare(aText);
                }
            });

            // riscrivi la tabella
            tbody.innerHTML = "";
            rows.forEach(r => tbody.appendChild(r));
        });
    });
});
</script>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const footer = document.getElementById('footer-container');
    if (!footer) return;
    fetch('/includi/footer.html')
        .then(r => r.text())
        .then(html => footer.innerHTML = html)
        .catch(err => console.error('Errore footer:', err));
});
</script>

<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.file-upload').forEach(wrapper => {
        const input = wrapper.querySelector('input[type="file"]');
        const button = wrapper.querySelector('.file-btn');
        const nameLabel = wrapper.querySelector('.file-name');
        if (!input || !button || !nameLabel) return;

        button.addEventListener('click', (e) => {
            e.preventDefault();
            input.click();
        });

        input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            nameLabel.textContent = file ? file.name : 'Nessun file selezionato';
        });
    });
});
</script>
</body>
</html>


