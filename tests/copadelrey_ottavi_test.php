<?php
require_once __DIR__ . '/../includi/match_batch.php';
function copa_check(bool $ok): void { if (!$ok) throw new RuntimeException('Copa del Rey regression failed'); }
copa_check(match_allows_repeated_team('CopaDelRey', 'GOLD', 'OTTAVI'));
copa_check(match_allows_repeated_team('copa-del-rey-659cde4d3d6dbc8f', 'GOLD', 'OTTAVI'));
copa_check(match_allows_repeated_team('copa-del-rey-659cde4d3d6dbc8f.php', 'GOLD', 'OTTAVI'));
copa_check(!match_allows_repeated_team('copa-del-rey-659cde4d3d6dbc8f', 'GOLD', 'QUARTI'));
copa_check(!match_allows_repeated_team('copa-del-rey-other', 'GOLD', 'OTTAVI'));
copa_check(!match_allows_repeated_team('SerieA', 'GOLD', 'OTTAVI'));
copa_check(!match_allows_repeated_team('CopaDelRey', 'GOLD', 'QUARTI'));
copa_check(!match_allows_repeated_team('CopaDelRey', 'REGULAR', 'OTTAVI'));
$input = [
    'torneo' => 'copa-del-rey-659cde4d3d6dbc8f', 'fase' => 'GOLD', 'round_eliminazione' => 'OTTAVI',
    'campo' => 'Campo 1', 'data_partita' => '2026-12-11', 'partite_count' => '2',
    'partite' => [
        ['squadra_casa' => 'A', 'squadra_ospite' => 'B', 'ora_partita' => '19:00'],
        ['squadra_casa' => 'C', 'squadra_ospite' => 'A', 'ora_partita' => '20:00'],
    ],
];
$validate = static fn($value) => match_batch_inputs($value, [['slug' => 'copa-del-rey-659cde4d3d6dbc8f']], ['copa-del-rey-659cde4d3d6dbc8f' => ['A', 'B', 'C']], [['nome' => 'Campo 1']]);
copa_check(count($validate($input)) === 2);
$invalid = [];
$value = $input; $value['round_eliminazione'] = 'QUARTI'; $invalid[] = $value;
$value = $input; $value['partite'][1]['squadra_casa'] = 'B'; $invalid[] = $value;
$value = $input; $value['partite'][1]['squadra_casa'] = 'A'; $invalid[] = $value;
foreach ($invalid as $value) {
    try { $validate($value); throw new RuntimeException('Invalid fixture accepted'); }
    catch (InvalidArgumentException $expected) {}
}
echo "Copa del Rey repeated teams and duplicate pair checks passed.\n";
