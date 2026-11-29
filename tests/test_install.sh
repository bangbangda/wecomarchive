#!/bin/sh
#
# Verifies SDK v4 installation integrity, download script validity, and config.m4 upgrade logic.
# Runs inside the test container as part of tests/run-suite.sh.
#
# Optional env:
#   WECOM_TEST_ONLINE_INSTALL=1  also test fresh ./configure auto-download into a temp dir (needs network)
#

set -u

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
SDK_PATH="$(php -r 'echo ini_get("wecomarchive.sdk_lib_path");' 2>/dev/null || echo /usr/local/lib/libWeWorkFinanceSdk_C.so)"

passed=0
failed=0

pass() {
    echo "PASS: $1"
    passed=$((passed + 1))
}

fail() {
    echo "FAIL: $1 ($2)"
    failed=$((failed + 1))
}

echo "=== WeComArchive Installation & SDK v4 Verification ==="
echo ""

# 1. download-sdk.sh syntax check
if bash -n "${PROJECT_DIR}/scripts/download-sdk.sh" 2>/dev/null; then
    pass "scripts/download-sdk.sh passes bash -n syntax check"
else
    fail "scripts/download-sdk.sh passes bash -n syntax check" "syntax error"
fi

# 2. Installed SDK library exists and is non-empty
if [ -f "${SDK_PATH}" ] && [ -s "${SDK_PATH}" ]; then
    pass "SDK library installed at ${SDK_PATH}"
else
    fail "SDK library installed at ${SDK_PATH}" "missing or empty"
fi

# 3. Installed SDK is v4 (not an outdated v3 OpenSSL 3.0 build)
if [ -f "${SDK_PATH}" ] && ! LC_ALL=C grep -aq "OpenSSL 3\.0\." "${SDK_PATH}" 2>/dev/null; then
    if LC_ALL=C grep -aq "OpenSSL 3\.5\." "${SDK_PATH}" 2>/dev/null; then
        pass "Installed SDK library contains OpenSSL 3.5.x (v4 build)"
    else
        fail "Installed SDK library contains OpenSSL 3.5.x (v4 build)" "unexpected OpenSSL version string"
    fi
else
    fail "Installed SDK library is not an outdated v3 build" "found OpenSSL 3.0. in ${SDK_PATH}"
fi

# 4. Extension loads, reports version 2.0.0 and SDK v4_20261022, and initializes real v4 SDK cleanly
if php -r '
    if (phpversion("wecomarchive") !== "2.0.0") { fwrite(STDERR, "bad ext version: " . phpversion("wecomarchive")); exit(1); }
    if (WeComArchive::getSdkVersion() !== "v4_20261022") { fwrite(STDERR, "bad sdk version: " . WeComArchive::getSdkVersion()); exit(1); }
    new WeComArchive(["corpid" => "install_check", "secret" => "install_check"]);
    new WeComArchive(["corpid" => "install_check", "secret" => "install_check", "cert_path" => ""]);
' 2>/tmp/wecom_install_php.err; then
    pass "Extension 2.0.0 loads and initializes real v4 SDK with default and empty cert_path"
else
    fail "Extension 2.0.0 loads and initializes real v4 SDK" "$(cat /tmp/wecom_install_php.err)"
fi
rm -f /tmp/wecom_install_php.err

# 5. config.m4 detects an outdated v3 SDK binary when upgrading in-place
if [ -f "${PROJECT_DIR}/configure" ] && [ -f "${PROJECT_DIR}/config.m4" ]; then
    tmp_build="$(mktemp -d)"
    tmp_sdk="$(mktemp -d)"
    trap 'rm -rf "${tmp_build}" "${tmp_sdk}"' EXIT

    printf 'fake old sdk OpenSSL 3.0.15\n' > "${tmp_sdk}/libWeWorkFinanceSdk_C.so"
    cp "${PROJECT_DIR}/config.m4" "${PROJECT_DIR}/wecomarchive.c" "${PROJECT_DIR}/php_wecomarchive.h" "${tmp_build}/"
    # Omit scripts/download-sdk.sh so configure exercises detection + warning without requiring network
    if (cd "${tmp_build}" && phpize >/dev/null 2>&1 && ./configure --with-wecomarchive-sdk-path="${tmp_sdk}" >"${tmp_build}/cfg.log" 2>&1); then
        if grep -q "found outdated v3 SDK" "${tmp_build}/cfg.log" && grep -q "WeCom SDK v4" "${tmp_build}/cfg.log"; then
            pass "config.m4 detects outdated v3 SDK and triggers v4 upgrade path"
        else
            fail "config.m4 detects outdated v3 SDK and triggers v4 upgrade path" "expected warning not in configure output"
        fi
    else
        fail "config.m4 outdated v3 SDK configure check" "phpize/configure exited non-zero"
    fi

    # 6. Optional online check: verify fresh ./configure auto-downloads v4 SDK and builds cleanly (PIE path)
    if [ "${WECOM_TEST_ONLINE_INSTALL:-0}" = "1" ]; then
        tmp_online_sdk="$(mktemp -d)"
        cp -r "${PROJECT_DIR}/scripts" "${tmp_build}/"
        if (cd "${tmp_build}" && ./configure --with-wecomarchive-sdk-path="${tmp_online_sdk}" >"${tmp_build}/online_cfg.log" 2>&1 && make -j2 >/dev/null 2>&1); then
            if [ -s "${tmp_online_sdk}/libWeWorkFinanceSdk_C.so" ] && [ -f "${tmp_build}/modules/wecomarchive.so" ]; then
                pass "Fresh ./configure auto-downloads v4 SDK and compiles wecomarchive.so"
            else
                fail "Fresh ./configure auto-downloads v4 SDK and compiles wecomarchive.so" "expected .so missing"
            fi
        else
            fail "Fresh ./configure auto-downloads v4 SDK and compiles wecomarchive.so" "$(tail -n 20 "${tmp_build}/online_cfg.log")"
        fi
        rm -rf "${tmp_online_sdk}"
    fi

    rm -rf "${tmp_build}" "${tmp_sdk}"
    trap - EXIT
fi

echo ""
echo "Install checks: ${passed} passed, ${failed} failed"
[ "${failed}" -eq 0 ]
