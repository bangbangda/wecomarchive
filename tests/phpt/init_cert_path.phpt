--TEST--
SDK v4 Init cert_path option, wecomarchive.cert_path INI, open_basedir, and Init error cleanup
--EXTENSIONS--
wecomarchive
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/mock.inc';

$dir = mock_dir();
$initLog = "{$dir}/init.log";
putenv("WECOM_MOCK_INIT_LOG={$initLog}");

$readLastCert = function () use ($initLog): string {
    $lines = file($initLog, FILE_IGNORE_NEW_LINES) ?: [];
    $last = end($lines);
    $parts = explode('|', $last, 3);
    return $parts[2] ?? '<missing>';
};

$expectedSystemCert = '';
if (!is_readable('/etc/pki/tls/certs/ca-bundle.crt')) {
    foreach ([
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/ssl/ca-bundle.pem',
        '/etc/pki/ca-trust/extracted/pem/tls-ca-bundle.pem',
        '/etc/ssl/cert.pem',
    ] as $candidate) {
        if (is_readable($candidate)) {
            $expectedSystemCert = $candidate;
            break;
        }
    }
}

// 1. Omitted, null, and empty string all resolve to system CA bundle (never NULL)
new WeComArchive(['corpid' => 'c1', 'secret' => 's1', 'lib_path' => mock_lib()]);
check('omitted cert_path resolves to system CA bundle', $readLastCert() === $expectedSystemCert, $readLastCert());

new WeComArchive(['corpid' => 'c2', 'secret' => 's2', 'lib_path' => mock_lib(), 'cert_path' => null]);
check('null cert_path resolves to system CA bundle', $readLastCert() === $expectedSystemCert, $readLastCert());

new WeComArchive(['corpid' => 'c3', 'secret' => 's3', 'lib_path' => mock_lib(), 'cert_path' => '']);
check('empty cert_path resolves to system CA bundle', $readLastCert() === $expectedSystemCert, $readLastCert());

// 2. Explicit custom cert_path
$customCa = "{$dir}/custom-ca.pem";
file_put_contents($customCa, "dummy");
new WeComArchive(['corpid' => 'c4', 'secret' => 's4', 'lib_path' => mock_lib(), 'cert_path' => $customCa]);
check('explicit cert_path is passed verbatim to Init', $readLastCert() === $customCa);

// 3. Passed by reference (string and null)
$refCa = "{$dir}/ref-ca.pem";
new WeComArchive(['corpid' => 'c5', 'secret' => 's5', 'lib_path' => mock_lib(), 'cert_path' => &$refCa]);
check('cert_path by reference is passed to Init', $readLastCert() === $refCa);

$refNull = null;
new WeComArchive(['corpid' => 'c6', 'secret' => 's6', 'lib_path' => mock_lib(), 'cert_path' => &$refNull]);
check('cert_path by reference to null resolves to system CA bundle', $readLastCert() === $expectedSystemCert, $readLastCert());

// 4. Invalid cert_path types and NUL byte throw WECOM_ERR_PARAM
foreach ([123, 1.5, true, false, [], new stdClass()] as $bad) {
    $e = caught(function () use ($bad) {
        new WeComArchive(['corpid' => 'c', 'secret' => 's', 'lib_path' => mock_lib(), 'cert_path' => $bad]);
    });
    check('non-string cert_path (' . gettype($bad) . ') throws WECOM_ERR_PARAM',
        $e && $e->getCode() === WECOM_ERR_PARAM && strpos($e->getMessage(), "'cert_path'") !== false,
        describe($e));
}

$e = caught(function () {
    new WeComArchive(['corpid' => 'c', 'secret' => 's', 'lib_path' => mock_lib(), 'cert_path' => "/tmp/ca\0.pem"]);
});
check('cert_path with NUL byte throws WECOM_ERR_PARAM',
    $e && $e->getCode() === WECOM_ERR_PARAM && strpos($e->getMessage(), "'cert_path'") !== false,
    describe($e));

// 5. Init() error propagation and pre-loaded key cleanup (also checked by Valgrind)
$pem = "-----BEGIN PRIVATE KEY-----\ndummy\n-----END PRIVATE KEY-----\n";
$e = caught(function () use ($pem) {
    new WeComArchive([
        'corpid' => 'c_fail',
        'secret' => 's_fail',
        'lib_path' => mock_lib(),
        'private_key' => $pem,
        'private_keys' => [1 => $pem, 2 => $pem],
        'cert_path' => 'fail:10011',
    ]);
});
check('Init returning 10011 throws WECOM_ERR_CERT and cleans up keys',
    $e && $e->getCode() === WECOM_ERR_CERT,
    describe($e));

// 6. wecomarchive.cert_path INI precedence & open_basedir (child processes)
$allowed = "{$dir}/allowed";
$forbidden = "{$dir}/forbidden";
mkdir($allowed);
mkdir($forbidden);
$iniCa = "{$forbidden}/ini-ca.pem";
$userForbiddenCa = "{$forbidden}/user-ca.pem";
$userAllowedCa = "{$allowed}/user-ca.pem";
file_put_contents($iniCa, "ini");
file_put_contents($userForbiddenCa, "forbidden");
file_put_contents($userAllowedCa, "allowed");

$runChild = function (array $iniFlags, string $phpCode, array $args) use ($initLog): string {
    @unlink($initLog);
    $cmd = mock_php_cmd();
    foreach ($iniFlags as $k => $v) {
        $cmd .= ' -d ' . escapeshellarg("{$k}={$v}");
    }
    $cmd .= ' -r ' . escapeshellarg($phpCode);
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    return trim((string)shell_exec($cmd . ' 2>&1'));
};

$childCode = <<<'PHP'
$opts = ['corpid' => 'ci', 'secret' => 'si', 'lib_path' => $argv[1]];
if ($argv[2] === 'null') {
    $opts['cert_path'] = null;
} elseif ($argv[2] !== 'omit') {
    $opts['cert_path'] = $argv[2];
}
try {
    new WeComArchive($opts);
    echo "ok";
} catch (Throwable $e) {
    echo "err:" . $e->getCode();
}
PHP;

// INI fallback when omitted
$out = $runChild(['wecomarchive.cert_path' => $iniCa], $childCode, [mock_lib(), 'omit']);
check('wecomarchive.cert_path INI is used when constructor omits cert_path',
    $out === 'ok' && $readLastCert() === $iniCa, "out={$out} cert=" . $readLastCert());

// INI fallback when constructor passes null
$out = $runChild(['wecomarchive.cert_path' => $iniCa], $childCode, [mock_lib(), 'null']);
check('wecomarchive.cert_path INI is used when constructor passes null',
    $out === 'ok' && $readLastCert() === $iniCa, "out={$out} cert=" . $readLastCert());

// Constructor '' overrides INI back to system certs
$out = $runChild(['wecomarchive.cert_path' => $iniCa], $childCode, [mock_lib(), '']);
check('constructor cert_path "" overrides INI to system certs',
    $out === 'ok' && $readLastCert() === $expectedSystemCert, "out={$out} cert=" . $readLastCert());

// Constructor non-empty string overrides INI
$out = $runChild(['wecomarchive.cert_path' => $iniCa], $childCode, [mock_lib(), $userAllowedCa]);
check('constructor cert_path overrides INI',
    $out === 'ok' && $readLastCert() === $userAllowedCa, "out={$out} cert=" . $readLastCert());

// open_basedir blocks disallowed constructor cert_path, allows allowed cert_path, empty cert_path, and PHP_INI_SYSTEM cert_path
$out = $runChild(['open_basedir' => $allowed], $childCode, [mock_lib(), $userForbiddenCa]);
check('open_basedir rejects disallowed constructor cert_path with WECOM_ERR_PATH',
    $out === 'err:' . WECOM_ERR_PATH, "out={$out}");

$out = $runChild(['open_basedir' => $allowed], $childCode, [mock_lib(), $userAllowedCa]);
check('open_basedir allows constructor cert_path inside allowed dir',
    $out === 'ok' && $readLastCert() === $userAllowedCa, "out={$out}");

$out = $runChild(['open_basedir' => $allowed], $childCode, [mock_lib(), '']);
check('open_basedir allows empty cert_path (system certs)',
    $out === 'ok' && $readLastCert() === $expectedSystemCert, "out={$out} cert=" . $readLastCert());

$out = $runChild(['open_basedir' => $allowed, 'wecomarchive.cert_path' => $iniCa], $childCode, [mock_lib(), 'omit']);
check('PHP_INI_SYSTEM wecomarchive.cert_path works under open_basedir',
    $out === 'ok' && $readLastCert() === $iniCa, "out={$out}");
?>
--EXPECT--
ok - omitted cert_path resolves to system CA bundle
ok - null cert_path resolves to system CA bundle
ok - empty cert_path resolves to system CA bundle
ok - explicit cert_path is passed verbatim to Init
ok - cert_path by reference is passed to Init
ok - cert_path by reference to null resolves to system CA bundle
ok - non-string cert_path (integer) throws WECOM_ERR_PARAM
ok - non-string cert_path (double) throws WECOM_ERR_PARAM
ok - non-string cert_path (boolean) throws WECOM_ERR_PARAM
ok - non-string cert_path (boolean) throws WECOM_ERR_PARAM
ok - non-string cert_path (array) throws WECOM_ERR_PARAM
ok - non-string cert_path (object) throws WECOM_ERR_PARAM
ok - cert_path with NUL byte throws WECOM_ERR_PARAM
ok - Init returning 10011 throws WECOM_ERR_CERT and cleans up keys
ok - wecomarchive.cert_path INI is used when constructor omits cert_path
ok - wecomarchive.cert_path INI is used when constructor passes null
ok - constructor cert_path "" overrides INI to system certs
ok - constructor cert_path overrides INI
ok - open_basedir rejects disallowed constructor cert_path with WECOM_ERR_PATH
ok - open_basedir allows constructor cert_path inside allowed dir
ok - open_basedir allows empty cert_path (system certs)
ok - PHP_INI_SYSTEM wecomarchive.cert_path works under open_basedir
