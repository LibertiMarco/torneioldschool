<?php
require_once __DIR__ . '/../includi/tournament_admin_visibility.php';
$adminVisibleSql = tournament_admin_visible_sql();
$adminVisibleTa = tournament_admin_visible_sql('ta');
$adminVisibleTx = tournament_admin_visible_sql('tx');
require_once __DIR__ . '/../includi/graphics_guard.php';
require_once __DIR__ . '/../includi/db.php';
$embedded = isset($_GET['embed']) && $_GET['embed'] === '1';

$partite = [];
$coverTournaments = [];
$tournamentResult = $conn->query("SELECT id,nome,filetorneo,img,categoria FROM tornei WHERE {$adminVisibleSql} ORDER BY id");
if ($tournamentResult) {
  $coverTournaments = $tournamentResult->fetch_all(MYSQLI_ASSOC);
  $tournamentResult->free();
}
$stmt = $conn->prepare(
  "SELECT p.id, p.torneo,
          COALESCE((SELECT t.nome FROM tornei t
            WHERE t.nome=p.torneo OR t.filetorneo=p.torneo
               OR REPLACE(REPLACE(t.filetorneo,'.php',''),'.html','')=REPLACE(REPLACE(p.torneo,'.php',''),'.html','')
            LIMIT 1),p.torneo) AS torneo_nome,
          (SELECT t.id FROM tornei t
            WHERE t.nome=p.torneo OR t.filetorneo=p.torneo
               OR REPLACE(REPLACE(t.filetorneo,'.php',''),'.html','')=REPLACE(REPLACE(p.torneo,'.php',''),'.html','')
            LIMIT 1) AS torneo_id,
          (SELECT t.img FROM tornei t
            WHERE t.nome=p.torneo OR t.filetorneo=p.torneo
               OR REPLACE(REPLACE(t.filetorneo,'.php',''),'.html','')=REPLACE(REPLACE(p.torneo,'.php',''),'.html','')
            LIMIT 1) AS torneo_img,
          (SELECT t.categoria FROM tornei t
            WHERE t.nome=p.torneo OR t.filetorneo=p.torneo
               OR REPLACE(REPLACE(t.filetorneo,'.php',''),'.html','')=REPLACE(REPLACE(p.torneo,'.php',''),'.html','')
            LIMIT 1) AS torneo_categoria,
          p.campo,p.fase,p.fase_round,p.giornata,p.squadra_casa,p.squadra_ospite,
          p.gol_casa,p.gol_ospite,p.giocata,p.data_partita,
          sc.logo AS logo_casa,so.logo AS logo_ospite
   FROM partite p
   LEFT JOIN squadre sc ON sc.nome=p.squadra_casa AND sc.torneo=p.torneo
   LEFT JOIN squadre so ON so.nome=p.squadra_ospite AND so.torneo=p.torneo
   WHERE (p.giocata=1 OR (p.giocata=0 AND p.data_partita BETWEEN DATE_SUB(CURDATE(),INTERVAL 7 DAY) AND CURDATE()))
      AND EXISTS (SELECT 1 FROM tornei ta
        WHERE (ta.nome=p.torneo OR ta.filetorneo=p.torneo
           OR REPLACE(REPLACE(ta.filetorneo,'.php',''),'.html','')=REPLACE(REPLACE(p.torneo,'.php',''),'.html',''))
          AND {$adminVisibleTa})
     AND NOT EXISTS (SELECT 1 FROM tornei tx
       WHERE (tx.nome=p.torneo OR tx.filetorneo=p.torneo
          OR REPLACE(REPLACE(tx.filetorneo,'.php',''),'.html','')=REPLACE(REPLACE(p.torneo,'.php',''),'.html',''))
         AND NOT {$adminVisibleTx})
   ORDER BY p.data_partita DESC,p.ora_partita DESC,p.id DESC"
);
if ($stmt && $stmt->execute()) {
  $result = $stmt->get_result();
  while ($row = $result->fetch_assoc()) $partite[] = $row;
  $stmt->close();
}
?>
<!doctype html>
<html lang="it">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Copertina partite</title>
  <link rel="stylesheet" href="/style.min.css?v=20251126">
  <style>
    :root{color-scheme:dark;font-family:Inter,Arial,sans-serif;--gold:#e8bd45;--muted:#aebdca}
    *{box-sizing:border-box}body{margin:0;background:#07111d;color:#fff}main{width:min(1500px,calc(100% - 28px));margin:28px auto 60px}a{color:#9bcaff}h1{margin:12px 0 6px}.intro{color:var(--muted)}
    .workspace{display:grid;grid-template-columns:minmax(320px,420px) minmax(0,1fr);gap:24px;align-items:start}.controls,.card{background:#101e2d;border:1px solid #ffffff12;border-radius:18px;box-shadow:0 18px 50px #0005}.controls{padding:18px;position:sticky;top:16px}.fields{display:grid;grid-template-columns:1fr 1fr;gap:13px}.wide{grid-column:1/-1}label{display:grid;gap:6px;font-size:14px;font-weight:750}input,select,button{width:100%;border:1px solid #ffffff18;border-radius:10px;padding:11px 12px;font:inherit}input,select{background:#081522;color:#fff}input[type=range]{padding:4px 0;accent-color:var(--gold)}button{border:0;cursor:pointer;background:var(--gold);color:#101722;font-weight:850}.range-value{color:var(--muted);font-size:12px}.status{min-height:22px;margin-top:14px;color:#b9cad9}
    .previews{display:grid;grid-template-columns:minmax(280px,.75fr) minmax(360px,1.25fr);gap:22px}.card{padding:15px}.head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}.head h2{margin:0;font-size:18px}.head button{width:auto;padding:9px 13px}canvas{display:block;width:100%;height:auto;margin:auto;background:#091522;box-shadow:0 12px 32px #0008}#reelCanvas{max-width:420px}#youtubeCanvas{max-width:720px}
    @media(max-width:1050px){.workspace{grid-template-columns:minmax(0,52%) minmax(0,48%);gap:10px}.controls{position:sticky;top:8px;padding:12px}body.with-site-header .controls{top:90px}.previews{grid-template-columns:1fr;gap:12px}.card{padding:8px}.head{align-items:flex-start;flex-direction:column}.head button{width:100%;font-size:12px}}@media(max-width:760px){main{width:min(100% - 10px,1500px);margin-left:auto;margin-right:auto}.fields{grid-template-columns:1fr}.wide{grid-column:auto}label{font-size:12px}input,select,button{padding:8px 7px;font-size:12px}.head h2{font-size:14px}}
    body.with-site-header>main{margin-top:110px}
    html,body{height:auto}body{display:block}
    body.is-embedded{display:flow-root;min-height:0}
    .controls [hidden]{display:none!important}
    .hint{color:var(--muted);font-size:12px;line-height:1.5}.card>button{margin-bottom:8px}
    @media(max-width:760px){.workspace{grid-template-columns:1fr}.controls{position:static}.previews{grid-template-columns:1fr}}
    html,body{height:auto}body{display:block}
    body.is-embedded{display:flow-root;min-height:0}
  </style>
  <link rel="stylesheet" href="/api/grafiche_file_inputs.css?v=20261007">
</head>
<body class="<?= $embedded ? 'is-embedded' : 'with-site-header' ?>">
<?php if (!$embedded): ?><?php include __DIR__ . '/../includi/header.php'; ?><?php endif; ?>
<main>
  <?php if (!$embedded): ?><a href="/admin_dashboard.php">Torna alla dashboard</a><?php endif; ?>
  <h1><?= $embedded ? 'COPERTINE' : 'Copertina partite' ?></h1>
  <p class="intro">Crea copertine Reel e YouTube per partite, amichevoli e tornei di un giorno: gironi e semifinali per campo, più una finale speciale. Modifica ogni foto direttamente nell’anteprima con mouse o touch.</p>
  <div class="workspace">
    <section class="controls"><div class="fields">
      <label class="wide">Tipo copertina<select id="coverMode"><option value="tournament">Partita di torneo</option><option value="oneday">Torneo di un giorno</option><option value="friendly">Amichevole</option></select></label>
      <div id="competitionFields" class="wide fields">
      <label class="wide">Torneo<select id="tournament"><option value="">Seleziona il torneo</option></select></label>
      <label>Fase<select id="phase" disabled><option value="">Seleziona la fase</option></select></label>
      <label>Giornata / turno<select id="round" disabled><option value="">Seleziona la giornata</option></select></label>
      <label class="wide">Partita<select id="match" disabled><option value="">Seleziona la partita</option></select></label>
      </div>
      <div id="scoreFields" class="wide fields" hidden>
        <label>Gol casa<input id="scoreHome" type="number" min="0" value="0"></label>
        <label>Gol ospite<input id="scoreAway" type="number" min="0" value="0"></label>
        <div id="scoreNote" class="wide range-value"></div>
      </div>
      <div id="oneDayFields" class="wide fields" hidden>
        <label class="wide">Torneo di un giorno<select id="oneDayTournament"></select></label>
        <label>Nome primo campo<input id="oneDayField1" maxlength="100" placeholder="Nome campo"></label>
        <label>Nome secondo campo<input id="oneDayField2" maxlength="100" placeholder="Nome campo"></label>
        <label class="wide">Copertina<select id="oneDayStage">
          <option value="group1">Highlights girone · campo 1</option>
          <option value="group2">Highlights girone · campo 2</option>
          <option value="semi1">Semifinale · campo 1</option>
          <option value="semi2">Semifinale · campo 2</option>
          <option value="final">Finale speciale</option>
        </select></label>
        <p class="hint wide">Cinque copertine, ciascuna in formato Reel e YouTube. Inserisci due nomi diversi per i campi e scarica le varianti dal selettore.</p>
      </div>
      <label class="wide">Foto dei capitani<input id="photo" type="file" accept="image/png,image/jpeg,image/webp"></label>
      <label>Zoom <span id="zoomValue" class="range-value">100%</span><input id="zoom" type="range" min="100" max="250" value="100"></label>
      <label>Posizione orizzontale <span id="xValue" class="range-value">50%</span><input id="posX" type="range" min="0" max="100" value="50"></label>
      <label class="wide">Posizione verticale <span id="yValue" class="range-value">0%</span><input id="posY" type="range" min="0" max="100" value="0"></label>
    </div><div id="status" class="status" aria-live="polite"></div></section>
    <section class="previews">
      <article class="card"><div class="head"><h2>Copertina Reel</h2><button id="downloadReel" type="button">Scarica PNG</button></div><canvas id="reelCanvas" width="1080" height="1920"></canvas></article>
      <article class="card"><div class="head"><h2>Copertina YouTube</h2><button id="downloadYoutube" type="button">Scarica PNG</button></div><canvas id="youtubeCanvas" width="1280" height="720"></canvas></article>
    </section>
  </div>
</main>
<?php if (!$embedded): ?><div id="footer-container"></div><?php endif; ?>
<script src="/api/matchday-renderer.js?v=20261007-date-range"></script>
<script src="/api/copertine-colori.js?v=20261010"></script>
<script src="/api/grafiche_frame_height.js?v=20261006"></script>
<script src="/api/grafiche_foto_touch.js?v=20261112-native-handles"></script>
<script id="coverTournaments" type="application/json"><?= json_encode($coverTournaments,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<script>
const matches=<?= json_encode($partite,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
const $=id=>document.getElementById(id);let selected=null,photo=null,brand=null,homeLogo=null,awayLogo=null,tournamentLogo=null;
const coverColors=CoverColors.assign([
  ...JSON.parse(document.getElementById('coverTournaments').textContent||'[]'),
  ...matches.map(m=>({id:m.torneo_id,nome:m.torneo_nome||m.torneo,filetorneo:m.torneo}))
]);
const upper=(v,f='')=>String(v||f).trim().toUpperCase();const safe=v=>String(v||'copertina').normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[^a-z0-9]+/gi,'-').replace(/^-|-$/g,'').toLowerCase();
function loadImage(src){return new Promise(resolve=>{if(!src)return resolve(null);const img=new Image();img.onload=()=>resolve(img);img.onerror=()=>resolve(null);img.src=src})}function fileImage(file){return new Promise((resolve,reject)=>{if(!file)return resolve(null);const r=new FileReader();r.onload=async()=>resolve(await loadImage(r.result));r.onerror=reject;r.readAsDataURL(file)})}
function coverCompetitionTheme(){return window.MatchdayRenderer.tournamentTheme({nome:selected?.torneo_nome||selected?.torneo||matches.find(m=>String(m.torneo)===$('tournament').value)?.torneo_nome||$('tournament').value})}
function coverAccent(){if(isFriendly())return '#fff';const palette=coverCompetitionTheme();return ['brasileirao','mcleague'].includes(palette.competition)?palette.secondary:'#fff'}
function theme(){if(isFriendly())return '#08243b';const match=selected||matches.find(m=>String(m.torneo)===$('tournament').value);return coverColors.get({id:match?.torneo_id,nome:match?.torneo_nome||match?.torneo,filetorneo:match?.torneo})||'#08243b'}
function contain(ctx,img,x,y,w,h){if(!img?.naturalWidth)return;const s=Math.min(w/img.naturalWidth,h/img.naturalHeight),dw=img.naturalWidth*s,dh=img.naturalHeight*s;ctx.drawImage(img,x+(w-dw)/2,y+(h-dh)/2,dw,dh)}
function cover(ctx,img,x,y,w,h,type){if(!img?.naturalWidth)return;const zoom=Number($('zoom').value)/100,s=Math.max(w/img.naturalWidth,h/img.naturalHeight)*zoom,px=Number($('posX').value)/100,py=Number($('posY').value)/100;const base={x:x-(img.naturalWidth*s-w)*px,y:y-(img.naturalHeight*s-h)*py,w:img.naturalWidth*s,h:img.naturalHeight*s};const box=PhotoTouchEditor.transform(type,img,{x,y,w,h},base);ctx.drawImage(img,box.x,box.y,box.w,box.h)}
function fit(ctx,text,max,start,min=18,weight=800,font='Arial'){let size=start;do{ctx.font=`${weight} ${size}px ${font}`;if(ctx.measureText(text).width<=max)break;size-=2}while(size>min)}
function score(side){const input=side==='home'?$('scoreHome'):$('scoreAway');return Math.max(0,Number.parseInt(input.value||'0',10)||0)}
function tournamentImageBox(ctx,x,y,size){contain(ctx,tournamentLogo||brand,x,y,size,size)}
function base(ctx,w,h){ctx.fillStyle=theme();ctx.fillRect(0,0,w,h)}
function placeholder(ctx,x,y,w,h){ctx.fillStyle='#15283a';ctx.fillRect(x,y,w,h);ctx.fillStyle='#aebdca';ctx.textAlign='center';ctx.font='700 24px Arial';ctx.fillText('CARICA LA FOTO DEI CAPITANI',x+w/2,y+h/2)}
function isFriendly(){return $('coverMode').value==='friendly'}
function teamSymbol(ctx,side,x,y,w,h){
  contain(ctx,side==='home'?homeLogo||brand:awayLogo||brand,x,y,w,h);
}
function chooseCoverMode(){
  $('competitionFields').hidden=isFriendly();
  if(isFriendly()){
    selected=null;
    homeLogo=awayLogo=tournamentLogo=null;
    $('scoreFields').hidden=true;
    $('status').textContent='Carica la foto dei capitani.';
    draw();
  }else{
    chooseMatch().catch(()=>{$('status').textContent='Errore durante il caricamento della partita.'});
  }
}
function drawFriendlyReel(){
  const canvas=$('reelCanvas'),ctx=canvas.getContext('2d'),center=canvas.width/2;
  const [x,y,w,h,radius]=[38,620,1004,845,48];
  const logoY=1605,logoRadius=98,logoSize=176;
  base(ctx,canvas.width,canvas.height);
  ctx.fillStyle='#fff';
  ctx.textAlign='center';
  fit(ctx,'MATCH AMICHEVOLE',canvas.width-80,96,36,900,'Georgia');
  ctx.fillText('MATCH AMICHEVOLE',center,390);

  ctx.beginPath();
  ctx.roundRect(x,y,w,h,radius);
  ctx.save();
  ctx.clip();
  photo?cover(ctx,photo,x,y,w,h,'reel'):placeholder(ctx,x,y,w,h);
  ctx.restore();
  ctx.strokeStyle='#fff';
  ctx.lineWidth=7;
  ctx.stroke();

  ctx.fillStyle='#fff';
  ctx.beginPath();
  ctx.arc(center,logoY,logoRadius,0,Math.PI*2);
  ctx.fill();
  contain(ctx,brand,center-logoSize/2,logoY-logoSize/2,logoSize,logoSize);
}
$('coverMode').onchange=chooseCoverMode;
function drawReel(){const c=$('reelCanvas'),ctx=c.getContext('2d');base(ctx,c.width,c.height);ctx.fillStyle=coverAccent();ctx.textAlign='center';ctx.font='900 108px Georgia';ctx.fillText('HIGHLIGHTS',540,185);teamSymbol(ctx,'home',55,245,245,280);teamSymbol(ctx,'away',780,245,245,280);ctx.font='400 174px Arial';ctx.strokeStyle=coverCompetitionTheme().competition==='mcleague'?coverAccent():'#fff';ctx.lineWidth=5;ctx.strokeText(`${score('home')} - ${score('away')}`,540,455);ctx.save();ctx.beginPath();ctx.roundRect(38,620,1004,845,48);ctx.clip();photo?cover(ctx,photo,38,620,1004,845,'reel'):placeholder(ctx,38,620,1004,845);ctx.restore();ctx.strokeStyle=coverAccent();ctx.lineWidth=7;ctx.beginPath();ctx.roundRect(38,620,1004,845,48);ctx.stroke();ctx.fillStyle='#fff';ctx.beginPath();ctx.arc(310,1605,98,0,Math.PI*2);ctx.fill();contain(ctx,brand,222,1517,176,176);tournamentImageBox(ctx,675,1510,195);ctx.fillStyle=coverAccent();ctx.textAlign='center';ctx.font='900 82px Arial';fit(ctx,upper(selected?.torneo_categoria,'CALCIO'),900,82,44,900);ctx.fillText(upper(selected?.torneo_categoria,'CALCIO'),540,1850,900)}
function drawYoutube(){
  const canvas=$('youtubeCanvas'),ctx=canvas.getContext('2d'),friendly=isFriendly();
  base(ctx,canvas.width,canvas.height);
  ctx.save();
  ctx.beginPath();
  ctx.rect(690,0,590,720);
  ctx.clip();
  photo?cover(ctx,photo,690,0,590,720,'youtube'):placeholder(ctx,690,0,590,720);
  ctx.restore();
  ctx.fillStyle=coverAccent();
  ctx.textAlign='left';
  ctx.font='900 72px Georgia';
  ctx.fillText(friendly?'AMICHEVOLE':'HIGHLIGHTS',55,95);
  if(!friendly){
    teamSymbol(ctx,'home',45,175,185,185);
    teamSymbol(ctx,'away',45,385,185,185);
    ctx.font='400 170px Arial';
    ctx.strokeStyle=coverCompetitionTheme().competition==='mcleague'?coverAccent():'#fff';
    ctx.lineWidth=5;
    ctx.strokeText(String(score('home')),275,335);
    ctx.strokeText(String(score('away')),275,555);
    tournamentImageBox(ctx,1145,10,125);
  }
  ctx.fillStyle='#fff';
  ctx.beginPath();
  ctx.arc(690,370,75,0,Math.PI*2);
  ctx.fill();
  contain(ctx,brand,624,304,132,132);
  if(!friendly){
    const category=upper(selected?.torneo_categoria,'CALCIO');
    ctx.fillStyle=coverAccent();
    ctx.textAlign='left';
    fit(ctx,category,500,48,28,900);
    ctx.fillText(category,70,675,500);
  }
}
function draw(){[$('zoomValue').textContent,$('xValue').textContent,$('yValue').textContent]=[$('zoom').value+'%',$('posX').value+'%',$('posY').value+'%'];PhotoTouchEditor.sync('reel',photo);PhotoTouchEditor.sync('youtube',photo);if(isFriendly()){drawFriendlyReel()}else{drawReel()}drawYoutube()}
function unique(items,key){const m=new Map;items.forEach(i=>{const k=key(i);if(k&&!m.has(k))m.set(k,i)});return[...m.entries()]}function options(el,label,items){el.innerHTML='';el.append(new Option(label,''));items.forEach(([v,l])=>el.append(new Option(l,v)));el.disabled=!items.length}
function roundKey(m){return m.fase_round?`r:${m.fase_round}`:`g:${m.giornata??''}`}function roundLabel(m){return m.fase_round?String(m.fase_round).replaceAll('_',' '):(m.giornata?`GIORNATA ${m.giornata}`:'TURNO UNICO')}
function clearSelected(){selected=null;$('scoreFields').hidden=true;homeLogo=null;awayLogo=null;tournamentLogo=null;draw()}
function tournaments(){options($('tournament'),'Seleziona il torneo',unique(matches,m=>String(m.torneo)).map(([k,m])=>[k,m.torneo_nome||m.torneo]))}function chooseTournament(){const rows=matches.filter(m=>String(m.torneo)===$('tournament').value);options($('phase'),'Seleziona la fase',unique(rows,m=>String(m.fase)).map(([k])=>[k,k.replaceAll('_',' ')]));options($('round'),'Seleziona la giornata',[]);options($('match'),'Seleziona la partita',[]);clearSelected()}function choosePhase(){const rows=matches.filter(m=>String(m.torneo)===$('tournament').value&&String(m.fase)===$('phase').value);options($('round'),'Seleziona la giornata',unique(rows,roundKey).map(([k,m])=>[k,roundLabel(m)]));options($('match'),'Seleziona la partita',[]);clearSelected()}function chooseRound(){const rows=matches.filter(m=>String(m.torneo)===$('tournament').value&&String(m.fase)===$('phase').value&&roundKey(m)===$('round').value);options($('match'),'Seleziona la partita',rows.map(m=>[String(m.id),`${m.squadra_casa} ${m.gol_casa??0}-${m.gol_ospite??0} ${m.squadra_ospite}${Number(m.giocata)===1?'':' (non terminata)'}`]));clearSelected()}
let matchLoadVersion=0;
async function chooseMatch(){
  const version=++matchLoadVersion;
  const match=matches.find(m=>String(m.id)===$('match').value)||null;
  const images=await Promise.all([loadImage(match?.logo_casa),loadImage(match?.logo_ospite),loadImage(match?.torneo_img)]);
  if(version!==matchLoadVersion||isFriendly())return;
  selected=match;[homeLogo,awayLogo,tournamentLogo]=images;
  $('scoreFields').hidden=!selected;
  if(selected){const finished=Number(selected.giocata)===1;$('scoreHome').value=selected.gol_casa??0;$('scoreAway').value=selected.gol_ospite??0;$('scoreHome').readOnly=finished;$('scoreAway').readOnly=finished;$('scoreNote').textContent=finished?'Partita terminata: il risultato è bloccato.':'Partita non terminata: puoi modificare i gol solamente per questa copertina.'}
  $('status').textContent=selected?'Partita, scudetti e torneo caricati. Ora inserisci la foto dei capitani.':'';draw();
}
const isIOS=/iP(hone|ad|od)/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
const canvasBlob=canvas=>new Promise((resolve,reject)=>canvas.toBlob(blob=>blob?resolve(blob):reject(new Error('Impossibile creare il PNG.')),'image/png'));
async function download(id,name){const canvas=$(id),fallbackWindow=isIOS&&!navigator.share?window.open('about:blank','_blank'):null;try{const blob=await canvasBlob(canvas),file=new File([blob],name,{type:'image/png'});if(navigator.share&&(!navigator.canShare||navigator.canShare({files:[file]}))){await navigator.share({files:[file],title:name});$('status').textContent='Nel pannello Condividi scegli “Salva immagine”.';return}const url=URL.createObjectURL(blob);if(fallbackWindow){fallbackWindow.location.href=url;$('status').textContent='Tieni premuta l’immagine e scegli “Salva in Foto”.';setTimeout(()=>URL.revokeObjectURL(url),60000);return}const a=document.createElement('a');a.download=name;a.href=url;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),2000)}catch(error){if(fallbackWindow)fallbackWindow.close();if(error?.name!=='AbortError')$('status').textContent=error.message}}
$('tournament').onchange=chooseTournament;$('phase').onchange=choosePhase;$('round').onchange=chooseRound;$('match').onchange=()=>chooseMatch().catch(()=>{$('status').textContent='Errore durante il caricamento della partita.'});$('photo').onchange=async()=>{photo=await fileImage($('photo').files?.[0]);draw()};['zoom','posX','posY'].forEach(id=>$(id).oninput=()=>{PhotoTouchEditor.reset('reel');PhotoTouchEditor.reset('youtube');draw()});['scoreHome','scoreAway'].forEach(id=>$(id).oninput=draw);$('downloadReel').onclick=()=>download('reelCanvas',isFriendly()?'reel-match-amichevole.png':`reel-${safe(selected?.squadra_casa)}-${safe(selected?.squadra_ospite)}.png`);$('downloadYoutube').onclick=()=>download('youtubeCanvas',isFriendly()?'youtube-match-amichevole.png':`youtube-${safe(selected?.squadra_casa)}-${safe(selected?.squadra_ospite)}.png`);
PhotoTouchEditor.init({autoEnable:true,resetButton:true,onChange:draw,canvases:[{type:'reel',id:'reelCanvas',maxWidth:420},{type:'youtube',id:'youtubeCanvas',maxWidth:720}]});
(async()=>{brand=await loadImage('/img/logo_old_school.png');if(isIOS){$('downloadReel').textContent='Salva immagine';$('downloadYoutube').textContent='Salva immagine'}tournaments();draw()})();
<?php if (!$embedded): ?>fetch('/includi/footer.html').then(response=>response.text()).then(html=>{document.getElementById('footer-container').innerHTML=html;}).catch(()=>{});<?php endif; ?>
</script><script src="/api/copertine-giorno.js?v=20261230"></script></body></html>
