// TEMPLATE BASE: duplica e rinomina questo file per un nuovo torneo.
// Sostituisci TORNEO con lo slug usato nel DB/API e aggiorna eventuali testi.
const TORNEO = window.__TEMPLATE_TORNEO_SLUG__ || "TEMPLATE_SLUG"; // Nome base del torneo nel DB
const CONFIG = window.__TORNEO_CONFIG__ || {};
const FALLBACK_AVATAR = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 120 120'%3E%3Crect width='120' height='120' rx='16' fill='%2315293e'/%3E%3Ctext x='50%25' y='55%25' dominant-baseline='middle' text-anchor='middle' font-size='48' fill='%23fff'%3E%3F%3C/text%3E%3C/svg%3E";
const DEFAULT_TEAM_COUNT = 16;

function toNumber(value, fallback = 0) {
  const n = Number(value);
  return Number.isFinite(n) ? n : fallback;
}

const configTeamCount = (() => {
  const tot = toNumber(CONFIG.totale_squadre, 0);
  const camp = toNumber(CONFIG.campionato_squadre, 0);
  const gironi = toNumber(CONFIG.numero_gironi, 0);
  const perGirone = toNumber(CONFIG.squadre_per_girone, 0);
  if (tot > 0) return tot;
  if (camp > 0) return camp;
  if (gironi > 0 && perGirone > 0) return gironi * perGirone;
  return 0;
})();

const TEAM_COUNT = configTeamCount > 0 ? configTeamCount : DEFAULT_TEAM_COUNT;
const FORMATO_TORNEO = String(CONFIG.formato || CONFIG.formula_torneo || "").trim().toLowerCase();
const GROUP_COUNT = Math.max(0, toNumber(CONFIG.numero_gironi, 0));
const TEAMS_PER_GROUP = Math.max(0, toNumber(CONFIG.squadre_per_girone, 0));
const rawSpareggio = toNumber(CONFIG.spareggio_qualificati, 0);
const DEFAULT_SPAREGGIO_SPOTS = 16;
const SPAREGGIO_SPOTS = Math.max(
  0,
  Math.min(TEAM_COUNT, rawSpareggio > 0 ? rawSpareggio : DEFAULT_SPAREGGIO_SPOTS)
);
const DEFAULT_GOLD = SPAREGGIO_SPOTS > 0 ? Math.floor(SPAREGGIO_SPOTS / 2) : 8;
const DEFAULT_SILVER = SPAREGGIO_SPOTS > 0 ? Math.floor(SPAREGGIO_SPOTS / 2) : Math.max(TEAM_COUNT - DEFAULT_GOLD, 0);
const rawGold = Object.prototype.hasOwnProperty.call(CONFIG, "qualificati_gold") ? toNumber(CONFIG.qualificati_gold, 0) : NaN;
const GOLD_SPOTS = Number.isFinite(rawGold) ? Math.max(0, rawGold) : DEFAULT_GOLD;
const rawSilver = Object.prototype.hasOwnProperty.call(CONFIG, "qualificati_silver") ? toNumber(CONFIG.qualificati_silver, 0) : NaN;
const SILVER_SPOTS = Number.isFinite(rawSilver) ? Math.max(0, rawSilver) : DEFAULT_SILVER;
const USE_GROUP_TABLES = GROUP_COUNT > 0 && TEAMS_PER_GROUP > 0 && FORMATO_TORNEO !== "campionato" && FORMATO_TORNEO !== "eliminazione";
const GOLD_PER_GROUP = USE_GROUP_TABLES && GROUP_COUNT > 0 ? Math.floor(GOLD_SPOTS / GROUP_COUNT) : 0;
const SILVER_PER_GROUP = USE_GROUP_TABLES && GROUP_COUNT > 0 ? Math.floor(SILVER_SPOTS / GROUP_COUNT) : 0;
const USE_COPPE = GOLD_SPOTS > 0 || SILVER_SPOTS > 0;
const USE_SPAREGGIO_SEEDING = SPAREGGIO_SPOTS >= 2;
const PHASE_SPAREGGIO = "SPAREGGIO";
const teamLogos = {};
const favState = { tournaments: new Set(), teams: new Set() };
let currentRosaTeam = "";
let partiteCache = null;

function indexToLetters(index) {
  let n = Number(index);
  if (!Number.isFinite(n) || n < 0) return "";
  let label = "";
  do {
    label = String.fromCharCode(65 + (n % 26)) + label;
    n = Math.floor(n / 26) - 1;
  } while (n >= 0);
  return label;
}

function buildConfiguredGroupLabels(count = GROUP_COUNT) {
  return Array.from({ length: Math.max(0, count) }, (_, idx) => indexToLetters(idx));
}

function normalizeGironeValue(value = "") {
  return String(value || "")
    .trim()
    .toUpperCase()
    .replace(/^GIRONE\s+/u, "")
    .replace(/^GRUPPO\s+/u, "");
}

function normalizeTeamLookupName(value = "") {
  return String(value || "").trim().toLowerCase();
}

async function loadSquadreGironi(torneoSlug = TORNEO) {
  try {
    const res = await fetch(`/api/get_squadre_torneo.php?torneo=${encodeURIComponent(torneoSlug)}`);
    const data = await res.json();
    return Array.isArray(data) ? data : [];
  } catch (e) {
    console.error("Errore nel caricamento gironi squadre", e);
    return [];
  }
}

function mergeGironiIntoClassifica(classifica = [], squadre = []) {
  const byId = new Map();
  const byName = new Map();

  squadre.forEach(team => {
    const normalizedGirone = normalizeGironeValue(team?.girone);
    const id = Number(team?.id);
    if (Number.isFinite(id) && id > 0) {
      byId.set(id, normalizedGirone);
    }

    const key = normalizeTeamLookupName(team?.nome);
    if (key) {
      byName.set(key, normalizedGirone);
    }
  });

  return classifica.map(team => {
    const id = Number(team?.id);
    const nameKey = normalizeTeamLookupName(team?.nome);
    let girone = normalizeGironeValue(team?.girone);

    if (Number.isFinite(id) && id > 0 && byId.has(id)) {
      girone = byId.get(id);
    } else if (nameKey && byName.has(nameKey)) {
      girone = byName.get(nameKey);
    }

    return { ...team, girone };
  });
}

function orderClassificaRows(classifica = [], partiteGiocate = []) {
  const h2hMap = buildHeadToHeadMap(partiteGiocate);
  const puntiValues = [...new Set(classifica.map(team => Number(team.punti) || 0))].sort((a, b) => b - a);
  const orderedTeams = [];

  puntiValues.forEach(punti => {
    const gruppo = classifica.filter(t => (Number(t.punti) || 0) === punti);
    const ordinati = ordinaGruppoPariPunti(gruppo, h2hMap);
    orderedTeams.push(...ordinati);
  });

  return orderedTeams;
}

function teamKey(name = "") {
  return `${TORNEO}|||${name}`;
}

function updateFavTournamentButton() {
  const btn = document.getElementById("favTournamentBtn");
  if (!btn) return;
  const isFav = favState.tournaments.has(TORNEO);
  btn.classList.toggle("is-fav", isFav);
  btn.textContent = isFav ? "\u2605 Torneo seguito" : "\u2606 Segui torneo";
}

function updateFavTeamButton(squadra, btnEl) {
  const btn = btnEl || document.querySelector(".fav-team-btn");
  if (!btn || !squadra) return;
  const isFav = favState.teams.has(teamKey(squadra));
  btn.classList.toggle("is-fav", isFav);
  btn.textContent = isFav ? "\u2605" : "\u2606";
  btn.setAttribute("aria-label", isFav ? "Smetti di seguire la squadra" : "Segui la squadra");
}

async function toggleTournamentFollow(btn) {
  const wantFollow = !favState.tournaments.has(TORNEO);
  const fd = new FormData();
  fd.append("tipo", "torneo");
  fd.append("azione", wantFollow ? "follow" : "unfollow");
  fd.append("torneo", TORNEO);
  try {
    const res = await fetch("/api/follow.php", { method: "POST", body: fd, credentials: "include" });
    const data = await res.json();
    if (!data.error) {
      if (data.followed) favState.tournaments.add(TORNEO);
      else favState.tournaments.delete(TORNEO);
    }
  } catch (e) {
    console.error("Errore follow torneo", e);
  }
  updateFavTournamentButton(btn);
}

async function toggleTeamFollow(squadra, btn) {
  if (!squadra) return;
  const key = teamKey(squadra);
  const wantFollow = !favState.teams.has(key);
  const fd = new FormData();
  fd.append("tipo", "squadra");
  fd.append("azione", wantFollow ? "follow" : "unfollow");
  fd.append("torneo", TORNEO);
  fd.append("squadra", squadra);
  try {
    const res = await fetch("/api/follow.php", { method: "POST", body: fd, credentials: "include" });
    const data = await res.json();
    if (!data.error) {
      if (data.followed) favState.teams.add(key);
      else favState.teams.delete(key);
    }
  } catch (e) {
    console.error("Errore follow squadra", e);
  }
  updateFavTeamButton(squadra, btn);
}

async function loadFavorites() {
  try {
    const res = await fetch("/api/follow.php", { credentials: "include" });
    if (!res.ok) return;
    const data = await res.json();
    favState.tournaments = new Set(data.tournaments || []);
    favState.teams = new Set((data.teams || []).map(t => `${t.torneo}|||${t.squadra}`));
    updateFavTournamentButton();
    if (currentRosaTeam) updateFavTeamButton(currentRosaTeam);
  } catch (e) {
    console.error("Errore caricamento preferiti", e);
  }
}

function normalizeLogoName(name = "") {
  return name.replace(/[^A-Za-z0-9]/g, "");
}

function resolveLogoPath(name, storedPath) {
  if (storedPath) return storedPath;
  const cached = teamLogos[name];
  if (cached) return cached;
  const slug = normalizeLogoName(name || "");
  if (!slug) return "/img/scudetti/default.png";
  return `/img/scudetti/${slug}.png`;
}

// ====================== UTILS ======================
function formattaData(data) {
  if (!data || data === "2000-01-01") return "Data da definire";
  const [anno, mese, giorno] = data.split("-");
  const d = new Date(Date.UTC(Number(anno), Number(mese) - 1, Number(giorno)));
  const giorniSettimana = ["Domenica", "Lunedi", "Martedi", "Mercoledi", "Giovedi", "Venerdi", "Sabato"];
  const giornoSettimana = giorniSettimana[d.getUTCDay()] || "";
  return `${giornoSettimana} ${giorno}/${mese}`;
}

function formattaDataOra(data, ora) {
  const base = formattaData(data);
  if (ora && ora !== "00:00:00") return `${base} - ${ora.slice(0, 5)}`;
  return base;
}

function faseKey(fase = "") {
  const f = (fase || "").trim().toUpperCase();
  return f === "" || f === "GIRONE" ? "REGULAR" : f;
}

async function loadPartiteTorneo() {
  if (partiteCache) return partiteCache;
  try {
    const res = await fetch(`/api/get_partite.php?torneo=${TORNEO}&fase=REGULAR`);
    const data = await res.json();
    const list = Array.isArray(data) ? data : Object.values(data || {}).flat();
    partiteCache = list;
    return list;
  } catch (e) {
    console.error("Errore nel caricamento partite torneo", e);
    partiteCache = [];
    return [];
  }
}

function ensureTeamMatchesStyle() {
  if (document.getElementById("team-matches-style")) return;
  const style = document.createElement("style");
  style.id = "team-matches-style";
  style.textContent = `
    #teamMatchesModal {position:fixed; inset:0; background:rgba(12,24,38,0.65); display:flex; align-items:flex-start; justify-content:center; padding:32px 16px; z-index:9999;}
    #teamMatchesCard {width:100%; max-width:560px; background:#fff; border-radius:14px; padding:16px 18px 10px; box-shadow:0 14px 36px rgba(0,0,0,0.18); border:1px solid #d7e0ec;}
    #teamMatchesHeader {display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:10px;}
    #teamMatchesHeader h3 {margin:0; font-size:18px; color:#102033;}
    #teamMatchesClose {border:none; background:#f0f4fa; width:34px; height:34px; border-radius:10px; cursor:pointer; font-size:18px; line-height:1;}
    #teamMatchesList {list-style:none; padding:0; margin:0; display:flex; flex-direction:column; gap:10px; max-height:60vh; overflow:auto;}
    #teamMatchesList li {padding:10px 12px; border:1px solid #e5edf7; border-radius:10px; display:flex; justify-content:space-between; gap:12px; align-items:center; background:#f9fbff;}
    #teamMatchesList .match-meta {display:block; color:#6b7892; font-size:12px;}
    #teamMatchesList .match-vs {font-weight:700; color:#0f2742;}
    #teamMatchesList .score {font-weight:800; font-size:15px; padding:6px 10px; border-radius:10px; min-width:64px; text-align:center;}
    #teamMatchesList .score.win {background:#e7f7ed; color:#1f7a4d;}
    #teamMatchesList .score.draw {background:#f4f4f4; color:#555;}
    #teamMatchesList .score.lose {background:#ffecef; color:#c12d3c;}
    #teamMatchesEmpty {padding:8px 10px; color:#6b7892;}
  `;
  document.head.appendChild(style);
}

function ensureTeamMatchesModal() {
  ensureTeamMatchesStyle();
  let modal = document.getElementById("teamMatchesModal");
  if (modal) return modal;
  modal = document.createElement("div");
  modal.id = "teamMatchesModal";
  modal.style.display = "none";
  modal.innerHTML = `
    <div id="teamMatchesCard" role="dialog" aria-modal="true">
      <div id="teamMatchesHeader">
        <h3>Partite squadra</h3>
        <button id="teamMatchesClose" aria-label="Chiudi">&times;</button>
      </div>
      <ul id="teamMatchesList"></ul>
      <div id="teamMatchesEmpty" style="display:none;"></div>
    </div>
  `;
  document.body.appendChild(modal);
  modal.addEventListener("click", (e) => {
    if (e.target.id === "teamMatchesModal") modal.style.display = "none";
  });
  document.getElementById("teamMatchesClose").addEventListener("click", () => {
    modal.style.display = "none";
  });
  return modal;
}

function esitoLabel(p, squadra) {
  const gf = squadra === p.squadra_casa ? p.gol_casa : p.gol_ospite;
  const gs = squadra === p.squadra_casa ? p.gol_ospite : p.gol_casa;
  if (gf === null || gf === undefined || gs === null || gs === undefined) return { label: "ND", cls: "draw" };
  if (gf > gs) return { label: "V", cls: "win" };
  if (gf === gs) return { label: "N", cls: "draw" };
  return { label: "P", cls: "lose" };
}

async function mostraPartiteSquadra(squadra) {
  const modal = ensureTeamMatchesModal();
  const listEl = document.getElementById("teamMatchesList");
  const emptyEl = document.getElementById("teamMatchesEmpty");
  if (!listEl || !emptyEl) return;

  listEl.innerHTML = "";
  emptyEl.style.display = "none";
  document.querySelector("#teamMatchesHeader h3").textContent = `Partite ${squadra}`;

  const partite = (await loadPartiteTorneo()).filter(p => Number(p.giocata) === 1 && faseKey(p.fase) === "REGULAR" && (p.squadra_casa === squadra || p.squadra_ospite === squadra));
  partite.sort((a, b) => (a.data_partita || "").localeCompare(b.data_partita || "") || (a.ora_partita || "").localeCompare(b.ora_partita || ""));

  if (!partite.length) {
    emptyEl.textContent = "Nessuna partita giocata in Regular Season per questa squadra.";
    emptyEl.style.display = "block";
  } else {
    partite.forEach(p => {
      const casa = p.squadra_casa === squadra;
      const avversario = casa ? p.squadra_ospite : p.squadra_casa;
      const score = (p.gol_casa === null || p.gol_casa === undefined || p.gol_ospite === null || p.gol_ospite === undefined)
        ? "\u2014"
        : `${p.gol_casa} - ${p.gol_ospite}`;
      const esito = esitoLabel(p, squadra);
      const li = document.createElement("li");
      li.innerHTML = `
        <div>
          <span class="match-vs">${casa ? "Casa" : "Trasferta"} vs ${avversario}</span>
          <span class="match-meta">${formattaDataOra(p.data_partita, p.ora_partita)} &middot; ${p.campo || "Campo da definire"}</span>
        </div>
        <div class="score ${esito.cls}" title="Esito">${score} ${esito.label !== "ND" ? "(" + esito.label + ")" : ""}</div>
      `;
      listEl.appendChild(li);
    });
  }

  modal.style.display = "flex";
}

function nomeFaseDaGiornata(g) {
  const n = parseInt(g, 10);
  switch (n) {
    case 1: return "Finale";
    case 2: return "Semifinali";
    case 3: return "Quarti di finale";
    case 4: return "Ottavi di finale";
    case 5: return "Sedicesimi";
    default: return "Fase " + g;
  }
}

// ====================== CLASSIFICA (GIRONE) ======================
async function caricaClassifica(torneoSlug = TORNEO) {
  try {
    const [response, squadreGironi] = await Promise.all([
      fetch(`/api/leggiClassifica.php?torneo=${encodeURIComponent(torneoSlug)}`),
      loadSquadreGironi(torneoSlug)
    ]);
    const rawData = await response.json();

    if (rawData.error) {
      console.error("Errore dal server:", rawData.error);
      return;
    }

    const data = mergeGironiIntoClassifica(rawData, squadreGironi);

    data.forEach(team => {
      if (team.logo) {
        teamLogos[team.nome] = team.logo;
      }
    });

    const partiteRegularGiocate = (await loadPartiteTorneo()).filter(
      p => Number(p.giocata) === 1 && faseKey(p.fase) === "REGULAR"
    );

    mostraClassifica(data, partiteRegularGiocate);
  } catch (error) {
    console.error("Errore nel caricamento della classifica:", error);
  }
}

function buildHeadToHeadMap(partiteGiocate = []) {
  const map = new Map();

  partiteGiocate.forEach(p => {
    const casa = p.squadra_casa || "";
    const ospite = p.squadra_ospite || "";
    if (!casa || !ospite) return;

    const golCasa = Number(p.gol_casa);
    const golOspite = Number(p.gol_ospite);
    if (!Number.isFinite(golCasa) || !Number.isFinite(golOspite)) return;

    const key = [casa, ospite].sort((a, b) => a.localeCompare(b, "it", { sensitivity: "base" })).join("|||");
    if (!map.has(key)) {
      const [t1, t2] = key.split("|||");
      map.set(key, { t1, t2, points1: 0, points2: 0, matches: 0 });
    }

    const entry = map.get(key);
    entry.matches += 1;

    if (golCasa === golOspite) {
      entry.points1 += 1;
      entry.points2 += 1;
    } else {
      const winnerIsT1 =
        (golCasa > golOspite && casa === entry.t1) ||
        (golOspite > golCasa && ospite === entry.t1);
      if (winnerIsT1) entry.points1 += 3;
      else entry.points2 += 3;
    }
  });

  return map;
}

function headToHeadWinner(h2hMap, teamA, teamB) {
  if (!teamA || !teamB) return null;
  const key = [teamA, teamB].sort((a, b) => a.localeCompare(b, "it", { sensitivity: "base" })).join("|||");
  const entry = h2hMap.get(key);
  if (!entry || entry.matches === 0) return null;
  if (entry.points1 === entry.points2) return null;
  return entry.points1 > entry.points2 ? entry.t1 : entry.t2;
}

function ordinaGruppoPariPunti(gruppo, h2hMap) {
  const diffComparator = (a, b) =>
    (b.differenza_reti ?? 0) - (a.differenza_reti ?? 0) ||
    (b.gol_fatti ?? 0) - (a.gol_fatti ?? 0) ||
    a.nome.localeCompare(b.nome, "it", { sensitivity: "base" });

  if (gruppo.length === 2) {
    const [t1, t2] = gruppo;
    const winner = headToHeadWinner(h2hMap, t1.nome, t2.nome);
    if (winner === t1.nome) return [t1, t2];
    if (winner === t2.nome) return [t2, t1];
  }

  return gruppo.slice().sort(diffComparator);
}

function createClassificaRow(team, posizione, goldThreshold = 0, silverThreshold = null) {
  const tr = document.createElement("tr");
  if (USE_SPAREGGIO_SEEDING && posizione <= SPAREGGIO_SPOTS) {
    tr.classList.add("playoff-row");
  } else if (goldThreshold > 0 && posizione <= goldThreshold) {
    tr.classList.add("gold-row");
  } else if (silverThreshold !== null && silverThreshold > 0 && posizione <= silverThreshold) {
    tr.classList.add("silver-row");
  }

  const logoPath = resolveLogoPath(team.nome, team.logo);
  tr.innerHTML = `
    <td>${posizione}</td>
    <td class="team-cell" data-team-name="${team.nome}">
      <div class="team-info">
        <img src="${logoPath}" alt="${team.nome}" class="team-logo">
        <span class="team-name">${team.nome}</span>
      </div>
    </td>
    <td>${team.punti}</td>
    <td>${team.giocate}</td>
    <td>${team.vinte}</td>
    <td>${team.pareggiate}</td>
    <td>${team.perse}</td>
    <td>${team.gol_fatti}</td>
    <td>${team.gol_subiti}</td>
    <td>${team.differenza_reti}</td>
  `;
  return tr;
}

function createPlaceholderRow(posizione) {
  const tr = document.createElement("tr");
  tr.className = "placeholder-row";
  tr.innerHTML = `
    <td>${posizione}</td>
    <td class="team-cell team-cell--placeholder">Da definire</td>
    <td>-</td>
    <td>-</td>
    <td>-</td>
    <td>-</td>
    <td>-</td>
    <td>-</td>
    <td>-</td>
    <td>-</td>
  `;
  return tr;
}

function bindClassificaTeamCells(scope) {
  const root = scope || document;
  root.querySelectorAll(".team-cell[data-team-name]").forEach(cell => {
    if (cell.dataset.bound === "1") return;
    const squadra = cell.dataset.teamName || cell.querySelector(".team-name")?.textContent.trim();
    if (!squadra) return;

    const apriPartite = (e) => {
      if (e) {
        e.preventDefault();
        e.stopPropagation();
      }
      mostraPartiteSquadra(squadra);
    };

    cell.style.cursor = "pointer";
    cell.setAttribute("role", "button");
    cell.setAttribute("tabindex", "0");
    cell.dataset.bound = "1";
    cell.addEventListener("click", apriPartite);
    cell.addEventListener("touchend", apriPartite, { passive: false });
    cell.addEventListener("keydown", (e) => {
      if (e.key === "Enter" || e.key === " ") apriPartite(e);
    });
  });
}

function getGroupedClassifica(classifica, partiteGiocate = []) {
  const labels = buildConfiguredGroupLabels();
  const groups = new Map(labels.map(label => [label, []]));
  const leftovers = [];
  const seededTeams = classifica.slice().sort((a, b) => {
    const idA = Number(a.id) || 0;
    const idB = Number(b.id) || 0;
    if (idA !== idB) return idA - idB;
    return String(a.nome || "").localeCompare(String(b.nome || ""), "it", { sensitivity: "base" });
  });

  seededTeams.forEach(team => {
    const girone = normalizeGironeValue(team.girone);
    if (groups.has(girone)) {
      groups.get(girone).push(team);
    } else {
      leftovers.push(team);
    }
  });

  labels.forEach(label => {
    const rows = groups.get(label);
    while (rows.length < TEAMS_PER_GROUP && leftovers.length) {
      rows.push(leftovers.shift());
    }
  });

  while (leftovers.length && labels.length) {
    const targetLabel = labels.reduce((best, current) => {
      return groups.get(current).length < groups.get(best).length ? current : best;
    }, labels[0]);
    groups.get(targetLabel).push(leftovers.shift());
  }

  return labels.map(label => ({
    label,
    teams: orderClassificaRows(groups.get(label) || [], partiteGiocate)
  }));
}

function renderSingleClassifica(orderedTeams) {
  const table = document.getElementById("tableClassifica");
  const tbody = table?.querySelector("tbody");
  const gironiGrid = document.getElementById("gironiGrid");
  if (!tbody) return;

  tbody.innerHTML = "";
  if (table) table.style.display = "";
  if (gironiGrid) {
    gironiGrid.innerHTML = "";
    gironiGrid.classList.remove("is-active");
  }

  const useGold = !USE_SPAREGGIO_SEEDING && GOLD_SPOTS > 0;
  const useSilver = !USE_SPAREGGIO_SEEDING && SILVER_SPOTS > 0;
  const silverThreshold = useSilver ? Math.max(0, orderedTeams.length - SILVER_SPOTS) : null;

  orderedTeams.forEach((team, idx) => {
    let threshold = null;
    if (useSilver && silverThreshold !== null && idx + 1 > silverThreshold) {
      threshold = orderedTeams.length;
    }
    tbody.appendChild(createClassificaRow(team, idx + 1, useGold ? GOLD_SPOTS : 0, threshold));
  });

  bindClassificaTeamCells(table);
}

function renderGroupedClassifica(classifica, partiteGiocate = []) {
  const table = document.getElementById("tableClassifica");
  const tbody = table?.querySelector("tbody");
  const gironiGrid = document.getElementById("gironiGrid");
  if (!gironiGrid) {
    renderSingleClassifica(orderClassificaRows(classifica, partiteGiocate));
    return;
  }

  if (tbody) tbody.innerHTML = "";
  if (table) table.style.display = "none";
  gironiGrid.innerHTML = "";
  gironiGrid.classList.add("is-active");

  const groups = getGroupedClassifica(classifica, partiteGiocate);
  groups.forEach(group => {
    const box = document.createElement("div");
    box.className = "girone-box";

    const heading = document.createElement("h3");
    heading.textContent = `Girone ${group.label}`;
    box.appendChild(heading);

    const wrap = document.createElement("div");
    wrap.className = "girone-table-wrap";
    wrap.innerHTML = `
      <table>
        <thead>
          <tr>
            <th>#</th>
            <th>Squadra</th>
            <th>Pti</th>
            <th>G</th>
            <th>V</th>
            <th>N</th>
            <th>P</th>
            <th>GF</th>
            <th>GS</th>
            <th>DR</th>
          </tr>
        </thead>
        <tbody></tbody>
      </table>
    `;

    const tbodyGroup = wrap.querySelector("tbody");
    group.teams.forEach((team, idx) => {
      const posizione = idx + 1;
      const goldThreshold = GOLD_PER_GROUP > 0 ? GOLD_PER_GROUP : 0;
      const silverThreshold = SILVER_PER_GROUP > 0 ? GOLD_PER_GROUP + SILVER_PER_GROUP : null;
      tbodyGroup.appendChild(createClassificaRow(team, posizione, goldThreshold, silverThreshold));
    });

    for (let idx = group.teams.length; idx < TEAMS_PER_GROUP; idx++) {
      tbodyGroup.appendChild(createPlaceholderRow(idx + 1));
    }

    box.appendChild(wrap);
    gironiGrid.appendChild(box);
  });

  bindClassificaTeamCells(gironiGrid);
}

function buildSpareggioPairingsText(spots = SPAREGGIO_SPOTS) {
  const maxSeed = Math.max(0, Number(spots) || 0);
  const pairings = [];
  for (let seed = 1; seed <= Math.floor(maxSeed / 2); seed += 1) {
    pairings.push(`${seed} vs ${maxSeed - seed + 1}`);
  }
  return pairings.join(", ");
}

function mostraClassifica(classifica, partiteGiocate = []) {
  const orderedTeams = orderClassificaRows(classifica, partiteGiocate);
  if (USE_GROUP_TABLES) {
    renderGroupedClassifica(classifica, partiteGiocate);
  } else {
    renderSingleClassifica(orderedTeams);
  }

  const faseSelect = document.getElementById("faseSelect");
  const legendaEsistente = document.querySelector(".legenda-coppe");
  if (legendaEsistente) legendaEsistente.remove();

  if (USE_COPPE && (!faseSelect || faseSelect.value === "girone")) {
    const legenda = document.createElement("div");
    legenda.classList.add("legenda-coppe");
    if (USE_SPAREGGIO_SEEDING) {
      const spareggioBox = `<div class="box playoff-box">Spareggio post Regular Season: ${buildSpareggioPairingsText()}</div>`;
      const goldBox = GOLD_SPOTS > 0 ? `<div class="box gold-box">Vincenti spareggio: ${GOLD_SPOTS === 4 ? 'semifinali' : 'quarti'} di COPPA GOLD</div>` : "";
      const silverBox = SILVER_SPOTS > 0 ? `<div class="box silver-box">Perdenti spareggio: ${SILVER_SPOTS === 4 ? 'semifinali' : 'quarti'} di COPPA SILVER</div>` : "";
      legenda.innerHTML = `${spareggioBox}${goldBox}${silverBox}`;
    } else {
      const goldText = USE_GROUP_TABLES && GOLD_PER_GROUP > 0
        ? `Prime ${GOLD_PER_GROUP} di ogni girone: COPPA GOLD`
        : "COPPA GOLD";
      const silverText = USE_GROUP_TABLES && SILVER_PER_GROUP > 0
        ? `Successive ${SILVER_PER_GROUP} di ogni girone: COPPA SILVER`
        : "COPPA SILVER";
      const goldBox = GOLD_SPOTS > 0 ? `<div class="box gold-box">${goldText}</div>` : "";
      const silverBox = SILVER_SPOTS > 0 ? `<div class="box silver-box">${silverText}</div>` : "";
      legenda.innerHTML = `${goldBox}${silverBox}` || `<div class="box">Coppe non configurate</div>`;
    }

    const wrapper = document.getElementById("classificaWrapper");
    if (wrapper) wrapper.after(legenda);
  }
}

// ====================== MARCATORI TORNEO ======================
const MARCATORI_PER_PAGE = 15;
let marcatoriData = [];
let marcatoriPage = 1;
let marcatoriRanks = [];

function buildMarcatoriRanks() {
  marcatoriRanks = [];
  if (!Array.isArray(marcatoriData) || !marcatoriData.length) return;

  let lastKey = null;
  let lastRank = 0;
  marcatoriData.forEach((p, idx) => {
    const gol = Number(p.gol ?? 0);
    const key = `${gol}`;

    if (key === lastKey) {
      marcatoriRanks[idx] = lastRank;
    } else {
      lastRank = idx + 1;
      marcatoriRanks[idx] = lastRank;
      lastKey = key;
    }
  });
}

function renderMarcatoriPagina(page = 1) {
  const list = document.getElementById("marcatoriList");
  if (!list) return;

  if (!Array.isArray(marcatoriData) || marcatoriData.length === 0) {
    list.innerHTML = `<div class="marcatori-empty">Nessun dato marcatori</div>`;
    const info = document.getElementById("marcatoriPageInfo");
    if (info) info.textContent = "";
    const prev = document.getElementById("prevMarcatori");
    const next = document.getElementById("nextMarcatori");
    if (prev) prev.disabled = true;
    if (next) next.disabled = true;
    return;
  }

  const totalPages = Math.max(1, Math.ceil(marcatoriData.length / MARCATORI_PER_PAGE));
  marcatoriPage = Math.min(Math.max(1, page), totalPages);
  const start = (marcatoriPage - 1) * MARCATORI_PER_PAGE;
  const slice = marcatoriData.slice(start, start + MARCATORI_PER_PAGE);

  list.innerHTML = "";
  slice.forEach((p, idx) => {
    const globalIdx = start + idx;
    const rank = marcatoriRanks[globalIdx] ?? globalIdx + 1;
    const logo = resolveLogoPath(p.squadra, p.logo);
    const foto = p.foto || FALLBACK_AVATAR;
    const nomeCompleto = `${p.nome ?? ''} ${p.cognome ?? ''}`.trim();

    const card = document.createElement("div");
    card.className = "scorer-card";
    card.innerHTML = `
      <div class="scorer-rank">${rank}</div>
      <div class="scorer-avatar">
        <img src="${foto}" alt="${nomeCompleto}" onerror="this.onerror=null; this.src='${FALLBACK_AVATAR}';">
      </div>
      <div class="scorer-info">
        <div class="scorer-name">${nomeCompleto || 'Giocatore'}</div>
        <div class="scorer-teamline">
          <img src="${logo}" alt="${p.squadra || ''}" class="scorer-team-logo">
          <span class="scorer-team-name">${p.squadra || ''}</span>
        </div>
      </div>
      <div class="scorer-goals">
        <span class="goals-number">${p.gol ?? 0}</span>
        <span class="goals-label">Gol</span>
      </div>
    `;
    list.appendChild(card);
  });

  const prevBtn = document.getElementById("prevMarcatori");
  const nextBtn = document.getElementById("nextMarcatori");
  const info = document.getElementById("marcatoriPageInfo");
  if (info) info.textContent = `Pagina ${marcatoriPage} di ${totalPages}`;
  if (prevBtn) prevBtn.disabled = marcatoriPage <= 1;
  if (nextBtn) nextBtn.disabled = marcatoriPage >= totalPages;
}

async function caricaMarcatori(torneoSlug = TORNEO) {
  const list = document.getElementById("marcatoriList");
  if (!list) return;
  list.innerHTML = `<div class="marcatori-empty">Caricamento...</div>`;
  try {
    const res = await fetch(`/api/classifica_marcatori.php?torneo=${encodeURIComponent(torneoSlug)}`);
    const data = await res.json();
    if (!Array.isArray(data) || !data.length) {
      marcatoriData = [];
      marcatoriRanks = [];
      renderMarcatoriPagina(1);
      return;
    }
    marcatoriData = data;
    buildMarcatoriRanks();
    renderMarcatoriPagina(1);
  } catch (err) {
    console.error("Errore nel caricamento marcatori:", err);
    marcatoriData = [];
    marcatoriRanks = [];
    list.innerHTML = `<div class="marcatori-empty">Errore caricamento marcatori</div>`;
  }
}

// ====================== CALENDARIO (GIRONE) ======================
const roundLabelByKey = {
  "1": "Finale",
  "2": "Semifinale",
  "3": "Quarti di finale",
  "4": "Ottavi di finale",
  "5": "Sedicesimi di finale",
  "6": "Trentaduesimi di finale",
  "KO": "Fase eliminazione"
};

function getDefaultCalendarRound(faseSelezionata, giornateDisponibili = [], giornateConPartiteDaGiocare = []) {
  const fase = (faseSelezionata || "").toUpperCase();
  const available = giornateDisponibili.map(String).sort((a, b) => Number(a) - Number(b));
  const pendingSet = new Set(giornateConPartiteDaGiocare.map(String));
  const preferred = available.filter(g => pendingSet.has(g));
  const source = preferred.length ? preferred : available;
  if (!source.length) return "";
  if (fase === "REGULAR" || fase === PHASE_SPAREGGIO) {
    return source[0];
  }
  return source[source.length - 1];
}

function updateGiornataFilter(faseSelezionata, giornateDisponibili = [], giornateConPartiteDaGiocare = [], selected = "") {
  const wrapper = document.getElementById("wrapperGiornataSelect");
  const select = document.getElementById("giornataSelect");
  const label = wrapper ? wrapper.querySelector("label[for='giornataSelect']") : null;
  if (!select) return;
  const fase = (faseSelezionata || "").toUpperCase();
  const isRegular = fase === "REGULAR";
  const isSpareggio = fase === PHASE_SPAREGGIO;
  const fallback = getDefaultCalendarRound(faseSelezionata, giornateDisponibili, giornateConPartiteDaGiocare);

  if (wrapper) wrapper.style.display = "flex";
  if (label) {
    label.textContent = isRegular ? "Giornata:" : (isSpareggio ? "Spareggi:" : "Turno:");
  }

  select.innerHTML = "";
  if (isRegular) {
    giornateDisponibili.forEach(g => {
      select.add(new Option(`Giornata ${g}`, g));
    });
    const target = selected ? String(selected) : fallback;
    if (target && Array.from(select.options).some(opt => opt.value === target)) {
      select.value = target;
    } else if (fallback) {
      select.value = fallback;
    }
    return;
  }

  if (isSpareggio) {
    giornateDisponibili.forEach(g => {
      const key = String(g);
      const optionLabel = key === "1" ? "Spareggi" : `Spareggi ${key}`;
      select.add(new Option(optionLabel, key));
    });
    const target = selected ? String(selected) : fallback;
    if (target && Array.from(select.options).some(opt => opt.value === target)) {
      select.value = target;
    } else if (fallback) {
      select.value = fallback;
    }
    return;
  }

  const disponibili = new Set(giornateDisponibili.map(String));
  const orderedRounds = ["1", "2", "3", "4"];
  let firstVal = "";

  orderedRounds.forEach(g => {
    if (disponibili.has(g)) {
      select.add(new Option(roundLabelByKey[g] || `Fase ${g}`, g));
      if (!firstVal) firstVal = g;
    }
  });

  if (!select.options.length) {
    giornateDisponibili.forEach(g => {
      const key = String(g);
      select.add(new Option(roundLabelByKey[key] || `Fase ${key}`, key));
      if (!firstVal) firstVal = key;
    });
  }

  const target = selected ? String(selected) : fallback;
  if (target && Array.from(select.options).some(opt => opt.value === target)) {
    select.value = target;
  } else if (fallback) {
    select.value = fallback;
  } else if (firstVal) {
    select.value = firstVal;
  }
}

async function caricaCalendario(giornataSelezionata = "", faseSelezionata = "REGULAR") {
  try {
    const fase = (faseSelezionata || "REGULAR").toUpperCase();
    const faseParam = fase !== "REGULAR" ? `&fase=${fase}` : "";
    const res = await fetch(`/api/get_partite.php?torneo=${TORNEO}${faseParam}`);
    const data = await res.json();

    if (data.error) {
      console.error("Errore:", data.error);
      return;
    }

    let dataFiltrata = data;
    if (fase === "REGULAR") {
      dataFiltrata = {};
      Object.keys(data || {}).forEach(g => {
        const matches = (data[g] || []).filter(p => (p.fase || "REGULAR").toUpperCase() === "REGULAR");
        if (matches.length) dataFiltrata[g] = matches;
      });
    }

    const calendarioSection = document.getElementById("contenitoreGiornate");
    calendarioSection.innerHTML = "";

    const giornataSelect = document.getElementById("giornataSelect");
    const giornateDisponibili = Object.keys(dataFiltrata).sort((a, b) => a - b);
    const giornateConPartiteDaGiocare = giornateDisponibili.filter(g =>
      (dataFiltrata[g] || []).some(partita => Number(partita.giocata) !== 1)
    );

    updateGiornataFilter(fase, giornateDisponibili, giornateConPartiteDaGiocare, giornataSelezionata);

    const selectedRound = giornataSelect ? String(giornataSelect.value || "") : "";
    const giornateDaMostrare = selectedRound ? [selectedRound] : giornateDisponibili;

    giornateDaMostrare.forEach(numGiornata => {
      const giornataDiv = document.createElement("div");
      giornataDiv.classList.add("giornata");

      const titolo = document.createElement("h3");
      if ((faseSelezionata || "").toUpperCase() === "REGULAR") {
        titolo.textContent = `Giornata ${numGiornata}`;
      } else if ((faseSelezionata || "").toUpperCase() === PHASE_SPAREGGIO) {
        titolo.textContent = String(numGiornata) === "1" ? "Spareggi" : `Spareggi ${numGiornata}`;
      } else {
        const labelRound = roundLabelByKey[String(numGiornata)] || "Fase eliminazione";
        titolo.textContent = labelRound;
      }
      giornataDiv.appendChild(titolo);

            const partiteGiornata = dataFiltrata[numGiornata] || [];
      const isSemifinale = fase !== "REGULAR" && fase !== PHASE_SPAREGGIO && String(numGiornata) === "2";

      const renderPartita = (container, partita) => {
        const partitaDiv = document.createElement("div");
        partitaDiv.classList.add("match-card");

        const hasScore = partita.gol_casa !== null && partita.gol_ospite !== null;
        const giocata = String(partita.giocata) === "1";
        const mostraRisultato = giocata && hasScore;
        const hasPlayerStats = Number(partita.ha_statistiche_giocatori || 0) === 1;
        const canOpenMatchStats = mostraRisultato && hasPlayerStats;
        const aiRigori = mostraRisultato && Number(partita.decisa_rigori || 0) === 1;
        const hasPenalties = aiRigori && partita.rigori_casa !== null && partita.rigori_casa !== undefined && partita.rigori_ospite !== null && partita.rigori_ospite !== undefined;

        if (canOpenMatchStats) {
          partitaDiv.style.cursor = "pointer";
          partitaDiv.onclick = () => {
            window.location.href = `partita_eventi.php?id=${partita.id}&torneo=${TORNEO}`;
          };
        } else {
          partitaDiv.style.cursor = "default";
        }

        const dataStr = formattaData(partita.data_partita);
        const stadio = partita.campo || "Campo da definire";
        const logoCasa = resolveLogoPath(partita.squadra_casa, partita.logo_casa);
        const logoOspite = resolveLogoPath(partita.squadra_ospite, partita.logo_ospite);
        const showOra = dataStr !== "Data da definire" && partita.ora_partita;

        partitaDiv.innerHTML = `
          <div class="match-header">
            <span>
              ${stadio}
              ${
                stadio && stadio !== "Campo da definire" && stadio.trim().toLowerCase() !== "online"
                  ? `<a href="https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(stadio)}"
                        target="_blank"
                        class="maps-link">&#128205;</a>`
                  : ""
              }
            </span>
            <span>${dataStr}${showOra ? " - " + partita.ora_partita.slice(0,5) : ""}</span>
          </div>

          <div class="match-body">
            <div class="team home">
              <img src="${logoCasa}" alt="${partita.squadra_casa}" class="team-logo">
              <span class="team-name">${partita.squadra_casa}</span>
            </div>

            <div class="match-center">
              ${
                mostraRisultato
                  ? `<span class="score">${partita.gol_casa}</span>
                     <span class="dash-cal">-</span>
                     <span class="score">${partita.gol_ospite}</span>`
                  : `<span class="vs">VS</span>`
              }
            </div>
                  
            <div class="team away">
              <img src="${logoOspite}" alt="${partita.squadra_ospite}" class="team-logo">
              <span class="team-name">${partita.squadra_ospite}</span>
            </div>
          </div>
          ${hasPenalties ? `<div class="match-penalties">d.c.r. ${partita.rigori_casa}-${partita.rigori_ospite}</div>` : ""}
        `;

        container.appendChild(partitaDiv);
      };

      if (isSemifinale && partiteGiornata.length) {
        const legs = {};
        partiteGiornata.forEach(p => {
          const leg = (p.fase_leg || "").toUpperCase();
          const key = leg === "RITORNO" ? "RITORNO" : (leg === "ANDATA" ? "ANDATA" : "UNICA");
          if (!legs[key]) legs[key] = [];
          legs[key].push(p);
        });
        const hasAndata = (legs.ANDATA || []).length > 0;
        const hasRitorno = (legs.RITORNO || []).length > 0;
        if (hasAndata && hasRitorno) {
          const h4a = document.createElement("h4");
          h4a.textContent = "Semifinali Andata";
          giornataDiv.appendChild(h4a);
          legs.ANDATA.forEach(p => renderPartita(giornataDiv, p));
          const h4r = document.createElement("h4");
          h4r.textContent = "Semifinali Ritorno";
          giornataDiv.appendChild(h4r);
          legs.RITORNO.forEach(p => renderPartita(giornataDiv, p));
        } else {
          const h4 = document.createElement("h4");
          h4.textContent = "Semifinali";
          giornataDiv.appendChild(h4);
          partiteGiornata.forEach(p => renderPartita(giornataDiv, p));
        }
      } else {
        partiteGiornata.forEach(p => renderPartita(giornataDiv, p));
      }
calendarioSection.appendChild(giornataDiv);
    });
  } catch (err) {
    console.error("Errore nel caricamento del calendario:", err);
  }
}

async function caricaSpareggio() {
  const container = document.getElementById("playoffContainer");
  if (!container) return;

  container.innerHTML = `
    <h3 class="bracket-titolo">Spareggi</h3>
    <div id="spareggioContent"></div>
  `;

  try {
    const res = await fetch(`/api/get_partite.php?torneo=${encodeURIComponent(TORNEO)}&fase=${PHASE_SPAREGGIO}`);
    const data = await res.json();

    if (data.error) {
      container.innerHTML += `<p>Errore nel caricamento delle partite spareggio.</p>`;
      return;
    }

    const content = document.getElementById("spareggioContent");
    const giornate = Object.keys(data || {}).sort((a, b) => Number(a) - Number(b));
    if (!content) return;

    if (!giornate.length) {
      content.innerHTML = `<p>Nessuna partita di spareggio disponibile.</p>`;
      return;
    }

    giornate.forEach(giornataKey => {
      const giornataDiv = document.createElement("div");
      giornataDiv.className = "giornata";

      const title = document.createElement("h3");
      title.textContent = String(giornataKey) === "1" ? "Spareggi" : `Spareggi ${giornataKey}`;
      giornataDiv.appendChild(title);

      const partite = (data[giornataKey] || []).slice().sort((a, b) =>
        (a.data_partita || "").localeCompare(b.data_partita || "") ||
        (a.ora_partita || "").localeCompare(b.ora_partita || "")
      );

      partite.forEach(partita => {
        const partitaDiv = document.createElement("div");
        partitaDiv.classList.add("match-card");

        const hasScore = partita.gol_casa !== null && partita.gol_ospite !== null;
        const giocata = String(partita.giocata) === "1";
        const mostraRisultato = giocata && hasScore;
        const hasPlayerStats = Number(partita.ha_statistiche_giocatori || 0) === 1;
        const canOpenMatchStats = mostraRisultato && hasPlayerStats;
        const aiRigori = mostraRisultato && Number(partita.decisa_rigori || 0) === 1;
        const hasPenalties = aiRigori && partita.rigori_casa !== null && partita.rigori_casa !== undefined && partita.rigori_ospite !== null && partita.rigori_ospite !== undefined;

        if (canOpenMatchStats) {
          partitaDiv.style.cursor = "pointer";
          partitaDiv.onclick = () => {
            window.location.href = `partita_eventi.php?id=${partita.id}&torneo=${TORNEO}`;
          };
        } else {
          partitaDiv.style.cursor = "default";
        }

        const dataStr = formattaData(partita.data_partita);
        const stadio = partita.campo || "Campo da definire";
        const logoCasa = resolveLogoPath(partita.squadra_casa, partita.logo_casa);
        const logoOspite = resolveLogoPath(partita.squadra_ospite, partita.logo_ospite);
        const showOra = dataStr !== "Data da definire" && partita.ora_partita;

        partitaDiv.innerHTML = `
          <div class="match-header">
            <span>
              ${stadio}
              ${
                stadio && stadio !== "Campo da definire" && stadio.trim().toLowerCase() !== "online"
                  ? `<a href="https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(stadio)}"
                        target="_blank"
                        class="maps-link">&#128205;</a>`
                  : ""
              }
            </span>
            <span>${dataStr}${showOra ? " - " + partita.ora_partita.slice(0, 5) : ""}</span>
          </div>

          <div class="match-body">
            <div class="team home">
              <img src="${logoCasa}" alt="${partita.squadra_casa}" class="team-logo">
              <span class="team-name">${partita.squadra_casa}</span>
            </div>

            <div class="match-center">
              ${
                mostraRisultato
                  ? `<span class="score">${partita.gol_casa}</span>
                     <span class="dash-cal">-</span>
                     <span class="score">${partita.gol_ospite}</span>`
                  : `<span class="vs">VS</span>`
              }
            </div>

            <div class="team away">
              <img src="${logoOspite}" alt="${partita.squadra_ospite}" class="team-logo">
              <span class="team-name">${partita.squadra_ospite}</span>
            </div>
          </div>
          ${hasPenalties ? `<div class="match-penalties">d.c.r. ${partita.rigori_casa}-${partita.rigori_ospite}</div>` : ""}
        `;

        giornataDiv.appendChild(partitaDiv);
      });

      content.appendChild(giornataDiv);
    });
  } catch (err) {
    console.error("Errore nel caricamento spareggio:", err);
    container.innerHTML += `<p>Errore nel caricamento delle partite spareggio.</p>`;
  }
}

// ====================== PLAYOFF STILE CALENDARIO ======================
async function caricaPlayoff(tipoCoppa) {
  const faseParam = (tipoCoppa || "gold").toUpperCase();
  const container = document.getElementById("playoffContainer");

  (function ensureBracketStyles() {
    if (window.__BRACKET_STYLES__) return;
    window.__BRACKET_STYLES__ = true;
    const style = document.createElement("style");
    style.textContent = `
      .bracket-wrapper { display: flex; gap: 12px; overflow-x: auto; padding: 6px 2px; }
      .bracket-col { flex: 1; min-width: 260px; display: flex; flex-direction: column; gap: 10px; }
      .bracket-col-title { font-weight: 800; color: #15293e; margin: 4px 2px; }
      .bracket-match { background: #fff; border: 1px solid #dce3ef; border-radius: 14px; padding: 12px; box-shadow: 0 8px 20px rgba(0,0,0,0.06); display: flex; flex-direction: column; gap: 8px; transition: transform .15s, box-shadow .15s, border-color .15s; cursor: default; }
      .bracket-match.is-played { border-color: #15293e; cursor: pointer; }
      .bracket-match.is-played:hover { transform: translateY(-2px); box-shadow: 0 12px 26px rgba(0,0,0,0.1); }
      .bracket-head { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
      .bracket-team { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
      .bracket-team .team-side { display: inline-flex; align-items: center; gap: 8px; min-width: 0; }
      .bracket-team .team-name { font-weight: 800; color: #15293e; text-transform: none; white-space: normal; word-break: break-word; }
      .bracket-team .team-logo { width: 34px; height: 34px; object-fit: contain; }
      .bracket-team .team-score { font-weight: 800; font-size: 18px; color: #15293e; min-width: 24px; text-align: right; }
      .bracket-meta { display: flex; flex-wrap: wrap; gap: 8px; font-size: 12px; color: #4c5b71; }
      .leg-toggle { display: inline-flex; gap: 6px; background: #f3f6fb; padding: 4px; border-radius: 999px; }
      .leg-btn { border: 1px solid #cbd5e1; background: #fff; color: #15293e; padding: 6px 10px; border-radius: 999px; font-weight: 700; cursor: pointer; }
      .leg-btn.active { background: #15293e; color: #fff; border-color: #15293e; }
      .leg-btn:disabled { opacity: 0.5; cursor: not-allowed; }
      .leg-content { display: none; }
      .leg-content.active { display: block; }
    `;
    document.head.appendChild(style);
  })();

  container.innerHTML = `
    <h3 class="bracket-titolo">Playoff ${tipoCoppa === "gold" ? "COPPA GOLD" : "COPPA SILVER"}</h3>
    <div class="phase-filter" id="playoffPhaseFilters"></div>
    <div class="bracket-wrapper" id="fasiPlayoff"></div>
  `;

  try {
    const res = await fetch(`/api/get_partite.php?torneo=${encodeURIComponent(TORNEO)}&fase=${faseParam}`);
    const data = await res.json();

    if (data.error) {
      container.innerHTML += `<p>Errore nel caricamento delle partite playoff.</p>`;
      return;
    }

    const fasiMap = { 1: "Finale", 2: "Semifinali", 3: "Quarti di finale", 4: "Ottavi di finale" };
    const fasiContainer = document.getElementById("fasiPlayoff");
    fasiContainer.innerHTML = "";
    const ordineGiornate = [4, 3, 2, 1];

    ordineGiornate.forEach(g => {
      const matchList = data[g] || [];
      if (!matchList.length) return;

      const col = document.createElement("div");
      col.className = "bracket-col";
      col.dataset.phase = String(g);
      const titolo = document.createElement("div");
      titolo.className = "bracket-col-title";
      titolo.textContent = fasiMap[g] || `Fase ${g}`;
      col.appendChild(titolo);

      const pairMap = {};
      matchList.forEach(p => {
        const key = [p.squadra_casa || "", p.squadra_ospite || ""].sort((a, b) => a.localeCompare(b)).join("|||");
        if (!pairMap[key]) pairMap[key] = [];
        pairMap[key].push(p);
      });

      Object.values(pairMap).forEach(group => {
        const legOrder = { ANDATA: 1, RITORNO: 2 };
        group.sort((a, b) => (legOrder[(a.fase_leg || "").toUpperCase()] || 99) - (legOrder[(b.fase_leg || "").toUpperCase()] || 99));
        const hasAndata = group.some(p => (p.fase_leg || "").toUpperCase() === "ANDATA");
        const hasRitorno = group.some(p => (p.fase_leg || "").toUpperCase() === "RITORNO");
        const defaultLeg = hasAndata ? "ANDATA" : (group[0].fase_leg || "").toUpperCase() || "ANDATA";

        const match = document.createElement("div");
        match.className = "bracket-match";

        const head = document.createElement("div");
        head.className = "bracket-head";
        if (group.length > 1) {
          head.innerHTML = `
            <div class="leg-toggle" data-selected="${defaultLeg}">
              <button type="button" class="leg-btn ${defaultLeg === 'ANDATA' ? 'active' : ''}" data-leg="ANDATA" ${hasAndata ? '' : 'disabled'}>Andata</button>
              <button type="button" class="leg-btn ${defaultLeg === 'RITORNO' ? 'active' : ''}" data-leg="RITORNO" ${hasRitorno ? '' : 'disabled'}>Ritorno</button>
            </div>
          `;
        } else {
          head.innerHTML = "";
        }
        match.appendChild(head);

        const contentWrap = document.createElement("div");
        contentWrap.className = "leg-contents";

        const buildLeg = (partita, activeLeg) => {
          const hasScore = partita.gol_casa !== null && partita.gol_ospite !== null;
          const giocata = Number(partita.giocata) === 1;
          const mostraRisultato = giocata && hasScore;
          const hasPlayerStats = Number(partita.ha_statistiche_giocatori || 0) === 1;
          const canOpenMatchStats = mostraRisultato && hasPlayerStats;
          const aiRigori = mostraRisultato && Number(partita.decisa_rigori || 0) === 1;
          const hasPenalties = aiRigori && partita.rigori_casa !== null && partita.rigori_casa !== undefined && partita.rigori_ospite !== null && partita.rigori_ospite !== undefined;
          const logoCasa = resolveLogoPath(partita.squadra_casa, partita.logo_casa);
          const logoOspite = resolveLogoPath(partita.squadra_ospite, partita.logo_ospite);
          const dataStr = formattaData(partita.data_partita);
          const showOra = dataStr !== "Data da definire" && partita.ora_partita;
          const body = document.createElement("div");
          body.className = "leg-content" + (activeLeg ? " active" : "");
          body.dataset.leg = (partita.fase_leg || "").toUpperCase() || "UNICA";
          body.innerHTML = `
            <div class="bracket-team">
              <div class="team-side">
                <img class="team-logo" src="${logoCasa}" alt="${partita.squadra_casa}">
                <span class="team-name">${partita.squadra_casa}</span>
              </div>
              <span class="team-score">${mostraRisultato ? partita.gol_casa : "-"}</span>
            </div>
            <div class="bracket-team">
              <div class="team-side">
                <img class="team-logo" src="${logoOspite}" alt="${partita.squadra_ospite}">
                <span class="team-name">${partita.squadra_ospite}</span>
              </div>
              <span class="team-score">${mostraRisultato ? partita.gol_ospite : "-"}</span>
            </div>
            ${hasPenalties ? `<div class="bracket-penalties">d.c.r. ${partita.rigori_casa}-${partita.rigori_ospite}</div>` : ""}
            <div class="bracket-meta">
              <span>${dataStr}${showOra ? ' - ' + partita.ora_partita.slice(0,5) : ''}</span>
              <span>${partita.campo || 'Campo da definire'}</span>
            </div>
          `;
          if (canOpenMatchStats) {
            body.addEventListener("click", () => {
              window.location.href = `partita_eventi.php?id=${partita.id}&torneo=${encodeURIComponent(TORNEO)}`;
            });
            body.style.cursor = "pointer";
          }
          return body;
        };

        group.forEach(p => {
          const legKey = (p.fase_leg || "").toUpperCase() || "UNICA";
          const isActive = legKey === defaultLeg;
          contentWrap.appendChild(buildLeg(p, isActive));
        });

        match.appendChild(contentWrap);

        if (group.length > 1) {
          const buttons = head.querySelectorAll('.leg-btn');
          buttons.forEach(btn => {
            btn.addEventListener('click', () => {
              const target = (btn.dataset.leg || '').toUpperCase();
              contentWrap.querySelectorAll('.leg-content').forEach(el => {
                el.classList.toggle('active', (el.dataset.leg || '') === target);
              });
              buttons.forEach(b => b.classList.toggle('active', b === btn));
            });
          });
        }

        col.appendChild(match);
      });

      fasiContainer.appendChild(col);
    });

    const phaseFilter = document.getElementById("playoffPhaseFilters");
    const bracketCols = Array.from(fasiContainer.querySelectorAll(".bracket-col"));
    if (phaseFilter) {
      const stageLabelMap = { "4": "Ottavi", "3": "Quarti", "2": "Semifinali", "1": "Finale" };
      const availableStages = bracketCols.map(col => col.dataset.phase).filter(Boolean);
      const applyStageFilter = (phase) => {
        bracketCols.forEach(col => {
          col.style.display = col.dataset.phase === phase ? "" : "none";
        });
        phaseFilter.querySelectorAll(".phase-btn").forEach(btn => {
          btn.classList.toggle("active", btn.dataset.phase === phase);
        });
      };

      phaseFilter.innerHTML = "";
      phaseFilter.style.display = availableStages.length > 1 ? "flex" : "none";
      availableStages.forEach((phase, index) => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "phase-btn pill-btn pill-btn--toggle" + (index === 0 ? " active" : "");
        btn.dataset.phase = phase;
        btn.textContent = stageLabelMap[phase] || `Fase ${phase}`;
        btn.addEventListener("click", () => applyStageFilter(phase));
        phaseFilter.appendChild(btn);
      });

      if (availableStages[0]) {
        applyStageFilter(availableStages[0]);
      }
    }

  } catch (err) {
    console.error("Errore nel caricamento playoff:", err);
    container.innerHTML += `<p>Errore nel caricamento playoff.</p>`;
  }
}

// ====================== ROSE SQUADRE ======================
async function caricaSquadrePerRosa() {
  try {
    const res = await fetch(`/api/leggiClassifica.php?torneo=${TORNEO}`);
    const squadre = await res.json();

    const select = document.getElementById("selectSquadra");
    select.innerHTML = "";

    squadre.sort((a, b) => a.nome.localeCompare(b.nome, 'it', { sensitivity: 'base' }));

    squadre.forEach((sq, index) => {
      if (sq.logo) {
        teamLogos[sq.nome] = sq.logo;
      }
      const opt = document.createElement("option");
      opt.value = sq.nome;
      opt.textContent = sq.nome;
      if (index === 0) opt.selected = true;
      select.appendChild(opt);
    });

    if (squadre.length > 0) {
      caricaRosaSquadra(squadre[0].nome);
    }

    select.addEventListener("change", () => {
      const squadra = select.value;
      if (squadra) caricaRosaSquadra(squadra);
      else document.getElementById("rosaContainer").innerHTML = "";
    });

  } catch (err) {
    console.error("Errore nel caricamento squadre per rosa:", err);
  }
}

async function caricaRosaSquadra(squadra) {
  currentRosaTeam = squadra;
  try {
    const res = await fetch(`/api/get_rosa.php?torneo=${TORNEO}&squadra=${encodeURIComponent(squadra)}`);
    const data = await res.json();

    const container = document.getElementById("rosaContainer");
    container.innerHTML = "";

    const header = document.createElement("div");
    header.classList.add("rosa-header");
    const squadraLogo = resolveLogoPath(squadra, (data[0] && data[0].logo_squadra) || teamLogos[squadra]);

    header.innerHTML = `
      <img src="${squadraLogo}" alt="${squadra}" class="team-logo-large">
      <h3>${squadra}</h3>
      <button type="button" class="fav-toggle fav-toggle--small fav-team-btn" aria-label="Segui la squadra">&#9734;</button>
    `;
    const favBtn = header.querySelector(".fav-team-btn");
    if (favBtn) {
      updateFavTeamButton(squadra, favBtn);
      favBtn.addEventListener("click", () => toggleTeamFollow(squadra, favBtn));
    }
    container.appendChild(header);

    const grid = document.createElement("div");
    grid.classList.add("rosa-grid");

    data.forEach(giocatore => {
      const card = document.createElement("div");
      card.classList.add("player-card");
      const nome = giocatore.nome || "";
      const cognome = giocatore.cognome || "";
      const nomeCompleto = `${nome} ${cognome}`.trim() || "Giocatore";
      const ruolo = (giocatore.ruolo_squadra || giocatore.ruolo || "").toLowerCase().trim();
      const isPortiere = /portiere|\bgk\b|^p$/i.test(ruolo);
      const isCaptain = String(giocatore.is_captain || giocatore.captain || 0) === "1";
      const ruoloBadge = isPortiere ? ' <span class="role-badge gk-badge">GK</span>' : "";
      const captainBadge = isCaptain ? ' <span class="role-badge captain-badge">C</span>' : "";

      card.innerHTML = `
        <div class="player-name-row">
          <h4 class="player-name">${nomeCompleto}${ruoloBadge}${captainBadge}</h4>
        </div>

        <div class="player-team-row">
          <img src="${squadraLogo}" alt="${squadra}" class="player-team-logo">
          <span class="player-team-name">${squadra}</span>
        </div>

        <div class="player-bottom">
          <div class="player-photo">
            <img src="${giocatore.foto || FALLBACK_AVATAR}" 
                 alt="${nomeCompleto}"
                 onerror="this.onerror=null; this.src='${FALLBACK_AVATAR}';">
          </div>

          <div class="player-stats">
            <div class="row">
              <div class="stat">
                <span class="label">Presenze</span>
                <span class="value">${giocatore.presenze ?? '0'}</span>
              </div>
              <div class="stat">
                <span class="label">Cart. Gialli / Rossi</span>
                <span class="value">
                  <span class="yellow">${giocatore.gialli ?? '0'}</span>/
                  <span class="red"> ${giocatore.rossi ?? '0'}</span>
                </span>
              </div>
            </div>

            <div class="row">
              <div class="stat">
                <span class="label">Reti</span>
                <span class="value">${giocatore.reti ?? '0'}</span>
              </div>
              <div class="stat rating">
                <span class="label">Media Voti</span>
                <span class="value">${giocatore.media_voti ?? '0'}</span>
              </div>
            </div>
          </div>
        </div>
      `;

      grid.appendChild(card);
    });

    container.appendChild(grid);
  } catch (err) {
    console.error("Errore nel caricamento della rosa:", err);
  }
}

// ====================== GESTIONE UI DINAMICA ======================
document.addEventListener("DOMContentLoaded", () => {
  // helper: crea toggle pill dai select
  const buildPillToggle = (selectEl) => {
    if (!selectEl) return null;
    const wrap = document.createElement("div");
    wrap.className = "pill-toggle-group";
    Array.from(selectEl.options || []).forEach(opt => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.textContent = opt.textContent;
      btn.dataset.value = opt.value;
      btn.className = "pill-btn pill-btn--toggle";
      if (opt.selected) btn.classList.add("active");
      btn.addEventListener("click", () => {
        selectEl.value = opt.value;
        selectEl.dispatchEvent(new Event("change"));
        wrap.querySelectorAll("button").forEach(b => b.classList.toggle("active", b === btn));
      });
      wrap.appendChild(btn);
    });
    selectEl.classList.add("visually-hidden");
    selectEl.after(wrap);
    return wrap;
  };

  const faseSelect = document.getElementById("faseSelect");
  const coppaSelect = document.getElementById("coppaSelect");
  const classificaWrapper = document.getElementById("classificaWrapper");
  const playoffContainer = document.getElementById("playoffContainer");
  const heroImg = document.getElementById("torneoHeroImg");
  const torneoTitle = document.querySelector(".torneo-title .titolo");
  const loadClassifica = (slug) => caricaClassifica(slug || TORNEO);
  const favTorneoBtn = document.getElementById("favTournamentBtn");
  if (favTorneoBtn) {
    favTorneoBtn.addEventListener("click", () => toggleTournamentFollow(favTorneoBtn));
  }
  loadFavorites();

  if (FORMATO_TORNEO !== "ottavi_gold_silver") caricaClassifica();
  const faseCalendario = document.getElementById("faseCalendario");
  const giornataSelect = document.getElementById("giornataSelect");
  if (faseCalendario) {
    faseCalendario.value = FORMATO_TORNEO === "ottavi_gold_silver" ? "SPAREGGIO" : "REGULAR";
  }
  const prevMarcatoriBtn = document.getElementById("prevMarcatori");
  const nextMarcatoriBtn = document.getElementById("nextMarcatori");

  const triggerCalendario = () => {
    const faseVal = (faseCalendario?.value || "REGULAR").toUpperCase();
    const gVal = (giornataSelect?.value || "");
    caricaCalendario(gVal, faseVal);
  };

  caricaCalendario("", FORMATO_TORNEO === "ottavi_gold_silver" ? "SPAREGGIO" : "REGULAR");
  caricaSquadrePerRosa();
  caricaMarcatori();
  if (heroImg) {
    fetch(`/api/get_torneo_by_slug.php?slug=${encodeURIComponent(TORNEO)}`)
      .then(res => res.json())
      .then(data => {
        if (!data || data.error) return;
        heroImg.src = data.img || "/img/tornei/pallone.png";
        if (torneoTitle && data.nome) torneoTitle.textContent = data.nome;
      })
      .catch(err => console.error("Errore recupero info torneo:", err));
  }

  if (giornataSelect) {
    giornataSelect.addEventListener("change", () => triggerCalendario());
  }

  if (faseCalendario) {
    faseCalendario.addEventListener("change", () => {
      if (giornataSelect) giornataSelect.value = "";
      triggerCalendario();
    });
  }

  if (prevMarcatoriBtn) {
    prevMarcatoriBtn.addEventListener("click", () => renderMarcatoriPagina(marcatoriPage - 1));
  }
  if (nextMarcatoriBtn) {
    nextMarcatoriBtn.addEventListener("click", () => renderMarcatoriPagina(marcatoriPage + 1));
  }

  const removeCoppeLegend = () => {
    const legenda = document.querySelector(".legenda-coppe");
    if (legenda) legenda.remove();
  };

  faseSelect.addEventListener("change", () => {
    if (faseSelect.value === "eliminazione") {
      removeCoppeLegend();
      classificaWrapper.style.display = "none";
      playoffContainer.style.display = "block";

      if (!coppaSelect.value) {
        coppaSelect.value = "gold";
      }

      caricaPlayoff(coppaSelect.value);
    } else if (faseSelect.value === "spareggio") {
      removeCoppeLegend();
      classificaWrapper.style.display = "none";
      playoffContainer.style.display = "block";
      caricaSpareggio();

    } else {
      playoffContainer.style.display = "none";
      classificaWrapper.style.display = "block";
      loadClassifica();
    }
  });

  coppaSelect.addEventListener("change", () => {
    if (faseSelect.value === "eliminazione") {
      removeCoppeLegend();
      caricaPlayoff(coppaSelect.value);
    }
    loadClassifica(TORNEO);
  });

  // toggle pill per fase/coppa
  const faseToggle = buildPillToggle(faseSelect);
  if (FORMATO_TORNEO === "ottavi_gold_silver") {
    faseSelect.value = "spareggio";
    faseSelect.dispatchEvent(new Event("change"));
  }
  const coppaToggle = buildPillToggle(coppaSelect);
  const faseCalendarioToggle = buildPillToggle(faseCalendario);
  const syncCoppaToggle = () => {
    const isElim = faseSelect.value === "eliminazione";
    if (coppaToggle) coppaToggle.style.display = isElim ? "flex" : "none";
  };
  if (faseToggle || coppaToggle) {
    syncCoppaToggle();
    faseSelect.addEventListener("change", syncCoppaToggle);
  }
});

// ====================== GESTIONE TAB NAVIGAZIONE ======================
document.querySelectorAll(".tab-button").forEach(btn => {
  btn.addEventListener("click", () => {
    document.querySelectorAll(".tab-button").forEach(b => b.classList.remove("active"));
    document.querySelectorAll(".tab-section").forEach(s => s.classList.remove("active"));
    btn.classList.add("active");
    document.getElementById(btn.dataset.tab).classList.add("active");
    if (btn.dataset.tab === "marcatori") {
      renderMarcatoriPagina(marcatoriPage);
    }
  });
});

