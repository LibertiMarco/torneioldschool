window.CupBracketRenderer = {async draw(slug, phase) {
  const api = window.TosCupBracket, {info, games} = await api.loadProjection(slug, phase);
  if (!games.length) throw new Error('Nessun tabellone disponibile per ' + phase);
  const rounds = [...new Set(games.map(api.roundKey))];
  const onlyFinal = rounds.length === 1 && rounds[0] === 'FINALE';
  const columns = rounds.map(round => {
    const groups = new Map();
    for (const game of games.filter(game => api.roundKey(game) === round)) {
      const key = game.bracket_slot || [game.squadra_casa, game.squadra_ospite].sort().join('|');
      if (!groups.has(key)) groups.set(key, []);
      groups.get(key).push(game);
    }
    return [...groups.values()];
  });
  // Keep each match row at its normal size; grow the PNG instead of
  // squeezing two-legged ties into the first round's single-match height.
  const left = 42, top = 680, gap = 30;
  const tieHeight = group => 28 + group.length * (156 + (group.length > 1 ? 20 : 0));
  const unit = Math.max(240, ...columns.flatMap((nodes, depth) =>
    nodes.map(group => (tieHeight(group) + 24) / 2 ** depth)));
  const areaH = Math.max(960, columns[0].length * unit);
  const extraHeight = onlyFinal ? 0 : areaH - 960;
  const canvas = document.createElement('canvas'); canvas.width = 1080; canvas.height = 1920 + extraHeight;
  const ctx = canvas.getContext('2d');
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';
  const theme = MatchdayRenderer.tournamentTheme(info);
  const metal = {GOLD: ['#ffe5a0', '#dba632'], SILVER: ['#e9f3ff', '#92a9c5'], BRONZO: ['#ffdbc0', '#bc794b']}[String(phase).toUpperCase()] || ['#e9f3ff', '#92a9c5'];
  const accentInk = {GOLD: '#805b10', SILVER: '#465b73', BRONZO: '#854c28'}[String(phase).toUpperCase()] || '#465b73';
  const urls = [...new Set(games.flatMap(game => [game.logo_casa, game.logo_ospite]).filter(Boolean))];
  const logos = new Map();
  const [brand] = await Promise.all([
    MatchdayRenderer.loadImage('/img/logo_old_school.png'),
    ...urls.map(async url => logos.set(url, await MatchdayRenderer.loadImage(new URL(url, location.origin + '/').href)))
  ]);
  const label = (value, x, y, width, size, color = '#172b40', align = 'left') =>
    MatchdayRenderer.text(ctx, value, x, y, width, size, color, align);
  const box = (x, y, w, h, radius = 18) => {
    ctx.beginPath(); ctx.roundRect(x, y, w, h, radius);
    ctx.fillStyle = '#ffffff'; ctx.fill(); ctx.strokeStyle = metal[1]; ctx.lineWidth = 2; ctx.stroke();
  };
  const background = ctx.createLinearGradient(0, 0, 1080, canvas.height);
  background.addColorStop(0, '#ffffff'); background.addColorStop(.55, '#f7f8fa'); background.addColorStop(1, '#ffffff');
  ctx.fillStyle = background; ctx.fillRect(0, 0, 1080, canvas.height);
  ctx.save(); ctx.globalAlpha = .035; ctx.strokeStyle = theme.primary; ctx.lineWidth = 3;
  for (let x = -canvas.height; x < 1080; x += 110) {ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x + canvas.height, canvas.height); ctx.stroke();}
  ctx.restore();
  for (const [y, color] of [[96, theme.primary], [119, '#ffffff'], [142, theme.secondary]]) {
    ctx.fillStyle = color; ctx.fillRect(0, y, 1080, 16);
  }
  ctx.fillStyle = '#ffffff'; ctx.beginPath(); ctx.arc(540, 130, 102, 0, Math.PI * 2); ctx.fill();
  if (!MatchdayRenderer.contained(ctx, brand, 455, 45, 170, 170)) label('TOS', 540, 130, 160, 68, '#10263a', 'center');
  label('T O R N E I   O L D   S C H O O L', 540, 267, 960, 24, '#536273', 'center');
  label(String(info.nome || slug).toUpperCase(), 540, 345, 960, 75, '#172b40', 'center');
  const ribbon = ctx.createLinearGradient(260, 0, 820, 0);
  ribbon.addColorStop(0, metal[1]); ribbon.addColorStop(.5, metal[0]); ribbon.addColorStop(1, metal[1]);
  ctx.fillStyle = ribbon; ctx.beginPath(); ctx.roundRect(240, 405, 600, 98, 18); ctx.fill();
  label('COPPA ' + phase, 540, 454, 550, 64, '#102039', 'center');
  label('T A B E L L O N E', 540, 550, 960, 30, '#536273', 'center');

  const width = (996 - gap * (columns.length - 1)) / columns.length;
  const centers = columns.map((nodes, depth) => nodes.map((_, i) => top + (i + .5) * 2 ** depth * unit));
  const connector = (x1, y1, x2, y2) => {
    ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo((x1 + x2) / 2, y1); ctx.lineTo((x1 + x2) / 2, y2); ctx.lineTo(x2, y2);
    ctx.strokeStyle = metal[1]; ctx.lineWidth = 3; ctx.stroke();
  };
  columns.slice(0, -1).forEach((nodes, depth) => nodes.forEach((group, i) => {
    const next = centers[depth + 1][Math.floor(i / 2)];
    if (next != null) connector(left + depth * (width + gap) + width, centers[depth][i], left + (depth + 1) * (width + gap), next);
  }));
  columns.forEach((nodes, depth) => {
    const x = left + depth * (width + gap);
    box(x, 610, width, onlyFinal ? 76 : 48, onlyFinal ? 16 : 10);
    label(String(api.labels[rounds[depth]] || rounds[depth]).toUpperCase(), x + width / 2, onlyFinal ? 648 : 634, width - 16, onlyFinal ? 54 : 27, accentInk, 'center');
    nodes.forEach((group, index) => {
      if (onlyFinal) {
        const cardTop = 710, cardHeight = Math.min(840, 840 / group.length);
        group.forEach((game, leg) => {
          const y = cardTop + leg * cardHeight;
          const compact = group.length > 1;
          const logoSize = compact ? 135 : 220;
          const logoY = y + (compact ? 46 : 125);
          const resultY = logoY + logoSize / 2;
          box(x, y, width, cardHeight - 24, 28);
          ['casa', 'ospite'].forEach((side, teamIndex) => {
            const cx = teamIndex === 0 ? 290 : 790;
            if (!MatchdayRenderer.contained(ctx, logos.get(game['logo_' + side]), cx - logoSize / 2, logoY, logoSize, logoSize)) {
              label('DA DEFINIRE', cx, resultY, logoSize + 100, compact ? 30 : 42, '#536273', 'center');
            }
            const name = game['squadra_' + side] || 'Da definire';
            ctx.save(); ctx.translate(cx, logoY + logoSize + (compact ? 45 : 90));
            // Wrap long finalist names instead of stretching the standard bracket row.
            const words = String(name).split(/\s+/), nameLines = [''];
            ctx.font = `400 ${compact ? 34 : 48}px Impact, "Arial Narrow", sans-serif`;
            words.forEach(word => {
              const last = nameLines.length - 1, candidate = `${nameLines[last]} ${word}`.trim();
              if (nameLines[last] && ctx.measureText(candidate).width > 390 && nameLines.length < 2) nameLines.push(word);
              else nameLines[last] = candidate;
            });
            nameLines.forEach((line, i) => label(line, 0, i * (compact ? 40 : 58), 390, compact ? 34 : 48, '#172b40', 'center'));
            ctx.restore();
          });
          const played = Number(game.giocata) === 1;
          label(played ? `${game.gol_casa} – ${game.gol_ospite}` : 'VS', 540, resultY, 230, compact ? 60 : 88, accentInk, 'center');
          if (compact) label(game.fase_leg || '', 540, y + 28, 850, 26, accentInk, 'center');
          const rawDate = String(game.data_partita || game.data || '');
          const date = rawDate.replace(/^(\d{4})-(\d{2})-(\d{2})(?:[T ].*)?$/, '$3/$2/$1');
          const details = [date, game.ora_partita || game.ora, game.campo].filter(Boolean);
          const detailsTop = y + cardHeight - (compact ? 130 : 190);
          details.forEach((detail, i) => label(detail, 540, detailsTop + i * (compact ? 30 : 42), 880, compact ? 24 : 32, '#536273', 'center'));
          if (played && Number(game.decisa_rigori) === 1 && game.rigori_casa != null && game.rigori_ospite != null) {
            label(`RIGORI ${game.rigori_casa} – ${game.rigori_ospite}`, 540, y + cardHeight - 40, 880, compact ? 24 : 30, accentInk, 'center');
          }
        });
        return;
      }
      const height = tieHeight(group), y = centers[depth][index] - height / 2;
      const legHeight = (height - 28) / group.length;
      const metaHeight = group.length > 1 ? 20 : 0;
      const rowHeight = (legHeight - metaHeight) / 2;
      const logoSize = Math.max(16, Math.min(60, rowHeight - 4, width * .21));
      // Draw at final coordinates: never squash crests with a vertical canvas scale.
      ctx.save(); ctx.translate(x, y);
      box(0, 0, width, height, 14);
      label(group[0].bracket_slot || rounds[depth], 12, 15, width - 24, 18, accentInk);
      group.forEach((game, leg) => {
        const base = 28 + leg * legHeight, played = Number(game.giocata) === 1;
        ['casa', 'ospite'].forEach((side, teamIndex) => {
          const cy = base + (teamIndex + .5) * rowHeight;
          if (!MatchdayRenderer.contained(ctx, logos.get(game['logo_' + side]), 10, cy - logoSize / 2, logoSize, logoSize)) {
            ctx.strokeStyle = '#8ba0ba'; ctx.strokeRect(10 + logoSize * .2, cy - logoSize * .3, logoSize * .6, logoSize * .6);
          }
          label(game['squadra_' + side] || 'Da definire', 20 + logoSize, cy, width - logoSize - 62, Math.min(25, rowHeight * .68));
          label(played ? game['gol_' + side] : '–', width - 14, cy, 32, 29, accentInk, 'right');
        });
        if (group.length > 1) label(game.fase_leg || '', 12, base + legHeight - 10, width - 24, 17, '#536273');
      });
      ctx.restore();
    });
  });
  const finalIndex = rounds.indexOf('FINALE');
  if (finalIndex >= 0) {
    const winner = api.winner(columns[finalIndex][0], 'Vincente finale');
    box(onlyFinal ? 120 : 240, onlyFinal ? 1590 : 1700 + extraHeight, onlyFinal ? 840 : 600, onlyFinal ? 218 : 108);
    const trophy = await MatchdayRenderer.loadImage('/img/tornei/coppa-' + ({GOLD:'gold', SILVER:'silver', BRONZO:'bronzo'}[String(phase).toUpperCase()] || 'gold') + '.svg');
    MatchdayRenderer.contained(ctx, logos.get(winner?.logo) || trophy, onlyFinal ? 155 : 262, onlyFinal ? 1632 : 1722 + extraHeight, onlyFinal ? 128 : 64, onlyFinal ? 128 : 64);
    label('VINCITRICE', onlyFinal ? 325 : 350, onlyFinal ? 1650 : 1728 + extraHeight, onlyFinal ? 590 : 460, onlyFinal ? 28 : 20, accentInk);
    label(winner?.name || 'Vincente finale', onlyFinal ? 325 : 350, onlyFinal ? 1720 : 1770 + extraHeight, onlyFinal ? 590 : 460, onlyFinal ? 50 : 37);
  }
  ctx.fillStyle = theme.primary; ctx.fillRect(0, 1870 + extraHeight, 540, 12);
  ctx.fillStyle = theme.secondary; ctx.fillRect(540, 1870 + extraHeight, 540, 12);
  label('TORNEIOLDSCHOOL.IT', 540, 1846 + extraHeight, 960, 22, '#536273', 'center');
  return canvas;
}};


