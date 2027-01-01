<?php
// Each rostered AllInOneNight tournament contributes one appearance.
function torneo_stats_is_night_expr(string $column): string
{
    return "(LOWER($column) LIKE '%allinonenight%' OR EXISTS (SELECT 1 FROM tornei night_t WHERE (night_t.filetorneo = $column OR night_t.filetorneo = CONCAT($column, '.php') OR night_t.filetorneo = CONCAT($column, '.html') OR night_t.nome = $column) AND LOWER(night_t.nome) LIKE '%allinonenight%'))";
}

function torneo_stats_night_count_expr(string $player, ?string $section = null, array $excluded = [], ?int $year = null): string
{
    $night = torneo_stats_is_night_expr('night_s.torneo');
    $scope = '';
    if ($section !== null) {
        $section = $section === 'esport' ? 'esport' : 'calcio';
        $scope = " AND COALESCE((SELECT nt.sezione FROM tornei nt WHERE nt.filetorneo = night_s.torneo OR nt.filetorneo = CONCAT(night_s.torneo, '.php') OR nt.nome = night_s.torneo LIMIT 1), 'calcio') = '$section'";
    }
    foreach ($excluded as $slug) {
        $scope .= " AND night_s.torneo <> '" . str_replace("'", "''", $slug) . "'";
    }
    if ($year !== null) {
        if ($year < 1000 || $year > 9998) {
            throw new InvalidArgumentException('Anno non valido');
        }
        // A Night counts once, in the calendar year in which the event starts.
        $scope .= " AND EXISTS (SELECT 1 FROM tornei year_t WHERE
            (year_t.filetorneo = night_s.torneo OR year_t.filetorneo = CONCAT(night_s.torneo, '.php')
             OR year_t.filetorneo = CONCAT(night_s.torneo, '.html') OR year_t.nome = night_s.torneo)
            AND year_t.data_inizio >= '$year-01-01' AND year_t.data_inizio < '" . ($year + 1) . "-01-01')";
    }
    return "(SELECT COUNT(DISTINCT night_s.torneo) FROM squadre_giocatori night_sg JOIN squadre night_s ON night_s.id = night_sg.squadra_id WHERE night_sg.giocatore_id = $player AND $night $scope)";
}
