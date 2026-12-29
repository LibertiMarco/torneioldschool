<?php
declare(strict_types=1);

/** Fixed formulas shared by the website, mobile metadata and staff saves. */
function tournament_fixed_formula(string $slug): array
{
    return match (strtolower($slug)) {
        'primera-division-ecb7c6da1e8a0c7a', 'legend-fascia-b-aa919168a60b05a3' => [
            'totale_squadre' => 24, 'campionato_squadre' => 24,
            'qualificati_gold' => 16, 'qualificati_silver' => 4, 'qualificati_bronzo' => 4,
            'spareggio_qualificati' => 8, 'spareggio_start' => 17,
            'spareggio_winner_phase' => 'SILVER', 'spareggio_loser_phase' => 'BRONZO',
        ],
        'brasilerao' => ['totale_squadre' => 22, 'campionato_squadre' => 22,
            'qualificati_gold' => 16, 'qualificati_silver' => 4, 'qualificati_bronzo' => 2],
        'laliga' => ['totale_squadre' => 16, 'campionato_squadre' => 16,
            'spareggio_qualificati' => 16, 'qualificati_gold' => 8,
            'qualificati_silver' => 8, 'qualificati_bronzo' => 0],
        'conferenceleague' => ['spareggio_qualificati' => 8, 'qualificati_gold' => 4,
            'qualificati_silver' => 4, 'qualificati_bronzo' => 0],
        default => [],
    };
}

function tournament_apply_fixed_formula(array $config, string $slug): array
{
    $fixed = tournament_fixed_formula($slug);
    if (!$fixed) { return $config; }
    $config = array_replace($config, $fixed, [
        'formato' => 'campionato', 'fase_finale' => 'coppe',
        'numero_gironi' => 0, 'squadre_per_girone' => 0, 'eliminate' => 0,
    ]);
    $title = strtolower($slug) === 'laliga' ? 'Fase 2 - Spareggio' : 'Fase 2 - Coppe';
    $body = strtolower($slug) === 'laliga'
        ? 'Tutte le 16 squadre disputano uno spareggio dopo la Regular Season: 1 vs 16, 2 vs 15, 3 vs 14, 4 vs 13, 5 vs 12, 6 vs 11, 7 vs 10, 8 vs 9. Le 8 vincenti accedono ai quarti di Coppa Gold; le 8 perdenti ai quarti di Coppa Silver.'
        : 'Le squadre dal 1° al 16° posto accedono alla Coppa Gold. Dal 17° al 20° posto accedono alla Coppa Silver. Le ultime due, 21ª e 22ª, accedono alla Coppa Bronzo.';
    if (strtolower($slug) === 'conferenceleague') {
        $title = 'Fase 2 - Spareggio';
        $body = 'Le prime 8 squadre disputano uno spareggio dopo la Regular Season: 1 vs 8, 2 vs 7, 3 vs 6, 4 vs 5. Le 4 vincenti accedono alle semifinali di Coppa Gold; le 4 perdenti alle semifinali di Coppa Silver.';
    }
    if (in_array(strtolower($slug), ['primera-division-ecb7c6da1e8a0c7a', 'legend-fascia-b-aa919168a60b05a3'], true)) {
        $body = 'Le prime 16 accedono agli ottavi di Coppa Gold: 1 vs 16, 2 vs 15, 3 vs 14, 4 vs 13, 5 vs 12, 6 vs 11, 7 vs 10, 8 vs 9. Dal 17° al 24° posto si disputano gli spareggi: 17 vs 24, 18 vs 23, 19 vs 22, 20 vs 21. Le 4 vincenti accedono alle semifinali di Coppa Silver; le 4 perdenti alle semifinali di Coppa Bronzo.';
    }
    // Preserve the other rules, including match duration, awards and schedule.
    foreach (['regole_html', 'regole'] as $field) {
        $text = (string)($config[$field] ?? '');
        if ($field === 'regole' && $text === '') { continue; }
        $text = str_replace("\r\n", "\n", $text);
        $pattern = '/^\s*Fase\s*2\s*[-–—]\s*(?:Coppe|Playoff|Spareggio)\s*:[\s\S]*?(?=\n\s*\n|$)/imu';
        $replacement = $title . ': ' . $body;
        $config[$field] = preg_match($pattern, $text)
            ? preg_replace($pattern, $replacement, $text)
            : trim($text . "\n\n" . $replacement);
    }
    if (isset($config['regole_sezioni']) && is_array($config['regole_sezioni'])) {
        $found = false;
        foreach ($config['regole_sezioni'] as &$section) {
            if (preg_match('/^Fase\s*2\b/iu', (string)($section['title'] ?? ''))) {
                $section['title'] = $title;
                $section['body'] = $body;
                $found = true;
            }
        }
        unset($section);
        if (!$found) { $config['regole_sezioni'][] = ['title' => $title, 'body' => $body]; }
    }
    return $config;
}
