<?php
require_once __DIR__ . '/../includi/graphics_guard.php';

header('Content-Type: application/json; charset=utf-8');

ini_set('display_errors', '0');

$databaseLoaded = false;
ob_start();
register_shutdown_function(static function () use (&$databaseLoaded): void {
    if ($databaseLoaded) {
        return;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Errore interno del server.',
    ], JSON_UNESCAPED_UNICODE);
});

require_once __DIR__ . '/../includi/db.php';
$databaseLoaded = true;

function get_grafiche_settimana_error(string $message, int $statusCode): void
{
    http_response_code($statusCode);
    echo json_encode([
        'success' => false,
        'error' => $message,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function get_grafiche_settimana_fase_nome(?string $fase, ?string $round, ?string $leg): string
{
    $fase = strtoupper(trim((string)$fase));
    $round = strtoupper(trim((string)$round));
    $leg = strtoupper(trim((string)$leg));

    if ($fase === '' || $fase === 'REGULAR') {
        return 'Regular Season';
    }

    if ($fase === 'SPAREGGIO') {
        return 'Spareggio';
    }

    $roundNames = [
        'TRENTADUESIMI' => 'Trentaduesimi',
        'SEDICESIMI' => 'Sedicesimi',
        'OTTAVI' => 'Ottavi',
        'QUARTI' => 'Quarti',
        'SEMIFINALE' => 'Semifinale',
        'FINALE' => 'Finale',
    ];

    $name = $roundNames[$round] ?? ucfirst(strtolower($fase));
    if ($leg === 'ANDATA') {
        $name .= ' di andata';
    } elseif ($leg === 'RITORNO') {
        $name .= ' di ritorno';
    }

    return $name;
}

function get_grafiche_settimana_slug(string $value, string $fallback): string
{
    $value = trim($value);
    if ($value !== '' && function_exists('iconv')) {
        $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($transliterated !== false) {
            $value = $transliterated;
        }
    }

    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9]+/', '-', $value);
    $value = trim((string)$value, '-');

    return $value !== '' ? $value : $fallback;
}

function get_grafiche_settimana_logo_assoluto(?string $logo): ?string
{
    $logo = trim((string)$logo);
    if ($logo === '') {
        return null;
    }

    if (preg_match('#^https?://#i', $logo)) {
        return $logo;
    }

    return function_exists('tos_absolute_url') ? tos_absolute_url($logo) : null;
}

function get_grafiche_settimana_squadra($id, string $nome, $logo): array
{
    $logoPath = $logo !== null && trim((string)$logo) !== '' ? (string)$logo : null;

    return [
        'id' => $id !== null ? (int)$id : null,
        'nome' => $nome,
        'logo' => $logoPath,
        'logo_url_assoluto' => get_grafiche_settimana_logo_assoluto($logoPath),
    ];
}

function get_grafiche_settimana_campo(?string $campo): string
{
    $campo = trim((string)$campo);
    $key = function_exists('mb_strtolower')
        ? mb_strtolower($campo, 'UTF-8')
        : strtolower($campo);

    $labels = [
        'centro sportivo la paratina, napoli' => 'La paratina',
        'sporting club san francesco, napoli' => 'San Francesco',
        'complesso kennedy, napoli' => 'Complesso Kennedy',
    ];

    return $labels[$key] ?? $campo;
}

function get_grafiche_settimana_sezioni(string $type, array $matches): array
{
    if ($type === 'regular_season' || $type === 'spareggi') {
        foreach ($matches as &$match) {
            unset($match['_coppa_livello']);
        }
        unset($match);

        return [[
            'nome' => $type === 'spareggi' ? 'Spareggi' : 'Regular Season',
            'partite' => $matches,
        ]];
    }

    $sectionNames = [
        'gold' => 'Coppa Gold',
        'silver' => 'Coppa Silver',
        'bronze' => 'Coppa Bronze',
    ];
    $matchesByLevel = [];

    foreach ($matches as $match) {
        $level = $match['_coppa_livello'] ?? null;
        $sectionKey = isset($sectionNames[$level]) ? $level : 'altro';
        unset($match['_coppa_livello']);
        $matchesByLevel[$sectionKey][] = $match;
    }

    $sections = [];
    foreach (['gold', 'silver', 'bronze', 'altro'] as $sectionKey) {
        if (empty($matchesByLevel[$sectionKey])) {
            continue;
        }

        $sections[] = [
            'nome' => $sectionNames[$sectionKey] ?? 'Coppa',
            'partite' => $matchesByLevel[$sectionKey],
        ];
    }

    return $sections;
}

/**
 * Prepara tutte le sezioni di un torneo per una singola grafica, senza
 * spezzare le partite in piu immagini.
 */
function get_grafiche_settimana_sezioni_torneo(array $tournament): array
{
    $sections = [];

    foreach ($tournament['ordine_gruppi'] as $groupKey) {
        $group = $tournament['gruppi'][$groupKey];
        $groupSections = get_grafiche_settimana_sezioni($group['tipo'], $group['partite']);

        foreach ($groupSections as $section) {
            $nameParts = array_filter([
                $section['nome'] ?? null,
                $group['label'] ?? null,
                $group['tipo'] === 'coppa' ? ($group['sottotitolo'] ?? null) : null,
            ]);

            $sections[] = [
                'nome' => implode(' - ', array_values(array_unique($nameParts))),
                'partite' => $section['partite'],
            ];
        }
    }

    return $sections;
}

try {
    $timezone = new DateTimeZone('Europe/Rome');
    $dataParam = isset($_GET['data']) ? trim((string)$_GET['data']) : '';

    if ($dataParam !== '') {
        $referenceDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dataParam, $timezone);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $hasDateErrors = is_array($dateErrors)
            && (($dateErrors['warning_count'] ?? 0) > 0 || ($dateErrors['error_count'] ?? 0) > 0);

        if (!$referenceDate instanceof DateTimeImmutable
            || $hasDateErrors
            || $referenceDate->format('Y-m-d') !== $dataParam) {
            get_grafiche_settimana_error('Data non valida. Usa il formato YYYY-MM-DD.', 400);
        }
    } else {
        $referenceDate = new DateTimeImmutable('today', $timezone);
    }

    // Il giorno richiesto seleziona i tornei anche se tutte le partite sono
    // gia giocate; per ciascuno viene inclusa l'intera settimana selezionata.
    $targetDate = $referenceDate->format('Y-m-d');
    $fromDate = $referenceDate->modify('monday this week')->format('Y-m-d');
    $toDate = $referenceDate->modify('sunday this week')->format('Y-m-d');

    $sql = "
        SELECT
            p.id,
            p.torneo AS torneo_codice,
            t.id AS torneo_id,
            t.filetorneo AS torneo_filetorneo,
            COALESCE(t.nome, p.torneo) AS torneo_nome,
            p.squadra_casa,
            sc.id AS squadra_casa_id,
            sc.logo AS squadra_casa_logo,
            p.squadra_ospite,
            so.id AS squadra_ospite_id,
            so.logo AS squadra_ospite_logo,
            p.data_partita,
            p.ora_partita,
            p.campo,
            p.giocata,
            p.gol_casa,
            p.gol_ospite,
            p.decisa_rigori,
            p.rigori_casa,
            p.rigori_ospite,
            p.giornata,
            p.fase,
            p.fase_round,
            p.fase_leg,
            pa.squadra_casa AS andata_squadra_casa,
            pa.squadra_ospite AS andata_squadra_ospite,
            pa.gol_casa AS andata_gol_casa,
            pa.gol_ospite AS andata_gol_ospite,
            pa.giocata AS andata_giocata
        FROM partite p
        LEFT JOIN tornei t
          ON t.id = (
              SELECT t2.id
              FROM tornei t2
              WHERE t2.filetorneo = p.torneo
                 OR t2.filetorneo = CONCAT(p.torneo, '.php')
                 OR t2.nome = p.torneo
              ORDER BY
                  (t2.filetorneo = p.torneo) DESC,
                  (t2.filetorneo = CONCAT(p.torneo, '.php')) DESC,
                  t2.id ASC
              LIMIT 1
          )
        LEFT JOIN squadre sc
          ON sc.nome = p.squadra_casa
         AND sc.torneo = p.torneo
        LEFT JOIN squadre so
          ON so.nome = p.squadra_ospite
         AND so.torneo = p.torneo
        LEFT JOIN partite pa
          ON pa.id = (
              SELECT pa2.id
              FROM partite pa2
              WHERE UPPER(TRIM(COALESCE(p.fase_leg, ''))) = 'RITORNO'
                AND pa2.torneo = p.torneo
                AND pa2.fase = p.fase
                AND COALESCE(pa2.fase_round, '') = COALESCE(p.fase_round, '')
                AND UPPER(TRIM(COALESCE(pa2.fase_leg, ''))) = 'ANDATA'
                AND (
                    (pa2.squadra_casa = p.squadra_casa AND pa2.squadra_ospite = p.squadra_ospite)
                    OR
                    (pa2.squadra_casa = p.squadra_ospite AND pa2.squadra_ospite = p.squadra_casa)
                )
              ORDER BY pa2.data_partita DESC, pa2.ora_partita DESC, pa2.id DESC
              LIMIT 1
          )
        WHERE p.data_partita >= ?
          AND p.data_partita <= ?
        ORDER BY
            p.data_partita ASC,
            p.ora_partita ASC,
            COALESCE(t.nome, p.torneo) ASC,
            CASE
                WHEN p.fase IN ('REGULAR', 'SPAREGGIO') THEN 1
                ELSE 2
            END ASC,
            p.giornata ASC,
            p.fase_round ASC,
            p.fase_leg ASC,
            CASE p.fase
                WHEN 'GOLD' THEN 1
                WHEN 'SILVER' THEN 2
                WHEN 'BRONZO' THEN 3
                ELSE 4
            END ASC,
            p.id ASC
    ";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Preparazione della query non riuscita.');
    }

    $stmt->bind_param('ss', $fromDate, $toDate);
    if (!$stmt->execute()) {
        throw new RuntimeException('Esecuzione della query non riuscita.');
    }

    $result = $stmt->get_result();
    if (!$result) {
        throw new RuntimeException('Lettura dei risultati non riuscita.');
    }

    $tournaments = [];
    $tournamentOrder = [];
    $cupLevels = [
        'GOLD' => 'gold',
        'SILVER' => 'silver',
        'BRONZO' => 'bronze',
    ];

    while ($row = $result->fetch_assoc()) {
        $tournamentId = $row['torneo_id'] !== null ? (int)$row['torneo_id'] : null;
        $tournamentKey = $tournamentId !== null
            ? 'id:' . $tournamentId
            : 'codice:' . (string)$row['torneo_codice'];

        if (!isset($tournaments[$tournamentKey])) {
            $tournamentOrder[] = $tournamentKey;
            $tournaments[$tournamentKey] = [
                'id' => $tournamentId,
                'nome' => (string)$row['torneo_nome'],
                'codice' => (string)$row['torneo_codice'],
                'filetorneo' => (string)($row['torneo_filetorneo'] ?? ''),
                'coppe' => [],
                'ha_partite_nel_giorno' => false,
                'gruppi' => [],
                'ordine_gruppi' => [],
            ];
        }

        $fase = strtoupper(trim((string)$row['fase']));
        if (in_array($fase,['GOLD','SILVER','BRONZO'],true)) $tournaments[$tournamentKey]['coppe'][$fase]=true;
        $isRegularSeason = $fase === '' || $fase === 'REGULAR';
        $type = $fase === 'SPAREGGIO' ? 'spareggi' : ($isRegularSeason ? 'regular_season' : 'coppa');
        $phaseName = get_grafiche_settimana_fase_nome(
            $row['fase'],
            $row['fase_round'],
            $row['fase_leg']
        );
        $matchDay = $row['giornata'] !== null ? (int)$row['giornata'] : null;

        if ($type === 'spareggi') {
            $groupKey = 'spareggi';
            $subtitle = 'Spareggi';
            $label = null;
            $logicalGroup = 'spareggi';
        } elseif ($type === 'regular_season') {
            $groupKey = 'regular:' . ($matchDay !== null ? $matchDay : 'nd');
            $subtitle = 'Regular Season';
            $label = $matchDay !== null ? $matchDay . "\u{00AA} Giornata" : 'Giornata da definire';
            $logicalGroup = 'regular-season_giornata-' . ($matchDay !== null ? $matchDay : 'nd');
        } else {
            $phaseSlug = get_grafiche_settimana_slug($phaseName, 'fase');
            $groupKey = 'coppa:' . $phaseName;
            $subtitle = $phaseName;
            $label = null;
            $logicalGroup = 'coppa_' . $phaseSlug;
        }

        if (!isset($tournaments[$tournamentKey]['gruppi'][$groupKey])) {
            $tournaments[$tournamentKey]['ordine_gruppi'][] = $groupKey;
            $tournaments[$tournamentKey]['gruppi'][$groupKey] = [
                'tipo' => $type,
                'sottotitolo' => $subtitle,
                'label' => $label,
                'id_gruppo' => $logicalGroup,
                'ha_partite_da_giocare' => false,
                'partite' => [],
            ];
        }

        if ((string)$row['data_partita'] === $targetDate) {
            $tournaments[$tournamentKey]['ha_partite_nel_giorno'] = true;
        }

        if ((int)$row['giocata'] !== 1) {
            $tournaments[$tournamentKey]['gruppi'][$groupKey]['ha_partite_da_giocare'] = true;
        }

        $tournaments[$tournamentKey]['gruppi'][$groupKey]['partite'][] = [
            'id' => (int)$row['id'],
            'data' => (string)$row['data_partita'],
            'ora' => substr((string)$row['ora_partita'], 0, 5),
            'campo' => get_grafiche_settimana_campo($row['campo']),
            'stato' => (int)$row['giocata'] === 1 ? 'giocata' : 'programmata',
            'risultato' => (int)$row['giocata'] === 1
                && $row['gol_casa'] !== null
                && $row['gol_ospite'] !== null
                    ? [
                        'gol_casa' => (int)$row['gol_casa'],
                        'gol_ospite' => (int)$row['gol_ospite'],
                        'decisa_rigori' => (int)($row['decisa_rigori'] ?? 0) === 1,
                        'rigori_casa' => $row['rigori_casa'] !== null ? (int)$row['rigori_casa'] : null,
                        'rigori_ospite' => $row['rigori_ospite'] !== null ? (int)$row['rigori_ospite'] : null,
                      ]
                    : null,
            'risultato_andata' => strtoupper(trim((string)$row['fase_leg'])) === 'RITORNO'
                && (int)($row['andata_giocata'] ?? 0) === 1
                && $row['andata_gol_casa'] !== null
                && $row['andata_gol_ospite'] !== null
                    ? [
                        'squadra_casa' => (string)$row['andata_squadra_casa'],
                        'squadra_ospite' => (string)$row['andata_squadra_ospite'],
                        'gol_casa' => (int)$row['andata_gol_casa'],
                        'gol_ospite' => (int)$row['andata_gol_ospite'],
                      ]
                    : null,
            'squadra_casa' => get_grafiche_settimana_squadra(
                $row['squadra_casa_id'],
                (string)$row['squadra_casa'],
                $row['squadra_casa_logo']
            ),
            'squadra_ospite' => get_grafiche_settimana_squadra(
                $row['squadra_ospite_id'],
                (string)$row['squadra_ospite'],
                $row['squadra_ospite_logo']
            ),
            '_coppa_livello' => $cupLevels[$fase] ?? null,
        ];
    }

    $stmt->close();

    $outputTournaments = [];
    $graphicsCount = 0;

    foreach ($tournamentOrder as $tournamentKey) {
        $tournament = $tournaments[$tournamentKey];
        if (empty($tournament['ha_partite_nel_giorno'])) {
            continue;
        }
        $tournamentSlug = get_grafiche_settimana_slug(
            $tournament['nome'],
            $tournament['id'] !== null ? 'torneo-' . $tournament['id'] : 'torneo'
        );
        $sections = get_grafiche_settimana_sezioni_torneo($tournament);
        $matchesCount = array_sum(array_map(
            static fn(array $section): int => count($section['partite'] ?? []),
            $sections
        ));
        $graphics = $matchesCount > 0 ? [[
            'id_logico' => $tournamentSlug . '_matchday',
            'tipo' => 'torneo',
            'titolo' => 'MATCHDAY',
            'sottotitolo' => $tournament['nome'],
            'label' => null,
            'story_index' => 1,
            'story_totali' => 1,
            'numero_partite' => $matchesCount,
            'sezioni' => $sections,
        ]] : [];

        if ($graphics) {
            $graphicsCount++;
        }

        if ($graphics) {
            $outputTournaments[] = [
                'id' => $tournament['id'],
                'nome' => $tournament['nome'],
                'grafiche' => $graphics,
                'codice' => $tournament['codice'],
                'filetorneo' => $tournament['filetorneo'],
                'coppe' => array_keys($tournament['coppe']),
            ];
        }
    }

    $payload = json_encode([
        'success' => true,
        'settimana' => [
            'dal' => $fromDate,
            'al' => $toDate,
        ],
        'numero_tornei' => count($outputTournaments),
        'numero_grafiche' => $graphicsCount,
        'tornei' => $outputTournaments,
    ], JSON_UNESCAPED_UNICODE);

    if ($payload === false) {
        throw new RuntimeException('Serializzazione della risposta non riuscita.');
    }

    http_response_code(200);
    echo $payload;
} catch (Throwable $exception) {
    error_log('get_grafiche_settimana: ' . $exception->getMessage());
    get_grafiche_settimana_error('Errore interno del server.', 500);
}
