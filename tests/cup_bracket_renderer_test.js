const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const bracket = require('../tornei/cup-bracket.js');
const source = fs.readFileSync(require('node:path').join(__dirname, '../api/cup-bracket-renderer.js'), 'utf8');
async function render(size, twoLegRounds = [], finalOnly = false) {
  const seeds = Array.from({length:size}, (_,i)=>({name:'Team '+(i+1),label:String(i+1)}));
  const planned = bracket.build(seeds, [], 'GOLD');
  const games = planned.flatMap((game,i) => {
    const first = {...game,template:false,squadra_casa:'Home '+i,squadra_ospite:'Away '+i};
    return twoLegRounds.includes(game.fase_round)
      ? [{...first,fase_leg:'ANDATA'}, {...first,squadra_casa:first.squadra_ospite,squadra_ospite:first.squadra_casa,fase_leg:'RITORNO'}]
      : [first];
  });
  const boxes=[], texts=[], fills=[], stack=[];
  let x=0,y=0;
  const ctx = new Proxy({
    save(){stack.push([x,y]);},restore(){[x,y]=stack.pop();},translate(dx,dy){x+=dx;y+=dy;},
    roundRect(bx,by,w,h,r){boxes.push({x:x+bx,y:y+by,w,h,r});},
    fillRect(x,y,w,h){fills.push({x,y,w,h});},
    createLinearGradient(){return {addColorStop(){}};},measureText(t){return {width:String(t).length*20};}
  },{get:(obj,key)=>obj[key] || (()=>{})});
  const canvas = {getContext:()=>ctx};
  const sandbox = {window:{TosCupBracket:{...bracket,loadProjection:async()=>({info:{nome:'Test Cup'},games})}},
    document:{createElement:()=>canvas},
    MatchdayRenderer:{tournamentTheme:()=>({primary:'#172b40',secondary:'#dba632'}),loadImage:async()=>null,
      contained:()=>false,text:(ctx,value,tx,ty,w,size)=>texts.push({value,x:x+tx,y:y+ty,w,size})}};
  vm.runInNewContext(source,sandbox);
  await sandbox.window.CupBracketRenderer.draw('test','GOLD');
  const cards=boxes.filter(b=>b.r===(finalOnly ? 28 : 14));
  assert.equal(canvas.width,1080);
  assert.equal(canvas.height,1920,'PNG must always stay in Instagram Story format');
  assert(fills.some(b=>b.x===0 && b.y===0 && b.w===1080 && b.h===canvas.height),'Background must cover the entire PNG');
  for(const card of cards) assert(card.y+card.h < canvas.height-220, 'Tie clipped or overlapping footer');
  const names=texts.filter(t=>/^(Home|Away) /.test(t.value));
  assert.equal(names.length,games.length*2,'A match row disappeared');
  if(!finalOnly) {
    for(const text of names) {
      if (size===16 && /^(Home|Away) 1[23]$/.test(text.value))
        assert.equal(text.size,25,'Semifinal names were compressed');
      const card=cards.find(b=>text.x>=b.x && text.x<=b.x+b.w && text.y>b.y && text.y<b.y+b.h);
      assert(card,'Team outside its card');
    }
    for(const x of new Set(cards.map(b=>b.x))) {
      const col=cards.filter(b=>b.x===x).sort((a,b)=>a.y-b.y);
      for(let i=1;i<col.length;i++) assert(col[i-1].y+col[i-1].h<col[i].y,'Overlapping ties');
    }
  }
  assert(texts.find(t=>t.value==='TORNEIOLDSCHOOL.IT').y < canvas.height);
  return {canvas,texts};
}
(async()=>{
  assert.equal((await render(8)).canvas.height,1920);
  const from16=await render(16,['SEMIFINALE']);
  assert.equal(from16.canvas.height,1920,'Round of 16 must fit the Story');
  assert.equal(from16.texts.filter(t=>t.value==='ANDATA').length,2);
  assert.equal(from16.texts.filter(t=>t.value==='RITORNO').length,2);
  await render(16,['OTTAVI','QUARTI','SEMIFINALE','FINALE']);
  await render(32,['SEMIFINALE']);
  await render(4,['SEMIFINALE']);
  assert.equal((await render(2,[],true)).canvas.height,1920);
  assert.equal((await render(2,['FINALE'],true)).canvas.height,1920);
  console.log('Bracket Story 1080x1920: both semifinal legs, spacing and footer OK');
})().catch(error=>{console.error(error);process.exitCode=1;});

