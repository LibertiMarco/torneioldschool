const assert = require('node:assert/strict');
const bracket = require('../tornei/cup-bracket.js');
const tables = [{teams: Array.from({length: 24}, (_, i) => ({nome: `Team ${i + 1}`}))}];
const config = {spareggio_start: 17, spareggio_qualificati: 8, qualificati_gold: 16, qualificati_silver: 4, qualificati_bronzo: 4};
const pairs = bracket.spareggioPairs(tables[0].teams, [], 8, 17);
assert.deepEqual(pairs.map(p => [p.home, p.away]), [
  ['Team 17', 'Team 24'], ['Team 18', 'Team 23'], ['Team 19', 'Team 22'], ['Team 20', 'Team 21']
]);
const gold = bracket.mixedSeeds(tables, [], 'GOLD', config, []);
assert.equal(gold.length, 16);
assert.deepEqual(gold.map(s => s.name), tables[0].teams.slice(0, 16).map(t => t.nome));
assert.equal(bracket.build(gold, [], 'GOLD').filter(g => g.fase_round === 'OTTAVI').length, 8);
const games = pairs.map((p, i) => ({id: i + 1, fase: 'SPAREGGIO', fase_leg: 'UNICA',
  squadra_casa: p.home, squadra_ospite: p.away, giocata: 1,
  gol_casa: i % 2 ? 0 : 2, gol_ospite: i % 2 ? 2 : 0}));
const silver = bracket.mixedSeeds(tables, games, 'SILVER', config, []);
const bronze = bracket.mixedSeeds(tables, games, 'BRONZO', config, []);
assert.deepEqual(silver.map(s => s.name), ['Team 17', 'Team 23', 'Team 19', 'Team 21']);
assert.deepEqual(bronze.map(s => s.name), ['Team 24', 'Team 18', 'Team 22', 'Team 20']);
for (const [phase, seeds] of [['SILVER', silver], ['BRONZO', bronze]]) {
  assert.equal(bracket.build(seeds, games, phase).filter(g => g.fase_round === 'SEMIFINALE').length, 2);
  assert(bracket.mixedSeeds(tables, [], phase, config, []).every(s => !s.name));
}
console.log('Legend Fascia B: Gold round of 16, four play-ins, winners to Silver and losers to Bronze passed.');
