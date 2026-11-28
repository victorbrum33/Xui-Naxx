<?php
// Global literal source replacement. Loaded after stream-link-edit-core.php; no native mutations.
function naxxDnsLimits() {
    return ['scan_batch' => 1000, 'apply_batch' => 250, 'expires_seconds' => 1800, 'plan_bytes' => 134217728, 'preview_rows' => 25, 'input_bytes' => 4096];
}

function naxxDnsOperation($operation) {
    if (!is_array($operation) || !naxxLinkText($operation['find'] ?? null, true) || !naxxLinkText($operation['replace'] ?? null) || strlen($operation['find']) > 4096 || strlen($operation['replace']) > 4096) naxxLinkFail(422, 'Preencha o texto antigo e o novo texto, com até 4.096 bytes cada.');
    if ($operation['find'] === $operation['replace']) naxxLinkFail(422, 'O texto antigo e o novo texto precisam ser diferentes.');
    return ['find' => $operation['find'], 'replace' => $operation['replace']];
}

function naxxDnsCursor($cursor) {
    if ((!is_int($cursor) && !is_string($cursor)) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $cursor) || (float) $cursor > 4294967295) naxxLinkFail(422, 'O andamento da troca está inválido.');
    return (int) $cursor;
}

function naxxDnsSummary() {
    return ['scanned' => 0, 'matched' => 0, 'links_changed' => 0, 'unchanged' => 0, 'invalid' => 0, 'applied' => 0, 'applied_links' => 0];
}

function naxxDnsChange($raw, array $operation) {
    $sources = naxxLinkSources($raw);
    if ($sources === null) return ['status' => 'invalid'];
    $next = $sources;
    $count = 0;
    foreach ($sources as $index => $source) {
        $value = str_replace($operation['find'], $operation['replace'], $source);
        if ($value === $source) continue;
        $value = naxxLinkUrl($value);
        if ($value === null) return ['status' => 'invalid'];
        if ($value !== $source) { $next[$index] = $value; ++$count; }
    }
    if (!$count) return ['status' => 'unchanged'];
    return ['status' => 'changed', 'source' => naxxLinkJson($next), 'count' => $count, 'old_sources' => $sources, 'new_sources' => $next];
}

function naxxDnsMask($source) {
    $parts = parse_url($source);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return '[endereço oculto]';
    $host = strlen($parts['host']) <= 128 ? $parts['host'] : '[host longo]';
    return strtolower($parts['scheme']) . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/…';
}

function naxxDnsSample(array $row, array $change) {
    $name = $row['stream_display_name'] ?? '';
    if (!is_string($name) || preg_match('//u', $name) !== 1) $name = '';
    preg_match('/^.{0,120}/us', $name, $match);
    return ['id' => (string) $row['id'], 'type' => (int) $row['type'], 'name' => $match[0] ?? '',
        'old_sources' => array_map('naxxDnsMask', array_slice($change['old_sources'], 0, 3)),
        'new_sources' => array_map('naxxDnsMask', array_slice($change['new_sources'], 0, 3)),
        'source_count' => count($change['old_sources'])];
}

function naxxDnsResponse($token, array $meta) {
    $scanCursor = in_array($meta['phase'], ['scan', 'ready'], true);
    $cursor = $scanCursor ? (string) $meta['scan_cursor'] : $meta['apply_cursor'];
    return ['ok' => true, 'token' => $token, 'phase' => $meta['phase'], 'cursor' => $cursor, 'next_cursor' => $cursor,
        'max_id' => (string) $meta['max_id'], 'expires_at' => $meta['expires'], 'summary' => $meta['summary'],
        'samples' => $meta['samples'], 'samples_truncated' => $meta['summary']['matched'] > count($meta['samples']),
        'scan_done' => $meta['phase'] !== 'scan', 'done' => $meta['phase'] === 'completed',
        'cache_pending' => $meta['summary']['applied'] > 0];
}

function naxxDnsStart($db, $operation, array $config, $table = 'streams') {
    $operation = naxxDnsOperation($operation);
    $tableSql = naxxLinkTable($table);
    $query = $db->prepare('SELECT MAX(id) AS max_id FROM ' . $tableSql);
    $query->execute([]);
    try { $maximum = $query->fetch(PDO::FETCH_ASSOC); }
    finally { $query->closeCursor(); }
    $maxId = naxxDnsCursor($maximum['max_id'] ?? 0);
    $dir = naxxLinkStorage($config);
    naxxLinkGc($dir);
    $token = bin2hex(random_bytes(32));
    $base = $dir . DIRECTORY_SEPARATOR . $token;
    $plan = null; $lock = null; $complete = false;
    try {
        $plan = fopen($base . '.plan', 'x+b');
        if ($plan === false) naxxLinkFail(503, 'Não foi possível iniciar a análise privada.');
        chmod($base . '.plan', 0600); naxxLinkCheckPath($base . '.plan', false);
        if (!fflush($plan)) naxxLinkFail(503, 'Não foi possível iniciar a análise privada.');
        fclose($plan); $plan = null;
        $lock = fopen($base . '.lock', 'x+b');
        if ($lock === false) naxxLinkFail(503, 'Não foi possível iniciar a análise privada.');
        chmod($base . '.lock', 0600); naxxLinkCheckPath($base . '.lock', false);
        if (!flock($lock, LOCK_EX)) naxxLinkFail(503, 'Não foi possível iniciar a análise privada.');
        $created = time();
        $meta = ['version' => 1, 'kind' => 'dns-edit', 'scope' => $config['scope'], 'table' => $table,
            'created' => $created, 'expires' => $created + 1800, 'phase' => $maxId ? 'scan' : 'completed',
            'max_id' => $maxId, 'scan_cursor' => 0, 'apply_cursor' => 0, 'apply_offset' => 0, 'bytes' => 0,
            'operation' => $operation, 'summary' => naxxDnsSummary(), 'samples' => [],
            'scan_previous_cursor' => null, 'scan_last_response' => null,
            'apply_previous_cursor' => null, 'apply_last_response' => null];
        naxxLinkSaveMeta($lock, $meta, $token, $config);
        $complete = true;
        return naxxDnsResponse($token, $meta);
    } finally {
        if (is_resource($plan)) fclose($plan);
        if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
        if (!$complete) foreach (['.plan', '.meta', '.lock'] as $suffix) if (is_file($base . $suffix) && !is_link($base . $suffix)) unlink($base . $suffix);
    }
}

function naxxDnsOpen($token, array $config, $allowDiscarded = false) {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) naxxLinkFail(422, 'A identificação da análise está inválida.');
    $dir = naxxLinkStorage($config);
    $base = $dir . DIRECTORY_SEPARATOR . $token;
    if (!file_exists($base . '.meta')) naxxLinkFail(410, 'A análise expirou ou foi descartada. Inicie uma nova análise.');
    naxxLinkCheckPath($base . '.meta', false); naxxLinkCheckPath($base . '.lock', false);
    $lock = fopen($base . '.lock', 'r+b');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        if (is_resource($lock)) fclose($lock);
        naxxLinkFail(503, 'Não foi possível abrir o andamento. Tente novamente.');
    }
    try {
        naxxLinkCheckPath($base . '.meta', false);
        $raw = file_get_contents($base . '.meta', false, null, 0, 262145);
        if ($raw === false || strlen($raw) > 262144) naxxLinkFail(409, 'O andamento está inválido. Inicie uma nova análise.');
        $meta = naxxLinkVerified($raw, $token, $config['secret']);
        if (($meta['version'] ?? null) !== 1 || ($meta['kind'] ?? null) !== 'dns-edit' || ($meta['scope'] ?? null) !== $config['scope']) naxxLinkFail(403, 'Esta análise pertence a outra sessão.');
        foreach (['created', 'expires', 'max_id', 'scan_cursor', 'apply_cursor', 'apply_offset', 'bytes'] as $field) if (!isset($meta[$field]) || !is_int($meta[$field]) || $meta[$field] < 0) naxxLinkFail(409, 'O andamento está inválido. Inicie uma nova análise.');
        if ($meta['expires'] <= time()) naxxLinkFail(410, 'A análise expirou. Inicie uma nova análise.');
        if ($meta['expires'] - $meta['created'] !== 1800 || $meta['created'] > time() + 30 || $meta['max_id'] > 4294967295 || $meta['scan_cursor'] > $meta['max_id'] || $meta['bytes'] > 134217728 || $meta['apply_offset'] > $meta['bytes'] || !in_array($meta['phase'] ?? '', ['scan', 'ready', 'apply', 'completed', 'discarded'], true)) naxxLinkFail(409, 'O andamento está inválido. Inicie uma nova análise.');
        if (!is_array($meta['summary'] ?? null) || !is_array($meta['samples'] ?? null) || count($meta['samples']) > 25 || !is_string($meta['table'] ?? null)) naxxLinkFail(409, 'O andamento está inválido. Inicie uma nova análise.');
        foreach (array_keys(naxxDnsSummary()) as $field) if (!isset($meta['summary'][$field]) || !is_int($meta['summary'][$field]) || $meta['summary'][$field] < 0) naxxLinkFail(409, 'O andamento está inválido. Inicie uma nova análise.');
        if ($meta['apply_cursor'] > $meta['summary']['matched'] || $meta['summary']['applied'] !== $meta['apply_cursor'] || $meta['summary']['scanned'] !== $meta['summary']['matched'] + $meta['summary']['unchanged'] + $meta['summary']['invalid']) naxxLinkFail(409, 'O andamento está inválido. Inicie uma nova análise.');
        naxxDnsOperation($meta['operation'] ?? null); naxxLinkTable($meta['table']);
        if ($meta['phase'] === 'discarded' && !$allowDiscarded) naxxLinkFail(410, 'A análise foi descartada. Inicie uma nova análise.');
        return [$lock, $meta, $base];
    } catch (Throwable $error) { flock($lock, LOCK_UN); fclose($lock); throw $error; }
}

function naxxDnsScan($db, $token, $cursor, array $config, $table = 'streams') {
    $cursor = naxxDnsCursor($cursor);
    list($lock, $meta, $base) = naxxDnsOpen($token, $config);
    $plan = null; $query = null;
    try {
        if ($table !== $meta['table']) naxxLinkFail(409, 'O destino da análise mudou. Inicie uma nova análise.');
        if (in_array($meta['phase'], ['apply', 'completed'], true)) return naxxDnsResponse($token, $meta);
        if ($meta['scan_previous_cursor'] === $cursor && is_array($meta['scan_last_response'])) return $meta['scan_last_response'];
        if ($cursor !== $meta['scan_cursor']) naxxLinkFail(409, 'O andamento mudou. Retome pelo último lote confirmado.');
        if ($meta['phase'] !== 'scan') return naxxDnsResponse($token, $meta);
        naxxLinkCheckPath($base . '.plan', false);
        clearstatcache(true, $base . '.plan');
        if (filesize($base . '.plan') < $meta['bytes']) naxxLinkFail(409, 'A análise está incompleta. Inicie uma nova análise.');
        $plan = fopen($base . '.plan', 'r+b');
        if ($plan === false || !ftruncate($plan, $meta['bytes']) || fseek($plan, $meta['bytes']) !== 0) naxxLinkFail(503, 'Não foi possível retomar a análise. Tente novamente.');
        $query = $db->prepare('SELECT id, type, uuid, stream_display_name, stream_source FROM ' . naxxLinkTable($table) . ' WHERE id > ? AND id <= ? ORDER BY id LIMIT 1000');
        $query->execute([$cursor, $meta['max_id']]);
        $seen = 0; $last = $cursor;
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $id = naxxDnsCursor($row['id']);
            if ($id <= $last || $id > $meta['max_id'] || ++$seen > 1000) naxxLinkFail(409, 'O catálogo mudou de forma inesperada. Inicie uma nova análise.');
            $last = $id; ++$meta['summary']['scanned'];
            $change = naxxDnsChange($row['stream_source'], $meta['operation']);
            if (!isset($row['type']) || (!is_string($row['uuid']) && $row['uuid'] !== null) || (is_string($row['uuid']) && (strlen($row['uuid']) > 512 || preg_match('//u', $row['uuid']) !== 1))) $change = ['status' => 'invalid'];
            if ($change['status'] !== 'changed') { ++$meta['summary'][$change['status']]; continue; }
            $entry = ['id' => (string) $id, 'type' => (int) $row['type'], 'uuid' => $row['uuid'],
                'old_source_hash' => hash('sha256', $row['stream_source']), 'new_source_hash' => hash('sha256', $change['source']), 'count' => $change['count']];
            // Bind each record to its position: replay recovery cannot accept copied/reordered signed lines.
            $line = naxxLinkSigned($entry, $token . ':entry:' . $meta['summary']['matched'], $config['secret']) . "\n";
            $meta['bytes'] += strlen($line);
            if ($meta['bytes'] > 134217728) naxxLinkFail(413, 'A análise ultrapassa 128 MiB. Divida a troca em textos antigos mais específicos. Nenhum link foi alterado.');
            naxxLinkWrite($plan, $line);
            ++$meta['summary']['matched']; $meta['summary']['links_changed'] += $change['count'];
            if (count($meta['samples']) < 25) $meta['samples'][] = naxxDnsSample($row, $change);
        }
        $query->closeCursor(); $query = null;
        if (!fflush($plan) || (function_exists('fsync') && !fsync($plan))) naxxLinkFail(503, 'Não foi possível salvar a análise. Retome o mesmo lote.');
        fclose($plan); $plan = null;
        $finished = $seen < 1000 || $last === $meta['max_id'];
        $meta['scan_cursor'] = $finished ? $meta['max_id'] : $last;
        if ($finished) $meta['phase'] = $meta['summary']['matched'] ? 'ready' : 'completed';
        $response = naxxDnsResponse($token, $meta);
        $meta['scan_previous_cursor'] = $cursor; $meta['scan_last_response'] = $response;
        naxxLinkSaveMeta($lock, $meta, $token, $config);
        return $response;
    } finally {
        if ($query !== null) $query->closeCursor();
        if (is_resource($plan)) fclose($plan);
        flock($lock, LOCK_UN); fclose($lock);
    }
}

function naxxDnsEntry(array $entry) {
    if (!is_string($entry['id'] ?? null) || !preg_match('/^[1-9][0-9]{0,9}$/D', $entry['id']) || (float) $entry['id'] > 4294967295 || !is_int($entry['type'] ?? null) || !is_int($entry['count'] ?? null) || $entry['count'] < 1) return false;
    if (!array_key_exists('uuid', $entry) || (!is_string($entry['uuid']) && $entry['uuid'] !== null)) return false;
    foreach (['old_source_hash', 'new_source_hash'] as $field) if (!is_string($entry[$field] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $entry[$field])) return false;
    return $entry['old_source_hash'] !== $entry['new_source_hash'];
}

function naxxDnsApply($db, $token, $cursor, array $config, $table = 'streams') {
    if (!is_int($cursor) || $cursor < 0 || $cursor > 4294967295) naxxLinkFail(422, 'O andamento da aplicação está inválido.');
    list($lock, $meta, $base) = naxxDnsOpen($token, $config);
    $plan = null; $committed = false; $count = 0;
    try {
        if ($table !== $meta['table']) naxxLinkFail(409, 'O destino da análise mudou. Inicie uma nova análise.');
        if ($meta['apply_previous_cursor'] === $cursor && is_array($meta['apply_last_response'])) return $meta['apply_last_response'];
        if ($cursor !== $meta['apply_cursor']) naxxLinkFail(409, 'O andamento mudou. Retome pelo último lote confirmado.', ['applied' => $meta['apply_cursor']]);
        if ($meta['phase'] === 'scan') naxxLinkFail(409, 'Conclua a análise antes de aplicar a troca.');
        if ($meta['phase'] === 'completed') return naxxDnsResponse($token, $meta);
        naxxLinkCheckPath($base . '.plan', false);
        clearstatcache(true, $base . '.plan');
        if (filesize($base . '.plan') !== $meta['bytes']) naxxLinkFail(409, 'A análise está inválida. Inicie uma nova análise.');
        $plan = fopen($base . '.plan', 'rb');
        if ($plan === false || fseek($plan, $meta['apply_offset']) !== 0) naxxLinkFail(409, 'Não foi possível ler a análise. Inicie uma nova análise.');
        $count = min(250, $meta['summary']['matched'] - $cursor);
        $batch = []; $links = 0;
        for ($index = 0; $index < $count; ++$index) {
            $line = fgets($plan, 4097);
            if ($line === false || substr($line, -1) !== "\n") naxxLinkFail(409, 'A análise está incompleta. Inicie uma nova análise.');
            $entry = naxxLinkVerified($line, $token . ':entry:' . ($cursor + $index), $config['secret']);
            if (!naxxDnsEntry($entry) || isset($batch[$entry['id']])) naxxLinkFail(409, 'A análise está inválida. Inicie uma nova análise.');
            $batch[$entry['id']] = $entry; $links += $entry['count'];
        }
        $offset = ftell($plan);
        if ($offset === false || ($cursor + $count === $meta['summary']['matched'] && $offset !== $meta['bytes'])) naxxLinkFail(409, 'A análise está inválida. Inicie uma nova análise.');
        fclose($plan); $plan = null;
        if (!$count) naxxLinkFail(409, 'O andamento está inválido. Inicie uma nova análise.');
        $db->beginTransaction();
        try {
            $sqlite = $db instanceof PDO && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $query = $db->prepare('SELECT id, type, uuid, stream_source FROM ' . naxxLinkTable($table) . ' WHERE id IN (' . implode(',', array_fill(0, count($batch), '?')) . ') ORDER BY id' . ($sqlite ? '' : ' FOR UPDATE'));
            $query->execute(array_keys($batch));
            $rows = [];
            try { while ($row = $query->fetch(PDO::FETCH_ASSOC)) $rows[(string) $row['id']] = $row; }
            finally { $query->closeCursor(); }
            foreach ($batch as $id => $entry) {
                $row = $rows[$id] ?? null;
                if (!$row || (int) $row['type'] !== $entry['type'] || $row['uuid'] !== $entry['uuid'] || !is_string($row['stream_source'])) naxxLinkFail(409, 'Um conteúdo foi removido ou alterado após a análise. O lote atual foi cancelado; inicie uma nova análise.', ['applied' => $cursor]);
                $hash = hash('sha256', $row['stream_source']);
                if (hash_equals($entry['new_source_hash'], $hash)) continue;
                if (!hash_equals($entry['old_source_hash'], $hash)) naxxLinkFail(409, 'As fontes mudaram após a análise. O lote atual foi cancelado; inicie uma nova análise.', ['applied' => $cursor]);
                $change = naxxDnsChange($row['stream_source'], $meta['operation']);
                if ($change['status'] !== 'changed' || $change['count'] !== $entry['count'] || !hash_equals($entry['new_source_hash'], hash('sha256', $change['source']))) naxxLinkFail(409, 'A análise não corresponde às fontes atuais. Inicie uma nova análise.', ['applied' => $cursor]);
                $rows[$id]['new_source'] = $change['source'];
            }
            foreach ($batch as $id => $entry) {
                if (!isset($rows[$id]['new_source'])) continue;
                $query = $db->prepare('UPDATE ' . naxxLinkTable($table) . ' SET stream_source = ?, updated = CURRENT_TIMESTAMP WHERE id = ? AND type = ?');
                $query->execute([$rows[$id]['new_source'], (string) $id, $entry['type']]);
                if ($query->rowCount() !== 1) naxxLinkFail(409, 'Um conteúdo mudou durante a aplicação. O lote atual foi cancelado.', ['applied' => $cursor]);
            }
            $db->commit(); $committed = true;
        } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
        $meta['apply_cursor'] = $cursor + $count; $meta['apply_offset'] = $offset;
        $meta['summary']['applied'] = $meta['apply_cursor']; $meta['summary']['applied_links'] += $links;
        $meta['phase'] = $meta['apply_cursor'] === $meta['summary']['matched'] ? 'completed' : 'apply';
        $response = naxxDnsResponse($token, $meta);
        $meta['apply_previous_cursor'] = $cursor; $meta['apply_last_response'] = $response;
        naxxLinkSaveMeta($lock, $meta, $token, $config);
        return $response;
    } catch (Throwable $error) {
        if ($committed) naxxLinkFail(503, 'O lote foi salvo, mas o andamento não pôde ser confirmado. Retome o mesmo lote sem iniciar outra troca.', ['applied' => $cursor + $count]);
        throw $error;
    } finally {
        if (is_resource($plan)) fclose($plan);
        flock($lock, LOCK_UN); fclose($lock);
    }
}

function naxxDnsStatus($token, array $config) {
    list($lock, $meta) = naxxDnsOpen($token, $config);
    try { return naxxDnsResponse($token, $meta); }
    finally { flock($lock, LOCK_UN); fclose($lock); }
}

function naxxDnsDiscard($token, array $config) {
    list($lock, $meta, $base) = naxxDnsOpen($token, $config, true);
    try {
        $meta['phase'] = 'discarded';
        naxxLinkSaveMeta($lock, $meta, $token, $config);
        if (file_exists($base . '.plan')) {
            naxxLinkCheckPath($base . '.plan', false);
            if (!unlink($base . '.plan')) naxxLinkFail(503, 'Não foi possível descartar a análise. Tente novamente.');
        }
        // Keep the stable lock and signed tombstone until bounded GC; concurrent waiters cannot revive the job.
        return ['ok' => true];
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
