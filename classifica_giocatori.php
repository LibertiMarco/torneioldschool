<?php
require_once __DIR__ . '/includi/security.php';
$loggedIn = isset($_SESSION['user_id']);
require_once __DIR__ . '/includi/seo.php';
$baseUrl = seo_base_url();
$leadersSeo = [
    'title' => 'Classifica giocatori - Tornei Old School',
    'description' => 'Marcatori e presenze dei tornei Old School con classifiche aggiornate in tempo reale.',
    'url' => $baseUrl . '/classifica_giocatori.php',
    'canonical' => $baseUrl . '/classifica_giocatori.php',
];
$leadersBreadcrumbs = seo_breadcrumb_schema([
    ['name' => 'Home', 'url' => $baseUrl . '/'],
    ['name' => 'Classifica giocatori', 'url' => $baseUrl . '/classifica_giocatori.php'],
]);
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php render_seo_tags($leadersSeo); ?>
    <?php render_jsonld($leadersBreadcrumbs); ?>
    <link rel="stylesheet" href="<?= asset_url('/style.min.css') ?>">
</head>
<body>
<?php include __DIR__ . '/includi/header.php'; ?>

<div class="content leaders-page">
    <section class="leaders-hero">
        <p class="leaders-eyebrow">Statistiche live</p>
        <h1 id="rankingTitle">Classifiche generali - Tornei Old School</h1>
        <p class="leaders-lead">Consulta gol e presenze di tutti gli anni oppure scegli un anno solare. Cerca un giocatore e scorri la lista completa.</p>
        <div class="leader-hero-actions">
            <a class="hero-btn hero-btn--ghost" href="/index.php">Torna alla home</a>
            <a class="hero-btn" href="/tornei.php">Vai ai tornei</a>
        </div>
    </section>

    <?php if (!$loggedIn): ?>
      <section class="leaders-panel">
        <div class="leader-list">
          <p class="empty-state">Per vedere la classifica completa devi accedere.</p>
        </div>
        <div class="leader-hero-actions" style="margin-top:16px;">
          <a class="hero-btn" href="/login.php">Accedi</a>
          <a class="hero-btn hero-btn--ghost" href="/register.php">Crea un account</a>
        </div>
      </section>
    </div>

    <div id="footer-container"></div>
    <script>
    fetch("/includi/footer.html")
        .then(response => response.text())
        .then(html => document.getElementById("footer-container").innerHTML = html)
        .catch(error => console.error("Errore nel caricamento del footer:", error));
    </script>
    </body>
    </html>
    <?php exit; endif; ?>

    <section class="leaders-panel">
        <div class="leaders-controls">
            <div class="leaders-switch">
                <button type="button" class="hero-btn hero-btn--ghost leader-toggle active" data-ordine="gol">Classifica Gol</button>
                <button type="button" class="hero-btn hero-btn--ghost leader-toggle" data-ordine="presenze">Classifica Presenze</button>
            </div>
            <div class="control-group">
                <label for="yearSelect">Periodo</label>
                <select id="yearSelect" name="anno">
                    <option value="">Generale (tutti gli anni)</option>
                </select>
            </div>
            <form id="leaderSearch" class="control-group search-group">
                <label for="searchInput">Cerca giocatore</label>
                <div class="search-input">
                    <input type="search" id="searchInput" name="search" placeholder="Nome o cognome" autocomplete="off">
                    <button type="submit" class="hero-btn">Cerca</button>
                </div>
            </form>
        </div>

        <div class="leader-full-link">
            <a href="/classifica_giocatori.php" class="hero-btn hero-btn--ghost hero-btn--small">Classifica completa</a>
        </div>

        <p id="periodNote" class="page-info"></p>
        <div id="leaderList" class="leader-list">
            <p class="loading">Caricamento classifica...</p>
        </div>

        <div class="leader-pagination">
            <div id="pageInfo" class="page-info"></div>
            <div class="pagination-actions">
                <button type="button" id="prevPage" class="pill-btn pill-btn--ghost" disabled>Pagina precedente</button>
                <button type="button" id="nextPage" class="pill-btn" disabled>Pagina successiva</button>
            </div>
        </div>
    </section>
    <?php include __DIR__ . '/includi/records_table.php'; ?>
</div>

<div id="footer-container"></div>
<script>
fetch("/includi/footer.html")
    .then(response => response.text())
    .then(html => document.getElementById("footer-container").innerHTML = html)
    .catch(error => console.error("Errore nel caricamento del footer:", error));
</script>

<script>
const perPage = 10;
let currentPage = 1;
let lastMeta = { page: 1, per_page: perPage, total: 0, total_pages: 0 };
let currentOrder = 'gol';
const initialYear = new URLSearchParams(window.location.search).get('anno') || '';
let currentYear = /^[0-9]{4}$/.test(initialYear) && Number(initialYear) >= 1000 && Number(initialYear) <= 9998 ? initialYear : '';
let requestVersion = 0;
const FALLBACK_AVATAR = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 120 120'%3E%3Crect width='120' height='120' rx='16' fill='%2315293e'/%3E%3Ctext x='50%25' y='55%25' dominant-baseline='middle' text-anchor='middle' font-size='48' fill='%23fff'%3E%3F%3C/text%3E%3C/svg%3E";

const leaderList = document.getElementById('leaderList');
const pageInfo = document.getElementById('pageInfo');
const prevPageBtn = document.getElementById('prevPage');
const nextPageBtn = document.getElementById('nextPage');
const searchForm = document.getElementById('leaderSearch');
const searchInput = document.getElementById('searchInput');
const yearSelect = document.getElementById('yearSelect');
const rankingTitle = document.getElementById('rankingTitle');
const periodNote = document.getElementById('periodNote');
const toggleButtons = document.querySelectorAll('.leader-toggle');

function escapeHTML(str) {
    if (!str) return '';
    return str.replace(/[&<>"']/g, match => {
        switch (match) {
            case '&': return '&amp;';
            case '<': return '&lt;';
            case '>': return '&gt;';
            case '"': return '&quot;';
            case "'": return '&#39;';
            default: return match;
        }
    });
}

function renderCards(players) {
    if (!players.length) {
        leaderList.innerHTML = '<p class="empty-state">Nessun giocatore trovato per i filtri selezionati.</p>';
        return;
    }

    const startIndex = ((lastMeta.page || 1) - 1) * (lastMeta.per_page || perPage);

    leaderList.innerHTML = players.map((p, idx) => {
        const posizione = p.posizione ?? (startIndex + idx + 1);
        const foto = p.foto || FALLBACK_AVATAR;
        const nomeCompleto = `${escapeHTML(p.nome)} ${escapeHTML(p.cognome)}`.trim();
        const ruolo = p.ruolo ? `<span class="leader-role">${escapeHTML(p.ruolo)}</span>` : '';
        const team = p.squadra ? escapeHTML(p.squadra) : '';
        const teamLine = team ? `<div class="leader-team">${team}</div>` : '';
        // Usa entitÃ  HTML per evitare problemi di encoding
        const media = p.media_voti ? `<span>&#x2B50; Media voto: ${p.media_voti}</span>` : '';
        const metaPresenze = `<span>Presenze: ${p.presenze ?? 0}</span>`;
        const metaGol = `<span>&#x26BD; Gol: ${p.gol ?? 0}</span>`;
        const metaOrder = currentOrder === 'presenze' ? [metaPresenze, metaGol] : [metaGol, metaPresenze];
        const detailUrl = `/giocatore_partite.php?id=${encodeURIComponent(p.id)}&tipo=${encodeURIComponent(currentOrder)}`;

        return `
            <div class="leader-card" data-link="${detailUrl}" tabindex="0">
                <div class="leader-rank">${posizione}</div>
                <div class="leader-avatar">
                    <img src="${foto}" alt="${nomeCompleto}" onerror="this.onerror=null; this.src='${FALLBACK_AVATAR}';">
                </div>
                <div class="leader-main">
                    <div>
                        <div class="leader-name">${nomeCompleto} ${ruolo}</div>
                        ${teamLine}
                    </div>
                    <div class="leader-meta">
                        ${metaOrder.join(' ')}
                        ${media}
                    </div>
                </div>
            </div>
        `;
    }).join('');

    bindLeaderCardLinks();
}

function bindLeaderCardLinks() {
    const cards = document.querySelectorAll('.leader-card[data-link]');
    cards.forEach(card => {
        const link = card.dataset.link;
        if (!link) return;
        card.style.cursor = 'pointer';
        card.addEventListener('click', () => {
            window.location.href = link;
        });
        card.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                card.click();
            }
        });
    });
}

function updatePagination(meta) {
    if (meta) {
        lastMeta = { ...lastMeta, ...meta };
    }
    currentPage = lastMeta.page || currentPage;
    const totalPages = lastMeta.total_pages || 1;
    const total = lastMeta.total || 0;
    pageInfo.textContent = total
        ? `Pagina ${lastMeta.page} di ${totalPages} - ${total} giocatori`
        : 'Nessun giocatore trovato';

    prevPageBtn.disabled = lastMeta.page <= 1;
    nextPageBtn.disabled = lastMeta.page >= totalPages;
}

async function loadLeaders(resetPage = false) {
    const version = ++requestVersion;
    if (resetPage) currentPage = 1;
    const params = new URLSearchParams({
        page: currentPage,
        per_page: perPage,
        ordine: currentOrder
    });
    if (currentYear) params.set('anno', currentYear);
    const search = searchInput.value.trim();
    if (search) params.append('search', search);

    leaderList.innerHTML = '<p class="loading">Caricamento classifica...</p>';

    try {
        const response = await fetch('/api/classifica_giocatori.php?' + params.toString());
        const payload = await response.json();
        if (version !== requestVersion) return;
        if (!response.ok || payload.error) throw new Error(payload.error || 'Errore classifica');
        const years = [...new Set([...(payload.years || []).map(String), ...(currentYear ? [currentYear] : [])])]
            .filter(year => /^[0-9]{4}$/.test(year)).sort((a, b) => Number(b) - Number(a));
        yearSelect.replaceChildren(new Option('Generale (tutti gli anni)', ''), ...years.map(year => new Option(year, year)));
        yearSelect.value = currentYear;
        rankingTitle.textContent = currentYear
            ? `Classifiche ${currentYear} - Tornei Old School`
            : 'Classifiche generali - Tornei Old School';
        periodNote.textContent = currentYear
            ? 'Statistiche dal 1 gennaio al 31 dicembre. Gol extra senza data esclusi; presenze Night conteggiate nell’anno di inizio del torneo.'
            : 'Statistiche di tutti gli anni, inclusi i gol extra manuali.';
        const url = new URL(window.location.href);
        if (currentYear) url.searchParams.set('anno', currentYear);
        else url.searchParams.delete('anno');
        window.history.replaceState({}, '', url);

        const giocatori = Array.isArray(payload.data) ? payload.data : [];
        updatePagination(payload.pagination);
        renderCards(giocatori);
    } catch (error) {
        if (version !== requestVersion) return;
        console.error('Errore nel caricamento classifica:', error);
        leaderList.innerHTML = '<p class="empty-state">Errore nel recupero dati. Riprova piu\' tardi.</p>';
    }
}

yearSelect.addEventListener('change', () => {
    currentYear = yearSelect.value;
    loadLeaders(true);
});

searchForm.addEventListener('submit', (event) => {
    event.preventDefault();
    loadLeaders(true);
});

prevPageBtn.addEventListener('click', () => {
    if (currentPage <= 1) return;
    currentPage -= 1;
    loadLeaders();
});

nextPageBtn.addEventListener('click', () => {
    if (currentPage >= (lastMeta.total_pages || 1)) return;
    currentPage += 1;
    loadLeaders();
});

toggleButtons.forEach(btn => {
    btn.addEventListener('click', () => {
        const ordine = btn.dataset.ordine || 'gol';
        currentOrder = ordine;
        toggleButtons.forEach(b => b.classList.toggle('active', b.dataset.ordine === ordine));
        loadLeaders(true);
    });
});

loadLeaders(true);
</script>

</body>
</html>


