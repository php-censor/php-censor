<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class BuildLeases extends AbstractMigration
{
    public function up(): void
    {
        $builds = $this->table('builds');

        $builds
            ->addColumn('worker_id', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('lease_token', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('heartbeat_at', 'datetime', ['null' => true])
            ->addColumn('lease_expires_at', 'datetime', ['null' => true])
            ->addColumn('cancel_requested_at', 'datetime', ['null' => true])
            ->addColumn('deleted_at', 'datetime', ['null' => true])
            ->addColumn('process_group_id', 'integer', ['null' => true])
            ->addColumn('queued_at', 'datetime', ['null' => true])

            ->addIndex(['status', 'lease_expires_at'])
            ->addIndex(['deleted_at'])

            ->save()
        ;
    }

    public function down(): void
    {
        $builds = $this->table('builds');

        $builds
            ->removeIndex(['status', 'lease_expires_at'])
            ->removeIndex(['deleted_at'])
            ->removeColumn('worker_id')
            ->removeColumn('lease_token')
            ->removeColumn('heartbeat_at')
            ->removeColumn('lease_expires_at')
            ->removeColumn('cancel_requested_at')
            ->removeColumn('deleted_at')
            ->removeColumn('process_group_id')
            ->removeColumn('queued_at')

            ->save()
        ;
    }
}
