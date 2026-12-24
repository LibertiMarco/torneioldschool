<?php
require_once __DIR__ . '/../api/crud/SquadraGiocatore.php';
// Exercise the real conflict query against an isolated database.
$db = new class {
    public PDO $pdo;
    public int $queries = 0;
    public function __construct() {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE squadre (id INTEGER, nome TEXT, torneo TEXT)');
        $this->pdo->exec('CREATE TABLE squadre_giocatori (giocatore_id INTEGER, squadra_id INTEGER, ruolo TEXT)');
        $this->pdo->exec("INSERT INTO squadre VALUES (1, 'Destinazione', 'coppa'), (2, 'Rivali', 'coppa'), (3, 'Altro torneo', 'lega')");
        $this->pdo->exec('INSERT INTO squadre_giocatori VALUES (10, 2, NULL), (11, 3, NULL), (12, 1, NULL)');
        $this->pdo->exec("INSERT INTO squadre_giocatori VALUES (13, 2, 'Portiere'), (14, 2, ' portiere '), (15, 2, 'Difensore'), (16, 2, ''), (17, 2, 'Portiere'), (17, 3, 'Attaccante'), (18, 1, 'Portiere'), (18, 2, 'Attaccante')");
    }
    public function prepare($sql) {
        $this->queries++;
        return new class($this->pdo->prepare($sql)) {
            private array $params = [];
            public function __construct(private PDOStatement $stmt) {}
            public function bind_param($types, ...$params) { $this->params = $params; }
            public function execute() { return $this->stmt->execute($this->params); }
            public function get_result() { return $this; }
            public function fetch_assoc() { return $this->stmt->fetch(PDO::FETCH_ASSOC); }
            public function close() {}
        };
    }
};
$reflection = new ReflectionClass(SquadraGiocatore::class);
$model = $reflection->newInstanceWithoutConstructor();
$property = $reflection->getProperty('conn');
$property->setAccessible(true);
$property->setValue($model, $db);
function check_team_conflict(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected team conflict result');
}
check_team_conflict($model->squadreInConflitto(10, 1, 'Attaccante') === ['Rivali']);
check_team_conflict($model->squadreInConflitto(10, 1, '') === ['Rivali']);
check_team_conflict($model->squadreInConflitto(11, 1, 'Difensore') === []);
check_team_conflict($model->squadreInConflitto(12, 1, 'Centrocampista') === []);
check_team_conflict($model->squadreInConflitto(99, 1, '') === []);
// Existing goalkeepers may join another team as outfield players.
check_team_conflict($model->squadreInConflitto(13, 1, 'Attaccante') === []);
check_team_conflict($model->squadreInConflitto(14, 1, '') === []);
// Named, empty and NULL outfield roles must still block a second outfield team.
check_team_conflict($model->squadreInConflitto(15, 1, 'Difensore') === ['Rivali']);
check_team_conflict($model->squadreInConflitto(16, 1, '') === ['Rivali']);
// Only associations in this tournament count.
check_team_conflict($model->squadreInConflitto(17, 1, 'Attaccante') === []);
// Changing a destination goalkeeper to outfield conflicts with another outfield team.
check_team_conflict($model->squadreInConflitto(18, 1, 'Attaccante') === ['Rivali']);
$queries = $db->queries;
check_team_conflict($model->squadreInConflitto(10, 1, 'Portiere') === []);
check_team_conflict($model->squadreInConflitto(10, 1, ' portiere ') === []);
check_team_conflict($db->queries === $queries);
echo "Player team conflicts and goalkeeper exemption passed.\n";
