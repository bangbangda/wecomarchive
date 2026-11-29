--TEST--
Runtime SDK v4 ABI check rejects outdated v3 MediaData_t library before calling Init()
--EXTENSIONS--
wecomarchive
--SKIPIF--
<?php
require __DIR__ . '/skipif.inc';
$v3Lib = getenv('WECOM_MOCK_SDK_V3') ?: '/usr/local/lib/libMockWeComSdkV3.so';
if (!is_file($v3Lib)) {
    echo "skip {$v3Lib} not found";
}
?>
--FILE--
<?php
require __DIR__ . '/mock.inc';

$v3Lib = getenv('WECOM_MOCK_SDK_V3') ?: '/usr/local/lib/libMockWeComSdkV3.so';
$pem = "-----BEGIN PRIVATE KEY-----\ndummy\n-----END PRIVATE KEY-----\n";

// 1. Outdated v3 library must be rejected at dlopen/ABI-check time with WECOM_ERR_SYSTEM
$e = caught(function () use ($v3Lib, $pem) {
    @new WeComArchive([
        'corpid' => 'c_v3',
        'secret' => 's_v3',
        'lib_path' => $v3Lib,
        'private_key' => $pem,
        'private_keys' => [1 => $pem],
    ]);
});
check('loading a v3 ABI SDK library throws WECOM_ERR_SYSTEM',
    $e && $e->getCode() === WECOM_ERR_SYSTEM, describe($e));
check('error message identifies outdated v3 MediaData_t ABI and required v4 SDK',
    $e && strpos($e->getMessage(), 'v3') !== false && strpos($e->getMessage(), 'v4_20261022') !== false,
    describe($e));

// 2. Rejected handle was closed and reset, so loading a valid v4 SDK in the same process still works
$e = caught(function () {
    new WeComArchive(['corpid' => 'c_v4', 'secret' => 's_v4', 'lib_path' => mock_lib()]);
});
check('valid v4 SDK loads cleanly in the same process after rejecting v3', $e === null, describe($e));
?>
--EXPECT--
ok - loading a v3 ABI SDK library throws WECOM_ERR_SYSTEM
ok - error message identifies outdated v3 MediaData_t ABI and required v4 SDK
ok - valid v4 SDK loads cleanly in the same process after rejecting v3
