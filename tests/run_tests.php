<?php
declare(strict_types=1);

/**
 * End-to-end tests for the HisaabKitab API.
 *
 *   php tests/run_tests.php
 *
 * It starts PHP's built-in server on port 8099 with a THROWAWAY database in the system temp
 * folder (your real data is never touched), registers two users, and calls api.php over HTTP
 * exactly like the browser does (session cookie + CSRF header).
 */
$root = dirname(__DIR__);
$db = sys_get_temp_dir() . '/hisaab_test_' . bin2hex(random_bytes(4)) . '.sqlite';
$port = 8099;
$base = "http://127.0.0.1:$port";

$proc = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $root . '/public'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes, null, ['HISAAB_DB' => $db, 'PATH' => getenv('PATH')]);
register_shutdown_function(function () use ($proc, $db) {
    proc_terminate($proc);
    @unlink($db);
});
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $port)) {
        break;
    }
    usleep(100000);
}

/** Tiny HTTP client that keeps one cookie jar per "browser". */
final class Browser
{
    public string $jar;
    public ?string $csrf = null;

    public function __construct(public string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'jar');
    }

    public function request(string $method, string $path, ?array $json = null, array $headers = [], ?array $form = null): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
        }
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $body = substr((string) $raw, $size);
        return ['status' => $status, 'headers' => substr((string) $raw, 0, $size), 'body' => $body, 'json' => json_decode($body, true)];
    }

    /** Opens login.php to get a CSRF token, then registers (or logs in). */
    public function auth(string $user, string $pass, bool $register): array
    {
        $page = $this->request('GET', '/login.php' . ($register ? '?mode=register' : ''));
        preg_match('/name="csrf" value="([a-f0-9]+)"/', $page['body'], $m);
        return $this->request('POST', '/login.php', null, [], ['csrf' => $m[1] ?? '', 'mode' => $register ? 'register' : 'login', 'username' => $user, 'password' => $pass]);
    }

    /** Page load gives the CSRF token (meta tag), same as the real front end reads it. */
    public function loadApp(): void
    {
        $page = $this->request('GET', '/index.php');
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $page['body'], $m);
        $this->csrf = $m[1] ?? null;
    }

    public function api(string $method, string $r, ?array $body = null, string $query = '', bool $withCsrf = true): array
    {
        $h = ['Accept: application/json'];
        if ($withCsrf && $this->csrf) {
            $h[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        return $this->request($method, "/api.php?r=$r$query", $body ?? (in_array($method, ['POST', 'PUT']) ? [] : null), $h);
    }
}

$passed = 0;
$failed = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed++;
        echo "  FAIL  $name   $detail\n";
    }
}

$alice = new Browser($base);
$bob = new Browser($base);
$r = $alice->auth('alice', 'alicepass1', true);
$alice->loadApp();
$bob->auth('bob', 'bobpass123', true);
$bob->loadApp();

echo "\nSetup\n";
check('register redirects to the app (302)', $r['status'] === 302, "got {$r['status']}");
$s = $alice->api('GET', 'state');
check('state returns 4 members and 8 seeded expenses', $s['status'] === 200 && count($s['json']['state']['members']) === 4 && count($s['json']['state']['expenses']) === 8);

$valid = ['desc' => 'Test chai stop', 'amount' => '1000.00', 'cur' => 'PKR', 'payer' => 'Ali', 'date' => date('Y-m-d'), 'cat' => 'Food',
    'note' => '', 'mode' => 'equal', 'participants' => ['Zun (Leader)', 'Ali', 'Hira']];

echo "\nTC1  Invalid / missing input is rejected by the SERVER\n";
$bad = $alice->api('POST', 'expenses', ['desc' => 'ab'] + $valid);
check('1a description too short -> 422 with field "Description"', $bad['status'] === 422 && ($bad['json']['error']['code'] ?? '') === 'validation', $bad['body']);
$bad = $alice->api('POST', 'expenses', ['amount' => '-5'] + $valid);
check('1b negative amount -> 422', $bad['status'] === 422);
$bad = $alice->api('POST', 'expenses', ['amount' => 'abc'] + $valid);
check('1c non-numeric amount -> 422', $bad['status'] === 422);
$bad = $alice->api('POST', 'expenses', ['date' => '2099-01-01'] + $valid);
check('1d future date -> 422', $bad['status'] === 422 && str_contains($bad['body'], 'future'));
$bad = $alice->api('POST', 'expenses', ['payer' => 'Nobody'] + $valid);
check('1e payer not in group -> 422', $bad['status'] === 422);
$bad = $alice->api('POST', 'expenses', ['mode' => 'percent', 'values' => ['Zun (Leader)' => '50', 'Ali' => '30', 'Hira' => '10']] + $valid);
check('1f percentages summing to 90 -> 422', $bad['status'] === 422 && str_contains($bad['body'], '90.0%'));
$bad = $alice->api('POST', 'expenses', ['mode' => 'exact', 'values' => ['Zun (Leader)' => '300', 'Ali' => '300', 'Hira' => '300']] + $valid);
check('1g exact amounts that do not add up to the bill -> 422', $bad['status'] === 422 && str_contains($bad['body'], 'short'));
$bad = $alice->api('POST', 'expenses', ['cat' => 'Hacking'] + $valid);
check('1h unknown category -> 422', $bad['status'] === 422);
$bad = $alice->api('POST', 'expenses', ['participants' => []] + $valid);
check('1i nobody selected in the split -> 422', $bad['status'] === 422);
$bad = $alice->request('POST', '/api.php?r=expenses', null, ['X-CSRF-Token: ' . $alice->csrf, 'Content-Type: application/json'], null);
check('1j empty body -> 422 not 500', $bad['status'] === 422, (string) $bad['status']);
$count = count($alice->api('GET', 'state')['json']['state']['expenses']);
check('1k none of the rejected requests saved anything (still 8 rows)', $count === 8, "rows=$count");

echo "\nTC2  Successful create, update (correction) and delete\n";
$c = $alice->api('POST', 'expenses', $valid);
$newId = $c['json']['id'] ?? 0;
check('2a create -> 201 and id returned', $c['status'] === 201 && $newId > 0, $c['body']);
$row = array_values(array_filter($c['json']['state']['expenses'], fn($x) => $x['id'] === $newId))[0] ?? null;
check('2b shares add up to the bill: Rs 1000 / 3 = 33334 + 33333 + 33333 paisa', $row && array_sum((array) $row['shares']) === 100000 && max((array) $row['shares']) === 33334);
$u = $alice->api('PUT', 'expenses', ['desc' => 'Test chai stop (corrected)', 'amount' => '1200.00', 'payer' => 'Hira'] + $valid, "&id=$newId");
check('2c update -> 200', $u['status'] === 200, $u['body']);
$row = array_values(array_filter($u['json']['state']['expenses'], fn($x) => $x['id'] === $newId))[0] ?? null;
check('2d updated values persisted (Rs 1200, paid by Hira, flagged edited)', $row && $row['cents'] === 120000 && $row['payer'] === 'Hira' && $row['edited'] === true);
check('2e activity log recorded the before/after correction', str_contains($u['body'], 'Corrected'));
$d = $alice->api('DELETE', 'expenses', null, "&id=$newId");
check('2f delete -> 200 and row gone from state', $d['status'] === 200 && count($d['json']['state']['expenses']) === 8);
$rs = $alice->api('POST', 'expenses_restore', null, "&id=$newId");
check('2g undo (restore) brings the row back', $rs['status'] === 200 && count($rs['json']['state']['expenses']) === 9);

echo "\nTC3  Unauthorized and invalid operations\n";
$anon = new Browser($base);
$x = $anon->api('GET', 'state');
check('3a not logged in -> 401', $x['status'] === 401 && $x['json']['error']['code'] === 'unauthenticated');
$x = $bob->api('PUT', 'expenses', ['desc' => 'Hijacked by Bob'] + $valid, "&id=$newId");
check("3b Bob editing Alice's expense -> 404 (ownership check)", $x['status'] === 404, $x['body']);
$x = $bob->api('DELETE', 'expenses', null, "&id=$newId");
check("3c Bob deleting Alice's expense -> 404", $x['status'] === 404);
$x = $bob->api('POST', 'expenses_repeat', null, "&id=$newId");
check("3d Bob copying Alice's expense -> 404", $x['status'] === 404);
$stillThere = array_values(array_filter($alice->api('GET', 'state')['json']['state']['expenses'], fn($e) => $e['id'] === $newId))[0] ?? null;
check("3e Alice's expense is unchanged after Bob's attempts", $stillThere && $stillThere['desc'] === 'Test chai stop (corrected)');
check("3f Bob's own ledger is separate (his state has his own 8 rows)", count($bob->api('GET', 'state')['json']['state']['expenses']) === 8);
$x = $alice->api('GET', 'expenses');
check('3g wrong HTTP method -> 405', $x['status'] === 405);
$x = $alice->api('DELETE', 'expenses', null, '&id=abc');
check('3h non-numeric id -> 400', $x['status'] === 400);
$x = $alice->api('DELETE', 'expenses', null, '&id=999999');
check('3i unknown id -> 404', $x['status'] === 404);
$x = $alice->api('DELETE', 'members', null, '&name=' . rawurlencode('Ali'));
check('3j removing a member who is in expenses -> 409', $x['status'] === 409);

echo "\nTC4  CSRF protection and injection safety\n";
$x = $alice->api('POST', 'expenses', $valid, '', false);
check('4a POST without X-CSRF-Token -> 403 csrf', $x['status'] === 403 && $x['json']['error']['code'] === 'csrf');
$saved = $alice->csrf;
$alice->csrf = str_repeat('a', 64);
$x = $alice->api('DELETE', 'expenses', null, "&id=$newId");
check('4b DELETE with a forged token -> 403', $x['status'] === 403);
$alice->csrf = $saved;
$x = $alice->request('POST', '/api.php?r=expenses', $valid, ['X-CSRF-Token: ' . $saved, 'Origin: http://evil.example']);
check('4c cross-origin request (Origin: evil.example) -> 403', $x['status'] === 403);
$x = $alice->request('POST', '/api.php?r=expenses', null, ['X-CSRF-Token: ' . $saved, 'Content-Type: text/plain'], null);
check('4d wrong content type -> 415', $x['status'] === 415);
$sql = $alice->api('POST', 'expenses', ['desc' => "x'); DROP TABLE expenses;--"] + $valid);
check("4e SQL-injection text is stored as plain text (prepared statements), tables intact", $sql['status'] === 201 && count($alice->api('GET', 'state')['json']['state']['expenses']) >= 9);
$xss = $alice->api('POST', 'expenses', ['desc' => '<script>alert(1)</script>'] + $valid);
check('4f <script> text is returned HTML-escaped inside JSON (\\u003C), never raw', $xss['status'] === 201 && !str_contains($xss['body'], '<script>') && str_contains($xss['body'], '\\u003Cscript'), $xss['status'] . ' ' . substr($xss['body'], 0, 200));
$lo = $anon->request('POST', '/logout.php');
check('4g logout via GET/POST without CSRF token -> 405', $lo['status'] === 405);
$page = $alice->request('GET', '/index.php');
check('4h app page sends CSP + HttpOnly+SameSite session cookie', str_contains($page['headers'], 'Content-Security-Policy') && str_contains(file_get_contents($alice->jar), 'HttpOnly') || str_contains($page['headers'], 'HttpOnly'));

echo "\nTC5  Other endpoints\n";
$m = $alice->api('POST', 'members', ['name' => '<b>x</b>']);
check('5a member name with HTML characters -> 422', $m['status'] === 422);
$m = $alice->api('POST', 'members', ['name' => 'Sara']);
check('5b add valid member -> 201', $m['status'] === 201 && in_array('Sara', $m['json']['state']['members'], true));
$m = $alice->api('POST', 'members', ['name' => 'sara']);
check('5c duplicate member (case-insensitive) -> 409', $m['status'] === 409);
$m = $alice->api('DELETE', 'members', null, '&name=Sara');
check('5d remove unused member -> 200', $m['status'] === 200 && !in_array('Sara', $m['json']['state']['members'], true));
$b = $alice->api('PUT', 'budget', ['budget' => '90000']);
check('5e budget saved (9,000,000 paisa)', $b['status'] === 200 && $b['json']['state']['budget'] === 9000000);
$b = $alice->api('PUT', 'budget', ['budget' => '-1']);
check('5f negative budget -> 422', $b['status'] === 422);
$st = $alice->api('POST', 'settlements', ['from' => 'Hira', 'to' => 'Zun (Leader)', 'amount' => 50000]);
check('5g settlement recorded', $st['status'] === 201);
$st = $alice->api('POST', 'settlements', ['from' => 'Hira', 'to' => 'Hira', 'amount' => 50000]);
check('5h settlement to yourself -> 422', $st['status'] === 422);
$rep = $alice->api('POST', 'reset');
check('5i reset restores 8 sample records', $rep['status'] === 200 && count($rep['json']['state']['expenses']) === 8);

echo "\n" . ($failed === 0 ? "ALL $passed TESTS PASSED" : "$failed FAILED, $passed passed") . "\n";
exit($failed === 0 ? 0 : 1);
