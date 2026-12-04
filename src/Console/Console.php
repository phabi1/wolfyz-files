<?php

namespace App\Console;

use App\Application;
use App\Bucket\BucketRepository;
use App\Http\ApiException;
use App\Security\Signer;
use App\Storage\ObjectKey;

/**
 * Administration commands (bin/console). The first admin key can only be
 * created here.
 */
final class Console
{
    private const USAGE = <<<'TXT'
        Usage: bin/console <command> [arguments] [--options]

        Buckets
          bucket:create <name> [--public] [--if-not-exists]
          bucket:visibility <name> <public|private>
          bucket:delete <name>                     (must be empty)
          bucket:list
          bucket:encrypt <name>                    (encrypts the objects stored in clear, private buckets)

        Encryption
          encryption:generate-key                  (master key for storage.encryption_key)

        Access keys
          key:create <name> [--admin] [--bucket=<name>]... [--key-id=<id>] [--secret=<secret>] [--if-not-exists]
                                                   (--bucket=* reaches every bucket)
          key:buckets <name> --bucket=<name>...     (replaces the buckets of the key, same id and secret)
          key:delete <name>
          key:list

        Objects
          object:import <bucket> <directory> [--prefix=<prefix>] [--skip-existing]
                                                   (key: prefix + path relative to the directory)
          presign <key name> <GET|PUT|DELETE> <bucket>/<key> [--expires=<seconds>] [--content-type=<type>]

        TXT;

    /** @var resource */
    private $out;
    /** @var resource */
    private $err;

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(private Application $app, $out = STDOUT, $err = STDERR)
    {
        $this->out = $out;
        $this->err = $err;
    }

    /**
     * @param string[] $argv arguments, without the script name
     */
    public function run(array $argv): int
    {
        [$arguments, $options] = self::parse($argv);
        $command = array_shift($arguments);

        try {
            return match ($command) {
                'bucket:create' => $this->bucketCreate($arguments, $options),
                'bucket:visibility' => $this->bucketVisibility($arguments),
                'bucket:delete' => $this->bucketDelete($arguments),
                'bucket:list' => $this->bucketList(),
                'bucket:encrypt' => $this->bucketEncrypt($arguments),
                'key:create' => $this->keyCreate($arguments, $options),
                'key:buckets' => $this->keyBuckets($arguments, $options),
                'key:delete' => $this->keyDelete($arguments),
                'key:list' => $this->keyList(),
                'object:import' => $this->objectImport($arguments, $options),
                'presign' => $this->presign($arguments, $options),
                null, 'help', '--help' => $this->usage(0),
                default => $this->usage(1, sprintf('Unknown command "%s"', $command)),
            };
        } catch (\InvalidArgumentException|ApiException $e) {
            $this->error($e->getMessage());

            return 1;
        }
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string|string[]|true> $options
     */
    private function bucketCreate(array $arguments, array $options): int
    {
        $name = $this->argument($arguments, 0, 'bucket name');
        if (!BucketRepository::isValidName($name)) {
            throw new \InvalidArgumentException('Bucket names are 3 to 63 characters among a-z, 0-9 and "-"');
        }
        if ($this->app->buckets()->find($name)) {
            if (isset($options['if-not-exists'])) {
                $this->line(sprintf('Bucket "%s" already exists', $name));

                return 0;
            }
            throw new \InvalidArgumentException(sprintf('The bucket "%s" already exists', $name));
        }
        $bucket = $this->app->buckets()->create($name, isset($options['public']));
        $this->line(sprintf('Bucket "%s" created (%s)', $bucket->name, $bucket->visibility()));

        return 0;
    }

    /**
     * @param list<string> $arguments
     */
    private function bucketVisibility(array $arguments): int
    {
        $bucket = $this->bucket($this->argument($arguments, 0, 'bucket name'));
        $visibility = $this->argument($arguments, 1, 'visibility (public or private)');
        if ($visibility !== 'public' && $visibility !== 'private') {
            throw new \InvalidArgumentException('The visibility is "public" or "private"');
        }
        $bucket = $this->app->buckets()->setPublic($bucket, $visibility === 'public');
        $this->line(sprintf('Bucket "%s" is %s', $bucket->name, $bucket->visibility()));
        if (!$bucket->public && $this->app->objects()->hasObjects($bucket)) {
            $this->line(sprintf('Objects already stored stay in clear: bin/console bucket:encrypt %s', $bucket->name));
        }

        return 0;
    }

    /**
     * @param list<string> $arguments
     */
    private function bucketDelete(array $arguments): int
    {
        $bucket = $this->bucket($this->argument($arguments, 0, 'bucket name'));
        if ($this->app->objects()->hasObjects($bucket)) {
            throw new \InvalidArgumentException(sprintf('The bucket "%s" is not empty', $bucket->name));
        }
        $this->app->buckets()->delete($bucket);
        $this->line(sprintf('Bucket "%s" deleted', $bucket->name));

        return 0;
    }

    private function bucketList(): int
    {
        foreach ($this->app->buckets()->all() as $bucket) {
            $this->line(sprintf('%-40s %-8s %s', $bucket->name, $bucket->visibility(), $bucket->createdAt->format('Y-m-d H:i')));
        }

        return 0;
    }

    /**
     * @param list<string> $arguments
     */
    private function bucketEncrypt(array $arguments): int
    {
        $bucket = $this->bucket($this->argument($arguments, 0, 'bucket name'));
        if ($bucket->public) {
            throw new \InvalidArgumentException(sprintf('The bucket "%s" is public: its objects stay in clear', $bucket->name));
        }

        $service = $this->app->objectService();
        $encrypted = $skipped = 0;
        $after = '';
        do {
            $list = $this->app->objects()->list($bucket, '', '', $after, 500);
            foreach ($list->objects as $object) {
                if ($service->encryptStored($bucket, $object)) {
                    $encrypted++;
                    $this->line($object->key);
                } else {
                    $skipped++;
                }
            }
            $after = (string) $list->next;
        } while ($list->next !== null);

        $this->line(sprintf('%d encrypted, %d already encrypted or replaced meanwhile', $encrypted, $skipped));

        return 0;
    }


    /**
     * @param list<string> $arguments
     * @param array<string, string|string[]|true> $options
     */
    private function keyCreate(array $arguments, array $options): int
    {
        $name = $this->argument($arguments, 0, 'key name');
        if ($this->app->keys()->findByName($name)) {
            if (isset($options['if-not-exists'])) {
                $this->line(sprintf('Key "%s" already exists', $name));

                return 0;
            }
            throw new \InvalidArgumentException(sprintf('The key "%s" already exists', $name));
        }

        $buckets = $this->bucketOption($options);
        $admin = isset($options['admin']);
        if (!$admin && $buckets === []) {
            throw new \InvalidArgumentException('Give --admin or at least one --bucket=<name>');
        }

        $key = $this->app->keys()->create(
            $name,
            $admin,
            $buckets,
            isset($options['key-id']) ? (string) $options['key-id'] : null,
            isset($options['secret']) ? (string) $options['secret'] : null,
        );

        $this->line(sprintf('Key "%s" created', $key->name));
        $this->line('Key id: ' . $key->keyId);
        $this->line('Secret: ' . $key->secret);

        return 0;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string|string[]|true> $options
     */
    private function keyBuckets(array $arguments, array $options): int
    {
        $name = $this->argument($arguments, 0, 'key name');
        $key = $this->app->keys()->findByName($name) ?? throw new \InvalidArgumentException(sprintf('No key "%s"', $name));
        $buckets = $this->bucketOption($options);
        if ($buckets === []) {
            throw new \InvalidArgumentException('Give at least one --bucket=<name>');
        }

        $key = $this->app->keys()->setBuckets($key, $buckets);
        $this->line(sprintf('Key "%s" reaches: %s', $key->name, implode(', ', $key->buckets)));
        if ($key->admin) {
            $this->line('(admin key: it reaches every bucket anyway)');
        }

        return 0;
    }

    /**
     * Values of --bucket: bucket names, or * for every bucket.
     *
     * @return string[]
     * @param array<string, string|string[]|true> $options
     */
    private function bucketOption(array $options): array
    {
        $buckets = (array) ($options['bucket'] ?? []);
        foreach ($buckets as $bucket) {
            if (!is_string($bucket) || ($bucket !== '*' && !BucketRepository::isValidName($bucket))) {
                throw new \InvalidArgumentException('--bucket takes a bucket name, or * for every bucket');
            }
        }

        return $buckets;
    }

    /**
     * @param list<string> $arguments
     */
    private function keyDelete(array $arguments): int
    {
        $name = $this->argument($arguments, 0, 'key name');
        $key = $this->app->keys()->findByName($name) ?? throw new \InvalidArgumentException(sprintf('No key "%s"', $name));
        $this->app->keys()->delete($key);
        $this->line(sprintf('Key "%s" deleted', $name));

        return 0;
    }

    private function keyList(): int
    {
        foreach ($this->app->keys()->all() as $key) {
            $this->line(sprintf(
                '%-30s %-24s %s',
                $key->name,
                $key->keyId,
                $key->admin ? 'admin' : 'buckets: ' . implode(', ', $key->buckets),
            ));
        }

        return 0;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string|string[]|true> $options
     */
    private function objectImport(array $arguments, array $options): int
    {
        $bucket = $this->bucket($this->argument($arguments, 0, 'bucket name'));
        $directory = rtrim($this->argument($arguments, 1, 'directory'), '/');
        if (!is_dir($directory)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a directory', $directory));
        }
        $prefix = (string) ($options['prefix'] ?? '');
        $skipExisting = isset($options['skip-existing']);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        $imported = $skipped = $failed = 0;
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            $key = $prefix . str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($directory) + 1));

            $error = ObjectKey::validate($key);
            if ($error !== null) {
                $this->error(sprintf('%s: %s', $key, $error));
                $failed++;
                continue;
            }
            if ($skipExisting && $this->app->objects()->find($bucket, $key)) {
                $skipped++;
                continue;
            }

            $stream = fopen($file->getPathname(), 'rb');
            try {
                $this->app->objectService()->put($bucket, $key, $stream);
                $imported++;
                $this->line($key);
            } catch (ApiException $e) {
                $this->error(sprintf('%s: %s', $key, $e->getMessage()));
                $failed++;
            } finally {
                fclose($stream);
            }
        }

        $this->line(sprintf('%d imported, %d skipped, %d failed', $imported, $skipped, $failed));

        return $failed > 0 ? 1 : 0;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string|string[]|true> $options
     */
    private function presign(array $arguments, array $options): int
    {
        $name = $this->argument($arguments, 0, 'key name');
        $key = $this->app->keys()->findByName($name) ?? throw new \InvalidArgumentException(sprintf('No key "%s"', $name));
        $method = strtoupper($this->argument($arguments, 1, 'method'));
        $path = '/' . ltrim($this->argument($arguments, 2, '<bucket>/<key>'), '/');
        $expires = time() + (int) ($options['expires'] ?? 900);

        $query = [];
        if (isset($options['content-type'])) {
            $query['content-type'] = (string) $options['content-type'];
        }
        $query[Signer::KEY] = $key->keyId;
        $query[Signer::EXPIRES] = $expires;
        $query[Signer::SIGNATURE] = Signer::sign($key->secret, $method, $path, $query, $key->keyId, $expires);

        $baseUrl = rtrim((string) $this->app->parameter('base_url', ''), '/');
        $this->line($baseUrl . Signer::canonicalPath($path) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        return 0;
    }

    private function bucket(string $name): \App\Bucket\Bucket
    {
        return $this->app->buckets()->find($name) ?? throw new \InvalidArgumentException(sprintf('No bucket "%s"', $name));
    }

    /**
     * @param list<string> $arguments
     */
    private function argument(array $arguments, int $index, string $label): string
    {
        if (!isset($arguments[$index]) || $arguments[$index] === '') {
            throw new \InvalidArgumentException(sprintf('Missing argument: %s', $label));
        }

        return $arguments[$index];
    }

    private function usage(int $code, ?string $message = null): int
    {
        if ($message) {
            $this->error($message);
        }
        fwrite($code === 0 ? $this->out : $this->err, self::USAGE);

        return $code;
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text . PHP_EOL);
    }

    private function error(string $text): void
    {
        fwrite($this->err, $text . PHP_EOL);
    }

    /**
     * "--name=value" and "--flag" options; a repeated option becomes a list.
     *
     * @return array{0: string[], 1: array<string, string|string[]|true>}
     * @param list<string> $argv
     */
    private static function parse(array $argv): array
    {
        $arguments = [];
        $options = [];
        foreach ($argv as $arg) {
            if (str_starts_with($arg, '--')) {
                [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, true);
                if (array_key_exists($name, $options)) {
                    $options[$name] = array_merge((array) $options[$name], [$value]);
                } else {
                    $options[$name] = $name === 'bucket' ? [$value] : $value;
                }
            } else {
                $arguments[] = $arg;
            }
        }

        return [$arguments, $options];
    }
}
