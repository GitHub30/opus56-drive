# HomeDrive

`index.php` を 1 つ置くだけで使える、サーバーのファイル管理アプリです。パソコンやスマートフォンのブラウザーから、Google ドライブのような画面でホームディレクトリのファイルを操作できます。

<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://github30.github.io/opus56-drive/qiita/dark.png">
    <img src="https://github30.github.io/opus56-drive/qiita/grid.png" alt="写真のサムネイルが並ぶ HomeDrive の画面">
  </picture>
</p>

- **[デプロイ手順](#デプロイ手順)**：[共用サーバー](#共用サーバーに置くブラウザーだけ)｜[SSH](#ssh-で置く)｜[VPS](#vps-に置くubuntu-2404)｜[パソコンで試す](#パソコンで試す)
- **使い始めてから**：[設定](#設定)｜[更新](#更新)｜[パスワードを忘れたとき](#パスワードを忘れたとき)｜[アンインストール](#アンインストール)｜[API](#api)｜[困ったとき](#困ったとき)｜[セキュリティ](#セキュリティ)

## できること

- **大きなファイルを送る**：最大 8 MB ずつに分けて送るので、PHP の `upload_max_filesize` を超えるファイルも送れます。途中で切れても、同じファイルを選び直せば続きから再開します。送っている間は、速さと残り時間の目安が出ます。
- **開く**：画像・動画・音楽・PDF・テキストをその場で表示します。
- **編集する**：テキストやコードを色分けして表示し、検索と置換もできます。
- **整理する**：コピー、移動、名前の変更、削除、パーミッションの変更、ZIP への圧縮、ZIP・tar の解凍ができます。削除したものは元に戻せません。
- **共有する**：公開 URL、このアプリで開く URL（ログインが必要）、ファイル名、相対パス、絶対パスをコピーできます。
- **自動化する**：curl などから呼べる API があります。

スマートフォンとダークモードに対応しています。表示言語は日本語・英語・中国語・韓国語・ベトナム語です。

<p>
  <img src="https://github30.github.io/opus56-drive/qiita/sp-list.png" width="25%" alt="スマートフォンでの一覧">
  <img src="https://github30.github.io/opus56-drive/qiita/sp-grid.png" width="25%" alt="スマートフォンでのサムネイル表示">
  <img src="https://github30.github.io/opus56-drive/qiita/sp-image.png" width="25%" alt="スマートフォンでの画像表示">
</p>

## 必要なもの

- **PHP 8.3 以上**が動く Web サーバー（Apache、nginx など）
- **HTTPS**（パスワードを守るため）

データベースや Composer は要りません。次の拡張は、なくても動きますが、あるとできることが増えます。

| 拡張・コマンド | 使いみち |
|:--|:--|
| zip | ZIP の解凍 |
| mbstring | Shift_JIS など、UTF-8 以外のテキストの編集 |
| gd、ffmpeg | 画像と動画のサムネイルをサーバーで作る（なければブラウザーが作ります） |
| Imagick | HEIC・TIFF のサムネイル |
| intl | 全角と半角を区別しない検索 |
| bz2 | `.tar.bz2` の解凍 |
| curl | `.htaccess` を変えたあと、サイトが開けるかを自動で確かめる |

## デプロイ手順

> [!IMPORTANT]
> 最初のユーザー名は `admin`、パスワードは `myakumyaku` です。この README で公開しているので、**置いたらすぐに変更してください**。変更するまでは、URL を知った人なら誰でもサーバーのファイルを操作できます。

### 共用サーバーに置く（ブラウザーだけ）

エックスサーバーの例です。ほかの共用サーバーでも、PHP を 8.3 以上にして公開フォルダー（`public_html` や `www` など）に置けば使えます。

1. **ファイルを用意する**\
   [`index.php`](index.php) を開き、右上のダウンロードボタン（下向きの矢印）で保存します。
2. **PHP を 8.3 以上にする**\
   サーバーパネルの「PHP Ver.切替」で、ドメインの右側にあるペンのアイコンを押し、バージョンを選んで「設定する」を押します（[公式マニュアル](https://www.xserver.ne.jp/manual/man_program_php_ver.php)）。同じドメインの WordPress などにも影響するので、対応しているか先に確認してください。
3. **HTTPS を使えるようにする**\
   サーバーパネルの「SSL設定」で、ドメインを ON にします。反映まで最大 1 時間ほどかかります（[公式マニュアル](https://www.xserver.ne.jp/manual/man_server_ssl.php)）。
4. **アップロードする**\
   「ファイル管理」で `ドメイン名/public_html` を開き、「新規フォルダ」で `drive` を作ります。その中に「アップロード」で `index.php` を入れます（[公式マニュアル](https://www.xserver.ne.jp/manual/man_tool_file.php)）。FTP ソフトを使っても構いません。
5. **ログインする**\
   `https://ドメイン名/drive/` を開き、`admin` と `myakumyaku` でログインします。
6. **パスワードを変更する**\
   画面の上に出る「初期パスワードのままです」の「変更する」を押し、8 文字以上のパスワードに変えます。ユーザー名も一緒に変えられます。

これで完了です。`.htaccess` は、最初に開いたときに自動で作られます。

> [!TIP]
> 初期パスワードのまま公開したくないときは、アップロードする前に `index.php` をテキストエディターで開き、先頭のほうにある `LOGIN_PASSWORD` を書き換えておきます。文字コードは UTF-8（BOM なし）のまま保存してください。BOM が付くと動きません。

### SSH で置く

サーバーにログインして、次を実行します。`example.com` は自分のドメインに置き換えてください。エックスサーバーで SSH を使う方法は[公式マニュアル](https://www.xserver.ne.jp/manual/man_server_ssh.php)にあります。

```bash
mkdir -p ~/example.com/public_html/drive
cd ~/example.com/public_html/drive
curl -fLO https://raw.githubusercontent.com/GitHub30/opus56-drive/HEAD/index.php
```

続けて `https://example.com/drive/` を開き、上の手順 5 と 6 のとおりにパスワードを変更します。

### VPS に置く（Ubuntu 24.04）

VPS では PHP が `www-data` というユーザーで動くので、**管理するフォルダーと設定の保存先を必ず指定します**。指定しないと、PHP が書き込める場所がないため、アップロードもパスワードの変更もできません。

1. Web サーバーと PHP を入れます。

   Apache の場合：

   ```bash
   sudo apt update
   sudo apt install -y apache2 libapache2-mod-php php-curl php-gd php-intl php-mbstring php-zip
   ```

   nginx の場合：

   ```bash
   sudo apt update
   sudo apt install -y nginx php-fpm php-curl php-gd php-intl php-mbstring php-zip
   ```

2. 管理するフォルダー `/srv/files` と、設定の保存先 `/var/lib/homedrive` を作ります。

   ```bash
   sudo install -d -o www-data -g www-data /srv/files
   sudo install -d -o www-data -g www-data -m 700 /var/lib/homedrive
   ```

3. `index.php` をダウンロードします。

   ```bash
   curl -fLO https://raw.githubusercontent.com/GitHub30/opus56-drive/HEAD/index.php
   ```

   エディターで開き、先頭のほうにある次の 3 行を書き換えます。

   ```php
   const LOGIN_PASSWORD = '長いパスワード';
   const ROOT_DIR       = '/srv/files';
   const DATA_DIR       = '/var/lib/homedrive';
   ```

4. 公開フォルダーに置きます。

   ```bash
   sudo install -D -g www-data -m 640 index.php /var/www/html/drive/index.php
   ```

5. nginx の場合だけ、`/etc/nginx/sites-available/default` の `server { }` の中に次を書き足します。

   ```nginx
   client_max_body_size 16m;

   location = /drive/ {
       rewrite ^ /drive/index.php last;
   }
   location ~ \.php(/|$) {
       include snippets/fastcgi-php.conf;
       fastcgi_pass unix:/run/php/php8.3-fpm.sock;
   }
   ```

   書き足したら読み込み直します。

   ```bash
   sudo nginx -t && sudo systemctl reload nginx
   ```

6. [Certbot](https://certbot.eff.org/) などで HTTPS を有効にし、`https://ドメイン名/drive/` を開いてログインします。nginx では、先に手順 5 のファイルの `server_name` を自分のドメインに変えておきます。

### パソコンで試す

PHP 8.3 以上が入っていれば、PHP の内蔵サーバーで試せます。

```bash
curl -fLO https://raw.githubusercontent.com/GitHub30/opus56-drive/HEAD/index.php
php -S localhost:8000
```

`http://localhost:8000/` を開くと、**自分のホームディレクトリ**が表示されます。削除したファイルは元に戻せないので、試すだけなら `ROOT_DIR` に練習用のフォルダーを指定してください。

## 設定

`index.php` の先頭にまとまっています。環境変数は使いません。ファイル名は `index.php` 以外にもできます。

| 名前 | 初期値 | 内容 |
|:--|:--|:--|
| `LOGIN_USER` | `admin` | ユーザー名 |
| `LOGIN_PASSWORD` | `myakumyaku` | パスワード。PHP の `password_hash()` で作ったハッシュも書けます |
| `ROOT_DIR` | 自動 | いちばん上に表示するフォルダー。空ならホームディレクトリ |
| `DATA_DIR` | 自動 | 設定、サムネイル、送信途中のデータの保存先。空なら `ROOT_DIR` の中の `.homedrive` |
| `CHUNK_MAX` | 8 MB | 1 回に送る大きさの上限。サーバーの上限には自動で合わせます |
| `EDIT_MAX` | 5 MB | エディターで開けるファイルの上限 |
| `SESSION_DAYS` | 30 | 「ログイン状態を保持する」を選んだときの日数 |
| `FAIL_LIMIT`<br>`FAIL_WINDOW` | 10<br>600 | この回数ログインに失敗したら、この秒数だけ待たせます |

画面で変更したユーザー名とパスワードは `DATA_DIR` の `settings.php` に保存され、`index.php` に書いた値より優先されます。

> [!WARNING]
> 後から `DATA_DIR` を変えるときは、先に `settings.php` を新しい保存先へコピーしてください。コピーしないと、パスワードが `index.php` に書いた値に戻ります。`DATA_DIR` が空なら、`ROOT_DIR` を変えるときも同じです。

### 公開 URL

`public_html` の中にあるファイルは、フォルダーの名前から公開 URL を組み立てます。`public_html` の外にあるファイルには付きません。

| ファイル | 公開 URL |
|:--|:--|
| `example.com/public_html/a.jpg` | `https://example.com/a.jpg` |
| `example.com/public_html/index.html` | `https://example.com/` |
| `example.com/public_html/sub/a.jpg` | `https://sub.example.com/a.jpg` |

サブドメインを使っていないときは、右上の歯車のボタンから「設定」を開き、「public_html 直下のフォルダーをサブドメインとして扱う」をオフにしてください。3 行目が `https://example.com/sub/a.jpg` になります。

## 更新

新しい [`index.php`](index.php) で上書きします。次のどの方法でも構いません。

- HomeDrive で `index.php` のあるフォルダーを開き、新しい `index.php` をドラッグ＆ドロップして「上書きする」を選ぶ
- サーバーのファイル管理や FTP ソフトで上書きする
- SSH で、`index.php` のあるフォルダーに移動してから、置いたときと同じ `curl` をもう一度実行する
- VPS では、[VPS に置く](#vps-に置くubuntu-2404)の手順 3 と 4 をもう一度行う

パスワードや設定は別の場所（`DATA_DIR`）にあるので、そのまま残ります。`index.php` の先頭を書き換えていたときは、新しいファイルにも同じ変更をしてください。

## パスワードを忘れたとき

1. ホームディレクトリの `.homedrive` フォルダーにある `settings.php` を、サーバーのファイル管理や SSH で削除します。`DATA_DIR` を指定したときは、その中の `settings.php` です。
2. `index.php` の `LOGIN_USER` と `LOGIN_PASSWORD` でログインできるようになります。初期値のままなら、すぐに変更してください。

## アンインストール

次の 2 つを、サーバーのファイル管理や SSH で削除します。

- `index.php` を置いた `drive` フォルダー
- ホームディレクトリの `.homedrive` フォルダー（`DATA_DIR` を指定したときは、そのフォルダー）

`drive` のような専用のフォルダーを作らず、もとからあるフォルダーに置いたときは、`index.php` を削除し、`.htaccess` の `# BEGIN HomeDrive` から `# END HomeDrive` までの行を消してください。

## API

ログインと同じユーザー名とパスワードを使い、Basic 認証で呼び出します。結果は JSON で返ります。パスは `ROOT_DIR` からの相対パスです。

```bash
# 一覧
curl -u admin:PASSWORD "https://example.com/drive/index.php?api=list&path=photos"

# アップロード
curl -u admin:PASSWORD -T a.jpg "https://example.com/drive/index.php?api=upload&path=photos/a.jpg"

# ダウンロード
curl -u admin:PASSWORD -o a.jpg "https://example.com/drive/index.php?api=download&path=photos/a.jpg"

# 削除
curl -u admin:PASSWORD -X DELETE "https://example.com/drive/index.php?api=delete&path=photos/a.jpg"
```

移動、検索、圧縮、続きから再開できるアップロードなどもあります。画面で <kbd>A</kbd> を押すか、右上の歯車のボタンから「API の使い方」を開くと、自分の URL を入れた curl・wget・PowerShell・fetch の例をコピーできます。

## キーボードショートカット

<kbd>?</kbd> を押すと一覧が出ます。よく使うものは次のとおりです。

| キー | 操作 | キー | 操作 |
|:--|:--|:--|:--|
| <kbd>Enter</kbd> | 開く | <kbd>/</kbd> | 検索 |
| <kbd>E</kbd> | 編集 | <kbd>V</kbd> | リストとグリッドの切り替え |
| <kbd>D</kbd> | ダウンロード | <kbd>U</kbd> | ファイルをアップロード |
| <kbd>F2</kbd> | 名前を変更 | <kbd>L</kbd> | 共有 URL をコピー |
| <kbd>Delete</kbd> | 削除 | <kbd>Shift</kbd>+<kbd>L</kbd> | 公開 URL をコピー |
| <kbd>I</kbd> | 詳細情報 | <kbd>F</kbd> | 全画面表示（動画を開いているときは動画） |

## 困ったとき

| 症状 | 対処 |
|:--|:--|
| 真っ白な画面や HTTP 500 になる、または `HomeDrive requires PHP 8.3 or later.` と出る | PHP が古い可能性があります。8.3 以上に切り替えます。`index.php` を書き換えた直後なら、引用符の閉じ忘れと文字コード（BOM）を確認します |
| 「ログインの失敗が続いたため、一時的に制限しています」と出る | 10 分待つか、`.homedrive` の中の `throttle` フォルダーを削除します |
| 画面は使えるのに、API が 401 になる | 「設定」の「.htaccess の設定を確認・追記する」を押します。自分で管理している Apache では、`AllowOverride All` か `CGIPassAuth On` を設定します |
| 「設定などの保存先（.homedrive）を PHP が読み書きできません」と出る | かっこの中に出たフォルダーの所有者を、PHP を動かしているユーザーに変えます。VPS なら `sudo chown -R www-data: フォルダー` です。初期パスワードに戻るのを防ぐため、直すまで開けません |
| 「変更を保存できる場所がサーバーにありません」と出る | 保存先のフォルダーを作り、`DATA_DIR` に指定します（[VPS に置く](#vps-に置くubuntu-2404)の手順 2 と 3） |
| コピーした公開 URL が開けない | [公開 URL](#公開-url) のサブドメインの設定を確認します |
| コードの保存や `.htaccess` の操作が 403 になる | サーバーの WAF が止めている可能性があります。エックスサーバーでは、サーバーパネルの「WAF設定」を確認します（[公式 FAQ](https://www.xserver.ne.jp/support/faq/service_hp_trouble_403.php)） |
| API のアップロードや削除が 405 や 301 になる | 画面の「API の使い方」に出る URL を使います。`index.php` を付けるかどうかは、サーバーによって違います |
| curl で大きなファイルを送ると 413 になる | サーバーの 1 回あたりの上限です。画面から送るか、「API の使い方」にある「途中から再開できるアップロード」を使います |

## セキュリティ

- ログインした人は、`ROOT_DIR` の中のすべてのファイルを読み書きできます。FTP や SSH のパスワードと同じように扱ってください。
- 必ず HTTPS で開き、ほかで使っていない長いパスワードにしてください。
- 使う場所の IP アドレスが固定なら、ほかの場所からのアクセスを断れます。Apache では、`index.php` と同じフォルダーの `.htaccess` の先頭に、許可するアドレスを書き足します。

  ```apache
  Require ip 203.0.113.5
  ```

- サーバー側の Basic 認証（エックスサーバーの「アクセス制限」など）を重ねると、画面は使えますが、API は使えなくなります。
- 使わなくなったら、[アンインストール](#アンインストール)してください。

## 動作確認

| 対象 | 確認したもの |
|:--|:--|
| PHP | 8.3（下のすべてのサーバー）、8.4 と 8.5（主な機能だけ） |
| サーバー | Linux の Apache（mod_php、PHP-FPM、FastCGI）、nginx + PHP-FPM、PHP の内蔵サーバー |
| ブラウザー | Chromium（パソコンと、スマートフォンの画面サイズ） |
| 大きなファイル | 1.57 GB と 5.37 GB のアップロード |

エックスサーバーについては、同じ構成（nginx → Apache → FastCGI の PHP）を手元に再現して確認しました。実際のエックスサーバー、Windows や macOS のサーバー、Firefox、Safari、iPhone ではまだ確認していません。

## 使用しているもの

- アイコン：[Lucide](https://lucide.dev)（ISC License）
- PDF の表示：[PDF.js](https://mozilla.github.io/pdf.js/)（Apache License 2.0）。PDF を表示する機能がないスマートフォンなどで PDF を開いたときだけ、jsDelivr から読み込みます。

作った経緯と大きなファイルを送った記録は、[Qiita の記事](https://qiita.com/yangon/items/da6a7f799fe035529752)に書いています。
