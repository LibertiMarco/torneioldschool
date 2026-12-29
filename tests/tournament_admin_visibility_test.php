<?php
require_once __DIR__ . '/../includi/tournament_admin_visibility.php';
function visibility_check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$now = 1800000000;
foreach (['programmato', 'in corso'] as $status) {
    visibility_check(tournament_admin_visible(['stato' => $status], $now), 'Open tournaments stay visible');
}
foreach ([0 => true, 86399 => true, 86400 => false, 86401 => false, -1 => false] as $age => $expected) {
    foreach ([['completion_closed_at' => $now - $age], json_encode(['completion_closed_at' => $now - $age])] as $config) {
        visibility_check(tournament_admin_visible(['stato' => 'terminato', 'config' => $config, 'data_fine' => '2000-01-01'], $now) === $expected, '24 hour boundary');
    }
}
visibility_check(!tournament_admin_visible(['stato' => 'terminato'], $now), 'Unknown closure must not expose old tournaments');
visibility_check(tournament_admin_visible(['stato' => 'terminato', 'data_fine' => date('Y-m-d H:i:s', $now - 3600)], $now), 'Legacy end-date fallback');
$config = tournament_closure_config(['stato' => 'in corso'], 'terminato', ['other' => 1], $now);
visibility_check($config === ['other' => 1, 'completion_closed_at' => $now], 'Save actual closure time');
foreach ([$config, json_encode($config)] as $stored) {
    $previous = ['stato' => 'terminato', 'config' => $stored];
    $edited = tournament_closure_config($previous, 'terminato', [], $now + 90000);
    visibility_check($edited['completion_closed_at'] === $now, 'Edits must not extend window');
    $reopened = tournament_closure_config($previous, 'in corso', $config, $now + 90000);
    visibility_check(!isset($reopened['completion_closed_at']), 'Reopening resets timestamp');
    $closedAgain = tournament_closure_config(['stato' => 'in corso', 'config' => $reopened], 'terminato', $reopened, $now + 90001);
    visibility_check($closedAgain['completion_closed_at'] === $now + 90001, 'Reclosure starts a new window');
}
visibility_check(!isset(tournament_closure_config(['stato' => 'terminato'], 'terminato', [], $now)['completion_closed_at']), 'Legacy edits must not invent a closure time');
try {
    tournament_admin_visible_sql('bad alias');
    throw new RuntimeException('Invalid alias accepted');
} catch (InvalidArgumentException $expected) {}
echo "Tournament administrative visibility tests passed\n";
