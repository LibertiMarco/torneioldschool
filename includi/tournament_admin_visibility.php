<?php
/** Keep closed tournaments available to administrative tools for exactly 24 hours. */
function tournament_admin_visible(array $tournament, ?int $now = null): bool {
    if (($tournament['stato'] ?? '') !== 'terminato') return true;
    $config = $tournament['config'] ?? [];
    if (!is_array($config)) $config = json_decode((string)$config, true) ?: [];
    $closedAt = (int)($config['completion_closed_at'] ?? 0);
    if ($closedAt <= 0) $closedAt = strtotime((string)($tournament['data_fine'] ?? '')) ?: 0;
    $now = $now ?? time();
    return $closedAt > 0 && $closedAt <= $now && $closedAt > $now - 86400;
}

/** SQL equivalent; aliases are internal identifiers, never request parameters. */
function tournament_admin_visible_sql(string $alias = ''): string {
    if ($alias !== '' && !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $alias)) {
        throw new InvalidArgumentException('Invalid tournament alias');
    }
    $prefix = $alias === '' ? '' : $alias . '.';
    $config = "IF(JSON_VALID({$prefix}config), {$prefix}config, JSON_OBJECT())";
    $timestamp = "CAST(JSON_UNQUOTE(JSON_EXTRACT($config, '$.completion_closed_at')) AS UNSIGNED)";
    $closedAt = "COALESCE(NULLIF($timestamp, 0), UNIX_TIMESTAMP({$prefix}data_fine), 0)";
    return "(COALESCE({$prefix}stato, '') <> 'terminato' OR ($closedAt <= UNIX_TIMESTAMP() AND $closedAt > UNIX_TIMESTAMP() - 86400))";
}

/** Record only real state transitions, so later edits do not restart the window. */
function tournament_closure_config(array $previous, string $status, array $config, ?int $now = null): array {
    unset($config['completion_closed_at']);
    if ($status === 'terminato') {
        $oldConfig = $previous['config'] ?? [];
        if (!is_array($oldConfig)) $oldConfig = json_decode((string)$oldConfig, true) ?: [];
        if (($previous['stato'] ?? '') !== 'terminato') {
            $config['completion_closed_at'] = $now ?? time();
        } elseif (!empty($oldConfig['completion_closed_at'])) {
            $config['completion_closed_at'] = $oldConfig['completion_closed_at'];
        }
    }
    return $config;
}

/** Used by both automatic completion and the awards administration. */
function tournament_closure_update_sql(): string {
    return "UPDATE tornei SET config = JSON_SET(IF(JSON_VALID(config), config, JSON_OBJECT()), '$.completion_closed_at', UNIX_TIMESTAMP()), stato = 'terminato' WHERE id = ? AND stato <> 'terminato'";
}
