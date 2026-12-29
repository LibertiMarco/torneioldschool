<?php
require_once __DIR__ . '/../includi/tournament_completion.php';
function check_completion(bool $expected, array $matches, array $config = []): void {
    if (tournament_cups_complete(['config' => $config], $matches) !== $expected) {
        throw new RuntimeException('Unexpected completion status');
    }
}
$final = ['fase'=>'GOLD','fase_round'=>'FINALE','giocata'=>1,'squadra_casa'=>'A','squadra_ospite'=>'B','gol_casa'=>2,'gol_ospite'=>1];
check_completion(true, [$final]);
check_completion(false, []);
check_completion(false, [array_replace($final, ['giocata'=>0])]);
check_completion(false, [array_replace($final, ['gol_casa'=>null])]);
check_completion(false, [array_replace($final, ['fase'=>'REGULAR'])]);
check_completion(false, [array_replace($final, ['fase_round'=>'SEMIFINALE'])]);
check_completion(false, [$final], ['qualificati_silver'=>4]);
check_completion(false, [$final, array_replace($final, ['fase'=>'SILVER','giocata'=>0])]);
check_completion(true, [$final, array_replace($final, ['fase'=>'SILVER'])]);
$tie = array_replace($final, ['gol_casa'=>1]);
check_completion(false, [$tie]);
check_completion(true, [array_replace($tie, ['decisa_rigori'=>1,'rigori_casa'=>5,'rigori_ospite'=>4])]);
check_completion(false, [array_replace($tie, ['decisa_rigori'=>1,'rigori_casa'=>4,'rigori_ospite'=>4])]);
$first = array_replace($final, ['fase_leg'=>'ANDATA']);
check_completion(false, [$first]);
check_completion(true, [$first, array_replace($final, ['fase_leg'=>'RITORNO','squadra_casa'=>'B','squadra_ospite'=>'A','gol_casa'=>0])]);
check_completion(true, [array_replace($final, ['fase_round'=>null,'giornata'=>1])]);


$reopened = tournament_completion_config_after_update(['stato' => 'terminato'], 'in corso', ['qualificati_gold' => 4]);
if (empty($reopened['completion_manual_reopen']) || $reopened['qualificati_gold'] !== 4) {
    throw new RuntimeException('Manual reopening must preserve configuration and suspend automatic closure');
}
foreach ([$reopened, json_encode($reopened)] as $storedConfig) {
    $previous = ['stato' => 'in corso', 'config' => $storedConfig];
    if (empty(tournament_completion_config_after_update($previous, 'in corso', [])['completion_manual_reopen'])) {
        throw new RuntimeException('Editing a reopened tournament must preserve the override');
    }
    foreach (['terminato', 'programmato'] as $status) {
        if (isset(tournament_completion_config_after_update($previous, $status, $reopened)['completion_manual_reopen'])) {
            throw new RuntimeException('Leaving in-progress status must reset the override');
        }
    }
}
if (isset(tournament_completion_config_after_update(['stato' => 'programmato'], 'in corso', [])['completion_manual_reopen'])) {
    throw new RuntimeException('Starting a tournament must retain automatic closure');
}
echo "Tournament completion tests passed\n";
