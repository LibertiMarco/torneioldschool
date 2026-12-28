const assert = require('node:assert/strict');
const bracket = require('../tornei/cup-bracket.js');
const fixture = (home, away, round, goalsHome=3, goalsAway=1, extra={}) => ({
  fase:'GOLD', fase_round:round, squadra_casa:home, squadra_ospite:away,
  gol_casa:goalsHome, gol_ospite:goalsAway, giocata:1, ...extra
});
const matches = [
  fixture('Anderlecht','Milan','QUARTI',3,4),
  fixture('NEC','Leverkusen','QUARTI',2,6),
  fixture('Crystal Palace','Hoffenheim','QUARTI',4,7),
  fixture('Atalanta','Roma','QUARTI',5,6),
  fixture('Roma','Milan','SEMIFINALE',5,6),
  fixture('Hoffenheim','Leverkusen','SEMIFINALE',7,8),
  fixture('Milan','Leverkusen','FINALE',null,null,{giocata:0})
];
const teams = matches.slice(0,4).flatMap(g=>[g.squadra_casa,g.squadra_ospite]);
const seeds = teams.map(name=>({name,label:name}));
const result = bracket.build(seeds,matches,'GOLD');
assert.equal(result.filter(g=>!g.template).length,matches.length);
assert.deepEqual(result.filter(g=>g.fase_round==='QUARTI').map(g=>bracket.winner([g],'').name),
 ['Roma','Milan','Hoffenheim','Leverkusen']);
// The same rule applies from the round of 16 to quarterfinals.
const round16 = teams.map((name,i)=>fixture(name,'Opponent '+i,'OTTAVI'));
const full = bracket.build([...teams,...teams.map((_,i)=>'Opponent '+i)].map(name=>({name,label:name})), [...round16,...matches], 'GOLD');
for (const [earlier,later] of [['OTTAVI','QUARTI'],['QUARTI','SEMIFINALE']]) {
 const before=full.filter(g=>g.fase_round===earlier), after=full.filter(g=>g.fase_round===later);
 after.forEach((g,i)=>assert.deepEqual(before.slice(i*2,i*2+2).map(m=>bracket.winner([m],'').name),[g.squadra_casa,g.squadra_ospite]));
}
for (const n of [2,4,8,16,32,64]) {
 const empty=bracket.build(Array.from({length:n},(_,i)=>({name:'Team '+i,label:String(i)})),[],'GOLD');
 assert.equal(empty.length,n-1);
}
console.log('Bracket round alignment: OK');
