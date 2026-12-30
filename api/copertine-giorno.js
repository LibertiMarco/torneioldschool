/* Copertine del torneo in giornata, in entrambi i formati. */
(() => {
  const tournaments = JSON.parse($('coverTournaments').textContent || '[]');
  const isOneDay = () => $('coverMode').value === 'oneday';
  const originalDraw = draw, originalMode = chooseCoverMode;
  let generation = 0;
  const tournament = () => tournaments.find(t => String(t.id) === $('oneDayTournament').value);
  const field = index => $('oneDayField' + index).value.trim();
  const final = () => $('oneDayStage').value === 'final';
  const stage = () => final() ? 'LA FINALE' : $('oneDayStage').value.startsWith('semi') ? 'SEMIFINALE' : 'GIRONE';
  const valid = () => {
    const a = $('oneDayField1').value.trim(), b = $('oneDayField2').value.trim();
    return tournament() && (final() || (a && b && a.toLocaleLowerCase('it') !== b.toLocaleLowerCase('it')));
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
    ctx.textAlign = 'left';
    const x = portrait ? 64 : 60, max = w - 2 * x;
    line(ctx, gold ? 'OLD SCHOOL / FINAL EDITION' : 'OLD SCHOOL / HIGHLIGHTS', x, portrait ? 120 : 70, max, portrait ? 34 : 24, accent);
    line(ctx, upper(t?.nome, 'SELEZIONA IL TORNEO'), x, portrait ? 220 : 155, max, portrait ? 66 : 42);
    line(ctx, gold ? 'LA' : 'HIGHLIGHTS', x, portrait ? 405 : 280, max, portrait ? 130 : 70, accent, 'Georgia');
    line(ctx, gold ? 'FINALE' : stage(), x, portrait ? 555 : 380, max, portrait ? 150 : 90, '#fff', 'Georgia');
    if (!gold) {
      [1, 2].forEach((index) => {
        const y = portrait ? 700 + (index - 1) * 440 : 405 + (index - 1) * 120;
        const height = portrait ? 340 : 104;
        ctx.fillStyle = '#ffffff0d';
        ctx.beginPath(); ctx.roundRect(x, y, max, height, 24); ctx.fill();
        ctx.fillStyle = accent; ctx.fillRect(x, y + 24, 5, height - 48);
        line(ctx, index === 1 ? 'CAMPO SOPRA' : 'CAMPO SOTTO', x + 30, y + (portrait ? 90 : 36), max - 60, portrait ? 38 : 22, accent);
        line(ctx, upper(field(index), 'NOME CAMPO'), x + 30, y + (portrait ? 220 : 80), max - 60, portrait ? 82 : 42);
      });
    } else {
      line(ctx, 'UNA NOTTE. UN SOLO CAMPIONE.', x, portrait ? 1510 : 515, max, portrait ? 42 : 30, accent);
    }
    if (gold) {
      // Emblema geometrico della coppa, riservato alla finale.
      const tx = w / 2, ty = portrait ? 800 : 415;
      ctx.save(); ctx.translate(tx, ty); ctx.scale(portrait ? 5 : .8, portrait ? 5 : .8);
      ctx.fillStyle = accent; ctx.beginPath();
      ctx.moveTo(0 - 40, 0); ctx.lineTo(0 + 40, 0);
      ctx.lineTo(0 + 24, 0 + 48); ctx.lineTo(0 - 24, 0 + 48); ctx.closePath(); ctx.fill();
      ctx.fillRect(-5, 48, 10, 25); ctx.fillRect(-29, 73, 58, 8); ctx.restore();
    }
    const logoY = portrait ? 1730 : 610;
    contain(ctx, brand, x, logoY, portrait ? 115 : 88, portrait ? 115 : 88);
    contain(ctx, tournamentLogo, portrait ? 865 : 1100, logoY, portrait ? 130 : 90, portrait ? 130 : 90);
    line(ctx, upper(t?.categoria, 'CALCIO'), portrait ? 215 : 155, portrait ? 1810 : 665, portrait ? 600 : 900, portrait ? 38 : 24, accent);
  }
  draw = function() {
    if (!isOneDay()) return originalDraw();
    PhotoTouchEditor.sync('reel', null); PhotoTouchEditor.sync('youtube', null);
    $('zoomValue').textContent = $('zoom').value + '%';
    $('xValue').textContent = $('posX').value + '%'; $('yValue').textContent = $('posY').value + '%';
    render('reelCanvas'); render('youtubeCanvas');
    $('status').textContent = valid() ? 'Copertina senza foto: campo sopra e campo sotto. Scarica in Reel o YouTube.' : 'Seleziona il torneo e inserisci due nomi diversi per i campi.';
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
    ['photo', 'zoom', 'posX', 'posY'].forEach(id => $(id).closest('label').hidden = isOneDay());
    if (isOneDay()) {
      ++matchLoadVersion;
      $('competitionFields').hidden = true; $('scoreFields').hidden = true;
      selectTournament();
    } else originalMode();
  };
  $('oneDayTournament').onchange = selectTournament;
  ['oneDayField1', 'oneDayField2', 'oneDayStage'].forEach(id => $(id).oninput = () => {
    ['oneDayField1', 'oneDayField2'].forEach(fieldId => $(fieldId).closest('label').hidden = final());
    draw();
  });
  for (const [button, canvas, prefix] of [['downloadReel','reelCanvas','reel'],['downloadYoutube','youtubeCanvas','youtube']]) {
    const original = $(button).onclick;
    $(button).onclick = () => {
      if (!isOneDay()) return original();
      if (!valid()) { draw(); return; }
      download(canvas, prefix + '-' + safe(tournament().nome) + '-' + $('oneDayStage').value + (final() ? '' : '-' + safe(field(1)) + '-' + safe(field(2))) + '.png');
    };
  }
})();
