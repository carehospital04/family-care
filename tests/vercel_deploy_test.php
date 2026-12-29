<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// tools/vercel-deploy.sh against a stand-in for api.vercel.com: what it sends, when it stops, and that the token stays secret.
require __DIR__ . '/lib/harness.php';

$dir = sys_get_temp_dir() . '/fc-vercel-mock-' . getmypid();
@mkdir($dir);
file_put_contents("$dir/router.php", '<?php $d = ' . var_export($dir, true) . ';
file_put_contents("$d/log", json_encode([$_SERVER["REQUEST_METHOD"], $_SERVER["REQUEST_URI"], $_SERVER["HTTP_AUTHORIZATION"] ?? "", json_decode(file_get_contents("php://input"), true)]) . "\n", FILE_APPEND);
$m = json_decode(file_get_contents("$d/mode"), true);
header("Content-Type: application/json");
if (!empty($m["deny"])) { http_response_code(403); echo json_encode(["error" => ["message" => "Not authorized"]]); }
elseif ($_SERVER["REQUEST_METHOD"] === "POST") echo json_encode(["id" => "dpl_new"]);
elseif (str_starts_with($_SERVER["REQUEST_URI"], "/v7/")) echo json_encode(["deployments" => $m["existing"] ?? []]);
elseif (str_starts_with($_SERVER["REQUEST_URI"], "/v4/aliases/site.example?")) echo json_encode(["deploymentId" => $m["domain"] ?? "dpl_new"]);
else echo json_encode(["readyState" => $m["state"] ?? "READY"]);');
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)explode(':', stream_socket_get_name($sock, false))[1];
fclose($sock);
$mock = proc_open(['php', '-S', "127.0.0.1:$port", "$dir/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
on_test_exit(function () use ($mock, $dir) { proc_terminate($mock); proc_close($mock); array_map('unlink', glob("$dir/*")); @rmdir($dir); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

/** @return array{0:int,1:string,2:array} exit code, everything printed, the requests received */
function deploy(array $mode): array
{
    global $dir, $port;
    file_put_contents("$dir/mode", json_encode($mode));
    file_put_contents("$dir/log", '');
    $env = ['PATH' => getenv('PATH'), 'VERCEL_API' => "http://127.0.0.1:$port", 'POLL_SECONDS' => '0', 'VERCEL_TOKEN' => 'secret-token', 'VERCEL_TEAM_ID' => 'team_x',
        'VERCEL_PROJECT_ID' => 'prj_x', 'VERCEL_PROJECT_NAME' => 'site', 'LIVE_DOMAIN' => 'site.example', 'REPO_ID' => '42', 'REF' => 'claude/main', 'SHA' => 'abc123'];
    $p = proc_open(['bash', dirname(__DIR__) . '/tools/vercel-deploy.sh'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
    $out = (string)stream_get_contents($pipes[1]);
    $code = proc_close($p);
    return [$code, $out, array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)file_get_contents("$dir/log"))))];
}

test('deploys exactly the merged commit to production, and never prints the token', function () {
    [$code, $out, $req] = deploy([]);
    assert_same(0, $code, $out);
    $post = array_values(array_filter($req, fn($r) => $r[0] === 'POST'));
    assert_same(1, count($post));
    assert_same('Bearer secret-token', $post[0][2]);
    assert_same(['name' => 'site', 'project' => 'prj_x', 'target' => 'production', 'gitSource' => ['type' => 'github', 'repoId' => 42, 'ref' => 'claude/main', 'sha' => 'abc123']], $post[0][3]);
    assert_not_contains($out, 'secret-token');
});

test('a commit Vercel already has is not deployed twice; a failed one is tried again', function () {
    [$code, , $req] = deploy(['existing' => [['uid' => 'dpl_old', 'state' => 'READY']], 'domain' => 'dpl_old']);
    assert_same(0, $code);
    assert_same([], array_values(array_filter($req, fn($r) => $r[0] === 'POST')));
    [, , $req] = deploy(['existing' => [['uid' => 'dpl_bad', 'state' => 'ERROR']]]);
    assert_same(1, count(array_filter($req, fn($r) => $r[0] === 'POST')));
});

test('built but the website still shows another version (after a rollback): the job fails and says what to do', function () {
    [$code, $out] = deploy(['domain' => 'dpl_rolled_back']);
    assert_same(1, $code);
    assert_contains($out, 'still shows another version');
    assert_not_contains($out, 'Live on');
    [$code, $out] = deploy([]);
    assert_same(0, $code, $out);
    assert_contains($out, 'Live on https://site.example');
});

test('a failed build or a refused token fails the job with the reason', function () {
    [$code, $out] = deploy(['state' => 'ERROR']);
    assert_same(1, $code);
    assert_contains($out, 'ended as ERROR');
    [$code, $out] = deploy(['deny' => true]);
    assert_true($code !== 0);
    assert_contains($out, 'Vercel answered 403: Not authorized');
    assert_not_contains($out, 'secret-token');
});
