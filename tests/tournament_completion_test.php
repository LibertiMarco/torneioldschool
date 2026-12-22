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
echo "Tournament completion tests passed\n";
