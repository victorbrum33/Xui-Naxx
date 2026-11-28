<?php
// Embedded after stream-link-edit-core.php and dns-edit-core.php by the build; never loads native mutation input.
ini_set('display_errors', '0');
ini_set('zlib.output_compression', '0');
set_time_limit(60);
$naxxDnsAuthResponded = false;
$naxxDnsAuthCheckingAccess = true;
$naxxDnsAuthCsrf = null;

function naxxDnsReply($status, array $payload) {
    $GLOBALS['naxxDnsAuthResponded'] = true;
    if (is_string($GLOBALS['naxxDnsAuthCsrf'] ?? null)) $payload['csrf'] = $GLOBALS['naxxDnsAuthCsrf'];
    while (ob_get_level() && ob_end_clean()) {}
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header_remove('Location');
    header_remove('Content-Length');
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    echo $json !== false ? $json : '{"ok":false,"message":"Não foi possível preparar a resposta."}';
    exit;
}

function naxxDnsOrigin($value) {
    $parts = parse_url((string) $value);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return '';
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) return '';
    return $scheme . '://' . strtolower($parts['host']) . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
}

function naxxDnsNativeAdmin(array $variables) {
    $found = false;
    $excluded = ['GLOBALS', '_GET', '_POST', '_REQUEST', '_SERVER', '_COOKIE', '_FILES', '_SESSION', '_ENV'];
    foreach ($variables as $name => $group) {
        if (in_array($name, $excluded, true) || !is_array($group) || !isset($group['is_admin'], $group['is_reseller'], $group['group_id'])) continue;
        if (!in_array($group['is_admin'], [1, '1'], true) || !in_array($group['is_reseller'], [0, '0'], true) || !in_array($group['group_id'], [1, '1'], true)) return false;
        $found = true;
    }
    return $found;
}

register_shutdown_function(function () {
    if (!empty($GLOBALS['naxxDnsAuthResponded'])) return;
    $access = !empty($GLOBALS['naxxDnsAuthCheckingAccess']);
    naxxDnsReply($access ? 403 : 503, ['ok' => false, 'message' => $access ? 'Entre com uma conta do grupo administrador principal para substituir links e DNS.' : 'Não foi possível concluir a edição. Retome a mesma prévia antes de tentar novamente.']);
});

$naxxDnsAuthMethod = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($naxxDnsAuthMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    naxxDnsReply(405, ['ok' => false, 'message' => 'Método não permitido.']);
}
$naxxDnsAuthScheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
$naxxDnsAuthExpectedOrigin = naxxDnsOrigin($naxxDnsAuthScheme . '://' . ($_SERVER['HTTP_HOST'] ?? ''));
$naxxDnsAuthRequestOrigin = naxxDnsOrigin($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? ''));
if (!$naxxDnsAuthExpectedOrigin || $naxxDnsAuthRequestOrigin !== $naxxDnsAuthExpectedOrigin || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest' || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') naxxDnsReply(403, ['ok' => false, 'message' => 'Abra as ferramentas de canais no painel.']);
$naxxDnsAuthRequest = [];
if ($naxxDnsAuthMethod === 'POST') {
    if (isset($_SERVER['CONTENT_LENGTH']) && (int) $_SERVER['CONTENT_LENGTH'] > 65536) naxxDnsReply(413, ['ok' => false, 'message' => 'A solicitação ultrapassa 64 KiB. Reduza o texto da substituição.']);
    if (!preg_match('/^application\/json(?:\s*;|\s*$)/i', $_SERVER['CONTENT_TYPE'] ?? '')) naxxDnsReply(415, ['ok' => false, 'message' => 'Envie uma solicitação JSON válida.']);
    $naxxDnsAuthInput = file_get_contents('php://input', false, null, 0, 65537);
    if ($naxxDnsAuthInput === false || strlen($naxxDnsAuthInput) > 65536) naxxDnsReply(413, ['ok' => false, 'message' => 'A solicitação ultrapassa 64 KiB. Reduza o texto da substituição.']);
    $naxxDnsAuthRequest = json_decode($naxxDnsAuthInput, true, 32);
    if (!is_array($naxxDnsAuthRequest) || json_last_error() !== JSON_ERROR_NONE) naxxDnsReply(400, ['ok' => false, 'message' => 'A solicitação está inválida.']);
    unset($naxxDnsAuthInput);
}

// Native stream_tools.php validates its own session/page permission. Nothing from the
// incoming request is forwarded to the native page, including action and stream IDs.
$naxxDnsAuthSavedGet = $_GET;
$naxxDnsAuthSavedPost = $_POST;
$naxxDnsAuthSavedRequest = $_REQUEST;
$_GET = $_POST = $_REQUEST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$naxxDnsAuthPageFound = false;
$naxxDnsAuthTail = '';
$naxxDnsAuthBufferLevel = ob_get_level();
ob_start(function ($chunk) use (&$naxxDnsAuthPageFound, &$naxxDnsAuthTail) {
    $sample = $naxxDnsAuthTail . $chunk;
    if (preg_match('/<form\b[^>]*\s+id\s*=\s*[\x22\x27]dns_form[\x22\x27]/i', $sample)) $naxxDnsAuthPageFound = true;
    $naxxDnsAuthTail = substr($sample, -2048);
    return '';
}, 8192);
$naxxDnsAuthBefore = array_fill_keys(array_keys(get_defined_vars()), true);
require __DIR__ . '/stream_tools.php';
$naxxDnsAuthNative = array_diff_key(get_defined_vars(), $naxxDnsAuthBefore);
while (ob_get_level() > $naxxDnsAuthBufferLevel && ob_end_flush()) {}
$_GET = $naxxDnsAuthSavedGet;
$_POST = $naxxDnsAuthSavedPost;
$_REQUEST = $naxxDnsAuthSavedRequest;
$_SERVER['REQUEST_METHOD'] = $naxxDnsAuthMethod;
$naxxDnsAuthRedirect = false;
foreach (headers_list() as $naxxDnsAuthHeader) if (stripos($naxxDnsAuthHeader, 'Location:') === 0) $naxxDnsAuthRedirect = true;
if (!$naxxDnsAuthPageFound || $naxxDnsAuthRedirect || http_response_code() >= 300 || !naxxDnsNativeAdmin($naxxDnsAuthNative) || session_id() === '') naxxDnsReply(403, ['ok' => false, 'message' => 'Entre com uma conta do grupo administrador principal para substituir links e DNS.']);
// Native pages close their session in the footer. Reopen only the existing authenticated
// session after the native page and principal-group checks have succeeded.
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
if (session_status() !== PHP_SESSION_ACTIVE || session_id() === '') naxxDnsReply(403, ['ok' => false, 'message' => 'Entre com uma conta do grupo administrador principal para substituir links e DNS.']);
$naxxDnsAuthCheckingAccess = false;
if (!isset($_SESSION['naxx_dns_edit_csrf']) || !is_string($_SESSION['naxx_dns_edit_csrf']) || !preg_match('/^[a-f0-9]{64}$/D', $_SESSION['naxx_dns_edit_csrf'])) $_SESSION['naxx_dns_edit_csrf'] = bin2hex(random_bytes(32));
$naxxDnsAuthCsrf = $_SESSION['naxx_dns_edit_csrf'];
$naxxDnsAuthConfig = ['dir' => '/home/xui/tmp/naxx-dns-edits', 'scope' => hash('sha256', session_id()), 'secret' => $naxxDnsAuthCsrf];
if ($naxxDnsAuthMethod === 'POST' && (!is_string($naxxDnsAuthRequest['csrf'] ?? null) || !hash_equals($naxxDnsAuthCsrf, $naxxDnsAuthRequest['csrf']))) naxxDnsReply(403, ['ok' => false, 'message' => 'A sessão expirou. Reabra a troca de DNS.']);
session_write_close();
if ($naxxDnsAuthMethod === 'GET') naxxDnsReply(200, ['ok' => true, 'limits' => naxxDnsLimits()]);

$naxxDnsAuthPdo = null;
foreach ($naxxDnsAuthNative as $naxxDnsAuthValue) {
    if (is_object($naxxDnsAuthValue) && get_class($naxxDnsAuthValue) === 'Database' && ($naxxDnsAuthValue->dbh ?? null) instanceof PDO) { $naxxDnsAuthPdo = $naxxDnsAuthValue->dbh; break; }
}
if (!$naxxDnsAuthPdo) naxxDnsReply(503, ['ok' => false, 'message' => 'Não foi possível acessar o banco do painel.']);
try {
    $naxxDnsAuthPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $naxxDnsAuthAction = $naxxDnsAuthRequest['action'] ?? '';
    if ($naxxDnsAuthAction === 'start') naxxDnsReply(200, naxxDnsStart($naxxDnsAuthPdo, $naxxDnsAuthRequest['operation'] ?? [], $naxxDnsAuthConfig));
    if ($naxxDnsAuthAction === 'scan') naxxDnsReply(200, naxxDnsScan($naxxDnsAuthPdo, $naxxDnsAuthRequest['token'] ?? null, $naxxDnsAuthRequest['cursor'] ?? null, $naxxDnsAuthConfig));
    if ($naxxDnsAuthAction === 'apply') naxxDnsReply(200, naxxDnsApply($naxxDnsAuthPdo, $naxxDnsAuthRequest['token'] ?? null, $naxxDnsAuthRequest['cursor'] ?? null, $naxxDnsAuthConfig));
    if ($naxxDnsAuthAction === 'status') naxxDnsReply(200, naxxDnsStatus($naxxDnsAuthRequest['token'] ?? null, $naxxDnsAuthConfig));
    if ($naxxDnsAuthAction === 'discard') naxxDnsReply(200, naxxDnsDiscard($naxxDnsAuthRequest['token'] ?? null, $naxxDnsAuthConfig));
    naxxLinkFail(422, 'Escolha uma operação válida.');
} catch (Throwable $naxxDnsAuthError) {
    if ($naxxDnsAuthPdo->inTransaction()) $naxxDnsAuthPdo->rollBack();
    $naxxDnsAuthStatus = $naxxDnsAuthError instanceof RuntimeException ? $naxxDnsAuthError->getCode() : 0;
    $naxxDnsAuthSafe = in_array($naxxDnsAuthStatus, [403,409,410,413,422,503], true) ? json_decode($naxxDnsAuthError->getMessage(), true) : null;
    if (!is_array($naxxDnsAuthSafe) || !is_string($naxxDnsAuthSafe['message'] ?? null)) { $naxxDnsAuthStatus = 503; $naxxDnsAuthSafe = ['message' => 'Não foi possível concluir a substituição. Retome a mesma prévia antes de tentar novamente.']; }
    naxxDnsReply($naxxDnsAuthStatus, ['ok' => false] + $naxxDnsAuthSafe);
}
