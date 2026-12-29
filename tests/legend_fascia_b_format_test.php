<?php
require_once __DIR__ . '/../includi/tournament_fixed_formulas.php';
require_once __DIR__ . '/../includi/mobile_tournament_layout.php';
function legend_expect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$slug = 'legend-fascia-b-aa919168a60b05a3';
$reference = 'primera-division-ecb7c6da1e8a0c7a';
legend_expect(tournament_fixed_formula($slug) === tournament_fixed_formula($reference), 'Legend must use the same formula as Primera');
$old = ['formato' => 'girone', 'qualificati_gold' => 8, 'qualificati_silver' => 8,
    'regole_html' => "Fase 2 - Coppe: Vecchia formula.\n\nRegole di gioco: 2 tempi da 25 minuti.",
    'regole_sezioni' => [['title' => 'Fase 2 - Coppe', 'body' => 'Vecchia formula.']],
    'completion_manual_reopen' => true];
$config = tournament_apply_fixed_formula($old, $slug);
legend_expect($config === tournament_apply_fixed_formula($old, $reference), 'Rules and configuration must match Primera');
legend_expect($config['qualificati_gold'] === 16 && $config['qualificati_silver'] === 4 && $config['qualificati_bronzo'] === 4, '24 teams split 16/4/4');
legend_expect($config['spareggio_start'] === 17 && $config['spareggio_qualificati'] === 8, 'Only the last eight play in');
legend_expect($config['spareggio_winner_phase'] === 'SILVER' && $config['spareggio_loser_phase'] === 'BRONZO', 'Winners to Silver, losers to Bronze');
legend_expect(str_contains($config['regole_html'], '17 vs 24') && str_contains($config['regole_sezioni'][0]['body'], '20 vs 21'), 'Both rules representations updated');
legend_expect(str_contains($config['regole_html'], '2 tempi da 25 minuti') && $config['completion_manual_reopen'], 'Other settings preserved');
legend_expect(tournament_apply_fixed_formula($config, $slug) === $config, 'Saving again is idempotent');
legend_expect(mobile_tournament_layout($slug)['config_overrides'] === tournament_fixed_formula($slug), 'Mobile receives the same formula');
legend_expect(tournament_apply_fixed_formula($old, 'other-tournament') === $old, 'Unrelated tournaments unchanged');
echo "Legend Fascia B formula tests passed\n";
