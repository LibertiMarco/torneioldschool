const assert = require('node:assert/strict');
const bracket = require('../tornei/cup-bracket.js');
const games = Array.from({length: 8}, (_, i) => ({fase:'SPAREGGIO', squadra_casa:`Casa ${i}`, squadra_ospite:`Ospite ${i}`, gol_casa:2, gol_ospite:1, giocata:1}));
const gold = bracket.spareggioSeeds(games, 'GOLD', 8);
const silver = bracket.spareggioSeeds(games, 'SILVER', 8);
assert.equal(gold.length, 8);
assert.equal(silver.length, 8);
for (let i=0; i<8; i++) {
  assert.equal(gold[i].name, `Casa ${i}`);
  assert.equal(silver[i].name, `Ospite ${i}`);
}
assert.equal(bracket.spareggioSeeds([], 'GOLD', 8).filter(t=>t.name).length, 0);
console.log('Ottavi Gold/Silver: 8 vincitrici, 8 sconfitte, nessuna qualificazione anticipata.');
