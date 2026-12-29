<?php
require_once __DIR__ . '/albo_automation.php';
require_once __DIR__ . '/tournament_admin_visibility.php';

/** A tournament is complete only when every cup has a decided final. */
function tournament_cups_complete(array $tournament, array $matches): bool {
    if (!$matches) return false;
    foreach ($matches as $match) {
        if (!albo_score_valid($match)) return false;
    }
    $config = albo_config($tournament);
    $hasCup = false;
    foreach (['GOLD', 'SILVER', 'BRONZO'] as $phase) {
        $cup = array_values(array_filter($matches, static fn($m) => albo_phase($m) === $phase));
        $required = (int)($config['qualificati_' . strtolower($phase)] ?? 0) > 0
            || ($phase === 'GOLD' && in_array(strtolower((string)($config['fase_finale'] ?? '')), ['gold', 'coppe', 'eliminazione_diretta'], true))
            || preg_match('/coppa\s+' . $phase . '/i', (string)($config['regole_html'] ?? ''));
        if (!$cup && !$required) continue;
        $hasCup = true;
        $finals = array_values(array_filter($cup, static fn($m) => strtoupper(trim((string)($m['fase_round'] ?? ''))) === 'FINALE'
            || (empty($m['fase_round']) && (int)($m['giornata'] ?? 0) === 1)));
        if (albo_final_winner($finals)[0] === '') return false;
    }
    return $hasCup;
}

/** Preserve an explicit reopening across page loads and match edits. */
function tournament_completion_config_after_update(array $previous, string $status, array $config): array {
    unset($config['completion_manual_reopen']);
    if ($status === 'in corso'
        && (($previous['stato'] ?? '') === 'terminato'
            || !empty(albo_config($previous)['completion_manual_reopen']))) {
        $config['completion_manual_reopen'] = true;
    }
    return tournament_closure_config($previous, $status, $config);
}

/** May run in the caller's transaction; repeated calls are harmless. */
function tournament_sync_completion(mysqli $conn, ?string $slug = null): void {
    $result = $conn->query("SELECT id, filetorneo, config FROM tornei WHERE stato = 'in corso'");
    if (!$result) return;
    while ($tournament = $result->fetch_assoc()) {
        if (!empty(albo_config($tournament)['completion_manual_reopen'])) continue;
        $tournamentSlug = preg_replace('/\.(php|html?)$/i', '', basename($tournament['filetorneo']));
        if ($slug !== null && $slug !== $tournamentSlug) continue;
        $stmt = $conn->prepare('SELECT * FROM partite WHERE torneo = ?');
        $stmt->bind_param('s', $tournamentSlug);
        $stmt->execute();
        $matches = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if (!tournament_cups_complete($tournament, $matches)) continue;
        $update = $conn->prepare(tournament_closure_update_sql() . " AND stato = 'in corso'");
        $update->bind_param('i', $tournament['id']);
        $update->execute();
        $update->close();
    }
}

function tournament_sync_after_match(mysqli $conn, int $matchId): void {
    $stmt = $conn->prepare('SELECT torneo FROM partite WHERE id = ?');
    $stmt->bind_param('i', $matchId);
    $stmt->execute();
    $match = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($match) tournament_sync_completion($conn, $match['torneo']);
}
