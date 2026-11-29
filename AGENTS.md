# AGENTS.md

Guidance for AI coding agents working in the `wecomarchive` repository.

## Project Overview

`wecomarchive` is a PHP C extension wrapping the official WeCom (WeChat Work) Chat Archive C SDK (`libWeWorkFinanceSdk_C.so`, currently `v4_20261022`). It exposes the `WeComArchive` PHP class for fetching chat archive records, decrypting messages with single or versioned RSA private keys (OpenSSL), and downloading media files (in-memory, streaming to disk, or resumable across processes).

- **Runtime targets**: Linux (`x86_64`, `arm64`), PHP >= 8.0 (NTS and ZTS), OpenSSL >= 1.1.0.
- **Distribution**: PIE (`bangbangda/wecomarchive`, `composer.json` with `"type": "php-ext"`) and PECL (`package.xml`).
- **Host note**: macOS is a development host only; builds and tests run in Linux Docker containers via `tests/run-tests.sh`.

## Repository Layout

- `wecomarchive.c`, `php_wecomarchive.h` — Entire extension implementation: `WeComArchive` class, `dlopen` SDK loader, OpenSSL RSA decryption, chunked/streaming/resumable media downloads, INI entries (`wecomarchive.sdk_lib_path`, `wecomarchive.cert_path`), and `WECOM_ERR_*` constants.
- `config.m4` — Autoconf build script (`--enable-wecomarchive`, `--with-wecomarchive-sdk-path=DIR`); checks `libdl` and `openssl >= 1.1.0` and triggers `scripts/download-sdk.sh` if the SDK is missing.
- `scripts/download-sdk.sh` — Downloads official `libWeWorkFinanceSdk_C.so` for Linux `x86_64` or `arm64`.
- `composer.json`, `package.xml` — PIE and PECL package metadata.
- `README.md`, `README_CN.md`, `CHANGELOG.md` — Bilingual user documentation and release notes.
- `tests/`
  - `Dockerfile`, `run-tests.sh`, `run-suite.sh` — Docker-based test runner supporting PHP version/variant selection, platform selection, and Valgrind.
  - `test.php` — Extension loading, API reflection, constants, constructor, private key loading, and decryption tests.
  - `test_mock.php` — Streaming `saveMediaData()`/`getMediaData()` tests against the mock SDK, including permissions/POSIX ACL preservation, disk-full (`WECOM_SMALL_FS`), and `LD_PRELOAD` I/O fault injection.
  - `phpt/*.phpt` — Standard PHP `run-tests.php` suite covering error codes, large-file flat memory, `max_seconds` wall-clock timeout, option validation, resumable downloads (`saveMediaDataPart()`), and retry backoff.
  - `mock-sdk/mock_sdk.c` — ABI-compatible `libMockWeComSdk.so` controlled via `;`-separated `sdkfileid` specs (`file=`, `chunk=`, `fail_at=`, `fail_code=`, `fail_times=`, `error=`, `delay_ms=`, `no_outindex=`, `log=`).
  - `mock-sdk/fail_io.c` — `LD_PRELOAD` shim (`libFailIo.so`) that injects `EIO` into `fsync`/`close`/`fclose` for `*.part-*` temporary files.
  - `test_integration.php`, `indexbuf-probe.{c,php}` — Optional real-API integration and `outindexbuf` probes (auto-skipped unless `WECOM_CORPID`, `WECOM_SECRET`, `WECOM_SDKFILEID`, `WECOM_MD5` are set).

## Build & Test Commands

### Docker Test Suite (Recommended)

```bash
# Default: PHP 8.0 NTS on host Docker architecture
tests/run-tests.sh

# Specific PHP version and ZTS build
tests/run-tests.sh 8.4
tests/run-tests.sh 8.4-zts

# Cross-architecture (e.g. x86_64 on Apple Silicon)
tests/run-tests.sh 8.0 linux/amd64

# Memory leak verification under Valgrind (uses USE_ZEND_ALLOC=0 and run-tests.php -m)
VALGRIND=1 tests/run-tests.sh 8.0

# Skip large-file memory tests for faster iteration
WECOM_MOCK_LARGE_MB=0 tests/run-tests.sh 8.4
```

`tests/run-tests.sh` builds `tests/Dockerfile` (which compiles the extension, `libMockWeComSdk.so`, and `libFailIo.so`) and executes `tests/run-suite.sh` (`test.php`, `test_mock.php`, `tests/phpt`, `test_integration.php`) with a 1 MB tmpfs mounted at `/small` (`WECOM_SMALL_FS=/small`).

### Native Linux Build

```bash
phpize
./configure --with-wecomarchive-sdk-path=/usr/local/lib
make
sudo make install
```

## Architecture & Critical Invariants

- **Single `dlopen` per process**: `sdk_handle` and SDK function pointers are process-wide statics in `wecomarchive.c`, loaded on first `WeComArchive::__construct()` and unloaded in `PHP_MSHUTDOWN`. Once loaded, another `lib_path` cannot replace the library in the same PHP process. Keep real-SDK tests and mock-SDK tests in separate processes.
- **SDK v4 ABI invariants**: `Init(sdk, corpid, secret, cert_path)` takes 4 arguments and constructs `std::string(cert_path)` without a `NULL` check — ALWAYS pass `""` (never `NULL`) when no custom certificate path is configured. `MediaData_t` uses `uint64_t` for `out_len` and `data_len` (`is_finish` at offset 32 on 64-bit Linux); `load_sdk_library()` probes `IsMediaDataFinish()` at load time to reject outdated v3 `.so` binaries before `Init()`. Keep `wecomarchive.c`, `tests/mock-sdk/mock_sdk.c`, and `tests/indexbuf-probe.c` aligned.
- **PHP 8.0–8.4+ and NTS/ZTS compatibility**:
  - Guard version-specific PHP internals with `PHP_VERSION_ID` (e.g. `>= 80100` for `php_stream_sync`, `>= 80200` for `ext/random/php_random.h` and `zend_atomic_bool_load_ex(&EG(timed_out))`).
  - Access module globals via `WECOMARCHIVE_G(...)` and keep `ZEND_TSRMLS_CACHE_*` intact for ZTS.
  - Keep `ZEND_BEGIN_ARG_*` arginfo blocks in sync with method implementations and docs.
- **Strict option parsing & PHP references**:
  - Always read array options through `find_option()` (`ZVAL_DEREF`) so reference-wrapped values (`&$opt`) work and references to `null` count as unset.
  - Validate numeric options (`timeout`, `max_seconds`, `retries`, `offset`) strictly; reject invalid types, non-positive values (where required), or `int` overflows with `WECOM_ERR_PARAM`.
- **Error code conventions**:
  - `10000–10011`: Official WeCom SDK error codes, passed through unchanged.
  - `20001–20008`: Extension-defined codes (`WECOM_ERR_WRITE`, `WECOM_ERR_MD5`, `WECOM_ERR_PATH`, `WECOM_ERR_TIMEOUT`, `WECOM_ERR_EXEC_TIME`, `WECOM_ERR_INDEXBUF`, `WECOM_ERR_NOT_INIT`, `WECOM_ERR_RESUME`).
  - Keep `#define` values, `REGISTER_LONG_CONSTANT` calls in `PHP_MINIT_FUNCTION`, `tests/test.php`, and README tables aligned. Never throw code `0` for extension errors.
- **Private key resolution (`resolve_private_key_source`)**:
  - Values containing `\n` or starting with `-----BEGIN ` are treated as raw PEM content (tolerating leading metadata such as `Bag Attributes` from `openssl pkcs12`).
  - Otherwise treated as a file path opened via `php_stream_open_wrapper` (respects `open_basedir`).
- **Media download guarantees**:
  - `saveMediaData()` streams chunks (<= 512 KB) to a sibling `<path>.part-<random>` file, preserves owner/group/mode and `system.posix_acl_access` xattr when replacing an existing regular file, `fsync`s the file before atomic `rename()`, best-effort `fsync`s the parent directory, and always unlinks the temp file on error, `max_seconds` timeout, or `max_execution_time`.
  - `saveMediaDataPart()` enforces path rules (`open_basedir`, local/file:// only), verifies target file identity (`st_dev`/`st_ino`) before creating/truncating (`WECOM_ERR_PATH` on concurrent replacement), checks `Range:bytes=<start>-<end>` against `offset` (`WECOM_ERR_RESUME`), `dup()`s the fd for post-close MD5 verification, `fsync`s and calls `php_clear_stat_cache(0, NULL, 0)` before returning, and never deletes `$partPath` on failure.
  - Retries apply only to SDK codes `10001–10003` with backoff `0.2s * attempt`, capped by remaining `max_seconds`.
- **Memory & resource cleanup**:
  - Pair every `fn_NewSlice`/`fn_FreeSlice`, `fn_NewMediaData`/`fn_FreeMediaData`, `emalloc`/`efree`, `zend_string_init`/`zend_string_release`, OpenSSL `BIO`/`EVP_PKEY` allocation, and file descriptor `open`/`dup`/`close` across all error paths. Verify changes with `VALGRIND=1`.

## Maintenance & Release Checklist

- **Docs parity**: Update both `README.md` and `README_CN.md` when changing public methods, options, error codes, or behavior.
- **Version bumps**: Keep version synchronized across `php_wecomarchive.h` (`PHP_WECOMARCHIVE_VERSION`), `package.xml`, and `CHANGELOG.md`.
- **Verification**: Before finishing C changes, test on at least PHP 8.0 and latest PHP (including `-zts`) and run `VALGRIND=1` when touching allocations, streams, or SDK calls.
- **Git workflow**: Work on dedicated branches (e.g. `feature/...`, `fix/...`, `docs/...`) rather than committing directly to `main`.
