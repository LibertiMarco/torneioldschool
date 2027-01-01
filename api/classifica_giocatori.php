<?php
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includi/db.php';
require_once __DIR__ . '/../includi/torneo_phase_rules.php';

if (!$conn || $conn->connect_error) {
    http_response_code(500);
    echo json_encode(['error' => 'Connessione al database non disponibile']);
    exit;
}

$yearInput = $_GET['anno'] ?? '';
if (!is_string($yearInput) || ($yearInput !== '' && (!preg_match('/^[0-9]{4}$/D', $yearInput) || (int)$yearInput < 1000 || (int)$yearInput > 9998))) {
    http_response_code(400);
    echo json_encode(['error' => 'Anno non valido']);
    exit;
}
$year = $yearInput === '' ? null : (int)$yearInput;
$torneo = null;
$search = trim($_GET['search'] ?? '');
$ordine = strtolower(trim($_GET['ordine'] ?? 'gol'));
$ordine = in_array($ordine, ['gol', 'presenze'], true) ? $ordine : 'gol';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = (int)($_GET['per_page'] ?? 10);
$perPage = $perPage > 0 ? min($perPage, 50) : 10;
$offset = ($page - 1) * $perPage;
require_once __DIR__ . '/../includi/player_rankings.php';
$filteredRows = player_rankings_rows($conn, $ordine, $search, $year);

// Include match years and event years, independently of search and pagination.
$yearsResult = $conn->query("
    SELECT DISTINCT YEAR(data_partita) AS anno FROM partite WHERE torneo <> 'SerieB' AND YEAR(data_partita) BETWEEN 1000 AND 9998
    UNION
    SELECT DISTINCT YEAR(data_inizio) AS anno FROM tornei WHERE YEAR(data_inizio) BETWEEN 1000 AND 9998
    ORDER BY anno DESC
");
$years = [];
if ($yearsResult) {
    while ($row = $yearsResult->fetch_assoc()) {
        $years[] = (int)$row['anno'];
    }
}
$currentYear = (int)date('Y');
$years[] = $currentYear;
$years = array_values(array_unique($years));
rsort($years);

$totale = count($filteredRows);
$giocatori = array_slice($filteredRows, $offset, $perPage);

$pagination = [
    'page' => $page,
    'per_page' => $perPage,
    'total' => $totale,
    'total_pages' => $perPage > 0 ? (int)ceil($totale / $perPage) : 0,
];

echo json_encode([
    'data' => $giocatori,
    'years' => $years,
    'pagination' => $pagination,
    'filters' => [
        'torneo' => $torneo,
        'anno' => $year,
        'search' => $search,
        'ordine' => $ordine,
    ],
], JSON_UNESCAPED_UNICODE);
