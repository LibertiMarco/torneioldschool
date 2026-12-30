/* Copertine del torneo in giornata, in entrambi i formati. */
(() => {
  const tournaments = JSON.parse($('coverTournaments').textContent || '[]');
  const isOneDay = () => $('coverMode').value === 'oneday';
  const originalDraw = draw, originalMode = chooseCoverMode;
  let generation = 0;
  const tournament = () => tournaments.find(t => String(t.id) === $('oneDayTournament').value);
  const field = () => $('oneDayField' + ($('oneDayStage').value.endsWith('2') ? '2' : '1')).value.trim();
  const final = () => $('oneDayStage').value === 'final';
  const stage = () => final() ? 'LA FINALE' : $('oneDayStage').value.startsWith('semi') ? 'SEMIFINALE' : 'GIRONE';
  const valid = () => {
    const a = $('oneDayField1').value.trim(), b = $('oneDayField2').value.trim();
    return tournament() && a && b && a.toLocaleLowerCase('it') !== b.toLocaleLowerCase('it');
  };
  $('oneDayTournament').append(new Option('Seleziona il torneo', ''));
  tournaments.forEach(t => $('oneDayTournament').append(new Option(t.nome, t.id)));
  function line(ctx, text, x, y, width, size, color = '#fff', font = 'Arial') {
    ctx.fillStyle = color;
    fit(ctx, text, width, size, 14, 900, font);
    ctx.fillText(text, x, y, width);
  }
  function render(id) {
    const c = $(id), ctx = c.getContext('2d'), portrait = id === 'reelCanvas';
    const w = c.width, h = c.height, gold = final(), accent = gold ? '#f6d477' : '#72e4eb';
    const t = tournament(), color = coverColors.get(t || {}) || '#123d59';
    const gradient = ctx.createLinearGradient(0, 0, w, h);
    gradient.addColorStop(0, gold ? '#332516' : color);
    gradient.addColorStop(1, '#050c18');
    ctx.fillStyle = gradient; ctx.fillRect(0, 0, w, h);
    ctx.save();
    ctx.strokeStyle = accent; ctx.globalAlpha = .12; ctx.lineWidth = 2;
    for (let x = -h; x < w; x += 95) {
      ctx.beginPath(); ctx.moveTo(x, h); ctx.lineTo(x + h, 0); ctx.stroke();
    }
    ctx.restore();
    // Una cornice fotografica inclinata accompagna la testata editoriale.
    const box = portrait ? {x: 54, y: 655, w: 972, h: 800} : {x: 730, y: 48, w: 500, h: 624};
    ctx.save(); ctx.beginPath(); ctx.roundRect(box.x, box.y, box.w, box.h, 32); ctx.clip();
    if (photo) cover(ctx, photo, box.x, box.y, box.w, box.h, portrait ? 'reel' : 'youtube');
    else placeholder(ctx, box.x, box.y, box.w, box.h);
    const shade = ctx.createLinearGradient(0, box.y, 0, box.y + box.h);
    shade.addColorStop(0, '#0000'); shade.addColorStop(1, '#020914aa');
    ctx.fillStyle = shade; ctx.fillRect(box.x, box.y, box.w, box.h); ctx.restore();
    ctx.strokeStyle = accent; ctx.lineWidth = gold ? 8 : 4;
    ctx.beginPath(); ctx.roundRect(box.x, box.y, box.w, box.h, 32); ctx.stroke();
    ctx.textAlign = 'left';
    const x = portrait ? 64 : 48, max = portrait ? 952 : 630;
    line(ctx, gold ? 'OLD SCHOOL / FINAL EDITION' : 'OLD SCHOOL / HIGHLIGHTS', x, portrait ? 120 : 70, max, portrait ? 34 : 24, accent);
    line(ctx, upper(t?.nome, 'SELEZIONA IL TORNEO'), x, portrait ? 220 : 155, max, portrait ? 66 : 42);
    line(ctx, gold ? 'LA' : 'HIGHLIGHTS', x, portrait ? 405 : 280, max, portrait ? 130 : 70, accent, 'Georgia');
    line(ctx, gold ? 'FINALE' : stage(), x, portrait ? 555 : 380, max, portrait ? 150 : 90, '#fff', 'Georgia');
    line(ctx, gold ? 'UNA NOTTE. UN SOLO CAMPIONE.' : 'CAMPO', x, portrait ? 1560 : 455, max, portrait ? 42 : 27, accent);
    if (!gold) line(ctx, upper(field(), 'NOME CAMPO'), x, portrait ? 1650 : 520, max, portrait ? 74 : 47);
    if (gold) {
      // Emblema geometrico della coppa, riservato alla finale.
      const tx = portrait ? 870 : 610, ty = portrait ? 1510 : 430;
      ctx.fillStyle = accent; ctx.beginPath();
      ctx.moveTo(tx - 40, ty); ctx.lineTo(tx + 40, ty);
      ctx.lineTo(tx + 24, ty + 48); ctx.lineTo(tx - 24, ty + 48); ctx.closePath(); ctx.fill();
      ctx.fillRect(tx - 5, ty + 48, 10, 25); ctx.fillRect(tx - 29, ty + 73, 58, 8);
    }
    const logoY = portrait ? 1730 : 582;
    contain(ctx, brand, x, logoY, portrait ? 115 : 88, portrait ? 115 : 88);
    contain(ctx, tournamentLogo, portrait ? 865 : 530, logoY, portrait ? 130 : 90, portrait ? 130 : 90);
    line(ctx, upper(t?.categoria, 'CALCIO'), portrait ? 215 : 155, portrait ? 1810 : 638, portrait ? 600 : 350, portrait ? 38 : 24, accent);
  }
  draw = function() {
    if (!isOneDay()) return originalDraw();
    PhotoTouchEditor.sync('reel', photo); PhotoTouchEditor.sync('youtube', photo);
    $('zoomValue').textContent = $('zoom').value + '%';
    $('xValue').textContent = $('posX').value + '%'; $('yValue').textContent = $('posY').value + '%';
    render('reelCanvas'); render('youtubeCanvas');
    $('status').textContent = valid() ? 'Scegli una delle cinque copertine e scaricala in Reel o YouTube.' : 'Seleziona il torneo e inserisci due nomi diversi per i campi.';
  };
  async function selectTournament() {
    const version = ++generation, t = tournament();
    tournamentLogo = null;
    const rows = matches.filter(m => String(m.torneo_id) === String(t?.id));
    const fields = [...new Set(rows.map(m => String(m.campo || '').trim()).filter(Boolean))].sort((a,b) => a.localeCompare(b, 'it'));
    $('oneDayField1').value = fields[0] || ''; $('oneDayField2').value = fields[1] || '';
    draw();
    const logo = await loadImage(t?.img);
    if (version !== generation || !isOneDay()) return;
    tournamentLogo = logo; draw();
  }
  $('coverMode').onchange = () => {
    ++generation;
    $('oneDayFields').hidden = !isOneDay();
    if (isOneDay()) {
      ++matchLoadVersion;
      $('competitionFields').hidden = true; $('scoreFields').hidden = true;
      selectTournament();
    } else originalMode();
  };
  $('oneDayTournament').onchange = selectTournament;
  ['oneDayField1', 'oneDayField2', 'oneDayStage'].forEach(id => $(id).oninput = draw);
  for (const [button, canvas, prefix] of [['downloadReel','reelCanvas','reel'],['downloadYoutube','youtubeCanvas','youtube']]) {
    const original = $(button).onclick;
    $(button).onclick = () => {
      if (!isOneDay()) return original();
      if (!valid()) { draw(); return; }
      download(canvas, prefix + '-' + safe(tournament().nome) + '-' + $('oneDayStage').value + (final() ? '' : '-' + safe(field())) + '.png');
    };
  }
})();
