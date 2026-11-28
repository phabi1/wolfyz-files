<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddObjectEncryptionKey extends AbstractMigration
{
    public function change(): void
    {
        // Data key of the object encrypted with the master key; null: the
        // content is stored in clear (public buckets)
        $this->table('files_object')
            ->addColumn('encryption_key', 'string', ['limit' => 255, 'null' => true, 'after' => 'etag'])
            ->update();
    }
}
