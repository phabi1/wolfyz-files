# Files

Object storage for the Wolfzy applications, in the spirit of Amazon S3:
**buckets** hold **objects** (a key such as `membership/3f9c/certificat.pdf`
and its content).

- **Public bucket**: anyone reads the objects with a plain URL,
  `https://files.example.com/<bucket>/<key>`, without signature.
- **Private bucket**: reading needs a signed request or a **presigned URL**.

Writing, deleting and listing always need a signature. Signatures are made
with **access keys** (key id + secret) created on the command line.

Contents are stored on disk under random names (`storage/`), metadata in
MySQL (`files_*` tables). Contents of **private buckets are encrypted** on
disk (see [Encryption](#encryption)).

## HTTP API

| Request | Description | Access |
|---------|-------------|--------|
| `GET /` | buckets reached by the key | key |
| `PUT /{bucket}` | create the bucket; body `{"visibility": "public"\|"private"}` (private by default) changes the visibility of an existing one | admin key |
| `DELETE /{bucket}` | delete the bucket (must be empty) | admin key |
| `GET /{bucket}?prefix=&delimiter=/&limit=1000&after=` | list the objects; with a delimiter, "folders" come in `prefixes`; `next` is the `after` of the next page | key |
| `PUT /{bucket}/{key}` | upload; body: raw content, `Content-Type`: type of the object (guessed when missing) | key |
| `GET /{bucket}/{key}` | content (`HEAD`: headers only); `?download=1` or `?filename=x.pdf` to download as an attachment | public bucket: anyone; private: key |
| `DELETE /{bucket}/{key}` | delete (succeeds when the object does not exist, `deleted: false`) | key |

A key reaches the buckets it was given (`--bucket`), an admin key reaches
every bucket and manages them.

Responses are JSON (except object contents). Errors:
`{"success": false, "error": {"code": "NoSuchKey", "message": "…"}}`.
Upload response: `{"success": true, "uri": "<key>", "key", "size", "etag",
"content_type", "last_modified", "url" (public buckets)}`.

Object downloads support `ETag`/`If-None-Match` (304), `Range` (206) and
CORS (any origin by default, `http.cors_allowed_origins`). Public objects are
cached (`Cache-Control: public, max-age=http.public_max_age`), private ones
are not (`private, no-store`). HTML, SVG, XML and JavaScript objects are
always sent as attachments (they would run scripts on the service domain).

Limits: keys of 512 characters at most (no empty, `.` or `..` segment),
objects of `storage.max_object_size` bytes.

## Encryption

Objects written to a private bucket are encrypted (envelope encryption,
libsodium, `App\Storage\Encryption`):

- each object has its own random data key; the content is encrypted with it
  in authenticated chunks of 64 KiB (secretstream XChaCha20-Poly1305): an
  altered or truncated file is refused;
- the data key is stored in `files_object.encryption_key`, encrypted with the
  **master key** `storage.encryption_key` (32 bytes in base64,
  `bin/console encryption:generate-key`).

The disk alone (backup, copy of `storage/`) does not reveal anything; the
database alone neither. Both plus the master key do: keep the master key
out of the database backups (parameters file).

**Losing or changing the master key loses every private object.** Back it up
apart from the server. Without it, uploads to private buckets fail (500).

Size, ETag (MD5 of the plaintext) and type are unchanged. Encrypted objects
are decrypted while sent: no `Range` requests on them (`Accept-Ranges: none`).
Public buckets stay in clear. A bucket made private keeps its objects in
clear until `bin/console bucket:encrypt <name>`; a bucket made public keeps
its encrypted objects encrypted (still served).

## Signature

`App\Security\Signer`. Three values, as headers (server to server) or as
query parameters (presigned URL, handed to a browser):

| Name | Value |
|------|-------|
| `X-Files-Key` | key id |
| `X-Files-Expires` | Unix time after which the request is refused (at most `security.max_expires` ahead, 7 days by default) |
| `X-Files-Signature` | hex HMAC-SHA256 of the string to sign, with the secret |

String to sign, lines joined by `\n`:

```
FILES-HMAC-SHA256
PUT                                    method, HEAD signed as GET
/api/membership/a%20b.pdf              path, each segment rawurlencoded
content-type=application%2Fpdf         other query parameters, sorted, rawurlencoded
FKXXXXXXXXXXXXXXXXXX                   key id
1764328800                             expires
```

Every query parameter is signed: a presigned upload holding `content-type`
only accepts that `Content-Type`, a presigned GET holding `download=1`
cannot be used without it. The body is not signed: use HTTPS.

PHP: copy `src/Security/Signer.php` (the API has it as
`App\File\Presign\Signer`, see `App\File\Presign\PresignedUrlService`).

## Command line

```sh
bin/console bucket:create media --public
bin/console bucket:create api
bin/console bucket:visibility media private
bin/console bucket:list
bin/console bucket:delete media
bin/console bucket:encrypt api                     # encrypt objects stored in clear (bucket made private)

bin/console encryption:generate-key                # master key for storage.encryption_key

bin/console key:create admin --admin
bin/console key:create api --bucket=api            # prints the key id and the secret
bin/console key:create site --bucket=media --bucket=documents   # several buckets
bin/console key:buckets api --bucket=api --bucket=media         # change the buckets, same id and secret
bin/console key:list
bin/console key:delete api

bin/console object:import api ../api/files         # key = path relative to the directory
bin/console presign api GET api/membership/a.pdf --expires=3600
```

The secret of a key is shown once, on creation (it is stored in the
database to check signatures: protect the database like the secrets).

## Development

The `files` service of `docker/docker-compose.yml` serves
`https://files-wolfzy.docker.localhost`. On start it runs the migrations and
creates the buckets and the access key of the API
(`FILES_BOOTSTRAP_*` variables, same values as `FILES_*` of the API).
`FILES_BOOTSTRAP_BUCKETS` lists the buckets (`membership media:public`): they are
created on start and given to the key of the API. The
master key comes from `FILES_ENCRYPTION_KEY`.

Run the commands as `www-data` (owner of `storage/`):

```sh
docker compose exec -u www-data files php bin/console bucket:list
```

Tests (SQLite in memory, `pdo_sqlite` needed):

```sh
docker compose exec files vendor/bin/phpunit
```

## Production

Shared hosting (php-cgi), deployed by `.github/workflows/deploy.yml` (rsync
then `bin/deploy.sh`: migrations). The rsync never touches `storage/`,
`.htaccess` and `config/parameters.*.php`, managed by hand on the server:

1. `config/parameters.production.php` from `config/parameters.production.php.dist`,
   with a master key (`encryption:generate-key`) backed up apart from the server;
2. `public/.htaccess` from the repository (rewrites every request to `index.php`);
3. document root of the domain: `public/`; `storage/` writable by PHP;
4. bucket and key of the API: `bin/console bucket:create api` then
   `bin/console key:create api --bucket=api`, the key id and the secret go
   into the API parameters (`file.key_id`, `file.secret`, `file.server`);
5. former uploads of the API: `bin/console object:import api <api>/files`.

The `php` of the server may be php-cgi: run the commands with the PHP CLI
(e.g. `APP_ENV=production /usr/bin/php8.2-cli bin/console …`).
