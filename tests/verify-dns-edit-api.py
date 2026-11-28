"""DNS endpoint authorization on loopback with native bootstrap and SQLite fixtures.

No valid mutation job is submitted, and no real XUI installation is accessed.
Run with Python 3.8+, PHP CLI and its PDO SQLite driver available on PATH.
"""
import hashlib
from contextlib import closing
import http.cookiejar
import json
import os
from pathlib import Path
import re
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "src"
if not SOURCE.is_dir():
    SOURCE = ROOT / "xui-naxx" / "src"
SOURCES = ("stream-link-edit-core.php", "dns-edit-core.php", "dns-edit-api.php")
SENTINEL = "https://fixture-user:fixture-password@private-fixture.invalid/source"


def sha(data):
    return hashlib.sha256(data).hexdigest()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, newurl):
        return None


def prepare(folder):
    (folder / "sessions").mkdir()
    copies = {}
    for name in SOURCES:
        raw = (SOURCE / name).read_bytes()
        (folder / name).write_bytes(raw)
        copies[name] = sha(raw)
    with closing(sqlite3.connect(str(folder / "catalog.sqlite"))) as db:
        db.execute("CREATE TABLE streams (id INTEGER PRIMARY KEY, uuid TEXT, type INTEGER, stream_display_name TEXT, stream_source TEXT, stream_icon TEXT, updated INTEGER)")
        db.executemany("INSERT INTO streams VALUES (?,?,?,?,?,?,?)", [
            (1, "synthetic-live-1", 1, "Synthetic live", json.dumps([SENTINEL]), "/logo.png", 1),
            (2, "synthetic-vod-2", 2, "Synthetic movie", json.dumps([SENTINEL]), "/poster.png", 2),
            (3, "synthetic-episode-3", 5, "", json.dumps([SENTINEL]), "", 3),
        ])
        db.commit()
    (folder / "endpoint.php").write_text("<?php\nrequire __DIR__ . '/stream-link-edit-core.php';\nrequire __DIR__ . '/dns-edit-core.php';\nrequire __DIR__ . '/dns-edit-api.php';\n", encoding="utf-8")
    (folder / "stream_tools.php").write_text(r'''<?php
// Only the native bootstrap is synthetic. The endpoint/core copies are byte exact.
$fixtureSanitized = empty($_GET) && empty($_POST) && empty($_REQUEST) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
header('X-Fixture-Sanitized: ' . ($fixtureSanitized ? 'yes' : 'no'));
$fixtureRole = $_SERVER['HTTP_X_FIXTURE_ROLE'] ?? 'primary';
if ($fixtureRole === 'anonymous') { header('Location: /synthetic-login'); exit; }
if ($fixtureRole !== 'no-session') {
    session_save_path(__DIR__ . '/sessions');
    session_start();
    $_SESSION['fixture_authenticated'] = true;
}
$rPermissions = ['is_admin' => 1, 'is_reseller' => 0, 'group_id' => 1];
if ($fixtureRole === 'reseller') $rPermissions = ['is_admin' => 0, 'is_reseller' => 1, 'group_id' => 2];
if ($fixtureRole === 'group2') $rPermissions = ['is_admin' => 1, 'is_reseller' => 0, 'group_id' => 2];
if ($fixtureRole === 'missing-permissions') unset($rPermissions);
if ($fixtureRole === 'conflicting-permissions') $conflict = ['is_admin' => 0, 'is_reseller' => 1, 'group_id' => 2];
class Database {
    public $dbh;
    public function __construct() { $this->dbh = new PDO('sqlite:' . __DIR__ . '/catalog.sqlite'); }
}
if ($fixtureRole !== 'no-database') $rDatabase = new Database();
if ($fixtureRole !== 'no-form') {
    if ($fixtureRole === 'chunked-form') echo str_repeat(' ', 8187);
    echo '<form class="synthetic" id="dns_form"><input name="old_dns"><input name="new_dns"></form>';
} else {
    echo '<form id="other_form"></form>';
}
if ($fixtureRole === 'redirect-after-form') header('Location: /synthetic-login');
if ($fixtureRole === 'failed-native-status') http_response_code(500);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('X-Fixture-Footer-Session: ' . (session_status() === PHP_SESSION_ACTIVE ? 'active' : 'closed'));
''', encoding="utf-8")
    return copies


def rows(folder):
    with closing(sqlite3.connect(str(folder / "catalog.sqlite"))) as db:
        return db.execute("SELECT * FROM streams ORDER BY id").fetchall()


def run(folder, origin):
    jar = http.cookiejar.CookieJar()
    client = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(jar))
    cases = []

    def check(name, method="GET", body=None, expected=200, headers=None, fresh=False,
              sanitized=False, bootstrap=False):
        request_headers = {"Referer": origin + "/stream_tools", "X-Requested-With": "XMLHttpRequest", "X-Fixture-Role": "primary"}
        for key, value in (headers or {}).items():
            if value is None:
                request_headers.pop(key, None)
            else:
                request_headers[key] = value
        if isinstance(body, dict):
            body = json.dumps(body).encode("utf-8")
        if body is not None:
            request_headers.setdefault("Content-Type", "application/json")
        url = origin + "/endpoint.php?feature=dns-edit&replace_dns=1&action=delete&stream_id=1"
        request = urllib.request.Request(url, data=body, headers=request_headers, method=method)
        opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())) if fresh else client
        try:
            response = opener.open(request, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            raw = response.read(200000)
            data = json.loads(raw)
            assert response.code == expected, (name, response.code, expected, data)
            assert isinstance(data, dict) and data.get("ok") is (expected == 200), (name, data)
            assert response.headers.get_content_type() == "application/json", name
            assert response.headers.get("Cache-Control") == "no-store", name
            assert response.headers.get("X-Content-Type-Options") == "nosniff", name
            assert "Location" not in response.headers, name + ": native redirect leaked"
            assert not re.search(rb"fatal error|warning:|stack trace|<form|<input", raw, re.I), name + ": native/error output leaked"
            assert SENTINEL.encode() not in raw and b"fixture-password" not in raw and b"fixture-user" not in raw, name + ": source credentials leaked"
            if sanitized:
                assert response.headers.get("X-Fixture-Sanitized") == "yes", name + ": native request was not sanitized"
            if expected != 200:
                assert isinstance(data.get("message"), str) and data["message"], name
            if bootstrap:
                assert isinstance(data.get("limits"), dict) and data["limits"], name
                assert re.fullmatch(r"[a-f0-9]{64}", data.get("csrf", "")), name
            if expected == 405:
                assert response.headers.get("Allow") == "GET, POST", name
            result_headers = response.headers
        cases.append({"name": name, "status": expected})
        return data, result_headers

    first, headers = check("bootstrap_after_native_footer_closed", sanitized=True, bootstrap=True)
    assert headers.get("X-Fixture-Footer-Session") == "closed"
    csrf = first["csrf"]
    again, _ = check("bootstrap_same_session_csrf_persists", sanitized=True, bootstrap=True)
    assert again["csrf"] == csrf
    clean_get, _ = check("bootstrap_without_pdo_needs_no_database", headers={"X-Fixture-Role": "no-database"}, sanitized=True, bootstrap=True)
    assert clean_get["csrf"] == csrf
    chunked, _ = check("native_form_marker_across_buffer_chunks", headers={"X-Fixture-Role": "chunked-form"}, sanitized=True, bootstrap=True)
    assert chunked["csrf"] == csrf
    payload = {"csrf": csrf, "action": "synthetic-unknown", "replace_dns": 1, "old_dns": "synthetic-old", "new_dns": "synthetic-new"}
    check("post_valid_csrf_unknown_action", "POST", payload, 422, sanitized=True)
    check("origin_header_without_referer", "POST", payload, 422, headers={"Origin": origin, "Referer": None}, sanitized=True)
    check("json_media_type_with_charset", "POST", payload, 422, headers={"Content-Type": "application/json; charset=utf-8"}, sanitized=True)
    for label, value in (("wrong", "wrong"), ("wrong_type", []), ("null", None)):
        check("csrf_" + label, "POST", dict(payload, csrf=value), 403, sanitized=True)
    check("csrf_missing", "POST", {"action": "synthetic-unknown"}, 403, sanitized=True)
    check("csrf_from_another_session", "POST", payload, 403, fresh=True, sanitized=True)
    check("cross_origin", "POST", payload, 403, headers={"Origin": "https://other.invalid"})
    check("different_origin_port", "POST", payload, 403, headers={"Origin": origin + "9"})
    check("origin_embedded_credentials", "POST", payload, 403, headers={"Origin": origin.replace("://", "://fixture:secret@")})
    check("missing_xhr", "POST", payload, 403, headers={"X-Requested-With": None})
    check("missing_origin_and_referer", expected=403, headers={"Referer": None})
    check("cross_site_fetch", expected=403, headers={"Sec-Fetch-Site": "cross-site"})
    for role in ("reseller", "group2", "missing-permissions", "conflicting-permissions", "no-form", "redirect-after-form", "failed-native-status"):
        check("reject_native_" + role, expected=403, headers={"X-Fixture-Role": role}, fresh=True, sanitized=True)
    check("reject_anonymous_redirect", expected=403, headers={"X-Fixture-Role": "anonymous"}, fresh=True, sanitized=True)
    check("reject_form_without_session", expected=403, headers={"X-Fixture-Role": "no-session"}, fresh=True, sanitized=True)
    check("post_reseller_cannot_reuse_csrf", "POST", payload, 403, headers={"X-Fixture-Role": "reseller"}, sanitized=True)
    check("missing_pdo_for_post", "POST", payload, 503, headers={"X-Fixture-Role": "no-database"}, sanitized=True)
    check("unsupported_put", "PUT", b"{}", 405)
    check("unsupported_delete", "DELETE", b"{}", 405)
    check("malformed_json", "POST", b"{", 400)
    check("invalid_utf8_json", "POST", b'{"csrf":"\xff"}', 400)
    check("text_media_type", "POST", b"{}", 415, headers={"Content-Type": "text/plain"})
    check("json_prefix_is_not_json_media_type", "POST", b"{}", 415, headers={"Content-Type": "application/jsonx"})
    check("oversized_body_64kib_plus_one", "POST", b" " * 65537, 413)
    return cases


def main():
    php = shutil.which("php")
    if not php:
        raise RuntimeError("PHP CLI is required for the loopback authorization fixture")
    with tempfile.TemporaryDirectory(prefix="naxx-dns-api-") as name:
        folder = Path(name)
        hashes = prepare(folder)
        original_rows = rows(folder)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        log_path = folder / "php-server.log"
        with log_path.open("wb") as log:
            process = subprocess.Popen([php, "-S", "127.0.0.1:" + str(port), "-t", str(folder)], stdin=subprocess.DEVNULL, stdout=log, stderr=log)
            try:
                for _ in range(60):
                    if process.poll() is not None:
                        raise RuntimeError("Local PHP fixture exited before accepting requests")
                    try:
                        with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                            break
                    except OSError:
                        time.sleep(0.05)
                else:
                    raise RuntimeError("Local PHP fixture did not start")
                cases = run(folder, "http://127.0.0.1:" + str(port))
                assert rows(folder) == original_rows, "Synthetic catalog changed during authorization checks"
                assert all(sha((SOURCE / key).read_bytes()) == sha((folder / key).read_bytes()) == value for key, value in hashes.items()), "Source copies differ"
                print(json.dumps({"ok": True, "http_cases": len(cases), "fixture_catalog_unchanged": True,
                                  "source_copies_byte_exact": True, "native_bootstrap": "synthetic",
                                  "real_xui_access": False, "valid_mutation_jobs": 0, "cases": cases}, ensure_ascii=False))
            finally:
                process.terminate()
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=5)


if __name__ == "__main__":
    main()
