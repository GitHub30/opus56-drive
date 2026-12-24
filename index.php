<?php
/**
 * HomeDrive — 1ファイルで動くクラウドドライブ (PHP 8.3 以上)
 *
 * 設置   : このファイルを public_html 配下など好きな場所に置くだけです。環境変数は使いません。
 *          index.php / app.php など、ファイル名は自由に変えられます。
 * ログイン: 初期値は admin / myakumyaku です。公開する前に画面の「設定」から変更してください。
 * データ : 変更したパスワード・サムネイル・アップロード途中のデータは ~/.homedrive に保存します。
 *          PHP がそこを読み書きできないときは、初期パスワードに戻るのを防ぐため、直るまで開けません。
 *
 * 目次   : 1.設定  2.共通関数  3.パス検証  4.設定値の保存  5.認証  6.ファイル情報と公開URL
 *          7.サムネイル  8.圧縮・解凍  9.長時間処理(ジョブ)  10.API  11.htaccess
 *          12.翻訳  13.PWA用アセット  14.画面  15.CSS  16.JavaScript  17.実行
 *
 * アイコンは Lucide (ISC License, https://lucide.dev) を使用しています。
 */
declare(strict_types=1);

namespace HomeDrive;

/* ============================================================================
 * 1. 設定 (必要に応じて書き換えてください)
 * ========================================================================= */

const APP_NAME       = 'HomeDrive';
const LOGIN_USER     = 'admin';
const LOGIN_PASSWORD = 'myakumyaku';      // 平文、または password_hash() で作ったハッシュ
const ROOT_DIR       = '';                // 最上位のディレクトリ。空ならホームディレクトリを自動検出
const DATA_DIR       = '';                // 設定やサムネイルの保存先。空なら <最上位>/.homedrive
const CHUNK_MAX      = 8 * 1024 * 1024;   // 分割アップロード1回分の上限 (php.ini の上限には自動で合わせる)
const EDIT_MAX       = 5 * 1024 * 1024;   // エディターで開けるファイルの上限
const PREVIEW_MIN    = 200 * 1024;        // これより大きい画像は、先に縮小画像を表示してから元の画像に差し替える
const SESSION_DAYS   = 30;                // 「ログイン状態を保持する」の日数
const FAIL_LIMIT     = 10;                // 同じ接続元からのログイン失敗を許す回数と、
const FAIL_WINDOW    = 600;               // 超えたときに待たせる秒数
const FILE_PERM      = 0644;              // 新しく作るファイル・ディレクトリのパーミッション
const DIR_PERM       = 0755;

/* ============================================================================
 * 2. 共通関数
 * ========================================================================= */

/** API の利用者に返すエラー。$id は画面側で翻訳するためのキーになる */
final class ApiError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $id,
        string $message,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}

function fail(int $status, string $id, string $message, array $extra = []): never
{
    throw new ApiError($status, $id, $message, $extra);
}

function method(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

/** このアプリ自身の URL パス (例: /drive/index.php)。末尾の PATH_INFO は含めない */
function self_path(): string
{
    $uri = preg_replace('~^[a-z][a-z0-9+.-]*://[^/]*~i', '', $_SERVER['REQUEST_URI'] ?? '/');
    $uri = explode('?', (string) $uri, 2)[0];
    $info = $_SERVER['PATH_INFO'] ?? '';
    if ($info !== '' && str_ends_with($uri, $info)) {
        $uri = substr($uri, 0, -strlen($info));
    }
    return '/' . ltrim($uri, '/');   // "//host" 形式を残すと外部へのリダイレクトに悪用されるため必ず1本にする
}

/**
 * フォルダーの URL (例: /drive/) で開いているとき、API の例に付け足すファイル名。
 * nginx などは、フォルダーの URL への PUT と DELETE を PHP に渡さず 405 で断る。
 * Apache はどちらでも受け付けるので付け足さない (/index.php を / へ転送する .htaccess を置いたサイトでも使えるように)。
 */
function script_name(): string
{
    $self = self_path();
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $direct = str_ends_with($self, '/') && rawurldecode($self) . base($script) === $script;
    return $direct && !preg_match('/^(?:Apache|LiteSpeed)/i', $_SERVER['SERVER_SOFTWARE'] ?? '') ? rawurlencode(base($script)) : '';
}

function is_https(): bool
{
    return !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['', 'off'], true)
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

/** 画面 (app.js) からの呼び出しか */
function is_ui(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === APP_NAME;
}

/** ブラウザーからのアクセスか (PowerShell は Mozilla/ を名乗るので除外する) */
function is_browser(): bool
{
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return is_ui() || isset($_SERVER['HTTP_SEC_FETCH_MODE']) || isset($_SERVER['HTTP_ORIGIN'])
        || (str_starts_with($ua, 'Mozilla/') && !str_contains($ua, 'PowerShell'));
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

function ini_bytes(string $key): int
{
    $v = trim((string) ini_get($key));
    return $v === '' ? 0 : @ini_parse_quantity($v);
}

/** このファイルの実行前、PHP がリクエストを読み取ったときに出した警告。main() の最初に一度呼んで控えておく */
function startup_warning(): string
{
    static $message = null;
    return $message ??= error_get_last()['message'] ?? '';
}

/** 共用サーバーでは無効にされていることがある関数を呼ぶ。使えなければ false を返す */
function try_call(string $function, mixed ...$args): mixed
{
    return function_exists($function) ? @$function(...$args) : false;
}

function drop_buffers(): void
{
    while (ob_get_level() > 0 && @ob_end_clean()) {
        // 出力バッファーをすべて破棄する
    }
}

/** 本文を (可能なら gzip で) 送る */
function send_body(string $body): void
{
    drop_buffers();
    header('Vary: Accept-Encoding');
    if (strlen($body) > 1024 && function_exists('gzencode')
        && str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip')) {
        $body = (string) gzencode($body, 6);
        header('Content-Encoding: gzip');
    }
    header('Content-Length: ' . strlen($body));
    if (method() !== 'HEAD') {
        echo $body;
    }
}

/** JSON を返して終了する。$after は応答を送り切った後に実行する */
function respond(array $data, int $status = 200, ?\Closure $after = null): never
{
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    send_body(json_encode($data, is_ui() ? $flags : $flags | JSON_PRETTY_PRINT) . "\n");
    if ($after !== null) {
        finish_response();
        $after();
    }
    exit;
}

/** 相手を待たせずに後始末ができるよう、応答を先に届ける */
function finish_response(): void
{
    flush();
    try_call('fastcgi_finish_request');
}

/** 作業用のファイルを開く。開けない原因は、ほとんどが容量不足 */
function open_work(string $file, string $mode)
{
    return @fopen($file, $mode) ?: fail(507, 'no_space', 'Could not open a temporary file. The disk may be full.');
}

/** 書きかけのファイルが見えないよう、別名で書いてから置き換える */
function write_atomic(string $file, string $data, int $perm): bool
{
    $tmp = dirname($file) . '/.' . bin2hex(random_bytes(8)) . '.tmp';
    $ok = @file_put_contents($tmp, $data) === strlen($data);
    try_call('chmod', $tmp, $perm);
    if ($ok && @rename($tmp, $file)) {
        return true;
    }
    @unlink($tmp);
    return false;
}

/* ============================================================================
 * 3. パス検証
 *    クライアントが送るパスは必ず norm() → locate()/target() を通し、
 *    シンボリックリンクを解決した実体が最上位ディレクトリの中にあることを確認する。
 * ========================================================================= */

function slash(string $p): string
{
    return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $p) : $p;
}

/** realpath。存在しなければ空文字 */
function real(string $p): string
{
    $r = $p === '' ? false : @realpath($p);
    return $r === false ? '' : slash($r);
}

function inside(string $path, string $dir): bool
{
    return $path !== '' && $dir !== '' && ($path === $dir || str_starts_with($path, rtrim($dir, '/') . '/'));
}

/** ロケールに影響されない basename */
function base(string $p): string
{
    $p = rtrim($p, '/');
    $i = strrpos($p, '/');
    return $i === false ? $p : substr($p, $i + 1);
}

function ext(string $name): string
{
    $i = strrpos($name, '.');
    return $i === false ? '' : strtolower(substr($name, $i + 1));
}

/** 最上位ディレクトリ (既定はホームディレクトリ) */
function root(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }
    $list = [];
    if (ROOT_DIR !== '') {
        $list[] = ROOT_DIR;
    } else {
        foreach ([try_call('posix_geteuid'), @fileowner(__FILE__)] as $uid) {
            $pw = is_int($uid) ? try_call('posix_getpwuid', $uid) : false;
            $list[] = is_array($pw) ? (string) $pw['dir'] : '';
        }
        // posix 関数が使えないサーバーでは設置場所のパスから推測する
        $re = '~^(/home/users/\d+/[^/]+|/(?:usr/)?home\d*/[^/]+|/var/www/vhosts/[^/]+|/virtual/[^/]+|/Users/[^/]+|[a-z]:/Users/[^/]+)~i';
        if (preg_match($re, slash(__DIR__), $m)) {
            $list[] = $m[1];
        }
    }
    $list = array_filter($list, static fn(string $d): bool => real($d) !== '' && @is_readable($d)
        && (ROOT_DIR !== '' || real($d) !== '/'));
    $here = real(__DIR__);
    foreach ($list as $d) {          // このファイルを含むホームを優先
        if (inside($here, real($d))) {
            return $root = rtrim(slash($d), '/');
        }
    }
    return $root = rtrim(slash(reset($list) ?: $here), '/');
}

function root_real(): string
{
    static $real = null;
    return $real ??= real(full(''));
}

/**
 * UTF-8 として不正なファイル名 (古い Shift_JIS など) も一覧・改名・削除できるよう、
 * 不正なバイトを私用領域 U+EF80–U+EFFF に写して往復可能にする。unmap() が逆変換。
 */
function map(string $s): string
{
    if (preg_match('//u', $s) === 1 && !preg_match('/\xEE[\xBE\xBF]/', $s)) {
        return $s;
    }
    $valid = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEF][\x80-\xBF]{2}'
        . '|\xEE[\x80-\xBD][\x80-\xBF]|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}'
        . '|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';
    return (string) preg_replace_callback("/(?:$valid)|(.)/s", static function (array $m): string {
        if (!isset($m[1])) {
            return $m[0];
        }
        $b = ord($m[1]) - 0x80;
        return "\xEE" . chr(0xBE + ($b >> 6)) . chr(0x80 | ($b & 0x3F));
    }, $s);
}

function unmap(string $s): string
{
    return (string) preg_replace_callback(
        '/\xEE([\xBE\xBF])([\x80-\xBF])/',
        static fn(array $m): string => chr((ord($m[1]) - 0xBE) * 64 + ord($m[2])),
        $s,
    );
}

/** クライアントのパスを "dir/file" 形式に正規化する ('' は最上位) */
function norm(string $p): string
{
    $p = slash(unmap($p));
    if (str_contains($p, "\0")) {
        fail(400, 'bad_path', 'The path contains an invalid character.');
    }
    if (inside($p, root())) {        // 絶対パスで指定された場合も受け付ける
        $p = substr($p, strlen(root()));
    }
    $out = [];
    foreach (explode('/', $p) as $seg) {
        if ($seg === '..') {
            fail(400, 'bad_path', '".." is not allowed in the path.');
        }
        if ($seg !== '' && $seg !== '.') {
            $out[] = $seg;
        }
    }
    return implode('/', $out);
}

function full(string $rel): string
{
    return $rel === '' ? (root() === '' ? '/' : root()) : root() . '/' . $rel;
}

/** 絶対パス → 最上位からの相対パス */
function rel(string $abs): string
{
    return $abs === root() ? '' : substr($abs, strlen(root()) + 1);
}

/** 新しい名前として使えるか */
function check_name(string $name): string
{
    if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255
        || preg_match(DIRECTORY_SEPARATOR === '\\' ? '~[\x00-\x1F\x7F/\\\\:*?"<>|]~' : '~[\x00-\x1F\x7F/]~', $name)) {
        fail(400, 'bad_name', 'This name cannot be used.');
    }
    return $name;
}

/**
 * 既存のファイル/ディレクトリを検証して絶対パスを返す。
 * $self = true ならリンク先ではなくリンク自体を対象にする (削除・改名・移動用)。
 */
function locate(string $path, bool $self = false): string
{
    $rel = norm($path);
    $abs = full($rel);
    $what = $rel === '' ? '/' : map($rel);
    if ($rel !== '') {
        $parent = real(dirname($abs));
        if ($parent !== '' && !inside($parent, root_real())) {
            fail(403, 'outside', "Outside of the home directory: $what");
        }
    }
    if (!is_link($abs) && !file_exists($abs)) {
        fail(404, 'not_found', "No such file or directory: $what");
    }
    if (!$self) {
        $real = real($abs);
        if ($real === '') {
            fail(404, 'not_found', "No such file or directory: $what");
        }
        if (!inside($real, root_real())) {
            fail(403, 'outside', "Outside of the home directory: $what");
        }
    }
    return $abs;
}

/** これから作るパスを検証して絶対パスを返す。$mkdir なら親ディレクトリも作る */
function target(string $path, bool $mkdir = false): string
{
    $rel = norm($path);
    if ($rel === '') {
        fail(400, 'no_path', 'Specify "path".');
    }
    $abs = full($rel);
    check_name(base($abs));
    $dir = dirname($abs);
    if (!is_dir($dir)) {
        if (!$mkdir) {
            fail(404, 'not_found', 'No such directory: ' . map(rel($dir)));
        }
        make_dir($dir);
    }
    guard_place($dir);
    return $abs;
}

/** この中に書き込んでよいか。リンクをたどった先が最上位の外だったり、このアプリのデータ置き場だったりしたら拒否する */
function guard_place(string $dir): void
{
    $real = real($dir);
    if (!inside($real, root_real())) {
        fail(403, 'outside', 'Outside of the home directory: ' . map(rel($dir)));
    }
    if (inside($real, real(data_dir()))) {
        fail(403, 'self', 'This directory belongs to the application: ' . map(rel($dir)));
    }
}

/** 親も含めてディレクトリを作る。既存部分の実体が最上位の外なら拒否する */
function make_dir(string $abs): void
{
    $new = [];
    for ($up = $abs; !is_link($up) && !file_exists($up); $up = dirname($up)) {
        $new[] = $up;
    }
    if (!is_dir($up)) {
        fail(409, 'not_dir', 'Not a directory: ' . map(rel($up)));
    }
    guard_place($up);
    foreach (array_reverse($new) as $dir) {
        check_name(base($dir));
        if (!@mkdir($dir, DIR_PERM) && !is_dir($dir)) {
            fail(403, 'denied', 'Cannot create the directory: ' . map(rel($dir)));
        }
    }
}

/** 重複しない名前にする: "a.txt" → "a (1).txt"。$used には、これから使う予定のパスを渡す */
function unique_path(string $abs, array $used = []): string
{
    $taken = static fn(string $p): bool => isset($used[$p]) || file_exists($p) || is_link($p);
    if (!$taken($abs)) {
        return $abs;
    }
    $dir = dirname($abs);
    $name = base($abs);
    $suffix = '';
    if (!is_dir($abs) && preg_match('/^(.+?)((?:\.tar)?\.[^.]{1,16})$/s', $name, $m)) {
        [, $name, $suffix] = $m;
    }
    $name = (string) preg_replace('/ \(\d+\)$/', '', $name);
    if (strlen($name . $suffix) > 245) {   // 1つの名前は255バイトまで。文字の途中で切らない
        $name = (string) preg_replace('/[\xC0-\xF7][\x80-\xBF]*$/', '', substr($name, 0, 245 - strlen($suffix)));
    }
    for ($i = 1; ; $i++) {
        $try = "$dir/$name ($i)$suffix";
        if (!$taken($try)) {
            return $try;
        }
    }
}

/** ほかに書き込める場所がないときに使う、一時フォルダーの中の置き場所。再起動などで消えるので、設定は保存しない */
function temp_dir(): string
{
    return slash(sys_get_temp_dir()) . '/homedrive-' . substr(hash('sha256', __DIR__ . (int) try_call('posix_geteuid')), 0, 20);
}

/** PHP を動かしているユーザーの番号。posix 拡張がなければ、作ったファイルの所有者で調べる。分からなければ false */
function own_uid(): int|false
{
    static $uid = null;
    if ($uid === null) {
        $uid = try_call('posix_geteuid');
        if (!is_int($uid)) {
            $file = @tmpfile();
            $uid = $file ? fstat($file)['uid'] : false;
        }
    }
    return $uid;
}

/** 中を読み書きできるディレクトリか。権限が足りなくても、自分のものなら直して使う */
function usable_dir(string $dir): bool
{
    $ok = static fn(): bool => is_writable($dir) && (DIRECTORY_SEPARATOR === '\\' || is_executable($dir));
    return @is_dir($dir) && ($ok() || (try_call('chmod', $dir, 0700) && $ok()));
}

/** 設定やセッションを置く場所。$sub を渡すと、その中のディレクトリ。使えなければ止める */
function data_dir(string $sub = ''): string
{
    static $dir = null;
    if ($dir === null) {
        $dir = choose_data_dir();
        if (!is_file("$dir/settings.php")) {
            adopt_settings($dir);
        }
        if (!is_file("$dir/.htaccess")) {            // 初めて使う場所
            @file_put_contents("$dir/.htaccess", "Require all denied\n");
            @file_put_contents("$dir/index.html", '');
        }
    }
    if ($sub === '') {
        return $dir;
    }
    if (!usable_dir("$dir/$sub") && !@mkdir("$dir/$sub", 0700, true) && !usable_dir("$dir/$sub")) {
        fail_data_dir("/$sub");
    }
    return "$dir/$sub";
}

/** 置き場所を使えないので止める。ログイン前の人にも見えるので、絶対パスは出さない */
function fail_data_dir(string $sub = ''): never
{
    $place = (DATA_DIR !== '' ? 'DATA_DIR' : '.homedrive') . $sub;
    fail(500, 'data_dir', "PHP cannot read and write its data directory ($place)."
        . ' Check that it exists, belongs to the user running PHP, and has permission 700.', ['place' => $place]);
}

/**
 * 置き場所を選ぶ。Web から直接読めない場所を優先する。
 * 使うはずの場所を使えないときに黙って別の場所を使うと、変更したパスワードが読めず、
 * 公開されている初期パスワードでログインできてしまう。そのため、直せなければ止める。
 */
function choose_data_dir(): string
{
    if (DATA_DIR !== '') {
        $list = [rtrim(slash(DATA_DIR), '/')];
    } else {
        $list = [root() . '/.homedrive'];
        $doc = real($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($doc !== '' && inside(root_real() . '/.homedrive', $doc)) {
            array_unshift($list, slash(dirname($doc)) . '/.homedrive');
        }
    }
    $exists = static fn(string $d): bool => @file_exists($d) || @is_link($d);
    foreach (array_filter($list, $exists) ?: $list as $d) {      // すでにあるなら、それを使い続ける
        if (!$exists($d)) {
            @mkdir($d, 0700, true);
        }
        if (usable_dir($d)) {
            return $d;
        }
        if (DATA_DIR !== '' || $exists($d)) {
            fail_data_dir();
        }
    }
    $temp = temp_dir();
    @mkdir($temp, 0700);
    // 共有の /tmp では、他人が先に作ったディレクトリやリンクを信用しない
    if (@is_link($temp) || @fileowner($temp) !== own_uid() || !usable_dir($temp)) {
        fail_data_dir();
    }
    return $temp;
}

/**
 * 以前の版が一時フォルダーに保存した設定を引き継ぐ。引き継がないと、変更したパスワードが初期パスワードに戻ってしまう。
 * 他人が置いた設定を信用しないよう、自分のフォルダーだと確かめられるときだけ引き継ぐ。
 */
function adopt_settings(string $dir): void
{
    $temp = temp_dir();
    $owner = $dir === $temp || @is_link($temp) ? false : @fileowner($temp);
    if ($owner === false || $owner !== own_uid()) {
        return;
    }
    $saved = @file_get_contents("$temp/settings.php");
    if ($saved !== false) {                          // 同時に来た別のリクエストが先に移し終えていれば false になる
        write_atomic("$dir/settings.php", $saved, 0600) || fail(500, 'io', 'Could not save the settings.');
        @unlink("$temp/settings.php");
    }
}

/** アプリ本体とデータ置き場を、誤って消したり動かしたりできないようにする (設定が消えると初期パスワードに戻ってしまう) */
function guard_self(string $abs): void
{
    if (is_link($abs)) {                             // リンクを消しても、リンク先は残る
        return;
    }
    [$real, $data] = [real($abs), real(data_dir())];
    if (inside(real(__FILE__), $real) || inside($data, $real) || inside($real, $data)) {
        fail(403, 'self', 'This belongs to the application itself, so it cannot be changed: ' . map(rel($abs)));
    }
}

/** パーミッションの変更で、このアプリ自身が開けなくなるのを防ぐ (締め出されると、画面からは元に戻せない) */
function guard_access(string $abs, int $mode): void
{
    [$real, $self] = [real($abs), real(__FILE__)];
    $rules = own_htaccess($real);                    // Web サーバーが読めなくなると、サイト全体が 403 になる
    if ($rules || inside($self, $real) || inside(real(data_dir()), $real)) {
        $now = (int) @fileperms($real);
        $need = is_dir($real) ? 0700 | $now & 0011 : 0400 | ($rules ? $now & 0044 : 0);
        if (($mode & $need) !== $need) {
            fail(403, 'locked_out', sprintf('With %o, this application itself could no longer be opened: %s', $mode, map(rel($abs))));
        }
    }
}

/** このアプリにも効く .htaccess か */
function own_htaccess(string $file): bool
{
    return base($file) === '.htaccess' && inside(real(__FILE__), real(dirname($file)));
}

/* ============================================================================
 * 4. 設定値の保存 (画面の「設定」で変えた内容)
 * ========================================================================= */

const GUARD = "<?php exit; ?>\n";   // 万一 Web から直接開かれても中身を出さない

function settings(?array $change = null): array
{
    static $saved = null;
    $file = data_dir() . '/settings.php';
    if ($saved === null) {
        $saved = [];
        if (is_file($file)) {
            // 読めないときや壊れているときに空の設定として扱うと、初期パスワードに戻ってしまうので止める
            $text = @file_get_contents($file);
            if ($text === false) {
                fail_data_dir('/settings.php');
            }
            $json = json_decode(substr($text, strlen(GUARD)), true);
            if (!is_array($json)) {
                throw new \RuntimeException('settings.php in the data directory (.homedrive) is broken. Delete it to reset the settings.');
            }
            $saved = $json;
        }
    }
    if ($change !== null) {
        $saved = array_merge($saved, $change);
        if (!write_atomic($file, GUARD . json_encode($saved, JSON_UNESCAPED_SLASHES), 0600)) {
            fail(500, 'io', 'Could not save the settings.');
        }
    }
    return $saved + ['https' => true, 'subdomain' => true, 'direct' => true];
}

/** 設定を保存できる場所がなければ、案内に使う値を返す */
function no_storage(): ?array
{
    if (data_dir() !== temp_dir()) {
        return null;
    }
    $uid = try_call('posix_geteuid');
    $pw = is_int($uid) ? try_call('posix_getpwuid', $uid) : false;
    // 以前の版が一時フォルダーに保存したパスワードが残っている間は、LOGIN_PASSWORD を書き換えても効かない
    return ['user' => $pw['name'] ?? $_SERVER['USER'] ?? '?', 'file' => map(slash(__FILE__)), 'edit' => !isset(settings()['pass'])];
}

/** 一時フォルダーに保存すると、消えたときに初期パスワードへ戻ってしまう。保存したように見せず、変更を断る */
function need_storage(): void
{
    $hint = no_storage();
    if ($hint !== null) {
        fail(500, 'no_storage', "This server has no place to keep changed settings. Create a directory that the user running PHP ({$hint['user']}) can write to,"
            . " and set it as DATA_DIR in {$hint['file']}." . ($hint['edit'] ? ' To change only the password, you can also edit LOGIN_PASSWORD in the same file.' : ''), $hint);
    }
}

/* ============================================================================
 * 5. 認証 (セッション / Basic)
 * ========================================================================= */

const SESSION_COOKIE = 'homedrive_sid';

function login_user(): string
{
    return (string) (settings()['user'] ?? LOGIN_USER);
}

function login_secret(): string
{
    return (string) (settings()['pass'] ?? LOGIN_PASSWORD);
}

function verify_password(#[\SensitiveParameter] string $pass): bool
{
    $secret = login_secret();
    return password_get_info($secret)['algo'] !== null
        ? password_verify($pass, $secret)
        : hash_equals(hash('sha256', $secret), hash('sha256', $pass));
}

function verify_login(string $user, #[\SensitiveParameter] string $pass): bool
{
    $okPass = verify_password($pass);   // ユーザー名の正否を応答時間から推測されないよう常に計算する
    return hash_equals(hash('sha256', login_user()), hash('sha256', $user)) && $okPass;
}

/** 認証情報の指紋。パスワードを変えると値が変わり、古いセッションは無効になる */
function login_version(): string
{
    return hash('sha256', login_user() . "\0" . login_secret());
}

function uses_default_password(): bool
{
    return LOGIN_PASSWORD === 'myakumyaku' && login_secret() === LOGIN_PASSWORD;
}

/** 画面の上に出す、パスワードについての注意。なければ空文字 */
function password_notice(): string
{
    if (uses_default_password()) {
        return 'weak';
    }
    return LOGIN_PASSWORD === 'myakumyaku' && no_storage() !== null ? 'volatile' : '';     // 以前の版が一時フォルダーに保存したまま
}

/** 接続元ごとの失敗回数を記録するファイル (IPv6 は /64 単位) */
function fail_file(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16 && !str_starts_with($bin, str_repeat("\0", 10) . "\xFF\xFF")) {
        $ip = bin2hex(substr($bin, 0, 8));
    }
    return data_dir('throttle') . '/' . hash('sha256', $ip);
}

/** ログインを試す。失敗が続く接続元は一定時間拒否する */
function attempt_login(string $user, #[\SensitiveParameter] string $pass): bool
{
    $file = fail_file();
    $since = (int) @filemtime($file);
    $count = $since > time() - FAIL_WINDOW ? (int) @filesize($file) : 0;   // 失敗1回 = 1バイト
    if ($count >= FAIL_LIMIT) {
        $wait = max(1, $since + FAIL_WINDOW - time());
        header("Retry-After: $wait");
        fail(429, 'too_many', "Too many failed logins. Try again in $wait seconds.", ['wait' => $wait]);
    }
    if (verify_login($user, $pass)) {
        if ($count > 0) {
            @unlink($file);
        }
        return true;
    }
    @file_put_contents($file, '.', $count > 0 ? FILE_APPEND | LOCK_EX : LOCK_EX);
    return false;
}

/** Authorization: Basic を取り出す (CGI/FastCGI では .htaccess 経由で渡ってくる) */
function basic_credentials(): ?array
{
    if (isset($_SERVER['PHP_AUTH_USER'])) {
        return [(string) $_SERVER['PHP_AUTH_USER'], (string) ($_SERVER['PHP_AUTH_PW'] ?? '')];
    }
    $head = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($head, 'Basic ') === 0) {
        $pair = explode(':', (string) base64_decode(substr($head, 6), true), 2);
        return count($pair) === 2 ? $pair : null;
    }
    return null;
}

function cookie_path(): string
{
    $p = self_path();
    $dir = substr($p, 0, (int) strrpos($p, '/') + 1);
    return preg_match('~^[^\s;,\x00-\x1F\x7F]+$~', $dir) ? $dir : '/';
}

function set_cookie(string $name, string $value, int $expires, bool $httpOnly): void
{
    setcookie($name, $value, [
        'expires' => $expires, 'path' => cookie_path(), 'secure' => is_https(),
        'httponly' => $httpOnly, 'samesite' => 'Lax',
    ]);
}

function session_options(): array
{
    return [
        'name' => SESSION_COOKIE, 'save_handler' => 'files', 'save_path' => data_dir('sessions'),
        'use_strict_mode' => '1', 'use_cookies' => '1', 'use_only_cookies' => '1', 'cache_limiter' => '',
        'cookie_path' => cookie_path(), 'cookie_secure' => is_https() ? '1' : '0',
        'cookie_httponly' => '1', 'cookie_samesite' => 'Lax', 'cookie_lifetime' => '0',
        'gc_maxlifetime' => (string) (SESSION_DAYS * 86400), 'gc_probability' => '1', 'gc_divisor' => '100',
    ];
}

/** Cookie に対応するセッションファイル。なければ空文字 */
function session_file(): string
{
    $id = $_COOKIE[SESSION_COOKIE] ?? '';
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9,-]{22,256}$/', $id)) {
        return '';
    }
    $file = data_dir('sessions') . "/sess_$id";
    return is_file($file) ? $file : '';
}

/** 有効なログインセッションか。並列リクエストを妨げないよう読み取り後すぐ閉じる */
function has_session(): bool
{
    static $ok = null;
    if ($ok === null) {
        $ok = false;
        $file = session_file();
        $idle = time() - (int) @filemtime($file);
        if ($file !== '' && @session_start(session_options() + ['read_and_close' => true])) {
            $ok = hash_equals(login_version(), (string) ($_SESSION['v'] ?? ''))
                && $idle < (empty($_SESSION['remember']) ? 1 : SESSION_DAYS) * 86400;       // 保持しない場合は、1日使わなければ無効
        }
        if ($ok && $idle > 600) {
            @touch($file);                           // 使っている間は期限を延ばす
        }
    }
    return $ok;
}

function start_login_session(bool $remember): void
{
    if (session_file() === '') {
        unset($_COOKIE[SESSION_COOKIE]);
    }
    session_start(session_options());
    session_regenerate_id(true);     // セッション固定攻撃の対策
    $_SESSION = ['v' => login_version(), 'csrf' => bin2hex(random_bytes(32)), 'remember' => $remember];
    $id = (string) session_id();
    session_write_close();
    header_remove('Set-Cookie');
    set_cookie(SESSION_COOKIE, $id, $remember ? time() + SESSION_DAYS * 86400 : 0, true);
}

/** 画面を開くたびに Cookie の有効期限を延ばす */
function extend_session(): void
{
    if (!empty($_SESSION['remember'])) {
        set_cookie(SESSION_COOKIE, (string) $_COOKIE[SESSION_COOKIE], time() + SESSION_DAYS * 86400, true);
    }
}

function end_session(): void
{
    $file = session_file();
    if ($file !== '') {
        @unlink($file);
    }
    set_cookie(SESSION_COOKIE, '', 1, true);
}

/**
 * 認証して 'session' か 'basic' を返す。失敗したら 401/403。
 * 書き込みでは CSRF を防ぐため、Cookie だけのリクエストを受け付けない。
 */
function authenticate(bool $write): string
{
    if ($write && in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '', ['cross-site', 'same-site'], true)
        && ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '') !== 'cors') {
        fail(403, 'csrf', 'Cross-site form submissions are not accepted.');
    }
    $session = has_session();
    if ($session) {
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!$write || ($token !== '' && hash_equals((string) $_SESSION['csrf'], $token))) {
            return 'session';
        }
    }
    $basic = basic_credentials();
    if ($basic !== null && attempt_login(...$basic)) {
        return 'basic';
    }
    if ($session) {
        fail(403, 'csrf', 'Missing or invalid X-CSRF-Token header. Use Basic authentication for scripts.');
    }
    if (!is_browser()) {             // wget や Invoke-WebRequest は 401 の提示を受けてから認証情報を送る
        header('WWW-Authenticate: Basic realm="' . APP_NAME . '", charset="UTF-8"');
    }
    if ($basic !== null) {
        fail(401, 'bad_login', 'Wrong user name or password.');
    }
    // CGI/FastCGI では .htaccess の設定がないと認証情報が届かないので、最初のアクセスが API でも用意する
    fail(401, 'auth', ensure_htaccess() === 'updated'
        ? '.htaccess has just been set up for Basic authentication. Please send the same request again.'
        : 'Authentication required. Use Basic authentication (e.g. curl -u user:password).');
}

/* ============================================================================
 * 6. ファイル情報と公開URL
 * ========================================================================= */

const MIME = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jpe' => 'image/jpeg', 'jfif' => 'image/jpeg',
    'png' => 'image/png', 'apng' => 'image/apng', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'avif' => 'image/avif', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon', 'svg' => 'image/svg+xml',
    'heic' => 'image/heic', 'heif' => 'image/heif', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
    'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'oga' => 'audio/ogg',
    'ogg' => 'audio/ogg', 'opus' => 'audio/ogg', 'wav' => 'audio/wav', 'flac' => 'audio/flac', 'weba' => 'audio/webm',
    'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
    'ogv' => 'video/ogg', 'mkv' => 'video/x-matroska', '3gp' => 'video/3gpp', 'avi' => 'video/x-msvideo',
    'mpg' => 'video/mpeg', 'mpeg' => 'video/mpeg', 'wmv' => 'video/x-ms-wmv', 'flv' => 'video/x-flv',
    'pdf' => 'application/pdf', 'zip' => 'application/zip', 'gz' => 'application/gzip', 'tgz' => 'application/gzip',
    'tar' => 'application/x-tar', 'bz2' => 'application/x-bzip2', '7z' => 'application/x-7z-compressed',
    'rar' => 'application/vnd.rar', 'xz' => 'application/x-xz',
    'txt' => 'text/plain', 'log' => 'text/plain', 'md' => 'text/markdown', 'csv' => 'text/csv',
    'html' => 'text/html', 'htm' => 'text/html', 'css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript',
    'json' => 'application/json', 'xml' => 'application/xml', 'php' => 'text/x-php',
    'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
    'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
];

/** 画面内に表示してよい種類。HTML などスクリプトが動く形式は必ずダウンロードさせる */
const INLINE_TYPES = '~^(?:image|audio|video)/|^application/pdf$~';

function mime(string $name): string
{
    return MIME[ext($name)] ?? 'application/octet-stream';
}

/** リンク越しに開いている場合は、実体のパスで public_html の中かを判断する */
function public_path(string $abs): string
{
    if (!str_contains("$abs/", '/public_html/')) {
        $real = real($abs);
        if (str_contains("$real/", '/public_html/')) {
            return $real;
        }
    }
    return $abs;
}

/**
 * 公開URLを [URL, 予備のURL] で返す。public_html の外なら null。
 *
 *   ~/example.com/public_html/image.png            → https://example.com/image.png
 *   ~/example.com/public_html/index.html (.php)    → https://example.com/
 *   ~/example.com/public_html/sub.example.com/a/b  → https://sub.example.com/a/b
 *   ~/example.com/public_html/sub/image.jpg        → https://sub.example.com/image.jpg
 *
 * 予備のURL は、sub が実際にはサブドメインでなかった場合の https://example.com/sub/image.jpg。
 */
function public_url(string $path, bool $isDir): ?array
{
    $path .= $isDir ? '/' : '';
    $at = strpos($path, '/public_html/');
    if ($at === false) {
        return null;
    }
    $set = settings();
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    $isDomain = static fn(string $s): bool => preg_match("/^(?:$label\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]+)$/i", $s) === 1;

    $owner = strtolower(base(substr($path, 0, $at)));
    $host = $isDomain($owner) ? $owner : null;
    $segs = explode('/', substr($path, $at + strlen('/public_html/')));
    $last = count($segs) - 1;
    if (in_array($segs[$last], ['index.html', 'index.php', 'index.htm'], true)) {
        $segs[$last] = '';
    }
    $join = static fn(array $s): string => '/' . implode('/', array_map('rawurlencode', $s));
    $scheme = $set['https'] ? 'https://' : 'http://';

    if ($last > 0) {                                  // public_html 直下のディレクトリ = サブドメイン
        $first = strtolower($segs[0]);
        $rest = array_slice($segs, 1);
        if ($host === null ? $isDomain($first) : ($first === $host || str_ends_with($first, ".$host"))) {
            return [$scheme . $first . $join($rest), null];
        }
        // cgi-bin や WordPress の標準ディレクトリはサブドメインになり得ない
        if ($host !== null && $set['subdomain'] && preg_match("/^$label(?:\.$label)*$/", $first)
            && !in_array($first, ['cgi-bin', 'wp-admin', 'wp-content', 'wp-includes'], true)) {
            return [$scheme . "$first.$host" . $join($rest), $scheme . $host . $join($segs)];
        }
    }
    $host ??= preg_replace('/[^\w.:\[\]-]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
    return [$scheme . $host . $join($segs), null];
}

/** 一覧や詳細で返す1件分の情報。$public は親ディレクトリの public_path() */
function item(string $abs, ?string $public = null): array
{
    $name = base($abs);
    $isDir = is_dir($abs);
    $st = @stat($abs) ?: (@lstat($abs) ?: ['size' => 0, 'mtime' => 0, 'mode' => 0, 'ino' => 0]);
    $it = [
        'name' => map($name),
        'path' => map(rel($abs)),
        'type' => $isDir ? 'dir' : 'file',
        'size' => $isDir ? 0 : $st['size'],
        'mtime' => $st['mtime'],
        'mode' => sprintf('%04o', $st['mode'] & 07777),
    ];
    if (!$isDir) {
        $it['mime'] = mime($name);
        if ($st['size'] > 0 && preg_match('~^(image|video)/~', $it['mime'])
            && (can_thumb(ext($name)) || is_file(thumb_base($st) . '.s'))) {
            $it['thumb'] = true;
        }
    }
    if (is_link($abs)) {
        $it['link'] = true;
    }
    if (!is_readable($abs)) {
        $it['locked'] = true;
    }
    $url = public_url($public === null ? public_path($abs) : "$public/$name", $isDir);
    if ($url !== null) {
        $it['url'] = $url[0];
        if ($url[1] !== null) {
            $it['alt'] = $url[1];
        }
    }
    return $it;
}

/**
 * $abs 以下をたどり [絶対パス, 名前, 'd'|'f'] を返す。
 * 循環を避けるためリンク先のディレクトリには入らず、最上位の外を指すリンクは無視する。
 */
function walk(string $abs, string $name): \Generator
{
    $stack = [[$abs, $name]];
    while ($stack) {
        [$p, $n] = array_pop($stack);
        if (is_link($p)) {
            if (is_file($p) && inside(real($p), root_real())) {
                yield [$p, $n, 'f'];
            }
        } elseif (is_dir($p)) {
            yield [$p, $n, 'd'];
            foreach (array_reverse(@scandir($p) ?: []) as $c) {
                if ($c !== '.' && $c !== '..') {
                    $stack[] = ["$p/$c", $n === '' ? $c : "$n/$c"];
                }
            }
        } elseif (is_file($p)) {
            yield [$p, $n, 'f'];
        }
    }
}

/** $in から $out へ最大 $len バイトを写し、写した量を返す */
function pump($in, $out, int $len = PHP_INT_MAX): int
{
    $n = 0;
    while ($n < $len) {
        $buf = @fread($in, (int) min(1 << 18, $len - $n));
        if ($buf === false || $buf === '') {
            break;
        }
        if (@fwrite($out, $buf) !== strlen($buf)) {
            fail(507, 'no_space', 'Could not write the data. The disk may be full.');
        }
        $n += strlen($buf);
    }
    return $n;
}

/** 書き終えた一時ファイルを最終的な場所へ置き、そのパスを返す */
function place(string $tmp, string $dest, string $conflict, ?int $mtime = null, int $perm = FILE_PERM): string
{
    guard_place(dirname($dest));
    if ($conflict === 'overwrite' && real($dest) !== '') {
        guard_place(dirname(real($dest)));           // リンクなら実体を書き換えるので、その場所も確かめる
        if (real($dest) === real(__FILE__) && $bad = php_syntax_error((string) file_get_contents($tmp))) {
            fail(422, 'syntax', "Not saved, because it would break this application. Line {$bad['line']}: {$bad['message']}", $bad);
        }
    }
    return try_htaccess($dest, static fn(): string => put_file($tmp, $dest, $conflict, $mtime, $perm));
}

/**
 * .htaccess を書き間違えるとサイト全体がエラー (500) になり、このアプリも開けなくなって直せなくなる。
 * そこで、このアプリに効く .htaccess を変えた直後に自分にアクセスして確かめ、エラーになるなら元に戻す。
 */
function try_htaccess(string $file, \Closure $change, ?\Closure $undo = null): string
{
    if (!own_htaccess($file)) {
        return $change();
    }
    $old = is_file($file) ? temp_file() : null;
    if ($old !== null && !@copy($file, $old)) {
        fail(507, 'no_space', 'Could not back up .htaccess. The disk may be full.');
    }
    try {
        $before = self_check();
        $result = $change();
        if ($before > 0 && $before < 500 && self_check() >= 500) {
            $undo ??= static fn() => $old === null ? @unlink($file) : put_file($old, $file, 'overwrite', null, FILE_PERM);
            $undo();
            fail(422, 'htaccess', 'The previous .htaccess was restored, because the site stopped working with this one.', is_file($file) ? ['etag' => etag($file)] : []);
        }
        return $result;
    } finally {
        if ($old !== null) {
            @unlink($old);
        }
    }
}

function put_file(string $tmp, string $dest, string $conflict, ?int $mtime, int $perm): string
{
    // 同時に届いた同じ名前のファイルが互いを上書きしないよう、空のファイルを作って名前を確保してから置き換える
    while ($conflict !== 'overwrite') {
        $fp = @fopen($dest, 'x');
        if ($fp) {
            fclose($fp);
            break;
        }
        if (!file_exists($dest) && !is_link($dest)) {
            fail(403, 'denied', 'Permission denied: ' . map(rel($dest)));
        }
        if ($conflict === 'skip') {
            @unlink($tmp);
            return $dest;
        }
        if ($conflict !== 'rename') {
            fail(409, 'exists', 'Already exists: ' . map(rel($dest)));
        }
        $dest = unique_path($dest);
    }
    $to = real($dest) ?: $dest;
    if (is_dir($to)) {
        fail(409, 'is_dir', 'A directory with the same name exists: ' . map(rel($dest)));
    }
    if ($conflict === 'overwrite' && $old = @stat($to)) {
        drop_thumbs($to);
        // 所有者やグループが変わると Web サーバーから読めなくなることがあるので、必ず引き継ぐ
        $perm = $old['mode'] & 0777;
        $new = (array) stat($tmp);
        if ($new['uid'] !== $old['uid'] || ($new['gid'] !== $old['gid'] && !try_call('chgrp', $tmp, $old['gid']))) {
            overwrite_contents($tmp, $to, $mtime);
            return $dest;
        }
    }
    // PHP の一時ファイルは 0600 なので、そのままだと Web サーバーから読めない
    try_call('chmod', $tmp, $perm);
    if ($mtime !== null && $mtime > 0) {
        @touch($tmp, $mtime);
    }
    if (!@rename($tmp, $to)) {                       // ディレクトリに書けなくても、ファイル自体に書けるなら中身を書き換える
        if (!is_file($to)) {
            fail(403, 'denied', 'Permission denied: ' . map(rel($dest)));
        }
        overwrite_contents($tmp, $to, $mtime);
    }
    clearstatcache();
    return $dest;
}

/** 大きなデータを受け取ってから失敗しないよう、置き場所に書き込めるかを先に確かめる */
function check_writable(string $dest): void
{
    if (!is_writable(dirname($dest)) && !is_writable($dest)) {
        fail(403, 'denied', 'Permission denied: ' . map(rel($dest)));
    }
}

/** 所有者・グループ・パーミッションを変えずに中身だけを書き換える。失敗したら元に戻す */
function overwrite_contents(string $tmp, string $to, ?int $mtime): void
{
    $backup = temp_file();
    if (!is_writable($to) || !@copy($to, $backup)) {
        fail(403, 'denied', 'Permission denied: ' . map(rel($to)));
    }
    $ok = @copy($tmp, $to);
    if (!$ok) {
        @copy($backup, $to);
    }
    @unlink($backup);
    @unlink($tmp);
    clearstatcache();
    if (!$ok) {
        fail(507, 'no_space', 'Could not write the file. The disk may be full.');
    }
    if ($mtime !== null && $mtime > 0) {
        @touch($to, $mtime);
    }
}

/** 作業用の一時ファイル名 */
function temp_file(): string
{
    return data_dir('tmp') . '/' . bin2hex(random_bytes(12));
}

/* ============================================================================
 * 7. サムネイル (S = 一覧用, L = 拡大表示用)
 *    ブラウザーからのアップロードでは画面側で作って送り、
 *    API でのアップロードや既存ファイルはサーバーの GD / Imagick / ffmpeg で作る。
 * ========================================================================= */

const THUMB_S = 400;
const THUMB_L = 1600;
const GD_LOADERS = [
    'jpg' => 'imagecreatefromjpeg', 'jpeg' => 'imagecreatefromjpeg', 'jpe' => 'imagecreatefromjpeg',
    'jfif' => 'imagecreatefromjpeg', 'png' => 'imagecreatefrompng', 'gif' => 'imagecreatefromgif',
    'webp' => 'imagecreatefromwebp', 'bmp' => 'imagecreatefrombmp', 'avif' => 'imagecreatefromavif',
];
/** 拡張子 → ffmpeg の入力形式。形式を固定し、動画を装ったプレイリストで別のファイルを読ませない */
const FFMPEG_FORMATS = [
    'mp4' => 'mov', 'm4v' => 'mov', 'mov' => 'mov', '3gp' => 'mov', 'webm' => 'matroska', 'mkv' => 'matroska',
    'avi' => 'avi', 'ogv' => 'ogg', 'mpg' => 'mpeg', 'mpeg' => 'mpeg', 'wmv' => 'asf', 'flv' => 'flv',
];

function ffmpeg(): string
{
    static $bin = null;
    if ($bin === null) {
        $bin = '';
        $usable = array_filter(['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'], 'function_exists');
        foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg'] as $f) {
            if (count($usable) === 4 && @is_executable($f)) {
                $bin = $f;
                break;
            }
        }
    }
    return $bin;
}

/** この拡張子の縮小画像をサーバー側で作れるか */
function can_thumb(string $ext): bool
{
    static $can = [];
    return $can[$ext] ??= function_exists('imagecreatetruecolor') && match (true) {
        isset(GD_LOADERS[$ext]) => function_exists(GD_LOADERS[$ext]) && ($ext !== 'avif' || !empty(gd_info()['AVIF Support'])),
        in_array($ext, ['heic', 'heif', 'tif', 'tiff'], true) => class_exists('Imagick') && \Imagick::queryFormats(strtoupper($ext)) !== [],
        isset(FFMPEG_FORMATS[$ext]) => ffmpeg() !== '',
        default => false,
    };
}

/** 改名や移動では変わらない値 (inode・サイズ・更新日時) を縮小画像の名前にする */
function thumb_base(array $st): string
{
    $key = sha1($st['ino'] . ':' . $st['size'] . ':' . $st['mtime']);
    return data_dir('thumbs') . '/' . substr($key, 0, 2) . '/' . $key;
}

function drop_thumbs(string $file): void
{
    $st = isset(MIME[ext($file)]) ? @lstat($file) : false;
    if ($st) {
        $base = thumb_base($st);
        @unlink("$base.s");
        @unlink("$base.l");
    }
}

/** 縮小画像を作る。作れなければ false */
function make_thumbs(string $file): bool
{
    clearstatcache();
    $st = @stat($file);
    if (!$st || $st['size'] === 0 || !can_thumb(ext($file))) {
        return false;
    }
    $base = thumb_base($st);
    if (is_file("$base.s")) {
        return true;
    }
    if (!is_dir(dirname($base))) {
        @mkdir(dirname($base), 0700, true);
    }
    [$img, $shrunk] = load_image($file);
    if ($img === null) {
        return false;
    }
    // 元画像が十分小さければ L は作らず、表示には元画像を使う
    return (!$shrunk || write_image($img, "$base.l")) && write_image(scale_image($img, THUMB_S), "$base.s");
}

/** @return array{0: ?\GdImage, 1: bool} L サイズ以下の画像と、それを L として保存する必要があるか */
function load_image(string $file): array
{
    $ext = ext($file);
    $img = null;
    if (isset(GD_LOADERS[$ext])) {
        $info = @getimagesize($file);
        if (!$info || !reserve_memory($info[0] * $info[1] * 5)) {
            return [null, false];
        }
        $img = @(GD_LOADERS[$ext])($file) ?: null;
        if ($img !== null) {
            $exif = $info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data') ? @exif_read_data($file) : [];
            $turn = (int) ($exif['Orientation'] ?? 1);
            $large = max($info[0], $info[1]) > THUMB_L || filesize($file) > PREVIEW_MIN;
            return [turn_image(scale_image($img, THUMB_L), $turn), $large];
        }
    } elseif (isset(FFMPEG_FORMATS[$ext])) {
        $img = video_frame($file, FFMPEG_FORMATS[$ext]);
    } else {
        try {
            $im = new \Imagick();
            $im->setResourceLimit(\Imagick::RESOURCETYPE_TIME, 30);
            $im->readImage(strtoupper($ext === 'tif' ? 'tiff' : $ext) . ":{$file}[0]");
            $im->autoOrient();
            $im->thumbnailImage(THUMB_L, THUMB_L, true);
            $im->setImageFormat('png');
            $img = @imagecreatefromstring($im->getImageBlob()) ?: null;
        } catch (\Throwable) {
            $img = null;
        }
    }
    return [$img === null ? null : scale_image($img, THUMB_L), true];
}

/** 必要なメモリを確保できるか。足りなければ memory_limit の引き上げを試す */
function reserve_memory(int $bytes): bool
{
    $limit = ini_bytes('memory_limit');
    $need = memory_get_usage(true) + $bytes + (24 << 20);
    if ($need > (512 << 20)) {                       // memory_limit が 100G などのサーバーでも、共有の実メモリを使い切らない
        return false;
    }
    return $limit <= 0 || $need <= $limit || try_call('ini_set', 'memory_limit', (string) $need) !== false;
}

function scale_image(\GdImage $img, int $max): \GdImage
{
    [$w, $h] = [imagesx($img), imagesy($img)];
    $k = min(1, $max / max($w, $h));
    [$nw, $nh] = [max(1, (int) round($w * $k)), max(1, (int) round($h * $k))];
    $out = imagecreatetruecolor($nw, $nh);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagefill($out, 0, 0, (int) imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
    return $out;
}

/** EXIF の Orientation に合わせて回転・反転する */
function turn_image(\GdImage $img, int $o): \GdImage
{
    if (in_array($o, [2, 5, 7], true)) {
        imageflip($img, IMG_FLIP_HORIZONTAL);
    } elseif ($o === 4) {
        imageflip($img, IMG_FLIP_VERTICAL);
    }
    $angle = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$o] ?? 0;
    $out = $angle ? (imagerotate($img, $angle, 0) ?: $img) : $img;
    imagesavealpha($out, true);
    return $out;
}

function write_image(\GdImage $img, string $file): bool
{
    $tmp = temp_file();
    if (function_exists('imagewebp')) {
        $ok = @imagewebp($img, $tmp, 80);
    } else {
        $bg = imagecreatetruecolor(imagesx($img), imagesy($img));
        imagefill($bg, 0, 0, 0xFFFFFF);
        imagecopy($bg, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
        $ok = @imagejpeg($bg, $tmp, 82);
    }
    if ($ok && (int) @filesize($tmp) > 0 && @rename($tmp, $file)) {
        return true;
    }
    @unlink($tmp);
    return false;
}

function video_frame(string $file, string $format): ?\GdImage
{
    foreach (['1', '0'] as $at) {        // 1秒に満たない動画は先頭のフレームを使う
        $tmp = temp_file();
        $cmd = [ffmpeg(), '-nostdin', '-v', 'error', '-protocol_whitelist', 'file', '-f', $format, '-ss', $at, '-i', $file,
            '-frames:v', '1', '-vf', "scale='min(" . THUMB_L . ",iw)':-2", '-f', 'mjpeg', '-y', $tmp];
        $null = ['file', '/dev/null', 'w'];
        $proc = @proc_open($cmd, [1 => $null, 2 => $null], $pipes);   // 配列渡しなのでシェルを通らない
        if (!is_resource($proc)) {
            return null;
        }
        $until = microtime(true) + 20;
        while (proc_get_status($proc)['running'] && microtime(true) < $until) {
            usleep(30000);
        }
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, 9);
        }
        proc_close($proc);
        $img = (int) @filesize($tmp) > 0 ? (@imagecreatefromjpeg($tmp) ?: null) : null;
        @unlink($tmp);
        if ($img !== null) {
            return $img;
        }
    }
    return null;
}

/** 画面側で作られた縮小画像を受け取る */
function store_thumb(string $file, string $upload, string $size): bool
{
    $info = @getimagesize($upload);
    if (!$info || !in_array($info[2], [IMAGETYPE_WEBP, IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
        || max($info[0], $info[1]) > THUMB_L || filesize($upload) > 4 << 20) {
        return false;
    }
    $to = thumb_base((array) stat($file)) . '.' . $size;
    if (!is_dir(dirname($to))) {
        @mkdir(dirname($to), 0700, true);
    }
    return move_uploaded_file($upload, $to);
}

/** 使われなくなった一時データを掃除する */
function collect_garbage(): void
{
    $days = ['tmp' => 1, 'jobs' => 1, 'throttle' => 1, 'uploads' => 7, 'thumbs' => 180];
    foreach ($days as $sub => $keep) {
        foreach (walk(data_dir() . "/$sub", '') as [$p, , $type]) {
            // .done はアップロード完了の控えで、応答が届かなかった場合の再送にだけ使う
            if ($type === 'f' && (int) @filemtime($p) < time() - (str_ends_with($p, '.done') ? 3600 : $keep * 86400)) {
                @unlink($p);
            }
        }
    }
}

/* ============================================================================
 * 8. 圧縮・解凍
 * ========================================================================= */

/** すでに圧縮済みで、もう一度圧縮しても縮まない種類 */
const PACKED = '~^(?:jpe?g|jpe|jfif|png|gif|webp|avif|hei[cf]|mp[34]|m4[av]|mov|mkv|webm|aac|og[gav]|opus|flac|wmv|flv'
    . '|zip|t?gz|t?bz2|xz|7z|rar|zst|br|jar|apk|woff2?|docx|xlsx|pptx|od[tsp]|pdf)$~';

/**
 * ZIP (ZIP64 対応) の書き出し。zip 拡張を使わず自前で書くのは、中断して別のリクエストで
 * 続きを書けるようにするためと、一時ファイルを作らずにダウンロードさせるため。
 */
final class ZipOut
{
    public const CHUNK = 4 << 20;
    private const MAX32 = 0xFFFFFFFF;

    public int $pos = 0;
    private int $count = 0;
    private string $central = '';
    private array $open = [];

    /** メモリ上のデータを1件追加する。ディレクトリは名前の末尾を "/" にする */
    public function add($fp, string $name, string $data, int $mtime, int $mode, bool $deflate = true): void
    {
        $e = $this->entry($name, strlen($data), $mtime, $mode);
        $e['crc'] = crc32($data);
        $z = $deflate && $data !== '' ? (string) gzdeflate($data, 6) : $data;
        if (strlen($z) < strlen($data)) {
            [$e['method'], $data] = [8, $z];
        }
        $e['csize'] = strlen($data);
        $this->write($fp, $this->local($e) . $data);
        $this->close($e);
    }

    /** 無圧縮で1件追加する。CRC を先に求めるので、後戻りできない出力 (HTTP) にも使える */
    public function addStored($fp, string $name, string $file, int $mtime, int $mode): bool
    {
        $in = @fopen($file, 'rb');
        $crc = $in ? @hash_file('crc32b', $file) : false;
        if ($crc === false) {
            return false;
        }
        $e = $this->entry($name, (int) fstat($in)['size'], $mtime, $mode);
        $e['crc'] = (int) hexdec($crc);
        $e['csize'] = $e['usize'];
        $this->write($fp, $this->local($e));
        $this->pos += pump($in, $fp, $e['usize']);
        $this->close($e);
        return true;
    }

    /** 大きなファイルを少しずつ追加する: begin → chunk … → end (シークできる出力専用) */
    public function begin($fp, string $name, int $size, int $mtime, int $mode, bool $deflate): void
    {
        $this->open = $this->entry($name, $size, $mtime, $mode);
        $this->open['method'] = $deflate ? 8 : 0;
        $this->open['usize'] = $this->open['csize'] = 0;
        $this->open['hash'] = hash_init('crc32b');
        $this->write($fp, $this->local($this->open));
    }

    public function chunk($fp, string $data, bool $last): void
    {
        hash_update($this->open['hash'], $data);
        $this->open['usize'] += strlen($data);
        if ($this->open['method'] === 8) {
            // 塊ごとに独立させておけば、別のリクエストで続きから書ける
            $data = deflate_add(deflate_init(ZLIB_ENCODING_RAW), $data, $last ? ZLIB_FINISH : ZLIB_FULL_FLUSH);
        }
        $this->open['csize'] += strlen($data);
        $this->write($fp, $data);
    }

    public function end($fp): void
    {
        $e = $this->open;
        $e['crc'] = (int) hexdec(hash_final($e['hash']));
        fseek($fp, $e['offset']);
        fwrite($fp, $this->local($e));                  // 仮のヘッダーを確定した値で上書きする
        fseek($fp, $this->pos);
        $this->close($e);
        $this->open = [];
    }

    public function finish($fp): void
    {
        $start = $this->pos;
        $size = strlen($this->central);
        $tail = '';
        if ($this->count >= 0xFFFF || $start + $size >= self::MAX32) {
            $tail = pack('VPvvVVPPPP', 0x06064b50, 44, 0x032D, 45, 0, 0, $this->count, $this->count, $size, $start)
                . pack('VVPV', 0x07064b50, 0, $start + $size, 1);
        }
        $n = min($this->count, 0xFFFF);
        $this->write($fp, $this->central . $tail . pack(
            'VvvvvVVv', 0x06054b50, 0, 0, $n, $n, min($size, self::MAX32), min($start, self::MAX32), 0
        ));
    }

    private function entry(string $name, int $size, int $mtime, int $mode): array
    {
        return [
            'name' => $name, 'method' => 0, 'crc' => 0, 'csize' => 0, 'usize' => $size, 'offset' => $this->pos,
            'mtime' => max(0, min($mtime, self::MAX32)), 'mode' => $mode, 'big' => $size >= 0xF0000000,
        ];
    }

    private function write($fp, string $s): void
    {
        if (@fwrite($fp, $s) !== strlen($s)) {
            fail(507, 'no_space', 'Could not write the archive. The disk may be full.');
        }
        $this->pos += strlen($s);
    }

    /** ローカル/セントラル両ヘッダーに共通する部分 (version needed 〜 CRC) */
    private static function common(array $e, bool $zip64): string
    {
        $d = getdate(max($e['mtime'], 315619200));      // ZIP の日時は1980年以降のみ
        return pack(
            'vvvvvV', $zip64 ? 45 : 20, 0x0800, $e['method'],
            $d['hours'] << 11 | $d['minutes'] << 5 | $d['seconds'] >> 1,
            (min($d['year'], 2107) - 1980) << 9 | $d['mon'] << 5 | $d['mday'], $e['crc']
        );
    }

    private function local(array $e): string
    {
        $extra = pack('vvCV', 0x5455, 5, 1, $e['mtime']);
        $sizes = [$e['csize'], $e['usize']];
        if ($e['big']) {
            $extra = pack('vvPP', 1, 16, $e['usize'], $e['csize']) . $extra;
            $sizes = [self::MAX32, self::MAX32];
        }
        return pack('V', 0x04034b50) . self::common($e, $e['big'])
            . pack('VVvv', $sizes[0], $sizes[1], strlen($e['name']), strlen($extra)) . $e['name'] . $extra;
    }

    private function close(array $e): void
    {
        $z = '';
        foreach (['usize', 'csize', 'offset'] as $k) {
            if ($e[$k] >= self::MAX32) {
                $z .= pack('P', $e[$k]);
                $e[$k] = self::MAX32;
            }
        }
        $extra = ($z === '' ? '' : pack('vv', 1, strlen($z)) . $z) . pack('vvCV', 0x5455, 5, 1, $e['mtime']);
        $dir = str_ends_with($e['name'], '/');
        $attr = ($dir ? 0040000 : 0100000) << 16 | ($e['mode'] & 0777) << 16 | ($dir ? 0x10 : 0);
        $this->central .= pack('Vv', 0x02014b50, 0x032D) . self::common($e, $e['big'] || $z !== '')
            . pack('VVvvvvvVV', $e['csize'], $e['usize'], strlen($e['name']), strlen($extra), 0, 0, 0, $attr, $e['offset'])
            . $e['name'] . $extra;
        $this->count++;
    }
}

/** 選択した項目に、ZIP の中で重ならない名前を割り当てる: [絶対パス, 名前] の配列 */
function archive_names(array $paths): array
{
    $used = [];
    $out = [];
    foreach ($paths as $p) {
        $name = $try = base($p);
        for ($i = 1; isset($used[$try]); $i++) {
            $try = preg_replace('/^(.+?)(\.[^.]+)?$/s', "\$1 ($i)\$2", $name);
        }
        $used[$try] = true;
        $out[] = [$p, $try];
    }
    return $out;
}

/** UTF-8 でない名前 (日本語 Windows で作られた ZIP の中や、昔のサーバーから移したファイル) を UTF-8 にする */
function decode_name(string $raw): string
{
    if (preg_match('//u', $raw) === 1 || !function_exists('mb_check_encoding')) {
        return $raw;
    }
    $order = ['zh' => ['GB18030', 'SJIS-win', 'UHC'], 'ko' => ['UHC', 'SJIS-win', 'GB18030']][lang()] ?? ['SJIS-win', 'GB18030', 'UHC'];
    foreach ($order as $enc) {
        if (mb_check_encoding($raw, $enc)) {
            return (string) mb_convert_encoding($raw, 'UTF-8', $enc);
        }
    }
    return $raw;
}

const ARCHIVE = '/\.(?:zip|tar|tar\.gz|tgz|tar\.bz2|tbz2?|gz)$/i';

/* ============================================================================
 * 9. 長時間処理 (コピー/移動/削除/権限変更/圧縮/解凍)
 *    budget (秒) を指定すると、時間内に進めた分を保存して応答し、api=job で続きを実行する。
 *    画面側はこれを繰り返すので、実行時間に制限のあるサーバーでも大量のファイルを扱える。
 *    budget を省略すると (curl などでは) 最後まで実行してから応答する。
 * ========================================================================= */

final class Job
{
    private string $id = '';
    private string $phase = 'scan';   // scan → work → (sweep) → done
    private array $stack = [];        // 走査待ち "番号:相対パス"
    private array $todo = [];         // 処理待ち "種類+番号:サイズ:相対パス"
    private int $at = 0;
    private array $cur = [];          // 大きなファイルの途中経過
    private array $keep = [];         // 移動できなかったので元を消してはいけないもの
    private int $total = 0;
    private int $size = 0;
    private int $bytes = 0;
    private int $failed = 0;
    private array $errors = [];
    private array $result = [];
    private ?ZipOut $zip = null;
    private ?\ZipArchive $src = null;
    private float $deadline = INF;

    /** @param list<array{0: string, 1: string}> $roots [元, 先] の組 */
    private function __construct(private string $op, private array $roots, private array $opt)
    {
        foreach (array_reverse(array_keys($roots)) as $i) {
            $this->stack[] = "$i:";
        }
    }

    public function __serialize(): array
    {
        $v = get_object_vars($this);
        unset($v['src'], $v['deadline']);
        return $v;
    }

    public function __unserialize(array $v): void
    {
        foreach ($v as $k => $x) {
            $this->$k = $x;
        }
    }

    public static function start(string $op, array $roots, array $opt = []): array
    {
        return (new self($op, $roots, $opt))->run(null);
    }

    public static function resume(string $id, bool $cancel): array
    {
        $file = data_dir('jobs') . '/' . $id;
        $fp = preg_match('/^[0-9a-f]{32}$/', $id) ? @fopen($file, 'r+b') : false;
        if (!$fp || !flock($fp, LOCK_EX)) {
            fail(404, 'not_found', 'No such job.');
        }
        $job = @unserialize((string) stream_get_contents($fp), ['allowed_classes' => [self::class, ZipOut::class, \HashContext::class]]);
        if (!$job instanceof self) {
            fail(404, 'not_found', 'No such job.');
        }
        if ($cancel) {
            $job->cleanup();
            @unlink($file);
            return ['ok' => true, 'done' => true, 'cancelled' => true];
        }
        return $job->run($fp);
    }

    private function run($state): array
    {
        try_call('set_time_limit', 0);
        try_call('ignore_user_abort', true);
        $budget = min(30.0, (float) param('budget', '0'));
        $this->deadline = $budget > 0 ? microtime(true) + $budget : INF;
        try {
            while ($this->phase !== 'done') {
                $this->step();
                if ($this->late()) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $this->cleanup();
            if ($this->id !== '') {
                @unlink(data_dir('jobs') . '/' . $this->id);
            }
            throw $e;
        }
        if ($this->phase !== 'done' || $state) {      // 完了後も結果を残し、応答が届かなかった場合の再試行に備える
            $this->save($state);
        }
        return $this->report();
    }

    private function late(): bool
    {
        return microtime(true) >= $this->deadline;
    }

    private function save($fp): void
    {
        if (!$fp) {
            $this->id = bin2hex(random_bytes(16));
            $fp = @fopen(data_dir('jobs') . '/' . $this->id, 'c+b');
        }
        $data = serialize($this);
        if (!$fp || !flock($fp, LOCK_EX) || !rewind($fp) || !ftruncate($fp, 0) || @fwrite($fp, $data) !== strlen($data) || !fflush($fp)) {
            $this->cleanup();
            fail(507, 'no_space', 'Could not save the progress. The disk may be full.');
        }
        fclose($fp);
    }

    private function cleanup(): void
    {
        foreach ([$this->cur['tmp'] ?? '', $this->opt['tmp'] ?? ''] as $f) {
            if ($f !== '') {
                @unlink($f);
            }
        }
    }

    private function report(): array
    {
        $done = $this->phase === 'done';
        $r = [
            'ok' => !$done || $this->failed === 0, 'done' => $done, 'count' => max(0, $this->at - $this->failed),
            'total' => $this->total, 'bytes' => $this->bytes, 'size' => $this->size,
        ];
        if (!$done) {
            $r['job'] = $this->id;
        } elseif ($this->failed > 0) {
            $text = "$this->failed item(s) could not be processed.";
            if ($this->at <= $this->failed && count($this->errors) > 0) {     // 何も成功していない
                fail(403, $this->errors[0]['code'], $this->errors[0]['message'], ['errors' => $this->errors]);
            }
            $r['error'] = ['code' => 'partial', 'message' => $text];
            $r['failed'] = $this->failed;
            $r['errors'] = $this->errors;
        }
        if ($done) {
            $r['items'] = array_map(static fn(string $p): array => item($p), array_values(array_filter($this->result, 'file_exists')));
        }
        return $r;
    }

    private function error(string $path, string $code, string $message): void
    {
        $this->failed++;
        if (count($this->errors) < 50) {
            $this->errors[] = ['path' => $path, 'code' => $code, 'message' => $message . ': ' . $path];
        }
    }

    private function step(): void
    {
        if ($this->op === 'unzip') {
            $this->phase = $this->extract() ? 'work' : 'done';
        } elseif ($this->phase === 'scan') {
            if ($this->stack) {
                $this->scan((string) array_pop($this->stack));
            } else {
                $this->phase = 'work';
            }
        } elseif ($this->at < count($this->todo)) {
            // 削除と権限変更は、子を先に処理するため末尾から進める
            $back = $this->phase === 'sweep' || $this->op === 'delete' || $this->op === 'chmod';
            $entry = $this->todo[$back ? count($this->todo) - 1 - $this->at : $this->at];
            [$head, $size, $sub] = explode(':', $entry, 3);
            [$from, $to] = $this->roots[(int) substr($head, 1)];
            try {
                $finished = $this->phase === 'sweep'
                    ? $this->sweep($head[0], $from . $sub)
                    : $this->work($head[0], $from . $sub, $to . $sub, (int) $size);
            } catch (ApiError $e) {
                if ($e->status === 507) {            // 容量不足は続けても無駄なので全体を止める
                    throw $e;
                }
                $this->error(map(rel($from . $sub)), $e->id, $e->getMessage());
                $this->keep[$from . $sub] = true;
                $finished = true;
            }
            if ($finished) {
                $this->at++;
                $this->cur = [];
            }
        } elseif ($this->op === 'move' && $this->phase === 'work') {
            $this->phase = 'sweep';
            $this->at = 0;
        } else {
            if ($this->op === 'zip') {
                $this->zip ??= new ZipOut();
                $fp = open_work($this->opt['tmp'], 'c+b');
                fseek($fp, $this->zip->pos);
                $this->zip->finish($fp);
                fclose($fp);
                $this->result[] = place($this->opt['tmp'], $this->opt['dest'], 'rename');
            } else {
                $this->result = array_column($this->op === 'delete' ? [] : $this->roots, 1);
            }
            $this->phase = 'done';
            $this->todo = [];
        }
    }

    private function scan(string $entry): void
    {
        [$i, $sub] = explode(':', $entry, 2);
        [$src, $dst] = $this->roots[(int) $i];
        $p = $src . $sub;
        if ($sub === '' && $this->op === 'move' && !file_exists($dst) && !is_link($dst)
            && !own_htaccess($dst) && self::sameDisk($p, $dst) && @rename($p, $dst)) {
            $this->total++;                          // 同じディスク内の移動は一瞬で終わる
            $this->result[] = $dst;
            $this->roots[(int) $i] = [$dst, $dst];
            return;
        }
        if (base($p) === base(data_dir()) && real($p) === real(data_dir())) {
            return;                                  // このアプリの保存データは対象にしない
        }
        $type = is_link($p) ? 'l' : (is_dir($p) ? 'd' : (is_file($p) ? 'f' : 'o'));   // o = ソケットや FIFO
        $size = $type === 'f' ? (int) @filesize($p) : 0;
        $this->todo[] = "$type$i:$size:$sub";
        $this->total++;
        $this->size += $size;
        if ($type === 'd') {
            if ($this->op === 'chmod' && $this->opt['target'] !== 'files' && !(is_readable($p) && is_executable($p))) {
                try_call('chmod', $p, 0700);                    // 誤って開けなくしたディレクトリも、中までたどって直せるようにする
            }
            $names = @scandir($p, SCANDIR_SORT_DESCENDING);
            if ($names === false) {
                $this->error(map(rel($p)), 'denied', 'Permission denied');
                $this->keep[$p] = true;
            }
            foreach ($names ?: [] as $n) {
                if ($n !== '.' && $n !== '..') {
                    $this->stack[] = "$i:$sub/$n";
                }
            }
        }
    }

    private static function sameDisk(string $src, string $dst): bool
    {
        return (@lstat($src)['dev'] ?? -1) === (@stat(dirname($dst))['dev'] ?? -2);
    }

    /** 1件処理する。大きなファイルの途中で時間切れになったら false */
    private function work(string $type, string $src, string $dst, int $size): bool
    {
        $label = map(rel($src));
        switch ($this->op) {
            case 'delete':
                if ($type !== 'd') {
                    drop_thumbs($src);
                }
                if (!($type === 'd' ? @rmdir($src) : @unlink($src)) && (file_exists($src) || is_link($src))) {
                    $this->error($label, 'denied', 'Could not delete');
                }
                return true;

            case 'chmod':
                $want = $this->opt['target'];
                if ($type !== 'l' && ($want === 'all' || $want === ($type === 'd' ? 'dirs' : 'files'))) {
                    guard_access($src, $this->opt['mode']);
                    if (!try_call('chmod', $src, $this->opt['mode'])) {
                        $this->error($label, 'denied', 'Could not change the permissions');
                    }
                }
                return true;

            case 'zip':
                return $this->pack($type, $src, $dst, $size);

            default:
                return $this->copy($type, $src, $dst, $size);
        }
    }

    private function copy(string $type, string $src, string $dst, int $size): bool
    {
        guard_place(dirname($dst));                  // リンクになっているディレクトリに結合するときも、外には書かない
        $exists = file_exists($dst) || is_link($dst);
        if ($type === 'd') {
            if (!is_dir($dst) && ($exists || !@mkdir($dst, (int) fileperms($src) & 0777 | 0700))) {
                fail(409, $exists ? 'exists' : 'denied', 'Could not create the directory');
            }
            return true;
        }
        if ($exists && ($this->opt['conflict'] === 'skip' || is_dir($dst))) {
            if ($this->opt['conflict'] !== 'skip') {
                fail(409, 'is_dir', 'A directory with the same name exists');
            }
            $this->keep[$src] = true;
            return true;
        }
        if ($type === 'l') {
            $tmp = dirname($dst) . '/.' . bin2hex(random_bytes(8)) . '.tmp';
            if (!try_call('symlink', (string) try_call('readlink', $src), $tmp) || !@rename($tmp, $dst)) {
                @unlink($tmp);
                fail(403, 'denied', 'Could not copy the symbolic link');
            }
            return true;
        }
        if ($type === 'o' || !is_readable($src)) {
            fail(403, 'denied', 'Permission denied or not a regular file');
        }
        if ($this->op === 'move' && !own_htaccess($dst) && self::sameDisk($src, $dst)) {
            if ($exists) {
                drop_thumbs($dst);
            }
            if (@rename($src, $dst)) {
                $this->bytes += $size;
                return true;
            }
        }
        $this->cur = $this->cur ?: ['tmp' => temp_file(), 'off' => 0];
        $tmp = $this->cur['tmp'];
        if ($size <= 32 << 20) {
            if (!@copy($src, $tmp)) {
                @unlink($tmp);
                fail(507, 'no_space', 'Could not write the file. The disk may be full.');
            }
            $this->bytes += $size;
        } else {
            $in = @fopen($src, 'rb') ?: fail(403, 'denied', 'Permission denied');
            $out = open_work($tmp, 'c+b');
            fseek($in, $this->cur['off']);
            fseek($out, $this->cur['off']);
            do {
                $n = pump($in, $out, 8 << 20);
                $this->cur['off'] += $n;
                $this->bytes += $n;
            } while ($n > 0 && !$this->late());
            if ($n > 0 && $this->cur['off'] < $size) {
                return false;
            }
        }
        clearstatcache();
        if (filesize($tmp) !== filesize($src)) {
            @unlink($tmp);
            fail(500, 'io', 'The file changed or could not be read completely');
        }
        place($tmp, $dst, 'overwrite', (int) filemtime($src), (int) fileperms($src) & 0777);
        return true;
    }

    /** コピーし終えた移動元を消す */
    private function sweep(string $type, string $src): bool
    {
        if (!isset($this->keep[$src])) {
            $type === 'd' ? @rmdir($src) : @unlink($src);
        }
        return true;
    }

    private function pack(string $type, string $src, string $name, int $size): bool
    {
        if ($type === 'o') {
            fail(403, 'denied', 'Not a regular file');
        }
        if ($type === 'l') {                         // リンクは、最上位の内側にあるファイルだけ中身を入れる
            if (!is_file($src) || !inside(real($src), root_real())) {
                return true;
            }
            $size = (int) filesize($src);
        }
        $this->zip ??= new ZipOut();
        $fp = open_work($this->opt['tmp'], 'c+b');
        fseek($fp, $this->zip->pos);
        $name = decode_name($name);
        $mtime = (int) @filemtime($src);
        $mode = (int) @fileperms($src);
        $deflate = !preg_match(PACKED, ext($name));
        if ($type === 'd') {
            $this->zip->add($fp, "$name/", '', $mtime, $mode);
            return true;
        }
        if ($size <= ZipOut::CHUNK) {
            $data = @file_get_contents($src);
            if ($data === false) {
                fail(403, 'denied', 'Permission denied');
            }
            $this->zip->add($fp, $name, $data, $mtime, $mode, $deflate);
            $this->bytes += $size;
            return true;
        }
        $in = @fopen($src, 'rb');
        if (!$in) {
            fail(403, 'denied', 'Permission denied');
        }
        if (!$this->cur) {
            $this->zip->begin($fp, $name, $size, $mtime, $mode, $deflate);
            $this->cur = ['off' => 0];
        }
        fseek($in, $this->cur['off']);
        do {
            $data = (string) stream_get_contents($in, ZipOut::CHUNK);
            $n = strlen($data);
            $this->cur['off'] += $n;
            $this->bytes += $n;
            $last = $n < ZipOut::CHUNK || $this->cur['off'] >= $size;
            $this->zip->chunk($fp, $data, $last);
        } while (!$last && !$this->late());
        if ($last) {
            $this->zip->end($fp);
        }
        return $last;
    }

    /* ---- 解凍 ---- */

    /** 1件 (tar 系は全体を一度に) 展開する。続きがあれば true */
    private function extract(): bool
    {
        [$file, $dest] = $this->roots[0];
        $this->result = [$dest];
        if (!str_ends_with(strtolower($file), '.zip')) {
            $this->untar($file, $dest);
            return false;
        }
        if ($this->src === null) {
            if (!class_exists('ZipArchive')) {
                fail(501, 'unsupported', 'The PHP "zip" extension is not installed on this server.');
            }
            $this->src = new \ZipArchive();
            if ($this->src->open($file, \ZipArchive::RDONLY) !== true) {
                fail(422, 'not_archive', 'This is not a valid ZIP file.');
            }
            $this->src->setPassword($this->opt['password']);
            if ($this->phase === 'scan') {
                $this->inspect();
            }
        }
        if ($this->at < $this->total) {
            $i = $this->at++;
            $st = $this->src->statIndex($i, \ZipArchive::FL_ENC_RAW);
            if ($st !== false) {
                $this->extractOne($i, $st, $dest);
            }
        }
        return $this->at < $this->total;
    }

    /** 展開を始める前に、容量とパスワードを確かめる */
    private function inspect(): void
    {
        $z = $this->src;
        $this->total = $z->numFiles;
        $locked = null;
        for ($i = 0; $i < $z->numFiles; $i++) {
            $st = $z->statIndex($i, \ZipArchive::FL_ENC_RAW);
            $this->size += $st['size'] ?? 0;
            if (($st['encryption_method'] ?? 0) !== 0) {
                $locked ??= $i;
            }
        }
        $free = try_call('disk_free_space', root());
        if ($free !== false && $this->size > $free) {
            fail(507, 'no_space', 'Not enough disk space to extract this archive.');
        }
        if ($locked !== null) {
            $in = $this->opt['password'] === '' ? false : @$z->getStreamIndex($locked);
            if (!$in || @fread($in, 1) === false) {
                fail(422, 'password', $this->opt['password'] === ''
                    ? 'This archive is encrypted. Specify "password".' : 'Wrong password.');
            }
        }
    }

    private function extractOne(int $i, array $st, string $dest): void
    {
        $name = str_replace('\\', '/', decode_name($st['name']));
        if (str_starts_with($name, '__MACOSX/')) {
            return;
        }
        $this->src->getExternalAttributesIndex($i, $os, $attr);
        $mode = $os === \ZipArchive::OPSYS_UNIX ? $attr >> 16 : 0;
        if (($mode & 0170000) === 0120000) {
            $this->error(map($name), 'link', 'Symbolic links in archives are not extracted');
            return;
        }
        $path = $this->entryPath($dest, $name);
        if ($path === null || str_ends_with($name, '/')) {
            return;
        }
        $in = @$this->src->getStreamIndex($i);
        $this->put($in, $path, $name, $st['size'], $st['mtime'], $mode);
    }

    /** アーカイブ内の名前から展開先を決める。".." で外に出ようとするもの (Zip Slip) は拒否する */
    private function entryPath(string $dest, string $name): ?string
    {
        $segs = array_filter(explode('/', $name), static fn(string $s): bool => $s !== '' && $s !== '.');
        try {
            foreach ($segs as $s) {
                check_name($s);
            }
            $path = rtrim($dest . '/' . implode('/', $segs), '/');
            make_dir(str_ends_with($name, '/') ? $path : dirname($path));
            return $path;
        } catch (ApiError $e) {
            $this->error(map($name), $e->id, 'Skipped an unsafe or unusable path');
            return null;
        }
    }

    private function put($in, string $path, string $name, int $size, int $mtime, int $mode): void
    {
        $this->cur = ['tmp' => temp_file()];
        $tmp = $this->cur['tmp'];
        $out = open_work($tmp, 'wb');
        $n = $in ? pump($in, $out, $size) : -1;
        fclose($out);
        if ($n === $size && $this->src !== null) {
            error_clear_last();                      // 末尾まで読むと zip 拡張が CRC を照合する
            @fread($in, 1);
            $n = error_get_last() === null ? $n : -1;
        }
        $this->bytes += max(0, $n);
        if ($n !== $size) {
            @unlink($tmp);
            $this->error(map($name), 'corrupt', 'Could not extract (broken or unsupported compression)');
            return;
        }
        try {
            place($tmp, $path, $this->opt['conflict'], $mtime, $mode & 0111 ? 0755 : FILE_PERM);
        } catch (ApiError $e) {
            @unlink($tmp);
            $this->error(map($name), $e->id, 'Could not write');
        }
        $this->cur = [];
    }

    private function untar(string $file, string $dest): void
    {
        $lower = strtolower($file);
        $isTar = !str_ends_with($lower, '.gz') || str_ends_with($lower, '.tar.gz');
        $scheme = match (true) {
            str_ends_with($lower, 'gz') => 'compress.zlib://',
            str_ends_with($lower, 'bz2') || str_ends_with($lower, 'tbz') => 'compress.bzip2://',
            default => '',
        };
        if ($scheme !== '' && !in_array(rtrim($scheme, ':/'), stream_get_wrappers(), true)) {
            fail(501, 'unsupported', 'The PHP extension for this format is not installed on this server.');
        }
        $fp = @fopen($scheme . $file, 'rb');
        if (!$fp) {
            fail(422, 'not_archive', 'Could not open the archive.');
        }
        if (!$isTar) {                               // 単体の .gz
            $this->at = $this->total = 1;
            $path = $this->entryPath($dest, substr(base($file), 0, -3));
            if ($path !== null) {
                $this->cur = ['tmp' => temp_file()];
                $this->bytes = pump($fp, $out = open_work($this->cur['tmp'], 'wb'));
                fclose($out);
                $this->result = [place($this->cur['tmp'], $path, $this->opt['conflict'], (int) filemtime($file))];
                $this->cur = [];
            }
            return;
        }
        $read = static function (int $n) use ($fp): string {
            for ($s = ''; strlen($s) < $n && !feof($fp); $s .= $b) {
                $b = (string) fread($fp, $n - strlen($s));
                if ($b === '') {
                    break;
                }
            }
            return $s;
        };
        $long = $big = null;
        while (strlen($head = $read(512)) === 512 && trim($head, "\0") !== '') {
            $f = unpack('a100name/a8mode/a8uid/a8gid/a12size/a12mtime/a8sum/a1type/a100link/a6magic/a2ver/a80own/a155prefix', $head);
            $num = static fn(string $s): int => ord($s[0] ?? "\0") & 0x80
                ? (int) hexdec(bin2hex(substr($s, -7)))                       // 8GB を超えるファイルの表記
                : (int) octdec(preg_replace('/[^0-7]/', '', $s) ?: '0');
            $sum = array_sum(unpack('C*', substr_replace($head, '        ', 148, 8)));
            if ($sum !== $num($f['sum'])) {
                fail(422, 'not_archive', 'This is not a valid tar archive, or it is broken.');
            }
            $size = $big ?? $num($f['size']);
            $big = null;
            $pad = (512 - $size % 512) % 512;
            $type = $f['type'];
            if ($type === 'L' || $type === 'x') {    // 長い名前 (GNU / PAX)
                $data = $read(min($size, 1 << 20));
                if ($type === 'L') {
                    $long = rtrim($data, "\0");
                } else {
                    $long = preg_match('/^\d+ path=(.*)$/m', $data, $m) ? $m[1] : $long;
                    $big = preg_match('/^\d+ size=(\d+)$/m', $data, $m) ? (int) $m[1] : null;
                }
                $read($pad);
                continue;
            }
            $prefix = str_starts_with($f['magic'], 'ustar') && $f['ver'] === '00' ? rtrim($f['prefix'], "\0") : '';
            $name = decode_name($long ?? ltrim($prefix . '/' . rtrim($f['name'], "\0"), '/'));
            $long = null;
            $this->total++;
            $this->at++;
            $body = $size;
            if ($type === '5') {
                $this->entryPath($dest, rtrim($name, '/') . '/');
            } elseif (in_array($type, ['0', "\0", '7', ''], true)) {
                $path = $this->entryPath($dest, $name);
                if ($path !== null) {
                    $this->put($fp, $path, $name, $size, $num($f['mtime']), $num($f['mode']));
                    $body = 0;
                }
            } elseif ($type !== 'g') {
                $this->error(map($name), 'link', 'Links in archives are not extracted');
            }
            for ($skip = $body + $pad; $skip > 0; $skip -= strlen($b)) {
                $b = $read(min($skip, 1 << 18));
                if ($b === '') {
                    break;
                }
            }
        }
        if ($this->total === 0) {
            fail(422, 'not_archive', 'This is not a valid tar archive, or it is empty.');
        }
    }
}

/* ============================================================================
 * 10. API  (?api=操作名)
 *     引数はクエリ・フォーム・JSON のどれでも渡せる。使用例は画面の「API の使い方」を参照。
 * ========================================================================= */

/** 操作名 => 受け付けるメソッド。GET (HEAD) は読み取り専用で、変更は必ずそれ以外のメソッドで行う */
const ACTIONS = [
    'list' => 'GET', 'info' => 'GET', 'search' => 'GET', 'read' => 'GET', 'raw' => 'GET',
    'download' => 'GET POST', 'thumb' => 'GET POST', 'upload' => 'GET POST PUT PATCH',
    'mkdir' => 'POST', 'create' => 'POST', 'save' => 'POST', 'rename' => 'POST', 'copy' => 'POST',
    'move' => 'POST', 'delete' => 'POST DELETE', 'chmod' => 'POST', 'zip' => 'POST', 'unzip' => 'POST',
    'job' => 'POST', 'settings' => 'POST', 'password' => 'POST', 'htaccess' => 'POST',
    'login' => 'POST', 'logout' => 'POST', 'ping' => 'GET',
];

const CONFLICTS = ['overwrite', 'rename', 'skip', 'error'];

/** 上限を超えたファイルや項目は PHP が黙って捨てる。一部だけ処理して「成功」と答えないよう、先に断る */
function refuse_truncated(string $warning): void
{
    if (preg_match('/(file uploads|Input variables|body parts)\b.*exceeded/i', $warning, $m)) {
        fail(413, 'too_large', $m[1] === 'Input variables'
            ? 'Too many form fields (max_input_vars = ' . ini_get('max_input_vars') . '). Send the request as JSON. Nothing was changed.'
            : 'Too many files in one request (max_file_uploads = ' . ini_get('max_file_uploads') . '). Split them into several requests. Nothing was saved.');
    }
}

/** クエリ・フォーム・JSON 本文をまとめた引数 */
function input(): array
{
    static $in = null;
    if ($in !== null) {
        return $in;
    }
    refuse_truncated(startup_warning());
    $in = $_POST + $_GET;
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if (($_GET['api'] ?? '') === 'upload' || method() === 'GET') {
        return $in;                                  // アップロードの本文はファイルの中身なので解釈しない
    }
    if ($type === 'application/json' || isset($_POST['json'])) {
        $body = is_string($_POST['json'] ?? null) ? $_POST['json'] : (string) file_get_contents('php://input', length: (32 << 20) + 1);
        if (strlen($body) > 32 << 20) {
            fail(413, 'too_large', 'The JSON body is larger than 32 MB. Use "upload" for large files. Nothing was changed.');
        }
        $json = json_decode($body, true, 32);
        if (!is_array($json)) {
            fail(400, 'bad_request', 'The request body is not valid JSON.');
        }
        $in = $json + $in;
    } elseif (method() !== 'POST') {
        $body = (string) file_get_contents('php://input', length: (1 << 20) + 1);
        if (strlen($body) > 1 << 20) {               // 途中で切れたパスは、別のファイルを指してしまう
            fail(413, 'too_large', 'The form body is larger than 1 MB. Send the request as JSON. Nothing was changed.');
        }
        error_clear_last();
        @parse_str($body, $form);
        refuse_truncated(error_get_last()['message'] ?? '');
        $in = $form + $in;
    }
    return $in;
}

function param(string $key, ?string $default = null): string
{
    $v = input()[$key] ?? $default;
    if (is_bool($v)) {
        return $v ? '1' : '0';
    }
    if (is_int($v) || is_float($v)) {
        return (string) $v;
    }
    if (!is_string($v)) {
        fail(400, 'bad_request', "Specify \"$key\".");
    }
    return $v;
}

function flag(string $key, bool $default = false): bool
{
    return in_array(strtolower(param($key, $default ? '1' : '0')), ['1', 'true', 'on', 'yes'], true);
}

function conflict_param(string $default): string
{
    $v = param('conflict', $default);
    if (!in_array($v, CONFLICTS, true)) {
        fail(400, 'bad_request', '"conflict" must be one of: ' . implode(', ', CONFLICTS));
    }
    return $v;
}

/** 操作対象 (path または paths[]) を検証済みの絶対パスで返す。$self はリンク自体を対象にするか */
function path_list(bool $self): array
{
    $in = input();
    $list = $in['paths'] ?? $in['path'] ?? [];
    $out = [];
    foreach (is_array($list) ? $list : [$list] as $p) {
        if (!is_string($p)) {
            fail(400, 'bad_request', '"paths" must be a list of strings.');
        }
        $abs = locate($p, $self);
        $out[$abs] = $abs;
    }
    if (!$out) {
        fail(400, 'no_path', 'Specify "path" or "paths".');
    }
    // 親と子が両方選ばれていたら、親だけを処理する
    return array_values(array_filter($out, static function (string $p) use ($out): bool {
        for ($up = dirname($p); strlen($up) > 1 && $up !== $p; $up = dirname($up)) {
            if (isset($out[$up])) {
                return false;
            }
        }
        return true;
    }));
}

/** 最上位そのものや、アプリ本体を含む場所を変更させない */
function guard_paths(array $paths): array
{
    foreach ($paths as $p) {
        if ($p === full('')) {
            fail(403, 'root', 'The top directory itself cannot be changed.');
        }
        guard_self($p);
    }
    return $paths;
}

function api(string $action): never
{
    if (!isset(ACTIONS[$action])) {
        fail(404, 'bad_action', 'Unknown API. Available: ' . implode(', ', array_keys(ACTIONS)));
    }
    $method = method() === 'HEAD' ? 'GET' : method();
    if (!in_array($method, explode(' ', ACTIONS[$action]), true)) {
        header('Allow: ' . str_replace(' ', ', ', ACTIONS[$action]) . ', OPTIONS');
        fail(405, 'method', "\"$action\" accepts: " . ACTIONS[$action]);
    }
    if ($action === 'ping') {                        // 画面が古い CSRF トークンを取り直すためにも使う
        // range: 前段の nginx などが Range を取り除いていないか (動画のシークの方法を画面側で選ぶ)
        respond(['ok' => true, 'range' => isset($_SERVER['HTTP_RANGE'])] + (is_ui() && has_session() ? ['csrf' => $_SESSION['csrf']] : []));
    }
    clearstatcache(true);
    if ($action === 'login') {
        api_login();
    }
    authenticate($method !== 'GET' && $action !== 'download');
    $r = match ($action) {
        'list' => api_list(), 'info' => api_info(), 'search' => api_search(), 'read' => api_read(),
        'raw' => send_file(locate(param('path')), true), 'download' => api_download(),
        'thumb' => api_thumb(), 'upload' => $method === 'GET' ? api_upload_status() : api_upload(),
        'mkdir' => api_mkdir(), 'create' => api_create(), 'save' => api_save(), 'rename' => api_rename(),
        'copy', 'move' => api_transfer($action), 'delete' => api_delete(), 'chmod' => api_chmod(),
        'zip' => api_zip(), 'unzip' => api_unzip(), 'job' => Job::resume(param('id'), flag('cancel')),
        'settings' => api_settings(), 'password' => api_password(), 'htaccess' => api_htaccess(),
        'logout' => api_logout(),
    };
    respond($r, $r['ok'] ? 200 : 207);
}

/* ---- ログイン ---- */

function api_login(): never
{
    if (in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '', ['cross-site', 'same-site'], true)) {
        fail(403, 'csrf', 'Cross-site login is not accepted.');
    }
    $form = !is_ui() && is_browser();                // ログイン画面からの通常のフォーム送信
    $failed = 'bad_login';
    try {
        $ok = attempt_login(param('user'), param('password'));
    } catch (ApiError $e) {
        if (!$form) {
            throw $e;
        }
        [$ok, $failed] = [false, $e->id];
    }
    if ($ok) {
        start_login_session(flag('remember'));
    }
    if ($form) {
        $query = array_filter(['path' => param('path', ''), 'failed' => $ok ? '' : $failed], static fn(string $v): bool => $v !== '');
        header('Location: ' . self_path() . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''), true, 303);
        exit;
    }
    if (!$ok) {
        fail(401, 'bad_login', 'Wrong user name or password.');
    }
    respond(['ok' => true, 'csrf' => $_SESSION['csrf']]);
}

function api_logout(): array
{
    end_session();
    return ['ok' => true];
}

function api_password(): array
{
    need_storage();
    if (!attempt_login(login_user(), param('current'))) {
        fail(403, 'bad_password', 'The current password is wrong.');
    }
    $user = trim(param('user', login_user()));
    $pass = param('password');
    if ($user === '' || preg_match('/[:\x00-\x1F\x7F]/', $user)) {   // Basic 認証では ":" を使えない
        fail(400, 'bad_name', 'This user name cannot be used.');
    }
    if (strlen($pass) < 8 || strlen($pass) > 72 || str_contains($pass, "\0")) {
        fail(400, 'weak_password', 'The password must be 8 to 72 bytes long.');
    }
    // 初期パスワードに戻したときは保存せず、画面の警告が再び出るようにする
    settings(['user' => $user, 'pass' => $pass === LOGIN_PASSWORD ? null : password_hash($pass, PASSWORD_BCRYPT, ['cost' => 10])]);
    $r = ['ok' => true, 'weak' => uses_default_password()];
    if (has_session()) {                             // 他の端末は自動的にログアウトされ、この端末だけ続けられる
        start_login_session(!empty($_SESSION['remember']));
        $r['csrf'] = $_SESSION['csrf'];
    }
    return $r;
}

function api_settings(): array
{
    $new = ['https' => flag('https'), 'subdomain' => flag('subdomain'), 'direct' => flag('direct')];
    if ($new != public_settings()) {
        need_storage();
        settings($new);
    }
    if (flag('clear_thumbs')) {
        foreach (walk(data_dir('thumbs'), '') as [$p, , $type]) {
            if ($type === 'f') {
                @unlink($p);
            }
        }
    }
    return ['ok' => true, 'settings' => public_settings()];
}

function public_settings(): array
{
    return array_intersect_key(settings(), ['https' => 1, 'subdomain' => 1, 'direct' => 1]);
}

/* ---- 参照 ---- */

function list_dir(string $abs): array
{
    if (!is_dir($abs)) {
        fail(400, 'not_dir', 'Not a directory. Use api=info or api=download for a file.');
    }
    $names = @scandir($abs);
    if ($names === false) {
        fail(403, 'denied', 'Permission denied: ' . map(rel($abs)));
    }
    $public = public_path($abs);
    $items = [];
    foreach ($names as $n) {
        if ($n !== '.' && $n !== '..') {
            $items[] = item(rtrim($abs, '/') . '/' . $n, rtrim($public, '/'));
        }
    }
    return [
        'ok' => true, 'path' => map(rel($abs)), 'abs' => map($abs), 'url' => public_url($public, true)[0] ?? null,
        'mode' => sprintf('%04o', (int) @fileperms($abs) & 07777), 'writable' => is_writable($abs), 'items' => $items,
    ];
}

function api_list(): array
{
    return list_dir(locate(param('path', '')));
}

function api_info(): array
{
    $abs = locate(param('path', ''));
    $it = item($abs);
    $st = (array) stat($abs);
    $it += [
        'abs' => map($abs),
        'owner' => (try_call('posix_getpwuid', $st['uid']) ?: [])['name'] ?? (string) $st['uid'],
        'group' => (try_call('posix_getgrgid', $st['gid']) ?: [])['name'] ?? (string) $st['gid'],
        'writable' => is_writable($abs),
    ];
    if ($it['type'] === 'dir') {
        $until = microtime(true) + 4;
        $sum = ['files' => 0, 'dirs' => -1, 'size' => 0, 'partial' => false];
        foreach (walk($abs, '') as [$p, , $type]) {
            $sum[$type === 'd' ? 'dirs' : 'files']++;
            $sum['size'] += $type === 'f' ? (int) @filesize($p) : 0;
            if (microtime(true) > $until) {
                $sum['partial'] = true;              // 大きすぎるときは途中までの値を返す
                break;
            }
        }
        $it = $sum + $it;
    } elseif (str_starts_with($it['mime'], 'image/') && ($dim = @getimagesize($abs)) && $dim[0] > 0) {
        $it['width'] = $dim[0];
        $it['height'] = $dim[1];
    }
    return ['ok' => true, 'item' => $it];
}

function api_search(): array
{
    $abs = locate(param('path', ''));
    $fold = static function (string $s): string {
        $s = class_exists('Normalizer') ? (\Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s) : $s;
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    };
    $terms = array_filter(preg_split('/\s+/u', $fold(trim(param('q')))) ?: [], static fn(string $t): bool => $t !== '');
    if (!$terms) {
        fail(400, 'bad_request', 'Specify "q".');
    }
    $until = microtime(true) + 8;
    $items = [];
    $more = false;
    foreach (walk($abs, '') as [$p, $name]) {
        if (count($items) >= 500 || microtime(true) > $until) {
            $more = true;
            break;
        }
        if ($name === '' || str_starts_with($p, data_dir() . '/')) {
            continue;
        }
        $hay = $fold(map(base($p)));
        foreach ($terms as $t) {
            if (!str_contains($hay, $t)) {
                continue 2;
            }
        }
        $items[] = item($p);
    }
    return ['ok' => true, 'path' => map(rel($abs)), 'items' => $items, 'more' => $more];
}

function etag(string $file): string
{
    clearstatcache(true, $file);
    $st = (array) stat($file);
    return dechex($st['mtime']) . '-' . dechex($st['size']) . '-' . dechex($st['ino']);
}

/** テキストを UTF-8 にする。[本文, 文字コード] を返し、バイナリや元に戻せない変換なら null */
function decode_text(string $raw): ?array
{
    if (str_starts_with($raw, "\xEF\xBB\xBF") && preg_match('//u', $raw) === 1) {
        return [substr($raw, 3), 'UTF-8 BOM'];
    }
    $utf16 = ["\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'][substr($raw, 0, 2)] ?? null;
    if ($utf16 === null) {
        if (str_contains($raw, "\0")) {
            return null;
        }
        if (preg_match('//u', $raw) === 1) {
            return [$raw, 'UTF-8'];
        }
    }
    if (!function_exists('mb_check_encoding')) {
        return null;
    }
    $list = $utf16 !== null ? [$utf16] : ([
        'zh' => ['GB18030', 'BIG-5', 'eucJP-win', 'SJIS-win'], 'ko' => ['UHC', 'eucJP-win', 'SJIS-win'],
    ][lang()] ?? ['eucJP-win', 'SJIS-win', 'GB18030', 'UHC']);
    $list[] = 'Windows-1252';
    foreach ($list as $enc) {
        $body = $utf16 !== null ? substr($raw, 2) : $raw;
        if (mb_check_encoding($body, $enc)) {
            $text = (string) mb_convert_encoding($body, 'UTF-8', $enc);
            if (mb_convert_encoding($text, $enc, 'UTF-8') === $body) {   // 保存したときに壊れないことを確かめる
                return [$text, $enc];
            }
        }
    }
    return null;
}

function encode_text(string $text, string $enc): string
{
    if ($enc === 'UTF-8' || $enc === 'UTF-8 BOM') {
        return ($enc === 'UTF-8' ? '' : "\xEF\xBB\xBF") . $text;
    }
    if (!in_array($enc, ['UTF-16LE', 'UTF-16BE', 'eucJP-win', 'SJIS-win', 'GB18030', 'BIG-5', 'UHC', 'Windows-1252'], true)) {
        fail(400, 'bad_request', 'Unknown encoding.');
    }
    $out = (string) mb_convert_encoding($text, $enc, 'UTF-8');
    if (mb_convert_encoding($out, 'UTF-8', $enc) !== $text) {
        fail(422, 'encoding', "Some characters cannot be saved in $enc.", ['encoding' => $enc]);
    }
    return (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF"][$enc] ?? '') . $out;
}

function api_read(): array
{
    $abs = locate(param('path'));
    if (!is_file($abs)) {
        fail(400, 'is_dir', 'Not a file.');
    }
    if (filesize($abs) > EDIT_MAX) {
        fail(413, 'too_large', 'This file is too large to edit.');
    }
    $raw = @file_get_contents($abs);
    if ($raw === false) {
        fail(403, 'denied', 'Permission denied.');
    }
    $text = decode_text($raw);
    if ($text === null) {
        fail(415, 'binary', 'This is not a text file.');
    }
    [$body, $enc] = $text;
    $crlf = substr_count($body, "\r\n");
    $eol = $crlf > substr_count($body, "\n") - $crlf ? 'crlf' : (str_contains($body, "\n") || !str_contains($body, "\r") ? 'lf' : 'cr');
    return [
        'ok' => true, 'content' => str_replace(["\r\n", "\r"], "\n", $body), 'encoding' => $enc, 'eol' => $eol,
        'etag' => etag($abs), 'writable' => is_writable($abs), 'item' => item($abs),
    ];
}

/* ---- ダウンロード ---- */

function disposition(string $type, string $name): string
{
    $name = map($name);
    $ascii = preg_replace('/[^\x20-\x7E]|["\\\\%\/]/', '_', $name);
    return "$type; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($name);
}

/**
 * ファイルを送る。Range (途中からの再開や動画のシーク) と条件付きリクエストに対応。
 * 前段の nginx が Range を取り除いてしまうサーバー (Xserver など) のために、X-Range でも受け付ける。
 */
function send_file(string $abs, bool $inline): never
{
    if (!is_file($abs)) {
        fail(400, 'is_dir', 'Not a file.');
    }
    $fp = @fopen($abs, 'rb');
    if (!$fp) {
        fail(403, 'denied', 'Permission denied.');
    }
    $st = fstat($fp);
    $size = $st['size'];
    $type = mime(base($abs));
    $inline = $inline && preg_match(INLINE_TYPES, $type) === 1;
    $etag = '"' . etag($abs) . '"';
    drop_buffers();
    header('Content-Type: ' . ($inline ? $type : (str_starts_with($type, 'text/') ? 'text/plain' : $type)));
    header('Content-Disposition: ' . disposition($inline ? 'inline' : 'attachment', base($abs)));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-cache');
    $range = trim($_SERVER['HTTP_RANGE'] ?? $_SERVER['HTTP_X_RANGE'] ?? '');
    // ブラウザーは動画や音楽を必ず Range 付きで求める。それが届いていないなら、シークできると答えてはいけない
    if ($range !== '' || !in_array($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '', ['video', 'audio'], true)) {
        header('Accept-Ranges: bytes');
    }
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $st['mtime']) . ' GMT');
    // SVG などを直接開かれても、このサイトの権限でスクリプトを動かさせない (PDF は sandbox だと表示できない)
    header($type === 'application/pdf'
        ? "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; object-src 'self'; frame-ancestors 'self'"
        : "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; media-src 'self'; frame-ancestors 'self'; sandbox");

    $none = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
    $since = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
    if ($none !== '' ? in_array($etag, array_map(static fn(string $t): string => preg_replace('~^\s*(?:W/)?|\s+$|-gzip(?="$)~', '', $t), explode(',', $none)), true)
        : ($since !== '' && strtotime($since) >= $st['mtime'])) {
        http_response_code(304);
        exit;
    }
    [$from, $to] = [0, $size - 1];
    $if = $_SERVER['HTTP_IF_RANGE'] ?? '';
    if (preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) && $m[1] . $m[2] !== ''
        && ($if === '' || $if === $etag || strtotime($if) === $st['mtime'])
        && ($m[1] === '' || $m[2] === '' || (int) $m[2] >= (int) $m[1])) {
        if ($m[1] === '') {
            $from = max(0, $size - (int) $m[2]);
        } else {
            $from = (int) $m[1];
            $to = $m[2] === '' ? $to : min($to, (int) $m[2]);
        }
        if ($from > $to) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            header('Content-Length: 0');
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $from-$to/$size");
    }
    header('Content-Length: ' . ($to - $from + 1));
    if (method() !== 'HEAD') {
        try_call('set_time_limit', 0);
        fseek($fp, $from);
        for ($left = $to - $from + 1; $left > 0 && !connection_aborted(); $left -= strlen($buf)) {
            $buf = fread($fp, min(1 << 18, $left));
            if ($buf === false || $buf === '') {
                break;
            }
            echo $buf;
            flush();
        }
    }
    exit;
}

/** 複数の項目やディレクトリを、一時ファイルを作らずその場で ZIP にして送る */
function send_zip(array $paths, string $filename): never
{
    try_call('set_time_limit', 0);
    drop_buffers();
    header('Content-Type: application/zip');
    header('Content-Disposition: ' . disposition('attachment', $filename));
    header('Cache-Control: no-store');
    header('X-Accel-Buffering: no');
    if (method() === 'HEAD') {
        exit;
    }
    $fp = fopen('php://output', 'wb');
    $zip = new ZipOut();
    $skipped = [];
    foreach (archive_names($paths) as [$abs, $root]) {
        foreach (walk($abs, $root) as [$p, $name, $type]) {
            if (connection_aborted()) {
                exit;
            }
            if (inside($p, data_dir())) {
                continue;
            }
            $name = decode_name($name);
            $mtime = (int) @filemtime($p);
            $mode = (int) @fileperms($p);
            if (!is_readable($p)) {
                $skipped[] = $name;
            } elseif ($type === 'd') {
                $zip->add($fp, "$name/", '', $mtime, $mode);
            } elseif (filesize($p) <= ZipOut::CHUNK) {
                $zip->add($fp, $name, (string) @file_get_contents($p), $mtime, $mode, !preg_match(PACKED, ext($name)));
            } elseif (!$zip->addStored($fp, $name, $p, $mtime, $mode)) {
                $skipped[] = $name;
            }
            flush();
        }
    }
    if ($skipped) {                                  // 読めなかったものは黙って抜かさず、一覧を入れておく
        $zip->add($fp, '_skipped.txt', "Permission denied:\n" . implode("\n", $skipped) . "\n", time(), 0644);
    }
    $zip->finish($fp);
    exit;
}

function api_download(): never
{
    $paths = path_list(false);
    if (count($paths) > 1) {
        send_zip($paths, APP_NAME . '-' . date('Ymd-His') . '.zip');
    }
    is_dir($paths[0]) ? send_zip($paths, base($paths[0]) . '.zip') : send_file($paths[0], false);
}

function api_thumb(): array
{
    $abs = locate(param('path'));
    if (!is_file($abs)) {
        fail(400, 'is_dir', 'Not a file.');
    }
    if (method() === 'POST') {
        $n = 0;
        foreach (['s', 'l'] as $size) {
            if (is_string($_FILES[$size]['tmp_name'] ?? null) && $_FILES[$size]['error'] === UPLOAD_ERR_OK) {
                $n += (int) store_thumb($abs, $_FILES[$size]['tmp_name'], $size);
            }
        }
        return ['ok' => true, 'saved' => $n];
    }
    $size = param('size', 's') === 'l' ? 'l' : 's';
    $base = thumb_base((array) stat($abs));
    if (!is_file("$base.s")) {
        // 大きな画像をいくつも同時に展開するとメモリが足りなくなるので、同時に2つまでにする
        $lock = open_work(data_dir('tmp') . '/thumb' . (crc32($abs) & 1), 'c');
        flock($lock, LOCK_EX);
        make_thumbs($abs);
        flock($lock, LOCK_UN);
    }
    if (!is_file("$base.$size")) {
        if ($size === 'l' && is_file("$base.s")) {
            send_file($abs, true);                   // 元画像が十分小さい
        }
        header('Cache-Control: no-store');
        http_response_code(204);
        exit;
    }
    if (filemtime("$base.$size") < time() - 90 * 86400) {
        @touch("$base.$size");                       // 使われているものは掃除しない
    }
    $data = (string) file_get_contents("$base.$size");
    header('Content-Type: ' . (str_starts_with($data, 'RIFF') ? 'image/webp' : (str_starts_with($data, "\x89PNG") ? 'image/png' : 'image/jpeg')));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=31536000, immutable');
    header('Content-Length: ' . strlen($data));
    drop_buffers();
    echo method() === 'HEAD' ? '' : $data;
    exit;
}

/* ---- アップロード ---- */

function part_file(string $dest, int $total, int $mtime): string
{
    return data_dir('uploads') . '/' . hash('sha256', "$dest\0$total\0$mtime");
}

/** どこまで届いているかを返す。続きはこの offset から送ればよい */
function api_upload_status(): array
{
    try {
        $dest = target(param('path'));
    } catch (ApiError $e) {
        if ($e->id !== 'not_found') {
            throw $e;
        }
        return ['ok' => true, 'offset' => 0, 'exists' => false];
    }
    check_writable($dest);
    $part = part_file($dest, (int) param('total', '0'), (int) param('mtime', '0'));
    return ['ok' => true, 'offset' => (int) @filesize($part), 'exists' => file_exists($dest)];
}

/** 送られてきたデータを .part に追記し、全量そろったら目的の場所に置く */
function put_chunk(string $path, $in, ?int $length, int $offset, int $total, string $conflict): array
{
    $mtime = (int) param('mtime', '0');
    $dest = target($path, true);
    check_writable($dest);
    $part = part_file($dest, $total, $mtime);
    do {
        $fp = open_work($part, 'c+b');
        flock($fp, LOCK_EX);
        clearstatcache(true, $part);                 // 待っている間に別のリクエストが完成させて移動していたら、開き直す
    } while ((@stat($part)['ino'] ?? -1) !== fstat($fp)['ino']);
    $placed = false;
    try {
        if (flag('retry') && is_file("$part.done")) {        // 応答だけが失われた再送。前回の結果を返す
            $saved = (string) file_get_contents("$part.done");
            if (is_file($saved)) {
                return ['ok' => true, 'done' => true, 'offset' => $total, 'items' => [item($saved)]];
            }
        }
        if (is_dir($dest)) {
            fail(409, 'is_dir', 'A directory exists there. Include the file name in "path": ' . map(rel($dest)));
        }
        if ($offset === 0 && file_exists($dest)) {
            if ($conflict === 'error') {
                fail(409, 'exists', 'Already exists: ' . map(rel($dest)));
            }
            if ($conflict === 'skip') {
                return ['ok' => true, 'done' => true, 'skipped' => true, 'offset' => $total, 'items' => [item($dest)]];
            }
        }
        if ($offset === 0) {
            ftruncate($fp, 0);
        }
        $have = fstat($fp)['size'];
        if ($offset !== $have) {
            fail(409, 'offset', "Resume from offset $have.", ['offset' => $have]);
        }
        fseek($fp, $offset);
        try {
            $n = pump($in, $fp, $total - $offset + 1);
        } catch (ApiError $e) {
            ftruncate($fp, $offset);
            throw $e;
        }
        if ($offset + $n > $total) {
            ftruncate($fp, $offset);
            fail(400, 'bad_request', 'More data than "total" was sent.');
        }
        fflush($fp);
        if ($length !== null && $n < $length) {      // 途中で切れた。届いた分は有効なので残しておく
            fail(400, 'incomplete', 'The connection was closed before all data arrived.', ['offset' => $offset + $n]);
        }
        if ($offset + $n < $total) {
            return ['ok' => true, 'done' => false, 'offset' => $offset + $n];
        }
        $saved = place($part, $dest, $conflict, $mtime ?: null);
        $placed = true;
        @file_put_contents("$part.done", $saved);
        return ['ok' => true, 'done' => true, 'offset' => $total, 'items' => [item($saved)]];
    } finally {
        if (!$placed && fstat($fp)['size'] === 0) {
            @unlink($part);                          // 何も受け取れなかったときに、空の作業ファイルを残さない
        }
    }
}

/** $_FILES を1ファイルずつの配列にする */
function uploaded_files(): array
{
    $out = [];
    foreach ($_FILES as $f) {
        $pick = static fn(string $k, int|string|null $i) => $i === null ? ($f[$k] ?? null) : ($f[$k][$i] ?? null);
        foreach (is_array($f['name']) ? array_keys($f['name']) : [null] as $i) {
            if (is_string($pick('name', $i)) && $pick('error', $i) !== UPLOAD_ERR_NO_FILE) {
                $out[] = [
                    'name' => (string) ($pick('full_path', $i) ?: $pick('name', $i)),
                    'tmp' => (string) $pick('tmp_name', $i), 'error' => (int) $pick('error', $i), 'size' => (int) $pick('size', $i),
                ];
            }
        }
    }
    return $out;
}

/**
 * アップロード。次のどの形でも受け付ける。
 *   PUT  ?api=upload&path=dir/a.png             本文がファイルの中身
 *   POST ?api=upload&path=dir  (file[]=@a.png)  multipart/form-data、複数可
 *   どちらも offset と total (または Content-Range ヘッダー) を付けると分割して送れる
 */
function api_upload(): never
{
    try_call('set_time_limit', 0);
    $conflict = conflict_param('overwrite');
    $files = uploaded_files();
    $length = isset($_SERVER['CONTENT_LENGTH']) && $_SERVER['CONTENT_LENGTH'] !== '' ? (int) $_SERVER['CONTENT_LENGTH'] : null;
    $multipart = str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data');
    $errors = [];
    $done = [];

    // Apache は上限 (LimitRequestBody。既定 1 GiB) を超えた本文を捨て、長さ 0 と伝えてくる。空のファイルを作って「成功」と答えない
    $claimed = $_SERVER['HOMEDRIVE_LENGTH'] ?? $_SERVER['REDIRECT_HOMEDRIVE_LENGTH'] ?? '';
    if ($length === 0 && ctype_digit((string) $claimed) && (int) $claimed > 0) {
        fail(413, 'too_large', 'The web server discarded the body because it is too large for one request. Nothing was saved. Send it in chunks with "offset" and "total".');
    }
    if ($multipart && !$files) {
        $max = ini_bytes('post_max_size');
        fail($max > 0 && $length > $max ? 413 : 400, $length > $max ? 'too_large' : 'bad_request', $length > $max
            ? 'The request is larger than post_max_size. Use PUT, or send it in chunks with "offset" and "total".'
            : 'No file was sent. Use the field name "file" or "file[]".');
    }
    foreach ($files as $f) {
        if ($f['error'] !== UPLOAD_ERR_OK) {
            $big = in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            fail($big ? 413 : 500, $big ? 'too_large' : 'io', $big
                ? 'The file is larger than upload_max_filesize. Use PUT, or send it in chunks with "offset" and "total".'
                : 'The server could not receive the file (code ' . $f['error'] . ').');
        }
    }
    if ($multipart && isset(input()['total'])) {     // 分割 (multipart): path は保存先のファイル名まで含む
        $r = put_chunk(param('path'), fopen($files[0]['tmp'], 'rb'), $files[0]['size'], (int) param('offset', '0'), (int) param('total'), $conflict);
    } elseif ($multipart) {
        $dir = norm(param('path', ''));
        if ($dir !== '' && is_file(full($dir))) {
            fail(409, 'not_dir', '"path" must be a directory for multipart uploads.');
        }
        foreach ($files as $f) {
            try {
                $dest = target($dir . '/' . $f['name'], true);
                $tmp = temp_file();
                if (!move_uploaded_file($f['tmp'], $tmp)) {
                    fail(500, 'io', 'Could not store the file.');
                }
                try {
                    $done[] = item(place($tmp, $dest, $conflict));
                } finally {
                    if (is_file($tmp)) {
                        @unlink($tmp);
                    }
                }
            } catch (ApiError $e) {
                if (count($files) === 1) {
                    throw $e;
                }
                $errors[] = ['path' => map($f['name']), 'code' => $e->id, 'message' => $e->getMessage()];
            }
        }
        $r = ['ok' => !$errors, 'done' => true, 'items' => $done] + ($errors ? ['errors' => $errors] : []);
    } else {
        $in = fopen('php://input', 'rb');
        if (preg_match('~^bytes (\d+)-(\d+)/(\d+)$~', trim($_SERVER['HTTP_CONTENT_RANGE'] ?? ''), $m)) {
            $r = put_chunk(param('path'), $in, (int) $m[2] - (int) $m[1] + 1, (int) $m[1], (int) $m[3], $conflict);
        } elseif (isset(input()['total'])) {
            $r = put_chunk(param('path'), $in, $length, (int) param('offset', '0'), (int) param('total'), $conflict);
        } elseif ($length !== null) {
            $r = put_chunk(param('path'), $in, $length, 0, $length, $conflict);
        } else {                                     // 長さ不明 (Transfer-Encoding: chunked)
            $dest = target(param('path'), true);
            $tmp = temp_file();
            try {
                $n = pump($in, $out = open_work($tmp, 'wb'));
                fclose($out);
                if ($n === 0) {                      // FastCGI では長さ不明の本文が届かない。空のファイルを作らずに知らせる
                    fail(411, 'length_required', 'This server cannot receive data of unknown length. Send a Content-Length header.');
                }
                $r = ['ok' => true, 'done' => true, 'items' => [item(place($tmp, $dest, $conflict, (int) param('mtime', '0') ?: null))]];
            } finally {
                @unlink($tmp);
            }
        }
    }
    $made = is_ui() || empty($r['done']) || !empty($r['skipped']) ? [] : array_column($r['items'], 'path');
    respond($r, $r['ok'] ? ($r['done'] ? 201 : 200) : 207, static function () use ($made): void {
        foreach ($made as $p) {                      // API からのアップロードでは、応答後にサーバー側で縮小画像を作る
            make_thumbs(full(norm($p)));
        }
    });
}

/* ---- 作成・編集 ---- */

function api_mkdir(): array
{
    $abs = target(param('path'), true);
    if (file_exists($abs) || is_link($abs)) {
        fail(409, 'exists', 'Already exists: ' . map(rel($abs)));
    }
    make_dir($abs);
    return ['ok' => true, 'items' => [item($abs)]];
}

/** 本文を安全に書き込む。書き込みに失敗しても元の内容は失われない */
function store_text(string $abs, string $data, string $conflict): void
{
    $tmp = temp_file();
    try {
        if (@file_put_contents($tmp, $data) !== strlen($data)) {
            fail(507, 'no_space', 'Could not write the file. The disk may be full.');
        }
        place($tmp, $abs, $conflict);
    } finally {
        @unlink($tmp);
    }
}

function api_create(): array
{
    $abs = target(param('path'), true);
    store_text($abs, param('content', ''), 'error');
    return ['ok' => true, 'items' => [item($abs)]];
}

/** PHP の構文エラーがあれば [行番号, 内容] を返す。コードは実行しない */
function php_syntax_error(string $code): ?array
{
    if (class_exists('PhpToken') && strlen($code) < 1 << 20) {
        try {
            \PhpToken::tokenize($code, TOKEN_PARSE);
        } catch (\CompileError $e) {
            return ['line' => $e->getLine(), 'message' => $e->getMessage()];
        }
    }
    return null;
}

function api_save(): array
{
    $path = param('path');
    $exists = file_exists(full(norm($path)));
    $abs = $exists ? locate($path) : target($path);
    if ($exists && !is_file($abs)) {
        fail(400, 'is_dir', 'Not a file.');
    }
    if ($exists && param('etag', '') !== '' && param('etag') !== etag($abs)) {
        fail(409, 'changed', 'The file was changed by someone else after you opened it.');
    }
    // content_b64 は、PHP や HTML を含む本文をサーバーの WAF に誤って遮断されないようにするためのもの
    $text = isset(input()['content_b64']) ? base64_decode(param('content_b64'), true) : param('content');
    if ($text === false) {
        fail(400, 'bad_request', '"content_b64" is not valid Base64.');
    }
    $eol = ['crlf' => "\r\n", 'cr' => "\r"][param('eol', '')] ?? null;
    if ($eol !== null) {
        $text = str_replace("\n", $eol, str_replace(["\r\n", "\r"], "\n", $text));
    }
    $data = encode_text($text, param('encoding', 'UTF-8'));
    $lint = preg_match('/^(?:php\d?|phtml|inc)$/', ext($abs)) ? php_syntax_error($data) : null;
    store_text($abs, $data, 'overwrite');
    clearstatcache();
    return ['ok' => true, 'items' => [item($abs)], 'etag' => etag($abs)] + ($lint ? ['lint' => $lint] : []);
}

/* ---- 整理 ---- */

function api_rename(): array
{
    $abs = guard_paths([locate(param('path'), true)])[0];
    $to = dirname($abs) . '/' . check_name(unmap(param('name')));
    if ($to !== $abs) {
        // 大文字と小文字だけを変える場合、大文字小文字を区別しないディスクでは自分自身が見つかる
        if ((file_exists($to) || is_link($to)) && @lstat($to)['ino'] !== @lstat($abs)['ino']) {
            fail(409, 'exists', 'Already exists: ' . map(rel($to)));
        }
        try_htaccess($to, static fn(): string => @rename($abs, $to) ? $to : fail(403, 'denied', 'Permission denied: ' . map(rel($abs))),
            static fn() => @rename($to, $abs));
        clearstatcache(true);
    }
    return ['ok' => true, 'items' => [item($to)]];
}

function api_transfer(string $op): array
{
    $paths = path_list(true);
    if ($op === 'move') {
        guard_paths($paths);
    }
    $to = locate(param('to', ''));
    if (!is_dir($to)) {
        fail(400, 'not_dir', '"to" must be an existing directory.');
    }
    $conflict = conflict_param('error');
    $name = param('name', '');
    if ($name !== '' && count($paths) > 1) {
        fail(400, 'bad_request', '"name" can be used only with a single path.');
    }
    $roots = $used = $clash = [];
    foreach ($paths as $p) {
        $dst = rtrim($to, '/') . '/' . ($name === '' ? base($p) : check_name(unmap($name)));
        if ($p === full('') || (is_dir($p) && !is_link($p) && inside(real($to), real($p)))) {
            fail(400, 'into_self', 'A directory cannot be put into itself: ' . map(rel($p)));
        }
        $same = $dst === $p || (real(dirname($p)) === real($to) && base($p) === base($dst));
        if ($same && $op === 'move') {
            continue;
        }
        if (isset($used[$dst]) || file_exists($dst) || is_link($dst)) {
            if ($same || $conflict === 'rename') {
                $dst = unique_path($dst, $used);
            } elseif ($conflict === 'error' || isset($used[$dst])) {
                $clash[] = map(base($dst));
            } elseif ($conflict === 'overwrite' && is_dir($dst) !== is_dir($p)) {
                fail(409, 'is_dir', 'A file and a directory have the same name: ' . map(base($dst)));
            }
        }
        $used[$dst] = true;
        $roots[] = [$p, $dst];
    }
    if ($clash) {
        fail(409, 'exists', 'Already exists: ' . implode(', ', array_slice($clash, 0, 5)), ['names' => $clash]);
    }
    return Job::start($op, $roots, ['conflict' => $conflict === 'skip' ? 'skip' : 'overwrite']);
}

function api_delete(): array
{
    return Job::start('delete', array_map(static fn(string $p): array => [$p, $p], guard_paths(path_list(true))));
}

function api_chmod(): array
{
    $mode = param('mode');
    if (!preg_match('/^[0-7]{3,4}$/', $mode)) {
        fail(400, 'bad_mode', 'Specify "mode" as an octal number such as 644 or 755.');
    }
    $target = param('target', 'all');
    if (!in_array($target, ['all', 'files', 'dirs'], true)) {
        fail(400, 'bad_request', '"target" must be one of: all, files, dirs');
    }
    $paths = path_list(false);
    array_map(guard_place(...), $paths);
    if (flag('recursive')) {
        return Job::start('chmod', array_map(static fn(string $p): array => [$p, $p], $paths), ['mode' => (int) octdec($mode), 'target' => $target]);
    }
    foreach ($paths as $p) {
        guard_access($p, (int) octdec($mode));
        if (!try_call('chmod', $p, (int) octdec($mode))) {
            fail(403, 'denied', 'Could not change the permissions: ' . map(rel($p)));
        }
    }
    clearstatcache();
    return ['ok' => true, 'done' => true, 'count' => count($paths), 'items' => array_map(static fn(string $p): array => item($p), $paths)];
}

function api_zip(): array
{
    $paths = path_list(false);
    $dir = isset(input()['to']) ? locate(param('to')) : dirname($paths[0]);
    $name = param('name', count($paths) === 1 ? map(base($paths[0])) : 'archive');
    $name = preg_replace('/\.zip$/i', '', $name) . '.zip';
    $dest = target(map(rel($dir)) . '/' . check_name(unmap($name)));
    return Job::start('zip', archive_names($paths), ['tmp' => temp_file(), 'dest' => $dest]);
}

function api_unzip(): array
{
    $abs = locate(param('path'));
    if (!is_file($abs) || !preg_match(ARCHIVE, $abs)) {
        fail(415, 'not_archive', 'Supported: .zip .tar .tar.gz .tgz .tar.bz2 .gz');
    }
    if (isset(input()['to'])) {
        $rel = norm(param('to'));
        $dest = $rel === '' ? full('') : target($rel, true);
    } else {                                         // 省略時は、アーカイブと同じ名前の新しいディレクトリに展開する
        $dest = unique_path(dirname($abs) . '/' . (preg_replace(ARCHIVE, '', base($abs)) ?: 'archive'));
    }
    return Job::start('unzip', [[$abs, $dest]], ['conflict' => conflict_param('rename'), 'password' => param('password', '')]);
}

/* ============================================================================
 * 11. .htaccess の自動作成・追記
 *     このファイルと同じディレクトリの .htaccess に、目印で囲んだブロックを追加する。
 *     既存の内容には触れず、書き換えた結果サイトがエラーになる場合は自動で元に戻す。
 * ========================================================================= */

function htaccess_block(): string
{
    return <<<'HTACCESS'
        # BEGIN HomeDrive
        <IfModule mod_headers.c>
        Header set Access-Control-Allow-Origin *
        Header set Access-Control-Allow-Headers *
        Header set Access-Control-Allow-Methods *
        Header set Access-Control-Expose-Headers *
        Header set Access-Control-Max-Age 86400
        Header set Access-Control-Allow-Credentials true
        # FastCGI/CGI: drop the copies sent by PHP itself, or browsers reject the duplicated headers.
        # "Authorization" has to be listed because "*" does not cover it (Fetch standard).
        <FilesMatch "\.php$">
        Header always unset Access-Control-Allow-Origin
        Header always unset Access-Control-Allow-Headers
        Header always unset Access-Control-Allow-Methods
        Header always unset Access-Control-Expose-Headers
        Header always unset Access-Control-Max-Age
        Header always unset Access-Control-Allow-Credentials
        Header set Access-Control-Allow-Origin *
        Header set Access-Control-Allow-Headers "*, Authorization"
        Header set Access-Control-Allow-Methods *
        Header set Access-Control-Expose-Headers *
        Header set Access-Control-Max-Age 86400
        Header set Access-Control-Allow-Credentials true
        </FilesMatch>
        </IfModule>
        # Pass Basic authentication to PHP running as CGI/FastCGI
        <IfModule mod_setenvif.c>
        SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1
        # Apache drops bodies over LimitRequestBody (1 GiB by default) and reports length 0; tell PHP the real length
        SetEnvIf Content-Length "^(\d+)$" HOMEDRIVE_LENGTH=$1
        # Apache 2.4.59+ discards Content-Length from FastCGI; keep it for downloads so that progress is shown
        SetEnvIfExpr "%{QUERY_STRING} =~ /(^|&)api=(download|raw)(&|$)/" ap_trust_cgilike_cl=1
        </IfModule>
        # END HomeDrive

        HTACCESS;
}

/** @return string ok (最新) / updated (書き込んだ) / readonly (書き込めない) / reverted (エラーになるので戻した) */
function ensure_htaccess(bool $force = false): string
{
    $file = __DIR__ . '/.htaccess';
    $block = htaccess_block();
    $old = is_file($file) ? @file_get_contents($file) : '';
    if ($old === false) {
        return 'readonly';
    }
    if (str_contains(str_replace("\r\n", "\n", $old), $block)) {
        return 'ok';
    }
    $mark = hash('sha256', $block . $old);
    if (!$force && (settings()['htaccess'] ?? '') === $mark) {
        return 'reverted';                           // 前回だめだった組み合わせを毎回試さない
    }
    $re = '/^# BEGIN HomeDrive\R.*?^# END HomeDrive[^\n]*\n?/ms';
    $new = preg_match($re, $old)
        ? (string) preg_replace_callback($re, static fn(): string => $block, $old, 1)
        : ($old === '' ? '' : rtrim($old) . "\n\n") . $block;
    if (!is_writable(is_file($file) ? $file : __DIR__)) {
        return 'readonly';
    }
    $tmp = temp_file();
    try {
        if (@file_put_contents($tmp, $new) !== strlen($new)) {
            return 'readonly';
        }
        try_htaccess($file, static fn(): string => put_file($tmp, $file, 'overwrite', null, FILE_PERM));
    } catch (ApiError $e) {
        if ($e->id !== 'htaccess') {
            return 'readonly';
        }
        settings(['htaccess' => $mark]);
        return 'reverted';
    } finally {
        @unlink($tmp);
    }
    return 'updated';
}

/** 自分自身にアクセスして HTTP ステータスを調べる。調べられなければ 0 */
function self_check(): int
{
    $addr = $_SERVER['SERVER_ADDR'] ?? '';
    if (PHP_SAPI === 'cli-server' || $addr === '' || !function_exists('curl_init') || !function_exists('curl_exec')) {
        return 0;
    }
    $https = !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['', 'off'], true);
    $host = preg_replace('/[^\w.-]|:\d+$/', '', $_SERVER['SERVER_NAME'] ?? 'localhost');
    $port = (int) ($_SERVER['SERVER_PORT'] ?? 80);
    $ch = curl_init(($https ? 'https' : 'http') . "://$host:$port" . self_path() . '?api=ping');
    curl_setopt_array($ch, [
        CURLOPT_RESOLVE => ["$host:$port:" . (str_contains($addr, ':') ? "[$addr]" : $addr)],   // 必ずこのサーバーに接続する
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_PROXY => '',
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,     // 状態コードを見るだけで、秘密の情報は送らない
    ]);
    curl_exec($ch);
    return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
}

function api_htaccess(): array
{
    return ['ok' => true, 'status' => ensure_htaccess(true)];
}

/* ============================================================================
 * 12. 翻訳
 * ========================================================================= */

/** Cookie の値 => [メニューの表示名, HTML の lang 属性]。TEXT の列もこの順に並べる */
const LANGS = [
    'ja' => ['日本語', 'ja'], 'en' => ['English', 'en'], 'zh' => ['简体中文', 'zh-Hans'], 'ko' => ['한국어', 'ko'], 'vi' => ['Tiếng Việt', 'vi'],
];

/** 選ばれた言語。未選択ならブラウザーの言語、対応していなければ英語 */
function lang(): string
{
    static $lang = null;
    if ($lang !== null) {
        return $lang;
    }
    $saved = $_COOKIE[LANG_COOKIE] ?? '';
    if (is_string($saved) && isset(LANGS[$saved])) {
        return $lang = $saved;
    }
    [$lang, $best] = ['en', 0.0];
    foreach (explode(',', $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '') as $part) {
        if (preg_match('/^\s*([a-z]{2})\b[^;]*(?:;\s*q=([\d.]+))?/i', $part, $m)) {
            [$code, $q] = [strtolower($m[1]), (float) ($m[2] ?? 1)];
            if (isset(LANGS[$code]) && $q > $best) {
                [$lang, $best] = [$code, $q];
            }
        }
    }
    return $lang;
}

/** 選ばれた言語の文言をすべて返す */
function strings(): array
{
    static $text = null;
    return $text ??= array_combine(array_keys(TEXT), array_column(TEXT, (int) array_search(lang(), array_keys(LANGS), true)));
}

function tr(string $key): string
{
    return strings()[$key] ?? $key;
}

/** エラーを、選ばれた言語の文にする。画面側の errorText() に合わせてある */
function error_text(array $error): string
{
    $vars = [];
    foreach (array_filter($error, is_scalar(...)) as $key => $value) {
        $vars['{' . $key . '}'] = (string) $value;
    }
    return strtr(strings()['e_' . $error['code']] ?? $error['message'], $vars);
}

const TEXT = [
    // 共通
    'description' => ['ホームディレクトリのファイルをブラウザーで管理できるクラウドドライブです。', 'A cloud drive for managing the files in your home directory from the browser.', '在浏览器中管理主目录文件的云盘。', '홈 디렉터리의 파일을 브라우저에서 관리하는 클라우드 드라이브입니다.', 'Ổ đĩa đám mây giúp quản lý tệp trong thư mục chính ngay trên trình duyệt.'],
    'language' => ['言語', 'Language', '语言', '언어', 'Ngôn ngữ'],
    'menu' => ['メニュー', 'Menu', '菜单', '메뉴', 'Trình đơn'],
    'ok' => ['OK', 'OK', '确定', '확인', 'OK'],
    'cancel' => ['キャンセル', 'Cancel', '取消', '취소', 'Hủy'],
    'close' => ['閉じる', 'Close', '关闭', '닫기', 'Đóng'],
    'save' => ['保存', 'Save', '保存', '저장', 'Lưu'],
    'create' => ['作成', 'Create', '创建', '만들기', 'Tạo'],
    'change' => ['変更する', 'Change', '更改', '변경', 'Thay đổi'],
    'name' => ['名前', 'Name', '名称', '이름', 'Tên'],
    'folder' => ['フォルダー', 'Folder', '文件夹', '폴더', 'Thư mục'],
    'previous' => ['前へ', 'Previous', '上一个', '이전', 'Trước'],
    'next' => ['次へ', 'Next', '下一个', '다음', 'Tiếp'],
    'loading' => ['読み込み中', 'Loading', '正在加载', '불러오는 중', 'Đang tải'],
    'noscript' => ['JavaScript を有効にしてください。', 'Please enable JavaScript.', '请启用 JavaScript。', 'JavaScript를 사용하도록 설정하세요.', 'Vui lòng bật JavaScript.'],
    'offline_title' => ['オフラインです', 'You are offline', '您已离线', '오프라인 상태입니다', 'Bạn đang ngoại tuyến'],
    'offline_text' => ['インターネットに接続してから、もう一度お試しください。', 'Connect to the internet and try again.', '请连接网络后重试。', '인터넷에 연결한 후 다시 시도하세요.', 'Hãy kết nối Internet rồi thử lại.'],

    // ログイン
    'login' => ['ログイン', 'Sign in', '登录', '로그인', 'Đăng nhập'],
    'login_lead' => ['アカウントにログインしてください', 'Sign in to your account', '请登录您的账户', '계정에 로그인하세요', 'Đăng nhập vào tài khoản của bạn'],
    'login_again' => ['もう一度ログインしてください', 'Please sign in again', '请重新登录', '다시 로그인하세요', 'Vui lòng đăng nhập lại'],
    'login_basic' => ['Basic 認証でログイン', 'Sign in with Basic authentication', '使用 Basic 认证登录', 'Basic 인증으로 로그인', 'Đăng nhập bằng xác thực Basic'],
    'login_blocked' => ['ログインの失敗が続いたため、一時的に制限しています。しばらくしてからお試しください。', 'Too many failed attempts. Please try again later.', '登录失败次数过多，请稍后再试。', '로그인 실패가 반복되어 잠시 제한되었습니다. 나중에 다시 시도하세요.', 'Đăng nhập sai quá nhiều lần. Vui lòng thử lại sau.'],
    'user' => ['ユーザー名', 'User name', '用户名', '사용자 이름', 'Tên người dùng'],
    'password' => ['パスワード', 'Password', '密码', '비밀번호', 'Mật khẩu'],
    'reveal' => ['パスワードを表示', 'Show password', '显示密码', '비밀번호 표시', 'Hiện mật khẩu'],
    'remember' => ['ログイン状態を保持する', 'Keep me signed in', '保持登录状态', '로그인 상태 유지', 'Duy trì đăng nhập'],
    'weak' => ['初期パスワードのままです。第三者に操作されないよう変更してください。', 'You are still using the default password. Change it to keep others out.', '您仍在使用初始密码。为防止他人操作，请修改密码。', '초기 비밀번호를 그대로 사용 중입니다. 다른 사람이 접근하지 못하도록 변경하세요.', 'Bạn vẫn đang dùng mật khẩu mặc định. Hãy đổi mật khẩu để bảo vệ dữ liệu.'],
    'volatile' => ['変更したパスワードが一時フォルダーに保存されています。消えると初期パスワードに戻るので、保存先を指定してください。', 'Your changed password is stored in a temporary folder. If that folder is cleared, the default password comes back, so please set a permanent location.', '更改后的密码保存在临时文件夹中，一旦被清除就会恢复为初始密码。请指定永久的保存位置。', '변경한 비밀번호가 임시 폴더에 저장되어 있습니다. 지워지면 초기 비밀번호로 돌아가므로 저장 위치를 지정하세요.', 'Mật khẩu đã đổi đang nằm trong thư mục tạm. Nếu thư mục này bị xóa, mật khẩu mặc định sẽ có hiệu lực trở lại, vì vậy hãy chỉ định nơi lưu cố định.'],

    // 一覧
    'home' => ['ホーム', 'Home', '主目录', '홈', 'Thư mục chính'],
    'places' => ['場所', 'Places', '位置', '위치', 'Vị trí'],
    'location' => ['現在の場所', 'Current location', '当前位置', '현재 위치', 'Vị trí hiện tại'],
    'files' => ['ファイル一覧', 'Files', '文件列表', '파일 목록', 'Danh sách tệp'],
    'search' => ['ファイルを検索', 'Search files', '搜索文件', '파일 검색', 'Tìm kiếm tệp'],
    'results' => ['「{q}」の検索結果', 'Results for “{q}”', '“{q}”的搜索结果', '“{q}” 검색 결과', 'Kết quả cho “{q}”'],
    'no_results' => ['見つかりませんでした', 'Nothing found', '未找到结果', '검색 결과가 없습니다', 'Không tìm thấy kết quả'],
    'search_more' => ['結果が多いため、一部だけを表示しています。', 'Too many results. Showing only some of them.', '结果过多，仅显示部分内容。', '결과가 많아 일부만 표시합니다.', 'Có quá nhiều kết quả, chỉ hiển thị một phần.'],
    'empty' => ['このフォルダーは空です', 'This folder is empty', '此文件夹为空', '이 폴더는 비어 있습니다', 'Thư mục này trống'],
    'selection' => ['選択した項目の操作', 'Actions for the selection', '所选项目的操作', '선택한 항목 작업', 'Thao tác với mục đã chọn'],
    'selected' => ['{n} 件を選択中', '{n} selected', '已选择 {n} 项', '{n}개 선택됨', 'Đã chọn {n} mục'],
    'more_of' => ['{name} の操作', 'Actions for {name}', '{name} 的操作', '{name} 작업', 'Thao tác với {name}'],
    'disk' => ['サーバーのディスク使用率', 'Server disk usage', '服务器磁盘使用率', '서버 디스크 사용률', 'Mức sử dụng ổ đĩa máy chủ'],
    'disk_used' => ['サーバー全体 {total} 中 {used} を使用', '{used} of {total} used on the server', '服务器共 {total}，已用 {used}', '서버 전체 {total} 중 {used} 사용', 'Máy chủ đã dùng {used} / {total}'],
    'c_name' => ['名前', 'Name', '名称', '이름', 'Tên'],
    'c_mtime' => ['更新日時', 'Modified', '修改时间', '수정한 날짜', 'Ngày sửa đổi'],
    'c_size' => ['サイズ', 'Size', '大小', '크기', 'Kích thước'],
    'c_mode' => ['権限', 'Mode', '权限', '권한', 'Quyền'],
    'c_type' => ['種類', 'Type', '类型', '유형', 'Loại'],
    'ascending' => ['昇順', 'Ascending', '升序', '오름차순', 'Tăng dần'],
    'descending' => ['降順', 'Descending', '降序', '내림차순', 'Giảm dần'],

    // 操作
    'a_open' => ['開く', 'Open', '打开', '열기', 'Mở'],
    'a_new_tab' => ['新しいタブで開く', 'Open in new tab', '在新标签页中打开', '새 탭에서 열기', 'Mở trong thẻ mới'],
    'a_edit' => ['編集', 'Edit', '编辑', '편집', 'Chỉnh sửa'],
    'a_download' => ['ダウンロード', 'Download', '下载', '다운로드', 'Tải xuống'],
    'a_public_url' => ['公開URLをコピー', 'Copy public URL', '复制公开网址', '공개 URL 복사', 'Sao chép URL công khai'],
    'a_share_url' => ['共有URLをコピー', 'Copy share URL', '复制共享网址', '공유 URL 복사', 'Sao chép URL chia sẻ'],
    'a_file_name' => ['ファイル名をコピー', 'Copy file name', '复制文件名', '파일 이름 복사', 'Sao chép tên tệp'],
    'a_dir_name' => ['フォルダー名をコピー', 'Copy folder name', '复制文件夹名', '폴더 이름 복사', 'Sao chép tên thư mục'],
    'a_rel_path' => ['相対パスをコピー', 'Copy relative path', '复制相对路径', '상대 경로 복사', 'Sao chép đường dẫn tương đối'],
    'a_abs_path' => ['絶対パスをコピー', 'Copy absolute path', '复制绝对路径', '절대 경로 복사', 'Sao chép đường dẫn tuyệt đối'],
    'a_copy' => ['コピー', 'Copy', '复制', '복사', 'Sao chép'],
    'a_cut' => ['切り取り', 'Cut', '剪切', '잘라내기', 'Cắt'],
    'a_paste' => ['貼り付け', 'Paste', '粘贴', '붙여넣기', 'Dán'],
    'a_copy_to' => ['コピー先を選ぶ…', 'Copy to…', '复制到…', '복사할 위치 선택…', 'Sao chép tới…'],
    'a_move_to' => ['移動先を選ぶ…', 'Move to…', '移动到…', '이동할 위치 선택…', 'Di chuyển tới…'],
    'a_rename' => ['名前を変更', 'Rename', '重命名', '이름 바꾸기', 'Đổi tên'],
    'a_zip' => ['ZIP に圧縮', 'Compress to ZIP', '压缩为 ZIP', 'ZIP으로 압축', 'Nén thành ZIP'],
    'a_unzip' => ['フォルダーに解凍', 'Extract to folder', '解压到文件夹', '폴더에 압축 풀기', 'Giải nén vào thư mục'],
    'a_unzip_here' => ['ここに解凍', 'Extract here', '解压到当前位置', '여기에 압축 풀기', 'Giải nén tại đây'],
    'a_chmod' => ['パーミッションを変更', 'Change permissions', '更改权限', '권한 변경', 'Thay đổi quyền'],
    'a_info' => ['詳細情報', 'Details', '详细信息', '상세 정보', 'Chi tiết'],
    'a_remove' => ['削除', 'Delete', '删除', '삭제', 'Xóa'],
    'a_mkdir' => ['新しいフォルダー', 'New folder', '新建文件夹', '새 폴더', 'Thư mục mới'],
    'a_touch' => ['新しいファイル', 'New file', '新建文件', '새 파일', 'Tệp mới'],
    'a_upload' => ['ファイルをアップロード', 'Upload files', '上传文件', '파일 업로드', 'Tải tệp lên'],
    'a_upload_dir' => ['フォルダーをアップロード', 'Upload folder', '上传文件夹', '폴더 업로드', 'Tải thư mục lên'],
    'a_select_all' => ['すべて選択', 'Select all', '全选', '모두 선택', 'Chọn tất cả'],
    'a_clear' => ['選択を解除', 'Clear selection', '取消选择', '선택 해제', 'Bỏ chọn'],
    'a_up' => ['上のフォルダーへ', 'Up one level', '返回上一级', '상위 폴더로', 'Lên một cấp'],
    'a_reload' => ['更新', 'Refresh', '刷新', '새로고침', 'Tải lại'],
    'a_focus_search' => ['検索', 'Search', '搜索', '검색', 'Tìm kiếm'],
    'a_view' => ['リスト / グリッド表示の切り替え', 'Switch list / grid view', '切换列表/网格视图', '목록/그리드 보기 전환', 'Chuyển danh sách / lưới'],
    'a_sort' => ['並べ替え', 'Sort', '排序', '정렬', 'Sắp xếp'],
    'a_theme' => ['テーマを切り替え (自動・ライト・ダーク)', 'Switch theme (auto, light, dark)', '切换主题（自动、浅色、深色）', '테마 전환 (자동, 라이트, 다크)', 'Đổi giao diện (tự động, sáng, tối)'],
    'a_fullscreen' => ['全画面表示', 'Full screen', '全屏', '전체 화면', 'Toàn màn hình'],
    'a_api' => ['API の使い方', 'API examples', 'API 使用示例', 'API 사용 예', 'Ví dụ API'],
    'a_keys' => ['キーボードショートカット', 'Keyboard shortcuts', '键盘快捷键', '키보드 단축키', 'Phím tắt'],
    'a_settings' => ['設定', 'Settings', '设置', '설정', 'Cài đặt'],
    'a_password' => ['ユーザー名とパスワードを変更', 'Change user name and password', '更改用户名和密码', '사용자 이름 및 비밀번호 변경', 'Đổi tên người dùng và mật khẩu'],
    'a_install' => ['アプリをインストール', 'Install app', '安装应用', '앱 설치', 'Cài đặt ứng dụng'],
    'a_logout' => ['ログアウト', 'Sign out', '退出登录', '로그아웃', 'Đăng xuất'],
    'a_new' => ['新規', 'New', '新建', '새로 만들기', 'Mới'],
    'a_menu' => ['設定とその他', 'Settings and more', '设置及更多', '설정 및 기타', 'Cài đặt và mục khác'],
    'a_more' => ['その他の操作', 'More actions', '更多操作', '더 보기', 'Thao tác khác'],
    'new_name' => ['新しい名前', 'New name', '新名称', '새 이름', 'Tên mới'],
    'copied' => ['コピーしました:', 'Copied:', '已复制：', '복사했습니다:', 'Đã sao chép:'],
    'copy_held' => ['{n} 件をコピーします。貼り付ける場所を開いてください。', '{n} item(s) ready to copy. Open the folder to paste them into.', '已复制 {n} 项。请打开要粘贴的文件夹。', '{n}개 항목을 복사합니다. 붙여넣을 폴더를 여세요.', 'Đã sao chép {n} mục. Hãy mở thư mục cần dán.'],
    'cut_held' => ['{n} 件を移動します。移動先を開いてください。', '{n} item(s) ready to move. Open the folder to move them into.', '已剪切 {n} 项。请打开目标文件夹。', '{n}개 항목을 이동합니다. 이동할 폴더를 여세요.', 'Đã cắt {n} mục. Hãy mở thư mục đích.'],
    'copying' => ['コピーしています…', 'Copying…', '正在复制…', '복사하는 중…', 'Đang sao chép…'],
    'moving' => ['移動しています…', 'Moving…', '正在移动…', '이동하는 중…', 'Đang di chuyển…'],
    'copied_items' => ['{n} 件を「{to}」にコピーしました', 'Copied {n} item(s) to “{to}”', '已将 {n} 项复制到“{to}”', '{n}개 항목을 “{to}”에 복사했습니다', 'Đã sao chép {n} mục tới “{to}”'],
    'moved_items' => ['{n} 件を「{to}」に移動しました', 'Moved {n} item(s) to “{to}”', '已将 {n} 项移动到“{to}”', '{n}개 항목을 “{to}”(으)로 이동했습니다', 'Đã di chuyển {n} mục tới “{to}”'],
    'copy_here' => ['ここにコピー', 'Copy here', '复制到此处', '여기에 복사', 'Sao chép vào đây'],
    'move_here' => ['ここに移動', 'Move here', '移动到此处', '여기로 이동', 'Di chuyển vào đây'],
    'no_folders' => ['フォルダーはありません', 'No folders', '没有文件夹', '폴더가 없습니다', 'Không có thư mục'],
    'partial' => ['{n} 件を処理できませんでした。', '{n} item(s) could not be processed.', '有 {n} 项无法处理。', '{n}개 항목을 처리하지 못했습니다.', 'Không thể xử lý {n} mục.'],
    'conflict_title' => ['同じ名前の項目があります', 'An item with this name already exists', '已存在同名项目', '같은 이름의 항목이 있습니다', 'Đã có mục trùng tên'],
    'conflict_rename' => ['両方を残す (別の名前を付ける)', 'Keep both (rename)', '保留两者（自动重命名）', '둘 다 유지 (이름 변경)', 'Giữ cả hai (đổi tên)'],
    'conflict_overwrite' => ['上書きする', 'Overwrite', '覆盖', '덮어쓰기', 'Ghi đè'],
    'conflict_skip' => ['スキップする', 'Skip', '跳过', '건너뛰기', 'Bỏ qua'],
    'delete_title' => ['{n} 件を削除しますか？', 'Delete {n} item(s)?', '要删除 {n} 项吗？', '{n}개 항목을 삭제할까요?', 'Xóa {n} mục?'],
    'delete_note' => ['ゴミ箱には入らず、元に戻せません。', 'There is no trash. This cannot be undone.', '不会放入回收站，且无法恢复。', '휴지통으로 이동하지 않으며 되돌릴 수 없습니다.', 'Không có thùng rác và không thể hoàn tác.'],
    'deleting' => ['削除しています…', 'Deleting…', '正在删除…', '삭제하는 중…', 'Đang xóa…'],
    'deleted' => ['{n} 件を削除しました', 'Deleted {n} item(s)', '已删除 {n} 项', '{n}개 항목을 삭제했습니다', 'Đã xóa {n} mục'],
    'zipping' => ['圧縮しています…', 'Compressing…', '正在压缩…', '압축하는 중…', 'Đang nén…'],
    'unzipping' => ['解凍しています…', 'Extracting…', '正在解压…', '압축 푸는 중…', 'Đang giải nén…'],
    'unzipped' => ['解凍しました', 'Extracted', '解压完成', '압축을 풀었습니다', 'Đã giải nén'],
    'zip_password' => ['パスワードを入力してください', 'Enter the password', '请输入密码', '비밀번호를 입력하세요', 'Nhập mật khẩu'],
    'changing' => ['変更しています…', 'Changing…', '正在更改…', '변경하는 중…', 'Đang thay đổi…'],

    // アップロード
    'uploads' => ['アップロード', 'Uploads', '上传', '업로드', 'Tải lên'],
    'uploaded' => ['{n} 件をアップロードしました', 'Uploaded {n} file(s)', '已上传 {n} 个文件', '파일 {n}개를 업로드했습니다', 'Đã tải lên {n} tệp'],
    'pause' => ['一時停止', 'Pause', '暂停', '일시정지', 'Tạm dừng'],
    'paused' => ['一時停止中', 'Paused', '已暂停', '일시정지됨', 'Đã tạm dừng'],
    'time_left' => ['残り約 {time}', 'About {time} left', '剩余约 {time}', '약 {time} 남음', 'Còn khoảng {time}'],
    'hours' => ['{n} 時間', '{n} hr', '{n} 小时', '{n}시간', '{n} giờ'],
    'minutes' => ['{n} 分', '{n} min', '{n} 分钟', '{n}분', '{n} phút'],
    'seconds' => ['{n} 秒', '{n} sec', '{n} 秒', '{n}초', '{n} giây'],
    'estimating' => ['残り時間を計算中…', 'Estimating time left…', '正在估算剩余时间…', '남은 시간 계산 중…', 'Đang ước tính thời gian…'],
    'resume' => ['再開', 'Resume', '继续', '재개', 'Tiếp tục'],
    'fold' => ['最小化', 'Minimize', '最小化', '최소화', 'Thu gọn'],
    'retry' => ['もう一度送る', 'Retry', '重试', '다시 시도', 'Thử lại'],
    'retrying' => ['接続が切れました。{n} 秒後に続きから再開します', 'Connection lost. Resuming in {n} s', '连接中断，{n} 秒后继续', '연결이 끊겼습니다. {n}초 후 이어서 전송합니다', 'Mất kết nối. Tiếp tục sau {n} giây'],
    'skipped' => ['スキップしました', 'Skipped', '已跳过', '건너뜀', 'Đã bỏ qua'],
    'stop' => ['中止', 'Stop', '停止', '중지', 'Dừng'],
    'stop_uploads' => ['アップロードを中止しますか？', 'Stop uploading?', '要停止上传吗？', '업로드를 중지할까요?', 'Dừng tải lên?'],
    'stop_uploads_note' => ['あとで同じファイルを選ぶと、続きから再開できます。', 'Choose the same files later to continue from where you left off.', '稍后选择相同的文件即可从中断处继续。', '나중에 같은 파일을 선택하면 이어서 업로드할 수 있습니다.', 'Chọn lại cùng tệp sau này để tiếp tục từ chỗ đã dừng.'],

    // パーミッションと詳細情報
    'owner' => ['所有者', 'Owner', '所有者', '소유자', 'Chủ sở hữu'],
    'group' => ['グループ', 'Group', '组', '그룹', 'Nhóm'],
    'others' => ['その他', 'Others', '其他', '기타', 'Khác'],
    'read' => ['読み取り', 'Read', '读取', '읽기', 'Đọc'],
    'write' => ['書き込み', 'Write', '写入', '쓰기', 'Ghi'],
    'execute' => ['実行', 'Execute', '执行', '실행', 'Thực thi'],
    'octal' => ['数値 (例: 644, 755)', 'Number (e.g. 644, 755)', '数值（例如 644、755）', '숫자 (예: 644, 755)', 'Số (ví dụ: 644, 755)'],
    'recursive' => ['フォルダーの中にも適用する', 'Apply to the folder contents too', '同时应用到文件夹中的内容', '폴더 안의 항목에도 적용', 'Áp dụng cho cả nội dung trong thư mục'],
    'apply_to' => ['適用する対象', 'Apply to', '应用对象', '적용 대상', 'Áp dụng cho'],
    'apply_all' => ['ファイルとフォルダー', 'Files and folders', '文件和文件夹', '파일과 폴더', 'Tệp và thư mục'],
    'apply_files' => ['ファイルだけ', 'Files only', '仅文件', '파일만', 'Chỉ tệp'],
    'apply_dirs' => ['フォルダーだけ', 'Folders only', '仅文件夹', '폴더만', 'Chỉ thư mục'],
    'contents' => ['内容', 'Contents', '内容', '내용', 'Nội dung'],
    'contents_count' => ['ファイル {files} 件、フォルダー {dirs} 件', '{files} files, {dirs} folders', '{files} 个文件，{dirs} 个文件夹', '파일 {files}개, 폴더 {dirs}개', '{files} tệp, {dirs} thư mục'],
    'dimensions' => ['画像の大きさ', 'Dimensions', '尺寸', '이미지 크기', 'Kích thước ảnh'],
    'owner_group' => ['所有者 : グループ', 'Owner : group', '所有者 : 组', '소유자 : 그룹', 'Chủ sở hữu : nhóm'],
    'public_url' => ['公開URL', 'Public URL', '公开网址', '공개 URL', 'URL công khai'],
    'share_url' => ['共有URL', 'Share URL', '共享网址', '공유 URL', 'URL chia sẻ'],
    'rel_path' => ['相対パス', 'Relative path', '相对路径', '상대 경로', 'Đường dẫn tương đối'],
    'abs_path' => ['絶対パス', 'Absolute path', '绝对路径', '절대 경로', 'Đường dẫn tuyệt đối'],

    // ビューアー
    'zoom_in' => ['拡大', 'Zoom in', '放大', '확대', 'Phóng to'],
    'zoom_out' => ['縮小', 'Zoom out', '缩小', '축소', 'Thu nhỏ'],
    'zoom_fit' => ['画面に合わせる', 'Fit to screen', '适应屏幕', '화면에 맞추기', 'Vừa màn hình'],
    'no_preview' => ['プレビューできない形式です', 'No preview available', '无法预览此格式', '미리 볼 수 없는 형식입니다', 'Không thể xem trước'],
    'no_play' => ['このブラウザーでは再生できない形式です', 'This browser cannot play this file', '此浏览器无法播放该文件', '이 브라우저에서 재생할 수 없는 형식입니다', 'Trình duyệt này không phát được tệp'],
    'no_pdf' => ['PDF を表示できませんでした', 'Could not display the PDF', '无法显示 PDF', 'PDF를 표시할 수 없습니다', 'Không thể hiển thị PDF'],

    // エディター
    'find' => ['検索', 'Find', '查找', '찾기', 'Tìm'],
    'replace' => ['置換', 'Replace', '替换', '바꾸기', 'Thay thế'],
    'replace_all' => ['すべて置換', 'Replace all', '全部替换', '모두 바꾸기', 'Thay tất cả'],
    'replace_with' => ['置換後の文字列', 'Replace with', '替换为', '바꿀 내용', 'Thay bằng'],
    'replaced' => ['{n} か所を置換しました', 'Replaced {n} match(es)', '已替换 {n} 处', '{n}곳을 바꿨습니다', 'Đã thay {n} chỗ'],
    'match_case' => ['大文字と小文字を区別', 'Match case', '区分大小写', '대소문자 구분', 'Phân biệt chữ hoa, chữ thường'],
    'no_match' => ['一致なし', 'No match', '无匹配', '일치 없음', 'Không khớp'],
    'wrap' => ['行を折り返す', 'Wrap lines', '自动换行', '줄 바꿈', 'Ngắt dòng'],
    'wrap_on' => ['折り返しを解除', 'Unwrap lines', '取消自动换行', '줄 바꿈 해제', 'Bỏ ngắt dòng'],
    'open_public' => ['公開ページを開く', 'Open the public page', '打开公开页面', '공개 페이지 열기', 'Mở trang công khai'],
    'read_only' => ['読み取り専用', 'Read only', '只读', '읽기 전용', 'Chỉ đọc'],
    'line_col' => ['{line} 行 {col} 列', 'Ln {line}, Col {col}', '第 {line} 行，第 {col} 列', '{line}행 {col}열', 'Dòng {line}, cột {col}'],
    'saved' => ['保存しました', 'Saved', '已保存', '저장했습니다', 'Đã lưu'],
    'syntax_warning' => ['保存しましたが、{line} 行目に構文エラーがあります: {message}', 'Saved, but there is a syntax error on line {line}: {message}', '已保存，但第 {line} 行有语法错误：{message}', '저장했지만 {line}행에 구문 오류가 있습니다: {message}', 'Đã lưu nhưng có lỗi cú pháp ở dòng {line}: {message}'],
    'show_line' => ['表示', 'Show', '查看', '보기', 'Xem'],
    'changed_title' => ['ほかで変更されています', 'Changed elsewhere', '已在别处更改', '다른 곳에서 변경됨', 'Đã bị thay đổi ở nơi khác'],
    'changed_overwrite' => ['自分の内容で上書きする', 'Overwrite with my version', '用我的内容覆盖', '내 내용으로 덮어쓰기', 'Ghi đè bằng nội dung của tôi'],
    'changed_reload' => ['編集を破棄して読み込み直す', 'Discard my edits and reload', '放弃编辑并重新加载', '편집을 버리고 다시 불러오기', 'Bỏ chỉnh sửa và tải lại'],
    'encoding_title' => ['文字コードを変更しますか？', 'Change the encoding?', '要更改字符编码吗？', '문자 인코딩을 변경할까요?', 'Đổi bảng mã ký tự?'],
    'encoding_utf8' => ['UTF-8 で保存', 'Save as UTF-8', '以 UTF-8 保存', 'UTF-8로 저장', 'Lưu dạng UTF-8'],
    'unsaved_title' => ['変更を保存しますか？', 'Save changes?', '要保存更改吗？', '변경 내용을 저장할까요?', 'Lưu thay đổi?'],
    'unsaved_text' => ['「{name}」の変更は、保存しないと失われます。', 'Your changes to “{name}” will be lost if you don’t save them.', '如果不保存，对“{name}”的更改将会丢失。', '저장하지 않으면 “{name}”의 변경 내용이 사라집니다.', 'Nếu không lưu, các thay đổi của “{name}” sẽ bị mất.'],
    'discard' => ['保存しない', 'Don’t save', '不保存', '저장 안 함', 'Không lưu'],

    // 設定
    'display' => ['表示', 'Display', '显示', '표시', 'Hiển thị'],
    'maintenance' => ['メンテナンス', 'Maintenance', '维护', '유지 관리', 'Bảo trì'],
    'set_https' => ['公開URLを https:// にする', 'Use https:// for public URLs', '公开网址使用 https://', '공개 URL에 https:// 사용', 'Dùng https:// cho URL công khai'],
    'set_https_note' => ['オフにすると http:// になります。', 'Turn this off to use http://.', '关闭后使用 http://。', '끄면 http://를 사용합니다.', 'Tắt để dùng http://.'],
    'set_subdomain' => ['public_html 直下のフォルダーをサブドメインとして扱う', 'Treat folders directly under public_html as subdomains', '将 public_html 下的一级文件夹视为子域名', 'public_html 바로 아래 폴더를 하위 도메인으로 처리', 'Xem thư mục ngay dưới public_html là tên miền phụ'],
    'set_direct' => ['画像・動画・音楽・PDF を公開URLで読み込む', 'Load images, videos, music and PDFs from public URLs', '通过公开网址加载图片、视频、音乐和 PDF', '이미지, 동영상, 음악, PDF를 공개 URL로 불러오기', 'Tải ảnh, video, nhạc và PDF qua URL công khai'],
    'set_direct_note' => ['PHP を通さないので速くなります。開けないときは自動で PHP 経由に切り替わります。', 'Faster because PHP is bypassed. Falls back to PHP automatically when it fails.', '不经过 PHP，速度更快。无法打开时会自动改为通过 PHP 加载。', 'PHP를 거치지 않아 더 빠릅니다. 열 수 없으면 자동으로 PHP를 사용합니다.', 'Nhanh hơn vì không qua PHP. Tự động chuyển sang PHP khi không mở được.'],
    'set_hidden' => ['隠しファイル (. で始まるもの) を表示する', 'Show hidden files (starting with a dot)', '显示隐藏文件（以 . 开头）', '숨김 파일(.으로 시작) 표시', 'Hiện tệp ẩn (bắt đầu bằng dấu chấm)'],
    'set_htaccess' => ['.htaccess の設定を確認・追記する', 'Check and add .htaccess rules', '检查并补充 .htaccess 规则', '.htaccess 설정 확인 및 추가', 'Kiểm tra và thêm quy tắc .htaccess'],
    'set_thumbs' => ['サムネイルを作り直す', 'Rebuild thumbnails', '重新生成缩略图', '미리보기 이미지 다시 만들기', 'Tạo lại ảnh thu nhỏ'],
    'thumbs_cleared' => ['サムネイルを消しました。表示するときに作り直します。', 'Thumbnails cleared. They are rebuilt when shown.', '缩略图已清除，显示时会重新生成。', '미리보기 이미지를 지웠습니다. 표시할 때 다시 만듭니다.', 'Đã xóa ảnh thu nhỏ. Chúng sẽ được tạo lại khi hiển thị.'],
    'htaccess_ok' => ['.htaccess は設定済みです。', '.htaccess is already set up.', '.htaccess 已配置好。', '.htaccess가 이미 설정되어 있습니다.', '.htaccess đã được thiết lập.'],
    'htaccess_updated' => ['.htaccess に設定を追記しました。', 'Rules were added to .htaccess.', '已向 .htaccess 添加规则。', '.htaccess에 설정을 추가했습니다.', 'Đã thêm quy tắc vào .htaccess.'],
    'htaccess_readonly' => ['.htaccess に書き込めません。パーミッションを確認してください。', 'Cannot write to .htaccess. Check its permissions.', '无法写入 .htaccess，请检查权限。', '.htaccess에 쓸 수 없습니다. 권한을 확인하세요.', 'Không thể ghi vào .htaccess. Hãy kiểm tra quyền.'],
    'htaccess_reverted' => ['サーバーがエラーになるため、.htaccess を元に戻しました。', 'The server reported an error, so .htaccess was restored.', '服务器报错，已还原 .htaccess。', '서버 오류가 발생하여 .htaccess를 되돌렸습니다.', 'Máy chủ báo lỗi nên .htaccess đã được khôi phục.'],
    'current_password' => ['現在のパスワード', 'Current password', '当前密码', '현재 비밀번호', 'Mật khẩu hiện tại'],
    'new_password' => ['新しいパスワード (8文字以上)', 'New password (8 or more characters)', '新密码（至少 8 个字符）', '새 비밀번호 (8자 이상)', 'Mật khẩu mới (ít nhất 8 ký tự)'],
    'new_password_again' => ['新しいパスワード (確認)', 'New password (again)', '新密码（确认）', '새 비밀번호 (확인)', 'Nhập lại mật khẩu mới'],
    'password_changed' => ['変更しました。他の端末はログアウトされます。', 'Changed. Other devices are signed out.', '已更改。其他设备将退出登录。', '변경했습니다. 다른 기기는 로그아웃됩니다.', 'Đã thay đổi. Các thiết bị khác sẽ bị đăng xuất.'],

    // キーボードショートカット
    'keys_move' => ['移動と選択', 'Moving and selecting', '移动与选择', '이동과 선택', 'Di chuyển và chọn'],
    'keys_actions' => ['操作', 'Actions', '操作', '작업', 'Thao tác'],
    'keys_viewer' => ['ビューアー', 'Viewer', '查看器', '뷰어', 'Trình xem'],
    'keys_editor' => ['エディター', 'Editor', '编辑器', '편집기', 'Trình soạn thảo'],
    'key_space' => ['スペース', 'Space', '空格', '스페이스', 'Phím cách'],
    'key_move' => ['項目を移動', 'Move between items', '在项目间移动', '항목 이동', 'Di chuyển giữa các mục'],
    'key_extend' => ['範囲を選択', 'Extend the selection', '扩展选择范围', '범위 선택', 'Mở rộng vùng chọn'],
    'key_toggle' => ['選択 / 解除', 'Select / deselect', '选择/取消选择', '선택/해제', 'Chọn / bỏ chọn'],
    'key_ends' => ['先頭 / 末尾へ', 'First / last item', '第一项/最后一项', '처음/끝으로', 'Mục đầu / cuối'],
    'key_step' => ['前 / 次のファイル', 'Previous / next file', '上一个/下一个文件', '이전/다음 파일', 'Tệp trước / sau'],
    'key_zoom' => ['拡大 / 縮小', 'Zoom in / out', '放大/缩小', '확대/축소', 'Phóng to / thu nhỏ'],
    'key_play' => ['再生 / 一時停止', 'Play / pause', '播放/暂停', '재생/일시정지', 'Phát / tạm dừng'],
    'key_video' => ['動画を全画面表示', 'Full-screen video', '视频全屏', '동영상 전체 화면', 'Video toàn màn hình'],
    'key_indent' => ['字下げ / 戻す', 'Indent / outdent', '增加/减少缩进', '들여쓰기/내어쓰기', 'Thụt lề / bỏ thụt lề'],

    // API の使い方
    'api_lead' => ['Basic 認証を使って、スクリプトからも操作できます。例はそのまま貼り付けて使えます。', 'Use Basic authentication to work from scripts. The examples can be pasted as they are.', '可通过 Basic 认证在脚本中操作。示例可直接粘贴使用。', 'Basic 인증으로 스크립트에서도 사용할 수 있습니다. 예제를 그대로 붙여넣어 사용하세요.', 'Dùng xác thực Basic để thao tác từ script. Có thể dán và dùng ngay các ví dụ.'],
    'api_list' => ['一覧', 'List', '列表', '목록', 'Liệt kê'],
    'api_upload' => ['アップロード (PUT)', 'Upload (PUT)', '上传 (PUT)', '업로드 (PUT)', 'Tải lên (PUT)'],
    'api_multipart' => ['複数ファイルのアップロード', 'Upload several files', '上传多个文件', '여러 파일 업로드', 'Tải lên nhiều tệp'],
    'api_resume' => ['途中から再開できるアップロード', 'Resumable upload', '断点续传', '이어 올리기', 'Tải lên có thể tiếp tục'],
    'api_download' => ['ダウンロード', 'Download', '下载', '다운로드', 'Tải xuống'],
    'api_download_zip' => ['まとめて ZIP でダウンロード', 'Download several items as ZIP', '打包为 ZIP 下载', '여러 항목을 ZIP으로 다운로드', 'Tải xuống nhiều mục dạng ZIP'],
    'api_delete' => ['削除', 'Delete', '删除', '삭제', 'Xóa'],
    'api_batch' => ['まとめて削除', 'Delete several items', '批量删除', '일괄 삭제', 'Xóa nhiều mục'],
    'api_mkdir' => ['ディレクトリの作成', 'Create a directory', '创建目录', '디렉터리 만들기', 'Tạo thư mục'],
    'api_create' => ['ファイルの作成', 'Create a file', '创建文件', '파일 만들기', 'Tạo tệp'],
    'api_rename' => ['名前の変更', 'Rename', '重命名', '이름 바꾸기', 'Đổi tên'],
    'api_copy' => ['コピー', 'Copy', '复制', '복사', 'Sao chép'],
    'api_move' => ['移動', 'Move', '移动', '이동', 'Di chuyển'],
    'api_zip' => ['圧縮', 'Compress', '压缩', '압축', 'Nén'],
    'api_unzip' => ['解凍', 'Extract', '解压', '압축 풀기', 'Giải nén'],
    'api_chmod' => ['パーミッションの変更', 'Change permissions', '更改权限', '권한 변경', 'Thay đổi quyền'],
    'api_info' => ['詳細情報', 'Details', '详细信息', '상세 정보', 'Chi tiết'],
    'api_search' => ['検索', 'Search', '搜索', '검색', 'Tìm kiếm'],

    // エラー (e_ + API のエラーコード)
    'e_auth' => ['ログインしてください。', 'Please sign in.', '请登录。', '로그인하세요.', 'Vui lòng đăng nhập.'],
    'e_bad_login' => ['ユーザー名かパスワードが違います。', 'Wrong user name or password.', '用户名或密码错误。', '사용자 이름 또는 비밀번호가 올바르지 않습니다.', 'Sai tên người dùng hoặc mật khẩu.'],
    'e_too_many' => ['ログインの失敗が続いています。{wait} 秒後にお試しください。', 'Too many failed attempts. Try again in {wait} seconds.', '失败次数过多，请在 {wait} 秒后重试。', '실패가 반복되었습니다. {wait}초 후 다시 시도하세요.', 'Sai quá nhiều lần. Thử lại sau {wait} giây.'],
    'e_csrf' => ['ページを読み込み直してください。', 'Please reload the page.', '请重新加载页面。', '페이지를 새로고침하세요.', 'Vui lòng tải lại trang.'],
    'e_bad_path' => ['パスが正しくありません。', 'The path is not valid.', '路径无效。', '경로가 올바르지 않습니다.', 'Đường dẫn không hợp lệ.'],
    'e_bad_name' => ['この名前は使えません。', 'This name cannot be used.', '无法使用此名称。', '사용할 수 없는 이름입니다.', 'Không thể dùng tên này.'],
    'e_not_found' => ['見つかりません。移動または削除された可能性があります。', 'Not found. It may have been moved or deleted.', '未找到，可能已被移动或删除。', '찾을 수 없습니다. 이동되었거나 삭제되었을 수 있습니다.', 'Không tìm thấy. Có thể đã bị di chuyển hoặc xóa.'],
    'e_outside' => ['ホームディレクトリの外は操作できません。', 'Items outside of the home directory cannot be used.', '无法操作主目录之外的内容。', '홈 디렉터리 밖은 조작할 수 없습니다.', 'Không thể thao tác ngoài thư mục chính.'],
    'e_denied' => ['権限がないため操作できません。', 'Permission denied.', '权限不足。', '권한이 없습니다.', 'Không có quyền thực hiện.'],
    'e_exists' => ['同じ名前の項目があります。', 'An item with this name already exists.', '已存在同名项目。', '같은 이름의 항목이 있습니다.', 'Đã có mục trùng tên.'],
    'e_not_dir' => ['フォルダーではありません。', 'This is not a folder.', '不是文件夹。', '폴더가 아닙니다.', 'Đây không phải thư mục.'],
    'e_is_dir' => ['同じ名前のフォルダーがあります。', 'A folder with this name already exists.', '已存在同名文件夹。', '같은 이름의 폴더가 있습니다.', 'Đã có thư mục trùng tên.'],
    'e_into_self' => ['フォルダーをそれ自身の中には入れられません。', 'A folder cannot be put into itself.', '不能将文件夹放入其自身。', '폴더를 자기 자신 안에 넣을 수 없습니다.', 'Không thể đặt thư mục vào chính nó.'],
    'e_self' => ['このアプリ自身が含まれているため操作できません。', 'This contains the application itself, so it cannot be changed.', '其中包含本应用自身，无法操作。', '이 앱 자체가 포함되어 있어 작업할 수 없습니다.', 'Mục này chứa chính ứng dụng nên không thể thay đổi.'],
    'e_root' => ['いちばん上のフォルダー自体は変更できません。', 'The top folder itself cannot be changed.', '无法更改最上层文件夹本身。', '최상위 폴더 자체는 변경할 수 없습니다.', 'Không thể thay đổi thư mục gốc.'],
    'e_locked_out' => ['この権限にすると、このアプリ自体が開けなくなるため変更しませんでした。', 'Not changed, because this application itself could no longer be opened.', '未更改，否则本应用自身将无法打开。', '이 권한으로 바꾸면 이 앱 자체를 열 수 없게 되므로 변경하지 않았습니다.', 'Không thay đổi vì chính ứng dụng này sẽ không mở được nữa.'],
    'e_htaccess' => ['この内容ではサイト全体がエラーになるため、.htaccess を元に戻しました。', 'The previous .htaccess was restored, because the whole site stopped working with this one.', '此内容会导致整个网站出错，已恢复原来的 .htaccess。', '이 내용으로는 사이트 전체에 오류가 발생하여 .htaccess를 원래대로 되돌렸습니다.', 'Đã khôi phục .htaccess cũ vì nội dung này làm hỏng toàn bộ trang web.'],
    'e_too_large' => ['ファイルが大きすぎます。', 'The file is too large.', '文件过大。', '파일이 너무 큽니다.', 'Tệp quá lớn.'],
    'e_no_space' => ['書き込めませんでした。空き容量を確認してください。', 'Could not write the file. Check the free disk space.', '无法写入，请检查剩余空间。', '쓸 수 없습니다. 남은 용량을 확인하세요.', 'Không thể ghi. Hãy kiểm tra dung lượng trống.'],
    'e_binary' => ['テキストファイルではありません。', 'This is not a text file.', '不是文本文件。', '텍스트 파일이 아닙니다.', 'Đây không phải tệp văn bản.'],
    'e_encoding' => ['{encoding} では表せない文字が含まれています。', 'Some characters cannot be saved in {encoding}.', '包含无法以 {encoding} 保存的字符。', '{encoding}(으)로 저장할 수 없는 문자가 있습니다.', 'Có ký tự không lưu được bằng {encoding}.'],
    'e_changed' => ['開いたあとに、ほかの人かプログラムがこのファイルを変更しました。', 'Someone or something changed this file after you opened it.', '您打开后，此文件已被其他人或程序更改。', '파일을 연 뒤에 다른 사람이나 프로그램이 변경했습니다.', 'Tệp đã bị người khác hoặc chương trình khác thay đổi sau khi bạn mở.'],
    'e_syntax' => ['{line} 行目に構文エラーがあります。このアプリが動かなくなるため保存しませんでした。', 'Line {line} has a syntax error. Not saved, because it would break this application.', '第 {line} 行有语法错误。为避免本应用无法运行，未保存。', '{line}행에 구문 오류가 있습니다. 이 앱이 작동하지 않게 되므로 저장하지 않았습니다.', 'Dòng {line} có lỗi cú pháp. Không lưu vì sẽ làm hỏng ứng dụng này.'],
    'e_not_archive' => ['解凍できない形式です。', 'This format cannot be extracted.', '无法解压此格式。', '압축을 풀 수 없는 형식입니다.', 'Không thể giải nén định dạng này.'],
    'e_unsupported' => ['このサーバーでは対応していない形式です。', 'This server does not support this format.', '此服务器不支持该格式。', '이 서버에서 지원하지 않는 형식입니다.', 'Máy chủ này không hỗ trợ định dạng này.'],
    'e_corrupt' => ['ファイルが壊れています。', 'The file is damaged.', '文件已损坏。', '파일이 손상되었습니다.', 'Tệp bị hỏng.'],
    'e_link' => ['安全のため、リンクは展開しませんでした。', 'Links are not extracted for safety.', '出于安全考虑，未解压链接。', '안전을 위해 링크는 풀지 않았습니다.', 'Vì lý do an toàn, liên kết không được giải nén.'],
    'e_password' => ['パスワードが違います。', 'Wrong password.', '密码错误。', '비밀번호가 올바르지 않습니다.', 'Sai mật khẩu.'],
    'e_bad_mode' => ['644 や 755 のような数値を入力してください。', 'Enter a number such as 644 or 755.', '请输入 644 或 755 之类的数值。', '644나 755 같은 숫자를 입력하세요.', 'Nhập số như 644 hoặc 755.'],
    'e_weak_password' => ['パスワードは 8～72 バイトにしてください。', 'The password must be 8 to 72 bytes long.', '密码长度须为 8～72 字节。', '비밀번호는 8~72바이트여야 합니다.', 'Mật khẩu phải dài từ 8 đến 72 byte.'],
    'e_bad_password' => ['現在のパスワードが違います。', 'The current password is wrong.', '当前密码错误。', '현재 비밀번호가 올바르지 않습니다.', 'Mật khẩu hiện tại không đúng.'],
    'e_mismatch' => ['新しいパスワードが一致しません。', 'The new passwords do not match.', '两次输入的新密码不一致。', '새 비밀번호가 일치하지 않습니다.', 'Mật khẩu mới không khớp.'],
    'e_io' => ['サーバーでファイルを扱えませんでした。', 'The server could not handle the file.', '服务器无法处理该文件。', '서버에서 파일을 처리할 수 없습니다.', 'Máy chủ không xử lý được tệp.'],
    'e_data_dir' => ['設定などの保存先（{place}）を PHP が読み書きできません。フォルダーがあること、所有者が PHP を動かしているユーザーであること、パーミッションが 700 であることを確認してください。', 'PHP cannot read and write its data folder ({place}). Check that the folder exists, that it belongs to the user running PHP, and that its permissions are 700.', 'PHP 无法读写数据文件夹（{place}）。请确认该文件夹存在、所有者是运行 PHP 的用户，并且权限为 700。', 'PHP가 데이터 폴더({place})를 읽고 쓸 수 없습니다. 폴더가 있는지, 소유자가 PHP를 실행하는 사용자인지, 권한이 700인지 확인하세요.', 'PHP không thể đọc và ghi thư mục dữ liệu ({place}). Hãy kiểm tra xem thư mục có tồn tại, có thuộc về người dùng chạy PHP và có quyền 700 hay không.'],
    'e_no_storage' => ['変更を保存できる場所がサーバーにありません。PHP を動かしているユーザー（{user}）が書き込めるフォルダーを作り、{file} の DATA_DIR に指定してください。', 'This server has no place to keep changes. Create a folder that the user running PHP ({user}) can write to, and set it as DATA_DIR in {file}.', '服务器上没有可以保存更改的位置。请创建一个运行 PHP 的用户（{user}）可以写入的文件夹，并在 {file} 的 DATA_DIR 中指定。', '변경한 내용을 저장할 곳이 서버에 없습니다. PHP를 실행하는 사용자({user})가 쓸 수 있는 폴더를 만들고 {file}의 DATA_DIR에 지정하세요.', 'Máy chủ không có nơi để lưu thay đổi. Hãy tạo một thư mục mà người dùng chạy PHP ({user}) có thể ghi, rồi đặt thư mục đó làm DATA_DIR trong {file}.'],
    'edit_password' => ['パスワードだけなら、同じファイルの LOGIN_PASSWORD を書き換えても変更できます。', 'To change only the password, you can also edit LOGIN_PASSWORD in the same file.', '如果只想更改密码，也可以修改同一文件中的 LOGIN_PASSWORD。', '비밀번호만 바꾸려면 같은 파일의 LOGIN_PASSWORD를 수정해도 됩니다.', 'Nếu chỉ cần đổi mật khẩu, bạn cũng có thể sửa LOGIN_PASSWORD trong cùng tệp đó.'],
    'e_server' => ['サーバーでエラーが発生しました。({message})', 'The server reported an error. ({message})', '服务器发生错误。（{message}）', '서버에서 오류가 발생했습니다. ({message})', 'Máy chủ gặp lỗi. ({message})'],
    'e_http' => ['サーバーから正しい応答がありません。({message})', 'Unexpected response from the server. ({message})', '服务器响应异常。（{message}）', '서버 응답이 올바르지 않습니다. ({message})', 'Phản hồi không hợp lệ từ máy chủ. ({message})'],
    'e_network' => ['サーバーに接続できません。', 'Cannot reach the server.', '无法连接服务器。', '서버에 연결할 수 없습니다.', 'Không thể kết nối tới máy chủ.'],
    'e_unreadable' => ['ファイルを読み取れません。送信中に変更または移動された可能性があります。', 'Cannot read the file. It may have been changed or moved while uploading.', '无法读取文件，上传过程中可能已被更改或移动。', '파일을 읽을 수 없습니다. 전송 중에 변경되었거나 이동되었을 수 있습니다.', 'Không đọc được tệp. Có thể tệp đã bị thay đổi hoặc di chuyển khi đang tải lên.'],
    'e_clipboard' => ['コピーできませんでした。', 'Could not copy.', '无法复制。', '복사하지 못했습니다.', 'Không thể sao chép.'],
];

/* ============================================================================
 * 13. PWA 用アセット (?asset=名前)
 * ========================================================================= */

const LOGO = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="15" fill="#0b57d0"/>'
    . '<path d="M32 12.5 52 28.6V46a5 5 0 0 1-5 5H17a5 5 0 0 1-5-5V28.6Z" fill="#fff" stroke="#fff" stroke-width="3" stroke-linejoin="round"/>'
    . '<path d="M12 38.5h40M18.5 45h12" stroke="#0b57d0" stroke-width="3.3"/><circle cx="43.5" cy="45" r="2.9" fill="#e60012"/></svg>';

/** 192px は通常用、512px は OS が好きな形に切り抜けるよう余白を広くしたもの */
const ICONS_PNG = [
    192 => 'iVBORw0KGgoAAAANSUhEUgAAAMAAAADACAMAAABlApw1AAAAIGNIUk0AAHomAACAhAAA+gAAAIDoAAB1MAAA6mAAADqYAAAXcJy6UTwAAAA/UExURf///wpWzxxi00N92rHJ8Njk93eh5P7+/oas5y'
        . '1u1kyE3GmY4sna9F2P3/nLz/Waoe5VYegYJ+UAEeoxP+oyP2ShQrAAAAABdFJOUwBA5thmAAAAAWJLR0QAiAUdSAAAAAd0SU1FB+oMFgwpBIG41ZAAAAQmSURBVHja7d2LdtowDAZgL+ROCdD2/Z+1'
        . '7bbOoQciyZIii0kPwPm/IpFL7SQlVP0yKFyySsOLISzDCyCsozMJ1rGZBOvITIJ1XCbBOiqXYJ2TKbAOySVYJ+QKrPNxBdbpuALrbFyBdTKuwDoXV2CdiiuwzsQWWEfiAqwTcQXWedgC6zhcgHUars'
        . 'A6C1tgHYULsE7CFlgH+e8B1jnYAusYXIB1CrbAOkTdgKZxDTi0XdcelAGKH993w2d1va5A7bObcfhbo14fKQKmdvhX7eQPMHfDqrpZDaD0wf1NfsVB0AHk9s+lNAgqgHX7aw+CBmDuhrulMggKgOOD'
        . '/J+CowPAvfbXHARpwP32VxwEYcD8MgD1IjwIsoDH7a82CJKA7fZXGgRBANT+OoMgB4DbX2UQxACY9tcYBCEAtv3lB0EGgG9/8UEQARwI7b8aBJGLZQnAidT+q0E4VQGgt7/oILABJe0vOQhcQFn7Cw'
        . '4CE1Da/nKDwAJw2l9qEDgAXvsLDQIDMDHbP9cLQ1AO4Ld/LsYglAKaXi7+V/Wlg1AIkGr/XKWDUAaQz18sKALMgu2fq+y+VwlAuP1zlQwCHSBz9LpfBcc0MkCj/XPRB4EK0Gn/XORBIAJ65fz0/4SQ'
        . 'AJrtn4s2CBSAbvvnIg0CAaDd/rkog4AH6Lf/SoAfBCxgn/bPhR4EJGCv9s+FHQQcgHLjVqqQN4BRANqNW6nC3QBGAPZu/1yYQYAB+7d/LsQggAC5S/eSgi/3IUBjmv/zO4C6CAKcbPMPA3S/AgKoXX'
        . '1hCzomQwCzX6DvGgMQgAAEIAABCEAAAhCAAAQgAAEIQAACYAYYe5MapQCd2kbC7Zq6AAQgAAEIQAAEAO6PxP7PhQIQgACo1XK+XC7nxStguVxfv+p6eUioGnD+E/834ewQsMr/WKADaI8zpo7t1lq1'
        . '5e11XW/LbgDClp2tnULn19s67wagLM/eWK7z/gPwvheAdHI6PfwKlusPwHXZCQCuArup1jmgqRDgvoXcD/G+P6PcRX/3/4LoA9mwUbgDGReguW4UdSrBXTc6KwJQJ3PQnnsIMKmuvIdPp8GfPHDxt/'
        . 'LadeiCpoXygQDjtcfgTza8/N5k98Z3wQdNeAOE6WU9dBhD7eAw/AoQZy2IPTSGU4A4acFsAjLbRIM578Vsw7LaRoN6XgZqH5nNGOBO23E7+Sy+A+TzSvzvpUQKmj13437tx0VetxKeejyN+22IHtFX'
        . 'raTHNk/bd9qk0rdHwkU39bnT0+HUj4rVnw60f4nG4/sDEADXgid5C4pfwdO8Ccg/wKngid5H5lPg/aV8T/ZWRH8C768GTU8IcCVIybcgJd+ClHwLUvItSMm3ICXfAih/7QI4f9UEVPyKBdj8lRII8W'
        . 'sU0OJXZyiIXxOhMH4tBEZ8ewQ7vCUCl+wDVbOjmH5wNKYAAAAASUVORK5CYII=',
    512 => 'iVBORw0KGgoAAAANSUhEUgAAAgAAAAIACAMAAADDpiTIAAAAIGNIUk0AAHomAACAhAAA+gAAAIDoAAB1MAAA6mAAADqYAAAXcJy6UTwAAAA/UExURQtX0C5v1hph0oar59fk9/////X4/cna9LPK8E'
        . 'uD3HCc40J82mqY4qC97frO0fi9we1TXugiMeYAEvWcovJ5gotj/U0AAAABYktHRAX4b+nHAAAAB3RJTUUH6gwWDCkEgbjVkAAABpxJREFUeNrt3Qt2o0YQQFEj6AZ9rY/3v9ZoTnzO2GNbFrixgLp3'
        . 'AaNEvFEVqJU8PQEAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAC/q6q8B2Gt6iZdNfXKexFRndOrXHs34v31b9MbnQ+BaLO/Se'
        . '80doFQ1jn9I6+9K4HGf/qERSDM+O/SpywCMce/RSD6+LcIhB//FoHo4//NIuBNCjn+LQLRx79FYPk26U4b79USdeluFoGY498isFzbnHrJW+9ZyPFvEYg+/i0Cy/P+7Mf9Wl8OLWP9y2mgbBVcgF0a'
        . 'Lu+8f3O3Tz+y9w6GHP8WgYhPfzwTWtz4z6kAi8Bc1akQp0RmOf67VIxFIOb4twjM1zqnopwSCTr+LQLRx7/fjUQf/xaB6OPfIhB+/FsEoo9/p0Sij3+LQPTxbxGYg036FY6LTlSXfolFIOb4twhM2T'
        . 'anX+R3I0HHv0Ug+vi3CEzy6U+bHsApkcmsfzk9hFVwGnYPuv6Oi07DPj2Q343EHP8WgYhPfywCxr8vh6alTpPglMiDxn+XJsJx0Zjj3yLwSOucJsQiEHT8WwSij3+LQPTxbxGIPv4tAuHHv1Miv6pL'
        . 'E+aUSMzxbxGIPv4dF/0dmzQDFoGY498iEH38v1kEPBMawTan2bAIBB3/FoHo498iMI5HH/10XPTB619OM+SZUCm7WV5/vxspZZ9my+9GYo5/i0DEpz8WAePfKZHS6rQAjosOHv9dWgTHRWOOf4vAz6'
        . 'xzWgyLQNDxbxGIPv4tAtHHv0Ug+vi3CIQf/06J9NSlxXJKJOb4twhEH/9vFgHHRW/apMWzCMQc/xaB6OPfKZHvbHMKwiIQdPz/5bhozPH/l+Oi/3z506ZgLAIR1z/PhD63yykgvxsJuf55JvTx738K'
        . 'y2fA01x/+VloCtgDZv3TP3eDJeTIAWTXv0qhmQHr2AH4ViB4AA6KCkAAAhCAAAQgAAEIQAACEIAABCAAAQhAAAIQgAAEIAABCEAAAhCAAAQgAAEIQAACEIAABCAAAQhAAAIQgAAEIAABCEAAAhCAAA'
        . 'QgAAEIQAACEIAABCAAAQhAAAIQgAAEIAABCEAAAhCAAAQgAAEIQAACEIAABCAAAQhAAAIQgAAeG0BbB9IK4EMAof7/SXsBCEAAAhCAAAQgAAEIQAACEIAABCAAAQhAAAIQgAAEIAABCEAAAhCAAAQg'
        . 'AAEIQAACWHQAzgQGD8CpYAEIQAACEIAABCAAAQhAAAIQgAAEIAABCEAA05UPV1kAIQPIz8fT+X/HSxZAsADy5fzOSxZAoAD+vfzDEhDAbAM4nj9xzAKIEUD+9Pqfz6eDAEIE8MX1vxaQBRAggJfzl4'
        . '4CGDGAZl/qUFbX/uD6H843XAQwUgBN2Xerqgc/vjndCuAkgHECqIu/dtUMu/6X800vAhghgLYa4cVXTfkPgKuDAMoHUI/y6rviG8AfzwIoHkAz0st35SdArxkggDsD2Iz08lXJZwAD1kAB3BlANdbr'
        . '5/IrwPksgNIB5NFef8DjgG+v/zkLoHAA3WivX/f/GuD7AA4CWHAASQBLGgGdETCLJXBlCYwdwFhv1Mpt4DwCaEd6+b0HQaEfBW9GeRTsu4AxHsXtJvIc8PsloM/3wZUA7n6v2tUk/v5fPd8O4CKAPn'
        . 'o8gSn7IbAbfiboWOxAiOvf6z4st6WOhO3bwceBvtsCnvv8C7n+T02aoedCRwIb1/+pnWMAX98KvvT6YzrXf9CRjOkW0O9QuAB+sIpPcgpcev4hG9d/6L344338ddjx0PfPcBc47OuYiTi8S+D03PsP'
        . 'sAMOfRw/mU+By/F0ul7707D/PsTe1X8aeDR7GXwT8McqbgArV3++TwIKaF37Wd8I/pibwNcZkGNe/2wCvKp9APhCKB4PAYLfCe5c99AfAT4A3trGC8DXALH3wNo1f6+Ldf0dBPjwMCDUGtB4BPBBFe'
        . 'hxULYAfCLQ/ztk62qH/k7AI8DYBbj+X0+BAHtAdgrk1ia4+HuBxv53+25w4adDOvd/39kv+fo7BXrPIrDYMdAa//fZLTKBxve/PW4IF3c70Lj56zkI9gtqIO99+A9qYBGjoHH1h9vWM2+gqT33//Gj'
        . 'gaqqtuvZ2V7/sd30AwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAADc8h/ZAI8J4qAm2wAAAABJRU5ErkJggg==',
];

const SERVICE_WORKER = <<<'JAVASCRIPT'
// オフラインのときの案内と、Range が PHP に届かないサーバーでの動画のシークを受け持つ。ファイルや一覧は保存しない
const CACHE = 'homedrive', OFFLINE = location.pathname + '?asset=offline';
addEventListener('install', (e) => {
  skipWaiting();
  e.waitUntil(caches.open(CACHE).then((c) => c.add(new Request(OFFLINE, { cache: 'reload' }))));
});
addEventListener('activate', (e) => e.waitUntil(clients.claim()));
addEventListener('fetch', (e) => {
  const url = new URL(e.request.url);
  if (url.origin !== location.origin || url.pathname !== location.pathname) return;
  if (e.request.mode === 'navigate' && !/[?&](api|asset)=/.test(url.search)) {
    e.respondWith(fetch(e.request).catch(() => caches.match(OFFLINE)));
  } else if (url.searchParams.has('seek')) {
    e.respondWith(fetch(url, { headers: { 'X-Range': e.request.headers.get('range') ?? 'bytes=0-' }, cache: 'no-store' }));
  }
});

JAVASCRIPT;

/** 内容のハッシュを付けるので、ブラウザーは変更があるまで再取得しない */
function asset_url(string $name, string $body): string
{
    return self_path() . "?asset=$name&amp;v=" . asset_version($body);
}

function asset_version(string $body): string
{
    return substr(hash('sha256', $body), 0, 12);
}

function manifest(): string
{
    $app = self_path();
    $icon = static fn(string $file, string $type, string $sizes, string $use): array
        => ['src' => "$app?asset=$file", 'type' => $type, 'sizes' => $sizes, 'purpose' => $use];
    return (string) json_encode([
        'id' => $app, 'start_url' => $app, 'scope' => $app, 'name' => APP_NAME, 'short_name' => APP_NAME,
        'description' => tr('description'), 'lang' => LANGS[lang()][1],
        'display' => 'fullscreen', 'display_override' => ['fullscreen', 'standalone'],
        'background_color' => THEME_COLORS['light'], 'theme_color' => THEME_COLORS['light'],
        'icons' => [
            $icon('icon-192.png', 'image/png', '192x192', 'any'),
            $icon('icon-512.png', 'image/png', '512x512', 'maskable'),
            $icon('icon-512.png', 'image/png', '512x512', 'any'),
            $icon('icon.svg', 'image/svg+xml', 'any', 'any'),
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function asset(string $name): never
{
    if ($name === 'offline') {
        html('offline', '<main class="login"><div class="card"><span class="logo" aria-hidden="true">' . LOGO . '</span><h1>' . h(tr('offline_title')) . '</h1><p>'
            . h(tr('offline_text')) . '</p><a class="btn" href="' . h(self_path()) . '">' . h(tr('a_reload')) . '</a></div></main>');
    }
    [$type, $body] = match ($name) {
        'app.js' => ['text/javascript; charset=utf-8', APP_JS],
        'sw.js' => ['text/javascript; charset=utf-8', SERVICE_WORKER],
        'manifest' => ['application/manifest+json; charset=utf-8', manifest()],
        'icon.svg' => ['image/svg+xml', LOGO],
        'icon-192.png' => ['image/png', (string) base64_decode(ICONS_PNG[192])],
        'icon-512.png' => ['image/png', (string) base64_decode(ICONS_PNG[512])],
        default => fail(404, 'not_found', 'Not Found'),
    };
    header("Content-Type: $type");
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: ' . (($_GET['v'] ?? '') === asset_version($body) ? 'public, max-age=31536000, immutable' : 'no-cache'));
    send_body($body);
    exit;
}

/* ============================================================================
 * 14. 画面
 * ========================================================================= */

const THEME_COLORS = ['light' => '#f2f5fb', 'dark' => '#101316'];
const LANG_COOKIE = 'homedrive_lang';
const THEME_COOKIE = 'homedrive_theme';

/** 画面で使うアイコン (Lucide)。<use href="#i-名前"> で参照する */
const ICONS = [
    'menu' => '<path d="M4 5h16"/><path d="M4 12h16"/><path d="M4 19h16"/>',
    'search' => '<path d="m21 21-4.34-4.34"/><circle cx="11" cy="11" r="8"/>',
    'x' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
    'right' => '<path d="m9 18 6-6-6-6"/>',
    'down' => '<path d="m6 9 6 6 6-6"/>',
    'left' => '<path d="m15 18-6-6 6-6"/>',
    'up' => '<path d="m5 12 7-7 7 7"/><path d="M12 19V5"/>',
    'plus' => '<path d="M5 12h14"/><path d="M12 5v14"/>',
    'folder' => '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    'folder-plus' => '<path d="M12 10v6"/><path d="M9 13h6"/><path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    'file-plus' => '<path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M9 15h6"/><path d="M12 18v-6"/>',
    'upload' => '<path d="M12 3v12"/><path d="m17 8-5-5-5 5"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>',
    'folder-up' => '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/><path d="M12 10v6"/><path d="m9 13 3-3 3 3"/>',
    'download' => '<path d="M12 15V3"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/>',
    'trash' => '<path d="M10 11v6"/><path d="M14 11v6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
    'pencil' => '<path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z"/><path d="m15 5 4 4"/>',
    'copy' => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
    'cut' => '<circle cx="6" cy="6" r="3"/><path d="M8.12 8.12 12 12"/><path d="M20 4 8.12 15.88"/><circle cx="6" cy="18" r="3"/><path d="M14.8 14.8 20 20"/>',
    'paste' => '<path d="M12 14h8"/><path d="M16 4h2a2 2 0 0 1 2 2v2.37"/><path d="m17 17 3-3-3-3"/><path d="M8 4H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-.37"/><rect x="8" y="2" width="8" height="4" rx="1"/>',
    'link' => '<path d="m11 6 1.5-1.5a5 5 0 0 1 8.415 3.51A5 5 0 0 1 19.5 11.5L18 13"/><path d="m13 18-1.5 1.5a5 5 0 0 1-8.415-3.51A5 5 0 0 1 4.5 12.5L6 11"/><path d="m9 15 6-6"/>',
    'globe' => '<circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/>',
    'archive' => '<path d="M13.659 22H18a2 2 0 0 0 2-2V8a2.4 2.4 0 0 0-.706-1.706l-3.588-3.588A2.4 2.4 0 0 0 14 2H6a2 2 0 0 0-2 2v11.5"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M8 12v-1"/><path d="M8 18v-2"/><path d="M8 7V6"/><circle cx="8" cy="20" r="2"/>',
    'extract' => '<path d="M12 22v-9"/><path d="M15.17 2.21a1.67 1.67 0 0 1 1.63 0L21 4.57a1.93 1.93 0 0 1 0 3.36L8.82 14.79a1.66 1.66 0 0 1-1.64 0L3 12.43a1.93 1.93 0 0 1 0-3.36z"/><path d="M20 13v3.87a2.06 2.06 0 0 1-1.11 1.83l-6 3.08a1.93 1.93 0 0 1-1.78 0l-6-3.08A2.06 2.06 0 0 1 4 16.87V13"/><path d="M21 12.43a1.93 1.93 0 0 0 0-3.36L8.83 2.2a1.64 1.64 0 0 0-1.63 0L3 4.57a1.93 1.93 0 0 0 0 3.36l12.18 6.86a1.64 1.64 0 0 0 1.63 0z"/>',
    'lock' => '<circle cx="12" cy="16" r="1"/><rect x="3" y="10" width="18" height="12" rx="2"/><path d="M7 10V7a5 5 0 0 1 10 0v3"/>',
    'info' => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
    'more' => '<circle cx="12" cy="12" r="1"/><circle cx="12" cy="5" r="1"/><circle cx="12" cy="19" r="1"/>',
    'list' => '<path d="M3 5h.01"/><path d="M3 12h.01"/><path d="M3 19h.01"/><path d="M8 5h13"/><path d="M8 12h13"/><path d="M8 19h13"/>',
    'grid' => '<rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/>',
    'gear' => '<path d="M9.671 4.136a2.34 2.34 0 0 1 4.659 0 2.34 2.34 0 0 0 3.319 1.915 2.34 2.34 0 0 1 2.33 4.033 2.34 2.34 0 0 0 0 3.831 2.34 2.34 0 0 1-2.33 4.033 2.34 2.34 0 0 0-3.319 1.915 2.34 2.34 0 0 1-4.659 0 2.34 2.34 0 0 0-3.32-1.915 2.34 2.34 0 0 1-2.33-4.033 2.34 2.34 0 0 0 0-3.831A2.34 2.34 0 0 1 6.35 6.051a2.34 2.34 0 0 0 3.319-1.915"/><circle cx="12" cy="12" r="3"/>',
    'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>',
    'moon' => '<path d="M20.985 12.486a9 9 0 1 1-9.473-9.472c.405-.022.617.46.402.803a6 6 0 0 0 8.268 8.268c.344-.215.825-.004.803.401"/>',
    'auto' => '<path d="M12 2v2"/><path d="M14.837 16.385a6 6 0 1 1-7.223-7.222c.624-.147.97.66.715 1.248a4 4 0 0 0 5.26 5.259c.589-.255 1.396.09 1.248.715"/><path d="M16 12a4 4 0 0 0-4-4"/><path d="m19 5-1.256 1.256"/><path d="M20 12h2"/>',
    'full' => '<path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M21 8V5a2 2 0 0 0-2-2h-3"/><path d="M3 16v3a2 2 0 0 0 2 2h3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/>',
    'logout' => '<path d="m16 17 5-5-5-5"/><path d="M21 12H9"/><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>',
    'keyboard' => '<path d="M10 8h.01"/><path d="M12 12h.01"/><path d="M14 8h.01"/><path d="M16 12h.01"/><path d="M18 8h.01"/><path d="M6 8h.01"/><path d="M7 16h10"/><path d="M8 12h.01"/><rect width="20" height="16" x="2" y="4" rx="2"/>',
    'api' => '<path d="M12 19h8"/><path d="m4 17 6-6-6-6"/>',
    'check' => '<path d="M20 6 9 17l-5-5"/>',
    'eye' => '<path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/>',
    'eye-off' => '<path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.8 10.8 0 0 1-1.444 2.49"/><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242"/><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143"/><path d="m2 2 20 20"/>',
    'reload' => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
    'home' => '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-6a2 2 0 0 1 2.582 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
    'drive' => '<path d="M10 16h.01"/><path d="M2.212 11.577a2 2 0 0 0-.212.896V18a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-5.527a2 2 0 0 0-.212-.896L18.55 5.11A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/><path d="M21.946 12.013H2.054"/><path d="M6 16h.01"/>',
    'zoom-in' => '<circle cx="11" cy="11" r="8"/><line x1="21" x2="16.65" y1="21" y2="16.65"/><line x1="11" x2="11" y1="8" y2="14"/><line x1="8" x2="14" y1="11" y2="11"/>',
    'zoom-out' => '<circle cx="11" cy="11" r="8"/><line x1="21" x2="16.65" y1="21" y2="16.65"/><line x1="8" x2="14" y1="11" y2="11"/>',
    'fit' => '<path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/>',
    'save' => '<path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"/><path d="M7 3v4a1 1 0 0 0 1 1h7"/>',
    'wrap' => '<path d="m16 16-3 3 3 3"/><path d="M3 12h14.5a1 1 0 0 1 0 7H13"/><path d="M3 19h6"/><path d="M3 5h18"/>',
    'play' => '<path d="M5 5a2 2 0 0 1 3.008-1.728l11.997 6.998a2 2 0 0 1 .003 3.458l-12 7A2 2 0 0 1 5 19z"/>',
    'pause' => '<rect x="14" y="3" width="5" height="18" rx="1"/><rect x="5" y="3" width="5" height="18" rx="1"/>',
    'open' => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
    'done' => '<circle cx="12" cy="12" r="10"/><path d="m16 9-5.5 5.5L8 12"/>',
    'alert' => '<circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/>',
    'key' => '<path d="M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z"/><circle cx="16.5" cy="7.5" r=".5" fill="currentColor"/>',
    'move' => '<path d="M2 13h8"/><path d="M2 9V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H20a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-1"/><path d="m7 16 3-3-3-3"/>',
    'name' => '<path d="M12 4v16"/><path d="M4 7V5a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v2"/><path d="M9 20h6"/>',
    'path' => '<path d="M9 5h8.5a1 1 0 0 1 0 7h-11a1 1 0 0 0 0 7H15"/><circle cx="18" cy="19" r="3"/><circle cx="6" cy="5" r="3"/>',
    'root' => '<path d="M22 2 2 22"/>',
    'file' => '<path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/>',
    'text' => '<path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
    'code' => '<path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M10 12.5 8 15l2 2.5"/><path d="m14 12.5 2 2.5-2 2.5"/>',
    'image' => '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>',
    'video' => '<rect width="18" height="18" x="3" y="3" rx="2"/><path d="M7 3v18"/><path d="M3 7.5h4"/><path d="M3 12h18"/><path d="M3 16.5h4"/><path d="M17 3v18"/><path d="M17 7.5h4"/><path d="M17 16.5h4"/>',
    'audio' => '<path d="M21 16V3a1 1 0 0 0-1.28-.96l-10 2.917a1 1 0 0 0-.72.96V19"/><circle cx="18" cy="16" r="3"/><circle cx="6" cy="19" r="3"/>',
    'sheet' => '<path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M8 13h2"/><path d="M14 13h2"/><path d="M8 17h2"/><path d="M14 17h2"/>',
    'slides' => '<path d="M2 3h20"/><path d="M21 3v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V3"/><path d="m7 21 5-5 5 5"/>',
    'sort' => '<path d="m21 16-4 4-4-4"/><path d="M17 20V4"/><path d="m3 8 4-4 4 4"/><path d="M7 4v16"/>',
    'select' => '<rect width="18" height="18" x="3" y="3" rx="2"/><path d="m16 9-5.5 5.5L8 12"/>',
    'globe-dir' => '<rect width="18" height="18" x="3" y="3" rx="2"/><path d="M3 9h18"/><path d="M9 21V9"/>',
    'replace' => '<path d="M14 4a1 1 0 0 1 1-1"/><path d="M15 10a1 1 0 0 1-1-1"/><path d="M21 4a1 1 0 0 0-1-1"/><path d="M21 9a1 1 0 0 1-1 1"/><path d="m3 7 3 3 3-3"/><path d="M6 10V5a2 2 0 0 1 2-2h2"/><rect x="3" y="14" width="7" height="7" rx="1"/>',
];

/** 言語メニューに出す国旗 */
const FLAGS = [
    'ja' => '<path fill="#fff" d="M0 0h30v20H0z"/><circle cx="15" cy="10" r="6" fill="#bc002d"/>',
    'en' => '<path fill="#fff" d="M0 0h30v20H0z"/><path stroke="#b22234" stroke-width="1.54" d="M0 .77h30M0 3.85h30M0 6.92h30M0 10h30M0 13.08h30M0 16.15h30M0 19.23h30"/>'
        . '<path fill="#3c3b6e" d="M0 0h13v10.77H0z"/><path stroke="#fff" stroke-width="1.1" stroke-linecap="round" stroke-dasharray="0 2.2" d="M1.5 1.6h11M2.6 3.5h9M1.5 5.4h11M2.6 7.3h9M1.5 9.2h11"/>',
    'zh' => '<path fill="#ee1c25" d="M0 0h30v20H0z"/><g fill="#ff0"><path id="star" d="m0-1 .588 1.809L-.951-.309H.951L-.588.809Z" transform="matrix(3 0 0 3 5 5)"/>'
        . '<path d="m0-1 .588 1.809L-.951-.309H.951L-.588.809Z" transform="rotate(23 -.6 27)"/><path d="m0-1 .588 1.809L-.951-.309H.951L-.588.809Z" transform="translate(12 4) rotate(45)"/>'
        . '<path d="m0-1 .588 1.809L-.951-.309H.951L-.588.809Z" transform="translate(12 7)"/><path d="m0-1 .588 1.809L-.951-.309H.951L-.588.809Z" transform="translate(10 9) rotate(20)"/></g>',
    'ko' => '<path fill="#fff" d="M0 0h30v20H0z"/><g transform="translate(15 10) scale(.4167)"><g stroke="#000" stroke-width="2"><g transform="rotate(-56.31)"><path d="M-6-25H6M-6-22H6M-6-19H6M-6 19H6M-6 22H6M-6 25H6"/><path stroke="#fff" stroke-width="1" d="M0 17v10"/></g>'
        . '<g transform="rotate(-123.69)"><path d="M-6-25H6M-6-22H6M-6-19H6M-6 19H6M-6 22H6M-6 25H6"/><path stroke="#fff" stroke-width="1" d="M0-23.5v3M0 17v3.5M0 23.5v3"/></g></g>'
        . '<g transform="rotate(-56.31)"><circle r="12" fill="#cd2e3a"/><path fill="#0047a0" d="M0-12A6 6 0 0 0 0 0 6 6 0 0 1 0 12 12 12 0 0 1 0-12Z"/></g></g>',
    'vi' => '<path fill="#da251d" d="M0 0h30v20H0z"/><path fill="#ff0" d="m0-1 .588 1.809L-.951-.309H.951L-.588.809Z" transform="matrix(6 0 0 6 15 10.6)"/>',
];

function icon(string $name): string
{
    return "<svg class=\"i\" aria-hidden=\"true\"><use href=\"#i-$name\"/></svg>";
}

function theme(): string
{
    $v = $_COOKIE[THEME_COOKIE] ?? '';
    return is_string($v) && isset(THEME_COLORS[$v]) ? $v : 'auto';
}

/** 画面全体を出力して終了する。$name は <title> にする翻訳キー */
function html(string $name, string $body, ?array $boot = null, int $status = 200): never
{
    $nonce = base64_encode(random_bytes(18));
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if (is_https()) {                                // http では無視され、コンソールに警告が出る
        header('Cross-Origin-Opener-Policy: same-origin');
    }
    // 公開URL (別ドメインのこともある) の画像・動画・PDF を表示するため、メディアだけは読み込み元を制限しない
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce' 'strict-dynamic'; style-src 'nonce-$nonce'; "
        . "img-src * data: blob:; media-src * blob:; frame-src * blob:; connect-src *; font-src data: blob: https://cdn.jsdelivr.net/npm/pdfjs-dist@6.5.438/; manifest-src 'self'; "
        . "worker-src 'self' blob:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    $color = static fn(string $scheme): string => '<meta name="theme-color" media="(prefers-color-scheme: ' . $scheme . ')" content="'
        . THEME_COLORS[theme() === 'auto' ? $scheme : theme()] . '">';
    $sprite = '';
    foreach ($boot === null ? array_intersect_key(ICONS, array_flip(['eye', 'auto', 'sun', 'moon', 'alert', 'down'])) : ICONS as $id => $svg) {
        $sprite .= "<symbol id=\"i-$id\" viewBox=\"0 0 24 24\">$svg</symbol>";
    }
    foreach (FLAGS as $id => $svg) {
        $sprite .= "<symbol id=\"f-$id\" viewBox=\"0 0 30 20\">$svg</symbol>";
    }
    $title = h(($name === 'app' ? '' : tr($name) . ' — ') . APP_NAME);
    $data = '';
    if ($boot !== null) {
        $json = json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $data = "\n<script type=\"application/json\" id=\"boot\">$json</script>\n<script nonce=\"$nonce\" src=\"" . asset_url('app.js', APP_JS) . '" defer></script>';
    }
    send_body('<!DOCTYPE html>
<html lang="' . LANGS[lang()][1] . '" data-theme="' . theme() . '">
<head>
<meta charset="utf-8">
<title>' . $title . '</title>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<meta name="description" content="' . h(tr('description')) . '">
' . $color('light') . $color('dark') . '
<link rel="icon" href="' . asset_url('icon.svg', LOGO) . '" type="image/svg+xml">
<link rel="apple-touch-icon" href="' . asset_url('icon-192.png', ICONS_PNG[192]) . '">
<link rel="manifest" href="' . asset_url('manifest', manifest()) . '">
<style nonce="' . $nonce . '">' . STYLE . '</style>' . $data . '
</head>
<body>
<svg class="sprite" aria-hidden="true"><defs>' . $sprite . '</defs></svg>
' . $body . '
<script nonce="' . $nonce . '">' . COMMON_JS . '</script>
</body>
</html>
');
    exit;
}

/** ログイン画面とアプリ画面の両方で使う処理 (言語メニュー・テーマ・PWA) */
const COMMON_JS = <<<'JAVASCRIPT'

function switchTheme() {
  const names = ['auto', 'light', 'dark'], root = document.documentElement;
  root.dataset.theme = names[(names.indexOf(root.dataset.theme) + 1) % 3];
  document.cookie = `homedrive_theme=${root.dataset.theme}; max-age=31536000; samesite=lax; path=${location.pathname.replace(/[^/]*$/, '')}`;
  document.querySelectorAll('meta[name="theme-color"]').forEach((m) => { m.content = getComputedStyle(root).backgroundColor; });
}
document.addEventListener('click', (e) => {
  const lang = document.querySelector('.lang[open]');
  if (lang && !lang.contains(e.target)) lang.open = false;
  if (e.target.closest('.theme')) switchTheme();
  const eye = e.target.closest('.reveal');
  if (eye) {
    const input = eye.previousElementSibling;
    input.type = input.type === 'password' ? 'text' : 'password';
    eye.setAttribute('aria-pressed', input.type === 'text');
  }
});
document.addEventListener('keydown', (e) => {
  const lang = document.querySelector('.lang[open]');
  if (e.key === 'Escape' && lang) { lang.open = false; lang.firstChild.focus(); e.stopPropagation(); }
}, true);
if (window.isSecureContext && navigator.serviceWorker) {
  addEventListener('load', () => navigator.serviceWorker.register(location.pathname + '?asset=sw.js', { scope: location.pathname }).catch(() => {}));
}

JAVASCRIPT;

function lang_menu(): string
{
    $path = is_string($_GET['path'] ?? null) ? '&path=' . rawurlencode($_GET['path']) : '';
    $flag = static fn(string $code): string => "<svg class=\"flag\" aria-hidden=\"true\"><use href=\"#f-$code\"/></svg>";
    $items = '';
    foreach (LANGS as $code => [$label, $tag]) {
        $items .= '<li><a href="' . h("?lang=$code$path") . "\" lang=\"$tag\" hreflang=\"$tag\" data-lang=\"$code\"" . ($code === lang() ? ' aria-current="true"' : '')
            . '>' . $flag($code) . "$label</a></li>";
    }
    $now = LANGS[lang()][0];
    return '<details class="lang"><summary aria-label="' . h(tr('language') . ": $now") . '" title="' . h(tr('language')) . '">' . $flag(lang()) . "<span>$now</span>" . icon('down')
        . "</summary><ul>$items</ul></details>";
}

function theme_button(): string
{
    return '<button type="button" class="ib theme" aria-label="' . h(tr('a_theme')) . '" title="' . h(tr('a_theme')) . '">' . icon('auto') . icon('sun') . icon('moon') . '</button>';
}

function page(): never
{
    if (is_string($_GET['asset'] ?? null)) {
        asset($_GET['asset']);
    }
    $app = self_path();
    if (str_contains(base($app), '.') && base($app) !== base($_SERVER['SCRIPT_NAME'] ?? '')) {
        fail(404, 'not_found', 'Not Found');         // すべての URL がここに届く設定のサーバーで、robots.txt などに画面を返さない
    }
    $path = is_string($_GET['path'] ?? null) ? $_GET['path'] : '';
    $back = $app . ($path === '' ? '' : '?path=' . rawurlencode($path));
    $lang = $_GET['lang'] ?? '';
    if (is_string($lang) && isset(LANGS[$lang])) {
        set_cookie(LANG_COOKIE, $lang, time() + 365 * 86400, false);
        header("Location: $back", true, 303);
        exit;
    }
    ensure_htaccess();
    $basic = basic_credentials();
    if (trim($_SERVER['PATH_INFO'] ?? '', '/') === 'basic') {
        // ブラウザーの Basic 認証でログインする入口。ブラウザーは認証情報をこの URL 以下にしか自動送信しないため、
        // 他のサイトから勝手に操作される (CSRF) 心配がない
        if ($basic === null || !attempt_login(...$basic)) {
            header('WWW-Authenticate: Basic realm="' . APP_NAME . '", charset="UTF-8"');
            html('login', login_form($path, $basic === null ? '' : 'bad_login'), null, 401);
        }
        start_login_session(false);
        header("Location: $back", true, 303);
        exit;
    }
    if (!has_session()) {
        if ($basic === null || !attempt_login(...$basic)) {
            html('login', login_form($path, is_string($_GET['failed'] ?? null) ? $_GET['failed'] : ''));
        }
        start_login_session(false);
    } else {
        extend_session();
    }
    $mark = data_dir() . '/cleaned';
    if ((int) @filemtime($mark) < time() - 86400 && @touch($mark)) {     // 1日に1回、画面を返し終えてから掃除する
        register_shutdown_function(static function (): void {
            finish_response();
            collect_garbage();
        });
    }
    app_page($path);
}

function login_form(string $path, string $failed): string
{
    $t = static fn(string $key): string => h(tr($key));
    $query = $path === '' ? '' : 'path=' . rawurlencode($path);
    $error = $failed === '' ? '' : '<p class="error" role="alert">' . icon('alert') . $t($failed === 'too_many' ? 'login_blocked' : 'e_bad_login') . '</p>';
    return '<main class="login">
<div class="corner">' . lang_menu() . theme_button() . '</div>
<form class="card" method="post" action="' . h(self_path() . "?api=login&$query") . '">
<span class="logo" aria-hidden="true">' . LOGO . '</span>
<h1>' . APP_NAME . '</h1>
<p>' . $t('login_lead') . '</p>
' . $error . '
<label class="field">' . $t('user') . '<input name="user" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></label>
<div class="field"><label for="pw">' . $t('password') . '</label><span class="secret"><input id="pw" type="password" name="password" autocomplete="current-password" required>'
        . '<button type="button" class="ib reveal" aria-label="' . $t('reveal') . '" aria-pressed="false">' . icon('eye') . '</button></span></div>
<label class="check"><input type="checkbox" name="remember" value="1" checked>' . $t('remember') . '</label>
<button class="btn">' . $t('login') . '</button>
<a class="small" href="' . h(($_SERVER['SCRIPT_NAME'] ?? self_path()) . "/basic/?$query") . '" rel="nofollow">' . $t('login_basic') . '</a>
</form>
</main>';
}

/** 画像を直接開いたときに、最初に表示するものの URL。画面側の showImage() と sourcesOf() に合わせてある */
function first_image(array $item): ?string
{
    if (!preg_match('~^image/(?:jpeg|png|gif|webp|avif)$~', $item['mime'] ?? '')) {
        return null;
    }
    $thumb = isset($item['thumb']) && $item['size'] > PREVIEW_MIN;
    if (!$thumb && settings()['direct'] && isset($item['url'])) {
        return (is_https() ? preg_replace('/^http:/', 'https:', $item['url']) : $item['url']) . '?v=' . $item['mtime'];
    }
    $query = ['api' => $thumb ? 'thumb' : 'raw', 'path' => $item['path']] + ($thumb ? ['size' => 'l'] : []) + ['v' => $item['mtime']];
    return self_path() . '?' . strtr(http_build_query($query), ['%2A' => '*']);      // URLSearchParams と同じ書式にする
}

function app_page(string $path): never
{
    $open = $error = null;
    while (true) {
        try {
            $abs = locate($path);
            if (is_file($abs)) {
                $open = item($abs);
                $abs = dirname($abs);
            }
            $list = list_dir($abs);
            break;
        } catch (ApiError $e) {                      // 開けないときは、開ける親ディレクトリまで戻って理由を表示する
            if ($path === '') {
                throw $e;
            }
            $error ??= ['code' => $e->id, 'message' => $e->getMessage()] + $e->extra;
            $open = null;
            $path = $e->id !== 'bad_path' && str_contains(trim($path, '/'), '/') ? dirname(trim($path, '/')) : '';
        }
    }
    $limits = array_filter([CHUNK_MAX, ini_bytes('upload_max_filesize'), ini_bytes('post_max_size') - 65536], static fn(int $n): bool => $n > 0);
    $boot = [
        'app' => APP_NAME, 'csrf' => $_SESSION['csrf'], 'user' => login_user(), 'lang' => LANGS[lang()][1], 'root' => map(full('')),
        'list' => $list, 'open' => $open, 'error' => $error, 'settings' => public_settings(), 'weak' => uses_default_password(), 'noStorage' => no_storage(), 'script' => script_name(),
        'chunk' => max(65536, min($limits)), 'editMax' => EDIT_MAX, 'previewMin' => PREVIEW_MIN, 'text' => strings(),
    ];
    if ($open !== null && ($image = first_image($open)) !== null) {      // スクリプトの実行を待たずに読み込みを始める
        header('Link: <' . strtr($image, ['<' => '%3C', '>' => '%3E']) . '>; rel=preload; as=image; fetchpriority=high');
    }
    $t = static fn(string $key): string => h(tr($key));
    $button = static fn(string $act, string $icon, string $class = 'ib'): string
        => "<button type=\"button\" class=\"$class\" data-act=\"$act\" aria-label=\"{$t("a_$act")}\" title=\"{$t("a_$act")}\">" . icon($icon) . '</button>';
    $place = static fn(string $path, string $icon, string $label): string
        => '<li><a href="' . h(self_path() . ($path === '' ? '' : '?path=' . str_replace('%2F', '/', rawurlencode($path)))) . '" data-path="' . h($path) . '">' . icon($icon) . '<span>' . h($label) . '</span></a></li>';
    $places = $place('', 'home', tr('home'));
    $sites = array_filter(@scandir(full('')) ?: [], static fn(string $d): bool => $d[0] !== '.' && @is_dir(full($d) . '/public_html'));
    foreach (array_slice($sites, 0, 100) as $d) {
        $places .= $place(map("$d/public_html"), 'globe', map($d));
    }
    $disk = '';
    $total = (float) try_call('disk_total_space', full(''));
    $free = try_call('disk_free_space', full(''));
    if ($total > 0 && $free !== false) {
        $used = $total - $free;
        $gb = static fn(float $n): string => number_format($n / (1 << 30), $n < 10 * (1 << 30) ? 1 : 0) . ' GB';
        $disk = '<div class="disk"><meter min="0" max="100" high="90" value="' . round($used / $total * 100) . '" aria-label="' . $t('disk') . '"></meter>'
            . h(strtr(tr('disk_used'), ['{used}' => $gb($used), '{total}' => $gb($total)])) . '</div>';
    }
    $notice = password_notice();
    $sort = static fn(string $key): string => "<div role=\"columnheader\" class=\"c-$key\" aria-sort=\"none\"><button type=\"button\" data-sort=\"$key\">{$t("c_$key")}" . icon('up') . '</button></div>';

    html('app', '<div class="app">
<header class="bar">
<button type="button" class="ib side-open" popovertarget="side" aria-label="' . $t('menu') . '">' . icon('menu') . '</button>
<a class="brand" href="' . h(self_path()) . '" data-path=""><span class="logo" aria-hidden="true">' . LOGO . '</span><span>' . APP_NAME . '</span></a>
<form id="search" class="search" role="search">' . icon('search') . '<input id="q" type="search" enterkeyhint="search" autocomplete="off" aria-label="' . $t('search') . '" placeholder="' . $t('search') . '"></form>
<div class="tools">' . lang_menu() . theme_button() . $button('api', 'api', 'ib pc') . $button('fullscreen', 'full', 'ib pc') . $button('menu', 'gear') . '</div>
</header>
<nav id="side" popover aria-label="' . $t('places') . '">
<button type="button" class="new" data-act="new">' . icon('plus') . $t('a_new') . '</button>
<ul>' . $places . '</ul>
' . $disk . '
</nav>
<main>
<div id="weak" class="notice"' . ($notice === '' ? ' hidden' : '') . '>' . icon('alert') . '<p>' . $t($notice ?: 'weak') . '</p><button type="button" class="btn text" data-act="password">' . $t($notice === 'volatile' ? 'a_info' : 'change') . '</button></div>
<div class="top">
<nav id="crumbs" aria-label="' . $t('location') . '"></nav>
<div class="tools">' . $button('sort', 'sort') . $button('view', 'grid') . $button('info', 'info', 'ib pc') . '</div>
<div id="selbar" role="toolbar" aria-label="' . $t('selection') . '" hidden>' . $button('clear', 'x') . '<span id="count" aria-live="polite"></span>'
        . $button('download', 'download') . $button('public_url', 'globe', 'ib pc') . $button('share_url', 'link') . $button('move_to', 'move', 'ib pc') . $button('remove', 'trash') . $button('more', 'more') . '</div>
</div>
<div id="scroll">
<div id="list" role="grid" aria-multiselectable="true" aria-label="' . $t('files') . '">
<div role="rowgroup" class="head"><div role="row">' . $sort('name') . $sort('mtime') . $sort('size') . $sort('mode') . '<div role="columnheader" class="c-act"><span class="sr">' . $t('a_more') . '</span></div></div></div>
<div role="rowgroup" id="rows"></div>
</div>
<div id="empty" hidden></div>
</div>
</main>
<button type="button" class="new fab" data-act="new" aria-label="' . $t('a_new') . '">' . icon('plus') . '</button>
</div>
<div id="busy" role="progressbar" aria-label="' . $t('loading') . '" hidden></div>
<section id="uploads" aria-label="' . $t('uploads') . '" hidden></section>
<div id="toasts" popover="manual" role="status"></div>
<noscript>' . $t('noscript') . '</noscript>', $boot);
}

/* ============================================================================
 * 15. CSS
 * ========================================================================= */

const STYLE = <<<'STYLESHEET'
*, ::before, ::after { box-sizing: border-box; }
:root {
  color-scheme: light dark;
  --bg: light-dark(#f2f5fb, #101316);
  --card: light-dark(#fff, #191c20);
  --raised: light-dark(#fff, #24282e);
  --text: light-dark(#1c1e21, #e6e8eb);
  --sub: light-dark(#52585f, #a8b0ba);
  --line: light-dark(#dce1e9, #353b43);
  --field: light-dark(#e6ebf4, #24282e);
  --edge: light-dark(#747b85, #868f9a);
  --main: light-dark(#0b57d0, #a8c7fa);
  --on-main: light-dark(#fff, #062e6f);
  --soft: light-dark(#d5e4fc, #1f3a5f);
  --on-soft: light-dark(#0a2f6b, #d6e5ff);
  --hover: light-dark(#1c1e2112, #ffffff17);
  --bad: light-dark(#b3261e, #ffb4ab);
  --on-bad: light-dark(#fff, #690005);
  --good: light-dark(#0f6b2f, #7ddc97);
  --warn: light-dark(#fff1cf, #3f3009);
  --on-warn: light-dark(#5a4100, #ffdf9a);
  --shadow: 0 1px 2px light-dark(#0003, #0008), 0 4px 16px light-dark(#0000001f, #0008);
  --mono: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace;
}
[data-theme="light"] { color-scheme: light; }
[data-theme="dark"] { color-scheme: dark; }
html { height: 100%; background: var(--bg); text-size-adjust: 100%; -webkit-text-size-adjust: 100%; }
body { margin: 0; min-height: 100%; background: var(--bg); color: var(--text); -webkit-tap-highlight-color: transparent;
  font: 14px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Hiragino Sans", "Noto Sans CJK JP", "Yu Gothic UI", Meiryo, sans-serif; }
button, input, select, textarea { font: inherit; color: inherit; margin: 0; }
button { background: none; border: 0; padding: 0; cursor: pointer; text-align: inherit; }
button:disabled { opacity: .45; cursor: default; }
h1, h2, h3, p, ul, ol, dl, dd { margin: 0; padding: 0; font-size: inherit; font-weight: inherit; list-style: none; }
a { color: var(--main); }
[hidden] { display: none !important; }
:focus-visible { outline: 2px solid var(--main); outline-offset: 2px; }
::selection { background: light-dark(#b3d1ff, #2d5a96); }
.sprite { position: absolute; width: 0; height: 0; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
.i { width: 20px; height: 20px; flex: none; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.flag { width: 24px; height: 16px; flex: none; border-radius: 3px; box-shadow: 0 0 0 1px var(--line); }
.logo { display: inline-flex; width: 32px; height: 32px; flex: none; }

/* ボタン */
.ib { display: inline-grid; place-items: center; width: 40px; height: 40px; flex: none; border-radius: 50%; color: var(--sub); }
.ib:hover, .ib[aria-expanded="true"] { background: var(--hover); color: var(--text); }
.btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 40px; padding: 6px 20px; border-radius: 20px;
  background: var(--main); color: var(--on-main); font-weight: 600; text-align: center; text-decoration: none; }
.btn:hover { filter: brightness(1.08); box-shadow: 0 1px 3px #0004; }
.btn.text { background: none; color: var(--main); padding: 6px 12px; }
.btn.text:hover { background: var(--hover); box-shadow: none; }
.btn.tonal { background: var(--soft); color: var(--on-soft); }
.btn.bad { background: var(--bad); color: var(--on-bad); }
.theme .i { display: none; }
[data-theme="auto"] .theme .i:nth-child(1), [data-theme="light"] .theme .i:nth-child(2), [data-theme="dark"] .theme .i:nth-child(3) { display: block; }

/* 入力欄 */
.field { display: grid; gap: 6px; color: var(--sub); font-size: 13px; }
.field input, .field select { width: 100%; min-height: 44px; padding: 8px 12px; border: 1px solid var(--edge); border-radius: 10px; background: var(--card); color: var(--text); font-size: 16px; }
.field input:focus-visible, .field select:focus-visible { outline-offset: -1px; }
.secret { position: relative; display: block; }
.secret input { padding-right: 48px; }
.secret .ib { position: absolute; right: 2px; top: 2px; }
.reveal[aria-pressed="true"] { color: var(--main); }
.check { display: flex; align-items: flex-start; gap: 10px; padding: 6px 0; cursor: pointer; }
input[type="checkbox"], input[type="radio"] { width: 20px; height: 20px; flex: none; accent-color: var(--main); cursor: pointer; }
.error { display: flex; gap: 8px; color: var(--bad); overflow-wrap: anywhere; }
.small { font-size: 13px; color: var(--sub); }

/* 言語メニュー */
.lang { position: relative; }
.lang summary { display: flex; align-items: center; justify-content: center; gap: 8px; min-width: 40px; height: 40px; border-radius: 20px; color: var(--sub); list-style: none; cursor: pointer; }
.lang summary:hover, .lang[open] summary { background: var(--hover); color: var(--text); }
.lang summary .i { width: 16px; height: 16px; }
.login .lang summary { padding: 0 10px; }
.lang summary::-webkit-details-marker { display: none; }
.lang ul { position: absolute; right: 0; top: calc(100% + 4px); z-index: 20; min-width: 176px; padding: 6px; border-radius: 14px; background: var(--raised); box-shadow: var(--shadow); }
.lang li a { display: flex; align-items: center; gap: 12px; min-height: 44px; padding: 4px 12px; border-radius: 10px; color: var(--text); text-decoration: none; white-space: nowrap; }
.lang li a:hover { background: var(--hover); }
.lang li a[aria-current] { background: var(--soft); color: var(--on-soft); font-weight: 600; }

/* ログイン画面 */
.login { display: grid; place-items: center; min-height: 100vh; min-height: 100dvh; padding: 72px 16px 24px; }
.login .card { display: grid; gap: 16px; justify-items: stretch; width: min(400px, 100%); padding: 32px 28px; border-radius: 24px; background: var(--card); box-shadow: var(--shadow); text-align: center; }
.login .logo { width: 64px; height: 64px; justify-self: center; }
.login h1 { font-size: 24px; font-weight: 700; line-height: 1.3; }
.login p { color: var(--sub); }
.login .error { color: var(--bad); text-align: left; }
.login .field, .login .check { text-align: left; }
.corner { position: absolute; top: 12px; right: 12px; display: flex; gap: 4px; z-index: 1; }

/* アプリの骨組み */
.app { display: grid; grid: "bar bar" auto "side main" minmax(0, 1fr) / 248px minmax(0, 1fr); height: 100vh; height: 100dvh;
  padding: env(safe-area-inset-top) env(safe-area-inset-right) 0 env(safe-area-inset-left); overflow: hidden; }
.bar { grid-area: bar; display: flex; align-items: center; gap: 8px; min-height: 64px; padding: 8px 16px; }
.brand { display: flex; align-items: center; gap: 10px; width: 232px; flex: none; color: var(--text); font-size: 20px; font-weight: 600; text-decoration: none; }
.search { display: flex; align-items: center; gap: 10px; flex: 1 1 auto; min-width: 0; max-width: 720px; height: 46px; padding: 0 6px 0 16px; border-radius: 23px; background: var(--field); color: var(--sub); }
.search:focus-within { background: var(--card); box-shadow: var(--shadow); }
.search input { flex: 1; min-width: 0; height: 100%; border: 0; background: none; outline: 0; color: var(--text); font-size: 16px; text-overflow: ellipsis; }
.search input::placeholder { color: var(--sub); opacity: 1; }
.bar .tools { display: flex; margin-left: auto; }
.side-open { display: none; }
#side { grid-area: side; position: static; display: flex; flex-direction: column; gap: 12px; width: auto; height: auto; margin: 0; padding: 4px 12px 16px; border: 0; background: none; color: inherit; overflow: auto; }
.new { display: inline-flex; align-items: center; gap: 12px; align-self: flex-start; min-height: 56px; padding: 0 24px 0 18px; border-radius: 16px; background: var(--raised); box-shadow: var(--shadow); font-weight: 600; }
.new:hover { background: light-dark(#edf3fe, #2f353d); }
#side ul { flex: 1; }
#side li a { display: flex; align-items: center; gap: 12px; min-height: 40px; padding: 4px 14px; border-radius: 20px; color: var(--text); text-decoration: none; }
#side li a span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#side li a:hover { background: var(--hover); }
#side li a[aria-current] { background: var(--soft); color: var(--on-soft); font-weight: 600; }
.disk { display: grid; gap: 4px; padding: 0 14px; color: var(--sub); font-size: 12px; }
.disk meter { width: 100%; height: 8px; }
.fab { display: none; position: fixed; right: calc(16px + env(safe-area-inset-right)); bottom: calc(16px + env(safe-area-inset-bottom)); z-index: 5; padding: 0 18px; }
main { min-width: 0; }
.app main { grid-area: main; position: relative; display: flex; flex-direction: column; margin-right: 16px; border-radius: 20px 20px 0 0; background: var(--card); overflow: hidden; }
.notice { display: flex; align-items: center; gap: 10px; padding: 6px 8px 6px 16px; background: var(--warn); color: var(--on-warn); }
.notice p { flex: 1; }
.notice .btn.text { color: inherit; text-decoration: underline; }
.top { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; min-height: 56px; padding: 0 12px 0 16px; }
.top > * { grid-row: 1; }
.top .tools { display: flex; grid-column: 2; }
#crumbs { grid-column: 1; overflow-x: auto; scrollbar-width: none; }
#crumbs ol { display: flex; align-items: center; width: max-content; }
#crumbs li { display: flex; align-items: center; color: var(--sub); }
#crumbs li .i { width: 16px; height: 16px; }
#crumbs a, #crumbs h1 { display: block; max-width: 280px; padding: 6px 10px; border-radius: 16px; color: var(--sub); font-size: 18px; line-height: 1.4; text-decoration: none; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#crumbs a:hover { background: var(--hover); color: var(--text); }
#crumbs h1 { color: var(--text); font-weight: 600; }
#selbar { grid-column: 2; display: flex; align-items: center; min-width: 0; height: 44px; padding: 0 4px; border-radius: 22px; background: var(--soft); color: var(--on-soft); }
#selbar .ib { color: inherit; }
#count { flex: 1; min-width: 0; padding: 0 6px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

/* 一覧 */
#scroll { flex: 1; min-height: 0; overflow: auto; overscroll-behavior: contain; padding: 0 16px calc(24px + env(safe-area-inset-bottom)); }
#list { --cols: minmax(0, 1fr) 180px 92px 72px 44px; min-width: 0; }
.head { position: sticky; top: 0; z-index: 2; background: var(--card); border-bottom: 1px solid var(--line); }
.head [role="row"], .item { display: grid; grid-template-columns: var(--cols); align-items: center; }
.head button { display: inline-flex; align-items: center; gap: 4px; min-height: 40px; color: var(--sub); font-size: 13px; font-weight: 600; }
.head button .i { width: 16px; height: 16px; opacity: 0; }
.head button:hover .i { opacity: .5; }
.head [aria-sort="ascending"] .i, .head [aria-sort="descending"] .i { opacity: 1; }
.head [aria-sort="descending"] .i { transform: scaleY(-1); }
.head .c-name { padding-left: 80px; }
.item { position: relative; min-height: 48px; border-bottom: 1px solid var(--line); cursor: default; user-select: none; -webkit-user-select: none; -webkit-touch-callout: none; contain-intrinsic-size: auto 49px; content-visibility: auto; }
.item:hover { background: var(--hover); }
.item[aria-selected="true"] { background: var(--soft); color: var(--on-soft); }
.item:focus-visible { outline-offset: -2px; border-radius: 6px; }
.item.drop, a.drop { outline: 2px dashed var(--main); outline-offset: -2px; background: var(--soft); }
.item.cut { opacity: .5; }
.item > * { min-width: 0; }
.c-mtime, .c-size, .c-mode { color: var(--sub); font-size: 13px; font-variant-numeric: tabular-nums; white-space: nowrap; }
.item[aria-selected="true"] :is(.c-mtime, .c-size, .c-mode, .note, .ib) { color: inherit; }
.item .c-name { display: flex; align-items: center; gap: 14px; padding: 4px 12px 4px 0; }
.tick { display: grid; place-items: center; width: 34px; height: 40px; flex: none; margin-right: -14px; cursor: pointer; }
.tick .i { width: 18px; height: 18px; padding: 1px; border: 2px solid var(--edge); border-radius: 5px; stroke-width: 4; color: transparent; opacity: 0; }
.item:hover .tick .i, .item:focus-visible .tick .i, .picking .tick .i { opacity: 1; }
.item[aria-selected="true"] .tick .i { border-color: var(--main); background: var(--main); color: var(--on-main); opacity: 1; }
.pic { position: relative; display: grid; place-items: center; width: 32px; height: 32px; flex: none; border-radius: 6px; overflow: hidden; color: var(--kind, var(--sub)); }
.pic .i { width: 24px; height: 24px; fill: currentColor; fill-opacity: .14; stroke-width: 1.7; }
.pic img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; background: var(--card); }
.pic img:not(.on) { visibility: hidden; }
.k-dir { --kind: light-dark(#3f6db5, #9dbdf2); }
.k-dir .pic .i { fill-opacity: .35; }
.k-image { --kind: light-dark(#b3372b, #ff9d91); }
.k-video { --kind: light-dark(#7a3fb8, #d0a8ff); }
.k-audio { --kind: light-dark(#a35200, #ffb77c); }
.k-pdf { --kind: light-dark(#c22116, #ff8f84); }
.k-code { --kind: light-dark(#00696f, #7cd6dc); }
.k-text, .k-doc { --kind: light-dark(#2864c4, #9cc0ff); }
.k-sheet { --kind: light-dark(#0f7037, #83d99e); }
.k-slides { --kind: light-dark(#8a5a00, #f5c56b); }
.k-archive { --kind: light-dark(#6f5a4a, #d6bfae); }
.label { min-width: 0; }
.label b { display: block; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.label b .i { width: 13px; height: 13px; margin-left: 6px; vertical-align: -2px; color: var(--sub); }
.note { display: none; color: var(--sub); font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.found .note.where { display: block; }
#list[data-view="grid"] .head { display: none; }
#list[data-view="grid"] #rows { display: grid; grid-template-columns: repeat(auto-fill, minmax(176px, 1fr)); gap: 12px; padding: 4px 0; }
#list[data-view="grid"] .item { display: block; min-height: 0; border: 1px solid var(--line); border-radius: 14px; overflow: hidden; contain-intrinsic-size: auto 190px; }
#list[data-view="grid"] .c-name { display: grid; gap: 0; padding: 0; }
#list[data-view="grid"] .pic { width: 100%; height: 132px; border-radius: 0; background: light-dark(#f4f6fa, #14171a); }
#list[data-view="grid"] .pic .i { width: 52px; height: 52px; stroke-width: 1.3; }
#list[data-view="grid"] .label { padding: 9px 40px 9px 12px; }
#list[data-view="grid"] .tick { position: absolute; left: 2px; top: 2px; z-index: 1; margin: 0; }
#list[data-view="grid"] .tick .i { background: var(--card); }
#list[data-view="grid"] .item[aria-selected="true"] { border-color: var(--main); }
#list[data-view="grid"] .item[aria-selected="true"] .tick .i { background: var(--main); }
#list[data-view="grid"] :is(.c-mtime, .c-size, .c-mode) { display: none; }
#list[data-view="grid"] .c-act { position: absolute; right: 0; bottom: 0; }
#empty { display: grid; justify-items: center; gap: 12px; padding: 12vh 16px; color: var(--sub); text-align: center; }
#empty > .i { width: 72px; height: 72px; stroke-width: 1; }
#empty p { font-size: 16px; }
.dropping { outline: 3px dashed var(--main); outline-offset: -8px; }
#busy { position: fixed; inset: 0 0 auto; z-index: 30; height: 3px; background: linear-gradient(90deg, transparent, var(--main), transparent) 0 0 / 40% 100% no-repeat; animation: slide 1s linear infinite; }
@keyframes slide { from { background-position: -80% 0; } to { background-position: 180% 0; } }

/* メニュー */
.menu { position: fixed; inset: auto; margin: 0; padding: 6px; border: 0; border-radius: 14px; min-width: 230px; max-width: min(360px, calc(100vw - 16px)); max-height: calc(100dvh - 16px); overflow: auto; overscroll-behavior: contain; background: var(--raised); color: var(--text); box-shadow: var(--shadow); }
.menu:focus { outline: 0; }
.menu p { padding: 8px 12px 6px; color: var(--sub); font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.menu hr { height: 1px; margin: 6px 0; border: 0; background: var(--line); }
.menu button { display: flex; align-items: center; gap: 12px; width: 100%; min-height: 36px; padding: 4px 12px; border-radius: 9px; }
.menu button:hover, .menu button:focus { background: var(--hover); outline: 0; }
.menu button:focus-visible { outline: 2px solid var(--main); outline-offset: -2px; }
.menu button .i { color: var(--sub); }
.menu button span { flex: 1; }
.menu .bad, .menu .bad .i { color: var(--bad); }
.menu [aria-checked="true"] { color: var(--main); font-weight: 600; }
kbd { color: var(--sub); font: 12px/1.6 var(--mono); }

/* ダイアログ */
dialog { width: min(460px, calc(100vw - 32px)); max-height: calc(100dvh - 32px); padding: 0; border: 0; border-radius: 24px; background: var(--raised); color: var(--text); box-shadow: var(--shadow); overflow: hidden; }
dialog.wide { width: min(860px, calc(100vw - 32px)); }
dialog::backdrop, .menu::backdrop, #side::backdrop { background: #0000; }
dialog::backdrop { background: #0007; }
dialog > form { display: flex; flex-direction: column; max-height: inherit; }
dialog h2 { padding: 22px 24px 10px; font-size: 20px; font-weight: 600; line-height: 1.4; overflow-wrap: anywhere; }
dialog h3 { margin-top: 6px; font-size: 14px; font-weight: 700; }
.body { display: grid; grid-auto-rows: max-content; gap: 14px; padding: 4px 24px 8px; overflow: auto; overscroll-behavior: contain; }
.body p { overflow-wrap: anywhere; }
.body:focus-visible { outline: 0; }
dialog .error { padding: 4px 24px; }
.foot { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; padding: 12px 20px 18px; }
.choices { display: grid; gap: 8px; }
.choices .btn { width: 100%; }
.props { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 10px 16px; }
.props dt { color: var(--sub); }
.props dd { display: flex; align-items: flex-start; gap: 6px; overflow-wrap: anywhere; }
.props dd span { flex: 1; min-width: 0; }
.props .ib { width: 28px; height: 28px; margin: -3px 0; }
.props .ib .i { width: 16px; height: 16px; }
.perm { width: 100%; border-collapse: collapse; text-align: center; }
.perm th { padding: 8px 4px; color: var(--sub); font-size: 13px; font-weight: 600; }
.perm th[scope="row"] { text-align: left; }
.perm label { display: grid; place-items: center; min-height: 40px; cursor: pointer; }
.box { display: grid; gap: 2px; padding: 12px 14px; border: 1px solid var(--line); border-radius: 14px; }
.box p { color: var(--sub); font-size: 13px; }
.browse { height: min(340px, 46dvh); overflow: auto; border: 1px solid var(--line); border-radius: 14px; }
.browse button { display: flex; align-items: center; gap: 12px; width: 100%; min-height: 44px; padding: 4px 14px; border-bottom: 1px solid var(--line); overflow-wrap: anywhere; }
.browse button:hover { background: var(--hover); }
.browse button:focus-visible { outline-offset: -2px; }
.browse p { padding: 24px 16px; color: var(--sub); text-align: center; }
.keys { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 0 32px; }
.keys div { display: flex; justify-content: space-between; gap: 12px; padding: 7px 0; border-bottom: 1px solid var(--line); }
.keys kbd { flex: none; padding: 1px 8px; border-radius: 6px; background: var(--field); color: var(--text); }
.tabs { position: sticky; top: -4px; z-index: 1; display: flex; gap: 4px; overflow-x: auto; scrollbar-width: none; padding: 6px 3px; margin: -8px -3px; background: var(--raised); }
.tabs button { min-height: 40px; padding: 4px 16px; border-radius: 20px; color: var(--sub); font-weight: 600; white-space: nowrap; }
.tabs button:hover { background: var(--hover); }
.tabs [aria-selected="true"] { background: var(--soft); color: var(--on-soft); }
#samples { display: grid; gap: 14px; min-width: 0; }
.sample { min-width: 0; border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
.sample header { display: flex; align-items: center; gap: 8px; padding: 2px 4px 2px 14px; background: var(--field); font-weight: 600; }
.sample header span { flex: 1; }
.sample pre { margin: 0; padding: 12px 14px; overflow: auto; font: 12.5px/1.6 var(--mono); tab-size: 2; }

/* 通知とアップロード状況 */
#toasts { position: fixed; inset: auto auto calc(20px + env(safe-area-inset-bottom)) 50%; translate: -50% 0; width: min(520px, calc(100vw - 32px)); margin: 0; padding: 0; border: 0; background: none; overflow: visible; }
#toasts:popover-open { display: grid; gap: 8px; }
.toast { display: flex; align-items: center; gap: 12px; min-height: 48px; padding: 6px 8px 6px 18px; border-radius: 14px; background: light-dark(#2b2f35, #e6e8eb); color: light-dark(#fff, #1c1e21); box-shadow: var(--shadow); }
.toast p { flex: 1; min-width: 0; padding: 4px 0; overflow-wrap: anywhere; }
.toast .btn { flex: none; background: none; color: light-dark(#a8c7fa, #0b57d0); padding: 4px 12px; }
.toast .ib { color: inherit; }
.toast.bad { background: light-dark(#8c1d18, #f9dedc); color: light-dark(#fff, #410e0b); }
.toast progress { width: 96px; }
progress { height: 6px; border: 0; border-radius: 3px; background: var(--line); color: var(--main); accent-color: var(--main); overflow: hidden; }
progress::-webkit-progress-bar { background: var(--line); }
progress::-webkit-progress-value { background: var(--main); }
progress::-moz-progress-bar { background: var(--main); }
#uploads { position: fixed; right: 24px; bottom: calc(16px + env(safe-area-inset-bottom)); z-index: 6; display: flex; flex-direction: column; width: min(400px, calc(100vw - 32px)); max-height: min(420px, 60dvh); border-radius: 16px; background: var(--raised); box-shadow: var(--shadow); overflow: hidden; }
#uploads header { display: flex; align-items: center; padding: 6px 6px 6px 16px; background: var(--field); }
#uploads header h2 { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#uploads > progress { width: 100%; height: 3px; border-radius: 0; flex: none; }
#uploads ul { overflow: auto; overscroll-behavior: contain; }
#uploads li { display: flex; align-items: center; gap: 12px; padding: 6px 6px 6px 16px; border-bottom: 1px solid var(--line); }
#uploads .label { flex: 1; }
#uploads .note { display: block; }
#uploads li progress { display: block; width: 100%; margin: 4px 0 2px; }
#uploads li.bad .note { color: var(--bad); white-space: normal; }
#uploads li.done .pic::after { content: ""; position: absolute; inset: 0; border: 2px solid var(--good); border-radius: 6px; }
#uploads.min ul { display: none; }
#uploads.min .fold { rotate: 180deg; }

/* 全画面 (ビューアー・エディター) */
dialog.full { width: 100vw; max-width: none; height: 100vh; height: 100dvh; max-height: none; border-radius: 0; }
dialog.full[open] { display: flex; flex-direction: column; }
.full > header { display: flex; align-items: center; gap: 2px; min-height: 56px; padding: env(safe-area-inset-top) calc(8px + env(safe-area-inset-right)) 0 calc(8px + env(safe-area-inset-left)); }
.full > header h2 { outline: 0; flex: 1; min-width: 0; padding: 0 8px; font-size: 16px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.viewer { color-scheme: dark; background: #0c0e10; }
.stage { position: relative; flex: 1; min-height: 0; display: grid; grid-template: minmax(0, 1fr) / minmax(0, 1fr); place-items: center; overflow: hidden; }
.stage.pan { touch-action: none; cursor: zoom-in; }
.stage.pan.big { cursor: grab; }
.stage.pan.big:active { cursor: grabbing; }
.stage > img { max-width: 100%; max-height: 100%; user-select: none; -webkit-user-drag: none; }   /* will-change は付けない。Safari などで、拡大した画像がぼやけたり、メモリーが足りなくなったりする */
.stage > img.placed { position: absolute; top: 0; left: 0; max-width: none; max-height: none; }
.stage > img.alpha { background: repeating-conic-gradient(#fff 0 25%, #e3e5e8 0 50%) 0 0 / 20px 20px; }
.stage > video { width: 100%; height: 100%; }
.stage > iframe { width: 100%; height: 100%; border: 0; background: #fff; color-scheme: light; }
.stage > .pages { width: 100%; height: 100%; overflow: auto; text-align: center; }
.pages canvas { display: block; margin: 0 auto 10px; background: #fff; }
.plain { display: grid; justify-items: center; gap: 16px; width: min(520px, 100%); max-height: 100%; overflow: auto; padding: 24px 72px; text-align: center; overflow-wrap: anywhere; }
.plain .pic { width: 120px; height: 120px; }
.plain .pic .i { width: 100%; height: 100%; stroke-width: 1; }
.plain audio { width: min(440px, 80vw); }
.nav { position: absolute; top: 50%; translate: 0 -50%; z-index: 2; width: 48px; height: 48px; background: #0009; color: #fff; }
.nav:hover { background: #000c; color: #fff; }
.nav.prev { left: 12px; }
.nav.next { right: 12px; }
.zoom { position: absolute; left: 50%; bottom: calc(16px + env(safe-area-inset-bottom)); translate: -50% 0; z-index: 2; display: flex; align-items: center; border-radius: 22px; padding: 2px; background: #000b; }
.zoom .ib { color: #fff; }
.zoom output { min-width: 78px; text-align: center; font-variant-numeric: tabular-nums; }
.editor { background: var(--card); --size: 13px; --lh: 20px; }
.code { position: relative; flex: 1; min-height: 0; display: flex; overflow: hidden; border-block: 1px solid var(--line); font: var(--size) / var(--lh) var(--mono); tab-size: 4; font-variant-ligatures: none; }
.code .nums { position: relative; flex: none; padding-right: 10px; overflow: hidden; background: light-dark(#f5f7fa, #15181b); color: var(--sub); text-align: right; user-select: none; }
.code .nums div { position: absolute; right: 10px; }
.code .nums .now { color: var(--text); font-weight: 700; }
.code .pane { position: relative; flex: 1; min-width: 0; overflow: hidden; }
.code pre, .code textarea { margin: 0; padding: 0 12px; border: 0; font: inherit; tab-size: inherit; letter-spacing: 0; white-space: pre; overflow-wrap: normal; }
.code pre { position: absolute; left: 0; top: 0; min-width: 100%; pointer-events: none; }
.code pre div { min-height: var(--lh); }
.code textarea { position: absolute; inset: 0; width: 100%; height: 100%; padding: 8px 12px; resize: none; outline: 0; background: none; color: transparent; caret-color: var(--text); overflow: auto; overscroll-behavior: contain; }
.code textarea::selection { background: light-dark(#a9ccff80, #3d74c480); color: transparent; }
.code.bare textarea { color: var(--text); }
.code.wrap :is(pre, textarea) { white-space: pre-wrap; overflow-wrap: anywhere; }
.code.wrap pre { width: 100%; min-width: 0; }
.t-c { color: light-dark(#5b6b5f, #8fa596); }
.t-s { color: light-dark(#0b6b2d, #a5d6a0); }
.t-k { color: light-dark(#8b1fa9, #dda0f5); }
.t-n { color: light-dark(#a44300, #ffb780); }
.t-f { color: light-dark(#0550ae, #8ec1ff); }
.t-v { color: light-dark(#8a3b12, #f2b59b); }
.t-t { color: light-dark(#0b57d0, #8ab8ff); }
.t-a { color: light-dark(#7a4d00, #e8c47c); }
.t-m { color: light-dark(#a3195b, #ff9fc4); }
.t-p { color: light-dark(#00646b, #84d6dd); }
::highlight(find) { background: light-dark(#ffe28a, #7a5c00); }
::highlight(found) { background: light-dark(#ff9f43, #c26a00); color: light-dark(#000, #fff); }
.find { display: grid; grid-template-columns: minmax(0, 760px); gap: 6px; padding: 6px 12px; background: var(--field); }
.find > div { display: flex; align-items: center; gap: 4px; }
.find .ib { width: 36px; height: 36px; font-weight: 600; }
.find .ib[aria-pressed="true"] { background: var(--soft); color: var(--on-soft); }
.find input { flex: 1; min-width: 0; height: 36px; padding: 4px 10px; border: 1px solid var(--edge); border-radius: 8px; background: var(--card); font-size: 16px; }
.find .btn { min-height: 36px; padding: 4px 10px; }
.find output { flex: none; min-width: 48px; color: var(--sub); text-align: center; }
.status { display: flex; align-items: center; gap: 4px 16px; min-height: 32px; padding: 0 calc(16px + env(safe-area-inset-right)) env(safe-area-inset-bottom) calc(16px + env(safe-area-inset-left)); color: var(--sub); font-size: 12px; white-space: nowrap; overflow-x: auto; scrollbar-width: none; }
.status button { min-height: 28px; color: var(--main); font-weight: 600; }

@media (min-width: 900px) {
  .lang summary { padding: 0 10px; }
}

/* タブレット: サイドバーは引き出し式 */
@media (max-width: 899px) {
  .app { grid-template-columns: 0 minmax(0, 1fr); }
  .app main { margin: 0 8px; }
  .side-open { display: inline-grid; }
  .bar .lang summary :is(span, .i) { display: none; }
  .brand { width: auto; }
  #side { position: fixed; inset: 0 auto 0 0; display: none; width: min(300px, 84vw); height: 100dvh; max-height: none; padding: calc(16px + env(safe-area-inset-top)) 12px calc(16px + env(safe-area-inset-bottom)) calc(12px + env(safe-area-inset-left)); background: var(--raised); box-shadow: var(--shadow); }
  #side:popover-open { display: flex; }
  #side::backdrop { background: #0006; }
  #list { --cols: minmax(0, 1fr) 160px 84px 44px; }
  .c-mode { display: none; }
  .fab { display: inline-flex; }
  #scroll { padding-bottom: calc(96px + env(safe-area-inset-bottom)); }
}

/* スマートフォン */
@media (max-width: 599px) {
  .bar { gap: 4px; padding: 6px; }
  .brand, .bar .theme, .pc { display: none; }
  .search { height: 44px; padding-left: 12px; }
  .app main { margin: 0; border-radius: 16px 16px 0 0; }
  .top { padding: 0 4px 0 8px; }
  #crumbs a, #crumbs h1 { font-size: 16px; max-width: 220px; padding: 6px; }
  #selbar { grid-column: 1 / -1; }
  .picking #crumbs { display: none; }
  #scroll { padding-inline: 8px; }
  #list { --cols: minmax(0, 1fr) 44px; }
  .head, .c-mtime, .c-size { display: none; }
  .item { min-height: 60px; contain-intrinsic-size: auto 61px; }
  .item .c-name { padding: 6px 4px 6px 6px; }
  .note { display: block; }
  .tick { display: none; }
  .picking .tick { display: grid; }
  .pic { width: 40px; height: 40px; }
  .pic .i { width: 28px; height: 28px; }
  #list[data-view="grid"] #rows { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 8px; }
  #list[data-view="grid"] .pic { height: 112px; }
  .menu { left: 8px !important; right: 8px; top: auto !important; bottom: calc(8px + env(safe-area-inset-bottom)); width: auto; max-width: none; max-height: 76dvh; border-radius: 20px; }
  .menu::backdrop { background: #0006; }
  .menu button { min-height: 46px; }
  .menu kbd { display: none; }
  #uploads { right: 8px; bottom: calc(8px + env(safe-area-inset-bottom)); width: calc(100vw - 16px); }
  .nav { width: 40px; height: 40px; }
  .nav.prev { left: 4px; }
  .nav.next { right: 4px; }
  .plain { padding: 24px 52px; }
  dialog h2 { padding: 18px 18px 8px; }
  .body { padding-inline: 18px; }
  dialog .error { padding-inline: 18px; }
  .props { grid-template-columns: minmax(0, 1fr); gap: 2px; }
  .props dd { margin-bottom: 8px; }
}
@media (max-height: 640px) {
  .login { padding-top: 60px; }
  .login .card { gap: 10px; padding-block: 18px; }
  .login .logo { width: 48px; height: 48px; }
}
@media (pointer: coarse) {
  .editor { --size: 16px; --lh: 24px; }
  .props .ib { width: 40px; height: 40px; margin: -8px 0; }
}
@media (hover: none) {
  :root { --hover: transparent; }
}
@media (prefers-reduced-motion: no-preference) {
  dialog:not(.full), .menu, .toast { animation: pop .14s ease-out; }
  .ib, .btn, #side a { transition: background-color .12s; }
}
@keyframes pop { from { opacity: 0; scale: .97; } }
STYLESHEET;

/* ============================================================================
 * 16. JavaScript
 * ========================================================================= */

const APP_JS = <<<'JAVASCRIPT'
(() => {
'use strict';

/* ---- 共通 ---- */

const boot = JSON.parse(document.getElementById('boot').textContent);
const BASE = location.origin + location.pathname;          // クエリを含まない、このアプリの URL
const MAC = /Mac|iPhone|iPad/.test(navigator.userAgent);
const $ = (selector, from = document) => from.querySelector(selector);
const t = (key, vars = {}) => (boot.text[key] ?? key).replace(/\{(\w+)\}/g, (_, k) => vars[k] ?? '');
const sleep = (ms) => new Promise((done) => { setTimeout(done, ms); });

/** 要素を作る。on… はイベント、子の文字列は必ずテキストになる (HTML として解釈されない) */
function el(tag, attrs = {}, ...children) {
  const e = document.createElement(tag);
  for (const [key, value] of Object.entries(attrs)) {
    if (value === undefined || value === null || value === false) continue;
    if (key.startsWith('on')) e.addEventListener(key.slice(2), value);
    else e.setAttribute(key, value === true ? '' : value);
  }
  e.append(...children.flat(9).filter((c) => c !== undefined && c !== null && c !== false && c !== ''));
  return e;
}

const iconCache = {};
function icon(name) {
  if (!iconCache[name]) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    svg.setAttribute('class', 'i');
    svg.setAttribute('aria-hidden', 'true');
    use.setAttribute('href', '#i-' + name);
    svg.append(use);
    iconCache[name] = svg;
  }
  return iconCache[name].cloneNode(true);
}

const iconButton = (name, label, onclick, attrs = {}) => el('button', { type: 'button', class: 'ib', 'aria-label': label, title: label, onclick, ...attrs }, icon(name));

/** ブラウザーに覚えさせる表示の好み */
const pref = {
  memory: {},                                                // localStorage を使えない設定でも、開いている間は覚えておく
  get(key, initial) {
    try { return JSON.parse(localStorage.getItem('homedrive.' + key)) ?? initial; } catch { return this.memory[key] ?? initial; }
  },
  set(key, value) {
    this.memory[key] = value;
    try { localStorage.setItem('homedrive.' + key, JSON.stringify(value)); } catch { /* 保存できなくても困らない */ }
  },
};

const numberFormat = new Intl.NumberFormat(boot.lang, { maximumFractionDigits: 1 });
const dateFormat = new Intl.DateTimeFormat(boot.lang, { dateStyle: 'medium', timeStyle: 'short' });
const collator = new Intl.Collator(boot.lang, { numeric: true, sensitivity: 'base' });
const formatDate = (seconds) => dateFormat.format(seconds * 1000);
function formatSize(n) {
  const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
  let i = 0;
  while (n >= 1000 && i < units.length - 1) { n /= 1024; i++; }
  return numberFormat.format(n) + ' ' + units[i];
}

const joinPath = (dir, name) => (dir ? dir + '/' : '') + name;
const parentOf = (path) => path.slice(0, Math.max(0, path.lastIndexOf('/')));
const nameOf = (path) => path.slice(path.lastIndexOf('/') + 1);
const extOf = (name) => (/\.([^.]+)$/.exec(name)?.[1] ?? '').toLowerCase();
/** 共有URL。読みやすいよう「/」はそのまま残す */
const shareUrl = (path) => BASE + (path ? '?path=' + encodeURIComponent(path).replace(/%2F/g, '/') : '');
const apiUrl = (action, params = {}) => BASE + '?' + new URLSearchParams({ api: action, ...params });

const KINDS = {
  image: 'jpg jpeg jpe jfif png apng gif webp avif bmp ico svg heic heif tif tiff',
  video: 'mp4 m4v mov webm ogv mkv 3gp avi mpg mpeg wmv flv',
  audio: 'mp3 m4a aac oga ogg opus wav flac weba',
  pdf: 'pdf',
  archive: 'zip tar gz tgz bz2 tbz tbz2 7z rar xz',
  sheet: 'xls xlsx xlsm ods numbers',
  slides: 'ppt pptx odp key',
  doc: 'doc docx odt rtf pages',
  code: 'php phtml inc html htm xhtml vue svelte css scss sass less js mjs cjs jsx ts tsx mts json jsonc map webmanifest xml xsl rss plist yml yaml toml '
    + 'py rb go rs java kt kts swift c h cpp cc hpp cs m scala dart lua pl pm r jl ex exs sh bash zsh fish bat cmd ps1 sql graphql proto diff patch tpl twig ejs hbs',
  text: 'txt text log md markdown csv tsv ini conf cfg cnf env htaccess htpasswd user properties lock gitignore gitattributes editorconfig srt vtt ics vcf rst tex',
};
const KIND_OF = {};
for (const [kind, list] of Object.entries(KINDS)) for (const ext of list.split(' ')) KIND_OF[ext] = kind;
const KIND_ICON = { dir: 'folder', image: 'image', video: 'video', audio: 'audio', pdf: 'text', archive: 'archive', sheet: 'sheet', slides: 'slides', doc: 'text', code: 'code', text: 'text', file: 'file' };
const kindOf = (item) => (item.type === 'dir' ? 'dir' : KIND_OF[extOf(item.name)] ?? 'file');
const EXTRACTABLE = /\.(zip|tar|tar\.gz|tgz|tar\.bz2|tbz2?|gz)$/i;

/* ---- 通知 ---- */

const toasts = $('#toasts');

/** 開いているダイアログの外側は操作できないので、いちばん手前のダイアログの中に置く */
function frontLayer() {
  return [...document.querySelectorAll('dialog[open]')].pop() ?? $('main');
}
function placeToasts() {
  if (toasts.matches(':popover-open')) toasts.hidePopover();
  frontLayer().append(toasts);
  if (toasts.childElementCount) toasts.showPopover();
}

/** 通知を出す。action は [ラベル, 処理]、keep なら閉じるまで残し、stay なら閉じるボタンも出さない */
function toast(text, { bad = false, action, keep = false, stay = false, content } = {}) {
  const box = el('div', { class: 'toast' + (bad ? ' bad' : ''), role: bad ? 'alert' : null }, el('p', {}, text), content);
  const close = () => { box.remove(); placeToasts(); };
  if (action) box.append(el('button', { type: 'button', class: 'btn', onclick: () => { close(); action[1](); } }, action[0]));
  if (!stay) box.append(iconButton('x', t('close'), close));
  if (!stay && !keep) {
    let timer = setTimeout(close, bad || action ? 9000 : 4000);
    box.addEventListener('pointerenter', () => clearTimeout(timer));
    box.addEventListener('pointerleave', () => { timer = setTimeout(close, 3000); });
  }
  while (toasts.childElementCount > 3) toasts.firstChild.remove();
  toasts.append(box);
  placeToasts();
  return { close, text: (s) => { $('p', box).textContent = s; } };
}

class ApiError extends Error {
  constructor(info, status = 0) {
    super(info.message ?? info.code);
    // crashed: アプリではなくサーバー側の一時的な失敗 (共用サーバーでは PHP の入れ替わりなどで起きる)
    Object.assign(this, info, { status, crashed: info.code === 'http' && status >= 500 });
  }
}

const errorText = (e) => (boot.text['e_' + e.code] ? t('e_' + e.code, { ...e, message: e.message }) : e.message);
function showError(e) {
  if (e.name !== 'AbortError') toast(errorText(e), { bad: true });
  if (!(e instanceof ApiError) && e.name !== 'AbortError') console.error(e);
}
/** 失敗したら通知する、イベント用の入口 */
const attempt = (fn) => (...args) => Promise.resolve().then(() => fn(...args)).catch(showError);

/* ---- API ---- */

let csrf = boot.csrf;
let pending = 0;
function busy(promise) {
  pending++;
  setTimeout(() => { $('#busy').hidden = pending === 0; }, 250);
  return promise.finally(() => { pending--; if (!pending) $('#busy').hidden = true; });
}

const headers = () => ({ 'X-Requested-With': boot.app, 'X-CSRF-Token': csrf });

async function request(url, init = {}) {
  for (let retried = false; ; retried = true) {
    let res;
    try {
      res = await fetch(url, { ...init, headers: { ...headers(), ...init.headers } });
    } catch (e) {
      throw e.name === 'AbortError' ? e : new ApiError({ code: 'network' });
    }
    const data = await res.json().catch(() => null);
    if (data && (data.ok || res.status === 207)) return data;
    const error = new ApiError(data?.error ?? { code: res.status === 413 ? 'too_large' : 'http', message: 'HTTP ' + res.status }, res.status);
    if (retried) throw error;
    if (error.crashed && !init.method) await sleep(400);     // 読み取りなら、もう一度試しても害はない
    else if (!(await recover(error))) throw error;
  }
}
const get = (action, params, init) => request(apiUrl(action, params), init);
const post = (action, body = {}, init = {}) => request(apiUrl(action), {
  ...init, method: 'POST', body: JSON.stringify(body), headers: { 'Content-Type': 'application/json' },
});

/** ログインが切れていたら入力してもらう。作業中の内容は失われない */
let recovering = null;
function recover(error) {
  if (error.code !== 'auth' && error.code !== 'csrf') return Promise.resolve(false);
  recovering ??= (async () => {
    const r = await fetch(apiUrl('ping'), { headers: headers() }).then((x) => x.json()).catch(() => ({}));
    if (r.csrf && r.csrf !== csrf) {                         // 別のタブでログインし直していた
      csrf = r.csrf;
      return true;
    }
    return (await dialog({
      title: t('login_again'),
      body: [
        el('label', { class: 'field' }, t('user'), el('input', { name: 'user', autocomplete: 'username', autocapitalize: 'none', value: boot.user, required: true })),
        el('label', { class: 'field' }, t('password'), el('input', { name: 'password', type: 'password', autocomplete: 'current-password', required: true, autofocus: true })),
      ],
      ok: t('login'),
      onOk: async (form) => {
        const res = await fetch(apiUrl('login'), {
          method: 'POST', headers: headers(), body: new URLSearchParams({ user: form.user.value, password: form.password.value, remember: '1' }),
        });
        const data = await res.json();
        if (!data.ok) throw new ApiError(data.error, res.status);
        csrf = data.csrf;
        return true;
      },
    })) === true;
  })().finally(() => { recovering = null; });
  return recovering;
}

/** 時間のかかる操作。サーバーの実行時間の制限を受けないよう、数秒ずつに区切って最後まで続ける */
async function runJob(action, body, label) {
  let r = await busy(post(action, { ...body, budget: 2 }));
  if (r.done) return finish(r);
  const bar = el('progress', { max: 1, 'aria-label': label });
  let cancelled = false;
  let failures = 0;
  const note = toast(label, { stay: true, content: [bar, el('button', { type: 'button', class: 'btn', onclick: () => { cancelled = true; } }, t('cancel'))] });
  try {
    while (!r.done) {
      if (cancelled) return await post('job', { id: r.job, cancel: true });
      bar.value = r.size ? r.bytes / r.size : r.total ? r.count / r.total : 0;
      try {
        r = await post('job', { id: r.job, budget: 3 });
        failures = 0;
      } catch (e) {                                          // 途中経過はサーバーに残っているので、通信が戻れば続きから進む
        if ((e.code !== 'network' && !e.crashed) || ++failures > 6) throw e;
        await sleep(1000 * failures);
      }
    }
  } finally {
    note.close();
  }
  return finish(r);

  function finish(result) {
    if (result.failed) toast(t('partial', { n: result.failed }) + ' ' + errorText(result.errors[0]), { bad: true });
    return result;
  }
}

/* ---- ダイアログ ---- */

let serial = 0;

/**
 * ダイアログを開き、閉じたときの値を返す (取り消しは undefined)。
 * onOk が例外を投げたら、内容を表示して開いたままにする。
 */
function dialog({ title, body, ok, cancel = t('cancel'), bad = false, wide = false, onOk = () => true, extra }) {
  return new Promise((resolve) => {
    let value;
    const id = 'dialog' + ++serial;
    const error = el('p', { class: 'error', role: 'alert', hidden: true });
    const close = (v) => { value = v; box.close(); };
    const submit = ok && el('button', { class: 'btn' + (bad ? ' bad' : ''), autofocus: true }, ok);
    const form = el('form', { method: 'dialog', onsubmit: async (e) => {
      e.preventDefault();
      if (!submit || submit.disabled) return;
      submit.disabled = true;
      error.hidden = true;
      try {
        const v = await onOk(form.elements);
        if (box.open) close(v);
      } catch (err) {
        error.textContent = errorText(err);
        error.hidden = false;
      }
      submit.disabled = false;
    } },
    el('h2', { id }, title),
    el('div', { class: 'body', tabindex: ok ? null : '0' }, typeof body === 'function' ? body(close) : body),   // 読むだけのダイアログは、開いてすぐ矢印キーでスクロールできる
    error,
    el('div', { class: 'foot' }, extra, el('button', { type: 'button', class: 'btn text', onclick: () => box.close() }, submit ? cancel : t('close')), submit));
    const box = el('dialog', { class: wide ? 'wide' : null, 'aria-labelledby': id,
      onclose: () => { box.remove(); placeToasts(); resolve(value); },
      onpointerdown: (e) => { if (e.target === box && !submit) { box.close(); swallowClick(); } } }, form);
    frontLayer().append(box);
    box.showModal();
  });
}

const confirmDialog = (title, text, ok, bad = false) => dialog({ title, body: [].concat(text).map((s) => el('p', {}, s)), ok, bad });

/** 1つの文字列を入力してもらう。stem なら拡張子を除いた部分だけを選択しておく */
function promptDialog({ title, label, value = '', ok, stem = false, type = 'text', onOk }) {
  const input = el('input', { type, name: 'value', value, required: true, autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false', autofocus: true });
  const dot = stem ? value.search(/(\.tar)?\.[^.]+$/i) : -1;
  input.addEventListener('focus', () => input.setSelectionRange(0, dot > 0 ? dot : value.length), { once: true });
  return dialog({ title, body: [el('label', { class: 'field' }, label, input)], ok, onOk: () => onOk(type === 'password' ? input.value : input.value.trim()) });
}

/** いくつかの選択肢から1つを選んでもらう。choices は [値, ラベル, 種類] */
function chooseDialog(title, text, choices) {
  return dialog({
    title,
    body: (close) => [text && el('p', {}, text), el('div', { class: 'choices' },
      choices.map(([value, label, cls = 'tonal'], i) => el('button', { type: 'button', class: 'btn ' + cls, autofocus: i === 0, onclick: () => close(value) }, label)))],
  });
}

/* ---- メニュー ---- */

let currentMenu = null;
let byKeyboard = false;                                      // 直前の操作がキーボードだったか
let byTouch = false;                                         // 最後に使ったのがマウスではなく指だったか
addEventListener('keydown', () => { byKeyboard = true; }, true);
addEventListener('pointerdown', (e) => { byKeyboard = false; byTouch = e.pointerType === 'touch'; }, true);

/** メニューを開く。items は {icon,label,key,run,bad,checked} か null (区切り線)、at は {x,y} か要素 */
function openMenu(items, at, title) {
  currentMenu?.close();
  const back = document.activeElement;
  const buttons = [];
  const box = el('div', { class: 'menu', role: 'menu', popover: 'manual', tabindex: '-1', 'aria-label': title ?? t('menu') });
  const close = (refocus = false) => {
    if (currentMenu !== menu) return;
    currentMenu = null;
    controller.abort();
    box.remove();
    if (at instanceof Element) at.setAttribute('aria-expanded', 'false');
    if (refocus) back?.focus({ preventScroll: true });
  };
  const controller = new AbortController();
  const menu = { close };
  if (title) box.append(el('p', { 'aria-hidden': 'true' }, title));
  items.forEach((m, i) => {
    if (!m) {
      if (i && items[i + 1]) box.append(el('hr', { role: 'separator' }));
      return;
    }
    const b = el('button', { type: 'button', role: m.checked === undefined ? 'menuitem' : 'menuitemradio', tabindex: '-1', class: m.bad ? 'bad' : null,
      'aria-checked': m.checked === undefined ? null : String(m.checked), onclick: () => { close(true); attempt(m.run)(); } },
    icon(m.checked ? 'check' : m.icon), el('span', {}, m.label), m.key && el('kbd', { 'aria-hidden': 'true' }, showKey(m.key)));
    b.addEventListener('pointermove', () => b.focus({ preventScroll: true }));
    buttons.push(b);
    box.append(b);
  });
  box.addEventListener('keydown', (e) => {
    const i = buttons.indexOf(document.activeElement);
    const to = { ArrowDown: (i + 1) % buttons.length, ArrowUp: (i <= 0 ? buttons.length : i) - 1, Home: 0, End: buttons.length - 1 }[e.key];
    if (to !== undefined) buttons[to].focus();
    else if (e.key === 'Escape' || e.key === 'Tab') close(true);
    else if (e.key === 'Enter' || e.key === ' ') return;
    e.preventDefault();
    e.stopPropagation();
  });
  box.addEventListener('contextmenu', (e) => e.preventDefault());
  frontLayer().append(box);
  box.showPopover();
  currentMenu = menu;
  // 画面からはみ出さない位置に置く (スマートフォンでは CSS で画面の下に固定する)
  const r = at instanceof Element ? at.getBoundingClientRect() : { left: at.x, right: at.x, top: at.y, bottom: at.y };
  const [w, h] = [box.offsetWidth, box.offsetHeight];
  const x = r.left + w > innerWidth - 8 ? r.right - w : r.left;
  const y = r.bottom + h > innerHeight - 8 && r.top - h > 8 ? r.top - h : r.bottom;
  box.style.left = Math.max(8, Math.min(x, innerWidth - w - 8)) + 'px';
  box.style.top = Math.max(8, Math.min(y, innerHeight - h - 8)) + 'px';
  if (at instanceof Element) at.setAttribute('aria-expanded', 'true');
  (byKeyboard && buttons[0] || box).focus({ preventScroll: true });

  const on = (type, fn, options) => addEventListener(type, fn, { capture: true, signal: controller.signal, ...options });
  on('pointerdown', (e) => {
    if (box.contains(e.target)) return;
    close();
    if (e.button === 0) swallowClick();
  });
  on('resize', () => close());
  on('wheel', (e) => { if (!box.contains(e.target)) close(); }, { passive: true });
  return menu;
}

/** メニューの外を押して閉じたときや、長押しでメニューを出したときに、指を離した場所にあるものまで押されないようにする */
function swallowClick() {
  const stop = (e) => { e.preventDefault(); e.stopPropagation(); };
  const off = () => removeEventListener('click', stop, { capture: true });
  addEventListener('click', stop, { capture: true, once: true });
  addEventListener('pointerup', () => setTimeout(off, 400), { capture: true, once: true });
}

/* ---- キー操作 ---- */

/** 押されたキーを "Ctrl+Shift+A" の形にする。日本語入力などで文字が変わっていてもキーの位置で判定する */
function keyName(e) {
  let key = e.key === ' ' ? 'Space' : e.key;
  const letter = /^Key([A-Z])$/.exec(e.code);
  if (letter && !/^[\x21-\x7e]$/.test(key)) key = letter[1];
  if (/^[a-z]$/.test(key)) key = key.toUpperCase();
  const shift = e.shiftKey && (key.length > 1 || /[A-Z]/.test(key));
  return ((MAC ? e.metaKey : e.ctrlKey) ? 'Ctrl+' : '') + (e.altKey ? 'Alt+' : '') + (shift ? 'Shift+' : '') + key;
}
const showKey = (name) => (MAC ? name.replace('Ctrl+', '⌘').replace('Alt+', '⌥').replace('Shift+', '⇧').replace('Delete', '⌘⌫') : name)
  .replace('ArrowUp', '↑').replace('ArrowDown', '↓').replace('ArrowLeft', '←').replace('ArrowRight', '→').replace('Space', t('key_space'));
const isTyping = (e) => /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName) && !/^(checkbox|radio|button)$/.test(e.target.type);

async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text);
  } catch {                                                  // https でないと Clipboard API を使えない
    const area = el('textarea', { readonly: true, class: 'sr', 'aria-hidden': 'true' });
    const back = document.activeElement;
    area.value = text;
    frontLayer().append(area);
    area.select();
    const ok = document.execCommand('copy');
    area.remove();
    back?.focus({ preventScroll: true });
    if (!ok) throw new ApiError({ code: 'clipboard' });
  }
  toast(t('copied') + ' ' + text.split('\n').slice(0, 3).join(', '));
}

/* ---- 一覧 ---- */

const grid = $('#list');
const rows = $('#rows');
const scroller = $('#scroll');
const now = {                                                // 表示中の状態
  path: '', url: null, mode: '0755', writable: true, query: '',
  items: [], shown: [], picked: new Set(), cursor: 0, anchor: 0, clip: null,
};
const view = {
  mode: pref.get('view', 'list'), sort: pref.get('sort', 'name'), desc: pref.get('desc', false), hidden: pref.get('hidden', true),
};
let drawn = 0;

const pickedItems = () => now.shown.filter((i) => now.picked.has(i.path));
const here = () => ({ name: nameOf(now.path) || t('home'), path: now.path, type: 'dir', url: now.url, mode: now.mode });

/** 縮小画像。読み込み終わるまでは、うしろのアイコンが見えている */
function thumbnail(item) {
  const src = extOf(item.name) === 'svg' ? apiUrl('raw', { path: item.path, v: item.mtime }) : apiUrl('thumb', { path: item.path, v: item.mtime });
  return el('img', { src, alt: '', loading: 'lazy', decoding: 'async', onload: (e) => e.target.classList.add('on'), onerror: (e) => e.target.remove() });
}

function makeRow(item, index) {
  const kind = kindOf(item);
  const date = formatDate(item.mtime);
  const size = item.type === 'dir' ? '' : formatSize(item.size);
  const pic = el('span', { class: 'pic' }, icon(KIND_ICON[kind]));
  const row = el('div', { role: 'row', class: 'item k-' + kind, tabindex: '-1' },
    el('div', { role: 'gridcell', class: 'c-name' },
      el('span', { class: 'tick' }, icon('check')),
      pic,
      el('span', { class: 'label' },
        el('b', { title: item.name }, item.name, item.link && icon('link'), item.locked && icon('lock')),
        el('span', { class: 'note' }, size && size + ' · ', date),
        now.query && el('span', { class: 'note where' }, parentOf(item.path) || t('home')))),
    el('div', { role: 'gridcell', class: 'c-mtime' }, date),
    el('div', { role: 'gridcell', class: 'c-size' }, size || '—'),
    el('div', { role: 'gridcell', class: 'c-mode' }, item.mode),
    el('div', { role: 'gridcell', class: 'c-act' }, el('button', { type: 'button', class: 'ib', tabindex: '-1', 'aria-label': t('more_of', { name: item.name }) }, icon('more'))));
  row.item = item;
  row.index = index;
  if (item.thumb || (extOf(item.name) === 'svg' && item.size < 3e5)) pic.append(thumbnail(item));
  else if ((kind === 'video' || kind === 'image') && item.size > 0) missingThumbs.observe(row);
  return row;
}

/** 画面に近づいた分だけ行を作る。項目が何千あっても最初の表示を遅くしない */
const nearEnd = new IntersectionObserver((entries) => {
  if (entries.some((e) => e.isIntersecting)) draw(120);
}, { root: scroller, rootMargin: '1200px 0px' });

function draw(count) {
  const part = document.createDocumentFragment();
  const end = Math.min(drawn + count, now.shown.length);
  while (drawn < end) part.append(makeRow(now.shown[drawn], drawn++));
  rows.append(part);
  nearEnd.disconnect();
  if (drawn < now.shown.length) nearEnd.observe(rows.lastElementChild);
  paint();
}

const COMPARE = {
  name: (a, b) => collator.compare(a.name, b.name),
  mtime: (a, b) => a.mtime - b.mtime,
  size: (a, b) => a.size - b.size,
  mode: (a, b) => a.mode.localeCompare(b.mode),
  type: (a, b) => collator.compare(extOf(a.name), extOf(b.name)),
};

function render() {
  const compare = COMPARE[view.sort] ?? COMPARE.name;
  const turn = view.desc ? -1 : 1;
  now.shown = now.items.filter((i) => view.hidden || !i.name.startsWith('.')).sort((a, b) =>
    (b.type === 'dir') - (a.type === 'dir') || turn * compare(a, b) || COMPARE.name(a, b));
  now.picked = new Set(now.shown.filter((i) => now.picked.has(i.path)).map((i) => i.path));
  now.cursor = Math.max(0, Math.min(now.cursor, now.shown.length - 1));
  grid.dataset.view = view.mode;
  grid.classList.toggle('found', now.query !== '');
  $('[data-act="view"] use').setAttribute('href', view.mode === 'grid' ? '#i-list' : '#i-grid');
  for (const head of grid.querySelectorAll('[aria-sort]')) {
    head.setAttribute('aria-sort', $('button', head).dataset.sort !== view.sort ? 'none' : view.desc ? 'descending' : 'ascending');
  }
  rows.replaceChildren();
  drawn = 0;
  draw(60);
  const empty = $('#empty');
  empty.hidden = now.shown.length > 0;
  empty.replaceChildren(icon(now.query ? 'search' : 'folder'), el('p', {}, t(now.query ? 'no_results' : 'empty')));
  if (!now.query && now.writable) empty.append(el('button', { type: 'button', class: 'btn tonal', 'data-act': 'upload' }, icon('upload'), t('a_upload')));
}

/** 選択・カーソル・切り取りの状態を画面に反映する */
function paint() {
  const cut = new Set(now.clip?.op === 'move' ? now.clip.paths : []);
  for (const row of rows.children) {
    const { path } = row.item;
    row.setAttribute('aria-selected', now.picked.has(path));
    row.tabIndex = row.index === now.cursor ? 0 : -1;
    row.classList.toggle('cut', cut.has(path));
  }
  const items = pickedItems();
  const bytes = items.reduce((sum, i) => sum + i.size, 0);
  $('main').classList.toggle('picking', items.length > 0);
  if ($('#selbar').hidden !== (items.length === 0)) {
    $('#selbar').hidden = items.length === 0;
    $('.top > .tools').hidden = items.length > 0;
    $('#crumbs').scrollLeft = 1e6;                           // 幅が変わっても、今いるディレクトリの名前が見えるように
  }
  if (!items.length) return;
  $('#count').textContent = t('selected', { n: items.length }) + (bytes ? ` (${formatSize(bytes)})` : '');
  for (const b of $('#selbar').querySelectorAll('[data-act]')) {
    const { when } = ACTIONS[b.dataset.act];
    b.hidden = when ? !when(items) : false;
  }
}

function pick(paths) {
  now.picked = new Set(paths);
  paint();
}

/** 行にカーソルを移す。extend なら起点からそこまでを選択し、keep なら選択を変えない */
function moveTo(index, { extend = false, keep = false } = {}) {
  index = Math.max(0, Math.min(index, now.shown.length - 1));
  if (!now.shown.length) return;
  if (index >= drawn) draw(index - drawn + 60);
  now.cursor = index;
  if (extend) {
    const [from, to] = [Math.min(now.anchor, index), Math.max(now.anchor, index)];
    now.picked = new Set(now.shown.slice(from, to + 1).map((i) => i.path));
  } else {
    now.anchor = index;
    if (!keep) now.picked = new Set([now.shown[index].path]);
  }
  paint();
  const row = rows.children[index];
  row.focus({ preventScroll: true });
  row.scrollIntoView({ block: 'nearest' });
}

function toggle(index) {
  const { path } = now.shown[index];
  if (!now.picked.delete(path)) now.picked.add(path);
  now.cursor = now.anchor = index;
  paint();
}

function columns() {
  const top = rows.firstElementChild?.offsetTop;
  let n = 0;
  for (const row of rows.children) {
    if (row.offsetTop !== top) break;
    n++;
  }
  return Math.max(1, n);
}

function moveByKey(e) {
  const across = view.mode === 'grid';
  const line = across ? columns() : 1;
  const page = Math.max(1, Math.floor(scroller.clientHeight / (rows.firstElementChild?.offsetHeight || 48)) - 1) * line;
  const key = e.key.replace(/^Arrow/, '');
  const step = { Down: line, Up: -line, PageDown: page, PageUp: -page, Home: -Infinity, End: Infinity, ...(across && { Right: 1, Left: -1 }) }[key];
  if (step === undefined || e.altKey) return false;
  const start = now.picked.size || document.activeElement?.closest('.item') ? now.cursor + step : 0;
  moveTo(start, { extend: e.shiftKey, keep: MAC ? e.metaKey : e.ctrlKey });
  return true;
}

function drawCrumbs() {
  const parts = now.path ? now.path.split('/') : [];
  const crumb = (path, label, last) => el('li', {}, path !== '' && icon('right'),
    last ? el('h1', { 'aria-current': 'page' }, label) : el('a', { href: shareUrl(path), 'data-path': path }, label));
  const list = [crumb('', t('home'), !parts.length && !now.query)];
  parts.forEach((name, i) => list.push(crumb(parts.slice(0, i + 1).join('/'), name, i === parts.length - 1 && !now.query)));
  if (now.query) list.push(el('li', {}, icon('right'), el('h1', {}, t('results', { q: now.query }))));
  $('#crumbs').replaceChildren(el('ol', {}, list));
  $('#crumbs').scrollLeft = 1e6;
  document.title = (nameOf(now.path) || t('home')) + ' — ' + boot.app;
  for (const a of $('#side').querySelectorAll('[data-path]')) {
    const { path } = a.dataset;
    const active = path === now.path || (path !== '' && now.path.startsWith(path + '/'));
    if (active) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
  }
}

/** 一覧 API の結果を表示する。select を選択し、cursor のパスまでスクロールする。同じ場所の更新なら、見ていた位置を保つ */
function showList(r, { select = [], cursor, query = '' } = {}) {
  const moved = r.path !== now.path || query !== now.query;
  const [top, count] = moved ? [0, 0] : [scroller.scrollTop, drawn];
  const last = moved ? null : now.shown[now.cursor]?.path;
  const focused = rows.contains(document.activeElement);
  Object.assign(now, { path: r.path, query, items: r.items }, query ? {} : { url: r.url, mode: r.mode, writable: r.writable });
  now.picked = new Set(select);
  if (moved) now.cursor = now.anchor = 0;
  drawCrumbs();
  render();
  const at = now.shown.findIndex((i) => i.path === (cursor ?? last));
  if (at >= 0) now.cursor = now.anchor = at;
  draw(Math.max(0, count - drawn, cursor && at >= drawn ? at - drawn + 60 : 0));
  scroller.scrollTop = top;
  if (cursor && at >= 0) rows.children[at].scrollIntoView({ block: 'nearest' });
  if (focused) rows.children[now.cursor]?.focus({ preventScroll: true });
}

let ticket = 0;                                              // 素早く移動したとき、遅れて届いた古い応答を捨てるための番号
let going = null;                                            // 移動や検索の途中なら、その Promise
function go(fn) {
  const trip = fn(++ticket).finally(() => { if (going === trip) going = null; });
  going = trip;
  return trip;
}

/** ディレクトリを開く */
const openDir = (path, { push = true, select } = {}) => go(async (mine) => {
  opening++;                                                 // 読み込み中のファイルがあっても、あとから開かないようにする
  const from = now.path;
  const r = await busy(get('list', { path }));
  if (mine !== ticket) return;
  $('#q').value = '';
  if (push && shareUrl(r.path) !== location.href) history.pushState(null, '', shareUrl(r.path));
  // 親へ戻ったときは、今までいたディレクトリの位置を表示する
  const inside = joinPath(r.path, '');
  const child = from !== r.path && from.startsWith(inside) ? inside + from.slice(inside.length).split('/')[0] : undefined;
  showList(r, { select, cursor: select?.[0] ?? child });
  if (document.activeElement === document.body || !document.activeElement) rows.children[now.cursor]?.focus({ preventScroll: true });
});

/** 今の表示を最新にする。done は操作した結果のパスで、省略すると選択を保つ */
async function reload(done) {
  while (going) await going.catch(() => {});                 // 移動を打ち消さず、移動した先を更新する
  const mine = ++ticket;
  const q = now.query;
  const r = await busy(q ? get('search', { path: now.path, q }) : get('list', { path: now.path }));
  if (mine !== ticket) return;
  // タッチ操作では選択すると選択モードになってしまうため、位置を示すだけにする
  showList(r, { query: q, select: done ? (byTouch ? [] : done) : [...now.picked], cursor: done?.[0] });
}

const search = (q) => go(async (mine) => {
  const r = await busy(get('search', { path: now.path, q }));
  if (mine !== ticket) return;
  showList(r, { query: q });
  if (r.more) toast(t('search_more'));
});

let searchTimer = 0;
function searchSoon(delay) {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(attempt(() => {
    const q = $('#q').value.trim();
    if (q === now.query) return null;
    return q ? search(q) : openDir(now.path, { push: false });
  }), delay);
}

/* ---- マウスとタッチ ---- */

let pressTimer = 0;

/** 長押し。項目なら選択し、余白ならメニューを出す (iOS では contextmenu イベントが起きないので自前で判定する) */
function longPress(row, at) {
  navigator.vibrate?.(15);
  swallowClick();
  if (row) { toggle(row.index); return; }
  pick([]);
  openBlankMenu(at);
}
scroller.addEventListener('pointerdown', (e) => {
  const row = e.target.closest('.item');
  if (row) row.draggable = !byTouch;                         // タッチでは長押しを選択に使うのでドラッグしない
  clearTimeout(pressTimer);
  if (byTouch && !e.target.closest('button')) pressTimer = setTimeout(longPress, 450, row, { x: e.clientX, y: e.clientY });
});
for (const type of ['pointerup', 'pointercancel', 'pointerleave']) scroller.addEventListener(type, () => clearTimeout(pressTimer));
scroller.addEventListener('scroll', () => clearTimeout(pressTimer), { passive: true });

scroller.addEventListener('click', (e) => {
  const row = e.target.closest('.item');
  if (!row) {
    if (!e.target.closest('button')) pick([]);
    return;
  }
  const button = e.target.closest('.c-act button');
  if (button) {
    if (!now.picked.has(row.item.path)) pick([row.item.path]);
    now.cursor = now.anchor = row.index;
    openItemMenu(button);
  } else if (e.target.closest('.tick') || (byTouch && now.picked.size)) {
    toggle(row.index);
  } else if (byTouch) {
    openItem(row.item);
  } else if (MAC ? e.metaKey : e.ctrlKey) {
    toggle(row.index);
  } else {
    moveTo(row.index, { extend: e.shiftKey });
  }
});
scroller.addEventListener('dblclick', (e) => {
  const row = e.target.closest('.item');
  if (row && !byTouch && !e.target.closest('button, .tick')) openItem(row.item);
});
scroller.addEventListener('auxclick', (e) => {
  const row = e.target.closest('.item');
  if (row && e.button === 1) window.open(shareUrl(row.item.path), '_blank', 'noopener');
});
scroller.addEventListener('contextmenu', (e) => {
  const row = e.target.closest('.item');
  e.preventDefault();
  if (byTouch) return;                                       // タッチの長押しは longPress が処理する
  if (row && !now.picked.has(row.item.path)) moveTo(row.index);
  if (!row) pick([]);
  // キーボードのメニューキーでは座標が 0 になるので、行の位置に出す
  const at = e.clientX || e.clientY ? { x: e.clientX, y: e.clientY } : row ?? scroller;
  if (row) openItemMenu(at); else openBlankMenu(at);
});

/* ---- ドラッグ&ドロップ ---- */

// 別のサイトから細工したドラッグで操作されないよう、運ぶのは合言葉だけにして、対象は同じサイトしか読めない場所に置く
const DRAG_TYPE = 'application/x-homedrive';
let dropTarget = null;
function markDrop(element) {
  if (dropTarget === element) return;
  dropTarget?.classList.remove('drop', 'dropping');
  element?.classList.add(element === scroller ? 'dropping' : 'drop');
  dropTarget = element;
}

rows.addEventListener('dragstart', (e) => {
  const row = e.target.closest?.('.item');
  if (!row) return;
  if (!now.picked.has(row.item.path)) moveTo(row.index);
  const id = crypto.getRandomValues(new Uint32Array(4)).join('-');
  pref.set('drag', { id, paths: [...now.picked] });
  e.dataTransfer.setData(DRAG_TYPE, id);
  e.dataTransfer.effectAllowed = 'copyMove';
});
/** ドロップ先のパスを返す。置けない場所なら null */
function dropPath(e) {
  const own = e.dataTransfer.types.includes(DRAG_TYPE);
  if (!own && !e.dataTransfer.types.includes('Files')) return null;
  const row = e.target.closest?.('.item');
  const link = e.target.closest?.('a[data-path]');
  const element = row?.item.type === 'dir' && !(own && now.picked.has(row.item.path)) ? row : link ?? (own ? null : scroller);
  return element ? { element, own, path: row === element ? row.item.path : link?.dataset.path ?? now.path } : null;
}
document.addEventListener('dragover', (e) => {
  if (document.querySelector('dialog[open]')) return;
  const to = dropPath(e);
  markDrop(to?.element ?? null);
  if (!to && !e.dataTransfer.types.includes('Files')) return;
  e.preventDefault();                                        // 外したときにブラウザーがファイルを開いてしまうのを防ぐ
  e.dataTransfer.dropEffect = !to ? 'none' : to.own ? (e.ctrlKey || e.altKey ? 'copy' : 'move') : 'copy';
});
document.addEventListener('dragleave', (e) => { if (!e.relatedTarget) markDrop(null); });
document.addEventListener('dragend', () => { markDrop(null); pref.set('drag', null); });
document.addEventListener('drop', (e) => {
  if (document.querySelector('dialog[open]')) return;
  const to = dropPath(e);
  markDrop(null);
  if (!to) return;
  e.preventDefault();
  if (!to.own) { attempt(uploadDropped)(e.dataTransfer, to.path); return; }
  const drag = pref.get('drag', {});
  if (drag.id === e.dataTransfer.getData(DRAG_TYPE)) attempt(transfer)(e.ctrlKey || e.altKey ? 'copy' : 'move', drag.paths, to.path);
});

/* ---- 操作 ---- */

const one = (s) => s.length === 1;
const some = (s) => s.length > 0;
const oneFile = (s) => one(s) && s[0].type === 'file';
const editable = (i) => i.size <= boot.editMax && (['code', 'text', 'file'].includes(kindOf(i)) || extOf(i.name) === 'svg');
const paths = (s) => s.map((i) => i.path);
const copyLines = (s, fn) => copyText(s.map(fn).join('\n'));

/**
 * 画面でできる操作。メニュー・ツールバー・キーボードのどこから呼んでも同じ処理になる。
 * icon: アイコン, key: ショートカット, when: 実行できる条件, run: 処理 (引数は対象の項目), label: メニューの文言を対象によって変えるときの、文言の名前
 */
const ACTIONS = {
  open: { icon: 'eye', key: 'Enter', when: one, run: ([i]) => openItem(i) },
  new_tab: { icon: 'open', key: 'Ctrl+Enter', when: one, run: ([i]) => { window.open(shareUrl(i.path), '_blank', 'noopener'); } },
  edit: { icon: 'pencil', key: 'E', when: (s) => oneFile(s) && editable(s[0]), run: ([i]) => openFile(i, { edit: true }) },
  download: { icon: 'download', key: 'D', when: some, run: download },
  public_url: { icon: 'globe', key: 'Shift+L', when: (s) => some(s) && s.every((i) => i.url), run: (s) => copyLines(s, (i) => i.url) },
  share_url: { icon: 'link', key: 'L', when: some, run: (s) => copyLines(s, (i) => shareUrl(i.path)) },
  file_name: { icon: 'name', key: 'Shift+N', when: (s) => some(s) && s.every((i) => i.path), run: (s) => copyLines(s, (i) => i.name),
    label: (s) => (s.every((i) => i.type === 'dir') ? 'dir_name' : 'file_name') },
  rel_path: { icon: 'path', key: 'Shift+P', when: some, run: (s) => copyLines(s, (i) => i.path || '.') },
  abs_path: { icon: 'root', key: 'Shift+A', when: some, run: (s) => copyLines(s, (i) => boot.root + (i.path && '/' + i.path)) },
  copy: { icon: 'copy', key: 'Ctrl+C', when: some, run: (s) => hold('copy', s) },
  cut: { icon: 'cut', key: 'Ctrl+X', when: some, run: (s) => hold('move', s) },
  paste: { icon: 'paste', key: 'Ctrl+V', when: () => now.clip !== null, run: paste },
  copy_to: { icon: 'copy', key: 'C', when: some, run: (s) => sendTo('copy', s) },
  move_to: { icon: 'move', key: 'M', when: some, run: (s) => sendTo('move', s) },
  rename: { icon: 'pencil', key: 'F2', when: one, run: rename },
  zip: { icon: 'archive', key: 'Z', when: some, run: zip },
  unzip: { icon: 'extract', key: 'X', when: (s) => oneFile(s) && EXTRACTABLE.test(s[0].name), run: ([i]) => unzip(i) },
  unzip_here: { icon: 'extract', when: (s) => oneFile(s) && EXTRACTABLE.test(s[0].name), run: ([i]) => unzip(i, parentOf(i.path)) },
  chmod: { icon: 'lock', key: 'P', when: some, run: chmodDialog },
  info: { icon: 'info', key: 'I', when: one, run: infoDialog },
  remove: { icon: 'trash', key: 'Delete', when: some, bad: true, run: remove },

  mkdir: { icon: 'folder-plus', key: 'Shift+F', run: () => create('mkdir') },
  touch: { icon: 'file-plus', key: 'Shift+T', run: () => create('create') },
  upload: { icon: 'upload', key: 'U', run: () => chooseFiles(false) },
  upload_dir: { icon: 'folder-up', key: 'Shift+U', run: () => chooseFiles(true) },
  select_all: { icon: 'select', key: 'Ctrl+A', run: () => pick(paths(now.shown)) },
  clear: { icon: 'x', key: 'Escape', run: () => pick([]) },
  up: { icon: 'up', key: 'Backspace', run: () => (now.query ? openDir(now.path) : now.path ? openDir(parentOf(now.path)) : null) },
  reload: { icon: 'reload', key: 'R', run: () => reload() },
  focus_search: { icon: 'search', key: '/', run: () => $('#q').select() },
  view: { icon: 'grid', key: 'V', run: () => { view.mode = view.mode === 'grid' ? 'list' : 'grid'; pref.set('view', view.mode); render(); } },
  sort: { icon: 'sort', key: 'S', run: (_, from) => openSortMenu(from ?? $('[data-act="sort"]')) },
  theme: { icon: 'auto', key: 'T', run: () => switchTheme() },
  fullscreen: { icon: 'full', key: 'F', when: () => document.fullscreenEnabled, run: toggleFullscreen },
  api: { icon: 'api', key: 'A', run: apiDialog },
  keys: { icon: 'keyboard', key: '?', run: keysDialog },
  settings: { icon: 'gear', key: ',', run: settingsDialog },
  password: { icon: 'key', run: passwordDialog },
  install: { icon: 'download', when: () => installPrompt !== null, run: () => { installPrompt.prompt(); installPrompt = null; } },
  logout: { icon: 'logout', run: logout },
  new: { icon: 'plus', key: 'N', run: (_, from) => openMenu(menuOf(['mkdir', 'touch', null, 'upload', 'upload_dir', null, 'paste'], []), from ?? visibleNewButton()) },
  menu: { icon: 'gear', run: (_, from) => openMenu(menuOf(['settings', 'password', 'theme', 'api', 'keys', 'fullscreen', 'install', null, 'logout'], []), from) },
  more: { icon: 'more', run: (_, from) => openItemMenu(from, byTouch ? ['select_all', null] : []) },
};
const BY_KEY = Object.fromEntries(Object.entries(ACTIONS).filter(([, a]) => a.key).map(([name, a]) => [a.key, name]));
Object.assign(BY_KEY, { 'Ctrl+Backspace': 'remove', 'Alt+ArrowUp': 'up', ...(MAC && { 'Ctrl+ArrowUp': 'up', 'Ctrl+ArrowDown': 'open' }) });

const visibleNewButton = () => [...document.querySelectorAll('.new')].find((b) => b.offsetParent) ?? $('.fab');
const canRun = (name, items) => ACTIONS[name].when?.(items) ?? true;
const runAction = (name, items, from) => attempt(ACTIONS[name].run)(items, from);

/** 操作名の並びから、今使えるものだけのメニュー項目を作る (null は区切り線) */
function menuOf(names, items) {
  const list = names.filter((n) => n === null || canRun(n, items))
    .map((n) => n && { name: n, icon: ACTIONS[n].icon, key: ACTIONS[n].key, bad: ACTIONS[n].bad, label: t('a_' + (ACTIONS[n].label?.(items) ?? n)), run: () => runAction(n, items) });
  return list.filter((m, i) => m || (i > 0 && list[i - 1]));
}

const COPY_MENU = ['public_url', 'share_url', 'file_name', 'rel_path', 'abs_path'];
function openItemMenu(at, first = []) {
  const items = pickedItems();
  openMenu(menuOf([...first, 'open', 'new_tab', 'edit', 'download', null, ...COPY_MENU, null, 'copy', 'cut', 'copy_to', 'move_to', null,
    'rename', 'zip', 'unzip', 'unzip_here', 'chmod', 'info', null, 'remove'], items), at, one(items) ? items[0].name : t('selected', { n: items.length }));
}
function openBlankMenu(at) {
  openMenu(menuOf(['mkdir', 'touch', 'upload', 'upload_dir', null, 'paste', 'select_all', 'reload', null, ...COPY_MENU, null, 'chmod', 'info'], [here()]), at, here().name);
}
function openSortMenu(at) {
  const set = (key, desc) => () => { Object.assign(view, { sort: key, desc }); pref.set('sort', key); pref.set('desc', desc); render(); };
  openMenu([
    ...['name', 'mtime', 'size', 'type'].map((key) => ({ icon: '', label: t('c_' + key), checked: view.sort === key, run: set(key, key === 'mtime' || key === 'size') })),
    null,
    ...[false, true].map((desc) => ({ icon: '', label: t(desc ? 'descending' : 'ascending'), checked: view.desc === desc, run: set(view.sort, desc) })),
  ], at, t('a_sort'));
}

document.addEventListener('click', (e) => {
  const act = e.target.closest('[data-act]');
  const sort = e.target.closest('[data-sort]');
  const link = e.target.closest('a[data-path]');
  const lang = e.target.closest('a[data-lang]');
  if (act) {
    const items = pickedItems();
    runAction(act.dataset.act, items.length ? items : [here()], act);
  } else if (sort) {
    const key = sort.dataset.sort;
    Object.assign(view, { sort: key, desc: view.sort === key ? !view.desc : key !== 'name' });
    pref.set('sort', view.sort);
    pref.set('desc', view.desc);
    render();
  } else if (link && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
    e.preventDefault();
    if ($('#side').matches(':popover-open')) $('#side').hidePopover();
    attempt(openDir)(link.dataset.path);
  } else if (lang) {                                         // 開いている場所のまま言語だけを切り替える
    e.preventDefault();
    location.href = shareUrl(now.path) + (now.path ? '&' : '?') + 'lang=' + lang.dataset.lang;
  }
});

document.addEventListener('keydown', (e) => {
  if (e.defaultPrevented || e.isComposing || currentMenu || document.querySelector('dialog[open], #side:popover-open')) return;
  const key = keyName(e);
  if (isTyping(e)) {
    if (e.target.id === 'q' && (key === 'Escape' || key === 'ArrowDown')) {
      if (key === 'Escape') { $('#q').value = ''; searchSoon(0); }
      moveTo(now.cursor, { keep: true });
      e.preventDefault();
    }
    return;
  }
  const onRow = document.activeElement?.closest('.item');
  if ((key === 'Enter' || key === 'Space') && !onRow && document.activeElement !== document.body) return;   // ボタンやリンク本来の動作
  if (moveByKey(e)) {
    e.preventDefault();
    return;
  }
  if (key === 'Space' || key === 'Ctrl+Space') {
    if (now.shown.length) toggle(now.cursor);
    e.preventDefault();
    return;
  }
  const name = BY_KEY[key];
  if (!name || name === 'paste') return;                     // 貼り付けは paste イベントで処理する
  const items = pickedItems();
  const targets = items.length ? items : onRow ? [onRow.item] : ['chmod', 'info', ...COPY_MENU].includes(name) ? [here()] : [];
  if ((name === 'copy' || name === 'cut') && !items.length && String(getSelection())) return;
  if (!canRun(name, targets)) return;
  e.preventDefault();
  runAction(name, targets);
});

document.addEventListener('paste', (e) => {
  if (isTyping(e) || document.querySelector('dialog[open]')) return;
  if (e.clipboardData.files.length) attempt(uploadDropped)(e.clipboardData, now.path);
  else if (now.clip) runAction('paste', []);
  else return;
  e.preventDefault();
});

/* ---- 各操作の処理 ---- */

/** 動画を表示しているときは動画だけを、それ以外は画面全体を、全画面にする。もう一度で元に戻す */
function toggleFullscreen() {
  const video = $('.viewer video');
  const full = document.fullscreenElement;
  return (video ? full === video : full) ? document.exitFullscreen() : (video ?? document.documentElement).requestFullscreen();
}

function download(items) {
  const query = items.length === 1 ? 'path=' + encodeURIComponent(items[0].path) : items.map((i) => 'paths[]=' + encodeURIComponent(i.path)).join('&');
  if (query.length < 4000) {
    el('a', { href: `${BASE}?api=download&${query}`, download: '' }).click();
    return;
  }
  // 多すぎて URL に入りきらないときはフォームで送る
  const frame = el('iframe', { name: 'download', hidden: true, title: t('a_download') });
  const form = el('form', { method: 'post', action: apiUrl('download'), target: 'download', hidden: true },
    el('input', { type: 'hidden', name: 'json', value: JSON.stringify({ paths: paths(items) }) }));
  $('iframe[name="download"]')?.remove();
  document.body.append(frame, form);
  form.submit();
  form.remove();
}

let holding = null;
function hold(op, items) {
  now.clip = { op, paths: paths(items) };
  if (byTouch) pick([]); else paint();                       // 選択したままだと、タップで貼り付け先を開けない
  holding?.close();
  holding = toast(t(op === 'copy' ? 'copy_held' : 'cut_held', { n: items.length }), {
    action: [t('a_paste') + (byTouch ? '' : ` (${showKey('Ctrl+V')})`), attempt(paste)], keep: byTouch,
  });
}

async function paste() {
  holding?.close();
  const { op, paths: from } = now.clip;
  if (await transfer(op, from, now.path) && op === 'move') {
    now.clip = null;
    paint();
  }
}

/** 同じ名前があったときの扱いを選んでもらう */
const askConflict = (names) => chooseDialog(t('conflict_title'), names.slice(0, 5).join(', ') + (names.length > 5 ? ' …' : ''),
  [['rename', t('conflict_rename')], ['overwrite', t('conflict_overwrite')], ['skip', t('conflict_skip')]]);

async function transfer(op, from, to) {
  const send = (conflict) => runJob(op, { paths: from, to, conflict }, t(op === 'copy' ? 'copying' : 'moving'));
  let r;
  try {
    r = await send('error');
  } catch (e) {
    if (e.code !== 'exists') throw e;
    const conflict = await askConflict(e.names);
    if (!conflict) return false;
    r = await send(conflict);
  }
  if (!r.cancelled && !r.failed) toast(t(op === 'copy' ? 'copied_items' : 'moved_items', { n: from.length, to: nameOf(to) || t('home') }));
  await reload(to === now.path ? paths(r.items ?? []) : undefined);
  return true;
}

async function sendTo(op, items) {
  const to = await pickFolder(t(op === 'copy' ? 'a_copy_to' : 'a_move_to'), t(op === 'copy' ? 'copy_here' : 'move_here'), op === 'move' ? items : []);
  if (to !== undefined) await transfer(op, paths(items), to);
}

async function rename([item]) {
  const r = await promptDialog({
    title: t('a_rename'), label: t('new_name'), value: item.name, ok: t('a_rename'), stem: item.type === 'file',
    onOk: (name) => post('rename', { path: item.path, name }),
  });
  if (r) await reload(paths(r.items));
}

async function create(action) {
  const dir = action === 'mkdir';
  const r = await promptDialog({
    title: t(dir ? 'a_mkdir' : 'a_touch'), label: t('name'), value: dir ? '' : 'index.html', ok: t('create'), stem: !dir,
    onOk: (name) => {
      if (name.includes('/')) throw new ApiError({ code: 'bad_name' });
      return post(action, { path: joinPath(now.path, name) });
    },
  });
  if (!r) return;
  await reload(paths(r.items));
  if (!dir) await openFile(r.items[0], { edit: true });
}

async function remove(items) {
  const names = items.slice(0, 5).map((i) => i.name).join(', ') + (items.length > 5 ? ' …' : '');
  if (!await confirmDialog(t('delete_title', { n: items.length }), [names, t('delete_note')], t('a_remove'), true)) return;
  const at = now.cursor;
  const r = await runJob('delete', { paths: paths(items) }, t('deleting'));
  if (!r.cancelled && !r.failed) toast(t('deleted', { n: items.length }));
  now.picked.clear();
  await reload();
  if (!document.querySelector('dialog[open]')) moveTo(Math.min(at, now.shown.length - 1), { keep: true });
}

async function zip(items) {
  const dir = parentOf(items[0].path);
  const r = await promptDialog({
    title: t('a_zip'), label: t('name'), value: (one(items) ? items[0].name : 'archive') + '.zip', ok: t('a_zip'), stem: true,
    onOk: (name) => name,
  });
  if (!r) return;
  const done = await runJob('zip', { paths: paths(items), to: dir, name: r }, t('zipping'));
  await reload(paths(done.items ?? []));
}

async function unzip(item, to, password) {
  try {
    const r = await runJob('unzip', { path: item.path, ...(to !== undefined && { to }), ...(password && { password }) }, t('unzipping'));
    if (!r.cancelled && !r.failed) toast(t('unzipped'));
    await reload(paths(r.items ?? []));
  } catch (e) {
    if (e.code !== 'password') throw e;
    const text = await promptDialog({ title: item.name, label: t(password ? 'e_password' : 'zip_password'), ok: t('a_unzip'), type: 'password', onOk: (v) => v });
    if (text) await unzip(item, to, text);
  }
}

async function logout() {
  await post('logout').catch((e) => { if (e.code === 'network') throw e; });
  location.href = BASE;
}

/* ---- 縮小画像 (ブラウザー側で作る分) ---- */

const THUMB_SIZES = { s: 400, l: 1600 };
const toBlob = (canvas, type, quality) => new Promise((done) => { canvas.toBlob(done, type, quality); });

/** 動画の1秒目あたりのフレームを表示した <video> を返す */
function videoFrame(url) {
  return new Promise((resolve, reject) => {
    const video = el('video', { playsinline: true, preload: 'auto' });
    const timer = setTimeout(() => reject(new Error('timeout')), 20000);
    video.muted = true;
    video.onloadeddata = () => { video.pause(); video.currentTime = Math.min(1, (video.duration || 0) / 2); };
    video.onseeked = () => { clearTimeout(timer); resolve(video); };
    video.onerror = () => { clearTimeout(timer); reject(new Error('unsupported')); };
    video.src = url;
    video.play().catch(() => {});                            // iOS は再生を始めないとデータを読み込まない
  });
}

/** 画像 (Blob) か動画 (URL) から {s, l} を作る。l は元が十分小さければ省く (サーバー側の load_image() と同じ基準) */
async function makePreviews(source, kind) {
  const media = kind === 'video' ? await videoFrame(source) : await createImageBitmap(source, { imageOrientation: 'from-image' });
  const [w, h] = [media.videoWidth ?? media.width, media.videoHeight ?? media.height];
  const shrink = async (max) => {
    const scale = Math.min(1, max / Math.max(w, h));
    const canvas = el('canvas', { width: Math.max(1, Math.round(w * scale)), height: Math.max(1, Math.round(h * scale)) });
    const context = canvas.getContext('2d');
    context.imageSmoothingQuality = 'high';
    context.drawImage(media, 0, 0, canvas.width, canvas.height);
    const blob = await toBlob(canvas, 'image/webp', 0.8);
    if (blob?.type === 'image/webp') return blob;            // Safari は WebP に書き出せない
    return toBlob(canvas, /png|gif|webp|avif/.test(source.type) ? 'image/png' : 'image/jpeg', 0.82);
  };
  const result = { s: await shrink(THUMB_SIZES.s), l: kind === 'video' || Math.max(w, h) > THUMB_SIZES.l || source.size > boot.previewMin ? await shrink(THUMB_SIZES.l) : null };
  media.close?.();
  if (kind === 'video') { media.removeAttribute('src'); media.load(); }
  return result;
}

/** メモリを使いすぎないよう、必ず1つずつ作る */
let previewQueue = Promise.resolve(null);
function queuePreviews(source, kind) {
  previewQueue = previewQueue.then(() => makePreviews(source, kind)).catch(() => null);
  return previewQueue;
}

function savePreviews(path, previews) {
  const body = new FormData();
  for (const size of ['s', 'l']) if (previews[size]) body.append(size, previews[size], size);
  return request(apiUrl('thumb', { path }), { method: 'POST', body });
}

/** サーバーで縮小画像を作れないもの (ffmpeg がない環境の動画など) は、画面に出たときに作って保存する */
const gaveUp = new Set();
const missingThumbs = new IntersectionObserver((entries) => {
  for (const { isIntersecting, target } of entries) {
    const { item } = target;
    if (!isIntersecting) continue;
    missingThumbs.unobserve(target);
    if (gaveUp.has(item.path)) continue;
    gaveUp.add(item.path);
    attemptQuietly(async () => {
      const kind = kindOf(item);
      const url = apiUrl('raw', { path: item.path });
      if (kind === 'image' && item.size > 2e7) return;
      const previews = await queuePreviews(kind === 'video' ? url : await fetch(url).then((r) => r.blob()), kind);
      if (!previews?.s) return;
      await savePreviews(item.path, previews);
      item.thumb = true;
      $('.pic', target).append(thumbnail(item));
    });
  }
}, { root: scroller });
const attemptQuietly = (fn) => fn().catch(() => {});

/* ---- アップロード (分割送信・再開・並列) ---- */

const PARALLEL = 3;
const MAX_ROWS = 100;
const FILE_COST = 200000;                                    // 残り時間の見積もりでは、1ファイルごとの通信の往復などを、これだけのデータを送る手間とみなす
const up = { list: [], chunk: boot.chunk, limit: boot.chunk, proven: 0, running: 0, paused: false, painting: 0, timer: 0 };
const panel = $('#uploads');

function chooseFiles(folder) {
  const input = el('input', { type: 'file', multiple: true, webkitdirectory: folder, hidden: true });
  const dir = now.path;
  input.addEventListener('change', attempt(() => {
    input.remove();
    return upload([...input.files].map((f) => [f, f.webkitRelativePath || f.name]), dir);
  }));
  input.addEventListener('cancel', () => input.remove());
  document.body.append(input);
  input.click();
}

/** ドロップ・貼り付けされたファイルとディレクトリ (空のディレクトリも含む) を送る */
async function uploadDropped(data, to) {
  const entries = [...data.items].filter((i) => i.kind === 'file').map((i) => i.webkitGetAsEntry?.() ?? i.getAsFile());
  const files = [];
  const emptyDirs = [];
  const collect = async (entry, prefix) => {
    if (!entry) return;
    if (entry instanceof File) {
      files.push([entry, entry.name]);
    } else if (entry.isFile) {
      files.push([await new Promise((ok, ng) => { entry.file(ok, ng); }), prefix + entry.name]);
    } else {
      const reader = entry.createReader();
      let count = 0;
      for (;;) {
        const batch = await new Promise((ok, ng) => { reader.readEntries(ok, ng); });
        if (!batch.length) break;
        count += batch.length;
        for (const child of batch) await collect(child, prefix + entry.name + '/');
      }
      if (!count) emptyDirs.push(prefix + entry.name);
    }
  };
  for (const entry of entries) await collect(entry, '');
  for (const dir of emptyDirs) {
    await post('mkdir', { path: joinPath(to, dir.normalize('NFC')) }).catch((e) => { if (e.code !== 'exists') throw e; });
  }
  await upload(files, to);
  if (emptyDirs.length && !files.length) await reload();
}

/** files は [File, 送り先からの相対パス] の配列 */
async function upload(files, to) {
  if (!files.length) return;
  if (!up.running) {
    up.list = up.list.filter((u) => u.state === 'error' || u.state === 'wait');
    panel.querySelectorAll('.done').forEach((row) => row.remove());
  }
  const batch = { conflict: 'error', asking: null };
  // macOS は濁点などを分解した文字 (NFD) で渡してくるので、普通の形に直す
  for (const [file, path] of files) up.list.push({ file, path: joinPath(to, path.normalize('NFC')), batch, state: 'wait', sent: 0, note: '' });
  if (panel.hidden) buildPanel();
  up.list.slice(0, MAX_ROWS).forEach(paintUpload);
  startUploads();
}

function startUploads() {
  while (!up.paused && up.running < PARALLEL) {
    const next = up.list.find((u) => u.state === 'wait');
    if (!next) break;
    runUpload(next);
  }
  if (up.running && !up.timer) {
    // moved と ended は前回測った後に送った量と終わった数、idle は何も送れていない秒数、time・bytes・work は平均を取るための合計、left は表示する残り秒数
    Object.assign(up, { tick: performance.now(), moved: 0, ended: 0, idle: 15, time: 0, bytes: 0, work: 0, speed: 0, left: 0 });
    up.timer = setInterval(measure, 1000);
  }
  paintTotal();
  if (up.running) {                                          // 送っている間は、画面が消えて通信が止まらないようにする
    up.wake ??= navigator.wakeLock?.request('screen').catch(() => null);
    return;
  }
  clearInterval(up.timer);
  up.timer = 0;
  up.wake?.then((lock) => lock?.release());
  up.wake = null;
  if (!up.paused && up.list.length) finishUploads();
}

async function runUpload(u) {
  up.running++;
  Object.assign(u, { state: 'run', note: '', controller: new AbortController() });
  paintUpload(u);
  try {
    const kind = KIND_OF[extOf(u.file.name)];
    const wanted = u.file.size > 0 && (kind === 'video' || (kind === 'image' && u.file.size < 5e7 && extOf(u.file.name) !== 'svg'));
    const url = kind === 'video' ? URL.createObjectURL(u.file) : null;
    const previews = wanted ? queuePreviews(url ?? u.file, kind).then((p) => { u.preview = p?.s; paintUpload(u); if (url) URL.revokeObjectURL(url); return p; }) : null;
    const item = await sendFile(u);
    if (item) {
      const made = await previews;
      if (made?.s) await savePreviews(item.path, made).catch(() => {});
      u.state = 'done';
      u.item = item;
      refreshSoon(u.path);
    } else {
      u.state = 'skip';
    }
    up.ended++;
  } catch (e) {
    if (e.name === 'AbortError') {
      u.state = u.cancelled ? 'cancel' : 'wait';
    } else {
      u.state = 'error';
      u.note = errorText(e);
    }
  }
  up.running--;
  paintUpload(u);
  startUploads();
}

/**
 * 1回に送る大きさを、結果に合わせて調整する。設定値より小さい上限を持つサーバーや、大きな送信を途中で切る回線があるため。
 * 一度も通ったことのない大きさで失敗したら、それより大きくは戻さない。
 */
function tune(size, ok) {
  if (ok) {
    up.proven = Math.max(up.proven, size);
    up.chunk = Math.min(up.limit, Math.max(up.chunk, size * 2));
  } else if (size > 65536) {
    if (size > up.proven) up.limit = Math.max(65536, size >> 2);
    up.chunk = Math.max(65536, Math.min(up.limit, size >> 2));
  }
}

/** 1つのファイルを最後まで送る。切断されても、届いているところから自動で再開する */
async function sendFile(u) {
  const { file, batch } = u;
  const key = { path: u.path, total: file.size, mtime: Math.max(0, Math.floor(file.lastModified / 1000)) };
  const { signal } = u.controller;
  let failures = 0;
  let size = 0;                                              // 今回送る大きさ
  let last = false;                                          // 最後の部分を送ったか。応答が届かなければ、もう完了しているかもしれない
  for (;;) {
    try {
      size = 0;
      const status = await get('upload', key, { signal });
      if (status.exists && !last) {                          // 選んだ扱いは、同時に選んだ残りのファイルにも使う
        if (batch.conflict === 'error') batch.conflict = await (batch.asking ??= askConflict([u.path])) ?? 'cancel';
        if (batch.conflict === 'skip') return null;
        if (batch.conflict === 'cancel') {
          u.cancelled = true;
          throw new DOMException('', 'AbortError');
        }
      }
      u.sent = status.offset;                                // 前回までに届いていた分は、今回の速さに数えない
      for (;;) {
        size = Math.min(up.chunk, file.size - u.sent);
        last = u.sent + size >= file.size;
        const r = await sendChunk(u, size, { ...key, offset: u.sent, conflict: batch.conflict === 'cancel' ? 'error' : batch.conflict, retry: failures ? '1' : '' });
        advance(u, r.offset);
        failures = 0;
        tune(size, true);
        if (r.done) return r.skipped ? null : r.items[0];
      }
    } catch (e) {
      if (e.name === 'AbortError') throw e;
      if (await recover(e)) continue;
      if (e.status === 413 && size > 65536) {
        tune(size, false);
        continue;
      }
      const temporary = ['network', 'offset', 'incomplete'].includes(e.code) || (['http', 'server'].includes(e.code) && (e.status >= 500 || e.status === 429));
      if (!temporary || ++failures > 8) throw e;
      if (e.crashed || (failures > 1 && e.code !== 'offset')) tune(size, false);   // mod_fcgid は、上限を超えた送信に 413 ではなく 500 を返す
      if (file.size) await file.slice(0, 1).arrayBuffer().catch(() => { throw new ApiError({ code: 'unreadable' }); });
      if (!navigator.onLine) await new Promise((back) => { addEventListener('online', back, { once: true, signal }); });
      const seconds = Math.min(30, 2 ** (failures - 1));
      u.note = t('retrying', { n: seconds });
      paintUpload(u);
      await sleep(e.code === 'offset' ? 0 : seconds * 1000);
      signal.throwIfAborted();
      u.note = '';
    }
  }
}

/** u の送り終えた位置を進め、速さを測るために送った量を数える */
function advance(u, offset) {
  up.moved += offset - u.sent;
  u.sent = offset;
}

function sendChunk(u, size, fields) {
  const blob = u.file.slice(fields.offset, fields.offset + size);
  const body = new FormData();
  for (const [name, value] of Object.entries(fields)) body.append(name, value);
  body.append('file', blob, 'chunk');
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    const abort = () => xhr.abort();
    xhr.open('POST', apiUrl('upload'));
    for (const [name, value] of Object.entries(headers())) xhr.setRequestHeader(name, value);
    xhr.responseType = 'json';
    xhr.upload.onprogress = (e) => { advance(u, fields.offset + Math.min(e.loaded, blob.size)); paintSoon(u); };
    xhr.onload = () => {
      if (xhr.response?.ok) resolve(xhr.response);
      else reject(new ApiError(xhr.response?.error ?? { code: 'http', message: 'HTTP ' + xhr.status }, xhr.status));
    };
    xhr.onerror = () => reject(new ApiError({ code: 'network' }));
    xhr.onabort = () => reject(new DOMException('', 'AbortError'));
    xhr.onloadend = () => u.controller.signal.removeEventListener('abort', abort);
    u.controller.signal.addEventListener('abort', abort);
    xhr.send(body);
  });
}

let refreshTimer = 0;
/** 表示中のディレクトリに届いたら一覧を更新する。続けて届くときはまとめて1回にする */
function refreshSoon(path) {
  if (now.query || !path.startsWith(joinPath(now.path, ''))) return;
  clearTimeout(refreshTimer);
  refreshTimer = setTimeout(() => reload().catch(() => {}), 700);
}

function finishUploads() {
  const count = (state) => up.list.filter((u) => u.state === state).length;
  const [done, bad] = [count('done'), count('error')];
  if (done) toast(t('uploaded', { n: done }));
  if (!bad) {
    panel.hidden = true;
    panel.replaceChildren();
    up.list = [];
  }
}

/** 1秒ごとに速さを測り、残り時間を見積もる。新しい結果ほど重く見る */
function measure() {
  const clock = performance.now();
  const seconds = (clock - up.tick) / 1000;
  const work = up.moved + up.ended * FILE_COST;
  const idle = work > 0 && seconds < 15 ? 0 : up.idle + seconds;
  // 通信が途切れたときやスリープの後は測り直す。送り始めの1回は、送信バッファーに入っただけの分も含むので使わない
  if (up.idle >= 15 || idle >= 15) {
    up.time = up.bytes = up.work = 0;
  } else {
    const fade = Math.exp(-seconds / 15);
    up.time = up.time * fade + seconds;
    up.bytes = up.bytes * fade + up.moved;
    up.work = up.work * fade + work;
  }
  const rest = up.list.filter((u) => u.state === 'run' || u.state === 'wait').reduce((sum, u) => sum + u.file.size - u.sent + FILE_COST, 0);
  const left = up.time > 1.5 && up.work > 0 ? rest / up.work * up.time : 0;
  if (left < up.left || left > up.left * 1.2) up.left = left;   // 少し延びただけなら変えず、数字が行ったり来たりしないようにする
  Object.assign(up, { tick: clock, moved: 0, ended: 0, idle, speed: up.bytes > 0 ? up.bytes / up.time : 0 });
  paintTotal();
}

/** 残り時間。細かい数字を出しても当たらないので、長いほど大まかにする */
function formatLeft(seconds) {
  if (seconds <= 55) return t('seconds', { n: Math.max(5, Math.ceil(seconds / 5) * 5) });
  const minutes = Math.round(seconds / 60);
  if (minutes < 60) return t('minutes', { n: minutes });
  const tens = Math.round(minutes / 10);
  return t('hours', { n: Math.floor(tens / 6) }) + (tens % 6 ? ' ' + t('minutes', { n: tens % 6 * 10 }) : '');
}

/* ---- アップロード状況の表示 ---- */

function buildPanel() {
  up.paused = false;
  panel.hidden = false;
  panel.classList.remove('min');
  panel.replaceChildren(
    el('header', {},
      el('div', { class: 'label' }, el('h2', { 'aria-live': 'off' }, t('uploads')), el('span', { class: 'note' })),
      iconButton('pause', t('pause'), (e) => {
        up.paused = !up.paused;
        const button = e.currentTarget;
        button.replaceChildren(icon(up.paused ? 'play' : 'pause'));
        button.title = t(up.paused ? 'resume' : 'pause');
        button.setAttribute('aria-label', button.title);
        if (up.paused) up.list.forEach((u) => u.state === 'run' && u.controller.abort());
        startUploads();
      }),
      iconButton('down', t('fold'), () => panel.classList.toggle('min'), { class: 'ib fold' }),
      iconButton('x', t('close'), attempt(async () => {
        const left = up.list.some((u) => u.state === 'run' || u.state === 'wait');
        if (left && !await confirmDialog(t('stop_uploads'), t('stop_uploads_note'), t('stop'), true)) return;
        up.list.forEach((u) => { u.cancelled = true; if (u.state === 'wait') u.state = 'cancel'; u.controller?.abort(); });
        panel.hidden = true;
        panel.replaceChildren();
        up.list = [];
      }))),
    el('progress', { max: 1, value: 0, 'aria-label': t('uploads') }),
    el('ul', {}));
}

function paintUpload(u) {
  const list = $('ul', panel);
  if (!list) return;
  if (!u.row) {
    if (list.childElementCount >= MAX_ROWS) ($('.done', list) ?? list.lastElementChild).remove();
    u.row = el('li', {}, el('span', { class: 'pic' }, icon(KIND_ICON[KIND_OF[extOf(u.file.name)] ?? 'file'])),
      el('div', { class: 'label' }, el('b', { title: u.path }, nameOf(u.path)), el('progress', { max: u.file.size || 1, 'aria-label': u.file.name }), el('span', { class: 'note' })),
      iconButton('x', t('cancel') + ': ' + u.file.name, () => {
        if (u.state === 'error') {                           // 失敗したものは、同じボタンでもう一度送る
          u.state = 'wait';
          u.batch = { conflict: 'error', asking: null };
          startUploads();
          return;
        }
        u.cancelled = true;
        if (u.state === 'wait') { u.state = 'cancel'; paintUpload(u); }
        u.controller?.abort();
      }));
  }
  if (!u.row.isConnected && u.state !== 'cancel') list.append(u.row);
  if (u.state === 'cancel') { u.row.remove(); return; }
  u.row.className = { done: 'done', skip: 'done', error: 'bad' }[u.state] ?? '';
  $('progress', u.row).hidden = u.state !== 'run';
  $('progress', u.row).value = u.sent;
  $('.note', u.row).textContent = u.note || (u.state === 'run' ? `${formatSize(u.sent)} / ${formatSize(u.file.size)}` : u.state === 'skip' ? t('skipped') : formatSize(u.file.size));
  const button = $('.ib', u.row);
  button.hidden = u.state === 'done' || u.state === 'skip';
  if (u.state === 'error') { button.replaceChildren(icon('reload')); button.title = t('retry'); button.setAttribute('aria-label', t('retry') + ': ' + u.file.name); }
  if (u.preview && !$('img', u.row)) $('.pic', u.row).append(el('img', { class: 'on', src: URL.createObjectURL(u.preview), alt: '', onload: (e) => URL.revokeObjectURL(e.target.src) }));
}

function paintSoon(u) {
  const time = performance.now();
  if (time - (u.painted ?? 0) > 150) { u.painted = time; paintUpload(u); }
  if (time - up.painting > 250) { up.painting = time; paintTotal(); }
}

function paintTotal() {
  if (!panel.firstElementChild) return;
  const active = up.list.filter((u) => u.state !== 'cancel');
  const total = active.reduce((sum, u) => sum + u.file.size, 0);
  const sent = active.reduce((sum, u) => sum + (u.state === 'done' || u.state === 'skip' ? u.file.size : u.sent), 0);
  const done = active.filter((u) => u.state === 'done' || u.state === 'skip').length;
  $('progress', panel).value = total ? sent / total : done / (active.length || 1);
  $('h2', panel).textContent = `${done} / ${active.length} · ${Math.floor(total ? sent / total * 100 : 0)}%` + (up.speed && up.running ? ` · ${formatSize(up.speed)}/s` : '');
  $('header .note', panel).textContent = up.paused ? t('paused') : !up.running ? '' : up.left ? t('time_left', { time: formatLeft(up.left) }) : t('estimating');
}

/* ---- ファイルを開く・閉じる ---- */

let opened = null;                                           // 開いている全画面 {item, leave, hide}
const MEDIA = ['image', 'video', 'audio', 'pdf'];

const openItem = (item) => (item.type === 'dir' ? openDir(item.path) : openFile(item));

let opening = 0;                                             // 続けて開いたとき、最後に選んだものだけを表示するための番号
async function openFile(item, { push = true, edit = false } = {}) {
  const mine = ++opening;
  if ((!MEDIA.includes(kindOf(item)) || edit) && editable(item)) {
    let file = null;
    try {
      file = await busy(get('read', { path: item.path }));
    } catch (e) {
      if (e.code !== 'binary' && e.code !== 'too_large') throw e;
    }
    if (mine !== opening) return;
    if (file) {
      enter(item, push);
      openEditor(file);
      return;
    }
  }
  enter(item, push);
  openViewer(item);
}

function enter(item, push) {
  opened?.hide();
  if (push && shareUrl(item.path) !== location.href) history.pushState({ file: true }, '', shareUrl(item.path));
  document.title = item.name + ' — ' + boot.app;
}

/** 全画面を閉じる。履歴を1つ戻し、直接開いた場合はディレクトリの URL に置き換える */
async function closeFile() {
  if (!opened || !await opened.leave()) return;
  opened.hide();
  if (history.state?.file) {
    history.back();
  } else {
    history.replaceState(null, '', shareUrl(now.path));
    backToList();
  }
}

function backToList() {
  document.title = (nameOf(now.path) || t('home')) + ' — ' + boot.app;
  rows.children[now.cursor]?.focus({ preventScroll: true });
}

/** ブラウザーの「戻る」「進む」に合わせて表示を変える */
async function route() {
  const path = new URLSearchParams(location.search).get('path') ?? '';
  if (opened?.item.path === path) return;
  if (opened) {
    if (!await opened.leave()) {
      history.pushState({ file: true }, '', shareUrl(opened.item.path));
      return;
    }
    opened.hide();
  }
  if (path === now.path) {
    if (now.query) await openDir(path, { push: false }); else backToList();
    return;
  }
  const known = now.items.find((i) => i.path === path);
  if (known?.type === 'file') {
    await openFile(known, { push: false });
    return;
  }
  try {
    await openDir(path, { push: false });
  } catch (e) {
    if (e.code !== 'not_dir') throw e;
    await openDir(parentOf(path), { push: false });
    const item = now.items.find((i) => i.path === path);
    if (item) await openFile(item, { push: false });
  }
}
addEventListener('popstate', attempt(route));

/**
 * 全画面のダイアログを作る。Esc や「戻る」では leave() の確認を通ってから閉じる。
 * 最初のフォーカスは、スペースキーなどで誤って閉じないよう、ボタンではなく題名に置く。
 */
function fullScreen(cls, title, tools, ...content) {
  const box = el('dialog', { class: 'full ' + cls, 'aria-labelledby': 'full-title' },
    el('header', {}, iconButton('x', t('close'), attempt(closeFile)), el('h2', { id: 'full-title', title, tabindex: '-1', autofocus: true }, title), tools), content);
  box.addEventListener('cancel', (e) => {
    if (e.target !== box) return;
    e.preventDefault();
    attempt(closeFile)();
  });
  box.addEventListener('close', () => { box.remove(); placeToasts(); });
  document.body.append(box);
  box.showModal();
  return box;
}

/* ---- ビューアー ---- */

const goodHosts = new Set([location.host]);
const badHosts = new Set();

/**
 * 読み込み元の候補。public_html の中のファイルは公開URL を先に試す (PHP を通さないので速く、シークも確実)。
 * 同じ名前で上書きしたあとに古い内容が出ないよう、更新日時を付ける。https の画面には http のものを埋め込めない。
 */
function sourcesOf(item) {
  const urls = boot.settings.direct ? [item.url, item.alt].filter((u) => u && !badHosts.has(new URL(u).host)) : [];
  const scheme = location.protocol === 'https:' ? /^http:/ : /^$/;
  return [...urls.map((u) => `${u.replace(scheme, 'https:')}?v=${item.mtime}`), apiUrl('raw', { path: item.path, v: item.mtime })];
}

let rangeCheck;
let wholeFile = '';

/** 前段の nginx などが Range を取り除き、PHP に届かないサーバーか (Xserver など) */
const losesRange = () => (rangeCheck ??= fetch(apiUrl('ping'), { headers: { Range: 'bytes=0-' } }).then((r) => r.json()).then((r) => r.range === false, () => false));

/**
 * 動画と音楽を PHP から読み込むときの候補。シークと iPhone での再生には Range が欠かせないので、
 * 届かないサーバーでは Service Worker に別のヘッダーへ載せ替えてもらい、それも使えなければ全体を読み込んでから再生する。
 */
const streams = (raw, media, item) => [
  async () => navigator.serviceWorker?.controller && await losesRange() && `${raw}&seek=1`,
  raw,
  async () => {
    if (item.size > 1e8 || !media.canPlayType(item.mime ?? '') || !await losesRange()) return '';
    const res = await fetch(raw);
    if (!res.ok) return '';
    URL.revokeObjectURL(wholeFile);
    return (wholeFile = URL.createObjectURL(await res.blob()));
  },
];

/**
 * 候補を順に試し、読み込めたものを使う。公開URL が実際には使えない設定でも表示できる。
 * media を画面に付けずに読み込むときは、表示中かどうかの目印に、画面に付けてある要素を shown に渡す
 */
function loadFrom(media, item, failed, shown = media) {
  const list = sourcesOf(item);
  const isImage = media.tagName === 'IMG';
  const direct = list.length - 1;
  if (!isImage) list.push(...streams(list.pop(), media, item));
  let i = -1;
  let timer = 0;
  const next = async () => {
    clearTimeout(timer);
    if (i >= 0 && !shown.isConnected) return;        // もう別のファイルを見ている
    if (++i >= list.length) { failed(); return; }
    const source = typeof list[i] === 'string' ? list[i] : await list[i]().catch(() => '');
    if (!source) { next(); return; }                 // この環境では使わない候補
    media.src = source;
    if (i < direct && !goodHosts.has(new URL(source).host)) timer = setTimeout(() => { if (!media.naturalWidth) next(); }, 6000);   // 読み込み途中の大きな画像は待つ
  };
  media.addEventListener('error', next);
  media.addEventListener(isImage ? 'load' : 'loadedmetadata', () => {
    clearTimeout(timer);
    list.slice(0, Math.min(i, direct)).forEach((u) => badHosts.add(new URL(u).host));
    if (i < direct) goodHosts.add(new URL(list[i]).host);
  });
  next();
}

function openViewer(first) {
  let item = first;
  let zoom = null;
  const stage = el('div', { class: 'stage' });
  const siblings = () => now.shown.filter((i) => MEDIA.includes(kindOf(i)));
  const act = (name) => attempt(async () => {
    await ACTIONS[name].run([item]);
    if (opened && !now.query && !now.items.some((i) => i.path === item.path)) await closeFile();   // 削除や移動をした
  })();
  const edit = iconButton('pencil', t('a_edit'), () => act('edit'));
  const box = fullScreen('viewer', item.name, [
    edit,
    iconButton('link', t('a_share_url'), () => act('share_url')),
    iconButton('download', t('a_download'), () => act('download')),
    iconButton('more', t('a_more'), (e) => openMenu(menuOf(['new_tab', 'edit', null, ...COPY_MENU, null, 'copy_to', 'move_to', 'chmod', 'info', 'fullscreen', null, 'remove'], [item])
      .map((m) => m && { ...m, run: () => act(m.name) }), e.currentTarget)),
  ], stage);

  const show = (next) => {
    item = next;
    opened.item = item;
    zoom?.stop();
    zoom = null;
    $('#full-title').textContent = $('#full-title').title = item.name;
    edit.hidden = !canRun('edit', [item]);
    stage.className = 'stage';
    stage.replaceChildren();
    const kind = kindOf(item);
    const list = siblings();
    const at = list.findIndex((i) => i.path === item.path);
    /** 次の画像を先読みする。表示中の画像の読み込みを遅らせないよう、それが終わってから呼ぶ */
    const ahead = () => {
      const after = list[at + 1];
      if (item === next && after && kindOf(after) === 'image' && after.size < 5e6) new Image().src = sourcesOf(after)[0];
    };
    if (kind === 'image') zoom = showImage(stage, item, step, plain, ahead);
    else if (kind === 'video' || kind === 'audio') showMedia(stage, item, kind, () => step(1), plain);
    else if (kind === 'pdf') attempt(showPdf)(stage, item, plain);
    else plain();
    if (at > 0) stage.append(iconButton('left', t('previous'), () => step(-1), { class: 'ib nav prev' }));
    if (at >= 0 && at < list.length - 1) stage.append(iconButton('right', t('next'), () => step(1), { class: 'ib nav next' }));
  };
  const step = (direction) => {
    if (direction === 0) { attempt(closeFile)(); return; }
    const list = siblings();
    const next = list[list.findIndex((i) => i.path === item.path) + direction];
    if (!next) return;
    history.replaceState(history.state, '', shareUrl(next.path));
    document.title = next.name + ' — ' + boot.app;
    now.cursor = now.shown.indexOf(next);
    paint();
    show(next);
  };
  /** 表示できない形式のときの画面 */
  const plain = (note = t('no_preview')) => {
    stage.className = `stage k-${kindOf(item)}`;
    stage.replaceChildren(el('div', { class: 'plain' }, el('span', { class: 'pic' }, icon(KIND_ICON[kindOf(item)])),
      el('p', {}, item.name), el('p', { class: 'small' }, `${formatSize(item.size)} · ${note}`),
      el('button', { type: 'button', class: 'btn', onclick: () => act('download') }, icon('download'), t('a_download')),
      canRun('unzip', [item]) && el('button', { type: 'button', class: 'btn tonal', onclick: attempt(async () => { await closeFile(); await unzip(item); }) }, icon('extract'), t('a_unzip'))),
    ...stage.querySelectorAll('.nav'));
  };

  /** 画面の矢印を押すとボタンごと入れ替わってフォーカスが外れるので、ダイアログではなく文書全体で受け取る */
  const onKey = (e) => {
    const from = e.target.closest('.menu, dialog');
    if (currentMenu || frontLayer() !== box || (from && from !== box)) return;
    const key = keyName(e);
    const name = BY_KEY[key];
    const media = $('video, audio', stage);
    if (zoom?.key(key)) e.preventDefault();
    else if ((key === 'ArrowLeft' || key === 'ArrowRight') && document.activeElement !== media) step(key === 'ArrowLeft' ? -1 : 1);
    else if (key === 'Space' && media && document.activeElement !== media && !e.target.closest('button')) { e.preventDefault(); if (media.paused) media.play(); else media.pause(); }
    else if (['download', 'edit', 'info', 'chmod', 'copy_to', 'move_to', 'remove', 'fullscreen', ...COPY_MENU].includes(name) && canRun(name, [item])) { e.preventDefault(); if (!e.repeat) act(name); }
  };
  document.addEventListener('keydown', onKey);
  opened = {
    item,
    leave: () => Promise.resolve(true),
    hide: () => { document.removeEventListener('keydown', onKey); zoom?.stop(); stage.replaceChildren(); opened = null; box.close(); },
  };
  show(item);
}

function showMedia(stage, item, kind, ended, failed) {
  const media = el(kind, { controls: true, autoplay: true, playsinline: true, preload: 'metadata',
    poster: kind === 'video' && item.thumb ? apiUrl('thumb', { path: item.path, size: 'l', v: item.mtime }) : null });
  if (kind === 'audio') media.addEventListener('ended', ended);
  // 全画面の間は動画にフォーカスを置く。← → が「前後のファイル」ではなく、ブラウザー標準のシークになる
  let back;
  media.addEventListener('fullscreenchange', () => {
    if (document.fullscreenElement === media) {
      back = document.activeElement;
      media.focus({ preventScroll: true });
    } else {
      media.blur();
      back?.focus({ preventScroll: true });
    }
  });
  loadFrom(media, item, () => failed(t('no_play')));
  stage.classList.add('k-' + kind);
  stage.append(kind === 'video' ? media : el('div', { class: 'plain' }, el('span', { class: 'pic' }, icon('audio')), el('p', {}, item.name), media));
}

function showImage(stage, item, step, failed, ready) {
  const img = el('img', { alt: item.name, draggable: 'false' });
  const percent = el('output', {}, t('loading'));            // 元の画像を読み込んだら倍率に変わる
  const vector = extOf(item.name) === 'svg';
  const zoom = makeZoom(stage, img, percent, step);
  const useThumb = item.thumb && item.size > boot.previewMin;
  img.hidden = vector || useThumb;                           // 読み込み後に拡大して表示するものは、大きさが決まるまで出さない
  let hopes = useThumb ? 2 : 1;                              // まだ表示できるかもしれない画像の数
  const lost = () => { if (--hopes === 0) failed(); };
  const noPercent = () => { percent.textContent = ''; };     // 元の画像を表示できない形式や、決まった大きさのない SVG
  // 大きな画像は、まず縮小画像を出してから元の画像に差し替える
  if (useThumb) {
    img.addEventListener('error', lost, { once: true });
    img.src = apiUrl('thumb', { path: item.path, size: 'l', v: item.mtime });
  }
  const full = useThumb ? new Image() : img;
  loadFrom(full, item, () => { noPercent(); lost(); }, img);
  if (useThumb) full.addEventListener('load', () => { img.src = full.src; });
  full.addEventListener('load', ready, { once: true });
  img.addEventListener('load', () => {
    const preview = useThumb && img.src !== full.src;
    img.hidden = false;
    img.classList.toggle('alpha', /^(png|gif|webp|svg|avif|ico|apng)$/.test(extOf(item.name)));
    zoom.layout(vector || preview, !preview && !vector);
    if (vector) noPercent();
  });
  stage.classList.add('pan');
  stage.append(img, el('div', { class: 'zoom' },
    iconButton('zoom-out', t('zoom_out'), () => zoom.key('-')), percent,
    iconButton('zoom-in', t('zoom_in'), () => zoom.key('+')),
    iconButton('fit', t('zoom_fit'), () => zoom.key('0'))));
  // 別のファイルに移ったら読み込みをやめ、次の画像に回線を譲る
  return { ...zoom, stop: () => { zoom.stop(); full.removeAttribute('src'); } };
}

/** 画像の拡大と移動 (ホイール・ピンチ・ダブルクリック・ドラッグ・スワイプ)。step(±1) で前後、step(0) で閉じる */
function makeZoom(stage, img, percent, step) {
  const controller = new AbortController();
  const points = new Map();
  let [k, x, y] = [1, 0, 0];                                 // 倍率 (画面に収めた状態が1) と位置
  let [fit, grow, real] = [1, false, false];                 // 収めたときの元画像に対する倍率、拡大してでも収めるか、元画像か
  let [w, h] = [0, 0];                                       // 収めたときの大きさ
  let from = null;
  let touch = false;
  let lastTap = 0;
  const limit = (v, max) => Math.max(-max, Math.min(max, v));
  /** 画素の境目に合わせて、にじまないようにする */
  const snap = (v) => Math.round(v * devicePixelRatio) / devicePixelRatio;
  /** 今の倍率と位置を画面に出す。scale() で伸ばさず、その倍率の大きさで描かせるので、縦や横に長い画像でもぼやけない */
  const apply = () => {
    if (!w) return;                                          // まだ読み込み中。大きさが決まったら layout() から呼ばれる
    const [spaceX, spaceY] = [stage.clientWidth - w * k, stage.clientHeight - h * k];
    x = limit(x, Math.max(0, -spaceX / 2));
    y = limit(y, Math.max(0, -spaceY / 2));
    Object.assign(img.style, { width: w * k + 'px', height: h * k + 'px', transform: `translate(${snap(spaceX / 2 + x)}px, ${snap(spaceY / 2 + y)}px)` });
    stage.classList.toggle('big', k > 1);
    if (real) percent.textContent = Math.round(k * fit * 100) + '%';
  };
  const layout = (newGrow = grow, newReal = real) => {
    [grow, real] = [newGrow, newReal];
    const size = [img.naturalWidth || 300, img.naturalHeight || 300];
    fit = Math.min(stage.clientWidth / size[0], stage.clientHeight / size[1], grow ? Infinity : 1);
    [w, h] = size.map((v) => v * fit);
    img.classList.add('placed');
    apply();
  };
  /** 座標は stage の中心が原点。そこにある部分が動かないように拡大する */
  const zoomAt = (next, px = 0, py = 0) => {
    next = Math.max(1, Math.min(Math.max(8, 8 / fit), next));
    x = px - (px - x) * next / k;
    y = py - (py - y) * next / k;
    k = next;
    apply();
  };
  const local = (e) => {
    const r = stage.getBoundingClientRect();
    return [e.clientX - r.left - r.width / 2, e.clientY - r.top - r.height / 2];
  };
  const flip = (e) => (k > 1 ? zoomAt(1) : zoomAt(Math.max(2.5, 1 / fit), ...local(e)));
  const gesture = () => {
    const all = [...points.values()];
    const mid = [0, 1].map((i) => all.reduce((sum, p) => sum + p[i], 0) / all.length);
    return { mid, size: all.length > 1 ? Math.hypot(all[0][0] - all[1][0], all[0][1] - all[1][1]) || 1 : 1, x, y, k };
  };
  const on = (type, fn, options) => stage.addEventListener(type, fn, { signal: controller.signal, ...options });
  on('wheel', (e) => { e.preventDefault(); zoomAt(k * Math.exp(-e.deltaY * (e.ctrlKey ? 0.01 : 0.002)), ...local(e)); }, { passive: false });
  on('touchmove', (e) => { if (e.cancelable) e.preventDefault(); }, { passive: false });   // 閉じた直後のタップが「惰性スクロールの停止」とみなされないように
  on('dblclick', (e) => { if (!touch && !e.target.closest('button, .zoom')) flip(e); });
  on('pointerdown', (e) => {
    if (e.button || e.target.closest('button, .zoom')) return;
    touch = e.pointerType === 'touch';
    stage.setPointerCapture(e.pointerId);
    points.set(e.pointerId, local(e));
    from = gesture();
  });
  on('pointermove', (e) => {
    if (!points.has(e.pointerId)) return;
    points.set(e.pointerId, local(e));
    const to = gesture();
    k = Math.max(1, Math.min(Math.max(8, 8 / fit), from.k * to.size / from.size));
    x = to.mid[0] - (from.mid[0] - from.x) * k / from.k;
    y = to.mid[1] - (from.mid[1] - from.y) * k / from.k;
    apply();
  });
  const release = (e) => {
    if (!points.has(e.pointerId)) return;
    const [dx, dy] = local(e).map((v, i) => v - from.mid[i]);
    const single = points.size === 1;
    points.delete(e.pointerId);
    if (points.size) { from = gesture(); return; }
    if (!touch || !single || e.type === 'pointercancel') return;
    if (Math.hypot(dx, dy) < 12) {
      if (e.timeStamp - lastTap < 320) { flip(e); lastTap = 0; } else lastTap = e.timeStamp;
    } else if (k === 1 && Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy) * 1.5) {
      step(dx < 0 ? 1 : -1);
    } else if (k === 1 && dy > 110 && dy > Math.abs(dx) * 1.5) {
      step(0);
    }
  };
  on('pointerup', release);
  on('pointercancel', release);
  const observer = new ResizeObserver(() => { if (img.naturalWidth) layout(); });
  observer.observe(stage);
  return {
    layout,
    stop: () => { controller.abort(); observer.disconnect(); },
    key: (key) => {
      const pan = { ArrowLeft: [80, 0], ArrowRight: [-80, 0], ArrowUp: [0, 80], ArrowDown: [0, -80] }[key];
      if (key === '+' || key === '=' || key === ';') zoomAt(k * 1.4);
      else if (key === '-') zoomAt(k / 1.4);
      else if (key === '0') zoomAt(1);
      else if (key === '1' && real) zoomAt(1 / fit);
      else if (pan && k > 1) { x += pan[0]; y += pan[1]; apply(); }
      else return false;
      return true;
    },
  };
}

/* ---- PDF ---- */

const PDFJS = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@6.5.438/';
const PDFJS_HASH = {
  'legacy/build/pdf.min.mjs': 'sha384-8Nzt4NtLKsO5Ksqwrdc+JzLh0297H8590bi0lcBPKcMRxReio/DNZsRsiBMZydqe',
  'legacy/build/pdf.worker.min.mjs': 'sha384-h2OX4gf3I6e1sZFfB/7wpAKzqaygzUba1e7GWT5x1gZqWrNDRIrSERQHlEFPSfu+',
};
const silentHosts = new Set();                               // CORS の許可がなく、確かめられなかったサーバー
/** ブラウザー内蔵の PDF 表示を埋め込めるか (iOS は1ページ目しか表示されない) */
const canEmbedPdf = () => navigator.pdfViewerEnabled && !(/iP(hone|ad|od)/.test(navigator.userAgent) || (MAC && navigator.maxTouchPoints > 1));

async function showPdf(stage, item, failed) {
  const urls = sourcesOf(item);
  let src = urls.pop();
  for (const url of urls) {                                  // iframe は失敗を検知できないので、公開URL が使えるか先に確かめる
    const { host } = new URL(url);
    if (silentHosts.has(host)) continue;
    const res = await fetch(url, { method: 'HEAD', credentials: 'omit', signal: AbortSignal.timeout(4000) }).catch(() => { silentHosts.add(host); });
    if (res?.ok && /pdf/.test(res.headers.get('Content-Type')) && !res.headers.get('X-Frame-Options') && !/frame-ancestors/.test(res.headers.get('Content-Security-Policy'))) { src = url; break; }
  }
  if (opened?.item !== item) return;
  if (canEmbedPdf()) {
    stage.prepend(el('iframe', { src, title: item.name }));
    return;
  }
  try {
    await renderPdf(stage, item, src);
  } catch (e) {
    console.error(e);
    if (opened?.item === item) failed(t('no_pdf'));
  }
}

/** 内蔵の PDF 表示がないスマートフォンなどでは PDF.js を使う。改ざんされていないことをハッシュで確かめてから実行する */
let pdfjs = null;
async function loadPdfJs() {
  const verified = async (file) => {
    const res = await fetch(PDFJS + file, { integrity: PDFJS_HASH[file], credentials: 'omit' });
    return URL.createObjectURL(new Blob([await res.arrayBuffer()], { type: 'text/javascript' }));
  };
  const [main, worker] = await Promise.all(Object.keys(PDFJS_HASH).map(verified));
  const lib = await import(main);
  lib.GlobalWorkerOptions.workerSrc = worker;
  return lib;
}

async function renderPdf(stage, item, url) {
  pdfjs ??= busy(loadPdfJs()).catch((e) => { pdfjs = null; throw e; });
  const lib = await pdfjs;
  const task = lib.getDocument({ url, cMapUrl: PDFJS + 'cmaps/', cMapPacked: true, standardFontDataUrl: PDFJS + 'standard_fonts/', wasmUrl: PDFJS + 'wasm/', useWasm: false, isEvalSupported: false });
  task.onPassword = async (answer, reason) => {
    const text = await promptDialog({ title: item.name, label: t(reason === 1 ? 'zip_password' : 'e_password'), ok: t('ok'), type: 'password', onOk: (v) => v });
    if (text) answer(text); else attempt(closeFile)();
  };
  const pdf = await busy(task.promise);
  if (opened?.item !== item) { task.destroy(); return; }
  const pages = el('div', { class: 'pages', tabindex: '0' });
  stage.prepend(pages);
  const width = Math.min(pages.clientWidth, 1000);
  const ratio = Math.min(devicePixelRatio || 1, 2);
  // 画面の近くにあるページだけを描き、離れたら破棄してメモリを節約する
  const observer = new IntersectionObserver((entries) => {
    for (const { target, isIntersecting } of entries) {
      if (!isIntersecting) { target.width = 0; target.job?.cancel(); target.job = null; continue; }
      attemptQuietly(async () => {
        const page = await pdf.getPage(target.number);
        const scale = width / page.getViewport({ scale: 1 }).width;
        const viewport = page.getViewport({ scale: scale * ratio });
        [target.width, target.height] = [viewport.width, viewport.height];
        target.style.height = viewport.height / ratio + 'px';
        target.job = page.render({ canvas: target, viewport });
        await target.job.promise;
      });
    }
  }, { root: pages, rootMargin: '800px 0px' });
  const size = (await pdf.getPage(1)).getViewport({ scale: 1 });
  for (let n = 1; n <= pdf.numPages; n++) {
    const canvas = el('canvas', { role: 'img', 'aria-label': `${n} / ${pdf.numPages}` });
    canvas.number = n;
    canvas.style.width = width + 'px';
    canvas.style.height = width / size.width * size.height + 'px';
    pages.append(canvas);
    observer.observe(canvas);
  }
}

/* ---- 色分け ----
 * 文法は「モード」の集まりで、モードは [種類, 正規表現, 動作] の並び。先に書いた規則を優先する。
 * 動作は空白区切りで、名前ならそのモードに入り、^ なら1つ戻り、^名前 ならそのモードまで戻る。
 * 種類: c コメント, s 文字列, k キーワード, n 数値, f 関数, v 変数, t タグ, a 属性, m 特殊, p プロパティ
 */
const words = (list) => `\\b(?:${list.trim().replace(/\s+/g, '|')})\\b`;
const NUMBER = String.raw`\b(?:0[xXbBoO][\da-fA-F_]+|\d[\d_]*(?:\.\d+)?(?:[eE][+-]?\d+)?)\w*`;
const DOUBLE = String.raw`"(?:[^"\\]|\\.)*"?`;
const SINGLE = String.raw`'(?:[^'\\]|\\.)*'?`;
const CALL = String.raw`[A-Za-z_$][\w$]*(?=\s*\()`;
const PHP_OPEN = ['m', String.raw`<\?(?:php\b|=)?`, 'php'];
const BLOCK_COMMENT = ['c', String.raw`/\*`, 'comment'];

const GRAMMAR = {
  comment: [['c', String.raw`\*/`, '^'], ['c', String.raw`(?:[^*]|\*(?!/))+`]],
  html: [
    ['c', '<!--', 'htmlComment'], ['m', String.raw`<\?xml.*?\?>|<![A-Za-z][^>]*>?`], PHP_OPEN,
    ['t', String.raw`<script\b`, 'scriptTag'], ['t', String.raw`<style\b`, 'styleTag'], ['t', String.raw`</?[A-Za-z][\w:.-]*`, 'tag'], ['n', String.raw`&#?\w+;`],
  ],
  htmlComment: [['c', '-->', '^'], ['c', '(?:[^-]|-(?!->))+']],
  tag: [['t', '/?>', '^'], PHP_OPEN, ['s', '"', 'double'], ['s', "'", 'single'], ['a', String.raw`[\w:@.#*-]+`]],
  scriptTag: [['t', '/>', '^'], ['t', '>', '^ js'], PHP_OPEN, ['s', '"', 'double'], ['s', "'", 'single'], ['a', String.raw`[\w:@.#*-]+`]],
  styleTag: [['t', '/>', '^'], ['t', '>', '^ css'], PHP_OPEN, ['s', '"', 'double'], ['s', "'", 'single'], ['a', String.raw`[\w:@.#*-]+`]],
  double: [['s', '"', '^'], PHP_OPEN, ['s', String.raw`(?:[^"<\\]|\\.|<(?!\?))+|\\$`]],
  single: [['s', "'", '^'], PHP_OPEN, ['s', String.raw`(?:[^'<\\]|\\.|<(?!\?))+|\\$`]],
  js: [
    ['c', '//.*'], BLOCK_COMMENT, ['t', String.raw`</script`, '^html tag'], PHP_OPEN,
    ['p', String.raw`"(?:[^"\\]|\\.)*"(?=\s*:)`], ['s', DOUBLE], ['s', SINGLE], ['s', '`', 'template'],
    ['m', String.raw`(?<=^\s*|[(,=:[!&|?{};+]\s*|\breturn\s+)/(?![*/])(?:[^/\\[]|\\.|\[(?:[^\]\\]|\\.)*\])+/[a-z]*|^\s*@[\w.]+`],
    ['k', words(`abstract any as async await boolean break case catch class const continue debugger declare default delete do else enum export extends false finally for from function
      get if implements import in instanceof interface keyof let namespace never new null number of package private protected public readonly return satisfies set static string super
      switch symbol this throw true try type typeof undefined unknown var void while with yield required late final dynamic mixin`)],
    ['n', NUMBER], ['f', CALL], ['p', String.raw`(?<=\.)[A-Za-z_$][\w$]*|[A-Za-z_$][\w$]*(?=\s*:(?!:))`], ['', String.raw`[\w$]+`], ['', '{', 'js'], ['', '}', '^'],
  ],
  template: [['s', '`', '^'], ['m', String.raw`\$\{`, 'js'], ['s', String.raw`(?:[^\`\\$]|\\.|\$(?!\{))+|\\$`]],
  css: [
    BLOCK_COMMENT, ['c', String.raw`(?<![:\w])//.*`], ['t', String.raw`</style`, '^html tag'], PHP_OPEN, ['s', DOUBLE], ['s', SINGLE],
    ['k', String.raw`@[\w-]+|!\w+`], ['v', String.raw`--[\w-]+|\$[\w-]+`], ['n', String.raw`#[\da-fA-F]{3,8}\b(?![^;]*\{)|[+-]?(?:\d*\.)?\d+(?:%|[a-zA-Z]+)?`],
    ['p', String.raw`[\w-]+(?=\s*:[^;{]*(?:;|\}|$))`], ['f', String.raw`[\w-]+(?=\()`], ['t', String.raw`(?:[.#&]|::?)[\w-]+|[A-Za-z][\w-]*(?=[^;:]*\{)`], ['', String.raw`[\w-]+`],
  ],
  php: [
    ['m', String.raw`\?>`, '^'], ['c', String.raw`(?://|#(?!\[)).*?(?=\?>|$)`], BLOCK_COMMENT,
    ['s', String.raw`<<<\s*['"]?\w+['"]?`, 'heredoc'], ['s', '"', 'phpDouble'], ['s', "'", 'phpSingle'], ['m', String.raw`#\[[^\]]*\]?`],
    ['v', String.raw`\$\w+`],
    ['k', words(`abstract and array as bool break callable case catch class clone const continue declare default do echo else elseif empty enddeclare endfor endforeach endif endswitch endwhile
      enum exit extends false final finally float fn for foreach function global goto if implements include include_once instanceof insteadof int interface isset iterable list match mixed
      namespace never new null object or parent print private protected public readonly require require_once return self static string switch throw trait true try unset use var void while xor yield`)],
    ['n', NUMBER], ['f', CALL], ['p', String.raw`(?<=->|::)\w+`], ['', String.raw`\w+`],
  ],
  phpDouble: [['s', '"', '^'], ['v', String.raw`\{?\$\w+(?:(?:->|\[)[^\s"}\]]*\]?)?\}?`], ['s', String.raw`(?:[^"\\$]|\\.|\$(?!\w))+|\\$`]],
  phpSingle: [['s', "'", '^'], ['s', String.raw`(?:[^'\\]|\\.)+|\\$`]],
  py: [
    ['c', '#.*'], ['s', String.raw`\b[rbfuRBFU]{0,2}"""|"""`, 'tripleDouble'], ['s', String.raw`\b[rbfuRBFU]{0,2}'''|'''`, 'tripleSingle'], ['s', DOUBLE], ['s', SINGLE],
    ['m', String.raw`^\s*@[\w.]+`],
    ['k', words(`and as assert async await break case class continue def del elif else except False finally for from global if import in is lambda match None nonlocal not or pass raise
      return self True try while with yield`)], ['n', NUMBER], ['f', CALL], ['', String.raw`\w+`],
  ],
  tripleDouble: [['s', '"""', '^'], ['s', String.raw`(?:[^"\\]|\\.|"(?!""))+|\\$`]],
  tripleSingle: [['s', "'''", '^'], ['s', String.raw`(?:[^'\\]|\\.|'(?!''))+|\\$`]],
  script: [                                                  // Ruby, Perl, R など # がコメントの言語
    ['c', '#.*'], ['s', String.raw`<<[~-]?['"]?[A-Z_]\w*['"]?`, 'heredoc'], ['s', DOUBLE], ['s', SINGLE], ['v', String.raw`[$@%]{1,2}\w+|(?<!:):[A-Za-z_]\w*[?!]?`],
    ['k', words(`alias and begin break case class def defined do else elsif end ensure false for foreach function if import in is local module my next nil no not NULL or our package private
      protected public raise redo require rescue retry return self sub super then TRUE FALSE true undef unless until use when while yield`)], ['n', NUMBER], ['f', CALL], ['', String.raw`\w+`],
  ],
  sh: [
    ['c', String.raw`(?<![\w$\\{])#.*`], ['s', String.raw`<<-?\s*['"]?\w+['"]?`, 'heredoc'], ['s', "'", 'raw'], ['s', '"', 'shDouble'], ['v', String.raw`\$(?:\w+|\{[^}]*\}|[@#?$!*-])`],
    ['k', words(`case do done echo elif else esac exit export fi for function if in local read return set shift source then unset until while FROM RUN CMD COPY ADD ENV ARG EXPOSE ENTRYPOINT
      WORKDIR VOLUME USER LABEL param foreach begin process end`)], ['p', String.raw`^\s*[\w.-]+(?=\s*[:+?]?=)`], ['a', String.raw`(?<=\s)--?[A-Za-z][\w-]*`], ['n', NUMBER], ['', String.raw`[\w.-]+`],
  ],
  raw: [['s', "'", '^'], ['s', "[^']+"]],
  shDouble: [['s', '"', '^'], ['v', String.raw`\$(?:\w+|\{[^}]*\})`], ['s', String.raw`(?:[^"\\$]|\\.|\$(?![\w{]))+|\\$`]],
  sql: [
    ['c', '(?:--|#).*'], BLOCK_COMMENT, ['s', "'", 'sqlString'], ['v', '`[^`]*`?|"[^"]*"?|@\\w+'],
    ['k', words(`add all alter and any as asc auto_increment avg begin between bigint blob boolean by cascade case char check collate column commit constraint count create cross current_timestamp
      database date datetime decimal default delete desc describe distinct drop else end engine enum exists explain false float for foreign from full function grant group having if ignore in index
      inner insert int integer interval into is join json key left like limit longtext max mediumtext min not null offset on or order outer primary procedure references rename replace returning revoke
      right rollback select set show smallint sum table temporary text then time timestamp tinyint to transaction trigger true truncate union unique unsigned update use using values varchar view when
      where with`)], ['n', NUMBER], ['f', CALL], ['', String.raw`\w+`],
  ],
  sqlString: [['s', "'(?!')", '^'], ['s', String.raw`(?:[^'\\]|\\.|'')+|\\$`]],
  yaml: [
    ['c', String.raw`(?<=^|\s)#.*`], ['m', String.raw`^(?:---|\.\.\.).*|(?<=^|\s)[&*!][\w!-]+`], ['p', String.raw`(?:"[^"]*"|'[^']*'|[\w./$ -]*[\w./$-])(?=:(?:\s|$))`],
    ['s', DOUBLE], ['s', SINGLE], ['k', words('true false null yes no on off')], ['n', NUMBER], ['', String.raw`[\w./-]+`],
  ],
  ini: [
    ['c', String.raw`^\s*[#;].*`], ['t', String.raw`^\s*\[.*\]\s*$|^\s*</?\w+|>\s*$`], ['p', String.raw`^\s*[\w.-]+(?=\s*=)`], ['k', String.raw`^\s*[A-Za-z]\w*`], ['s', DOUBLE], ['s', SINGLE],
    ['v', String.raw`[$%]\{[^}]*\}|\$\w+`], ['m', String.raw`\[[\w,=:/-]+\]\s*$`], ['n', NUMBER], ['', String.raw`\w+`],
  ],
  md: [
    ['t', '^#{1,6} .*'], ['m', String.raw`^\s*(?:\`\`\`|~~~).*`, 'fence'], ['s', '`[^`]+`'], ['c', String.raw`^\s*>.*|<!--.*?-->`], ['k', String.raw`\*\*[^*]+\*\*|__[^_]+__`],
    ['f', String.raw`!?\[[^\]]*\]\([^)]*\)`], ['n', String.raw`^\s*(?:[-*+]|\d+\.)(?=\s)`], ['t', String.raw`</?\w+[^>]*>`],
  ],
  fence: [['m', String.raw`^\s*(?:\`\`\`|~~~)\s*$`, '^'], ['s', '.+']],
  diff: [['m', String.raw`^(?:diff|index|---|\+\+\+|@@).*`], ['s', String.raw`^\+.*`], ['v', '^-.*']],
  lua: [['c', '--.*'], ['s', DOUBLE], ['s', SINGLE], ['k', words('and break do else elseif end false for function goto if in local nil not or repeat return then true until while')], ['n', NUMBER], ['f', CALL], ['', String.raw`\w+`]],
  clike: [
    ['c', '//.*'], BLOCK_COMMENT, ['m', String.raw`^\s*#\s*\w+.*|#!?\[[^\]]*\]|@\w+`], ['s', '"""', 'tripleDouble'], ['s', DOUBLE], ['s', String.raw`'(?:\\[^']+|[^'\\])'`], ['s', '`[^`]*`?'],
    ['k', words(`abstract as async auto await bool boolean break byte case catch char chan class const constexpr continue data def default defer delegate delete do double else enum explicit export
      extends extern f32 f64 false final finally float fn for foreach friend fun func function go goto guard i32 i64 if impl implements import in inline inout instanceof int interface internal is
      lazy let long loop map match mod module move mut mutable namespace native new nil none null nullptr object operator out override package private protected protocol pub public range readonly
      ref return sealed select self Self short signed sizeof some static str string struct super switch synchronized template this throw throws trait transient true try type typedef typename u8 u32
      u64 union unsafe unsigned use using usize val var virtual void volatile when where while yield`)],
    ['n', NUMBER], ['f', CALL], ['t', String.raw`\b[A-Z]\w*`], ['', String.raw`\w+`],
  ],
};
const IGNORE_CASE = ['html', 'sql'];
const LANGUAGES = {
  html: 'php phtml inc html htm xhtml xml svg xsl rss plist vue svelte tpl twig ejs hbs',
  css: 'css scss sass less',
  js: 'js mjs cjs jsx ts tsx mts json jsonc map webmanifest dart graphql',
  py: 'py', script: 'rb pl pm r jl ex exs', sh: 'sh bash zsh fish ps1 bat cmd dockerfile makefile', sql: 'sql', yaml: 'yml yaml',
  ini: 'ini conf cfg cnf env toml htaccess properties editorconfig gitignore gitattributes', md: 'md markdown', diff: 'diff patch', lua: 'lua',
  clike: 'c h cpp cc hpp cs java kt kts go rs swift scala m proto',
};
const LANGUAGE_OF = {};
for (const [mode, list] of Object.entries(LANGUAGES)) for (const ext of list.split(' ')) LANGUAGE_OF[ext] = mode;

function languageOf(name, text) {
  const known = LANGUAGE_OF[extOf(name)] ?? LANGUAGE_OF[name.toLowerCase()];
  if (known) return known;
  const shebang = /^#!.*?\b(php|node|python|ruby|perl|\w*sh)\b/.exec(text)?.[1];
  return shebang ? { php: 'html', node: 'js', python: 'py', ruby: 'script', perl: 'script' }[shebang] ?? 'sh' : null;
}

const compiled = {};
function compile(mode) {
  compiled[mode] ??= { rules: GRAMMAR[mode], regex: new RegExp(GRAMMAR[mode].map(([, source]) => `(${source})`).join('|'), IGNORE_CASE.includes(mode) ? 'gi' : 'g') };
  return compiled[mode];
}

/** 1行を調べ、部分ごとに emit(種類, 文字列) を呼ぶ。stack は行頭のモードで、行末のモードを返す */
function scanLine(line, stack, emit) {
  let at = 0;
  if (line.length > 5000) { emit?.('', line); return stack; }   // 圧縮された1行の巨大なファイルで固まらないように
  while (at < line.length) {
    const mode = stack[stack.length - 1];
    if (mode.startsWith('heredoc:')) {
      const end = line.trimStart().match(/^\w+/)?.[0] === mode.slice(8);
      if (!end) { emit?.('s', line.slice(at)); return stack; }
      at = line.length - line.trimStart().length + mode.length - 8;
      emit?.('s', line.slice(0, at));
      stack = stack.slice(0, -1);
      continue;
    }
    const { rules, regex } = compile(mode);
    regex.lastIndex = at;
    const match = regex.exec(line);
    if (!match) break;
    if (match.index > at) emit?.('', line.slice(at, match.index));
    const [type, , action] = rules[match.findIndex((g, i) => i > 0 && g !== undefined) - 1];
    if (match[0]) emit?.(type, match[0]);
    at = match.index + match[0].length;
    if (action === 'heredoc') {
      emit?.('', line.slice(at));
      return [...stack, 'heredoc:' + /\w+/.exec(match[0])[0]];
    }
    if (action) stack = change(stack, action);
    else if (!match[0]) { emit?.('', line[at] ?? ''); at++; }
  }
  if (at < line.length) emit?.('', line.slice(at));
  return stack;
}
function change(stack, action) {
  for (const step of action.split(' ')) {
    if (step === '^') stack = stack.length > 1 ? stack.slice(0, -1) : stack;
    else if (step[0] !== '^') stack = [...stack, step];
    else if (stack.includes(step.slice(1))) stack = stack.slice(0, stack.lastIndexOf(step.slice(1)) + 1);
    else return stack;
  }
  return stack;
}

/* ---- エディター ---- */

const toBase64 = (text) => {
  const bytes = new TextEncoder().encode(text);
  let s = '';
  for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
  return btoa(s);
};

/**
 * 透明な文字の <textarea> の下に、色を付けた同じ文字を重ねて表示する。
 * 入力・変換・取り消しはブラウザー標準のまま動き、色付けは見えている行だけなので大きなファイルでも軽い。
 */
function openEditor(file) {
  const { item } = file;
  let { etag, encoding } = file;
  let saved = file.content;
  let lines = [];
  const states = [];                                         // 各行の先頭でのモード。必要になった行まで順に計算する
  const mode = languageOf(item.name, file.content);
  const indent = /^\t/m.test(file.content) ? '\t' : ' '.repeat(Math.min(8, /^( {2,8})\S/m.exec(file.content)?.[1].length ?? 4));
  let wrap = pref.get('wrap', false);
  let changed = false;                                       // 一度でも保存したか

  const area = el('textarea', { spellcheck: 'false', autocapitalize: 'none', autocomplete: 'off', autocorrect: 'off', wrap: 'off', readonly: !file.writable, 'aria-label': item.name });
  const layer = el('pre', { 'aria-hidden': 'true' });
  const nums = el('div', { class: 'nums', 'aria-hidden': 'true' });
  const pane = el('div', { class: 'pane' }, layer, area);
  const code = el('div', { class: 'code' }, nums, pane);
  const position = el('span', {});
  const saveButton = el('button', { type: 'button', class: 'btn', disabled: true, onclick: attempt(() => save()) }, icon('save'), t('save'));
  const wrapButton = el('button', { type: 'button', 'aria-pressed': 'false', onclick: () => { wrap = !wrap; pref.set('wrap', wrap); setWrap(); } }, t('wrap'));
  const info = el('span', {});
  const finder = makeFinder();
  const box = fullScreen('editor', item.name, [
    iconButton('search', t('find'), () => finder.open()),
    item.url && iconButton('globe', t('open_public'), () => window.open(item.url, '_blank', 'noopener')),
    iconButton('more', t('a_more'), (e) => openMenu(menuOf(['new_tab', 'download', null, ...COPY_MENU, null, 'chmod', 'info'], [item]), e.currentTarget)),
    file.writable && saveButton,
  ], finder.bar, code, el('div', { class: 'status' }, position, info, !file.writable && el('span', {}, t('read_only')), wrapButton));

  const dirty = () => area.value !== saved;
  const lineHeight = parseFloat(getComputedStyle(area).lineHeight);
  const PAD = 8;
  area.value = file.content;

  function setWrap() {
    code.classList.toggle('wrap', wrap);
    wrapButton.setAttribute('aria-pressed', wrap);
    wrapButton.textContent = t(wrap ? 'wrap_on' : 'wrap');
    area.setAttribute('wrap', wrap ? 'soft' : 'off');
    paintCode();
  }
  function showInfo() {
    info.textContent = `${encoding} · ${file.eol.toUpperCase()} · ${formatSize(item.size)}`;
  }

  /** 変わった最初の行を探し、その行から先のモードを計算し直す */
  function update() {
    const next = area.value.split('\n');
    let same = 0;
    while (same < lines.length && same < next.length && lines[same] === next[same]) same++;
    lines = next;
    states.length = Math.min(states.length, same + 1);
    paintCode();
    saveButton.disabled = !dirty();
    $('#full-title').textContent = (dirty() ? '● ' : '') + item.name;
  }
  /** 行が多い折り返し表示と、極端に長い行のあるファイルは、色分けせずにそのまま表示する */
  const tooHeavy = () => (wrap && lines.length > 3000) || lines.some((l) => l.length > 20000);

  function stateAt(line) {
    if (!mode) return null;
    states[0] ??= [mode];
    for (let i = states.length - 1; i < line; i++) states[i + 1] = scanLine(lines[i], states[i]);
    return states[line];
  }
  function lineElement(i) {
    const row = el('div', {});
    if (mode) scanLine(lines[i], stateAt(i), (type, text) => row.append(type ? el('span', { class: 't-' + type }, text) : text));
    else row.append(lines[i]);
    if (!lines[i]) row.append('\u200b');
    return row;
  }
  function paintCode() {
    const bare = tooHeavy();
    code.classList.toggle('bare', bare);
    layer.hidden = nums.hidden = bare;
    if (bare) return;
    const all = wrap;
    const first = all ? 0 : Math.max(0, Math.floor(area.scrollTop / lineHeight) - 4);
    const last = all ? lines.length : Math.min(lines.length, first + Math.ceil(area.clientHeight / lineHeight) + 9);
    const current = lineOf(area.selectionStart);
    if (!all || layer.version !== area.value || layer.childElementCount !== lines.length) {
      const part = document.createDocumentFragment();
      for (let i = first; i < last; i++) part.append(lineElement(i));
      layer.replaceChildren(part);
      layer.version = area.value;
    }
    if (all) layer.style.width = area.clientWidth + 'px'; else layer.style.width = '';
    const top = PAD + first * lineHeight - area.scrollTop;
    layer.style.transform = `translate(${-area.scrollLeft}px, ${top}px)`;
    const part = document.createDocumentFragment();
    nums.style.width = String(lines.length).length + 2.5 + 'ch';
    for (let i = first; i < last; i++) {
      const y = all ? layer.children[i].offsetTop : (i - first) * lineHeight;
      if (all && (y + top < -100 || y + top > code.clientHeight)) continue;
      const n = el('div', { class: i === current ? 'now' : null }, String(i + 1));
      n.style.top = y + top + 'px';
      part.append(n);
    }
    nums.replaceChildren(part);
    finder.paint(first, last);
  }

  function lineOf(offset) {
    let i = 0;
    for (let left = offset; i < lines.length - 1 && left > lines[i].length; i++) left -= lines[i].length + 1;
    return i;
  }
  function showPosition() {
    const before = area.value.slice(0, area.selectionStart);
    position.textContent = t('line_col', { line: numberFormat.format(before.split('\n').length), col: before.length - before.lastIndexOf('\n') });
  }
  function goTo(start, end = start) {
    area.setSelectionRange(start, end);
    const line = lineOf(start);
    const y = wrap && layer.children[line] ? layer.children[line].offsetTop : line * lineHeight;
    if (y < area.scrollTop + lineHeight || y > area.scrollTop + area.clientHeight - 3 * lineHeight) area.scrollTop = y - area.clientHeight / 3;
    const column = start - area.value.lastIndexOf('\n', start - 1);
    if (!wrap && (column < 60 || lines[line].length < 80)) area.scrollLeft = 0;
    else if (!wrap) area.scrollLeft = area.scrollWidth * (column / lines.reduce((max, l) => Math.max(max, l.length), 1)) - area.clientWidth / 2;
    showPosition();
    paintCode();
  }

  /** 取り消し (Ctrl+Z) できる形で書き換える */
  function insert(text) {
    if (area.readOnly) return;
    if (area.value.length > 1e6 || !document.execCommand('insertText', false, text)) {
      area.setRangeText(text, area.selectionStart, area.selectionEnd, 'end');
      update();
    }
  }

  let saving = Promise.resolve(true);
  /** 続けて押されても、前の保存が終わってから次を保存する */
  function save(force = false) {
    saving = saving.catch(() => {}).then(() => send(force));
    return saving;
  }
  async function send(force) {
    const text = area.value;
    if (area.readOnly) return false;
    try {
      const r = await busy(post('save', { path: item.path, content_b64: toBase64(text), encoding, eol: file.eol, etag: force ? '' : etag }));
      ({ etag } = r);
      saved = text;
      Object.assign(item, r.items[0]);
      update();
      showInfo();
      changed = true;
      if (r.lint) toast(t('syntax_warning', r.lint), { bad: true, action: [t('show_line'), () => { goTo(lines.slice(0, r.lint.line - 1).join('\n').length + (r.lint.line > 1)); area.focus(); }] });
      else toast(t('saved'));
      return true;
    } catch (e) {
      etag = e.etag ?? etag;                                 // サーバーが元の内容に戻したとき
      if (e.code === 'changed') {
        const choice = await chooseDialog(t('changed_title'), t('e_changed'), [['overwrite', t('changed_overwrite'), 'bad'], ['reload', t('changed_reload')]]);
        if (choice === 'overwrite') return send(true);
        if (choice === 'reload') {
          const fresh = await get('read', { path: item.path });
          const { selectionStart, scrollTop } = area;
          ({ etag, encoding } = fresh);
          saved = area.value = fresh.content;
          area.setSelectionRange(selectionStart, selectionStart);
          area.scrollTop = scrollTop;
          update();
        }
        return false;
      }
      if (e.code === 'encoding' && await confirmDialog(t('encoding_title'), t('e_encoding', { encoding }), t('encoding_utf8'))) {
        encoding = 'UTF-8';
        return send(force);
      }
      if (e.code !== 'encoding') throw e;
      return false;
    }
  }

  /* 検索と置換 */
  function makeFinder() {
    const query = el('input', { type: 'search', placeholder: t('find'), 'aria-label': t('find'), autocapitalize: 'none', autocomplete: 'off', spellcheck: 'false' });
    const replacement = el('input', { type: 'text', placeholder: t('replace_with'), 'aria-label': t('replace_with'), autocapitalize: 'none', autocomplete: 'off', spellcheck: 'false' });
    let exact = false;                                       // 大文字と小文字を区別するか
    const matchCase = el('button', { type: 'button', class: 'ib', 'aria-pressed': 'false', 'aria-label': t('match_case'), title: t('match_case') }, 'Aa');
    const count = el('output', { 'aria-live': 'polite' });
    const button = (label, fn) => el('button', { type: 'button', class: 'btn text', onclick: fn }, label);
    let hits = [];
    let current = -1;
    const bar = el('div', { class: 'find', role: 'search', hidden: true },
      el('div', {}, query, count, iconButton('up', t('previous'), () => move(-1)), iconButton('down', t('next'), () => move(1)),
        matchCase, iconButton('x', t('close'), () => close())),
      file.writable && el('div', {}, replacement, button(t('replace'), replaceOne), button(t('replace_all'), replaceAll)));
    const active = () => !bar.hidden;
    const pattern = () => new RegExp(query.value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), exact ? 'g' : 'gi');
    const collect = () => {
      hits = [];
      if (!query.value) return;
      for (const m of area.value.matchAll(pattern())) {
        hits.push([m.index, m.index + m[0].length]);
        if (hits.length >= 20000) break;
      }
    };
    const label = () => { count.textContent = query.value ? (hits.length ? `${current + 1} / ${numberFormat.format(hits.length)}` : t('no_match')) : ''; };
    const refresh = () => {
      if (!active()) return;
      collect();
      const from = area.selectionStart;
      current = hits.findIndex(([start]) => start >= from);
      if (current < 0 && hits.length) current = 0;
      label();
    };
    const move = (step) => {
      if (!hits.length) return;
      current = (current + step + hits.length) % hits.length;
      goTo(...hits[current]);
      label();
    };
    function replaceOne() {
      if (!hits[current]) return;
      area.setSelectionRange(...hits[current]);
      area.focus();                                          // 取り消しの履歴に残すため、入力欄に戻してから書き換える
      insert(replacement.value);
      refresh();
      move(0);
      replacement.focus();
    }
    function replaceAll() {
      if (!hits.length) return;
      const n = hits.length;
      const text = area.value.replace(pattern(), () => replacement.value);
      area.focus();
      area.select();
      insert(text);
      goTo(0);
      refresh();
      toast(t('replaced', { n }));
    }
    function close() {
      bar.hidden = true;
      hits = [];
      globalThis.CSS.highlights?.clear();
      area.focus();
      paintCode();
    }
    query.addEventListener('input', () => { refresh(); move(0); paintCode(); });
    matchCase.addEventListener('click', () => { exact = !exact; matchCase.ariaPressed = exact; refresh(); move(0); paintCode(); });
    bar.addEventListener('keydown', (e) => {
      if (e.isComposing) return;
      if (e.key === 'Enter' && e.target === query) { e.preventDefault(); move(e.shiftKey ? -1 : 1); }
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
    });
    return {
      bar, refresh, move,
      open: () => {
        const selection = area.value.slice(area.selectionStart, area.selectionEnd);
        bar.hidden = false;
        if (selection && !selection.includes('\n')) query.value = selection;
        query.select();
        query.focus();
        refresh();
        paintCode();
      },
      /** 見えている行の一致部分に色を付ける (CSS Custom Highlight API) */
      paint: (first, last) => {
        if (!globalThis.Highlight) return;
        CSS.highlights.clear();
        if (!active() || !hits.length) return;
        const [all, now1] = [new Highlight(), new Highlight()];
        let offset = lines.slice(0, first).reduce((sum, l) => sum + l.length + 1, 0);
        let h = hits.findIndex(([, end]) => end > offset);
        for (let i = first; i < last && h >= 0 && h < hits.length; i++) {
          const end = offset + lines[i].length;
          while (h < hits.length && hits[h][0] < end) {
            const range = rangeIn(layer.children[i - first], hits[h][0] - offset, Math.min(hits[h][1], end) - offset);
            if (range) (h === current ? now1 : all).add(range);
            if (hits[h][1] > end) break;
            h++;
          }
          offset = end + 1;
        }
        CSS.highlights.set('find', all);
        CSS.highlights.set('found', now1);
      },
    };
  }

  /* 入力 */
  let frame = 0;
  const drawSoon = () => { frame ||= requestAnimationFrame(() => { frame = 0; paintCode(); }); };
  area.addEventListener('input', () => { finder.refresh(); update(); });
  area.addEventListener('scroll', drawSoon, { passive: true });
  area.addEventListener('keydown', (e) => {
    if (e.isComposing) return;
    const { selectionStart: from, selectionEnd: to, value } = area;
    if (e.key === 'Tab' && !e.ctrlKey && !e.altKey && !area.readOnly) {
      e.preventDefault();
      const start = value.lastIndexOf('\n', from - 1) + 1;
      if (!e.shiftKey && !value.slice(from, to).includes('\n')) { insert(indent === '\t' ? '\t' : ' '.repeat(indent.length - (from - start) % indent.length)); return; }
      const block = value.slice(start, to);
      const next = e.shiftKey ? block.replace(new RegExp(`^(?:\t| {1,${indent.length}})`, 'gm'), '') : block.replace(/^(?=.)/gm, indent);
      area.setSelectionRange(start, to);
      insert(next);
      area.setSelectionRange(start, start + next.length);
    } else if (e.key === 'Enter' && !e.ctrlKey && !e.metaKey && !e.shiftKey && !area.readOnly) {
      const line = value.slice(value.lastIndexOf('\n', from - 1) + 1, from);
      const space = /^[ \t]*/.exec(line)[0];
      const deeper = /[{[(]\s*$/.test(line) || (mode === 'py' && /:\s*$/.test(line));
      if (!space && !deeper) return;
      e.preventDefault();
      insert('\n' + space + (deeper ? indent : ''));
      area.scrollTop = Math.max(area.scrollTop, (lineOf(area.selectionStart) + 2) * lineHeight - area.clientHeight);
    }
  });
  const onSelect = () => { if (document.activeElement === area) { showPosition(); drawSoon(); } };
  document.addEventListener('selectionchange', onSelect);
  box.addEventListener('keydown', (e) => {
    if (e.isComposing || e.target.closest('dialog') !== box || currentMenu) return;
    const key = keyName(e);
    const run = {
      'Ctrl+S': attempt(() => save()), 'Ctrl+F': () => finder.open(), 'Ctrl+H': () => finder.open(), F3: () => finder.move(1), 'Shift+F3': () => finder.move(-1),
      'Ctrl+G': () => finder.move(1), 'Ctrl+Shift+G': () => finder.move(-1), 'Alt+Z': () => wrapButton.click(),
    }[key];
    if (run) { e.preventDefault(); run(); }
  });
  const observer = new ResizeObserver(() => { layer.version = null; paintCode(); });
  observer.observe(code);

  opened = {
    item, dirty,
    leave: async () => {
      await saving.catch(() => {});                          // 保存している途中なら、終わるのを待つ
      if (!dirty()) return true;
      const choice = await chooseDialog(t('unsaved_title'), t('unsaved_text', { name: item.name }), [['save', t('save'), ''], ['discard', t('discard'), 'bad']]);
      return choice === 'discard' || (choice === 'save' && save());
    },
    hide: () => {
      observer.disconnect();
      document.removeEventListener('selectionchange', onSelect);
      globalThis.CSS.highlights?.clear();
      opened = null;
      box.close();
      if (changed) reload().catch(() => {});
    },
  };
  update();
  setWrap();
  showInfo();
  area.setSelectionRange(0, 0);
  if (!byTouch) area.focus();
  area.scrollTop = 0;
  showPosition();
}

/** 要素の中の from 文字目から to 文字目までを表す Range */
function rangeIn(element, from, to) {
  const range = new Range();
  const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
  let at = 0;
  let started = false;
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const end = at + node.length;
    if (!started && from < end) { range.setStart(node, from - at); started = true; }
    if (started && to <= end) { range.setEnd(node, to - at); return range; }
    at = end;
  }
  return null;
}

/* ---- ダイアログ ---- */

const check = (name, label, checked, note) => el('label', { class: 'check' }, el('input', { type: 'checkbox', name, checked }), el('span', {}, label, note && el('p', { class: 'small' }, note)));

/** コピー・移動先を選んでもらう。moving のディレクトリ自身は選べない */
async function pickFolder(title, ok, moving) {
  let path = null;
  const list = el('div', { class: 'browse', tabindex: '-1', autofocus: true });
  const place = el('p', { 'aria-live': 'polite' });
  const entry = (name, label, to) => el('button', { type: 'button', onclick: attempt(() => show(to)) }, el('span', { class: 'pic k-dir' }, icon(name)), label);
  let turn = 0;
  const show = async (to) => {
    const mine = ++turn;
    const r = await get('list', { path: to });
    if (mine !== turn) return;
    const dirs = r.items.filter((i) => i.type === 'dir' && (view.hidden || !i.name.startsWith('.')) && !moving.some((m) => m.path === i.path)).sort(COMPARE.name);
    path = r.path;
    place.textContent = t('home') + (path && ' / ' + path.split('/').join(' / '));
    list.replaceChildren(...[path && entry('up', t('a_up'), parentOf(path)), ...dirs.map((d) => entry('folder', d.name, d.path)), !dirs.length && el('p', {}, t('no_folders'))].filter(Boolean));
    if (list.isConnected) list.focus();
  };
  await busy(show(now.path));
  return dialog({
    title, ok, onOk: () => path, body: [place, list],
    extra: el('button', { type: 'button', class: 'btn text', onclick: attempt(async () => {
      const r = await promptDialog({ title: t('a_mkdir'), label: t('name'), ok: t('create'), onOk: (name) => post('mkdir', { path: joinPath(path, name) }) });
      if (r) await show(r.items[0].path);
    }) }, t('a_mkdir')),
  });
}

async function chmodDialog(items) {
  const start = items[0].mode.padStart(4, '0');
  const octal = el('input', { name: 'mode', value: start.replace(/^0/, ''), inputmode: 'numeric', pattern: '[0-7]{3,4}', maxlength: 4, required: true, autocomplete: 'off' });
  const boxes = [];
  const [who, what] = [['owner', 'group', 'others'], ['read', 'write', 'execute']];
  const table = el('table', { class: 'perm' },
    el('thead', {}, el('tr', {}, el('td', {}), what.map((w) => el('th', { scope: 'col' }, t(w))))),
    el('tbody', {}, who.map((p, row) => el('tr', {}, el('th', { scope: 'row' }, t(p)), what.map((w, column) => {
      const box = el('input', { type: 'checkbox', 'aria-label': `${t(p)}: ${t(w)}`, onchange: () => {
        const digits = [0, 1, 2].map((r) => [4, 2, 1].reduce((sum, bit, c) => sum + (boxes[r * 3 + c].checked ? bit : 0), 0));
        octal.value = (octal.value.length === 4 ? octal.value[0] : '') + digits.join('');
        suggest();
      } });
      boxes[row * 3 + column] = box;
      return el('td', {}, el('label', {}, box));
    })))));
  const fromOctal = () => {
    if (/^[0-7]{3,4}$/.test(octal.value)) octal.value.slice(-3).split('').forEach((d, row) => [4, 2, 1].forEach((bit, c) => { boxes[row * 3 + c].checked = (d & bit) > 0; }));
  };
  let chosen = false;
  const target = el('select', { name: 'target', 'aria-label': t('apply_to'), onchange: () => { chosen = true; } }, ['all', 'files', 'dirs'].map((v) => el('option', { value: v }, t('apply_' + v))));
  /** 644 のように実行の権限がない値をディレクトリに付けると、中を開けなくなる。選び直さない限り、ファイルだけを対象にする */
  const suggest = () => { if (!chosen) target.value = /[1357]/.test(octal.value.slice(-3)) ? 'all' : 'files'; };
  octal.addEventListener('input', () => { fromOctal(); suggest(); });
  fromOctal();
  suggest();
  const done = await dialog({
    title: t('a_chmod'), ok: t('change'),
    body: [el('p', {}, one(items) ? items[0].name : t('selected', { n: items.length })), table, el('label', { class: 'field' }, t('octal'), octal),
      items.some((i) => i.type === 'dir') && el('div', { class: 'box' }, check('recursive', t('recursive'), false), el('div', { class: 'field' }, target))],
    onOk: (f) => runJob('chmod', { paths: paths(items), mode: f.mode.value, recursive: f.recursive?.checked ?? false, target: target.value }, t('changing')),
  });
  if (done) await reload();
}

async function infoDialog([target]) {
  const { item } = await busy(get('info', { path: target.path }));
  const mode = parseInt(item.mode, 8);
  const letters = [...'rwxrwxrwx'].map((c, i) => (mode & (256 >> i) ? c : '-')).join('');
  const row = (label, value, copy) => value && [el('dt', {}, t(label)), el('dd', {}, el('span', {}, value), copy && iconButton('copy', `${t('a_copy')}: ${t(label)}`, attempt(() => copyText(value))))];
  const kind = kindOf(item);
  const pic = el('span', { class: 'pic' }, icon(KIND_ICON[kind]));
  if (item.thumb) pic.append(thumbnail(item));
  await dialog({
    title: item.name || t('home'),
    body: [el('dl', { class: 'props' },
      row('c_type', item.type === 'dir' ? t('folder') : item.mime),
      row('c_size', item.type === 'dir' ? (item.partial ? '≥ ' : '') + formatSize(item.size) : `${formatSize(item.size)} (${numberFormat.format(item.size)} B)`),
      item.type === 'dir' && row('contents', t('contents_count', { files: numberFormat.format(item.files), dirs: numberFormat.format(item.dirs) })),
      item.width && row('dimensions', `${item.width} × ${item.height}`),
      row('c_mtime', formatDate(item.mtime)),
      row('c_mode', `${item.mode} (${letters})`),
      row('owner_group', `${item.owner} : ${item.group}`),
      row('public_url', item.url, true),
      row('share_url', shareUrl(item.path), true),
      row('rel_path', item.path || '.', true),
      row('abs_path', item.abs, true))],
  });
}

async function settingsDialog() {
  const { settings } = boot;
  const run = (action, body, done) => attempt(async () => { done(await busy(post(action, body))); });
  const r = await dialog({
    title: t('a_settings'), ok: t('save'),
    body: [
      el('h3', {}, t('public_url')),
      check('https', t('set_https'), settings.https, t('set_https_note')),
      check('subdomain', t('set_subdomain'), settings.subdomain, 'example.com/public_html/sub/ → https://sub.example.com/'),
      check('direct', t('set_direct'), settings.direct, t('set_direct_note')),
      el('h3', {}, t('display')),
      check('hidden', t('set_hidden'), view.hidden),
      el('h3', {}, t('maintenance')),
      el('div', { class: 'choices' },
        el('button', { type: 'button', class: 'btn tonal', onclick: () => runAction('password') }, icon('key'), t('a_password')),
        el('button', { type: 'button', class: 'btn tonal', onclick: run('htaccess', {}, (x) => toast(t('htaccess_' + x.status), { bad: x.status === 'readonly' || x.status === 'reverted' })) }, icon('reload'), t('set_htaccess')),
        el('button', { type: 'button', class: 'btn tonal', onclick: run('settings', { ...settings, clear_thumbs: true }, () => { toast(t('thumbs_cleared')); }) }, icon('image'), t('set_thumbs'))),
    ],
    onOk: (f) => {
      view.hidden = f.hidden.checked;
      pref.set('hidden', view.hidden);
      return post('settings', { https: f.https.checked, subdomain: f.subdomain.checked, direct: f.direct.checked });
    },
  });
  if (!r) return;
  boot.settings = r.settings;
  await reload();
}

async function passwordDialog() {
  if (boot.noStorage) {        // 入力してもらっても保存できないので、直し方だけを出す
    return dialog({ title: t('a_password'), body: [el('p', {}, t('e_no_storage', boot.noStorage)), boot.noStorage.edit && el('p', {}, t('edit_password'))] });
  }
  const field = (name, label, type, autocomplete, extra = {}) => el('label', { class: 'field' }, label, el('input', { name, type, autocomplete, required: true, ...extra }));
  const r = await dialog({
    title: t('a_password'), ok: t('change'),
    body: [
      field('user', t('user'), 'text', 'username', { value: boot.user, autocapitalize: 'none', spellcheck: 'false' }),
      field('current', t('current_password'), 'password', 'current-password', { autofocus: true }),
      field('password', t('new_password'), 'password', 'new-password', { minlength: 8 }),
      field('again', t('new_password_again'), 'password', 'new-password'),
    ],
    onOk: async (f) => {
      if (f.password.value !== f.again.value) throw new ApiError({ code: 'mismatch' });
      const result = await post('password', { user: f.user.value, current: f.current.value, password: f.password.value });
      csrf = result.csrf ?? csrf;
      boot.user = f.user.value.trim();
      boot.weak = result.weak;
      return true;
    },
  });
  if (!r) return;
  $('#weak').hidden = !boot.weak;
  toast(t('password_changed'));
}

function keysDialog() {
  const line = (key, label) => el('div', {}, el('span', {}, label), el('kbd', {}, showKey(key)));
  const section = (title, list) => [el('h3', {}, title), el('div', { class: 'keys' }, list)];
  const names = Object.keys(ACTIONS).filter((n) => ACTIONS[n].key && n !== 'clear');
  return dialog({
    title: t('a_keys'), wide: true,
    body: [
      section(t('keys_move'), [line('↑ ↓ ← →', t('key_move')), line('Shift+↑ ↓', t('key_extend')), line('Space', t('key_toggle')), line('Home / End', t('key_ends')), line('Escape', t('a_clear'))]),
      section(t('keys_actions'), names.map((n) => line(ACTIONS[n].key, t('a_' + n)))),
      section(t('keys_viewer'), [line('← →', t('key_step')), line('+ / −', t('key_zoom')), line('0', t('zoom_fit')), line('Space', t('key_play')), line('F', t('key_video'))]),
      section(t('keys_editor'), [line('Ctrl+S', t('save')), line('Ctrl+F', t('find')), line('Alt+Z', t('wrap')), line('Tab / Shift+Tab', t('key_indent'))]),
    ],
  });
}

/* ---- API の使い方 ---- */

/** 実際の URL とユーザー名を埋め込んだ、そのまま貼り付けて使える例を作る */
function apiSamples() {
  const user = `${boot.user}:${boot.weak ? 'myakumyaku' : 'PASSWORD'}`;
  const [name, password] = user.split(':');
  const quote = (s) => (/^[\w.:@-]+$/.test(s) ? s : `'${s.replace(/'/g, "'\\''")}'`);
  const enc = (s) => encodeURIComponent(s).replace(/%2F/g, '/').replace(/[!'()*]/g, (c) => '%' + c.charCodeAt(0).toString(16));   // 引用符の中で意味を持つ文字も残さない
  const at = (file) => joinPath(now.path, file);
  const api = BASE.endsWith('/') ? BASE + boot.script : BASE;
  const url = (action, query = {}) => `${api}?api=${action}` + Object.entries(query).map(([k, v]) => `&${k}=${enc(v)}`).join('');
  const form = (body) => Object.entries(body).flatMap(([k, v]) => (Array.isArray(v) ? v.map((x) => `${k}[]=${enc(x)}`) : [`${k}=${enc(String(v))}`]));

  // [見出し, 操作, メソッド, 引数]
  const calls = [
    ['api_list', 'list', 'GET', { path: now.path }],
    ['api_search', 'search', 'GET', { path: now.path, q: 'photo' }],
    ['api_info', 'info', 'GET', { path: at('photo.jpg') }],
    ['api_delete', 'delete', 'DELETE', { path: at('photo.jpg') }],
    ['api_batch', 'delete', 'POST', { paths: [at('a.jpg'), at('b.jpg')] }],
    ['api_mkdir', 'mkdir', 'POST', { path: at('new') }],
    ['api_create', 'create', 'POST', { path: at('memo.txt'), content: 'Hello' }],
    ['api_rename', 'rename', 'POST', { path: at('memo.txt'), name: 'note.txt' }],
    ['api_copy', 'copy', 'POST', { path: at('photo.jpg'), to: at('new') }],
    ['api_move', 'move', 'POST', { path: at('photo.jpg'), to: at('new') }],
    ['api_zip', 'zip', 'POST', { paths: [at('photo.jpg'), at('new')], name: 'backup.zip' }],
    ['api_unzip', 'unzip', 'POST', { path: at('backup.zip'), to: at('restored') }],
    ['api_chmod', 'chmod', 'POST', { path: at('new'), mode: '755', recursive: '1', target: 'dirs' }],
  ];
  const curl = `curl -u ${quote(user)}`;
  const wget = `wget -qO- --auth-no-challenge --user=${quote(name)} --password=${quote(password)}`;
  const ps = `$h = @{ Authorization = 'Basic ' + [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('${user.replace(/'/g, "''")}')) }\n`;
  const iwr = 'Invoke-WebRequest -UseBasicParsing -Headers $h';
  const js = `const headers = { Authorization: 'Basic ' + btoa('${user.replace(/['\\]/g, '\\$&')}') };\n`;
  const simple = {
    curl: (action, method, body) => (method === 'POST' ? `${curl} ${form(body).map((f) => `-d "${f}"`).join(' ')} "${url(action)}"` : `${curl} ${method === 'GET' ? '' : `-X ${method} `}"${url(action, body)}"`),
    wget: (action, method, body) => (method === 'POST' ? `${wget} --post-data="${form(body).join('&')}" "${url(action)}"` : `${wget} ${method === 'GET' ? '' : `--method=${method} `}"${url(action, body)}"`),
    powershell: (action, method, body) => ps + (method === 'POST' ? `${iwr} -Method Post -ContentType 'application/json; charset=utf-8' -Body '${JSON.stringify(body).replace(/'/g, "''")}' "${url(action)}"`
      : method === 'GET' ? `(${iwr} "${url(action, body)}").Content` : `${iwr} -Method Delete "${url(action, body)}"`),
    fetch: (action, method, body) => js + (method === 'POST'
      ? `const res = await fetch('${url(action)}', {\n  method: 'POST',\n  headers: { ...headers, 'Content-Type': 'application/json' },\n  body: JSON.stringify(${JSON.stringify(body)}),\n});`
      : `const res = await fetch('${url(action, body)}', { ${method === 'GET' ? '' : `method: '${method}', `}headers });`) + '\nconsole.log(await res.json());',
  };
  const put = url('upload', { path: at('photo.jpg') });
  const big = url('upload', { path: at('big.mp4') });
  const file = url('download', { path: at('photo.jpg') });
  const dir = url('upload', { path: now.path });
  const pair = [at('photo.jpg'), at('new')];
  // 途中から再開する例では、更新日時も送る。名前と大きさだけだと、中断した後に中身を変えたファイルが、前の続きとしてつながってしまう。
  // 最初の問い合わせに失敗したら止める。パスワードを間違えたまま繰り返すと、ログインを制限されてしまう
  const resume = (ask, send) => `F=big.mp4; S=$(($(wc -c < $F))); URL="${big}&total=$S&mtime=$(date -r $F +%s)"\noffset() { sed -n 's/.*"offset": *\\([0-9]*\\).*/\\1/p'; }\nN=$(${ask} "$URL" | offset)\n`
    + `while [ "\${N:?login or connection failed}" -lt $S ]; do\n  ${send}\n  [ "$M" ] && N=$M || sleep 3\ndone`;
  const special = {
    curl: [
      ['api_upload', `${curl} -T photo.jpg "${put}"`],
      ['api_multipart', `${curl} -F "file[]=@a.jpg" -F "file[]=@b.jpg" "${dir}"`],
      ['api_resume', resume(`${curl} -s`, `M=$(tail -c +$((N + 1)) $F | head -c 8388608 | ${curl} -s -X PUT -H "Content-Type: application/octet-stream" --data-binary @- "$URL&offset=$N" | offset)`)],
      ['api_download', `${curl} -C - -o photo.jpg "${file}"`],
      ['api_download_zip', `${curl} -o files.zip ${form({ paths: pair }).map((f) => `-d "${f}"`).join(' ')} "${url('download')}"`],
    ],
    wget: [
      ['api_upload', `${wget} --method=PUT --body-file=photo.jpg "${put}"`],
      ['api_multipart', `for f in *.jpg; do ${wget} --method=PUT --body-file="$f" "${url('upload', { path: '' })}${now.path && enc(now.path) + '/'}$f"; done`],
      ['api_resume', resume(wget, `tail -c +$((N + 1)) $F | head -c 8388608 > $F.part\n  M=$(${wget} --content-on-error --method=PUT --body-file=$F.part "$URL&offset=$N" | offset)`) + '; rm -f $F.part'],
      ['api_download', `${wget.replace('-qO- ', '-c -O photo.jpg ')} "${file}"`],
      ['api_download_zip', `${wget.replace('-qO- ', '-O files.zip ')} --post-data="${form({ paths: pair }).join('&')}" "${url('download')}"`],
    ],
    powershell: [
      ['api_upload', `${ps}${iwr} -Method Put -InFile photo.jpg "${put}"`],
      ['api_multipart', `${ps}# PowerShell 7+\n${iwr} -Method Post -Form @{ 'file[]' = Get-Item a.jpg, b.jpg } "${dir}"`],
      ['api_resume', `${ps}$f = [IO.File]::OpenRead((Resolve-Path big.mp4)); $url = "${big}&total=$($f.Length)&mtime=$(([DateTimeOffset](Get-Item big.mp4).LastWriteTimeUtc).ToUnixTimeSeconds())"\n$n = (Invoke-RestMethod -Headers $h $url).offset\nwhile ($n -lt $f.Length) {\n  $b = New-Object byte[] ([Math]::Min(8MB, $f.Length - $n))\n  [void]$f.Seek($n, 'Begin'); [void]$f.Read($b, 0, $b.Length)\n  try { $n = (Invoke-RestMethod -Headers $h -Method Put -Body $b "$url&offset=$n").offset } catch { $_; break }\n}\n$f.Close()`],
      ['api_download', `${ps}${iwr} -OutFile photo.jpg "${file}"`],
      ['api_download_zip', `${ps}${iwr} -Method Post -ContentType 'application/json; charset=utf-8' -Body '${JSON.stringify({ paths: pair }).replace(/'/g, "''")}' -OutFile files.zip "${url('download')}"`],
    ],
    fetch: [
      ['api_upload', `${js}const [file] = document.querySelector('input[type=file]').files;\nconst res = await fetch('${put}', { method: 'PUT', headers, body: file });\nconsole.log(await res.json());`],
      ['api_multipart', `${js}const body = new FormData();\nfor (const file of document.querySelector('input[type=file]').files) body.append('file[]', file);\nconst res = await fetch('${dir}', { method: 'POST', headers, body });\nconsole.log(await res.json());`],
      ['api_resume', `${js}const [file] = document.querySelector('input[type=file]').files;\nconst url = \`${big}&total=\${file.size}&mtime=\${Math.floor(file.lastModified / 1000)}\`;\nlet { offset } = await (await fetch(url, { headers })).json();\nwhile (offset < file.size) {\n  const body = file.slice(offset, offset + 8 * 1024 * 1024);\n  ({ offset } = await (await fetch(\`\${url}&offset=\${offset}\`, { method: 'PUT', headers, body })).json());\n}`],
      ['api_download', `${js}const res = await fetch('${file}', { headers });\nconst blob = await res.blob();`],
      ['api_download_zip', `${js}const res = await fetch('${url('download')}', {\n  method: 'POST',\n  headers: { ...headers, 'Content-Type': 'application/json' },\n  body: JSON.stringify(${JSON.stringify({ paths: pair })}),\n});\nconst blob = await res.blob();`],
    ],
  };
  const tools = ['curl', 'wget', 'powershell', 'fetch'];
  return Object.fromEntries(tools.map((tool) => [tool, [
    ...calls.slice(0, 1).map(([label, ...call]) => [label, simple[tool](...call)]), ...special[tool], ...calls.slice(1).map(([label, ...call]) => [label, simple[tool](...call)]),
  ]]));
}

function apiDialog() {
  const samples = apiSamples();
  const labels = { curl: 'curl', wget: 'wget', powershell: 'Invoke-WebRequest', fetch: 'fetch API' };
  const list = el('div', { id: 'samples', role: 'tabpanel' });
  const tabs = Object.keys(labels).map((tool) => el('button', { type: 'button', role: 'tab', id: 'tab-' + tool, 'aria-controls': 'samples', onclick: () => show(tool) }, labels[tool]));
  const show = (tool) => {
    pref.set('api', tool);
    tabs.forEach((tab) => { const on = tab.id === 'tab-' + tool; tab.setAttribute('aria-selected', on); tab.tabIndex = on ? 0 : -1; });
    list.setAttribute('aria-labelledby', 'tab-' + tool);
    list.replaceChildren(...samples[tool].map(([label, code]) => el('section', { class: 'sample' },
      el('header', {}, el('span', {}, t(label)), iconButton('copy', `${t('a_copy')}: ${t(label)}`, attempt(() => copyText(code)))), el('pre', { tabindex: '0', 'aria-label': t(label) }, code))));
    list.parentElement?.scrollTo(0, 0);
  };
  const bar = el('div', { class: 'tabs', role: 'tablist', 'aria-label': t('a_api') }, tabs);
  bar.addEventListener('keydown', (e) => {
    const step = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
    if (!step) return;
    const next = tabs[(tabs.indexOf(document.activeElement) + step + tabs.length) % tabs.length];
    next.click();
    next.focus();
  });
  show(pref.get('api', 'curl') in samples ? pref.get('api', 'curl') : 'curl');
  return dialog({ title: t('a_api'), wide: true, body: [el('p', {}, t('api_lead')), bar, list] });
}

/* ---- 起動 ---- */

let installPrompt = null;
addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); installPrompt = e; });
addEventListener('beforeunload', (e) => { if (up.running || up.list.some((u) => u.state === 'wait') || opened?.dirty?.()) e.preventDefault(); });
$('#search').addEventListener('submit', (e) => { e.preventDefault(); searchSoon(0); });
$('#q').addEventListener('input', () => searchSoon(400));

showList(boot.list);
history.replaceState(history.state, '', shareUrl(boot.open?.path ?? boot.list.path));
if (boot.error) showError(new ApiError(boot.error));
if (boot.open) attempt(openFile)(boot.open, { push: false });
})();
JAVASCRIPT;

/* ============================================================================
 * 17. 実行
 * ========================================================================= */

function main(): void
{
    if (PHP_VERSION_ID < 80300) {
        http_response_code(500);
        exit(APP_NAME . ' requires PHP 8.3 or later. (current: ' . PHP_VERSION . ')');
    }
    startup_warning();
    error_reporting(E_ALL);
    try_call('ini_set', 'display_errors', '0');      // 警告が JSON やダウンロードに混ざるのを防ぐ
    try_call('ini_set', 'zlib.output_compression', '0');
    umask(0022);
    @setlocale(LC_CTYPE, 'C.UTF-8', 'C.utf8', 'en_US.UTF-8', 'ja_JP.UTF-8');
    header_remove('X-Powered-By');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: *, Authorization');   // Authorization は「*」に含まれないため明示する
    header('Access-Control-Allow-Methods: *');
    header('Access-Control-Expose-Headers: *');
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400');
    if (method() === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    $isApi = isset($_GET['api']);
    try {
        if ($isApi) {
            api(is_string($_GET['api']) ? $_GET['api'] : '');
        }
        page();
    } catch (ApiError $e) {
        $error = ['code' => $e->id, 'message' => $e->getMessage()] + $e->extra;
        $status = $e->status;
    } catch (\Throwable $e) {
        try_call('error_log', APP_NAME . ': ' . $e);
        $error = ['code' => 'server', 'message' => 'Internal error: ' . ($e instanceof \RuntimeException ? $e->getMessage() : get_class($e))];
        $status = 500;
    }
    if ($isApi) {
        respond(['ok' => false, 'error' => $error], $status);
    }
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    send_body(error_text($error) . "\n");
}

main();
