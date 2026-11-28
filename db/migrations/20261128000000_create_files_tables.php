<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateFilesTables extends AbstractMigration
{
    public function change(): void
    {
        $mysql = $this->getAdapter()->getAdapterType() === 'mysql';

        $this->table('files_bucket')
            ->addColumn('name', 'string', ['limit' => 63])
            ->addColumn('public', 'boolean', ['default' => false])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['name'], ['unique' => true])
            ->create();

        $this->table('files_access_key')
            ->addColumn('key_id', 'string', ['limit' => 32])
            ->addColumn('secret', 'string', ['limit' => 128])
            ->addColumn('name', 'string', ['limit' => 255])
            // Manages buckets and reaches every bucket
            ->addColumn('admin', 'boolean', ['default' => false])
            // JSON list of the bucket names the key reaches ("*": all)
            ->addColumn('buckets', 'text', ['null' => true])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['key_id'], ['unique' => true])
            ->addIndex(['name'], ['unique' => true])
            ->create();

        // Keys are compared byte by byte (case sensitive, listing order)
        $keyOptions = ['limit' => 512];
        if ($mysql) {
            $keyOptions['collation'] = 'utf8mb4_bin';
            $keyOptions['encoding'] = 'utf8mb4';
        }

        $this->table('files_object')
            ->addColumn('bucket_id', 'integer', ['signed' => false])
            ->addColumn('object_key', 'string', $keyOptions)
            // Path of the content, relative to the storage directory
            ->addColumn('storage_path', 'string', ['limit' => 100])
            ->addColumn('size', 'biginteger', ['signed' => false])
            ->addColumn('content_type', 'string', ['limit' => 255])
            ->addColumn('etag', 'string', ['limit' => 32])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['bucket_id', 'object_key'], ['unique' => true])
            ->addForeignKey('bucket_id', 'files_bucket', 'id', ['delete' => 'RESTRICT', 'update' => 'NO_ACTION'])
            ->create();
    }
}
